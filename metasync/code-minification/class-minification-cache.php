<?php
/**
 * Metasync_Minification_Cache
 * Manages file-based cache for minified CSS/JS assets.
 *
 * @package     Search Atlas SEO
 * @copyright   Copyright (C) 2021-2025, Search Atlas Group - support@searchatlas.com
 * @since       2.5.23
 */

if (!defined('ABSPATH')) {
    exit;
}

class Metasync_Minification_Cache {

    const CACHE_DIR_NAME = 'metasync-speed';
    const CRON_HOOK      = 'metasync_speed_cache_cleanup';

    /**
     * Cache-key algorithm tags. The cache key is intentionally independent
     * of METASYNC_VERSION so a plugin release does not re-minify the whole
     * site; bump the affected tag only when the minifier output or the key
     * inputs change and existing cached copies must be invalidated.
     */
    const JS_ALGO_TAG  = 'j2';
    const CSS_ALGO_TAG = 'c3';

    /**
     * Get the base cache directory path.
     */
    public static function get_cache_dir(): string {
        return WP_CONTENT_DIR . '/cache/' . self::CACHE_DIR_NAME . '/';
    }

    /**
     * Get the base cache directory URL.
     */
    public static function get_cache_url(): string {
        return content_url('/cache/' . self::CACHE_DIR_NAME . '/');
    }

    /**
     * Compute cache key for a file.
     *
     * @param string $file_path Absolute path to the original file.
     * @param string $type      'css' or 'js'; selects the algorithm tag.
     * @return string 8-char hash.
     */
    public static function compute_hash(string $file_path, string $type = 'js'): string {
        $mtime = file_exists($file_path) ? (string) filemtime($file_path) : '0';
        $tag   = ($type === 'css') ? self::CSS_ALGO_TAG : self::JS_ALGO_TAG;
        return substr(md5($file_path . $mtime . $tag), 0, 8);
    }

    /**
     * Get the cached file path for a given handle and type.
     *
     * @param string $handle  The enqueue handle.
     * @param string $type    'css' or 'js'.
     * @param string $hash    The content hash.
     * @return string Absolute path to cached file.
     */
    public static function get_cached_path(string $handle, string $type, string $hash): string {
        $safe_handle = sanitize_file_name($handle);
        return self::get_cache_dir() . $type . '/' . $safe_handle . '-' . $hash . '.min.' . $type;
    }

    /**
     * Get the cached file URL for a given handle and type.
     *
     * @param string $handle  The enqueue handle.
     * @param string $type    'css' or 'js'.
     * @param string $hash    The content hash.
     * @return string URL to the cached file.
     */
    public static function get_cached_url(string $handle, string $type, string $hash): string {
        $safe_handle = sanitize_file_name($handle);
        return self::get_cache_url() . $type . '/' . $safe_handle . '-' . $hash . '.min.' . $type;
    }

    /**
     * Check if a cached file exists and return its path, or false.
     *
     * @param string $handle    The enqueue handle.
     * @param string $type      'css' or 'js'.
     * @param string $file_path Original file path (for hash computation).
     * @return array|false ['path' => ..., 'url' => ..., 'hash' => ...] or false.
     */
    public static function get_cached_file(string $handle, string $type, string $file_path) {
        $hash = self::compute_hash($file_path, $type);
        $cached_path = self::get_cached_path($handle, $type, $hash);

        // A zero-byte leftover must never be served as a script/stylesheet.
        // is_file() first: filesize() on a missing file warns on every miss.
        if (is_file($cached_path)) {
            clearstatcache();
            $size = filesize($cached_path);
            if ($size !== false && $size > 0) {
                return [
                    'path' => $cached_path,
                    'url'  => self::get_cached_url($handle, $type, $hash),
                    'hash' => $hash,
                ];
            }
        }

        return false;
    }

