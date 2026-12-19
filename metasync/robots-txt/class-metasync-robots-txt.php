<?php

/**
 * Robots.txt Management Class
 *
 * @package     Search Atlas SEO
 * @copyright   Copyright (C) 2021-2025, Search Atlas Group - support@searchatlas.com
 * @since       2.5.6
 */

// If this file is called directly, abort.
if (!defined('WPINC')) {
    die;
}

class Metasync_Robots_Txt
{
    /**
     * Instance of this class
     *
     * @var Metasync_Robots_Txt
     */
    private static $instance = null;

    /**
     * What the most recent write_robots_file() call did.
     *
     * 'mode' reports where the content ended up: 'physical' for the real
     * file (including the unchanged short-circuit, which requires a readable
     * physical file), 'virtual' for option storage, null when nothing was
     * written (error paths).
     *
     * @var array{written: bool, unchanged: bool, backup_attempted: bool, backup_created: bool, mode: string|null}
     */
    private $last_write_outcome = array(
        'written'          => false,
        'unchanged'        => false,
        'backup_attempted' => false,
        'backup_created'   => false,
        'mode'             => null,
    );

    /**
     * Database instance
     *
     * @var Metasync_Robots_Txt_Database
     */
    private $database;

    /**
     * Robots.txt file path
     *
     * @var string
     */
    private $robots_file_path;

    /**
     * Get singleton instance
     */
    public static function get_instance()
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor
     */
    private function __construct()
    {
        $this->robots_file_path = ABSPATH . 'robots.txt';

        // Load database class
        require_once plugin_dir_path(__FILE__) . 'class-metasync-robots-txt-database.php';
        $this->database = Metasync_Robots_Txt_Database::get_instance();

        // Register hook to serve virtual robots.txt
        add_filter('robots_txt', array($this, 'serve_virtual_robots_txt'), 10, 2);
    }

    /**
     * Serve virtual robots.txt content via WordPress filter
     *
     * @param string $output The robots.txt output
     * @param bool $public Whether the site is public
     * @return string The robots.txt content
     */
    public function serve_virtual_robots_txt($output, $public)
    {
        // Only serve virtual content if the physical file doesn't rule the
        // request — or when this site doesn't own that file at all. On
        // multisite the shared physical robots.txt belongs to the main site
        // (see site_owns_physical_file()); when the web server still routes
        // a subsite's /robots.txt into WordPress — possible on per-host
        // (subdomain / domain-mapped) networks without a physical file —
        // the subsite's own virtual content must be served, never the
        // shared file's rules. On subdirectory networks /robots.txt always
        // resolves to the main site's output, so a subsite's virtual copy is
        // only decorative for crawlers there (see the editor notice).
        if (!file_exists($this->robots_file_path) || !$this->site_owns_physical_file()) {
            // Check if we have virtual content
            if ($this->database->is_virtual_mode()) {
                $virtual_content = $this->database->get_virtual_content();
                if (false !== $virtual_content) {
                    // A sitemap line MetaSync wrote during a previous generation
                    // can linger in stored content after the sitemap is
                    // disabled/deleted. Strip MetaSync's own sitemap URLs so we
                    // don't advertise a URL that no longer serves valid XML.
                    return $this->strip_disabled_sitemap_lines($virtual_content);
                }
            }
        }

        // Return default output (WordPress will handle it). Left untouched so
        // any sitemap line contributed by another provider's robots_txt filter
        // is preserved.
        return $output;
    }

    /**
     * Whether the current site owns the physical robots.txt file.
     *
     * On multisite, ABSPATH . 'robots.txt' is one file shared by every site
     * on the network: the web server serves that single file for all of
     * them, so a write from any site rewrites the crawl rules for all the
     * others, and the maintenance paths treated sibling subsite hosts as
     * leftovers from a domain migration and deleted their Sitemap lines.
     * Only the main site owns the physical file; subsites are confined to
     * their per-site virtual storage, which WordPress serves through the
     * robots_txt filter on per-host (subdomain / domain-mapped) networks.
     * This matches the established multisite scoping: Rank Math keeps its
     * editor virtual and per-site; Yoast restricts physical file editing
     * away from subsites; Squirrly never writes a physical file at all.
     *
     * @return bool True on single sites and on the main site of a network.
     */
    private function site_owns_physical_file()
    {
        return !is_multisite() || is_main_site();
    }

    /**
     * Whether the current site may edit the physical robots.txt file.
     *
     * Public read-only view of site_owns_physical_file() for the admin UI,
     * the MCP tools and the importer, so they can label a subsite's scope
     * honestly instead of implying writes land in the shared file.
     *
     * @return bool True on single sites and on the main site of a network.
     */
    public function current_site_owns_physical_file()
    {
        return $this->site_owns_physical_file();
    }

    /**
     * Whether a network-shared physical robots.txt rules this subsite's URL.
     *
     * True on a multisite subsite when the shared physical file exists: on
     * per-host (subdomain / domain-mapped) networks the web server serves
     * that file for the subsite's host before WordPress runs; on
     * subdirectory networks it serves it for the host root that governs
     * every site's URLs. Either way crawlers receive the main site's file,
     * which is what the editor's network-scope warning is about.
     *
     * @return bool
     */
    public function physical_file_shared_with_network()
    {
        return !$this->site_owns_physical_file() && is_file($this->robots_file_path);
    }

    /**
     * Whether this subsite's host has its own robots.txt URL.
     *
     * True on per-host (subdomain / domain-mapped) networks: the subsite's
     * scheme://host/robots.txt is a URL crawlers fetch and WordPress can
     * serve it this site's virtual content. False on subdirectory networks,
     * where every site shares the host root /robots.txt.
     *
     * @return bool
     */
    public function subsite_has_own_robots_url()
    {
        if (!is_multisite() || $this->site_owns_physical_file()) {
            return true;
        }
        return function_exists('is_subdomain_install') && is_subdomain_install();
    }

