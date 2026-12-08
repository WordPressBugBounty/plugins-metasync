<?php
// If this file is called directly, abort.
if (!defined('ABSPATH')) {
    exit;
}

/**
 * LLMs.txt generator.
 *
 * Serves virtual /llms.txt and /llms-full.txt routes via template_redirect,
 * caches output in transients, and invalidates the cache on post or
 * settings changes. Modeled after Metasync_Sitemap_Generator.
 *
 * On a headless install the same documents are also resolved for the headless
 * delivery surface (REST + WPGraphQL) through get_headless_document(): the
 * frontend owns the public domain, so every URL the document carries is
 * rehosted onto it there, and the classic WordPress-host routes serve the
 * rehosted links as well.
 *
 * @package    Metasync
 * @subpackage Metasync/llms-txt
 */
class Metasync_Llms_Txt_Generator
{
    const OPTION_KEY          = 'metasync_llms_txt_settings';
    const TRANSIENT_SHORT     = 'metasync_llms_txt';
    const TRANSIENT_FULL      = 'metasync_llms_full_txt';
    const CONFLICT_TRANSIENT  = 'metasync_llms_conflict';
    const CACHE_TTL           = 12 * HOUR_IN_SECONDS;

    /**
     * Initialise the generator and register hooks.
     */
    public function __construct()
    {
        add_action('template_redirect', array($this, 'serve_virtual_llms_txt'), 1);

        // Invalidate the cache whenever a post is saved, deleted, or trashed.
        // save_post is gated by post_type so unrelated CPTs do not bust the cache.
        // deleted_post / trashed_post stay unconditional — post_type cannot always
        // be reliably resolved after deletion.
        add_action('save_post', array($this, 'maybe_invalidate_cache'));
        add_action('deleted_post', array($this, 'invalidate_cache'));
        add_action('trashed_post', array($this, 'invalidate_cache'));

        // Invalidate when a noindex storage key is written directly. save_post
        // fires only on editor saves, but the MCP exclude tool, the MCP
        // post-meta tools and the bulk importers write post meta bare —
        // without this, a just-excluded post stays listed in a warm cached
        // document until the TTL expires while the sitemap drops it at once.
        // Mirrors the sitemap's bust_sitemap_on_meta_update() key set.
        add_action('added_post_meta',   array($this, 'invalidate_on_noindex_meta_update'), 10, 3);
        add_action('updated_post_meta', array($this, 'invalidate_on_noindex_meta_update'), 10, 3);
        add_action('deleted_post_meta', array($this, 'invalidate_on_noindex_meta_update'), 10, 3);

        // Invalidate when the settings are updated.
        add_action('update_option_' . self::OPTION_KEY, array($this, 'invalidate_cache'));
        add_action('add_option_' . self::OPTION_KEY, array($this, 'invalidate_cache'));

        // Sync robots.txt when the enabled setting changes.
        add_action('update_option_' . self::OPTION_KEY, array($this, 'on_settings_changed'), 10, 2);
        add_action('add_option_' . self::OPTION_KEY,    array($this, 'on_settings_changed'), 10, 2);

        // A headless settings change (flag, frontend domain, slash policy, path
        // prefixes) rewrites every URL a cached document carries. The shared
        // plugin option is watched the same way the sitemap generator watches
        // it: any write that changed the headless block drops both cached
        // documents, and the next read regenerates under the new settings.
        add_action('update_option_metasync_options', array($this, 'invalidate_on_headless_change'), 10, 2);
        add_action('add_option_metasync_options', array($this, 'invalidate_on_headless_add'), 10, 2);
    }

