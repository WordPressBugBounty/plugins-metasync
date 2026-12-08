<?php
// If this file is called directly, abort.
if (!defined('ABSPATH')) {
	exit;
}

/**
 * The sitemap generator functionality of the plugin.
 *
 * @link       https://searchatlas.com
 * @since      1.0.0
 *
 * @package    Metasync
 * @subpackage Metasync/sitemap
 */

/**
 * The sitemap generator class.
 *
 * Handles XML sitemap generation and management.
 *
 * @package    Metasync
 * @subpackage Metasync/sitemap
 * @author     Engineering Team <support@searchatlas.com>
 */
class Metasync_Sitemap_Generator
{
    /**
     * Prefetched primary-category meta map for the current chunk.
     *
     * Populated by collect_all_urls() only on sites whose permalink structure
     * contains %category%. The map is keyed by `post_id` => [meta_key => value]
     * and holds the three primary-category keys (_metasync_primary_category,
     * _yoast_wpseo_primary_category, rank_math_primary_category).
     *
     * Metasync_Seo_Output::filter_post_link_category_primary() reads this map
     * before falling back to get_post_meta(), so that disabling the WP_Query
     * post-meta cache prime (update_post_meta_cache => false) does not regress
     * primary-category permalink resolution with per-post queries.
     *
     * @var array
     */
    public static $primary_category_prefetch = [];

    /**
     * The sitemap index file path
     *
     * @var string
     */
    private $sitemap_index_path;

    /**
     * The sitemap index URL
     *
     * @var string
     */
    private $sitemap_index_url;

    /**
     * Maximum URLs per sitemap file
     *
     * @var int
     */
    private $urls_per_sitemap = 5000;

    /**
     * Whether this instance has already busted sitemap transients.
     *
     * Request-local, not static: a later generator in the same PHP process
     * (imports, CLI, cron) must still be able to clear.
     *
     * @var bool
     */
    private $cache_already_busted = false;

    /**
     * When true, virtual sitemap writes go to staging keys until a successful
     * rebuild is swapped in. Live transients stay readable in the meantime.
     *
     * @var bool
     */
    private $staging_virtual_writes = false;

    /**
     * Staging filenames written during the current rebuild.
     *
     * @var string[]
     */
    private $staged_sitemap_filenames = array();

    /**
     * Whether the current staged rebuild was committed.
     *
     * @var bool
     */
    private $staging_commit_succeeded = false;

    /**
     * Option name of the rebuild lock held by this request, if any.
     *
     * @var string|null
     */
    private $active_rebuild_lock = null;

    /**
     * Whether the shutdown lock-release callback is registered.
     *
     * @var bool
     */
    private $rebuild_lock_shutdown_registered = false;

    /**
     * Transient holding the collected URL list as data, for callers that need
     * the entries rather than the XML.
     *
     * @var string
     */
    const ENTRIES_TRANSIENT = 'metasync_sitemap_entries';

    /**
     * Short-lived flag marking that a request is already rebuilding the entry
     * list, so a burst of cache misses does not start a whole-catalog crawl
     * each.
     *
     * @var string
     */
    const ENTRIES_LOCK_TRANSIENT = 'metasync_sitemap_entries_lock';

    /**
     * Option set when the operator deletes the general sitemap, so a later
     * cache miss does not resurrect it as data. The field contract says the
     * entry list "goes wherever the general XML goes"; without this marker a
     * delete would be undone by the next read's deferred rebuild. Cleared by
     * every legitimate store, so a real generation is what brings the data
     * back.
     *
     * @var string
     */
    const ENTRIES_DELETED_OPTION = 'metasync_sitemap_entries_deleted';

    /**
     * Monotonic counter bumped by every invalidation (a save, a settings
     * change, a delete). A deferred rebuild captures it before its crawl and
     * re-checks it before storing, so a collection that started before a
     * change can never become the stored truth after it.
     *
     * @var string
     */
    const ENTRIES_GENERATION_OPTION = 'metasync_sitemap_entries_generation';

    /**
     * Last terminal outcome of the deferred entry-list rebuild, recorded when
     * a rebuild the surface was counting on failed (exception, empty
     * collection, refused sources, failed write). Read by the XML sitemap
     * admin page; cleared by the next successful rebuild.
     *
     * @var string
     */
    const ENTRIES_REBUILD_STATUS_OPTION = 'metasync_sitemap_entries_rebuild_status';

    /**
     * Cron event that rebuilds the entry list off the request path. The
     * collect is a whole-catalog crawl with per-post cache cleaning; running
     * it inside a page's GraphQL query puts a duration-unbounded job on an
     * endpoint with no auth gate, where a fatal takes the whole content query
     * down and, because nothing was stored, the next request repeats it.
     *
     * @var string
     */
    const ENTRIES_REBUILD_EVENT = 'metasync_sitemap_entries_rebuild';

    /**
     * Option holding the reason the last generation was abandoned, for the
     * admin notice. Absent once a generation succeeds.
     *
     * @var string
     */
    const FAILURE_NOTICE_OPTION = 'metasync_sitemap_generation_failure';

    /**
     * How many URLs each source offered to the headless URL builder during the
     * last collection, and how many it refused. Keyed `post:<post_type>` and
     * `term:<taxonomy>`.
     *
     * Counted per post type and per taxonomy rather than as one total, because
     * the sources fail independently. Under the plain permalink structure
     * WordPress gives pages a real path but posts only `?p=123`, which the
     * builder refuses — so a site with both would convert every page, fail
     * every post, and a combined tally would call that a success while the
     * entire blog quietly disappeared from the sitemap.
     *
     * The homepage is not counted. from_path('/') cannot fail while headless is
     * active, so including it would guarantee at least one conversion and make
     * a whole-sitemap check unable to fail.
     *
     * @var array<string,array<string,int>>
     */
    private $conversion_tally = array();

    /**
     * Initialize the class and set its properties.
     */
    public function __construct()
    {
        $this->sitemap_index_path = ABSPATH . 'sitemap_index.xml';
        $this->sitemap_index_url = home_url('/sitemap_index.xml');

        // MetaSync must only take over the sitemap URLs (/sitemap*.xml)
        // when its own sitemap feature is actually in use. When it is not, the
        // URLs are left untouched so a third-party provider (RankMath, Yoast,
        // AIOSEO, or WordPress core) can serve them. Previously the interception
        // below was registered unconditionally on every front-end request, which
        // silently shadowed another sitemap plugin, could not be turned off from
        // the UI, and even regenerated our sitemap on access after a delete.
        // Under active headless the backend must not serve a core-owned
        // sitemap at all. The per-entry rehost cannot exclude an entry
        // (core appends each filtered value into its URL list verbatim),
        // so a URL the builder refuses would ship an empty <loc> instead
        // of being dropped — and the public frontend serves its own
        // sitemap from the GraphQL data surface. Registered regardless of
        // our own sitemap feature, like the headless mode itself.
        add_filter('wp_sitemaps_enabled', array($this, 'core_sitemaps_off_under_headless'));

        if ($this->is_sitemap_enabled()) {
            // Disable WordPress core sitemap so we don't serve duplicate sitemaps
            // to search engines.
            add_filter('wp_sitemaps_enabled', '__return_false', 10);
            if (!get_option('metasync_disable_wp_sitemap', false)) {
                update_option('metasync_disable_wp_sitemap', true);
            }

            // Register hook to serve virtual sitemap files.
            add_action('template_redirect', array($this, 'serve_virtual_sitemap'), 1);

            // Route sitemap URLs through WordPress rewrites so requests always reach PHP,
            // even on nginx setups that 403 direct .xml access.
            static $rewrite_hooks_registered = false;
            if (!$rewrite_hooks_registered) {
                $rewrite_hooks_registered = true;
                add_filter('query_vars', array($this, 'add_sitemap_query_var'));
                add_filter('option_rewrite_rules', array($this, 'inject_rewrite_rules'));
                add_filter('sanitize_option_rewrite_rules', array($this, 'strip_dynamic_rewrite_rules'));
                add_filter('redirect_canonical', array($this, 'disable_canonical_redirect_for_sitemaps'));
            }

            // Reconcile stray physical sitemap files on any request that runs
            // PHP, not just one that reaches our sitemap route.
            //
            // WordPress' own rewrite block ends with
            // `RewriteCond %{REQUEST_FILENAME} !-f`, so on Apache a physical
            // news-sitemap.xml at ABSPATH is served statically and index.php
            // is never loaded — serve_virtual_sitemap() and the absorption in
            // get_sitemap_document() are both unreachable for exactly the
            // request that needs them. Sweeping from `init` closes that window:
            // any page view on the site absorbs the file, so the next crawler
            // fetch gets the live document.
            static $absorb_hook_registered = false;
            if (!$absorb_hook_registered) {
                $absorb_hook_registered = true;
                add_action('init', array($this, 'absorb_stray_physical_sitemaps'), 20);
            }
        }

        $this->register_cache_bust_hooks();
        $this->register_robots_sync_hooks();
    }

    /**
     * Whether MetaSync should own the XML sitemap URLs (/sitemap*.xml).
     *
     * Instance wrapper around {@see is_feature_enabled()}; kept so existing
     * callers (and tests) that hold a generator instance are unchanged.
     *
     * @return bool
     */
    public function is_sitemap_enabled()
    {
        return self::is_feature_enabled();
    }

