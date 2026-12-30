<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Settings Transfer engine: export/import plugin settings between sites.
 *
 * Ticket driver: agencies running the plugin on many sites want one
 * "golden" configuration copied everywhere without repeating the UI work.
 * Ships as a copy/paste token plus a JSON file, both produced from the
 * same validated group map below.
 *
 * SECURITY MODEL (do not relax):
 * - Whatever arrives in a token or file is untrusted user input. Every
 *   value passes a typed validator derived from THIS group map before it
 *   can reach the option store; unknown keys and unknown groups are
 *   dropped and reported, never stored. The form-facing
 *   Metasync_Settings_Registration::sanitize() path is deliberately NOT
 *   used: it reads $_POST/$_GET to infer the active tab and its layered
 *   merge can persist fields that lack a dedicated sanitizer.
 * - Secrets are stripped at export time AND re-stripped (with
 *   sanitize_key()-normalised matching, so key re-spelling cannot smuggle
 *   them back) at validation time. The never-exportable list is enforced
 *   structurally: a key simply has no validator, so it cannot pass.
 * - The whitelabel settings password is never exported, and an import can
 *   never set, clear or bypass the whitelabel lock: applying the whitelabel
 *   branding group on a locked target requires the target site's own
 *   password, verified server-side by the caller before apply_groups().
 * - Decoding is bounded: encoded size, decompressed size, JSON depth and
 *   key counts are all capped before anything is parsed or stored.
 *
 * @package    Metasync
 * @subpackage Metasync/includes
 */
class Metasync_Settings_Transfer
{
    const TOKEN_PREFIX = 'MESYNC1.';
    const PAYLOAD_KIND = 'metasync.settings.export';
    const SCHEMA_VERSION = 1;

    /** Maximum accepted size of the encoded token/file body (256 KB). */
    const ENCODED_MAX_BYTES = 262144;

    /** Hard ceiling on the decompressed JSON (1 MB) — gzip-bomb guard. */
    const DECODED_MAX_BYTES = 1048576;

    /** Maximum JSON nesting depth accepted in a payload. Valid whitelabel
     * access_control payloads nest 9 deep; 12 bounds pathological input. */
    const JSON_MAX_DEPTH = 12;

    /** Maximum total scalar keys accepted across a payload. */
    const PAYLOAD_MAX_KEYS = 5000;

    /** Lifetime of the UI preview transient (15 minutes). */
    const PREVIEW_TTL = 900;

    /** Number of undo snapshots retained. */
    const SNAPSHOT_KEEP = 3;

    /** Snapshot retention window in seconds (24 hours). */
    const SNAPSHOT_TTL = 86400;

    /** Option-name prefix for undo snapshots (auto-swept at uninstall). */
    const SNAPSHOT_OPTION_PREFIX = 'metasync_settings_import_snapshot_';

    /** Index of retained undo snapshots (auto-swept at uninstall). */
    const SNAPSHOT_INDEX_OPTION = 'metasync_settings_import_snapshot_index';

    /** Atomic mutex option guarding concurrent applies (auto-swept). */
    const MUTEX_OPTION = 'metasync_settings_transfer_lock';

    /** Groups refused over MCP regardless of parameters. */
    const MCP_REFUSED_GROUPS = array('whitelabel_branding', 'access_roles');

    /** Never exportable, in any group, matched after sanitize_key() normalisation. */
    const NEVER_EXPORT_KEYS = array(
        'searchatlas_api_key',
        'apikey',
        'api_key',
        'otto_pixel_uuid',
        'json_key',
        'google_index_service_account',
        'settings_password',
        'settings_password_remove',
        'recovery_email',
        'facebook_secret',
        'jwt_secret',
        'wp_sa_connect_token',
        'cloudflare_zone_id',
        'cloudflare_api_token',
        'sucuri_api_key',
        'sucuri_api_secret',
        'fastly_service_id',
        'fastly_api_token',
        'akamai_client_token',
        'akamai_access_token',
        'akamai_client_secret',
        'akamai_host',
        'sevalla_api_key',
        'sevalla_application_id',
    );