    /**
     * Serve the virtual /llms.txt or /llms-full.txt route.
     */
    public function serve_virtual_llms_txt()
    {
        if (is_admin()) {
            return;
        }

        $request_uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        $request_uri = strtok($request_uri, '?');
        $path = rtrim(wp_parse_url($request_uri, PHP_URL_PATH), '/');

        $is_short = ($path === '/llms.txt');
        $is_full  = ($path === '/llms-full.txt');

        if (!$is_short && !$is_full) {
            return;
        }

        // Let a physical file win if one exists.
        $filename = $is_full ? 'llms-full.txt' : 'llms.txt';
        if (file_exists(ABSPATH . $filename)) {
            return;
        }

        $settings = $this->get_settings();

        if (empty($settings['enabled'])) {
            return;
        }

        // Detect conflicts for admin notice purposes only — MetaSync always serves when enabled.
        $this->detect_plugin_conflict();

        if ($is_full && empty($settings['llms_full_enabled'])) {
            status_header(404);
            return;
        }

        $transient_key = $is_full ? self::TRANSIENT_FULL : self::TRANSIENT_SHORT;
        $content = get_transient($transient_key);

        if (false === $content || $content === '') {
            $content = $is_full ? $this->generate_full() : $this->generate();
            if ($content !== '') {
                set_transient($transient_key, $content, self::CACHE_TTL);
            }
        }

        // On a headless install this document is published on the WordPress
        // host too, and its URLs must name the public frontend like every
        // other URL the plugin emits. The sweep is inert on a classic install.
        $content = $this->rehost_document_urls($content);

        metasync_discard_buffered_output();
        status_header(200);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Robots-Tag: noindex');
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain-text llms.txt document served as text/plain; the generated markdown is the payload
        echo $content;
        exit;
    }

    /**
     * Build /llms.txt content.
     *
     * @return string
     */
    public function generate()
    {
        $settings = $this->get_settings();
        $site_name = get_bloginfo('name');
        $tagline = !empty($settings['custom_description'])
            ? $settings['custom_description']
            : get_bloginfo('description');

        $content  = '# ' . $site_name . "\n\n";
        if (!empty($tagline)) {
            $content .= '> ' . $tagline . "\n\n";
        }

        $posts = $this->query_posts($settings);

        // Group posts by post type for cleaner section headers.
        $grouped = [];
        foreach ($posts as $post) {
            $grouped[$post->post_type][] = $post;
        }

        $type_labels = [
            'page' => 'About',
            'post' => 'Blog',
        ];

        foreach ($grouped as $type => $items) {
            $label = isset($type_labels[$type]) ? $type_labels[$type] : ucfirst($type);
            $content .= '## ' . $label . "\n";
            foreach ($items as $post) {
                $desc = $this->resolve_description($post);
                $line = '- [' . wp_strip_all_tags($post->post_title) . '](' . $this->entry_url($post) . ')';
                if ($desc !== '') {
                    $line .= ': ' . $desc;
                }
                $content .= $line . "\n";
            }
            $content .= "\n";
        }

        if (!empty($settings['llms_full_enabled'])) {
            $content .= "## Optional\n";
            $content .= '- [llms-full.txt](' . $this->document_url('llms-full.txt') . '): Extended version with full content' . "\n";
        }

        return $content;
    }

    /**
     * Build /llms-full.txt content.
     *
     * @return string
     */
    public function generate_full()
    {
        if (!class_exists('Metasync_Html_To_Markdown')) {
            $converter_file = plugin_dir_path(dirname(__FILE__)) . 'includes/class-metasync-html-to-markdown.php';
            if (file_exists($converter_file)) {
                require_once $converter_file;
            }
        }

        $settings = $this->get_settings();
        $site_name = get_bloginfo('name');
        $tagline = !empty($settings['custom_description'])
            ? $settings['custom_description']
            : get_bloginfo('description');

        $content  = '# ' . $site_name . "\n\n";
        if (!empty($tagline)) {
            $content .= '> ' . $tagline . "\n\n";
        }

        $posts = $this->query_posts_full($settings);
        $max_bytes = 1048576; // 1 MB

        foreach ($posts as $post) {
            $entry = "\n---\n\n";
            if (class_exists('Metasync_Html_To_Markdown')) {
                $entry .= Metasync_Html_To_Markdown::convert_post($post->ID, [
                    'include_frontmatter'    => true,
                    'include_featured_image' => true,
                ]);
                $entry .= "\n";
            } else {
                $entry .= '# ' . $post->post_title . "\n\n";
                $entry .= wp_strip_all_tags($post->post_content) . "\n";
            }

            if (strlen($content) + strlen($entry) > $max_bytes) {
                break;
            }

            $content .= $entry;
        }

        return $content;
    }

