<?php
/**
 * Metasync_JS_Minifier
 * Literal-aware single-pass JS minification engine (comments out, whitespace
 * collapsed; strings, templates and regex literals copied verbatim).
 * Hooks into script_loader_tag to rewrite enqueued scripts to cached minified versions.
 *
 * @package     Search Atlas SEO
 * @copyright   Copyright (C) 2021-2025, Search Atlas Group - support@searchatlas.com
 * @since       2.5.23
 */

if (!defined('ABSPATH')) {
    exit;
}

class Metasync_JS_Minifier {

    /** @var array */
    private $settings;

    /** @var array Handles to exclude from minification. */
    private $excluded_handles = [];

    public function __construct(array $settings) {
        $this->settings = $settings;
        $this->excluded_handles = array_filter(
            array_map('trim', explode(',', $settings['js_exclude_handles'] ?? ''))
        );

        add_filter('script_loader_tag', [$this, 'maybe_minify_script'], 998, 3);
    }

    /**
     * Filter: attempt to minify the script and rewrite the tag to use the cached version.
     *
     * @param string $tag    The full <script> tag HTML.
     * @param string $handle The script's registered handle.
     * @param string $src    The script's source URL.
     * @return string Modified or original tag.
     */
    public function maybe_minify_script(string $tag, string $handle, string $src): string {
        // Skip admin, login, excluded handles, inline scripts
        if (is_admin() || $this->is_excluded($handle) || $this->is_login_page() || empty($src)) {
            return $tag;
        }

        // Skip builder/editor previews: rewriting scripts inside a live
        // editor session can break its loading.
        if ($this->is_builder_preview_request()) {
            return $tag;
        }

        // Only process local static scripts. PHP-backed URLs (admin-ajax.php
        // endpoints, script.php files) resolve to real files on disk; without
        // the source-file check their raw source would be read and published
        // at a public cache URL.
        $local_path = $this->url_to_local_path($src);
        if (!$local_path || !Metasync_Minification_Cache::is_allowed_source_file($local_path, 'js')) {
            return $tag;
        }

        // Skip already-minified files
        if (preg_match('/\.min\.js$/i', $local_path)) {
            return $tag;
        }

        // Skip ES module files — relocating them breaks relative import paths
        if ($this->is_es_module($tag, $local_path)) {
            return $tag;
        }

        // A recent store failure (unwritable cache directory): skip this file
        // instead of re-reading and re-minifying it on every request. The
        // flag expires quickly, so files are retried soon.
        if (get_transient('metasync_jsmin_store_fail_' . md5($local_path . '|' . $handle))) {
            return $tag;
        }

        // Check cache
        $cached = Metasync_Minification_Cache::get_cached_file($handle, 'js', $local_path);
        if ($cached) {
            return $this->rewrite_script_src($tag, $src, $cached['url']);
        }

        // Read and minify
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        $content = file_get_contents($local_path);
        if ($content === false || strlen($content) === 0) {
            return $tag;
        }

        $minified = self::minify($content);

        // A comment-only file minifies to nothing: never cache or serve an
        // empty script, and memoize so it is not re-minified every request.
        if (trim($minified) === '') {
            set_transient('metasync_jsmin_store_fail_' . md5($local_path . '|' . $handle), 1, 5 * MINUTE_IN_SECONDS);
            return $tag;
        }

        // Store in cache
        $cached = Metasync_Minification_Cache::store_cached_file($handle, 'js', $local_path, $minified);
        if ($cached) {
            return $this->rewrite_script_src($tag, $src, $cached['url']);
        }

        // Remember the failure briefly: with the cache directory unwritable,
        // minification would otherwise run again for every request.
        set_transient('metasync_jsmin_store_fail_' . md5($local_path . '|' . $handle), 1, 5 * MINUTE_IN_SECONDS);

        return $tag;
    }

    /**
     * Keywords after which a '/' starts a regex literal rather than division.
     * A complete word match is required, so identifiers like "returning"
     * or property accesses like "x.of" keep treating '/' as division.
     */
    private const REGEX_PRECEDING_KEYWORDS = [
        'await', 'case', 'delete', 'do', 'else', 'in', 'instanceof', 'new',
        'of', 'return', 'throw', 'typeof', 'void', 'yield',
    ];