    /**
     * Side-effect-free, static form of the sitemap-feature gate.
     *
     * MetaSync only intercepts and serves the sitemap URLs when its own sitemap
     * feature is actually in use. When it is not, the URLs are left untouched so
     * a third-party provider (RankMath, Yoast, AIOSEO, or WordPress core) can
     * serve them — this prevents MetaSync from silently shadowing another
     * sitemap plugin.
     *
     * This is exposed as a static so callers outside the generator — notably the
     * robots.txt manager, which must not advertise a `Sitemap:` line when the
     * feature is off — can consult the exact same gate without constructing a
     * generator (whose constructor registers front-end hooks and would
     * re-register them). Single source of truth.
     *
     * Resolution order:
     *   1. Explicit `metasync_sitemap_enabled` option when set to a real boolean.
     *      Store it as the string '1' or '0' — never boolean false, which
     *      WordPress persists as an empty string and which we (correctly) read
     *      back as "not configured". An unset option or empty string falls
     *      through to auto-detect.
     *   2. Auto-detect: the general sitemap is tracked, auto-update is on, or the
     *      news/video sitemaps are enabled.
     * The result is passed through the `metasync_sitemap_enabled` filter so a
     * host or site owner can force it on or off in code.
     *
     * @return bool
     */
    public static function is_feature_enabled()
    {
        // Only a value that parses to a real boolean counts as an explicit
        // choice; unset, '' or unparseable values fall through to auto-detect
        // (so garbage never silently forces the feature off).
        $explicit = get_option('metasync_sitemap_enabled', null);
        $explicit = (null === $explicit || '' === $explicit)
            ? null
            : filter_var($explicit, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if (null !== $explicit) {
            $enabled = $explicit;
        } else {
            // Auto-detect: is any MetaSync sitemap feature actually in use?
            $news_settings  = get_option('metasync_news_sitemap_settings', []);
            $video_settings = get_option('metasync_video_sitemap_settings', []);

            $enabled = (bool) get_option('metasync_sitemap_auto_update', false)
                || !empty(get_option('metasync_sitemap_files', []))
                || (is_array($news_settings) && !empty($news_settings['enabled']))
                || (is_array($video_settings) && !empty($video_settings['enabled']))
                || self::sitemap_index_exists();
        }

        /**
         * Filter whether MetaSync manages the XML sitemap URLs.
         *
         * Return false to hand /sitemap*.xml back to another sitemap provider
         * (e.g. RankMath, Yoast, AIOSEO, or WordPress core) while keeping the
         * rest of MetaSync active.
         *
         * @param bool $enabled Whether MetaSync currently owns the sitemap URLs.
         */
        return (bool) apply_filters('metasync_sitemap_enabled', $enabled);
    }

    /**
     * Static, side-effect-free check for the general sitemap index, mirroring
     * the instance {@see sitemap_exists()} without touching $this so it can be
     * used by {@see is_feature_enabled()} from a static context.
     *
     * @return bool
     */
    private static function sitemap_index_exists()
    {
        // Virtual content is the primary storage path (transient).
        if (false !== get_transient('metasync_vsm_' . md5('sitemap_index.xml'))) {
            return true;
        }

        // Legacy option storage (pre-transient installs), read-only — no migration
        // side effects here.
        $legacy_virtual = get_option('metasync_sitemap_virtual', []);
        if (is_array($legacy_virtual) && isset($legacy_virtual['sitemap_index.xml'])) {
            return true;
        }

        // Tracked sitemap files option (survives transient eviction).
        if (!empty(get_option('metasync_sitemap_files', []))) {
            return true;
        }

        // Legacy physical file for installs that haven't migrated yet.
        return file_exists(ABSPATH . 'sitemap_index.xml');
    }

    /**
     * Register `metasync_sitemap` as a public WordPress query var.
     *
     * @param array $vars Registered query vars.
     * @return array
     */
    public function add_sitemap_query_var($vars)
    {
        $vars[] = 'metasync_sitemap';
        return $vars;
    }

    /**
     * Dynamically inject sitemap rewrite rules at the top of the rules array so
     * they take effect without requiring a manual flush_rewrite_rules() call
     * (mirrors Yoast's class-yoast-dynamic-rewrites.php pattern).
     *
     * @param mixed $rules Existing rewrite rules array (or empty value before flush).
     * @return array
     */
    public function inject_rewrite_rules($rules)
    {
        // CRITICAL: never inject into an empty/non-array rules value.
        //
        // WordPress self-heals broken routing in WP_Rewrite::wp_rewrite_rules():
        // "if ( empty( get_option('rewrite_rules') ) ) { regenerate + save; }".
        // Because this filter runs on `option_rewrite_rules`, returning a
        // non-empty array when the stored option is empty makes WordPress think
        // rules already exist, so it NEVER regenerates. The site is then left
        // with only these sitemap rules, and every URL except the home page
        // 404s (pages, posts, WooCommerce products) until the plugin is
        // deactivated (filter removed → WP regenerates) or permalinks are
        // re-saved. Returning the empty value unchanged preserves the self-heal.
        if (empty($rules) || !is_array($rules)) {
            return $rules;
        }

        $sitemap_rules = [
            '^sitemap_index\.xml$'   => 'index.php?metasync_sitemap=sitemap_index.xml',
            '^sitemap(\d*)\.xml$'    => 'index.php?metasync_sitemap=sitemap$matches[1].xml',
            '^news-sitemap\.xml$'    => 'index.php?metasync_sitemap=news-sitemap.xml',
            '^video-sitemap\.xml$'   => 'index.php?metasync_sitemap=video-sitemap.xml',
        ];

        return $sitemap_rules + $rules;
    }

    /**
     * Strip dynamically-injected sitemap rules before they are persisted to the
     * rewrite_rules option in the database.
     *
     * @param mixed $rules Rewrite rules about to be saved.
     * @return array|string Filtered rules without the dynamic sitemap entries.
     */
    public function strip_dynamic_rewrite_rules($rules)
    {
        if (empty($rules) || !is_array($rules)) {
            return $rules;
        }

        $dynamic_keys = [
            '^sitemap_index\.xml$',
            '^sitemap(\d*)\.xml$',
            '^news-sitemap\.xml$',
            '^video-sitemap\.xml$',
        ];

        return array_diff_key($rules, array_flip($dynamic_keys));
    }

    /**
     * Suppress WordPress's canonical redirect when a sitemap is being served.
     *
     * @param string $redirect_url The proposed canonical URL.
     * @return string|false The unmodified URL, or false to cancel the redirect.
     */
    public function disable_canonical_redirect_for_sitemaps($redirect_url)
    {
        if (get_query_var('metasync_sitemap')) {
            return false;
        }
        return $redirect_url;
    }

    /**
     * Register WordPress content lifecycle hooks that bust the sitemap caches.
     *
     * Bust callbacks are intentionally lightweight (stale-marker writes only) so they
     * do not add latency to the editor's save action.
     */
    public function register_cache_bust_hooks()
    {
        // Post lifecycle. Autosaves/revisions/auto-drafts must not clear.
        add_action('save_post',    array($this, 'bust_sitemap_cache_for_post'), 10, 2);
        add_action('transition_post_status', array($this, 'bust_sitemap_cache_on_status_transition'), 10, 3);
        add_action('before_delete_post', array($this, 'bust_sitemap_cache_before_delete'));
        add_action('trashed_post', array($this, 'bust_sitemap_cache'));

        // Taxonomy lifecycle.
        add_action('created_term', array($this, 'bust_sitemap_cache'));
        add_action('edited_term',  array($this, 'bust_sitemap_cache'));
        add_action('delete_term',  array($this, 'bust_sitemap_cache'));

        // Meta updates that affect indexability.
        add_action('added_post_meta',   array($this, 'bust_sitemap_on_meta_update'), 10, 3);
        add_action('updated_post_meta', array($this, 'bust_sitemap_on_meta_update'), 10, 3);
        add_action('deleted_post_meta', array($this, 'bust_sitemap_on_meta_update'), 10, 3);

        // Redirect stores: our own manager fires 'metasync_redirections_changed'
        // on every write; Rank Math fires 'rank_math/redirection/deleted' on
        // deletions (its free build exposes no save-side hook). As a coarse
        // save proxy, 'rank_math/redirection/get_redirections_query' fires
        // whenever Rank Math re-renders its redirect list — i.e. immediately
        // after every add/update/toggle. Yoast's per-post redirect meta is
        // covered by the meta listeners above via the '_yoast_wpseo_redirect'
        // bust key.
        add_action('metasync_redirections_changed',  array($this, 'bust_sitemap_cache'));
        add_action('rank_math/redirection/deleted',  array($this, 'bust_sitemap_cache'));
        add_action('rank_math/redirection/get_redirections_query', array($this, 'bust_sitemap_cache'));

        // Headless settings decide which host every <loc> names, so a change to
        // them invalidates cached XML just as surely as editing a post does.
        // Hooked on the option rather than on Metasync_Headless_Config's own
        // writer: WP-CLI, sync tooling and any direct update_option() call
        // bypass that writer entirely, and those are exactly the paths where a
        // silently stale sitemap would survive.
        // The option name is resolved defensively: isolated harnesses
        // (subprocess tests) may define a stub Metasync without the constant,
        // and a constructor must never fatal over a hook name.
        $option_hook = (class_exists('Metasync') && defined('Metasync::option_name'))
            ? constant('Metasync::option_name')
            : 'metasync_options';
        add_action('update_option_' . $option_hook, array($this, 'bust_sitemap_on_headless_change'), 10, 2);
        add_action('add_option_' . $option_hook, array($this, 'bust_sitemap_on_headless_add'), 10, 2);
    }

    /**
     * Register option hooks that keep robots.txt in sync when the News or
     * Video sitemap is disabled.
     *
     * Registered unconditionally (not gated on is_sitemap_enabled()) so the
     * disable path is always observed, whichever code path writes the option
     * (admin settings form, delete_sitemap(), MCP tools, WP-CLI, ...).
     *
     * @return void
     */
    public function register_robots_sync_hooks()
    {
        add_action('update_option_metasync_news_sitemap_settings', array($this, 'on_news_sitemap_settings_changed'), 10, 2);
        add_action('add_option_metasync_news_sitemap_settings', array($this, 'on_news_sitemap_settings_changed'), 10, 2);
        add_action('update_option_metasync_video_sitemap_settings', array($this, 'on_video_sitemap_settings_changed'), 10, 2);
        add_action('add_option_metasync_video_sitemap_settings', array($this, 'on_video_sitemap_settings_changed'), 10, 2);
    }

    /**
     * Remove the News sitemap `Sitemap:` line from robots.txt when the News
     * sitemap is disabled.
     *
     * Mirrors the llms.txt disable-time robots.txt cleanup
     * ({@see Metasync_Llms_Txt_Generator::on_settings_changed()}). Hooked on
     * both update_option_ and add_option_; add_option passes ($option, $value),
     * so only the second argument is used — it is the new value in both cases.
     *
     * Removal goes through remove_robots_sitemap_line(), which delegates to
     * Metasync_Robots_Txt::remove_sitemap_url(): only the exact
     * `Sitemap: <url>` line is dropped, a backup is written, and it is a no-op
     * when the line is absent. Enabling is intentionally not handled here —
     * generate_news_sitemap() re-adds the line once the sitemap is stored.
     *
     * @param mixed $old_value Previous option value (or option name for add_option).
     * @param mixed $new_value New option value.
     * @return void
     */
    public function on_news_sitemap_settings_changed($old_value, $new_value)
    {
        if (!is_array($new_value) || empty($new_value['enabled'])) {
            $this->remove_robots_sitemap_line(home_url('/news-sitemap.xml'));
        }
    }

    /**
     * Remove the Video sitemap `Sitemap:` line from robots.txt when the Video
     * sitemap is disabled.
     *
     * Mirrors the llms.txt disable-time robots.txt cleanup
     * ({@see Metasync_Llms_Txt_Generator::on_settings_changed()}). Hooked on
     * both update_option_ and add_option_; add_option passes ($option, $value),
     * so only the second argument is used — it is the new value in both cases.
     *
     * Removal goes through remove_robots_sitemap_line(), which delegates to
     * Metasync_Robots_Txt::remove_sitemap_url(): only the exact
     * `Sitemap: <url>` line is dropped, a backup is written, and it is a no-op
     * when the line is absent. Enabling is intentionally not handled here —
     * generate_video_sitemap() re-adds the line once the sitemap is stored.
     *
     * @param mixed $old_value Previous option value (or option name for add_option).
     * @param mixed $new_value New option value.
     * @return void
     */
    public function on_video_sitemap_settings_changed($old_value, $new_value)
    {
        if (!is_array($new_value) || empty($new_value['enabled'])) {
            $this->remove_robots_sitemap_line(home_url('/video-sitemap.xml'));
        }
    }

    /**
     * Reconcile robots.txt with the stored News/Video sitemap state.
     *
     * One-time companion to the option hooks above for installs that carry a
     * stale line from before those hooks existed: the disable-time cleanup is
     * event-driven, so a line left behind by an older build is dropped from
     * the stored settings rather than from a new option write. Reuses the
     * handlers verbatim — a disabled, absent or malformed stored value
     * removes exactly that sitemap's line, an enabled one keeps it — so the
     * sweep cannot diverge from what a fresh save would do.
     *
     * @return void
     */
    public function sweep_stale_news_video_robots_lines()
    {
        $this->on_news_sitemap_settings_changed(null, get_option('metasync_news_sitemap_settings', false));
        $this->on_video_sitemap_settings_changed(null, get_option('metasync_video_sitemap_settings', false));
    }

    /**
     * Rebuild the sitemap when the headless settings change.
     *
     * Compares only the `headless` slice, so unrelated writes to the shared
     * option (API keys, OTTO toggles, anything else living under
     * `metasync_options`) do not trigger a pointless regeneration.
     *
     * Marks the sitemap families stale rather than purging them: the previous
     * copy — naming the previous domain — stays readable until a successful
     * rebuild swaps it in, which beats an empty sitemap while a rebuild is
     * pending.
     *
     * @param mixed $old_value Previous option value.
     * @param mixed $new_value New option value.
     * @return void
     */
    public function bust_sitemap_on_headless_change($old_value, $new_value)
    {
        $before = (is_array($old_value) && isset($old_value['headless']) && is_array($old_value['headless']))
            ? $old_value['headless']
            : array();
        $after = (is_array($new_value) && isset($new_value['headless']) && is_array($new_value['headless']))
            ? $new_value['headless']
            : array();

        if ($this->headless_settings_match($before, $after)) {
            return;
        }

        # The memo is populated from the pre-write value, so anything reading
        # config during this request — including the regeneration below when it
        # runs inline — would otherwise resolve the old domain.
        if (class_exists('Metasync_Headless_Config')) {
            Metasync_Headless_Config::flush();
        }

        # A Sitemap: line written while headless was off names the WordPress
        # host. Generation suppresses the line but does not retract it, so left
        # alone it keeps advertising the backend indefinitely.
        $this->retract_stale_robots_sitemap_lines();

        $this->mark_sitemaps_stale();

        # Switching headless back off must restore the robots Sitemap: line
        # the switch-on retracted. Generation would do it, but generation is
        # lazy and a backend that serves a sitemap without advertising it in
        # robots.txt stays that way until something else happens to rebuild.
        #
        # Gated twice, deliberately: the headless class must exist (an absent
        # class means an upgrade window, where writing files is the wrong
        # move), and our own sitemap feature must be on — with the feature
        # off MetaSync serves no sitemap, so restoring the line would
        # advertise a URL that 404s, or create a robots.txt that never
        # existed.
        if (
            class_exists('Metasync_Headless_Config')
            && !Metasync_Headless_Config::is_active()
            && $this->is_sitemap_enabled()
        ) {
            $this->update_robots_txt_sitemap();
        }
    }

    /**
     * Treat the first write of the option as a change when it carries headless
     * settings, so a site configured before this hook existed still rebuilds.
     *
     * @param string $option    Option name.
     * @param mixed  $new_value New option value.
     * @return void
     */
    public function bust_sitemap_on_headless_add($option, $new_value)
    {
        $this->bust_sitemap_on_headless_change(array(), $new_value);
    }

    /**
     * Compare two headless settings arrays by value, order-independently.
     *
     * A plain `==` would report a change when a form rewrites the same values
     * in a different key order, or stores `'1'` where the default held `true`.
     *
     * @param array $a
     * @param array $b
     * @return bool True when the two describe the same configuration.
     */
    private function headless_settings_match($a, $b)
    {
        $normalize = static function ($settings) {
            if (!is_array($settings)) {
                return array();
            }
            $flat = array();
            foreach ($settings as $key => $value) {
                if (is_array($value)) {
                    ksort($value);
                    $flat[$key] = wp_json_encode($value);
                    continue;
                }
                if (is_bool($value)) {
                    $flat[$key] = $value ? '1' : '';
                    continue;
                }
                $flat[$key] = (string) $value;
            }
            ksort($flat);
            return $flat;
        };

        return $normalize($a) === $normalize($b);
    }

    /**
     * Remove any Sitemap: line this plugin wrote for its own sitemap files.
     *
     * Only runs while headless is active, and only for the URLs the plugin
     * itself advertises — a line another plugin or the operator added by hand
     * is left alone.
     *
     * @return void
     */
    private function retract_stale_robots_sitemap_lines()
    {
        if (!$this->headless_active()) {
            return;
        }

        $this->remove_robots_sitemap_line($this->sitemap_index_url);
        $this->remove_robots_sitemap_line(home_url('/news-sitemap.xml'));
        $this->remove_robots_sitemap_line(home_url('/video-sitemap.xml'));
    }

    /**
     * Bust all sitemap-related transients.
     *
     * Coalesces multiple calls within the same request via a request-local
     * guard so bulk operations (e.g. a 50-product import) only trigger one
     * bust. The flag lives on the instance, not as a static, so later
     * generator instances in the same PHP process (imports, CLI, cron)
     * can still clear.
     */
    public function bust_sitemap_cache()
    {
        if (!empty($this->cache_already_busted)) {
            return;
        }
        $this->cache_already_busted = true;
        $this->mark_sitemaps_stale();

    }

    /**
     * Bust before deletion, except for auto-drafts that were never public.
     *
     * @param int $post_id Post ID.
     * @return void
     */
    public function bust_sitemap_cache_before_delete($post_id)
    {
        $post = get_post($post_id);
        if ($post && $post->post_status === 'auto-draft') {
            return;
        }
        $this->bust_sitemap_cache();
    }

    /**
     * Whether core-owned sitemaps may serve, given the headless mode.
     *
     * Runs on the wp_sitemaps_enabled filter. Kept as a named callback so
     * the decision (and its guard) stays inspectable; returning false only
     * while headless is active, and passing the value through otherwise.
     *
     * @param bool $enabled Whether core sitemaps are enabled so far.
     * @return bool
     */
    public function core_sitemaps_off_under_headless($enabled)
    {
        if (!$enabled) {
            return false;
        }
        return !class_exists('Metasync_Headless_Config') || !Metasync_Headless_Config::is_active();
    }

    /**
     * Mark cached sitemaps out of date without deleting the live documents.
     *
     * The previous copy stays readable until a successful rebuild swaps in
     * the new one. Admin/MCP status stays Generated.
     *
     * @return void
     */
    private function mark_sitemaps_stale()
    {
        // The data copy does not keep a last-known-good: null reads as
        // "no answer" and a frontend keeps its previous copy, which is
        // strictly safer than serving entries that predate this change
        // (a new domain, a new catalog) until a TTL lapses. The next data
        // read schedules a single cron rebuild behind a lock, so the crawl
        // happens off the request path and at most once per lock window.
        delete_transient(self::ENTRIES_TRANSIENT);
        // The generation bump is the veto over any rebuild already mid-crawl,
        // and only the headless surface keeps a rebuild cron alive — a normal
        // site must not take an option write on every save for data nothing
        // on it reads. (The transient delete above is a cheap miss there, and
        // it still drops a leftover copy the moment headless goes off; the
        // crawl itself re-gates on headless before storing.)
        if (class_exists('Metasync_Headless_Config') && Metasync_Headless_Config::is_enabled()) {
            update_option(self::ENTRIES_GENERATION_OPTION, self::entries_generation() + 1, false);
        }
        $news = get_option('metasync_news_sitemap_settings', array());
        $video = get_option('metasync_video_sitemap_settings', array());
        update_option('metasync_sitemap_stale', array(
            'general' => true,
            'news' => !empty($news['enabled']),
            'video' => !empty($video['enabled']),
        ), false);
    }

    private function clear_sitemap_family_stale($family)
    {
        $stale = get_option('metasync_sitemap_stale', array());
        if (!is_array($stale)) {
            return;
        }
        $stale[$family] = false;
        update_option('metasync_sitemap_stale', $stale, false);
        $this->clear_rebuild_failure($family);
    }

    /**
     * Whether the cached sitemap is waiting for a request-time rebuild.
     *
     * @return bool
     */
    private function sitemaps_are_stale($filename = 'sitemap_index.xml')
    {
        $stale = get_option('metasync_sitemap_stale', array());
        if ($stale === '1') {
            return true;
        }
        if (!is_array($stale)) {
            return false;
        }
        $family = 'general';
        if (strpos($filename, 'news-') === 0) {
            $family = 'news';
        } elseif (strpos($filename, 'video-') === 0) {
            $family = 'video';
        }
        return !empty($stale[$family]);
    }

    /**
     * Bust sitemap cache from a save_post hook only for published content.
     *
     * @param int          $post_id Post ID.
     * @param WP_Post|null $post    Post object.
     * @return void
     */
    public function bust_sitemap_cache_for_post($post_id, $post = null)
    {
        if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
            return;
        }
        if (empty($post)) {
            $post = get_post($post_id);
        }
        if (!$post) {
            return;
        }
        if ($post->post_status !== 'publish') {
            return;
        }
        $this->bust_sitemap_cache();
    }

    /**
     * Bust the sitemap when a post enters or leaves the published state.
     *
     * save_post only covers posts that are published after the save, so
     * unpublishing (publish to draft/private/pending/future) would leave the
     * URL in the cached sitemap until the next unrelated change.
     *
     * @param string       $new_status New post status.
     * @param string       $old_status Old post status.
     * @param WP_Post|null $post       Post object.
     * @return void
     */
    public function bust_sitemap_cache_on_status_transition($new_status, $old_status, $post = null)
    {
        if ($new_status === $old_status) {
            return;
        }
        if ($new_status !== 'publish' && $old_status !== 'publish') {
            return;
        }
        if ($post && (wp_is_post_autosave($post->ID) || wp_is_post_revision($post->ID))) {
            return;
        }
        $this->bust_sitemap_cache();
    }

    /**
     * Conditionally bust the sitemap cache when meta affecting indexability changes.
     *
     * Only `_metasync_robots_index`, `_metasync_canonical_url`, and
     * `metasync_common_robots` (the robots metabox array, which carries the
     * per-post noindex toggle the sitemap excludes on) trigger a bust;
     * unrelated keys (e.g. `_edit_lock`) are ignored.
     *
     * @param int|int[] $meta_id ID of the metadata entry (an array of IDs for
     *                           the deleted_post_meta hook); unused here.
     * @param int    $object_id Object the metadata is attached to.
     * @param string $meta_key  The meta key being updated.
     */
    public function bust_sitemap_on_meta_update($meta_id, $object_id, $meta_key)
    {
        $bust_keys = array('_metasync_robots_index', '_metasync_canonical_url', 'metasync_common_robots', '_yoast_wpseo_redirect');
        if (!in_array($meta_key, $bust_keys, true)) {
            return;
        }
        if (wp_is_post_autosave($object_id) || wp_is_post_revision($object_id)) {
            return;
        }
        $post = get_post($object_id);
        if (!$post || $post->post_status !== 'publish') {
            return;
        }
        $this->bust_sitemap_cache();
    }