    /**
     * Remove MetaSync's own `Sitemap:` lines from robots.txt content when the
     * XML sitemap feature is disabled.
     *
     * Only MetaSync's own sitemap URLs (sitemap_index.xml, sitemapN.xml,
     * news-sitemap.xml, video-sitemap.xml) are removed, and only when the
     * feature gate is off. When the feature is enabled the content is returned
     * unchanged. This is applied solely to content MetaSync itself stored, so a
     * hand-added third-party Sitemap line is never touched.
     *
     * @param string $content robots.txt content.
     * @return string
     */
    private function strip_disabled_sitemap_lines($content)
    {
        if ('' === $content) {
            return $content;
        }

        $feature_on = $this->sitemap_feature_enabled();

        // A delete can leave the feature gate reading as enabled (news or
        // video still on), while the general family's documents and their
        // Sitemap lines are gone. The durable delete marker carries the
        // swept names — the tracking option the delete cleared cannot
        // enumerate them anymore — so the sweep below still runs and only
        // for files MetaSync itself owned.
        $deleted_names = array();
        if ($feature_on
            && class_exists('Metasync_Sitemap_Generator')
            && defined('Metasync_Sitemap_Generator::SPLIT_DELETED_OPTION')) {
            $marker = get_option(Metasync_Sitemap_Generator::SPLIT_DELETED_OPTION, false);
            if (is_array($marker) && isset($marker['robots_names']) && is_array($marker['robots_names'])) {
                foreach ($marker['robots_names'] as $deleted_name) {
                    if (is_string($deleted_name) && '' !== $deleted_name) {
                        $deleted_names[] = $deleted_name;
                    }
                }
            }
        }

        if ($feature_on && empty($deleted_names)) {
            return $content;
        }

        // Match a Sitemap line pointing at one of MetaSync's own sitemap files.
        // The pattern is anchored to this site's full home URL so only files
        // MetaSync itself publishes are matched; a hand-added third-party
        // Sitemap line (another host, or a different path on this host — or
        // a per-type-SHAPED name like my-custom-sitemap.xml) is left in
        // place, per the contract above. The split layout's per-type
        // document names are enumerated from the layout's own freshness
        // set rather than matched by shape, so only files MetaSync actually
        // built are swept.
        //
        // While the feature is ON, only the marker-activated path reaches
        // here, and that path must not shape-match at all: the delete's own
        // enumeration (index, news, video, and every swept name the marker
        // recorded) is complete, and the numeric chunk shapes could catch a
        // third-party sitemap.xml line that happens to live in the stored
        // content. The feature-off path keeps the shapes: with the feature
        // off there is no MetaSync sitemap at all, and those names are ours.
        $base = preg_quote(home_url('/'), '#');
        if ($feature_on) {
            $owned = [];
        } else {
            $owned = ['sitemap_index\.xml', 'sitemap\d*\.xml', 'news-sitemap\.xml', 'video-sitemap\.xml'];
        }
        $split_files = get_option('metasync_sitemap_split_files', []);
        if (is_array($split_files)) {
            foreach ($split_files as $split_name) {
                if (is_string($split_name) && '' !== $split_name) {
                    $owned[] = preg_quote($split_name, '#');
                }
            }
        }
        // The swept names always include the index (the delete records it),
        // so this path never needs a filename shape: every name it strips is
        // one the operator's delete verifiably owned. News and Video lines
        // are not part of a general delete and stay for their own
        // lifecycles.
        foreach ($deleted_names as $deleted_name) {
            $owned[] = preg_quote($deleted_name, '#');
        }
        $pattern = '#^[ \t]*Sitemap:[ \t]*' . $base . '(?:' . implode('|', array_unique($owned)) . ')[ \t]*\r?$#im';
        $filtered = preg_replace($pattern, '', $content);

        // Regex failure or nothing removed: return the original untouched.
        if (null === $filtered || $filtered === $content) {
            return $content;
        }

        // Collapse the blank line(s) left behind and normalise the trailing newline.
        $filtered = preg_replace("/\n{3,}/", "\n\n", $filtered);
        return rtrim($filtered) . "\n";
    }

    /**
     * Whether two sitemap hosts are the same site.
     *
     * Comparison is case-insensitive and ignores a single leading www so a
     * scheme or www change does not look like a domain migration.
     *
     * @param string $left
     * @param string $right
     * @return bool
     */
    private static function sitemap_hosts_match($left, $right)
    {
        $normalize = static function ($host) {
            $host = strtolower((string) $host);
            if (0 === strpos($host, 'www.')) {
                $host = substr($host, 4);
            }
            return $host;
        };

        return $normalize($left) === $normalize($right);
    }

