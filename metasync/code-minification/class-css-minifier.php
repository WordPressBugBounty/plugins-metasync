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
     * @param string $tag    The full <link> tag HTML.
     * @param string $handle The style's registered handle.
     * @param string $href   The stylesheet's source URL.
     * @param string $media  The stylesheet's media attribute.
     * @return string Modified or original tag.
     */
    public function maybe_minify_style(string $tag, string $handle, string $href, string $media): string {
        // Skip admin, login, excluded handles
        if (is_admin() || $this->is_excluded($handle) || $this->is_login_page()) {
            return $tag;
        }

        // Only process local files
        $local_path = $this->url_to_local_path($href);
        if (!$local_path || !file_exists($local_path)) {
            return $tag;
        }

        // Skip already-minified files
        if (preg_match('/\.min\.css$/i', $local_path)) {
            return $tag;
        }

        // Check cache
        $cached = Metasync_Minification_Cache::get_cached_file($handle, 'css', $local_path);
        if ($cached) {
            return str_replace($href, $cached['url'], $tag);
        }

        // Read and minify
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        $content = file_get_contents($local_path);
        if ($content === false || strlen($content) === 0) {
            return $tag;
        }

        $minified = self::minify($content);

        // Store in cache
        $cached = Metasync_Minification_Cache::store_cached_file($handle, 'css', $local_path, $minified);
        if ($cached) {
            return str_replace($href, $cached['url'], $tag);
        }

        return $tag;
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
     * Check if a handle is excluded.
     */
    private function is_excluded(string $handle): bool {
        return in_array($handle, $this->excluded_handles, true);
    }

    /**
     * Convert a URL to a local filesystem path.
     *
     * @param string $url The stylesheet URL.
     * @return string|false Local path or false if not local.
     */
    private function url_to_local_path(string $url) {
        // Remove query string
        $url = strtok($url, '?');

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
            return $abspath . ltrim($relative, '/');
        }

        if (strpos($url, $content_url) === 0) {
            $relative = str_replace($content_url, '', $url);
            return WP_CONTENT_DIR . '/' . ltrim($relative, '/');
        }

        // Check for relative URLs
        if (strpos($url, '/wp-content/') === 0 || strpos($url, '/wp-includes/') === 0) {
            return $abspath . ltrim($url, '/');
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
