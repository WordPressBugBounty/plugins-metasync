<?php
/**
 * Metasync_CSS_Minifier
 * Scanner-based comment removal with protected strings and regex-based CSS minification.
 * Hooks into style_loader_tag to rewrite enqueued stylesheets to cached minified versions.
 *
 * @package     Search Atlas SEO
 * @copyright   Copyright (C) 2021-2025, Search Atlas Group - support@searchatlas.com
 * @since       2.5.23
 */

if (!defined('ABSPATH')) {
    exit;
}

class Metasync_CSS_Minifier {

    /** @var array */
    private $settings;

    /** @var array Handles to exclude from minification. */
    private $excluded_handles = [];

    public function __construct(array $settings) {
        $this->settings = $settings;
        $this->excluded_handles = array_filter(
            array_map('trim', explode(',', $settings['css_exclude_handles'] ?? ''))
        );

        add_filter('style_loader_tag', [$this, 'maybe_minify_style'], 999, 4);
    }

    /**
     * Filter: attempt to minify the stylesheet and rewrite the tag to use the cached version.
     *
     * The 3rd and 4th parameters default: WordPress only began passing $media
     * (the 4th argument) in 6.4, and third-party optimizers may apply this
     * filter with fewer arguments, so required parameters would fatal wp_head.
     *
     * @param string $tag    The full <link> tag HTML.
     * @param string $handle The style's registered handle.
     * @param string $href   The stylesheet's source URL.
     * @param string $media  The stylesheet's media attribute.
     * @return string Modified or original tag.
     */
    public function maybe_minify_style(string $tag, string $handle, string $href = '', string $media = 'all'): string {
        // Skip admin, login, excluded handles
        if ($href === '' || is_admin() || $this->is_excluded($handle) || $this->is_login_page()) {
            return $tag;
        }

        // Only process local static stylesheets. PHP-backed URLs
        // (admin-ajax.php endpoints, style.php files) resolve to real files
        // on disk; without the source-file check their raw source would be
        // read and published at a public cache URL.
        $local_path = $this->url_to_local_path($href);
        if (!$local_path || !Metasync_Minification_Cache::is_allowed_source_file($local_path, 'css')) {
            return $tag;
        }

        // Skip already-minified files
        if (preg_match('/\.min\.css$/i', $local_path)) {
            return $tag;
        }

        // Check cache
        $cached = Metasync_Minification_Cache::get_cached_file($handle, 'css', $local_path);
        if ($cached) {
            return $this->rewrite_link_href($tag, $href, $cached['url']);
        }

        // Read and minify
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        $content = file_get_contents($local_path);
        if ($content === false || strlen($content) === 0) {
            return $tag;
        }

        // A UTF-16 stylesheet (BOM FF FE / FE FF) has no contiguous ASCII
        // url(/@import bytes, so relocation would silently keep its relative
        // references broken; leave those files at their original URL instead.
        $bom = substr($content, 0, 2);
        if ($bom === "\xFF\xFE" || $bom === "\xFE\xFF") {
            return $tag;
        }

        $minified = self::minify($content);

        // Relocation fix: url()/@import references that were relative to the
        // original stylesheet must be resolved before the cached copy is
        // stored, or the browser resolves them against the cache directory.
        // A null return means the rewrite could not run safely (PCRE limit):
        // fail open to the original tag so the stylesheet stays where its
        // relative references already resolve correctly.
        $rewritten = self::rewrite_relative_urls($minified, $href);
        if ($rewritten === null) {
            return $tag;
        }

        // Store in cache
        $cached = Metasync_Minification_Cache::store_cached_file($handle, 'css', $local_path, $rewritten);
        if ($cached) {
            return $this->rewrite_link_href($tag, $href, $cached['url']);
        }

        return $tag;
    }