    /**
     * The llms.txt document, resolved for headless delivery.
     *
     * The single resolution point both headless transports call: the REST
     * routes and the WPGraphQL root fields serve exactly what this returns,
     * so the two cannot drift, and it reuses the classic generator's settings,
     * transients and invalidation rather than keeping a second copy of any of
     * them.
     *
     * Fail closed like every other headless surface: an unconfigured install,
     * a disabled feature, a disabled full variant and an empty document all
     * answer null. A null is "no answer" — the frontend keeps whatever copy it
     * already has — never an empty llms.txt.
     *
     * @param bool $full True for llms-full.txt, false for llms.txt.
     * @return string|null The document, every URL on the frontend domain.
     */
    public function get_headless_document(bool $full = false)
    {
        // is_active(), not merely is_enabled(): without a frontend domain
        // there is nothing to rehost onto, and serving the document with
        // WordPress-host URLs in it is exactly what this surface must never
        // do. The sitemap delivery gates the same way.
        if (!class_exists('Metasync_Headless_Config') || !Metasync_Headless_Config::is_active()) {
            return null;
        }

        $settings = $this->get_settings();

        if (empty($settings['enabled'])) {
            return null;
        }

        // The full variant has its own switch, mirroring the 404 the classic
        // route answers when it is off. Read through isset() + cast rather
        // than empty(): a missing key and a stored falsy value mean the same
        // thing here, and this stays a runtime question rather than
        // something a static analyser can constant-fold into a claim about
        // the $full argument below.
        $full_enabled = isset($settings['llms_full_enabled']) && (bool) $settings['llms_full_enabled'];
        if ($full && !$full_enabled) {
            return null;
        }

        // The same transients the classic route uses, read the same way:
        // miss -> generate -> store. One cache, one invalidation story.
        $transient_key = $full ? self::TRANSIENT_FULL : self::TRANSIENT_SHORT;
        $content = get_transient($transient_key);

        if (false === $content || $content === '') {
            if ($full) {
                $content = $this->generate_full();
            } else {
                $content = $this->generate();
            }
            if ($content !== '') {
                set_transient($transient_key, $content, self::CACHE_TTL);
            }
        }

        if ($content === '') {
            return null;
        }

        return $this->rehost_document_urls($content);
    }

    /**
     * Move every URL in a document onto the frontend domain.
     *
     * Entry links are rehosted at generation time, where each link's post type
     * is known; this sweep covers everything else that can carry a
     * WordPress-host URL — content links and image URLs inside llms-full.txt,
     * a cached document generated before headless was configured — by
     * replacing the WordPress origins with the frontend origin and keeping
     * the path. Inert on a classic install and idempotent on an already
     * rehosted document.
     *
     * @param string $content Document content.
     * @return string Content with no WordPress-host URLs.
     */
    private function rehost_document_urls($content)
    {
        if (!class_exists('Metasync_Headless_Config') || !Metasync_Headless_Config::is_active()) {
            return $content;
        }

        $frontend = Metasync_Headless_Config::get_frontend_domain();
        if ($frontend === '') {
            return $content;
        }

        foreach ($this->wordpress_url_origins() as $origin) {
            $content = $this->swap_origin($content, $origin, $frontend);
        }

        return $content;
    }

    /**
     * Every origin spelling this install's own URLs can carry.
     *
     * home_url() and site_url() themselves, plus two variants real content
     * regularly holds: the same host under the opposite scheme (content
     * imported while the site ran http, or vice versa), and the
     * protocol-relative //host/ form. Degenerate values are refused rather
     * than trusted: on installs where WP_HOME is derived from $_SERVER, a
     * CLI context can hand back something like ":/", and an origin that is
     * not scheme://host would otherwise be swapped into every match in the
     * document — ":" alone rewrites every colon in it.
     *
     * Subdirectory installs also contribute each spelling with the site path
     * attached, so embedded links leave the install path behind, and the
     * list is returned longest-first so a path-carrying spelling is swept
     * before its bare-origin sibling.
     *
     * @return string[] Distinct origins, deduplicated, longest first.
     */
    private function wordpress_url_origins()
    {
        $raw = [home_url('/'), site_url('/')];

        $origins = [];
        foreach ($raw as $candidate) {
            $candidate = rtrim((string) $candidate, '/');

            if (strpos($candidate, '://') === false) {
                continue;
            }

            $parts = wp_parse_url($candidate);
            if (!is_array($parts) || empty($parts['host'])) {
                continue;
            }

            $scheme = isset($parts['scheme']) ? (string) $parts['scheme'] : 'https';
            if ($scheme !== 'http' && $scheme !== 'https') {
                $scheme = 'https';
            }

            $host = (string) $parts['host'];
            $port = !empty($parts['port']) ? ':' . (int) $parts['port'] : '';

            $spellings = [
                $scheme . '://' . $host . $port,
                // The opposite-scheme spelling of the same origin.
                ($scheme === 'https' ? 'http' : 'https') . '://' . $host . $port,
                // The protocol-relative spelling, swept together with its "//"
                // so an absolute https://host match cannot double-fire for it.
                '//' . $host . $port,
            ];

            // A subdirectory install reports the site path inside every URL
            // WordPress emits, and embedded links in the document carry it
            // too. Each spelling is therefore also swept with the install
            // path attached, so a swept link comes out under the same rule
            // the canonical URL builder applies to entry links.
            $path = isset($parts['path']) ? rtrim((string) $parts['path'], '/') : '';
            if ($path !== '') {
                foreach ($spellings as $spelling) {
                    $origins[$spelling . $path] = true;
                }
            }

            foreach ($spellings as $spelling) {
                $origins[$spelling] = true;
            }
        }

        $list = array_keys($origins);

        // Longest first: a spelling carrying the install path must be swept
        // before its bare-origin sibling consumes the shorter match.
        usort($list, static function ($a, $b) {
            return strlen($b) <=> strlen($a);
        });

        return $list;
    }

