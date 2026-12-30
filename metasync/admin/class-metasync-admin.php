<?php
// If this file is called directly, abort.
if (!defined('ABSPATH')) {
	exit;
}


/**
 * The admin-specific functionality of the plugin.
 *
 * @link       https://searchatlas.com
 * @since      1.0.0
 *
 * @package    Metasync
 * @subpackage Metasync/admin
 */

/**
 * The admin-specific functionality of the plugin.
 *
 * Defines the plugin name, version, and two examples hooks for how to
 * enqueue the admin-specific stylesheet and JavaScript.
 *
 * @package    Metasync
 * @subpackage Metasync/admin
 * @author     Engineering Team <support@searchatlas.com>
 */
class Metasync_Admin
{
    
    // Section constants for settings
    const SECTION_FEATURES              = "features_settings";
    const SECTION_METASYNC              = "metasync_settings";
    const SECTION_SEARCHENGINE          = "searchengine_settings";
    const SECTION_LOCALSEO              = "local_seo";
    const SECTION_CODESNIPPETS          = "code_snippets";
    const SECTION_SITE_SETTINGS         = "site_settings";
    const SECTION_COMMON_SETTINGS       = "common_settings";
    const SECTION_COMMON_META_SETTINGS  = "common_meta_settings";
    const SECTION_SOCIAL_META           = "social_meta";
    const SECTION_SEO_CONTROLS          = "seo_controls";
    const SECTION_SEO_CONTROLS_ADVANCED = "seo_controls_advanced";
    const SECTION_SEO_CONTROLS_INSTANT_INDEX = "seo_controls_instant_index";
    const SECTION_PLUGIN_VISIBILITY     = "plugin_visibility_settings";
    const SECTION_LLMS_TXT              = "llms_txt_settings";

    /**
     * The ID of this plugin.
     *
     * @since    1.0.0
     * @access   private
     * @var      string    $plugin_name    The ID of this plugin.
     */
    private $plugin_name;

    /**
     * The version of this plugin.
     *
     * @since    1.0.0
     * @access   private
     * @var      string    $version    The current version of this plugin.
     */
    private $version;

    /**
     * Holds the values to be used in the fields callbacks
     */
    private $options;
    public $menu_title         = "Search Atlas"; // Default, overridden by get_effective_menu_title()
    public const page_title         = "MetaSync Settings";

    /**
     * Get effective menu title with whitelabel company name
     */
    public function get_effective_menu_title()
    {
        $whitelabel_company_name = Metasync::get_whitelabel_company_name();
        
        if ($whitelabel_company_name) {
            return $whitelabel_company_name . ' SEO';
        }
        
        // Use centralized method for getting effective plugin name
        return Metasync::get_effective_plugin_name();
    }
    public const option_group       = "metasync_group";
    public const option_key         = "metasync_options";
    public static $page_slug          = "searchatlas";
    /**
     * Get the effective dashboard domain
     * Returns whitelabel domain if set, otherwise returns default production domain
     * Uses centralized constant from main Metasync class
     */
    public static function get_effective_dashboard_domain()
    {
        // Delegate to main Metasync class for consistent domain resolution
        return Metasync::get_dashboard_domain();
    }
    
    /**
     * Static method to render header and navigation for external pages (like AI Agent)
     * This creates a minimal instance just for rendering
     */
    public static function render_standard_header_nav($page_title = null, $current_page = null) {
        Metasync_Admin_Navigation::instance()->render_standard_header_nav($page_title, $current_page);
    }
    
    /**
     * Static header render
     */
    public static function render_static_header($page_title = null) {
        Metasync_Admin_Navigation::instance()->render_static_header($page_title);
    }
    
    /**
     * Static navigation render
     */
    public static function render_static_navigation($current_page = null) {
        Metasync_Admin_Navigation::instance()->render_static_navigation($current_page);
    }

    /**
     * Get the Search Atlas dashboard URL with tracking parameters.
     *
     * Never carries a login token: a token in the URL signs the visitor in
     * as the account owner, exposing the whole account to anyone who can see
     * this link. Users sign in to the dashboard themselves.
     */
    public function get_dashboard_url()
    {
        // Get the effective dashboard domain (whitelabel or production)
        $dashboard_url = self::get_effective_dashboard_domain();

        // Add source tracking parameter
        $dashboard_url = rtrim($dashboard_url, '/') . '/?source=wordpress-plugin';
        
        // Add whitelabel identification if in whitelabel mode
        $whitelabel_company_name = Metasync::get_whitelabel_company_name();
        if ($whitelabel_company_name) {
            $dashboard_url .= '&whitelabel=' . urlencode($whitelabel_company_name);
        }
        
        return $dashboard_url;
    }



    private $database;
    private $db_redirection;
    public $db_heartbeat_errors;
    public $setup_wizard;


    /**
     * Initialize the class and set its properties.
     *
     * @since    1.0.0
     * @param      string    $plugin_name       The name of this plugin.
     * @param      string    $version    The version of this plugin.
     */