    /**
     * Swap the href attribute of a <link> tag to the cached URL.
     *
     * WordPress puts esc_url()-encoded URLs into tags (& becomes &#038;),
     * so the raw $href may not appear verbatim; every spelling is tried and
     * the replacement is scoped to the href attribute so the same URL text
     * in another attribute is never clobbered. Mirrors rewrite_script_src()
     * in the JS minifier.
     *
     * @param string $tag  Full <link> tag HTML.
     * @param string $href Source URL as reported by WordPress.
     * @param string $url  Minified cache URL.
     * @return string Rewritten tag, or the original when no href matches.
     */
    private function rewrite_link_href(string $tag, string $href, string $url): string {
        // A literal replacement: escape PCRE replacement metacharacters.
        $replacement = str_replace(['\\', '$'], ['\\\\', '\\$'], $url);
        foreach ($this->href_spellings($href) as $spelling) {
            if ($spelling === '') {
                continue;
            }
            // (?:^|\s) instead of \b: \b would also match the href inside
            // data-href=, swapping the wrong attribute.
            $pattern = '~((?:^|\s)href\s*=\s*)(["\'])' . preg_quote($spelling, '~') . '\2~i';
            $new_tag = (string) preg_replace($pattern, '$1$2' . $replacement . '$2', $tag, 1, $count);
            if ($count > 0) {
                // Subresource integrity pins the ORIGINAL bytes and would
                // make the browser refuse the minified copy.
                if (stripos($new_tag, 'integrity') !== false) {
                    // Quoted and unquoted attribute values.
                    $new_tag = (string) preg_replace('~\s+integrity\s*=\s*("[^"]*"|\'[^\']*\')~i', '', $new_tag);
                    $new_tag = (string) preg_replace('~\s+integrity\s*=\s*[\w.\/+=-]+~i', '', $new_tag);
                }
                return $new_tag;
            }
        }
        return $tag;
    }

    /**
     * Spellings of a URL as it can appear inside tag HTML while WordPress
     * passes the raw value to filters.
     *
     * @param string $href Source URL as reported by WordPress.
     * @return string[] Raw, htmlspecialchars-escaped and esc_url (&#038;) variants.
     */
    private function href_spellings(string $href): array {
        return array_values(array_unique([
            $href,
            htmlspecialchars($href, ENT_QUOTES),
            str_replace('&', '&#038;', $href),
        ]));
    }

    /**
     * Minify CSS after scanning comments and protecting quoted spans from transformations.
     * Restore protected bytes nonrecursively; return the original CSS on malformed constructs.
     *
     * @param string $css Raw CSS content.
     * @return string Minified CSS.
     */
    public static function minify(string $css): string {
        // 1. Scan real comments, quoted strings, and escapes before applying regexes.
        $original = $css;
        $length = strlen($css);
        $masked = '';
        $protected = [];
        $state = 'normal';
        $start = 0;

        for ($i = 0; $i < $length; $i++) {
            $byte = $css[$i];

            if ($state === 'comment') {
                if ($byte === '*' && $i + 1 < $length && $css[$i + 1] === '/') {
                    $state = 'normal';
                    $i++;
                }
                continue;
            }

            // Consume escaped bytes atomically, including CRLF continuations.
            if ($byte === '\\') {
                $escape_start = $i;
                if (++$i >= $length) {
                    return $original;
                }
                if ($css[$i] === "\r" && $i + 1 < $length && $css[$i + 1] === "\n") {
                    $i++;
                }
                if ($state === 'normal') {
                    $token = "\0s" . count($protected) . "\0";
                    $protected[$token] = substr($css, $escape_start, $i - $escape_start + 1);
                    $masked .= $token;
                }
                continue;
            }

            if ($state === "'" || $state === '"') {
                if ($byte === $state) {
                    $token = "\0s" . count($protected) . "\0";
                    $protected[$token] = substr($css, $start, $i - $start + 1);
                    $masked .= $token;
                    $state = 'normal';
                } elseif ($byte === "\r" || $byte === "\n" || $byte === "\f") {
                    return $original;
                }
                continue;
            }

            if ($byte === '/' && $i + 1 < $length && $css[$i + 1] === '*') {
                $state = 'comment';
                $i++;
            } elseif ($byte === "'" || $byte === '"') {
                $state = $byte;
                $start = $i;
            } elseif ($byte === "\0") {
                // Hide source NULs so source text cannot impersonate generated tokens.
                $token = "\0n" . count($protected) . "\0";
                $protected[$token] = $byte;
                $masked .= $token;
            } else {
                $masked .= $byte;
            }
        }

        if ($state !== 'normal') {
            return $original;
        }
        $css = $masked;

        // 2. Collapse whitespace
        $css = preg_replace('/\s+/', ' ', $css);

        // 3. Remove spaces around { } ; , and after : only. Whitespace before
        // a colon is the descendant combinator in selectors (`.menu :focus`),
        // so removing it changes what the selector matches.
        $css = preg_replace('/\s*\{\s*/', '{', $css);
        $css = preg_replace('/\s*\}\s*/', '}', $css);
        $css = preg_replace('/:\s+/', ':', $css);
        $css = preg_replace('/\s*;\s*/', ';', $css);
        $css = preg_replace('/\s*,\s*/', ',', $css);

        // 4. Remove trailing semicolons before }
        $css = str_replace(';}', '}', $css);

        // 5. Remove units after zero (0px -> 0), but not 0% (used in keyframes/gradients).
        // Units are kept on custom properties (--*) and inside functions, because a
        // unitless 0 substituted into calc()/min()/max()/clamp() makes the whole
        // expression invalid. This caused Elementor background overlays to disappear:
        // `--border-top-width:0px` is used by `top:calc(0px - var(--border-top-width))`.
        $css = preg_replace_callback(
            '/(?<=[{;])(-?[A-Za-z_-][\w-]*):([^;{}]*)/',
            static function (array $m): string {
                if (strpos($m[1], '--') === 0) {
                    return $m[0];
                }
                return $m[1] . ':' . self::strip_zero_units_outside_functions($m[2]);
            },
            $css
        );

        // One nonrecursive pass prevents restored source text from becoming another token.
        // Keep the NUL delimiters intact when a protected span is at either edge.
        return strtr(trim($css, " \t\n\r\x0B"), $protected);
    }