    /**
     * Replace one origin spelling with the frontend origin.
     *
     * Anchored: the origin is only replaced when what follows it cannot be
     * part of a longer host, so https://example.com does not match inside
     * https://example.community, and a frontend domain that happens to extend
     * the WordPress host leaves already-rehosted URLs alone (idempotence).
     * The match is case-insensitive (hosts and schemes are) and a portless
     * spelling never touches a URL on the same host with a port.
     *
     * @param string $content  Document content.
     * @param string $origin   One origin spelling: scheme://host[:port], or
     *                         the protocol-relative //host[:port] form.
     * @param string $frontend Frontend origin.
     * @return string
     */
    private function swap_origin($content, $origin, $frontend)
    {
        // The protocol-relative spelling must sit at a URL boundary: not
        // directly after the ":" of a scheme, and not inside another URL's
        // path (an archive link like .../2026//host must not be rewritten).
        $anchor = strpos($origin, '//') === 0 ? '(?<![\p{L}\p{N}.:-])' : '';

        // "_" is a host-continuation character too (not valid DNS, but used
        // in internal spellings), so it joins the lookahead class. ":" plus
        // a digit is a port, so a portless spelling leaves a ported URL
        // alone: "http://localhost" must not rewrite the frontend's own
        // "http://localhost:3000" into "...:3000:3000". Hosts and schemes
        // are case-insensitive, so the match is too.
        $tail = '(?![\p{L}\p{N}._-]|:\d)';

        $replaced = preg_replace('#' . $anchor . preg_quote($origin, '#') . $tail . '#ui', $frontend, $content);

        if (!is_string($replaced) && preg_match('/[^\x00-\x7F]/', $origin) !== 1) {
            // The /u flag rejects invalid UTF-8 content wholesale. A
            // byte-wise pass over an ASCII origin still sweeps it and leaves
            // the broken bytes exactly as they were, which beats serving
            // unswept backend URLs from a document with one bad byte.
            $replaced = preg_replace('#' . $anchor . preg_quote($origin, '#') . $tail . '#i', $frontend, $content);
        }

        return is_string($replaced) ? $replaced : $content;
    }

    /**
     * The public URL for one document entry.
     *
     * Under active headless the WordPress permalink is rehosted through the
     * shared URL builder with the entry's post type, so per-post-type path
     * prefixes and the trailing-slash policy apply exactly as they do to
     * canonicals and og:url. On a classic (or unconfigured) install the
     * permalink is emitted exactly as before, byte for byte.
     *
     * @param WP_Post $post
     * @return string
     */
    protected function entry_url($post)
    {
        $permalink = get_permalink($post);

        if (
            class_exists('Metasync_Headless_Config')
            && class_exists('Metasync_Headless_Url_Builder')
            && Metasync_Headless_Config::is_active()
        ) {
            // The builder takes mixed and answers '' for anything it cannot
            // rehost, so a permalink WordPress could not build falls back to
            // the raw value below, exactly as the classic path emitted it.
            $rehosted = Metasync_Headless_Url_Builder::from_wp_url($permalink, $post->post_type);
            if ($rehosted !== '') {
                return $rehosted;
            }
        }

        return $permalink;
    }