    /**
     * The transfer schema: every group, its targets, and the typed field
     * specs. Single source of truth for export, import validation, preview
     * and the tests. A field that is not listed here cannot be exported and
     * cannot be imported.
     *
     * Field spec forms:
     *   'bool'                      filter_var boolean
     *   'true_string'               literal 'true'/'false' string (storage format
     *                               used by seo_controls / common_meta_settings)
     *   'text' / 'textarea'         sanitized text
     *   'url'                       esc_url_raw, '' allowed
     *   'email'                     sanitize_email
     *   'key_list'                  array of sanitize_key values
     *   'text_list'                 array of sanitized text values
     *   'roles'                     key_list, additionally checked against the
     *                               target site roles at apply time
     *   array('int', $min, $max)    absint clamped to range
     *   array('float', $min, $max)  float clamped to range
     *   array('enum', array(...))   whitelist membership
     *   'robots_pair'               advance_robots_meta nested enable/length pair
     *   'quick_links'               whitelabel quick links (max 5, label/url/external)
     *   'access_control'            whitelabel per-feature visibility (roles only)
     *   'int_bool'                  boolean stored as 1/0 integer (plugin convention)
     *   'color_palette'             whitelabel dark/light map of allowlisted CSS vars to #hex
     *
     * @return array<string, array>
     */
    public static function groups()
    {
        $otto_persistence_flags = array(
            'meta_title' => 'bool',
            'meta_description' => 'bool',
            'meta_keywords' => 'bool',
            'og_title' => 'bool',
            'og_description' => 'bool',
            'twitter_title' => 'bool',
            'twitter_description' => 'bool',
            'canonical_url' => 'bool',
            'image_alt_text' => 'bool',
            'link_corrections' => 'bool',
            'heading_changes' => 'bool',
            'structured_data' => 'bool',
        );

        return array(
            'general_otto' => array(
                'label' => 'General & OTTO behavior',
                'default_on' => true,
                'targets' => array(
                    array(
                        'option' => 'metasync_options',
                        'section' => 'general',
                        'fields' => array(
                            'otto_disable_on_loggedin' => 'bool',
                            'otto_disable_preview_button' => 'bool',
                            'otto_disable_for_bots' => 'bool',
                            'disable_common_robots_metabox' => 'bool',
                            'disable_advance_robots_metabox' => 'bool',
                            'disable_redirection_metabox' => 'bool',
                            'disable_canonical_metabox' => 'bool',
                            'disable_social_opengraph_metabox' => 'bool',
                            'disable_schema_markup_metabox' => 'bool',
                            'disable_language_alternates_metabox' => 'bool',
                            'disable_seo_metabox' => 'bool',
                            'open_external_links' => 'bool',
                            'seo_priority' => array('enum', array('otto', 'custom')),
                            'default_page_builder' => 'text',
                            'content_genius_sync_roles' => 'key_list',
                            'show_admin_bar_status' => 'bool',
                            'hide_dashboard_framework' => 'bool',
                            // Select-string fields (NOT booleans): the UI and
                            // consumers compare these literal values.
                            'periodic_clear_otto_cache' => array('enum', array('0', '24', '36', '40')),
                            'periodic_clear_ottopage_cache' => array('enum', array('0', '24', '36', '40')),
                            'periodic_clear_ottopost_cache' => array('enum', array('0', '24', '36', '40')),
                            'sync_seo_values_to_other_plugins' => 'bool',
                            'enabled_elementor_plugin_css' => array('enum', array('default', 'custom')),
                            'enabled_elementor_plugin_css_color' => 'text',
                        ),
                    ),
                    array(
                        'option' => 'metasync_options',
                        'section' => 'performance',
                        'fields' => array(
                            'cpu_load_per_core_threshold' => array('float', 0.5, 10.0),
                        ),
                    ),
                    array(
                        'option' => 'metasync_otto_persistence_settings',
                        'fields' => $otto_persistence_flags,
                    ),
                ),
            ),
            'seo_meta' => array(
                'label' => 'SEO controls & meta',
                'default_on' => true,
                'targets' => array(
                    array(
                        'option' => 'metasync_options',
                        'section' => 'seo_controls',
                        'fields' => array(
                            'index_date_archives' => 'true_string',
                            'index_tag_archives' => 'true_string',
                            'index_author_archives' => 'true_string',
                            'index_category_archives' => 'true_string',
                            'index_format_archives' => 'true_string',
                            'noindex_empty_archives' => 'true_string',
                            'override_robots_tags' => 'true_string',
                            'add_nofollow_to_external_links' => 'true_string',
                            'enable_googleinstantindex' => 'true_string',
                            'enable_binginstantindex' => 'true_string',
                        ),
                    ),
                    array(
                        'option' => 'metasync_options',
                        'section' => 'common_robots_meta',
                        // The SEO-suite checkbox stores/compares the literal
                        // directive string ('noindex' === 'noindex'); ''
                        // means off. Normalized from booleans written by the
                        // Settings-page sanitize path.
                        'fields' => array(
                            'noindex' => 'directive',
                            'nofollow' => 'directive',
                            'noarchive' => 'directive',
                            'noimageindex' => 'directive',
                            'nosnippet' => 'directive',
                        ),
                    ),
                    array(
                        'option' => 'metasync_options',
                        'section' => 'advance_robots_meta',
                        'fields' => array(
                            'max-snippet' => 'robots_pair',
                            'max-video-preview' => 'robots_pair',
                            'max-image-preview' => 'robots_pair',
                        ),
                    ),
                    array(
                        'option' => 'metasync_options',
                        'section' => 'common_meta_settings',
                        'fields' => array(
                            'open_graph_meta_tags' => 'true_string',
                            'facebook_meta_tags' => 'true_string',
                            'twitter_meta_tags' => 'true_string',
                            'og_image_dimensions' => 'true_string',
                            'article_timestamps' => 'true_string',
                            'article_author' => 'true_string',
                            'article_section' => 'true_string',
                            'article_tags' => 'true_string',
                            'twitter_image_alt' => 'true_string',
                        ),
                    ),
                    array(
                        'option' => 'metasync_options',
                        'section' => 'breadcrumbs',
                        'fields' => array(
                            'enabled' => 'bool',
                            'separator' => 'text',
                            'home_label' => 'text',
                            // home_url intentionally absent: per-site URL.
                            'show_current_page' => 'bool',
                            'prefix_text' => 'text',
                            'archive_label_format' => 'text',
                            'disable_schema' => 'bool',
                        ),
                    ),
                ),
            ),
            'sitemaps' => array(
                'label' => 'Sitemaps',
                'default_on' => true,
                'regenerates_sitemap' => true,
                'targets' => array(
                    array('option' => 'metasync_sitemap_enabled', 'scalar' => 'bool'),
                    array('option' => 'metasync_sitemap_auto_update', 'scalar' => 'bool'),
                    array('option' => 'metasync_sitemap_virtual_mode', 'scalar' => 'bool'),
                    array('option' => 'metasync_disable_wp_sitemap', 'scalar' => 'bool'),
                    array(
                        'option' => 'metasync_sitemap_settings',
                        'fields' => array(
                            'post_types' => 'key_list',
                            'taxonomies' => 'key_list',
                        ),
                    ),
                    array(
                        'option' => 'metasync_news_sitemap_settings',
                        'fields' => array(
                            'enabled' => 'bool',
                            'post_types' => 'key_list',
                            'publication_name' => 'text',
                            'publication_language' => 'text',
                        ),
                    ),
                    array(
                        'option' => 'metasync_video_sitemap_settings',
                        'fields' => array(
                            'enabled' => 'bool',
                            'post_types' => 'key_list',
                            'auto_detect' => 'bool',
                            // Stored as textarea strings (comma/newline
                            // separated meta-key lists), not arrays.
                            'video_url_meta_keys' => 'textarea',
                            'video_thumbnail_meta_keys' => 'textarea',
                        ),
                    ),
                ),
            ),
            'instant_indexing' => array(
                'label' => 'Instant indexing (post types only, credentials never copy)',
                'default_on' => true,
                'targets' => array(
                    array(
                        'option' => 'metasync_options_instant_indexing',
                        'fields' => array('post_types' => 'key_list'),
                    ),
                    array(
                        'option' => 'metasync_options_bing_instant_indexing',
                        'fields' => array(
                            'endpoint' => array('enum', array('indexnow', 'bing')),
                            'post_types' => 'key_list',
                            'disable_other_plugins' => 'bool',
                        ),
                    ),
                ),
            ),
            'llms_txt' => array(
                'label' => 'LLMs.txt',
                'default_on' => true,
                'targets' => array(
                    array(
                        'option' => 'metasync_llms_txt_settings',
                        'fields' => array(
                            'enabled' => 'bool',
                            'llms_full_enabled' => 'bool',
                            'post_types' => 'text_list',
                            'max_posts' => array('int', 1, 500),
                            'max_posts_full' => array('int', 1, 500),
                        ),
                    ),
                ),
            ),
            'cache_cleanup' => array(
                'label' => 'Cache & cleanup (toggles only, CDN credentials never copy)',
                'default_on' => true,
                'targets' => array(
                    array(
                        'option' => 'metasync_hosting_cache_options',
                        'fields' => array(
                            'wpengine_enabled' => 'bool',
                            'kinsta_enabled' => 'bool',
                        ),
                    ),
                    array(
                        'option' => 'metasync_edge_cache_options',
                        'fields' => array(
                            'cache_tags_enabled' => 'bool',
                            'cloudflare_enabled' => 'bool',
                            'sucuri_enabled' => 'bool',
                            'fastly_enabled' => 'bool',
                            'akamai_enabled' => 'bool',
                            'sevalla_enabled' => 'bool',
                            'cloudways_enabled' => 'bool',
                            'flywheel_enabled' => 'bool',
                        ),
                    ),
                    array(
                        'option' => 'metasync_db_cleanup_settings',
                        'fields' => array(
                            'enabled' => 'bool',
                            'clean_post_revisions' => 'bool',
                            'clean_trashed_posts' => 'bool',
                            'clean_trashed_comments' => 'bool',
                            'clean_spam_comments' => 'bool',
                            'clean_expired_transients' => 'bool',
                            'clean_orphaned_postmeta' => 'bool',
                        ),
                    ),
                ),
            ),
            'media_optimization' => array(
                'label' => 'Media optimization',
                'default_on' => true,
                'targets' => array(
                    array(
                        'option' => 'metasync_media_optimization',
                        'fields' => array(
                            'enable_conversion' => 'bool',
                            'conversion_format' => array('enum', array('webp', 'avif')),
                            'conversion_quality' => array('int', 1, 100),
                            'conversion_strategy' => array('enum', array('replace', 'alongside')),
                            'convert_existing_sizes' => 'bool',
                            'max_image_dimensions' => array('int', 0, 10000),
                            'enable_lazy_loading' => 'bool',
                            'lazy_load_iframes' => 'bool',
                            'lcp_skip_count' => array('int', 0, 10),
                            'enable_dimension_injection' => 'bool',
                        ),
                    ),
                ),
            ),
            'code_minification' => array(
                'label' => 'Code minification (toggles only)',
                'default_on' => true,
                'targets' => array(
                    array(
                        'option' => 'metasync_code_minification',
                        'fields' => array(
                            'enable_css_minify' => 'bool',
                            'enable_js_minify' => 'bool',
                            'enable_js_defer' => 'bool',
                            'enable_js_delay' => 'bool',
                        ),
                    ),
                ),
            ),
            'redirect_toggles' => array(
                'label' => 'Redirects (toggles only, redirect rules never copy)',
                'default_on' => true,
                'targets' => array(
                    array('option' => 'metasync_auto_redirect_enabled', 'scalar' => 'bool'),
                    array('option' => 'metasync_allow_external_redirects', 'scalar' => 'bool'),
                ),
            ),
            'whitelabel_branding' => array(
                'label' => 'Whitelabel branding (lock password never copies)',
                'default_on' => true,
                'requires_unlock_when_locked' => true,
                'syncs_plugin_headers' => true,
                'targets' => array(
                    array(
                        'option' => 'metasync_options',
                        'section' => 'general',
                        'fields' => array(
                            'white_label_plugin_name' => 'text',
                            'white_label_plugin_description' => 'text',
                            'white_label_plugin_author' => 'text',
                            'white_label_plugin_author_uri' => 'url',
                            'white_label_plugin_uri' => 'url',
                            // The plugin stores the slug sanitized with
                            // sanitize_title(); admin URLs depend on it.
                            'white_label_plugin_menu_slug' => 'title_slug',
                            'white_label_plugin_menu_icon' => 'url_or_local',
                            'whitelabel_otto_name' => 'text',
                        ),
                    ),
                    array(
                        'option' => 'metasync_options',
                        'section' => 'whitelabel',
                        'fields' => array(
                            'company_name' => 'text',
                            // Stored as a nested dark/light map of allowlisted
                            // CSS variables to #hex colors, mirroring the
                            // settings sanitizer's palette handling.
                            'color_palette' => 'color_palette',
                            'domain' => 'url',
                            'logo' => 'url_or_local',
                            'logo_light' => 'url_or_local',
                            'logo_dark' => 'url_or_local',
                            'quick_links' => 'quick_links',
                            // Stored as 1/0 integers by the plugin's own
                            // writers, not booleans.
                            'hide_settings' => 'int_bool',
                            'access_control' => 'access_control',
                        ),
                    ),
                ),
            ),
            'access_roles' => array(
                'label' => 'Access & roles (who can use the plugin on this site)',
                'default_on' => false,
                'requires_manage_options' => true,
                'note' => 'Role names are target-site role names; roles missing on this site are skipped.',
                'targets' => array(
                    array(
                        'option' => 'metasync_options',
                        'section' => 'general',
                        'fields' => array(
                            'plugin_access_roles' => 'roles',
                        ),
                    ),
                ),
            ),
            'execution' => array(
                'label' => 'Execution settings (tuned to the source server, review before applying)',
                'default_on' => false,
                'targets' => array(
                    array(
                        'option' => 'metasync_execution_settings',
                        'fields' => array(
                            'max_execution_time' => array('int', 1, 300),
                            'max_memory_limit' => array('int', 64, 4096),
                            'log_batch_size' => array('int', 100, 5000),
                            'action_scheduler_batches' => array('int', 1, 10),
                            'otto_rate_limit' => array('int', 1, 60),
                            'queue_cleanup_days' => array('int', 7, 90),
                        ),
                    ),
                ),
            ),
            'robots_rules' => array(
                'label' => 'Robots.txt rules (content; the Sitemap line is rewritten to this site)',
                'default_on' => false,
                'targets' => array(
                    array('option' => 'metasync_robots_txt_virtual', 'scalar' => 'robots_text'),
                ),
            ),
            'brand_identity' => array(
                'label' => 'Brand identity (social handles, org schema, local SEO)',
                'default_on' => false,
                'targets' => array(
                    array(
                        'option' => 'metasync_options',
                        'section' => 'social_meta',
                        'fields' => array(
                            'facebook_page_url' => 'text',
                            'twitter_username' => 'text',
                        ),
                    ),
                    array(
                        'option' => 'metasync_options',
                        'section' => 'schema',
                        'fields' => array(
                            'org_name' => 'text',
                            'org_url' => 'url',
                            'org_logo' => 'url',
                            'org_contact_telephone' => 'text',
                            'org_contact_type' => 'text',
                            'org_same_as' => 'text',
                        ),
                    ),
                    array(
                        'option' => 'metasync_options',
                        'section' => 'localseo',
                        'fields' => array(
                            'local_seo_person_organization' => 'text',
                            'local_seo_name' => 'text',
                            'local_seo_logo' => 'url',
                            'local_seo_url' => 'url',
                            'local_seo_email' => 'email',
                            'local_seo_phone' => 'text',
                            'address' => 'address_block',
                            'local_seo_business_type' => 'text',
                            'local_seo_price_range' => 'text',
                            'local_seo_about_page' => 'text',
                            'local_seo_contact_page' => 'text',
                        ),
                    ),
                ),
            ),
            'bot_lists' => array(
                'label' => 'OTTO bot lists',
                'default_on' => false,
                'targets' => array(
                    array(
                        'option' => 'metasync_options',
                        'section' => 'general',
                        'fields' => array(
                            'otto_bot_whitelist' => 'textarea',
                            'otto_bot_blacklist' => 'textarea',
                        ),
                    ),
                ),
            ),
            'compat_modes' => array(
                'label' => 'Compatibility modes (target site may run different plugins)',
                'default_on' => false,
                'targets' => array(
                    array(
                        'option' => 'metasync_options',
                        'section' => 'general',
                        'fields' => array(
                            'otto_wp_rocket_compat' => array('enum', array('', 'auto', 'disabled', 'forced')),
                            'otto_sg_optimizer_compat' => array('enum', array('', 'auto', 'disabled', 'forced')),
                            'bookingpress_session_compat' => array('enum', array('', 'auto', 'disabled', 'forced')),
                        ),
                    ),
                ),
            ),
        );
    }

    /**
     * Group ids in canonical order.
     *
     * @return string[]
     */
    public static function group_ids()
    {
        return array_keys(self::groups());
    }