    /**
     * Strip units from zero lengths in a declaration value, but only at
     * parenthesis depth 0 so values inside calc()/min()/max()/clamp()/var()
     * or any other function keep their units.
     *
     * @param string $value Declaration value (strings already masked).
     * @return string Processed value.
     */
    private static function strip_zero_units_outside_functions(string $value): string {
        $length = strlen($value);
        $result = '';
        $run = '';
        $depth = 0;
        $first_run = true;

        for ($i = 0; $i < $length; $i++) {
            $byte = $value[$i];
            if ($byte === '(') {
                if ($depth === 0) {
                    $result .= self::strip_zero_units_in_run($run, $first_run);
                    $run = '';
                    $first_run = false;
                }
                $depth++;
                $result .= $byte;
            } elseif ($byte === ')' && $depth > 0) {
                $depth--;
                $result .= $byte;
            } elseif ($depth === 0) {
                $run .= $byte;
            } else {
                $result .= $byte;
            }
        }
        $result .= self::strip_zero_units_in_run($run, $first_run);

        return $result;
    }

    /**
     * Strip units from zero lengths in a depth-0 run of a declaration value.
     *
     * @param string $run      Run of value text outside any function.
     * @param bool   $at_start Whether the run starts the declaration value.
     * @return string Processed run.
     */
    private static function strip_zero_units_in_run(string $run, bool $at_start): string {
        if ($run === '') {
            return '';
        }
        // A zero at the very start of the value follows the declaration colon.
        $lookbehind = $at_start ? '(?<=[\s:,]|^)' : '(?<=[\s:,])';
        $processed = preg_replace(
            '/' . $lookbehind . '0(?:px|em|rem|ex|ch|vw|vh|vmin|vmax|cm|mm|in|pt|pc)\b/',
            '0',
            $run
        );
        return $processed ?? $run;
    }