    /**
     * The URL one document names itself by.
     *
     * Deliberately not the shared URL builder: a slash policy of `add` would
     * rewrite the file-name route (/llms-full.txt/), and the builder exists to
     * rehost object addresses, not file names. Under active headless the
     * frontend serves the document, so the link names the frontend.
     *
     * @param string $filename llms.txt or llms-full.txt.
     * @return string
     */
    protected function document_url($filename)
    {
        if (class_exists('Metasync_Headless_Config') && Metasync_Headless_Config::is_active()) {
            $frontend = Metasync_Headless_Config::get_frontend_domain();
            if ($frontend !== '') {
                return rtrim($frontend, '/') . '/' . ltrim($filename, '/');
            }
        }

        return site_url('/' . ltrim($filename, '/'));
    }

    /**
     * Drop the cached documents when the headless settings change.
     *
     * A change to the flag, the frontend domain, the slash policy or the path
     * prefixes rewrites every URL a cached document carries. Leaving the cache
     * in place would keep serving the old host until the TTL lapses — in
     * either direction: backend URLs on a headless site, frontend URLs after
     * the mode is switched back off.
     *
     * @param mixed $old_value Previous whole plugin options.
     * @param mixed $new_value New whole plugin options.
     */
    public function invalidate_on_headless_change($old_value, $new_value)
    {
        $before = is_array($old_value) && isset($old_value['headless']) && is_array($old_value['headless'])
            ? $old_value['headless']
            : [];
        $after = is_array($new_value) && isset($new_value['headless']) && is_array($new_value['headless'])
            ? $new_value['headless']
            : [];

        if ($this->headless_settings_differ($before, $after)) {
            $this->invalidate_cache();

            // The config memo was populated from the pre-write value, so a
            // regeneration later in this request would build URLs for the old
            // host and cache them again. Mirrors the sitemap generator.
            if (class_exists('Metasync_Headless_Config')) {
                Metasync_Headless_Config::flush();
            }
        }
    }

    /**
     * The first write of the shared plugin options counts as a change too.
     *
     * @param string $option Option name.
     * @param mixed  $value  New whole plugin options.
     */
    public function invalidate_on_headless_add($option, $value)
    {
        $this->invalidate_on_headless_change([], $value);
    }

    /**
     * Did the headless block of the plugin options change?
     *
     * Compared through the config class's own normaliser, so a form that
     * rewrites the same values in a different key order, or stores '1' where
     * true was stored, is not a change. When the config class is missing (an
     * update window) the safe answer is "changed": dropping a cache is
     * recoverable, serving a document under the wrong host is not.
     *
     * @param array $before Previous headless settings.
     * @param array $after  New headless settings.
     * @return bool
     */
    private function headless_settings_differ($before, $after)
    {
        if (!class_exists('Metasync_Headless_Config')) {
            return true;
        }

        // Loose on purpose: the same configuration written by different forms
        // ('1' where true was stored, keys in another order) must compare as
        // unchanged, and loose array equality is exactly that comparison.
        return Metasync_Headless_Config::normalize($before) != Metasync_Headless_Config::normalize($after); // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- order-insensitive, coercion-intentional settings compare
    }

    /**
     * Sync the robots.txt LLMs.txt reference when settings are saved.
     *
     * Called on both update_option_ and add_option_ hooks. For add_option the
     * hook passes ($option, $value) but we only need the second argument, which
     * is the new value in both cases.
     *
     * @param mixed $old_value Previous option value (or option name for add_option).
     * @param mixed $new_value New option value.
     */
    public function on_settings_changed( $old_value, $new_value ) {
        $robots_file = plugin_dir_path(dirname(__FILE__)) . 'robots-txt/class-metasync-robots-txt.php';
        if (!class_exists('Metasync_Robots_Txt') && file_exists($robots_file)) {
            require_once $robots_file;
        }

        if (!class_exists('Metasync_Robots_Txt')) {
            return;
        }

        $robots   = Metasync_Robots_Txt::get_instance();
        $llms_url = site_url('/llms.txt');

        if (!empty($new_value['enabled'])) {
            $robots->add_llms_txt_url($llms_url);
        } else {
            $robots->remove_llms_txt_url($llms_url);
        }
    }