    public function __construct($plugin_name, $version, &$database, $db_redirection, $db_heartbeat_errors) // , $data_error_log_list
    {

        $this->plugin_name = $plugin_name;
        $this->version = $version;
        $this->database = $database;
        $this->db_redirection = $db_redirection;
        $this->db_heartbeat_errors = $db_heartbeat_errors;
        // $this->data_error_log_list = $data_error_log_list;

        // Initialize setup wizard
        $this->setup_wizard = new Metasync_Setup_Wizard($plugin_name, $version);

        // Wire up the extracted settings-fields singleton
        Metasync_Settings_Fields::instance()->set_admin_instance($this);
        
        // Get data first for menu configuration
        $data = Metasync::get_option('general');
        
        // Set menu title using the effective title (includes whitelabel company name if available)
        $this->menu_title = $this->get_effective_menu_title();      
        $raw_slug = isset($data['white_label_plugin_menu_slug']) ? $data['white_label_plugin_menu_slug'] : '';
        $clean_slug = sanitize_title($raw_slug);
        # Self-heal a legacy URL-shaped slug: persist the sanitized value so every
        # reader that builds admin links from the stored option gets a valid WP menu slug.
        if ($raw_slug !== '' && $clean_slug !== $raw_slug) {
            $options = Metasync::get_option();
            $options['general']['white_label_plugin_menu_slug'] = $clean_slug;
            Metasync::set_option($options);
        }
        self::$page_slug = $clean_slug === '' ? 'searchatlas' : $clean_slug;
       
        add_action('admin_menu', array($this, 'add_plugin_settings_page'));
        add_action('admin_menu', array($this, 'add_import_external_data_page'));
        add_action('admin_init', array($this, 'settings_page_init'));
        add_filter('all_plugins',  array($this,'metasync_plugin_white_label'));
        add_filter( 'plugin_row_meta',array($this,'metasync_view_detials_url'),10,3);
        add_action('admin_enqueue_scripts', array($this, 'enqueue_whitelabel_update_icon_script'));
        // Brand-neutral guidance inside this plugin's update row on the Plugins screen
        add_action('in_plugin_update_message-' . plugin_basename(dirname(__DIR__) . '/metasync.php'), array($this, 'render_update_row_guidance'), 10, 2);

        // Display transient error/success messages for redirections
        add_action('admin_notices', array($this, 'display_redirection_messages'));

        // Display CPU deferral notices when batch processing is deferred
        add_action('admin_notices', array($this, 'display_cpu_deferral_notice'));

        // Display LLMs.txt cross-plugin conflict notice
        add_action('admin_notices', array($this, 'display_llms_txt_conflict_notice'));

        // Invite administrators to share product feedback once per calendar month.
        add_action('admin_notices', array($this, 'display_feature_feedback_notice'));

        // Add custom column for HTML-converted pages
        add_filter('manage_posts_columns', array($this, 'add_html_converted_column'));
        add_filter('manage_pages_columns', array($this, 'add_html_converted_column'));
        add_action('manage_posts_custom_column', array($this, 'render_html_converted_column'), 10, 2);
        add_action('manage_pages_custom_column', array($this, 'render_html_converted_column'), 10, 2);

        // Add badge to page editor screen
        add_action('edit_form_after_title', array($this, 'add_editor_source_notice'));

        // Add badge to quick edit panel
        add_action('quick_edit_custom_box', array($this, 'add_quick_edit_source_display'), 10, 2);

        // Add dashboard widget
        add_action('wp_dashboard_setup', array($this, 'add_html_pages_dashboard_widget'));

        // Add Search Atlas status to WordPress admin bar (priority 999 to ensure plugin is fully loaded)
        // Always add the action - the method will check the setting internally
        add_action('admin_bar_menu', array($this, 'add_searchatlas_admin_bar_status'), 999);

        #add css into admin header for icon image

        add_action('admin_head', array($this,'metasync_admin_icon_style'));
        add_action('admin_head', array($this, 'metasync_fouc_prevention_style'));
        add_action('admin_head', array($this, 'suppress_notices_on_wizard_page'), 1);

        // Always add admin bar styles - the method will check the setting internally
        add_action('wp_head', array($this,'metasync_admin_bar_style')); // For frontend admin bar
        add_action('admin_head', array($this,'metasync_admin_bar_style')); // For backend admin bar
        // removing this as we don't need it anymore because we are using wp-ajax to implement the white label
       // add_action('update_option_metasync_options', array($this, 'check_and_redirect_slug'), 10, 3);

        // Sync plugin file headers whenever metasync_options is updated (covers AJAX save, Settings API, import)
        add_action('update_option_metasync_options', array($this, 'on_options_updated_sync_file_headers'), 10, 2);

        // Invalidate the admin bar status cache when settings change or the API key is rotated.
        add_action('update_option_metasync_options', array('Metasync_Admin_Navigation', 'invalidate_admin_bar_status_cache'), 10, 0);
        add_action('metasync_api_key_changed', array('Metasync_Admin_Navigation', 'invalidate_admin_bar_status_cache'), 10, 0);

        add_action('admin_init', array($this, 'initialize_cookie'));
        add_action('admin_init', array($this, 'maybe_redirect_to_wizard'));

        // The redirect must run on admin_menu, not admin_init: in current
        // WordPress the unregistered-page access check in wp-admin/includes/
        // menu.php fires from wp-admin/menu.php (required at admin.php:163),
        // which is BEFORE admin_init (admin.php:180). Hooked on admin_init the
        // redirect never ran — WP died with a 403 first for the removed slug.
        add_action('admin_menu', array($this, 'redirect_legacy_instant_indexing_page'));

        // Add admin_post hooks for form submissions (WordPress standard way - no output buffering needed)
        add_action('admin_post_metasync_clear_all_cache_plugins', array($this, 'handle_clear_all_cache_plugins'));
        add_action('admin_post_metasync_clear_otto_cache_all', array($this, 'handle_clear_otto_cache_all'));
        add_action('admin_post_metasync_clear_otto_cache_url', array($this, 'handle_clear_otto_cache_url'));
        add_action('admin_post_metasync_purge_hosting_cache', array($this, 'handle_purge_hosting_cache'));

        // Add AJAX for saving general settings
        add_action( 'wp_ajax_meta_sync_save_settings', array($this,'meta_sync_save_settings') );
        
        // Add AJAX for saving Indexation Control settings
        add_action( 'wp_ajax_meta_sync_save_seo_controls', array($this,'meta_sync_save_seo_controls') );

        // Add AJAX handler for saving Performance (CPU Load) settings
        add_action('wp_ajax_metasync_save_performance_settings', array($this, 'ajax_save_performance_settings'));

        // Add AJAX for saving execution settings
        add_action( 'wp_ajax_metasync_save_execution_settings', array($this, 'ajax_save_execution_settings') );

        // Add AJAX for saving the Headless Mode demo controls on the Advanced tab
        add_action( 'wp_ajax_metasync_save_headless_settings', array(Metasync_Settings_Registration::instance(), 'ajax_save_headless_settings') );

        // Add AJAX for saving hosting cache settings
        add_action( 'wp_ajax_metasync_save_hosting_cache_settings', array($this, 'ajax_save_hosting_cache_settings') );

        // Add AJAX for saving OTTO Cache TTL
        add_action('wp_ajax_metasync_save_otto_cache_ttl', array($this, 'ajax_save_otto_cache_ttl'));
        add_action( 'wp_ajax_metasync_save_object_cache_settings',  array($this, 'ajax_save_object_cache_settings') );

        // Add AJAX for saving edge cache / CDN settings
        // Add AJAX handler for Plugin Auth Token refresh
        add_action('wp_ajax_metasync_refresh_plugin_auth_token', array($this, 'refresh_plugin_auth_token'));
        
        // Add AJAX handler to get current Plugin Auth Token (for UI updates)
        add_action('wp_ajax_metasync_get_plugin_auth_token', array($this, 'get_plugin_auth_token'));
        
        // Add AJAX handler for creating redirects from 404 suggestions

        // Add AJAX handler for updating database structure
        add_action('wp_ajax_metasync_update_db_structure', array($this, 'ajax_update_db_structure'));

        // Add AJAX handlers for setup wizard
        add_action('wp_ajax_metasync_save_wizard_progress', array($this, 'ajax_save_wizard_progress'));
        add_action('wp_ajax_metasync_complete_wizard', array($this, 'ajax_complete_wizard'));

        // Add AJAX handlers for robots.txt
        add_action('wp_ajax_metasync_validate_robots', array($this, 'ajax_validate_robots'));
        add_action('wp_ajax_metasync_get_default_robots', array($this, 'ajax_get_default_robots'));
        add_action('wp_ajax_metasync_preview_robots_backup', array($this, 'ajax_preview_robots_backup'));
        add_action('wp_ajax_metasync_delete_robots_backup', array($this, 'ajax_delete_robots_backup'));
        add_action('wp_ajax_metasync_restore_robots_backup', array($this, 'ajax_restore_robots_backup'));
        add_action('wp_ajax_metasync_get_robots_backups', array($this, 'ajax_get_robots_backups'));
        
        // Add AJAX handlers for host blocking test
        add_action('wp_ajax_metasync_test_host_blocking_get', array($this, 'ajax_test_host_blocking_get'));
        add_action('wp_ajax_metasync_test_host_blocking_post', array($this, 'ajax_test_host_blocking_post'));

        // Add AJAX handlers for OTTO excluded URLs
        add_action('wp_ajax_metasync_otto_add_excluded_url', array($this, 'ajax_otto_add_excluded_url'));
        add_action('wp_ajax_metasync_otto_delete_excluded_url', array($this, 'ajax_otto_delete_excluded_url'));
        add_action('wp_ajax_metasync_burst_ping', array($this, 'ajax_burst_ping'));
        add_action('wp_ajax_metasync_otto_get_excluded_urls', array($this, 'ajax_otto_get_excluded_urls'));
        add_action('wp_ajax_metasync_otto_recheck_excluded_url', array($this, 'ajax_otto_recheck_excluded_url'));

        # Add AJAX handler for GA4 analytics tracking
        add_action('wp_ajax_metasync_track_one_click_activation', array($this, 'ajax_track_one_click_activation'));

        # Add AJAX handler for submitting issue reports
        add_action('wp_ajax_metasync_submit_issue_report', array($this, 'ajax_submit_issue_report'));

        # Add AJAX handlers for support token management

        # Add AJAX handler for theme switcher
        add_action('wp_ajax_metasync_save_theme', array($this, 'ajax_save_theme'));

        # Add AJAX handlers for Sync Log management
        add_action('wp_ajax_metasync_clear_sync_log',      array($this, 'ajax_clear_sync_log'));
        add_action('wp_ajax_metasync_rollback_mcp_change', array($this, 'ajax_rollback_mcp_change'));

        # Add AJAX handlers for MCP client keys (AI Agents page)
        add_action('wp_ajax_metasync_create_mcp_key', array($this, 'ajax_create_mcp_key'));
        add_action('wp_ajax_metasync_revoke_mcp_key', array($this, 'ajax_revoke_mcp_key'));
        add_action('wp_ajax_metasync_track_mcp_ui', array($this, 'ajax_track_mcp_ui'));

        # Add AJAX handler for external data import
        add_action('wp_ajax_metasync_import_external_data', array($this, 'ajax_import_external_data'));

        # Add AJAX handler for SEO metadata batch import
        add_action('wp_ajax_metasync_import_seo_metadata', array($this, 'ajax_import_seo_metadata'));

        # Add AJAX handler for password recovery
        add_action('wp_ajax_metasync_recover_password', array($this, 'ajax_recover_password'));

        # Add AJAX handler for resetting bot statistics
        add_action('wp_ajax_metasync_reset_bot_stats', array($this, 'ajax_reset_bot_stats'));

        # Add AJAX handlers for DB cleanup
        add_action('wp_ajax_metasync_run_db_cleanup', array($this, 'ajax_run_db_cleanup'));
        add_action('wp_ajax_metasync_save_db_cleanup_settings', array($this, 'ajax_save_db_cleanup_settings'));

        # Add admin-post handler for exporting whitelabel settings (file download)
        add_action('admin_post_metasync_export_whitelabel_settings', array($this, 'handle_export_whitelabel_settings'));

        # Settings Transfer (export/import between sites): AJAX + file download
        add_action('wp_ajax_metasync_settings_transfer_export', array($this, 'ajax_settings_transfer_export'));
        add_action('wp_ajax_metasync_settings_transfer_preview', array($this, 'ajax_settings_transfer_preview'));
        add_action('wp_ajax_metasync_settings_transfer_apply', array($this, 'ajax_settings_transfer_apply'));
        add_action('wp_ajax_metasync_settings_transfer_undo', array($this, 'ajax_settings_transfer_undo'));
        add_action('admin_post_metasync_export_settings_file', array($this, 'handle_export_settings_file'));

        # Media Optimization AJAX handlers
        add_action('wp_ajax_metasync_optimize_single_image', array($this, 'ajax_optimize_single_image'));
        add_action('wp_ajax_metasync_revert_single_image', array($this, 'ajax_revert_single_image'));
        add_action('wp_ajax_metasync_start_batch_optimize', array($this, 'ajax_start_batch_optimize'));
        add_action('wp_ajax_metasync_cancel_batch_optimize', array($this, 'ajax_cancel_batch_optimize'));
        add_action('wp_ajax_metasync_batch_progress', array($this, 'ajax_batch_progress'));
        add_action('wp_ajax_metasync_bulk_optimize_selected', array($this, 'ajax_bulk_optimize_selected'));
        add_action('wp_ajax_metasync_bulk_unoptimize_selected', array($this, 'ajax_bulk_unoptimize_selected'));
        add_action('wp_ajax_metasync_process_batch_tick', array($this, 'ajax_process_batch_tick'));
        add_action('wp_ajax_metasync_delete_orphaned_image', array($this, 'ajax_delete_orphaned_image'));
        add_action('metasync_media_batch_optimize_cron', array($this, 'handle_media_batch_cron'));

        # SEO Restore (Rollback) AJAX & Cron handlers
        add_action('wp_ajax_metasync_seo_restore_start', array($this, 'ajax_seo_restore_start'));
        add_action('wp_ajax_metasync_seo_restore_cancel', array($this, 'ajax_seo_restore_cancel'));
        add_action('wp_ajax_metasync_seo_restore_progress', array($this, 'ajax_seo_restore_progress'));
        add_action('wp_ajax_metasync_seo_restore_process_tick', array($this, 'ajax_seo_restore_process_tick'));
        add_action('metasync_seo_restore_cron', array($this, 'handle_seo_restore_cron'));

        # Add AJAX handlers for Google Instant Indexing
        add_action('wp_ajax_metasync_send_giapi', array($this, 'ajax_send_giapi'));

        # Add AJAX handlers for Bing Instant Indexing (IndexNow)
        add_action('wp_ajax_metasync_send_bing_indexnow', array($this, 'ajax_send_bing_indexnow'));

        # Add hooks for instant indexing post actions
        add_filter('post_row_actions', array($this, 'add_instant_indexing_post_actions'), 10, 2);
        add_filter('page_row_actions', array($this, 'add_instant_indexing_post_actions'), 10, 2);

        # Add hooks for auto-submission on post publish
        add_action('save_post', array($this, 'auto_submit_to_instant_indexing'), 10, 3);

        // Add REST API endpoint for ping
        add_action('rest_api_init', array($this, 'register_ping_rest_endpoint'));
        
        // Add heartbeat cron functionality
        add_filter('cron_schedules', array($this, 'add_heartbeat_cron_schedule'));
        add_action('metasync_heartbeat_cron_check', array($this, 'execute_heartbeat_cron_check'));
        add_action('metasync_burst_heartbeat', array($this, 'execute_burst_heartbeat'));
        add_action('metasync_announce_cron', array($this, 'execute_announce_cron'));
        
        // PR3: Transition to KEY_PENDING when API key is added or rotated
        add_action('metasync_heartbeat_state_key_pending', array($this, 'set_heartbeat_state_key_pending'));
        
        // Add transient cleanup cron functionality
        add_action('metasync_cleanup_transients', array($this, 'execute_transient_cleanup'));

        // Add DB cleanup cron functionality
        add_action('metasync_db_cleanup', array($this, 'execute_db_cleanup'));

        // Schedule heartbeat cron on plugin load (if not already scheduled)
        add_action('init', array($this, 'maybe_schedule_heartbeat_cron'));

        // Schedule transient cleanup cron on plugin load
        add_action('init', array($this, 'maybe_schedule_transient_cleanup_cron'));

        // Schedule DB cleanup cron on plugin load (only when enabled)
        add_action('init', array($this, 'maybe_schedule_db_cleanup_cron'));
        
        # Schedule hidden post manager cron on plugin load (runs every 7 days)
        add_action('init', array($this, 'maybe_schedule_hidden_post_check'));

        # Schedule OTTO 404 exclusion recheck (runs daily to recheck URLs excluded 7+ days ago)
        add_action('init', array($this, 'maybe_schedule_otto_recheck_404_cron'));

        # Schedule support token cleanup cron on plugin load (runs daily)

        // Listen for immediate heartbeat trigger requests from other parts of the plugin
        add_action('metasync_trigger_immediate_heartbeat', array($this, 'handle_immediate_heartbeat_trigger'));
        
        // Listen for cron scheduling requests (after Search Atlas connect authentication)
        add_action('metasync_ensure_heartbeat_cron_scheduled', array($this, 'maybe_schedule_heartbeat_cron'));
        
        // Action Scheduler configuration filters
        add_filter('action_scheduler_queue_runner_concurrent_batches', array($this, 'get_action_scheduler_batches'));
        add_filter('action_scheduler_retention_period', array($this, 'get_action_scheduler_retention_period'));
        
        // Note: Option change monitoring is now handled by the centralized API Key Monitor class
        // This provides more comprehensive and intelligent monitoring of API key changes
       
        
        #--------------------------
        #   we are disabling this code
        #   To prevent enabling debuging on every pluging Update
        #   This causes Issue #102 on gilab
        #--------------------------
        #
        # NOTE:
        # Do not delete this as we may need it in implementing universal logging

        # add_action('upgrader_process_complete', array($this,'metasync_plugin_updated_action'), 10, 2);

        # Hook into post category creation and update (AFTER they are saved)
        add_action('saved_term', array($this,'admin_crud_term'), 10, 3);

        # Hook into post category deletion (AFTER it is deleted)
       // add_action('pre_delete_term', array($this,'admin_delete_term'), 10, 2);
        # Using delete_category hook which fires AFTER category is fully deleted and provides correct data
        add_action('delete_category', array($this,'admin_delete_category'), 10, 1);

    }
    /*
        This function add css to wp admin header
    */
    public function metasync_admin_icon_style(){
        # Get Metasync Option

        $data= Metasync::get_option('general');

        # Get white label menu slug
        # Sanitize so a URL-shaped legacy value still yields a valid WP menu slug
        $menu_slug = empty($data['white_label_plugin_menu_slug']) ?  self::$page_slug : sanitize_title($data['white_label_plugin_menu_slug']);
        $menu_slug = $menu_slug === '' ? self::$page_slug : $menu_slug;
        
            ?>
            <style>
                #toplevel_page_<?php echo esc_attr(str_replace(' ', '-',$menu_slug)); ?> .wp-menu-image.dashicons-before img {
                    width: 36px;
                    height: 34px;
                    padding: 0!important;
                    object-fit: contain;
                    object-position: center;
                }
                #toplevel_page_<?php echo esc_attr(str_replace(' ', '-',$menu_slug)); ?> .wp-menu-image img {
                    width: 20px !important;
                }
            </style>
            <?php
    }

    public function metasync_fouc_prevention_style() {
        if ( ! isset( $_GET['page'] ) || strpos( sanitize_key(wp_unslash($_GET['page'])), self::$page_slug ) !== 0 ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check for an inline style
            return;
        }
        ?>
        <style>
            .metasync-dashboard-wrap { opacity: 0; transition: opacity 0.15s ease-in; }
            /*
             * WP prints admin notices at the top of #wpbody-content, then core's
             * common.js relocates them next to .wp-header-end inside our wrap on
             * DOM-ready. Keep them out of the flow until that move so they don't
             * flash above the dashboard header and shove the page down.
             * Once relocated they're no longer a direct child here, so this rule
             * stops matching and they fade in with the wrap. We mirror core's
             * relocation set exactly (.notice/.updated/.error, minus .inline and
             * .below-h2); .update-nag is left alone since core never moves it.
             */
            #wpbody-content > .notice:not(.inline):not(.below-h2),
            #wpbody-content > .updated:not(.inline):not(.below-h2),
            #wpbody-content > .error:not(.inline):not(.below-h2) { display: none !important; }
        </style>
        <?php
    }

    public function suppress_notices_on_wizard_page() {
        if ( ! isset( $_GET['page'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check to hide notices for this request
            return;
        }

        $page = sanitize_key(wp_unslash($_GET['page'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation values for a same-site redirect

        // Setup wizard: strip every notice for a fully focused, distraction-free screen.
        if ( strpos( $page, '-setup-wizard' ) !== false ) {
            remove_all_actions( 'admin_notices' );
            remove_all_actions( 'all_admin_notices' );
            return;
        }

        // Other Search Atlas plugin pages: strip third-party notices but keep our own.
        if ( strpos( $page, self::$page_slug ) === 0 ) {
            $this->remove_third_party_admin_notices();
        }
    }

    /**
     * Remove admin-notice callbacks that don't belong to this plugin.
     *
     * Third-party plugins (e.g. Rank Math, Yoast) register their banners on the
     * global admin_notices / all_admin_notices actions, which WordPress fires on
     * every admin screen — so their notices leak onto our settings pages. We walk
     * the registered callbacks and drop any whose code lives outside this plugin's
     * directory, leaving every one of our own notices intact.
     */
    private function remove_third_party_admin_notices() {
        global $wp_filter;

        foreach ( array( 'admin_notices', 'all_admin_notices' ) as $hook ) {
            if ( empty( $wp_filter[ $hook ] ) || ! ( $wp_filter[ $hook ] instanceof WP_Hook ) ) {
                continue;
            }

            // Collect first, then remove — avoids mutating the callbacks array mid-walk.
            $to_remove = array();
            foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
                foreach ( $callbacks as $callback ) {
                    if ( ! $this->is_own_admin_notice_callback( $callback['function'] ) ) {
                        $to_remove[] = array( $callback['function'], $priority );
                    }
                }
            }

            foreach ( $to_remove as $entry ) {
                remove_action( $hook, $entry[0], $entry[1] );
            }
        }
    }

    /**
     * Determine whether an admin-notice callback is defined by this plugin.
     *
     * Ownership is decided by where the callback's code physically lives, not by
     * class name — our notice owners use inconsistent prefixes (Metasync_Admin,
     * Google_Index_Admin, ConfigControllerMetaSync), and a white-label install can
     * rename the plugin folder. Resolving the declaring file and checking it sits
     * inside this plugin's directory is robust against all of that. If a callback
     * can't be introspected, we keep it rather than risk hiding a legitimate notice.
     *
     * @param string|array|Closure $function The registered callback.
     * @return bool True when the callback's code lives inside this plugin.
     */
    private function is_own_admin_notice_callback( $function ) {
        // Plugin root: this file lives in <plugin>/admin, so its parent is the root.
        $plugin_dir = wp_normalize_path( dirname( __DIR__ ) ) . '/';

        try {
            if ( is_array( $function ) && isset( $function[0], $function[1] ) ) {
                $class = is_object( $function[0] ) ? get_class( $function[0] ) : $function[0];
                $ref   = new ReflectionMethod( $class, $function[1] );
            } elseif ( $function instanceof Closure ) {
                $ref = new ReflectionFunction( $function );
            } elseif ( is_string( $function ) && strpos( $function, '::' ) !== false ) {
                list( $class, $method ) = explode( '::', $function, 2 );
                $ref                    = new ReflectionMethod( $class, $method );
            } elseif ( is_string( $function ) ) {
                $ref = new ReflectionFunction( $function );
            } else {
                return false;
            }
        } catch ( \Throwable $e ) {
            // Unintrospectable callback — keep it; never hide a notice we can't classify.
            return true;
        }

        $file = $ref->getFileName();
        if ( ! $file ) {
            // Internal/built-in callback (no source file) — not ours.
            return false;
        }

        return strpos( wp_normalize_path( $file ), $plugin_dir ) === 0;
    }

    #---------fixes issue : #95 ----------
    #This function is to redirect in case client changes slug on fresh install
    #It is called by the add_option hook
    

    public function metasync_plugin_updated_action($upgrader_object, $options){
        if ($options['action'] == 'update' && $options['type'] == 'plugin') {
            // List of plugins being updated
            $updated_plugins = $options['plugins'];
    
            // Loop through plugins and check if your plugin is updated
            if (in_array(plugin_basename(dirname(__DIR__) . '/metasync.php'), $updated_plugins, true)) {
                // Only set debug options if they don't already exist (first install/update)
                if (get_option('wp_debug_enabled') === false) {
                    update_option('wp_debug_enabled', 'true');
                }
                if (get_option('wp_debug_log_enabled') === false) {
                    update_option('wp_debug_log_enabled', 'true');
                }
                if (get_option('wp_debug_display_enabled') === false) {
                    update_option('wp_debug_display_enabled', 'false');
                }
            }
        }
    }
    
    public function initialize_cookie() {
        // Check if cookie is already set
        if (!isset($_COOKIE['metasync_previous_slug'])) {
            // Only set cookie if headers haven't been sent yet
            if (!headers_sent()) {
                $data = Metasync::get_option('general');
                // Retrieve the current slug
                $initial_slug = isset($data['white_label_plugin_menu_slug']) ? $data['white_label_plugin_menu_slug'] : self::$page_slug;
                // Set the cookie
                setcookie('metasync_previous_slug', $initial_slug, [
                    'expires'  => time() + 3600,
                    'path'     => COOKIEPATH,
                    'domain'   => COOKIE_DOMAIN,
                    'secure'   => is_ssl(),
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
            }
        }
    }

    /**
     * Redirect to setup wizard on first activation
     *
     * @since    1.0.0
     */
    public function maybe_redirect_to_wizard() {
        // Only redirect if wizard should be shown
        if (get_option('metasync_show_wizard') && !isset($_GET['page'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- isset() routing check for a redirect to a fixed admin URL
            // Don't redirect during AJAX, cron, or bulk activation
            if (wp_doing_ajax() || wp_doing_cron() || isset($_GET['activate-multi'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- isset() routing check for a redirect to a fixed admin URL
                return;
            }

            // Only redirect if user has access to the plugin
            if (!Metasync::current_user_has_plugin_access()) {
                return;
            }

            delete_option('metasync_show_wizard');
            wp_safe_redirect(admin_url('admin.php?page=' . self::$page_slug . '-setup-wizard'));
            exit;
        }
    }

    /**
     * Redirect the removed standalone Instant Indexing page to Indexation Control.
     *
     * The menu entry is gone, but bookmarks and external links can still target
     * the old URL. Resolve the current white-label slug rather than assuming
     * "searchatlas".
     *
     * Hooked on admin_menu (see its registration): the unregistered-page 403 in
     * wp-admin/includes/menu.php fires before admin_init, so any later hook
     * would be too late to redirect.
     */
    public function redirect_legacy_instant_indexing_page() {
        if (wp_doing_ajax() || wp_doing_cron() || !is_admin() || !isset($_GET['page'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation values for a same-site redirect
            return;
        }

        $page = sanitize_key(wp_unslash($_GET['page'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check to hide notices for this request
        $legacy_page = self::$page_slug . '-instant-index';
        if ($page !== $legacy_page || !Metasync::current_user_has_plugin_access()) {
            return;
        }

        // Indexation Control is registered only when access control keeps it
        // visible. Redirecting to it blindly would dead-end on an
        // unregistered slug (wp_die "Invalid plugin page") for users whose
        // white-label config hides that page — the exact configs where the
        // removed standalone page was the feature's only UI. The bare plugin
        // slug is the floor: its top-level callback resolves to the first
        // reachable page, so it is always a safe target.
        if (Metasync_Access_Control::user_can_access('hide_indexation_control')) {
            $target = admin_url('admin.php?page=' . self::$page_slug . '-seo-controls');
            $query = [];
            foreach (['tab', 'subtab'] as $key) {
                if (isset($_GET[$key])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation values for a same-site redirect
                    $query[$key] = sanitize_key(wp_unslash($_GET[$key])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation values for a same-site redirect
                }
            }
            if (!empty($query)) {
                $target = add_query_arg($query, $target);
            }
        } else {
            $target = admin_url('admin.php?page=' . self::$page_slug);
        }

        wp_safe_redirect($target);
        exit;
    }

    public function metasync_display_error_log() {
        Metasync_Debug_Manager::instance()->metasync_display_error_log($this);
    }

    public function metasync_update_wp_config() {
        Metasync_Debug_Manager::instance()->metasync_update_wp_config();
    }
    

    /**
     * Sync plugin file headers when metasync_options is updated.
     * This ensures whitelabel values are written to the plugin file header
     * so they persist even when the plugin is deactivated.
     *
     * @param mixed $old_value The old option value.
     * @param mixed $new_value The new option value.
     * @since 2.5.0
     */
    public function on_options_updated_sync_file_headers($old_value, $new_value)
    {
        Metasync_Debug_Manager::instance()->on_options_updated_sync_file_headers($old_value, $new_value);
    }

    public function check_and_redirect_slug($option, $old_value, $new_value) {
        // Ensure this hook is only triggered for your specific option group

        if (!isset($option['general'] ) && !isset($option['general']['white_label_plugin_menu_slug'])) {   
                 
            return;
        }    
    
        $new_slug = $new_value['general']['white_label_plugin_menu_slug'] ?? self::$page_slug;
        
        $old_slug = $old_value['general']['white_label_plugin_menu_slug'] ?? self::$page_slug;

        if ($new_slug !== $old_slug && $old_slug !=='' ){
            // Set a new cookie
            setcookie('metasync_previous_slug', $new_slug, [
                'expires'  => time() + 3600,
                'path'     => COOKIEPATH,
                'domain'   => COOKIE_DOMAIN,
                'secure'   => is_ssl(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            $_COOKIE['metasync_previous_slug'] = $new_slug;           
            // Redirect to the new slug
            $redirect_url = admin_url('admin.php?page=' . $old_slug);
            wp_safe_redirect($redirect_url);
            exit;
        }else{
            self::$page_slug = Metasync::get_option('general')['white_label_plugin_menu_slug']==""  ? "searchatlas":Metasync::get_option('general')['white_label_plugin_menu_slug'];
            $redirect_url = admin_url('admin.php?page=' .  self::$page_slug);

            #add redirection for when the old slug is not defined
            #this fixes the redirect issue #
            wp_safe_redirect($redirect_url);
            exit;
        }
    }
    public function metasync_view_detials_url( $plugin_meta, $plugin_file, $plugin_data ) {
        $plugin_uri = Metasync::get_option('general')['white_label_plugin_uri'] ?? '';
        $this_plugin = plugin_basename(dirname(__DIR__) . '/metasync.php');
        if ($this_plugin === $plugin_file && $plugin_uri !== '') {
            foreach ($plugin_meta as &$meta) {
                if (strpos($meta, 'open-plugin-details-modal') !== false) {
                    $meta = sprintf(
                        '<a href="%s" class="thickbox open-plugin-details-modal" aria-label="%s" data-title="%s">%s</a>',
                        add_query_arg('TB_iframe', 'true', $plugin_uri),
                        /* translators: %s: plugin name. */
                        esc_attr(sprintf(esc_html__('More information about %s', 'metasync'), $plugin_data['Name'])),
                        esc_attr($plugin_data['Name']),
                        esc_html__('View details', 'metasync')
                    );
                    break; // Exit loop after replacing the link
                }
            }
        }
        return $plugin_meta;
    }

    public function metasync_plugin_white_label($all_plugins) {
        $general = Metasync::get_option('general');
        if (!is_array($general)) {
            return $all_plugins;
        }

        $plugin_name = $general['white_label_plugin_name'] ?? '';
        $plugin_description = $general['white_label_plugin_description'] ?? '';
        $plugin_author = $general['white_label_plugin_author'] ?? '';
        $plugin_author_uri = $general['white_label_plugin_author_uri'] ?? '';
        $plugin_uri = $general['white_label_plugin_uri'] ?? '';

        // Dynamically resolve the plugin basename to handle renamed plugin folders
        $this_plugin = plugin_basename(dirname(__DIR__) . '/metasync.php');

        if (isset($all_plugins[$this_plugin])) {
            if ($plugin_name !== '') {
                $all_plugins[$this_plugin]['Name'] = $plugin_name;
                $all_plugins[$this_plugin]['Title'] = $plugin_name;
            }
            if ($plugin_description !== '') {
                $all_plugins[$this_plugin]['Description'] = $plugin_description;
            }
            if ($plugin_author !== '') {
                $all_plugins[$this_plugin]['Author'] = $plugin_author;
                $all_plugins[$this_plugin]['AuthorName'] = $plugin_author;
            }
            if ($plugin_author_uri !== '') {
                $all_plugins[$this_plugin]['AuthorURI'] = $plugin_author_uri;
            }
            if ($plugin_uri !== '') {
                $all_plugins[$this_plugin]['PluginURI'] = $plugin_uri;
            }
        }

        return $all_plugins;
    }

    /**
     * Show the whitelabel icon on /wp-admin/update-core.php (Dashboard → Updates)
     * instead of the SearchAtlas icon returned by the update API.
     *
     * Swaps the icon in the rendered row rather than editing the update_plugins
     * transient: WordPress.org hosted plugins must not modify update data.
     *
     * @param string $hook_suffix Current admin page hook suffix.
     */
    public function enqueue_whitelabel_update_icon_script($hook_suffix) {
        if ($hook_suffix !== 'update-core.php' || !current_user_can('update_plugins')) {
            return;
        }

        $general = Metasync::get_option('general');
        if (!is_array($general)) {
            return;
        }

        $icon_url = is_string($general['white_label_plugin_menu_icon'] ?? null)
            ? esc_url_raw($general['white_label_plugin_menu_icon'])
            : '';
        if ($icon_url === '') {
            return;
        }

        $this_plugin = plugin_basename(dirname(__DIR__) . '/metasync.php');

        $script = sprintf(
            'document.addEventListener("DOMContentLoaded",function(){' .
            'var box=document.querySelector(\'#update-plugins-table input[name="checked[]"][value="\'+%1$s+\'"]\');' .
            'var row=box?box.closest("tr"):null;' .
            'var img=row?row.querySelector(".plugin-title img"):null;' .
            'if(img){img.src=%2$s;img.removeAttribute("srcset");}});',
            wp_json_encode($this_plugin),
            wp_json_encode($icon_url)
        );

        wp_add_inline_script('updates', $script);
    }

    /**
     * Register the stylesheets for the admin area.
     *
     * @since    1.0.0
     */
    public function enqueue_styles()
    {
        $current_page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check to pick stylesheets

        if (strpos($current_page, self::$page_slug) === 0) {
            wp_enqueue_style(
                $this->plugin_name,
                plugin_dir_url(__FILE__) . 'css/metasync-admin.css',
                array(),
                $this->version,
                'all'
            );

            // Enqueue dashboard-style CSS for admin pages
            wp_enqueue_style(
                $this->plugin_name . '-dashboard',
                plugin_dir_url(__FILE__) . 'css/metasync-dashboard.css',
                array($this->plugin_name),
                $this->version,
                'all'
            );

            wp_enqueue_style(
                $this->plugin_name . '-settings-transfer',
                plugin_dir_url(__FILE__) . 'css/metasync-settings-transfer.css',
                array($this->plugin_name . '-dashboard'),
                $this->version,
                'all'
            );

            // Enqueue 3-column layout CSS
            wp_enqueue_style(
                $this->plugin_name . '-layout',
                plugin_dir_url(__FILE__) . 'css/metasync-layout.css',
                array($this->plugin_name . '-dashboard'),
                $this->version,
                'all'
            );
        }

        // Enqueue wizard CSS on all MetaSync pages because the reusable consent
        // card is also displayed inside General Settings.
        if (strpos($current_page, self::$page_slug) === 0 || (isset($_GET['page']) && strpos(sanitize_key(wp_unslash($_GET['page'])), '-setup-wizard') !== false)) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check to pick stylesheets
            wp_enqueue_style(
                $this->plugin_name . '-setup-wizard',
                plugin_dir_url(__FILE__) . 'css/metasync-setup-wizard.css',
                array($this->plugin_name . '-dashboard'),
                $this->version,
                'all'
            );
        }

        // Enqueue SEO Health CSS if on the SEO Health page
        if (isset($_GET['page']) && strpos(sanitize_key(wp_unslash($_GET['page'])), '-seo-health') !== false) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check to pick stylesheets
            wp_enqueue_style(
                $this->plugin_name . '-seo-health',
                plugin_dir_url(__FILE__) . 'css/metasync-seo-health.css',
                array($this->plugin_name . '-dashboard'),
                $this->version,
                'all'
            );
        }
    }

    /**
     * Register the JavaScript for the admin area.
     *
     * @since    1.0.0
     */
    public function enqueue_scripts()
    {
        // --- Phase 5 (#887): Extracted inline JS files ---
        $current_page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check to pick scripts
        $plugin_root_url = plugin_dir_url(dirname(__FILE__));
        $is_metasync_page = ($current_page === self::$page_slug || strpos($current_page, self::$page_slug) === 0);

        if ($is_metasync_page) {
            wp_enqueue_media();

            // Consumers bind on DOM ready or user interaction; localization and
            // attached inline scripts stay on this handle in the footer.
            wp_enqueue_script(
                $this->plugin_name,
                plugin_dir_url(__FILE__) . 'js/metasync-admin.js',
                array('jquery'),
                $this->version,
                true
            );

            // Enqueue dashboard-style JavaScript for enhanced interactions
            wp_enqueue_script(
                $this->plugin_name . '-dashboard',
                plugin_dir_url(__FILE__) . 'js/metasync-dashboard.js',
                array('jquery', $this->plugin_name),
                $this->version,
                true
            );

            # Enqueue theme switcher
            wp_enqueue_script(
                $this->plugin_name . '-theme-switcher',
                plugin_dir_url(__FILE__) . 'js/metasync-theme-switcher.js',
                array('jquery'),
                $this->version,
                true
            );

            // Settings Transfer (export/import between sites), Advanced tab.
            wp_enqueue_script(
                $this->plugin_name . '-settings-transfer',
                plugin_dir_url(__FILE__) . 'js/metasync-settings-transfer.js',
                array('jquery'),
                $this->version,
                true
            );
            wp_localize_script(
                $this->plugin_name . '-settings-transfer',
                'metasyncSettingsTransfer',
                array(
                    'ajaxUrl' => admin_url('admin-ajax.php'),
                    'fileExportUrl' => function_exists('wp_nonce_url')
                        ? wp_nonce_url(
                            admin_url('admin-post.php?action=metasync_export_settings_file'),
                            'metasync_export_settings_file'
                        )
                        : admin_url('admin-post.php?action=metasync_export_settings_file'),
                    'nonce' => wp_create_nonce('metasync_settings_transfer'),
                )
            );

            // Keeps core's admin-menu pinning in step with pages whose height
            // changes after load. Depends on 'common' so core has bound its
            // own handlers before this runs.
            wp_enqueue_script(
                $this->plugin_name . '-admin-menu-height',
                plugin_dir_url(__FILE__) . 'js/metasync-admin-menu-height.js',
                array('jquery', 'common'),
                $this->version,
                true
            );
        }

        $per_page_screens = [
            self::$page_slug . '-redirections',
            self::$page_slug . '-404-monitor',
            self::$page_slug . '-sync-log',
            self::$page_slug . '-media-optimization',
        ];

        if (in_array($current_page, $per_page_screens, true)) {
            // Results-per-page selectors use this external handler instead of
            // an inline event attribute so changing a page size always reloads
            // the current admin page.
            wp_enqueue_script(
                $this->plugin_name . '-per-page',
                plugin_dir_url(__FILE__) . 'js/metasync-per-page.js',
                array(),
                $this->version,
                true
            );
            // Selector navigation is a GET, so the per-page nonce rides along
            // as a query parameter and gates the user_meta persist in
            // Metasync_Per_Page_Helper::resolve().
            wp_localize_script(
                $this->plugin_name . '-per-page',
                'metasyncPerPage',
                array('nonces' => Metasync_Per_Page_Helper::page_nonces())
            );
        }

        // Dashboard iframe height (only on dashboard page)
        if ($current_page === self::$page_slug . '-dashboard' || $current_page === self::$page_slug) {
            wp_enqueue_script(
                $this->plugin_name . '-iframe',
                plugin_dir_url(__FILE__) . 'js/metasync-iframe.js',
                array(),
                $this->version,
                false // Load in head — needed before iframe renders
            );
        }

        // Settings page scripts (save btn, clear settings, bing key, access roles)
        if ($current_page === self::$page_slug) {
            wp_enqueue_script(
                $this->plugin_name . '-settings',
                plugin_dir_url(__FILE__) . 'js/metasync-settings.js',
                array('jquery'),
                $this->version,
                true
            );
        }

        // AI Agents (MCP) page scripts (key create/revoke, token reveal)
        if ($current_page === self::$page_slug . '-mcp-keys') {
            // Version by file mtime, not the plugin version: this page ships
            // fixes between releases and a static ?ver= would serve browsers
            // a stale script with the old behaviour after an update.
            $mcp_css_mtime = (string) filemtime(plugin_dir_path(__FILE__) . 'css/metasync-mcp-keys.css');
            $mcp_js_mtime  = (string) filemtime(plugin_dir_path(__FILE__) . 'js/metasync-mcp-keys.js');

            wp_enqueue_style(
                $this->plugin_name . '-mcp-keys',
                plugin_dir_url(__FILE__) . 'css/metasync-mcp-keys.css',
                array(),
                $mcp_css_mtime
            );
            wp_enqueue_script(
                $this->plugin_name . '-mcp-keys',
                plugin_dir_url(__FILE__) . 'js/metasync-mcp-keys.js',
                array('jquery'),
                $mcp_js_mtime,
                true
            );
            wp_localize_script(
                $this->plugin_name . '-mcp-keys',
                'metasyncMcpKeys',
                array(
                    'nonce'       => wp_create_nonce('metasync_mcp_keys'),
                    'mcp_url'     => esc_url_raw(rest_url('metasync/v1/mcp')),
                    // White-label aware and never empty: company mode uses the
                    // company name alone so a rebranded customer's client
                    // config never names the original product.
                    'server_name' => Metasync::get_mcp_server_slug(),
                )
            );
        }

        // Sitemap tabs (xml-sitemap page)
        if ($current_page === self::$page_slug . '-xml-sitemap') {
            wp_enqueue_style(
                $this->plugin_name . '-sitemap-tabs',
                plugin_dir_url(__FILE__) . 'css/metasync-sitemap-tabs.css',
                array($this->plugin_name . '-dashboard'),
                $this->version
            );
            wp_enqueue_script(
                $this->plugin_name . '-sitemap-tabs',
                plugin_dir_url(__FILE__) . 'js/metasync-sitemap-tabs.js',
                array('jquery'),
                $this->version,
                true
            );
            // Pass the active tab from server (handles POST redirect)
            $sitemap_active_tab = 'general';
            if (isset($_GET['tab']) && in_array($_GET['tab'], ['general', 'news', 'video'], true)) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, allow-listed tab selection for the UI
                $sitemap_active_tab = sanitize_text_field(wp_unslash($_GET['tab'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, allow-listed tab selection for the UI
            } elseif (isset($_POST['redirect_tab']) && in_array($_POST['redirect_tab'], ['general', 'news', 'video'], true)) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only, allow-listed tab selection for the UI
                $sitemap_active_tab = sanitize_text_field(wp_unslash($_POST['redirect_tab'])); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only, allow-listed tab selection for the UI
            }
            wp_localize_script($this->plugin_name . '-sitemap-tabs', 'metasyncSitemapTabs', [
                'activeTab' => $sitemap_active_tab,
            ]);
        }

        // Error logs — copy to clipboard
        if ($current_page === self::$page_slug) {
            wp_enqueue_script(
                $this->plugin_name . '-error-logs',
                $plugin_root_url . 'site-error-logs/js/metasync-error-logs.js',
                array(),
                $this->version,
                true
            );
        }

        // Access control UI
        if ($current_page === self::$page_slug) {
            wp_enqueue_script(
                $this->plugin_name . '-access-control',
                $plugin_root_url . 'includes/js/metasync-access-control.js',
                array(),
                $this->version,
                true
            );
        }

        // 404 monitor filter
        if ($current_page === self::$page_slug . '-redirections' || $current_page === self::$page_slug . '-404-monitor') {
            wp_enqueue_script(
                $this->plugin_name . '-404-monitor',
                $plugin_root_url . 'views/js/metasync-404-monitor.js',
                array(),
                $this->version,
                true
            );
        }

        // Redirections filter
        if ($current_page === self::$page_slug . '-redirections') {
            wp_enqueue_script(
                $this->plugin_name . '-redirections',
                $plugin_root_url . 'views/js/metasync-redirections.js',
                array(),
                $this->version,
                true
            );
            wp_localize_script($this->plugin_name . '-redirections', 'metasyncHealthCheck', array(
                'ajaxUrl'     => admin_url('admin-ajax.php'),
                'healthNonce' => wp_create_nonce('metasync_redirect_health_check'),
            ));
        }
        // --- Phase 5 Part B: Extracted inline JS with wp_localize_script ---

        // Navigation portal menus (top bar + settings inner page)
        $whitelabel_data = Metasync::get_option('whitelabel');
        if ($is_metasync_page) {
            wp_enqueue_script(
                $this->plugin_name . '-navigation',
                plugin_dir_url(__FILE__) . 'js/metasync-navigation.js',
                array(),
                $this->version,
                false // Load in head — global functions called from onclick attributes
            );
            wp_localize_script($this->plugin_name . '-navigation', 'metasyncNavData', array(
                'hideAdvanced' => !empty($whitelabel_data['hide_advanced']),
                'showGeneral'  => Metasync_Access_Control::user_can_access('hide_settings'),
                'pageSlug'     => self::$page_slug,
            ));
        }

        // Debug mode timer
        if ($current_page === self::$page_slug) {
            $debug_manager = Metasync_Debug_Mode_Manager::get_instance();
            $debug_status = $debug_manager->get_status();
            wp_enqueue_script(
                $this->plugin_name . '-debug-mode',
                plugin_dir_url(__FILE__) . 'js/metasync-debug-mode.js',
                array('jquery'),
                $this->version,
                true
            );
            wp_localize_script($this->plugin_name . '-debug-mode', 'metasyncDebugData', array(
                'enabled'       => !empty($debug_status['enabled']),
                'indefinite'    => !empty($debug_status['indefinite']),
                'timeRemaining' => isset($debug_status['time_remaining']) ? (int) $debug_status['time_remaining'] : 0,
                'statusUrl'     => rest_url('metasync/v1/debug-mode/status'),
                'restNonce'     => wp_create_nonce('wp_rest'),
            ));
        }

        // MetasyncConfig + admin bar sync
        if ($is_metasync_page) {
            wp_enqueue_script(
                $this->plugin_name . '-config',
                plugin_dir_url(__FILE__) . 'js/metasync-config.js',
                array('jquery'),
                $this->version,
                true
            );
            wp_localize_script($this->plugin_name . '-config', 'metasyncConfigData', array(
                'pluginName' => Metasync::get_effective_plugin_name(),
                'ottoName'   => Metasync::get_whitelabel_otto_name(),
            ));
        }

        // Whitelabel password (forgot password handler)
        if ($current_page === self::$page_slug) {
            wp_enqueue_script(
                $this->plugin_name . '-whitelabel',
                plugin_dir_url(__FILE__) . 'js/metasync-whitelabel.js',
                array('jquery'),
                $this->version,
                true
            );
            wp_localize_script($this->plugin_name . '-whitelabel', 'metasyncWhitelabelData', array(
                'recoverNonce' => wp_create_nonce('metasync_recover_password_nonce'),
            ));
        }

        // Whitelabel connect (validation modal + lock section + export)
        if ($current_page === self::$page_slug) {
            wp_enqueue_script(
                $this->plugin_name . '-connect',
                plugin_dir_url(__FILE__) . 'js/metasync-connect.js',
                array('jquery'),
                $this->version,
                true
            );
            wp_localize_script($this->plugin_name . '-connect', 'metasyncConnectData', array(
                'optionKey'        => self::option_key,
                'adminPostUrl'     => admin_url('admin-post.php'),
                'exportNonce'      => wp_create_nonce('metasync_export_whitelabel'),
                'ajaxUrl'          => admin_url('admin-ajax.php'),
                'logoutNonceField' => wp_nonce_field('whitelabel_logout_nonce', 'whitelabel_logout_nonce', true, false),
                // Only a one-way hash of the settings password exists at rest,
                // so the form field is never prefilled; the client-side
                // validations read this flag instead of the field's value.
                // String-aware so the literal password "0" counts as set.
                'hasSettingsPassword' => isset(Metasync::get_whitelabel_settings()['settings_password'])
                    && is_string(Metasync::get_whitelabel_settings()['settings_password'])
                    && Metasync::get_whitelabel_settings()['settings_password'] !== '',
            ));
        }

        // Host blocking test (settings + dashboard)
        if ($current_page === self::$page_slug || $current_page === self::$page_slug . '-dashboard') {
            wp_enqueue_script(
                $this->plugin_name . '-host-blocking',
                plugin_dir_url(__FILE__) . 'js/metasync-host-blocking.js',
                array('jquery'),
                $this->version,
                true
            );
            wp_localize_script($this->plugin_name . '-host-blocking', 'metasyncHostBlockingData', array(
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('metasync_nonce'),
            ));
        }

        // OTTO excluded URLs (lives on the Compatibility page)
        if ($current_page === self::$page_slug . '-compatibility') {
            wp_enqueue_script(
                $this->plugin_name . '-excluded-urls',
                plugin_dir_url(__FILE__) . 'js/metasync-excluded-urls.js',
                array('jquery'),
                $this->version,
                true
            );
            wp_localize_script($this->plugin_name . '-excluded-urls', 'metasyncExcludedUrlsData', array(
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce'   => wp_create_nonce('metasync_otto_excluded_urls'),
            ));
        }

        // Execution settings form
        if ($current_page === self::$page_slug) {
            $server_limits = $this->get_server_limits();
            wp_enqueue_script(
                $this->plugin_name . '-execution-settings',
                plugin_dir_url(__FILE__) . 'js/metasync-execution-settings.js',
                array('jquery'),
                $this->version,
                true
            );
            wp_localize_script($this->plugin_name . '-execution-settings', 'metasyncExecSettingsData', array(
                'serverMaxExecTime' => ($server_limits['max_execution_time_raw'] == -1) ? 'Infinity' : (int) $server_limits['max_execution_time_raw'],
                'serverMaxMemory'   => ($server_limits['memory_limit_raw'] == -1) ? 'Infinity' : (int) $server_limits['memory_limit_raw'],
                'canChangeMemory'   => !empty($server_limits['can_change_memory']),
            ));
        }

        // Quick edit badge (custom pages)
        global $pagenow;
        if ($pagenow === 'edit.php') {
            wp_enqueue_script(
                $this->plugin_name . '-quick-edit',
                plugin_dir_url(__FILE__) . 'js/metasync-quick-edit.js',
                array('jquery'),
                $this->version,
                true
            );
            wp_localize_script($this->plugin_name . '-quick-edit', 'metasyncQuickEditData', array(
                'standardPageLabel' => __('Standard page', 'metasync'),
            ));
        }

        // Report issue form
        if ($current_page === self::$page_slug . '-report-issue') {
            wp_enqueue_script(
                $this->plugin_name . '-report-issue',
                $plugin_root_url . 'views/js/metasync-report-issue.js',
                array('jquery'),
                $this->version,
                true
            );
        }

        // Bing console
        if ($current_page === self::$page_slug . '-bing-console') {
            wp_enqueue_script(
                $this->plugin_name . '-bing-console',
                $plugin_root_url . 'views/js/metasync-bing-console.js',
                array('jquery'),
                $this->version,
                true
            );
            wp_localize_script($this->plugin_name . '-bing-console', 'metasyncBingConsoleData', array(
                'nonce' => wp_create_nonce('metasync_nonce'),
            ));
        }

        // Add redirection form
        if ($current_page === self::$page_slug . '-redirections') {
            wp_enqueue_script(
                $this->plugin_name . '-add-redirection',
                $plugin_root_url . 'views/js/metasync-add-redirection.js',
                array(),
                $this->version,
                true
            );
        }

        // Import redirections
        if ($current_page === self::$page_slug . '-redirections') {
            wp_enqueue_script(
                $this->plugin_name . '-import-redirections',
                $plugin_root_url . 'views/js/metasync-import-redirections.js',
                array('jquery'),
                $this->version,
                true
            );
            wp_localize_script($this->plugin_name . '-import-redirections', 'metasyncImportRedirData', array(
                'nonce'       => wp_create_nonce('metasync_import_redirections'),
                'redirectUrl' => admin_url('admin.php?page=' . self::$page_slug . '-redirections'),
            ));
        }

        // Import external data (SEO metadata)
        if ($current_page === self::$page_slug . '-import-external') {
            wp_enqueue_script(
                $this->plugin_name . '-import-external-data',
                $plugin_root_url . 'views/js/metasync-import-external-data.js',
                array('jquery'),
                $this->version,
                true
            );
            wp_localize_script($this->plugin_name . '-import-external-data', 'metasyncImportData', array(
                'importNonce'    => wp_create_nonce('metasync_import_external_data'),
                'seoImportNonce' => wp_create_nonce('metasync_import_seo_metadata'),
            ));
        }

        // OTTO bot statistics
        if ($current_page === self::$page_slug . '-bot-statistics') {
            wp_enqueue_script(
                $this->plugin_name . '-bot-statistics',
                $plugin_root_url . 'views/js/metasync-bot-statistics.js',
                array('jquery'),
                $this->version,
                true
            );
            wp_localize_script($this->plugin_name . '-bot-statistics', 'metasyncBotStatsData', array(
                'resetNonce' => wp_create_nonce('metasync_reset_bot_stats'),
            ));
        }

        // OTTO debug page
        if ($current_page === self::$page_slug . '-otto-debug') {
            wp_enqueue_script(
                $this->plugin_name . '-otto-debug',
                plugin_dir_url(__FILE__) . 'js/metasync-otto-debug.js',
                array('jquery'),
                $this->version,
                true
            );
            wp_localize_script($this->plugin_name . '-otto-debug', 'metasyncOttoDebugData', array(
                'nonce' => wp_create_nonce('metasync_otto_debug'),
            ));
        }

        // --- End Phase 5 enqueues ---

        if ($is_metasync_page) {
            # Localize theme switcher script
            wp_localize_script(
                $this->plugin_name . '-theme-switcher',
                'metasyncThemeData',
                array(
                    'ajaxUrl' => admin_url('admin-ajax.php'),
                    'nonce' => wp_create_nonce('metasync_theme_nonce'),
                    'currentTheme' => get_option('metasync_theme', 'dark')
                )
            );

            // Get connection status for JavaScript
            $general_settings = Metasync::get_option('general');
            $searchatlas_api_key = isset($general_settings['searchatlas_api_key']) ? $general_settings['searchatlas_api_key'] : '';
            $otto_pixel_uuid = isset($general_settings['otto_pixel_uuid']) ? $general_settings['otto_pixel_uuid'] : '';

            // SECURITY FIX (CVE-2025-14386): Only generate Search Atlas connect nonce for administrators
            // Using strict capability check instead of plugin access roles
            $sa_connect_nonce = '';
            if (current_user_can('manage_options')) {
                $sa_connect_nonce = wp_create_nonce('metasync_sa_connect_nonce');
            }

            $heartbeat_state = $this->get_heartbeat_state();
            wp_localize_script( $this->plugin_name, 'metaSync', array(
                'ajax_url' => admin_url( 'admin-ajax.php' ),
                'admin_url'=>admin_url('admin.php'),
                'nonce' => wp_create_nonce('metasync_nonce'),
                'sa_connect_nonce' => $sa_connect_nonce,
                'reset_auth_nonce' => wp_create_nonce('metasync_reset_auth_nonce'),
                'burst_ping_nonce' => wp_create_nonce('metasync_burst_ping'),
                'clear_otto_cache_nonce' => wp_create_nonce('metasync_clear_otto_cache'),
                'heartbeat_state' => $heartbeat_state,
                'dashboard_domain' => self::get_effective_dashboard_domain(),
                'support_email' => Metasync::SUPPORT_EMAIL,
                'is_whitelabel' => Metasync::is_whitelabel_enabled(),
                'documentation_domain' => Metasync::DOCUMENTATION_DOMAIN,
                'debug_enabled' => WP_DEBUG || (defined('METASYNC_DEBUG') && constant('METASYNC_DEBUG')),
                'searchatlas_api_key' => !empty($searchatlas_api_key),
                'otto_pixel_uuid' => $otto_pixel_uuid,
                'is_connected' => (bool)$this->is_heartbeat_connected()
            ));

            // Ensure ajaxurl is available for admin pages (WordPress standard)
            // This creates a global ajaxurl variable for JavaScript
            wp_enqueue_script('wp-util');

            // Add inline script to ensure ajaxurl is defined
            $inline_script = "
            if (typeof ajaxurl === 'undefined') {
                var ajaxurl = '" . esc_js(admin_url('admin-ajax.php')) . "';
            }

            // Add Plugin Auth Token refresh functionality
            jQuery(document).ready(function($) {
                $('#refresh-plugin-auth-token').click(function() {
                    var button = $(this);
                    var originalText = button.text();

                    if (confirm('Are you sure you want to refresh the Plugin Auth Token? This will generate a new token, update the heartbeat API, and stop the current token from working immediately.')) {
                        // Disable button and show loading
                        button.prop('disabled', true).text('🔄 Refreshing...');

                        $.post(ajaxurl, {
                            action: 'metasync_refresh_plugin_auth_token',
                            nonce: '" . wp_create_nonce('metasync_refresh_plugin_auth_token') . "'
                        })
                        .done(function(response) {
                            if (response.success && response.data && response.data.masked_token) {
                                // Update the masked display immediately
                                $('#apikey').val(response.data.masked_token);

                                // Visual feedback with green border, then revert.
                                // .animate({borderColor}) is a no-op without
                                // jQuery Color, so the revert is a timeout.
                                $('#apikey').css('border', '2px solid #28a745');
                                setTimeout(function() {
                                    $('#apikey').css('border', '');
                                }, 2000);
                            } else {
                                alert('❌ Error refreshing token: ' + (response.data ? response.data.message : 'Unknown error'));
                            }
                        })
                        .fail(function() {
                            alert('❌ Network error while refreshing token');
                        })
                        .always(function() {
                            // Re-enable button
                            button.prop('disabled', false).text(originalText);
                        });
                    }
                });
            });
            ";
            wp_add_inline_script($this->plugin_name, $inline_script);
        }
        add_action('admin_notices', array($this, 'permalink_structure_dashboard_warning'));
        add_action('admin_notices', array($this, 'display_page_builder_notice'));
        // Display update warning banner if plugin update is available
        add_action('admin_notices', array($this, 'display_update_warning_banner'));
        // Enqueue wizard assets if on wizard page
        if (isset($_GET['page']) && strpos(sanitize_key(wp_unslash($_GET['page'])), '-setup-wizard') !== false) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check to pick scripts
            wp_enqueue_script(
                $this->plugin_name . '-setup-wizard',
                plugin_dir_url(__FILE__) . 'js/metasync-setup-wizard.js',
                array('jquery'),
                $this->version,
                true
            );

            wp_localize_script($this->plugin_name . '-setup-wizard', 'metasyncWizardData', array(
                'nonce' => wp_create_nonce('metasync_wizard'),
                'ssoNonce' => wp_create_nonce('metasync_sso_nonce'),
                'saConnectNonce' => wp_create_nonce('metasync_sa_connect_nonce'),
                'importNonce' => wp_create_nonce('metasync_import_external_data'),
                'dashboardUrl' => admin_url('admin.php?page=' . self::$page_slug . '-dashboard'),
                'currentStep' => 1,
                'totalSteps' => 6,
                'pluginName' => Metasync::get_effective_plugin_name()
            ));
        }

        wp_enqueue_script('heartbeat');
    }

    /**
     * Settings of HeartBeat API for admin area.
     *
     * The only thing the plugin rides the beat for is a periodic admin
     * telemetry ping (the `heartbeat-send` handler in admin/js/metasync-admin.js),
     * so it slows the beat down rather than speeding it up. Two contexts are
     * left on whatever core decided, because core leans on the beat there:
     *
     * - The front end, where the beat drives wp-auth-check — the "your session
     *   has expired, log in again" prompt.
     * - The editor screens, where each tick renews the post lock. A lock only
     *   lives for wp_check_post_lock_window() seconds (150 by default), so any
     *   interval longer than that drops the lock between beats and lets a
     *   second editor silently take over a post someone still has open.
     *
     * Core clamps this to 1-3600 seconds in wp-includes/js/heartbeat.js, so an
     * over-long interval is not corrected on our behalf.
     *
     * @param array $settings Heartbeat settings array.
     * @return array Heartbeat settings array.
     */
    function metasync_heartbeat_settings($settings)
    {
        if (!is_admin()) {
            return $settings;
        }

        # $pagenow is set in wp-includes/vars.php, long before this filter runs;
        # core's own wp_heartbeat_set_suspension() reads it exactly this way.
        global $pagenow;
        $lock_dependent_screens = array('post.php', 'post-new.php', 'customize.php');
        if (isset($pagenow) && in_array($pagenow, $lock_dependent_screens, true)) {
            return $settings;
        }

        # 60s matches heartbeat.js's own default and stays well inside the
        # 150s post-lock window, so nothing core does can fall through a gap.
        $settings['interval'] = 60;
        return $settings;
    }

    /**
     * Data or Response received from HeartBeat API for admin area.
     */
    function metasync_received_data($response, $data)
    {
        // if ($data['client'] == 'marco')

        $response['server'] = wp_json_encode($data);

        return $response;
    }

    /**
     * Add Import External Data page
     */
    public function add_import_external_data_page()
    {
        # Check if current user has plugin access based on role settings
        if (!$this->current_user_has_plugin_access()) {
            return; // Don't add this page for users without access
        }

        // Use 'read' capability since actual access is controlled by current_user_has_plugin_access() check above
        add_submenu_page(
            '', // Hidden from menu, linked from other pages
            'Import External Data',
            'Import External Data',
            'read',
            self::$page_slug . '-import-external',
            array($this, 'render_import_external_data_page')
        );
    }

    /**
     * Render Import External Data page
     */
    public function render_import_external_data_page()
    {
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-metasync-external-importer.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'views/metasync-import-external-data.php';
    }

    /**
     * AJAX handler for external data import
     */
    public function ajax_import_external_data()
    {
        Metasync_Admin_Ajax::instance()->ajax_import_external_data();
    }

    /**
     * AJAX handler for SEO metadata batch import
     * Supports batch processing with progress tracking
     */
    public function ajax_import_seo_metadata()
    {
        Metasync_Admin_Ajax::instance()->ajax_import_seo_metadata();
    }

    /**
     * Additional context validation for Search Atlas connect tokens.
     *
     * Validates site URL and optional IP/user-agent context for connect tokens
     * used during the Search Atlas API key + Otto UUID retrieval flow.
     * This does NOT create WordPress login sessions.
     */
    private function validate_searchatlas_context($token_data)
    {
        return Metasync_Connect_Manager::instance()->validate_searchatlas_context($token_data);
    }

    private function should_validate_ip()
    {
        return Metasync_Connect_Manager::instance()->should_validate_ip();
    }

    private function are_user_agents_incompatible($old_ua, $new_ua)
    {
        return Metasync_Connect_Manager::instance()->are_user_agents_incompatible($old_ua, $new_ua);
    }

    private function extract_browser_name($ua)
    {
        return Metasync_Connect_Manager::instance()->extract_browser_name($ua);
    }

    public function generate_searchatlas_wp_connect_token($regenerate = false)
    {
        return Metasync_Connect_Manager::instance()->generate_searchatlas_wp_connect_token($regenerate);
    }

    private function ensure_plugin_auth_token_exists()
    {
        Metasync_Connect_Manager::instance()->ensure_plugin_auth_token_exists();
    }

    public function generate_searchatlas_connect_url()
    {
        Metasync_Connect_Manager::instance()->generate_searchatlas_connect_url();
    }

    public function check_searchatlas_connect_status()
    {
        Metasync_Connect_Manager::instance()->check_searchatlas_connect_status();
    }

    public function record_connect_outcome()
    {
        Metasync_Connect_Manager::instance()->record_connect_outcome();
    }

    private function create_searchatlas_nonce_token()
    {
        return Metasync_Connect_Manager::instance()->create_searchatlas_nonce_token();
    }

    private function get_client_ip()
    {
        return Metasync_Connect_Manager::instance()->get_client_ip();
    }

    private function create_encrypted_searchatlas_token($metadata = array())
    {
        return Metasync_Connect_Manager::instance()->create_encrypted_searchatlas_token($metadata);
    }

    private function wp_encrypt_token($payload)
    {
        return Metasync_Connect_Manager::instance()->wp_encrypt_token($payload);
    }

    public function test_enhanced_searchatlas_tokens()
    {
        return Metasync_Connect_Manager::instance()->test_enhanced_searchatlas_tokens();
    }

    /**
     * Create Admin Dashboard Iframe Page
     * Embeds the Search Atlas dashboard directly in WordPress admin
     */
    public function create_admin_dashboard_iframe()
    {
        Metasync_Admin_Pages::get_instance($this)->create_admin_dashboard_iframe();
    }

    /**
     * Render OTTO cache management interface
     */
    public function render_otto_cache_management()
    {
        // Check if OTTO transient cache class exists
        if (!class_exists('Metasync_Otto_Transient_Cache')) {
            echo '<div class="notice notice-error inline"><p>';
            echo '❌ <strong>Error:</strong> Transient Cache class not found.';
            echo '</p></div>';
            return;
        }
        
        // Get cache count
        $cache_count = Metasync_Otto_Transient_Cache::get_cache_count();
        
        ?>
        <!-- OTTO Cache TTL Setting -->
        <div style="margin-bottom: 30px; padding-top: 20px;">
            <h4 style="margin-top: 0; color: var(--dashboard-text-primary);"><?php echo esc_html(Metasync::get_whitelabel_otto_name()); ?> Cache TTL</h4>
            <p style="margin-bottom: 15px; color: var(--dashboard-text-secondary);">
                Configure how long <?php echo esc_html(Metasync::get_whitelabel_otto_name()); ?> API suggestions are cached before a fresh API call. The stale fallback expires after 12 hours.
            </p>

            <div style="background: rgba(255,255,255,0.02); border: 1px solid var(--dashboard-border); border-radius: 8px; padding: 20px; margin-bottom: 20px;">
                <div style="display: flex; align-items: center; gap: 10px; margin-bottom: 12px;">
                    <label for="metasync-otto-cache-ttl" style="color: var(--dashboard-text-primary); font-weight: 500;">
                        Cache TTL (minutes):
                    </label>
                    <?php Metasync::render_tooltip_icon('otto_cache_ttl', 'How many minutes OTTO reuses its last SEO suggestions before fetching fresh ones. 30 is fine for most sites.'); ?>
                    <input type="number"
                           id="metasync-otto-cache-ttl"
                           value="<?php echo esc_attr($this->get_otto_cache_ttl_minutes()); ?>"
                           min="30"
                           max="1440"
                           step="1"
                           style="width: 100px; padding: 8px; border: 1px solid var(--dashboard-border); border-radius: 6px; background: var(--dashboard-card-bg, rgba(255,255,255,0.05)); color: var(--dashboard-text-primary);" />
                    <span style="color: var(--dashboard-text-secondary); font-size: 13px;">min 30 · max 1440</span>
                </div>

                <div style="display: flex; align-items: center; gap: 12px;">
                    <button type="button"
                            id="metasync-otto-ttl-save-btn"
                            class="metasync-btn-primary"
                            style="background: var(--dashboard-gradient-primary); color: #ffffff; border: none; padding: 9px 18px; border-radius: 8px; font-weight: 500; cursor: pointer; transition: all 0.3s ease;"
                            onmouseover="this.style.transform='translateY(-1px)';"
                            onmouseout="this.style.transform='translateY(0)';">
                        Save TTL
                    </button>
                    <span id="metasync-otto-ttl-save-msg" style="display: none; font-size: 13px;"></span>
                </div>

                <input type="hidden" id="metasync-otto-ttl-nonce" value="<?php echo esc_attr(wp_create_nonce('metasync_otto_cache_ttl_nonce')); ?>" />
            </div>
        </div>

        <!-- Cache Plugin Management -->
        <div style="margin-bottom: 30px;">
            <h4 style="margin-top: 0; color: var(--dashboard-text-primary);">Clear All Cache Plugins</h4>
            <p style="margin-bottom: 15px; color: var(--dashboard-text-secondary);">Clear all cache plugins to ensure changes are visible immediately.</p>

            <?php
            // Display active cache plugins
            if (class_exists('Metasync_Cache_Purge')) {
                try {
                    $cache_purge = Metasync_Cache_Purge::get_instance();
                    $active_cache_plugins = $cache_purge->get_active_cache_plugins();

                    if (!empty($active_cache_plugins)) {
                        echo '<p style="color: var(--dashboard-text-primary);"><strong>Active Cache Plugins Detected:</strong></p>';
                        echo '<ul style="margin-bottom: 15px; color: var(--dashboard-text-primary);">';
                        foreach ($active_cache_plugins as $plugin_name) {
                            echo '<li>✅ ' . esc_html($plugin_name) . '</li>';
                        }
                        echo '</ul>';
                    } else {
                        echo '<p style="color: var(--dashboard-text-secondary);">ℹ️ No cache plugins detected.</p>';
                    }
                } catch (Exception $e) {
                    error_log('MetaSync Cache Status Error: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
                    echo '<p style="color: var(--dashboard-error);">⚠️ An error occurred while retrieving cache plugin status.</p>';
                }
            } else {
                echo '<p style="color: var(--dashboard-error);">⚠️ Cache Purge class not loaded.</p>';
            }
            ?>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top: 15px;">
                <input type="hidden" name="action" value="metasync_clear_all_cache_plugins" />
                <?php wp_nonce_field('metasync_clear_cache_nonce', 'clear_cache_nonce'); ?>
                <button type="submit" class="metasync-btn-primary" style="background: var(--dashboard-gradient-primary); color: #ffffff; border: none; padding: 10px 20px; border-radius: 8px; font-weight: 500; cursor: pointer; transition: all 0.3s ease; box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1); display: inline-block; width: auto; min-width: 240px; max-width: fit-content;" onmouseover="this.style.transform='translateY(-2px)'; this.style.boxShadow='0 4px 8px rgba(0, 0, 0, 0.15)';" onmouseout="this.style.transform='translateY(0)'; this.style.boxShadow='0 2px 4px rgba(0, 0, 0, 0.1)';">
                    <span class="dashicons dashicons-controls-repeat"></span> Clear All Cache Plugins
                </button>
                <p class="description" style="margin-top: 10px; color: var(--dashboard-text-secondary);">This will clear cache from WP Rocket, LiteSpeed, W3 Total Cache, and all other detected cache plugins.</p>
            </form>

            <?php
            // Display success/error messages
            if (isset($_GET['cache_cleared']) && $_GET['cache_cleared'] == '1') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result notice after a nonce-checked purge
                $cleared = isset($_GET['cleared']) ? intval($_GET['cleared']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result notice after a nonce-checked purge
                $failed = isset($_GET['failed']) ? intval($_GET['failed']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result notice after a nonce-checked purge
                $plugins = isset($_GET['plugins']) ? sanitize_text_field(wp_unslash($_GET['plugins'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result notice after a nonce-checked purge

                if ($cleared > 0) {
                    echo '<div class="notice notice-success inline" style="margin-top: 15px;"><p>';
                    echo '✅ <strong>Success!</strong> Cleared cache for ' . intval( $cleared ) . ' plugin(s)';
                    if ($plugins) {
                        echo ': ' . esc_html($plugins);
                    }
                    echo '</p></div>';
                } else {
                    echo '<div class="notice notice-info inline" style="margin-top: 15px;"><p>';
                    echo 'ℹ️ No cache plugins found to clear. WordPress object cache was cleared.';
                    echo '</p></div>';
                }

                if ($failed > 0) {
                    echo '<div class="notice notice-warning inline" style="margin-top: 15px;"><p>';
                    echo '⚠️ Failed to clear ' . intval( $failed ) . ' plugin(s).';
                    echo '</p></div>';
                }
            }

            if (isset($_GET['cache_error']) && $_GET['cache_error'] == '1') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result notice after a nonce-checked purge
                $message = isset($_GET['message']) ? urldecode(sanitize_text_field(wp_unslash($_GET['message']))) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result notice after a nonce-checked purge
                if (empty($message)) {
                    $message = 'An unknown error occurred while clearing cache. Please check error logs for details.';
                }
                echo '<div class="notice notice-error inline" style="margin-top: 15px;"><p>';
                echo '❌ <strong>Error clearing cache:</strong> ' . esc_html($message);
                echo '</p></div>';
            }
            ?>
        </div>

        <!-- Hosting Cache Integration -->
        <?php
        $hosting_settings  = $this->get_hosting_cache_settings();
        $wpe_detected      = class_exists('WpeCommon');
        $kinsta_detected   = class_exists('KinstaCache');
        ?>
        <div style="margin-bottom: 30px;">
            <h4 style="margin-top: 0; color: var(--dashboard-text-primary);">Hosting Cache Integration</h4>
            <p style="margin-bottom: 15px; color: var(--dashboard-text-secondary);">
                Use your hosting provider's native API to purge the <strong>entire site cache</strong> in one click.
                These options are independent of cache plugins and target the server-level cache layer.
            </p>

            <!-- Detection status badges -->
            <div style="display: flex; gap: 12px; flex-wrap: wrap; margin-bottom: 20px;">
                <span style="display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 6px; font-size: 13px; font-weight: 500;
                      background: <?php echo $wpe_detected ? 'rgba(34,197,94,0.12)' : 'rgba(156,163,175,0.12)'; ?>;
                      color: <?php echo $wpe_detected ? '#22c55e' : 'var(--dashboard-text-secondary)'; ?>;
                      border: 1px solid <?php echo $wpe_detected ? 'rgba(34,197,94,0.3)' : 'rgba(156,163,175,0.3)'; ?>;">
                    <?php echo $wpe_detected ? '✅' : '⬜'; ?> WP Engine <?php echo $wpe_detected ? '(detected)' : '(not detected)'; ?>
                </span>
                <span style="display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 6px; font-size: 13px; font-weight: 500;
                      background: <?php echo $kinsta_detected ? 'rgba(34,197,94,0.12)' : 'rgba(156,163,175,0.12)'; ?>;
                      color: <?php echo $kinsta_detected ? '#22c55e' : 'var(--dashboard-text-secondary)'; ?>;
                      border: 1px solid <?php echo $kinsta_detected ? 'rgba(34,197,94,0.3)' : 'rgba(156,163,175,0.3)'; ?>;">
                    <?php echo $kinsta_detected ? '✅' : '⬜'; ?> Kinsta <?php echo $kinsta_detected ? '(detected)' : '(not detected)'; ?>
                </span>
            </div>

            <!-- Settings toggles -->
            <div style="background: rgba(255,255,255,0.02); border: 1px solid var(--dashboard-border); border-radius: 8px; padding: 20px; margin-bottom: 20px;">
                <h5 style="margin: 0 0 14px 0; color: var(--dashboard-text-primary);">Enable Native Cache Purge</h5>

                <label style="display: flex; align-items: center; gap: 10px; margin-bottom: 12px; cursor: pointer;">
                    <input type="checkbox"
                           id="metasync-hc-wpengine"
                           <?php checked(true, !empty($hosting_settings['wpengine_enabled'])); ?>
                           <?php echo !$wpe_detected ? 'disabled' : ''; ?>
                           style="width: 16px; height: 16px; cursor: <?php echo $wpe_detected ? 'pointer' : 'not-allowed'; ?>;" />
                    <span style="color: var(--dashboard-text-primary); font-weight: 500;">WP Engine</span>
                    <?php Metasync::render_tooltip_icon('hosting_cache_wpengine', 'If hosted on WP Engine, turn on so OTTO clears the host\'s built-in cache when it updates a page.'); ?>
                    <span style="color: var(--dashboard-text-secondary); font-size: 12px;">— purges Varnish + Memcached</span>
                </label>

                <label style="display: flex; align-items: center; gap: 10px; margin-bottom: 16px; cursor: pointer;">
                    <input type="checkbox"
                           id="metasync-hc-kinsta"
                           <?php checked(true, !empty($hosting_settings['kinsta_enabled'])); ?>
                           <?php echo !$kinsta_detected ? 'disabled' : ''; ?>
                           style="width: 16px; height: 16px; cursor: <?php echo $kinsta_detected ? 'pointer' : 'not-allowed'; ?>;" />
                    <span style="color: var(--dashboard-text-primary); font-weight: 500;">Kinsta</span>
                    <?php Metasync::render_tooltip_icon('hosting_cache_kinsta', 'If hosted on Kinsta, turn on so OTTO clears Kinsta\'s server cache automatically.'); ?>
                    <span style="color: var(--dashboard-text-secondary); font-size: 12px;">— purges full-page cache (kinsta_cache_purge_full)</span>
                </label>

                <div style="display: flex; align-items: center; gap: 12px;">
                    <button type="button"
                            id="metasync-hc-save-btn"
                            class="metasync-btn-primary"
                            style="background: var(--dashboard-gradient-primary); color: #ffffff; border: none; padding: 9px 18px; border-radius: 8px; font-weight: 500; cursor: pointer; transition: all 0.3s ease;"
                            onmouseover="this.style.transform='translateY(-1px)';"
                            onmouseout="this.style.transform='translateY(0)';">
                        Save Settings
                    </button>
                    <span id="metasync-hc-save-msg" style="display: none; font-size: 13px;"></span>
                </div>

                <input type="hidden" id="metasync-hc-nonce" value="<?php echo esc_attr(wp_create_nonce('metasync_hosting_cache_nonce')); ?>" />
            </div>

            <!-- Purge button -->
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="metasync_purge_hosting_cache" />
                <?php wp_nonce_field('metasync_hosting_cache_purge_nonce', 'hosting_cache_purge_nonce'); ?>
                <button type="submit"
                        class="metasync-btn-primary"
                        style="background: var(--dashboard-gradient-primary); color: #ffffff; border: none; padding: 10px 20px; border-radius: 8px; font-weight: 500; cursor: pointer; transition: all 0.3s ease; box-shadow: 0 2px 4px rgba(0,0,0,0.1); display: inline-block; min-width: 240px; max-width: fit-content;"
                        onmouseover="this.style.transform='translateY(-2px)'; this.style.boxShadow='0 4px 8px rgba(0,0,0,0.15)';"
                        onmouseout="this.style.transform='translateY(0)'; this.style.boxShadow='0 2px 4px rgba(0,0,0,0.1)';">
                    <span class="dashicons dashicons-update" style="margin-top:3px;font-size:15px;width:15px;height:15px;"></span> Purge Entire Hosting Cache
                </button>
                <p class="description" style="margin-top: 10px; color: var(--dashboard-text-secondary);">
                    Triggers a full-site cache purge using the native WP Engine and/or Kinsta APIs (based on toggles above).
                </p>
            </form>

            <?php
            // Hosting cache result messages
            if (isset($_GET['hosting_cache_cleared']) && $_GET['hosting_cache_cleared'] == '1') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result notice after a nonce-checked purge
                // phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value is unslashed and sanitized on the following assignments.
                $hc_cleared      = isset($_GET['hc_cleared'])      ? sanitize_text_field(urldecode(wp_unslash($_GET['hc_cleared'])))      : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result notice after a nonce-checked purge
                $hc_failed       = isset($_GET['hc_failed'])       ? sanitize_text_field(urldecode(wp_unslash($_GET['hc_failed'])))       : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result notice after a nonce-checked purge
                $hc_not_detected = isset($_GET['hc_not_detected']) ? sanitize_text_field(urldecode(wp_unslash($_GET['hc_not_detected']))) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result notice after a nonce-checked purge

                if ($hc_cleared) {
                    echo '<div class="notice notice-success inline" style="margin-top: 15px;"><p>';
                    echo '✅ <strong>Success!</strong> Purged hosting cache on: ' . esc_html($hc_cleared);
                    echo '</p></div>';
                }
                if ($hc_failed) {
                    echo '<div class="notice notice-error inline" style="margin-top: 10px;"><p>';
                    echo '❌ <strong>Failed</strong> to purge: ' . esc_html($hc_failed);
                    echo '</p></div>';
                }
                if ($hc_not_detected && !$hc_cleared && !$hc_failed) {
                    echo '<div class="notice notice-info inline" style="margin-top: 10px;"><p>';
                    echo 'ℹ️ No enabled hosting providers were detected on this server (' . esc_html($hc_not_detected) . ').';
                    echo '</p></div>';
                }
                // phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            }
            ?>

            <script>
            jQuery(document).ready(function($) {
                $('#metasync-hc-save-btn').on('click', function() {
                    var $btn = $(this);
                    var $msg = $('#metasync-hc-save-msg');

                    $btn.prop('disabled', true).text('Saving…');

                    $.ajax({
                        url: ajaxurl,
                        type: 'POST',
                        data: {
                            action:            'metasync_save_hosting_cache_settings',
                            hosting_cache_nonce: $('#metasync-hc-nonce').val(),
                            wpengine_enabled:  $('#metasync-hc-wpengine').is(':checked') ? '1' : '0',
                            kinsta_enabled:    $('#metasync-hc-kinsta').is(':checked')   ? '1' : '0',
                        },
                        success: function(response) {
                            if (response.success) {
                                $msg.text('✅ Saved').css('color', '#22c55e').show();
                            } else {
                                $msg.text('❌ ' + (response.data.message || 'Save failed')).css('color', '#ef4444').show();
                            }
                        },
                        error: function() {
                            $msg.text('❌ Request failed').css('color', '#ef4444').show();
                        },
                        complete: function() {
                            $btn.prop('disabled', false).text('💾 Save Settings');
                            setTimeout(function() { $msg.fadeOut(); }, 4000);
                        }
                    });
                });

                // OTTO Cache TTL save
                $('#metasync-otto-ttl-save-btn').on('click', function() {
                    var $btn = $(this);
                    var $msg = $('#metasync-otto-ttl-save-msg');
                    var ttl = parseInt($('#metasync-otto-cache-ttl').val(), 10);

                    if (isNaN(ttl) || ttl < 30 || ttl > 1440) {
                        $msg.text('❌ TTL must be between 30 and 1440 minutes.').css('color', '#ef4444').show();
                        return;
                    }

                    $btn.prop('disabled', true).text('Saving…');

                    $.ajax({
                        url: ajaxurl,
                        type: 'POST',
                        data: {
                            action: 'metasync_save_otto_cache_ttl',
                            otto_cache_ttl_nonce: $('#metasync-otto-ttl-nonce').val(),
                            otto_cache_ttl: ttl,
                        },
                        success: function(response) {
                            if (response.success) {
                                $msg.text('✅ Saved').css('color', '#22c55e').show();
                            } else {
                                $msg.text('❌ ' + (response.data && response.data.message ? response.data.message : 'Save failed')).css('color', '#ef4444').show();
                            }
                        },
                        error: function() {
                            $msg.text('❌ Request failed').css('color', '#ef4444').show();
                        },
                        complete: function() {
                            $btn.prop('disabled', false).text('Save TTL');
                            setTimeout(function() { $msg.fadeOut(); }, 4000);
                        }
                    });
                });
            });
            </script>
        </div>

        <!-- Object Cache Behaviour -->
        <?php $targeted_cache_enabled = get_option('metasync_targeted_object_cache', '1'); ?>
        <div style="margin-bottom: 30px;">
            <h4 style="margin-top: 0; color: var(--dashboard-text-primary);">Object Cache Behaviour</h4>
            <p style="margin-bottom: 15px; color: var(--dashboard-text-secondary);">
                Controls how the WordPress object cache (Redis/Memcached) is cleared when <?php echo esc_html(Metasync::get_whitelabel_otto_name()); ?> updates pages.
            </p>

            <div style="background: rgba(255,255,255,0.02); border: 1px solid var(--dashboard-border); border-radius: 8px; padding: 20px; margin-bottom: 20px;">
                <label style="display: flex; align-items: flex-start; gap: 10px; cursor: pointer;">
                    <input type="checkbox"
                           id="metasync-targeted-object-cache"
                           <?php checked('1', $targeted_cache_enabled); ?>
                           style="width: 16px; height: 16px; cursor: pointer; margin-top: 2px; flex-shrink: 0;" />
                    <span>
                        <span style="color: var(--dashboard-text-primary); font-weight: 500; display: block; margin-bottom: 4px;">Targeted Object Cache Purge<?php Metasync::render_tooltip_icon('targeted_object_cache_purge', 'Leave this on. Refreshes only the pages OTTO changed instead of wiping your whole site\'s memory cache — safer/faster on large sites.'); ?></span>
                        <span style="color: var(--dashboard-text-secondary); font-size: 12px;">
                            When enabled, only the updated posts are evicted from the object cache (recommended for large sites).
                            When disabled, a full <code>wp_cache_flush()</code> is used instead.
                        </span>
                    </span>
                </label>

                <div style="display: flex; align-items: center; gap: 12px; margin-top: 16px;">
                    <button type="button"
                            id="metasync-toc-save-btn"
                            class="metasync-btn-primary"
                            style="background: var(--dashboard-gradient-primary); color: #ffffff; border: none; padding: 9px 18px; border-radius: 8px; font-weight: 500; cursor: pointer; transition: all 0.3s ease;"
                            onmouseover="this.style.transform='translateY(-1px)';"
                            onmouseout="this.style.transform='translateY(0)';">
                        Save Settings
                    </button>
                    <span id="metasync-toc-save-msg" style="display: none; font-size: 13px;"></span>
                </div>

                <input type="hidden" id="metasync-toc-nonce" value="<?php echo esc_attr(wp_create_nonce('metasync_object_cache_nonce')); ?>" />
            </div>

            <script>
            jQuery(document).ready(function($) {
                $('#metasync-toc-save-btn').on('click', function() {
                    var $btn = $(this);
                    var $msg = $('#metasync-toc-save-msg');

                    $btn.prop('disabled', true).text('Saving…');

                    $.ajax({
                        url: ajaxurl,
                        type: 'POST',
                        data: {
                            action:                'metasync_save_object_cache_settings',
                            object_cache_nonce:    $('#metasync-toc-nonce').val(),
                            targeted_object_cache: $('#metasync-targeted-object-cache').is(':checked') ? '1' : '0',
                        },
                        success: function(response) {
                            if (response.success) {
                                $msg.text('✅ Saved').css('color', '#22c55e').show();
                            } else {
                                $msg.text('❌ ' + (response.data.message || 'Save failed')).css('color', '#ef4444').show();
                            }
                        },
                        error: function() {
                            $msg.text('❌ Request failed').css('color', '#ef4444').show();
                        },
                        complete: function() {
                            $btn.prop('disabled', false).text('💾 Save Settings');
                            setTimeout(function() { $msg.fadeOut(); }, 4000);
                        }
                    });
                });
            });
            </script>
        </div>

        <!-- OTTO Transient Cache -->
        <div style="margin-bottom: 30px;">
            <h4 style="margin-top: 0; color: var(--dashboard-text-primary);"><?php echo esc_html(Metasync::get_whitelabel_otto_name()); ?> Transient Cache</h4>
            <p style="margin-bottom: 15px; color: var(--dashboard-text-secondary);">
                Manage <?php echo esc_html(Metasync::get_whitelabel_otto_name()); ?> suggestions cache. Clearing cache will force fresh API calls on next page load.
            </p>

            <div style="background: rgba(255, 255, 255, 0.05); padding: 12px; border-radius: 4px; margin-bottom: 20px; border: 1px solid var(--dashboard-border);">
                <strong style="color: var(--dashboard-text-primary);">Current Cache Status:</strong>
                <span style="color: var(--dashboard-accent);"><?php echo esc_html($cache_count); ?> cached entries</span>
            </div>
            
            <?php
            // Display success/error messages
            if (isset($_GET['otto_cache_cleared']) && $_GET['otto_cache_cleared'] == '1') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice or prefill, the form submit carries a nonce
                $cleared_count = isset($_GET['count']) ? intval($_GET['count']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice or prefill, the form submit carries a nonce
                $url = isset($_GET['url']) ? urldecode(sanitize_text_field(wp_unslash($_GET['url']))) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice or prefill, the form submit carries a nonce
                
                echo '<div class="notice notice-success inline" style="margin-top: 15px;"><p>';
                if (!empty($url)) {
                    echo '✅ <strong>Success!</strong> Cleared cache for URL: <code>' . esc_html($url) . '</code> (' . intval( $cleared_count ) . ' entries)';
                } else {
                    echo '✅ <strong>Success!</strong> Cleared entire transient cache (' . intval( $cleared_count ) . ' entries)';
                }
                echo '</p></div>';
            }
            
            if (isset($_GET['otto_cache_error']) && $_GET['otto_cache_error'] == '1') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice or prefill, the form submit carries a nonce
                $message = isset($_GET['message']) ? urldecode(sanitize_text_field(wp_unslash($_GET['message']))) : 'An unknown error occurred.'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice or prefill, the form submit carries a nonce
                echo '<div class="notice notice-error inline" style="margin-top: 15px;"><p>';
                echo '❌ <strong>Error:</strong> ' . esc_html($message);
                echo '</p></div>';
            }
            ?>
            
            <!-- Clear Entire Cache -->
            <div style="margin-bottom: 30px; padding: 20px; border: 1px solid var(--dashboard-border); border-radius: 4px; background: rgba(255, 255, 255, 0.02);">
                <h5 style="margin-top: 0; color: var(--dashboard-text-primary);">Clear Entire Transient Cache</h5>
                <p style="color: var(--dashboard-text-secondary); margin-bottom: 15px;">
                    This will clear all <?php echo esc_html(Metasync::get_whitelabel_otto_name()); ?> transient cache entries (suggestions, locks, stale cache, rate limits).
                </p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                      onsubmit="return confirm('Are you sure you want to clear the entire transient cache? This will force fresh API calls for all URLs.');">
                    <input type="hidden" name="action" value="metasync_clear_otto_cache_all" />
                    <?php wp_nonce_field('metasync_clear_otto_cache_nonce', 'clear_otto_cache_nonce'); ?>
                    <button type="submit" class="metasync-btn-primary" style="background: var(--dashboard-gradient-primary); color: #ffffff; border: none; padding: 10px 20px; border-radius: 8px; font-weight: 500; cursor: pointer; transition: all 0.3s ease; box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1); display: inline-block; width: auto; min-width: 240px; max-width: fit-content;" onmouseover="this.style.transform='translateY(-2px)'; this.style.boxShadow='0 4px 8px rgba(0, 0, 0, 0.15)';" onmouseout="this.style.transform='translateY(0)'; this.style.boxShadow='0 2px 4px rgba(0, 0, 0, 0.1)';">
                        <span class="dashicons dashicons-trash" style="margin-top:3px;font-size:15px;width:15px;height:15px;"></span> Clear Entire Cache
                    </button>
                </form>
            </div>
            
            <!-- Clear Cache by URL -->
            <div style="padding: 20px; border: 1px solid var(--dashboard-border); border-radius: 4px; background: rgba(255, 255, 255, 0.02);">
                <h5 style="margin-top: 0; color: var(--dashboard-text-primary);">Clear Cache by URL</h5>
                <p style="color: var(--dashboard-text-secondary); margin-bottom: 15px;">
                    Enter a specific URL to clear its cached <?php echo esc_html(Metasync::get_whitelabel_otto_name()); ?> suggestions. Use the full URL including protocol (e.g., https://example.com/page/).
                </p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="metasync_clear_otto_cache_url" />
                    <?php wp_nonce_field('metasync_clear_otto_cache_nonce', 'clear_otto_cache_nonce'); ?>
                    <table class="form-table">
                        <tr>
                            <th scope="row">
                                <label for="otto_cache_url" style="color: var(--dashboard-text-primary);">URL to Clear</label>
                            </th>
                            <td>
                                <input type="url"
                                       id="otto_cache_url"
                                       name="otto_cache_url"
                                       value="<?php echo isset($_GET['url']) ? esc_attr(urldecode(sanitize_text_field(wp_unslash($_GET['url'])))) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice or prefill, the form submit carries a nonce ?>"
                                       class="regular-text"
                                       placeholder="https://example.com/page/"
                                       required />
                                <p class="description" style="color: var(--dashboard-text-secondary);">Enter the full URL of the page whose cache you want to clear.</p>
                            </td>
                        </tr>
                    </table>
                    <button type="submit" class="metasync-btn-primary" style="background: var(--dashboard-gradient-primary); color: #ffffff; border: none; padding: 10px 20px; border-radius: 8px; font-weight: 500; cursor: pointer; transition: all 0.3s ease; box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1); display: inline-block; width: auto; max-width: fit-content;" onmouseover="this.style.transform='translateY(-2px)'; this.style.boxShadow='0 4px 8px rgba(0, 0, 0, 0.15)';" onmouseout="this.style.transform='translateY(0)'; this.style.boxShadow='0 2px 4px rgba(0, 0, 0, 0.1)';">
                        <span class="dashicons dashicons-trash" style="margin-top:3px;font-size:15px;width:15px;height:15px;"></span> Clear Cache for URL
                    </button>
                </form>
            </div>
        </div>
        <?php
    }

    /**
     * Render debug mode section for inclusion in Advanced settings
     */
    public function render_debug_mode_section()
    {
        Metasync_Debug_Manager::instance()->render_debug_mode_section();
    }

    /**
     * Render error log content for inclusion in Advanced settings
     */
    public function render_error_log_content()
    {
        Metasync_Debug_Manager::instance()->render_error_log_content();
    }

    /**
     * WordPress standard handler for clearing all cache plugins (admin_post hook)
     * This method runs early and prevents any output before redirect
     */
    public function handle_clear_all_cache_plugins() {
        Metasync_Otto_Cache_Manager::instance()->handle_clear_all_cache_plugins();
    }

    /**
     * WordPress standard handler for clearing OTTO cache (admin_post hook)
     */
    public function handle_clear_otto_cache_all() {
        Metasync_Otto_Cache_Manager::instance()->handle_clear_otto_cache_all();
    }

    /**
     * WordPress standard handler for clearing OTTO cache by URL (admin_post hook)
     */
    public function handle_clear_otto_cache_url() {
        Metasync_Otto_Cache_Manager::instance()->handle_clear_otto_cache_url();
    }

    /**
     * Get hosting cache integration settings with defaults
     *
     * @return array Settings array with 'wpengine_enabled' and 'kinsta_enabled' keys
     */
    private function get_hosting_cache_settings() {
        $defaults = array(
            'wpengine_enabled' => true,
            'kinsta_enabled'   => true,
        );
        $saved = get_option('metasync_hosting_cache_options', array());
        return wp_parse_args($saved, $defaults);
    }

    /**
     * AJAX handler for saving hosting cache settings
     */
    public function ajax_save_hosting_cache_settings() {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce is validated immediately by wp_verify_nonce().
        if (!isset($_POST['hosting_cache_nonce']) || !wp_verify_nonce(wp_unslash($_POST['hosting_cache_nonce']), 'metasync_hosting_cache_nonce')) {
            wp_send_json_error(array('message' => 'Security check failed'));
            return;
        }

        if (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error(array('message' => 'Insufficient permissions'));
            return;
        }

        $settings = array(
            'wpengine_enabled' => !empty($_POST['wpengine_enabled']) && $_POST['wpengine_enabled'] === '1',
            'kinsta_enabled'   => !empty($_POST['kinsta_enabled']) && $_POST['kinsta_enabled'] === '1',
        );

        update_option('metasync_hosting_cache_options', $settings);
        wp_send_json_success(array('message' => 'Hosting cache settings saved'));
    }

    /**
     * AJAX handler: save object cache behaviour settings
     */
    public function ajax_save_object_cache_settings() {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce is validated immediately by wp_verify_nonce().
        if (!isset($_POST['object_cache_nonce']) || !wp_verify_nonce(wp_unslash($_POST['object_cache_nonce']), 'metasync_object_cache_nonce')) {
            wp_send_json_error(array('message' => 'Security check failed'));
            return;
        }

        if (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error(array('message' => 'Insufficient permissions'));
            return;
        }

        $targeted = (!empty($_POST['targeted_object_cache']) && $_POST['targeted_object_cache'] === '1') ? '1' : '0';
        update_option('metasync_targeted_object_cache', $targeted);
        wp_send_json_success(array('message' => 'Object cache settings saved'));
    }

    /**
     * Get OTTO Cache TTL value in minutes from execution settings.
     *
     * @return int
     */
    private function get_otto_cache_ttl_minutes() {
        $execution_settings = get_option('metasync_execution_settings', array());
        return isset($execution_settings['otto_cache_ttl']) ? absint($execution_settings['otto_cache_ttl']) : 30;
    }

    /**
     * AJAX handler for saving OTTO Cache TTL
     */
    public function ajax_save_otto_cache_ttl() {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce is validated immediately by wp_verify_nonce().
        if (!isset($_POST['otto_cache_ttl_nonce']) || !wp_verify_nonce(wp_unslash($_POST['otto_cache_ttl_nonce']), 'metasync_otto_cache_ttl_nonce')) {
            wp_send_json_error(array('message' => 'Security check failed.'));
            return;
        }

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Insufficient permissions.'));
            return;
        }

        $ttl = isset($_POST['otto_cache_ttl']) ? absint($_POST['otto_cache_ttl']) : 30;

        if ($ttl < 30 || $ttl > 1440) {
            wp_send_json_error(array('message' => sprintf('%s Cache TTL must be between 30 and 1440 minutes.', Metasync::get_whitelabel_otto_name())));
            return;
        }

        $settings = get_option('metasync_execution_settings', array());
        $settings['otto_cache_ttl'] = $ttl;
        update_option('metasync_execution_settings', $settings);

        wp_send_json_success(array('message' => sprintf('%s Cache TTL saved.', Metasync::get_whitelabel_otto_name())));
    }

    /**
     * admin_post handler: purge WP Engine and Kinsta hosting-level caches
     */
    public function handle_purge_hosting_cache() {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce is validated immediately by wp_verify_nonce().
        if (!isset($_POST['hosting_cache_purge_nonce']) || !wp_verify_nonce(wp_unslash($_POST['hosting_cache_purge_nonce']), 'metasync_hosting_cache_purge_nonce')) {
            wp_die('Security check failed');
        }

        if (!Metasync::current_user_has_plugin_access()) {
            wp_die('You do not have permission to perform this action');
        }

        $redirect_url = admin_url('admin.php?page=' . self::$page_slug . '&tab=advanced');
        $settings     = $this->get_hosting_cache_settings();
        $cleared      = array();
        $failed       = array();
        $not_detected = array();

        // WP Engine native purge (Varnish + Memcached)
        if (!empty($settings['wpengine_enabled'])) {
            if (class_exists('WpeCommon')) {
                try {
                    WpeCommon::purge_varnish_cache();
                    WpeCommon::purge_memcached();
                    $cleared[] = 'WP Engine';
                } catch (Exception $e) {
                    error_log('MetaSync: WP Engine hosting cache purge failed - ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
                    $failed[] = 'WP Engine';
                }
            } else {
                $not_detected[] = 'WP Engine';
            }
        }

        // Kinsta native purge (full site)
        if (!empty($settings['kinsta_enabled'])) {
            if (class_exists('KinstaCache')) {
                try {
                    KinstaCache::get_instance()->kinsta_cache_purge_full();
                    $cleared[] = 'Kinsta';
                } catch (Exception $e) {
                    error_log('MetaSync: Kinsta hosting cache purge failed - ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
                    $failed[] = 'Kinsta';
                }
            } else {
                $not_detected[] = 'Kinsta';
            }
        }

        $redirect_url .= '&hosting_cache_cleared=1';
        if (!empty($cleared)) {
            $redirect_url .= '&hc_cleared=' . urlencode(implode(',', $cleared));
        }
        if (!empty($failed)) {
            $redirect_url .= '&hc_failed=' . urlencode(implode(',', $failed));
        }
        if (!empty($not_detected)) {
            $redirect_url .= '&hc_not_detected=' . urlencode(implode(',', $not_detected));
        }

        wp_safe_redirect($redirect_url);
        exit;
    }

    /**
     * Handle debug mode operations (enable/disable/extend)
     */
    private function handle_debug_mode_operations()
    {
        Metasync_Debug_Manager::instance()->handle_debug_mode_operations();
    }

    /**
     * Handle error log operations (clear)
     */
    private function handle_error_log_operations()
    {
        Metasync_Debug_Manager::instance()->handle_error_log_operations();
    }

    /**
     * Handle clear all settings operations
     */
    private function handle_clear_all_settings()
    {
        Metasync_Debug_Manager::instance()->handle_clear_all_settings();
    }

    /**
     * Handle saving plugin access roles from Advanced Settings
     * @deprecated Now handled by Metasync_Settings_Registration::settings_page_init()
     */
    private function handle_plugin_access_roles_save() {
    }

    /**
     * Get error log content for display
     */
    private function get_error_log_content()
    {
        return Metasync_Debug_Manager::instance()->get_error_log_content();
    }
    
    /**
     * Memory-efficient function to get last N lines from a large file
     */
    private function get_log_tail($file_path, $lines = null)
    {
        return Metasync_Debug_Manager::instance()->get_log_tail($file_path, $lines);
    }

    /**
     * Test whitelabel domain functionality (development/debugging)
     */
    public function test_whitelabel_domain()
    {
        Metasync_Connect_Manager::instance()->test_whitelabel_domain();
    }

    /**
     * Decrypt token using WordPress SALTs
     */
    private function wp_decrypt_token($encrypted_token)
    {
        return Metasync_Connect_Manager::instance()->wp_decrypt_token($encrypted_token);
    }

    /**
     * Get active JWT token for the plugin
     * Public static method accessible from anywhere in the plugin
     * 
     * @param bool $force_refresh Force generation of new token even if cached one exists
     * @return string|false JWT token on success, false on failure
     */
    public static function get_active_jwt_token($force_refresh = false)
    {
        return Metasync_Connect_Manager::instance()->get_active_jwt_token($force_refresh);
    }


    /**
     * Get fresh JWT token from Search Atlas API with caching
     * Generates and caches JWT tokens to avoid repeated API calls
     * 
     * @return string|false JWT token on success, false on failure
     */
    public function get_fresh_jwt_token()
    {
        return Metasync_Connect_Manager::instance()->get_fresh_jwt_token();
    }

    /**
     * Clear cached JWT tokens
     * Useful when authentication is reset or API key changes
     */
    private function clear_jwt_token_cache()
    {
        Metasync_Connect_Manager::instance()->clear_jwt_token_cache();
    }



    /**
     * Data or Response received from HeartBeat API for admin area.
     */
    public function lgSendCustomerParams()
    {
        Metasync_Admin_Ajax::instance()->lgSendCustomerParams();
    }



    /**
     * Add CSS styles for Search Atlas admin bar status indicator
     */
    public function metasync_admin_bar_style()
    {
        Metasync_Admin_Navigation::instance()->metasync_admin_bar_style();
    }

    /**
     * Add Search Atlas status indicator to WordPress admin bar
     * Shows sync status with green/red emoji
     */
    public function add_searchatlas_admin_bar_status($wp_admin_bar)
    {
        Metasync_Admin_Navigation::instance()->add_searchatlas_admin_bar_status($wp_admin_bar);
    }

    // ------------------------------------------------------------------
    //  Heartbeat / connection-monitoring – delegated to Metasync_Heartbeat_Manager
    // ------------------------------------------------------------------

    public function is_heartbeat_connected($general_settings = null)
    {
        return Metasync_Heartbeat_Manager::instance()->is_heartbeat_connected($general_settings);
    }

    public function fetch_public_hash($otto_pixel_uuid, $jwt_token, $max_retries = 3, $api_timeout = 15)
    {
        return Metasync_Heartbeat_Manager::instance()->fetch_public_hash($otto_pixel_uuid, $jwt_token, $max_retries, $api_timeout);
    }

    /**
     * AJAX handler: resolve the OTTO dashboard iframe URL for the cold-path
     * deferred loader. Heavy lifting lives in Metasync_Admin_Pages.
     */
    public function dashboard_iframe_url()
    {
        Metasync_Admin_Pages::get_instance($this)->ajax_dashboard_iframe_url();
    }

    public function schedule_heartbeat_cron()
    {
        Metasync_Heartbeat_Manager::instance()->schedule_heartbeat_cron();
    }

    public function unschedule_heartbeat_cron()
    {
        Metasync_Heartbeat_Manager::instance()->unschedule_heartbeat_cron();
    }

    public function execute_heartbeat_cron_check()
    {
        return Metasync_Heartbeat_Manager::instance()->execute_heartbeat_cron_check();
    }

    public function add_heartbeat_cron_schedule($schedules)
    {
        return Metasync_Heartbeat_Manager::instance()->add_heartbeat_cron_schedule($schedules);
    }

    public function get_heartbeat_state()
    {
        return Metasync_Heartbeat_Manager::instance()->get_heartbeat_state();
    }

    public function set_heartbeat_state_key_pending()
    {
        Metasync_Heartbeat_Manager::instance()->set_heartbeat_state_key_pending();
    }

    public function execute_burst_heartbeat()
    {
        Metasync_Heartbeat_Manager::instance()->execute_burst_heartbeat();
    }

    public function execute_announce_cron()
    {
        Metasync_Heartbeat_Manager::instance()->execute_announce_cron();
    }

    public function unschedule_burst_heartbeat_cron()
    {
        Metasync_Heartbeat_Manager::instance()->unschedule_burst_heartbeat_cron();
    }

    public function unschedule_announce_cron()
    {
        Metasync_Heartbeat_Manager::instance()->unschedule_announce_cron();
    }

    public function maybe_schedule_heartbeat_cron()
    {
        Metasync_Heartbeat_Manager::instance()->maybe_schedule_heartbeat_cron();
    }


    public function trigger_immediate_heartbeat_check($context = 'Manual trigger')
    {
        return Metasync_Heartbeat_Manager::instance()->trigger_immediate_heartbeat_check($context);
    }

    public function handle_immediate_heartbeat_trigger($context = 'WordPress action trigger')
    {
        Metasync_Heartbeat_Manager::instance()->handle_immediate_heartbeat_trigger($context);
    }

    public function ajax_burst_ping()
    {
        Metasync_Heartbeat_Manager::instance()->ajax_burst_ping();
    }

    public function update_heartbeat_cache_after_sync($is_connected, $context = 'Sync operation')
    {
        return Metasync_Heartbeat_Manager::instance()->update_heartbeat_cache_after_sync($is_connected, $context);
    }


    /**
     * Refresh Plugin Auth Token
     * Generates a new Plugin Auth Token and updates heartbeat API
     */
    public function refresh_plugin_auth_token()
    {
        Metasync_Connect_Manager::instance()->refresh_plugin_auth_token();
    }

    public function get_plugin_auth_token()
    {
        Metasync_Connect_Manager::instance()->get_plugin_auth_token();
    }

    public function reset_searchatlas_authentication()
    {
        Metasync_Connect_Manager::instance()->reset_searchatlas_authentication();
    }

    private function cleanup_searchatlas_nonce_tokens()
    {
        return Metasync_Connect_Manager::instance()->cleanup_searchatlas_nonce_tokens();
    }

    private function cleanup_searchatlas_rate_limits()
    {
        return Metasync_Connect_Manager::instance()->cleanup_searchatlas_rate_limits();
    }

    private function get_available_menu_items()
    {
        return Metasync_Admin_Navigation::instance()->get_available_menu_items();
    }

    /**
     * Add options page
     */
    public function add_plugin_settings_page()
    {
        Metasync_Admin_Navigation::instance()->add_plugin_settings_page($this);
    }

    /**
     * General Options page callback
     */
    public function create_admin_settings_page()
    {
        Metasync_Admin_Pages::get_instance($this)->create_admin_settings_page();
    }

    public function render_navigation_menu($current_page = null)
    {
        Metasync_Admin_Navigation::instance()->render_navigation_menu($current_page);
    }

    public function render_plugin_header($page_title = null)
    {
        Metasync_Admin_Navigation::instance()->render_plugin_header($page_title);
    }

    /**
     * Open the Yoast-style 3-column page layout.
     * Must be paired with render_layout_close().
     */
    public function render_layout_open($page_title = '', $current_page = '', $description = '')
    {
        Metasync_Admin_Navigation::instance()->render_layout_open($page_title, $current_page, $description);
    }

    /**
     * Close the 3-column layout opened by render_layout_open().
     *
     * @param bool $show_promo Whether to render the right promo sidebar. Default true.
     */
    public function render_layout_close($show_promo = true)
    {
        Metasync_Admin_Navigation::instance()->render_layout_close($show_promo);
    }

    /*
        Method to handle Ajax request from "General Settings" page
    */
    public function meta_sync_save_settings() {
        Metasync_Settings_Registration::instance()->meta_sync_save_settings();
    }

    /**
     * AJAX handler for saving execution settings
     */
    public function ajax_save_execution_settings() {
        Metasync_Settings_Registration::instance()->ajax_save_execution_settings();
    }

    /**
     * Get Action Scheduler concurrent batches from execution settings
     * 
     * @param int $default_batches Default concurrent batches
     * @return int Configured concurrent batches
     */
    public function get_action_scheduler_batches($default_batches) {
        // Only apply if Action Scheduler is active
        if (!class_exists('ActionScheduler')) {
            return $default_batches;
        }
        
        return $this->get_execution_setting('action_scheduler_batches');
    }

    /**
     * Get Action Scheduler retention period from execution settings
     * Converts days to seconds for Action Scheduler
     * 
     * @param int $default_seconds Default retention period in seconds
     * @return int Configured retention period in seconds
     */
    public function get_action_scheduler_retention_period($default_seconds) {
        // Only apply if Action Scheduler is active
        if (!class_exists('ActionScheduler')) {
            return $default_seconds; // Default is 30 days = 2592000 seconds
        }
        
        $cleanup_days = $this->get_execution_setting('queue_cleanup_days');
        return $cleanup_days * DAY_IN_SECONDS;
    }

    /*
     * Sync setting on CRUD term category
     */

    public function admin_crud_term($term_id,$term_tax_id,$taxonomy)
    {
        # Handle term creation, update, or deletion
        $this->sync_term($term_id, $taxonomy);

    }


    /*
     * Sync setting on Delete term category
     */

    public function admin_delete_term($term_id,$taxonomy)
    {
        # Handle term deletion
        $this->sync_term($term_id, $taxonomy);
    }

     /*
     * Handle category deletion - Sync after category is deleted
     * This hook fires AFTER the category is fully deleted from the database
     */
    public function admin_delete_category($term_id)
    {
        try {
            # Initialize MetaSync API request class and trigger synchronization
            (new Metasync_Sync_Requests())->SyncCustomerParams();
        } catch (Exception $e) {
            # Log any API request errors for debugging
            error_log('Metasync API Error: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
        }
    }
    
    /*
     * Call the SYNC API
     */
    private function sync_term($term_id, $taxonomy)
    {
        # Ensure the term belongs to the 'category' taxonomy and is not an error
        if ($taxonomy !== 'category' ) return;
    
        try {
            # Initialize MetaSync API request class and trigger synchronization
            (new Metasync_Sync_Requests())->SyncCustomerParams();
        } catch (Exception $e) {
            # Log any API request errors for debugging
            error_log('Metasync API Error: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
        }
    }

    /**
     * Robots.txt page callback
     */
    public function create_admin_robots_txt_page()
    {
        Metasync_Admin_Pages::get_instance($this)->create_admin_robots_txt_page();
    }

    /**
     * Media Optimization page callback
     */
    public function create_admin_media_optimization_page()
    {
        $this->render_layout_open('Media Optimization', 'media_optimization', 'Compress and optimize images to improve page load speed.');
        // Load media optimization settings class
        require_once plugin_dir_path(dirname(__FILE__)) . 'media-optimization/class-media-settings.php';

        $save_success = false;

        // Handle form submissions
        if (isset($_POST['metasync_media_optimization_nonce'])) {
            check_admin_referer('metasync_save_media_optimization', 'metasync_media_optimization_nonce');

            // Settings shape the whole site's conversion pipeline — restrict
            // the save (and the reset) to site admins, not just anyone who can
            // open the page via plugin_access_roles.
            if (!current_user_can('manage_options')) {
                wp_die(esc_html__('Sorry, you are not allowed to manage media optimization settings.', 'metasync'));
            }

            // Handle reset to defaults
            if (!empty($_POST['metasync_media_reset'])) {
                $defaults = Metasync_Media_Settings::get_defaults();
                Metasync_Media_Settings::save_settings($defaults);
                $save_success = true;
            } elseif (isset($_POST['metasync_media'])) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated and sanitised by Metasync_Media_Settings::save_settings().
                $input = wp_unslash($_POST['metasync_media']);
                Metasync_Media_Settings::save_settings($input);
                $save_success = true;
            }
        }

        // Tab handling
        $current_tab = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : 'settings';

        // Prepare image library data
        $list_table     = null;
        $stats          = null;
        $batch_progress = null;

        require_once plugin_dir_path(dirname(__FILE__)) . 'media-optimization/class-media-library-list-table.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'media-optimization/class-media-batch-optimizer.php';

        $list_table = new Metasync_Media_Library_List_Table();
        $list_table->prepare_items();

        $stats          = Metasync_Media_Library_List_Table::get_stats();
        $batch_progress = Metasync_Media_Batch_Optimizer::get_progress();

        // Render the admin page view
        require_once plugin_dir_path(dirname(__FILE__)) . 'media-optimization/views/admin-page.php';
        $this->render_layout_close();
    }

    /**
     * Code Minification page callback
     */
    public function create_admin_code_minification_page()
    {
        // Settings shape the whole site's asset pipeline — restrict
        // the save (and the reset) to site admins, not just anyone who can
        // open the page via plugin_access_roles.
        if (!empty($_POST) && !current_user_can('manage_options')) {
            wp_die(esc_html__('Sorry, you are not allowed to manage code minification settings.', 'metasync'));
        }

        $this->render_layout_open('Code Minification', 'code_minification', 'Minify CSS, JavaScript, and HTML to improve performance.');
        // Load settings and compatibility classes
        require_once plugin_dir_path(dirname(__FILE__)) . 'code-minification/class-minification-settings.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'code-minification/class-minification-cache.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'code-minification/class-compatibility-guard.php';

        $save_success = false;

        // Handle form submissions
        if (isset($_POST['metasync_code_minification_nonce'])) {
            check_admin_referer('metasync_save_code_minification', 'metasync_code_minification_nonce');

            // Handle reset to defaults
            if (!empty($_POST['metasync_code_min_reset'])) {
                $defaults = Metasync_Minification_Settings::get_defaults();
                Metasync_Minification_Settings::save_settings($defaults);
                $save_success = true;
            } elseif (isset($_POST['metasync_code_min'])) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated and sanitised by Metasync_Minification_Settings::save_settings().
                $input = (array) wp_unslash($_POST['metasync_code_min']);
                Metasync_Minification_Settings::save_settings($input);
                $save_success = true;
            }
        }

        // Tab handling
        $current_tab = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : 'settings';
        $settings    = Metasync_Minification_Settings::get_settings();
        $conflicts   = Metasync_Compatibility_Guard::get_active_conflicts();

        // Render the admin page view
        require_once plugin_dir_path(dirname(__FILE__)) . 'code-minification/views/admin-page.php';
        $this->render_layout_close();
    }

    // ── Media Optimization AJAX Handlers ──

    /**
     * AJAX: Optimize a single image.
     */
    public function ajax_optimize_single_image()
    {
        check_ajax_referer('metasync_media_opt_nonce', 'nonce');

        if (!current_user_can('upload_files')) {
            wp_send_json_error(__('Permission denied.', 'metasync'));
        }

        $attachment_id = isset($_POST['attachment_id']) ? absint($_POST['attachment_id']) : 0;
        if (!$attachment_id) {
            wp_send_json_error(__('Invalid attachment ID.', 'metasync'));
        }

        // Ownership: under the replace strategy this permanently deletes the
        // attachment's original file, so upload_files alone is not enough —
        // the caller must be allowed to edit this specific attachment.
        if (!current_user_can('edit_post', $attachment_id)) {
            wp_send_json_error(__('Permission denied.', 'metasync'));
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'media-optimization/class-media-settings.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'media-optimization/class-image-converter.php';
        $settings = Metasync_Media_Settings::get_settings();

        $file = get_attached_file($attachment_id);
        $mime = get_post_mime_type($attachment_id);

        if (!$file || !file_exists($file)) {
            Metasync_PostHog::feature('image_optimization_completed', array(
                'mode' => 'single',
                'success' => false,
                'processed' => 1,
                'optimized' => 0,
                'skipped' => 1,
                'failed' => 0,
            ));
            wp_send_json_error(__('Optimization failed: file not found.', 'metasync'));
        }

        $max_bytes = 10 * 1024 * 1024;
        if (filesize($file) > $max_bytes) {
            $size_mb = round(filesize($file) / 1024 / 1024, 1);
            Metasync_PostHog::feature('image_optimization_completed', array(
                'mode' => 'single',
                'success' => false,
                'processed' => 1,
                'optimized' => 0,
                'skipped' => 1,
                'failed' => 0,
            ));
            wp_send_json_error(sprintf(
                /* translators: %s: file size in megabytes. */
                __('Optimization skipped: file size (%s MB) exceeds the 10 MB safety limit to prevent memory issues.', 'metasync'),
                $size_mb
            ));
        }

        if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
            Metasync_PostHog::feature('image_optimization_completed', array(
                'mode' => 'single',
                'success' => false,
                'processed' => 1,
                'optimized' => 0,
                'skipped' => 1,
                'failed' => 0,
            ));
            wp_send_json_error(__('Optimization failed: unsupported image format.', 'metasync'));
        }

        $success = Metasync_Image_Converter::convert_attachment($attachment_id, $settings);

        Metasync_PostHog::feature('image_optimization_completed', array(
            'mode' => 'single',
            'success' => (bool) $success,
            'processed' => 1,
            'optimized' => $success ? 1 : 0,
            'skipped' => 0,
            'failed' => $success ? 0 : 1,
        ));

        if ($success) {
            require_once plugin_dir_path(dirname(__FILE__)) . 'media-optimization/class-media-library-list-table.php';
            wp_send_json_success([
                'status_html' => Metasync_Media_Library_List_Table::render_status_html($attachment_id),
                'can_revert'  => Metasync_Image_Converter::can_revert($attachment_id),
            ]);
        }

        wp_send_json_error(__('Optimization failed: conversion could not be completed.', 'metasync'));
    }

    /**
     * AJAX: Revert a single image.
     */
    public function ajax_revert_single_image()
    {
        check_ajax_referer('metasync_media_opt_nonce', 'nonce');

        if (!current_user_can('upload_files')) {
            wp_send_json_error(__('Permission denied.', 'metasync'));
        }

        $attachment_id = isset($_POST['attachment_id']) ? absint($_POST['attachment_id']) : 0;
        if (!$attachment_id) {
            wp_send_json_error(__('Invalid attachment ID.', 'metasync'));
        }

        // Ownership: reverting deletes the attachment's converted files, so
        // restrict it to users who may edit this specific attachment.
        if (!current_user_can('edit_post', $attachment_id)) {
            wp_send_json_error(__('Permission denied.', 'metasync'));
        }

        // Replace-strategy conversions have no original to restore — reverting
        // would delete the attachment's only file. Refuse up front, like bulk revert does.
        if (!Metasync_Image_Converter::can_revert($attachment_id)) {
            wp_send_json_error(__('This image cannot be reverted. The original file no longer exists (replace strategy).', 'metasync'));
        }

        $success = Metasync_Image_Converter::revert_attachment($attachment_id);

        if ($success) {
            wp_send_json_success();
        }

        wp_send_json_error(__('Revert failed. Original file may not exist (replace strategy).', 'metasync'));
    }

    /**
     * AJAX: Start batch optimization.
     */
    public function ajax_start_batch_optimize()
    {
        check_ajax_referer('metasync_media_opt_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Permission denied.', 'metasync'));
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'media-optimization/class-media-settings.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'media-optimization/class-media-batch-optimizer.php';

        $settings = Metasync_Media_Settings::get_settings();
        $progress = Metasync_Media_Batch_Optimizer::start_batch($settings);

        wp_send_json_success($progress);
    }

    /**
     * AJAX: Cancel batch optimization.
     */
    public function ajax_cancel_batch_optimize()
    {
        check_ajax_referer('metasync_media_opt_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Permission denied.', 'metasync'));
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'media-optimization/class-media-batch-optimizer.php';
        Metasync_Media_Batch_Optimizer::cancel_batch();

        wp_send_json_success();
    }

    /**
     * AJAX: Get batch progress + stats.
     */
    public function ajax_batch_progress()
    {
        check_ajax_referer('metasync_media_opt_nonce', 'nonce');

        // Read-only progress/stats polling — the same capability that can
        // open the media optimization page is enough, but a nonce alone
        // never was.
        if (!current_user_can('upload_files')) {
            wp_send_json_error(__('Permission denied.', 'metasync'));
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'media-optimization/class-media-batch-optimizer.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'media-optimization/class-media-library-list-table.php';

        $progress = Metasync_Media_Batch_Optimizer::get_progress();
        $progress['stats'] = Metasync_Media_Library_List_Table::get_stats();

        wp_send_json_success($progress);
    }

    /**
     * AJAX: Bulk optimize selected images.
     */
    public function ajax_bulk_optimize_selected()
    {
        check_ajax_referer('metasync_media_opt_nonce', 'nonce');

        if (!current_user_can('upload_files')) {
            wp_send_json_error(__('Permission denied.', 'metasync'));
        }

        $ids = isset($_POST['ids']) ? array_map('absint', explode(',', sanitize_text_field(wp_unslash($_POST['ids'])))) : [];
        $ids = array_filter($ids);

        if (empty($ids)) {
            wp_send_json_error(__('No images selected.', 'metasync'));
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'media-optimization/class-media-settings.php';
        $settings = Metasync_Media_Settings::get_settings();

        $success = 0;
        $failed  = 0;
        $denied  = 0;

        foreach ($ids as $id) {
            // Per-attachment ownership: replace mode deletes originals, so
            // upload_files alone must not allow converting images the caller
            // does not own/cannot edit.
            if (!current_user_can('edit_post', $id)) {
                $denied++;
                continue;
            }

            if (Metasync_Image_Converter::convert_attachment($id, $settings)) {
                $success++;
            } else {
                $failed++;
            }
        }

        Metasync_PostHog::feature('image_optimization_completed', array(
            'mode' => 'batch',
            'success' => $failed === 0 && $denied === 0,
            'processed' => count($ids),
            'optimized' => $success,
            'skipped' => $denied,
            'failed' => $failed,
        ));

        wp_send_json_success([
            'success' => $success,
            'failed'  => $failed,
            'denied'  => $denied,
        ]);
    }

    /**
     * AJAX: Bulk unoptimize (revert) selected images.
     */
    public function ajax_bulk_unoptimize_selected()
    {
        check_ajax_referer('metasync_media_opt_nonce', 'nonce');

        if (!current_user_can('upload_files')) {
            wp_send_json_error(__('Permission denied.', 'metasync'));
        }

        $ids = isset($_POST['ids']) ? array_map('absint', explode(',', sanitize_text_field(wp_unslash($_POST['ids'])))) : [];
        $ids = array_filter($ids);

        if (empty($ids)) {
            wp_send_json_error(__('No images selected.', 'metasync'));
        }

        $success = 0;
        $failed  = 0;
        $skipped = 0;
        $denied  = 0;
        $errors  = [];

        foreach ($ids as $id) {
            // Per-attachment ownership: reverting deletes the attachment's
            // converted files, so restrict it per image, not per role.
            if (!current_user_can('edit_post', $id)) {
                $denied++;
                continue;
            }

            $format = get_post_meta($id, '_metasync_converted_format', true);

            if (!$format) {
                $skipped++;
                continue;
            }

            if (!Metasync_Image_Converter::can_revert($id)) {
                $skipped++;
                $file = get_attached_file($id);
                $name = $file ? basename($file) : "ID {$id}";
                /* translators: %s: attachment file name. */
                $errors[] = sprintf(__('%s: skipped — original image unavailable.', 'metasync'), $name);
                continue;
            }

            if (Metasync_Image_Converter::revert_attachment($id)) {
                $success++;
            } else {
                $failed++;
                $file = get_attached_file($id);
                $name = $file ? basename($file) : "ID {$id}";
                /* translators: %s: attachment file name. */
                $errors[] = sprintf(__('%s: revert failed (original file may not exist).', 'metasync'), $name);
            }
        }

        wp_send_json_success([
            'success' => $success,
            'failed'  => $failed,
            'skipped' => $skipped,
            'denied'  => $denied,
            'errors'  => $errors,
        ]);
    }

    /**
     * AJAX: Process one batch tick (browser-driven chaining).
     */
    public function ajax_process_batch_tick()
    {
        check_ajax_referer('metasync_media_opt_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Permission denied.', 'metasync'));
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'media-optimization/class-media-batch-optimizer.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'media-optimization/class-media-library-list-table.php';

        $progress = Metasync_Media_Batch_Optimizer::process_ajax_tick();
        $progress['stats'] = Metasync_Media_Library_List_Table::get_stats();

        wp_send_json_success($progress);
    }

    /**
     * AJAX: Delete an orphaned media record (attachment whose file is missing).
     *
     * Only deletes when the file is confirmed missing on disk, so valid
     * attachments can never be removed through this endpoint.
     */
    public function ajax_delete_orphaned_image()
    {
        check_ajax_referer('metasync_media_opt_nonce', 'nonce');

        $attachment_id = isset($_POST['attachment_id']) ? absint($_POST['attachment_id']) : 0;
        if (!$attachment_id) {
            wp_send_json_error(__('Invalid attachment ID.', 'metasync'));
        }

        if (!current_user_can('delete_post', $attachment_id)) {
            wp_send_json_error(__('Permission denied.', 'metasync'));
        }

        if (get_post_type($attachment_id) !== 'attachment') {
            wp_send_json_error(__('Not an attachment.', 'metasync'));
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'media-optimization/class-media-library-list-table.php';

        // Guard: only orphaned records (missing file) may be deleted here.
        if (!Metasync_Media_Library_List_Table::is_file_missing($attachment_id)) {
            wp_send_json_error(__('The image file exists; refusing to delete a valid attachment.', 'metasync'));
        }

        $deleted = wp_delete_attachment($attachment_id, true);

        if ($deleted) {
            wp_send_json_success([
                'stats' => Metasync_Media_Library_List_Table::get_stats(),
            ]);
        }

        wp_send_json_error(__('Failed to delete the orphaned media record.', 'metasync'));
    }

    /**
     * Cron handler: Process batch optimization tick.
     */
    public function handle_media_batch_cron()
    {
        require_once plugin_dir_path(dirname(__FILE__)) . 'media-optimization/class-media-settings.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'media-optimization/class-media-batch-optimizer.php';

        Metasync_Media_Batch_Optimizer::process_batch_tick();
    }

    /**
     * AJAX: Start SEO Restore batch.
     */
    public function ajax_seo_restore_start()
    {
        check_ajax_referer('metasync_seo_restore_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Permission denied.', 'metasync'));
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-metasync-seo-restore.php';

        $progress = Metasync_Seo_Restore::start_batch();
        wp_send_json_success($progress);
    }

    /**
     * AJAX: Cancel SEO Restore batch.
     */
    public function ajax_seo_restore_cancel()
    {
        check_ajax_referer('metasync_seo_restore_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Permission denied.', 'metasync'));
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-metasync-seo-restore.php';

        Metasync_Seo_Restore::cancel_batch();
        wp_send_json_success();
    }

    /**
     * AJAX: Get SEO Restore batch progress.
     */
    public function ajax_seo_restore_progress()
    {
        check_ajax_referer('metasync_seo_restore_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Permission denied.', 'metasync'));
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-metasync-seo-restore.php';

        $progress = Metasync_Seo_Restore::get_progress();
        wp_send_json_success($progress);
    }

    /**
     * AJAX: Process one SEO Restore tick (browser-driven chaining).
     */
    public function ajax_seo_restore_process_tick()
    {
        check_ajax_referer('metasync_seo_restore_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Permission denied.', 'metasync'));
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-metasync-seo-restore.php';

        $progress = Metasync_Seo_Restore::process_ajax_tick();
        wp_send_json_success($progress);
    }

    /**
     * Cron handler: Process SEO Restore batch tick.
     */
    public function handle_seo_restore_cron()
    {
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-metasync-seo-restore.php';

        Metasync_Seo_Restore::process_batch_tick();
    }

    /**
     * Report Issue page callback
     */
    public function create_admin_report_issue_page()
    {
        // Load the Report Issue view
        require_once plugin_dir_path(dirname(__FILE__)) . 'views/metasync-report-issue.php';
    }

    /**
     * XML Sitemap page callback
     */
    public function create_admin_xml_sitemap_page()
    {
        // Every form action below mutates site-wide state — sitemap options,
        // sitemap files on disk, robots.txt, other plugins' sitemap generators
        // — so they are restricted to site admins, not just anyone who can
        // open the page via plugin_access_roles. The nonce is CSRF
        // protection, not authorization.
        if (!empty($_POST) && !current_user_can('manage_options')) {
            wp_die(esc_html__('Sorry, you are not allowed to manage sitemap settings.', 'metasync'));
        }

        // Load sitemap generator class
        require_once plugin_dir_path(dirname(__FILE__)) . 'sitemap/class-metasync-sitemap-generator.php';

        $sitemap_generator = new Metasync_Sitemap_Generator();

        // Determine active tab (from GET param or POST redirect)
        $active_tab = 'general';
        if (isset($_GET['tab']) && in_array($_GET['tab'], ['general', 'news', 'video'], true)) {
            $active_tab = sanitize_text_field(wp_unslash($_GET['tab']));
        } elseif (isset($_POST['redirect_tab']) && in_array($_POST['redirect_tab'], ['general', 'news', 'video'], true)) {
            $active_tab = sanitize_text_field(wp_unslash($_POST['redirect_tab']));
        }

        // Handle Main Sitemap settings form submission
        if (isset($_POST['metasync_sitemap_settings_nonce']) && isset($_POST['save_sitemap_settings'])) {
            check_admin_referer('metasync_sitemap_settings_action', 'metasync_sitemap_settings_nonce');

            $sitemap_settings = [
                '_configured'   => true,
                'post_types'    => array_map('sanitize_key', (array) ($_POST['sitemap_post_types'] ?? [])),
                'categories'    => array_map('absint', (array) ($_POST['sitemap_categories'] ?? [])),
                'tags'          => array_map('absint', (array) ($_POST['sitemap_tags'] ?? [])),
                'taxonomies'    => array_map('sanitize_key', (array) ($_POST['sitemap_taxonomies'] ?? [])),
                'excluded_urls' => sanitize_textarea_field(wp_unslash($_POST['sitemap_excluded_urls'] ?? '')),
            ];

            update_option('metasync_sitemap_settings', $sitemap_settings);

            // Regenerate sitemap with new content settings
            $result = $sitemap_generator->generate_sitemap( true );
            if (is_wp_error($result)) {
                echo '<div class="notice notice-error"><p>' . esc_html(
                    /* translators: %s: error message. */
                    sprintf(__('Settings saved but sitemap generation failed: %s', 'metasync'), $result->get_error_message())
                ) . '</p></div>';
            } elseif (false === $result) {
                echo '<div class="notice notice-error"><p>' . esc_html__('Settings saved but sitemap generation failed: the sitemap data could not be stored, so no sitemap is being served. Check your object cache and database write settings, then try again.', 'metasync') . '</p></div>';
            } else {
                echo '<div class="notice notice-success"><p>' . esc_html__('Sitemap content settings saved and sitemap regenerated!', 'metasync') . '</p></div>';
            }
        }

        // Handle News Sitemap settings form submission
        if (isset($_POST['metasync_news_sitemap_nonce']) && isset($_POST['save_news_sitemap'])) {
            check_admin_referer('metasync_news_sitemap_action', 'metasync_news_sitemap_nonce');

            // Build generic taxonomy filters
            $news_taxonomies = [];
            if (!empty($_POST['news_taxonomies']) && is_array($_POST['news_taxonomies'])) {
                foreach (wp_unslash($_POST['news_taxonomies']) as $tax_name => $term_ids) {
                    $news_taxonomies[sanitize_key($tax_name)] = array_map('absint', (array) wp_unslash($term_ids));
                }
            }

            $news_settings = [
                'enabled'              => isset($_POST['news_enabled']),
                'post_types'           => array_map('sanitize_key', (array) ($_POST['news_post_types'] ?? ['post'])),
                'categories'           => array_map('absint', (array) ($_POST['news_categories'] ?? [])),
                'tags'                 => array_map('absint', (array) ($_POST['news_tags'] ?? [])),
                'taxonomies'           => $news_taxonomies,
                'excluded_urls'        => sanitize_textarea_field(wp_unslash($_POST['news_excluded_urls'] ?? '')),
                'publication_name'     => sanitize_text_field(wp_unslash($_POST['publication_name'] ?? '')),
                'publication_language' => sanitize_text_field(wp_unslash($_POST['publication_language'] ?? '')),
            ];

            // Always invalidate old cache before saving new settings
            delete_transient('metasync_vsm_' . md5('news-sitemap.xml'));

            update_option('metasync_news_sitemap_settings', $news_settings);

            if ($news_settings['enabled']) {
                $sitemap_generator->generate_news_sitemap();
                update_option('metasync_sitemap_last_generated', current_time('mysql'));
                echo '<div class="notice notice-success"><p>' . esc_html__('News sitemap settings saved and sitemap regenerated!', 'metasync') . '</p></div>';
            } else {
                // Also remove physical file if it exists
                if (file_exists(ABSPATH . 'news-sitemap.xml')) {
                    @wp_delete_file(ABSPATH . 'news-sitemap.xml');
                }
                echo '<div class="notice notice-success"><p>' . esc_html__('News sitemap settings saved. Sitemap cache cleared.', 'metasync') . '</p></div>';
            }
        }

        // Handle Video Sitemap settings form submission
        if (isset($_POST['metasync_video_sitemap_nonce']) && isset($_POST['save_video_sitemap'])) {
            check_admin_referer('metasync_video_sitemap_action', 'metasync_video_sitemap_nonce');

            // Build generic taxonomy filters
            $video_taxonomies = [];
            if (!empty($_POST['video_taxonomies']) && is_array($_POST['video_taxonomies'])) {
                foreach (wp_unslash($_POST['video_taxonomies']) as $tax_name => $term_ids) {
                    $video_taxonomies[sanitize_key($tax_name)] = array_map('absint', (array) wp_unslash($term_ids));
                }
            }

            $video_settings = [
                'enabled'       => isset($_POST['video_enabled']),
                'post_types'    => array_map('sanitize_key', (array) ($_POST['video_post_types'] ?? ['post', 'page'])),
                'auto_detect'   => isset($_POST['auto_detect']),
                'taxonomies'    => $video_taxonomies,
                'excluded_urls' => sanitize_textarea_field(wp_unslash($_POST['video_excluded_urls'] ?? '')),
                // This array replaces the stored option wholesale, so every
                // setting must be represented here or it is wiped on save.
                'video_url_meta_keys'       => sanitize_textarea_field(wp_unslash($_POST['video_url_meta_keys'] ?? '')),
                'video_thumbnail_meta_keys' => sanitize_textarea_field(wp_unslash($_POST['video_thumbnail_meta_keys'] ?? '')),
            ];

            // Always invalidate old cache before saving new settings
            delete_transient('metasync_vsm_' . md5('video-sitemap.xml'));

            update_option('metasync_video_sitemap_settings', $video_settings);

            if ($video_settings['enabled']) {
                $sitemap_generator->generate_video_sitemap();
                update_option('metasync_sitemap_last_generated', current_time('mysql'));
                echo '<div class="notice notice-success"><p>' . esc_html__('Video sitemap settings saved and sitemap regenerated!', 'metasync') . '</p></div>';
            } else {
                // Also remove physical file if it exists
                if (file_exists(ABSPATH . 'video-sitemap.xml')) {
                    @wp_delete_file(ABSPATH . 'video-sitemap.xml');
                }
                echo '<div class="notice notice-success"><p>' . esc_html__('Video sitemap settings saved. Sitemap cache cleared.', 'metasync') . '</p></div>';
            }
        }

        // Handle News Sitemap generate action
        if (isset($_POST['metasync_news_sitemap_nonce']) && isset($_POST['generate_news_sitemap'])) {
            check_admin_referer('metasync_news_sitemap_action', 'metasync_news_sitemap_nonce');
            $result = $sitemap_generator->generate_news_sitemap();
            if ($result) {
                echo '<div class="notice notice-success"><p>' . esc_html__('News sitemap generated successfully!', 'metasync') . '</p></div>';
            } else {
                echo '<div class="notice notice-error"><p>' . esc_html__('News sitemap generation failed. Check if it is enabled and no conflicting plugins are active.', 'metasync') . '</p></div>';
            }
        }

        // Handle Video Sitemap generate action
        if (isset($_POST['metasync_video_sitemap_nonce']) && isset($_POST['generate_video_sitemap'])) {
            check_admin_referer('metasync_video_sitemap_action', 'metasync_video_sitemap_nonce');
            $result = $sitemap_generator->generate_video_sitemap();
            if ($result) {
                echo '<div class="notice notice-success"><p>' . esc_html__('Video sitemap generated successfully!', 'metasync') . '</p></div>';
            } else {
                echo '<div class="notice notice-error"><p>' . esc_html__('Video sitemap generation failed. Check if it is enabled and no conflicting plugins are active.', 'metasync') . '</p></div>';
            }
        }

        // Handle form submissions
        if (isset($_POST['metasync_sitemap_nonce'])) {
            check_admin_referer('metasync_sitemap_action', 'metasync_sitemap_nonce');

            if (isset($_POST['generate_sitemap'])) {
                // Auto-disable other sitemap generators before generating
                $disabled_plugins = $sitemap_generator->disable_other_sitemap_generators();

                // Generate news/video sitemaps FIRST so they exist when the main sitemap builds its index
                $news_opts = get_option('metasync_news_sitemap_settings', []);
                $video_opts = get_option('metasync_video_sitemap_settings', []);
                $extras = [];
                if (!empty($news_opts['enabled'])) {
                    if ($sitemap_generator->generate_news_sitemap()) {
                        $extras[] = 'news';
                    }
                }

                // Reclaim unreferenced memory between the news and video passes
                // so the video generator starts with more headroom (they share
                // one request). Each generator already releases its own object
                // cache via clean_post_cache(), so no cache flush is needed here.
                if (function_exists('gc_collect_cycles')) {
                    gc_collect_cycles();
                }

                if (!empty($video_opts['enabled'])) {
                    if ($sitemap_generator->generate_video_sitemap()) {
                        $extras[] = 'video';
                    }
                }

                // Same inter-pass GC before the main sitemap pass begins.
                if (function_exists('gc_collect_cycles')) {
                    gc_collect_cycles();
                }

                // Generate main sitemap (its index will include news/video since they now exist)
                $result = $sitemap_generator->generate_sitemap( true );

                if (is_wp_error($result)) {
                    $error_msg = $result->get_error_message();
                    error_log('[MetaSync] Sitemap generation failed: ' . $error_msg); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
                    echo '<div class="notice notice-error"><p>' . esc_html(
                        /* translators: %s: error message. */
                        sprintf(__('Sitemap generation failed: %s', 'metasync'), $error_msg)
                    ) . '</p></div>';
                } elseif (false === $result) {
                    echo '<div class="notice notice-error"><p>' . esc_html__('Sitemap generation failed: the sitemap data could not be stored, so no sitemap is being served. Check your object cache and database write settings, then try again.', 'metasync') . '</p></div>';
                } else {
                    $message = esc_html__('Sitemap generated successfully!', 'metasync');
                    if (!empty($extras)) {
                        $message .= ' ' . sprintf(
                            /* translators: %s: list of sitemap types. */
                            esc_html__('Also generated %s sitemap(s).', 'metasync'),
                            implode(' & ', $extras)
                        );
                    }
                    if ($disabled_plugins) {
                        $message .= ' ' . esc_html__('Conflicting sitemap generators have been automatically disabled.', 'metasync');
                    }

                    // Check if robots.txt was updated
                    $robots_result = get_transient('metasync_sitemap_robots_updated');
                    if ($robots_result && $robots_result['success']) {
                        if ($robots_result['action'] === 'added') {
                            $message .= ' ' . esc_html__('Sitemap URL has been added to robots.txt.', 'metasync');
                        } elseif ($robots_result['action'] === 'updated') {
                            $message .= ' ' . esc_html__('Sitemap URL has been updated in robots.txt.', 'metasync');
                        } elseif ($robots_result['action'] === 'created') {
                            $message .= ' ' . esc_html__('robots.txt file has been created with sitemap URL.', 'metasync');
                        }
                        delete_transient('metasync_sitemap_robots_updated');
                    }

                    echo '<div class="notice notice-success"><p>' . esc_html($message) . '</p></div>';
                }
            } elseif (isset($_POST['enable_auto_update'])) {
                update_option('metasync_sitemap_auto_update', true);
                $sitemap_generator->setup_auto_update_hooks();
                echo '<div class="notice notice-success"><p>' . esc_html__('Auto-update enabled!', 'metasync') . '</p></div>';
            } elseif (isset($_POST['disable_auto_update'])) {
                update_option('metasync_sitemap_auto_update', false);
                echo '<div class="notice notice-success"><p>' . esc_html__('Auto-update disabled!', 'metasync') . '</p></div>';
            } elseif (isset($_POST['delete_general_sitemap'])) {
                $deleted = $sitemap_generator->delete_sitemap('general');

                if ($deleted) {
                    // Disable auto-update only when the general sitemap is removed
                    update_option('metasync_sitemap_auto_update', false);
                    // Re-enable WP core sitemap only if no other MetaSync sitemaps remain
                    if (!$sitemap_generator->sitemap_exists()) {
                        delete_option('metasync_disable_wp_sitemap');
                    }
                    echo '<div class="notice notice-success"><p>' . esc_html__('General sitemap deleted successfully!', 'metasync') . '</p></div>';
                } else {
                    echo '<div class="notice notice-error"><p>' . esc_html__('Failed to delete general sitemap. The files may not exist or are not writable.', 'metasync') . '</p></div>';
                }
            } elseif (isset($_POST['delete_news_sitemap'])) {
                $deleted = $sitemap_generator->delete_sitemap('news');

                if ($deleted) {
                    echo '<div class="notice notice-success"><p>' . esc_html__('News sitemap deleted successfully!', 'metasync') . '</p></div>';
                } else {
                    echo '<div class="notice notice-error"><p>' . esc_html__('Failed to delete news sitemap. The file may not exist or is not writable.', 'metasync') . '</p></div>';
                }
            } elseif (isset($_POST['delete_video_sitemap'])) {
                $deleted = $sitemap_generator->delete_sitemap('video');

                if ($deleted) {
                    echo '<div class="notice notice-success"><p>' . esc_html__('Video sitemap deleted successfully!', 'metasync') . '</p></div>';
                } else {
                    echo '<div class="notice notice-error"><p>' . esc_html__('Failed to delete video sitemap. The file may not exist or is not writable.', 'metasync') . '</p></div>';
                }
            } elseif (isset($_POST['delete_sitemap'])) {
                // Delete all sitemaps: main + news + video (handled by delete_sitemap)
                $deleted = $sitemap_generator->delete_sitemap();

                if ($deleted) {
                    // Also disable auto-update when deleting
                    update_option('metasync_sitemap_auto_update', false);
                    // Re-enable WP core sitemap so the site isn't left with zero sitemaps
                    delete_option('metasync_disable_wp_sitemap');
                    echo '<div class="notice notice-success"><p>' . esc_html__('All sitemaps deleted successfully!', 'metasync') . '</p></div>';
                } else {
                    echo '<div class="notice notice-error"><p>' . esc_html__('Failed to delete sitemaps. The files may not exist or are not writable.', 'metasync') . '</p></div>';
                }
            } elseif (isset($_POST['enable_other_sitemaps'])) {
                // Re-enable other sitemap plugins
                $enabled_plugins = $sitemap_generator->enable_other_sitemap_generators();
                if ($enabled_plugins) {
                    echo '<div class="notice notice-success"><p>' . esc_html__('Other sitemap plugins have been re-enabled successfully!', 'metasync') . '</p></div>';
                } else {
                    echo '<div class="notice notice-info"><p>' . esc_html__('No sitemap plugins were found to re-enable.', 'metasync') . '</p></div>';
                }
            }
        }

        // Get sitemap info
        $sitemap_exists = $sitemap_generator->sitemap_exists();
        $sitemap_url = $sitemap_generator->get_sitemap_url();
        $url_count = $sitemap_generator->count_urls();
        $last_generated = $sitemap_generator->get_last_generated_time();
        $auto_update_enabled = get_option('metasync_sitemap_auto_update', false);
        $active_sitemap_plugins = $sitemap_generator->check_active_sitemap_plugins();

        // Main sitemap content settings
        $sitemap_settings = get_option('metasync_sitemap_settings', [
            'post_types'    => [],
            'categories'    => [],
            'tags'          => [],
            'taxonomies'    => [],
            'excluded_urls' => '',
        ]);

        // News and video sitemap settings for tabs
        $news_settings = get_option('metasync_news_sitemap_settings', [
            'enabled'              => false,
            'post_types'           => ['post'],
            'categories'           => [],
            'tags'                 => [],
            'taxonomies'           => [],
            'excluded_urls'        => '',
            'publication_name'     => '',
            'publication_language' => '',
        ]);
        $video_settings = get_option('metasync_video_sitemap_settings', [
            'enabled'                => false,
            'post_types'             => ['post', 'page'],
            'auto_detect'            => true,
            'taxonomies'             => [],
            'excluded_urls'          => '',
            'video_url_meta_keys'       => '',
            'video_thumbnail_meta_keys' => '',
        ]);

        // A generation abandoned by the lazy regenerate-on-request path
        // records its reason in an option (record_generation_failure()).
        // There is no admin present when it happens — a crawler triggers the
        // regeneration — so this page is the reader that surfaces it. The
        // option is cleared by the next successful generation.
        if (class_exists('Metasync_Sitemap_Generator')) {
            $generation_failure = get_option(Metasync_Sitemap_Generator::FAILURE_NOTICE_OPTION, null);
            if (is_array($generation_failure) && !empty($generation_failure['message'])) {
                echo '<div class="notice notice-error"><p><strong>'
                    . esc_html__('Sitemap generation problem', 'metasync')
                    . '</strong> — '
                    . esc_html($generation_failure['message'])
                    . (!empty($generation_failure['time'])
                        ? ' ' . sprintf(
                            /* translators: %s: date and time of the failure */
                            esc_html__('(recorded %s — the previous sitemap is still being served)', 'metasync'),
                            esc_html($generation_failure['time'])
                        )
                        : '')
                    . '</p></div>';
            }

            // The deferred GraphQL-sitemap rebuild runs on cron with no
            // admin watching; when it fails (exception, empty collection,
            // refused sources, failed write) the data surface quietly stays
            // null. This is the reader that says so. Cleared by the next
            // successful rebuild.
            $rebuild_status = get_option(Metasync_Sitemap_Generator::ENTRIES_REBUILD_STATUS_OPTION, null);
            if (is_array($rebuild_status) && !empty($rebuild_status['outcome'])) {
                echo '<div class="notice notice-warning"><p><strong>'
                    . esc_html__('Headless sitemap data', 'metasync')
                    . '</strong> — '
                    . esc_html(sprintf(
                        /* translators: %s: machine-readable failure reason */
                        __('the GraphQL sitemap data could not be rebuilt (%s). It will retry on the next request.', 'metasync'),
                        $rebuild_status['outcome']
                    ))
                    . (!empty($rebuild_status['at'])
                        ? ' ' . sprintf(
                            /* translators: %s: date and time of the failure */
                            esc_html__('(recorded %s)', 'metasync'),
                            esc_html($rebuild_status['at'])
                        )
                        : '')
                    . '</p></div>';
            }

            // Headless discoverability: the GraphQL sitemap surface is invisible
            // unless this page points at it. Keep the guide concise and gated on
            // the same conditions that register the field.
            if (class_exists('Metasync_Headless_Config')
                && Metasync_Headless_Config::is_enabled()
                && function_exists('register_graphql_field')
                && $sitemap_generator->is_sitemap_enabled()) {
                echo '<div class="notice notice-info metasync-headless-sitemap-notice">'
                    . '<p><strong>'
                    . esc_html__('Headless sitemap integration', 'metasync')
                    . '</strong></p>'
                    . '<p>'
                    . esc_html__('Headless mode is active. Your frontend can query the sitemap through WPGraphQL using the metasyncSitemap field. The response contains the complete URL list, with last-modified dates, using frontend-domain URLs.', 'metasync')
                    . '</p>'
                    . '<details style="margin:8px 0 4px 0;">'
                    . '<summary style="cursor:pointer; font-weight:600;">'
                    . esc_html__('View integration details', 'metasync')
                    . '</summary>'
                    . '<p style="margin:10px 0 4px 0;">'
                    . esc_html__('Send this query to your site’s GraphQL endpoint:', 'metasync')
                    . ' <code>…/graphql</code></p>'
                    . '<pre style="background:#f6f7f7; border:1px solid #dcdcde; border-radius:3px; padding:10px 12px; margin:6px 0 10px; overflow:auto;"><code>{ metasyncSitemap { loc lastmod } }</code></pre>'
                    . '<p style="margin:4px 0 2px 0;">'
                    . '<strong>' . esc_html__('Important:', 'metasync') . '</strong> '
                    . esc_html__('A null response means the sitemap data is temporarily unavailable. Keep the frontend’s last known copy and do not replace it with an empty sitemap.', 'metasync')
                    . '</p></details></div>';
            }
        }

        // Load view
        require_once plugin_dir_path(dirname(__FILE__)) . 'views/metasync-xml-sitemap.php';
    }

    /**
     * Custom Pages page callback
     */
    public function create_admin_custom_pages_page()
    {
        Metasync_Admin_Pages::get_instance($this)->create_admin_custom_pages_page();
    }

    /**
     * 404 Monitor page callback
     */
    public function create_admin_404_monitor_page()
    {
        Metasync_Admin_Pages::get_instance($this)->create_admin_404_monitor_page();
    }

    /**
     * AI Agents (MCP) page callback
     */
    public function create_admin_mcp_keys_page()
    {
        Metasync_Admin_Pages::get_instance($this)->create_admin_mcp_keys_page();
    }

    /**
     * SEO Health dashboard page callback
     */
    public function create_admin_seo_health_page()
    {
        require_once plugin_dir_path(__FILE__) . 'class-metasync-seo-health.php';
        Metasync_SEO_Health::get_instance()->render_page();
    }

    /**
     * Site Verification page callback
     */
    public function create_admin_search_engine_verification_page()
    {
        Metasync_Admin_Pages::get_instance($this)->create_admin_search_engine_verification_page();
    }

    /**
     * Local Business page callback
     */
    public function create_admin_local_business_page()
    {
        Metasync_Admin_Pages::get_instance($this)->create_admin_local_business_page();
    }

    /**
     * Code Snippets page callback
     */
    public function create_admin_code_snippets_page()
    {
        Metasync_Admin_Pages::get_instance($this)->create_admin_code_snippets_page();
    }

    /**
     * Schema Markup settings page callback
     */
    public function create_admin_schema_markup_page()
    {
        Metasync_Admin_Pages::get_instance($this)->create_admin_schema_markup_page();
    }

    /**
     * Breadcrumbs settings page callback
     */
    public function create_admin_breadcrumbs_page()
    {
        Metasync_Admin_Pages::get_instance($this)->create_admin_breadcrumbs_page();
    }

    /**
     * Google Console page callback
     */
    public function create_admin_google_console_page()
    {
        $this->render_layout_open('Google Console', 'google_console', 'View Google Search Console data and manage indexing requests.');
        $service_info = function_exists('google_index_direct') ? google_index_direct()->get_service_account_info() : ['error' => 'Module not loaded'];
        $is_configured = !isset($service_info['error']);
        include_once plugin_dir_path(dirname(__FILE__)) . 'views/metasync-google-console.php';
        $this->render_layout_close();
    }

    /**
     * Bing Console page callback
     */
    public function create_admin_bing_console_page()
    {
        $this->render_layout_open('Bing Console', 'bing_console', 'Submit URLs to Bing for instant indexing via IndexNow.');
        require_once plugin_dir_path(dirname(__FILE__)) . 'bing-index/class-metasync-bing-instant-index.php';
        $bing_instant_index = new Metasync_Bing_Instant_Index();
        $bing_instant_index->show_bing_instant_indexing_console();
        $this->render_layout_close();
    }

    /**
     * Global Options page callback
     */
    public function create_admin_global_settings_page()
    {
        Metasync_Admin_Pages::get_instance($this)->create_admin_global_settings_page();
    }

    /**
     * Common Meta Options page callback
     */
    public function create_admin_common_meta_settings_page()
    {
        Metasync_Admin_Pages::get_instance($this)->create_admin_common_meta_settings_page();
    }

    /**
     * Social meta page callback
     */
    public function create_admin_social_meta_page()
    {
        Metasync_Admin_Pages::get_instance($this)->create_admin_social_meta_page();
    }


    /**
     * Indexation Control page callback
     */
    public function create_admin_seo_controls_page()
    {
        Metasync_Admin_Pages::get_instance($this)->create_admin_seo_controls_page();
    }

    /**
     * redirection page callback with tabs
     */
    public function create_admin_redirections_page()
    {
        Metasync_Redirections_Admin::get_instance($this->db_redirection, $this)->create_admin_redirections_page();
    }

    /**
     * Display transient error/success messages for redirections
     */
    public function display_redirection_messages()
    {
        Metasync_Redirections_Admin::get_instance($this->db_redirection, $this)->display_redirection_messages();
    }

    /**
     * Display admin notice when batch processing was deferred due to high CPU load.
     * Reads transient set by Metasync_CPU_Monitor::record_deferral() and clears it.
     */
    public function display_cpu_deferral_notice()
    {
        $data = get_transient( Metasync_CPU_Monitor::DEFER_NOTICE_TRANSIENT );
        if ( ! $data || ! is_array( $data ) ) {
            return;
        }
        delete_transient( Metasync_CPU_Monitor::DEFER_NOTICE_TRANSIENT );
        echo '<div class="notice notice-warning is-dismissible"><p>';
        printf(
            /* translators: 1: plugin name, 2: current load, 3: threshold, 4: core count */
            esc_html__( '%1$s: Batch processing was deferred — server CPU load (%2$s) exceeded the threshold (%3$s on %4$s cores). Processing will resume automatically.', 'metasync' ),
            esc_html( Metasync::get_effective_plugin_name() ),
            esc_html( $data['load'] ),
            esc_html( $data['threshold'] ),
            esc_html( $data['cores'] )
        );
        echo '</p></div>';
    }

    /**
     * Display info notice when another SEO plugin also generates /llms.txt.
     *
     * MetaSync always serves its own version when enabled (priority 1). This
     * notice simply informs the admin that another plugin was detected.
     */
    public function display_llms_txt_conflict_notice()
    {
        if (!get_transient('metasync_llms_conflict')) {
            return;
        }
        echo '<div class="notice notice-info is-dismissible"><p>';
        /* translators: %s: effective plugin name (whitelabel-aware). */
        echo esc_html(sprintf(__('Note: Another SEO plugin (Yoast, Rank Math, or AIOSEO) may also be generating /llms.txt. %s\'s version takes priority when enabled.', 'metasync'), Metasync::get_effective_plugin_name()));
        echo '</p></div>';
    }

    /**
     * AJAX handler for updating database structure
     */
    public function ajax_update_db_structure()
    {
        Metasync_Admin_Ajax::instance()->ajax_update_db_structure();
    }

    /**
     * AJAX handler to save wizard progress
     *
     * @since    1.0.0
     */
    public function ajax_save_wizard_progress()
    {
        Metasync_Admin_Ajax::instance()->ajax_save_wizard_progress();
    }

    /**
     * AJAX handler to complete wizard
     *
     * @since    1.0.0
     */
    public function ajax_complete_wizard()
    {
        Metasync_Admin_Ajax::instance()->ajax_complete_wizard();
    }

    /**
     * AJAX handler to validate robots.txt content
     */
    public function ajax_validate_robots()
    {
        Metasync_Admin_Ajax::instance()->ajax_validate_robots();
    }

    /**
     * AJAX handler to get default robots.txt content
     */
    public function ajax_get_default_robots()
    {
        Metasync_Admin_Ajax::instance()->ajax_get_default_robots();
    }

    /**
     * AJAX handler to preview robots.txt backup content
     */
    public function ajax_preview_robots_backup()
    {
        Metasync_Admin_Ajax::instance()->ajax_preview_robots_backup();
    }

    /**
     * AJAX handler to delete robots.txt backup
     */
    public function ajax_delete_robots_backup()
    {
        Metasync_Admin_Ajax::instance()->ajax_delete_robots_backup();
    }

    /**
     * AJAX handler to restore robots.txt backup
     */
    public function ajax_restore_robots_backup()
    {
        Metasync_Admin_Ajax::instance()->ajax_restore_robots_backup();
    }

    /**
     * AJAX handler to fetch a paginated page of robots.txt backups
     */
    public function ajax_get_robots_backups()
    {
        Metasync_Admin_Ajax::instance()->ajax_get_robots_backups();
    }


    /**
     * AJAX handler for testing host blocking with GET request
     */
    public function ajax_test_host_blocking_get()
    {
        Metasync_Admin_Ajax::instance()->ajax_test_host_blocking_get();
    }

    /**
     * AJAX handler for testing host blocking with POST request
     */
    public function ajax_test_host_blocking_post()
    {
        Metasync_Admin_Ajax::instance()->ajax_test_host_blocking_post();
    }

    /**
     * Register REST API endpoint for ping
     */
    public function register_ping_rest_endpoint()
    {
        register_rest_route('metasync/v1', '/ping', array(
            'methods' => array('GET', 'POST'),
            'callback' => array($this, 'handle_ping_rest_endpoint'),
            'permission_callback' => '__return_true',
            'args' => array(
                'test' => array(
                    'description' => 'Optional test parameter',
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                ),
            ),
        ));
    }

    /**
     * Handle REST API ping endpoint
     */
    public function handle_ping_rest_endpoint($request)
    {
        // Get request method
        $method = $request->get_method();
        
        // Prepare response data
        $response_data = array(
            'response' => 'pong',
            'method' => $method,
            'timestamp' => current_time('mysql'),
            'site_url' => home_url(),
            'plugin_version' => METASYNC_VERSION
        );
        
        // Add request data for POST requests
        if ($method === 'POST') {
            $body = $request->get_body();
            if (!empty($body)) {
                $response_data['received_data'] = json_decode($body, true);
            }
            
            // Add any query parameters
            $params = $request->get_params();
            if (!empty($params)) {
                $response_data['query_params'] = $params;
            }
        }
        
        // Add test parameter if provided
        $test_param = $request->get_param('test');
        if (!empty($test_param)) {
            $response_data['test_param'] = $test_param;
        }
        
        return new WP_REST_Response($response_data, 200);
    }

    /**
     * Site error logs page callback
     */

    public function create_admin_error_logs_page()
    {
        Metasync_Admin_Pages::get_instance($this)->create_admin_error_logs_page();
    }

    /**
     * Compatibility page callback
     */
    public function create_admin_compatibility_page()
    {
        Metasync_Compatibility_Checker::instance()->create_admin_compatibility_page($this);
    }

    /**
     * Sync Log page callback
     */
    public function create_admin_sync_log_page()
    {
        // Classes are now autoloaded

        $sync_db = new Metasync_Sync_History_Database();

        // Handle AJAX requests for sync log data
        if (wp_doing_ajax()) {
            $this->handle_sync_log_ajax();
            return;
        }

        // Get pagination parameters
        $page = isset($_GET['paged']) ? max(1, intval($_GET['paged'])) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter and pagination values for the sync log
        $per_page = Metasync_Per_Page_Helper::resolve('sync_log', 10);
        $offset = ($page - 1) * $per_page;

        // Get filters
        $filters = [
            // UI exposes date_range and status only. We compute date_from/date_to based on date_range
            'date_range' => isset($_GET['date_range']) ? sanitize_text_field(wp_unslash($_GET['date_range'])) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter and pagination values for the sync log
            'status' => isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter and pagination values for the sync log
        ];

        // Map date_range to concrete date_from/date_to for DB queries
        $date_range = $filters['date_range'];
        $wp_now_ts = current_time('timestamp');
        $date_from = '';
        $date_to = '';

        if (!empty($date_range)) {
            // End boundary is now by default
            $date_to = gmdate('Y-m-d H:i:s', $wp_now_ts);

            if ($date_range === 'today') {
                $start_ts = strtotime('today', $wp_now_ts);
                $date_from = gmdate('Y-m-d H:i:s', $start_ts);
            } elseif ($date_range === 'yesterday') {
                $start_ts = strtotime('yesterday', $wp_now_ts);
                $end_ts = strtotime('today', $wp_now_ts) - 1; // end of yesterday
                $date_from = gmdate('Y-m-d H:i:s', $start_ts);
                $date_to = gmdate('Y-m-d H:i:s', $end_ts);
            } elseif ($date_range === 'this_week') {
                $start_of_week = (int) get_option('start_of_week', 1); // 0=Sun, 1=Mon
                $day_of_week = (int) gmdate('w', $wp_now_ts); // 0=Sun..6=Sat
                // Convert start_of_week to PHP's 0..6 where 0=Sunday
                $delta_days = ($day_of_week - $start_of_week + 7) % 7;
                $start_ts = strtotime('-' . $delta_days . ' days', strtotime('today', $wp_now_ts));
                $date_from = gmdate('Y-m-d H:i:s', $start_ts);
            } elseif ($date_range === 'this_month') {
                $start_ts = strtotime(gmdate('Y-m-01 00:00:00', $wp_now_ts));
                $date_from = gmdate('Y-m-d H:i:s', $start_ts);
            } elseif ($date_range === 'all') {
                // no bounds
            }
        }

        if (!empty($date_from)) {
            $filters['date_from'] = $date_from;
        }
        if (!empty($date_to)) {
            $filters['date_to'] = $date_to;
        }

        // Remove empty filters
        $filters = array_filter($filters);

        // Get sync history records
        $sync_records = $sync_db->getAllRecords($per_page, $offset, $filters);
        $total_records = $sync_db->get_count($filters);
        $total_pages = ceil($total_records / $per_page);

        // Get statistics
        $stats = $sync_db->get_statistics();

        $this->render_layout_open('Changes Log', 'sync_log', 'Track recent content synchronizations and changes from external tools.');
        ?>
            <div class="dashboard-card">
                <div class="sync-log-header">
                    <div class="sync-log-title-section">
                        <?php
                        // The page title and description are already rendered by
                        // render_layout_open() above. Repeating them here printed
                        // "Changes Log" twice on screen, so the card keeps only the
                        // retention hint — the one piece of copy the layout header
                        // does not carry.
                        ?>
                        <p style="color: var(--dashboard-text-secondary); margin-top: 0; margin-bottom: 0;">
                            <?php
                            // No opacity here: this used to be a de-emphasised
                            // aside trailing a full-contrast sentence, but it is
                            // now the card's only copy. At 12px/.75 it composites
                            // to 4.28:1 on the card background, under the 4.5:1
                            // AA floor; at full strength it reads 6.52:1.
                            ?>
                            <span style="font-size:13px;">Records are automatically removed after 90 days.</span>
                        </p>
                    </div>

                    <!-- Filters + Clear Log button - Right aligned -->
                    <div class="sync-log-filters" style="display:flex;align-items:center;gap:10px;">
                        <button type="button" id="metasync-clear-sync-log-btn"
                                style="background:#dc3545;color:#fff;border:none;padding:6px 14px;border-radius:4px;cursor:pointer;font-size:13px;"
                                data-nonce="<?php echo esc_attr(wp_create_nonce('metasync_clear_sync_log')); ?>">
                            🗑 Clear Log
                        </button>
                        <form method="get" class="sync-filters-form" onchange="this.submit()" style="display:flex;flex-direction:row;align-items:center;gap:12px;flex-wrap:nowrap;">
                            <input type="hidden" name="page" value="<?php echo esc_attr(sanitize_key(wp_unslash($_GET['page']))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter and pagination values for the sync log ?>">

                            <select name="date_range" class="sync-filter-select">
                                <option value="all" <?php selected($filters['date_range'] ?? 'all', 'all'); ?>> All Time</option>
                                <option value="today" <?php selected($filters['date_range'] ?? '', 'today'); ?>>Today</option>
                                <option value="yesterday" <?php selected($filters['date_range'] ?? '', 'yesterday'); ?>>Yesterday</option>
                                <option value="this_week" <?php selected($filters['date_range'] ?? '', 'this_week'); ?>>This week</option>
                                <option value="this_month" <?php selected($filters['date_range'] ?? '', 'this_month'); ?>>This month</option>
                            </select>

                            <select name="status" class="sync-filter-select">
                                <option value="" <?php selected($filters['status'] ?? '', ''); ?>>Status Filter</option>
                                <option value="published" <?php selected($filters['status'] ?? '', 'published'); ?>>Published</option>
                                <option value="draft" <?php selected($filters['status'] ?? '', 'draft'); ?>>Draft</option>
                            </select>
                        </form>
                    </div>
                </div>

                <!-- Sync History List -->
                <div class="sync-log-list">
                    <?php if (empty($sync_records)): ?>
                        <div class="sync-log-empty">
                            <div class="sync-log-empty-icon"><span class="dashicons dashicons-media-default" style="font-size:48px;width:48px;height:48px;color:var(--dashboard-text-secondary);"></span></div>
                            <h2>No sync records found</h2>
                            <p>Sync records will appear here when content/pages receive new updates.</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($sync_records as $record): ?>
                            <div class="sync-log-item">
                                <div class="sync-log-icon">
                                    <div class="sync-icon-circle">
                                        <span class="sync-icon"><?php echo Metasync_MCP_Sync_Logger::is_mcp_source($record->source) ? '<span class="dashicons dashicons-admin-users" style="font-size:16px;width:16px;height:16px;"></span>' : '<span class="dashicons dashicons-media-default" style="font-size:16px;width:16px;height:16px;"></span>'; ?></span>
                                    </div>
                                </div>

                                <div class="sync-log-content">
                                    <div class="sync-log-title"><?php echo esc_html($record->title); ?>
                                    <?php if (!empty($record->url)): ?>
                                        <a href="<?php echo esc_url($record->url); ?>" target="_blank" rel="noopener" title="Open URL" style="margin-left:8px; text-decoration:none;"><span class="dashicons dashicons-external" style="font-size:14px;width:14px;height:14px;vertical-align:middle;"></span></a>
                                    <?php endif; ?>
                                    </div>
                                    <div class="sync-log-meta">
                                        <?php echo esc_html( $this->time_elapsed_string($record->created_at) ); ?>
                                        <?php if (!empty($record->source)): ?>
                                            &nbsp;·&nbsp;<span style="opacity:.7;"><?php echo esc_html($record->source); ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <div class="sync-log-status" style="display:flex;align-items:center;gap:8px;">
                                    <?php
                                        $st = (string) $record->status;
                                        $b_label = ucfirst($st); $b_bg = '#6b7280'; $b_icon = 'dashicons-info-outline';
                                        if ($st === 'published' || $st === 'publish' || $st === 'success' || $st === 'partial') { $b_label = 'Published'; $b_bg = '#16a34a'; $b_icon = 'dashicons-yes'; }
                                        elseif ($st === 'updated') { $b_label = 'Updated'; $b_bg = '#0d9488'; $b_icon = 'dashicons-update'; }
                                        elseif ($st === 'failed' || $st === 'conflict' || $st === 'locked') { $b_label = 'Not imported'; $b_bg = '#64748b'; $b_icon = 'dashicons-minus'; }
                                        elseif ($st === 'draft') { $b_label = 'Draft'; $b_bg = '#6b7280'; $b_icon = 'dashicons-info-outline'; }
                                    ?>
                                    <span class="sync-status-badge" style="display:inline-flex;align-items:center;gap:4px;background:<?php echo esc_attr($b_bg); ?>;color:#fff;padding:3px 10px;border-radius:12px;font-size:12px;font-weight:600;line-height:1;">
                                        <span class="dashicons <?php echo esc_attr($b_icon); ?>" style="font-size:14px;width:14px;height:14px;line-height:14px;"></span>
                                        <?php echo esc_html($b_label); ?>
                                    </span>
                                    <?php if (Metasync_MCP_Sync_Logger::is_mcp_source($record->source)): ?>
                                        <button type="button"
                                                class="metasync-rollback-btn"
                                                data-id="<?php echo esc_attr($record->id); ?>"
                                                data-nonce="<?php echo esc_attr(wp_create_nonce('metasync_rollback_mcp_change')); ?>"
                                                style="background:none;border:1px solid #aaa;border-radius:4px;padding:3px 8px;cursor:pointer;font-size:12px;color:inherit;"
                                                title="Rollback this MCP change">
                                            ↩ Rollback
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <!-- Pagination -->
                <div class="sync-log-pagination">
                    <div class="sync-log-pagination-info">
                        Total records: <?php echo intval( $total_records ); ?><?php if ($total_records > 0): ?> | Showing <?php echo intval( $offset ) + 1; ?>-<?php echo intval( min($offset + $per_page, $total_records) ); ?><?php endif; ?>
                        <?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper returns a complete escaped selector element.
                        echo Metasync_Per_Page_Helper::render_selector('sync_log', absint($per_page)); ?>
                    </div>

                    <?php if ($total_pages > 1): ?>
                        <div class="sync-log-pagination-controls">
                            <?php if ($page > 1): ?>
                                <a href="?page=<?php echo esc_attr(sanitize_key(wp_unslash($_GET['page']))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter and pagination values for the sync log ?>&paged=<?php echo intval( $page ) - 1; ?><?php echo esc_html( $this->build_filter_query_string($filters) ); ?>" class="sync-pagination-btn">‹</a>
                            <?php endif; ?>

                            <?php for ($i = max(1, $page - 2); $i <= min($total_pages, $page + 2); $i++): ?>
                                <a href="?page=<?php echo esc_attr(sanitize_key(wp_unslash($_GET['page']))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter and pagination values for the sync log ?>&paged=<?php echo intval( $i ); ?><?php echo esc_html( $this->build_filter_query_string($filters) ); ?>"
                                   class="sync-pagination-btn <?php echo $i === $page ? 'active' : ''; ?>"><?php echo intval( $i ); ?></a>
                            <?php endfor; ?>

                            <?php if ($page < $total_pages): ?>
                                <a href="?page=<?php echo esc_attr(sanitize_key(wp_unslash($_GET['page']))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter and pagination values for the sync log ?>&paged=<?php echo intval( $page ) + 1; ?><?php echo esc_html( $this->build_filter_query_string($filters) ); ?>" class="sync-pagination-btn">›</a>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        <?php $this->render_layout_close(); ?>

        <script>
        (function () {
            // ── Clear Log ──────────────────────────────────────────────
            var clearBtn = document.getElementById('metasync-clear-sync-log-btn');
            if (clearBtn) {
                clearBtn.addEventListener('click', function () {
                    if (!confirm('Are you sure you want to permanently delete all sync log records? This cannot be undone.')) {
                        return;
                    }
                    clearBtn.disabled = true;
                    clearBtn.textContent = 'Clearing…';
                    var data = new FormData();
                    data.append('action', 'metasync_clear_sync_log');
                    data.append('nonce', clearBtn.dataset.nonce);
                    fetch(ajaxurl, { method: 'POST', body: data })
                        .then(function (r) { return r.json(); })
                        .then(function (resp) {
                            if (resp.success) {
                                window.location.reload();
                            } else {
                                alert(resp.data && resp.data.message ? resp.data.message : 'Failed to clear log.');
                                clearBtn.disabled = false;
                                clearBtn.textContent = '🗑 Clear Log';
                            }
                        })
                        .catch(function () {
                            alert('Request failed. Please try again.');
                            clearBtn.disabled = false;
                            clearBtn.textContent = '🗑 Clear Log';
                        });
                });
            }

            // ── Rollback ───────────────────────────────────────────────
            document.querySelectorAll('.metasync-rollback-btn').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    if (!confirm('Rollback this MCP change to its previous state?')) {
                        return;
                    }
                    btn.disabled = true;
                    btn.textContent = '…';
                    var data = new FormData();
                    data.append('action', 'metasync_rollback_mcp_change');
                    data.append('nonce', btn.dataset.nonce);
                    data.append('sync_history_id', btn.dataset.id);
                    fetch(ajaxurl, { method: 'POST', body: data })
                        .then(function (r) { return r.json(); })
                        .then(function (resp) {
                            if (resp.success) {
                                btn.textContent = '✓ Done';
                                btn.style.color = 'green';
                            } else {
                                alert(resp.data && resp.data.message ? resp.data.message : 'Rollback failed.');
                                btn.disabled = false;
                                btn.textContent = '↩ Rollback';
                            }
                        })
                        .catch(function () {
                            alert('Request failed. Please try again.');
                            btn.disabled = false;
                            btn.textContent = '↩ Rollback';
                        });
                });
            });
        })();
        </script>
        <?php
    }
    /**
     * Build filter query string for pagination
     */
    private function build_filter_query_string($filters)
    {
        $query_parts = [];
        foreach ($filters as $key => $value) {
            if (!empty($value)) {
                $query_parts[] = $key . '=' . urlencode($value);
            }
        }

        // Preserve the user-selected results-per-page value across page
        // navigation so a non-default page size survives clicking a page link.
        $per_page_key = Metasync_Per_Page_Helper::request_key('sync_log');
        if (isset($_GET[$per_page_key])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, allow-listed per-page value for links
            $per_page = (int) $_GET[$per_page_key]; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, allow-listed per-page value for links
            if (in_array($per_page, Metasync_Per_Page_Helper::allowed_values(), true)) {
                $query_parts[] = $per_page_key . '=' . $per_page;
            }
        }

        return !empty($query_parts) ? '&' . implode('&', $query_parts) : '';
    }

    /**
     * Handle AJAX requests for sync log data
     */
    private function handle_sync_log_ajax()
    {
        // This can be used for future AJAX functionality like real-time updates
        wp_die();
    }

    /**
     * AJAX: Clear all Sync Log records (admin-only, nonce protected).
     */
    public function ajax_clear_sync_log()
    {
        check_ajax_referer('metasync_clear_sync_log', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
        }

        $sync_db = new Metasync_Sync_History_Database();
        $sync_db->clear_logs();

        wp_send_json_success(['message' => 'Sync log cleared successfully.']);
    }

    /**
     * AJAX: Rollback a single MCP Client sync history entry.
     */
    public function ajax_rollback_mcp_change()
    {
        check_ajax_referer('metasync_rollback_mcp_change', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
        }

        $id = isset($_POST['sync_history_id']) ? intval($_POST['sync_history_id']) : 0;
        if (!$id) {
            wp_send_json_error(['message' => 'Invalid sync history ID.']);
        }

        $result = Metasync_MCP_Sync_Logger::rollback($id);

        if ($result['success']) {
            wp_send_json_success(['message' => $result['message']]);
        } else {
            wp_send_json_error(['message' => $result['message']]);
        }
    }

    /**
     * Capability gate shared by the MCP client key AJAX handlers.
     */
    private function user_can_manage_mcp_keys()
    {
        require_once plugin_dir_path(dirname(__FILE__)) . 'wp-mcp-server/class-metasync-mcp-keys.php';

        return current_user_can('manage_options')
            && Metasync::current_user_has_plugin_access()
            && Metasync_Access_Control::user_can_access('hide_mcp');
    }

    /**
     * AJAX: Create an MCP client key. The plaintext token is returned
     * exactly once and never stored.
     */
    public function ajax_create_mcp_key()
    {
        check_ajax_referer('metasync_mcp_keys', 'nonce');

        if (!$this->user_can_manage_mcp_keys()) {
            wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'wp-mcp-server/class-metasync-mcp-keys.php';

        $name   = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
        $access = isset($_POST['access']) ? sanitize_key(wp_unslash($_POST['access'])) : Metasync_MCP_Keys::ACCESS_READ;
        $expiry = isset($_POST['expiry']) ? sanitize_key(wp_unslash($_POST['expiry'])) : '90';
        $custom_days = isset($_POST['expiry_days']) && is_string($_POST['expiry_days'])
            ? wp_unslash($_POST['expiry_days'])
            : null;

        $before_count = count(Metasync_MCP_Keys::get_all_keys());
        $created = Metasync_MCP_Keys::create_key($name, $access, $expiry, get_current_user_id(), $custom_days);

        // Enum-only properties: the key name, token, mask and ID never leave the site.
        $track_access = in_array($access, [Metasync_MCP_Keys::ACCESS_READ, Metasync_MCP_Keys::ACCESS_FULL], true) ? $access : 'invalid';
        $track_expiry = in_array($expiry, ['15', '30', '90', '365', 'custom'], true) ? $expiry : 'invalid';

        if (is_wp_error($created)) {
            $error_code = $created->get_error_code();
            Metasync_PostHog::feature_once('mcp_key_create_failed', array(
                'error_code' => in_array($error_code, ['mcp_key_invalid_name', 'mcp_key_invalid_expiry', 'mcp_key_invalid_owner', 'mcp_key_storage_failed'], true) ? $error_code : 'other',
                'access_level' => $track_access,
                'expiry_choice' => $track_expiry,
            ), (string) $error_code, HOUR_IN_SECONDS);
            $status = is_array($created->get_error_data()) && isset($created->get_error_data()['status'])
                ? $created->get_error_data()['status']
                : 400;
            wp_send_json_error(['message' => $created->get_error_message()], $status);
        }

        $expiry_days = Metasync_MCP_Keys::expiry_choice_to_days($expiry, $custom_days);
        Metasync_PostHog::feature('mcp_key_created', array(
            'access_level' => $track_access,
            'expiry_choice' => $track_expiry,
            'expiry_days' => is_int($expiry_days) ? $expiry_days : 0,
            'is_first_key' => $before_count === 0,
            'keys_total' => $before_count + 1,
            'is_https' => is_ssl(),
        ));

        wp_send_json_success([
            'id'      => $created['id'],
            'token'   => $created['token'],
            'name'    => $name,
            'mask'    => Metasync_MCP_Keys::key_mask((object) ['key_last4' => substr($created['token'], -4)]),
        ]);
    }

    /**
     * AJAX: Revoke an MCP client key immediately.
     */
    public function ajax_revoke_mcp_key()
    {
        check_ajax_referer('metasync_mcp_keys', 'nonce');

        if (!$this->user_can_manage_mcp_keys()) {
            wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'wp-mcp-server/class-metasync-mcp-keys.php';

        $id = isset($_POST['key_id']) ? absint($_POST['key_id']) : 0;
        if (!$id) {
            wp_send_json_error(['message' => 'Invalid key ID.']);
        }

        $row = Metasync_MCP_Keys::get_key($id);

        if (!Metasync_MCP_Keys::revoke_key($id)) {
            wp_send_json_error(['message' => 'Could not revoke the key.'], 500);
        }

        // Only a row that existed and was still active counts as a revoke.
        if ($row && $row->status !== 'revoked') {
            $created_ts = strtotime($row->created_at . ' UTC');
            Metasync_PostHog::feature('mcp_key_revoked', array(
                'access_level' => $row->access_level === Metasync_MCP_Keys::ACCESS_FULL ? 'full' : 'read',
                'key_age_days' => $created_ts ? max(0, (int) floor((time() - $created_ts) / DAY_IN_SECONDS)) : 0,
                'never_used' => empty($row->last_used_at) || $row->last_used_at === '0000-00-00 00:00:00',
                'was_expired' => Metasync_MCP_Keys::is_expired_row($row),
            ));
        }

        wp_send_json_success(['message' => 'Key revoked.']);
    }

    /**
     * AJAX: record a client-side step on the AI Agents page (copy, client tab,
     * reveal closed). Enum values only; nothing the user typed is accepted.
     */
    public function ajax_track_mcp_ui()
    {
        check_ajax_referer('metasync_mcp_keys', 'nonce');

        if (!$this->user_can_manage_mcp_keys()) {
            wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
        }

        $step = isset($_POST['step']) ? sanitize_key(wp_unslash($_POST['step'])) : '';
        $value = isset($_POST['value']) ? sanitize_key(wp_unslash($_POST['value'])) : '';
        $session = isset($_POST['session']) ? sanitize_key(wp_unslash($_POST['session'])) : '';

        $targets = ['endpoint', 'key', 'snippet_claude_code', 'snippet_cursor', 'other_url', 'other_header_name', 'other_header_value'];
        $clients = ['claude_code', 'cursor', 'other'];
        // Server-side identity only: a caller-chosen session must not widen the window.
        $dedupe_base = 'u' . get_current_user_id();

        if ($step === 'copy' && in_array($value, $targets, true)) {
            Metasync_PostHog::feature_once('mcp_key_copied', array('target' => $value), $dedupe_base . '|' . $value, 15 * MINUTE_IN_SECONDS);
        } elseif ($step === 'client' && in_array($value, $clients, true)) {
            Metasync_PostHog::feature_once('mcp_client_selected', array('client' => $value), $dedupe_base . '|' . $value, 15 * MINUTE_IN_SECONDS);
        } elseif ($step === 'done') {
            $flags = array_filter(explode('-', $value));
            Metasync_PostHog::feature_once('mcp_key_reveal_closed', array(
                'copied_key' => in_array('key', $flags, true),
                'copied_snippet' => in_array('snippet', $flags, true),
            ), $dedupe_base, 15 * MINUTE_IN_SECONDS);
        } else {
            wp_send_json_error(['message' => 'Unknown step.'], 400);
        }

        wp_send_json_success();
    }

    /**
     * Render compatibility sections
     */
    private function render_compatibility_sections()
    {
        Metasync_Compatibility_Checker::instance()->render_compatibility_sections();
    }

    /**
     * Render Page Builders section
     */
    private function render_page_builders_section()
    {
        Metasync_Compatibility_Checker::instance()->render_page_builders_section();
    }

    /**
     * Render SEO Plugins section
     */
    private function render_seo_plugins_section()
    {
        Metasync_Compatibility_Checker::instance()->render_seo_plugins_section();
    }

    /**
     * Render Cache Plugins section
     */
    private function render_cache_plugins_section()
    {
        Metasync_Compatibility_Checker::instance()->render_cache_plugins_section();
    }

    /**
     * Render Lock Section button for protected tabs
     *
     * @param string $tab The tab identifier (general, whitelabel, advanced)
     */
    private function render_lock_button($tab)
    {
        Metasync_Compatibility_Checker::instance()->render_lock_button($tab);
    }

    /**
     * Get Page Builders compatibility information
     */
    private function get_page_builders_compatibility()
    {
        return Metasync_Compatibility_Checker::instance()->get_page_builders_compatibility();
    }

    /**
     * Get SEO Plugins compatibility information
     */
    private function get_seo_plugins_compatibility()
    {
        return Metasync_Compatibility_Checker::instance()->get_seo_plugins_compatibility();
    }

    /**
     * Get Cache Plugins compatibility information
     */
    private function get_cache_plugins_compatibility()
    {
        return Metasync_Compatibility_Checker::instance()->get_cache_plugins_compatibility();
    }

    /**
     * Check if a plugin is installed and active
     * @deprecated Use get_plugin_status() instead
     */
    private function is_plugin_installed($plugin_file)
    {
        return Metasync_Compatibility_Checker::instance()->is_plugin_installed($plugin_file);
    }

    /**
     * Get detailed plugin status (installed and/or active)
     * Checks multiple plugin file paths (e.g., free and premium versions)
     *
     * @param array $plugin_files Array of plugin file paths to check (e.g., ['free/plugin.php', 'pro/plugin.php'])
     * @param bool $is_core Whether this is a WordPress core feature (always installed/active)
     * @param string $theme_name Optional theme name to check if it's a theme instead of plugin
     * @return array ['is_installed' => bool, 'is_active' => bool, 'active_version' => string|null]
     */
    private function get_plugin_status($plugin_files, $is_core = false, $theme_name = null)
    {
        return Metasync_Compatibility_Checker::instance()->get_plugin_status($plugin_files, $is_core, $theme_name);
    }


    /**
     * Get plugin logo URL (optimized for performance)
     */
    private function get_plugin_logo($plugin_key, $type)
    {
        return Metasync_Compatibility_Checker::instance()->get_plugin_logo($plugin_key, $type);
    }


    public function creat_error_Logs_List()
    {
        Metasync_Admin_Pages::get_instance($this)->creat_error_Logs_List();
    }

    /**
     * Site error logs page callback
     */
    public function create_admin_heartbeat_error_logs_page()
    {
        Metasync_Admin_Pages::get_instance($this)->create_admin_heartbeat_error_logs_page();
    }


    /**
     * Handle session management early for whitelabel functionality
     */
    private function handle_session_management_early()
    {
        Metasync_Connect_Manager::instance()->handle_session_management_early();
    }

    private function handle_whitelabel_session_logic()
    {
        Metasync_Connect_Manager::instance()->handle_whitelabel_session_logic();
    }

    private function handle_whitelabel_password_early()
    {
        Metasync_Connect_Manager::instance()->handle_whitelabel_password_early();
    }

    /**
     * Get accordion sections configuration for General Settings
     *
     * @return array Accordion sections with field IDs, icons, and descriptions
     */
    private function get_accordion_sections_config() {
        return Metasync_Settings_Fields::instance()->get_accordion_sections_config();
    }

    /**
     * Get accordion sections configuration for Advanced Settings Tab
     *
     * @return array Accordion sections configuration
     */
    private function get_advanced_accordion_config() {
        return Metasync_Settings_Fields::instance()->get_advanced_accordion_config();
    }

    /**
     * Render accordion sections for Advanced Settings Tab
     */
    public function render_advanced_accordion() {
        Metasync_Settings_Fields::instance()->render_advanced_accordion();
    }

    /**
     * Render the Settings Transfer section (export/import between sites)
     * on the Advanced tab. Markup only; behaviour lives in
     * admin/js/metasync-settings-transfer.js.
     */
    public function render_settings_transfer_section() {
        if (!current_user_can('manage_options')) {
            return;
        }
        if (!class_exists('Metasync_Settings_Transfer')) {
            require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-metasync-settings-transfer.php';
        }
        $groups = Metasync_Settings_Transfer::groups();
        $snapshots = Metasync_Settings_Transfer::list_snapshots();
        ?>
        <div class="metasync-st">
            <div class="metasync-st-panel">
                <div class="metasync-st-panel-heading">
                    <div>
                        <h4><span class="dashicons dashicons-upload" aria-hidden="true"></span> Export settings</h4>
                        <p class="description">Choose the settings you want to copy to another site.</p>
                    </div>
                    <span class="metasync-st-step">1</span>
                </div>

                <label for="metasync-st-preset" class="metasync-st-label">Settings to export</label>
                <select id="metasync-st-preset" class="metasync-st-preset">
                    <option value="recommended">Recommended settings</option>
                    <option value="all">All transferable settings</option>
                    <option value="custom">Choose specific settings</option>
                </select>

                <details id="metasync-st-custom" class="metasync-st-custom">
                    <summary>Choose specific settings</summary>
                    <fieldset id="metasync-st-groups" class="metasync-st-group-list">
                        <legend class="screen-reader-text">Settings groups to export</legend>
                        <?php foreach ($groups as $group_id => $group) : ?>
                            <label class="metasync-st-group-option">
                                <input type="checkbox"
                                       class="metasync-st-group"
                                       value="<?php echo esc_attr($group_id); ?>"
                                       data-default-on="<?php echo !empty($group['default_on']) ? '1' : '0'; ?>"
                                       <?php checked(!empty($group['default_on'])); ?> />
                                <span><?php echo esc_html($group['label']); ?></span>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>
                    <p class="description metasync-st-selection-count" id="metasync-st-selection-count" aria-live="polite"></p>
                </details>

                <p class="description metasync-st-never">Never included: API keys and other credentials, the whitelabel settings password, redirect rules, 404 logs, and verification codes.</p>
                <div class="metasync-st-actions">
                    <button type="button" class="button button-primary" id="metasync-st-generate">Generate token</button>
                    <a class="button" id="metasync-st-download" href="#" style="display:none;">Download .json file</a>
                </div>
                <div id="metasync-st-export" class="metasync-st-status" role="status" aria-live="polite"></div>
                <details id="metasync-st-token-wrap" class="metasync-st-token-wrap" style="display:none;">
                    <summary>Show generated token</summary>
                    <label for="metasync-st-token" class="screen-reader-text">Generated settings token</label>
                    <textarea id="metasync-st-token" rows="5" readonly></textarea>
                    <button type="button" class="button" id="metasync-st-copy">Copy token</button>
                </details>
            </div>

            <div class="metasync-st-panel" id="metasync-st-import">
                <div class="metasync-st-panel-heading">
                    <div>
                        <h4><span class="dashicons dashicons-download" aria-hidden="true"></span> Import settings</h4>
                        <p class="description">Review every change before applying it to this site.</p>
                    </div>
                    <span class="metasync-st-step">2</span>
                </div>
                <div class="notice notice-warning inline metasync-st-warning"><p><strong>Review before applying:</strong> imported settings are treated as untrusted until you preview them.</p></div>
                <label for="metasync-st-import-token" class="metasync-st-label">Paste a settings token</label>
                <textarea id="metasync-st-import-token" rows="4"
                          placeholder="Paste the settings token here"></textarea>
                <p class="metasync-st-or">or upload a .json export</p>
                <label for="metasync-st-import-file" class="button metasync-st-file-label">Choose a .json file</label>
                <input type="file" id="metasync-st-import-file" accept="application/json,.json" />
                <p class="description" id="metasync-st-file-name">No file selected</p>
                <button type="button" class="button button-secondary" id="metasync-st-preview" aria-busy="false">
                    <span class="metasync-st-preview-label">Parse &amp; preview</span>
                    <span class="metasync-st-spinner" aria-hidden="true"></span>
                </button>
                <div class="metasync-st-status" role="status" aria-live="polite"></div>

                <div id="metasync-st-preview-wrap" class="metasync-st-output" style="display:none;"></div>
                <div id="metasync-st-result-wrap" class="metasync-st-output" style="display:none;"></div>
                <div class="metasync-st-undo-row">
                    <button type="button" class="button" id="metasync-st-undo" <?php disabled($snapshots === array()); ?>>Undo last import</button>
                    <span class="description">Restores values captured before the last import; kept for 24 hours.</span>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Render reset settings section for Advanced tab accordion
     */
    /**
     * Render CPU Monitor section for Performance accordion
     */
    public function render_cpu_monitor_section() {
        $cpu_monitor = new Metasync_CPU_Monitor();
        $stats = Metasync_CPU_Monitor::get_stats();
        $per_core_threshold = Metasync_CPU_Monitor::get_per_core_threshold();
        $cores = Metasync_CPU_Monitor::get_cpu_core_count();
        $effective_threshold = Metasync_CPU_Monitor::get_effective_threshold();
        $detection_reliable = Metasync_CPU_Monitor::is_core_detection_reliable();
        ?>
        <div style="background: var(--dashboard-card-bg); padding: 20px; border-radius: 8px;">
            <!-- CPU Cores Detected -->
            <div style="margin-bottom: 24px;">
                <label style="display: block; margin-bottom: 8px; font-weight: 500; color: var(--dashboard-text);">
                    CPU Cores Detected
                </label>
                <div style="padding: 10px 12px; background: var(--dashboard-input-bg); border: 1px solid var(--dashboard-border); border-radius: 6px; color: var(--dashboard-text-secondary);">
                    <?php if ($detection_reliable) : ?>
                        <strong><?php echo intval($cores); ?></strong> core<?php echo $cores !== 1 ? 's' : ''; ?>
                    <?php else : ?>
                        <strong>Not detected</strong>
                    <?php endif; ?>
                </div>
                <p style="margin: 8px 0 0 0; font-size: 12px; color: var(--dashboard-text-secondary);">
                    <?php if ($detection_reliable) : ?>
                        Automatically detected on this system.
                    <?php else : ?>
                        Core detection is not available on this hosting environment.
                    <?php endif; ?>
                </p>
            </div>

            <!-- Per-Core Load Threshold -->
            <div style="margin-bottom: 24px;">
                <label for="cpu_load_per_core_threshold" style="display: block; margin-bottom: 8px; font-weight: 500; color: var(--dashboard-text);">
                    Per-Core Load Threshold
                    <?php Metasync::render_tooltip_icon('cpu_per_core_load_threshold', 'How busy each CPU core can get before the plugin pauses background SEO syncing. Lower = more cautious. Most sites leave this at 2.0.'); ?>
                </label>
                <input type="number"
                       id="cpu_load_per_core_threshold"
                       name="metasync_options[performance][cpu_load_per_core_threshold]"
                       value="<?php echo esc_attr($per_core_threshold); ?>"
                       step="0.1"
                       min="0.5"
                       max="10.0"
                       style="width: 100%; padding: 10px 12px; background: var(--dashboard-input-bg); border: 1px solid var(--dashboard-border); border-radius: 6px; color: var(--dashboard-text); font-size: 14px; box-sizing: border-box;"
                       onchange="updateEffectiveThreshold()">
                <p style="margin: 8px 0 0 0; font-size: 12px; color: var(--dashboard-text-secondary);">
                    Set the load average per CPU core (0.5–10.0). Default: 2.0
                </p>
            </div>

            <!-- Effective Threshold (Read-Only) -->
            <div style="margin-bottom: 24px;">
                <label style="display: block; margin-bottom: 8px; font-weight: 500; color: var(--dashboard-text);">
                    Effective Threshold
                </label>
                <div style="padding: 10px 12px; background: var(--dashboard-input-bg); border: 1px solid var(--dashboard-border); border-radius: 6px; color: var(--dashboard-text-secondary);">
                    <strong id="effective_threshold_value"><?php echo esc_html((string) round($effective_threshold, 2)); ?></strong>
                </div>
                <p style="margin: 8px 0 0 0; font-size: 12px; color: var(--dashboard-text-secondary);">
                    Calculated as: cores × per-core threshold
                </p>
            </div>

            <!-- Statistics -->
            <div style="background: rgba(59, 130, 246, 0.05); border: 1px solid rgba(59, 130, 246, 0.2); border-radius: 8px; padding: 16px; margin-bottom: 24px;">
                <h4 style="margin: 0 0 12px 0; color: var(--dashboard-text); display: flex; align-items: center; gap: 8px;">
                    <span class="dashicons dashicons-chart-bar" style="font-size:18px;width:18px;height:18px;"></span>
                    <span>CPU Load Statistics</span>
                </h4>
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px;">
                    <div>
                        <div style="font-size: 12px; color: var(--dashboard-text-secondary); margin-bottom: 4px;">Total Deferrals</div>
                        <div style="font-size: 18px; font-weight: 600; color: var(--dashboard-text);"><?php echo intval($stats['deferrals']); ?></div>
                    </div>
                    <div>
                        <div style="font-size: 12px; color: var(--dashboard-text-secondary); margin-bottom: 4px;">Max Load Observed</div>
                        <div style="font-size: 18px; font-weight: 600; color: var(--dashboard-text);"><?php echo esc_html((string) round($stats['max_load'], 2)); ?></div>
                    </div>
                    <div>
                        <div style="font-size: 12px; color: var(--dashboard-text-secondary); margin-bottom: 4px;">Average Load</div>
                        <div style="font-size: 18px; font-weight: 600; color: var(--dashboard-text);"><?php echo esc_html((string) round($stats['avg_load'], 2)); ?></div>
                    </div>
                </div>
            </div>

            <!-- Save Button -->
            <button type="button" class="metasync-btn-primary" onclick="submitPerformanceSettings(event)" style="background: var(--dashboard-primary, #3b82f6); color: #ffffff; border: none; padding: 12px 24px; border-radius: 8px; font-weight: 500; cursor: pointer; transition: all 0.3s ease; box-shadow: 0 2px 4px rgba(59, 130, 246, 0.2);" onmouseover="this.style.background='var(--dashboard-primary-hover, #2563eb)'; this.style.transform='translateY(-2px)'; this.style.boxShadow='0 4px 8px rgba(59, 130, 246, 0.3)';" onmouseout="this.style.background='var(--dashboard-primary, #3b82f6)'; this.style.transform='translateY(0)'; this.style.boxShadow='0 2px 4px rgba(59, 130, 246, 0.2)';">
                Save Performance Settings
            </button>
        </div>
        <script>
        function updateEffectiveThreshold() {
            const coresCount = <?php echo intval($cores); ?>;
            const perCoreInput = document.getElementById('cpu_load_per_core_threshold');
            const effectiveValue = coresCount * parseFloat(perCoreInput.value);
            document.getElementById('effective_threshold_value').textContent = effectiveValue.toFixed(2);
        }

        function submitPerformanceSettings(event) {
            // Prevent any form submission (defensive)
            if (event) {
                event.preventDefault();
            }

            // Get the threshold value
            const thresholdInput = document.getElementById('cpu_load_per_core_threshold');
            if (!thresholdInput) {
                console.error('CPU threshold input not found');
                return;
            }

            const threshold = parseFloat(thresholdInput.value);
            if (isNaN(threshold) || threshold < 0.5 || threshold > 10.0) {
                alert('Please enter a valid threshold between 0.5 and 10.0');
                return;
            }

            // Get AJAX URL
            const ajaxUrl = (typeof window.ajaxurl !== 'undefined' && window.ajaxurl)
                ? window.ajaxurl
                : '<?php echo esc_js(admin_url('admin-ajax.php')); ?>';

            // Get nonce from form
            const nonceInput = document.querySelector('input[name="meta_sync_nonce"]');
            const nonce = nonceInput ? nonceInput.value : '';

            // Prepare AJAX request data
            const formData = new FormData();
            formData.append('action', 'metasync_save_performance_settings');
            formData.append('meta_sync_nonce', nonce);
            formData.append('metasync_options[performance][cpu_load_per_core_threshold]', threshold);

            // Show saving state
            const button = event.target;
            const originalText = button.innerHTML;
            button.innerHTML = '⏳ Saving...';
            button.disabled = true;

            // Make AJAX request
            fetch(ajaxUrl, {
                method: 'POST',
                body: formData,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            })
            .then(response => response.json())
            .then(data => {
                button.innerHTML = originalText;
                button.disabled = false;

                if (data.success) {
                    // Update the effective threshold display
                    if (data.data && data.data.effective_threshold) {
                        document.getElementById('effective_threshold_value').textContent =
                            data.data.effective_threshold.toFixed(2);
                    }

                    // Show success notice
                    showPerformanceNotice(data.data.message || 'Settings saved successfully!', 'success');
                } else {
                    // Show error notice
                    showPerformanceNotice(data.data?.message || 'Failed to save settings', 'error');
                }
            })
            .catch(error => {
                console.error('AJAX Error:', error);
                button.innerHTML = originalText;
                button.disabled = false;
                showPerformanceNotice('An error occurred while saving settings', 'error');
            });
        }

        function showPerformanceNotice(message, type) {
            // Create notice element
            const notice = document.createElement('div');
            notice.className = `notice notice-${type} is-dismissible`;
            notice.style.cssText = 'margin: 20px auto; max-width: 800px;';
            notice.innerHTML = `
                <p><strong>${type === 'success' ? '✅' : '❌'} ${message}</strong></p>
                <button type="button" class="notice-dismiss" onclick="this.parentElement.remove()" style="cursor: pointer;"></button>
            `;

            // Find the page header to insert before
            const pageHeader = document.querySelector('h1, h2');
            if (pageHeader) {
                pageHeader.parentElement.insertBefore(notice, pageHeader.nextSibling);
            } else {
                document.body.insertBefore(notice, document.body.firstChild);
            }

            // Auto-remove error notices after 5 seconds
            if (type === 'error') {
                setTimeout(() => {
                    if (notice.parentElement) {
                        notice.remove();
                    }
                }, 5000);
            }
        }
        </script>
        <?php
    }

    private function render_reset_settings_section() {
        Metasync_Settings_Fields::instance()->render_reset_settings_section();
    }

    /**
     * Render Google Index API section for Indexation Control page
     */
    public function render_google_index_section() {
        Metasync_Settings_Fields::instance()->render_google_index_section();
    }

    /**
     * Render Bing Index (IndexNow) section
     *
     * @since 2.5.19
     * @return void
     */
    public function render_bing_index_section() {
        Metasync_Settings_Fields::instance()->render_bing_index_section();
    }

    /**
     * Render Plugin Access Roles section for Advanced tab accordion
     */
    private function render_plugin_access_roles_section() {
        Metasync_Settings_Fields::instance()->render_plugin_access_roles_section();
    }

    /**
     * Check if the current user has access to the plugin based on role settings
     * Wrapper method that delegates to the common Metasync::current_user_has_plugin_access()
     * but also requires manage_options capability for admin area access
     * 
     * @return bool True if user has access, false otherwise
     */
    public function current_user_has_plugin_access() {
        return Metasync::current_user_has_plugin_access();
    }

    /**
     * Get default execution settings
     *
     * @return array Default execution settings
     */
    private function get_default_execution_settings() {
        return Metasync_Settings_Fields::instance()->get_default_execution_settings();
    }

    /**
     * Get execution setting value
     *
     * @param string $key Setting key
     * @param mixed $default Default value if setting doesn't exist
     * @return mixed Setting value or default
     */
    public function get_execution_setting($key, $default = null) {
        return Metasync_Settings_Fields::instance()->get_execution_setting($key, $default);
    }

    /**
     * Get all execution settings
     *
     * @return array All execution settings with defaults merged
     */
    public function get_all_execution_settings() {
        return Metasync_Settings_Fields::instance()->get_all_execution_settings();
    }

    /**
     * Check if server allows changing memory limit
     * Tests if ini_set('memory_limit') is allowed
     *
     * @return bool True if memory limit can be changed, false otherwise
     */
    private function can_change_memory_limit() {
        return Metasync_Settings_Fields::instance()->can_change_memory_limit();
    }

    /**
     * Get PHP server limits for display
     *
     * @return array Server limits (execution_time, memory_limit, can_change_memory)
     */
    private function get_server_limits() {
        return Metasync_Settings_Fields::instance()->get_server_limits();
    }

    /**
     * Apply memory limit from execution settings
     * Only applies if server allows changing memory limit
     *
     * @return bool True if memory limit was applied, false otherwise
     */
    public function apply_memory_limit() {
        return Metasync_Settings_Fields::instance()->apply_memory_limit();
    }

    /**
     * Parse memory limit string to MB
     *
     * @param string $memory_limit Memory limit string (e.g., "256M", "1G")
     * @return int Memory limit in MB
     */
    private function parse_memory_limit_to_mb($memory_limit) {
        return Metasync_Settings_Fields::instance()->parse_memory_limit_to_mb($memory_limit);
    }

    /**
     * Render Execution Settings section for Advanced tab accordion
     */
    private function render_execution_settings_section() {
        Metasync_Settings_Fields::instance()->render_execution_settings_section();
    }

    /**
     * Get tooltip content for settings fields
     *
     * @return array Field ID => Tooltip text mapping
     */
    private function get_field_tooltips() {
        return Metasync_Settings_Fields::instance()->get_field_tooltips();
    }

    /**
     * Get the section key for a given field ID
     *
     * @param string $field_id The settings field ID
     * @return string|null Section key or null if not found
     */
    private function get_field_section($field_id) {
        return Metasync_Settings_Fields::instance()->get_field_section($field_id);
    }

    /**
     * Render accordion sections for General Settings
     *
     * @param string $page The settings page slug
     */
    public function render_accordion_sections($page) {
        Metasync_Settings_Fields::instance()->render_accordion_sections($page);
    }

    /**
     * Register and add settings
     */
    public function settings_page_init()
    {
        Metasync_Settings_Registration::instance()->settings_page_init();
    }

    /**
     * Sanitize each setting field as needed
     *
     * @param array $input Contains all settings fields as array keys
     */
    public function sanitize($input)
    {
        return Metasync_Settings_Registration::instance()->sanitize($input);
    }

    public function metasync_settings_genkey_callback()
    {
        Metasync_Settings_Fields::instance()->metasync_settings_genkey_callback();
    }

    private function time_elapsed_string($datetime, $full = false)
    {
        return Metasync_Settings_Fields::instance()->time_elapsed_string($datetime, $full);
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function searchatlas_api_key_callback()
    {
        Metasync_Settings_Fields::instance()->searchatlas_api_key_callback();
    }


    /**
     * Site Verification Tools
     *
     * Bing Site Verification
     * Baidu Site Verification
     * Alexa Site Verification
     * Yandex Site Verification
     * Google Site Verification
     * Pinterest Site Verification
     * Norton Safe Web Site Verification
     */

    /**
     * Get the settings option array and print one of its values
     */
    public function bing_site_verification_callback()
    {
        Metasync_Settings_Fields::instance()->bing_site_verification_callback();
    }





    /**
     * Get the settings option array and print one of its values
     */
    public function yandex_site_verification_callback()
    {
        Metasync_Settings_Fields::instance()->yandex_site_verification_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function google_site_verification_callback()
    {
        Metasync_Settings_Fields::instance()->google_site_verification_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function pinterest_site_verification_callback()
    {
        Metasync_Settings_Fields::instance()->pinterest_site_verification_callback();
    }



    /**
     * Local SEO for business and person
     *
     */

    /**
     * Get the settings option array and print one of its values
     */
    public function local_seo_person_organization_callback()
    {
        Metasync_Settings_Fields::instance()->local_seo_person_organization_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function local_seo_name_callback()
    {
        Metasync_Settings_Fields::instance()->local_seo_name_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function local_seo_logo_callback()
    {
        Metasync_Settings_Fields::instance()->local_seo_logo_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function local_seo_url_callback()
    {
        Metasync_Settings_Fields::instance()->local_seo_url_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function local_seo_email_callback()
    {
        Metasync_Settings_Fields::instance()->local_seo_email_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function local_seo_phone_callback()
    {
        Metasync_Settings_Fields::instance()->local_seo_phone_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function local_seo_address_callback()
    {
        Metasync_Settings_Fields::instance()->local_seo_address_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function local_seo_business_type_callback()
    {
        Metasync_Settings_Fields::instance()->local_seo_business_type_callback();
    }



    /**
     * Get the settings option array and print one of its values
     */
    public function local_seo_opening_hours_callback()
    {
        Metasync_Settings_Fields::instance()->local_seo_opening_hours_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function local_seo_phone_numbers_callback()
    {
        Metasync_Settings_Fields::instance()->local_seo_phone_numbers_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function local_seo_price_range_callback()
    {
        Metasync_Settings_Fields::instance()->local_seo_price_range_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function local_seo_about_page_callback()
    {
        Metasync_Settings_Fields::instance()->local_seo_about_page_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function local_seo_contact_page_callback()
    {
        Metasync_Settings_Fields::instance()->local_seo_contact_page_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function local_seo_map_key_callback()
    {
        Metasync_Settings_Fields::instance()->local_seo_map_key_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function local_seo_geo_coordinates_callback()
    {
        Metasync_Settings_Fields::instance()->local_seo_geo_coordinates_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function header_snippets_callback()
    {
        Metasync_Settings_Fields::instance()->header_snippets_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function footer_snippets_callback()
    {
        Metasync_Settings_Fields::instance()->footer_snippets_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function common_robot_meta_tags_callback()
    {
        Metasync_Settings_Fields::instance()->common_robot_meta_tags_callback();
    }

    /**
     * Backward compatibility alias for common_robot_mata_tags_callback
     * @deprecated Use common_robot_meta_tags_callback() instead
     */
    public function common_robot_mata_tags_callback()
    {
        Metasync_Settings_Fields::instance()->common_robot_mata_tags_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function advance_robot_meta_tags_callback()
    {
        Metasync_Settings_Fields::instance()->advance_robot_meta_tags_callback();
    }

    /**
     * Backward compatibility alias for advance_robot_mata_tags_callback
     * @deprecated Use advance_robot_meta_tags_callback() instead
     */
    public function advance_robot_mata_tags_callback()
    {
        Metasync_Settings_Fields::instance()->advance_robot_mata_tags_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function global_twitter_card_type_callback()
    {
        Metasync_Settings_Fields::instance()->global_twitter_card_type_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function global_open_graph_meta_callback()
    {
        Metasync_Settings_Fields::instance()->global_open_graph_meta_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function global_facebook_meta_callback()
    {
        Metasync_Settings_Fields::instance()->global_facebook_meta_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function global_twitter_meta_callback()
    {
        Metasync_Settings_Fields::instance()->global_twitter_meta_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function og_image_dimensions_callback()
    {
        Metasync_Settings_Fields::instance()->og_image_dimensions_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function article_timestamps_callback()
    {
        Metasync_Settings_Fields::instance()->article_timestamps_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function article_author_callback()
    {
        Metasync_Settings_Fields::instance()->article_author_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function article_section_callback()
    {
        Metasync_Settings_Fields::instance()->article_section_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function article_tags_callback()
    {
        Metasync_Settings_Fields::instance()->article_tags_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function twitter_image_alt_callback()
    {
        Metasync_Settings_Fields::instance()->twitter_image_alt_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function facebook_page_url_callback()
    {
        Metasync_Settings_Fields::instance()->facebook_page_url_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function facebook_authorship_callback()
    {
        Metasync_Settings_Fields::instance()->facebook_authorship_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function facebook_admin_callback()
    {
        Metasync_Settings_Fields::instance()->facebook_admin_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function facebook_app_callback()
    {
        Metasync_Settings_Fields::instance()->facebook_app_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function facebook_secret_callback()
    {
        Metasync_Settings_Fields::instance()->facebook_secret_callback();
    }

    /**
     * Get the settings option array and print one of its values
     */
    public function twitter_username_callback()
    {
        Metasync_Settings_Fields::instance()->twitter_username_callback();
    }

    /**
     * Get business types as choices in local business.
     *
     * @return array
     */
    public static function get_business_types()
    {
        return Metasync_Settings_Fields::get_business_types();
    }

    /**
     * Display a dashboard warning when using the plain permalink structure.
     * @param $data An array of data passed.
     */
    public function permalink_structure_dashboard_warning() {
        $current_permalink_structure = get_option('permalink_structure');

        # Get the plugin name using centralized method
        $plugin_name = Metasync::get_effective_plugin_name();

        # Check if the current permalink structure is set to "Plain"
        if ($current_permalink_structure === '/%post_id%/' || $current_permalink_structure === '') {
           printf(
            '<div class="notice notice-error is-dismissible">
                <p>
                <b>Warning from %s</b><br>
                To ensure compatibility, please update your permalink structure to any option other than "Plain".
                For any inquiries, contact support.
                </p>
            </div>',
            esc_html($plugin_name)
        );
        }
    }

    /**
     * Show a one-time admin notice when a page builder is detected but the
     * "Default Page Builder" setting has never been explicitly saved.
     */
    public function display_page_builder_notice() {
        // Only relevant on the plugin's own settings page — avoid repeating
        // this notice across every admin screen.
        if (!isset($_GET['page']) || wp_unslash($_GET['page']) !== self::$page_slug) {
            return;
        }

        $configured = Metasync::get_option('general')['default_page_builder'] ?? '';

        // Setting already saved — nothing to warn about
        if (!empty($configured)) {
            return;
        }

        // Check if user dismissed this notice
        $dismissed = get_user_meta(get_current_user_id(), 'metasync_builder_notice_dismissed', true);
        if ($dismissed) {
            return;
        }

        // Handle dismiss action
        if (isset($_GET['metasync_dismiss_builder_notice'], $_GET['_wpnonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'metasync_dismiss_builder')) {
            update_user_meta(get_current_user_id(), 'metasync_builder_notice_dismissed', '1');
            return;
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'custom-pages/class-metasync-html-to-builder-converter.php';
        $detected = Metasync_HTML_To_Builder_Converter::auto_detect_builder();

        // No non-Gutenberg builder detected — no need to warn
        if ($detected === 'gutenberg') {
            return;
        }

        $builders = Metasync_HTML_To_Builder_Converter::get_available_builders();
        $builder_label = $builders[$detected]['label'] ?? $detected;
        $plugin_name = Metasync::get_effective_plugin_name();
        $settings_url = admin_url('admin.php?page=' . self::$page_slug . '&tab=general#metasync-section-content_rendering');
        $dismiss_url = wp_nonce_url(add_query_arg('metasync_dismiss_builder_notice', '1'), 'metasync_dismiss_builder');

        printf(
            '<div class="notice notice-info" style="border-left-color: #0073aa;">
                <p>
                    <strong>%s — Page Builder Detected</strong><br>
                    <strong>%s</strong> is active on this site. Content synced by Content Genius currently uses <strong>Gutenberg (WordPress Block Editor)</strong> format by default.
                </p>
                <p>
                    If you want synced content to use %s\'s native widget format instead, you can change this in
                    <a href="%s"><strong>Settings → Content Rendering → Default Page Builder</strong></a>.
                </p>
                <p><a href="%s" style="text-decoration: none;">Dismiss this notice</a></p>
            </div>',
            esc_html($plugin_name),
            esc_html($builder_label),
            esc_html($builder_label),
            esc_url($settings_url),
            esc_url($dismiss_url)
        );
    }

    /**
     * Display a one-time product feedback invitation for each calendar month.
     */
    public function display_feature_feedback_notice() {
        if (!is_admin()
            || !Metasync::current_user_has_plugin_access()
            || !Metasync_Access_Control::user_can_access('hide_report_issue')
        ) {
            return;
        }

        $current_page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check for an admin notice
        if ($current_page === '' || $current_page === self::$page_slug . '-report-issue' || strpos($current_page, self::$page_slug) !== 0) {
            return;
        }

        if (function_exists('metasync_telemetry_is_disabled') && metasync_telemetry_is_disabled()) {
            return;
        }

        $month = self::get_feedback_notice_month();
        $user_id = get_current_user_id();
        $month_meta_key = 'metasync_feedback_notice_seen_month';
        $version = defined('METASYNC_VERSION') ? METASYNC_VERSION : $this->version;
        $legacy_meta_key = 'metasync_feedback_notice_dismissed_version';

        if (isset($_GET['metasync_dismiss_feedback_notice'], $_GET['_wpnonce'])
            && wp_verify_nonce(
                sanitize_text_field(wp_unslash($_GET['_wpnonce'])),
                'metasync_dismiss_feedback_notice'
            )
        ) {
            update_user_meta($user_id, $month_meta_key, $month);
            delete_user_meta($user_id, $legacy_meta_key);
            return;
        }

        if ((string) get_user_meta($user_id, $month_meta_key, true) === $month) {
            return;
        }

        // Migrate a dismissal recorded by the release-based behavior. It only
        // suppresses the notice for the current month, then is discarded.
        if ((string) get_user_meta($user_id, $legacy_meta_key, true) === (string) $version) {
            update_user_meta($user_id, $month_meta_key, $month);
            delete_user_meta($user_id, $legacy_meta_key);
            return;
        }

        // Count the notice as seen when it is rendered, not only when it is
        // dismissed, so page navigation cannot show it repeatedly this month.
        update_user_meta($user_id, $month_meta_key, $month);

        $feedback_url = admin_url('admin.php?page=' . self::$page_slug . '-report-issue');
        $plugin_name = Metasync::get_effective_plugin_name();
        $dismiss_url = wp_nonce_url(
            add_query_arg('metasync_dismiss_feedback_notice', '1'),
            'metasync_dismiss_feedback_notice'
        );

        printf(
            '<div class="notice notice-info" style="border-left-color: #0073aa;">
                <p><strong>%s</strong> %s <a href="%s"><strong>%s</strong></a></p>
                <p><a href="%s" style="text-decoration: none;">%s</a></p>
            </div>',
            // translators: %s: the effective plugin name shown to the site administrator.
            sprintf(esc_html__('%s — Help shape your SEO workflow', 'metasync'), esc_html($plugin_name)),
            esc_html__('Have an idea, improvement, or workflow that would make your SEO plugin more useful?', 'metasync'),
            esc_url($feedback_url),
            esc_html__('Share your thoughts', 'metasync'),
            esc_url($dismiss_url),
            esc_html__('Dismiss this notice', 'metasync')
        );
    }

    /**
     * Return the current WordPress-local calendar month for feedback throttling.
     *
     * @return string Current month in Y-m format.
     */
    private static function get_feedback_notice_month() {
        return function_exists('current_time') ? current_time('Y-m') : gmdate('Y-m');
    }

    /**
     * Display update warning banner if plugin update is available
     * Checks WordPress update API to see if a newer version is available
     *
     * Standard tier: shown only on the plugin's own admin screens. Each admin
     * can dismiss it for the version being shown (stored per user); the banner
     * returns when a newer version becomes available.
     *
     * Escalated tier (install a minor version or more behind): shown on every
     * wp-admin screen with softer notice-warning styling per core norms, and
     * the dismissal lapses after one week for the same advertised version, so
     * a severely outdated install cannot silence it forever. Dismissals
     * recorded before the escalated tier existed carry no timestamp and are
     * treated as already lapsed.
     *
     * @since 1.0.0
     */
    public function display_update_warning_banner() {
        if (!is_admin() || !Metasync::current_user_has_plugin_access()) {
            return;
        }

        $current_page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check to pick notices

        // Get the installed version from database
        $installed_version = get_option('metasync_version', '0.0.0');

        // Get plugin basename for WordPress update API check
        // This is the plugin file path relative to plugins directory (e.g., 'metasync/metasync.php')
        $plugin_file = plugin_basename(plugin_dir_path(dirname(__FILE__)) . 'metasync.php');

        // Get WordPress update plugins transient (contains available updates)
        $update_plugins = get_site_transient('update_plugins');

        // Check if update information exists and if our plugin has an update available
        if (!($update_plugins && isset($update_plugins->response) && isset($update_plugins->response[$plugin_file]))) {
            return;
        }

        $update_info = $update_plugins->response[$plugin_file];
        $latest_version = isset($update_info->new_version) && is_string($update_info->new_version) ? $update_info->new_version : '';

        // Compare installed version with latest available version
        if (!($latest_version && version_compare($installed_version, $latest_version, '<'))) {
            return;
        }

        // Escalation tier: installs a minor version or more behind advertise
        // the banner on every wp-admin screen, because those users often never
        // open the plugin's own dashboard at all.
        $critical_gap = Metasync::is_version_minor_or_more_behind($installed_version, $latest_version);

        // Only on the plugin's own screens, so the banner does not repeat on
        // every wp-admin page. Same guard shape the feedback notice uses, with
        // an exact-or-hyphen match so a same-prefix third-party page (e.g.
        // "<slug>pro") cannot pick the banner up. The escalated tier above is
        // the single exception and bypasses this scoping.
        if ($current_page !== self::$page_slug && strpos($current_page, self::$page_slug . '-') !== 0) {
            if (!$critical_gap) {
                return;
            }
        }

        // Sticky per-user dismissal: record which version the admin dismissed
        // the banner for. The banner returns when a newer version is released.
        $user_id = get_current_user_id();
        if (!$user_id) {
            return;
        }
        $dismissal_meta_key = 'metasync_update_notice_dismissed_version';

        if (isset($_GET['metasync_dismiss_update_notice'], $_GET['_wpnonce'])
            && wp_verify_nonce(
                sanitize_text_field(wp_unslash($_GET['_wpnonce'])),
                'metasync_dismiss_update_notice'
            )
        ) {
            // The nonce authenticates the click, and the version is read from
            // the server-side update data rather than the URL: prerelease
            // suffixes (e.g. "-beta1") survive intact, and a stale link can
            // only ever record the version currently being advertised.
            update_user_meta($user_id, $dismissal_meta_key, (string) $latest_version);
            update_user_meta($user_id, 'metasync_update_notice_dismissed_at', time());
        }

        $dismissed_version = (string) get_user_meta($user_id, $dismissal_meta_key, true);
        if ($dismissed_version !== '' && version_compare($dismissed_version, $latest_version, '>=')) {
            // The per-version sticky dismissal stands for the standard tier.
            // In the escalated tier the same dismissal lapses after one week,
            // so a severely outdated install cannot silence the banner for
            // the same advertised version forever.
            if (!$critical_gap) {
                return;
            }
            $dismissed_at = (int) get_user_meta($user_id, 'metasync_update_notice_dismissed_at', true);
            // A missing timestamp means the dismissal predates the escalated
            // tier: treat it as already lapsed so exactly this population
            // (dismissed long ago, still far behind) sees the banner again.
            if ($dismissed_at > 0 && (time() - $dismissed_at) < WEEK_IN_SECONDS) {
                return;
            }
        }

        // One-click "enable auto-updates" action, processed here like the
        // dismissal above (nonce and capability guarded inside the helper).
        // Links below are built from the cleaned URL so the action's query
        // args do not persist across further navigation.
        $auto_updates_just_enabled = $this->maybe_enable_auto_updates($plugin_file);
        $clean_url = remove_query_arg(array('metasync_enable_auto_updates', '_wpnonce'));
        $auto_update_cta = '';
        if ($this->auto_updates_offer_available($plugin_file)) {
            $auto_update_cta = sprintf(
                '<a class="button button-secondary" href="%s">%s</a> ',
                esc_url(wp_nonce_url(add_query_arg('metasync_enable_auto_updates', '1', $clean_url), 'metasync_enable_auto_updates')),
                esc_html__('Enable automatic updates', 'metasync')
            );
        } elseif ($auto_updates_just_enabled) {
            $auto_update_cta = sprintf(
                '<span style="color:#00a32a; font-weight:600;">%s</span> ',
                esc_html__('Automatic updates enabled.', 'metasync')
            );
        }

        // Get the plugin name using centralized method
        $plugin_name = Metasync::get_effective_plugin_name();
        $dismiss_url = wp_nonce_url(
            add_query_arg('metasync_dismiss_update_notice', $latest_version, $clean_url),
            'metasync_dismiss_update_notice'
        );
        // The CTA is composed of escaped parts, but it must still be run
        // through an escaping function at output (plugin-check contract).
        $cta_allowed_html = array(
            'a' => array('class' => true, 'href' => true),
            'span' => array('style' => true),
        );

        if ($critical_gap) {
            // Escalated copy for installs a minor version or more behind.
            // notice-warning (not notice-error): the banner now renders on
            // every wp-admin screen, and core reserves red for "something is
            // broken".
            $heading = sprintf(
                /* translators: %s: plugin name. */
                __('%s is out of date', 'metasync'),
                $plugin_name
            );
            $body = sprintf(
                /* translators: 1: installed version, 2: available version. */
                __('Your site is running version %1$s while version %2$s is available. The update includes important fixes for known issues that can affect how search engines see your site.', 'metasync'),
                $installed_version,
                $latest_version
            );
            printf(
                '<div class="notice notice-warning">
                    <p>
                    <b>%1$s</b><br>
                    %2$s
                    </p>
                    <p><a class="button button-primary" href="%3$s">%4$s</a> %5$s<a href="%6$s">%7$s</a></p>
                </div>',
                esc_html($heading),
                esc_html($body),
                esc_url(admin_url('update-core.php')),
                esc_html__('Update now', 'metasync'),
                wp_kses($auto_update_cta, $cta_allowed_html),
                esc_url($dismiss_url),
                esc_html__('Dismiss this notice', 'metasync')
            );
            return;
        }

        // Show admin notice with plugin name included in the message
        printf(
            '<div class="notice notice-error">
                <p>
                <b>Warning from %s</b><br>
                A new version of %s is available. Please update to the latest version to ensure compatibility and access new features.
                For any inquiries, contact support.
                </p>
                <p>%s<a href="%s">%s</a></p>
            </div>',
            esc_html($plugin_name),
            esc_html($plugin_name),
            wp_kses($auto_update_cta, $cta_allowed_html),
            esc_url($dismiss_url),
            esc_html__('Dismiss this notice', 'metasync')
        );
    }

    /**
     * Render extra brand-neutral guidance inside this plugin's update row.
     *
     * Hooked to `in_plugin_update_message-{plugin}`, which WordPress fires
     * when it prints the "There is a new version..." row on the Plugins
     * screen. (The Updates screen, update-core.php, prints the readme
     * Upgrade Notice instead — see the readme head.) The update data itself
     * is never modified — only extra message markup is printed.
     *
     * @param array  $plugin_data Plugin row data from WordPress (carries the
     *                            authoritative installed version).
     * @param object $response    Update response object from wordpress.org.
     */
    public function render_update_row_guidance($plugin_data, $response) {
        $latest_version = isset($response->new_version) && is_string($response->new_version) ? $response->new_version : '';
        // Prefer the row's own version data: the stored option can lag behind
        // a manual file overwrite.
        $installed_version = isset($plugin_data['Version']) && is_string($plugin_data['Version'])
            ? $plugin_data['Version']
            : get_option('metasync_version', '0.0.0');

        if ($latest_version !== '' && Metasync::is_version_minor_or_more_behind($installed_version, $latest_version)) {
            printf(
                '<br><span style="color:#d63638; font-weight:600;">%s</span>',
                esc_html__('This install is significantly out of date. The available update includes important fixes for known issues — updating is strongly recommended.', 'metasync')
            );
            return;
        }

        printf(
            '<br><span style="font-weight:600;">%s</span>',
            esc_html__('This update includes fixes and improvements. Your settings are preserved when updating.', 'metasync')
        );
    }

    /**
     * Process the "Enable automatic updates" action from the update banner.
     *
     * Mirrors how WordPress core's own per-plugin toggle records state (the
     * `auto_update_plugins` site option), so the Plugins screen and core's
     * update cron see the same value. Capability and nonce guarded; carries
     * the same eligibility guards as auto_updates_offer_available(); safe to
     * call on every admin request.
     *
     * @param string $plugin_file Plugin basename, e.g. 'metasync/metasync.php'.
     * @return bool True when automatic updates are enabled for the plugin
     *              after this call (including when this call enabled them).
     */
    private function maybe_enable_auto_updates($plugin_file) {
        if (is_multisite() || !current_user_can('update_plugins')) {
            return false;
        }
        if (!(function_exists('wp_is_auto_update_enabled_for_type') && wp_is_auto_update_enabled_for_type('plugin'))) {
            return false;
        }
        if (!(isset($_GET['metasync_enable_auto_updates'], $_GET['_wpnonce'])
            && wp_verify_nonce(
                sanitize_text_field(wp_unslash($_GET['_wpnonce'])),
                'metasync_enable_auto_updates'
            ))
        ) {
            return false;
        }

        $enabled = (array) get_site_option('auto_update_plugins', array());
        if (!in_array($plugin_file, $enabled, true)) {
            $enabled[] = $plugin_file;
            update_site_option('auto_update_plugins', $enabled);
        }
        return true;
    }

    /**
     * Whether the banner should offer the one-click "Enable automatic
     * updates" action on this install.
     *
     * Offered only where WordPress supports per-plugin auto-updates (5.5+
     * with the feature enabled), on single sites (on multisite the toggle is
     * a network-level decision), and while the current user could flip the
     * toggle themselves. Hidden once the plugin is already covered.
     *
     * @param string $plugin_file Plugin basename, e.g. 'metasync/metasync.php'.
     * @return bool True when the action should be offered.
     */
    private function auto_updates_offer_available($plugin_file) {
        if (is_multisite() || !current_user_can('update_plugins')) {
            return false;
        }
        if (!(function_exists('wp_is_auto_update_enabled_for_type') && wp_is_auto_update_enabled_for_type('plugin'))) {
            return false;
        }
        $enabled = (array) get_site_option('auto_update_plugins', array());
        return !in_array($plugin_file, $enabled, true);
    }


    /*
        Method to handle Ajax request from "Indexation Control" page
    */
    public function meta_sync_save_seo_controls() {
        Metasync_Settings_Registration::instance()->meta_sync_save_seo_controls();
    }

    /**
     * AJAX handler for saving Performance (CPU Load) settings
     *
     * Saves the CPU load threshold and returns statistics
     */
    public function ajax_save_performance_settings() {
        # Check nonce for security and return early if invalid
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce is validated immediately by wp_verify_nonce().
        if (!isset($_POST['meta_sync_nonce']) || !wp_verify_nonce(wp_unslash($_POST['meta_sync_nonce']), 'meta_sync_general_setting_nonce')) {
            wp_send_json_error(array('message' => 'Invalid nonce'));
            return;
        }

        # Check user capabilities
        if (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error(array('message' => 'Insufficient permissions'));
            return;
        }

        # Get current options
        $current_options = Metasync::get_option();
        if (!is_array($current_options)) {
            $current_options = array();
        }

        # Initialize performance section if it doesn't exist
        if (!isset($current_options['performance']) || !is_array($current_options['performance'])) {
            $current_options['performance'] = array();
        }

        # Validate and sanitize CPU load threshold
        if (isset($_POST['metasync_options']['performance']['cpu_load_per_core_threshold'])) {
            $threshold = floatval($_POST['metasync_options']['performance']['cpu_load_per_core_threshold']);
            # Clamp value between 0.5 and 10.0
            $threshold = max(0.5, min(10.0, $threshold));
            $current_options['performance']['cpu_load_per_core_threshold'] = $threshold;
        } else {
            # Ensure default value exists
            if (!isset($current_options['performance']['cpu_load_per_core_threshold'])) {
                $current_options['performance']['cpu_load_per_core_threshold'] = Metasync_CPU_Monitor::DEFAULT_PER_CORE;
            }
        }

        # Save the updated options
        $result = Metasync::set_option($current_options);

        if ($result) {
            # Get current statistics to return
            $stats = Metasync_CPU_Monitor::get_stats();
            $cores = Metasync_CPU_Monitor::get_cpu_core_count();
            $effective_threshold = Metasync_CPU_Monitor::get_effective_threshold();

            wp_send_json_success(array(
                'message' => 'Performance settings saved successfully!',
                'cpu_load_per_core_threshold' => $current_options['performance']['cpu_load_per_core_threshold'],
                'effective_threshold' => $effective_threshold,
                'cores' => $cores,
                'stats' => $stats
            ));
        } else {
            wp_send_json_error(array('message' => 'Failed to save Performance settings'));
        }
    }

    /**
     * Schedule transient cleanup cron job
     * Runs daily to clean up expired transients and reduce database load
     */
    public function schedule_transient_cleanup_cron()
    {
        // Clear any existing scheduled event first
        $this->unschedule_transient_cleanup_cron();
        
        // Schedule new cron job daily
        if (!wp_next_scheduled('metasync_cleanup_transients')) {
            $scheduled = wp_schedule_event(time(), 'metasync_daily_cleanup', 'metasync_cleanup_transients');
            
            if (!$scheduled) {
                error_log('MetaSync: Failed to schedule transient cleanup cron job'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
            }
        }
    }
    
    /**
     * Unschedule transient cleanup cron job
     */
    public function unschedule_transient_cleanup_cron()
    {
        $timestamp = wp_next_scheduled('metasync_cleanup_transients');
        if ($timestamp) {
            wp_unschedule_event($timestamp, 'metasync_cleanup_transients');
            error_log('MetaSync: Transient cleanup cron job unscheduled'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- unreachable in production
        }
    }
    
    /**
     * Maybe schedule transient cleanup cron job
     * Called on init hook - always schedules for database maintenance
     */
    public function maybe_schedule_transient_cleanup_cron()
    {
        if (!wp_next_scheduled('metasync_cleanup_transients')) {
            $this->schedule_transient_cleanup_cron();
        }
    }

    /**
     * Schedule hidden post manager cron job (runs every 7 days)
     * Called on init hook - always schedules for template checking
     */
    public function maybe_schedule_hidden_post_check()
    {
        if (!wp_next_scheduled('metasync_hidden_post_check')) {
            $scheduled = wp_schedule_event(time(), 'metasync_weekly', 'metasync_hidden_post_check');
            
            if (!$scheduled) {
                error_log('MetaSync: Failed to schedule hidden post manager cron job'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
            }
        }
    }

    /**
     * Schedule OTTO 404 exclusion recheck cron job (runs daily)
     * Rechecks URLs auto-excluded due to 404 after 7 days; removes from exclusion if now available
     */
    public function maybe_schedule_otto_recheck_404_cron()
    {
        if (!wp_next_scheduled('metasync_otto_recheck_404_exclusions')) {
            $scheduled = wp_schedule_event(time(), 'metasync_daily_cleanup', 'metasync_otto_recheck_404_exclusions');
            if (!$scheduled) {
                error_log('MetaSync: Failed to schedule OTTO 404 recheck cron job'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
            }
        }
    }
    
    /**
     * Execute transient cleanup cron job
     * Cleans up expired transients and plugin-specific transients to reduce database load
     */
    public function execute_transient_cleanup()
    {
        Metasync_Admin_Ajax::instance()->execute_transient_cleanup();
    }

    // -------------------------------------------------------------------------
    // DB CLEANUP — cron scheduling, execution, render, AJAX
    // -------------------------------------------------------------------------

    /**
     * Returns saved DB cleanup settings with defaults merged in.
     */
    private function get_db_cleanup_settings() {
        $defaults = array(
            'enabled'                  => false,
            'clean_post_revisions'     => true,
            'clean_trashed_posts'      => true,
            'clean_trashed_comments'   => true,
            'clean_spam_comments'      => true,
            'clean_expired_transients' => true,
            'clean_orphaned_postmeta'  => true,
            'last_run_at'              => 0,
            'last_run_stats'           => array(),
        );
        $saved = get_option('metasync_db_cleanup_settings', array());
        return array_merge($defaults, $saved);
    }

    /**
     * Schedules the weekly DB cleanup cron if the feature is enabled and not yet scheduled.
     */
    public function maybe_schedule_db_cleanup_cron() {
        $settings = $this->get_db_cleanup_settings();
        if (!empty($settings['enabled'])) {
            if (!wp_next_scheduled('metasync_db_cleanup')) {
                wp_schedule_event(time(), 'metasync_weekly', 'metasync_db_cleanup');
            }
        } else {
            $this->unschedule_db_cleanup_cron();
        }
    }

    /**
     * Removes the DB cleanup cron event.
     */
    public function unschedule_db_cleanup_cron() {
        $timestamp = wp_next_scheduled('metasync_db_cleanup');
        if ($timestamp) {
            wp_unschedule_event($timestamp, 'metasync_db_cleanup');
        }
    }

    /**
     * Cron callback: runs each enabled cleanup task and records stats.
     * Never calls wp_cache_flush() — only targeted DB deletes.
     */
    public function execute_db_cleanup() {
        global $wpdb;

        $settings = $this->get_db_cleanup_settings();
        $stats    = array();
        $start    = microtime(true);

        try {
            // 1. Post revisions
            if (!empty($settings['clean_post_revisions'])) {
                $stats['post_revisions'] = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- bulk site-maintenance operations (revisions/trash/spam/transients/orphans) — no bulk WordPress API exists
                    "DELETE FROM {$wpdb->posts} WHERE post_type = 'revision'"
                );
                // Remove postmeta left behind by deleted revisions
                $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- bulk site-maintenance operations (revisions/trash/spam/transients/orphans) — no bulk WordPress API exists
                    "DELETE pm FROM {$wpdb->postmeta} pm
                     LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                     WHERE p.ID IS NULL"
                );
            }

            // 2. Trashed posts + their postmeta
            if (!empty($settings['clean_trashed_posts'])) {
                // Collect IDs first to cleanly remove postmeta
                $trashed_ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- bulk site-maintenance operations (revisions/trash/spam/transients/orphans) — no bulk WordPress API exists
                    "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'trash'"
                );
                if (!empty($trashed_ids)) {
                    $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- bulk site-maintenance operations (revisions/trash/spam/transients/orphans) — no bulk WordPress API exists
                        $wpdb->prepare(
                            'DELETE FROM ' . $wpdb->postmeta . ' WHERE post_id IN (' . implode(',', array_fill(0, count($trashed_ids), '%d')) . ')',
                            $trashed_ids
                        )
                    );
                    $stats['trashed_posts'] = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- bulk site-maintenance operations (revisions/trash/spam/transients/orphans) — no bulk WordPress API exists
                        "DELETE FROM {$wpdb->posts} WHERE post_status = 'trash'"
                    );
                } else {
                    $stats['trashed_posts'] = 0;
                }
            }

            // 3. Trashed comments
            if (!empty($settings['clean_trashed_comments'])) {
                $stats['trashed_comments'] = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- bulk site-maintenance operations (revisions/trash/spam/transients/orphans) — no bulk WordPress API exists
                    "DELETE FROM {$wpdb->comments} WHERE comment_approved = 'trash'"
                );
            }

            // 4. Spam comments
            if (!empty($settings['clean_spam_comments'])) {
                $stats['spam_comments'] = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- bulk site-maintenance operations (revisions/trash/spam/transients/orphans) — no bulk WordPress API exists
                    "DELETE FROM {$wpdb->comments} WHERE comment_approved = 'spam'"
                );
            }

            // 5. Expired transients — direct SQL, no cache flush
            if (!empty($settings['clean_expired_transients'])) {
                // Delete timeout rows that have already expired
                $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- bulk site-maintenance operations (revisions/trash/spam/transients/orphans) — no bulk WordPress API exists
                    "DELETE FROM {$wpdb->options}
                     WHERE option_name LIKE '\_transient\_timeout\_%'
                     AND option_value + 0 < UNIX_TIMESTAMP()"
                );
                // Delete value rows whose timeout row no longer exists
                $stats['expired_transients'] = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- bulk site-maintenance operations (revisions/trash/spam/transients/orphans) — no bulk WordPress API exists
                    "DELETE o FROM {$wpdb->options} o
                     LEFT JOIN {$wpdb->options} t
                       ON t.option_name = CONCAT('_transient_timeout_', SUBSTRING(o.option_name, 12))
                     WHERE o.option_name LIKE '\_transient\_%'
                       AND o.option_name NOT LIKE '\_transient\_timeout\_%'
                       AND t.option_id IS NULL"
                );
            }

            // 6. Orphaned postmeta (post_id references a post that no longer exists)
            if (!empty($settings['clean_orphaned_postmeta'])) {
                $stats['orphaned_postmeta'] = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- bulk site-maintenance operations (revisions/trash/spam/transients/orphans) — no bulk WordPress API exists
                    "DELETE pm FROM {$wpdb->postmeta} pm
                     LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                     WHERE p.ID IS NULL"
                );
            }

            $stats['execution_ms'] = round((microtime(true) - $start) * 1000, 2);

            // Persist last-run timestamp and stats
            $settings['last_run_at']    = time();
            $settings['last_run_stats'] = $stats;
            update_option('metasync_db_cleanup_settings', $settings);

        } catch (Exception $e) {
            error_log('MetaSync: DB cleanup failed — ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
        }
    }

    /**
     * Renders the Database Cleanup accordion section in Advanced Settings.
     */
    public function render_db_cleanup_section() {
        $settings  = $this->get_db_cleanup_settings();
        $last_run  = !empty($settings['last_run_at']) ? $settings['last_run_at'] : 0;
        $stats     = !empty($settings['last_run_stats']) ? $settings['last_run_stats'] : array();
        $next_run  = wp_next_scheduled('metasync_db_cleanup');

        $task_labels = array(
            'clean_post_revisions'     => 'Post revisions',
            'clean_trashed_posts'      => 'Trashed posts',
            'clean_trashed_comments'   => 'Trashed comments',
            'clean_spam_comments'      => 'Spam comments',
            'clean_expired_transients' => 'Expired transients',
            'clean_orphaned_postmeta'  => 'Orphaned post meta',
        );
        ?>
        <div style="background: var(--dashboard-card-bg); padding: 20px; border-radius: 8px;">
            <p style="color: var(--dashboard-text-secondary); margin: 0 0 20px 0;">
                Remove orphaned database rows that accumulate over time and slow down queries. Runs weekly via WP-Cron when enabled.
            </p>

            <form id="metasync-db-cleanup-settings-form" method="post">
                <?php wp_nonce_field('metasync_db_cleanup_settings_nonce', 'db_cleanup_settings_nonce'); ?>

                <!-- Enable weekly cleanup -->
                <div style="background: var(--dashboard-card-bg-alt, rgba(255,255,255,0.05)); border: 1px solid var(--dashboard-border); border-radius: 8px; padding: 20px; margin-bottom: 20px;">
                    <label style="display: flex; align-items: center; gap: 10px; cursor: pointer;">
                        <input type="checkbox"
                               id="db_cleanup_enabled"
                               name="enabled"
                               value="1"
                               <?php checked(!empty($settings['enabled'])); ?>
                               style="width: 16px; height: 16px; cursor: pointer;" />
                        <span style="color: var(--dashboard-text-primary); font-weight: 600; font-size: 14px;">
                            Enable Weekly AI Cleanup
                        </span>
                    </label>
                    <p style="color: var(--dashboard-text-secondary); font-size: 12px; margin: 8px 0 0 26px;">
                        Schedules an automatic cleanup every 7 days via WP-Cron.
                        <?php if ($next_run): ?>
                            Next run: <strong style="color: var(--dashboard-text-primary);"><?php echo esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $next_run)); ?></strong>
                        <?php endif; ?>
                    </p>
                </div>

                <!-- Cleanup tasks -->
                <div style="background: var(--dashboard-card-bg-alt, rgba(255,255,255,0.05)); border: 1px solid var(--dashboard-border); border-radius: 8px; padding: 20px; margin-bottom: 20px;">
                    <h3 style="color: var(--dashboard-text-primary); margin: 0 0 16px 0; font-size: 16px; font-weight: 600;">Cleanup Tasks</h3>
                    <?php foreach ($task_labels as $key => $label): ?>
                    <label style="display: flex; align-items: center; gap: 10px; margin-bottom: 12px; cursor: pointer;">
                        <input type="checkbox"
                               name="<?php echo esc_attr($key); ?>"
                               value="1"
                               <?php checked(!empty($settings[$key])); ?>
                               style="width: 16px; height: 16px; cursor: pointer;" />
                        <span style="color: var(--dashboard-text-primary); font-size: 14px;"><?php echo esc_html($label); ?></span>
                    </label>
                    <?php endforeach; ?>
                </div>

                <!-- Last run info -->
                <div id="metasync-db-cleanup-last-run"
                     style="background: var(--dashboard-card-bg-alt, rgba(255,255,255,0.05)); border: 1px solid var(--dashboard-border); border-radius: 8px; padding: 20px; margin-bottom: 20px; <?php echo $last_run ? '' : 'display:none;'; ?>">
                    <h3 style="color: var(--dashboard-text-primary); margin: 0 0 12px 0; font-size: 16px; font-weight: 600;">Last Cleanup</h3>
                    <p id="metasync-db-cleanup-last-run-time" style="color: var(--dashboard-text-secondary); font-size: 13px; margin: 0 0 10px 0;">
                        <?php echo $last_run ? esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $last_run)) : ''; ?>
                    </p>
                    <div id="metasync-db-cleanup-stats" style="display: flex; flex-wrap: wrap; gap: 10px;">
                        <?php foreach ($stats as $stat_key => $count): ?>
                            <?php if ($stat_key === 'execution_ms') continue; ?>
                            <span style="background: rgba(34,197,94,0.1); border: 1px solid rgba(34,197,94,0.3); color: #22c55e; padding: 4px 10px; border-radius: 4px; font-size: 12px;">
                                <?php echo esc_html(str_replace('_', ' ', $stat_key)); ?>: <?php echo intval($count); ?>
                            </span>
                        <?php endforeach; ?>
                        <?php if (!empty($stats['execution_ms'])): ?>
                            <span style="color: var(--dashboard-text-secondary); font-size: 12px; align-self: center;">
                                in <?php echo esc_html($stats['execution_ms']); ?>ms
                            </span>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Buttons -->
                <div style="display: flex; gap: 12px; align-items: center; margin-top: 4px;">
                    <button type="submit"
                            id="metasync-db-cleanup-save-btn"
                            class="button button-primary"
                            style="padding: 10px 20px; font-size: 14px; font-weight: 500;">
                        <span class="save-text">Save Settings</span>
                        <span class="save-spinner" style="display:none; margin-left: 8px;">⏳</span>
                    </button>
                    <button type="button"
                            id="metasync-db-cleanup-run-btn"
                            class="button"
                            style="padding: 10px 20px; font-size: 14px; font-weight: 500;">
                        <span class="run-text">Run Cleanup Now</span>
                        <span class="run-spinner" style="display:none; margin-left: 8px;">⏳</span>
                    </button>
                </div>

                <!-- Messages -->
                <div id="metasync-db-cleanup-message" style="display:none; margin-top: 16px; padding: 12px; border-radius: 6px;"></div>
            </form>
        </div>

        <script>
        jQuery(document).ready(function($) {
            var $form    = $('#metasync-db-cleanup-settings-form');
            var $saveBtn = $('#metasync-db-cleanup-save-btn');
            var $runBtn  = $('#metasync-db-cleanup-run-btn');
            var $message = $('#metasync-db-cleanup-message');

            function showMessage(text, type) {
                $message.css({
                    'background' : type === 'success' ? 'rgba(34,197,94,0.1)'  : 'rgba(239,68,68,0.1)',
                    'border'     : '1px solid ' + (type === 'success' ? 'rgba(34,197,94,0.3)' : 'rgba(239,68,68,0.3)'),
                    'color'      : type === 'success' ? '#22c55e' : '#ef4444',
                    'padding'    : '12px 16px',
                    'border-radius' : '6px',
                    'font-size'  : '14px',
                    'line-height': '1.5',
                    'display'    : 'block'
                }).html('<strong style="margin-right:8px;">' + (type === 'success' ? '✓' : '✗') + '</strong>' + text).show();

                if (type === 'success') {
                    setTimeout(function() { $message.fadeOut(300); }, 5000);
                }
            }

            // Save settings
            $form.on('submit', function(e) {
                e.preventDefault();
                $saveBtn.prop('disabled', true);
                $saveBtn.find('.save-text').text('Saving...');
                $saveBtn.find('.save-spinner').show();
                $message.hide();

                $.ajax({
                    url  : ajaxurl,
                    type : 'POST',
                    data : $form.serialize() + '&action=metasync_save_db_cleanup_settings',
                    success: function(response) {
                        $saveBtn.prop('disabled', false);
                        $saveBtn.find('.save-text').text('Save Settings');
                        $saveBtn.find('.save-spinner').hide();
                        if (response.success) {
                            showMessage(response.data.message, 'success');
                            // Update next-run label if returned
                            if (response.data.next_run_label) {
                                $('#db_cleanup_enabled').closest('label')
                                    .next('p').find('strong').text(response.data.next_run_label);
                            }
                        } else {
                            showMessage(response.data.message || 'Error saving settings.', 'error');
                        }
                    },
                    error: function() {
                        $saveBtn.prop('disabled', false);
                        $saveBtn.find('.save-text').text('Save Settings');
                        $saveBtn.find('.save-spinner').hide();
                        showMessage('An error occurred. Please try again.', 'error');
                    }
                });
            });

            // Run cleanup now — sends current form state so unsaved changes are respected
            $runBtn.on('click', function() {
                $runBtn.prop('disabled', true);
                $runBtn.find('.run-text').text('Running...');
                $runBtn.find('.run-spinner').show();
                $message.hide();

                $.ajax({
                    url  : ajaxurl,
                    type : 'POST',
                    data : $form.serialize() + '&action=metasync_run_db_cleanup',
                    success: function(response) {
                        $runBtn.prop('disabled', false);
                        $runBtn.find('.run-text').text('Run Cleanup Now');
                        $runBtn.find('.run-spinner').hide();

                        if (response.success) {
                            showMessage(response.data.message, 'success');

                            // Update last-run panel
                            if (response.data.timestamp_label) {
                                $('#metasync-db-cleanup-last-run').show();
                                $('#metasync-db-cleanup-last-run-time').text(response.data.timestamp_label);
                            }
                            if (response.data.stats_html) {
                                $('#metasync-db-cleanup-stats').html(response.data.stats_html);
                            }
                        } else {
                            showMessage(response.data.message || 'Cleanup failed.', 'error');
                        }
                    },
                    error: function() {
                        $runBtn.prop('disabled', false);
                        $runBtn.find('.run-text').text('Run Cleanup Now');
                        $runBtn.find('.run-spinner').hide();
                        showMessage('An error occurred. Please try again.', 'error');
                    }
                });
            });
        });
        </script>
        <?php
    }

    /**
     * AJAX: Save DB cleanup settings and reschedule cron accordingly.
     */
    public function ajax_save_db_cleanup_settings() {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce is validated immediately by wp_verify_nonce().
        if (!isset($_POST['db_cleanup_settings_nonce']) ||
            !wp_verify_nonce(wp_unslash($_POST['db_cleanup_settings_nonce']), 'metasync_db_cleanup_settings_nonce')) {
            wp_send_json_error(array('message' => 'Invalid security token. Please refresh the page and try again.'));
            return;
        }

        if (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error(array('message' => 'Insufficient permissions.'));
            return;
        }

        $existing = $this->get_db_cleanup_settings();

        $task_keys = array(
            'clean_post_revisions',
            'clean_trashed_posts',
            'clean_trashed_comments',
            'clean_spam_comments',
            'clean_expired_transients',
            'clean_orphaned_postmeta',
        );

        $new_settings = array(
            'enabled'        => !empty($_POST['enabled']),
            'last_run_at'    => $existing['last_run_at'],
            'last_run_stats' => $existing['last_run_stats'],
        );

        foreach ($task_keys as $key) {
            $new_settings[$key] = !empty($_POST[$key]);
        }

        update_option('metasync_db_cleanup_settings', $new_settings);

        // Reschedule based on new enabled state
        if (!empty($new_settings['enabled'])) {
            if (!wp_next_scheduled('metasync_db_cleanup')) {
                wp_schedule_event(time(), 'metasync_weekly', 'metasync_db_cleanup');
            }
            $next_run       = wp_next_scheduled('metasync_db_cleanup');
            $next_run_label = $next_run
                ? date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $next_run)
                : '';
            wp_send_json_success(array(
                'message'        => 'Settings saved. Weekly cleanup is enabled.',
                'next_run_label' => $next_run_label,
            ));
        } else {
            $this->unschedule_db_cleanup_cron();
            wp_send_json_success(array(
                'message' => 'Settings saved. Weekly cleanup is disabled.',
            ));
        }
    }

    /**
     * AJAX: Manually trigger the DB cleanup and return stats for the UI.
     * Persists current form state first so unsaved checkbox changes are respected.
     */
    public function ajax_run_db_cleanup() {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce is validated immediately by wp_verify_nonce().
        if (!isset($_POST['db_cleanup_settings_nonce']) ||
            !wp_verify_nonce(wp_unslash($_POST['db_cleanup_settings_nonce']), 'metasync_db_cleanup_settings_nonce')) {
            wp_send_json_error(array('message' => 'Invalid security token.'));
            return;
        }

        if (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error(array('message' => 'Insufficient permissions.'));
            return;
        }

        // Save current form state before running so the cleanup uses what the user sees
        $existing  = $this->get_db_cleanup_settings();
        $task_keys = array(
            'clean_post_revisions',
            'clean_trashed_posts',
            'clean_trashed_comments',
            'clean_spam_comments',
            'clean_expired_transients',
            'clean_orphaned_postmeta',
        );
        $to_save = array(
            'enabled'        => !empty($_POST['enabled']),
            'last_run_at'    => $existing['last_run_at'],
            'last_run_stats' => $existing['last_run_stats'],
        );
        foreach ($task_keys as $key) {
            $to_save[$key] = !empty($_POST[$key]);
        }
        update_option('metasync_db_cleanup_settings', $to_save);

        // Reschedule cron to match the (possibly updated) enabled state
        if (!empty($to_save['enabled'])) {
            if (!wp_next_scheduled('metasync_db_cleanup')) {
                wp_schedule_event(time(), 'metasync_weekly', 'metasync_db_cleanup');
            }
        } else {
            $this->unschedule_db_cleanup_cron();
        }

        $this->execute_db_cleanup();

        $tasks_enabled = 0;
        foreach ($task_keys as $task_key) {
            if (!empty($to_save[$task_key])) {
                $tasks_enabled++;
            }
        }
        Metasync_PostHog::feature('db_cleanup_run', array(
            'tasks_enabled' => $tasks_enabled,
            'scheduled_enabled' => !empty($to_save['enabled']),
        ));

        $settings        = $this->get_db_cleanup_settings();
        $stats           = $settings['last_run_stats'];
        $timestamp_label = date_i18n(
            get_option('date_format') . ' ' . get_option('time_format'),
            $settings['last_run_at']
        );

        // Build stats badges HTML
        $stat_labels = array(
            'post_revisions'     => 'Post revisions',
            'trashed_posts'      => 'Trashed posts',
            'trashed_comments'   => 'Trashed comments',
            'spam_comments'      => 'Spam comments',
            'expired_transients' => 'Expired transients',
            'orphaned_postmeta'  => 'Orphaned post meta',
        );

        $stats_html = '';
        foreach ($stat_labels as $key => $label) {
            if (isset($stats[$key])) {
                $stats_html .= '<span style="background:rgba(34,197,94,0.1);border:1px solid rgba(34,197,94,0.3);color:#22c55e;padding:4px 10px;border-radius:4px;font-size:12px;">'
                    . esc_html($label) . ': ' . intval($stats[$key]) . '</span> ';
            }
        }
        if (!empty($stats['execution_ms'])) {
            $stats_html .= '<span style="color:var(--dashboard-text-secondary);font-size:12px;align-self:center;">in '
                . esc_html($stats['execution_ms']) . 'ms</span>';
        }

        wp_send_json_success(array(
            'message'         => 'Cleanup completed successfully.',
            'timestamp_label' => $timestamp_label,
            'stats_html'      => $stats_html,
        ));
    }

    /**
     * AJAX handler to add excluded URL for OTTO
     */
    public function ajax_otto_add_excluded_url()
    {
        Metasync_Otto_Cache_Manager::instance()->ajax_otto_add_excluded_url();
    }

    /**
     * AJAX handler to delete excluded URL for OTTO
     */
    public function ajax_otto_delete_excluded_url()
    {
        Metasync_Otto_Cache_Manager::instance()->ajax_otto_delete_excluded_url();
    }

    /**
     * AJAX handler to recheck if an excluded URL is now available
     * Used for "Recheck" action on Excluded URLs list
     */
    public function ajax_otto_recheck_excluded_url()
    {
        Metasync_Otto_Cache_Manager::instance()->ajax_otto_recheck_excluded_url();
    }

    /**
     * AJAX handler to get excluded URLs with pagination
     */
    public function ajax_otto_get_excluded_urls()
    {
        Metasync_Otto_Cache_Manager::instance()->ajax_otto_get_excluded_urls();
    }
    
    /**
     * AJAX handler for submitting issue reports to Sentry
     * 
     * @since 2.5.10
     * @return void Sends JSON response and exits
     */
    public function ajax_submit_issue_report()
    {
        Metasync_Admin_Ajax::instance()->ajax_submit_issue_report();
    }

    /**
     * Format duration seconds into human-readable label
     *
     * @since 2.5.11
     * @param int $seconds Duration in seconds
     * @return string Human-readable duration
     */

    /**
     * AJAX handler for password recovery
     * Sends the whitelabel settings password to the configured recovery email
     */
    public function ajax_recover_password()
    {
        Metasync_Admin_Ajax::instance()->ajax_recover_password();
    }

    /**
     * AJAX handler for saving theme preference
     * Saves the user's theme choice (light/dark) to WordPress options
     */
    public function ajax_save_theme()
    {
        Metasync_Admin_Ajax::instance()->ajax_save_theme();
    }

    /**
     * AJAX handler for tracking 1-click activation in GA4
     */
    public function ajax_track_one_click_activation()
    {
        Metasync_Admin_Ajax::instance()->ajax_track_one_click_activation();
    }

    /**
     * Handler for exporting whitelabel settings to a zip file
     * Uses admin-post action for file downloads
     */
    public function handle_export_whitelabel_settings()
    {
        Metasync_Admin_Ajax::instance()->handle_export_whitelabel_settings();
    }

    /**
     * Settings Transfer: AJAX handlers + JSON file download delegate to
     * Metasync_Admin_Ajax (nonce/capability checks live there).
     */
    public function ajax_settings_transfer_export()
    {
        Metasync_Admin_Ajax::instance()->ajax_settings_transfer_export();
    }

    public function ajax_settings_transfer_preview()
    {
        Metasync_Admin_Ajax::instance()->ajax_settings_transfer_preview();
    }

    public function ajax_settings_transfer_apply()
    {
        Metasync_Admin_Ajax::instance()->ajax_settings_transfer_apply();
    }

    public function ajax_settings_transfer_undo()
    {
        Metasync_Admin_Ajax::instance()->ajax_settings_transfer_undo();
    }

    public function handle_export_settings_file()
    {
        Metasync_Admin_Ajax::instance()->handle_export_settings_file();
    }


    /**
     * Add custom column to posts/pages list for HTML-converted pages
     *
     * @param array $columns Existing columns
     * @return array Modified columns
     */
    public function add_html_converted_column($columns)
    {
        // Add column after the title column
        $new_columns = array();
        foreach ($columns as $key => $value) {
            $new_columns[$key] = $value;
            if ($key === 'title') {
                $new_columns['metasync_html_source'] = __('Source', 'metasync');
            }
        }
        return $new_columns;
    }

    /**
     * Render content for the HTML-converted column
     *
     * @param string $column_name Name of the column
     * @param int $post_id Post ID
     */
    public function render_html_converted_column($column_name, $post_id)
    {
        if ($column_name !== 'metasync_html_source') {
            return;
        }

        // Check if this is an HTML-converted page
        $has_raw_html = get_post_meta($post_id, '_metasync_raw_html_enabled', true);
        $has_custom_css = get_post_meta($post_id, '_metasync_custom_css', true);

        // If page has raw HTML or custom CSS from conversion, show badge
        if ($has_raw_html || !empty($has_custom_css)) {
            $label = $this->get_html_source_label();
            $tooltip = sprintf(
                /* translators: %s: HTML source label. */
                __('This page was created using %s HTML-to-Builder converter', 'metasync'),
                $label
            );

            echo sprintf(
                '<span class="metasync-html-badge" title="%s">
                    <span class="metasync-badge-icon">⚡</span>
                    <span class="metasync-badge-text">%s</span>
                </span>',
                esc_attr($tooltip),
                esc_html($label)
            );
        }
    }

    /**
     * Get the label for HTML-converted pages (respects whitelabel settings)
     *
     * @return string Label to display
     */
    private function get_html_source_label()
    {
        $whitelabel_company = Metasync::get_whitelabel_company_name();
        if (!empty($whitelabel_company)) {
            return $whitelabel_company . ' AI';
        }
        return Metasync::get_effective_plugin_name() . ' AI';
    }

    /**
     * Add source notice banner in the page editor
     *
     * @param WP_Post $post Current post object
     */
    public function add_editor_source_notice($post)
    {
        if (!$post || !in_array($post->post_type, array('post', 'page'))) {
            return;
        }

        // Don't show the "HTML-to-Builder converter" banner on LPS-synced / custom-HTML
        // pages: those are raw-HTML store-and-serve pages, NOT actually converted to a
        // page builder, so the banner mislabels them. It still shows for pages genuinely
        // produced by the converter.
        if (function_exists('metasync_is_custom_or_lps_page') && metasync_is_custom_or_lps_page($post->ID)) {
            return;
        }

        $has_raw_html = get_post_meta($post->ID, '_metasync_raw_html_enabled', true);
        $has_custom_css = get_post_meta($post->ID, '_metasync_custom_css', true);

        if ($has_raw_html || !empty($has_custom_css)) {
            $label = $this->get_html_source_label();
            $message = sprintf(
                /* translators: %s: HTML source label. */
                __('This page was created using %s HTML-to-Builder converter. The design is preserved with custom CSS and inline styles.', 'metasync'),
                '<strong>' . esc_html($label) . '</strong>'
            );

            echo sprintf(
                '<div class="metasync-editor-notice notice notice-info is-dismissible">
                    <div class="metasync-editor-notice-content">
                        <span class="metasync-editor-badge">
                            <span class="metasync-badge-icon">⚡</span>
                            <span class="metasync-badge-text">%s</span>
                        </span>
                        <p class="metasync-editor-message">%s</p>
                    </div>
                </div>',
                esc_html($label),
                wp_kses($message, array('strong' => array()))
            );
        }
    }

    /**
     * Add source display in quick edit panel
     *
     * @param string $column_name Column name
     * @param string $post_type Post type
     */
    public function add_quick_edit_source_display($column_name, $post_type)
    {
        if ($column_name !== 'metasync_html_source') {
            return;
        }

        if (!in_array($post_type, array('post', 'page'))) {
            return;
        }

        ?>
        <fieldset class="inline-edit-col-left metasync-quick-edit-source">
            <div class="inline-edit-col">
                <label>
                    <span class="title"><?php esc_html_e('Source', 'metasync'); ?></span>
                    <span class="metasync-quick-edit-badge-container"></span>
                </label>
            </div>
        </fieldset>
        <?php
    }

    /**
     * Add dashboard widget for HTML-converted pages
     */
    public function add_html_pages_dashboard_widget()
    {
        $label = $this->get_html_source_label();
        /* translators: %s: HTML source label. */
        $widget_title = sprintf(__('%s Pages', 'metasync'), $label);

        wp_add_dashboard_widget(
            'metasync_html_pages_widget',
            $widget_title,
            array($this, 'render_html_pages_dashboard_widget')
        );
    }

    /**
     * Render the dashboard widget content
     */
    public function render_html_pages_dashboard_widget()
    {
        Metasync_Admin_Ajax::instance()->render_html_pages_dashboard_widget();
    }

    /**
     * Bot Statistics page callback
     * Displays bot detection statistics and logs
     */
    public function create_admin_bot_statistics_page()
    {
        require_once plugin_dir_path(dirname(__FILE__)) . 'views/metasync-otto-bot-statistics.php';
    }

    /**
     * AJAX handler for resetting bot statistics
     */
    public function ajax_reset_bot_stats()
    {
        check_ajax_referer('metasync_reset_bot_stats', 'nonce');

        if (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error(['message' => 'Insufficient permissions.']);
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'otto/class-metasync-otto-bot-statistics-database.php';
        $db = Metasync_Otto_Bot_Statistics_Database::get_instance();

        $result = $db->reset_statistics();

        if ($result) {
            wp_send_json_success(['message' => 'Statistics reset successfully.']);
        } else {
            wp_send_json_error(['message' => 'Failed to reset statistics.']);
        }
    }

    /**
     * AJAX handler for sending URLs to Google Instant Indexing API
     *
     * @since 2.5.19
     * @return void Sends JSON response and exits
     */
    public function ajax_send_giapi()
    {
        check_ajax_referer('metasync_nonce', 'nonce');

        if (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
        }

        $post_data = metasync_sanitize_input_array($_POST);
        if (!isset($post_data['metasync_giapi_url'])) {
            return;
        }

        // Parse URLs from textarea input (one per line)
        $urls = array_values(array_filter(array_map('trim', explode("\n", sanitize_textarea_field(wp_unslash($post_data['metasync_giapi_url']))))));

        if (empty($urls)) {
            return;
        }

        if (!isset($post_data['metasync_giapi_action'])) {
            return;
        }
        $action = sanitize_title($post_data['metasync_giapi_action']);

        // Map form action values to google_index_direct action values

        // A console submit is a deliberate action: drop the token-failure
        // negative cache so one real attempt is always made, instead of
        // failing fast on a background auto-submit's recent failure.
        if (function_exists('google_index_direct')) {
            google_index_direct()->clear_token_failure_cache();
        }
        if ($action === 'remove') {
            $action = 'delete';
        }

        header('Content-type: application/json');

        $result_data = [];
        foreach ($urls as $i => $url) {
            $url = esc_url_raw($url);
            if (empty($url)) {
                continue;
            }

            if ($action === 'status') {
                $result = google_index_direct()->get_url_status($url);
            } else {
                $result = google_index_direct()->index_url($url, $action);
            }

            $key = 'url-' . $i;
            if (!empty($result['success'])) {
                $result_data[$key] = $result['data'];
            } else {
                $result_data[$key] = (object) [
                    'error' => (object) [
                        'code' => isset($result['error']['code']) ? $result['error']['code'] : 400,
                        'message' => isset($result['error']['message']) ? $result['error']['message'] : 'Unknown error',
                    ]
                ];
            }
        }

        // Counts only: URLs and API responses never leave the site.
        $failed_urls = 0;
        foreach ($result_data as $entry) {
            if (is_object($entry) && isset($entry->error)) {
                $failed_urls++;
            }
        }
        Metasync_PostHog::feature('google_indexing_submitted', array(
            'action' => in_array($action, array('update', 'delete', 'status'), true) ? $action : 'other',
            'url_count' => min(100, count($result_data)),
            'failed_count' => min(100, $failed_urls),
        ));

        // For single URL, unwrap from the batch format (matches old behavior)
        if (count($result_data) === 1) {
            $result_data = reset($result_data);
        }

        wp_send_json($result_data);
        wp_die();
    }

    /**
     * AJAX handler for sending URLs to Bing via IndexNow API
     *
     * @since 2.5.19
     * @return void Sends JSON response and exits
     */
    public function ajax_send_bing_indexnow()
    {
        check_ajax_referer('metasync_nonce', 'nonce');

        if (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'bing-index/class-metasync-bing-instant-index.php';
        $bing_instant_index = new Metasync_Bing_Instant_Index();
        $bing_instant_index->send();
    }

    /**
     * Save Bing instant indexing settings from inline form (Indexation Control page)
     *
     * @since 2.5.19
     * @return bool True on success, false on failure
     */
    private function save_bing_inline_settings_ajax() {
        return Metasync_Settings_Registration::instance()->save_bing_inline_settings_ajax();
    }

    /**
     * Add instant indexing action links to post/page rows
     *
     * @since 2.5.19
     * @param array $actions Current actions
     * @param WP_Post $post Current post object
     * @return array Modified actions
     */
    public function add_instant_indexing_post_actions($actions, $post)
    {
        // Add Google Instant Indexing links
        $options = get_option('metasync_options_instant_indexing', ['json_key' => '', 'post_types' => []]);
        $post_types = isset($options['post_types']) && is_array($options['post_types']) ? $options['post_types'] : [];

        if (in_array($post->post_type, $post_types) && $post->post_status == 'publish') {
            $link = get_permalink($post);

            // Get menu slug (support white label)
            $general_options = Metasync::get_option('general') ?? [];
            $menu_slug = !empty($general_options['white_label_plugin_menu_slug']) ? $general_options['white_label_plugin_menu_slug'] : 'searchatlas';
            $page_slug = $menu_slug . '-google-console';

            $actions['index-update'] = '<a href="' . admin_url("admin.php?page=" . $page_slug . "&postaction=update&posturl=" . rawurlencode($link)) . '" title="" rel="permalink">Update Google Index</a>';
            $actions['index-status'] = '<a href="' . admin_url("admin.php?page=" . $page_slug . "&postaction=status&posturl=" . rawurlencode($link)) . '" title="" rel="permalink">Status Google Index</a>';
        }

        // Add Bing Instant Indexing links
        require_once plugin_dir_path(dirname(__FILE__)) . 'bing-index/class-metasync-bing-instant-index.php';
        $bing_instant_index = new Metasync_Bing_Instant_Index();
        $actions = $bing_instant_index->bing_instant_index_post_link($actions, $post);

        return $actions;
    }

    /**
     * Auto-submit post to instant indexing services when published
     *
     * @since 2.5.19
     * @param int $post_id Post ID
     * @param WP_Post $post Post object
     * @param bool $update Whether this is an update
     * @return void
     */
    public function auto_submit_to_instant_indexing($post_id, $post, $update)
    {
        // Skip revisions, autosaves, and non-published posts
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }
        if ($post->post_status !== 'publish') {
            return;
        }
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        // Auto-submit to Google Instant Indexing
        $seo_controls = Metasync::get_option('seo_controls');
        if (!empty($seo_controls['enable_googleinstantindex']) && $seo_controls['enable_googleinstantindex'] === 'true') {
            $options = get_option('metasync_options_instant_indexing', ['post_types' => []]);
            $post_types = isset($options['post_types']) && is_array($options['post_types']) ? $options['post_types'] : [];

            if (in_array($post->post_type, $post_types)) {
                // Hand the post to a delayed single cron event instead of
                // calling the Indexing API inside save_post. The synchronous
                // path chained the 30-second-timeout OAuth token request and
                // the 30-second-timeout publish request into the editor save
                // itself, and save_post fires twice for one classic publish
                // (REST write + meta-box POST), spending two of the 200 daily
                // publish calls. The short delay coalesces that double save
                // into one submission; wp_next_scheduled keeps re-saves from
                // stacking a second event while one is already pending. The
                // cron handler re-checks every gate below before any HTTP.
                if (!wp_next_scheduled('metasync_google_index_submit_event', [(int) $post_id])) {
                    wp_schedule_single_event(time() + 60, 'metasync_google_index_submit_event', [(int) $post_id]);
                }
            }
        }

        // Auto-submit to Bing Instant Indexing
        require_once plugin_dir_path(dirname(__FILE__)) . 'bing-index/class-metasync-bing-instant-index.php';
        $bing_instant_index = new Metasync_Bing_Instant_Index();
        $bing_instant_index->auto_submit_on_publish($post_id, $post, $update);
    }
}
