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
     * Per-request memo of resolve_split_slug() answers, keyed "slug:page".
     *
     * The serve path, the rebuild-target check and the collector all resolve
     * the same slug within one request; each resolution costs a COUNT, so the
     * second and third lookups answer from this map.
     *
     * @var array<string,array|false>
     */
    private $split_slug_resolutions = [];

    /**
     * Scoped split-layout busts queued for the shutdown flush.
     *
     * Static: bulk operations run several generator instances in one process
     * and must still collapse into one option write. Keys are "kind:slug",
     * values carry the pair for filename resolution.
     *
     * @var array<string,array{slug:string,kind:string}>|null
     */
    private static $pending_split_busts = null;

    /**
     * Whether a shutdown flush callback is registered for this process.
     *
     * Static like the queue it guards: several generator instances live in
     * one request (core, headless, admin, MCP each construct their own), and
     * a per-instance flag would let each add its own callback — the first
     * flush empties the shared queue and the rest run against nothing.
     *
     * @var bool
     */
    private static $split_bust_shutdown_registered = false;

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
     * When the running warm began, as a float microtime.
     *
     * The commit compares the delete markers' timestamps against it: a
     * marker newer than this moment means the delete landed while this
     * warm was already collecting, so the commit must refuse and let the
     * delete stand. A marker older than it means the operator deleted
     * first and then deliberately asked for a generation — the one flow
     * that revives the sitemap.
     *
     * @var float
     */
    private $warm_started_at = 0.0;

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
     * Option serializing concurrent flushes of the scoped-bust queue, so two
     * simultaneous saves cannot read one pending map and each overwrite the
     * other's marks.
     *
     * @var string
     */
    const SPLIT_FLUSH_LOCK_OPTION = 'metasync_split_flush_lock';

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
     * Marker set when the operator deletes the sitemap while the split
     * layout is (or later becomes) active, so a crawler request cannot
     * resurrect the deleted documents through the layout's rebuild-on-miss
     * path — the split-layout twin of ENTRIES_DELETED_OPTION. Cleared by
     * every legitimate warm generation (the manual Generate button, the
     * settings-save regenerate, MCP regenerate), which is what brings the
     * sitemap back on purpose.
     *
     * @var string
     */
    const SPLIT_DELETED_OPTION = 'metasync_sitemap_split_deleted';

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
     * Lifetime of the request-time rebuild lock, in seconds. A lock that is
     * older than this belongs to a rebuild that was never released.
     *
     * @var int
     */
    const REBUILD_LOCK_TTL = 300;

    /**
     * Upper bound for how far ahead the failure marker is dated, in seconds.
     *
     * @var int
     */
    const REBUILD_GUARD_MAX = 900;

    /**
     * Option mapping split-layout filenames to the float microtime of their
     * last request-time rebuild.
     *
     * A warm collects for a long time; a crawler may rebuild one document
     * on request while the warm crawls, and that rebuild's data is newer
     * than what the warm staged for the same file. The warm's commit reads
     * this map and refuses to swap a staged copy over a live transient
     * that was rebuilt after the warm collected that file — otherwise the
     * commit would silently revert the newer document with no mark left
     * to rebuild it.
     *
     * @var string
     */
    const SPLIT_BUILT_AT_OPTION = 'metasync_sitemap_split_built_at';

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
     * Per-instance memo of the redirect-source discovery (see
     * get_redirect_source_paths()).
     *
     * @var array{exact: array<string, true>, prefix: array<string, string>}|null
     */
    private $redirect_source_memo = null;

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

            // The per-type layout must never serve documents that were built
            // under the other layout, and neither must a layout switch leave
            // stale freshness markers behind. Both are handled centrally in
            // on_split_flag_changed() whenever the option is written.
            static $split_flag_hook_registered = false;
            if (!$split_flag_hook_registered) {
                $split_flag_hook_registered = true;
                add_action('add_option_metasync_sitemap_split_enabled', array($this, 'on_split_flag_changed'));
                add_action('update_option_metasync_sitemap_split_enabled', array($this, 'on_split_flag_changed'));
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
     * Whether the sitemap is served in the per-type layout.
     *
     * The split layout emits one small file per post type and per taxonomy
     * (e.g. post-sitemap.xml, product-sitemap2.xml, category-sitemap.xml) plus
     * a cheap index built from COUNT/MAX queries, so a request builds only the
     * file it asked for instead of the whole site inventory. It is opt-in via
     * the `metasync_sitemap_split_enabled` option ('1'/'0') or the filter of
     * the same name; flipping the option is the one-step revert back to the
     * legacy flat sitemap.xml/sitemap2.xml layout.
     *
     * @return bool
     */
    public static function is_split_enabled()
    {
        $explicit = get_option('metasync_sitemap_split_enabled', null);
        $enabled = (null === $explicit || '' === $explicit)
            ? false
            : filter_var($explicit, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        /**
         * Filter whether the per-type sitemap layout is served.
         *
         * Return false to fall back to the legacy flat layout without
         * touching the stored option.
         *
         * @param bool $enabled Whether the split layout is active.
         */
        return (bool) apply_filters('metasync_sitemap_split_enabled', (bool) $enabled);
    }

    /**
     * React to the split-layout option being written.
     *
     * Whatever layout a stored document was built under, the other layout
     * must not serve it: per-type freshness is tracked by filename in
     * `metasync_sitemap_split_files`, so forgetting that set makes every
     * split URL (and the index) rebuild on its next request. Marking stale
     * covers the legacy names while the flag is on (they redirect anyway)
     * and the flat files once it is off again.
     *
     * @return void
     */
    public function on_split_flag_changed()
    {
        update_option('metasync_sitemap_split_files', [], false);
        // The rebuild timestamps describe the previous layout's documents;
        // the new layout rebuilds from scratch and must not see stale ones.
        delete_option(self::SPLIT_BUILT_AT_OPTION);
        // The flag toggle does NOT clear the deleted marker: two layout
        // preference flips must not resurrect a sitemap the operator
        // deleted. Only a deliberate generation (manual Generate, settings
        // save, MCP regenerate — either layout's warm) brings it back.
        $this->mark_sitemaps_stale();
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

        // Per-type files (post-sitemap.xml, product-sitemap2.xml, ...). The
        // exact rules above are listed first because this pattern also matches
        // news-/video-sitemap.xml and WordPress resolves rules in array order.
        // Only injected while the split layout is active, so turning it off
        // hands those URLs back immediately.
        if (self::is_split_enabled()) {
            $sitemap_rules['^([a-z0-9_-]+)-sitemap(\d*)\.xml$'] = 'index.php?metasync_sitemap=$matches[1]-sitemap$matches[2].xml';
        }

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
            // Stripped unconditionally even though it is only injected while
            // the split layout is on: a rule persisted by an install that
            // later disabled the layout would keep claiming per-type URLs.
            '^([a-z0-9_-]+)-sitemap(\d*)\.xml$',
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
        add_action('trashed_post', array($this, 'bust_sitemap_cache_for_post_id'));

        // Taxonomy lifecycle. Under the split layout a term change only
        // touches that taxonomy's documents plus the index; the flat layout
        // busts the family.
        add_action('created_term', array($this, 'bust_sitemap_cache_for_term'), 10, 3);
        add_action('edited_term',  array($this, 'bust_sitemap_cache_for_term'), 10, 3);
        add_action('delete_term',  array($this, 'bust_sitemap_cache_for_term'), 10, 3);
        // Term RECORD hooks never fire for assignments: wp_set_object_terms
        // changes the taxonomy document's membership (and, under a permalink
        // embedding the taxonomy, the post's own URL) without touching the
        // term row.
        add_action('set_object_terms', array($this, 'bust_sitemap_on_term_assignment'), 10, 6);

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
     * Queue a scoped split-layout bust for the files of one post type or
     * taxonomy, to be written once at the end of the request.
     *
     * The split layout exists so a save only clears one small type: marking
     * every document stale on every save would spend the layout's whole
     * point. The queue is static and flushed on shutdown, so a bulk import
     * (many saves, several generators in one process) still collapses into
     * a single option write, preserving the bulk guard's contract — and a
     * request that both saves a post and edits a term busts exactly the two
     * affected documents plus the index.
     *
     * @param string $slug Post type or taxonomy slug the change belongs to.
     * @param string $kind 'post_type' or 'taxonomy'.
     * @return void
     */
    public function queue_split_bust($slug, $kind)
    {
        if (!self::is_split_enabled()) {
            return;
        }
        if ('' === (string) $slug) {
            return;
        }
        if (!isset(self::$pending_split_busts)) {
            self::$pending_split_busts = [];
        }
        self::$pending_split_busts[$kind . ':' . $slug] = ['slug' => $slug, 'kind' => $kind];
        if (empty(self::$split_bust_shutdown_registered)) {
            self::$split_bust_shutdown_registered = true;
            // PHP_INT_MAX: a callback added during a running shutdown (a
            // deferred-write plugin queuing a bust after the response)
            // still runs, because WordPress executes priorities in order
            // and nothing has reached this one yet.
            add_action('shutdown', array($this, 'flush_pending_split_busts'), PHP_INT_MAX);
        }
    }

    /**
     * Write the queued scoped busts: mark the affected documents and the
     * index stale, nothing else.
     *
     * The expansion loop snapshots and empties the queue before computing
     * targets, then re-checks it: a bust queued while this flush runs (a
     * shutdown callback that saves a post) is picked up by the next pass and
     * still lands in this option write instead of being discarded. The
     * read-merge-write runs under a lock so two concurrent requests cannot
     * read the same pending map and each overwrite the other's marks.
     *
     * @return void
     */
    public function flush_pending_split_busts()
    {
        self::$split_bust_shutdown_registered = false;
        if (!self::is_split_enabled()) {
            self::$pending_split_busts = [];
            return;
        }
        if (empty(self::$pending_split_busts)) {
            // Nothing queued (an unchanged term assignment, a direct call):
            // index and home must not pick up marks from an empty flush.
            return;
        }

        $built = $this->get_split_files();
        $targets = [];
        if (!empty($built)) {
            // The home document's lastmod is a global max-modified value, so
            // any content save legitimately invalidates it. The index mark
            // rides along only once something exists to re-index: a site that
            // never generated the split layout has nothing pending (its
            // first request builds the index anyway), and marking it would
            // report one pending document while the sitemap does not exist.
            $targets = ['sitemap_index.xml' => true];
            if (in_array('home-sitemap.xml', $built, true)) {
                $targets['home-sitemap.xml'] = true;
            }
        }

        // Ownership decides which files a queued slug may mark: a reserved
        // name mapped onto `news-post-sitemap.xml` must not mark the file a
        // literal `news-post` selection owns, and a taxonomy that lost its
        // slug to a post type has no document of its own to mark.
        $owner_slugs = [];
        foreach ($this->split_layout_file_owners() as $owner) {
            $owner_slugs[$owner['kind'] . ':' . $owner['name']] = $owner['slug'];
        }

        while (!empty(self::$pending_split_busts)) {
            $batch = self::$pending_split_busts;
            self::$pending_split_busts = [];
            foreach ($batch as $entry) {
                $key = $entry['kind'] . ':' . $entry['slug'];
                if (!isset($owner_slugs[$key])) {
                    continue;
                }
                $prefix = $owner_slugs[$key] . '-sitemap';
                foreach ($built as $filename) {
                    // Exact membership, not a bare prefix: `post-sitemap` is
                    // a prefix of `post_tag-sitemap.xml` too, and sweeping
                    // that file in marks a document the save did not change.
                    if (preg_match('/^' . preg_quote($prefix, '/') . '(\d+)?\.xml$/', $filename)) {
                        $targets[$filename] = true;
                    }
                }
            }
        }

        if (!empty($targets)) {
            $locked = $this->acquire_split_flush_lock();
            try {
                $stale = get_option('metasync_sitemap_stale', array());
                if (!is_array($stale)) {
                    $stale = array();
                }
                $split_stale = isset($stale['split']) && is_array($stale['split']) ? $stale['split'] : array();
                // Merge, never replace: an earlier scoped bust keeps its
                // marks. Marks carry the flush time (float microtime) so a
                // warm that is still collecting when the flush lands can
                // tell which marks postdate the content it collected.
                $split_stale = array_merge($split_stale, array_fill_keys(array_keys($targets), microtime(true)));
                // Prune AFTER merging, from the final map: a mark for a name
                // that no longer resolves — a page that fell out of the
                // count-derived bound, a type removed from the picker or
                // unregistered — can never rebuild, and keeping it pins the
                // pending count (admin tile, MCP status) above zero forever.
                // sitemap_index.xml and home have no slug to resolve and are
                // always rebuildable, so they are exempt. An owned-but-
                // unresolved name only prunes when its count source is
                // trustworthy: a failed COUNT query reads as an empty type
                // and must not strip marks for documents that still exist.
                $owner_by_slug = [];
                foreach ($this->split_layout_file_owners() as $owner) {
                    $owner_by_slug[$owner['slug']] = $owner;
                }
                foreach (array_keys($split_stale) as $marked_name) {
                    if ('sitemap_index.xml' === $marked_name || 'home-sitemap.xml' === $marked_name) {
                        continue;
                    }
                    $marked_parsed = self::parse_split_sitemap_filename($marked_name);
                    if (false === $marked_parsed
                        || false !== $this->resolve_split_slug($marked_parsed['slug'], $marked_parsed['page'])) {
                        continue;
                    }
                    if (isset($owner_by_slug[$marked_parsed['slug']])) {
                        $owner = $owner_by_slug[$marked_parsed['slug']];
                        $row = ('post_type' === $owner['kind'])
                            ? $this->count_split_post_type_rows($owner['name'])
                            : $this->count_split_taxonomy_terms($owner['name']);
                        if (null === $row) {
                            // Count source unavailable: keep the mark rather
                            // than prune on a blip.
                            continue;
                        }
                    }
                    unset($split_stale[$marked_name]);
                }
                $stale['split'] = $split_stale;
                // Family parity with the flat bust: the News and Video
                // documents also list content posts and filter them by the
                // same noindex rules, so a scoped content change must send
                // them stale too — under the flat layout every bust did
                // (mark_sitemaps_stale set both family flags), and a scoped
                // bust that skipped them left the MCP exclude tool's
                // verdict invisible to News (6h TTL) and Video (30d TTL)
                // until the TTL lapsed.
                $news_settings = get_option('metasync_news_sitemap_settings', []);
                $video_settings = get_option('metasync_video_sitemap_settings', []);
                if (is_array($news_settings) && !empty($news_settings['enabled'])) {
                    $stale['news'] = true;
                }
                if (is_array($video_settings) && !empty($video_settings['enabled'])) {
                    $stale['video'] = true;
                }
                update_option('metasync_sitemap_stale', $stale, false);
            } finally {
                if ($locked) {
                    delete_option(self::SPLIT_FLUSH_LOCK_OPTION);
                }
            }
        }

        // The headless data copy must not outlive the content it describes.
        delete_transient(self::ENTRIES_TRANSIENT);
        if (class_exists('Metasync_Headless_Config') && Metasync_Headless_Config::is_enabled()) {
            update_option(self::ENTRIES_GENERATION_OPTION, self::entries_generation() + 1, false);
        }
    }

    /**
     * Take the scoped-flush lock.
     *
     * add_option() fails when the row exists, which makes it the atomic
     * acquire. A lock older than 30 seconds belongs to a dead request
     * (fatal, OOM) and is taken over; a live lock is waited out briefly, and
     * if it still does not clear the caller merges anyway — losing the wait
     * is the pre-lock race, losing the marks entirely is worse.
     *
     * @return bool True when this request holds the lock.
     */
    private function acquire_split_flush_lock()
    {
        $deadline = microtime(true) + 0.25;
        do {
            if (add_option(self::SPLIT_FLUSH_LOCK_OPTION, time(), '', false)) {
                return true;
            }
            $held_since = (int) get_option(self::SPLIT_FLUSH_LOCK_OPTION, 0);
            if ($held_since > 0 && time() - $held_since > 30) {
                delete_option(self::SPLIT_FLUSH_LOCK_OPTION);
                continue;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);
        return false;
    }

    /**
     * Scoped bust for one post: under the split layout only the post's type
     * documents and the index go stale; the flat layout busts the family.
     *
     * @param int $post_id Post ID.
     * @return void
     */
    private function bust_for_post_scoped($post_id)
    {
        $post = get_post($post_id);
        if ($post && self::is_split_enabled()) {
            $this->queue_split_bust((string) $post->post_type, 'post_type');
            // Taxonomy documents derive each term's lastmod from its posts'
            // modified times, so editing a published post changes every
            // taxonomy document the post belongs to even when no term moved.
            // Only selected taxonomies with terms actually assigned to this
            // post count: the rest have no document the save could change.
            $selected = $this->resolve_selected_taxonomies();
            if (!empty($selected)) {
                $object_taxonomies = get_object_taxonomies($post, 'names');
                foreach ($selected as $taxonomy) {
                    if (!in_array($taxonomy, $object_taxonomies, true)) {
                        continue;
                    }
                    $terms = get_the_terms($post, $taxonomy);
                    if (!empty($terms) && !is_wp_error($terms)) {
                        $this->queue_split_bust($taxonomy, 'taxonomy');
                    }
                }
            }
            return;
        }
        $this->bust_sitemap_cache();
    }

    /**
     * Scoped bust by post ID for hooks that pass only the ID.
     *
     * @param int $post_id Post ID.
     * @return void
     */
    public function bust_sitemap_cache_for_post_id($post_id)
    {
        $this->bust_for_post_scoped($post_id);
    }

    /**
     * Scoped bust for one term: under the split layout only the taxonomy's
     * documents and the index go stale; the flat layout busts the family.
     *
     * @param int    $term_id  Term ID (unused).
     * @param int    $tt_id    Term taxonomy ID (unused).
     * @param string $taxonomy Taxonomy slug.
     * @return void
     */
    public function bust_sitemap_cache_for_term($term_id, $tt_id, $taxonomy)
    {
        if ('' !== (string) $taxonomy && self::is_split_enabled()) {
            $this->queue_split_bust($taxonomy, 'taxonomy');
            // On permalink structures that embed the taxonomy, a term edit
            // rewrites every post permalink under it: the post-type
            // documents must go stale too, or they advertise the old URLs
            // for the whole cache lifetime.
            if ($this->permalink_embeds_taxonomy($taxonomy)) {
                foreach ($this->resolve_selected_post_types() as $post_type) {
                    $this->queue_split_bust($post_type, 'post_type');
                }
            }
            return;
        }
        $this->bust_sitemap_cache();
    }

    /**
     * Scoped bust when terms are assigned to or removed from an object.
     *
     * `created_term` / `edited_term` / `delete_term` fire on term-record
     * changes only; moving a post between categories leaves all three silent
     * while the taxonomy document's membership — the URLs it lists — and,
     * under a permalink embedding the taxonomy, the post's own URL both
     * change.
     *
     * @param int    $object_id Object the terms were set on.
     * @param array  $terms     Slugs or IDs assigned (unused).
     * @param array  $tt_ids    Term taxonomy IDs assigned (unused).
     * @param string $taxonomy  Taxonomy slug.
     * @param bool   $append    Whether the assignment appended (unused).
     * @param array  $old_tt_ids Previous term taxonomy IDs (unused).
     * @return void
     */
    public function bust_sitemap_on_term_assignment($object_id, $terms, $tt_ids, $taxonomy, $append = false, $old_tt_ids = array())
    {
        if ('' === (string) $taxonomy) {
            return;
        }
        // An assignment that did not change the term set — the block editor
        // re-saves a post's unchanged terms on every update — must not mark
        // anything.
        $new_ids = array_map('intval', (array) $tt_ids);
        $old_ids = array_map('intval', (array) $old_tt_ids);
        sort($new_ids);
        sort($old_ids);
        if ($new_ids === $old_ids) {
            return;
        }
        if (!self::is_split_enabled()) {
            // The flat layout has one document for everything: membership
            // changes reach it through the family-wide bust.
            $this->bust_sitemap_cache();
            return;
        }
        $this->queue_split_bust($taxonomy, 'taxonomy');
        if ($this->permalink_embeds_taxonomy($taxonomy)) {
            $post = get_post($object_id);
            if ($post) {
                $this->queue_split_bust((string) $post->post_type, 'post_type');
            }
        }
    }

    /**
     * Whether the permalink structure embeds a taxonomy, so a term or term
     * assignment change rewrites the posts' own URLs.
     *
     * @param string $taxonomy Taxonomy slug.
     * @return bool
     */
    private function permalink_embeds_taxonomy($taxonomy)
    {
        $structure = (string) get_option('permalink_structure', '');
        if (false !== strpos($structure, '%' . $taxonomy . '%')) {
            return true;
        }
        if (in_array($taxonomy, ['category', 'post_tag'], true)) {
            return false !== strpos($structure, '%category%')
                || (bool) apply_filters('metasync_sitemap_permalink_embeds_taxonomy', false, $taxonomy, $structure);
        }
        return false;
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
        $this->bust_for_post_scoped($post_id);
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
        $stale = array(
            'general' => true,
            'news' => !empty($news['enabled']),
            'video' => !empty($video['enabled']),
        );

        // In the split layout freshness is tracked per file: a bust marks
        // every per-type document built so far, and each one recovers on its
        // own next request. The index recovers the same way. Marks carry the
        // bust time (float microtime) rather than a bare true so a warm that
        // is still collecting when a bust lands can tell which marks
        // postdate the content it collected.
        if (self::is_split_enabled()) {
            $stale['split'] = array_fill_keys($this->get_split_files(), microtime(true));
        }

        update_option('metasync_sitemap_stale', $stale, false);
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
     * @param string $filename Sitemap basename the request asked for.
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
        $family = self::sitemap_family_for_filename($filename);

        // Split layout: a per-type document (or the index) is stale when the
        // current bust marked it, or when it has never been built in this
        // layout at all — a document left over from the flat layout must not
        // be served just because its transient exists.
        if ('general' === $family && self::is_split_enabled()
            && ('sitemap_index.xml' === $filename || false !== self::parse_split_sitemap_filename($filename))) {
            $split_stale = isset($stale['split']) && is_array($stale['split']) ? $stale['split'] : array();
            if (!empty($split_stale[$filename])) {
                return true;
            }
            return !in_array($filename, $this->get_split_files(), true);
        }

        return !empty($stale[$family]);
    }

    /**
     * Which sitemap family (general, news or video) a filename belongs to.
     *
     * Exact family documents are only `news-sitemap.xml` and
     * `video-sitemap.xml`. Any other parseable split name belongs to the
     * general family regardless of its prefix: under the split layout a
     * selected taxonomy or post type can legitimately be named `news-…` or
     * `video-…` (e.g. a `news-cat` taxonomy), and classifying those by
     * prefix would judge them by the news/video stale flags — serving a
     * stale document forever, or pausing them for a news failure.
     *
     * @param string $filename Sitemap basename.
     * @return string general, news or video.
     */
    private static function sitemap_family_for_filename($filename)
    {
        if ('news-sitemap.xml' === $filename) {
            return 'news';
        }
        if ('video-sitemap.xml' === $filename) {
            return 'video';
        }
        if (false !== self::parse_split_sitemap_filename($filename)) {
            return 'general';
        }
        if (strpos($filename, 'news-') === 0) {
            return 'news';
        }
        if (strpos($filename, 'video-') === 0) {
            return 'video';
        }
        return 'general';
    }

    /**
     * Filenames known to have been built in the split layout.
     *
     * @return string[]
     */
    private function get_split_files()
    {
        $files = get_option('metasync_sitemap_split_files', array());
        if (!is_array($files)) {
            return array();
        }
        return array_values(array_filter($files, 'is_string'));
    }

    /**
     * Record that a split-layout document is freshly built.
     *
     * Adds the filename to the layout's freshness set and clears its entry
     * from the pending-rebuild map, so the next request for this file is a
     * plain cache hit while other files can still be pending.
     *
     * @param string $filename Sitemap basename just rebuilt in split mode.
     * @return void
     */
    private function remember_split_file_built($filename, $collected_at = null)
    {
        $files = $this->get_split_files();
        if (!in_array($filename, $files, true)) {
            $files[] = $filename;
            update_option('metasync_sitemap_split_files', $files, false);
        }

        // The rebuild timestamp is what lets a concurrent warm's commit
        // recognize this document as newer than its own staged copy.
        $built_at = get_option(self::SPLIT_BUILT_AT_OPTION, array());
        if (!is_array($built_at)) {
            $built_at = array();
        }
        $built_at[$filename] = microtime(true);
        update_option(self::SPLIT_BUILT_AT_OPTION, $built_at, false);

        $stale = get_option('metasync_sitemap_stale', array());
        if (is_array($stale) && isset($stale['split'][$filename])) {
            // With a collection fence, only a mark that predates the
            // collection is resolved by this build: one written while the
            // document was being collected (or a legacy non-numeric mark
            // that cannot be ordered) must survive, or a mid-collection
            // save would be published as fresh with nothing left to
            // rebuild the file. Ties go to the invalidation.
            if (null !== $collected_at
                && (!is_numeric($stale['split'][$filename])
                    || (float) $stale['split'][$filename] >= (float) $collected_at)) {
                return;
            }
            unset($stale['split'][$filename]);
            update_option('metasync_sitemap_stale', $stale, false);
        }
    }

    /**
     * Whether a split document was rebuilt on request after a given moment.
     *
     * @param string $filename Sitemap basename.
     * @param float  $fence    Warm-side collection timestamp.
     * @return bool
     */
    private function split_file_rebuilt_after($filename, $fence)
    {
        $built_at = get_option(self::SPLIT_BUILT_AT_OPTION, array());
        if (!is_array($built_at) || empty($built_at[$filename]) || !is_numeric($built_at[$filename])) {
            return false;
        }
        return (float) $built_at[$filename] > (float) $fence;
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
        $this->bust_for_post_scoped($post_id);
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
        // The hook always passes the post object; the ID fallback keeps the
        // rare null-post call shapes (tests, older WP) on the full-bust path
        // rather than silently busting nothing.
        $this->bust_for_post_scoped($post ? (int) $post->ID : 0);
    }

    /**
     * Conditionally bust the sitemap cache when meta affecting indexability changes.
     *
     * Only `_metasync_robots_index`, `_metasync_canonical_url`,
     * `metasync_common_robots` (the robots metabox array, which carries the
     * per-post noindex toggle the sitemap excludes on) and the primary-
     * category keys (a different primary rewrites the post permalink under
     * %category% permalinks) trigger a bust; unrelated keys (e.g.
     * `_edit_lock`) are ignored.
     *
     * @param int|int[] $meta_id ID of the metadata entry (an array of IDs for
     *                           the deleted_post_meta hook); unused here.
     * @param int    $object_id Object the metadata is attached to.
     * @param string $meta_key  The meta key being updated.
     */
    public function bust_sitemap_on_meta_update($meta_id, $object_id, $meta_key)
    {
        $bust_keys = array(
            '_metasync_robots_index',
            '_metasync_canonical_url',
            'metasync_common_robots',
            '_yoast_wpseo_redirect',
            '_metasync_primary_category',
            '_yoast_wpseo_primary_category',
            'rank_math_primary_category',
        );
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
        $this->bust_for_post_scoped($object_id);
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
        // The split layout has its own generator: per-type files plus a
        // cheap index, committed through the same staged-write machinery.
        if (self::is_split_enabled()) {
            return $this->generate_split_sitemap_all($track_generation);
        }

        try {
            // Build into staging keys so the live sitemap stays readable until
            // every chunk and the index are stored. delete_sitemap() used to
            // run first and left crawlers with a 404 if generation failed.
            $this->warm_started_at = microtime(true);
            // The entries generation the data store must still match when
            // this warm's list lands: a delete (or any invalidation) during
            // the crawl bumps it, and a store from before that change must
            // not clear the delete marker or publish a pre-delete catalog.
            $entries_generation_at_warm_start = self::entries_generation();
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

            // A delete that landed while the commit itself was running must
            // still win: the transient swap already happened (the serve path
            // honors the marker, so the committed XML stays unanswerable),
            // but the tracking writes below and the marker clear must not
            // revive what the operator removed.
            $delete_landed_mid_commit = $this->delete_raced_the_warm(self::SPLIT_DELETED_OPTION)
                || $this->delete_raced_the_warm(self::ENTRIES_DELETED_OPTION);

            if (!$delete_landed_mid_commit) {
                // Keep the entries as data for the headless GraphQL surface, so the
                // frontend's list and the XML always describe the same collection.
                // Gated on the flag (not the domain) so normal installs never
                // write a catalog-sized transient nothing on them reads.
                if (class_exists('Metasync_Headless_Config') && Metasync_Headless_Config::is_enabled()) {
                    $this->store_sitemap_entries($all_urls, $entries_generation_at_warm_start);
                }

                // Store sitemap info for admin display
                update_option('metasync_sitemap_files', $sitemap_files);
                update_option('metasync_sitemap_total_urls', count($all_urls));
                update_option('metasync_sitemap_last_generated', current_time('mysql'));

                // A generation got through, so any earlier failure no longer
                // describes the current state and its notice must not keep
                // showing, and a deliberate generation is what revives a
                // deleted sitemap (the delete marker is shared by both layouts).
                delete_option(self::FAILURE_NOTICE_OPTION);
                delete_option(self::SPLIT_DELETED_OPTION);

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
        // A captured generation that no longer matches means an
        // invalidation or delete landed while the caller was collecting:
        // the list in hand predates that change, and storing it would
        // publish stale data with nothing left to rebuild it (the read
        // path only rebuilds on a miss). Skip the store entirely — the
        // next read rebuilds fresh.
        if (null !== $captured_generation && self::entries_generation() !== $captured_generation) {
            return false;
        }

        // Store first, clear the marker only once the write held. A failed
        // write must leave the "deleted" verdict standing, not arm the next
        // cold miss to resurrect the list.
        if (!set_transient(self::ENTRIES_TRANSIENT, $entries, 30 * DAY_IN_SECONDS)) {
            return false;
        }

        // An explicit generation (no captured generation) is the operator's
        // own revive.
        if (null === $captured_generation) {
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

        $post_types = $this->resolve_selected_post_types();

        if (empty($post_types)) {
            return $urls;
        }

        $excluded_urls = $this->get_excluded_urls_set($sitemap_settings);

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
        $sitemap_tax_query = $this->build_taxonomy_filter_query($sitemap_settings);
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
            $yoast_redirect_set = array_flip($this->query_yoast_redirect_post_ids($post_ids));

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
            self::$primary_category_prefetch = $this->prefetch_primary_category_map($post_ids);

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

            unset($query, $posts, $noindex_set, $post_ids, $chunk_post_ids, $yoast_redirect_set);
            $paged++;
        }

        // Clear the chunk-scoped prefetch map so it does not leak into subsequent
        // non-sitemap get_permalink() calls during the same request.
        self::$primary_category_prefetch = [];

        $taxonomies = $this->resolve_selected_taxonomies();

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
            $lastmod_map = $this->query_term_lastmod_map($taxonomy, array_values($post_types));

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

            unset($lastmod_map, $terms);
        }

        return $urls;
    }

    /**
     * Post types the sitemap should cover, after the built-in exclusions and
     * the user's picker settings.
     *
     * Shared by the flat collector and the per-type layout so both cover
     * exactly the same content for a given settings state.
     *
     * @return string[] Selected post type slugs.
     */
    private function resolve_selected_post_types()
    {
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
        $sitemap_settings = get_option('metasync_sitemap_settings', []);
        if (!empty($sitemap_settings['_configured'])) {
            if (!empty($sitemap_settings['post_types'])) {
                $post_types = array_intersect($post_types, (array) $sitemap_settings['post_types']);
            } else {
                // Configured but empty = user unchecked all post types
                $post_types = [];
            }
        }

        return array_values($post_types);
    }

    /**
     * Taxonomies the sitemap should cover, after the user's picker settings.
     *
     * @return string[] Selected taxonomy slugs.
     */
    private function resolve_selected_taxonomies()
    {
        $taxonomies = get_taxonomies(['public' => true], 'names');

        // Post formats stay out even when a previously saved checkbox lists
        // them: the picker no longer offers post_format, so a stale selection
        // must not re-include format archive URLs. Applied here so the flat
        // collector, the split index and both split collectors agree by
        // construction. See docs/wiki/sitemap-post-format-exclusion.md.
        $taxonomies = array_diff($taxonomies, ['post_format']);

        // Apply user-configured taxonomy selection (only when settings have been explicitly saved)
        $sitemap_settings = get_option('metasync_sitemap_settings', []);
        if (!empty($sitemap_settings['_configured'])) {
            if (!empty($sitemap_settings['taxonomies'])) {
                $taxonomies = array_intersect($taxonomies, (array) $sitemap_settings['taxonomies']);
            } else {
                // Configured but empty = user unchecked all taxonomies
                $taxonomies = [];
            }
        }

        return array_values($taxonomies);
    }

    /**
     * URL exclusion list parsed into a lookup set.
     *
     * @param array $sitemap_settings Saved sitemap settings.
     * @return array URL => true map.
     */
    private function get_excluded_urls_set($sitemap_settings)
    {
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
        return $excluded_urls;
    }

    /**
     * Tax_query restricting posts to the selected categories/tags.
     *
     * Each term filter is OR-ed with a NOT EXISTS clause so content with no
     * terms in the taxonomy (pages, custom post types, untagged posts) is not
     * excluded by a term selection that cannot apply to it. Shared by the
     * flat collector and the per-type layout so both honor the pickers
     * identically; callers add the top-level AND relation when both filters
     * are present.
     *
     * @param array $sitemap_settings Saved sitemap settings.
     * @return array tax_query clauses (may be empty).
     */
    private function build_taxonomy_filter_query($sitemap_settings)
    {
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
        return $sitemap_tax_query;
    }

    /**
     * Batch-resolve Yoast SEO Premium per-post redirects for a set of posts.
     *
     * Returns an empty array on sites without the feature so the per-chunk
     * meta query is not wasted.
     *
     * @param int[] $post_ids Post IDs.
     * @return int[] IDs among $post_ids carrying a redirect.
     */
    private function query_yoast_redirect_post_ids(array $post_ids)
    {
        global $wpdb;
        if (empty($post_ids)) {
            return [];
        }
        // Per-post redirects are a Yoast SEO Premium feature; the gate
        // avoids a wasted meta query per chunk on free-Yoast sites.
        if (!apply_filters('metasync_sitemap_yoast_redirects_active', defined('WPSEO_VERSION') && defined('WPSEO_PREMIUM_VERSION'))) {
            return [];
        }
        $yoast_ids = (array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- sitemap build read — output is transient-cached with lifecycle bust hooks; these queries run only on cache rebuilds
            $wpdb->prepare(
                'SELECT post_id FROM ' . $wpdb->postmeta . " WHERE meta_key = '_yoast_wpseo_redirect' AND meta_value <> '' AND post_id IN (" . implode(',', array_fill(0, count($post_ids), '%d')) . ')',
                $post_ids
            )
        );
        return array_map('intval', $yoast_ids);
    }

    /**
     * Batch-fetch the three primary-category meta keys for a chunk of posts.
     *
     * Anti-regression for %category% permalink sites: with the post-meta cache
     * prime disabled (update_post_meta_cache => false), primary-category
     * resolution in Metasync_Seo_Output::filter_post_link_category_primary()
     * would otherwise issue one get_post_meta() call per post. Returns an
     * empty map when the permalink structure has no %category% tag (the
     * consumer filter is a no-op then).
     *
     * @param int[] $post_ids Post IDs.
     * @return array post_id => [meta_key => value] map.
     */
    private function prefetch_primary_category_map(array $post_ids)
    {
        global $wpdb;
        if (empty($post_ids)) {
            return [];
        }
        if (strpos((string) get_option('permalink_structure', ''), '%category%') === false) {
            return [];
        }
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
        return $prefetch;
    }

    /**
     * Most-recently-modified published post per term of a taxonomy.
     *
     * Single aggregated query; the lastmod shown on a term archive is the
     * latest change of any of its published posts of the covered types.
     *
     * @param string   $taxonomy      Taxonomy slug.
     * @param string[] $post_types   Post types whose modifications count.
     * @return array term_id => lastmod (GMT MySQL datetime).
     */
    private function query_term_lastmod_map($taxonomy, array $post_types)
    {
        global $wpdb;
        if (empty($post_types)) {
            return [];
        }
        $lastmod_args = array_merge([$taxonomy], array_values($post_types));
        $lastmod_rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- sitemap build read — output is transient-cached with lifecycle bust hooks; these queries run only on cache rebuilds
            $wpdb->prepare(
                'SELECT tt.term_id, MAX(p.post_modified_gmt) AS lastmod
                 FROM ' . $wpdb->term_taxonomy . ' tt
                 INNER JOIN ' . $wpdb->term_relationships . ' tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
                 INNER JOIN ' . $wpdb->posts . " p ON p.ID = tr.object_id
                 WHERE tt.taxonomy = %s AND p.post_status = 'publish' AND p.post_type IN (" . implode(',', array_fill(0, count($post_types), '%s')) . ')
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
        return $lastmod_map;
    }

    /**
     * Parse a per-type sitemap filename into its slug and page.
     *
     * @param string $filename Sitemap basename, e.g. 'post-sitemap2.xml'.
     * @return array{slug:string,page:int}|false Parsed parts, or false when the
     *         name is not a per-type sitemap (including 'sitemap0.xml'-style
     *         zero pages).
     */
    private static function parse_split_sitemap_filename($filename)
    {
        if (!preg_match('/^([a-z0-9_-]+)-sitemap(\d*)\.xml$/', $filename, $matches)) {
            return false;
        }
        $page = ('' === $matches[2]) ? 1 : (int) $matches[2];
        if ($page < 1) {
            return false;
        }
        return [
            'slug' => $matches[1],
            'page' => $page,
        ];
    }

    /**
     * Filenames of all pages of one slug in the split layout.
     *
     * @param string $slug File slug (post type or taxonomy name, already
     *                     passed through split_file_slug()).
     * @param int    $pages Number of pages (0 or more).
     * @return string[]
     */
    private static function split_sitemap_filenames($slug, $pages)
    {
        $names = [];
        for ($page = 1; $page <= $pages; $page++) {
            $names[] = (1 === $page)
                ? $slug . '-sitemap.xml'
                : $slug . '-sitemap' . $page . '.xml';
        }
        return $names;
    }

    /**
     * Slugs whose plain `{slug}-sitemap.xml` filename is reserved for a
     * document that is not a per-type file.
     *
     * `home` is the homepage document; `news` and `video` are the News and
     * Video sitemaps. A post type or taxonomy registered under one of these
     * names must not collide with them: the two documents would share one
     * cache key and fight over one URL (the News generator would overwrite
     * the CPT file on every news-family rebuild and back).
     *
     * @return string[]
     */
    private static function split_reserved_slugs()
    {
        return ['home', 'news', 'video'];
    }

    /**
     * File slug for a post type or taxonomy in the split layout.
     *
     * Reserved names are disambiguated with a `-post` / `-tax` suffix, so a
     * `news` CPT gets `news-post-sitemap.xml` and the News sitemap keeps
     * `news-sitemap.xml`. Everything else passes through unchanged. A site
     * that registers BOTH `news` and a literal `news-post` type resolves the
     * literal name first (direct membership wins over the mapping).
     *
     * @param string $name Post type or taxonomy slug.
     * @param string $kind 'post_type' or 'taxonomy'.
     * @return string File slug used in filenames.
     */
    private static function split_file_slug($name, $kind)
    {
        if (!in_array($name, self::split_reserved_slugs(), true)) {
            return $name;
        }
        return $name . ('post_type' === $kind ? '-post' : '-tax');
    }

    /**
     * Split-layout objects that own a file slug, in resolution order.
     *
     * Mirrors {@see resolve_split_slug()}'s priority so exactly one object
     * can stage or list any filename: a direct name always claims its file
     * slug before a reserved name's mapped -post/-tax suffix can (a `news`
     * post type yields `news-post-sitemap.xml` to a literal `news-post`
     * selection), and a taxonomy yields its slug to a post type of the same
     * name. A loser has no document at all — its URLs are unreachable
     * through the sitemap, the same verdict the resolver hands a request
     * for that name. Anything that builds or lists documents must iterate
     * this list, or two selected objects could target one filename and the
     * last writer would erase the other's URLs while the index still
     * listed both.
     *
     * @return array[] Each element: kind (home|post_type|taxonomy), name,
     *                 slug (the file slug, pre-suffixed for reserved names).
     */
    private function split_layout_file_owners()
    {
        $reserved = self::split_reserved_slugs();

        $direct = [];
        $mapped = [];
        foreach ($this->resolve_selected_post_types() as $post_type) {
            if (in_array($post_type, $reserved, true)) {
                $mapped[] = ['kind' => 'post_type', 'name' => $post_type];
            } else {
                $direct[] = ['kind' => 'post_type', 'name' => $post_type];
            }
        }
        $seo_controls = $this->get_seo_controls();
        foreach ($this->resolve_selected_taxonomies() as $taxonomy) {
            if ($this->is_taxonomy_noindex($taxonomy, $seo_controls)) {
                continue;
            }
            if (in_array($taxonomy, $reserved, true)) {
                $mapped[] = ['kind' => 'taxonomy', 'name' => $taxonomy];
            } else {
                $direct[] = ['kind' => 'taxonomy', 'name' => $taxonomy];
            }
        }

        $owners = [['kind' => 'home', 'name' => 'home', 'slug' => 'home']];
        $claimed = ['home' => true];
        foreach (array_merge($direct, $mapped) as $candidate) {
            $slug = self::split_file_slug($candidate['name'], $candidate['kind']);
            if (isset($claimed[$slug])) {
                continue;
            }
            $claimed[$slug] = true;
            $owners[] = ['kind' => $candidate['kind'], 'name' => $candidate['name'], 'slug' => $slug];
        }
        return $owners;
    }

    /**
     * URLs per file in the split layout.
     *
     * Competitors ship 1,000 (Yoast, AIOSEO default) to small hundreds
     * (Rank Math default 200); the per-type split's whole point is small
     * files, so the cap stays far below the protocol's 50,000 ceiling.
     *
     * @return int
     */
    /**
     * Public read of the split layout's per-file URL cap, for the admin
     * screen and the MCP status tool.
     *
     * @return int
     */
    public function get_split_urls_per_file()
    {
        return $this->urls_per_split_file();
    }

    private function urls_per_split_file()
    {
        $per_file = (int) apply_filters('metasync_sitemap_split_urls_per_file', 1000);
        return max(1, min(50000, $per_file));
    }

    /**
     * Whether a slug names a document the split layout serves.
     *
     * Resolution order: home, then post types, then taxonomies — post types
     * win on slug collisions because their files are the primary content
     * documents. Home only has page 1. For types and taxonomies the page
     * must fall inside the count-derived bound the index advertises, so an
     * out-of-range page is rejected up front: it 404s deterministically
     * without loading content and without holding the rebuild lock.
     *
     * @param string $slug Slug part of the filename.
     * @param int    $page Page part of the filename.
     * @return array{kind:string,name:string}|false
     */
    private function resolve_split_slug($slug, $page)
    {
        $memo_key = $slug . ':' . $page;
        if (array_key_exists($memo_key, $this->split_slug_resolutions)) {
            return $this->split_slug_resolutions[$memo_key];
        }
        $resolved = $this->resolve_split_slug_uncached($slug, $page);
        $this->split_slug_resolutions[$memo_key] = $resolved;
        return $resolved;
    }

    /**
     * Uncached slug resolution; see resolve_split_slug().
     *
     * @param string $slug Slug part of the filename.
     * @param int    $page Page part of the filename.
     * @return array{kind:string,name:string}|false
     */
    private function resolve_split_slug_uncached($slug, $page)
    {
        // An empty post-type selection means "no sitemap at all" — the flat
        // collector early-returns an empty collection for it, so the split
        // layout must not publish a home-only sitemap the flat layout
        // refuses.
        if (empty($this->resolve_selected_post_types())) {
            return false;
        }
        if ('home' === $slug) {
            return (1 === $page) ? ['kind' => 'home', 'name' => 'home'] : false;
        }
        $per_file = $this->urls_per_split_file();
        // Reserved names only resolve through their mapped file slug (see
        // split_file_slug()); a CPT named `news` must not answer
        // news-sitemap.xml, which belongs to the News sitemap.
        $is_reserved = in_array($slug, self::split_reserved_slugs(), true);
        if (!$is_reserved && in_array($slug, $this->resolve_selected_post_types(), true)) {
            if ($page > self::split_page_bound($this->count_split_post_type_rows($slug)['url_count'] ?? 0, $per_file)) {
                return false;
            }
            return ['kind' => 'post_type', 'name' => $slug];
        }
        if (!$is_reserved && in_array($slug, $this->resolve_selected_taxonomies(), true)
            && !$this->is_taxonomy_noindex($slug, $this->get_seo_controls())) {
            if ($page > self::split_page_bound($this->count_split_taxonomy_terms($slug)['url_count'] ?? 0, $per_file)) {
                return false;
            }
            return ['kind' => 'taxonomy', 'name' => $slug];
        }

        // Reserved-name mapping: a post type or taxonomy literally named
        // home/news/video serves under a suffixed file slug (see
        // split_file_slug()). Direct membership above already resolved
        // everything else, so only the mapped forms reach this block.
        if (preg_match('/^(.+)-(post|tax)$/', $slug, $mapped)) {
            $base = $mapped[1];
            if (!in_array($base, self::split_reserved_slugs(), true)) {
                return false;
            }
            if ('post' === $mapped[2] && in_array($base, $this->resolve_selected_post_types(), true)) {
                if ($page > self::split_page_bound($this->count_split_post_type_rows($base)['url_count'] ?? 0, $per_file)) {
                    return false;
                }
                return ['kind' => 'post_type', 'name' => $base];
            }
            if ('tax' === $mapped[2] && in_array($base, $this->resolve_selected_taxonomies(), true)
                && !$this->is_taxonomy_noindex($base, $this->get_seo_controls())) {
                if ($page > self::split_page_bound($this->count_split_taxonomy_terms($base)['url_count'] ?? 0, $per_file)) {
                    return false;
                }
                return ['kind' => 'taxonomy', 'name' => $base];
            }
        }
        return false;
    }

    /**
     * Number of sitemap pages a row count can occupy.
     *
     * @param int $count    Rows that can produce URLs.
     * @param int $per_file URLs per file.
     * @return int Page bound (0 when there is no content at all).
     */
    private static function split_page_bound($count, $per_file)
    {
        return (int) ceil((int) $count / max(1, (int) $per_file));
    }

    /**
     * Raw published-row count and last modification for one post type.
     *
     * Deliberately not filtered by the sitemap inclusion rules (noindex,
     * pickers, exclusions): every filter can only remove URLs, never add
     * them, so the raw count is a guaranteed upper bound of the pages the
     * type can occupy — a filtered count could sit below real content and
     * 404 an eligible page. The index, the request-time page bound and the
     * warm loop all read this one query, so they can never disagree about
     * how many files a type spans.
     *
     * @param string $post_type Post type slug.
     * @return array{url_count:int,lastmod:string|null}|null Aggregate row,
     *                                                        or null when the
     *                                                        query failed.
     */
    private function count_split_post_type_rows($post_type)
    {
        global $wpdb;

        $row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- sitemap build read — one aggregate query per type, shared by the index, the request-time page bound and the warm loop
            $wpdb->prepare(
                'SELECT COUNT(ID) AS url_count, MAX(post_modified_gmt) AS lastmod
                 FROM ' . $wpdb->posts . " WHERE post_type = %s AND post_status = 'publish'",
                $post_type
            ),
            ARRAY_A
        );

        // Null is the query-failed verdict, kept distinct from an empty
        // type (a real row with url_count 0): callers that only need a
        // bound treat null as an empty type on purpose, and the MR 2 prune
        // uses it to keep marks a transient COUNT failure would strip.
        return is_array($row) ? $row : null;
    }

    /**
     * Non-empty term count and last modification for one taxonomy.
     *
     * get_terms(['hide_empty' => true]) keeps terms whose term_taxonomy
     * count is above zero, so the aggregate counts that same set on the
     * taxonomy table alone: a count derived from a join to the selected
     * post types can sit below what get_terms returns and 404 an archive
     * page that exists. Lastmod still considers only the selected post
     * types, mirroring the flat collector, and is null when no listed post
     * belongs to the taxonomy (the index then omits the lastmod element).
     *
     * @param string $taxonomy Taxonomy slug.
     * @return array{url_count:int,lastmod:string|null}|null Aggregate row,
     *                                                        or null when the
     *                                                        query failed.
     */
    private function count_split_taxonomy_terms($taxonomy)
    {
        global $wpdb;

        $post_types = $this->resolve_selected_post_types();
        // An empty post-type selection would build `post_type IN ()` — a
        // syntax error on every call. Zero selected types cannot feed any
        // term, so the count is zero without a query (mirrors the guard in
        // query_term_lastmod_map()).
        if (empty($post_types)) {
            return ['url_count' => 0, 'lastmod' => null];
        }
        $args = array_merge($post_types, [$taxonomy]);
        $row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- sitemap build read — one aggregate query per taxonomy, shared by the index, the request-time page bound and the warm loop
            $wpdb->prepare(
                'SELECT COUNT(DISTINCT tt.term_id) AS url_count, MAX(p.post_modified_gmt) AS lastmod
                 FROM ' . $wpdb->term_taxonomy . ' tt
                 LEFT JOIN ' . $wpdb->term_relationships . ' tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
                 LEFT JOIN ' . $wpdb->posts . " p ON p.ID = tr.object_id AND p.post_status = 'publish' AND p.post_type IN (" . implode(',', array_fill(0, count($post_types), '%s')) . ')
                 WHERE tt.taxonomy = %s AND tt.count > 0',
                $args
            ),
            ARRAY_A
        );

        // Same contract as the post-type counter: null only when the query
        // itself failed.
        return is_array($row) ? $row : null;
    }

    /**
     * Cheap index entries for the split layout.
     *
     * Counts and last-modified dates come from one aggregate query per type
     * and per taxonomy — no URL is ever loaded to decide what the index
     * should list. Types and taxonomies with no entries get no file.
     *
     * @return array[] Index entries (filename, url, lastmod).
     */
    private function build_split_index_entries()
    {
        // An empty post-type selection means "no sitemap at all" — the flat
        // collector early-returns an empty collection for it; the split
        // index must agree instead of advertising a home-only sitemap.
        if (empty($this->resolve_selected_post_types())) {
            return [];
        }

        $entries = [
            [
                'filename' => 'home-sitemap.xml',
                'url'      => home_url('/home-sitemap.xml'),
                'lastmod'  => get_lastpostmodified('gmt'),
            ],
        ];

        $per_file = $this->urls_per_split_file();

        // Owners, not raw selections: a slug that a higher-priority
        // selection already claimed must not produce index entries for
        // documents the resolver would 404 (a reserved name's mapped suffix
        // under a literal selection of the same slug, or a taxonomy under a
        // post type of the same name — including pages beyond the winner's
        // count-derived bound).
        foreach ($this->split_layout_file_owners() as $owner) {
            if ('home' === $owner['kind']) {
                continue;
            }
            if ('post_type' === $owner['kind']) {
                $row = $this->count_split_post_type_rows($owner['name']);
            } else {
                $row = $this->count_split_taxonomy_terms($owner['name']);
            }
            if (null === $row || (int) $row['url_count'] < 1) {
                continue;
            }
            $pages = self::split_page_bound($row['url_count'], $per_file);
            foreach (self::split_sitemap_filenames($owner['slug'], $pages) as $filename) {
                $entries[] = [
                    'filename' => $filename,
                    'url'      => home_url('/' . $filename),
                    'lastmod'  => $row['lastmod'],
                ];
            }
        }

        $news_settings = get_option('metasync_news_sitemap_settings', []);
        $video_settings = get_option('metasync_video_sitemap_settings', []);

        if (!empty($news_settings['enabled'])) {
            $entries[] = [
                'filename' => 'news-sitemap.xml',
                'url'      => home_url('/news-sitemap.xml'),
                'lastmod'  => current_time('mysql', true),
            ];
        }

        if (!empty($video_settings['enabled'])) {
            $entries[] = [
                'filename' => 'video-sitemap.xml',
                'url'      => home_url('/video-sitemap.xml'),
                'lastmod'  => current_time('mysql', true),
            ];
        }

        return $entries;
    }

    /**
     * Collect the URL records of one split-layout document.
     *
     * @param string $filename Sitemap basename (index or per-type file).
     * @return array|WP_Error URL records, or a 'no_urls' error when the
     *                        document has no entries at all.
     */
    private function build_split_urls($filename)
    {
        if ('sitemap_index.xml' === $filename) {
            $entries = $this->build_split_index_entries();
            if (empty($entries)) {
                return new WP_Error('no_urls', 'No URLs found to include in sitemap.');
            }
            return $entries;
        }

        $parsed = self::parse_split_sitemap_filename($filename);
        if (false === $parsed) {
            return new WP_Error('no_urls', 'Not a split sitemap filename.');
        }
        $target = $this->resolve_split_slug($parsed['slug'], $parsed['page']);
        if (false === $target) {
            return new WP_Error('no_urls', 'Unknown sitemap document.');
        }

        $urls = [];
        if ('home' === $target['kind']) {
            // Under headless the home entry must carry the frontend URL,
            // like the flat collector's homepage entry.
            $home_loc = home_url('/');
            if ($this->headless_active()) {
                $home_loc = Metasync_Headless_Url_Builder::from_wp_url($home_loc, '');
            }
            if ($home_loc !== '') {
                $urls[] = [
                    'loc' => $home_loc,
                    'lastmod' => get_lastpostmodified('gmt'),
                    'priority' => '1.0',
                    'changefreq' => 'daily',
                ];
            }
            return $urls;
        }
        if ('post_type' === $target['kind']) {
            return $this->collect_split_post_type_urls($target['name'], $parsed['page']);
        }
        return $this->collect_split_taxonomy_urls($target['name'], $parsed['page']);
    }

    /**
     * Collect one page of a post type's URLs in the split layout.
     *
     * Applies the same inclusion rules as the flat collector — noindex meta,
     * per-post redirects, redirect sources, the exclusion list, query-string
     * permalinks, duplicate home — but pages through the type with a
     * LIMIT/OFFSET-style WP_Query in the deterministic modified/ID order, so
     * page boundaries stay stable while content shifts.
     *
     * A page the index advertises (inside the count-derived bound) may still
     * filter down to zero URLs; it is returned as an empty array so the
     * caller can serve a valid empty <urlset>. A sitemap child with zero
     * URLs is protocol-legal — a 404 child of an index is not.
     *
     * @param string $post_type Post type slug.
     * @param int    $page      1-based page number.
     * @return array URL records (possibly empty).
     */
    private function collect_split_post_type_urls($post_type, $page)
    {
        $urls = [];
        $sitemap_settings = get_option('metasync_sitemap_settings', []);
        $excluded_urls = $this->get_excluded_urls_set($sitemap_settings);
        $redirect_sources = $this->get_redirect_source_paths();

        $home_url = home_url('/');
        // Track seen URLs to prevent duplicates (the static front page also
        // appears in the page/post query; the home file already lists it).
        $seen_urls = [untrailingslashit($home_url) => true];

        $query_args = [
            'post_type'              => [$post_type],
            'post_status'            => 'publish',
            'posts_per_page'         => $this->urls_per_split_file(),
            'paged'                  => $page,
            'orderby'                => ['modified' => 'DESC', 'ID' => 'DESC'],
            'no_found_rows'          => true,
            'update_post_term_cache' => true,
            'update_post_meta_cache' => false,
            'cache_results'          => true,
            'ignore_sticky_posts'    => true,
            'suppress_filters'       => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- sitemap must enumerate the full type regardless of language/plugin filtering
        ];

        // Same category/tag picker filtering as the flat collector: a per-type
        // file must never list content the flat layout would exclude.
        $sitemap_tax_query = $this->build_taxonomy_filter_query($sitemap_settings);
        if (!empty($sitemap_tax_query)) {
            if (count($sitemap_tax_query) > 1) {
                $sitemap_tax_query['relation'] = 'AND';
            }
            $query_args['tax_query'] = $sitemap_tax_query;
        }

        $query = new WP_Query($query_args);

        $posts = $query->posts;

        // Headless mode publishes frontend URLs, not backend ones — the split
        // files must convert exactly like the flat collector or the two
        // layouts disagree for the same settings state.
        $headless_active = $this->headless_active();

        if (!empty($posts)) {
            $post_ids = array_map('intval', wp_list_pluck($posts, 'ID'));
            $noindex_set = array_flip(self::get_noindex_post_ids($post_ids));
            $yoast_redirect_set = array_flip($this->query_yoast_redirect_post_ids($post_ids));
            self::$primary_category_prefetch = $this->prefetch_primary_category_map($post_ids);

            foreach ($posts as $post) {
                // Password-protected posts are gated by a password form for
                // visitors and must not be advertised to crawlers.
                if (!empty($post->post_password)) {
                    continue;
                }

                if (isset($noindex_set[(int) $post->ID])) {
                    continue;
                }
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

                $permalink = get_permalink($post);

                $loc = $permalink;
                if ($headless_active) {
                    $loc = Metasync_Headless_Url_Builder::from_wp_url($permalink, (string) $post->post_type);
                    $this->tally_conversion('post:' . $post->post_type, $loc === '');
                    if ($loc === '') {
                        continue;
                    }
                }

                if (get_option('permalink_structure') && strpos($permalink, '?') !== false) {
                    continue;
                }
                if ($this->is_redirect_source($permalink, $redirect_sources)) {
                    continue;
                }
                $normalized_permalink = untrailingslashit($permalink);
                if (isset($seen_urls[$normalized_permalink])) {
                    continue;
                }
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

            // Keep memory flat for large types, mirroring the flat collector.
            foreach ($post_ids as $post_id) {
                clean_post_cache($post_id);
            }
            self::$primary_category_prefetch = [];
        }

        wp_reset_postdata();

        return $urls;
    }

    /**
     * Collect one page of a taxonomy's term-archive URLs in the split layout.
     *
     * A page the index advertises (inside the count-derived bound) may still
     * filter down to zero URLs through the term picker; it is returned as an
     * empty array so the caller can serve a valid empty <urlset>.
     *
     * @param string $taxonomy Taxonomy slug.
     * @param int    $page     1-based page number.
     * @return array URL records (possibly empty).
     */
    private function collect_split_taxonomy_urls($taxonomy, $page)
    {
        $urls = [];
        $sitemap_settings = get_option('metasync_sitemap_settings', []);
        $excluded_urls = $this->get_excluded_urls_set($sitemap_settings);
        $redirect_sources = $this->get_redirect_source_paths();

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

        // Deterministic name order keeps page boundaries stable, mirroring
        // get_terms()' default ordering in the flat collector.
        $terms = get_terms([
            'taxonomy'   => $taxonomy,
            'hide_empty' => true,
            'number'     => $this->urls_per_split_file(),
            'offset'     => ($page - 1) * $this->urls_per_split_file(),
        ]);

        if (is_wp_error($terms) || empty($terms)) {
            return [];
        }

        $lastmod_map = $this->query_term_lastmod_map($taxonomy, $this->resolve_selected_post_types());

        $home_url = home_url('/');
        $seen_urls = [untrailingslashit($home_url) => true];

        // Headless mode publishes frontend URLs — convert like the flat
        // collector's term loop so both layouts agree.
        $headless_active = $this->headless_active();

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

            if ($this->is_redirect_source($term_link, $redirect_sources)) {
                continue;
            }
            if (!empty($excluded_urls) && isset($excluded_urls[$term_link])) {
                continue;
            }
            $normalized_term_link = untrailingslashit($term_link);
            if (isset($seen_urls[$normalized_term_link])) {
                continue;
            }

            $seen_urls[$normalized_term_link] = true;

            $lastmod = isset($lastmod_map[(int) $term->term_id])
                ? $lastmod_map[(int) $term->term_id]
                : current_time('mysql', true);

            $urls[] = [
                'loc' => $loc,
                'lastmod' => $lastmod,
                'priority' => '0.6',
                'changefreq' => 'weekly',
            ];
        }

        return $urls;
    }

    /**
     * Build and live-swap a single split-layout document on request.
     *
     * The document is assembled completely before the one transient write,
     * so a request never observes a half-built file, and the previous copy
     * survives a failed build untouched.
     *
     * @param string $filename Sitemap basename to rebuild.
     * @return true|false|WP_Error True on success, false when the document
     *                             could not be stored, 'no_urls' WP_Error when
     *                             the document is legitimately empty.
     */
    private function rebuild_split_sitemap_file($filename)
    {
        // Each request-time rebuild judges one document's conversion outcome
        // on its own, so the tally starts clean here (the warm path resets
        // it once for its whole set).
        $this->conversion_tally = array();

        // Same fence contract as the warm: a bust that lands while this
        // document is being collected describes a change the freshly built
        // copy cannot contain, so its mark must survive the rebuild instead
        // of being cleared as resolved. remember_split_file_built() only
        // unsets marks that predate this moment.
        $collection_fence = microtime(true);

        $urls = $this->build_split_urls($filename);
        if (is_wp_error($urls)) {
            return $urls;
        }

        // A source whose every URL was refused headless conversion must not
        // publish a valid-but-empty urlset over the previous document — the
        // per-file version of the flat generation's refusal.
        $failed_sources = $this->failed_conversion_sources();
        if (!empty($failed_sources)) {
            $this->record_generation_failure($failed_sources);
            return new WP_Error(
                'sitemap_conversion_failed',
                'No URL from ' . $this->describe_sources($failed_sources) . ' could be converted to the frontend domain; kept the previous sitemap.'
            );
        }

        if ('sitemap_index.xml' === $filename) {
            $xml = $this->build_sitemap_index_xml_string($urls);
        } else {
            $xml = $this->build_sitemap_xml_string($urls);
        }

        if ('' === $xml) {
            return false;
        }

        // Direct live write (staging is off on the request path): a single
        // set_transient() is the swap, so the old document stays readable
        // right up to the moment the new one lands.
        if (false === $this->store_virtual_sitemap_file($filename, $xml)) {
            return false;
        }

        $this->remember_split_file_built($filename, $collection_fence);
        return true;
    }

    /**
     * Generate every split-layout document and swap the whole set in.
     *
     * The manual "Generate Sitemap" path under the split layout: warms every
     * per-type file plus the index through the same staged-write machinery as
     * the flat rebuild, so the live set stays readable until all documents
     * are stored and one commit swaps them.
     *
     * @param bool $track_generation Whether to report the generation event.
     * @return bool|WP_Error True on success, false or WP_Error on failure.
     */
    private function generate_split_sitemap_all( $track_generation = false )
    {
        try {
            $this->warm_started_at = microtime(true);
            // Same contract as the flat warm: the entry list only counts as
            // fresh if no invalidation or delete landed during the crawl.
            $entries_generation_at_warm_start = self::entries_generation();
            $this->cleanup_temp_sitemap_files();
            $this->staging_virtual_writes = true;
            $this->staged_sitemap_filenames = array();
            $this->staging_commit_succeeded = false;
            // Conversion outcomes accumulate across every document this warm
            // builds; a source whose every URL was refused must abort the
            // whole set, exactly like the flat generation it mirrors.
            $this->conversion_tally = array();

            $per_file = $this->urls_per_split_file();
            $total_urls = 0;
            $sitemap_files = [];
            $staged_filenames = [];
            // Invalidation fence for this warm. Each document records the
            // moment its URL collection BEGINS (and the index the warm's own
            // start, since its content aggregates every file's data). A bust
            // whose mark carries a newer timestamp changed content this
            // warm's staged copy cannot contain; the commit below must not
            // clear that mark, or the stale snapshot would be published as
            // fresh with nothing left to rebuild it.
            $split_collection_fence = ['sitemap_index.xml' => microtime(true)];
            // The whole collection is assembled here anyway; keep it so the
            // headless GraphQL surface can be refreshed eagerly, exactly
            // like the flat warm path does.
            $all_split_urls = [];

            // An empty post-type selection means "no sitemap at all", the
            // flat collector's own verdict for the same settings.
            if (empty($this->resolve_selected_post_types())) {
                return new WP_Error('no_urls', 'No URLs found to include in sitemap.');
            }

            // Home first, so the index lists it first.
            $split_collection_fence['home-sitemap.xml'] = microtime(true);
            $home_urls = $this->build_split_urls('home-sitemap.xml');
            $home_result = $this->generate_sitemap_file(ABSPATH . 'home-sitemap.xml', $home_urls);
            if (false === $home_result || is_wp_error($home_result)) {
                return (false === $home_result) ? false : $home_result;
            }
            $staged_filenames[] = 'home-sitemap.xml';
            $sitemap_files[] = [
                'filename' => 'home-sitemap.xml',
                'url'      => home_url('/home-sitemap.xml'),
                'lastmod'  => $this->get_chunk_lastmod($home_urls),
                'url_count' => count($home_urls),
            ];
            $total_urls += count($home_urls);
            $all_split_urls = array_merge($all_split_urls, $home_urls);

            // Every page is driven by the count-derived bound the index
            // advertises — never by whether a window happened to come back
            // empty. A window can filter to zero URLs (a block of noindex'd
            // posts, an aggressive picker) while later windows still hold
            // eligible content, so an empty window must not stop the loop:
            // it is stored as a valid empty <urlset> and listed, exactly
            // what the on-demand index advertises for it.
            //
            // Owners, not raw selections: a name that lost its file slug to
            // a higher-priority selection must not stage pages under it.
            foreach ($this->split_layout_file_owners() as $owner) {
                if ('post_type' !== $owner['kind']) {
                    continue;
                }
                $post_type = $owner['name'];
                $row = $this->count_split_post_type_rows($post_type);
                $file_slug = $owner['slug'];
                $pages = self::split_page_bound($row['url_count'] ?? 0, $per_file);
                for ($page = 1; $page <= $pages; $page++) {
                    $filename = (1 === $page) ? $file_slug . '-sitemap.xml' : $file_slug . '-sitemap' . $page . '.xml';
                    // Fence before collecting: a mark older than this
                    // moment is reflected in every window queried below,
                    // a newer one must survive the commit.
                    $split_collection_fence[$filename] = microtime(true);
                    $urls = $this->collect_split_post_type_urls($post_type, $page);
                    $failed = $this->failed_conversion_sources();
                    if (!empty($failed)) {
                        return $this->split_conversion_refused($failed);
                    }
                    $result = $this->generate_sitemap_file(ABSPATH . $filename, $urls);
                    if (false === $result || is_wp_error($result)) {
                        return (false === $result) ? false : $result;
                    }
                    $staged_filenames[] = $filename;
                    $sitemap_files[] = [
                        'filename' => $filename,
                        'url'      => home_url('/' . $filename),
                        'lastmod'  => $this->get_chunk_lastmod($urls),
                        'url_count' => count($urls),
                    ];
                    $total_urls += count($urls);
                    $all_split_urls = array_merge($all_split_urls, $urls);
                }
            }

            foreach ($this->split_layout_file_owners() as $owner) {
                if ('taxonomy' !== $owner['kind']) {
                    continue;
                }
                $taxonomy = $owner['name'];
                $row = $this->count_split_taxonomy_terms($taxonomy);
                $file_slug = $owner['slug'];
                $pages = self::split_page_bound($row['url_count'] ?? 0, $per_file);
                for ($page = 1; $page <= $pages; $page++) {
                    $filename = (1 === $page) ? $file_slug . '-sitemap.xml' : $file_slug . '-sitemap' . $page . '.xml';
                    // Fence before collecting, as in the post-type loop.
                    $split_collection_fence[$filename] = microtime(true);
                    $urls = $this->collect_split_taxonomy_urls($taxonomy, $page);
                    $failed = $this->failed_conversion_sources();
                    if (!empty($failed)) {
                        return $this->split_conversion_refused($failed);
                    }
                    $result = $this->generate_sitemap_file(ABSPATH . $filename, $urls);
                    if (false === $result || is_wp_error($result)) {
                        return (false === $result) ? false : $result;
                    }
                    $staged_filenames[] = $filename;
                    $sitemap_files[] = [
                        'filename' => $filename,
                        'url'      => home_url('/' . $filename),
                        'lastmod'  => $this->get_chunk_lastmod($urls),
                        'url_count' => count($urls),
                    ];
                    $total_urls += count($urls);
                    $all_split_urls = array_merge($all_split_urls, $urls);
                }
            }

            // Index entries: warmed files + news/video when enabled, with
            // lastmod taken from the documents actually built.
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

            $index_result = $this->generate_sitemap_index($index_entries);
            if (false === $index_result) {
                return false;
            }
            if (is_wp_error($index_result)) {
                return $index_result;
            }

            // The fence rides into the commit, which clears exactly the
            // marks the committed documents resolve and leaves every newer
            // one standing — there is no snapshot to go stale against a
            // bust that lands mid-commit.
            if (!$this->commit_staged_sitemaps(array_merge(array('sitemap_index.xml'), $staged_filenames), $sitemap_files, $split_collection_fence)) {
                return false;
            }

            // A delete that landed while the commit itself was running must
            // still win (same contract as the flat warm): the transient swap
            // already happened and the serve path honors the marker, but the
            // tracking writes, the entry store and the marker clear below
            // must not revive what the operator removed.
            $delete_landed_mid_commit = $this->delete_raced_the_warm(self::SPLIT_DELETED_OPTION)
                || $this->delete_raced_the_warm(self::ENTRIES_DELETED_OPTION);

            if (!$delete_landed_mid_commit) {
                update_option('metasync_sitemap_files', $sitemap_files);
                update_option('metasync_sitemap_total_urls', $total_urls);
                update_option('metasync_sitemap_last_generated', current_time('mysql'));
                // Keep the entries as data for the headless GraphQL surface, so
                // the frontend's list and the XML always describe the same
                // collection — gated exactly like the flat warm path (a normal
                // install never writes a catalog-sized transient nothing reads).
                if (class_exists('Metasync_Headless_Config') && Metasync_Headless_Config::is_enabled()) {
                    $this->store_sitemap_entries($all_split_urls, $entries_generation_at_warm_start);
                }
                // The whole set is fresh in the split layout by definition of
                // this commit; the index belongs to that set, so record it too
                // or the first index request after every warm needlessly takes
                // the rebuild lock.
                update_option('metasync_sitemap_split_files', array_merge(array('sitemap_index.xml'), $staged_filenames), false);
                // A generation got through: an earlier failure no longer
                // describes the state and its notice must not keep showing, and
                // a deliberate generation is what brings a deleted layout back.
                delete_option(self::FAILURE_NOTICE_OPTION);
                delete_option(self::SPLIT_DELETED_OPTION);

                if ($track_generation && !wp_doing_cron()) {
                    Metasync_PostHog::feature('sitemap_generated', array(
                        'url_count' => $total_urls,
                    ));
                }

                $robots_result = $this->update_robots_txt_sitemap();
                if ($robots_result['success'] && $robots_result['action'] !== 'unchanged') {
                    set_transient('metasync_sitemap_robots_updated', $robots_result, 60);
                }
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
     * Refuse to publish a split warm whose sources all refused headless URL
     * conversion — the flat generation's verdict for the same outcome.
     *
     * Records the operator-visible failure (previous documents stay live)
     * and returns the error the caller propagates.
     *
     * @param string[] $failed_sources Sources whose every URL was refused.
     * @return WP_Error
     */
    private function split_conversion_refused(array $failed_sources)
    {
        $this->record_generation_failure($failed_sources);
        return new WP_Error(
            'sitemap_conversion_failed',
            'No URL from ' . $this->describe_sources($failed_sources) . ' could be converted to the frontend domain; kept the previous sitemap.'
        );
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
        // Memoized per generator instance: the split warm and the per-file
        // on-demand rebuilds collect one document after another, and
        // re-running the table-exists check plus the redirect selects for
        // every document multiplied the query count by the number of files.
        // An instance memo (not static) keeps test doubles that re-seed the
        // redirect tables per test working, and a request still builds one
        // generator for its whole collection.
        if (null !== $this->redirect_source_memo) {
            return $this->redirect_source_memo;
        }
        $sources = ['exact' => [], 'prefix' => []];

        if (!apply_filters('metasync_sitemap_exclude_redirect_sources', true)) {
            return $this->redirect_source_memo = $sources;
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

        return $this->redirect_source_memo = $sources;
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
        // A deleted sitemap does not "exist" even when a copy escaped the
        // sweep (an in-flight rebuild committing after the delete, a stray
        // physical file): serving refuses it through the marker, and an
        // existence check the MCP status tool calls authoritative must not
        // promise URLs that answer 404.
        if (false !== get_option(self::SPLIT_DELETED_OPTION, false)) {
            return false;
        }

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

        // Under the split layout, documents built on demand are tracked in
        // metasync_sitemap_split_files, not in metasync_sitemap_files — a
        // size that misses them would understate a freshly crawled layout.
        if (self::is_split_enabled()) {
            foreach ($this->get_split_files() as $split_name) {
                $filenames[] = $split_name;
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
        $files = get_option('metasync_sitemap_files', []);
        // Under the split layout the tracking option only advances on a
        // manual warm, while crawlers may have built every document on
        // request. Derive the list from the split freshness set instead:
        // request-built documents appear with an unknown lastmod, and
        // flat-era chunk names (which only 301 under the split layout)
        // never belong in it. The admin screen and the MCP status tool
        // both read this, so neither can report a serving sitemap as
        // "0 files".
        if (self::is_split_enabled() && is_array($files)) {
            $split_names = $this->get_split_files();
            if (!empty($split_names)) {
                $derived = array();
                $known = array();
                foreach ($files as $file) {
                    if (!is_array($file) || empty($file['filename'])) {
                        continue;
                    }
                    if (1 === preg_match('/^sitemap\d*\.xml$/', $file['filename'])) {
                        continue;
                    }
                    $known[] = $file['filename'];
                    $derived[] = $file;
                }
                foreach ($split_names as $split_name) {
                    if ('sitemap_index.xml' === $split_name || in_array($split_name, $known, true)) {
                        continue;
                    }
                    $derived[] = array(
                        'filename' => $split_name,
                        'url'      => home_url('/' . $split_name),
                        'lastmod'  => null,
                    );
                }
                return $derived;
            }
        }
        return $files;
    }

    /**
     * How many split-layout documents are waiting for their next-request
     * rebuild. Zero under the flat layout. Read by the admin tiles and the
     * MCP status tool so a scoped bust reads as "refreshing", never as
     * "Not Generated".
     *
     * @return int
     */
    public function get_split_pending_rebuild_count()
    {
        if (!self::is_split_enabled()) {
            return 0;
        }
        $stale = get_option('metasync_sitemap_stale', array());
        if (!is_array($stale) || !isset($stale['split']) || !is_array($stale['split'])) {
            return 0;
        }
        return count(array_filter($stale['split']));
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
            // The float timestamp is what lets an in-flight warm order this
            // delete against its own start: a deliberate generation that
            // began afterwards still revives, a warm the delete raced does
            // not.
            update_option(self::ENTRIES_DELETED_OPTION, array('at' => microtime(true)), false);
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

            // Split layout: per-type documents built on demand are tracked
            // only in metasync_sitemap_split_files, which the option sweep
            // below deletes — sweep their transients FIRST (the built-only
            // set is often a superset of metasync_sitemap_files), and mark
            // the layout deleted so a crawler request cannot resurrect the
            // documents through rebuild-on-miss. The flat layout's smaller
            // version of the same hole (the index URL) is closed in
            // get_rebuild_target().
            $split_files = $this->get_split_files();
            foreach ($split_files as $split_name) {
                $path = ABSPATH . $split_name;
                if (file_exists($path)) {
                    @wp_delete_file($path);
                    $deleted = true;
                }
                $split_tkey = 'metasync_vsm_' . md5($split_name);
                if (false !== get_transient($split_tkey)) {
                    delete_transient($split_tkey);
                    $deleted = true;
                }
            }
            // The captured split names are the robots sweep's only
            // enumeration source — strip their Sitemap lines before the
            // option that tracks them is cleared, or a hand-added line
            // naming a layout document would survive the delete forever.
            foreach ($split_files as $split_name) {
                if ('sitemap_index.xml' !== $split_name) {
                    $this->remove_robots_sitemap_line(home_url('/' . $split_name));
                }
            }

            // Durable in every direction: the marker is set on every
            // general/all delete — flat or split, with or without built
            // documents — and cleared only by a deliberate generation,
            // never by a flag toggle, so enabling the split layout later
            // cannot resurrect a sitemap deleted under the flat one. The
            // swept names ride along (split documents plus the flat tracked
            // chunks) so the robots.txt backstop can enumerate exactly what
            // was removed while the feature gate reads as enabled (news or
            // video still on) and the tracking options are gone — the
            // backstop never needs a filename shape, so a third-party
            // sitemap line of the same shape is untouched.
            $tracked_flat_names = [];
            foreach (get_option('metasync_sitemap_files', []) as $tracked) {
                if (is_array($tracked) && !empty($tracked['filename'])
                    && 1 === preg_match('/^sitemap\d*\.xml$/', basename($tracked['filename']))) {
                    $tracked_flat_names[] = basename($tracked['filename']);
                }
            }
            update_option(self::SPLIT_DELETED_OPTION, array(
                'at' => microtime(true),
                // The index always rides along: it is the one name whose
                // line must be swept in every delete shape, including a
                // flat-layout delete after a split-to-flat toggle whose
                // tracked entries no longer match the flat chunk shape.
                'robots_names' => array_values(array_unique(array_merge(
                    ['sitemap_index.xml'],
                    $split_files,
                    $tracked_flat_names
                ))),
            ), false);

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
            foreach (['metasync_sitemap_files', 'metasync_sitemap_total_urls', 'metasync_sitemap_last_generated', 'metasync_sitemap_split_files'] as $opt_name) {
                if (false !== get_option($opt_name, false)) {
                    $deleted = true;
                }
                delete_option($opt_name);
            }
            delete_option('metasync_sitemap_stale');
            delete_option('metasync_sitemap_rebuild_failed_at');
            // The request-rebuild timestamps described the swept documents;
            // a later deliberate generation starts a fresh set.
            delete_option(self::SPLIT_BUILT_AT_OPTION);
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

        // Term hooks. These pass (term_id, tt_id, taxonomy), not a post ID,
        // so they get their own callback routed through the term-scoped
        // bust: under the split layout only the taxonomy's own documents
        // (plus, under an embedding permalink, the post types) go stale,
        // while the flat layout falls through to the family bust either
        // way — the previous shared callback treated the term ID as a post
        // ID, found nothing, and family-busted on every term edit.
        add_action('created_term', [$this, 'auto_update_sitemap_term'], 10, 3);
        add_action('edited_term', [$this, 'auto_update_sitemap_term'], 10, 3);
        add_action('delete_term', [$this, 'auto_update_sitemap_term'], 10, 3);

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
        // for a sitemap URL rebuilds through regenerate-on-miss. Under the
        // split layout the bust is scoped to the post's own type documents
        // (plus index/home and the taxonomies the post belongs to): the
        // family-wide bust would stamp every per-type document on every
        // save and spend the layout's whole point.
        if (self::is_split_enabled()) {
            $this->bust_for_post_scoped($post_id);
            return;
        }
        $this->bust_sitemap_cache();
    }

    /**
     * Auto-update bust for term hooks (term_id, tt_id, taxonomy).
     *
     * @param int    $term_id  Term ID.
     * @param int    $tt_id    Term taxonomy ID.
     * @param string $taxonomy Taxonomy slug.
     * @return void
     */
    public function auto_update_sitemap_term($term_id, $tt_id = 0, $taxonomy = '')
    {
        if (!get_option('metasync_sitemap_auto_update', false)) {
            return;
        }
        $this->bust_sitemap_cache_for_term($term_id, $tt_id, $taxonomy);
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
            // Same scoped routing as the save-path callback above.
            if (self::is_split_enabled()) {
                $this->bust_for_post_scoped($post_id);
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

        // Under the split layout this callback must not bust anything: the
        // post's own save hooks already queue a scoped bust for its type
        // documents, and the flush marks the News family stale alongside
        // them. The flat bust here would rewrite the whole stale map and
        // mark every split document stale on every save of a recent post,
        // spending the layout's whole point on any site with the News
        // sitemap on. The flat layout keeps the family bust: it has no
        // per-type documents to protect.
        if (self::is_split_enabled()) {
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

        // Split layout: same contract as auto_update_news_sitemap() above.
        // The post's save hooks queue the scoped bust, the flush marks the
        // Video family stale with it, and a family bust here would stale
        // every split document on every save of a video-eligible post.
        // The flat layout keeps the bust: it has one family-wide cache.
        if (self::is_split_enabled()) {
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
     * A delete marker's timestamp, for ordering against a warm.
     *
     * Legacy markers (written before markers carried a timestamp) return
     * 0.0: they predate every warm this code runs, so they never block a
     * deliberate revival.
     *
     * @param string $option Marker option name.
     * @return float|false False when the marker is absent.
     */
    private function delete_marker_time($option)
    {
        $marker = get_option($option, false);
        if (false === $marker) {
            return false;
        }
        if (is_array($marker) && isset($marker['at']) && is_numeric($marker['at'])) {
            return (float) $marker['at'];
        }
        return 0.0;
    }

    /**
     * Whether a delete marker was written after the running warm began.
     *
     * @param string $option Marker option name.
     * @return bool
     */
    private function delete_raced_the_warm($option)
    {
        $at = $this->delete_marker_time($option);
        // >= , not >: a marker written in the same instant the warm sampled
        // its start is far more likely the delete racing the warm than a
        // deliberate delete-then-generate (whose marker is strictly older),
        // and the safe side of that tie is to let the delete win.
        return false !== $at && $at >= $this->warm_started_at;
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
    private function commit_staged_sitemaps($filenames, $sitemap_files, $split_collection_fence = null)
    {
        // A warm that started before an operator deleted the sitemap must
        // not resurrect it: the delete swept the live transients and set the
        // markers, and a commit here would put pre-delete XML back and let
        // the caller's bookkeeping revive tracking state the delete had
        // wiped. Markers OLDER than the warm are the deliberate-revival
        // flow (delete first, generate after) and must not block it, so the
        // check orders marker timestamps against the warm's start rather
        // than testing presence. Discard the staging and fail on a race —
        // the serve path honors the marker either way.
        if ($this->delete_raced_the_warm(self::SPLIT_DELETED_OPTION)
            || $this->delete_raced_the_warm(self::ENTRIES_DELETED_OPTION)) {
            $this->discard_staged_sitemaps($filenames);
            return false;
        }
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
            // A per-file rebuild that finished after this warm collected the
            // file left a live transient NEWER than the staged copy: keep it
            // (the document stays in the index either way — the name is
            // unchanged, only its bytes differ). Swapping would silently
            // revert the newer document with no mark left to rebuild it.
            if (null !== $split_collection_fence
                && $this->split_file_rebuilt_after($filename, isset($split_collection_fence[$filename]) ? $split_collection_fence[$filename] : 0.0)) {
                $index[$filename] = $live_key;
                continue;
            }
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
        // The stale-map read-select-write runs under the same lock the
        // scoped-bust flush takes, so a flush that lands mid-commit cannot
        // be overwritten by the commit's write (and vice versa).
        $locked = $this->acquire_split_flush_lock();
        try {
            $stale = get_option('metasync_sitemap_stale', array());
            if (!is_array($stale)) {
                $stale = array();
            }
            $stale['general'] = false;
            // Selective, never wholesale: a bust that landed while this warm was
            // collecting marked documents whose staged copies predate the
            // change, and clearing those would publish a pre-save snapshot as
            // fresh with nothing left to rebuild it. A mark survives unless the
            // document's own collection fence postdates it. The flat warm passes
            // no fence and clears every split mark, which mirrors its family-
            // wide semantics and sweeps any marks left over from a layout
            // switch.
            if (isset($stale['split']) && is_array($stale['split'])) {
                if (null === $split_collection_fence) {
                    $stale['split'] = array();
                } else {
                    foreach ($stale['split'] as $marked_name => $mark) {
                        if (!isset($split_collection_fence[$marked_name])) {
                            // Not rebuilt by this warm: keep.
                            continue;
                        }
                        if (!is_numeric($mark) || (float) $mark >= (float) $split_collection_fence[$marked_name]) {
                            // Newer than (or written in the same instant as)
                            // that file's collection (or a legacy unordered
                            // mark): keep — ties go to the invalidation.
                            continue;
                        }
                        unset($stale['split'][$marked_name]);
                    }
                }
            }
            update_option('metasync_sitemap_stale', $stale, false);
        } finally {
            if ($locked) {
                delete_option(self::SPLIT_FLUSH_LOCK_OPTION);
            }
        }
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
     * Whether a filename belongs to the general sitemap family whose
     * lifecycle the delete marker governs.
     *
     * Covers the split layout's index and per-type files and the flat
     * layout's sitemap.xml / sitemapN.xml chunks, in either layout: a
     * transient or physical copy that survives a delete must not be served,
     * adopted back into storage, or regenerated while the marker stands.
     * News and Video keep their own lifecycle and are exempt.
     *
     * @param string $filename Sitemap basename.
     * @return bool
     */
    private function name_governed_by_delete_marker($filename)
    {
        if ('sitemap_index.xml' === $filename) {
            return true;
        }
        if (1 === preg_match('/^sitemap\d*\.xml$/', $filename)) {
            return true;
        }
        return !in_array($filename, ['news-sitemap.xml', 'video-sitemap.xml'], true)
            && self::is_split_enabled()
            && false !== self::parse_split_sitemap_filename($filename);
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

        // A deleted sitemap must not be resurrected by adoption: while the
        // delete marker stands, a stray physical general-family file is left
        // untouched instead of being written back into a live transient.
        // Serving already refuses it; the next deliberate generation
        // replaces the state anyway.
        if ($adopt
            && false !== get_option(self::SPLIT_DELETED_OPTION, false)
            && $this->name_governed_by_delete_marker($basename)) {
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
            // The split branch matches the raw filename shape the rewrite
            // rule claims, not the parsed-valid subset: a page-0 name
            // (`{slug}-sitemap0.xml`) is this plugin's URL to answer with a
            // 404, not to decline so the rewrite's now-empty main query
            // renders the front page for it.
            $is_known_name = (bool) preg_match('/^(news-|video-)?sitemap(_index)?\d*\.xml$/', $filename)
                || (self::is_split_enabled() && (bool) preg_match('/^[a-z0-9_-]+-sitemap\d*\.xml$/', $filename));
            if (!$is_known_name) {
                return;
            }
            $matched_rewrite = true;
        } else {
            // Fallback path: REQUEST_URI regex for sites where rewrite rules are
            // not engaged (e.g. pretty permalinks disabled or pre-flush state).
            $request_uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
            $request_uri = strtok($request_uri, '?');

            $sitemap_pattern = self::is_split_enabled()
                ? '/\/((news-|video-)?sitemap(_index)?\d*\.xml|[a-z0-9_-]+-sitemap\d*\.xml)$/'
                : '/\/((news-|video-)?sitemap(_index)?\d*\.xml)$/';
            if (!preg_match($sitemap_pattern, $request_uri, $matches)) {
                return;
            }

            $filename = $matches[1];
        }

        if (empty($filename)) {
            return;
        }

        // A deleted sitemap stays deleted even when a transient escaped the
        // sweep (a rebuild that raced the delete, a crash between commit and
        // tracking, a stray physical file re-absorbed): the marker is
        // honored at serving time for the general family's names in EITHER
        // layout — the split index and per-type files, and the flat
        // sitemap.xml / sitemapN.xml chunks. News and Video keep their own
        // lifecycle. This runs FIRST, before the flat-to-index redirect and
        // the alias redirects alike: a deleted document's URL must answer
        // 404 directly, not 301 to something that 404s one hop later —
        // advertising a permanent redirect for a deleted URL reads as
        // "moved" when the truth is "gone".
        if (false !== get_option(self::SPLIT_DELETED_OPTION, false)
            && $this->name_governed_by_delete_marker($filename)) {
            if ($matched_rewrite) {
                metasync_discard_buffered_output();
                status_header(404);
                nocache_headers();
                header('X-Robots-Tag: noindex');
                exit;
            }
            return;
        }

        // Under the split layout the flat files no longer exist, but their
        // URLs must keep resolving: crawlers and old references (robots.txt
        // archives, Search Console) need to be sent to the new index, not
        // into a 404. Permanent so everyone re-learns the layout once.
        if (self::is_split_enabled() && preg_match('/^sitemap\d*\.xml$/', $filename)) {
            metasync_discard_buffered_output();
            wp_redirect(esc_url_raw($this->sitemap_index_url), 301);
            exit;
        }

        // Under the split layout, a parseable per-type name the layout does
        // (this gate runs BEFORE the alias redirects: an unresolvable name
        // must 404 directly, not 301 to a canonical that 404s one hop later)
        // not serve (an unselected slug, a page beyond the count-derived
        // bound, an empty post-type selection) must not fall back to
        // whatever stale transient happens to exist for it — the bound the
        // index advertises applies to serving, not only to rebuilding. The
        // News and Video family names are exempt WHILE those sitemaps are
        // enabled: they parse as split filenames (`news` is a reserved
        // slug) but belong to their own sitemaps with their own lifecycle.
        // With the family disabled the names stay refused, so a leftover or
        // poisoned transient cannot advertise a sitemap the operator turned
        // off (or a reserved URL for a like-named CPT).
        $family_exempt = false;
        if (in_array($filename, ['news-sitemap.xml', 'video-sitemap.xml'], true)) {
            $family_settings = get_option(
                'news-sitemap.xml' === $filename ? 'metasync_news_sitemap_settings' : 'metasync_video_sitemap_settings',
                []
            );
            $family_exempt = is_array($family_settings) && !empty($family_settings['enabled']);
        }
        if (self::is_split_enabled()
            && !$family_exempt
            && ($split_parsed = self::parse_split_sitemap_filename($filename)) !== false
            && false === $this->resolve_split_slug($split_parsed['slug'], $split_parsed['page'])) {
            if ($matched_rewrite) {
                metasync_discard_buffered_output();
                status_header(404);
                nocache_headers();
                header('X-Robots-Tag: noindex');
                exit;
            }
            return;
        }

        // Page-zero names (`{slug}-sitemap0.xml`, `-sitemap00.xml`, …) never
        // parse, so the gate above skips them — but they are still this
        // layout's URL shapes and must be answered with its 404, not left to
        // fall through to a leftover transient or the canonical redirects.
        if (self::is_split_enabled()
            && !$family_exempt
            && 1 === preg_match('/^[a-z0-9_-]+-sitemap0+\.xml$/', $filename)) {
            if ($matched_rewrite) {
                metasync_discard_buffered_output();
                status_header(404);
                nocache_headers();
                header('X-Robots-Tag: noindex');
                exit;
            }
            return;
        }

        // Page-1 aliases (`{slug}-sitemap1.xml` and leading-zero variants)
        // name the same document as the canonical unnumbered file; the layout
        // never stores a numbered page 1, so answer them with the one URL
        // instead of serving a duplicate copy of it.
        if (self::is_split_enabled() && preg_match('/^([a-z0-9_-]+)-sitemap0*1\.xml$/', $filename, $alias_matches)) {
            metasync_discard_buffered_output();
            wp_redirect(esc_url_raw(home_url('/' . $alias_matches[1] . '-sitemap.xml')), 301);
            exit;
        }

        // Leading-zero page numbers beyond 1 (`{slug}-sitemap07.xml`) parse
        // as page 7 but nothing ever stores that spelling — a canonical URL
        // exists for the same document, so redirect instead of building a
        // duplicate non-canonical copy.
        if (self::is_split_enabled() && preg_match('/^([a-z0-9_-]+)-sitemap0+(\d+)\.xml$/', $filename, $alias_matches)) {
            $canonical_page = (int) $alias_matches[2];
            $canonical_name = (1 === $canonical_page)
                ? $alias_matches[1] . '-sitemap.xml'
                : $alias_matches[1] . '-sitemap' . $canonical_page . '.xml';
            metasync_discard_buffered_output();
            wp_redirect(esc_url_raw(home_url('/' . $canonical_name)), 301);
            exit;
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

        // A rebuild lock that was never released belongs to a build whose
        // worker was killed outright, so no shutdown code ran for it. By the
        // time the marker written before that build has lapsed, its lock has
        // expired too. Count it as a failure now instead of starting another
        // build straight away.
        if ('' !== $rebuild_target && $this->reclaim_dead_rebuild_lock()) {
            $rebuild_target = '';
            $rebuild_in_progress = true;
        }

        if ('' !== $rebuild_target) {
            // Under the split layout each document is built independently,
            // so the lock belongs to the document: a cold crawl fetching
            // several per-type files in parallel must not have every worker
            // but the first spin on one global lock and 503 — the holder is
            // only ever rebuilding the file it was asked for. The flat
            // layout (and news/video) rebuild whole families in one go and
            // keep the family-wide lock.
            $lock_name = ('split' === $rebuild_target)
                ? 'metasync_vsm_rebuild_lock_' . md5($filename)
                : 'metasync_vsm_rebuild_lock';
            if ($this->acquire_regen_lock($lock_name)) {
                $this->hold_rebuild_lock($lock_name);
                // Record the failure before starting the expensive rebuild.
                // Code that runs after a fatal cannot be relied on to write
                // it: a shutdown callback can run out of memory, and a worker
                // that is killed outright runs nothing at all. The marker is
                // dated ahead by the PHP time limit (see
                // rebuild_guard_seconds()), so a build that dies inside that
                // limit still leaves a whole retry pause behind it. A
                // successful or empty rebuild clears it in the finally block.
                // A build that fails normally moves the stamp to its time of
                // failure. A request for the same document that arrives while
                // this build runs sees the marker and is served the previous
                // copy at once, or an immediate 503 when no copy exists,
                // instead of waiting on the lock.
                $this->record_rebuild_failure($filename, time() + $this->rebuild_guard_seconds());
                $rebuild_succeeded = false;
                try {
                    if ($this->sitemaps_are_stale($filename) || false === $this->get_virtual_sitemap_file($filename)) {
                        if ('news' === $rebuild_target) {
                            // The news and video results are not judged here.
                            // Only a build that dies leaves the marker written
                            // above in place.
                            $this->generate_news_sitemap();
                            $rebuild_succeeded = true;
                        } elseif ('video' === $rebuild_target) {
                            $this->generate_video_sitemap();
                            $rebuild_succeeded = true;
                        } elseif ('split' === $rebuild_target) {
                            // Same result-judged contract as the flat rebuild
                            // below: a document with no entries (an unknown
                            // slug, a page beyond the count-derived bound) is
                            // a 404, not a failure. A page inside the bound
                            // that filters to zero URLs is not an error at
                            // all — it is stored as a valid empty urlset.
                            $result = $this->rebuild_split_sitemap_file($filename);
                            $is_empty_site = is_wp_error($result) && 'no_urls' === $result->get_error_code();
                            if (!$is_empty_site && (false === $result || is_wp_error($result))) {
                                $rebuild_in_progress = true;
                            } else {
                                $rebuild_succeeded = true;
                            }
                        } else {
                            // Judge the rebuild by its own result, not by whether the
                            // requested file exists afterwards: a save during the
                            // rebuild, or a chunk that no longer exists, is not a
                            // failure. A site with no content is not one either.
                            $result = $this->generate_sitemap();
                            $is_empty_site = is_wp_error($result) && 'no_urls' === $result->get_error_code();
                            if (!$is_empty_site && (false === $result || is_wp_error($result))) {
                                $rebuild_in_progress = true;
                            } else {
                                $rebuild_succeeded = true;
                            }
                        }
                    } else {
                        // Another request completed the rebuild after the
                        // initial read, so the pre-written failure marker is
                        // no longer needed.
                        $rebuild_succeeded = true;
                    }
                    $virtual_content = $this->get_virtual_sitemap_file($filename);
                    if (false === $virtual_content && false !== $previous_content) {
                        $virtual_content = $previous_content;
                    }
                } catch (Throwable $rebuild_error) {
                    unset($rebuild_error);
                    $rebuild_in_progress = true;
                    if (false !== $previous_content) {
                        $virtual_content = $previous_content;
                    }
                } finally {
                    // Under the split layout the cooldown key is the document
                    // itself, so the clear and the re-stamp stay per file.
                    if ($rebuild_succeeded) {
                        $this->clear_rebuild_failure($this->rebuild_cooldown_key($filename));
                    } else {
                        // Stamp the failure at the time the build failed.
                        $this->record_rebuild_failure($filename);
                    }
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
        nocache_headers();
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
     * The option value is the acquisition timestamp. A rebuild that is killed
     * without releasing would otherwise pin the sitemap forever, so a lock
     * older than REBUILD_LOCK_TTL counts as expired. On the request path
     * reclaim_dead_rebuild_lock() runs first and turns such a lock into a
     * retry pause; the check here only covers a lock that expires between
     * the two.
     *
     * @param string $lock_name Full option name for the lock.
     * @return bool True when this request acquired the lock.
     */
    private function acquire_regen_lock($lock_name)
    {
        $existing = get_option($lock_name);
        if (false !== $existing) {
            if ((int) $existing >= time() - self::REBUILD_LOCK_TTL) {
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
     * How far ahead the failure marker is dated before a request-time rebuild.
     *
     * The retry pause must outlast the build, and no code can be relied on
     * after a fatal. Dating the marker by the PHP time limit means a build
     * that dies inside that limit still leaves a whole pause behind it. The
     * lock lifetime is the floor, because a time limit of zero means
     * unlimited. The cap keeps a host with an hour-scale limit from pausing
     * its sitemap for that long after an early death such as an out-of-memory
     * fatal. A build that dies past the cap gets a shorter pause or none.
     *
     * @param int|null $time_limit PHP time limit in seconds. Defaults to the
     *                              running limit.
     * @return int Seconds.
     */
    private function rebuild_guard_seconds($time_limit = null)
    {
        if (null === $time_limit) {
            $time_limit = (int) ini_get('max_execution_time');
        }
        return min(max(self::REBUILD_LOCK_TTL, (int) $time_limit), self::REBUILD_GUARD_MAX);
    }

    /**
     * Treat a rebuild lock that was never released as a failed rebuild.
     *
     * A build whose worker is killed outright runs no shutdown code, so the
     * marker written before it keeps its scheduled time and says nothing
     * about when the build died. Once that marker has lapsed, the expired
     * lock is the only trace left. Every marker entry is dated again, so the
     * next request waits one more pause, and the lock is deleted. A lock
     * that comes with no marker, from an older plugin version or from a
     * build that had already committed, is only cleared and does not delay
     * the request. Under the split layout the per-file locks expire on
     * their own TTL; this reaper covers the family-wide lock the flat
     * layout and news/video share.
     *
     * @return bool True when a dead build was found and this request must wait.
     */
    private function reclaim_dead_rebuild_lock()
    {
        $lock_name = 'metasync_vsm_rebuild_lock';
        $held_since = get_option($lock_name);
        if (false === $held_since || (int) $held_since >= time() - self::REBUILD_LOCK_TTL) {
            return false;
        }

        $failures = get_option('metasync_sitemap_rebuild_failed_at', array());
        if (empty($failures) || !is_array($failures)) {
            delete_option($lock_name);
            return false;
        }

        foreach (array_keys($failures) as $family) {
            $failures[$family] = time();
        }
        update_option('metasync_sitemap_rebuild_failed_at', $failures, false);
        delete_option($lock_name);
        return true;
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
     * Cooldown key for a filename: per-file under the split layout, family
     * otherwise.
     *
     * One split file failing must not 503 every other cold per-type file:
     * the files are independent documents with independent builders, so the
     * pause belongs to the document, not the family. The flat layout (and
     * news/video) keep the family-wide pause their whole-set rebuilds need.
     *
     * @param string $filename Sitemap basename.
     * @return string Cooldown map key.
     */
    private function rebuild_cooldown_key($filename)
    {
        if (self::is_split_enabled() && false !== self::parse_split_sitemap_filename($filename)) {
            return $filename;
        }
        return self::sitemap_family_for_filename($filename);
    }

    /**
     * Remember that a request-time rebuild failed, so the next requests do not
     * each retry the whole build.
     *
     * @param string $filename Sitemap basename that was being rebuilt.
     * @param int|null $at     Time the failure counts from. Defaults to now.
     * @return void
     */
    private function record_rebuild_failure($filename, $at = null)
    {
        $failures = get_option('metasync_sitemap_rebuild_failed_at', array());
        if (!is_array($failures)) {
            $failures = array();
        }
        $failures[$this->rebuild_cooldown_key($filename)] = null === $at ? time() : (int) $at;
        update_option('metasync_sitemap_rebuild_failed_at', $failures, false);
    }

    /**
     * Forget a recorded rebuild failure after a successful rebuild.
     *
     * @param string $key Cooldown key (a family, or a split filename).
     * @return void
     */
    private function clear_rebuild_failure($key)
    {
        $failures = get_option('metasync_sitemap_rebuild_failed_at', array());
        if (is_array($failures) && isset($failures[$key])) {
            unset($failures[$key]);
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
        $key = $this->rebuild_cooldown_key($filename);
        if (!is_array($failures) || empty($failures[$key])) {
            return false;
        }
        $pause = (int) apply_filters('metasync_sitemap_rebuild_retry_pause', 300);
        return (int) $failures[$key] > time() - $pause;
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

        // A deleted sitemap stays deleted in either layout: the marker set
        // by delete_sitemap() keeps a crawler request — and the flat
        // known-names and empty-general fallbacks below — from resurrecting
        // what the operator removed, until a deliberate generation clears
        // it. (News and Video returned above: their lifecycle is their own.)
        if (false !== get_option(self::SPLIT_DELETED_OPTION, false)) {
            return '';
        }

        // Split layout: the index and every per-type file can be rebuilt on
        // request. Anything else (a flat name would have redirected already;
        // an unselected or unknown slug has no document) must not hold the
        // rebuild lock — it 404s instead.
        if (self::is_split_enabled()) {
            if ('sitemap_index.xml' === $filename) {
                return 'split';
            }
            $parsed = self::parse_split_sitemap_filename($filename);
            if (false !== $parsed && false !== $this->resolve_split_slug($parsed['slug'], $parsed['page'])) {
                return 'split';
            }
            return '';
        }

        $known_files = get_option('metasync_sitemap_files', []);
        $known_names = array_column($known_files, 'filename');
        // The index rebuilds on miss for a site that has generated one and
        // for a virgin one that never deleted anything: the delete marker
        // is what separates those, and a deleted site never reaches this
        // line (the gate above returned early), so the first-ever request
        // still generates the index as it always did.
        $known_names[] = 'sitemap_index.xml';
        if (in_array($filename, $known_names, true) || $this->should_rebuild_empty_general_sitemap($filename)) {
            return 'general';
        }
        return '';
    }

    /**
     * Whether a general sitemap miss should rebuild even with no tracked files.
     *
     * Reached only when the delete marker is absent (get_rebuild_target()
     * checks it first), so a virgin site — no last_generated, no marker —
     * still regenerates sitemap.xml / sitemap_index.xml on the first
     * request, as it always did, while a generated-then-deleted one stays
     * deleted through the marker instead of through a blanket
     * last_generated requirement.
     *
     * @param string $filename Requested sitemap basename.
     * @return bool
     */
    private function should_rebuild_empty_general_sitemap($filename)
    {
        return in_array($filename, array('sitemap.xml', 'sitemap_index.xml'), true);
    }
}
