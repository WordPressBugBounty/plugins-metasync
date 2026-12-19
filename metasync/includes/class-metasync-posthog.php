<?php
/**
 * Consent-gated PostHog product analytics for MetaSync.
 *
 * Only explicit server-side events are sent. Autocapture and session recording
 * are intentionally not used. High-frequency activity (admin page views,
 * platform polling, automated purges/submits, backoff, editor micro-actions)
 * is not tracked at all. Activity that can repeat or burst (MCP write tools,
 * Content Genius syncs, platform imports, editor saves) is counted and rolled
 * up instead of sent per-event, and recurring failure signals are deduped.
 * Every event carries a `site` group so user-0 (cron/platform) events and
 * admin events can be joined per site.
 *
 * @package Metasync
 */

if (!defined('WPINC')) {
    die;
}

class Metasync_PostHog {
    private const OPT_IN_OPTION = 'metasync_analytics_opt_in';
    private const EXPLICIT_CONSENT_OPTION = 'metasync_analytics_consent_explicit';
    private const VERSION_OPTION = 'metasync_analytics_version';
    private const DEFAULT_HOST = 'https://posthog.internal.searchatlas.com';
    private const BATCH_PATH = '/batch/';
    private const CAPTURE_PATH = '/capture/';
    private const GROUP_TYPE = 'site';
    private const GROUP_IDENTIFIED_OPTION = 'metasync_ph_group_identified';
    private const ROLLUP_PREFIX = 'metasync_ph_rollup_';
    private const ROLLUP_FLUSH_HOOK = 'metasync_ph_flush_rollups';
    private const ONCE_PREFIX = 'metasync_ph_once_';
    // Must not share ROLLUP_PREFIX: flush_rollups() scans that prefix.
    private const ROLLUP_LOCK_PREFIX = 'metasync_ph_lock_rollup_';
    private const ROLLUP_LOCK_STALE_AFTER = 30;
    // Per-tool map cap in the daily MCP summary payload (top N by call count).
    // MUST stay <= FLAT_MAP_LIMIT: sanitize_properties() drops whole maps
    // above that cap, so raising this past it silently deletes the tools map
    // from every summary (pinned by a unit test).
    private const MCP_TOOL_NAME_LIMIT = 20;
    // Hard cap for flat counter maps accepted by sanitize_properties().
    private const FLAT_MAP_LIMIT = 25;
    // Property keys never sent, at every level. Checked AFTER sanitize_key().
    // Exception: the explicit issue report (track_issue_report()) is posted
    // directly and never passes through sanitize_properties(), so it may carry
    // site_url and similar contact fields. Never route those via track()/feature().
    private const DENYLIST_KEYS = array('site_url', 'api_key', 'password', 'email', 'name', 'content', 'url', 'token', 'uuid');
    // Lifecycle events fire right before the request ends (deactivation
    // redirects and exits immediately after), so they are sent synchronously —
    // a non-blocking socket can be torn down before the write completes on
    // FPM/Litespeed hosts, losing exactly the churn signal we want.
    private const LIFECYCLE_EVENTS = array('plugin_activated', 'plugin_deactivated', 'plugin_uninstalled');
    private static $instance = null;
    private $deleting_settings = array();
    private const FEATURE_DAY_OPTION = 'metasync_ph_feature_snapshot_day';
    private const FEATURE_SCHEMA_VERSION = 2;

    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('metasync_analytics_event', array($this, 'handle_event'), 10, 2);
        add_action('metasync_analytics_event_once', array($this, 'handle_event_once'), 10, 4);
        add_action('metasync_analytics_rollup', array($this, 'track_rollup'), 10, 3);
        add_action('metasync_analytics_import_batch', array($this, 'track_import_batch'), 10, 5);
        add_action(self::ROLLUP_FLUSH_HOOK, array($this, 'flush_rollups'));
        add_action('metasync_mcp_tool_executed', array($this, 'track_mcp_tool'), 10, 4);
        add_action('metasync_content_genius_sync', array($this, 'track_content_genius_sync'), 10, 3);
        add_action('metasync_api_backoff_triggered', array($this, 'track_api_backoff'), 10, 1);
        add_action('metasync_error_logged', array($this, 'track_plugin_error'), 10, 2);
        add_action('metasync_auto_redirect_created', array($this, 'track_auto_redirect'), 10, 0);
        add_filter('rest_request_after_callbacks', array($this, 'track_rest_request'), 10, 3);
        add_action('update_option_metasync_options', array($this, 'track_settings_save'), 10, 3);
        add_action('update_option_metasync_code_minification', array($this, 'track_minification_save'), 10, 3);
        add_action('init', array($this, 'run_version_check'), 2);
        // Run after the legacy consent migration, in every active-site context.
        add_action('init', array($this, 'maybe_snapshot_features'), 3);
        add_action('added_option', array($this, 'settings_option_added'), 10, 2);
        add_action('updated_option', array($this, 'settings_option_updated'), 10, 3);
        add_action('delete_option', array($this, 'settings_option_deleting'), 10, 1);
        add_action('deleted_option', array($this, 'settings_option_deleted'), 10, 1);
    }

    /**
     * One-time-per-version checks: version adoption and consent migration.
     *
     * Legacy GA4 builds force-wrote the opt-in option to 'yes' whenever it was
     * missing, so an existing 'yes' was never a deliberate user choice. When
     * this plugin version first runs, reset an inherited 'yes' unless consent
     * was given explicitly through the wizard or settings toggle afterwards.
     *
     * A version change also reports plugin_updated (adoption signal);
     * plugin_uninstalled is fired from uninstall.php.
     *
     * The stored version (VERSION_OPTION) is deliberately non-autoloaded, so
     * reading it is a real database query on sites without a persistent object
     * cache. Both checks only matter to an administrator or a scheduled task,
     * so public page views skip the read entirely instead of paying for it on
     * every request. A version bump is still caught by the next admin or cron
     * request, which always follows a plugin update.
     */
    public function run_version_check() {
        $doing_cron = function_exists('wp_doing_cron') && wp_doing_cron();
        if (!is_admin() && !$doing_cron) {
            return;
        }

        $version = defined('METASYNC_VERSION') ? METASYNC_VERSION : '0';
        $previous = get_option(self::VERSION_OPTION, '');
        if ($previous === $version) {
            return;
        }
        update_option(self::VERSION_OPTION, $version, false);

        if ($previous !== '' && $previous !== $version) {
            $this->track('plugin_updated', array(
                'from_version' => substr((string) $previous, 0, 20),
                'to_version' => substr((string) $version, 0, 20),
            ));
        }

        if (get_option(self::OPT_IN_OPTION) === 'yes' && get_option(self::EXPLICIT_CONSENT_OPTION) !== 'yes') {
            update_option(self::OPT_IN_OPTION, 'no');
        }
    }

    /**
     * Static privacy boundary. Each module declares an exact option + section,
     * toggle path => [stored default, runtime coercion, invert], and non-toggle
     * paths whose VALUES must never leave the site. No option/key discovery.
     * IDs are module_path (dots become underscores); changing this is a schema
     * change. Even credential fields are deliberately absent, not redacted.
     */
    private $pending_errors = array();
    private $registry_cache = null;

    /** The registry is static, and updated_option fires for every option on the site: build it once. */
    private function settings_registry() {
        if ($this->registry_cache === null) {
            $this->registry_cache = $this->build_settings_registry();
        }
        return $this->registry_cache;
    }

    private function build_settings_registry() {
        return array(
            'general' => array('metasync_options', 'general', array(
                'otto_pixel_uuid' => array('', 'truthy', false),
                'otto_disable_on_loggedin' => array(false, 'boolean', true),
                'otto_disable_preview_button' => array(false, 'boolean', true),
                'otto_disable_for_bots' => array(false, 'truthy', true),
                'hide_dashboard_framework' => array(false, 'boolean', true),
                'show_admin_bar_status' => array(true, 'truthy', false),
                'disable_common_robots_metabox' => array(false, 'truthy', true),
                'disable_advance_robots_metabox' => array(false, 'truthy', true),
                'disable_redirection_metabox' => array(false, 'truthy', true),
                'disable_canonical_metabox' => array(false, 'truthy', true),
                'disable_social_opengraph_metabox' => array(false, 'truthy', true),
                'disable_schema_markup_metabox' => array(false, 'truthy', true),
                'disable_language_alternates_metabox' => array(false, 'truthy', true),
                'disable_seo_metabox' => array(false, 'truthy', true),
                'open_external_links' => array(false, 'truthy', false),
                'sync_seo_values_to_other_plugins' => array(false, 'true_one', false),
                'seo_priority' => array('custom', 'otto', false),
            ), 'otto_wp_rocket_compat otto_sg_optimizer_compat bookingpress_session_compat otto_bot_whitelist otto_bot_blacklist periodic_clear_otto_cache periodic_clear_ottopage_cache periodic_clear_ottopost_cache default_page_builder plugin_access_roles content_genius_sync_roles enabled_plugin_css enabled_elementor_plugin_css enabled_elementor_plugin_css_color white_label_plugin_name white_label_plugin_description white_label_plugin_author white_label_plugin_author_uri white_label_plugin_uri white_label_plugin_menu_slug white_label_plugin_menu_icon whitelabel_otto_name'),
            'seo_controls' => array('metasync_options', 'seo_controls', array(
                'index_date_archives' => array(false, 'true_string', false),
                'index_tag_archives' => array(false, 'true_string', false),
                'index_author_archives' => array(false, 'true_string', false),
                'index_category_archives' => array(false, 'true_string', false),
                'index_format_archives' => array(false, 'true_string', false),
                'override_robots_tags' => array(false, 'true_string', false),
                'add_nofollow_to_external_links' => array(false, 'true_string', false),
                'enable_googleinstantindex' => array(false, 'true_string', false),
                'enable_binginstantindex' => array(false, 'true_string', false),
                'noindex_empty_archives' => array(false, 'true_string', false),
            ), ''),
            'breadcrumbs' => array('metasync_options', 'breadcrumbs', array(
                'enabled' => array(true, 'truthy', false),
                'show_current_page' => array(true, 'truthy', false),
                'disable_schema' => array(false, 'truthy', true),
            ), 'separator home_label home_url prefix_text archive_label_format'),
            'schema' => array('metasync_options', 'schema', array(
                'website_searchbox' => array(false, 'truthy', false),
                'override_woocommerce_schema' => array(false, 'truthy', false),
            ), 'org_name org_url org_logo org_contact_telephone org_contact_type org_same_as website_name website_url'),
            'localseo' => array('metasync_options', 'localseo', array(), 'local_seo_person_organization local_seo_name local_seo_logo local_seo_url local_seo_email local_seo_phone address.street address.locality address.region address.postalcode address.country local_seo_business_type local_seo_hours_format days times phonetype phonenumber local_seo_price_range local_seo_about_page local_seo_contact_page local_seo_geo_coordinates'),
            'codesnippets' => array('metasync_options', 'codesnippets', array(), 'header_snippet footer_snippet'),
            'common_robots_meta' => array('metasync_options', 'common_robots_meta', array(
                'noindex' => array(false, 'truthy', false),
                'nofollow' => array(false, 'truthy', false),
                'noarchive' => array(false, 'truthy', false),
                'noimageindex' => array(false, 'truthy', false),
                'nosnippet' => array(false, 'truthy', false),
            ), ''),
            'advance_robots_meta' => array('metasync_options', 'advance_robots_meta', array(
                'max-snippet.enable' => array(false, 'truthy', false),
                'max-video-preview.enable' => array(false, 'truthy', false),
                'max-image-preview.enable' => array(false, 'truthy', false),
            ), 'max-snippet.length max-video-preview.length max-image-preview.length'),
            'common_meta_settings' => array('metasync_options', 'common_meta_settings', array(
                'open_graph_meta_tags' => array(null, 'present', false),
                'facebook_meta_tags' => array(null, 'present', false),
                'twitter_meta_tags' => array(null, 'present', false),
                'og_image_dimensions' => array('true', 'not_false_string', false),
                'article_timestamps' => array('true', 'not_false_string', false),
                'article_author' => array('true', 'not_false_string', false),
                'article_section' => array('true', 'not_false_string', false),
                'article_tags' => array('true', 'not_false_string', false),
                'twitter_image_alt' => array('true', 'not_false_string', false),
            ), ''),
            'searchengines' => array('metasync_options', 'searchengines', array(), 'bing_site_verification baidu_site_verification alexa_site_verification yandex_site_verification google_site_verification pinterest_site_verification norton_save_site_verification'),
            'social_meta' => array('metasync_options', 'social_meta', array(), 'facebook_page_url facebook_authorship facebook_admin facebook_app twitter_username'),
            'headless' => array('metasync_options', 'headless', array(
                'enabled' => array(false, 'boolean', false),
            ), 'frontend_domain slash_policy path_prefixes refresh_interval_minutes'),
            'whitelabel' => array('metasync_options', 'whitelabel', array(
                'hide_settings' => array(false, 'truthy', false),
                'access_control.hide_dashboard.enabled' => array(false, 'truthy', false),
                'access_control.hide_settings.enabled' => array(false, 'truthy', false),
                'access_control.hide_indexation_control.enabled' => array(false, 'truthy', false),
                'access_control.hide_redirections.enabled' => array(false, 'truthy', false),
                'access_control.hide_robots.enabled' => array(false, 'truthy', false),
                'access_control.hide_xml_sitemap.enabled' => array(false, 'truthy', false),
                'access_control.hide_import_seo.enabled' => array(false, 'truthy', false),
                'access_control.hide_custom_pages.enabled' => array(false, 'truthy', false),
                'access_control.hide_sync_log.enabled' => array(false, 'truthy', false),
                'access_control.hide_compatibility.enabled' => array(false, 'truthy', false),
                'access_control.hide_report_issue.enabled' => array(false, 'truthy', false),
                'access_control.hide_advanced.enabled' => array(false, 'truthy', false),
                'access_control.hide_mcp.enabled' => array(false, 'truthy', false),
            ), 'logo logo_light logo_dark domain color_palette quick_links access_control.hide_dashboard.type access_control.hide_dashboard.allowed_roles access_control.hide_dashboard.allowed_users access_control.hide_settings.type access_control.hide_settings.allowed_roles access_control.hide_settings.allowed_users access_control.hide_indexation_control.type access_control.hide_indexation_control.allowed_roles access_control.hide_indexation_control.allowed_users access_control.hide_redirections.type access_control.hide_redirections.allowed_roles access_control.hide_redirections.allowed_users access_control.hide_robots.type access_control.hide_robots.allowed_roles access_control.hide_robots.allowed_users access_control.hide_xml_sitemap.type access_control.hide_xml_sitemap.allowed_roles access_control.hide_xml_sitemap.allowed_users access_control.hide_import_seo.type access_control.hide_import_seo.allowed_roles access_control.hide_import_seo.allowed_users access_control.hide_custom_pages.type access_control.hide_custom_pages.allowed_roles access_control.hide_custom_pages.allowed_users access_control.hide_sync_log.type access_control.hide_sync_log.allowed_roles access_control.hide_sync_log.allowed_users access_control.hide_compatibility.type access_control.hide_compatibility.allowed_roles access_control.hide_compatibility.allowed_users access_control.hide_report_issue.type access_control.hide_report_issue.allowed_roles access_control.hide_report_issue.allowed_users access_control.hide_advanced.type access_control.hide_advanced.allowed_roles access_control.hide_advanced.allowed_users access_control.hide_mcp.type access_control.hide_mcp.allowed_roles access_control.hide_mcp.allowed_users'),
            'minification' => array('metasync_code_minification', '', array(
                'enable_css_minify' => array(false, 'truthy', false),
                'enable_js_minify' => array(false, 'truthy', false),
                'enable_js_defer' => array(false, 'truthy', false),
                'enable_js_delay' => array(false, 'truthy', false),
            ), 'css_exclude_handles js_exclude_handles js_defer_exclude_handles js_delay_handles js_delay_patterns cache_ttl_days'),
            'media' => array('metasync_media_optimization', '', array(
                'enable_conversion' => array(false, 'truthy', false),
                'convert_existing_sizes' => array(true, 'truthy', false),
                'enable_lazy_loading' => array(false, 'truthy', false),
                'lazy_load_iframes' => array(true, 'truthy', false),
                'enable_dimension_injection' => array(false, 'truthy', false),
            ), 'conversion_format conversion_quality conversion_strategy max_image_dimensions lcp_skip_count exclude_classes exclude_urls'),
            'sitemap' => array('metasync_sitemap_settings', '', array(), 'post_types categories tags taxonomies excluded_urls'),
            'sitemap_enabled' => array('metasync_sitemap_enabled', '', array(
                '' => array(null, 'sitemap', false),
            ), ''),
            'sitemap_auto_update' => array('metasync_sitemap_auto_update', '', array(
                '' => array(false, 'truthy', false),
            ), ''),
            'news_sitemap' => array('metasync_news_sitemap_settings', '', array(
                'enabled' => array(false, 'truthy', false),
            ), 'post_types categories tags taxonomies excluded_urls publication_name publication_language'),
            'video_sitemap' => array('metasync_video_sitemap_settings', '', array(
                'enabled' => array(false, 'truthy', false),
                'auto_detect' => array(true, 'truthy', false),
            ), 'post_types taxonomies excluded_urls video_url_meta_keys video_thumbnail_meta_keys'),
            'robots_virtual_mode' => array('metasync_robots_txt_virtual_mode', '', array(
                '' => array(false, 'truthy', false),
            ), ''),
            'robots_text' => array('metasync_robots_txt_virtual', '', array(), '@'),
            'google_indexing' => array('metasync_options_instant_indexing', '', array(), 'post_types'),
            'bing_indexing' => array('metasync_options_bing_instant_indexing', '', array(
                'disable_other_plugins' => array(false, 'truthy', false),
            ), 'post_types endpoint'),
            'llms' => array('metasync_llms_txt_settings', '', array(
                'enabled' => array(false, 'truthy', false),
                'llms_full_enabled' => array(false, 'truthy', false),
            ), 'post_types max_posts max_posts_full excluded_ids custom_description'),
            'hosting_cache' => array('metasync_hosting_cache_options', '', array(
                'wpengine_enabled' => array(true, 'truthy', false),
                'kinsta_enabled' => array(true, 'truthy', false),
            ), ''),
            'edge_cache' => array('metasync_edge_cache_options', '', array(
                'cache_tags_enabled' => array(true, 'truthy', false),
                'cloudflare_enabled' => array(false, 'truthy', false),
                'sucuri_enabled' => array(false, 'truthy', false),
                'fastly_enabled' => array(false, 'truthy', false),
                'akamai_enabled' => array(false, 'truthy', false),
                'sevalla_enabled' => array(false, 'truthy', false),
                'cloudways_enabled' => array(false, 'truthy', false),
                'flywheel_enabled' => array(false, 'truthy', false),
            ), ''),
            'targeted_object_cache' => array('metasync_targeted_object_cache', '', array(
                '' => array('1', 'one_string', false),
            ), ''),
            'execution' => array('metasync_execution_settings', '', array(), 'max_execution_time max_memory_limit log_batch_size action_scheduler_batches otto_rate_limit otto_cache_ttl queue_cleanup_days otto_max_buffer_level'),
            'db_cleanup' => array('metasync_db_cleanup_settings', '', array(
                'enabled' => array(false, 'truthy', false),
                'clean_post_revisions' => array(true, 'truthy', false),
                'clean_trashed_posts' => array(true, 'truthy', false),
                'clean_trashed_comments' => array(true, 'truthy', false),
                'clean_spam_comments' => array(true, 'truthy', false),
                'clean_expired_transients' => array(true, 'truthy', false),
                'clean_orphaned_postmeta' => array(true, 'truthy', false),
            ), ''),
            'allow_external_redirects' => array('metasync_allow_external_redirects', '', array(
                '' => array(false, 'truthy', false),
            ), ''),
            'delete_data_on_uninstall' => array('metasync_delete_data_on_uninstall', '', array(
                '' => array('no', 'yes', false),
            ), ''),
        );
    }

    private function setting_value($value, $path, $default = null) {
        if ($path === '' || $path === '@') {
            return $value;
        }
        foreach (explode('.', $path) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return $default;
            }
            $value = $value[$key];
        }
        return $value;
    }

    private function setting_id($module, $path) {
        return $module . ($path === '' || $path === '@' ? '' : '_' . str_replace('.', '_', $path));
    }

    private function sitemap_choice($value) {
        return $value === null || $value === '' ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    private function toggle_state($value, array $spec) {
        switch ($spec[1]) {
            case 'boolean': $state = filter_var($value, FILTER_VALIDATE_BOOLEAN); break;
            case 'true_one': $state = in_array($value, array(true, 'true', 1, '1'), true); break;
            case 'not_false_string': $state = $value !== 'false'; break;
            case 'present': $state = $value !== null; break;
            case 'true_string': $state = $value === true || $value === 'true'; break;
            case 'one_string': $state = $value === '1'; break;
            case 'yes': $state = $value === 'yes'; break;
            case 'otto': $state = $value === 'otto'; break;
            case 'sitemap':
                // Missing/unparseable explicit setting uses the module's legacy
                // auto-detection (including virtual/physical index existence).
                $explicit = $this->sitemap_choice($value);
                $state = $explicit !== null ? $explicit : (class_exists('Metasync_Sitemap_Generator') && Metasync_Sitemap_Generator::is_feature_enabled());
                break;
            default: $state = !empty($value);
        }
        return $spec[2] ? !$state : (bool) $state;
    }

    /** Only declared paths are compared; unknown nested keys cannot leak. */
    private function settings_changes($module, array $config, $before, $after) {
        $before = $this->setting_value($before, $config[1], array());
        $after = $this->setting_value($after, $config[1], array());
        $changed = $states = array();
        foreach ($config[2] as $path => $spec) {
            $old_value = $this->setting_value($before, $path, $spec[0]) ?? $spec[0];
            $new_value = $this->setting_value($after, $path, $spec[0]) ?? $spec[0];
            $old = $this->toggle_state($old_value, $spec);
            $new = $this->toggle_state($new_value, $spec);
            // Auto mode depends on other current options. Compare the explicit
            // choices, not two reads of today's effective auto-detected state.
            $different = $spec[1] === 'sitemap'
                ? $this->sitemap_choice($old_value) !== $this->sitemap_choice($new_value)
                : $old !== $new;
            if ($different) {
                $id = $this->setting_id($module, $path);
                $changed[$id] = 1;
                $states[$id] = $new;
            }
        }
        foreach (array_filter(explode(' ', $config[3])) as $path) {
            if (serialize($this->setting_value($before, $path)) !== serialize($this->setting_value($after, $path))) {
                $changed[$this->setting_id($module, $path)] = 1;
            }
        }
        return array('changed_fields' => $changed, 'toggle_states' => $states);
    }

    public function settings_option_added($option, $value) {
        $this->settings_option_updated($option, null, $value);
    }

    public function settings_option_deleting($option) {
        if ($this->is_opted_in() && $this->is_settings_option($option)) {
            $this->deleting_settings[$option] = get_option($option);
        }
    }

    public function settings_option_deleted($option) {
        if (array_key_exists($option, $this->deleting_settings)) {
            $before = $this->deleting_settings[$option];
            unset($this->deleting_settings[$option]);
            $this->settings_option_updated($option, $before, null);
        }
    }

    private function is_settings_option($option) {
        foreach ($this->settings_registry() as $config) {
            if ($config[0] === $option) {
                return true;
            }
        }
        return false;
    }

    /** Successful generic WP option actions cover admin, REST, AJAX and cron. */
    public function settings_option_updated($option, $before, $after) {
        if (!$this->is_opted_in() || !$this->is_settings_option($option)) {
            return;
        }
        $dirty = false;
        foreach ($this->settings_registry() as $module => $config) {
            if ($config[0] !== $option) {
                continue;
            }
            $details = $this->settings_changes($module, $config, $before, $after);
            $parts = array_chunk($details['changed_fields'], self::FLAT_MAP_LIMIT, true);
            foreach ($parts as $index => $fields) {
                $dirty = true;
                $this->track('feature_settings_changed', array(
                    'module' => $module,
                    'schema_version' => self::FEATURE_SCHEMA_VERSION,
                    'partition' => $index + 1,
                    'partition_count' => count($parts),
                    'changed_fields' => $fields,
                    'toggle_states' => array_intersect_key($details['toggle_states'], $fields),
                ));
            }
        }
        if ($dirty) {
            $this->snapshot_features('save');
        }
    }

    public function maybe_snapshot_features() {
        // Never on a public page view: it sends several HTTP requests.
        if (!(is_admin() || (function_exists('wp_doing_cron') && wp_doing_cron())) || !$this->is_opted_in() || !$this->is_configured() || get_option(self::FEATURE_DAY_OPTION, '') === gmdate('Ymd')) {
            return;
        }
        if (!$this->acquire_rollup_lock('feature_snapshot')) {
            return;
        }
        try {
            // Another request may have completed between the fast-path read
            // and lock acquisition. Re-read the non-autoloaded site marker.
            wp_cache_delete(self::FEATURE_DAY_OPTION, 'options');
            if (get_option(self::FEATURE_DAY_OPTION, '') !== gmdate('Ymd') && $this->snapshot_features('daily')) {
                update_option(self::FEATURE_DAY_OPTION, gmdate('Ymd'), false);
                $this->snapshot_mcp_keys();
                $this->snapshot_environment();
            }
        } finally {
            $this->release_rollup_lock('feature_snapshot');
        }
    }

    /**
     * Upstream throttling signal. The endpoint is mapped to a fixed label,
     * never sent raw. Only fires when a backoff actually starts.
     *
     * @param mixed $data Payload from the backoff manager.
     */
    public function track_api_backoff($data) {
        if (!$this->is_opted_in() || !is_array($data)) {
            return;
        }
        $endpoint = strtolower((string) ($data['endpoint'] ?? ''));
        $kind = 'other';
        foreach (array('sa.' => 'sa', 'api.' => 'api', 'ca.' => 'ca') as $needle => $label) {
            if (strpos($endpoint, $needle) !== false) {
                $kind = $label;
                break;
            }
        }
        $code = (int) ($data['response_code'] ?? 0);
        $occurrence = (int) ($data['occurrence_count'] ?? 0);
        $this->track_once('api_backoff_triggered', array(
            'response_code' => in_array($code, array(429, 503), true) ? $code : 0,
            'occurrence_count' => min(3, max(0, $occurrence)),
            'backoff_seconds' => (int) ($data['backoff_duration'] ?? 0),
            'endpoint_kind' => $kind,
        ), $kind . '|' . $code . '|' . $occurrence, DAY_IN_SECONDS);
    }

    /**
     * Daily count of slug-change redirects created automatically. The old and
     * new URLs passed by the action are ignored on purpose.
     */
    public function track_auto_redirect() {
        $this->track_rollup('auto_redirect_summary', array('redirects_created' => 1), 'day');
    }

    /**
     * Daily counters of errors the plugin's own logger recorded, by category.
     * Counts only: the message and context never leave the site.
     *
     * @param mixed $category   Logger category constant.
     * @param mixed $error_code Unused.
     */
    public function track_plugin_error($category, $error_code = '') {
        if (!is_string($category) || $category === '') {
            return;
        }
        // Collected in memory and flushed once at shutdown: a loop that logs
        // many errors must cost one rollup write, not one per error.
        if (empty($this->pending_errors)) {
            add_action('shutdown', array($this, 'flush_plugin_errors'));
        }
        $key = 'errors_' . strtolower($category);
        $this->pending_errors[$key] = ($this->pending_errors[$key] ?? 0) + 1;
        $this->pending_errors['errors_total'] = ($this->pending_errors['errors_total'] ?? 0) + 1;
    }

    /** Sends the request's error counters as one daily rollup. */
    public function flush_plugin_errors() {
        if (empty($this->pending_errors)) {
            return;
        }
        $counters = $this->pending_errors;
        $this->pending_errors = array();
        $this->track_rollup('plugin_error_summary', $counters, 'day');
    }

    /**
     * Daily description of the runtime environment, as flat booleans and a
     * bounded theme label. Answers "what does the plugin run alongside".
     * Detection uses constants and classes only: no HTTP, no filesystem scans.
     */
    private function snapshot_environment() {
        $flags = array(
            'seo_yoast' => defined('WPSEO_VERSION'),
            'seo_rankmath' => defined('RANK_MATH_VERSION'),
            'seo_aioseo' => defined('AIOSEO_VERSION'),
            'builder_elementor' => defined('ELEMENTOR_VERSION'),
            'builder_divi' => function_exists('et_setup_theme') || class_exists('ET_Builder_Plugin'),
            'builder_bricks' => defined('BRICKS_VERSION'),
            'builder_beaver' => defined('FL_BUILDER_VERSION'),
            'builder_brizy' => defined('BRIZY_VERSION'),
            'builder_oxygen' => defined('CT_VERSION'),
            'builder_avada' => class_exists('Avada'),
            'cache_wp_rocket' => defined('WP_ROCKET_VERSION'),
            'cache_w3tc' => defined('W3TC'),
            'cache_litespeed' => defined('LSCWP_V'),
            'cache_wp_super_cache' => function_exists('wp_cache_clear_cache'),
            'cache_fastest_cache' => class_exists('WpFastestCache'),
            'cache_autoptimize' => defined('AUTOPTIMIZE_PLUGIN_VERSION'),
            'woocommerce_active' => class_exists('WooCommerce'),
            'object_cache_persistent' => function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache(),
            'wp_cron_disabled' => defined('DISABLE_WP_CRON') ? (bool) constant('DISABLE_WP_CRON') : false,
            'block_theme' => function_exists('wp_is_block_theme') && wp_is_block_theme(),
        );
        $known_themes = array('astra', 'generatepress', 'kadence', 'oceanwp', 'hello-elementor', 'divi', 'avada', 'blocksy', 'neve', 'storefront', 'flatsome', 'bricks', 'twentytwentyfive', 'twentytwentyfour', 'twentytwentythree', 'twentytwentytwo');
        $theme = function_exists('get_template') ? (string) get_template() : '';
        $memory = function_exists('wp_convert_hr_to_bytes') ? (int) floor(wp_convert_hr_to_bytes((string) ini_get('memory_limit')) / 1048576) : 0;
        $flags['theme'] = in_array($theme, $known_themes, true) ? $theme : 'other';
        $flags['memory_limit_mb'] = $memory < 0 ? -1 : min(4096, $memory);
        $this->track('site_environment_snapshot', $flags);
    }

    /**
     * Daily counts of AI Agents (MCP) client keys. Counts only: no names,
     * owners, IDs or token fragments. Expiry is derived at read time (there is
     * no expiry cron), so this snapshot is the only source of the expired
     * count. Skipped on sites that never created the keys table.
     */
    private function snapshot_mcp_keys() {
        if (!class_exists('Metasync_MCP_Keys')) {
            $keys_file = plugin_dir_path(dirname(__FILE__)) . 'wp-mcp-server/class-metasync-mcp-keys.php';
            if (!file_exists($keys_file)) {
                return;
            }
            require_once $keys_file;
        }
        $counts = Metasync_MCP_Keys::summary_counts();
        if (is_array($counts)) {
            $this->track('mcp_keys_snapshot', $counts);
        }
    }

    /** Complete, stable sorted partitions, not a truncated option dump. */
    private function snapshot_features($trigger) {
        if (!$this->is_opted_in() || !$this->is_configured()) {
            return false;
        }
        $states = array();
        foreach ($this->settings_registry() as $module => $config) {
            $value = $this->setting_value(get_option($config[0], null), $config[1], array());
            foreach ($config[2] as $path => $spec) {
                $states[$this->setting_id($module, $path)] = $this->toggle_state($this->setting_value($value, $path, $spec[0]) ?? $spec[0], $spec);
            }
        }
        ksort($states);
        $parts = array_chunk($states, self::FLAT_MAP_LIMIT, true);
        $snapshot = uniqid('fs_', true);
        foreach ($parts as $index => $part) {
            if (!$this->track('feature_state_snapshot', array(
                'schema_version' => self::FEATURE_SCHEMA_VERSION,
                'snapshot_id' => $snapshot,
                'trigger' => $trigger,
                'partition' => $index + 1,
                'partition_count' => count($parts),
                'toggle_states' => $part,
            ))) {
                return false;
            }
        }
        return true;
    }

    /** Bounded additions to legacy events; the existing count stays numeric. */
    private function legacy_settings_details($module, $before, $after) {
        $config = $this->settings_registry()[$module];
        // Legacy callers pass section values rather than the full option.
        $config[1] = '';
        $details = $this->settings_changes($module, $config, $before, $after);
        $details['changed_fields'] = array_slice($details['changed_fields'], 0, self::FLAT_MAP_LIMIT, true);
        $details['toggle_states'] = array_intersect_key($details['toggle_states'], $details['changed_fields']);
        return $details;
    }

    /**
     * Track deliberate settings saves without observing page views or renders.
     *
     * @param mixed $old_value Previous option value.
     * @param mixed $new_value New option value.
     * @param string $option Option name.
     * @return void
     */
    public function track_settings_save($old_value, $new_value, $option = '') {
        if (!is_admin() || !is_array($old_value) || !is_array($new_value)) {
            return;
        }
        $action = isset($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : '';
        $option_page = isset($_REQUEST['option_page']) ? sanitize_key(wp_unslash($_REQUEST['option_page'])) : '';
        // The settings pages (Local Business, Breadcrumbs, Code Snippets) POST
        // to options.php with the shared option group (Metasync_Admin::option_group),
        // while the General tab saves through AJAX with action=meta_sync_save_settings.
        if ($action !== 'meta_sync_save_settings' && $option_page !== 'metasync_group') {
            return;
        }

        $sections = array(
            'localseo' => array('local_business_settings_saved', 'success'),
            'breadcrumbs' => array('breadcrumbs_settings_saved', 'success'),
            'codesnippets' => array('code_snippet_changed', 'action'),
        );
        foreach ($sections as $section => $config) {
            $before = isset($old_value[$section]) && is_array($old_value[$section]) ? $old_value[$section] : array();
            $after = isset($new_value[$section]) && is_array($new_value[$section]) ? $new_value[$section] : array();
            if ($before === $after) {
                continue;
            }
            $fields_changed = $this->count_changed_fields($before, $after);
            // A strict !== on the arrays can differ on key order or scalar
            // types alone; with no field actually changed the event would
            // be pure noise, so skip it ("per changed save").
            if ($fields_changed < 1) {
                continue;
            }
            $properties = array_merge(array('fields_changed' => $fields_changed), $this->legacy_settings_details($section, $before, $after));
            if ($config[1] === 'success') {
                $properties['success'] = true;
            } else {
                $properties['action'] = 'updated';
                $properties['success'] = true;
            }
            self::feature($config[0], $properties);
        }
    }

    /**
     * Track deliberate code manipulation settings saves.
     *
     * @param mixed $old_value Previous settings.
     * @param mixed $new_value New settings.
     * @param string $option Option name.
     * @return void
     */
    public function track_minification_save($old_value, $new_value, $option = '') {
        if (!is_admin() || !is_array($old_value) || !is_array($new_value) || $old_value === $new_value) {
            return;
        }
        $fields_changed = $this->count_changed_fields($old_value, $new_value);
        if ($fields_changed < 1) {
            // Same reason as track_settings_save(): ordering/type drift is
            // not a change worth reporting.
            return;
        }
        self::feature('code_manipulation_settings_saved', array_merge(array(
            'success' => true,
            'fields_changed' => $fields_changed,
        ), $this->legacy_settings_details('minification', $old_value, $new_value)));
    }

    /** @param array $before Previous fields. @param array $after New fields. @return int */
    private function count_changed_fields(array $before, array $after) {
        $keys = array_unique(array_merge(array_keys($before), array_keys($after)));
        $changed = 0;
        foreach ($keys as $key) {
            if (serialize($before[$key] ?? null) !== serialize($after[$key] ?? null)) {
                $changed++;
            }
        }
        return $changed;
    }

    /**
     * Action handler for metasync_analytics_event. Actions discard return
     * values, so this wraps track() without one.
     *
     * @param mixed $event      Event name.
     * @param array $properties Event properties.
     * @return void
     */
    public function handle_event($event, $properties = array()) {
        $this->track($event, $properties);
    }

    /**
     * Action handler for metasync_analytics_event_once; see handle_event().
     *
     * @param mixed  $event      Event name.
     * @param array  $properties Event properties.
     * @param string $dedupe_key Distinguishes variants of the same event.
     * @param int    $ttl        Window in seconds.
     * @return void
     */
    public function handle_event_once($event, $properties = array(), $dedupe_key = '', $ttl = DAY_IN_SECONDS) {
        $this->track_once($event, $properties, $dedupe_key, $ttl);
    }

    public function is_opted_in() {
        return get_option(self::OPT_IN_OPTION, 'no') === 'yes';
    }

    /**
     * Send one event.
     *
     * @param mixed    $event      Event name.
     * @param array    $properties Event properties.
     * @param int|null $timestamp  Unix time the event happened; defaults to now.
     *                             Rollups flushed late pass the time their
     *                             period started so counts land in that period.
     * @return bool Whether the event was handed to the transport.
     */
    public function track($event, $properties = array(), $timestamp = null) {
        if (!$this->is_opted_in() || !$this->is_configured() || !is_string($event) || $event === '') {
            return false;
        }

        $batch = array(
            array(
                'event' => sanitize_key($event),
                'properties' => $this->build_properties($properties),
                'distinct_id' => $this->get_distinct_id(),
                'timestamp' => gmdate('c', is_int($timestamp) && $timestamp > 0 ? $timestamp : time()),
            ),
        );
        $group_identify = $this->get_due_group_identify();
        if ($group_identify !== null) {
            $batch[] = $group_identify;
        }

        $payload = array(
            'api_key' => $this->get_api_key(),
            'batch' => $batch,
        );

        $is_lifecycle = in_array($event, self::LIFECYCLE_EVENTS, true);
        wp_remote_post($this->get_host() . self::BATCH_PATH, array(
            'body' => wp_json_encode($payload),
            'headers' => array('Content-Type' => 'application/json'),
            'timeout' => $is_lifecycle ? 1 : 2,
            'blocking' => $is_lifecycle,
            'data_format' => 'body',
        ));

        return true;
    }

    /**
     * Return the event payload for tests without sending it.
     *
     * @param mixed $event Event name.
     * @param array $properties Event properties.
     * @return array|null
     */
    public function get_event_payload($event, $properties = array()) {
        if (!$this->is_opted_in() || !$this->is_configured() || !is_string($event) || $event === '') {
            return null;
        }
        return array(
            'event' => sanitize_key($event),
            'properties' => $this->build_properties($properties),
            'distinct_id' => $this->get_distinct_id(),
        );
    }

    /**
     * Count UTF-8 characters with a safe fallback for hosts without mbstring.
     *
     * @param string $value Text.
     * @return int
     */
    private function issue_text_length($value) {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }
        $chars = preg_split('//u', (string) $value, -1, PREG_SPLIT_NO_EMPTY);
        return is_array($chars) ? count($chars) : strlen((string) $value);
    }

    /**
     * Truncate UTF-8 text without splitting a code point.
     *
     * @param string $value Text.
     * @param int    $max_chars Maximum characters.
     * @return string
     */
    private function issue_text_substr($value, $max_chars) {
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $max_chars, 'UTF-8');
        }
        $chars = preg_split('//u', (string) $value, -1, PREG_SPLIT_NO_EMPTY);
        return is_array($chars) ? implode('', array_slice($chars, 0, $max_chars)) : substr((string) $value, 0, $max_chars);
    }

    /**
     * Redact common secrets and direct identifiers before a report copy leaves
     * the site. Sentry receives the original report; PostHog only needs enough
     * text for triage and alert context.
     *
     * @param mixed    $value     Report text.
     * @param int      $max_chars Maximum UTF-8 character count.
     * @param bool|null $truncated Set true when redacted text exceeds the cap.
     * @param bool|null $redaction_failed Set true when pattern processing fails.
     * @return string
     */
    private function redact_issue_text($value, $max_chars, &$truncated = null, &$redaction_failed = null) {
        $value = is_string($value) ? sanitize_textarea_field($value) : '';
        $patterns = array(
            '/\b[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}.\-]+\.[\p{L}]{2,}\b/iu' => '[redacted-email]',
            '/\b(?:https?:\/\/|www\.)[^\s<]+/i' => '[redacted-url]',
            '/\b(?:bearer|token|api[_ -]?key|secret|password)\s*[:=]\s*[^\s,;]+/i' => '[redacted-secret]',
            '/\b[0-9a-f]{32,}\b/i' => '[redacted-token]',
        );
        $redacted = preg_replace(array_keys($patterns), array_values($patterns), $value);
        if (!is_string($redacted)) {
            if ($redaction_failed !== null) {
                $redaction_failed = true;
            }
            $redacted = '[redaction-unavailable]';
        }
        if ($truncated !== null) {
            $truncated = $this->issue_text_length($redacted) > $max_chars;
        }
        return $this->issue_text_substr($redacted, $max_chars);
    }

    /**
     * Send one explicit client issue report.
     *
     * Reports are deliberate support submissions, not product telemetry. They
     * therefore bypass the analytics consent toggle, but still respect the
     * global telemetry disable switch and require a configured PostHog key.
     * Only this fixed, bounded allowlist may be sent; do not route report data
     * through feature(), whose sanitizer intentionally rejects free text.
     * Site details (site admin email, site URL, connection state, OTTO
     * project id) are always attached.
     *
     * @param array $report Report fields from the validated admin handler.
     * @return bool Whether the report was handed to the transport.
     */
    public function track_issue_report(array $report) {
        $telemetry_disabled = function_exists('metasync_telemetry_is_disabled')
            && metasync_telemetry_is_disabled();
        if ($telemetry_disabled || !$this->is_configured()) {
            return false;
        }

        $type = isset($report['report_type']) ? sanitize_key($report['report_type']) : 'bug';
        if (!in_array($type, array('bug', 'question', 'feature'), true)) {
            $type = 'bug';
        }
        $severity = isset($report['severity']) ? sanitize_key($report['severity']) : 'warning';
        if (!in_array($severity, array('info', 'warning', 'error', 'fatal'), true)) {
            $severity = 'warning';
        }

        $message_source = isset($report['message']) && is_string($report['message']) ? $report['message'] : '';
        $message_truncated = false;
        $redaction_failed = false;
        $unused_truncated = false;
        $message = $this->redact_issue_text($message_source, 1000, $message_truncated, $redaction_failed);
        $feature_title = $this->redact_issue_text($report['feature_title'] ?? '', 160, $unused_truncated, $redaction_failed);
        $feature_problem = $this->redact_issue_text($report['feature_problem'] ?? '', 1000, $unused_truncated, $redaction_failed);
        $feature_solution = $this->redact_issue_text($report['feature_solution'] ?? '', 1000, $unused_truncated, $redaction_failed);
        $has_feature_data = $feature_title !== '' || $feature_problem !== '' || $feature_solution !== '';
        if ($message === '' && !$has_feature_data) {
            return false;
        }

        $sentry_status = isset($report['sentry_delivery_status'])
            ? sanitize_key($report['sentry_delivery_status']) : 'unknown';
        if (!in_array($sentry_status, array('delivered', 'failed', 'skipped'), true)) {
            $sentry_status = 'unknown';
        }
        $sentry_reason = isset($report['sentry_failure_reason'])
            ? sanitize_key($report['sentry_failure_reason']) : '';
        if (strlen($sentry_reason) > 40) {
            $sentry_reason = substr($sentry_reason, 0, 40);
        }

        $properties = array(
            'plugin_version' => defined('METASYNC_VERSION') ? METASYNC_VERSION : 'unknown',
            'wp_version' => isset($GLOBALS['wp_version']) ? (string) $GLOBALS['wp_version'] : '',
            'php_version' => PHP_VERSION,
            'is_multisite' => is_multisite(),
            'user_role' => $this->get_user_role(),
            'report_type' => $type,
            'severity' => $severity,
            'notification_priority' => in_array($severity, array('error', 'fatal'), true) ? 'high' : 'normal',
            'report_message' => $message,
            'report_message_truncated' => $message_truncated,
            'report_redaction_failed' => $redaction_failed,
            'feature_title' => $feature_title,
            'feature_problem' => $feature_problem,
            'feature_solution' => $feature_solution,
            'sentry_delivery_status' => $sentry_status,
            'sentry_failure_reason' => $sentry_reason,
            'is_whitelabel' => !empty($report['is_whitelabel']),
            'has_whitelabel_brand' => !empty($report['whitelabel_brand_name']),
        );
        // Support contact details: always sent with an explicit report so
        // support can identify the site and reach the person who filed it.
        // Never includes an API key, token or other secret.
        $properties = array_merge($properties, $this->get_issue_report_contact_details());
        // Do not expose the reversible site group to sites that did not opt in
        // to general analytics. The report still has a pseudonymous distinct_id.
        if ($this->is_opted_in()) {
            $properties['$groups'] = array(self::GROUP_TYPE => $this->get_site_group_key());
        }

        // COST-IMPACT: one internal PostHog call per explicit report submission.
        //   volume: <=10 reports/user/hour; no per-site fan-out or retry loop.
        //   scope: explicit admin report only; global telemetry disable is respected.
        //   off: METASYNC_DISABLE_TELEMETRY or disable_telemetry option.
        //   meter: PostHog event `metasync_client_issue_report`; delivery is best effort.
        wp_remote_post($this->get_host() . self::CAPTURE_PATH, array(
            'body' => wp_json_encode(array(
                'api_key' => $this->get_api_key(),
                'event' => 'metasync_client_issue_report',
                'properties' => $properties,
                'distinct_id' => $this->get_distinct_id(),
                'timestamp' => gmdate('c'),
            )),
            'headers' => array('Content-Type' => 'application/json'),
            'timeout' => 2,
            'blocking' => true,
            'data_format' => 'body',
        ));

        return true;
    }

    /**
     * Site identification details attached to every issue report.
     *
     * This event bypasses sanitize_properties(), so denylisted names such as
     * `site_url` are allowed here. These properties must never be routed
     * through track() or feature(), whose sanitizer would drop them. Only
     * identifiers are returned: no API key, token or secret.
     *
     * @return array
     */
    private function get_issue_report_contact_details() {
        $details = array(
            'site_admin_email' => sanitize_email((string) get_option('admin_email', '')),
            'site_url' => esc_url_raw((string) home_url('/')),
            'is_connected_to_searchatlas' => false,
            'otto_project_id' => '',
        );

        // Best effort and independent: one lookup failing must not drop the other.
        try {
            if (class_exists('Metasync_Heartbeat_Manager')) {
                $details['is_connected_to_searchatlas'] = (bool) Metasync_Heartbeat_Manager::instance()->is_heartbeat_connected();
            }
        } catch (Throwable $e) {
            $details['is_connected_to_searchatlas'] = false;
        }
        try {
            if (class_exists('Metasync')) {
                $general = Metasync::get_option('general');
                if (is_array($general) && !empty($general['otto_pixel_uuid']) && is_string($general['otto_pixel_uuid'])) {
                    $details['otto_project_id'] = sanitize_text_field($general['otto_pixel_uuid']);
                }
            }
        } catch (Throwable $e) {
            $details['otto_project_id'] = '';
        }

        return $details;
    }

    /**
     * Send an event at most once per $ttl seconds for the same dedupe key.
     *
     * For signals that can repeat on every cron tick or retry (connection
     * lost, the same import error over and over) where one event per window
     * is all the analysis needs.
     *
     * @param mixed  $event      Event name.
     * @param array  $properties Event properties.
     * @param string $dedupe_key Distinguishes variants of the same event.
     * @param int    $ttl        Window in seconds.
     * @return bool Whether the event was sent.
     */
    public function track_once($event, $properties = array(), $dedupe_key = '', $ttl = DAY_IN_SECONDS) {
        if (!$this->is_opted_in() || !is_string($event) || $event === '') {
            return false;
        }
        $key = self::ONCE_PREFIX . md5($event . '|' . (string) $dedupe_key);
        if (false !== get_transient($key)) {
            return false;
        }
        set_transient($key, 1, max(MINUTE_IN_SECONDS, (int) $ttl));
        return $this->track($event, $properties);
    }

    /**
     * Shared rollup: add counters to the current day/hour bucket of an event
     * instead of sending one event per occurrence.
     *
     * When a bucket closes, its counters go out as one event — on the next
     * increment, or from the flush cron if nothing else happens — with the
     * counter names as properties plus `period`. Use this for anything that
     * can fire from bulk work, platform pushes or repeated saves.
     *
     * @param mixed  $event    Event name.
     * @param mixed  $counters Counter name => amount to add.
     * @param string $period   'day' or 'hour'.
     * @return void
     */
    public function track_rollup($event, $counters, $period = 'day') {
        if (!$this->is_opted_in() || !is_string($event) || $event === '' || !is_array($counters)) {
            return;
        }

        $event = sanitize_key($event);
        $period = $period === 'hour' ? 'hour' : 'day';
        $bucket = $this->get_rollup_bucket($period);
        $option = self::ROLLUP_PREFIX . $event;

        // Platform pushes and the flush cron can hit the same row at once;
        // without the lock one writer's counts overwrite the other's, or a
        // closed bucket goes out twice. If the lock stays busy the increment
        // is dropped: analytics must never stall the request it observes.
        if (!$this->acquire_rollup_lock($event)) {
            return;
        }

        $state = get_option($option, array());
        if (!is_array($state)) {
            $state = array();
        }
        if (!empty($state['bucket']) && $state['bucket'] !== $bucket) {
            // Send first: resetting before a failed/no-op send would lose the counts.
            $this->send_rollup($event, $state);
            $state = array();
        }

        $counts = isset($state['counts']) && is_array($state['counts']) ? $state['counts'] : array();
        foreach ($counters as $name => $amount) {
            $name = sanitize_key((string) $name);
            if ($name === '' || !is_numeric($amount)) {
                continue;
            }
            $counts[$name] = ($counts[$name] ?? 0) + (int) $amount;
        }

        update_option($option, array(
            'bucket' => $bucket,
            'period' => $period,
            'started_at' => (int) ($state['started_at'] ?? time()),
            'counts' => $counts,
        ), false);
        $this->release_rollup_lock($event);

        if (!wp_next_scheduled(self::ROLLUP_FLUSH_HOOK)) {
            wp_schedule_single_event(time() + HOUR_IN_SECONDS, self::ROLLUP_FLUSH_HOOK);
        }
    }

    /**
     * Flush cron: send every rollup whose bucket has closed, so the last
     * bucket of a quiet site is not held back until the next occurrence.
     * Re-arms itself only while open buckets remain.
     */
    public function flush_rollups() {
        global $wpdb;
        if (empty($wpdb) || empty($wpdb->options)) {
            return;
        }

        $names = $wpdb->get_col($wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- core table name; prefix scan of our own rollup rows.
            $wpdb->esc_like(self::ROLLUP_PREFIX) . '%'
        ));

        $pending = false;
        foreach ((array) $names as $option) {
            $state = get_option($option, array());
            $period = is_array($state) && ($state['period'] ?? '') === 'hour' ? 'hour' : 'day';
            if (!$this->is_opted_in() || !is_array($state)) {
                // Consent withdrawn (or a corrupt row): drop it unsent.
                delete_option($option);
                continue;
            }
            if (($state['bucket'] ?? '') === $this->get_rollup_bucket($period)) {
                $pending = true;
                continue;
            }
            $event = substr($option, strlen(self::ROLLUP_PREFIX));
            if (!$this->acquire_rollup_lock($event)) {
                $pending = true; // Busy: retry on the next flush.
                continue;
            }
            // Re-read under the lock: an increment may have rolled the bucket
            // (and sent it) since the read above.
            wp_cache_delete($option, 'options');
            $state = get_option($option, array());
            if (is_array($state) && !empty($state['bucket'])) {
                if ($state['bucket'] !== $this->get_rollup_bucket($period)) {
                    $this->send_rollup($event, $state);
                    delete_option($option);
                } else {
                    $pending = true;
                }
            }
            $this->release_rollup_lock($event);
        }

        if ($pending && !wp_next_scheduled(self::ROLLUP_FLUSH_HOOK)) {
            wp_schedule_single_event(time() + HOUR_IN_SECONDS, self::ROLLUP_FLUSH_HOOK);
        }
    }

    private function send_rollup($event, array $state) {
        $counts = isset($state['counts']) && is_array($state['counts']) ? $state['counts'] : array();
        if ($counts === array()) {
            return;
        }
        $counts['period'] = ($state['period'] ?? '') === 'hour' ? 'hour' : 'day';
        $started_at = (int) ($state['started_at'] ?? 0);
        $this->track($event, $counts, $started_at > 0 ? $started_at : null);
    }

    /**
     * Per-event mutex for rollup rows. INSERT IGNORE is atomic, unlike
     * add_option() (which upserts); the same approach core uses for
     * WP_Upgrader::create_lock(). A lock left by a dead request expires.
     */
    private function acquire_rollup_lock($event) {
        global $wpdb;
        if (empty($wpdb) || empty($wpdb->options)) {
            return true;
        }
        $name = self::ROLLUP_LOCK_PREFIX . $event;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $inserted = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- core table name; atomic lock row.
                $name,
                (string) time()
            ));
            if ($inserted) {
                return true;
            }
            $since = $wpdb->get_var($wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- core table name; lock row read.
                $name
            ));
            if ($since !== null && time() - (int) $since > self::ROLLUP_LOCK_STALE_AFTER) {
                // Delete only the stale value seen, so a fresh lock taken in
                // between is not removed.
                $wpdb->query($wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- core table name; stale lock cleanup.
                    $name,
                    (string) $since
                ));
                continue;
            }
            usleep(50000);
        }
        return false;
    }

    private function release_rollup_lock($event) {
        global $wpdb;
        if (empty($wpdb) || empty($wpdb->options)) {
            return;
        }
        $wpdb->delete($wpdb->options, array('option_name' => self::ROLLUP_LOCK_PREFIX . $event)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- lock row release.
    }

    private function get_rollup_bucket($period) {
        return gmdate($period === 'hour' ? 'YmdH' : 'Ymd');
    }

    /**
     * MCP write tools: daily counts only, never per-event. An AI agent can do
     * 100+ writes in one session, so per-event tracking would be pure noise.
     * On the first write of a new day, yesterday's counts are flushed as one
     * summary event and the option row is cleaned up.
     */
    public function track_mcp_tool($name, $params, $result, $execution_time) {
        if (!$this->is_opted_in()) {
            return;
        }

        // Reads are only counted (reserved '_read' key), never named.
        $tool = $this->is_write_tool($name) ? sanitize_key(str_replace('wordpress_', '', (string) $name)) : '_read';
        $this->bump_mcp_count($tool);
    }

    /**
     * Count a non-success MCP outcome in the same daily summary. Fixed kinds
     * only; no tool names, messages or identities.
     *
     * @param string $kind 'failed', 'throttled' or 'denied'.
     */
    public function track_mcp_outcome($kind) {
        if (!$this->is_opted_in() || !in_array($kind, array('failed', 'throttled', 'denied'), true)) {
            return;
        }
        $this->bump_mcp_count('_' . $kind);
    }

    private function bump_mcp_count($tool) {
        $day = gmdate('Ymd');
        $option = 'metasync_ph_mcp_count_' . $day;
        // MCP calls may arrive concurrently. Re-read and flush under the same
        // rollup lock so counts cannot overwrite each other or send twice.
        if (!$this->acquire_rollup_lock('mcp_daily_summary')) {
            return;
        }

        wp_cache_delete($option, 'options');
        $count = get_option($option, array());
        if (!is_array($count)) {
            $count = array();
        }
        if ($count === array()) {
            $this->flush_mcp_daily_summary(gmdate('Ymd', time() - 86400));
        }

        $count[$tool] = ($count[$tool] ?? 0) + 1;
        update_option($option, $count, false);
        $this->release_rollup_lock('mcp_daily_summary');
    }

    private function flush_mcp_daily_summary($day) {
        $counts = get_option('metasync_ph_mcp_count_' . $day, array());
        // Send first: deleting before a failed/no-op send would lose the counts.
        if (is_array($counts) && $counts !== array()) {
            $reserved = array();
            foreach (array('read', 'failed', 'throttled', 'denied') as $kind) {
                $reserved[$kind] = (int) ($counts['_' . $kind] ?? 0);
                unset($counts['_' . $kind]);
            }
            arsort($counts);
            // Tool names are sanitize_key'd at write time (track_mcp_tool), so
            // the map is already analysis-safe; bound it so a hyper-active
            // agent session cannot blow up the property payload.
            $tools = array_slice($counts, 0, self::MCP_TOOL_NAME_LIMIT, true);
            $this->track('mcp_daily_summary', array(
                'tools_used' => count($counts),
                'total_calls' => array_sum($counts),
                'tools' => $tools,
                'tools_truncated' => count($counts) > count($tools),
                'read_calls' => $reserved['read'],
                'failed_calls' => $reserved['failed'],
                'throttled_calls' => $reserved['throttled'],
                'denied_calls' => $reserved['denied'],
            ));
        }
        delete_option('metasync_ph_mcp_count_' . $day);
        $this->sweep_stale_mcp_days(gmdate('Ymd'));
    }

    /**
     * The rollover flush only targets yesterday. If the site skipped one or
     * more days in between, those day rows would linger forever — drop every
     * count row that is not today's.
     */
    private function sweep_stale_mcp_days($today) {
        global $wpdb;
        if (empty($wpdb) || empty($wpdb->options)) {
            return;
        }
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name != %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core table name.
            'metasync_ph_mcp_count_%',
            'metasync_ph_mcp_count_' . $today
        ));
    }

    /**
     * Content Genius syncs: at most one event per action per hour, carrying
     * the article counts accumulated since the previous send — so bulk syncs
     * of dozens of posts stay at one event per hour with real counts.
     */
    public function track_content_genius_sync($content_type, $action, $is_landing_page) {
        if (!$this->is_opted_in()) {
            return;
        }

        $action = sanitize_key((string) $action);
        $type = sanitize_key((string) $content_type);
        $key = 'metasync_ph_cg_' . $action;

        $state = get_option($key, array());
        if (!is_array($state)) {
            $state = array();
        }
        $counts = isset($state['counts']) && is_array($state['counts']) ? $state['counts'] : array();
        $sent_at = (int) ($state['sent_at'] ?? 0);
        $counts[$type] = ($counts[$type] ?? 0) + 1;

        if (time() - $sent_at >= HOUR_IN_SECONDS) {
            $this->track('content_genius_article_' . $action, array(
                'count' => array_sum($counts),
                'content_type' => $type,
                'is_landing_page' => (bool) $is_landing_page,
            ));
            update_option($key, array('counts' => array(), 'sent_at' => time()), false);
        } else {
            update_option($key, array('counts' => $counts, 'sent_at' => $sent_at), false);
        }
    }

    /**
     * SEO data imports from other plugins: one event per finished import.
     *
     * Post-level imports run as 50-item AJAX batches, so per-batch counts are
     * summed in a short-lived transient (reset by the offset-0 batch) and the
     * event goes out only on the final batch or the first failure. Single-shot
     * imports (redirects, sitemap, robots, schema, CSV) send immediately.
     *
     * @param string $source_plugin Plugin imported from (yoast, rankmath, csv, ...).
     * @param string $data_type     What was imported.
     * @param mixed  $result        The importer's result array.
     * @param int    $offset        Batch offset; 0 starts a new import.
     * @param mixed  $extra         Extra properties (e.g. overwrite_existing).
     */
    public function track_import_batch($source_plugin, $data_type, $result, $offset = 0, $extra = array()) {
        if (!$this->is_opted_in() || !is_array($result)) {
            return;
        }

        $source_plugin = sanitize_key((string) $source_plugin);
        $data_type = sanitize_key((string) $data_type);
        $success = !empty($result['success']);
        $breakdown = isset($result['breakdown']) && is_array($result['breakdown']) ? $result['breakdown'] : array();
        $imported = (int) ($result['imported'] ?? ($breakdown['imported'] ?? 0));
        $skipped = (int) ($result['skipped'] ?? 0);

        if (array_key_exists('is_complete', $result) || array_key_exists('has_more', $result)) {
            $key = 'metasync_ph_import_' . md5(get_current_user_id() . '|' . $source_plugin . '|' . $data_type);
            $sum = (int) $offset === 0 ? array() : get_transient($key);
            if (!is_array($sum)) {
                $sum = array();
            }
            $imported += (int) ($sum['imported'] ?? 0);
            $skipped += (int) ($sum['skipped'] ?? 0);
            $complete = array_key_exists('is_complete', $result) ? !empty($result['is_complete']) : empty($result['has_more']);
            if ($success && !$complete) {
                // A day, not an hour: big sites can run imports for longer, and the
                // offset-0 batch resets the sum anyway.
                set_transient($key, array('imported' => $imported, 'skipped' => $skipped), DAY_IN_SECONDS);
                return;
            }
            delete_transient($key);
        }

        $this->track('seo_data_import_completed', array_merge(is_array($extra) ? $extra : array(), array(
            'source_plugin' => $source_plugin,
            'data_type' => $data_type,
            'success' => $success,
            'imported' => $imported,
            'skipped' => $skipped,
            'total' => isset($result['total']) ? (int) $result['total'] : $imported + $skipped,
        )));
    }

    /**
     * REST: single deliberate write actions only. Reads are not tracked, and
     * Content Genius create/update syncs are covered by the batched
     * content_genius event instead. Platform-side actions can burst, so each
     * endpoint reports at most once per hour.
     *
     * The filter receives the raw callback return value (mixed) before core
     * normalizes it, so anything that is not a WP_REST_Response is skipped —
     * several handlers return false, arrays, WP_Error, or die via
     * wp_send_json*, and none of those shapes can be read safely.
     */
    public function track_rest_request($response, $handler, $request) {
        if (!$this->is_opted_in() || is_wp_error($response) || !$response instanceof WP_REST_Response) {
            return $response;
        }

        $method = strtoupper((string) $request->get_method());
        if ($method === 'GET') {
            return $response;
        }

        $endpoint = $this->get_tracked_rest_endpoint((string) $request->get_route());
        if ($endpoint !== null) {
            $dedupe_key = 'metasync_ph_rest_' . $endpoint;
            if (false === get_transient($dedupe_key)) {
                $this->track('rest_endpoint_called', array(
                    'endpoint' => $endpoint,
                    'method' => $method,
                    'status' => (int) $response->get_status(),
                ));
                set_transient($dedupe_key, 1, HOUR_IN_SECONDS);
            }
        }

        return $response;
    }

    /**
     * Helper for explicit feature events from anywhere in the plugin.
     *
     * @param string $event Event name.
     * @param array  $properties Event properties.
     * @return void
     */
    /**
     * Fixed-list label of the active third-party SEO plugin (constants only,
     * no queries). Safe to call from uninstall, where plugins may be unloaded.
     */
    public static function active_seo_plugin() {
        if (defined('WPSEO_VERSION')) {
            return 'yoast';
        }
        if (defined('RANK_MATH_VERSION')) {
            return 'rankmath';
        }
        if (defined('AIOSEO_VERSION')) {
            return 'aioseo';
        }
        return 'none';
    }

    public static function mcp_outcome($kind) {
        self::get_instance()->track_mcp_outcome($kind);
    }

    public static function feature($event, $properties = array()) {
        self::dispatch('metasync_analytics_event', $event, $properties);
    }

    /**
     * Helper for deduplicated events: at most one per $ttl per dedupe key.
     */
    public static function feature_once($event, $properties = array(), $dedupe_key = '', $ttl = DAY_IN_SECONDS) {
        self::dispatch('metasync_analytics_event_once', $event, $properties, $dedupe_key, $ttl);
    }

    /**
     * Helper for rollups: counters summed per day/hour, sent once per period.
     */
    public static function rollup($event, $counters, $period = 'day') {
        self::dispatch('metasync_analytics_rollup', $event, $counters, $period);
    }

    /**
     * Helper for SEO data import batches; sends once per finished import.
     */
    public static function import_batch($source_plugin, $data_type, $result, $offset = 0, $extra = array()) {
        self::dispatch('metasync_analytics_import_batch', $source_plugin, $data_type, $result, $offset, $extra);
    }

    /**
     * Helper for Content Genius sync rollups.
     */
    public static function content_genius_sync($content_type, $action, $is_landing_page) {
        self::dispatch('metasync_content_genius_sync', $content_type, $action, $is_landing_page);
    }

    /**
     * Fire a helper hook. Analytics must never break the feature it
     * observes, so a context without the hook API (CLI tools, unit harnesses)
     * simply drops the event.
     */
    private static function dispatch($hook, ...$args) {
        if (function_exists('do_action')) {
            do_action($hook, ...$args);
        }
    }

    private function is_configured() {
        return $this->get_api_key() !== '';
    }

    private function get_api_key() {
        return defined('METASYNC_POSTHOG_API_KEY') ? trim((string) METASYNC_POSTHOG_API_KEY) : '';
    }

    private function get_host() {
        $host = defined('METASYNC_POSTHOG_HOST') ? (string) constant('METASYNC_POSTHOG_HOST') : '';
        if ($host === '') {
            $host = self::DEFAULT_HOST;
        }
        return untrailingslashit(esc_url_raw($host));
    }

    private function get_distinct_id() {
        $user_id = get_current_user_id();
        $site_url = (string) get_option('siteurl', home_url('/'));
        return 'user_' . wp_hash($user_id . '|' . $site_url);
    }

    /**
     * Site identity shared by every event, whoever sent it.
     *
     * Platform pushes and cron run as user 0, so their distinct_id differs
     * from the admin's and person-level funnels cannot join them. Every event
     * therefore also carries a PostHog `site` group, keyed by a hash of the
     * site URL (stable across salt rotation, unlike wp_hash()).
     */
    private function get_site_group_key() {
        $site_url = strtolower(untrailingslashit((string) get_option('siteurl', home_url('/'))));
        return 'site_' . substr(hash('sha256', $site_url), 0, 32);
    }

    private function build_properties($properties) {
        $built = array_merge($this->get_super_properties(), $this->sanitize_properties($properties));
        // Added after sanitizing: sanitize_key() would strip the `$`.
        $built['$groups'] = array(self::GROUP_TYPE => $this->get_site_group_key());
        return $built;
    }

    /**
     * A `$groupidentify` entry setting the site group's properties, at most
     * once per day and again whenever the plugin version changes; null when
     * one has already gone out.
     */
    private function get_due_group_identify() {
        $stamp = (defined('METASYNC_VERSION') ? METASYNC_VERSION : 'unknown') . '|' . gmdate('Ymd');
        if (get_option(self::GROUP_IDENTIFIED_OPTION, '') === $stamp) {
            return null;
        }
        update_option(self::GROUP_IDENTIFIED_OPTION, $stamp, false);

        $super = $this->get_super_properties();
        unset($super['user_role']);
        $group_key = $this->get_site_group_key();
        $host = wp_parse_url(home_url('/'), PHP_URL_HOST);

        return array(
            'event' => '$groupidentify',
            'properties' => array(
                '$group_type' => self::GROUP_TYPE,
                '$group_key' => $group_key,
                '$group_set' => array_merge($super, array('name' => is_string($host) ? $host : $group_key)),
            ),
            'distinct_id' => $group_key,
            'timestamp' => gmdate('c'),
        );
    }

    private function get_super_properties() {
        global $wp_version;
        return array(
            'site_url' => esc_url_raw(home_url('/')),
            'plugin_version' => defined('METASYNC_VERSION') ? METASYNC_VERSION : 'unknown',
            'wp_version' => (string) $wp_version,
            'php_version' => PHP_VERSION,
            'is_multisite' => is_multisite(),
            'user_role' => $this->get_user_role(),
        );
    }

    private function get_user_role() {
        $user = wp_get_current_user();
        return !empty($user->roles) ? sanitize_key((string) reset($user->roles)) : 'guest';
    }

    private function sanitize_properties($properties) {
        if (!is_array($properties)) {
            return array();
        }

        $safe = array();
        foreach ($properties as $key => $value) {
            $key = sanitize_key($key);
            if ($key === '' || in_array($key, self::DENYLIST_KEYS, true)) {
                continue;
            }
            if (is_bool($value) || is_int($value) || is_float($value)) {
                $safe[$key] = $value;
            } elseif (is_string($value) && strlen($value) <= 100) {
                $safe[$key] = sanitize_text_field($value);
            } elseif (is_array($value)) {
                // Flat counter maps only (e.g. per-tool MCP call counts): one
                // level deep, bounded, NUMERIC values by design — strings are
                // rejected so the branch can never smuggle free text, and
                // digit-only keys are skipped (they would JSON-encode as an
                // array, not a map). Nested arrays are dropped.
                if (count($value) > self::FLAT_MAP_LIMIT) {
                    continue;
                }
                $safe_value = array();
                foreach ($value as $sub_key => $sub_value) {
                    $sub_key = sanitize_key($sub_key);
                    if ($sub_key === '' || ctype_digit($sub_key) || in_array($sub_key, self::DENYLIST_KEYS, true)) {
                        continue;
                    }
                    if (is_bool($sub_value) || is_int($sub_value) || is_float($sub_value)) {
                        $safe_value[$sub_key] = $sub_value;
                    }
                }
                if ($safe_value !== array()) {
                    $safe[$key] = $safe_value;
                }
            }
        }
        return $safe;
    }

    private function is_write_tool($name) {
        $name = strtolower((string) $name);
        if ($name === '') {
            return false;
        }
        foreach (array('get_', 'list_', 'search_', 'analyze_', 'check_', 'validate_', 'audit_', 'db_', 'system_') as $prefix) {
            if (strpos($name, $prefix) !== false) {
                return false;
            }
        }
        return (bool) preg_match('/(^|_)(create|update|delete|set|add|remove|bulk|import|convert|regenerate|trigger|purge|sync|upload|generate|restore|publish|exclude|clear)/', $name);
    }

    private function get_tracked_rest_endpoint($route) {
        $write_routes = array('createKeyFile', 'syncHeartbeatData');
        foreach ($write_routes as $endpoint) {
            if (stripos($route, $endpoint) !== false) {
                return sanitize_key($endpoint);
            }
        }
        return null;
    }
}