    /**
     * Default-on group ids (for the export screen's initial checkboxes).
     *
     * @return string[]
     */
    public static function default_on_group_ids()
    {
        $on = array();
        foreach (self::groups() as $id => $group) {
            if (!empty($group['default_on'])) {
                $on[] = $id;
            }
        }
        return $on;
    }

    // ------------------------------------------------------------------
    // Envelope codec
    // ------------------------------------------------------------------

    /**
     * Encode a payload into the paste token envelope.
     *
     * Envelope: MESYNC1.<base64(gzdeflate(json,6))>.<sha256 prefix>
     * The checksum detects accidental truncation only; it is not a
     * security control and callers must not describe it as one.
     *
     * @param array $payload Validated payload array.
     * @return string|WP_Error The token string, or WP_Error on failure.
     */
    public static function encode_token(array $payload)
    {
        $json = wp_json_encode($payload);
        if (!is_string($json)) {
            return new WP_Error('metasync_st_encode', 'The export payload could not be encoded.');
        }
        $deflated = gzdeflate($json, 6);
        if ($deflated === false) {
            return new WP_Error('metasync_st_encode', 'The export payload could not be compressed.');
        }
        $body = base64_encode($deflated);
        $checksum = substr(hash('sha256', $body), 0, 8);
        return self::TOKEN_PREFIX . $body . '.' . $checksum;
    }

    /**
     * Decode a token or a raw JSON file body into a payload array, with
     * every input bound enforced before parsing.
     *
     * @param string $input Token envelope or raw JSON.
     * @return array|WP_Error Payload array, or WP_Error with a stable code.
     */
    public static function decode_input($input)
    {
        if (!is_string($input)) { // @phpstan-ignore-line -- runtime guard: callers may pass anything (truncated uploads read as false)
            return new WP_Error('metasync_st_empty', 'No settings token or file content was provided.');
        }
        // Tolerate a leading UTF-8 BOM: JSON files downloaded from a site
        // with a stray BOM (or re-saved by BOM-writing editors) carry one,
        // and both the token prefix check and json_decode() would otherwise
        // reject the file. trim() does not remove it.
        if (substr($input, 0, 3) === "\xEF\xBB\xBF") {
            $input = substr($input, 3);
        }
        $input = trim($input);
        if ($input === '') {
            return new WP_Error('metasync_st_empty', 'No settings token or file content was provided.');
        }

        if (strpos($input, self::TOKEN_PREFIX) === 0) {
            $payload = self::decode_envelope(substr($input, strlen(self::TOKEN_PREFIX)));
        } else {
            $payload = self::decode_json_body($input);
        }
        if (is_wp_error($payload)) {
            return $payload;
        }

        return self::validate_payload($payload);
    }

    /**
     * Decode the envelope body (base64.checksum) with size bounds.
     *
     * @param string $body Everything after the MESYNC1. prefix.
     * @return array|WP_Error
     */
    private static function decode_envelope($body)
    {
        $last_dot = strrpos($body, '.');
        if ($last_dot === false) {
            return new WP_Error('metasync_st_truncated', 'The token appears to be truncated (checksum missing).');
        }
        $encoded = substr($body, 0, $last_dot);
        $checksum = substr($body, $last_dot + 1);

        if (strlen($encoded) > self::ENCODED_MAX_BYTES) {
            return new WP_Error('metasync_st_too_large', 'The token is larger than the accepted limit.');
        }
        if (!preg_match('/^[a-zA-Z0-9+\/]+={0,2}$/', $encoded) || !preg_match('/^[0-9a-f]{8}$/', $checksum)) {
            return new WP_Error('metasync_st_malformed', 'The token is malformed.');
        }
        if (!hash_equals(substr(hash('sha256', $encoded), 0, 8), $checksum)) {
            return new WP_Error('metasync_st_truncated', 'The token appears to be truncated or corrupted (checksum mismatch).');
        }

        $deflated = base64_decode($encoded, true);
        if ($deflated === false) {
            return new WP_Error('metasync_st_malformed', 'The token could not be decoded.');
        }
        // Bounded inflate: the gzip-bomb guard. gzinflate returns false both
        // for corrupt streams and for streams that would exceed the cap;
        // either way the input is rejected, with the size message (the
        // common case for hand-crafted oversized payloads). The error
        // suppression is scoped to the capped call: an over-cap stream
        // raises a spurious "insufficient memory" warning before returning
        // false, and the strlen re-check below still governs the success
        // path.
        $json = @gzinflate($deflated, self::DECODED_MAX_BYTES + 1); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- bounded-decode guard, failure handled below
        if ($json === false) {
            return new WP_Error('metasync_st_too_large', 'The token expands beyond the accepted limit.');
        }
        if (strlen($json) > self::DECODED_MAX_BYTES) {
            return new WP_Error('metasync_st_too_large', 'The token expands beyond the accepted limit.');
        }

        return self::decode_json_body($json);
    }

    /**
     * Decode a JSON document into an array with depth and type checks.
     *
     * @param string $json
     * @return array|WP_Error
     */
    private static function decode_json_body($json)
    {
        if (strlen($json) > self::DECODED_MAX_BYTES) {
            return new WP_Error('metasync_st_too_large', 'The settings file expands beyond the accepted limit.');
        }
        $data = json_decode($json, true, self::JSON_MAX_DEPTH);
        if (!is_array($data)) {
            return new WP_Error('metasync_st_malformed', 'The settings data could not be parsed.');
        }
        if (self::count_scalar_keys($data) > self::PAYLOAD_MAX_KEYS) {
            return new WP_Error('metasync_st_too_large', 'The settings data contains too many entries.');
        }
        return $data;
    }

    /**
     * Count scalar keys recursively (array nodes are not counted).
     *
     * @param array $data
     * @return int
     */
    private static function count_scalar_keys(array $data)
    {
        $count = 0;
        foreach ($data as $value) {
            if (is_array($value)) {
                $count += self::count_scalar_keys($value);
            } else {
                $count++;
            }
        }
        return $count;
    }

    // ------------------------------------------------------------------
    // Payload validation (strict shape before anything is stored)
    // ------------------------------------------------------------------

    /**
     * Validate the decoded document against the expected payload shape.
     * Unknown groups/keys are preserved in the report and dropped from the
     * stored payload, so a newer token on an older plugin degrades safely.
     *
     * @param array $data Decoded document.
     * @return array|WP_Error Array {payload, unknown_groups, unknown_keys, newer_version}.
     */
    private static function validate_payload(array $data)
    {
        if (!isset($data['kind']) || $data['kind'] !== self::PAYLOAD_KIND) {
            return new WP_Error('metasync_st_not_ours', 'This is not a plugin settings export.');
        }
        $schema_version = isset($data['schema_version']) ? (int) $data['schema_version'] : 0;
        if ($schema_version < 1 || $schema_version > self::SCHEMA_VERSION) {
            return new WP_Error('metasync_st_version', 'This export was produced by an incompatible plugin version.');
        }
        if (!isset($data['groups']) || !is_array($data['groups'])) {
            return new WP_Error('metasync_st_malformed', 'The export contains no settings groups.');
        }

        $groups = self::groups();
        $payload = array(
            'kind' => self::PAYLOAD_KIND,
            'schema_version' => self::SCHEMA_VERSION,
            'plugin_version' => isset($data['plugin_version']) ? sanitize_text_field((string) $data['plugin_version']) : '',
            'exported_at' => isset($data['exported_at']) ? sanitize_text_field((string) $data['exported_at']) : '',
            'site_url' => isset($data['site_url']) ? esc_url_raw((string) $data['site_url']) : '',
            'site_name' => isset($data['site_name']) ? sanitize_text_field((string) $data['site_name']) : '',
            'groups' => array(),
        );
        $unknown_groups = array();

        foreach ($data['groups'] as $group_id => $group_data) {
            $group_id = (string) $group_id;
            if (!isset($groups[$group_id]) || !is_array($group_data)) {
                $unknown_groups[] = $group_id;
                continue;
            }
            $projected = self::project_group($group_id, $group_data);
            if (!isset($projected['targets']) || $projected['targets'] === array()) {
                // Nothing survived validation: keep a well-formed empty
                // group (targets always an array) so downstream loops can
                // never hit an undefined key.
                $payload['groups'][$group_id] = array('targets' => array(), 'dropped' => $projected['dropped']);
                continue;
            }
            $payload['groups'][$group_id] = $projected;
        }

        $newer_version = '';
        if (!empty($data['plugin_version'])
            && defined('METASYNC_VERSION')
            && version_compare((string) $data['plugin_version'], METASYNC_VERSION, '>')) {
            $newer_version = (string) $data['plugin_version'];
        }

        return array(
            'payload' => $payload,
            'unknown_groups' => $unknown_groups,
            'unknown_keys' => self::sum_unknown_keys($payload['groups']),
            'newer_version' => $newer_version,
        );
    }

    /**
     * Sum the unknown/invalid key counters recorded by project_group().
     *
     * @param array $groups
     * @return int
     */
    private static function sum_unknown_keys(array $groups)
    {
        $total = 0;
        foreach ($groups as $group) {
            if (isset($group['dropped']) && is_array($group['dropped'])) {
                $total += array_sum($group['dropped']);
            }
        }
        return $total;
    }

    // ------------------------------------------------------------------
    // Projector (typed validation against the group map)
    // ------------------------------------------------------------------

    /**
     * Validate an imported group against its spec. Only typed, allowlisted
     * fields survive; everything else is dropped and counted.
     *
     * @param string $group_id
     * @param array  $group_data Raw imported group.
     * @return array {targets: array, dropped: array<string,int>, skipped_notes: array}
     */
    public static function project_group($group_id, array $group_data)
    {
        $group = self::groups()[$group_id];
        $result = array('targets' => array(), 'dropped' => array(), 'skipped_notes' => array());
        if (!isset($group_data['targets']) || !is_array($group_data['targets'])) {
            return $result;
        }

        foreach ($group['targets'] as $target_index => $target) {
            $target_key = isset($target['section']) ? $target['section'] : $target['option'];
            if (!array_key_exists($target_key, $group_data['targets'])) {
                continue;
            }
            $incoming = $group_data['targets'][$target_key];

            if (isset($target['scalar'])) {
                // Scalar targets carry the value itself (a bool or a text
                // blob), not a field map.
                $value = self::validate_field($target['scalar'], $incoming, $target, 'scalar');
                if (null !== $value) {
                    $result['targets'][$target_key] = $value;
                } elseif ($incoming !== array()) {
                    $result['dropped'][$target_key] = 1;
                }
                continue;
            }

            if (!is_array($incoming)) {
                // Expected a field map for this target.
                $result['dropped'][$target_key] = 1;
                continue;
            }

            $validated = array();
            $dropped = 0;
            // Keys the group map does not know are counted as dropped so a
            // newer-token-on-older-plugin export reports what it skipped.
            $extras = array_diff(array_keys($incoming), array_keys($target['fields']));
            $dropped += count($extras);
            foreach ($target['fields'] as $field => $spec) {
                if (!array_key_exists($field, $incoming)) {
                    continue;
                }
                $value = self::validate_field($spec, $incoming[$field], $target, $field);
                if (null === $value) {
                    $dropped++;
                    continue;
                }
                $validated[$field] = $value;
            }
            $result['targets'][$target_key] = $validated;
            if ($dropped > 0) {
                $result['dropped'][$target_key] = $dropped;
            }
        }

        return $result;
    }

