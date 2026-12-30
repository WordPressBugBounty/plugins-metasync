<?php
if (!defined('ABSPATH')) {
    exit;
}

class Metasync_Admin_Ajax
{
    private static $instance = null;

    private $db_redirection = null;

    public static function instance()
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {}

    /**
     * Discard request-local recovery state after acquiring the shared lock.
     *
     * A request can wait for another recovery/settings request while its
     * WordPress option or transient cache still contains the pre-lock state.
     * Refreshing here makes every decision under the lock use current storage.
     */
    public function refresh_recovery_state_cache($transient_key = '')
    {
        if (!function_exists('wp_cache_delete')) {
            return;
        }

        wp_cache_delete('alloptions', 'options');
        wp_cache_delete(Metasync::option_name, 'options');
        wp_cache_delete('metasync_pw_reset_generation', 'options');

        if ($transient_key !== '') {
            wp_cache_delete($transient_key, 'transient');
            wp_cache_delete('_transient_' . $transient_key, 'options');
            wp_cache_delete('_transient_timeout_' . $transient_key, 'options');
        }
    }

    public function acquire_recovery_lock(&$owner)
    {
        $owner = bin2hex(random_bytes(16));
        $key = 'metasync_pw_recovery_rate_lock';
        if (add_option($key, array('owner' => $owner, 'time' => time()), '', false)) return true;
        $held = get_option($key, array());
        $held_time = is_array($held) ? (int) ($held['time'] ?? 0) : (int) $held;
        // Settings requests may run for up to five minutes. Keep the lease
        // comfortably beyond that bound; shutdown cleanup releases it
        // promptly during normal completion and handled failures.
        if ($held_time > 0 && time() - $held_time > 900) {
            $replacement = array('owner' => $owner, 'time' => time());
            global $wpdb;
            if (isset($wpdb) && is_object($wpdb) && method_exists($wpdb, 'query') && method_exists($wpdb, 'prepare')) {
                $serialize = function ($value) { return function_exists('maybe_serialize') ? maybe_serialize($value) : serialize($value); };
                $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- atomic compare-and-swap on option rows — the WHERE-guarded UPDATE/DELETE is the lock primitive
                    "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                    $serialize($replacement), $key, $serialize($held)
                ));
                if (function_exists('wp_cache_delete')) wp_cache_delete($key, 'options');
            } else {
                update_option($key, $replacement, false);
            }
            $claimed = get_option($key, array());
            return is_array($claimed) && isset($claimed['owner']) && hash_equals((string) $claimed['owner'], (string) $owner);
        }
        return false;
    }

    public function release_recovery_lock($owner)
    {
        $key = 'metasync_pw_recovery_rate_lock';
        $held = get_option($key, array());
        if (is_array($held) && isset($held['owner']) && hash_equals((string) $held['owner'], (string) $owner)) {
            global $wpdb;
            if (isset($wpdb) && is_object($wpdb) && method_exists($wpdb, 'query') && method_exists($wpdb, 'prepare')) {
                $serialized = function_exists('maybe_serialize') ? maybe_serialize($held) : serialize($held);
                $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- atomic compare-and-swap on option rows — the WHERE-guarded UPDATE/DELETE is the lock primitive
                    "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
                    $key,
                    $serialized
                ));
                if (function_exists('wp_cache_delete')) wp_cache_delete($key, 'options');
                return;
            }

            // Test/bootstrap fallback. Production uses the owner-checked SQL
            // delete above so expired-owner cleanup cannot remove a new lock.
            delete_option($key);
        }
    }

    private function persist_recovery_password($stored_representation)
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $options = Metasync::get_option();
            if (!is_array($options)) $options = array();
            if (!isset($options['whitelabel']) || !is_array($options['whitelabel'])) $options['whitelabel'] = array();
            $options['whitelabel']['settings_password'] = $stored_representation;
            Metasync_Settings_Registration::authorize_recovery_password_write(true);
            try {
                $saved = Metasync::set_option($options);
            } finally {
                Metasync_Settings_Registration::authorize_recovery_password_write(false);
            }
            if ($saved) {
                $stored = Metasync::get_option('whitelabel');
                if (is_array($stored) && isset($stored['settings_password']) && hash_equals((string) $stored_representation, (string) $stored['settings_password'])) return true;
            }
        }
        return false;
    }

    private function get_db_redirection()
    {
        if (null === $this->db_redirection) {
            $this->db_redirection = new Metasync_Redirection_Database();
        }
        return $this->db_redirection;
    }

    public function ajax_import_external_data()
    {
        $execution_time = Metasync_Settings_Fields::instance()->get_execution_setting('max_execution_time');
        if (function_exists('set_time_limit')) {
            @set_time_limit($execution_time); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- runtime PHP setting with no WordPress API
        }
        
        Metasync_Settings_Fields::instance()->apply_memory_limit();
        
        check_ajax_referer('metasync_import_external_data', 'nonce');

        if (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error(['message' => 'Insufficient permissions.']);
        }

        $type = isset($_POST['type']) ? sanitize_text_field(wp_unslash($_POST['type'])) : '';
        $plugin = isset($_POST['plugin']) ? sanitize_text_field(wp_unslash($_POST['plugin'])) : '';
        $offset = isset($_POST['offset']) ? intval($_POST['offset']) : 0;

        if (empty($type) || empty($plugin)) {
            wp_send_json_error(['message' => 'Missing required parameters.']);
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-metasync-external-importer.php';
        $importer = new Metasync_External_Importer($this->get_db_redirection());
        $result = ['success' => false, 'message' => 'Unknown import type.'];

        switch ($type) {
            case 'redirections':
                $result = $importer->import_redirections($plugin);
                break;
            case 'sitemap':
                $result = $importer->import_sitemap($plugin);
                break;
            case 'robots':
                $result = $importer->import_robots($plugin);
                break;
            case 'indexation':
                $result = $importer->import_indexation($plugin, ['batch_size' => 50, 'offset' => $offset]);
                break;
            case 'schema':
                $result = $importer->import_schema($plugin);
                break;
        }

        // A schema import that only found already-migrated or unsupported
        // records is an accurate report, not a failure — keep the breakdown
        // with the response so the UI can show each category separately.
        if (isset($result['breakdown'])) {
            $result['breakdown'] = array_map('intval', (array) $result['breakdown']);
        }

        Metasync_PostHog::import_batch($plugin, $type, $result, $offset);

        if ($result['success']) {
            wp_send_json_success($result);
        } else {
            wp_send_json_error($result);
        }
    }

    public function ajax_import_seo_metadata()
    {
        $execution_time = Metasync_Settings_Fields::instance()->get_execution_setting('max_execution_time');
        if (function_exists('set_time_limit')) {
            @set_time_limit($execution_time); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- runtime PHP setting with no WordPress API
        }
        
        Metasync_Settings_Fields::instance()->apply_memory_limit();
        
        check_ajax_referer('metasync_import_seo_metadata', 'nonce');

        if (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error(['message' => 'Insufficient permissions.']);
        }

        $plugin = isset($_POST['plugin']) ? sanitize_text_field(wp_unslash($_POST['plugin'])) : '';
        $import_titles = isset($_POST['import_titles']) ? (bool) intval($_POST['import_titles']) : true;
        $import_descriptions = isset($_POST['import_descriptions']) ? (bool) intval($_POST['import_descriptions']) : true;
        $import_social_text = isset($_POST['import_social_text']) ? (bool) intval($_POST['import_social_text']) : true;
        $import_social_images = isset($_POST['import_social_images']) ? (bool) intval($_POST['import_social_images']) : true;
        $overwrite_existing = isset($_POST['overwrite_existing']) ? (bool) intval($_POST['overwrite_existing']) : false;
        $offset = isset($_POST['offset']) ? intval($_POST['offset']) : 0;

        if (empty($plugin)) {
            wp_send_json_error(['message' => 'Missing required plugin parameter.']);
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-metasync-external-importer.php';
        $importer = new Metasync_External_Importer($this->get_db_redirection());

        $options = [
            'import_titles' => $import_titles,
            'import_descriptions' => $import_descriptions,
            'import_social_text' => $import_social_text,
            'import_social_images' => $import_social_images,
            'overwrite_existing' => $overwrite_existing,
            'batch_size' => 50,
            'offset' => $offset
        ];

        $result = $importer->import_seo_metadata($plugin, $options);

        Metasync_PostHog::import_batch($plugin, 'seo_metadata', $result, $offset, array(
            'overwrite_existing' => $overwrite_existing,
        ));

        if ($result['success']) {
            wp_send_json_success($result);
        } else {
            wp_send_json_error($result);
        }
    }

    public function lgSendCustomerParams()
    {
        check_ajax_referer('metasync_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
            return;
        }
        $sync_request = new Metasync_Sync_Requests();

        # use the existing apikey for backward compatibility
        $token = Metasync::get_plugin_auth_token();

        # declare the call context explicitly so only the Settings
        # "Sync Now" button consumes/stamps the 5-minute manual cooldown.
        $is_heartbeat_tick = filter_var($_POST['is_heart_beat'] ?? false, FILTER_VALIDATE_BOOLEAN);

        # get the response
        $response = $sync_request->SyncCustomerParams($token, $is_heartbeat_tick ? 'heartbeat' : 'manual');

        // Check if response is a throttling error object
        if (is_object($response) && isset($response->throttled) && $response->throttled === true) {
            wp_send_json($response);
            wp_die();
        }

        // Check if response is null/false (other error cases)
        if ($response === null || $response === false) {
            wp_send_json(['error' => 'Sync failed - no response from sync method', 'detail' => 'The sync method returned null or false']);
            wp_die();
        }

        $responseBody = wp_remote_retrieve_body($response);
        $responseCode = wp_remote_retrieve_response_code($response);

        if ($responseCode == 200) {
            # Standardize on current_time('mysql') (WP local timezone) so the
            # value matches what the cron heartbeat writes — otherwise the
            # displayed timestamp flickers between two formats depending on
            # which path wrote last.
            $send_auth_token_timestamp = Metasync::get_option();
            $send_auth_token_timestamp['general']['send_auth_token_timestamp'] = current_time('mysql');
            Metasync::set_option($send_auth_token_timestamp);
            
            Metasync_Heartbeat_Manager::instance()->update_heartbeat_cache_after_sync(true, 'Sync Now - successful data sync');
            
            $result = json_decode($responseBody);
            if ( ! is_object( $result ) ) {
                $result = new stdClass();
            }
            $timestamp = Metasync::get_option('general')['send_auth_token_timestamp'] ?? '';
            $result->send_auth_token_timestamp = $timestamp;
            $result->send_auth_token_diffrence = Metasync_Settings_Fields::instance()->time_elapsed_string($timestamp);
            wp_send_json($result);
            wp_die();
        } else {
            Metasync_Heartbeat_Manager::instance()->update_heartbeat_cache_after_sync(false, 'Sync Now - failed data sync');
        }

        $result = json_decode($responseBody);
        wp_send_json($result);
        wp_die();
    }

    public function ajax_update_db_structure()
    {
        if (!Metasync::current_user_has_plugin_access()) {
            wp_die('Insufficient permissions');
        }

        if (empty($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'metasync_update_db_nonce')) {
            wp_die('Security check failed');
        }

        try {
            $this->get_db_redirection()->force_table_update();

            wp_send_json_success('Database structure updated successfully');
        } catch (Exception $e) {
            wp_send_json_error('Database update failed: ' . $e->getMessage());
        }
    }

    public function ajax_save_wizard_progress()
    {
        check_ajax_referer('metasync_wizard', 'nonce');

        if (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error(array('message' => 'Insufficient permissions'));
        }

        $step = isset($_POST['step']) ? intval($_POST['step']) : 0;
        $raw_data = isset($_POST['data']) ? $_POST['data'] : array();

        // Allowlist top-level wizard data keys to prevent mass assignment
        $allowed_wizard_keys = array('verification', 'seo_settings', 'schema', 'analytics');
        $data = is_array($raw_data) ? array_intersect_key($raw_data, array_flip($allowed_wizard_keys)) : array();

        $options = get_option('metasync_options', array());

        if (isset($data['verification'])) {
            if (!isset($options['general'])) {
                $options['general'] = array();
            }
            $options['general']['google_verification'] = sanitize_text_field($data['verification']['google']);
            $options['general']['bing_verification'] = sanitize_text_field($data['verification']['bing']);
        }

        if (isset($data['seo_settings']) && is_array($data['seo_settings'])) {
            if (!isset($options['seo_controls'])) {
                $options['seo_controls'] = array();
            }

            // The wizard sends JavaScript booleans, which jQuery serializes as the
            // strings "true" and "false". A plain truthiness check treats both as true.
            $archive_fields = array(
                'date_archives' => 'index_date_archives',
                'author_archives' => 'index_author_archives',
                'category_archives' => 'index_category_archives',
                'tag_archives' => 'index_tag_archives',
            );
            foreach ($archive_fields as $posted_field => $stored_field) {
                if (!array_key_exists($posted_field, $data['seo_settings'])) {
                    continue;
                }
                // The stored key is historically inverted: "true" means disallow/noindex.
                $checked = $this->wizard_boolean_value($data['seo_settings'][$posted_field]);
                $options['seo_controls'][$stored_field] = $checked ? 'false' : 'true';
            }
        }

        if (isset($data['schema']) && is_array($data['schema'])) {
            if (!isset($options['general'])) {
                $options['general'] = array();
            }
            if (array_key_exists('enabled', $data['schema'])) {
                $options['general']['enable_schema_markup'] = $this->wizard_boolean_value($data['schema']['enabled']);
            }
            $options['general']['default_schema_type'] = sanitize_text_field($data['schema']['default_type']);
        }

        if (isset($data['analytics']) && is_array($data['analytics']) && array_key_exists('enabled', $data['analytics'])) {
            update_option('metasync_analytics_opt_in', $this->wizard_boolean_value($data['analytics']['enabled']) ? 'yes' : 'no');
            update_option('metasync_analytics_consent_explicit', 'yes');
        }

        update_option('metasync_options', $options);

        // One event per step per site (14-day dedupe covers re-saves and
        // back/forward). Only the clamped step number leaves the site.
        if ($step >= 1 && $step <= 10) {
            Metasync_PostHog::feature_once('setup_wizard_step', array('step' => $step), 'step:' . $step, 14 * DAY_IN_SECONDS);
        }

        wp_send_json_success(array('message' => 'Progress saved'));
    }

    /**
     * Parse a wizard checkbox value from either a PHP boolean or jQuery's serialized string.
     *
     * @param mixed $value Posted checkbox value.
     * @return bool
     */
    private function wizard_boolean_value($value)
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function ajax_complete_wizard()
    {
        check_ajax_referer('metasync_wizard', 'nonce');

        if (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error(array('message' => 'Insufficient permissions'));
        }

        update_option('metasync_wizard_completed', array(
            'completed' => true,
            'completed_at' => current_time('mysql'),
            'completed_by' => get_current_user_id(),
            'version' => METASYNC_VERSION
        ));

        $user_id = get_current_user_id();
        delete_transient("metasync_wizard_state_{$user_id}");

        // Consent-gated product analytics: setup funnel completion.
        $general_settings = Metasync::get_option('general');
        Metasync_PostHog::feature('setup_wizard_completed', array(
            'connected' => !empty($general_settings['searchatlas_api_key']),
        ));

        wp_send_json_success(array('message' => 'Wizard completed'));
    }

    public function ajax_validate_robots()
    {
        check_ajax_referer('metasync_nonce', 'nonce');
        if (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error('Insufficient permissions');
            return;
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'robots-txt/class-metasync-robots-txt.php';
        $robots_txt = Metasync_Robots_Txt::get_instance();

        $content = isset($_POST['content']) ? wp_unslash($_POST['content']) : '';
        $validation = $robots_txt->validate_content($content);

        wp_send_json_success($validation);
    }

    public function ajax_get_default_robots()
    {
        check_ajax_referer('metasync_nonce', 'nonce');
        if (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error('Insufficient permissions');
            return;
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'robots-txt/class-metasync-robots-txt.php';
        $robots_txt = Metasync_Robots_Txt::get_instance();

        wp_send_json_success(array(
            'content' => $robots_txt->get_default_robots_content()
        ));
    }

    public function ajax_preview_robots_backup()
    {
        check_ajax_referer('metasync_nonce', 'nonce');
        if (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error('Insufficient permissions');
            return;
        }

        $backup_id = isset($_POST['backup_id']) ? intval($_POST['backup_id']) : 0;
        
        if (!$backup_id) {
            wp_send_json_error('Invalid backup ID');
            return;
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'robots-txt/class-metasync-robots-txt-database.php';
        $database = Metasync_Robots_Txt_Database::get_instance();

        $backup = $database->get_backup($backup_id);

        if (!$backup) {
            wp_send_json_error('Backup not found');
            return;
        }

        wp_send_json_success(array(
            'content' => $backup['content'],
            'created_at' => get_date_from_gmt($backup['created_at'], get_option('date_format') . ' ' . get_option('time_format')),
            'created_by_name' => isset($backup['created_by_name']) ? $backup['created_by_name'] : ''
        ));
    }

    public function ajax_delete_robots_backup()
    {
        if (!Metasync::current_user_has_plugin_access() || !current_user_can('manage_options')) {
            wp_send_json_error(array('message' => esc_html__('Insufficient permissions', 'metasync')));
            return;
        }

        if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'metasync_delete_robots_backup')) {
            wp_send_json_error(array('message' => esc_html__('Security check failed', 'metasync')));
            return;
        }

        $backup_id = isset($_POST['backup_id']) ? intval($_POST['backup_id']) : 0;
        
        if (!$backup_id) {
            wp_send_json_error(array('message' => esc_html__('Invalid backup ID', 'metasync')));
            return;
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'robots-txt/class-metasync-robots-txt.php';
        $robots_txt = Metasync_Robots_Txt::get_instance();

        $result = $robots_txt->delete_backup($backup_id);

        if ($result) {
            wp_send_json_success(array('message' => esc_html__('Backup deleted successfully!', 'metasync')));
        } else {
            wp_send_json_error(array('message' => esc_html__('Failed to delete backup.', 'metasync')));
        }
    }

    public function ajax_restore_robots_backup()
    {
        // Restoring overwrites the live robots.txt, so it is admin-only
        // (matches the plugin's other robots.txt write paths).
        if (!Metasync::current_user_has_plugin_access() || !current_user_can('manage_options')) {
            wp_send_json_error(array('message' => esc_html__('Insufficient permissions', 'metasync')));
            return;
        }

        if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'metasync_restore_robots_backup')) {
            wp_send_json_error(array('message' => esc_html__('Security check failed', 'metasync')));
            return;
        }

        $backup_id = isset($_POST['backup_id']) ? intval($_POST['backup_id']) : 0;
        
        if (!$backup_id) {
            wp_send_json_error(array('message' => esc_html__('Invalid backup ID', 'metasync')));
            return;
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'robots-txt/class-metasync-robots-txt.php';
        $robots_txt = Metasync_Robots_Txt::get_instance();

        $result = $robots_txt->restore_backup($backup_id);

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        } else {
            $current_content = $robots_txt->read_robots_file();
            
            if (is_wp_error($current_content)) {
                wp_send_json_error(array('message' => $current_content->get_error_message()));
            } else {
                wp_send_json_success(array(
                    'message' => esc_html__('robots.txt restored from backup successfully!', 'metasync'),
                    'content' => $current_content
                ));
            }
        }
    }

    public function ajax_get_robots_backups()
    {
        if (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error(array('message' => esc_html__('Insufficient permissions', 'metasync')));
            return;
        }

        if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'metasync_get_robots_backups')) {
            wp_send_json_error(array('message' => esc_html__('Security check failed', 'metasync')));
            return;
        }

        require_once plugin_dir_path(dirname(__FILE__)) . 'robots-txt/class-metasync-robots-txt.php';
        $robots_txt = Metasync_Robots_Txt::get_instance();

        $backup_per_page    = Metasync_Robots_Txt_Database::BACKUPS_PER_PAGE;
        $backup_total       = $robots_txt->get_backup_count();
        $backup_total_pages = max(1, (int) ceil($backup_total / $backup_per_page));

        $backup_page = isset($_POST['page']) ? max(1, intval($_POST['page'])) : 1;
        if ($backup_page > $backup_total_pages) {
            $backup_page = $backup_total_pages;
        }

        $offset  = ($backup_page - 1) * $backup_per_page;
        $backups = $robots_txt->get_backup_history($backup_per_page, $offset);

        // Render the shared list + pagination partial to a string.
        ob_start();
        require plugin_dir_path(dirname(__FILE__)) . 'robots-txt/views/backup-history.php';
        $html = ob_get_clean();

        wp_send_json_success(array(
            'html'        => $html,
            'total'       => $backup_total,
            'page'        => $backup_page,
            'total_pages' => $backup_total_pages,
        ));
    }


    /**
     * Manual "Host Blocking Test" — GET leg.
     *
     * The probe itself lives in Metasync_Host_Blocking_Check so the manual button and the
     * automatic activation/weekly check share one implementation.
     */
    public function ajax_test_host_blocking_get()
    {
        $this->send_host_blocking_result('GET');
    }

    /**
     * Manual "Host Blocking Test" — POST leg.
     */
    public function ajax_test_host_blocking_post()
    {
        $this->send_host_blocking_result('POST');
    }

    /**
     * Shared auth + response wrapper for both manual host blocking legs.
     *
     * @param string $method 'GET' or 'POST'.
     */
    private function send_host_blocking_result($method)
    {
        check_ajax_referer('metasync_nonce', 'nonce');
        if (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error('Insufficient permissions');
            return;
        }

        wp_send_json_success(Metasync_Host_Blocking_Check::get_instance()->run_check($method));
    }

    public function execute_transient_cleanup()
    {
        global $wpdb;
        
        $cleanup_stats = array(
            'expired_transients' => 0,
            'plugin_transients' => 0,
            'rate_limit_transients' => 0,
            'telemetry_transients' => 0,
            'start_time' => microtime(true)
        );
        
        try {
            delete_expired_transients(true);
            $cleanup_stats['expired_transients'] = 'cleaned_by_wordpress';
            
            $plugin_transients = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- transient enumeration/cleanup on the options table — no API to scan or bulk-delete transient rows
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '_transient_metasync_%'",
                ARRAY_A
            );
            
            foreach ($plugin_transients as $transient) {
                $transient_name = str_replace('_transient_', '', $transient['option_name']);
                delete_transient($transient_name);
                $cleanup_stats['plugin_transients']++;
            }
            
            $rate_limit_transients = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- transient enumeration/cleanup on the options table — no API to scan or bulk-delete transient rows
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '_transient_sa_connect_rate_limit_%'",
                ARRAY_A
            );
            
            foreach ($rate_limit_transients as $transient) {
                $transient_name = str_replace('_transient_', '', $transient['option_name']);
                delete_transient($transient_name);
                $cleanup_stats['rate_limit_transients']++;
            }
            
            $telemetry_transients = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- transient enumeration/cleanup on the options table — no API to scan or bulk-delete transient rows
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '_transient_metasync_telemetry_%'",
                ARRAY_A
            );
            
            foreach ($telemetry_transients as $transient) {
                $transient_name = str_replace('_transient_', '', $transient['option_name']);
                delete_transient($transient_name);
                $cleanup_stats['telemetry_transients']++;
            }
            
            $sa_connect_success_transients = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- transient enumeration/cleanup on the options table — no API to scan or bulk-delete transient rows
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '_transient_metasync_sa_connect_success_%'",
                ARRAY_A
            );
            
            foreach ($sa_connect_success_transients as $transient) {
                $transient_name = str_replace('_transient_', '', $transient['option_name']);
                delete_transient($transient_name);
                $cleanup_stats['sa_connect_success_transients'] = ($cleanup_stats['sa_connect_success_transients'] ?? 0) + 1;
            }
            
            $cleanup_stats['execution_time'] = round((microtime(true) - $cleanup_stats['start_time']) * 1000, 2);
            $cleanup_stats['next_run'] = wp_next_scheduled('metasync_cleanup_transients') ? 
                                        gmdate('Y-m-d H:i:s T', wp_next_scheduled('metasync_cleanup_transients')) : 'N/A';
            
        } catch (Exception $e) {
            error_log('MetaSync: Transient cleanup failed - ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
        }
    }

    /**
     * Collect the locally stored white-label settings for an issue-report payload.
     *
     * The values are attached to the Sentry event so support can tell from the
     * event alone whether the reporting site is white-labeled. Local options
     * can be stale — the reply-drafting process must still cross-check the
     * backend account record before sending.
     *
     * Static and public so the unit suite can exercise the reads directly; the
     * AJAX handler itself dies on wp_send_json_* before returning.
     *
     * @return array Keys: is_whitelabel, whitelabel_brand_name, whitelabel_support_email, site_url.
     */
    public static function build_issue_report_whitelabel_context()
    {
        $whitelabel_settings = Metasync::get_whitelabel_settings();
        if (!is_array($whitelabel_settings)) {
            $whitelabel_settings = array();
        }
        $whitelabel_support_email = '';
        foreach (array('support_email_override', 'support_email', 'recovery_email') as $email_key) {
            if (!empty($whitelabel_settings[$email_key])) {
                $whitelabel_support_email = sanitize_email($whitelabel_settings[$email_key]);
                break;
            }
        }
        return array(
            'is_whitelabel' => Metasync::is_whitelabel_enabled(),
            'whitelabel_brand_name' => !empty($whitelabel_settings['company_name'])
                ? sanitize_text_field($whitelabel_settings['company_name']) : '',
            'whitelabel_support_email' => $whitelabel_support_email,
            'site_url' => esc_url_raw(home_url()),
        );
    }

    /**
     * Build the report body sent to Sentry for a request type.
     *
     * @param string $request_type    Report type.
     * @param string $feature_title   Feature title.
     * @param string $feature_problem Problem addressed by the suggestion.
     * @param string $feature_solution Desired improvement.
     * @param string $issue_message   Additional report details.
     * @return string
     */
    public static function build_issue_report_message($request_type, $feature_title, $feature_problem, $feature_solution, $issue_message)
    {
        if ($request_type !== 'feature') {
            return $issue_message;
        }

        return sprintf(
            "Feature request: %s\n\nProblem:\n%s\n\nDesired improvement:\n%s\n\nAdditional details:\n%s",
            $feature_title,
            $feature_problem,
            $feature_solution,
            $issue_message
        );
    }

    /**
     * Return a user-facing report length in characters where possible.
     *
     * @param string $value Report field value.
     * @return int
     */
    public static function issue_report_string_length($value)
    {
        return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    }

    public function ajax_submit_issue_report()
    {
        try {
            # Verify nonce
            if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'metasync_report_issue')) {
                wp_send_json_error(array('message' => 'Security verification failed.'));
                return;
            }

            # Check user capabilities
            if (!Metasync::current_user_has_plugin_access()) {
                wp_send_json_error(array('message' => 'Insufficient permissions.'));
                return;
            }

            # Get and validate form data
            $request_type = isset($_POST['request_type']) ? sanitize_key(wp_unslash($_POST['request_type'])) : 'bug';
            $feature_title = isset($_POST['feature_title']) ? sanitize_text_field(wp_unslash($_POST['feature_title'])) : '';
            $feature_problem = isset($_POST['feature_problem']) ? sanitize_textarea_field(wp_unslash($_POST['feature_problem'])) : '';
            $feature_solution = isset($_POST['feature_solution']) ? sanitize_textarea_field(wp_unslash($_POST['feature_solution'])) : '';
            $issue_message = isset($_POST['issue_message']) ? sanitize_textarea_field(wp_unslash($_POST['issue_message'])) : '';
            $issue_severity = isset($_POST['issue_severity']) ? sanitize_text_field(wp_unslash($_POST['issue_severity'])) : 'warning';

            # Validate request type and feature-specific fields.
            $valid_request_types = array('bug', 'question', 'feature');
            if (!in_array($request_type, $valid_request_types, true)) {
                $request_type = 'bug';
            }
            if ($request_type !== 'feature') {
                $feature_title = '';
                $feature_problem = '';
                $feature_solution = '';
            }
            if ($request_type === 'feature') {
                if ($feature_title === '' || self::issue_report_string_length($feature_title) > 160) {
                    wp_send_json_error(array('message' => 'Please provide a feature title of 160 characters or fewer.'));
                }
                if (self::issue_report_string_length($feature_problem) < 10 || self::issue_report_string_length($feature_problem) > 1000) {
                    wp_send_json_error(array('message' => 'Please describe the problem in 10 to 1000 characters.'));
                }
                if (self::issue_report_string_length($feature_solution) < 10 || self::issue_report_string_length($feature_solution) > 1000) {
                    wp_send_json_error(array('message' => 'Please describe the desired improvement in 10 to 1000 characters.'));
                }
            }
            $valid_severity_levels = array('info', 'warning', 'error', 'fatal');
            if (!in_array($issue_severity, $valid_severity_levels, true)) {
                $issue_severity = 'warning';
            }

            # Validate message length
            if (($request_type !== 'feature' && empty($issue_message)) || ($request_type !== 'feature' && self::issue_report_string_length($issue_message) < 10)) {
                wp_send_json_error(array('message' => 'Please provide a more detailed description (at least 10 characters).'));
                return;
            }
            if (self::issue_report_string_length($issue_message) > 1000) {
                wp_send_json_error(array('message' => 'Message is too long. Please limit to 1000 characters.'));
                return;
            }

            // Limit report volume per user so the feedback endpoint cannot flood Sentry.
            $report_rate_key = 'metasync_issue_report_rate_' . get_current_user_id();
            $report_count = (int) get_transient($report_rate_key);
            if ($report_count >= 10) {
                wp_send_json_error(array('message' => 'You have submitted the maximum number of reports for this hour. Please try again later.'), 429);
            }
            set_transient($report_rate_key, $report_count + 1, HOUR_IN_SECONDS);

            # Handle file upload if present
            $attachment = null;
            if (!empty($_FILES['issue_attachment']['tmp_name'])) {
                # Validate file type using server-side MIME detection (not client-supplied type)
                $tmp_name = $_FILES['issue_attachment']['tmp_name'];
                $filename = sanitize_file_name($_FILES['issue_attachment']['name']);
                $file_info = wp_check_filetype_and_ext($tmp_name, $filename);
                if (!$file_info['ext']) {
                    wp_send_json_error(array('message' => 'Invalid file type. Please upload a JPEG, PNG, GIF, or WebP image.'));
                    return;
                }
                $allowed_extensions = array('jpg', 'jpeg', 'png', 'gif', 'webp');
                if (!in_array($file_info['ext'], $allowed_extensions, true)) {
                    wp_send_json_error(array('message' => 'Invalid file type. Please upload a JPEG, PNG, GIF, or WebP image.'));
                    return;
                }
                $file_type = $file_info['type'];

                # Validate file size (5MB max)
                $max_size = 5 * 1024 * 1024; // 5MB
                if ($_FILES['issue_attachment']['size'] > $max_size) {
                    wp_send_json_error(array('message' => 'File size exceeds 5MB. Please choose a smaller file.'));
                    return;
                }

                # Read file contents
                $file_contents = file_get_contents($tmp_name);
                if ($file_contents !== false) {
                    $attachment = array(
                        'filename' => $filename,
                        'data' => $file_contents,
                        'content_type' => $file_type
                    );
                }
            }

            # Read the locally stored white-label settings for the report payload.
            $whitelabel_context = self::build_issue_report_whitelabel_context();

            # Get general options (same way as used throughout the plugin)
            $general_options = Metasync::get_option('general');
            if (!is_array($general_options)) {
                $general_options = array();
            }
            
            $project_uuid = isset($general_options['otto_pixel_uuid']) ? sanitize_text_field($general_options['otto_pixel_uuid']) : '';

            # Always use standardized title format for Sentry prioritization
            $issue_title = !empty($project_uuid) ? 'Client Report ' . $project_uuid : 'Client Report (UUID Not Configured)';

            # Collect system information with error handling
            $active_plugins = get_option('active_plugins');
            $plugin_count = is_array($active_plugins) ? count($active_plugins) : 0;
            
            $active_theme = wp_get_theme();
            $theme_name = is_object($active_theme) ? $active_theme->get('Name') : get_template();

            $system_context = array(
                'report_type' => 'manual_client_report',
                'website_url' => esc_url_raw(home_url()),
                'site_title' => sanitize_text_field(get_bloginfo('name')),
                'admin_email' => sanitize_email(get_bloginfo('admin_email')),
                'plugin_version' => defined('METASYNC_VERSION') ? METASYNC_VERSION : '1.0.0',
                'plugin_name' => class_exists('Metasync')
                    ? Metasync::get_effective_plugin_name()
                    : 'Search Atlas',
                'wordpress_version' => get_bloginfo('version'),
                'php_version' => PHP_VERSION,
                'active_theme' => $theme_name,
                'memory_limit' => ini_get('memory_limit'),
                'multisite' => is_multisite(),
                'project_uuid' => $project_uuid,
                'active_plugins' => $plugin_count,
                'report_timestamp' => current_time('mysql'),
                'severity_level' => $issue_severity
            );

            # Always include the reporting user in the error-monitoring copy
            {
                $current_user = wp_get_current_user();
                if ($current_user && $current_user->ID > 0) {
                    $system_context['reporter'] = array(
                        'username' => sanitize_user($current_user->user_login),
                        'email' => sanitize_email($current_user->user_email),
                        'display_name' => sanitize_text_field($current_user->display_name),
                        'roles' => is_array($current_user->roles) ? $current_user->roles : array()
                    );
                }
            }

            # Send to Sentry using User Feedback API
            $sent_to_sentry = false;
            $request_type_labels = array(
                'bug'      => 'Bug report',
                'question' => 'Question or feedback',
                'feature'  => 'Feature request or improvement',
            );
            $request_type_label = $request_type_labels[$request_type];
            $feedback_message = self::build_issue_report_message(
                $request_type,
                $feature_title,
                $feature_problem,
                $feature_solution,
                $issue_message
            );

            $sentry_failure_reason = 'capture_failed';
            if (function_exists('metasync_telemetry_is_disabled') && metasync_telemetry_is_disabled()) {
                $sentry_failure_reason = 'telemetry_disabled';
            }
            if (!function_exists('metasync_sentry_capture_feedback')) {
                $sentry_failure_reason = 'integration_unavailable';
                # Log warning if function doesn't exist
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    error_log(sprintf( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-gated, no secrets
                        'MetaSync: Sentry feedback integration unavailable. Type: %s',
                        $request_type
                    ));
                }
            } else {
                $feedback_data = array(
                    'message' => $feedback_message,
                    'severity' => $issue_severity,
                    'report_type' => $request_type,
                    'report_type_label' => $request_type_label,
                    'feature_title' => $feature_title,
                    'feature_problem' => $feature_problem,
                    'feature_solution' => $feature_solution,
                    'is_whitelabel' => $whitelabel_context['is_whitelabel'],
                    'whitelabel_brand_name' => $whitelabel_context['whitelabel_brand_name'],
                    'whitelabel_support_email' => $whitelabel_context['whitelabel_support_email'],
                    'site_url' => $whitelabel_context['site_url']
                );
                
                # Always include the reporting user in the error-monitoring copy
                {
                    $current_user = wp_get_current_user();
                    if ($current_user && $current_user->ID > 0) {
                        $feedback_data['name'] = sanitize_text_field($current_user->display_name);
                        $feedback_data['email'] = sanitize_email($current_user->user_email);
                    }
                }
                
                $sent_to_sentry = metasync_sentry_capture_feedback($feedback_data, $attachment);
            }

            // Client reports are explicit support submissions, so mirror the
            // bounded report payload independently of Sentry delivery. The
            // Sentry outcome is included so PostHog can expose a feedback-path
            // outage even while ordinary Sentry error events continue arriving.
            if (class_exists('Metasync_PostHog')) {
                try {
                    $posthog = Metasync_PostHog::get_instance();
                    $sentry_delivery_status = $sent_to_sentry ? 'delivered' : 'failed';
                    if (in_array($sentry_failure_reason, array('telemetry_disabled', 'integration_unavailable'), true)) {
                        $sentry_delivery_status = 'skipped';
                    }
                    $posthog->track_issue_report(array(
                        'report_type' => $request_type,
                        'severity' => $issue_severity,
                        'message' => $request_type === 'feature' ? $issue_message : $feedback_message,
                        'feature_title' => $feature_title,
                        'feature_problem' => $feature_problem,
                        'feature_solution' => $feature_solution,
                        'sentry_delivery_status' => $sentry_delivery_status,
                        'sentry_failure_reason' => $sent_to_sentry ? '' : $sentry_failure_reason,
                        'is_whitelabel' => $whitelabel_context['is_whitelabel'],
                        'whitelabel_brand_name' => $whitelabel_context['whitelabel_brand_name'],
                    ));
                } catch (Throwable $e) {
                    if (defined('WP_DEBUG') && WP_DEBUG) {
                        error_log('MetaSync: Client report PostHog mirror failed.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-gated, no secrets
                    }
                }
            }

            if ($sent_to_sentry) {
                wp_send_json_success(array(
                    'message' => 'Report submitted successfully! Our team will review it shortly.',
                    'project_uuid' => $project_uuid,
                    'report_title' => esc_html($issue_title)
                ));
            } else {
                # Fallback: Log locally if Sentry fails or is unavailable
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    error_log(sprintf( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-gated, no secrets
                        'MetaSync Client Report (Fallback): UUID: %s | Type: %s | Severity: %s | Reason: %s',
                        $project_uuid,
                        $request_type,
                        $issue_severity,
                        $sentry_failure_reason
                    ));
                }
                
                wp_send_json_success(array(
                    'message' => 'Report logged locally. Note: Remote reporting may be unavailable.',
                    'project_uuid' => $project_uuid,
                    'report_title' => esc_html($issue_title),
                    'fallback' => true
                ));
            }
            
        } catch (Exception $e) {
            # Log the error securely (only in debug mode)
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log(sprintf( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-gated, no secrets
                    'MetaSync Report Submission Error: %s in %s on line %d',
                    $e->getMessage(),
                    $e->getFile(),
                    $e->getLine()
                ));
            }
            
            # Send generic error message to client
            wp_send_json_error(array('message' => 'Failed to submit report. Please try again later.'));
        }
    }

    public function ajax_recover_password()
    {
        $rate_owner = '';
        try {
            if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'metasync_recover_password_nonce')) {
                wp_send_json_error(array('message' => 'Security verification failed.'));
                return;
            }

            if (!current_user_can('manage_options')) {
                wp_send_json_error(array('message' => 'You do not have permission to request a password recovery.'), 403);
                return;
            }

            if (!$this->acquire_recovery_lock($rate_owner)) {
                wp_send_json_error(array('message' => 'Too many recovery requests. Please try again later.'), 429);
                return;
            }
            register_shutdown_function(function () use (&$rate_owner) {
                if ($rate_owner !== '') {
                    Metasync_Admin_Ajax::instance()->release_recovery_lock($rate_owner);
                }
            });
            $this->refresh_recovery_state_cache();

            $whitelabel_settings = Metasync::get_whitelabel_settings();
            $recovery_email = $whitelabel_settings['recovery_email'] ?? '';

            $stored_password = $whitelabel_settings['settings_password'] ?? '';
            if (!is_string($stored_password) || $stored_password === '') {
                $this->release_recovery_lock($rate_owner);
                $rate_owner = '';
                wp_send_json_error(array('message' => 'No password is configured for recovery.'));
                return;
            }

            if (empty($recovery_email) || !is_email($recovery_email)) {
                $this->release_recovery_lock($rate_owner);
                $rate_owner = '';
                wp_send_json_error(array('message' => 'No valid recovery email is configured. Please contact your administrator.'));
                return;
            }

            // Bound recovery requests per user and per site to limit abuse.
            $user_id = get_current_user_id();
            $user_rate_key = 'metasync_pw_recovery_user_' . $user_id;
            $site_rate_key = 'metasync_pw_recovery_site';
            $this->refresh_recovery_state_cache($user_rate_key);
            $this->refresh_recovery_state_cache($site_rate_key);
            $user_attempts = (int) get_transient($user_rate_key);
            $site_attempts = (int) get_transient($site_rate_key);
            if ($user_attempts >= 3 || $site_attempts >= 10) {
                $this->release_recovery_lock($rate_owner);
                wp_send_json_error(array('message' => 'Too many recovery requests. Please try again later.'), 429);
                return;
            }

            if (!set_transient($user_rate_key, $user_attempts + 1, HOUR_IN_SECONDS) || !set_transient($site_rate_key, $site_attempts + 1, HOUR_IN_SECONDS)) {
                if ($user_attempts > 0) set_transient($user_rate_key, $user_attempts, HOUR_IN_SECONDS);
                else delete_transient($user_rate_key);
                if ($site_attempts > 0) set_transient($site_rate_key, $site_attempts, HOUR_IN_SECONDS);
                else delete_transient($site_rate_key);
                $this->release_recovery_lock($rate_owner);
                wp_send_json_error(array('message' => 'Unable to process recovery request. Please try again later.'));
                return;
            }

            // Keep only a hash in the database; the raw token is sent once by email.
            $token = bin2hex(random_bytes(32));
            $token_hash = hash('sha256', $token);
            $reset_key = 'metasync_pw_reset_' . $token_hash;
            if (!set_transient($reset_key, array('created_by' => $user_id), 30 * MINUTE_IN_SECONDS)) {
                if ($user_attempts > 0) set_transient($user_rate_key, $user_attempts, HOUR_IN_SECONDS);
                else delete_transient($user_rate_key);
                if ($site_attempts > 0) set_transient($site_rate_key, $site_attempts, HOUR_IN_SECONDS);
                else delete_transient($site_rate_key);
                $this->release_recovery_lock($rate_owner);
                $rate_owner = '';
                wp_send_json_error(array('message' => 'Unable to create a recovery request. Please try again later.'));
                return;
            }
            $this->release_recovery_lock($rate_owner);
            $rate_owner = '';

            $site_name = get_bloginfo('name');
            $site_url = home_url();
            $plugin_name = Metasync::get_effective_plugin_name('');
            $settings_url = admin_url('admin.php?page=' . Metasync_Admin::$page_slug . '&tab=whitelabel&metasync_password_reset=' . rawurlencode($token));
            $to = $recovery_email;

            $subject = sprintf('[%s] Settings Password Recovery', $site_name);

            $message = sprintf(
                "Hello,\n\n" .
                "A password recovery request was made for the %s settings on %s.\n\n" .
                "Use this one-time link to choose a new Settings Password (valid for 30 minutes):\n%s\n\n" .
                "If you did not request this password recovery, please secure your WordPress admin account immediately.\n\n" .
                "---\n" .
                "This is an automated message from %s\n%s",
                $plugin_name,
                $site_name,
                $settings_url,
                $site_name,
                $site_url
            );

            $from_name = !empty($whitelabel_settings['company_name'])
                ? $whitelabel_settings['company_name']
                : $site_name;

            $headers = array(
                'Content-Type: text/plain; charset=UTF-8',
                sprintf('From: %s <%s>', $from_name, get_option('admin_email'))
            );

            $sent = wp_mail($to, $subject, $message, $headers);

            if ($sent) {
                wp_send_json_success(array(
                    'message' => sprintf('Password recovery email sent to %s', esc_html($recovery_email))
                ));
            } else {
                wp_send_json_error(array('message' => 'Failed to send recovery email. Please check your email configuration or contact your administrator.'));
            }

        } catch (Exception $e) {
            // Always release the bounded issuance lock if an unexpected
            // exception occurs after it was acquired.
            if ($rate_owner !== '') {
                $this->release_recovery_lock($rate_owner);
            }
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log(sprintf( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-gated, no secrets
                    'MetaSync Password Recovery Error: %s in %s on line %d',
                    $e->getMessage(),
                    $e->getFile(),
                    $e->getLine()
                ));
            }

            wp_send_json_error(array('message' => 'An error occurred while processing your request. Please try again later.'));
        }
    }

    /** Render and process the administrator-only password reset screen. */
    public function render_password_reset_page()
    {
        if (!current_user_can('manage_options')) {
            wp_die('You do not have permission to reset this password.', '', array('response' => 403));
        }

        $token = isset($_REQUEST['metasync_password_reset']) ? (string) wp_unslash($_REQUEST['metasync_password_reset']) : '';
        $token_hash = ($token !== '' && preg_match('/^[a-f0-9]{64}$/', $token)) ? hash('sha256', $token) : '';
        $generation = (int) get_option('metasync_pw_reset_generation', 0);
        $transient_key = $token_hash !== '' ? 'metasync_pw_reset_' . $token_hash : '';
        $error = '';
        $success = false;

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!isset($_POST['metasync_reset_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['metasync_reset_nonce'])), 'metasync_reset_password')) {
                $error = 'Security verification failed.';
            } elseif ($token === '' || false === get_transient($transient_key)) {
                $error = 'This recovery link is invalid or has expired.';
            } else {
                $password = isset($_POST['new_password']) ? (string) wp_unslash($_POST['new_password']) : '';
                $confirm = isset($_POST['confirm_password']) ? (string) wp_unslash($_POST['confirm_password']) : '';
                if (strlen($password) < 8) {
                    $error = 'Password must be at least 8 characters long.';
                } elseif (!hash_equals($password, $confirm)) {
                    $error = 'Passwords do not match.';
                } elseif (strpos($password, 'enc_v1:') === 0 || strpos($password, 'hash_v1:') === 0) {
                    $error = 'Unable to save this password. Please choose a different password.';
                } else {
                    // add_option is an atomic insert in WordPress; it closes the
                    // race where two requests attempt to redeem the same token.
                    $lock_key = '';
                    if (!$this->acquire_recovery_lock($lock_key)) {
                        $error = 'Another recovery request is being processed. Please wait a moment and try again.';
                    } else {
                        register_shutdown_function(function () use (&$lock_key) {
                            if ($lock_key !== '') {
                                Metasync_Admin_Ajax::instance()->release_recovery_lock($lock_key);
                            }
                        });
                        $this->refresh_recovery_state_cache($transient_key);
                        // Refresh the settings version while holding the shared
                        // lock. Token keys are independent so issuing or using
                        // one link does not invalidate another unexpired link.
                        $generation = (int) get_option('metasync_pw_reset_generation', 0);
                        $transient_key = $token_hash !== '' ? 'metasync_pw_reset_' . $token_hash : '';
                        // Re-check after claiming the lock. Consume only after
                        // every required write succeeds, allowing a retry after
                        // a temporary database or revocation failure.
                        if (false === get_transient($transient_key)) {
                            $error = 'This recovery link is invalid or has already been used.';
                            $this->release_recovery_lock($lock_key);
                            $lock_key = '';
                            echo '<div class="wrap"><h1>Reset Settings Password</h1><div class="notice notice-error"><p>' . esc_html($error) . '</p></div></div>';
                            return;
                        }
                        {
                            // Store only the one-way hash: nothing recoverable
                            // may exist at rest for this password.
                            $hashed = Metasync::hash_whitelabel_password($password);
                            if (!Metasync::is_whitelabel_password_hash($hashed) || $hashed === $password) {
                                $error = 'Unable to securely save this password. Please try again later.';
                            } elseif (!update_option('metasync_pw_reset_generation', $generation + 1, false)) {
                                $error = 'Unable to prepare the password reset. Please try again later.';
                            /** @phpstan-ignore-next-line booleanNot.alwaysFalse */
                            } elseif (!Metasync_Auth_Manager::revoke_all_access('whitelabel')) {
                                $error = 'Unable to revoke existing access. Please try again later.';
                            } elseif (!$this->persist_recovery_password($hashed)) {
                                $error = 'Unable to save the new password. Please try again later.';
                            /** @phpstan-ignore-next-line booleanNot.alwaysFalse */
                            } elseif (!Metasync_Auth_Manager::revoke_all_access('whitelabel')) {
                                $error = 'Unable to finalize access revocation. Please try again later.';
                            } elseif (!delete_transient($transient_key)) {
                                $error = 'Unable to consume this recovery link. Please try again later.';
                            } else {
                                // A completed reset must not leave the unlock
                                // gate throttled for the user who just proved
                                // ownership via the recovery email link.
                                delete_transient('metasync_wl_gate_user_' . get_current_user_id());
                                delete_transient('metasync_wl_gate_site');
                                $success = true;
                            }
                        }
                        $this->release_recovery_lock($lock_key);
                        $lock_key = '';
                    }
                }
            }
        }

        echo '<div class="wrap"><h1>Reset Settings Password</h1>';
        if ($success) {
            echo '<div class="notice notice-success"><p>Password reset successfully. You can now return to the White Label settings.</p></div>';
        } else {
            if ($error !== '') {
                echo '<div class="notice notice-error"><p>' . esc_html($error) . '</p></div>';
            }
            if ($token === '' || false === get_transient($transient_key)) {
                if ($error === '') {
                    echo '<div class="notice notice-error"><p>This recovery link is invalid or has expired.</p></div>';
                }
            } else {
                echo '<form method="post" style="max-width:420px">';
                wp_nonce_field('metasync_reset_password', 'metasync_reset_nonce');
                echo '<p><label for="new_password">New password</label><br><input class="regular-text" type="password" id="new_password" name="new_password" minlength="8" required autocomplete="new-password"></p>';
                echo '<p><label for="confirm_password">Confirm new password</label><br><input class="regular-text" type="password" id="confirm_password" name="confirm_password" minlength="8" required autocomplete="new-password"></p>';
                echo '<p><button class="button button-primary" type="submit">Save new password</button></p></form>';
            }
        }
        echo '</div>';
    }

    public function ajax_save_theme()
    {
        try {
            # Verify nonce for security
            if (!isset($_POST['_ajax_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_ajax_nonce'])), 'metasync_theme_nonce')) {
                wp_send_json_error(array('message' => 'Security verification failed.'));
            }

            # Check user capabilities
            if (!Metasync::current_user_has_plugin_access()) {
                wp_send_json_error(array('message' => 'Insufficient permissions.'));
            }

            # Get and validate theme value
            $theme = isset($_POST['theme']) ? sanitize_text_field(wp_unslash($_POST['theme'])) : '';
            
            # Validate theme is either 'light' or 'dark'
            if (!in_array($theme, array('light', 'dark'), true)) {
                wp_send_json_error(array('message' => 'Invalid theme value.'));
            }

            # Save theme preference to WordPress options
            update_option('metasync_theme', $theme, true);

            # Send success response
            wp_send_json_success(array(
                'message' => 'Theme preference saved successfully.',
                'theme' => $theme
            ));
            
        } catch (Exception $e) {
            # Log error if debug is enabled
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('MetaSync Theme Save Error: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-gated, no secrets
            }
            
            wp_send_json_error(array('message' => 'Failed to save theme preference.'));
        }
    }

    public function ajax_track_one_click_activation()
    {
        check_ajax_referer('metasync_nonce', 'nonce');
        # Check user capabilities
        if (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error(['message' => 'Insufficient permissions']);
        }

        # Get parameters
        $auth_method = isset($_POST['auth_method']) ? sanitize_text_field(wp_unslash($_POST['auth_method'])) : 'searchatlas_connect';
        $is_reconnection = isset($_POST['is_reconnection']) ? filter_var($_POST['is_reconnection'], FILTER_VALIDATE_BOOLEAN) : false;

        # Track the event in GA4
        try {
            Metasync_GA4::get_instance()->track_one_click_activation($auth_method, $is_reconnection);

            wp_send_json_success([
                'message' => '1-click activation tracked successfully',
                'auth_method' => $auth_method,
                'is_reconnection' => $is_reconnection
            ]);
        } catch (Exception $e) {
            # Still return success to avoid breaking the auth flow
            wp_send_json_success([
                'message' => 'Authentication successful'
            ]);
        }
    }

    public function handle_export_whitelabel_settings()
    {
        # Check user capabilities
        if (!Metasync::current_user_has_plugin_access()) {
            wp_die('Insufficient permissions');
        }

        # Verify nonce for security (check both GET and POST)
        $nonce = '';
        if (isset($_POST['_wpnonce'])) {
            $nonce = sanitize_text_field(wp_unslash($_POST['_wpnonce']));
        } elseif (isset($_GET['_wpnonce'])) {
            $nonce = sanitize_text_field(wp_unslash($_GET['_wpnonce']));
        }
        
        if (empty($nonce) || !wp_verify_nonce($nonce, 'metasync_export_whitelabel')) {
            wp_die('Security verification failed.');
        }

        try {
            # Source the white-label export payload from the shared helper so
            # reset and export can never drift apart: whatever the reset
            # preserves is exactly what the export serialises. No API
            # credentials (apikey / searchatlas_api_key / otto_pixel_uuid / ...)
            # are ever serialised - the helper only captures the whitelabel
            # blob and the general branding keys.
            if (!class_exists('Metasync_Whitelabel_Preservation')) {
                require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-metasync-whitelabel-preservation.php';
            }
            $export_payload = Metasync_Whitelabel_Preservation::build_whitelabel_export_data();
            if (!Metasync_Whitelabel_Preservation::export_api_available()) {
                // Stale in-memory classes after a mid-request plugin update:
                // never ship a half-built or recoverable export.
                wp_die('Reload the page and try the export again.');
            }
            $whitelabel_settings = $export_payload['whitelabel_settings'];
            $whitelabel_related_general = $export_payload['general_settings'];
            
            # Bundle the menu icon file so it survives import on a different site.
            # If the icon is a local URL (media library), replace it with a special
            # marker and include the actual file in the ZIP under the plugin folder.
            $bundled_icon_filename = null;
            $icon_url = $whitelabel_related_general['white_label_plugin_menu_icon'] ?? '';
            if (!empty($icon_url) && filter_var($icon_url, FILTER_VALIDATE_URL)) {
                $site_url = trailingslashit(site_url());
                if (strpos($icon_url, $site_url) === 0) {
                    // Resolve URL to an absolute filesystem path
                    $relative_path = str_replace($site_url, ABSPATH, $icon_url);
                    $icon_abs_path = realpath($relative_path);
                    if ($icon_abs_path && file_exists($icon_abs_path)) {
                        $ext = strtolower(pathinfo($icon_abs_path, PATHINFO_EXTENSION));
                        $bundled_icon_filename = 'whitelabel-icon.' . $ext;
                        // Replace the URL with a marker so the importer knows to restore it
                        $whitelabel_related_general['white_label_plugin_menu_icon'] = '__bundled_icon__' . $ext;
                    }
                }
            }

            # Prepare export data
            $export_data = array(
                'version' => '1.0',
                'exported_at' => current_time('mysql'),
                'whitelabel_settings' => $whitelabel_settings,
                'general_settings' => $whitelabel_related_general
            );

            # Convert to JSON
            $json_data = wp_json_encode($export_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            
            if ($json_data === false) {
                wp_die('Failed to encode settings to JSON.');
            }
            
            # Check if ZipArchive is available
            if (!class_exists('ZipArchive')) {
                wp_die('ZipArchive class is not available. Please enable PHP zip extension.');
            }
            
            # Get plugin directory path (remove trailing slash for basename)
            $plugin_dir = rtrim(plugin_dir_path(dirname(__FILE__)), '/');
            $plugin_folder_name = basename($plugin_dir);
            
            # Create temporary directory for zip file
            $upload_dir = wp_upload_dir();
            $temp_dir = $upload_dir['basedir'] . '/metasync-export-temp';
            
            # Create temp directory if it doesn't exist
            if (!file_exists($temp_dir)) {
                wp_mkdir_p($temp_dir);
            }
            
            # Generate unique filename
            $timestamp = gmdate('Y-m-d_H-i-s');
            $zip_filename = 'metasync-whitelabel-plugin-' . $timestamp . '.zip';
            $json_filename = 'whitelabel-settings.json';
            $zip_path = $temp_dir . '/' . $zip_filename;
            
            # Create zip file
            $zip = new ZipArchive();
            if ($zip->open($zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                wp_die('Failed to create zip file.');
            }
            
            # Add whitelabel settings JSON file to zip (inside plugin folder)
            $zip->addFromString($plugin_folder_name . '/' . $json_filename, $json_data);

            # Bundle icon file if one was detected
            if ($bundled_icon_filename !== null && isset($icon_abs_path) && file_exists($icon_abs_path)) {
                $zip->addFile($icon_abs_path, $plugin_folder_name . '/' . $bundled_icon_filename);
            }


            # Files and directories to exclude from the zip
            $exclude_patterns = array(
                '.git',
                '.gitignore',
                '.gitattributes',
                'node_modules',
                '.DS_Store',
                'Thumbs.db',
                '.idea',
                '.vscode',
                'composer.lock',
                'package-lock.json',
                'yarn.lock',
                '.env',
                '.env.local',
                'docker-compose.yml',
                'Dockerfile',
                'Makefile',
                'renovate.json',
                'sonar-project.properties',
                'CODEOWNERS',
                'metasync-export-temp',
                'whitelabel-settings.json'
            );
            
            # Recursively add plugin files to zip (with plugin folder as root in zip)
            self::add_directory_to_zip($zip, $plugin_dir . '/', $plugin_folder_name . '/', $exclude_patterns);
            
            $zip->close();
            
            # Check if file was created
            if (!file_exists($zip_path)) {
                wp_die('Zip file was not created successfully.');
            }
            
            # Set headers for file download
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $zip_filename . '"');
            header('Content-Length: ' . filesize($zip_path));
            header('Pragma: no-cache');
            header('Expires: 0');
            
            # Output file and clean up
            readfile($zip_path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams a large file to output without loading it into memory
            wp_delete_file($zip_path);
            
            # Clean up temp directory if empty
            if (is_dir($temp_dir) && count(scandir($temp_dir)) == 2) {
                rmdir($temp_dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- WP_Filesystem would prompt for FTP credentials on non-direct hosts
            }
            
            # Exit to prevent WordPress from adding anything to the response
            exit;
            
        } catch (Exception $e) {
            # Log error if debug is enabled
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('MetaSync Whitelabel Export Error: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-gated, no secrets
            }
            
            wp_die(esc_html__('Failed to export whitelabel settings.', 'metasync'));
        }
    }

    private static function add_directory_to_zip($zip, $dir, $zip_path = '', $exclude_patterns = array())
    {
        if (!is_dir($dir)) {
            return;
        }
        
        $files = scandir($dir);
        
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            
            $file_path = $dir . $file;
            $zip_file_path = $zip_path . $file;
            
            $should_exclude = false;
            foreach ($exclude_patterns as $pattern) {
                if (strpos($file, $pattern) !== false || strpos($file_path, $pattern) !== false) {
                    $should_exclude = true;
                    break;
                }
            }
            
            if ($should_exclude) {
                continue;
            }
            
            if (is_dir($file_path)) {
                $zip->addEmptyDir($zip_file_path);
                self::add_directory_to_zip($zip, $file_path . '/', $zip_file_path . '/', $exclude_patterns);
            } else {
                if (file_exists($file_path) && is_readable($file_path)) {
                    $zip->addFile($file_path, $zip_file_path);
                }
            }
        }
    }

    public function render_html_pages_dashboard_widget()
    {
        global $wpdb;

        $html_pages = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- admin dashboard widget join over posts+postmeta — aggregate view, no WordPress API for the join
            "SELECT p.ID, p.post_title, p.post_modified, p.post_type
            FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
            WHERE p.post_status = 'publish'
            AND p.post_type IN ('post', 'page')
            AND (pm.meta_key = '_metasync_raw_html_enabled' OR pm.meta_key = '_metasync_custom_css')
            GROUP BY p.ID
            ORDER BY p.post_modified DESC
            LIMIT 10
        "
        );
        $total_count = count($html_pages);

        $label = $this->get_html_source_label();

        if (empty($html_pages)) {
            echo '<div class="metasync-dashboard-widget-empty">';
            echo '<span class="dashicons dashicons-admin-page" style="font-size: 48px; opacity: 0.3; display: block; margin: 20px auto;"></span>';
            echo '<p style="text-align: center; color: #666;">';
            /* translators: %s: HTML source label. */
            echo sprintf(esc_html__('No pages created with %s yet.', 'metasync'), '<strong>' . esc_html($label) . '</strong>');
            echo '</p>';
            echo '<p style="text-align: center;">';
            echo '<a href="' . esc_url(admin_url('admin.php?page=' . Metasync_Admin::$page_slug)) . '" class="button button-primary">';
            echo esc_html__('Get Started', 'metasync');
            echo '</a>';
            echo '</p>';
            echo '</div>';
            return;
        }

        echo '<div class="metasync-dashboard-widget">';

        echo '<div class="metasync-widget-stats">';
        echo '<div class="metasync-stat-box">';
        echo '<span class="metasync-stat-number">' . esc_html((string) $total_count) . '</span>';
        echo '<span class="metasync-stat-label">' . esc_html__('AI-Generated Pages', 'metasync') . '</span>';
        echo '</div>';
        echo '</div>';

        echo '<div class="metasync-widget-list">';
        echo '<h4>' . esc_html__('Recent Pages', 'metasync') . '</h4>';
        echo '<ul>';

        foreach ($html_pages as $page) {
            $edit_link = get_edit_post_link($page->ID);
            $view_link = get_permalink($page->ID);
            $time_ago = human_time_diff(strtotime($page->post_modified), current_time('timestamp'));

            echo '<li class="metasync-widget-page-item">';
            echo '<span class="metasync-page-icon">⚡</span>';
            echo '<div class="metasync-page-details">';
            echo '<a href="' . esc_url($edit_link) . '" class="metasync-page-title">';
            echo esc_html($page->post_title ?: __('(no title)', 'metasync'));
            echo '</a>';
            echo '<span class="metasync-page-meta">';
            /* translators: %s: human-readable time difference. */
            echo esc_html(sprintf(__('Updated %s ago', 'metasync'), $time_ago));
            echo ' • ';
            echo '<a href="' . esc_url($view_link) . '" target="_blank">' . esc_html__('View', 'metasync') . '</a>';
            echo '</span>';
            echo '</div>';
            echo '</li>';
        }

        echo '</ul>';
        echo '</div>';

        echo '<div class="metasync-widget-footer">';
        echo '<a href="' . esc_url(admin_url("edit.php?post_type=page")) . '">';
        echo esc_html__('View All Pages', 'metasync') . ' →';
        echo '</a>';
        echo '</div>';

        echo '</div>';
    }

    private function get_html_source_label()
    {
        $whitelabel_company = Metasync::get_whitelabel_company_name();
        if (!empty($whitelabel_company)) {
            return $whitelabel_company . ' AI';
        }

        return Metasync::get_effective_plugin_name() . ' AI';
    }

    // -------------------------------------------------------------------------
    // Settings Transfer (export/import plugin settings between sites)
    //
    // Every handler checks the settings-transfer nonce AND both capability
    // gates before touching the engine; the engine re-checks the sensitive
    // gates (whitelabel lock, manage_options for roles) server-side.
    // -------------------------------------------------------------------------

    /**
     * Capability gate shared by all settings-transfer operations.
     * Mirrors the existing AJAX handlers: manage_options plus the plugin's
     * own access check.
     */
    private function settings_transfer_authorize()
    {
        if (!current_user_can('manage_options') || !Metasync::current_user_has_plugin_access()) {
            wp_send_json_error(array('message' => 'Insufficient permissions to transfer plugin settings.'));
        }
        if (!isset($_POST['nonce'])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'metasync_settings_transfer')) {
            wp_send_json_error(array('message' => 'Security check failed. Reload the page and try again.'));
        }
    }

    /**
     * Load the transfer engine (once per request).
     */
    private function settings_transfer_engine()
    {
        if (!class_exists('Metasync_Settings_Transfer')) {
            require_once __DIR__ . '/class-metasync-settings-transfer.php';
        }
    }

    /**
     * Selected group ids from the request (POST or GET query), filtered to
     * known groups.
     *
     * @param string $empty_fallback What an empty selection means: 'none'
     *                               (caller errors out), 'default_on' (the
     *                               default-on groups), or 'all'. An
     *                               unchecked-everything UI selection must
     *                               NEVER silently mean "everything".
     * @return string[]
     */
    private function settings_transfer_selected_groups($empty_fallback = 'none')
    {
        $this->settings_transfer_engine();
        $known = Metasync_Settings_Transfer::group_ids();
        $raw = array();
        if (isset($_POST['groups']) && is_array($_POST['groups'])) {
            $raw = wp_unslash($_POST['groups']);
        } elseif (isset($_GET['groups']) && is_array($_GET['groups'])) {
            $raw = wp_unslash($_GET['groups']);
        }
        $selected = array();
        foreach ($raw as $group) {
            $group = sanitize_key(is_array($group) ? '' : (string) $group);
            if (in_array($group, $known, true)) {
                $selected[] = $group;
            }
        }
        if ($selected !== array()) {
            return $selected;
        }
        if ($empty_fallback === 'all') {
            return $known;
        }
        if ($empty_fallback === 'default_on') {
            return Metasync_Settings_Transfer::default_on_group_ids();
        }
        return array();
    }

    /**
     * AJAX: build and return the paste token for the selected groups.
     */
    public function ajax_settings_transfer_export()
    {
        $this->settings_transfer_authorize();
        $this->settings_transfer_engine();

        $selected = $this->settings_transfer_selected_groups('none');
        if ($selected === array()) {
            wp_send_json_error(array('message' => 'Select at least one settings group to export.'));
        }
        $payload = Metasync_Settings_Transfer::build_payload($selected);
        $token = Metasync_Settings_Transfer::encode_token($payload);
        if (is_wp_error($token)) {
            wp_send_json_error(array('message' => $token->get_error_message()));
        }

        if (class_exists('Metasync_PostHog')) {
            Metasync_PostHog::feature('settings_export_generated', array(
                'groups' => array_keys($payload['groups']),
                'size_kb' => (int) ceil(strlen($token) / 1024),
                'has_whitelabel' => isset($payload['groups']['whitelabel_branding']),
                'format' => 'token',
                'channel' => 'ui',
            ));
        }

        wp_send_json_success(array(
            'token' => $token,
            'groups' => array_keys($payload['groups']),
            'size_kb' => (int) ceil(strlen($token) / 1024),
        ));
    }

    /**
     * admin-post: download the export as a pretty JSON file (nonce via GET
     * or POST, mirroring the whitelabel export download).
     */
    public function handle_export_settings_file()
    {
        if (!current_user_can('manage_options') || !Metasync::current_user_has_plugin_access()) {
            wp_die(esc_html__('You are not allowed to export plugin settings.', 'metasync'));
        }
        $nonce = '';
        if (isset($_POST['_wpnonce'])) {
            $nonce = sanitize_text_field(wp_unslash($_POST['_wpnonce']));
        } elseif (isset($_GET['_wpnonce'])) {
            $nonce = sanitize_text_field(wp_unslash($_GET['_wpnonce']));
        }
        if (empty($nonce) || !wp_verify_nonce($nonce, 'metasync_export_settings_file')) {
            wp_die(esc_html__('Security check failed. Reload the page and try again.', 'metasync'));
        }
        $this->settings_transfer_engine();

        // A bare download URL (no group parameters) exports the default-on
        // groups, never "everything".
        $selected = $this->settings_transfer_selected_groups('default_on');
        if ($selected === array()) {
            wp_die(esc_html__('Select at least one settings group to export.', 'metasync'));
        }
        $payload = Metasync_Settings_Transfer::build_payload($selected);
        $json = wp_json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            wp_die(esc_html__('The export could not be encoded.', 'metasync'));
        }

        if (class_exists('Metasync_PostHog')) {
            Metasync_PostHog::feature('settings_export_generated', array(
                'groups' => array_keys($payload['groups']),
                'size_kb' => (int) ceil(strlen($json) / 1024),
                'has_whitelabel' => isset($payload['groups']['whitelabel_branding']),
                'format' => 'file',
                'channel' => 'ui',
            ));
        }

        $filename = 'metasync-settings-export-' . gmdate('Ymd-His') . '.json';
        // Drop any output buffered before this handler (e.g. a stray UTF-8
        // BOM from a misconfigured wp-config.php or another plugin's file):
        // the download must contain nothing but the JSON document. Safe
        // because the request exits right after the file is streamed.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($json));
        echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON export document, download only.
        exit;
    }

    /**
     * AJAX: parse a pasted token or uploaded JSON file, return the preview,
     * store the validated payload in a single-use transient.
     */
    public function ajax_settings_transfer_preview()
    {
        $this->settings_transfer_authorize();
        $this->settings_transfer_engine();

        $input = '';
        // Upload error codes first: on any error tmp_name is empty, so a
        // size/limit failure must be reported as an upload problem, not as
        // a missing token.
        if (isset($_FILES['file']) && is_array($_FILES['file']) && !empty($_FILES['file']['error'])) {
            wp_send_json_error(array('message' => 'The file upload failed (error code ' . (int) $_FILES['file']['error'] . '). Try again or paste the token instead.'));
        }
        if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
            if ((int) $_FILES['file']['size'] > Metasync_Settings_Transfer::ENCODED_MAX_BYTES) {
                wp_send_json_error(array('message' => 'The settings file is larger than the accepted limit.'));
            }
            $uploaded = file_get_contents($_FILES['file']['tmp_name']); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- upload stream, size-capped above
            if (is_string($uploaded)) {
                $input = $uploaded;
            }
        }
        if ($input === '' && isset($_POST['token'])) {
            $input = (string) wp_unslash($_POST['token']);
        }

        $validation = Metasync_Settings_Transfer::decode_input($input);
        if (is_wp_error($validation)) {
            if (class_exists('Metasync_PostHog')) {
                Metasync_PostHog::feature('settings_import_failed', array('reason' => $validation->get_error_code(), 'stage' => 'parse', 'channel' => 'ui'));
            }
            wp_send_json_error(array('message' => $validation->get_error_message(), 'code' => $validation->get_error_code()));
        }

        $preview = Metasync_Settings_Transfer::compute_preview($validation);
        $preview_id = Metasync_Settings_Transfer::store_preview($validation);

        if (class_exists('Metasync_PostHog')) {
            Metasync_PostHog::feature('settings_import_previewed', array(
                'groups_present' => count(array_filter($preview, static function ($g) {
                    return empty($g['absent']);
                })),
                'unknown_keys' => $validation['unknown_keys'],
                'newer_version' => $validation['newer_version'] !== '' ? $validation['newer_version'] : null,
                'whitelabel_locked' => Metasync_Settings_Transfer::target_has_whitelabel_lock(),
                'channel' => 'ui',
            ));
        }

        wp_send_json_success(array(
            'preview_id' => $preview_id,
            'source' => array(
                'site_url' => $validation['payload']['site_url'],
                'site_name' => $validation['payload']['site_name'],
                'exported_at' => $validation['payload']['exported_at'],
                'plugin_version' => $validation['payload']['plugin_version'],
            ),
            'unknown_groups' => $validation['unknown_groups'],
            'unknown_keys' => $validation['unknown_keys'],
            'newer_version' => $validation['newer_version'],
            'preview' => $preview,
        ));
    }

    /**
     * AJAX: apply selected groups from a stored preview.
     */
    public function ajax_settings_transfer_apply()
    {
        $this->settings_transfer_authorize();
        $this->settings_transfer_engine();

        $preview_id = isset($_POST['preview_id']) ? sanitize_text_field(wp_unslash($_POST['preview_id'])) : '';
        // Peek without consuming: a busy-mutex rejection must not burn the
        // preview session; it is deleted only after a successful apply.
        $validation = Metasync_Settings_Transfer::get_preview($preview_id);
        if (is_wp_error($validation)) {
            wp_send_json_error(array('message' => $validation->get_error_message()));
        }

        $selected = $this->settings_transfer_selected_groups('none');
        if ($selected === array()) {
            wp_send_json_error(array('message' => 'Select at least one group to import.'));
        }

        // Server-side whitelabel lock gate: applying branding on a locked
        // target requires this site's own whitelabel password.
        $args = array('channel' => 'ui', 'whitelabel_unlocked' => false);
        if (in_array('whitelabel_branding', $selected, true) && Metasync_Settings_Transfer::target_has_whitelabel_lock()) {
            $password = isset($_POST['whitelabel_password']) ? (string) wp_unslash($_POST['whitelabel_password']) : '';
            $args['whitelabel_unlocked'] = ($password !== '' && Metasync::verify_whitelabel_password($password));
            if (!$args['whitelabel_unlocked']) {
                $selected = array_values(array_diff($selected, array('whitelabel_branding')));
                $locked_notice = true;
            }
        }

        if (class_exists('Metasync_PostHog')) {
            Metasync_PostHog::feature('settings_import_started', array('groups_selected' => $selected, 'channel' => 'ui'));
        }

        $report = Metasync_Settings_Transfer::apply_groups($validation, $selected, $args);
        if (is_wp_error($report)) {
            if (class_exists('Metasync_PostHog')) {
                Metasync_PostHog::feature('settings_import_failed', array('reason' => $report->get_error_code(), 'stage' => 'apply', 'channel' => 'ui'));
            }
            wp_send_json_error(array('message' => $report->get_error_message()));
        }

        if (isset($locked_notice)) {
            $report['groups']['whitelabel_branding'] = array(
                'status' => 'locked',
                'detail' => 'Wrong whitelabel password: the branding group was not applied.',
            );
        }

        if (class_exists('Metasync_PostHog')) {
            Metasync_PostHog::feature('settings_import_completed', array(
                'applied_groups' => count(array_filter($report['groups'], static function ($g) {
                    return isset($g['status']) && $g['status'] === 'applied';
                })),
                'channel' => 'ui',
                'snapshot_id' => $report['snapshot_id'],
            ));
        }

        // Applied: the preview session is spent (single use).
        Metasync_Settings_Transfer::consume_preview($preview_id);

        wp_send_json_success($report);
    }

    /**
     * AJAX: undo the most recent (or a specific) import from its snapshot.
     */
    public function ajax_settings_transfer_undo()
    {
        $this->settings_transfer_authorize();
        $this->settings_transfer_engine();

        $snapshot_id = isset($_POST['snapshot_id']) ? sanitize_text_field(wp_unslash($_POST['snapshot_id'])) : '';
        if ($snapshot_id === '') {
            $snapshots = Metasync_Settings_Transfer::list_snapshots();
            if ($snapshots === array()) {
                wp_send_json_error(array('message' => 'There is no recent import to undo (snapshots are kept for 24 hours).'));
            }
            $snapshot_id = $snapshots[0]['id'];
        }

        $result = Metasync_Settings_Transfer::undo_import($snapshot_id);
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        if (class_exists('Metasync_PostHog')) {
            Metasync_PostHog::feature('settings_import_undone', array('groups_restored' => $result['groups'], 'channel' => 'ui'));
        }

        wp_send_json_success($result);
    }
}