    /**
     * Rewrite file-relative url() and @import references as root-relative
     * paths resolved against the original stylesheet's directory.
     *
     * Minified stylesheets are served from wp-content/cache/metasync-speed/css/,
     * so a reference like url(../fonts/icon.woff2) would resolve against the
     * cache folder and 404. Resolving it here, before the file is cached,
     * keeps fonts, icons and background images loading. The same problem is
     * why the JS minifier skips ES modules (is_es_module()).
     *
     * Values are left untouched when they are already root-relative (/),
     * protocol-relative (//), absolute with a scheme (http:, data:, ...),
     * fragment-only (#), empty, or a CSS function token (var(), env(), attr()).
     * Resolution is byte-preserving apart from the prepended directory and
     * removed ./ and ../ segments: query strings, fragments, and %xx escapes
     * pass through unchanged. That includes %2e/%2e%2e dot-segment spellings:
     * WHATWG-compliant consumers (browsers) and major servers normalize those
     * themselves when parsing the emitted root-relative path, the same way
     * they resolved them against the original location. Known limitation,
     * shared with every studied reference implementation: url( text inside a
     * quoted string value (e.g. content:"url(rel/path)") is also rewritten,
     * because a regex pass cannot be string-aware; unquoted values with
     * escaped parentheses (url(a\)b.png)) are likewise not followed past the
     * escaped byte; and the quoted-string arguments of image-set("x.png" 1x)
     * are not rewritten (its url(...) spelling is).
     *
     * @param string $css         Minified CSS content.
     * @param string $source_href The stylesheet's original URL (query string ignored).
     * @return string CSS with relative references resolved, or NULL when the
     *                PCRE backtrack limit was exhausted (the caller must fail
     *                open to the original, unrelocated stylesheet).
     */
    public static function rewrite_relative_urls(string $css, string $source_href): ?string {
        // strlen keeps the guard visible to static analysis: production call
        // sites always pass non-empty values, and direct callers may not.
        if (strlen($css) === 0 || strlen($source_href) === 0) {
            return $css;
        }

        // wp_parse_url with PHP_URL_PATH returns null/false (no path) or a
        // non-empty path; an empty string never occurs.
        $source_path = wp_parse_url($source_href, PHP_URL_PATH);
        if (!is_string($source_path)) {
            return $css;
        }

        $base_dir = dirname($source_path);
        // dirname('/') and dirname('/style.css') return '\' on Windows PHP;
        // in URL space the root directory is always a forward slash.
        if ($base_dir === '\\') {
            $base_dir = '/';
        }
        // Only resolve against an absolute directory. A relative href has no
        // stable base, and such files never reach the local-path check anyway.
        if (strpos($base_dir, '/') !== 0) {
            return $css;
        }

        // The outer whitespace consumer is possessive: the unquoted branch
        // also accepts whitespace, and two overlapping consumers turn a long
        // url( run without a closing paren into O(N^2) backtracking that can
        // exhaust pcre.backtrack_limit.
        $css = preg_replace_callback(
            '/url\(\s*+(?:(["\'])(.*?)\1|([^)"\']+?))\s*\)/is',
            static function (array $m) use ($base_dir): string {
                if ($m[1] !== '') {
                    return 'url(' . $m[1] . self::resolve_relative_reference($m[2], $base_dir) . $m[1] . ')';
                }
                return 'url(' . self::resolve_relative_reference(trim($m[3]), $base_dir) . ')';
            },
            $css
        );
        if (!is_string($css)) {
            return null;
        }

        // The url() pass above already rewrote the @import url(...) spelling;
        // this pass covers the string spelling @import "..." (and '...').
        $css = preg_replace_callback(
            '/@import\s+(["\'])(.*?)\1/is',
            static function (array $m) use ($base_dir): string {
                return '@import ' . $m[1] . self::resolve_relative_reference($m[2], $base_dir) . $m[1];
            },
            $css
        );

        return is_string($css) ? $css : null;
    }