    /**
     * Validate one field value against its spec. Returns the normalized
     * value, or null when the value must be dropped.
     *
     * @param string|array $spec   Field spec.
     * @param mixed        $value  Raw imported value.
     * @param array        $target Target definition (for context in special types).
     * @param string       $field  Field name (for the never-export guard).
     * @return mixed|null
     */
    private static function validate_field($spec, $value, array $target, $field)
    {
        // Structural guard: secrets and lock material can never pass, no
        // matter which group or spelling carries them. sanitize_key()
        // preserves dashes, so normalize dashes to underscores too (an
        // "api-key" spelling must not slip past an "apikey" entry).
        if (is_string($field)) { // @phpstan-ignore-line -- defensive runtime guard (stale-class window during updates); phpstan analyses the current classes
            $normalized_field = str_replace('-', '_', sanitize_key($field));
            if (in_array($normalized_field, self::NEVER_EXPORT_KEYS, true)) {
                return null;
            }
        }

        $type = is_array($spec) ? $spec[0] : $spec;

        switch ($type) {
            case 'bool':
                if (is_bool($value)) {
                    return $value;
                }
                if (is_string($value) && in_array(strtolower($value), array('true', 'false', '1', '0', 'on', 'off', ''), true)) {
                    return filter_var($value, FILTER_VALIDATE_BOOLEAN);
                }
                if (is_int($value) && ($value === 0 || $value === 1)) {
                    return (bool) $value;
                }
                return null;

            case 'directive':
                // common_robots_meta: the directive string itself, '' = off.
                // Booleans from the Settings-page sanitize path normalize.
                if (is_bool($value)) {
                    return $value ? $field : '';
                }
                if (!is_string($value)) {
                    return null;
                }
                $value = trim($value);
                if ($value === '' || in_array($value, array('0', 'false'), true)) {
                    return '';
                }
                return strcasecmp($value, (string) $field) === 0 ? (string) $field : null;

            case 'true_string':
                if (is_bool($value)) {
                    return $value ? 'true' : 'false';
                }
                if (is_string($value) && in_array(strtolower($value), array('true', 'false'), true)) {
                    return strtolower($value);
                }
                return null;

            case 'int':
                if (!is_numeric($value)) {
                    return null;
                }
                $min = $spec[1];
                $max = $spec[2];
                return max($min, min($max, (int) round((float) $value)));

            case 'float':
                if (!is_numeric($value)) {
                    return null;
                }
                $min = $spec[1];
                $max = $spec[2];
                return (float) max($min, min($max, (float) $value));

            case 'text':
                if (!is_string($value)) {
                    return null;
                }
                $text = sanitize_text_field($value);
                if (strlen($text) > 1000) {
                    $text = substr($text, 0, 1000);
                }
                return $text;

            case 'textarea':
            case 'robots_text':
                if (!is_string($value)) {
                    return null;
                }
                $text = sanitize_textarea_field($value);
                if (strlen($text) > 102400) {
                    $text = substr($text, 0, 102400);
                }
                return $text;

            case 'int_bool':
                // The plugin's own writers persist these as 1/0 integers.
                $bool = self::validate_field('bool', $value, $target, $field);
                return null === $bool ? null : (int) $bool;

            case 'title_slug':
                if (!is_string($value)) {
                    return null;
                }
                return sanitize_title($value);

            case 'color_palette':
                if (!is_array($value)) {
                    return null;
                }
                $allowed_vars = array(
                    'dashboard-bg', 'dashboard-card-bg', 'dashboard-card-hover',
                    'dashboard-text-primary', 'dashboard-text-secondary',
                    'dashboard-accent', 'dashboard-accent-hover',
                    'dashboard-success', 'dashboard-warning', 'dashboard-error',
                    'dashboard-border',
                    'dashboard-gradient-primary-from', 'dashboard-gradient-primary-to',
                    'dashboard-gradient-accent-from', 'dashboard-gradient-accent-to',
                );
                $clean = array();
                foreach (array('dark', 'light') as $theme_key) {
                    if (!isset($value[$theme_key]) || !is_array($value[$theme_key])) {
                        continue;
                    }
                    foreach ($value[$theme_key] as $var_name => $color) {
                        if (!in_array($var_name, $allowed_vars, true) || !is_string($color)) {
                            continue;
                        }
                        $color = trim(sanitize_text_field($color));
                        if ($color !== '' && preg_match('/^#[0-9a-fA-F]{3,8}$/', $color)) {
                            $clean[$theme_key][$var_name] = $color;
                        }
                    }
                }
                return $clean === array() ? null : $clean;

            case 'url':
                if (!is_string($value) || $value === '') {
                    return '';
                }
                $url = esc_url_raw($value);
                return $url === '' ? null : $url;

            case 'url_or_local':
                // Branding logos and menu icons: external absolute URLs and
                // dashicons-* names carry; local / media-library URLs cannot
                // work on another site (the ZIP export bundles the binary
                // instead).
                if (!is_string($value) || $value === '') {
                    return '';
                }
                if (preg_match('/^dashicons-[a-z0-9-]+$/', $value)) {
                    return $value;
                }
                $url = esc_url_raw($value);
                if ($url === '') {
                    return '';
                }
                $host = wp_parse_url($url, PHP_URL_HOST);
                $site_host = wp_parse_url(home_url(), PHP_URL_HOST);
                if (!$host || ($site_host && strcasecmp($host, $site_host) === 0)) {
                    return null; // same-site URL: dropped (site-local asset)
                }
                return $url;

            case 'email':
                if (!is_string($value) || $value === '') {
                    return '';
                }
                $email = sanitize_email($value);
                return $email === '' ? null : $email;

            case 'enum':
                if (!is_string($value)) {
                    return null;
                }
                return in_array($value, $spec[1], true) ? $value : null;

            case 'key_list':
            case 'roles':
                if (!is_array($value)) {
                    return null;
                }
                if (count($value) > 200) {
                    $value = array_slice($value, 0, 200);
                }
                $keys = array();
                foreach ($value as $item) {
                    if (!is_string($item)) {
                        continue;
                    }
                    $key = sanitize_key($item);
                    if ($key !== '') {
                        $keys[] = $key;
                    }
                }
                return array_values(array_unique($keys));

            case 'text_list':
                if (!is_array($value)) {
                    return null;
                }
                if (count($value) > 200) {
                    $value = array_slice($value, 0, 200);
                }
                $texts = array();
                foreach ($value as $item) {
                    if (!is_string($item)) {
                        continue;
                    }
                    $text = sanitize_text_field($item);
                    if ($text !== '') {
                        $texts[] = $text;
                    }
                }
                return array_values(array_unique($texts));

            case 'robots_pair':
                if (!is_array($value)) {
                    return null;
                }
                $pair = array();
                if (array_key_exists('enable', $value)) {
                    $enable = self::validate_field('bool', $value['enable'], $target, 'enable');
                    if (null !== $enable) {
                        $pair['enable'] = $enable;
                    }
                }
                if (array_key_exists('length', $value)) {
                    if (is_string($value['length'])) {
                        $pair['length'] = sanitize_text_field($value['length']);
                    } elseif (is_numeric($value['length'])) {
                        $pair['length'] = sanitize_text_field((string) (int) round((float) $value['length']));
                    }
                }
                return $pair === array() ? null : $pair;

            case 'address_block':
                if (!is_array($value)) {
                    return null;
                }
                $allowed = array('street', 'locality', 'region', 'postalcode', 'country');
                $address = array();
                foreach ($allowed as $key) {
                    if (isset($value[$key]) && is_string($value[$key])) {
                        $address[$key] = sanitize_text_field($value[$key]);
                    }
                }
                return $address === array() ? null : $address;

            case 'quick_links':
                if (!is_array($value)) {
                    return null;
                }
                $links = array();
                foreach (array_slice($value, 0, 5) as $link) {
                    if (!is_array($link)) {
                        continue;
                    }
                    $clean = array();
                    if (isset($link['label']) && is_string($link['label'])) {
                        $clean['label'] = sanitize_text_field($link['label']);
                    }
                    if (isset($link['url']) && is_string($link['url'])) {
                        $clean['url'] = esc_url_raw($link['url']);
                    }
                    if (isset($link['external'])) {
                        $clean['external'] = filter_var($link['external'], FILTER_VALIDATE_BOOLEAN);
                    }
                    if (isset($clean['label']) && isset($clean['url']) && $clean['url'] !== '') {
                        $links[] = $clean;
                    }
                }
                return $links;

            case 'access_control':
                if (!is_array($value)) {
                    return null;
                }
                $features = array(
                    'hide_dashboard', 'hide_settings', 'hide_indexation_control', 'hide_redirections',
                    'hide_robots', 'hide_xml_sitemap', 'hide_import_seo', 'hide_custom_pages',
                    'hide_sync_log', 'hide_compatibility', 'hide_report_issue', 'hide_advanced', 'hide_mcp',
                );
                $clean = array();
                foreach ($features as $feature) {
                    if (!isset($value[$feature]) || !is_array($value[$feature])) {
                        continue;
                    }
                    $entry = array();
                    if (isset($value[$feature]['enabled'])) {
                        $entry['enabled'] = filter_var($value[$feature]['enabled'], FILTER_VALIDATE_BOOLEAN);
                    }
                    if (isset($value[$feature]['type']) && is_string($value[$feature]['type'])) {
                        // Canonical values from Metasync_Access_Control:
                        // 'all', 'role', 'user', 'none'.
                        $type_value = sanitize_key($value[$feature]['type']);
                        if (in_array($type_value, array('all', 'role', 'user', 'none'), true)) {
                            $entry['type'] = $type_value;
                        }
                    }
                    if (isset($value[$feature]['allowed_roles']) && is_array($value[$feature]['allowed_roles'])) {
                        // allowed_users (per-site user IDs) is intentionally
                        // never read, let alone copied.
                        $entry['allowed_roles'] = self::validate_field('key_list', $value[$feature]['allowed_roles'], $target, 'allowed_roles');
                    }
                    if ($entry !== array()) {
                        $clean[$feature] = $entry;
                    }
                }
                return $clean === array() ? null : $clean;
        }

        return null;
    }