    /**
     * Generate the XML sitemap (split into multiple files if needed)
     *
     * Builds every file in memory first and only then replaces what is stored.
     * The previous version deleted the existing sitemap before collecting a
     * single URL, so any failure after that point left the site with no sitemap
     * at all and no robots.txt line pointing at one — the state was destroyed
     * before there was a replacement for it. Nothing here is destructive until
     * the whole document set has been built and checked.
     *
     * @return bool|WP_Error True on success, WP_Error on failure
     */
    public function generate_sitemap( $track_generation = false )
    {
        try {
            // Build into staging keys so the live sitemap stays readable until
            // every chunk and the index are stored. delete_sitemap() used to
            // run first and left crawlers with a 404 if generation failed.
            $this->cleanup_temp_sitemap_files();
            $this->staging_virtual_writes = true;
            $this->staged_sitemap_filenames = array();
            $this->staging_commit_succeeded = false;

            // Collect all URLs
            $all_urls = $this->collect_all_urls();

            if (empty($all_urls)) {
                return new WP_Error('no_urls', 'No URLs found to include in sitemap.');
            }

            // A source that offered URLs and had every one refused is a
            // conversion failure, not an empty site. Publishing that would
            // replace a working sitemap with a homepage-only one.
            $failed_sources = $this->failed_conversion_sources();

            if (!empty($failed_sources)) {
                $this->record_generation_failure($failed_sources);

                return new WP_Error(
                    'sitemap_conversion_failed',
                    'No URL from ' . $this->describe_sources($failed_sources) . ' could be converted to the frontend domain; kept the previous sitemap.'
                );
            }

            // Split URLs into chunks
            $url_chunks = array_chunk($all_urls, $this->urls_per_sitemap);
            $sitemap_files = [];

            // Generate individual sitemap files
            foreach ($url_chunks as $index => $urls) {
                $sitemap_number = $index + 1;
                $sitemap_filename = $this->get_sitemap_filename($sitemap_number);
                $sitemap_path = ABSPATH . $sitemap_filename;

                $result = $this->generate_sitemap_file($sitemap_path, $urls);

                if ($result === false) {
                    // The chunk could not be stored, so it cannot be served.
                    // Carrying on would publish an index that points at a
                    // sitemap which does not exist, and report success while
                    // doing it.
                    return false;
                }

                if (is_wp_error($result)) {
                    return $result;
                }

                $sitemap_files[] = [
                    'filename' => $sitemap_filename,
                    'url' => home_url('/' . $sitemap_filename),
                    'lastmod' => $this->get_chunk_lastmod($urls),
                ];
            }

            // Build the index entries: main sitemaps + news/video if they exist
            $index_entries = $sitemap_files;

            $news_settings = get_option('metasync_news_sitemap_settings', []);
            $video_settings = get_option('metasync_video_sitemap_settings', []);

            if (!empty($news_settings['enabled'])) {
                $index_entries[] = [
                    'filename' => 'news-sitemap.xml',
                    'url'      => home_url('/news-sitemap.xml'),
                    'lastmod'  => current_time('mysql', true),
                ];
            }

            if (!empty($video_settings['enabled'])) {
                $index_entries[] = [
                    'filename' => 'video-sitemap.xml',
                    'url'      => home_url('/video-sitemap.xml'),
                    'lastmod'  => current_time('mysql', true),
                ];
            }

            // Generate sitemap index file (includes all sitemaps)
            $index_result = $this->generate_sitemap_index($index_entries);

            if ($index_result === false) {
                return false; // Return false instead of WP_Error to prevent Sentry capture
            }

            if (is_wp_error($index_result)) {
                return $index_result;
            }

            $staged_filenames = array_merge(
                array('sitemap_index.xml'),
                array_column($sitemap_files, 'filename')
            );
            if (!$this->commit_staged_sitemaps($staged_filenames, $sitemap_files)) {
                return false;
            }

            // Keep the entries as data for the headless GraphQL surface, so the
            // frontend's list and the XML always describe the same collection.
            // Gated on the flag (not the domain) so normal installs never
            // write a catalog-sized transient nothing on them reads.
            if (class_exists('Metasync_Headless_Config') && Metasync_Headless_Config::is_enabled()) {
                $this->store_sitemap_entries($all_urls);
            }

            // Store sitemap info for admin display
            update_option('metasync_sitemap_files', $sitemap_files);
            update_option('metasync_sitemap_total_urls', count($all_urls));
            update_option('metasync_sitemap_last_generated', current_time('mysql'));

            // A generation got through, so any earlier failure no longer
            // describes the current state and its notice must not keep showing.
            delete_option(self::FAILURE_NOTICE_OPTION);

            // Consent-gated product analytics: only callers passing
            // $track_generation (the manual admin buttons) report; auto
            // regeneration (save_post hooks, warm-up cron, MCP) must not —
            // bulk publishing would otherwise send one event per post.
            if ($track_generation && !wp_doing_cron()) {
                Metasync_PostHog::feature('sitemap_generated', array(
                    'url_count' => count($all_urls),
                ));
            }


            // Auto-update robots.txt with sitemap index URL
            $robots_result = $this->update_robots_txt_sitemap();
            if ($robots_result['success'] && $robots_result['action'] !== 'unchanged') {
                // Store the result for admin notice
                set_transient('metasync_sitemap_robots_updated', $robots_result, 60);
            }

            do_action('metasync_sitemap_changed');

            return true;

        } catch (Exception $e) {
            return new WP_Error('sitemap_generation_failed', $e->getMessage());
        } finally {
            if ($this->staging_virtual_writes && !$this->staging_commit_succeeded) {
                $this->discard_staged_sitemaps($this->staged_sitemap_filenames);
            }
            $this->staging_virtual_writes = false;
        }
    }

    /**
     * The sitemap's URL list as data rather than XML.
     *
     * Exists for the headless GraphQL surface: a frontend on another domain
     * cannot fetch our XML files, so it needs the same entries as queryable
     * data and serves them at whatever routes it uses.
     *
     * Reads the copy stored by {@see generate_sitemap()}. It deliberately does
     * NOT collect on every call. {@see collect_all_urls()} is a whole-catalog
     * crawl — a paged WP_Query over every published post plus per-taxonomy
     * aggregate SQL — and it calls clean_post_cache() on every post it touches
     * to keep memory flat. That is correct for a generation run and wrong on a
     * request path: GraphQL is typically unauthenticated, so running it per
     * query would let any caller walk the whole catalog and evict every post
     * from the object cache while doing it.
     *
     * The stored copy stays current because every successful generation
     * rewrites it ({@see generate_sitemap()}), and it is dropped wherever the
     * XML is replaced or deleted ({@see commit_staged_sitemaps()} and
     * {@see delete_sitemap()}), so the two can never disagree for long. The
     * live collection below is only the cold-start path.
     *
     * @return array<int,array<string,string>>|null Entries, or null when the
     *                                              list cannot be produced
     *                                              right now. Null means "no
     *                                              answer", which a caller must
     *                                              not confuse with a site that
     *                                              genuinely has no URLs.
     */
    public function get_sitemap_entries()
    {
        // The XML serve path gates on the sitemap feature; the data path must
        // match it or turning the feature off would keep publishing URLs as
        // data that the plugin refuses to publish as XML.
        if (!$this->is_sitemap_enabled()) {
            return null;
        }

        // A deleted sitemap stays deleted: the operator removed the XML on
        // purpose, and the entry list goes wherever the XML goes. This is
        // checked BEFORE the stored copy on purpose: a rebuild that stored
        // its collection in the same breath as a delete (the two run in
        // different processes, so no in-memory ordering exists) must not
        // sneak the list back into service. Only a real generation, which
        // clears the marker in store_sitemap_entries(), brings the surface
        // back.
        if (get_option(self::ENTRIES_DELETED_OPTION, false)) {
            return null;
        }

        $stored = get_transient(self::ENTRIES_TRANSIENT);

        if (is_array($stored)) {
            return $stored;
        }

        // Cold cache. The rebuild happens in cron, not here: collect_all_urls()
        // is a duration-unbounded whole-catalog crawl, and this method runs on
        // the headless GraphQL endpoint a frontend page query shares, so a
        // synchronous crawl here can fatal the page and then repeat on every
        // following request. The lock throttles duplicate scheduling, and a
        // null answer tells the frontend to keep its previously fetched copy.
        if (!get_transient(self::ENTRIES_LOCK_TRANSIENT)) {
            set_transient(self::ENTRIES_LOCK_TRANSIENT, 1, 60);
            wp_schedule_single_event(time(), self::ENTRIES_REBUILD_EVENT);
            // The check-then-set above is not atomic, so two simultaneous
            // misses can both reach the schedule. That race is bounded, not
            // harmful: wp_schedule_single_event() collapses duplicate
            // hook+args events within its 10-minute window, and the handler
            // no-ops once any run has stored the list.
        }

        return null;
    }

    /**
     * Rebuild the entry list from cron, off the request path.
     *
     * Scheduled by get_sitemap_entries() on a cache miss. Re-checks every
     * gate at fire time — the feature or the sitemap may have been turned
     * off, or the list deleted, between scheduling and now — then collects
     * once and stores. Because the collection itself is a slow whole-catalog
     * crawl, every gate is verified a second time against the state the site
     * is in when the crawl finishes: a delete, a feature or headless toggle,
     * or any invalidation that bumped the generation during the crawl all
     * veto the store, so the rebuild can neither resurrect a deleted list nor
     * overwrite a newer invalidation with a stale collection. Failure paths
     * store nothing and clear the lock; the next cache miss schedules a
     * fresh attempt.
     *
     * @return void
     */
    public static function rebuild_sitemap_entries()
    {
        $generator = new self();

        if (!self::rebuild_conditions_hold($generator)) {
            delete_transient(self::ENTRIES_LOCK_TRANSIENT);
            return;
        }

        $captured_generation = self::entries_generation();

        try {
            $entries = $generator->collect_all_urls();
        } catch (Throwable $e) {
            self::record_rebuild_outcome('exception');
            delete_transient(self::ENTRIES_LOCK_TRANSIENT);
            return;
        }

        // An empty result is not stored: an empty sitemap de-indexes a site,
        // so it must never be something a transient can hold on to.
        if (empty($entries)) {
            self::record_rebuild_outcome('empty_collection');
            delete_transient(self::ENTRIES_LOCK_TRANSIENT);
            return;
        }

        // The same verdict the XML generation applies: a source that offered
        // URLs and had every one refused is a conversion failure, not a
        // catalog. Storing the survivors would publish a partial sitemap the
        // XML side refuses to ship.
        if (!empty($generator->failed_conversion_sources())) {
            self::record_rebuild_outcome('refused_sources');
            delete_transient(self::ENTRIES_LOCK_TRANSIENT);
            return;
        }

        if (!self::rebuild_conditions_hold($generator, $captured_generation)) {
            delete_transient(self::ENTRIES_LOCK_TRANSIENT);
            return;
        }

        // Store while the lock is still held: releasing it first would open a
        // window where a concurrent miss schedules a redundant rebuild against
        // a list that is about to land anyway.
        if (!$generator->store_sitemap_entries($entries, $captured_generation)) {
            self::record_rebuild_outcome('store_failed');
        } else {
            delete_option(self::ENTRIES_REBUILD_STATUS_OPTION);
        }
        delete_transient(self::ENTRIES_LOCK_TRANSIENT);
    }

    /**
     * Record why a deferred rebuild the surface was counting on did not
     * produce a list. Gated exits (feature off, headless off, deleted, a
     * newer invalidation) are deliberate states, not failures, and are not
     * recorded; the XML sitemap admin page surfaces what this writes.
     *
     * @param string $outcome
     * @return void
     */
    private static function record_rebuild_outcome($outcome)
    {
        update_option(self::ENTRIES_REBUILD_STATUS_OPTION, array(
            'outcome' => $outcome,
            'at' => current_time('mysql'),
        ), false);
    }

    /**
     * Every precondition that must hold for a deferred rebuild to be allowed
     * to collect (and, re-checked, to store what it collected).
     *
     * @param self $generator
     * @param int|null $captured_generation When given, the generation the
     *                                      crawl started under; a mismatch
     *                                      means an invalidation landed since.
     * @return bool
     */
    private static function rebuild_conditions_hold($generator, $captured_generation = null)
    {
        if (!$generator->is_sitemap_enabled()) {
            return false;
        }

        if (get_option(self::ENTRIES_DELETED_OPTION, false)) {
            return false;
        }

        if (is_array(get_transient(self::ENTRIES_TRANSIENT))) {
            return false;
        }

        // The entry list is headless-only data. The XML generation gates its
        // store on headless mode, and the rebuild must not store a weaker
        // list than that: with headless off, collect_all_urls() returns raw
        // backend permalinks, which must never become the stored truth.
        if (!class_exists('Metasync_Headless_Config') || !Metasync_Headless_Config::is_enabled()) {
            return false;
        }

        if (null !== $captured_generation && self::entries_generation() !== $captured_generation) {
            return false;
        }

        return true;
    }

    /**
     * The current invalidation generation. Bumped by mark_sitemaps_stale()
     * and delete_sitemap(); read by the deferred rebuild to detect that its
     * crawl predates a change.
     *
     * @return int
     */
    private static function entries_generation()
    {
        return (int) get_option(self::ENTRIES_GENERATION_OPTION, 0);
    }

    /**
     * Keep the collected entries alongside the generated XML.
     *
     * Same 30-day TTL as the virtual sitemap files, for the same reason: the
     * copy is replaced on every regeneration, so the expiry is a floor against
     * indefinite staleness rather than the thing that keeps it fresh.
     *
     * @param array<int,array<string,string>> $entries
     * @param int|null $captured_generation When given, the generation the
     *                                      caller collected under. The delete
     *                                      marker is cleared only if no
     *                                      invalidation or delete has landed
     *                                      since, so a racing delete's
     *                                      verdict survives a late store.
     * @return bool True when the list was stored. False when the write
     *              failed, in which case the delete marker is left untouched:
     *              clearing it first would turn a failed write into a
     *              resurrection window on the next deferred rebuild.
     */
    private function store_sitemap_entries($entries, $captured_generation = null)
    {
        // Store first, clear the marker only once the write held. A failed
        // write must leave the "deleted" verdict standing, not arm the next
        // cold miss to resurrect the list.
        if (!set_transient(self::ENTRIES_TRANSIENT, $entries, 30 * DAY_IN_SECONDS)) {
            return false;
        }

        // An explicit generation (no captured generation) is the operator's
        // own revive; anything the deferred rebuild stores must still be the
        // freshest generation when it lands.
        if (null === $captured_generation || self::entries_generation() === $captured_generation) {
            delete_option(self::ENTRIES_DELETED_OPTION);
        }

        return true;
    }

    /**
     * Whether headless delivery is configured and usable.
     *
     * Guarded with class_exists() rather than calling the config directly. This
     * file is require_once'd on its own by several callers that do not load the
     * headless classes — the MCP sitemap tools among them — so a bare static
     * call here is a fatal on those paths, not a false negative. Absent config
     * means "not headless", which is the behaviour that predates the mode.
     *
     * @return bool
     */
    private function headless_active()
    {
        return class_exists('Metasync_Headless_Config') && Metasync_Headless_Config::is_active();
    }

    /**
     * Record one conversion attempt against its source.
     *
     * @param string $source  `post:<post_type>` or `term:<taxonomy>`
     * @param bool   $refused Whether the builder declined to produce a URL
     * @return void
     */
    private function tally_conversion($source, $refused)
    {
        if (!isset($this->conversion_tally[$source])) {
            $this->conversion_tally[$source] = array('offered' => 0, 'refused' => 0);
        }

        $this->conversion_tally[$source]['offered']++;

        if ($refused) {
            $this->conversion_tally[$source]['refused']++;
        }
    }

    /**
     * Which sources, if any, failed to convert entirely during the last
     * collection.
     *
     * A source counts as failed only when every URL it offered was refused.
     * Offering none is not a failure — a site may legitimately have no terms in
     * a taxonomy, or the operator may have excluded a whole post type — and
     * treating that as one would refuse to publish a perfectly good sitemap.
     *
     * @return array<int,string> Source keys, empty when nothing failed.
     */
    public function failed_conversion_sources()
    {
        $failed = array();

        foreach ($this->conversion_tally as $source => $tally) {
            if ($tally['offered'] > 0 && $tally['refused'] === $tally['offered']) {
                $failed[] = $source;
            }
        }

        return $failed;
    }

    /**
     * Turn source keys into something an operator can read.
     *
     * @param array<int,string> $sources
     * @return string
     */
    private function describe_sources($sources)
    {
        $described = array();

        foreach ($sources as $source) {
            $parts = explode(':', $source, 2);

            if (count($parts) === 2 && $parts[0] === 'post') {
                $described[] = 'post type "' . $parts[1] . '"';
                continue;
            }

            if (count($parts) === 2 && $parts[0] === 'term') {
                $described[] = 'taxonomy "' . $parts[1] . '"';
                continue;
            }

            $described[] = $source;
        }

        return implode(', ', $described);
    }

    /**
     * Record that a generation was abandoned, for the operator to find.
     *
     * There is no admin present on the path that matters — regeneration is
     * lazy, triggered by a crawler — so the WP_Error the caller gets is
     * returned into code that ignores it. This leaves something durable
     * instead: a log entry, and an option the admin notice reads.
     *
     * @param array<int,string> $sources
     * @return void
     */
    private function record_generation_failure($sources)
    {
        $message = 'Sitemap generation abandoned: every URL from ' . $this->describe_sources($sources)
            . ' failed to convert to the configured frontend domain. The previous sitemap has been kept.';

        update_option(self::FAILURE_NOTICE_OPTION, array(
            'sources' => $sources,
            'message' => $message,
            'time'    => current_time('mysql'),
        ), false);

        if (class_exists('Metasync_Error_Logger')) {
            // Reporting a failure must not become a worse failure than the one
            // being reported. The logger writes to a file under WP_CONTENT_DIR
            // and can raise for reasons that have nothing to do with the
            // sitemap; generate_sitemap() only catches Exception, so an Error
            // from here would escape as a fatal on a path with no admin
            // present. The option above is already written by this point, which
            // is the part an operator actually sees.
            try {
                Metasync_Error_Logger::log(
                    Metasync_Error_Logger::CATEGORY_HEADLESS_DELIVERY,
                    Metasync_Error_Logger::SEVERITY_ERROR,
                    $message,
                    array('sources' => $sources)
                );
            } catch (Throwable $e) {
                // Nothing useful left to do: the durable record is stored and
                // the caller is about to be told the generation failed.
                return;
            }
        }
    }