    /**
     * Drop MetaSync Sitemap lines whose host is not the current site host.
     *
     * After a domain, scheme, or www change, robots.txt otherwise keeps pointing
     * crawlers at the previous host. Only MetaSync's own filenames are removed
     * (sitemap_index.xml, sitemapN.xml, news-sitemap.xml, video-sitemap.xml).
     * A bare sitemap.xml is left in place: that name is used by other SEO
     * plugins, including on a different host. Foreign paths, hand-added lines,
     * and MetaSync lines on the current host are kept. Scheme and a www prefix
     * are not part of the host comparison, so http vs https and www vs bare stay.
     *
     * On multisite this is skipped only for the network-shared physical file
     * (the main site's, see site_owns_physical_file()): that file can
     * legitimately list sibling sites' sitemaps, so a MetaSync filename on a
     * different host is not a migration leftover there. A subsite's own
     * virtual storage belongs to exactly one host, so stale foreign-host
     * lines are still cleaned there — as on single sites.
     *
     * @param string $content robots.txt content.
     * @return string Original content when nothing was removed.
     */
    private function strip_stale_host_sitemap_lines($content)
    {
        if ('' === $content || (is_multisite() && $this->site_owns_physical_file())) {
            return $content;
        }

        $home = wp_parse_url(home_url('/'));
        $current_host = is_array($home) && !empty($home['host']) ? $home['host'] : '';
        if ('' === $current_host) {
            return $content;
        }

        $lines = preg_split("/\r\n|\n|\r/", $content);
        if (!is_array($lines)) {
            return $content;
        }

        $removed = false;
        $kept = array();
        foreach ($lines as $line) {
            if (!preg_match('/^[ \t]*Sitemap:[ \t]*(\S+)/i', $line, $matches)) {
                $kept[] = $line;
                continue;
            }

            $url = $matches[1];
            $parts = wp_parse_url($url);
            $host = is_array($parts) && !empty($parts['host']) ? $parts['host'] : '';
            // Same host, including www vs bare and case differences. Also keep
            // lines we cannot parse a host from rather than dropping them.
            if ('' === $host || self::sitemap_hosts_match($host, $current_host)) {
                $kept[] = $line;
                continue;
            }

            $path = is_array($parts) && isset($parts['path']) ? $parts['path'] : '';
            $path = preg_replace('/[?#].*$/', '', $path);
            $basename = strtolower(basename((string) $path));
            // sitemap.xml is a common third-party filename (Yoast and others).
            // Only drop MetaSync's own index, numbered, news, and video files
            // when they still point at a previous host. Under the split
            // layout the per-type documents are enumerated from the
            // freshness set (and the delete marker's swept names) rather
            // than matched by shape, so a same-shaped third-party name is
            // still kept.
            $split_names = [];
            $split_files = get_option('metasync_sitemap_split_files', []);
            if (is_array($split_files)) {
                foreach ($split_files as $split_name) {
                    if (is_string($split_name) && '' !== $split_name) {
                        $split_names[] = strtolower($split_name);
                    }
                }
            }
            if (class_exists('Metasync_Sitemap_Generator')
                && defined('Metasync_Sitemap_Generator::SPLIT_DELETED_OPTION')) {
                $marker = get_option(Metasync_Sitemap_Generator::SPLIT_DELETED_OPTION, false);
                if (is_array($marker) && isset($marker['robots_names']) && is_array($marker['robots_names'])) {
                    foreach ($marker['robots_names'] as $deleted_name) {
                        if (is_string($deleted_name) && '' !== $deleted_name) {
                            $split_names[] = strtolower($deleted_name);
                        }
                    }
                }
            }
            $is_metasync_file = (
                'sitemap_index.xml' === $basename
                || 'news-sitemap.xml' === $basename
                || 'video-sitemap.xml' === $basename
                || (bool) preg_match('/^sitemap\d+\.xml$/', $basename)
                || in_array($basename, $split_names, true)
            );

            if (!$is_metasync_file) {
                $kept[] = $line;
                continue;
            }

            $removed = true;
        }

        if (!$removed) {
            return $content;
        }

        $filtered = implode("\n", $kept);
        $filtered = preg_replace("/\n{3,}/", "\n\n", $filtered);
        return rtrim($filtered) . "\n";
    }

    /**
     * Read robots.txt file
     *
     * @return string|WP_Error File contents or error
     */
    public function read_robots_file()
    {
        // The physical file is authoritative when it exists — virtual content
        // is the fallback for hosts where no physical file can be written.
        // Reading virtual first made a manually-created physical file invisible
        // to the editor UI and to the pre-write backup, so the next UI save
        // overwrote the manual file with stale virtual content while the
        // backup captured that same stale content instead of the real file.
        // On a multisite subsite the shared physical file belongs to the main
        // site (see site_owns_physical_file()), so it is never this site's
        // content: the read goes straight to this site's virtual storage.
        if ($this->site_owns_physical_file() && file_exists($this->robots_file_path)) {
            // Try WP_Filesystem first
            if (function_exists('WP_Filesystem')) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
                WP_Filesystem();
                global $wp_filesystem;

                if ($wp_filesystem && $wp_filesystem->exists($this->robots_file_path)) {
                    $content = $wp_filesystem->get_contents($this->robots_file_path);
                    if (false !== $content) {
                        return $content;
                    }
                }
            }

            // Fallback to native PHP file operations
            $content = @file_get_contents($this->robots_file_path);
            if (false !== $content) {
                return $content;
            }
            // Read of an existing file failed — fall through to virtual.
        }

        // No physical file (or it could not be read): serve virtual content.
        $virtual_content = $this->database->get_virtual_content();
        if (false !== $virtual_content) {
            return $virtual_content;
        }