    // ------------------------------------------------------------------
    // Export
    // ------------------------------------------------------------------

    /**
     * Build the export payload for the selected groups from this site.
     *
     * @param array $group_ids Group ids to include.
     * @return array Payload array (kind/schema_version/.../groups).
     */
    public static function build_payload(array $group_ids)
    {
        $groups = self::groups();
        $selected = array();
        foreach ($group_ids as $group_id) {
            if (isset($groups[$group_id])) {
                $selected[$group_id] = true;
            }
        }

        $payload_groups = array();
        foreach ($groups as $group_id => $group) {
            if (!isset($selected[$group_id])) {
                continue;
            }
            $payload_groups[$group_id] = array('targets' => self::export_group_targets($group));
        }

        return array(
            'kind' => self::PAYLOAD_KIND,
            'schema_version' => self::SCHEMA_VERSION,
            'plugin_version' => defined('METASYNC_VERSION') ? METASYNC_VERSION : '',
            'exported_at' => gmdate('c'),
            'site_url' => home_url(),
            'site_name' => get_bloginfo('name'),
            'groups' => $payload_groups,
        );
    }

    /**
     * Read one group's current values from this site, through the same
     * allowlist the importer validates against.
     *
     * @param array $group
     * @return array target_key => exported values
     */
    private static function export_group_targets(array $group)
    {
        $out = array();
        foreach ($group['targets'] as $target) {
            $target_key = isset($target['section']) ? $target['section'] : $target['option'];

            if (isset($target['scalar'])) {
                // Scalar options keep their raw stored value (bool or
                // string); coercing to array() would drop every toggle.
                $stored = get_option($target['option'], null);
                $value = self::validate_field($target['scalar'], $stored, $target, 'scalar');
                $out[$target_key] = (null === $value) ? '' : $value;
                continue;
            }

            $stored = get_option($target['option'], array());
            if (!is_array($stored)) {
                $stored = array();
            }

            if ($target['option'] === 'metasync_options') {
                $section = isset($stored[$target['section']]) && is_array($stored[$target['section']])
                    ? $stored[$target['section']]
                    : array();
            } else {
                $section = $stored;
            }

            $exported = array();
            foreach ($target['fields'] as $field => $spec) {
                if (!array_key_exists($field, $section)) {
                    continue;
                }
                $value = self::validate_field($spec, $section[$field], $target, $field);
                if (null === $value) {
                    continue; // local URL, secret spelling, corrupt value: stays home
                }
                $exported[$field] = $value;
            }
            $out[$target_key] = $exported;
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Preview (diff against current values)
    // ------------------------------------------------------------------

    /**
     * Convert an internal option/field key into a user-facing preview label.
     * Never expose storage names in the admin UI, including for white-label sites.
     *
     * @param string $target_key Target section or scalar option key.
     * @param string $field Field key, or (value) for a scalar target.
     * @return string
     */
    private static function preview_setting_label($target_key, $field)
    {
        $key = ('(value)' === $field) ? $target_key : $field;
        $labels = array(
            'metasync_sitemap_enabled' => 'Enable XML Sitemap',
            'metasync_sitemap_auto_update' => 'Automatically update XML Sitemap',
            'metasync_sitemap_virtual_mode' => 'Use virtual XML Sitemap',
            'metasync_disable_wp_sitemap' => 'Disable WordPress core sitemap',
            'seo_priority' => 'SEO priority',
            'open_external_links' => 'Open external links in a new tab',
            'hide_dashboard_framework' => 'Hide dashboard framework',
            'periodic_clear_otto_cache' => 'OTTO cache cleanup interval',
            'periodic_clear_ottopage_cache' => 'OTTO page cache cleanup interval',
            'periodic_clear_ottopost_cache' => 'OTTO post cache cleanup interval',
            'post_types' => 'Post types',
            'taxonomies' => 'Taxonomies',
            'company_name' => 'Company name',
            'settings_description' => 'Settings description',
            'menu_slug' => 'Settings menu slug',
        );
        if (isset($labels[$key])) {
            return $labels[$key];
        }

        $key = preg_replace('/^metasync_/', '', (string) $key);
        $key = str_replace(array('_', '-'), ' ', (string) $key);
        $key = preg_replace('/\s+/', ' ', (string) $key);
        return ucwords(trim((string) $key));
    }

    /**
     * Compute a per-group preview diff for a validated payload.
     *
     * @param array $validation Result of decode_input() (array form).
     * @return array Preview structure for the UI/MCP dry-run.
     */
    public static function compute_preview(array $validation)
    {
        $payload = $validation['payload'];
        $groups = self::groups();
        $preview = array();

        foreach ($groups as $group_id => $group) {
            $imported = isset($payload['groups'][$group_id]) ? $payload['groups'][$group_id] : null;
            $entry = array(
                'id' => $group_id,
                'label' => $group['label'],
                'default_on' => !empty($group['default_on']),
                'total' => 0,
                'changed' => 0,
                'new' => 0,
                'identical' => 0,
                'dropped' => isset($imported['dropped']) ? array_sum($imported['dropped']) : 0,
                'locked' => false,
                'diffs' => array(),
            );

            $stored_values = self::current_group_values($group);

            // The lock badge is a property of THIS site: show it even when
            // the group is absent from this particular export.
            if ($group_id === 'whitelabel_branding') {
                $entry['locked'] = self::target_has_whitelabel_lock();
            }

            if (null === $imported || empty($imported['targets'])) {
                $entry['absent'] = true;
                $preview[] = $entry;
                continue;
            }

            foreach ($imported['targets'] as $target_key => $fields) {
                $target_def = null;
                foreach ($group['targets'] as $candidate) {
                    $candidate_key = isset($candidate['section']) ? $candidate['section'] : $candidate['option'];
                    if ($candidate_key === $target_key) {
                        $target_def = $candidate;
                        break;
                    }
                }
                if (null === $target_def) {
                    continue;
                }

                if (isset($target_def['scalar'])) {
                    $new_value = $fields;
                    if ($target_def['scalar'] === 'robots_text') {
                        // The preview must show what apply will store: the
                        // source site's Sitemap line rewritten to this site.
                        $new_value = self::rewrite_sitemap_line($new_value);
                    }
                    $entry['total']++;
                    $old = array_key_exists($target_key . '/scalar', $stored_values)
                        ? $stored_values[$target_key . '/scalar']
                        : null;
                    if (is_array($old)) {
                        $old = null; // unset scalar options read as array() default
                    }
                    if ($old === null) {
                        $entry['new']++;
                        $entry['diffs'][] = array('label' => self::preview_setting_label($target_key, '(value)'), 'grouping' => $target_key, 'field' => '(value)', 'old' => null, 'new' => $new_value);
                    } elseif ($old !== $new_value) {
                        $entry['changed']++;
                        $entry['diffs'][] = array('label' => self::preview_setting_label($target_key, '(value)'), 'grouping' => $target_key, 'field' => '(value)', 'old' => $old, 'new' => $new_value);
                    } else {
                        $entry['identical']++;
                    }
                    continue;
                }

                foreach ($fields as $field => $new_value) {
                    $entry['total']++;
                    $old = array_key_exists($target_key . '/' . $field, $stored_values)
                        ? $stored_values[$target_key . '/' . $field]
                        : null;
                    if ($old === null) {
                        $entry['new']++;
                        $entry['diffs'][] = array('label' => self::preview_setting_label($target_key, $field), 'grouping' => $target_key, 'field' => $field, 'old' => null, 'new' => $new_value);
                    } elseif ($old !== $new_value) {
                        $entry['changed']++;
                        $entry['diffs'][] = array('label' => self::preview_setting_label($target_key, $field), 'grouping' => $target_key, 'field' => $field, 'old' => $old, 'new' => $new_value);
                    } else {
                        $entry['identical']++;
                    }
                }
            }

            $preview[] = $entry;
        }

        return $preview;
    }

    /**
     * Read the current stored values for one group, flattened to
     * target_key/field paths, matching the projector's value shapes.
     *
     * @param array $group
     * @return array
     */
    private static function current_group_values(array $group)
    {
        $values = array();
        foreach ($group['targets'] as $target) {
            $target_key = isset($target['section']) ? $target['section'] : $target['option'];
            if (isset($target['scalar'])) {
                // Raw stored scalar; an unset option reads as null (the
                // preview treats null as "(not set)").
                $values[$target_key . '/scalar'] = get_option($target['option'], null);
                continue;
            }
            $stored = get_option($target['option'], array());
            if ($target['option'] === 'metasync_options') {
                $section = isset($stored[$target['section']]) && is_array($stored[$target['section']])
                    ? $stored[$target['section']]
                    : array();
            } else {
                $section = $stored;
            }
            foreach ($target['fields'] as $field => $spec) {
                if (array_key_exists($field, $section)) {
                    $values[$target_key . '/' . $field] = $section[$field];
                }
            }
        }
        return $values;
    }

    /**
     * Whether this site currently has a whitelabel settings lock.
     *
     * @return bool
     */
    public static function target_has_whitelabel_lock()
    {
        $options = get_option(Metasync::option_name, array());
        $password = (is_array($options) && isset($options['whitelabel']['settings_password']))
            ? $options['whitelabel']['settings_password']
            : '';
        return is_string($password) && $password !== '';
    }

    // ------------------------------------------------------------------
    // Apply (snapshot -> validated writes -> derived hooks)
    // ------------------------------------------------------------------

    /**
     * Apply selected groups from a validated payload.
     *
     * The caller is responsible for capability checks, nonces, the UI
     * transient hand-off and, for the whitelabel group on a locked target,
     * verifying the target site's whitelabel password server-side before
     * calling (pass the verified state via $args).
     *
     * @param array $validation Result of decode_input() (array form).
     * @param array $group_ids  Selected group ids.
     * @param array $args       {channel: 'ui'|'mcp', whitelabel_unlocked: bool}
     * @return array|WP_Error Report {snapshot_id, groups: {id => result}, notes: []}, or WP_Error (busy).
     */
    public static function apply_groups(array $validation, array $group_ids, array $args = array())
    {
        $payload = $validation['payload'];
        $groups = self::groups();
        $selected = array();
        foreach ($group_ids as $group_id) {
            if (isset($groups[$group_id]) && isset($payload['groups'][$group_id])) {
                $selected[$group_id] = true;
            }
        }

        $report = array('groups' => array(), 'notes' => array(), 'snapshot_id' => null);
        if ($selected === array()) {
            $report['notes'][] = 'No selected group had importable values.';
            return $report;
        }

        // Whitelabel lock: hard server-side gate. No caller state, no apply.
        if (isset($selected['whitelabel_branding'])
            && self::target_has_whitelabel_lock()
            && empty($args['whitelabel_unlocked'])) {
            unset($selected['whitelabel_branding']);
            $report['groups']['whitelabel_branding'] = array('status' => 'locked', 'detail' => 'The whitelabel settings lock is enabled on this site; enter the whitelabel password to import branding.');
        }

        // Access roles need a real administrator, always.
        if (isset($selected['access_roles'])) {
            if (!current_user_can('manage_options')) {
                unset($selected['access_roles']);
                $report['groups']['access_roles'] = array('status' => 'skipped', 'detail' => 'Importing plugin access roles requires a site administrator.');
            }
        }

        if ($selected === array()) {
            return $report;
        }

        $mutex_owner = '';
        $lock_acquired = self::acquire_mutex($mutex_owner);
        if (!$lock_acquired) {
            return new WP_Error('metasync_st_busy', 'Another settings transfer is running on this site. Wait a moment and try again.');
        }

        try {
            $report['snapshot_id'] = self::take_snapshot($selected);

            $sitemap_touched = false;
            $headers_touched = false;
            // robots_rules must be applied AFTER sitemap regeneration: the
            // generator's robots sync materializes a physical robots.txt
            // and clears the virtual content, which would wipe an imported
            // rules blob written earlier in the same import.
            $deferred_robots = isset($selected['robots_rules']);
            if ($deferred_robots) {
                unset($selected['robots_rules']);
                $report['groups']['robots_rules'] = array('status' => 'applied', 'changed' => 0, 'new' => 0, 'skipped' => 0, 'detail' => '');
            }

            foreach ($selected as $group_id => $true) {
                $group = $groups[$group_id];
                $group_report = array('status' => 'applied', 'changed' => 0, 'new' => 0, 'skipped' => 0, 'detail' => '');

                // Aggregate all metasync_options section merges for this
                // group into ONE option write.
                $options_merge = array();
                $group_targets = isset($payload['groups'][$group_id]['targets'])
                    && is_array($payload['groups'][$group_id]['targets'])
                        ? $payload['groups'][$group_id]['targets']
                        : array();
                foreach ($group_targets as $target_key => $fields) {
                    $target_def = null;
                    foreach ($group['targets'] as $candidate) {
                        $candidate_key = isset($candidate['section']) ? $candidate['section'] : $candidate['option'];
                        if ($candidate_key === $target_key) {
                            $target_def = $candidate;
                            break;
                        }
                    }
                    if (null === $target_def) {
                        continue;
                    }
                    if ($target_def['option'] === 'metasync_options') {
                        $options_merge[$target_def['section']] = $fields;
                    } else {
                        self::apply_standalone_target($target_def, $fields, $group_report);
                    }
                }

                if ($options_merge !== array()) {
                    $write = self::merge_into_main_option($options_merge, $group_report);
                    if ($write) {
                        if (!empty($group['syncs_plugin_headers'])) {
                            $headers_touched = true;
                        }
                    }
                }

                if (!empty($group['regenerates_sitemap'])) {
                    $sitemap_touched = true;
                }

                if ($group_report['changed'] === 0 && $group_report['new'] === 0
                    && $group_report['status'] === 'applied') {
                    $group_report['status'] = 'identical';
                }
                $report['groups'][$group_id] = $group_report;
            }

            if ($sitemap_touched) {
                self::regenerate_sitemap();
            }
            if ($headers_touched) {
                self::sync_plugin_headers();
            }

            // Deferred robots_rules: written after any sitemap regeneration
            // so the generator's robots sync (which rebuilds the physical
            // robots.txt and clears the virtual content) cannot wipe an
            // imported rules blob.
            if ($deferred_robots) {
                $robots_report = array('status' => 'applied', 'changed' => 0, 'new' => 0, 'skipped' => 0, 'detail' => '');
                $robots_targets = isset($payload['groups']['robots_rules']['targets'])
                    && is_array($payload['groups']['robots_rules']['targets'])
                        ? $payload['groups']['robots_rules']['targets']
                        : array();
                foreach ($robots_targets as $target_key => $fields) {
                    foreach ($groups['robots_rules']['targets'] as $target_def) {
                        $candidate_key = isset($target_def['section']) ? $target_def['section'] : $target_def['option'];
                        if ($candidate_key === $target_key) {
                            self::apply_standalone_target($target_def, $fields, $robots_report);
                            break;
                        }
                    }
                }
                if ($robots_report['changed'] === 0 && $robots_report['new'] === 0) {
                    $robots_report['status'] = 'identical';
                }
                $report['groups']['robots_rules'] = $robots_report;
            }
        } finally {
            self::release_mutex($mutex_owner);
        }

        return $report;
    }

    /**
     * Merge validated section fields into the main plugin option with a
     * read-modify-write. Only allowlisted keys are written; keys the import
     * omits survive untouched (merge, never replace).
     *
     * @param array $options_merge section => fields
     * @param array $group_report  Group report to update.
     * @return bool Whether the option was written.
     */
    private static function merge_into_main_option(array $options_merge, array &$group_report)
    {
        $options = get_option(Metasync::option_name, array());
        if (!is_array($options)) {
            $options = array();
        }

        $changed_any = false;
        foreach ($options_merge as $section => $fields) {
            if (!isset($options[$section]) || !is_array($options[$section])) {
                $options[$section] = array();
            }
            foreach ($fields as $field => $value) {
                // default_page_builder is validated against builders that
                // actually exist on THIS site, mirroring the settings save.
                if ($section === 'general' && $field === 'default_page_builder' && $value !== '') {
                    if (!self::builder_available($value)) {
                        $group_report['skipped']++;
                        continue;
                    }
                }
                // Roles must exist on this site; unknown ones are dropped.
                if ($section === 'general' && $field === 'plugin_access_roles' && is_array($value)) {
                    $known = self::known_roles();
                    $value = array_values(array_filter($value, static function ($role) use ($known) {
                        return in_array($role, $known, true);
                    }));
                    if ($value === array()) {
                        $group_report['skipped']++;
                        continue;
                    }
                }

                if ($section === 'whitelabel' && $field === 'access_control' && is_array($value)) {
                    $current = isset($options[$section][$field]) && is_array($options[$section][$field])
                        ? $options[$section][$field]
                        : array();
                    $value = self::keep_passable_access_rules($value, $current, $group_report);
                }

                if (!isset($options[$section][$field]) || $options[$section][$field] !== $value) {
                    if (array_key_exists($field, $options[$section])) {
                        $group_report['changed']++;
                    } else {
                        $group_report['new']++;
                    }
                    $options[$section][$field] = $value;
                    $changed_any = true;
                }
            }
        }

        if (!$changed_any) {
            return false;
        }

        // Serialize the write with the recovery machinery whenever a
        // whitelabel lock exists, so the password-protection filter can
        // never eat or block an unrelated settings write.
        $stored_password = '';
        if (isset($options['whitelabel']['settings_password'])
            && is_string($options['whitelabel']['settings_password'])
            && $options['whitelabel']['settings_password'] !== '') {
            $stored_password = $options['whitelabel']['settings_password'];
        }

        if ($stored_password !== '') {
            if (!class_exists('Metasync_Admin_Ajax')) {
                require_once __DIR__ . '/class-metasync-admin-ajax.php';
            }
            if (!class_exists('Metasync_Settings_Registration')) {
                require_once __DIR__ . '/class-metasync-settings-registration.php';
            }
            $lock_owner = '';
            if (!Metasync_Admin_Ajax::instance()->acquire_recovery_lock($lock_owner)) {
                $group_report['skipped'] += $group_report['changed'] + $group_report['new'];
                $group_report['changed'] = 0;
                $group_report['new'] = 0;
                $group_report['status'] = 'skipped';
                $group_report['detail'] = 'A password recovery is in progress; no settings were changed. Try again shortly.';
                return false;
            }
            try {
                Metasync_Settings_Registration::authorize_recovery_password_write(true);
                update_option(Metasync::option_name, $options);
            } finally {
                Metasync_Settings_Registration::authorize_recovery_password_write(false);
                Metasync_Admin_Ajax::instance()->release_recovery_lock($lock_owner);
            }
        } else {
            update_option(Metasync::option_name, $options);
        }

        wp_cache_delete(Metasync::option_name, 'options');
        return true;
    }

    /**
     * Swap imported access rules that would allow nobody for this site's own
     * rule. User IDs never transfer, so a "specific users" rule arrives empty,
     * and a role rule is equally empty when this site has none of its roles.
     *
     * @param array $rules        Imported rules, feature => config.
     * @param array $current      This site's rules, feature => config.
     * @param array $group_report Group report to update.
     * @return array
     */
    private static function keep_passable_access_rules(array $rules, array $current, array &$group_report)
    {
        $known = self::known_roles();
        $kept = 0;
        foreach ($rules as $feature => $rule) {
            if (empty($rule['enabled']) || !isset($rule['type'])) {
                continue;
            }
            $roles = isset($rule['allowed_roles']) && is_array($rule['allowed_roles']) ? $rule['allowed_roles'] : array();
            if ($rule['type'] !== 'user'
                && !($rule['type'] === 'role' && array_intersect($roles, $known) === array())) {
                continue;
            }
            if (isset($current[$feature])) {
                $rules[$feature] = $current[$feature];
            } else {
                unset($rules[$feature]);
            }
            $kept++;
        }
        if ($kept > 0) {
            $group_report['skipped'] += $kept;
            $group_report['detail'] = 'Everything else was imported, except access rules limited to specific users or to roles this site does not have. This site keeps its own rules for those.';
        }
        return $rules;
    }

    /**
     * Apply one standalone-option target (read-merge-write through the
     * same typed values the projector produced). For scalar targets
     * $fields is the scalar value itself, not a field map.
     *
     * @param array $target_def   Target definition.
     * @param mixed $fields       Validated fields (array) or scalar value.
     * @param array $group_report Group report to update.
     */
    private static function apply_standalone_target(array $target_def, $fields, array &$group_report)
    {
        if ($fields === array()) {
            return;
        }
        $option = $target_def['option'];

        if (isset($target_def['scalar'])) {
            $stored_scalar = get_option($option, null);
            $new_value = $fields; // projector stored the scalar directly
            if ($target_def['scalar'] === 'robots_text') {
                $new_value = self::rewrite_sitemap_line($fields);
            }
            if ($stored_scalar === null) {
                // Absent row: update_option() no-ops when the new value
                // equals the read-back default (false), and several scalar
                // consumers default to ON when the row is missing - an
                // imported "off" must create the row explicitly.
                add_option($option, $new_value, '', false);
            } elseif (!is_array($stored_scalar)
                && (string) $stored_scalar === (string) $new_value) {
                return;
            } else {
                update_option($option, $new_value);
            }
            if ($target_def['scalar'] === 'robots_text') {
                // Imported rules are only served when virtual robots.txt mode
                // is on; the plugin's own writer enables the flag whenever
                // it stores content, so mirror that here.
                if (get_option('metasync_robots_txt_virtual_mode', false) != true) {
                    update_option('metasync_robots_txt_virtual_mode', true);
                }
            }
            $group_report['changed']++;
            return;
        }

        $stored = get_option($option, array());
        if (!is_array($stored)) {
            $stored = array();
        }

        // Execution: server-aware clamping, mirroring the execution save.
        if ($option === 'metasync_execution_settings' && isset($fields['max_memory_limit'])
            && class_exists('Metasync_Settings_Fields')
            && method_exists('Metasync_Settings_Fields', 'instance')) { // @phpstan-ignore-line -- defensive runtime guard (stale-class window during updates); phpstan analyses the current classes
            $fields_instance = Metasync_Settings_Fields::instance();
            if (method_exists($fields_instance, 'can_change_memory_limit') // @phpstan-ignore-line -- defensive runtime guard (stale-class window during updates); phpstan analyses the current classes
                && !$fields_instance->can_change_memory_limit()) {
                unset($fields['max_memory_limit']);
                $group_report['skipped']++;
            } elseif (method_exists($fields_instance, 'get_memory_limit_allowed_range')) {
                $range = $fields_instance->get_memory_limit_allowed_range();
                $min = isset($range['min']) ? (int) $range['min'] : 64;
                $max = isset($range['max']) ? (int) $range['max'] : 4096;
                $fields['max_memory_limit'] = max($min, min($max, (int) $fields['max_memory_limit']));
            }
        }
        if ($option === 'metasync_execution_settings' && isset($fields['max_execution_time'])
            && class_exists('Metasync_Settings_Fields')
            && method_exists('Metasync_Settings_Fields', 'instance') // @phpstan-ignore-line -- defensive runtime guard (stale-class window during updates); phpstan analyses the current classes
            && method_exists('Metasync_Settings_Fields', 'get_server_limits')) { // @phpstan-ignore-line -- defensive runtime guard (stale-class window during updates); phpstan analyses the current classes
            $limits = Metasync_Settings_Fields::instance()->get_server_limits();
            $server_max = isset($limits['max_execution_time_raw']) ? (int) $limits['max_execution_time_raw'] : -1;
            // 0 and -1 mean the server sets no limit, so there is nothing to clamp to.
            if ($server_max > 0 && (int) $fields['max_execution_time'] > $server_max) {
                $fields['max_execution_time'] = $server_max;
                $group_report['skipped']++;
            }
        }

        // DB cleanup: the cron must track the toggle in the same request,
        // exactly like the admin save (maybe_schedule_db_cleanup_cron).
        if ($option === 'metasync_db_cleanup_settings' && isset($fields['enabled'])) {
            if (!empty($fields['enabled'])) {
                if (function_exists('wp_next_scheduled') && !wp_next_scheduled('metasync_db_cleanup')) {
                    wp_schedule_event(time(), 'metasync_weekly', 'metasync_db_cleanup');
                }
            } elseif (function_exists('wp_next_scheduled') && wp_next_scheduled('metasync_db_cleanup')) {
                wp_clear_scheduled_hook('metasync_db_cleanup');
            }
        }

        // Media: AVIF is downgraded to WebP on runtimes that cannot produce
        // it, mirroring the media settings save/read coercion.
        if ($option === 'metasync_media_optimization' && isset($fields['conversion_format'])
            && $fields['conversion_format'] === 'avif'
            && class_exists('Metasync_Media_Settings')
            && method_exists('Metasync_Media_Settings', 'supports_avif') // @phpstan-ignore-line -- defensive runtime guard (stale-class window during updates); phpstan analyses the current classes
            && !Metasync_Media_Settings::supports_avif()) {
            $fields['conversion_format'] = 'webp';
            $group_report['skipped']++;
        }

        $changed = false;
        foreach ($fields as $field => $value) {
            if (!array_key_exists($field, $stored) || $stored[$field] !== $value) {
                if (array_key_exists($field, $stored)) {
                    $group_report['changed']++;
                } else {
                    $group_report['new']++;
                }
                $stored[$field] = $value;
                $changed = true;
            }
        }
        if ($changed) {
            if ('metasync_sitemap_settings' === $option) {
                $stored['_configured'] = true;
            }
            update_option($option, $stored);
        }
    }

    /**
     * Replace any Sitemap: lines in imported robots.txt content with this
     * site's own sitemap URL (the source site's sitemap URL is wrong here).
     *
     * @param string $robots_text
     * @return string
     */
    private static function rewrite_sitemap_line($robots_text)
    {
        $sitemap_url = home_url('/sitemap.xml');
        $lines = preg_split('/\r\n|\r|\n/', (string) $robots_text);
        $found = false;
        foreach ($lines as $i => $line) {
            if (stripos(trim($line), 'sitemap:') === 0) {
                $lines[$i] = 'Sitemap: ' . $sitemap_url;
                $found = true;
            }
        }
        if (!$found && trim((string) $robots_text) !== '') {
            $lines[] = 'Sitemap: ' . $sitemap_url;
        }
        return implode("\n", $lines);
    }

    /**
     * Whether a page builder id is available on this site.
     *
     * @param string $builder
     * @return bool
     */
    private static function builder_available($builder)
    {
        if (!class_exists('Metasync_HTML_To_Builder_Converter')) {
            $converter = plugin_dir_path(dirname(__FILE__)) . 'custom-pages/class-metasync-html-to-builder-converter.php';
            if (file_exists($converter)) {
                require_once $converter;
            }
        }
        if (!class_exists('Metasync_HTML_To_Builder_Converter')
            || !method_exists('Metasync_HTML_To_Builder_Converter', 'get_available_builders')) { // @phpstan-ignore-line -- defensive runtime guard (stale-class window during updates); phpstan analyses the current classes
            return true; // cannot verify: do not block the import
        }
        $builders = Metasync_HTML_To_Builder_Converter::get_available_builders();
        return isset($builders[$builder]) && !empty($builders[$builder]['detected']);
    }

    /**
     * Role names that exist on this site.
     *
     * @return string[]
     */
    private static function known_roles()
    {
        if (!function_exists('wp_roles')) {
            return array('administrator', 'editor', 'author', 'contributor', 'subscriber');
        }
        $roles = wp_roles();
        $names = $roles->get_names();
        return array_map('sanitize_key', array_keys(is_array($names) ? $names : array())); // @phpstan-ignore-line -- defensive runtime guard (stale-class window during updates); phpstan analyses the current classes
    }

    // ------------------------------------------------------------------
    // Derived-state hooks after apply / undo
    // ------------------------------------------------------------------

    /**
     * Regenerate the sitemap after sitemap settings changed (guarded; a
     * failure is reported by the sitemap system, not fatal to the import).
     */
    private static function regenerate_sitemap()
    {
        $generator = plugin_dir_path(dirname(__FILE__)) . 'sitemap/class-metasync-sitemap-generator.php';
        if (!class_exists('Metasync_Sitemap_Generator') && file_exists($generator)) {
            require_once $generator;
        }
        if (class_exists('Metasync_Sitemap_Generator')) {
            try {
                $instance = new Metasync_Sitemap_Generator();
                if (method_exists($instance, 'generate_sitemap')) { // @phpstan-ignore-line -- defensive runtime guard (stale-class window during updates); phpstan analyses the current classes
                    $instance->generate_sitemap(true);
                }
                // The admin save also refreshes the news/video sitemaps and
                // clears their cached transients; mirror that so imported
                // news/video settings do not keep serving stale caches.
                if (method_exists($instance, 'generate_news_sitemap')) { // @phpstan-ignore-line -- defensive runtime guard (stale-class window during updates); phpstan analyses the current classes
                    delete_transient('metasync_vsm_' . md5('news-sitemap.xml'));
                    $instance->generate_news_sitemap();
                }
                if (method_exists($instance, 'generate_video_sitemap')) { // @phpstan-ignore-line -- defensive runtime guard (stale-class window during updates); phpstan analyses the current classes
                    delete_transient('metasync_vsm_' . md5('video-sitemap.xml'));
                    $instance->generate_video_sitemap();
                }
            } catch (Throwable $e) {
                // Sitemap regeneration is best-effort after an import.
                return;
            }
        }
    }

    /**
     * Mirror imported whitelabel branding into the plugin file header,
     * behind the same validation the settings save and ZIP import use.
     */
    private static function sync_plugin_headers()
    {
        // Test backstop: never rewrite the plugin file header from a test
        // context, regardless of which Metasync_Activator implementation
        // won the class-load race.
        if (defined('METASYNC_SETTINGS_TRANSFER_TEST_DOUBLES')) {
            return;
        }
        if (!class_exists('Metasync_Activator')) {
            require_once __DIR__ . '/class-metasync-activator.php';
        }
        if (!method_exists('Metasync_Activator', 'apply_plugin_file_headers_for_save')) { // @phpstan-ignore-line -- defensive runtime guard (stale-class window during updates); phpstan analyses the current classes
            return;
        }
        $options = get_option(Metasync::option_name, array());
        $general = (is_array($options) && isset($options['general']) && is_array($options['general']))
            ? $options['general']
            : array();
        $errors = Metasync_Activator::validate_plugin_header_settings($general);
        if (!empty($errors)) {
            return; // invalid branding: options applied, header untouched
        }
        Metasync_Activator::apply_plugin_file_headers_for_save($general, array());
    }

    // ------------------------------------------------------------------
    // Snapshot / undo
    // ------------------------------------------------------------------

    /**
     * Snapshot the option rows an apply is about to touch.
     *
     * @param array $selected Selected group ids.
     * @return string Snapshot id.
     */
    private static function take_snapshot(array $selected)
    {
        $groups = self::groups();
        $option_names = array();
        foreach ($selected as $group_id => $true) {
            foreach ($groups[$group_id]['targets'] as $target) {
                $option_names[$target['option']] = true;
            }
        }

        $values = array();
        foreach (array_keys($option_names) as $option_name) {
            $values[$option_name] = get_option($option_name, null);
        }

        $snapshot_id = wp_generate_password(16, false, false);
        $snapshot = array(
            'id' => $snapshot_id,
            'created_at' => time(),
            'groups' => array_keys($selected),
            'values' => $values,
        );
        $name = self::SNAPSHOT_OPTION_PREFIX . $snapshot_id;
        if (get_option($name) !== false) {
            update_option($name, $snapshot, false);
        } else {
            add_option($name, $snapshot, '', false);
        }

        // Retention: keep the newest SNAPSHOT_KEEP snapshots, drop anything
        // older than SNAPSHOT_TTL.
        $index = get_option(self::SNAPSHOT_INDEX_OPTION, array());
        $index = is_array($index) ? $index : array();
        array_unshift($index, array('id' => $snapshot_id, 'created_at' => time()));
        update_option(self::SNAPSHOT_INDEX_OPTION, $index, false);
        self::prune_snapshot_index();

        return $snapshot_id;
    }

    /**
     * Restore a snapshot taken before an import. Values go back through
     * plain update_option writes; derived state (sitemap, plugin header)
     * is re-synced afterwards.
     *
     * @param string $snapshot_id
     * @return array|WP_Error Report {restored: n, groups: []}.
     */
    public static function undo_import($snapshot_id)
    {
        $snapshot_id = preg_replace('/[^a-z0-9]/i', '', (string) $snapshot_id);
        if (strlen($snapshot_id) < 8) {
            return new WP_Error('metasync_st_undo', 'That import snapshot could not be found.');
        }
        $snapshot = get_option(self::SNAPSHOT_OPTION_PREFIX . $snapshot_id, null);
        if (!is_array($snapshot) || !isset($snapshot['values']) || !is_array($snapshot['values'])) {
            return new WP_Error('metasync_st_undo', 'That import snapshot has expired (snapshots are kept for 24 hours).');
        }

        // Undo serializes against applies and other undos, and mirrors the
        // apply path's recovery-lock handling: on a locked site the
        // password-protection filter would otherwise silently swallow the
        // metasync_options restore.
        $mutex_owner = '';
        if (!self::acquire_mutex($mutex_owner)) {
            return new WP_Error('metasync_st_busy', 'Another settings transfer is running on this site. Wait a moment and try again.');
        }

        try {
            $sitemap_touched = false;
            $headers_touched = false;
            foreach ($snapshot['values'] as $option_name => $value) {
                if ($option_name === Metasync::option_name && null !== $value && is_array($value)) {
                    self::restore_main_option_with_recovery_lock($value);
                } elseif (null === $value) {
                    delete_option($option_name);
                } else {
                    update_option($option_name, $value);
                }
                if (strpos($option_name, 'sitemap') !== false) {
                    $sitemap_touched = true;
                }
                if ($option_name === Metasync::option_name) {
                    $headers_touched = true;
                }
            }

            if ($sitemap_touched) {
                self::regenerate_sitemap();
            }
            if ($headers_touched) {
                self::sync_plugin_headers();
            }
        } finally {
            self::release_mutex($mutex_owner);
        }

        delete_option(self::SNAPSHOT_OPTION_PREFIX . $snapshot_id);
        self::prune_snapshot_index();

        return array(
            'restored' => count($snapshot['values']),
            'groups' => isset($snapshot['groups']) && is_array($snapshot['groups']) ? $snapshot['groups'] : array(),
        );
    }

    /**
     * Restore the main plugin option under the recovery lock when the site
     * carries a whitelabel settings password (same serialization the apply
     * path uses), so the password-protection filter cannot eat the write.
     *
     * @param array $value The snapshot's stored main-option value.
     */
    private static function restore_main_option_with_recovery_lock(array $value)
    {
        $stored_password = '';
        if (isset($value['whitelabel']['settings_password'])
            && is_string($value['whitelabel']['settings_password'])
            && $value['whitelabel']['settings_password'] !== '') {
            $stored_password = $value['whitelabel']['settings_password'];
        }
        if ($stored_password === '') {
            update_option(Metasync::option_name, $value);
            wp_cache_delete(Metasync::option_name, 'options');
            return;
        }

        if (!class_exists('Metasync_Admin_Ajax')) {
            require_once __DIR__ . '/class-metasync-admin-ajax.php';
        }
        if (!class_exists('Metasync_Settings_Registration')) {
            require_once __DIR__ . '/class-metasync-settings-registration.php';
        }
        $lock_owner = '';
        if (!Metasync_Admin_Ajax::instance()->acquire_recovery_lock($lock_owner)) {
            return; // recovery mid-write: leave the current value in place
        }
        try {
            Metasync_Settings_Registration::authorize_recovery_password_write(true);
            update_option(Metasync::option_name, $value);
        } finally {
            Metasync_Settings_Registration::authorize_recovery_password_write(false);
            Metasync_Admin_Ajax::instance()->release_recovery_lock($lock_owner);
        }
        wp_cache_delete(Metasync::option_name, 'options');
    }

    /**
     * List retained undo snapshots for the UI, pruning anything past the
     * retention window so the last import's snapshot cannot linger in
     * wp_options indefinitely (the apply-time prune only runs when another
     * import happens).
     *
     * @return array
     */
    public static function list_snapshots()
    {
        self::prune_snapshot_index();
        $index = get_option(self::SNAPSHOT_INDEX_OPTION, array());
        if (!is_array($index)) {
            return array();
        }
        $out = array();
        foreach ($index as $entry) {
            if (!is_array($entry) || empty($entry['id'])) {
                continue;
            }
            $out[] = array(
                'id' => $entry['id'],
                'created_at' => isset($entry['created_at']) ? (int) $entry['created_at'] : 0,
            );
        }
        return $out;
    }

    /**
     * Enforce snapshot retention (newest SNAPSHOT_KEEP, none older than
     * SNAPSHOT_TTL) and keep the index consistent with what still exists.
     */
    private static function prune_snapshot_index()
    {
        $index = get_option(self::SNAPSHOT_INDEX_OPTION, array());
        if (!is_array($index)) {
            return;
        }
        usort($index, static function ($a, $b) {
            return ((int) ($b['created_at'] ?? 0)) <=> ((int) ($a['created_at'] ?? 0));
        });
        $kept = array();
        $changed = false;
        foreach ($index as $i => $entry) {
            if (!is_array($entry) || empty($entry['id'])) {
                $changed = true;
                continue;
            }
            $expired = $i >= self::SNAPSHOT_KEEP
                || (time() - (int) ($entry['created_at'] ?? 0)) > self::SNAPSHOT_TTL
                || get_option(self::SNAPSHOT_OPTION_PREFIX . $entry['id'], null) === null;
            if ($expired) {
                delete_option(self::SNAPSHOT_OPTION_PREFIX . $entry['id']);
                $changed = true;
                continue;
            }
            $kept[] = $entry;
        }
        if ($changed) {
            update_option(self::SNAPSHOT_INDEX_OPTION, $kept, false);
        }
    }

    // ------------------------------------------------------------------
    // Transient + mutex helpers (UI flow)
    // ------------------------------------------------------------------

    /**
     * Store a validated import for the preview/apply hand-off (UI flow).
     *
     * @param array $validation decode_input() result.
     * @return string Preview id.
     */
    public static function store_preview(array $validation)
    {
        $id = wp_generate_password(12, false, false);
        $key = self::preview_key($id);
        set_transient($key, $validation, self::PREVIEW_TTL);
        return $id;
    }

    /**
     * Fetch a stored preview WITHOUT consuming it. The caller deletes it
     * (consume_preview) only after a successful apply, so a mutex-busy
     * rejection does not burn the 15-minute preview session.
     *
     * @param string $preview_id
     * @return array|WP_Error decode_input() result or error.
     */
    public static function get_preview($preview_id)
    {
        $preview_id = preg_replace('/[^a-z0-9]/i', '', (string) $preview_id);
        if (strlen($preview_id) < 8) {
            return new WP_Error('metasync_st_preview', 'The preview session could not be found. Parse the token again.');
        }
        $key = self::preview_key($preview_id);
        $validation = get_transient($key);
        if (!is_array($validation) || !isset($validation['payload'])) {
            return new WP_Error('metasync_st_preview', 'The preview session expired (15 minutes). Parse the token again.');
        }
        return $validation;
    }

    /**
     * Delete a stored preview after its successful apply (single use).
     *
     * @param string $preview_id
     */
    public static function consume_preview($preview_id)
    {
        $preview_id = preg_replace('/[^a-z0-9]/i', '', (string) $preview_id);
        if (strlen($preview_id) >= 8) {
            delete_transient(self::preview_key($preview_id));
        }
    }

    /**
     * Per-user, blog-scoped preview key.
     *
     * @param string $id
     * @return string
     */
    private static function preview_key($id)
    {
        return 'metasync_stp_' . get_current_blog_id() . '_' . get_current_user_id() . '_' . $id;
    }

    /**
     * Acquire the apply mutex (atomic via add_option). The value carries a
     * random owner token so release only deletes its own lock: a run that
     * outlives the stale window must not delete a lock another request
     * legitimately stole and re-acquired.
     *
     * @param string $owner Set to the caller's owner token.
     * @return bool
     */
    private static function acquire_mutex(&$owner = '')
    {
        $owner = wp_generate_password(16, false, false);
        $existing = get_option(self::MUTEX_OPTION, 0);
        if (is_string($existing) && strpos($existing, ':') !== false && (time() - self::mutex_created_at($existing)) < 60) {
            return false;
        }
        if ($existing) {
            delete_option(self::MUTEX_OPTION); // stale (or pre-owner format): steal it
        }
        return add_option(self::MUTEX_OPTION, $owner . ':' . time(), '', false);
    }

    /**
     * Release the apply mutex, but only when it is still ours.
     *
     * @param string $owner Owner token from acquire_mutex().
     */
    private static function release_mutex($owner = '')
    {
        $current = get_option(self::MUTEX_OPTION, '');
        if (!is_string($current) || $current === '') {
            return;
        }
        $current_owner = explode(':', $current, 2)[0];
        if ($owner === '' || $current_owner === $owner) {
            delete_option(self::MUTEX_OPTION);
        }
    }

    /**
     * Creation timestamp encoded in a mutex value.
     *
     * @param string $value
     * @return int
     */
    private static function mutex_created_at($value)
    {
        $parts = is_string($value) ? explode(':', $value, 2) : array(); // @phpstan-ignore-line -- defensive runtime guard (stale-class window during updates); phpstan analyses the current classes
        return isset($parts[1]) ? (int) $parts[1] : 0;
    }
}