    /**
     * Resolve one CSS url()/@import value against the stylesheet's directory.
     *
     * @param string $value    The raw reference (already trimmed for the unquoted form).
     * @param string $base_dir Root-relative directory of the original stylesheet.
     * @return string Root-relative reference, or the value unchanged when it
     *                must not be rewritten.
     */
    private static function resolve_relative_reference(string $value, string $base_dir): string {
        $value = trim($value);
        if ($value === '') {
            return $value;
        }

        $first = $value[0];
        if ($first === '/' || $first === '#') {
            // Root-relative or fragment-only.
            return $value;
        }
        if (strpos($value, '//') === 0) {
            // Protocol-relative.
            return $value;
        }
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $value)) {
            // Absolute with a scheme: http:, https:, data:, and any other.
            return $value;
        }
        if (preg_match('/^[a-z_-]+\(/i', $value)) {
            // CSS function token: var(), env(), attr(). Not a URL at all;
            // rewriting it would corrupt the declaration.
            return $value;
        }

        // Detach the query string and fragment before resolving the path, so
        // dot-segment removal cannot eat them and icon-font suffixes like
        // ?#iefix or #FontName survive verbatim.
        $path = preg_split('/[?#]/', $value, 2)[0];
        $suffix = substr($value, strlen($path));

        if ($path === '') {
            // Query-only or fragment-only reference to the directory itself.
            return rtrim($base_dir, '/') . '/' . $suffix;
        }

        // A dot-only path references the directory itself (url(.) resolves to
        // the base directory, url(..) to its parent); browsers keep the
        // trailing slash, so re-append it after normalization.
        $trailing_slash = substr($path, -1) === '/' || $path === '.' || $path === '..';

        $resolved = self::remove_dot_segments($base_dir . '/' . $path);
        if ($trailing_slash && substr($resolved, -1) !== '/') {
            $resolved .= '/';
        }

        return $resolved . $suffix;
    }

    /**
     * Remove ./ and ../ segments from a root-relative URL path.
     *
     * RFC 3986-style resolution: .. pops one segment and is ignored at the
     * root, so a reference that climbs above / clamps there, exactly as a
     * browser resolving it against the original location would.
     *
     * @param string $path Root-relative path (starts with /).
     * @return string Normalized path with a leading slash.
     */
    private static function remove_dot_segments(string $path): string {
        $output = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($output);
                continue;
            }
            $output[] = $segment;
        }
        return '/' . implode('/', $output);
    }

    /**
     * Check if a handle is excluded.
     */
    private function is_excluded(string $handle): bool {
        return in_array($handle, $this->excluded_handles, true);
    }

    /**
     * Convert a URL to a local filesystem path contained inside the site.
     *
     * @param string $url The stylesheet URL.
     * @return string|false Real local path inside ABSPATH/WP_CONTENT_DIR, or false.
     */
    private function url_to_local_path(string $url) {
        // Remove query string
        $url = strtok($url, '?');

        if (strpos($url, "\0") !== false) {
            return false;
        }

        // Decode so percent-encoded traversal segments cannot slip through
        // the prefix checks below unrecognized - then re-check: a %00 that
        // only materializes after decoding must be rejected too (realpath()
        // throws on NUL bytes).
        $url = rawurldecode($url);
        if (strpos($url, "\0") !== false) {
            return false;
        }

        // Handle protocol-relative URLs
        if (strpos($url, '//') === 0) {
            $url = 'https:' . $url;
        }

        $site_url = site_url();
        $content_url = content_url();
        $abspath = ABSPATH;

        // Check if the URL is local
        if (strpos($url, $site_url) === 0) {
            $relative = str_replace($site_url, '', $url);
            return self::contained_path($abspath . ltrim($relative, '/'));
        }

        if (strpos($url, $content_url) === 0) {
            $relative = str_replace($content_url, '', $url);
            return self::contained_path(WP_CONTENT_DIR . '/' . ltrim($relative, '/'));
        }

        // Check for relative URLs
        if (strpos($url, '/wp-content/') === 0 || strpos($url, '/wp-includes/') === 0) {
            return self::contained_path($abspath . ltrim($url, '/'));
        }

        return false;
    }

    /**
     * Resolve a candidate path and verify it stays inside one of the allowed
     * root directories. Resolves symlinks and ../ segments via realpath, so
     * a broken or malicious enqueuer cannot make the minifier read and
     * re-serve files from outside the site (port of the JS minifier guard).
     *
     * @param string   $path  Candidate absolute path (may not exist).
     * @param string[] $roots Allowed root directories. Defaults to the
     *                        WordPress root and content directory.
     * @return string|false Real path inside a root, or false.
     */
    private static function contained_path(string $path, ?array $roots = null) {
        if ($roots === null) {
            $roots = defined('WP_CONTENT_DIR') ? [ABSPATH, WP_CONTENT_DIR] : [ABSPATH];
        }

        $real = realpath($path);
        if ($real === false) {
            return false;
        }

        $real_roots = [];
        foreach ($roots as $root) {
            $real_root = realpath($root);
            if ($real_root !== false) {
                $real_roots[$real_root] = true;
            }
        }

        foreach (array_keys($real_roots) as $root) {
            $with_sep = $root . DIRECTORY_SEPARATOR;
            if ($real === $root || strpos($real, $with_sep) === 0) {
                // Sensitive root-level files inside the allowed root must
                // never be re-served as public minified copies.
                $wp_config = $root . DIRECTORY_SEPARATOR . 'wp-config.php';
                if ($real === $wp_config) {
                    return false;
                }
                return $real;
            }
        }

        return false;
    }

    /**
     * Check if current request is the login page.
     */
    private function is_login_page(): bool {
        return in_array($GLOBALS['pagenow'] ?? '', ['wp-login.php', 'wp-register.php'], true);
    }
}