    /**
     * Invalidate the cache only when the saved post's type is in the
     * configured LLMs.txt post_types list.
     *
     * @param int $post_id
     */
    public function maybe_invalidate_cache($post_id)
    {
        $post = get_post($post_id);
        if (!$post) {
            return;
        }

        $saved = get_option(self::OPTION_KEY, []);
        $post_types = (is_array($saved) && !empty($saved['post_types']) && is_array($saved['post_types']))
            ? $saved['post_types']
            : ['page', 'post'];

        if (in_array($post->post_type, $post_types, true)) {
            $this->invalidate_cache();
        }
    }

    /**
     * Flush cached LLMs.txt content.
     */
    public function invalidate_cache()
    {
        delete_transient(self::TRANSIENT_SHORT);
        delete_transient(self::TRANSIENT_FULL);
    }

    /**
     * Drop the cached documents when either noindex storage key changes.
     *
     * Both keys decide whether a post belongs in the listing, and both are
     * routinely written without a surrounding save_post (the MCP exclude
     * tool, the MCP post-meta tools, the bulk importers), so the documents
     * must not wait out the cache TTL before reflecting the new
     * indexability. Key set mirrors the sitemap's
     * bust_sitemap_on_meta_update().
     *
     * @param int    $meta_id   Unused meta row id.
     * @param int    $object_id Post the meta belongs to.
     * @param string $meta_key  Meta key being written.
     * @return void
     */
    public function invalidate_on_noindex_meta_update($meta_id, $object_id, $meta_key)
    {
        if ($meta_key === '_metasync_robots_index' || $meta_key === 'metasync_common_robots') {
            $this->invalidate_cache();
        }
    }

    /**
     * Fetch posts that should appear in the listing.
     *
     * Protected so a test double can substitute the query without depending
     * on the ambient WP_Query stub.
     *
     * @param array $settings
     * @return WP_Post[]
     */
    protected function query_posts($settings)
    {
        $post_types = !empty($settings['post_types']) && is_array($settings['post_types'])
            ? $settings['post_types']
            : ['page', 'post'];

        $max_posts = isset($settings['max_posts']) ? (int) $settings['max_posts'] : 50;
        if ($max_posts < 1) {
            $max_posts = 50;
        }
        if ($max_posts > 500) {
            $max_posts = 500;
        }

        $excluded = !empty($settings['excluded_ids']) && is_array($settings['excluded_ids'])
            ? array_map('absint', $settings['excluded_ids'])
            : [];

        $args = [
            'post_type'      => $post_types,
            'post_status'    => 'publish',
            // A password-protected post is published but not publicly
            // readable; it must never appear in an anonymously readable
            // document, in the listing or in the full markdown variant.
            'has_password'   => false,
            'posts_per_page' => $max_posts,
            'orderby'        => 'modified',
            'order'          => 'DESC',
            'no_found_rows'  => true,
            // A post noindexed through EITHER storage form must stay out:
            // _metasync_robots_index ('noindex', SEO sidebar / MCP exclude
            // tool) and the serialized metasync_common_robots array carrying
            // 'noindex' => 'noindex' (classic robots meta box). The frontend
            // robots resolver and the sitemap noindex lookup honor both, so
            // the listing cannot be the odd one out — a noindex URL in
            // llms.txt advertises a page that declares itself unindexable.
            // Top-level clauses AND together; WP_Meta_Query wraps LIKE values
            // in %...% after esc_like().
            'meta_query'     => [
                [
                    'relation' => 'OR',
                    [
                        'key'     => '_metasync_robots_index',
                        'compare' => 'NOT EXISTS',
                    ],
                    [
                        'key'     => '_metasync_robots_index',
                        'value'   => 'noindex',
                        'compare' => '!=',
                    ],
                ],
                [
                    'relation' => 'OR',
                    [
                        'key'     => 'metasync_common_robots',
                        'compare' => 'NOT EXISTS',
                    ],
                    [
                        'key'     => 'metasync_common_robots',
                        'value'   => '"noindex";s:7:"noindex"',
                        'compare' => 'NOT LIKE',
                    ],
                ],
            ],
        ];

        if (!empty($excluded)) {
            $args['post__not_in'] = $excluded;
        }

        $query = new WP_Query($args);
        return $query->posts ?: [];
    }