    /**
     * Whether a mapped asset path may be read as a static source file of the
     * given type ('css' or 'js').
     *
     * The minifiers map an asset URL to a path by stripping the query string
     * and prefixing ABSPATH / WP_CONTENT_DIR, so a PHP-backed asset
     * (admin-ajax.php?action=..., plugins/x/style.php) resolves to a real PHP
     * file on disk whose raw source must never be read and published as a
     * cached asset. Only an existing regular file whose real path stays inside
     * the WordPress root (or WP_CONTENT_DIR when it lives outside ABSPATH)
     * and whose extension is exactly the asset type is allowed; everything
     * else keeps its original tag. This also rejects `..` segments in the URL
     * that would otherwise resolve outside the web root.
     *
     * @param string $local_path Candidate absolute path from the URL mapping.
     * @param string $extension  Required file extension ('css' or 'js').
     * @return bool True when the file may be minified.
     */
    public static function is_allowed_source_file(string $local_path, string $extension): bool {
        $real = realpath($local_path);
        if ($real === false || !is_file($real)) {
            return false;
        }

        if (strtolower(pathinfo($real, PATHINFO_EXTENSION)) !== strtolower($extension)) {
            return false;
        }

        $roots = [realpath(ABSPATH)];
        $content_dir = defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : ABSPATH . 'wp-content';
        $content_real = realpath($content_dir);
        if ($content_real !== false) {
            $roots[] = $content_real;
        }

        $normalized = wp_normalize_path($real);
        foreach ($roots as $root) {
            if ($root !== false && strpos($normalized, wp_normalize_path($root) . '/') === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Store a minified file in cache.
     *
     * @param string $handle    The enqueue handle.
     * @param string $type      'css' or 'js'.
     * @param string $file_path Original file path (for hash computation).
     * @param string $content   Minified content to store.
     * @return array|false ['path' => ..., 'url' => ..., 'hash' => ...] or false on failure.
     */
    public static function store_cached_file(string $handle, string $type, string $file_path, string $content) {
        // Never store an empty result: a comment-only file minifies to
        // nothing, and serving a zero-byte script breaks the page.
        if (trim($content) === '') {
            return false;
        }

        // Defence in depth: never publish PHP source as a static asset, even
        // if a non-PHP path slipped past the source-file check (e.g. a .css
        // file that a host is configured to execute as PHP). The caller keeps
        // the original tag when this returns false.
        $scan_content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (strpos((string) $scan_content, '<?') !== false) {
            return false;
        }

        $hash = self::compute_hash($file_path, $type);
        $cached_path = self::get_cached_path($handle, $type, $hash);
        $dir = dirname($cached_path);

        if (!wp_mkdir_p($dir)) {
            return false;
        }

        // Write .htaccess to protect the cache directory (deny PHP execution, allow static assets).
        $base_dir = self::get_cache_dir();
        $htaccess = $base_dir . '.htaccess';
        if (!file_exists($htaccess)) {
            $rules  = "Options -Indexes\n";
            $rules .= "<FilesMatch \"\.php$\">\n";
            $rules .= "  deny from all\n";
            $rules .= "</FilesMatch>\n";
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            file_put_contents($htaccess, $rules);
        }

        // Atomic write: write to a unique temp file in the same directory,
        // verify it read-back, then rename it into place. No request can
        // observe a half-written file, and the temp name is never referenced
        // by any page so it cannot be fetched mid-write.
        $temp = $cached_path . '.' . uniqid('tmp', true) . '.tmp';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        if (file_put_contents($temp, $content, LOCK_EX) === false) {
            if (file_exists($temp)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
                unlink($temp);
            }
            return false;
        }
        clearstatcache();
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        if ((string) file_get_contents($temp) !== $content) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
            unlink($temp);
            return false;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
        if (!rename($temp, $cached_path)) {
            if (file_exists($temp)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
                unlink($temp);
            }
            return false;
        }

        return [
            'path' => $cached_path,
            'url'  => self::get_cached_url($handle, $type, $hash),
            'hash' => $hash,
        ];
    }

    /**
     * Purge all cached minification files.
     */
    public static function purge_all(): bool {
        $cache_dir = self::get_cache_dir();

        if (!is_dir($cache_dir)) {
            return true;
        }

        return self::delete_directory_contents($cache_dir);
    }

    /**
     * Purge expired cached files (older than TTL days).
     *
     * @param int $ttl_days Number of days after which files are considered expired.
     */
    public static function purge_expired(int $ttl_days = 30): int {
        $cache_dir = self::get_cache_dir();
        $deleted = 0;

        if (!is_dir($cache_dir)) {
            return $deleted;
        }

        $expiry_time = time() - ($ttl_days * DAY_IN_SECONDS);

        foreach (['css', 'js'] as $type) {
            $type_dir = $cache_dir . $type . '/';
            if (!is_dir($type_dir)) {
                continue;
            }

            // Crash-debris temp files are unreachable garbage at any age:
            // clean them on every pass, not only after the TTL.
            $temps = glob($type_dir . '*.tmp');
            if ($temps) {
                foreach ($temps as $temp) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
                    if (unlink($temp)) {
                        $deleted++;
                    }
                }
            }

            $files = glob($type_dir . '*.min.' . $type);
            if (!$files) {
                continue;
            }

            foreach ($files as $file) {
                if (filemtime($file) < $expiry_time) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
                    if (unlink($file)) {
                        $deleted++;
                    }
                }
            }
        }

        return $deleted;
    }

    /**
     * Get cache statistics.
     *
     * @return array ['total_files' => int, 'total_size' => int, 'css_files' => int, 'js_files' => int]
     */
    public static function get_cache_stats(): array {
        $stats = [
            'total_files' => 0,
            'total_size'  => 0,
            'css_files'   => 0,
            'js_files'    => 0,
            'css_size'    => 0,
            'js_size'     => 0,
        ];

        $cache_dir = self::get_cache_dir();

        if (!is_dir($cache_dir)) {
            return $stats;
        }

        foreach (['css', 'js'] as $type) {
            $type_dir = $cache_dir . $type . '/';
            if (!is_dir($type_dir)) {
                continue;
            }

            $files = glob($type_dir . '*.min.' . $type);
            if (!$files) {
                continue;
            }

            foreach ($files as $file) {
                $size = filesize($file);
                $stats['total_files']++;
                $stats['total_size'] += $size;
                $stats[$type . '_files']++;
                $stats[$type . '_size'] += $size;
            }
        }

        return $stats;
    }

    /**
     * Schedule the daily cache cleanup cron job.
     */
    public static function schedule_cleanup(): void {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time(), 'daily', self::CRON_HOOK);
        }
    }

    /**
     * Unschedule the daily cache cleanup cron job.
     */

    /**
     * Cron callback: purge expired files.
     */
    public static function cron_cleanup(): void {
        $settings = Metasync_Minification_Settings::get_settings();
        $ttl = (int) ($settings['cache_ttl_days'] ?? 30);
        self::purge_expired($ttl);
    }

    /**
     * Recursively delete contents of a directory (but keep the directory itself).
     */
    private static function delete_directory_contents(string $dir): bool {
        if (!is_dir($dir)) {
            return false;
        }

        try {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );

            $success = true;
            foreach ($items as $item) {
                if ($item->isDir()) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
                    $success = rmdir($item->getRealPath()) && $success;
                } else {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
                    $success = unlink($item->getRealPath()) && $success;
                }
            }

            return $success;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