    /**
     * Minify a JavaScript string with a literal-aware single-pass scanner.
     *
     * Comments are dropped (except bang-prefixed license comments, kept
     * verbatim) and whitespace
     * outside literals collapses to a single space, or a single newline when
     * the run contained a line break — so newlines that separate statements
     * survive and automatic semicolon insertion keeps working. String,
     * template and regex literals are copied byte for byte. Input that cannot
     * be scanned confidently (unterminated string, template or comment) is
     * returned unchanged so the served file behaves exactly like the source.
     *
     * @param string $js Raw JavaScript content.
     * @return string Minified JavaScript.
     */
    public static function minify(string $js): string {
        $scanned = self::strip_comments_and_collapse_whitespace($js);
        return $scanned === null ? $js : $scanned;
    }

    /**
     * Scan JavaScript once, dropping comments and collapsing whitespace in
     * code while copying literals verbatim.
     *
     * The scanner walks the source character by character and mirrors the
     * lexical decisions a real parser makes: quoted strings ('...' / "...")
     * run to their closing unescaped quote, template literals copy verbatim
     * while tracking ${ ... } nesting (including nested templates), and a '/'
     * opens a regex literal only where an expression may start (input start,
     * after an operator or punctuator, or after a keyword like return). A
     * regex read that hits a line break before closing is treated as the
     * division operator instead — that position is ambiguous for any
     * non-parser minifier, and division is the reading that can join two
     * operands across the break.
     *
     * @param string $js Source to scan.
     * @return string|null Minified source, or null when a string, template or
     *                     comment is unterminated (the caller keeps the
     *                     original source then).
     */
    private static function strip_comments_and_collapse_whitespace(string $js) {
        $len = strlen($js);
        $out = '';
        $pending_ws = '';
        $in_template = false;
        $template_braces = [];
        $ident = '';
        $prev_allows_regex = true;

        for ($i = 0; $i < $len; ) {
            $ch = $js[$i];

            if ($in_template) {
                // Template text: whitespace and newlines are significant, copy verbatim.
                if ($ch === '\\' && $i + 1 < $len) {
                    self::append_chunk($out, $pending_ws, $ch . $js[$i + 1]);
                    $i += 2;
                } elseif ($ch === '`') {
                    self::append_chunk($out, $pending_ws, '`');
                    $i++;
                    $in_template = false;
                    $prev_allows_regex = false;
                } elseif ($ch === '$' && $i + 1 < $len && $js[$i + 1] === '{') {
                    self::append_chunk($out, $pending_ws, '${');
                    $i += 2;
                    $template_braces[] = 1;
                    $in_template = false;
                } else {
                    self::append_chunk($out, $pending_ws, $ch);
                    $i++;
                }
                continue;
            }

            // An identifier just ended (the current char cannot continue it):
            // decide whether a following '/' may open a regex. Doing this
            // before the whitespace/comment branches keeps words separated by
            // spaces ("var total") from merging into one buffer.
            if ($ident !== '' && !self::is_ident_char($ch)) {
                $prev_allows_regex = in_array($ident, self::REGEX_PRECEDING_KEYWORDS, true);
                $ident = '';
            }

            // Whitespace run: collapse to one separator, never to nothing.
            // A run containing a newline becomes a newline so statements stay separated.
            if ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r" || $ch === "\f" || $ch === "\v") {
                $saw_newline = false;
                while ($i < $len && strpos(" \t\n\r\f\v", $js[$i]) !== false) {
                    // "\r" is a line terminator too: a lone CR separates
                    // statements for ASI exactly like "\n" does.
                    if ($js[$i] === "\n" || $js[$i] === "\r") {
                        $saw_newline = true;
                    }
                    $i++;
                }
                $pending_ws = ($pending_ws === "\n" || $saw_newline) ? "\n" : ' ';
                continue;
            }

            // Line comment: skip to the line break (the break becomes whitespace next).
            if ($ch === '/' && $i + 1 < $len && $js[$i + 1] === '/') {
                $i += 2;
                while ($i < $len && $js[$i] !== "\n" && $js[$i] !== "\r") {
                    $i++;
                }
                continue;
            }

            // Block comment: drop, but keep bang-prefixed license comments verbatim.
            if ($ch === '/' && $i + 1 < $len && $js[$i + 1] === '*') {
                $close = strpos($js, '*/', $i + 2);
                if ($close === false) {
                    return null;
                }
                if ($js[$i + 2] === '!') {
                    self::append_chunk($out, $pending_ws, substr($js, $i, $close + 2 - $i));
                    $prev_allows_regex = true;
                } else {
                    // A multi-line comment separates statements for ASI, and
                    // both "\n" and lone "\r" count as line terminators.
                    $comment_body = substr($js, $i, $close - $i);
                    $had_newline = strpos($comment_body, "\n") !== false
                        || strpos($comment_body, "\r") !== false;
                    $pending_ws = ($pending_ws === "\n" || $had_newline) ? "\n" : ' ';
                }
                $i = $close + 2;
                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $end = self::scan_quoted_string($js, $i);
                if ($end === -1) {
                    return null;
                }
                self::append_chunk($out, $pending_ws, substr($js, $i, $end - $i));
                $i = $end;
                $prev_allows_regex = false;
                continue;
            }

            if ($ch === '`') {
                self::append_chunk($out, $pending_ws, '`');
                $i++;
                $in_template = true;
                continue;
            }

            if ($ch === '/' && $prev_allows_regex) {
                $end = self::scan_regex_literal($js, $i);
                if ($end !== -1) {
                    self::append_chunk($out, $pending_ws, substr($js, $i, $end - $i));
                    $i = $end;
                    $prev_allows_regex = false;
                    continue;
                }
                // No closing '/' before the line ends: this is the division
                // operator (e.g. "i++ / 2"), not a regex. Fall through and
                // emit it as a plain character.
            }

            // Division context is ambiguous for '/' followed by '[': right
            // after a ')' a regex literal may start a new statement
            // (e.g. "if (x) /[//]/.test(s)"), and reading it as division
            // lets the '//' or '/*' inside the class fire the comment
            // branches and delete the rest of the statement. Attempt the
            // regex read — the span is copied verbatim, so a true division
            // chain ("a / [b] / [c]") keeps its bytes and still parses.
            // Reject the regex reading when '//' or '/*' would straddle the
            // span end ("a / [b] + c // note"): there the comment is real in
            // the division reading and must win.
            if ($ch === '/' && !$prev_allows_regex && $i + 1 < $len && $js[$i + 1] === '[') {
                $end = self::scan_regex_literal($js, $i);
                if ($end !== -1 && $end < $len && ($js[$end] === '/' || $js[$end] === '*')) {
                    $end = -1;
                }
                if ($end !== -1) {
                    self::append_chunk($out, $pending_ws, substr($js, $i, $end - $i));
                    $i = $end;
                    $prev_allows_regex = false;
                    continue;
                }
                // Fall through: treat as the division operator.
            }

            if ($ch === '{') {
                if (!empty($template_braces)) {
                    $template_braces[count($template_braces) - 1]++;
                }
                self::append_chunk($out, $pending_ws, $ch);
                $i++;
                $prev_allows_regex = true;
                continue;
            }

            if ($ch === '}') {
                if (!empty($template_braces) && --$template_braces[count($template_braces) - 1] === 0) {
                    array_pop($template_braces);
                    $in_template = true;
                }
                self::append_chunk($out, $pending_ws, $ch);
                $i++;
                $prev_allows_regex = true;
                continue;
            }

            // Plain code character. Identifiers accumulate so the keyword
            // check above can classify them when they end.
            if (self::is_ident_char($ch)) {
                $ident .= $ch;
            }
            self::append_chunk($out, $pending_ws, $ch);
            $i++;
            // After ')' or ']' a '/' is division; after any other punctuator
            // or operator an expression may start, so a '/' would be a regex.
            $prev_allows_regex = ($ch !== ')' && $ch !== ']');
        }