    /**
     * Resolve which of the given post IDs are marked noindex, honoring both
     * per-post storage forms.
     *
     * Noindex is stored under two keys: the _metasync_robots_index scalar
     * ('noindex', written by the SEO sidebar and the MCP exclude tool) and
     * the serialized metasync_common_robots array carrying
     * 'noindex' => 'noindex' (classic Common Robots meta box). The frontend
     * robots resolver honors both, so every sitemap consumer must too, or a
     * post noindexed through one surface stays listed while its own pages
     * declare noindex — the "Submitted URL marked noindex" Search Console
     * report.
     *
     * One prepared query per batch instead of a get_post_meta() call per
     * post; DISTINCT because a post noindexed through both keys matches
     * twice. Shared by the main sitemap chunk loop, the news sitemap and
     * the video sitemap so the three can never disagree on what "noindex"
     * means.
     *
     * @param int[] $post_ids Post IDs to inspect.
     * @return int[] IDs that are noindex.
     */
    public static function get_noindex_post_ids(array $post_ids)
    {
        global $wpdb;

        if (empty($post_ids)) {
            return [];
        }

        $post_ids = array_map('intval', $post_ids);

        return array_map('intval', (array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- sitemap build read — output is transient-cached with lifecycle bust hooks; these queries run only on cache rebuilds
            $wpdb->prepare(
                'SELECT DISTINCT post_id FROM ' . $wpdb->postmeta . ' WHERE post_id IN (' . implode(',', array_fill(0, count($post_ids), '%d')) . ") AND ((meta_key = 'metasync_common_robots' AND meta_value LIKE %s) OR (meta_key = '_metasync_robots_index' AND meta_value = 'noindex'))",
                array_merge($post_ids, ['%"noindex";s:7:"noindex"%'])
            )
        ));
    }

    /**
     * Collect all URLs for the sitemap
     *
     * @return array Array of URL data
     */
    private function collect_all_urls()
    {
        global $wpdb;

        $urls = [];

        // Reset per run: this is read after collection to decide whether a whole
        // source failed to convert, so a stale tally from a previous run in the
        // same request would answer for the wrong collection.
        $this->conversion_tally = array();

        // Load user-configured sitemap settings
        $sitemap_settings = get_option('metasync_sitemap_settings', []);

        // Get all published posts, pages, and custom post types
        $post_types = get_post_types(['public' => true], 'names');

        // Exclude certain post types
        $excluded_types = [
            'attachment',
            'revision',
            'nav_menu_item',
            'elementor_library',
            'elementor-hf',
            'e-floating-buttons',
            'ct_template',
            'oxy_user_library',
            'brizy-template',
            'fusion_template',
            'fusion_tb_section',
            'ae_global_templates',
            'custom_css',
            'customize_changeset',
            'oembed_cache',
            'user_request',
            'wp_block',
            'wp_template',
            'wp_template_part',
            'wp_global_styles',
            'wp_navigation',
            'acf-field-group',
            'acf-field',
            'fl-builder-template',
            'fl-theme-layout',
            'wpr_mega_menu',
            'wpr_templates',
        ];
        $excluded_types = apply_filters('metasync_sitemap_excluded_post_types', $excluded_types);
        $post_types = array_diff($post_types, $excluded_types);

        // Apply user-configured post type selection (only when settings have been explicitly saved)
        if (!empty($sitemap_settings['_configured'])) {
            if (!empty($sitemap_settings['post_types'])) {
                $post_types = array_intersect($post_types, (array) $sitemap_settings['post_types']);
            } else {
                // Configured but empty = user unchecked all post types
                $post_types = [];
            }
        }

        if (empty($post_types)) {
            return $urls;
        }

        // Build excluded URLs set for fast lookup
        $excluded_urls = [];
        if (!empty($sitemap_settings['excluded_urls'])) {
            $raw_lines = explode("\n", $sitemap_settings['excluded_urls']);
            foreach ($raw_lines as $line) {
                $line = trim($line);
                if ($line !== '') {
                    $excluded_urls[$line] = true;
                }
            }
        }

        // Get indexation control settings
        $seo_controls = $this->get_seo_controls();

        // URLs that are the source of an active redirect must not be
        // advertised in the sitemap: a crawler following them never receives
        // the page, only a bounce to the destination, wasting crawl budget
        // and delaying indexing. Sources are collected from our own redirect
        // manager and from active third-party SEO plugins (Rank Math,
        // Yoast), so the sitemap matches what a crawler actually
        // experiences. Redirect destinations themselves are never excluded.
        $redirect_sources = $this->get_redirect_source_paths();

        // Add homepage first
        $home_url = home_url('/');
        $headless_active = $this->headless_active();
        $home_loc = $home_url;
        if ($headless_active) {
            $home_loc = Metasync_Headless_Url_Builder::from_wp_url($home_url, '');
        }

        if (!$headless_active || $home_loc !== '') {
            $urls[] = [
                'loc' => $home_loc,
                'lastmod' => get_lastpostmodified('gmt'),
                'priority' => '1.0',
                'changefreq' => 'daily',
            ];
        }

        // Track seen URLs to prevent duplicates (e.g. front page appearing again from posts query).
        // Normalize with untrailingslashit() to avoid trailing-slash mismatches between
        // home_url('/') and get_permalink() for static front pages.
        $seen_urls = (!$headless_active || $home_loc !== '') ? [untrailingslashit($home_url) => true] : [];

        // Build taxonomy query for category/tag filtering (only when explicitly configured).
        // Each term filter is OR-ed with a NOT EXISTS clause: the query runs across all
        // selected post types in one WP_Query, and content with no terms in the taxonomy
        // (pages, custom post types, untagged posts) must not be excluded by a term
        // selection that cannot apply to it.
        $sitemap_tax_query = [];
        if (!empty($sitemap_settings['_configured']) && !empty($sitemap_settings['categories'])) {
            $sitemap_tax_query[] = [
                'relation' => 'OR',
                [
                    'taxonomy' => 'category',
                    'field'    => 'term_id',
                    'terms'    => array_map('absint', (array) $sitemap_settings['categories']),
                ],
                [
                    'taxonomy' => 'category',
                    'operator' => 'NOT EXISTS',
                ],
            ];
        }
        if (!empty($sitemap_settings['_configured']) && !empty($sitemap_settings['tags'])) {
            $sitemap_tax_query[] = [
                'relation' => 'OR',
                [
                    'taxonomy' => 'post_tag',
                    'field'    => 'term_id',
                    'terms'    => array_map('absint', (array) $sitemap_settings['tags']),
                ],
                [
                    'taxonomy' => 'post_tag',
                    'operator' => 'NOT EXISTS',
                ],
            ];
        }
        if (count($sitemap_tax_query) > 1) {
            $sitemap_tax_query['relation'] = 'AND';
        }

        // Process posts in chunks to bound memory and database load.
        $chunk_size = (int) apply_filters('metasync_sitemap_chunk_size', 200);
        if ($chunk_size < 1) {
            $chunk_size = 200;
        }
        $paged = 1;

        while (true) {
            $query_args = [
                'post_type'              => array_values($post_types),
                'post_status'            => 'publish',
                'posts_per_page'         => $chunk_size,
                'paged'                  => $paged,
                'orderby'                => ['modified' => 'DESC', 'ID' => 'DESC'],
                'no_found_rows'          => true,
                'update_post_term_cache' => true,
                'update_post_meta_cache' => false,
                'cache_results'          => true,
                'ignore_sticky_posts'    => true,
                'suppress_filters'       => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- sitemap must enumerate the full site regardless of language/plugin filtering
            ];

            if (!empty($sitemap_tax_query)) {
                $query_args['tax_query'] = $sitemap_tax_query;
            }

            $query = new WP_Query($query_args);

            $posts = $query->posts;
            if (empty($posts)) {
                wp_reset_postdata();
                unset($query, $posts);
                break;
            }

            // Batch-resolve noindex status for the entire chunk in a single
            // query. Both per-post storage forms count — the serialized
            // metasync_common_robots array (classic robots meta box) and the
            // _metasync_robots_index scalar (SEO sidebar / MCP exclude tool);
            // see get_noindex_post_ids().
            $post_ids = array_map('intval', wp_list_pluck($posts, 'ID'));
            $noindex_set = array_flip(self::get_noindex_post_ids($post_ids));

            // Yoast SEO Premium stores per-post redirects in post meta: a
            // published post whose own URL redirects elsewhere is in the same
            // position as a redirect-source URL and must not be listed either.
            // Batch-resolved in one query, mirroring the noindex lookup above.
            $yoast_redirect_set = [];
            // Per-post redirects are a Yoast SEO Premium feature; the gate
            // avoids a wasted meta query per chunk on free-Yoast sites.
            if (apply_filters('metasync_sitemap_yoast_redirects_active', defined('WPSEO_VERSION') && defined('WPSEO_PREMIUM_VERSION'))) {
                $yoast_ids = (array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- sitemap build read — output is transient-cached with lifecycle bust hooks; these queries run only on cache rebuilds
                    $wpdb->prepare(
                        'SELECT post_id FROM ' . $wpdb->postmeta . " WHERE meta_key = '_yoast_wpseo_redirect' AND meta_value <> '' AND post_id IN (" . implode(',', array_fill(0, count($post_ids), '%d')) . ')',
                        $post_ids
                    )
                );
                $yoast_redirect_set = array_flip(array_map('intval', $yoast_ids));
            }

            // Anti-regression for %category% permalink sites: with the post-meta
            // cache prime disabled (update_post_meta_cache => false), the only
            // post-meta consumer in the sitemap path — primary-category
            // resolution in Metasync_Seo_Output::filter_post_link_category_primary()
            // — would otherwise issue one get_post_meta() call per post. Batch-
            // fetch the three primary-category keys for the whole chunk in a
            // single query (mirroring the noindex batch above) and store the
            // result in the static prefetch map that the filter reads first.
            // Only relevant when the permalink structure actually contains
            // %category% (the filter is a no-op otherwise).
            self::$primary_category_prefetch = [];
            if (strpos((string) get_option('permalink_structure', ''), '%category%') !== false) {
                $primary_keys = [
                    '_metasync_primary_category',
                    '_yoast_wpseo_primary_category',
                    'rank_math_primary_category',
                ];
                $primary_args = array_merge($post_ids, $primary_keys);
                $primary_rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- sitemap build read — output is transient-cached with lifecycle bust hooks; these queries run only on cache rebuilds
                    $wpdb->prepare(
                        'SELECT post_id, meta_key, meta_value FROM ' . $wpdb->postmeta . ' WHERE post_id IN (' . implode(',', array_fill(0, count($post_ids), '%d')) . ') AND meta_key IN (' . implode(',', array_fill(0, count($primary_keys), '%s')) . ')',
                        $primary_args
                    ),
                    ARRAY_A
                );
                $prefetch = [];
                foreach ($primary_rows as $row) {
                    $pid = (int) $row['post_id'];
                    if (!isset($prefetch[$pid])) {
                        $prefetch[$pid] = [];
                    }
                    $prefetch[$pid][$row['meta_key']] = $row['meta_value'];
                }
                self::$primary_category_prefetch = $prefetch;
            }

            foreach ($posts as $post) {
                // Password-protected posts are gated by a password form for
                // visitors and must not be advertised to crawlers.
                if (!empty($post->post_password)) {
                    continue;
                }

                if (isset($noindex_set[(int) $post->ID])) {
                    continue;
                }

                // Skip posts carrying a Yoast per-post redirect.
                if (isset($yoast_redirect_set[(int) $post->ID])) {
                    continue;
                }

                $priority = '0.8';
                if ($post->post_type === 'page') {
                    $priority = '0.9';
                } elseif ($post->post_type === 'post') {
                    $priority = '0.7';
                }

                $changefreq = 'weekly';
                if ($post->post_type === 'page') {
                    $changefreq = 'monthly';
                }

                // Note: get_permalink() respects the post_link_category filter registered
                // in Metasync_Seo_Output, which automatically resolves the primary category.
                $permalink = get_permalink($post);
                $loc = $permalink;
                if ($headless_active) {
                    $loc = Metasync_Headless_Url_Builder::from_wp_url($permalink, (string) $post->post_type);
                    $this->tally_conversion('post:' . $post->post_type, $loc === '');
                    if ($loc === '') {
                        continue;
                    }
                }

                // Skip URLs with query strings (e.g. ?wpr_mega_menu=... internal items).
                // Only when the site uses pretty permalinks — under the plain permalink
                // structure (?p=123) every legitimate URL contains '?', so applying this
                // unconditionally would empty the sitemap down to the homepage.
                if (get_option('permalink_structure') && strpos($permalink, '?') !== false) {
                    continue;
                }

                // Skip URLs that are the source of a known redirect — the
                // sitemap must advertise the destination, not the bounce.
                if ($this->is_redirect_source($permalink, $redirect_sources)) {
                    continue;
                }

                // Skip duplicate URLs (e.g. front page appearing again from posts query)
                $normalized_permalink = untrailingslashit($permalink);
                if (isset($seen_urls[$normalized_permalink])) {
                    continue;
                }

                // Skip URLs that are in the exclusion list
                if (!empty($excluded_urls) && isset($excluded_urls[$permalink])) {
                    continue;
                }

                $seen_urls[$normalized_permalink] = true;

                $urls[] = [
                    'loc' => $loc,
                    'lastmod' => $post->post_modified_gmt,
                    'priority' => $priority,
                    'changefreq' => $changefreq,
                ];
            }

            wp_reset_postdata();

            // Release the per-chunk object-cache accumulation (post objects, post
            // meta, and term caches) so memory stays flat across chunks regardless
            // of catalog size. clean_post_cache() drops each post's cache entries;
            // with a persistent external object cache (Redis/Memcached) it evicts
            // only those individual post entries (re-fetched on demand) rather than
            // flushing the whole cache, so it never wipes the live site cache. Runs
            // AFTER the foreach above has finished using $post (get_permalink,
            // post_modified_gmt) and BEFORE the next chunk loads its post objects.
            $chunk_post_ids = wp_list_pluck($posts, 'ID');
            foreach ($chunk_post_ids as $chunk_post_id) {
                clean_post_cache((int) $chunk_post_id);
            }

            unset($query, $posts, $noindex_set, $post_ids, $prefetch, $primary_rows, $primary_args, $primary_keys, $chunk_post_ids, $yoast_ids, $yoast_redirect_set);
            $paged++;
        }

        // Clear the chunk-scoped prefetch map so it does not leak into subsequent
        // non-sitemap get_permalink() calls during the same request.
        self::$primary_category_prefetch = [];

        // Add taxonomies (categories, tags, etc.)
        $taxonomies = get_taxonomies(['public' => true], 'names');

        // Apply user-configured taxonomy selection (only when settings have been explicitly saved)
        if (!empty($sitemap_settings['_configured'])) {
            if (!empty($sitemap_settings['taxonomies'])) {
                $taxonomies = array_intersect($taxonomies, (array) $sitemap_settings['taxonomies']);
            } else {
                // Configured but empty = user unchecked all taxonomies
                $taxonomies = [];
            }
        }

        // Post formats stay out even when a previously saved checkbox lists them.
        // The picker no longer offers post_format, so a stale selection must not
        // re-include format archive URLs. See docs/wiki/sitemap-post-format-exclusion.md.
        $taxonomies = array_diff($taxonomies, ['post_format']);

        foreach ($taxonomies as $taxonomy) {
            // Skip taxonomies that are set to noindex
            if ($this->is_taxonomy_noindex($taxonomy, $seo_controls)) {
                continue;
            }

            // Respect per-term category/tag selections for archive URLs too, so an
            // unchecked term's archive page does not appear in the sitemap.
            $selected_term_ids = null;
            if (!empty($sitemap_settings['_configured'])) {
                if ($taxonomy === 'category' && !empty($sitemap_settings['categories'])) {
                    $selected_term_ids = array_map('absint', (array) $sitemap_settings['categories']);
                } elseif ($taxonomy === 'post_tag' && !empty($sitemap_settings['tags'])) {
                    $selected_term_ids = array_map('absint', (array) $sitemap_settings['tags']);
                }
            }

            $terms = get_terms([
                'taxonomy' => $taxonomy,
                'hide_empty' => true,
            ]);

            if (is_wp_error($terms) || empty($terms)) {
                continue;
            }

            // Single aggregated query: most-recently-modified post per term in this taxonomy.
            $type_values = array_values($post_types);
            $lastmod_args = array_merge([$taxonomy], $type_values);
            $lastmod_rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- sitemap build read — output is transient-cached with lifecycle bust hooks; these queries run only on cache rebuilds
                $wpdb->prepare(
                    'SELECT tt.term_id, MAX(p.post_modified_gmt) AS lastmod
                     FROM ' . $wpdb->term_taxonomy . ' tt
                     INNER JOIN ' . $wpdb->term_relationships . ' tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
                     INNER JOIN ' . $wpdb->posts . " p ON p.ID = tr.object_id
                     WHERE tt.taxonomy = %s AND p.post_status = 'publish' AND p.post_type IN (" . implode(',', array_fill(0, count($type_values), '%s')) . ')
                     GROUP BY tt.term_id',
                    $lastmod_args
                ),
                ARRAY_A
            );

            $lastmod_map = [];
            if (is_array($lastmod_rows)) {
                foreach ($lastmod_rows as $row) {
                    $lastmod_map[(int) $row['term_id']] = $row['lastmod'];
                }
            }

            foreach ($terms as $term) {
                if ($selected_term_ids !== null && !in_array((int) $term->term_id, $selected_term_ids, true)) {
                    continue;
                }

                $term_link = get_term_link($term);
                if (is_wp_error($term_link)) {
                    continue;
                }

                $loc = $term_link;
                if ($headless_active) {
                    $loc = Metasync_Headless_Url_Builder::from_wp_url($term_link, '');
                    $this->tally_conversion('term:' . $taxonomy, $loc === '');
                    if ($loc === '') {
                        continue;
                    }
                }

                // Term archives obey the same rule as posts: a redirecting
                // archive URL is not advertised, its destination is.
                if ($this->is_redirect_source($term_link, $redirect_sources)) {
                    continue;
                }

                // Skip URLs that are in the exclusion list
                if (!empty($excluded_urls) && isset($excluded_urls[$term_link])) {
                    continue;
                }

                // Skip duplicate URLs
                $normalized_term_link = untrailingslashit($term_link);
                if (isset($seen_urls[$normalized_term_link])) {
                    continue;
                }

                $seen_urls[$normalized_term_link] = true;

                $lastmod = isset($lastmod_map[(int) $term->term_id])
                    ? $lastmod_map[(int) $term->term_id]
                    : current_time('mysql', 1);
                $urls[] = [
                    'loc' => $loc,
                    'lastmod' => $lastmod,
                    'priority' => '0.6',
                    'changefreq' => 'weekly',
                ];
            }

            unset($lastmod_rows, $lastmod_map, $terms);
        }