        // Return default robots.txt content
        return $this->get_default_robots_content();
    }

    /**
     * Which storage the robots.txt read path is actually serving from.
     *
     * Mirrors the conditions the serving side applies, so the label cannot
     * claim a source the site is not serving:
     *
     * - 'physical': a robots.txt file exists AND is readable. An unreadable
     *   file (or a directory named robots.txt) is not 'physical', because
     *   read_robots_file() falls through to virtual/default for it.
     * - 'virtual': the virtual mode flag is on AND stored virtual content
     *   exists — the same pair of gates serve_virtual_robots_txt() and
     *   file_exists() require. Stored content without the flag (partial
     *   write or manual option surgery) is deliberately NOT labeled
     *   'virtual': /robots.txt serves the WordPress default in that state.
     * - 'default': neither of the above; reading falls back to the
     *   plugin-generated default content.
     *
     * Note the underlying read stays storage-first: read_robots_file()
     * returns stored virtual bytes even when the mode flag is off (a
     * recovery-friendly pre-existing behavior), so in that state callers
     * see stored content labeled 'default'. Tool callers additionally
     * surface 'none' on their does-not-exist branch, and 'provided' when
     * validation runs on explicit content; both live outside this
     * vocabulary.
     *
     * @return string 'physical', 'virtual' or 'default'.
     */
    public function get_content_source()
    {
        // The physical file only speaks for the main site of a network (see
        // site_owns_physical_file()); a shared file is not a subsite's source.
        if ($this->site_owns_physical_file() && is_file($this->robots_file_path) && is_readable($this->robots_file_path)) {
            return 'physical';
        }

        if ($this->database->is_virtual_mode() && false !== $this->database->get_virtual_content()) {
            return 'virtual';
        }

        return 'default';
    }

    /**
     * The robots.txt content MetaSync would serve for the storage it is on.
     *
     * read_robots_file() returns stored content verbatim, but the serving
     * filter (serve_virtual_robots_txt) applies strip_disabled_sitemap_lines()
     * to virtual content before it reaches crawlers, so a disabled XML
     * sitemap can make the served file show fewer lines than raw storage.
     * For the virtual branch — the only one served through the filter — this
     * wrapper applies the same strip, so for a virtual-mode site the return
     * value is byte-identical to what /robots.txt serves.
     *
     * Two documented caveats, both matching pre-existing read behavior:
     * 'default' is the plugin's generated fallback, which WordPress core's
     * own robots handler may render differently; and when virtual content is
     * stored but the mode flag is off, the storage-first read still returns
     * those bytes (get_content_source() explains why), labeled 'default'.
     *
     * @return string|WP_Error Served content, or error.
     */
    public function get_served_content()
    {
        $content = $this->read_robots_file();

        if (is_wp_error($content)) {
            return $content;
        }

        if ('virtual' === $this->get_content_source()) {
            return $this->strip_disabled_sitemap_lines($content);
        }

        return $content;
    }

    /**
     * Outcome of the most recent write_robots_file() call.
     *
     * 'unchanged' means the content already matched the physical file, so nothing
     * was written. 'backup_attempted' means there was previous content to back up;
     * 'backup_created' is true only when a new backup row was actually inserted
     * (false when the previous content was already the newest backup). 'mode' is
     * 'physical' or 'virtual' for a successful write (and 'physical' for the
     * unchanged short-circuit), null when the write failed.
     *
     * @return array{written: bool, unchanged: bool, backup_attempted: bool, backup_created: bool, mode: string|null}
     */
    public function get_last_write_outcome()
    {
        return $this->last_write_outcome;
    }

    /**
     * Write robots.txt file
     *
     * @param string $content Content to write
     * @return bool|WP_Error True on success, WP_Error on failure
     */
    public function write_robots_file($content)
    {
        $this->last_write_outcome = array(
            'written'          => false,
            'unchanged'        => false,
            'backup_attempted' => false,
            'backup_created'   => false,
            'mode'             => null,
        );

        // Read current content before saving
        $current_content = $this->read_robots_file();

        // Multisite subsites never touch the shared physical file (see
        // site_owns_physical_file()): the write goes straight to this site's
        // per-site virtual storage, mirroring the virtual fallback at the
        // bottom of this method. This is what keeps one subsite's save from
        // rewriting the crawl rules of every other site on the network.
        if (!$this->site_owns_physical_file()) {
            $stored_virtual = $this->database->get_virtual_content();

            // The unchanged short-circuit applies only when the virtual
            // storage is live. read_robots_file() falls back to the plugin
            // DEFAULT when nothing is stored (or the mode flag is off), and
            // treating that default as "already saved" would report success
            // without ever storing anything — a fresh subsite's sitemap
            // regeneration would then never materialise its content, on
            // every run, each reporting success.
            if (
                false !== $stored_virtual
                && $this->database->is_virtual_mode()
                && Metasync_Robots_Txt_Database::normalize_for_compare($stored_virtual) === Metasync_Robots_Txt_Database::normalize_for_compare($content)
            ) {
                $this->last_write_outcome['unchanged'] = true;
                $this->last_write_outcome['mode'] = 'virtual';
                return true;
            }

            // Only live virtual storage is worth a backup row. On a fresh
            // subsite read_robots_file() returns the plugin DEFAULT — content
            // that was never saved or served — and backing that up would put a
            // phantom snapshot into the restore history.
            $backup_content = (false !== $stored_virtual && '' !== trim((string) $stored_virtual)) ? $stored_virtual : null;

            $virtual_stored = $this->database->store_virtual_content($content);
            // update_option() returns false both on failure and when the new
            // value equals the stored one; storage that now holds this
            // content is a success either way (it also repairs a stored
            // copy whose mode flag was left off).
            if (
                $virtual_stored
                || Metasync_Robots_Txt_Database::normalize_for_compare((string) $this->database->get_virtual_content()) === Metasync_Robots_Txt_Database::normalize_for_compare($content)
            ) {
                $this->database->set_virtual_mode(true);
                // The mode flag is what turns the stored content on; if it
                // could not be set the save has not actually gone live.
                if (!$this->database->is_virtual_mode()) {
                    return new WP_Error('write_error', esc_html__('Could not enable the virtual robots.txt mode. Please try again.', 'metasync'));
                }
                $this->record_backup($backup_content);
                $this->last_write_outcome['written'] = true;
                $this->last_write_outcome['mode'] = 'virtual';
                return true;
            }

            return new WP_Error('write_error', esc_html__('Could not store the virtual robots.txt content. Please try again.', 'metasync'));
        }

        // If a readable physical file already holds this content (ignoring
        // line-ending and leading/trailing whitespace differences), return
        // success without rewriting the file or creating a duplicate backup.
        // Only the physical file counts: with virtual content alone the write
        // below must still run so it can materialise the real file.
        if (
            is_readable($this->robots_file_path)
            && !is_wp_error($current_content)
            && Metasync_Robots_Txt_Database::normalize_for_compare($current_content) === Metasync_Robots_Txt_Database::normalize_for_compare($content)
        ) {
            // A leftover virtual copy is stale once the physical file is authoritative.
            if ($this->database->is_virtual_mode()) {
                $this->database->clear_virtual_content();
            }
            $this->last_write_outcome['unchanged'] = true;
            $this->last_write_outcome['mode'] = 'physical';
            return true;
        }

        // The pre-write content a successful write will have replaced. Held
        // back until the write succeeds so a failed write leaves the backup
        // history untouched — the error is the outcome, not a phantom row
        // that suggests the save worked.
        $backup_content = (!is_wp_error($current_content) && !empty(trim($current_content))) ? $current_content : null;

        // Try WP_Filesystem first
        if (function_exists('WP_Filesystem')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            WP_Filesystem();
            global $wp_filesystem;

            if ($wp_filesystem) {
                $result = $wp_filesystem->put_contents(
                    $this->robots_file_path,
                    $content,
                    FS_CHMOD_FILE
                );

                if ($result) {
                    // Clear virtual mode if file was successfully written
                    $this->database->clear_virtual_content();
                    $this->record_backup($backup_content);
                    $this->last_write_outcome['written'] = true;
                    $this->last_write_outcome['mode'] = 'physical';
                    return true;
                }
            }
        }

        // Fallback to native PHP file operations
        $result = @file_put_contents($this->robots_file_path, $content);

        if (false !== $result) {
            // Set secure permissions: 0644 (rw-r--r--)
            // Owner can read/write, group and others can only read
            // This is the WordPress standard for files
            @chmod($this->robots_file_path, 0644); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- direct POSIX permission change; WP_Filesystem would prompt for FTP credentials on non-direct hosts
            // Clear virtual mode if file was successfully written
            $this->database->clear_virtual_content();
            $this->record_backup($backup_content);
            $this->last_write_outcome['written'] = true;
            $this->last_write_outcome['mode'] = 'physical';
            return true;
        }

        // Both write attempts failed. When a physical robots.txt exists it is
        // what the web server serves — the request never reaches WordPress,
        // so virtual content is never used while the file exists. Falling
        // back to virtual storage here would report success while crawlers
        // keep getting the old file, and the stale virtual copy would go live
        // if the physical file were ever removed. Virtual fallback is only
        // for hosts where no physical file exists at all.
        if (file_exists($this->robots_file_path)) {
            return new WP_Error('robots_read_only', esc_html__('robots.txt exists but is not writable. Change its permissions or edit it on the server.', 'metasync'));
        }

        // No physical file and the root cannot produce one - fallback to
        // virtual file storage.
        $virtual_stored = $this->database->store_virtual_content($content);
        if ($virtual_stored) {
            $this->database->set_virtual_mode(true);
            $this->record_backup($backup_content);
            // Return success but indicate it's virtual
            $this->last_write_outcome['written'] = true;
            $this->last_write_outcome['mode'] = 'virtual';
            return true;
        }

        return new WP_Error('write_error', esc_html__('Could not write to robots.txt file. Please check file permissions.', 'metasync'));
    }

    /**
     * Record a backup row for the content a successful write just replaced.
     *
     * Called only after a write (physical or virtual) has succeeded, so a
     * failed write cannot leave a backup row behind implying it worked.
     *
     * @param string|null $backup_content Previous content, or null when there
     *                                     was nothing worth backing up.
     * @return void
     */
    private function record_backup($backup_content)
    {
        if (null === $backup_content || '' === trim($backup_content)) {
            return;
        }

        $this->last_write_outcome['backup_attempted'] = true;
        $this->database->create_backup($backup_content);
        $this->last_write_outcome['backup_created'] = $this->database->last_backup_was_inserted();
    }

    /**
     * Validate robots.txt content
     *
     * @param string $content Content to validate
     * @return array Array of validation results
     */
    public function validate_content($content)
    {
        $warnings = array();
        $errors = array();

        // Normalize content for easier checking
        $normalized_content = preg_replace('/\s+/', ' ', strtolower($content));

        // Check for complete site disallow (blocking everything)
        if (preg_match('/user-agent:\s*\*.*?disallow:\s*\/(\s|$)/i', $normalized_content)) {
            // Check if it's ONLY blocking / without any other paths
            if (!preg_match('/disallow:\s*\/\w+/i', $content)) {
                $warnings[] = esc_html__('Warning: You are blocking all crawlers from your entire site (Disallow: /). This will prevent search engines from indexing your content.', 'metasync');
            }
        }

        // Check for wp-admin disallow without admin-ajax.php exception
        $has_wp_admin_disallow = preg_match('/Disallow:\s*\/wp-admin\/?$/im', $content);
        $has_admin_ajax_allow = preg_match('/Allow:\s*\/wp-admin\/admin-ajax\.php/i', $content);

        if ($has_wp_admin_disallow && !$has_admin_ajax_allow) {
            $warnings[] = esc_html__('Warning: Blocking /wp-admin/ without allowing /wp-admin/admin-ajax.php may interfere with AJAX functionality on your site.', 'metasync');
        }

        // Check for basic syntax errors
        $lines = explode("\n", $content);
        $user_agent_found = false;

        foreach ($lines as $line_num => $line) {
            $line = trim($line);

            // Skip empty lines and comments
            if (empty($line) || strpos($line, '#') === 0) {
                continue;
            }

            // Check for valid directives
            if (!preg_match('/^(User-agent|Disallow|Allow|Sitemap|Crawl-delay):/i', $line)) {
                $errors[] = sprintf(
                    /* translators: %d: line number in robots.txt. */
                    esc_html__('Line %d: Invalid directive. Valid directives are: User-agent, Disallow, Allow, Sitemap, Crawl-delay', 'metasync'),
                    $line_num + 1
                );
            }

            // Track if User-agent is present
            if (preg_match('/^User-agent:/i', $line)) {
                $user_agent_found = true;
            }
        }

        // Check if content has at least one User-agent
        if (!empty(trim($content)) && !$user_agent_found) {
            $errors[] = esc_html__('robots.txt must contain at least one User-agent directive.', 'metasync');
        }

        return array(
            'valid' => empty($errors),
            'warnings' => $warnings,
            'errors' => $errors
        );
    }

    /**
     * Get default robots.txt content
     *
     * @return string Default content
     */
    public function get_default_robots_content()
    {
        $site_url = get_site_url();

        $content = "User-agent: *\n" .
               "Disallow: /wp-admin/\n" .
               "Allow: /wp-admin/admin-ajax.php\n" .
               "Disallow: /wp-includes/";

        // Only advertise the MetaSync sitemap when its XML sitemap feature is
        // actually enabled/generated. When it is off the URL does not serve
        // valid XML (it 404s or returns an HTML page), so pointing crawlers at
        // it is wrong.
        //
        // Headless mode suppresses the line for the same reason from the other
        // side: the sitemap XML only ever exists on this WordPress backend, and
        // the public site is a separate frontend that serves its own
        // robots.txt. Advertising the backend URL there would send crawlers to
        // a host that is not the public site, so the line is dropped rather
        // than rewritten (a frontend URL would simply 404).
        if ($this->sitemap_feature_enabled() && !$this->headless_mode_active()) {
            $content .= "\n\nSitemap: {$site_url}/sitemap_index.xml";
        }

        return $content;
    }

    /**
     * Whether headless mode is switched on and usable.
     *
     * Kept behind class_exists() because this file is required directly by
     * several callers (the sitemap generator, the MCP tools) that do not
     * themselves load the headless configuration. A bare static call fatals in
     * that situation, and a robots.txt template is not worth a fatal error —
     * an unavailable class means "not headless", which is the behaviour every
     * install had before headless mode existed.
     *
     * @return bool
     */
    private function headless_mode_active()
    {
        return class_exists('Metasync_Headless_Config') && Metasync_Headless_Config::is_active();
    }

    /**
     * Whether the MetaSync XML sitemap feature is enabled/generated.
     *
     * The robots.txt `Sitemap:` line must only be advertised when the sitemap
     * URL it points at actually serves valid XML. Delegates to the single
     * sitemap-enabled gate, loaded on demand and called statically so no
     * sitemap generator is constructed (its constructor registers front-end
     * hooks).
     *
     * Fails open (returns true) only if the generator class is somehow
     * unavailable, preserving prior behaviour rather than silently dropping a
     * legitimate sitemap line.
     *
     * @return bool
     */
    private function sitemap_feature_enabled()
    {
        if (!class_exists('Metasync_Sitemap_Generator')) {
            $generator_file = plugin_dir_path(dirname(__FILE__)) . 'sitemap/class-metasync-sitemap-generator.php';
            if (file_exists($generator_file)) {
                require_once $generator_file;
            }
        }

        // Guards against a stale/partially-deployed sitemap generator class (e.g.
        // an older cached copy already loaded earlier in the request) that
        // predates is_feature_enabled(); PHPStan can't model that skew.
        // @phpstan-ignore-next-line function.alreadyNarrowedType
        if (method_exists('Metasync_Sitemap_Generator', 'is_feature_enabled')) {
            return (bool) Metasync_Sitemap_Generator::is_feature_enabled();
        }

        return true;
    }

    /**
     * Get backup history
     *
     * @param int $limit  Number of backups to retrieve
     * @param int $offset Number of backups to skip (for pagination)
     * @return array Array of backups
     */
    public function get_backup_history($limit = 10, $offset = 0)
    {
        return $this->database->get_backups($limit, $offset);
    }

    /**
     * Get the total number of stored backups
     *
     * @return int
     */
    public function get_backup_count()
    {
        return $this->database->count_backups();
    }

    /**
     * Restore from backup
     *
     * @param int $backup_id Backup ID
     * @return bool|WP_Error True on success, WP_Error on failure
     */
    public function restore_backup($backup_id)
    {
        $backup = $this->database->get_backup($backup_id);

        if (!$backup) {
            return new WP_Error('backup_not_found', esc_html__('Backup not found.', 'metasync'));
        }

        return $this->write_robots_file($backup['content']);
    }

    /**
     * Delete a backup
     *
     * @param int $backup_id Backup ID
     * @return bool True on success, false on failure
     */
    public function delete_backup($backup_id)
    {
        return $this->database->delete_backup($backup_id);
    }

    /**
     * Whether a physical robots.txt file is present, independent of
     * readability or virtual storage.
     *
     * Single source of truth for the file probe so tool responses never
     * re-derive ABSPATH . 'robots.txt' themselves. Note this can be true
     * while get_content_source() skips 'physical' (unreadable file), which
     * is exactly the signal callers need: the file is there but not being
     * served from.
     *
     * @return bool True when a physical robots.txt file is present.
     */
    public function has_physical_file()
    {
        return is_file($this->robots_file_path);
    }

    /**
     * Check if robots.txt file exists (physical or virtual)
     *
     * @return bool True if exists (physical or virtual), false otherwise
     */
    public function file_exists()
    {
        // Check physical file first — but only when this site owns it. On a
        // multisite subsite the shared file is the main site's, so only this
        // site's virtual content can answer "exists" for this site.
        if ($this->site_owns_physical_file() && file_exists($this->robots_file_path)) {
            return true;
        }
        
        // Check virtual content
        if ($this->database->is_virtual_mode()) {
            $virtual_content = $this->database->get_virtual_content();
            if (false !== $virtual_content) {
                return true;
            }
        }
        
        return false;
    }

    /**
     * Get file permissions
     *
     * @return string|bool File permissions or false
     */

    /**
     * Check if file is writable
     *
     * @return bool True if writable, false otherwise
     */
    public function is_writable()
    {
        // Subsites on multisite never write the shared physical file — their
        // edits land in per-site virtual storage (see site_owns_physical_file()),
        // which is always writable. Reporting the shared file's writability
        // here would make the editor readonly for exactly the sites whose
        // writes are supposed to go virtual.
        if (!$this->site_owns_physical_file()) {
            return true;
        }

        // If file exists, check if it's writable
        if (file_exists($this->robots_file_path)) {
            return wp_is_writable($this->robots_file_path);
        }

        // If file doesn't exist, check if parent directory is writable
        // If not writable, virtual mode will be used
        return wp_is_writable(ABSPATH);
    }

    /**
     * Check if virtual mode is active
     *
     * @return bool True if virtual mode is active
     */
    public function is_virtual_mode()
    {
        return $this->database->is_virtual_mode();
    }

    /**
     * Update or add sitemap URL in robots.txt
     *
     * @param string $sitemap_url The sitemap URL to add/update
     * @return array Result with 'success' boolean and 'action' string ('added', 'updated', 'unchanged', 'created', or 'error')
     */
    public function update_sitemap_url($sitemap_url)
    {
        // No filesystem writability pre-check here: write_robots_file() itself
        // falls back to virtual storage when the physical file cannot be
        // written, so gating on is_writable() blocked virtual-mode hosts —
        // the exact hosts the fallback exists for — from ever recording their
        // sitemap index line.

        // Check if file exists
        $file_exists = $this->file_exists();

        // Read current content
        $current_content = $this->read_robots_file();

        if (is_wp_error($current_content)) {
            // If error reading, use default content
            $current_content = $this->get_default_robots_content();
        }

        // Normalize the sitemap URL
        $sitemap_url = esc_url_raw($sitemap_url);
        $sitemap_line = "Sitemap: {$sitemap_url}";
        $pre_filter_content = $current_content;

        // Check if the sitemap URL is already correct and nothing else needs
        // rewriting. A missing file is still created, matching the previous
        // exact-match branch. Stale-host cleanup runs after this return.
        if (preg_match('/^Sitemap:\s*' . preg_quote($sitemap_url, '/') . '\s*$/im', $current_content)) {
            $filtered_for_presence = $this->strip_stale_host_sitemap_lines($current_content);
            $presence_unchanged = Metasync_Robots_Txt_Database::normalize_for_compare($filtered_for_presence)
                === Metasync_Robots_Txt_Database::normalize_for_compare($pre_filter_content);

            if ($presence_unchanged) {
                if (!$file_exists) {
                    $result = $this->write_robots_file($current_content);
                    if (is_wp_error($result)) {
                        return [
                            'success' => false,
                            'action' => 'error',
                            'message' => $result->get_error_message()
                        ];
                    }
                    return [
                        'success' => true,
                        'action' => 'created',
                        'message' => esc_html__('robots.txt file has been created with sitemap URL.', 'metasync')
                    ];
                }
                return [
                    'success' => true,
                    'action' => 'unchanged',
                    'message' => esc_html__('Sitemap URL already exists in robots.txt.', 'metasync')
                ];
            }

            // Stale hosts were removed. Continue with the filtered content so
            // the current index line is rewritten once, not duplicated.
            $current_content = $filtered_for_presence;
        } else {
            $current_content = $this->strip_stale_host_sitemap_lines($current_content);
        }

        // Manage only MetaSync's own sitemap index line. Every other Sitemap
        // line — news, video, or one added by hand or by another plugin — must
        // survive, matching the append-only contract of add_sitemap_url().
        // Replacing every Sitemap line here durably destroyed those lines on
        // term/delete-triggered regenerations, which skip the news/video
        // re-adds.
        $own_index_pattern = '#^[ \t]*Sitemap:[ \t]*' . preg_quote(home_url('/'), '#') . 'sitemap_index\.xml[ \t]*\r?$#im';
        $without_own = preg_replace($own_index_pattern, '', $current_content);

        if (null === $without_own) {
            // Regex failure: fall back to appending without removing anything.
            $without_own = $current_content;
        } else {
            // A current-host index line whose scheme or case differs from
            // home_url() survives the pattern above. Drop it too so the
            // canonical line appended below is the only index URL. Only the
            // exact home path (and port) counts: a subsite or custom path on
            // the same host (e.g. /shop/sitemap_index.xml) and a
            // different-port index line belong to someone else and are kept.
            $home = wp_parse_url(home_url('/'));
            $current_host = is_array($home) && !empty($home['host']) ? $home['host'] : '';
            $home_path = is_array($home) && !empty($home['path']) ? $home['path'] : '/';
            $own_index_path = strtolower('/' . ltrim($home_path, '/') . 'sitemap_index.xml');
            $home_port = is_array($home) && !empty($home['port']) ? (int) $home['port'] : 0;
            $lines = '' === $current_host ? false : preg_split("/\r\n|\n|\r/", $without_own);
            if (is_array($lines)) {
                $kept = array();
                foreach ($lines as $line) {
                    if (preg_match('/^[ \t]*Sitemap:[ \t]*(\S+)/i', $line, $matches)) {
                        $parts = wp_parse_url($matches[1]);
                        $host = is_array($parts) && !empty($parts['host']) ? $parts['host'] : '';
                        $path = is_array($parts) && isset($parts['path']) ? $parts['path'] : '';
                        $path = strtolower((string) preg_replace('/[?#].*$/', '', $path));
                        $port = is_array($parts) && !empty($parts['port']) ? (int) $parts['port'] : 0;
                        if ('' !== $host
                            && self::sitemap_hosts_match($host, $current_host)
                            && $port === $home_port
                            && $own_index_path === $path) {
                            continue;
                        }
                    }
                    $kept[] = $line;
                }
                $without_own = implode("\n", $kept);
            }
        }

        $action = ($without_own !== $current_content) ? 'updated' : 'added';

        // Clean up the blank lines left by removed lines, then append the
        // current index URL once at the end.
        $without_own = preg_replace("/\n{3,}/", "\n\n", $without_own);
        $new_content = rtrim($without_own) . "\n" . $sitemap_line . "\n";

        // Write the updated content
        $result = $this->write_robots_file($new_content);

        if (is_wp_error($result)) {
            return [
                'success' => false,
                'action' => 'error',
                'message' => $result->get_error_message()
            ];
        }

        $messages = [
            'added' => esc_html__('Sitemap URL has been added to robots.txt.', 'metasync'),
            'updated' => esc_html__('Sitemap URL has been updated in robots.txt.', 'metasync'),
            'created' => esc_html__('robots.txt file has been created with sitemap URL.', 'metasync'),
        ];

        return [
            'success' => true,
            'action' => $action,
            'message' => $messages[$action]
        ];
    }

    /**
     * Check if robots.txt contains the sitemap URL
     *
     * @param string $sitemap_url The sitemap URL to check for
     * @return bool True if the sitemap URL exists in robots.txt
     */
    public function has_sitemap_url($sitemap_url)
    {
        $content = $this->read_robots_file();
        
        if (is_wp_error($content)) {
            return false;
        }

        return (bool) preg_match('/^Sitemap:\s*' . preg_quote($sitemap_url, '/') . '\s*$/im', $content);
    }

    /**
     * Add a sitemap URL to robots.txt without replacing existing ones.
     *
     * @param string $sitemap_url The sitemap URL to add.
     * @return array Result with 'success' boolean and 'action' string ('added' or 'unchanged').
     */
    public function add_sitemap_url($sitemap_url)
    {
        $content = $this->read_robots_file();

        if (is_wp_error($content)) {
            return [
                'success' => false,
                'action'  => 'error',
                'message' => $content->get_error_message(),
            ];
        }

        $sitemap_url = esc_url_raw($sitemap_url);
        $original_content = $content;
        $content = $this->strip_stale_host_sitemap_lines($content);
        $content_unchanged = Metasync_Robots_Txt_Database::normalize_for_compare($content)
            === Metasync_Robots_Txt_Database::normalize_for_compare($original_content);

        // Check if the specific sitemap line already exists
        if (preg_match('/^Sitemap:\s*' . preg_quote($sitemap_url, '/') . '\s*$/im', $content)) {
            if ($content_unchanged) {
                return [
                    'success' => true,
                    'action'  => 'unchanged',
                    'message' => esc_html__('Sitemap URL already exists in robots.txt.', 'metasync'),
                ];
            }

            // URL is already present, but previous-host MetaSync lines were
            // removed. Write the filtered content without appending a duplicate.
            $result = $this->write_robots_file($content);

            if (is_wp_error($result)) {
                return [
                    'success' => false,
                    'action'  => 'error',
                    'message' => $result->get_error_message(),
                ];
            }

            return [
                'success' => true,
                'action'  => 'updated',
                'message' => esc_html__('Sitemap URL has been updated in robots.txt.', 'metasync'),
            ];
        }

        // Append the new Sitemap line
        $content = rtrim($content) . "\nSitemap: " . $sitemap_url;

        $result = $this->write_robots_file($content);

        if (is_wp_error($result)) {
            return [
                'success' => false,
                'action'  => 'error',
                'message' => $result->get_error_message(),
            ];
        }

        return [
            'success' => true,
            'action'  => 'added',
            'message' => esc_html__('Sitemap URL has been added to robots.txt.', 'metasync'),
        ];
    }

    /**
     * Remove a specific sitemap URL from robots.txt.
     *
     * @param string $sitemap_url The sitemap URL to remove.
     * @return array Result with 'success' boolean and 'action' string ('removed' or 'not_found').
     */
    public function remove_sitemap_url($sitemap_url)
    {
        $content = $this->read_robots_file();

        if (is_wp_error($content)) {
            return [
                'success' => false,
                'action'  => 'error',
                'message' => $content->get_error_message(),
            ];
        }

        $sitemap_url = esc_url_raw($sitemap_url);
        $pattern = '/^Sitemap:\s*' . preg_quote($sitemap_url, '/') . '\s*$/im';

        if (!preg_match($pattern, $content)) {
            return [
                'success' => true,
                'action'  => 'not_found',
                'message' => esc_html__('Sitemap URL not found in robots.txt.', 'metasync'),
            ];
        }

        $new_content = preg_replace($pattern, '', $content);
        // Clean up extra blank lines
        $new_content = preg_replace("/\n{3,}/", "\n\n", $new_content);
        $new_content = rtrim($new_content) . "\n";

        $result = $this->write_robots_file($new_content);

        if (is_wp_error($result)) {
            return [
                'success' => false,
                'action'  => 'error',
                'message' => $result->get_error_message(),
            ];
        }

        return [
            'success' => true,
            'action'  => 'removed',
            'message' => esc_html__('Sitemap URL has been removed from robots.txt.', 'metasync'),
        ];
    }

    /**
     * Add a reference to /llms.txt in robots.txt.
     *
     * robots.txt has no official directive for LLMs.txt, so the reference is
     * written as a comment (ignored by crawlers but visible to humans and
     * tools that scan robots.txt for related assets).
     *
     * @param string $llms_url Absolute URL to the LLMs.txt file.
     * @return array Result with 'success' and 'action' keys.
     */
    public function add_llms_txt_url($llms_url)
    {
        $content = $this->read_robots_file();

        if (is_wp_error($content)) {
            return [
                'success' => false,
                'action'  => 'error',
                'message' => $content->get_error_message(),
            ];
        }

        $llms_url = esc_url_raw($llms_url);
        $line = '# LLMs.txt: ' . $llms_url;

        if (false !== strpos($content, $line)) {
            return [
                'success' => true,
                'action'  => 'unchanged',
                'message' => esc_html__('LLMs.txt reference already exists in robots.txt.', 'metasync'),
            ];
        }

        $content = rtrim($content) . "\n" . $line . "\n";

        $result = $this->write_robots_file($content);

        if (is_wp_error($result)) {
            return [
                'success' => false,
                'action'  => 'error',
                'message' => $result->get_error_message(),
            ];
        }

        return [
            'success' => true,
            'action'  => 'added',
            'message' => esc_html__('LLMs.txt reference has been added to robots.txt.', 'metasync'),
        ];
    }

    /**
     * Remove a /llms.txt reference from robots.txt.
     *
     * @param string $llms_url Absolute URL of the LLMs.txt file to remove.
     * @return array Result with 'success' and 'action' keys.
     */
    public function remove_llms_txt_url($llms_url)
    {
        $content = $this->read_robots_file();

        if (is_wp_error($content)) {
            return [
                'success' => false,
                'action'  => 'error',
                'message' => $content->get_error_message(),
            ];
        }

        $llms_url = esc_url_raw($llms_url);
        $pattern = '/^#\s*LLMs\.txt:\s*' . preg_quote($llms_url, '/') . '\s*$/im';

        if (!preg_match($pattern, $content)) {
            return [
                'success' => true,
                'action'  => 'not_found',
                'message' => esc_html__('LLMs.txt reference not found in robots.txt.', 'metasync'),
            ];
        }

        $new_content = preg_replace($pattern, '', $content);
        $new_content = preg_replace("/\n{3,}/", "\n\n", $new_content);
        $new_content = rtrim($new_content) . "\n";

        $result = $this->write_robots_file($new_content);

        if (is_wp_error($result)) {
            return [
                'success' => false,
                'action'  => 'error',
                'message' => $result->get_error_message(),
            ];
        }

        return [
            'success' => true,
            'action'  => 'removed',
            'message' => esc_html__('LLMs.txt reference has been removed from robots.txt.', 'metasync'),
        ];
    }

    /**
     * Get the current sitemap URL from robots.txt
     *
     * @return string|false The sitemap URL or false if not found
     */

    /**
     * Render the admin page
     *
     * @param object $admin Admin class instance
     * @param string $current_content Current robots.txt content
     * @param array $backups Backup history
     * @param bool $file_exists Whether the file exists
     * @param bool $is_writable Whether the file is writable
     */
    public function render($admin, $current_content, $backups, $file_exists, $is_writable)
    {
        // Load the view template
        require_once plugin_dir_path(__FILE__) . 'views/admin-page.php';
    }
}