    /**
     * Fetch posts for /llms-full.txt (uses the separate max_posts_full limit).
     *
     * @param array $settings
     * @return WP_Post[]
     */
    protected function query_posts_full($settings)
    {
        $override = $settings;
        $max = isset($settings['max_posts_full']) ? (int) $settings['max_posts_full'] : 25;
        if ($max < 1) {
            $max = 25;
        }
        if ($max > 500) {
            $max = 500;
        }
        $override['max_posts'] = $max;
        return $this->query_posts($override);
    }

    /**
     * Resolve the description for a post using the documented priority:
     *   _metasync_seo_desc → _metasync_otto_description → manual excerpt → auto excerpt.
     *
     * Protected for the same reason as query_posts(): a test double can
     * substitute the storage reads.
     *
     * @param WP_Post $post
     * @return string
     */
    protected function resolve_description($post)
    {
        $desc = get_post_meta($post->ID, '_metasync_seo_desc', true);
        if (!empty($desc)) {
            return $this->sanitize_description($desc);
        }

        $desc = get_post_meta($post->ID, '_metasync_otto_description', true);
        if (!empty($desc)) {
            return $this->sanitize_description($desc);
        }

        if (!empty($post->post_excerpt)) {
            return $this->sanitize_description($post->post_excerpt);
        }

        $auto = wp_trim_words(wp_strip_all_tags(strip_shortcodes($post->post_content)), 20, '…');
        return $this->sanitize_description($auto);
    }

    /**
     * Collapse whitespace and normalise a description string for markdown output.
     *
     * @param string $desc
     * @return string
     */
    private function sanitize_description($desc)
    {
        $desc = wp_strip_all_tags((string) $desc);
        $desc = preg_replace('/\s+/', ' ', $desc);
        return trim($desc);
    }

    /**
     * Get plugin settings with defaults merged.
     *
     * @return array
     */
    public function get_settings()
    {
        $defaults = [
            'enabled'            => false,
            'post_types'         => ['page', 'post'],
            'max_posts'          => 50,
            'max_posts_full'     => 25,
            'excluded_ids'       => [],
            'custom_description' => '',
            'llms_full_enabled'  => false,
        ];

        $saved = get_option(self::OPTION_KEY, []);
        if (!is_array($saved)) {
            $saved = [];
        }

        return array_merge($defaults, $saved);
    }

    /**
     * Detect whether another SEO plugin already handles /llms.txt.
     *
     * Caches the result in a short-lived transient so admin notices can
     * reflect the current state without re-checking on every request.
     *
     * @return bool
     */
    public function detect_plugin_conflict()
    {
        $conflict = false;

        // Yoast SEO.
        if (class_exists('WPSEO_Options')) {
            $wpseo = get_option('wpseo');
            if (is_array($wpseo) && !empty($wpseo['enable_llms_txt'])) {
                $conflict = true;
            }
        }

        // Rank Math.
        if (!$conflict && class_exists('RankMath')) {
            $rank_math_modules = get_option('rank_math_modules', []);
            if (is_array($rank_math_modules) && in_array('llms-txt', $rank_math_modules, true)) {
                $conflict = true;
            }
            if (!$conflict) {
                $rank_math_general = get_option('rank-math-options-general');
                if (is_array($rank_math_general) && !empty($rank_math_general['llms_txt_enable'])) {
                    $conflict = true;
                }
            }
        }

        // All in One SEO.
        if (!$conflict && function_exists('aioseo')) {
            try {
                $aioseo = aioseo();
                if (isset($aioseo->options) && isset($aioseo->options->searchAppearance)
                    && isset($aioseo->options->searchAppearance->global)
                    && isset($aioseo->options->searchAppearance->global->llmsEnabled)
                    && $aioseo->options->searchAppearance->global->llmsEnabled) {
                    $conflict = true;
                }
            } catch (\Throwable $e) {
                // Ignore – AIOSEO API changed or not fully loaded.
            }

            if (!$conflict) {
                $aioseo_raw = get_option('aioseo_options');
                $aioseo_options = is_string($aioseo_raw) ? json_decode($aioseo_raw, true) : $aioseo_raw;
                if (is_array($aioseo_options)
                    && !empty($aioseo_options['searchAppearance']['global']['llmsEnabled'])) {
                    $conflict = true;
                }
            }
        }

        if ($conflict) {
            set_transient(self::CONFLICT_TRANSIENT, true, HOUR_IN_SECONDS);
        } else {
            delete_transient(self::CONFLICT_TRANSIENT);
        }

        return $conflict;
    }
}