        return $urls;
    }

    /**
     * Get the sitemap filename for a given number
     *
     * @param int $number The sitemap number (1, 2, 3, etc.)
     * @return string The filename
     */
    private function get_sitemap_filename($number)
    {
        if ($number === 1) {
            return 'sitemap.xml';
        }
        return 'sitemap' . $number . '.xml';
    }

    /**
     * Generate a single sitemap file
     *
     * @param string $path The file path
     * @param array $urls Array of URL data
     * @return bool|WP_Error True on success, false when the sitemap could not be
     *                       stored, WP_Error on failure
     */
    private function generate_sitemap_file($path, $urls)
    {
        $xml_content = $this->build_sitemap_xml_string($urls);
        return $this->store_virtual_sitemap_file(basename($path), $xml_content);
    }

    /**
     * Build the sitemap XML string in memory using DOMDocument.
     *
     * @param array $urls Array of URL data
     * @return string|false XML content, '' when DOMDocument is unavailable, or
     *                      false if the document could not be serialised
     */
    private function build_sitemap_xml_string($urls)
    {
        if (!class_exists('DOMDocument')) {
            error_log('MetaSync: sitemap generation skipped — DOMDocument (php-dom extension) is not available on this server.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
            return '';
        }

        $xml = new DOMDocument('1.0', 'UTF-8');
        $xml->formatOutput = true;

        $urlset = $xml->createElement('urlset');
        $urlset->setAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $urlset->setAttribute('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $urlset->setAttribute('xsi:schemaLocation', 'http://www.sitemaps.org/schemas/sitemap/0.9 http://www.sitemaps.org/schemas/sitemap/0.9/sitemap.xsd');
        $xml->appendChild($urlset);

        foreach ($urls as $url_data) {
            $this->add_url_to_sitemap($xml, $urlset, $url_data['loc'], $url_data['lastmod'], $url_data['priority'], $url_data['changefreq']);
        }

        return $xml->saveXML();
    }

    /**
     * Build the sitemap index XML string in memory using DOMDocument.
     *
     * @param array $sitemap_files Array of sitemap file info
     * @return string|false XML content, '' when DOMDocument is unavailable, or
     *                      false if the document could not be serialised
     */
    private function build_sitemap_index_xml_string($sitemap_files)
    {
        if (!class_exists('DOMDocument')) {
            error_log('MetaSync: sitemap index generation skipped — DOMDocument (php-dom extension) is not available on this server.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
            return '';
        }

        $xml = new DOMDocument('1.0', 'UTF-8');
        $xml->formatOutput = true;

        $sitemapindex = $xml->createElement('sitemapindex');
        $sitemapindex->setAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $xml->appendChild($sitemapindex);

        foreach ($sitemap_files as $sitemap) {
            $sitemap_element = $xml->createElement('sitemap');

            $loc = $xml->createElement('loc', esc_url($sitemap['url']));
            $sitemap_element->appendChild($loc);

            if (!empty($sitemap['lastmod'])) {
                $lastmod_timestamp = strtotime($sitemap['lastmod']);
                // Legacy zero dates can parse to a pre-epoch timestamp, which
                // would serialise as an invalid negative year. lastmod is
                // optional, so omit it when the date cannot be represented.
                if ($lastmod_timestamp !== false && $lastmod_timestamp >= 0) {
                    $lastmod_formatted = gmdate('Y-m-d\TH:i:s+00:00', $lastmod_timestamp);
                    $lastmod = $xml->createElement('lastmod', $lastmod_formatted);
                    $sitemap_element->appendChild($lastmod);
                }
            }

            $sitemapindex->appendChild($sitemap_element);
        }

        return $xml->saveXML();
    }

    /**
     * Write content to a file atomically using temp file + rename.
     *
     * Both files must reside on the same filesystem/mount for rename() to be atomic.
     *
     * @param string $dir Directory for the temp file (same mount as $final_path)
     * @param string $final_path Final destination path
     * @param string $content File content to write
     * @return bool True on success, false on failure
     */

    /**
     * Unlink a file with WP_DEBUG-gated error logging instead of @ suppression.
     *
     * @param string $path File path to delete
     */
    private function safe_unlink($path)
    {
        if (file_exists($path) && !unlink($path)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- boolean return value is consumed
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('MetaSync: failed to remove temp file: ' . $path); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-gated, no secrets
            }
        }
    }

    /**
     * Remove orphaned temp files from previous crashed/timed-out generations.
     */
    private function cleanup_temp_sitemap_files()
    {
        $dirs = array_unique([dirname($this->sitemap_index_path), ABSPATH]);
        foreach ($dirs as $dir) {
            $pattern = $dir . '/metasync-sitemap-tmp-*';
            $stale_files = glob($pattern);
            if (!is_array($stale_files)) {
                continue;
            }
            foreach ($stale_files as $file) {
                $this->safe_unlink($file);
            }
        }
    }

    /**
     * Generate the sitemap index file
     *
     * @param array $sitemap_files Array of sitemap file info
     * @return bool|WP_Error True on success, false when the index could not be
     *                       stored, WP_Error on failure
     */
    private function generate_sitemap_index($sitemap_files)
    {
        $xml_content = $this->build_sitemap_index_xml_string($sitemap_files);
        return $this->store_virtual_sitemap_file('sitemap_index.xml', $xml_content);
    }

    /**
     * Get the most recent lastmod date from a chunk of URLs
     *
     * @param array $urls Array of URL data
     * @return string The most recent lastmod date
     */
    private function get_chunk_lastmod($urls)
    {
        $latest = '';
        foreach ($urls as $url) {
            if (!empty($url['lastmod']) && $url['lastmod'] > $latest) {
                $latest = $url['lastmod'];
            }
        }
        return $latest ?: current_time('mysql', 1);
    }

    /**
     * Collect normalized paths that are the source of an active redirect.
     *
     * The sitemap must not advertise a URL that immediately redirects: the
     * crawler never receives the page, only a bounce. Sources are read from
     * every redirect store that can influence this site's responses:
     *
     *  - our own redirect manager (metasync_redirections), honoring the
     *    'exact' and 'start' pattern types;
     *  - Rank Math's Redirections module (rank_math_redirections) when both
     *    the plugin and its Redirections module are active, honoring its
     *    'exact' and 'start' comparisons — a common pairing where redirects
     *    are managed in Rank Math while we generate the sitemap;
     *  - Yoast SEO Premium's per-post redirect, resolved per chunk in
     *    collect_all_urls() via the '_yoast_wpseo_redirect' post meta.
     *    (Yoast Premium's redirect-manager table — its UI-level redirects —
     *    is a separate store and is deliberately out of scope here.)
     *
     * Only deterministic pattern types are honored (exact and prefix).
     * 'contain', 'end', 'wildcard' and 'regex' patterns are deliberately
     * skipped: projecting them onto generated URLs risks false exclusions,
     * and their destinations are still listed.
     *
     * Return false from the 'metasync_sitemap_exclude_redirect_sources'
     * filter to disable the behaviour entirely (e.g. a host that wants the
     * raw publish-list back).
     *
     * @return array{exact: array<string, true>, prefix: array<string, string>} 'exact' maps
     *              normalized path => true; 'prefix' maps normalized path => itself.
     */
    private function get_redirect_source_paths()
    {
        $sources = ['exact' => [], 'prefix' => []];

        if (!apply_filters('metasync_sitemap_exclude_redirect_sources', true)) {
            return $sources;
        }

        global $wpdb;

        // Our own redirect manager.
        $metasync_table = $wpdb->prefix . 'metasync_redirections';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $metasync_table)) === $metasync_table) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- sitemap build read — output is transient-cached with lifecycle bust hooks; these queries run only on cache rebuilds
            $rows = (array) $wpdb->get_results(
                "SELECT sources_from, pattern_type FROM {$wpdb->prefix}metasync_redirections WHERE status = 'active'",
                ARRAY_A
            );
            foreach ($rows as $row) {
                $source_list = maybe_unserialize($row['sources_from']);
                if (!is_array($source_list)) {
                    continue;
                }
                $global_type = isset($row['pattern_type']) ? $row['pattern_type'] : null;
                foreach ($source_list as $source_key => $source_value) {
                    $source_key = (string) $source_key;
                    // Legacy list-format rows store the URL as the value under
                    // a numeric key ('0' => '/old'); remap for matching.
                    if (ctype_digit($source_key) && is_string($source_value) && '' !== $source_value) {
                        $source_key = $source_value;
                    }
                    $type = in_array($source_value, ['exact', 'contain', 'start', 'end', 'wildcard', 'regex'], true)
                        ? $source_value
                        : ($global_type ?: 'exact');
                    $path = $this->normalize_redirect_path($source_key);
                    if ('' === $path) {
                        continue;
                    }
                    if ('exact' === $type) {
                        // A bare-root exact source ('https://example.com' or '/')
                        // would collide with every query-string permalink on
                        // plain-permalink sites ('?p=N' normalizes to '/'),
                        // collapsing the sitemap to the homepage — never
                        // register it. A '*' in an 'exact' source is wildcard
                        // input the redirect engine treats loosely; it is not
                        // deterministic, so it is skipped like the other
                        // non-deterministic pattern types.
                        if ('/' !== $path && strpos($path, '*') === false) {
                            $sources['exact'][$path] = true;
                        }
                    } elseif ('start' === $type) {
                        $sources['prefix'][$path] = $path;
                    }
                }
            }
        }

        // Rank Math's Redirections module (free tier), when both the plugin
        // and its Redirections module are active. Rows can outlive the module
        // being switched off in Rank Math's settings, and a disabled module
        // serves no redirects — only honor the table while it is on.
        $rank_math_active = class_exists('RankMath') || defined('RANK_MATH_VERSION');
        if ($rank_math_active) {
            // Mirror Rank Math's own is_module_active(): rows can outlive the
            // module being switched off in its settings, and a disabled
            // module serves no redirects.
            $rank_math_modules = get_option('rank_math_modules', []);
            $rank_math_active = is_array($rank_math_modules) && in_array('redirections', $rank_math_modules, true);
        }
        if (apply_filters('metasync_sitemap_rank_math_active', $rank_math_active)) {
            $rank_math_table = $wpdb->prefix . 'rank_math_redirections';
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $rank_math_table)) === $rank_math_table) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- sitemap build read — output is transient-cached with lifecycle bust hooks; these queries run only on cache rebuilds
                $rows = (array) $wpdb->get_results(
                    "SELECT sources FROM {$wpdb->prefix}rank_math_redirections WHERE status = 'active'",
                    ARRAY_A
                );
                foreach ($rows as $row) {
                    $source_list = isset($row['sources']) ? maybe_unserialize($row['sources']) : null;
                    if (is_string($source_list)) {
                        // Defensive: some Rank Math builds stored JSON here.
                        $decoded = json_decode($source_list, true);
                        $source_list = is_array($decoded) ? $decoded : null;
                    }
                    if (!is_array($source_list)) {
                        continue;
                    }
                    foreach ($source_list as $entry) {
                        if (!is_array($entry) || empty($entry['pattern'])) {
                            continue;
                        }
                        $comparison = isset($entry['comparison']) ? $entry['comparison'] : 'exact';
                        $path = $this->normalize_redirect_path($entry['pattern']);
                        if ('' === $path) {
                            continue;
                        }
                        if ('exact' === $comparison) {
                            // Same bare-root guard as our own table (query-
                            // string permalinks all normalize to '/').
                            if ('/' !== $path) {
                                $sources['exact'][$path] = true;
                            }
                        } elseif ('start' === $comparison || 'start with' === $comparison) {
                            // Rank Math stores the comparison token 'start';
                            // 'start with' is tolerated defensively for forks.
                            // Prefix rules are live-matched against a slash-
                            // trimmed URI with the pattern compared as stored
                            // (Str::starts_with), so a leading slash in the
                            // stored pattern permanently disables the rule at
                            // runtime — mirror that and skip it here too, or
                            // URLs that still serve 200 would be excluded.
                            // A scheme-bearing pattern (a pasted full URL) is
                            // dead for the same reason: the runtime URI never
                            // contains the scheme or host.
                            $raw_pattern = (string) $entry['pattern'];
                            if (0 === strpos($raw_pattern, '/') || strpos($raw_pattern, '://') !== false) {
                                continue;
                            }
                            $sources['prefix'][$path] = $path;
                        }
                    }
                }
            }
        }

        return $sources;
    }

    /**
     * Normalize a URL or path for redirect-source comparison.
     *
     * Redirection stores hold paths with or without a leading slash, and
     * sometimes full URLs; generated sitemap entries are always full
     * permalinks. Reducing both sides to a bare path — leading slash, no
     * trailing slash — makes the comparison host- and scheme-agnostic.
     *
     * @param mixed $url_or_path Absolute URL or path; serialized third-party redirect data is not guaranteed to be a string, so non-strings are cast.
     * @return string Normalized path ('' when nothing usable remains, '/' for root).
     */
    private function normalize_redirect_path($url_or_path)
    {
        $path = $url_or_path;
        if (is_string($url_or_path) && strpos($url_or_path, 'http') === 0) {
            $parsed = wp_parse_url($url_or_path);
            // A bare domain ('https://example.com') is the site root.
            $path = isset($parsed['path']) ? $parsed['path'] : '/';
        }
        $path = (string) $path;
        if ('' === $path) {
            return '';
        }
        $path = '/' . ltrim($path, '/');
        $path = rtrim($path, '/');
        return ('' === $path) ? '/' : $path;
    }

    /**
     * Whether a URL is the source of a known redirect.
     *
     * @param string $url     URL as it would appear in the sitemap.
     * @param array  $sources Redirect-source sets from get_redirect_source_paths().
     * @return bool True when the URL redirects (exact match or known prefix).
     */
    private function is_redirect_source($url, $sources)
    {
        if (empty($sources['exact']) && empty($sources['prefix'])) {
            return false;
        }
        $path = $this->normalize_redirect_path($url);
        if ('' === $path) {
            return false;
        }
        if (isset($sources['exact'][$path])) {
            return true;
        }
        foreach ($sources['prefix'] as $prefix) {
            // A root prefix would match every URL and empty the sitemap —
            // treat it as unusable rather than honoring it literally.
            if ('/' !== $prefix && 0 === strpos($path, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Get SEO controls/indexation settings
     *
     * @return array The SEO controls settings
     */
    private function get_seo_controls()
    {
        if (class_exists('Metasync')) {
            return Metasync::get_option('seo_controls', []);
        }
        return get_option('metasync_seo_controls', []);
    }

    /**
     * Check if a taxonomy is set to noindex in indexation controls
     *
     * @param string $taxonomy The taxonomy name
     * @param array $seo_controls The SEO controls settings
     * @return bool True if the taxonomy should be excluded from sitemap
     */
    private function is_taxonomy_noindex($taxonomy, $seo_controls)
    {
        // Map taxonomy names to their indexation control settings
        $taxonomy_settings_map = [
            'post_tag' => 'index_tag_archives',
            'category' => 'index_category_archives',
            'post_format' => 'index_format_archives',
        ];
        
        // Check if this taxonomy has an indexation control setting
        if (isset($taxonomy_settings_map[$taxonomy])) {
            $setting_key = $taxonomy_settings_map[$taxonomy];
            $setting_value = $seo_controls[$setting_key] ?? false;
            
            // If the setting is 'true' or true, it means noindex is enabled
            // (The setting name is "index_*" but when true, it means "disable indexing")
            if ($setting_value === 'true' || $setting_value === true) {
                return true;
            }
        }
        
        return false;
    }

    /**
     * Add URL to sitemap
     *
     * @param DOMDocument $xml The XML document
     * @param DOMElement $urlset The urlset element
     * @param string $loc The URL location
     * @param string $lastmod The last modified date
     * @param string $priority The priority
     * @param string $changefreq The change frequency
     */
    private function add_url_to_sitemap($xml, $urlset, $loc, $lastmod, $priority, $changefreq)
    {
        $url = $xml->createElement('url');

        $loc_element = $xml->createElement('loc', esc_url($loc));
        $url->appendChild($loc_element);

        if (!empty($lastmod)) {
            $lastmod_timestamp = strtotime($lastmod);
            // Legacy zero dates ("0000-00-00 00:00:00") make strtotime()
            // return a pre-epoch timestamp, which would serialise as a
            // year -0001 lastmod. lastmod is optional — skip it instead.
            if ($lastmod_timestamp !== false && $lastmod_timestamp >= 0) {
                $lastmod_formatted = gmdate('Y-m-d\TH:i:s+00:00', $lastmod_timestamp);
                $lastmod_element = $xml->createElement('lastmod', $lastmod_formatted);
                $url->appendChild($lastmod_element);
            }
        }

        $changefreq_element = $xml->createElement('changefreq', $changefreq);
        $url->appendChild($changefreq_element);

        $priority_element = $xml->createElement('priority', $priority);
        $url->appendChild($priority_element);

        $urlset->appendChild($url);
    }

    /**
     * Check if sitemap index exists
     *
     * @return bool
     */
    public function sitemap_exists()
    {
        // Check virtual content first (now the primary storage path).
        $virtual_content = $this->get_virtual_sitemap_file('sitemap_index.xml');
        if (false !== $virtual_content) {
            return true;
        }

        // Check tracked sitemap files option (survives transient eviction).
        $tracked = get_option('metasync_sitemap_files', []);
        if (!empty($tracked)) {
            return true;
        }

        // Fall back to physical file for legacy installs that haven't migrated yet.
        return file_exists($this->sitemap_index_path);
    }

    /**
     * Get sitemap index content
     *
     * @return string|false
     */
    public function get_sitemap_content()
    {
        // Check virtual content first (now the primary storage path).
        $virtual_content = $this->get_virtual_sitemap_file('sitemap_index.xml');
        if (false !== $virtual_content) {
            return $virtual_content;
        }

        // Fall back to physical file for legacy installs that haven't migrated yet.
        if (file_exists($this->sitemap_index_path)) {
            return file_get_contents($this->sitemap_index_path);
        }

        return false;
    }

    /**
     * Get sitemap index URL
     *
     * @return string
     */
    public function get_sitemap_url()
    {
        return $this->sitemap_index_url;
    }

    /**
     * Get total size of all sitemap files
     *
     * @return int|false
     */
    public function get_sitemap_size()
    {
        $sitemap_files = get_option('metasync_sitemap_files', []);
        $filenames = ['sitemap_index.xml'];
        foreach (is_array($sitemap_files) ? $sitemap_files : [] as $sitemap) {
            if (!empty($sitemap['filename']) && is_string($sitemap['filename'])) {
                $filenames[] = $sitemap['filename'];
            }
        }

        $total_size = 0;
        $found_document = false;
        foreach (array_unique($filenames) as $filename) {
            // The document accessor prefers virtual/transient content and only
            // falls back to legacy physical files when no virtual copy exists.
            $content = $this->get_sitemap_document($filename);
            if (false === $content) {
                continue;
            }
            $found_document = true;
            $total_size += strlen($content);
        }

        return $found_document ? $total_size : false;
    }

    /**
     * Get last generation time
     *
     * @return string|false
     */
    public function get_last_generated_time()
    {
        return get_option('metasync_sitemap_last_generated', false);
    }

    /**
     * Count total URLs across all sitemaps
     *
     * @return int
     */
    public function count_urls()
    {
        return (int) get_option('metasync_sitemap_total_urls', 0);
    }

    /**
     * Get the list of generated sitemap files
     *
     * @return array
     */
    public function get_sitemap_files()
    {
        return get_option('metasync_sitemap_files', []);
    }

    /**
     * Get the number of sitemap files
     *
     * @return int
     */

    /**
     * Get the maximum URLs per sitemap file
     *
     * @return int
     */
    public function get_urls_per_sitemap()
    {
        return $this->urls_per_sitemap;
    }

    /**
     * Delete sitemap files (physical and virtual)
     *
     * @param string $type One of 'all', 'general', 'news', 'video'. Defaults to 'all'.
     * @return bool
     */
    public function delete_sitemap($type = 'all')
    {
        if (!in_array($type, ['all', 'general', 'news', 'video'], true)) {
            return false;
        }

        $deleted = false;

        if ('general' === $type || 'all' === $type) {
            // The collected entry list is the general sitemap as data; it goes
            // wherever the general XML goes, so the two can never disagree.
            delete_transient(self::ENTRIES_TRANSIENT);
            // And it must not come back on its own: without this marker the
            // next data read would schedule a rebuild that resurrects the
            // deleted sitemap as data while the XML stays gone.
            update_option(self::ENTRIES_DELETED_OPTION, current_time('mysql'), false);
            // Belt and braces for any rebuild already mid-crawl when the
            // delete lands: the generation bump vetoes its store even if the
            // marker write above were to fail.
            update_option(self::ENTRIES_GENERATION_OPTION, self::entries_generation() + 1, false);

            // Delete physical sitemap index
            if (file_exists($this->sitemap_index_path)) {
                @wp_delete_file($this->sitemap_index_path);
                $deleted = true;
            }

            // Delete the virtual sitemap index transient by name. sitemap_exists()
            // reads this transient directly, so it must be cleared here even when
            // metasync_sitemap_virtual_index no longer tracks it (an out-of-sync
            // index leaves the transient orphaned, which made "Delete All Sitemaps"
            // report failure while the sitemap kept being served.
            $index_tkey = 'metasync_vsm_' . md5('sitemap_index.xml');
            if (false !== get_transient($index_tkey)) {
                delete_transient($index_tkey);
                $deleted = true;
            }

            // Delete all physical sitemap files (sitemap.xml, sitemap2.xml, etc.)
            // and their virtual transients (chunks stored in memory are tracked
            // only by filename in metasync_sitemap_files).
            $sitemap_files = get_option('metasync_sitemap_files', []);
            foreach ($sitemap_files as $sitemap) {
                $filename = is_array($sitemap) && isset($sitemap['filename']) ? $sitemap['filename'] : null;
                if (null === $filename) {
                    continue;
                }
                $path = ABSPATH . $filename;
                if (file_exists($path)) {
                    @wp_delete_file($path);
                    $deleted = true;
                }
                $chunk_tkey = 'metasync_vsm_' . md5($filename);
                if (false !== get_transient($chunk_tkey)) {
                    delete_transient($chunk_tkey);
                    $deleted = true;
                }
            }

            // Delete only physical sitemap files tracked as MetaSync-owned.
            $sitemap_files = get_option('metasync_sitemap_files', []);
            $tracked_names = [];
            foreach ($sitemap_files as $sitemap) {
                if (is_array($sitemap) && !empty($sitemap['filename'])) {
                    $tracked_names[] = basename($sitemap['filename']);
                }
            }
            foreach (array_unique($tracked_names) as $filename) {
                $file = ABSPATH . $filename;
                if (preg_match('/^sitemap\d*\.xml$/', $filename) && file_exists($file)) {
                    @wp_delete_file($file);
                    $deleted = true;
                }
            }
        }

        if ('news' === $type || 'all' === $type) {
            $news_file = 'news-sitemap.xml';
            $tkey = 'metasync_vsm_' . md5($news_file);
            if (false !== get_transient($tkey)) {
                delete_transient($tkey);
                $deleted = true;
            }
            $physical = ABSPATH . $news_file;
            if (file_exists($physical)) {
                @wp_delete_file($physical);
                $deleted = true;
            }

            // Clear the news sitemap "enabled" setting so the feature gate no
            // longer reports the sitemap feature as active once the file is gone.
            // Without this, is_feature_enabled() keeps returning true (because
            // metasync_news_sitemap_settings['enabled'] persists), so the
            // "Default Behavior" robots.txt template keeps re-adding a stale
            // Sitemap: line for a sitemap that no longer serves (WP-574).
            $news_settings = get_option('metasync_news_sitemap_settings', []);
            if (is_array($news_settings) && !empty($news_settings['enabled'])) {
                $news_settings['enabled'] = false;
                update_option('metasync_news_sitemap_settings', $news_settings);
            }
        }

        if ('video' === $type || 'all' === $type) {
            $video_file = 'video-sitemap.xml';
            $tkey = 'metasync_vsm_' . md5($video_file);
            if (false !== get_transient($tkey)) {
                delete_transient($tkey);
                $deleted = true;
            }
            $physical = ABSPATH . $video_file;
            if (file_exists($physical)) {
                @wp_delete_file($physical);
                $deleted = true;
            }

            // Clear the video sitemap "enabled" setting (see the news block above).
            $video_settings = get_option('metasync_video_sitemap_settings', []);
            if (is_array($video_settings) && !empty($video_settings['enabled'])) {
                $video_settings['enabled'] = false;
                update_option('metasync_video_sitemap_settings', $video_settings);
            }
        }

        if ('general' === $type || 'all' === $type) {
            // Clear tracked virtual sitemap transients, preserving news/video
            // when deleting only the general sitemap.
            $preserved_filenames = ['news-sitemap.xml', 'video-sitemap.xml'];
            $virtual_index = get_option('metasync_sitemap_virtual_index', []);
            if (is_array($virtual_index)) {
                $remaining_index = [];
                foreach ($virtual_index as $filename => $tkey) {
                    if ('general' === $type && in_array($filename, $preserved_filenames, true)) {
                        $remaining_index[$filename] = $tkey;
                        continue;
                    }
                    if (is_string($tkey) && $tkey !== '') {
                        delete_transient($tkey);
                        $deleted = true;
                    }
                }
                if (!empty($remaining_index)) {
                    update_option('metasync_sitemap_virtual_index', $remaining_index, false);
                } else {
                    delete_option('metasync_sitemap_virtual_index');
                }
            }

            // Clear virtual content if it exists.
            // Only fully disable virtual mode when deleting all — news/video
            // still need it when only the general sitemap is removed.
            if ('all' === $type) {
                $virtual_mode = get_option('metasync_sitemap_virtual_mode', false);
                $virtual_files = get_option('metasync_sitemap_virtual', array());
                if ($virtual_mode || !empty($virtual_files)) {
                    delete_option('metasync_sitemap_virtual');
                    delete_option('metasync_sitemap_virtual_mode');
                    $deleted = true;
                }
            }

            // Clear stored options. Clearing a tracking option that was actually
            // present counts as a successful deletion — otherwise the caller shows
            // a false-negative "Failed to delete sitemaps" after the state was in
            // fact cleared.
            foreach (['metasync_sitemap_files', 'metasync_sitemap_total_urls', 'metasync_sitemap_last_generated'] as $opt_name) {
                if (false !== get_option($opt_name, false)) {
                    $deleted = true;
                }
                delete_option($opt_name);
            }
            delete_option('metasync_sitemap_stale');
            delete_option('metasync_sitemap_rebuild_failed_at');
        }

        // Keep robots.txt in sync with the sitemap state. Deleting a sitemap is
        // the inverse of generating one, so undo the robots.txt `Sitemap:` line
        // the generator added at generation time (see generate_news_sitemap(),
        // generate_video_sitemap() and update_robots_txt_sitemap()). Routing the
        // change back through the same Metasync_Robots_Txt functions means the
        // regenerated robots.txt is captured in the backup history exactly like a
        // manual save (WP-574).
        if ('general' === $type || 'all' === $type) {
            $this->remove_robots_sitemap_line($this->sitemap_index_url);
        }
        if ('news' === $type || 'all' === $type) {
            $this->remove_robots_sitemap_line(home_url('/news-sitemap.xml'));
        }
        if ('video' === $type || 'all' === $type) {
            $this->remove_robots_sitemap_line(home_url('/video-sitemap.xml'));
        }

        return $deleted;
    }

    /**
     * Remove a single MetaSync `Sitemap:` line from robots.txt, reusing the
     * robots.txt manager's own removal path.
     *
     * This is the inverse of the add/update performed when a sitemap is
     * generated. It delegates to {@see Metasync_Robots_Txt::remove_sitemap_url()},
     * which persists via write_robots_file() — so the current robots.txt is
     * backed up before the stale line is dropped, and the change shows up in the
     * backup history. A no-op (no write, no backup) when the line is not present
     * or the robots.txt manager class is unavailable.
     *
     * @param string $sitemap_url Absolute sitemap URL to remove.
     * @return void
     */
    private function remove_robots_sitemap_line($sitemap_url)
    {
        if (!class_exists('Metasync_Robots_Txt')) {
            $robots_txt_file = plugin_dir_path(dirname(__FILE__)) . 'robots-txt/class-metasync-robots-txt.php';
            if (!file_exists($robots_txt_file)) {
                return;
            }
            require_once $robots_txt_file;
        }

        Metasync_Robots_Txt::get_instance()->remove_sitemap_url($sitemap_url);
    }

    /**
     * Check if other sitemap plugins are active
     *
     * @return array Array of active sitemap plugins
     */
    public function check_active_sitemap_plugins()
    {
        // Ensure plugin.php is loaded for is_plugin_active()
        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $sitemap_plugins = [
            'wordpress-seo/wp-seo.php' => 'Yoast SEO',
            'all-in-one-seo-pack/all_in_one_seo_pack.php' => 'All in One SEO',
            'google-sitemap-generator/sitemap.php' => 'Google XML Sitemaps',
            'better-wp-google-xml-sitemaps/bwp-simple-gxs.php' => 'Better WordPress Google XML Sitemaps',
            'xml-sitemap-feed/xml-sitemap.php' => 'XML Sitemap & Google News',
            'sitemap/sitemap.php' => 'Google Sitemap Plugin',
            'rank-math/rank-math.php' => 'Rank Math SEO',
            'seo-by-rank-math/rank-math.php' => 'Rank Math SEO (Free)',
            'wordpress-seo-premium/wp-seo-premium.php' => 'Yoast SEO Premium',
        ];

        $active_plugins = [];
        foreach ($sitemap_plugins as $plugin_path => $plugin_name) {
            if (is_plugin_active($plugin_path)) {
                $active_plugins[$plugin_path] = $plugin_name;
            }
        }

        return $active_plugins;
    }

    /**
     * Disable sitemap generation from other plugins
     *
     * @return bool True if any changes were made
     */
    public function disable_other_sitemap_generators()
    {
        $changes_made = false;

        // Disable Yoast SEO sitemap
        if (class_exists('WPSEO_Options')) {
            $yoast_options = get_option('wpseo');
            if (isset($yoast_options['enable_xml_sitemap']) && $yoast_options['enable_xml_sitemap'] === true) {
                $yoast_options['enable_xml_sitemap'] = false;
                update_option('wpseo', $yoast_options);
                $changes_made = true;
            }
        }

        // Disable All in One SEO sitemap (options stored as JSON string)
        if (function_exists('aioseo')) {
            $aioseo_raw = get_option('aioseo_options');
            $aioseo_options = is_string($aioseo_raw) ? json_decode($aioseo_raw, true) : $aioseo_raw;
            if (is_array($aioseo_options) && !empty($aioseo_options['sitemap']['general']['enable'])) {
                $aioseo_options['sitemap']['general']['enable'] = false;
                update_option('aioseo_options', is_string($aioseo_raw) ? wp_json_encode($aioseo_options) : $aioseo_options);
                $changes_made = true;
            }
        }

        // Disable Rank Math sitemap
        if (class_exists('RankMath')) {
            $rank_math_modules = get_option('rank_math_modules', []);
            if (is_array($rank_math_modules) && in_array('sitemap', $rank_math_modules, true)) {
                $rank_math_modules = array_values(array_diff($rank_math_modules, ['sitemap']));
                update_option('rank_math_modules', $rank_math_modules);
                $changes_made = true;
            }
        }

        // Disable WordPress core sitemap (WP 5.5+) - Store in option for persistence
        $wp_core_disabled = get_option('metasync_disable_wp_sitemap', false);
        if (!$wp_core_disabled) {
            update_option('metasync_disable_wp_sitemap', true);
            $changes_made = true;
        }

        return $changes_made;
    }

    /**
     * Re-enable sitemap generation from other plugins
     *
     * @return bool True if any changes were made
     */
    public function enable_other_sitemap_generators()
    {
        $changes_made = false;

        // Re-enable Yoast SEO sitemap
        if (class_exists('WPSEO_Options')) {
            $yoast_options = get_option('wpseo');
            if (isset($yoast_options['enable_xml_sitemap']) && $yoast_options['enable_xml_sitemap'] === false) {
                $yoast_options['enable_xml_sitemap'] = true;
                update_option('wpseo', $yoast_options);
                $changes_made = true;
            }
        }

        // Re-enable All in One SEO sitemap (options stored as JSON string)
        if (function_exists('aioseo')) {
            $aioseo_raw = get_option('aioseo_options');
            $aioseo_options = is_string($aioseo_raw) ? json_decode($aioseo_raw, true) : $aioseo_raw;
            if (is_array($aioseo_options) && isset($aioseo_options['sitemap']['general']['enable']) && !$aioseo_options['sitemap']['general']['enable']) {
                $aioseo_options['sitemap']['general']['enable'] = true;
                update_option('aioseo_options', is_string($aioseo_raw) ? wp_json_encode($aioseo_options) : $aioseo_options);
                $changes_made = true;
            }
        }

        // Re-enable Rank Math sitemap
        if (class_exists('RankMath')) {
            $rank_math_modules = get_option('rank_math_modules', []);
            if (is_array($rank_math_modules) && !in_array('sitemap', $rank_math_modules, true)) {
                $rank_math_modules[] = 'sitemap';
                update_option('rank_math_modules', $rank_math_modules);
                $changes_made = true;
            }
        }

        // Re-enable WordPress core sitemap (WP 5.5+)
        $wp_core_disabled = get_option('metasync_disable_wp_sitemap', false);
        if ($wp_core_disabled) {
            delete_option('metasync_disable_wp_sitemap');
            $changes_made = true;
        }

        return $changes_made;
    }

    /**
     * Setup automatic sitemap updates on post changes
     */
    public function setup_auto_update_hooks()
    {
        // Post hooks
        add_action('save_post', [$this, 'auto_update_sitemap'], 10, 2);
        add_action('delete_post', [$this, 'auto_update_sitemap_simple']);
        add_action('trashed_post', [$this, 'auto_update_sitemap_simple']);
        add_action('untrashed_post', [$this, 'auto_update_sitemap_simple']);

        // Term hooks
        add_action('created_term', [$this, 'auto_update_sitemap_simple']);
        add_action('edited_term', [$this, 'auto_update_sitemap_simple']);
        add_action('delete_term', [$this, 'auto_update_sitemap_simple']);

        // News sitemap auto-update on post save
        add_action('save_post', [$this, 'auto_update_news_sitemap'], 10, 2);

        // Video sitemap auto-update on post save
        add_action('save_post', [$this, 'auto_update_video_sitemap'], 10, 2);
    }

    /**
     * Auto update sitemap on post save
     *
     * @param int $post_id The post ID
     * @param WP_Post $post The post object
     */
    public function auto_update_sitemap($post_id, $post)
    {
        // Check if auto-update is enabled
        if (!get_option('metasync_sitemap_auto_update', false)) {
            return;
        }

        // Avoid auto-updates during autosave, revisions, or drafts
        if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
            return;
        }

        // Get post object if not provided (some hooks don't pass it)
        if (empty($post)) {
            $post = get_post($post_id);
        }

        // Validate post object exists
        if (!$post || !is_object($post)) {
            return;
        }

        // Only update for published posts
        if ($post->post_status !== 'publish') {
            return;
        }

        // A save only marks the cached sitemap out of date. The next request
        // for a sitemap URL rebuilds through regenerate-on-miss.
        $this->bust_sitemap_cache();
    }

    /**
     * Auto update sitemap (simple version for hooks without post object)
     */
    public function auto_update_sitemap_simple($post_id = 0)
    {
        if (!get_option('metasync_sitemap_auto_update', false)) {
            return;
        }

        if ($post_id) {
            if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
                return;
            }
            $post = get_post($post_id);
            if ($post && $post->post_status === 'auto-draft') {
                return;
            }
        }

        $this->bust_sitemap_cache();
    }

    /**
     * Update robots.txt with the sitemap index URL
     *
     * @return array Result with 'success' boolean and 'action' string
     */
    public function update_robots_txt_sitemap()
    {
        if ($this->headless_active()) {
            return [
                'success' => true,
                'action'  => 'skipped',
            ];
        }

        // Load the robots.txt class if not already loaded
        if (!class_exists('Metasync_Robots_Txt')) {
            $robots_txt_file = plugin_dir_path(dirname(__FILE__)) . 'robots-txt/class-metasync-robots-txt.php';
            if (file_exists($robots_txt_file)) {
                require_once $robots_txt_file;
            } else {
                return [
                    'success' => false,
                    'action' => 'error',
                    'message' => esc_html__('Robots.txt management class not found.', 'metasync')
                ];
            }
        }

        // Get the robots.txt instance and update the sitemap index URL
        $robots_txt = Metasync_Robots_Txt::get_instance();
        return $robots_txt->update_sitemap_url($this->sitemap_index_url);
    }

    /**
     * Check if robots.txt advertises the sitemap the way this plugin intends
     *
     * @return bool True if robots.txt is in the intended state (which under
     *              headless mode means the sitemap line is absent)
     */
    public function robots_has_sitemap_url()
    {
        // Under headless the plugin deliberately never writes the `Sitemap:`
        // line (see update_robots_txt_sitemap() above), and retracts one left
        // over from before the switch — the sitemap XML only exists on this
        // backend, and the public frontend serves its own robots.txt. Absent is
        // therefore the correct state, so report it as correct. Falling through
        // to the content check would report "missing" on every headless site,
        // permanently and with no action that could ever clear it: the only
        // remediation, update_robots_txt_sitemap(), returns 'skipped'.
        //
        // A line left behind by an earlier non-headless generation is not this
        // check's problem: retract_stale_robots_sitemap_lines() drops it when
        // the settings change, and strip_disabled_sitemap_lines() keeps it out
        // of the served content.
        if ($this->headless_active()) {
            return true;
        }

        // Load the robots.txt class if not already loaded
        if (!class_exists('Metasync_Robots_Txt')) {
            $robots_txt_file = plugin_dir_path(dirname(__FILE__)) . 'robots-txt/class-metasync-robots-txt.php';
            if (file_exists($robots_txt_file)) {
                require_once $robots_txt_file;
            } else {
                return false;
            }
        }

        $robots_txt = Metasync_Robots_Txt::get_instance();
        return $robots_txt->has_sitemap_url($this->sitemap_index_url);
    }

    /**
     * Generate the news sitemap.
     *
     * @return bool True on success, false on failure.
     */
    public function generate_news_sitemap()
    {
        require_once plugin_dir_path(__FILE__) . 'class-metasync-sitemap-news.php';

        $news = new Metasync_Sitemap_News();
        $xml = $news->generate();

        if (false === $xml) {
            return false;
        }

        // Only advertise the sitemap once it is actually stored — otherwise
        // robots.txt and the Google ping point at content that cannot be served.
        if (false === $this->store_virtual_sitemap_file('news-sitemap.xml', $xml)) {
            return false;
        }
        $this->clear_sitemap_family_stale('news');

        if (!$this->headless_active()) {
            // Add to robots.txt
            if (!class_exists('Metasync_Robots_Txt')) {
                $robots_txt_file = plugin_dir_path(dirname(__FILE__)) . 'robots-txt/class-metasync-robots-txt.php';
                if (file_exists($robots_txt_file)) {
                    require_once $robots_txt_file;
                }
            }

            if (class_exists('Metasync_Robots_Txt')) {
                $robots_txt = Metasync_Robots_Txt::get_instance();
                $robots_txt->add_sitemap_url(home_url('/news-sitemap.xml'));
            }

            // Ping Google
            $news->ping_google(home_url('/news-sitemap.xml'));
        }

        do_action('metasync_sitemap_changed');

        return true;
    }

    /**
     * Generate the video sitemap.
     *
     * @return bool True on success, false on failure.
     */
    public function generate_video_sitemap()
    {
        require_once plugin_dir_path(__FILE__) . 'class-metasync-sitemap-video.php';

        $video = new Metasync_Sitemap_Video();
        $xml = $video->generate();

        if (false === $xml) {
            return false;
        }

        // Same as the news sitemap: only advertise it once it is actually stored.
        if (false === $this->store_virtual_sitemap_file('video-sitemap.xml', $xml)) {
            return false;
        }
        $this->clear_sitemap_family_stale('video');

        // Record why entries were left out, so the admin screen can name the
        // actual cause instead of reporting a bare "0 URLs", which reads as
        // "this is normal" even on a site full of videos.
        //
        // Written AFTER the store succeeds: diagnostics that describe a
        // sitemap which was never published would be reported against the
        // older document still being served.
        update_option(
            'metasync_video_sitemap_diagnostics',
            [
                'skipped_no_thumbnail'         => $video->get_skipped_no_thumbnail_count(),
                'skipped_no_thumbnail_ids'      => $video->get_skipped_no_thumbnail_post_ids(),
                'skipped_no_thumbnail_videos'  => $video->get_skipped_no_thumbnail_video_count(),
                'skipped_partial_no_thumbnail' => $video->get_skipped_partial_no_thumbnail_count(),
                'skipped_duplicate_thumbnail'  => $video->get_skipped_duplicate_thumbnail_count(),
                'generated_at'                 => current_time('mysql'),
            ],
            false
        );

        if (!$this->headless_active()) {
            // Add to robots.txt
            if (!class_exists('Metasync_Robots_Txt')) {
                $robots_txt_file = plugin_dir_path(dirname(__FILE__)) . 'robots-txt/class-metasync-robots-txt.php';
                if (file_exists($robots_txt_file)) {
                    require_once $robots_txt_file;
                }
            }

            if (class_exists('Metasync_Robots_Txt')) {
                $robots_txt = Metasync_Robots_Txt::get_instance();
                $robots_txt->add_sitemap_url(home_url('/video-sitemap.xml'));
            }
        }

        do_action('metasync_sitemap_changed');

        return true;
    }

    /**
     * Auto-update news sitemap on post save.
     *
     * @param int     $post_id The post ID.
     * @param WP_Post $post    The post object.
     */
    public function auto_update_news_sitemap($post_id, $post)
    {
        $settings = get_option('metasync_news_sitemap_settings', []);
        if (empty($settings['enabled'])) {
            return;
        }

        // Skip autosave and revisions
        if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
            return;
        }

        if (empty($post)) {
            $post = get_post($post_id);
        }

        if (!$post || !is_object($post)) {
            return;
        }

        if ($post->post_status !== 'publish') {
            return;
        }

        // Only regenerate if the post was modified within the last 2 days
        $post_time = strtotime($post->post_modified_gmt);
        $cutoff = strtotime('-2 days');
        if (false === $post_time || false === $cutoff || $post_time < $cutoff) {
            return;
        }

        $this->bust_sitemap_cache();
    }

    /**
     * Auto-update video sitemap on post save.
     *
     * @param int     $post_id The post ID.
     * @param WP_Post $post    The post object.
     */
    public function auto_update_video_sitemap($post_id, $post)
    {
        $settings = get_option('metasync_video_sitemap_settings', []);
        if (empty($settings['enabled'])) {
            return;
        }

        // Skip autosave and revisions
        if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
            return;
        }

        if (empty($post)) {
            $post = get_post($post_id);
        }

        if (!$post || !is_object($post)) {
            return;
        }

        if ($post->post_status !== 'publish') {
            return;
        }

        // Only regenerate if the post type is included in video sitemap settings
        $post_types = !empty($settings['post_types']) ? (array) $settings['post_types'] : ['post', 'page'];
        if (!in_array($post->post_type, $post_types, true)) {
            return;
        }

        $this->bust_sitemap_cache();
    }

    /**
     * How long a stored sitemap document stays valid.
     *
     * Most sitemaps describe content that only changes when the site changes,
     * and bust_sitemap_cache() already clears them on any post or term edit,
     * so a long TTL is right for them.
     *
     * The news sitemap is different: Google News only accepts entries from the
     * last 48 hours, and the generator applies that window once, at build
     * time, via a `date_query`. Nothing re-evaluates it as the clock advances.
     * On a quiet site — a publisher pausing over a weekend, or any stretch
     * with no content edits to trigger a bust — a 30-day cache kept
     * advertising Friday's articles as news well past the window Google
     * accepts. Expiring inside that window hands the next request to the
     * existing regenerate-on-miss path, which rebuilds with a fresh
     * `date_query`. No cron needed.
     *
     * @param string $filename The sitemap filename.
     * @return int TTL in seconds.
     */
    private function get_sitemap_cache_ttl($filename)
    {
        if ('news-sitemap.xml' === $filename) {
            // Comfortably inside the 48-hour window, so a served document is
            // always rebuilt while its own entries are still eligible.
            // Expressed in DAY_IN_SECONDS because that is the only time
            // constant this class relies on being defined.
            return (int) (DAY_IN_SECONDS / 4);
        }

        return 30 * DAY_IN_SECONDS;
    }

    /**
     * Transient key for a virtual sitemap document.
     *
     * Staging keys keep a rebuild off the live serve path until every
     * document in the set has been stored.
     *
     * @param string $filename Sitemap basename.
     * @param bool   $staging  Whether to use the staging namespace.
     * @return string
     */
    private function virtual_sitemap_cache_key($filename, $staging = false)
    {
        $prefix = $staging ? 'metasync_vsm_stg_' : 'metasync_vsm_';
        return $prefix . md5($filename);
    }

    /**
     * Promote staged sitemap documents to live keys after a successful rebuild.
     *
     * Live transients stay readable until this swap. A failed swap leaves the
     * previous documents in place.
     *
     * @param string[] $filenames Filenames written during this rebuild.
     * @param array    $sitemap_files New general sitemap file list.
     * @return bool
     */
    private function commit_staged_sitemaps($filenames, $sitemap_files)
    {
        $ttl_by_file = array();
        foreach ($filenames as $filename) {
            if ('' === $filename) {
                continue;
            }
            $staged_key = $this->virtual_sitemap_cache_key($filename, true);
            $content = get_transient($staged_key);
            if (false === $content || '' === $content) {
                $this->discard_staged_sitemaps($filenames);
                return false;
            }
            $ttl_by_file[$filename] = $content;
        }

        $index = get_option('metasync_sitemap_virtual_index', array());
        if (!is_array($index)) {
            $index = array();
        }

        // The live XML is about to change, so any collected entry list is
        // about to become a snapshot of the previous catalog. Drop it BEFORE
        // the swap, not after the option writes below: a fatal between the
        // swap and a later drop would otherwise leave fresh XML cached
        // alongside pre-rebuild entries with no pending bust — stale data
        // served until a TTL lapses. Dropped here, the same crash leaves the
        // data surface with no answer at all, which is the safe state; the
        // caller re-stores the fresh list once the commit returns.
        delete_transient(self::ENTRIES_TRANSIENT);

        foreach ($ttl_by_file as $filename => $content) {
            $live_key = $this->virtual_sitemap_cache_key($filename, false);
            $stored = set_transient($live_key, $content, $this->get_sitemap_cache_ttl($filename));
            if (false === $stored && get_transient($live_key) !== $content) {
                $this->discard_staged_sitemaps($filenames);
                return false;
            }
            $index[$filename] = $live_key;
        }

        $preserved = array('news-sitemap.xml', 'video-sitemap.xml');
        $keep = array_merge($filenames, $preserved);
        foreach (array_keys($index) as $existing) {
            if (!in_array($existing, $keep, true)) {
                delete_transient($this->virtual_sitemap_cache_key($existing, false));
                unset($index[$existing]);
            }
        }

        update_option('metasync_sitemap_virtual_index', $index, false);
        update_option('metasync_sitemap_virtual_mode', true, false);
        $stale = get_option('metasync_sitemap_stale', array());
        if (!is_array($stale)) {
            $stale = array();
        }
        $stale['general'] = false;
        update_option('metasync_sitemap_stale', $stale, false);
        $this->clear_rebuild_failure('general');
        $this->staging_commit_succeeded = true;
        $this->discard_staged_sitemaps($filenames);

        return true;
    }

    /**
     * Drop staging transients for a rebuild that failed or was swapped in.
     *
     * @param string[] $filenames Filenames written during this rebuild.
     * @return void
     */
    private function discard_staged_sitemaps($filenames)
    {
        foreach ($filenames as $filename) {
            if ('' === $filename) {
                continue;
            }
            delete_transient($this->virtual_sitemap_cache_key($filename, true));
        }
    }

    /**
     * Store virtual sitemap file content using individual transients.
     *
     * The transient is the only durable copy of a virtual sitemap, so a failed
     * write means the site has no sitemap to serve. Report that to the caller
     * instead of claiming success.
     *
     * @param string $filename The sitemap filename (e.g., 'sitemap.xml', 'sitemap_index.xml')
     * @param string $content The XML content
     * @return bool True on success, false when the content could not be stored
     */
    public function store_virtual_sitemap_file($filename, $content)
    {
        $cache_key = $this->virtual_sitemap_cache_key($filename, $this->staging_virtual_writes);
        $stored = set_transient($cache_key, $content, $this->get_sitemap_cache_ttl($filename));

        if (false === $stored) {
            // set_transient() also returns false when the stored value is
            // unchanged, because update_option() short-circuits identical
            // values. Only treat this as a failure when the content cannot be
            // read back.
            $stored = (get_transient($cache_key) === $content);
        }

        if (false === $stored) {
            error_log('MetaSync: failed to store virtual sitemap "' . $filename . '" — the sitemap will not be served.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
            return false;
        }

        if ($this->staging_virtual_writes) {
            $this->staged_sitemap_filenames[] = $filename;
            // Staging writes must not replace the live index until every
            // document in the rebuild is stored.
            return true;
        }

        // Track which virtual sitemaps exist
        $index = get_option('metasync_sitemap_virtual_index', []);
        $index[$filename] = $cache_key;
        update_option('metasync_sitemap_virtual_index', $index, false);
        update_option('metasync_sitemap_virtual_mode', true, false);
        return true;
    }

    /**
     * Get virtual sitemap file content from transient.
     *
     * @param string $filename The sitemap filename
     * @return string|false Content or false if not found
     */
    private function get_virtual_sitemap_file($filename)
    {
        $cache_key = $this->virtual_sitemap_cache_key($filename, false);
        $content = get_transient($cache_key);

        if (false !== $content) {
            return $content;
        }

        // Fallback: check legacy option storage for backward compatibility
        $virtual_sitemaps = get_option('metasync_sitemap_virtual', []);
        if (isset($virtual_sitemaps[$filename])) {
            // Migrate to transient
            $this->store_virtual_sitemap_file($filename, $virtual_sitemaps[$filename]);
            unset($virtual_sitemaps[$filename]);
            if (empty($virtual_sitemaps)) {
                delete_option('metasync_sitemap_virtual');
            } else {
                update_option('metasync_sitemap_virtual', $virtual_sitemaps, false);
            }
            return get_transient($cache_key);
        }

        return false;
    }

    /**
     * Single source of truth for a sitemap document's content.
     *
     * Every consumer — the served route, the admin status tiles, the MCP
     * tools — must read through this accessor. They used to each implement
     * their own precedence and disagreed: the served route preferred the
     * physical file while the admin screen preferred the transient, so a site
     * holding both counted one document in the dashboard and handed crawlers
     * the other. No amount of regeneration reconciles that, because each side
     * keeps reading its own preferred copy.
     *
     * Transients win. Virtual mode is the supported storage model — the
     * generator has written nothing to disk since the physical writer was
     * retired — so a file at ABSPATH is always a foreign artifact: a host
     * backup/restore, a rollback to an older build, or a hand-placed copy.
     * Rather than let it shadow live content, absorb it the way activation's
     * migration would have: adopt it only when we have no transient, and
     * remove it once its content is safely stored.
     *
     * @param string $filename The sitemap filename (e.g. 'news-sitemap.xml').
     * @return string|false Content, or false when no source holds this file.
     */
    public function get_sitemap_document($filename)
    {
        $content = $this->get_virtual_sitemap_file($filename);
        if (false !== $content) {
            // A physical copy alongside live virtual content is exactly the
            // divergence that made the dashboard and crawlers disagree. The
            // transient is authoritative, so retire the file.
            $this->absorb_physical_sitemap($filename, false);
            return $content;
        }

        // No transient: a physical file is the only copy left, so adopt it
        // instead of reporting the sitemap missing.
        return $this->absorb_physical_sitemap($filename, true);
    }

    /**
     * Reconcile a stray physical sitemap file with virtual storage.
     *
     * Activation runs metasync_migrate_physical_sitemaps() once, so any file
     * appearing afterwards used to shadow the transient forever. Calling this
     * from the read path closes that window: the file is either adopted (when
     * it is the only copy) or removed (when a transient already holds the
     * live document).
     *
     * @param string $filename The sitemap filename.
     * @param bool   $adopt    Store the file's content before removing it.
     * @return string|false Adopted content, or false when nothing was adopted.
     */
    private function absorb_physical_sitemap($filename, $adopt)
    {
        // Reject traversal before touching the filesystem: $filename reaches
        // the served route from a query var.
        $basename = basename($filename);
        if ($basename !== $filename || '' === $basename) {
            return false;
        }

        $physical_path = ABSPATH . $basename;
        if (!file_exists($physical_path) || !is_readable($physical_path)) {
            return false;
        }

        if (!$adopt) {
            $this->safe_unlink($physical_path);
            return false;
        }

        $content = file_get_contents($physical_path);
        if (false === $content) {
            return false;
        }

        // Only drop the file once its content is durably stored, so a failed
        // write can never destroy the site's last copy of the sitemap.
        if ($this->store_virtual_sitemap_file($basename, $content)) {
            $this->safe_unlink($physical_path);
        }

        return $content;
    }

    /**
     * Absorb stray physical sitemap files, from a hook that always runs PHP.
     *
     * get_sitemap_document() reconciles a stray file whenever something reads
     * that document, but on Apache the one request that most needs it never
     * arrives: WordPress' rewrite block ends with
     * `RewriteCond %{REQUEST_FILENAME} !-f`, so a physical news-sitemap.xml at
     * ABSPATH is served straight off disk and index.php is never loaded. The
     * file would then shadow live content until an admin happened to open the
     * XML Sitemap screen. Running from `init` means any page view on the site
     * closes the window instead.
     *
     * Kept deliberately cheap, because this runs on ordinary requests:
     *
     *  - throttled to once per hour per site via a transient, so the common
     *    case costs one cache read and nothing else;
     *  - only ever looks at the handful of filenames MetaSync itself owns —
     *    never a glob, and never a third-party provider's sitemap;
     *  - stats the filesystem before reading any transient, so a site with no
     *    stray files (the normal state) does a few file_exists() calls an hour
     *    and no document reads at all;
     *  - self-limiting, since absorbing a file removes it.
     *
     * @return void
     */
    public function absorb_stray_physical_sitemaps()
    {
        // This sweep is deliberately read/reconcile-only: it only handles
        // filenames already owned by MetaSync and is throttled below.
        // It must remain available on frontend requests because Apache may
        // otherwise serve a stale physical sitemap before WordPress routing.

        // Cheap cross-request throttle. A miss here is the only path that
        // touches the filesystem. Expressed in DAY_IN_SECONDS because that is
        // the only time constant this class relies on being defined.
        $throttle_key = 'metasync_sitemap_absorb_sweep';
        if (false !== get_transient($throttle_key)) {
            return;
        }
        set_transient($throttle_key, 1, (int) (DAY_IN_SECONDS / 24));

        foreach ($this->get_owned_sitemap_filenames() as $filename) {
            // Stat first: the overwhelmingly common case is that no stray file
            // exists, and that must not cost a transient read per filename.
            if (!file_exists(ABSPATH . $filename)) {
                continue;
            }

            // Reading through the accessor is what performs the reconciliation:
            // it adopts the file when it is the only copy and removes it when a
            // transient already holds the live document.
            $this->get_sitemap_document($filename);
        }
    }

    /**
     * The sitemap filenames MetaSync itself serves.
     *
     * Used by the absorption sweep so it can never disturb a file belonging to
     * another sitemap provider. News and video are fixed; the general sitemap's
     * chunk names come from our own tracking option and the virtual index,
     * which together describe every document this plugin has produced.
     *
     * @return string[] Unique basenames, no paths.
     */
    private function get_owned_sitemap_filenames()
    {
        $names = array('news-sitemap.xml', 'video-sitemap.xml', 'sitemap.xml', 'sitemap_index.xml');

        $tracked = get_option('metasync_sitemap_files', array());
        if (is_array($tracked)) {
            foreach ($tracked as $file) {
                if (is_array($file) && !empty($file['filename']) && is_string($file['filename'])) {
                    $names[] = $file['filename'];
                }
            }
        }

        $virtual_index = get_option('metasync_sitemap_virtual_index', array());
        if (is_array($virtual_index)) {
            foreach (array_keys($virtual_index) as $filename) {
                if (is_string($filename) && '' !== $filename) {
                    $names[] = $filename;
                }
            }
        }

        // basename() guards against a tracking option that somehow carries a
        // path; absorb_physical_sitemap() rejects those anyway.
        return array_unique(array_map('basename', $names));
    }

    /**
     * Check if virtual mode is active
     *
     * @return bool True if virtual mode is active
     */
    public function is_virtual_mode()
    {
        return get_option('metasync_sitemap_virtual_mode', false) === true;
    }

    /**
     * Serve sitemap files via template_redirect.
     *
     * Resolves the requested sitemap filename in two ways: first via the
     * `metasync_sitemap` query var populated by our rewrite rules (the primary
     * path), and second via REQUEST_URI parsing (kept as a fallback for sites
     * with rewrites disabled). Content is read through get_sitemap_document(),
     * the shared accessor the admin screen and MCP tools also use, so every
     * consumer reports the same document. It streams from PHP rather than
     * leaving static files to the web server, which is unsafe because some
     * nginx configurations 403 static .xml files.
     */
    public function serve_virtual_sitemap()
    {
        if (is_admin()) {
            return;
        }

        $filename = '';

        // Whether our own rewrite rule claimed this URL. Only those requests may
        // be hard-404'd when no sitemap exists — see the miss handling below.
        $matched_rewrite = false;

        // Primary path: query var set by our rewrite rule.
        $qv = get_query_var('metasync_sitemap');
        if (!empty($qv)) {
            $filename = sanitize_file_name($qv);
            if (!preg_match('/^(news-|video-)?sitemap(_index)?\d*\.xml$/', $filename)) {
                return;
            }
            $matched_rewrite = true;
        } else {
            // Fallback path: REQUEST_URI regex for sites where rewrite rules are
            // not engaged (e.g. pretty permalinks disabled or pre-flush state).
            $request_uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
            $request_uri = strtok($request_uri, '?');

            $sitemap_pattern = '/\/((news-|video-)?sitemap(_index)?\d*\.xml)$/';
            if (!preg_match($sitemap_pattern, $request_uri, $matches)) {
                return;
            }

            $filename = $matches[1];
        }

        if (empty($filename)) {
            return;
        }

        // Read through the shared accessor so the served document and the
        // admin status tiles can never derive from different sources. It also
        // absorbs a stray physical file at ABSPATH — we cannot rely on the web
        // server to serve one anyway: on some nginx configurations direct .xml
        // requests are 403'd before PHP is involved.
        $virtual_content = $this->get_sitemap_document($filename);
        $rebuild_in_progress = false;
        $previous_content = (false !== $virtual_content) ? $virtual_content : false;
        $needs_rebuild = $this->sitemaps_are_stale($filename) || false === $virtual_content;

        // Regenerate-on-miss or after a save marked the sitemap stale. The
        // previous copy stays readable until a successful swap.
        // Only take the lock when this request could actually rebuild something.
        // A request for a file we do not know (e.g. /sitemap99.xml) must not
        // hold up real rebuilds.
        $rebuild_target = $needs_rebuild ? $this->get_rebuild_target($filename) : '';

        // After a failed rebuild, stop retrying on every request. Keep serving
        // the old copy (or 503 when there is none) until the pause runs out.
        if ('' !== $rebuild_target && $this->rebuild_is_cooling_down($filename)) {
            $rebuild_target = '';
            $rebuild_in_progress = true;
        }

        if ('' !== $rebuild_target) {
            $lock_name = 'metasync_vsm_rebuild_lock';
            if ($this->acquire_regen_lock($lock_name)) {
                $this->hold_rebuild_lock($lock_name);
                try {
                    if ($this->sitemaps_are_stale($filename) || false === $this->get_virtual_sitemap_file($filename)) {
                        if ('news' === $rebuild_target) {
                            $this->generate_news_sitemap();
                        } elseif ('video' === $rebuild_target) {
                            $this->generate_video_sitemap();
                        } else {
                            // Judge the rebuild by its own result, not by whether the
                            // requested file exists afterwards: a save during the
                            // rebuild, or a chunk that no longer exists, is not a
                            // failure. A site with no content is not one either.
                            $result = $this->generate_sitemap();
                            $is_empty_site = is_wp_error($result) && 'no_urls' === $result->get_error_code();
                            if (!$is_empty_site && (false === $result || is_wp_error($result))) {
                                $this->record_rebuild_failure($filename);
                                $rebuild_in_progress = true;
                            }
                        }
                    }
                    $virtual_content = $this->get_virtual_sitemap_file($filename);
                    if (false === $virtual_content && false !== $previous_content) {
                        $virtual_content = $previous_content;
                    }
                } catch (Throwable $rebuild_error) {
                    unset($rebuild_error);
                    $this->record_rebuild_failure($filename);
                    $rebuild_in_progress = true;
                    if (false !== $previous_content) {
                        $virtual_content = $previous_content;
                    }
                } finally {
                    $this->release_rebuild_lock($lock_name);
                }
            } else {
                $rebuild_in_progress = true;
                if (false !== $previous_content) {
                    $virtual_content = $previous_content;
                } else {
                    $deadline = microtime(true) + 15;
                    do {
                        usleep(250000);
                        $virtual_content = $this->get_virtual_sitemap_file($filename);
                    } while (false === $virtual_content && microtime(true) < $deadline);
                }
            }
        }

        if (false === $virtual_content) {
            if ($matched_rewrite && !empty($rebuild_in_progress)) {
                $this->serve_rebuild_unavailable();
            }
            if ($matched_rewrite) {
                metasync_discard_buffered_output();
                status_header(404);
                nocache_headers();
                header('X-Robots-Tag: noindex');
                exit;
            }

            return;
        }

        metasync_discard_buffered_output();
        header('Content-Type: application/xml; charset=utf-8');
        header('X-Robots-Tag: noindex');
        status_header(200);
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML sitemap document served as application/xml; entries are escaped upstream by the sitemap builder
        echo $virtual_content;
        exit;
    }

    /**
     * Atomically acquire the regenerate-on-miss lock for a sitemap file.
     *
     * A plain set_transient() cannot arbitrate a race: whether it adds or
     * updates is not atomic, so simultaneous requests can all believe they
     * won. add_option() performs a unique-key INSERT, which the database
     * serializes, so exactly one request acquires the lock even on installs
     * without a persistent object cache.
     *
     * The option value is the acquisition timestamp. A rebuild that crashes
     * without releasing would otherwise pin the sitemap forever, so an
     * attempt against a lock older than the TTL clears it and retries.
     *
     * @param string $lock_name Full option name for the lock.
     * @return bool True when this request acquired the lock.
     */
    private function acquire_regen_lock($lock_name)
    {
        $existing = get_option($lock_name);
        if (false !== $existing) {
            if ((int) $existing >= time() - 300) {
                return false;
            }
            // Expired lock from a crashed rebuild: clear it and try to win
            // the INSERT below.
            delete_option($lock_name);
        }
        return (bool) add_option($lock_name, time(), '', false);
    }

    /**
     * Remember the rebuild lock so a fatal request still releases it.
     *
     * @param string $lock_name Option name holding the lock.
     * @return void
     */
    private function hold_rebuild_lock($lock_name)
    {
        $this->active_rebuild_lock = $lock_name;
        if (empty($this->rebuild_lock_shutdown_registered)) {
            $this->rebuild_lock_shutdown_registered = true;
            add_action('shutdown', array($this, 'release_held_rebuild_lock'), 0);
        }
    }

    /**
     * Release a rebuild lock from a shutdown callback.
     *
     * @return void
     */
    public function release_held_rebuild_lock()
    {
        if (!empty($this->active_rebuild_lock)) {
            $this->release_rebuild_lock($this->active_rebuild_lock);
        }
    }

    /**
     * Drop the rebuild lock. Safe to call more than once.
     *
     * @param string $lock_name Option name holding the lock.
     * @return void
     */
    private function release_rebuild_lock($lock_name)
    {
        delete_option($lock_name);
        if ($this->active_rebuild_lock === $lock_name) {
            $this->active_rebuild_lock = null;
        }
    }

    /**
     * Serve 503 + Retry-After when a rebuild is in progress and there is
     * no previous sitemap copy to return.
     *
     * @return void
     */
    private function serve_rebuild_unavailable()
    {
        metasync_discard_buffered_output();
        status_header(503);
        nocache_headers();
        header('Retry-After: 30');
        header('X-Robots-Tag: noindex');
        exit;
    }

    /**
     * Sitemap family (general, news or video) a filename belongs to.
     *
     * @param string $filename Sitemap basename.
     * @return string
     */
    private function get_sitemap_family($filename)
    {
        if (strpos($filename, 'news-') === 0) {
            return 'news';
        }
        if (strpos($filename, 'video-') === 0) {
            return 'video';
        }
        return 'general';
    }

    /**
     * Remember that a request-time rebuild failed, so the next requests do not
     * each retry the whole build.
     *
     * @param string $filename Sitemap basename that was being rebuilt.
     * @return void
     */
    private function record_rebuild_failure($filename)
    {
        $failures = get_option('metasync_sitemap_rebuild_failed_at', array());
        if (!is_array($failures)) {
            $failures = array();
        }
        $failures[$this->get_sitemap_family($filename)] = time();
        update_option('metasync_sitemap_rebuild_failed_at', $failures, false);
    }

    /**
     * Forget a recorded rebuild failure after a successful rebuild.
     *
     * @param string $family general, news or video.
     * @return void
     */
    private function clear_rebuild_failure($family)
    {
        $failures = get_option('metasync_sitemap_rebuild_failed_at', array());
        if (is_array($failures) && isset($failures[$family])) {
            unset($failures[$family]);
            update_option('metasync_sitemap_rebuild_failed_at', $failures, false);
        }
    }

    /**
     * Whether a rebuild for this file failed recently enough that requests
     * should not try again yet.
     *
     * @param string $filename Sitemap basename.
     * @return bool
     */
    private function rebuild_is_cooling_down($filename)
    {
        $failures = get_option('metasync_sitemap_rebuild_failed_at', array());
        $family = $this->get_sitemap_family($filename);
        if (!is_array($failures) || empty($failures[$family])) {
            return false;
        }
        $pause = (int) apply_filters('metasync_sitemap_rebuild_retry_pause', 300);
        return (int) $failures[$family] > time() - $pause;
    }

    /**
     * Which generator a request-time rebuild of this file would run.
     *
     * @param string $filename Requested sitemap basename.
     * @return string 'news', 'video' or 'general', or '' when there is nothing
     *                to rebuild for this file (feature off, or unknown file).
     */
    private function get_rebuild_target($filename)
    {
        if ($filename === 'news-sitemap.xml') {
            $settings = get_option('metasync_news_sitemap_settings', array());
            return !empty($settings['enabled']) ? 'news' : '';
        }
        if ($filename === 'video-sitemap.xml') {
            $settings = get_option('metasync_video_sitemap_settings', array());
            return !empty($settings['enabled']) ? 'video' : '';
        }
        if (!$this->is_sitemap_enabled()) {
            return '';
        }
        $known_files = get_option('metasync_sitemap_files', []);
        $known_names = array_column($known_files, 'filename');
        $known_names[] = 'sitemap_index.xml';
        if (in_array($filename, $known_names, true) || $this->should_rebuild_empty_general_sitemap($filename)) {
            return 'general';
        }
        return '';
    }

    /**
     * Whether a general sitemap miss should rebuild even with no tracked files.
     *
     * After a cache bust the tracking option still names the last generated
     * files, so this is only for the first-ever generate-on-request of the
     * index itself.
     *
     * @param string $filename Requested sitemap basename.
     * @return bool
     */
    private function should_rebuild_empty_general_sitemap($filename)
    {
        return in_array($filename, array('sitemap.xml', 'sitemap_index.xml'), true)
            && false !== get_option('metasync_sitemap_last_generated', false);
    }
}