        if ($in_template || !empty($template_braces)) {
            return null;
        }

        return rtrim($out);
    }

    /**
     * Append a scanned chunk to the output, flushing any whitespace that
     * accumulated in front of it first. A pending newline is dropped at the
     * very start of the output (leading trim); elsewhere the separator is
     * kept so tokens never join and statements never lose their line break.
     *
     * @param string $out        Output accumulated so far (modified).
     * @param string $pending_ws Pending separator '' / ' ' / "\n" (consumed).
     * @param string $chunk      Literal text to append.
     */
    private static function append_chunk(string &$out, string &$pending_ws, string $chunk): void {
        if ($pending_ws !== '') {
            if ($out !== '') {
                $out .= $pending_ws;
            }
            $pending_ws = '';
        }
        $out .= $chunk;
    }

    /**
     * Find the end of a quoted string ('...' or "..."), honouring '\' escapes.
     *
     * @param string $js    Full source.
     * @param int    $start Index of the opening quote.
     * @return int Index just past the closing quote, or -1 when unterminated.
     */
    private static function scan_quoted_string(string $js, int $start): int {
        $quote = $js[$start];
        $len = strlen($js);
        $i = $start + 1;
        while ($i < $len) {
            $ch = $js[$i];
            if ($ch === '\\') {
                $i += 2;
                continue;
            }
            if ($ch === $quote) {
                return $i + 1;
            }
            $i++;
        }
        return -1;
    }

    /**
     * Find the end of a regex literal, honouring '\' escapes and [...] classes.
     *
     * @param string $js    Full source.
     * @param int    $start Index of the opening '/'.
     * @return int Index just past the literal including flags, or -1 when no
     *             closing '/' appears before a line break or end of input
     *             (regex literals cannot span lines).
     */
    private static function scan_regex_literal(string $js, int $start): int {
        $len = strlen($js);
        $i = $start + 1;
        $in_class = false;
        while ($i < $len) {
            $ch = $js[$i];
            if ($ch === '\\') {
                $i += 2;
                continue;
            }
            // Regex literals cannot span lines; lone "\r" ends a line just
            // like "\n".
            if ($ch === "\n" || $ch === "\r") {
                return -1;
            }
            if ($ch === '[') {
                $in_class = true;
            } elseif ($ch === ']') {
                $in_class = false;
            } elseif ($ch === '/' && !$in_class) {
                $i++;
                while ($i < $len && self::is_regex_flag($js[$i])) {
                    $i++;
                }
                return $i;
            }
            $i++;
        }
        return -1;
    }

    /**
     * Whether a character can appear in an identifier or number:
     * [A-Za-z0-9_$]. Non-ASCII bytes fall outside and are treated as
     * punctuators, which only affects the (vanishingly rare) case of a
     * Unicode identifier directly followed by a division '/'.
     */
    private static function is_ident_char(string $ch): bool {
        return ($ch >= 'a' && $ch <= 'z')
            || ($ch >= 'A' && $ch <= 'Z')
            || ($ch >= '0' && $ch <= '9')
            || $ch === '_'
            || $ch === '$';
    }

    /**
     * Whether a character is a regex flag letter (dgimsuvy).
     */
    private static function is_regex_flag(string $ch): bool {
        return ($ch >= 'a' && $ch <= 'z') || ($ch >= 'A' && $ch <= 'Z');
    }

    /**
     * Check if a script is an ES module (uses import/export with relative paths).
     * Relocating ES modules to the cache directory breaks their relative imports.
     */
    private function is_es_module(string $tag, string $local_path): bool {
        // Check if the script tag has type="module"
        if (preg_match('/type\s*=\s*["\']module["\']/', $tag)) {
            return true;
        }

        // Read beginning of file to check for ES module import/export syntax
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        $head = file_get_contents($local_path, false, null, 0, 2048);
        if ($head === false) {
            return false;
        }

        // Detect relative import paths like: from"./js/..." or from'../something'
        if (preg_match('/\bimport\b.+?\bfrom\s*["\']\.\.?\//', $head)) {
            return true;
        }

        return false;
    }

    /**
     * Check if a handle is excluded.
     */
    private function is_excluded(string $handle): bool {
        return in_array($handle, $this->excluded_handles, true);
    }

    /**
     * Whether the current request is a builder/editor preview whose scripts
     * must not be rewritten (Elementor, Thrive, Divi, Oxygen, Beaver Builder,
     * WooCommerce API, WordPress preview).
     */
    private function is_builder_preview_request(): bool {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only presence check, no state change.
        $preview_keys = ['elementor-preview', 'preview', 'tve', 'et_fb', 'ct_builder', 'fl_builder', 'wc-api'];
        foreach ($preview_keys as $key) {
            if (isset($_GET[$key])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Rewrite the src attribute of a script tag to the minified URL. The tag
     * may spell the URL with &amp; or &#038; while $src is the raw value
     * WordPress passed, so every spelling is tried - but the replacement is
     * scoped to the src attribute itself: the same URL text inside inline
     * JSON (wp_localize_script output) or other attributes must never be
     * touched. The integrity attribute describes the original bytes and
     * stops matching once src points at the minified copy, so it is removed
     * only when the rewrite actually happened - a tag we did not rewrite
     * keeps its valid integrity intact.
     *
     * @param string $tag Full <script> tag HTML.
     * @param string $src Source URL as reported by WordPress.
     * @param string $url Minified cache URL.
     * @return string Rewritten tag, or the original when no src matches.
     */
    private function rewrite_script_src(string $tag, string $src, string $url): string {
        $rewritten = false;
        // A literal replacement: escape PCRE replacement metacharacters.
        $replacement = str_replace(['\\', '$'], ['\\\\', '\\$'], $url);
        foreach ($this->src_spellings($src) as $spelling) {
            if ($spelling === '') {
                continue;
            }
            $pattern = '~(\bsrc\s*=\s*)(["\'])' . preg_quote($spelling, '~') . '\2~i';
            $new_tag = (string) preg_replace($pattern, '$1$2' . $replacement . '$2', $tag, 1, $count);
            if ($count > 0) {
                $tag = $new_tag;
                $rewritten = true;
                break;
            }
        }
        if ($rewritten && stripos($tag, 'integrity') !== false) {
            // Quoted and unquoted attribute values.
            $tag = (string) preg_replace('~\s+integrity\s*=\s*("[^"]*"|\'[^\']*\')~i', '', $tag);
            $tag = (string) preg_replace('~\s+integrity\s*=\s*[\w.\/+=-]+~i', '', $tag);
        }
        return $tag;
    }

    /**
     * Spellings of a URL as it can appear inside tag HTML while WordPress
     * passes the raw value to filters.
     *
     * @param string $src Source URL as reported by WordPress.
     * @return string[] Raw, htmlspecialchars-escaped and esc_url (&#038;) variants.
     */
    private function src_spellings(string $src): array {
        return array_values(array_unique([
            $src,
            htmlspecialchars($src, ENT_QUOTES),
            str_replace('&', '&#038;', $src),
        ]));
    }

    /**
     * Convert a URL to a local filesystem path, contained inside the site.
     *
     * @param string $url The script URL.
     * @return string|false Real local path inside ABSPATH/WP_CONTENT_DIR, or false.
     */
    private function url_to_local_path(string $url) {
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

        if (strpos($url, '//') === 0) {
            $url = 'https:' . $url;
        }

        $site_url = site_url();
        $content_url = content_url();
        $abspath = ABSPATH;

        if (strpos($url, $site_url) === 0) {
            $relative = str_replace($site_url, '', $url);
            return self::contained_path($abspath . ltrim($relative, '/'));
        }

        if (strpos($url, $content_url) === 0) {
            $relative = str_replace($content_url, '', $url);
            return self::contained_path(WP_CONTENT_DIR . '/' . ltrim($relative, '/'));
        }

        if (strpos($url, '/wp-content/') === 0 || strpos($url, '/wp-includes/') === 0) {
            return self::contained_path($abspath . ltrim($url, '/'));
        }

        return false;
    }

    /**
     * Resolve a candidate path and verify it stays inside one of the allowed
     * root directories. Resolves symlinks and ../ segments via realpath, so
     * a broken or malicious enqueuer cannot make the minifier read and
     * re-serve files from outside the site.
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
