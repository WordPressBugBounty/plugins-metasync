<?php
if (!defined('ABSPATH')) {
	exit;
}

/**
 * Settings Registration manager.
 *
 * Extracted from Metasync_Admin to keep the admin class focused on UI concerns.
 * Handles register_setting / add_settings_section / add_settings_field calls
 * (settings_page_init) and the sanitize callback for the main option group.
 *
 * @package    Metasync
 * @subpackage Metasync/includes
 */
class Metasync_Settings_Registration
{
    private static $options_generation_at_sanitize = null;
    private static $allow_recovery_password_write = false;

    public static function authorize_recovery_password_write($allow = true)
    {
        self::$allow_recovery_password_write = (bool) $allow;
    }

    /**
     * While set, sanitize() must not decide the white-label presentation
     * flag. The AJAX save handler writes the option BEFORE it applies the
     * submitted white-label section (API-key handling), and those
     * intermediate writes re-enter sanitize() carrying the STORED section
     * with the SUBMITTED general keys — deciding the flag there poisons the
     * final write (a stale company name re-arms it; a cleared-but-not-yet-
     * saved branding state drops it). Returns the previous value so callers
     * can restore it.
     *
     * @param bool $defer
     * @return bool
     */
    public static function defer_whitelabel_flag_decision($defer)
    {
        $previous = self::$defer_whitelabel_flag_decision;
        self::$defer_whitelabel_flag_decision = (bool) $defer;
        return $previous;
    }
    private static $defer_whitelabel_flag_decision = false;
    private static $settings_recovery_lock_owner = '';
    private static $abort_locked_settings_update = false;
    private static $defer_settings_recovery_lock_release = false;

    /** @var self|null */
    private static $instance = null;

    /**
     * Get singleton instance.
     *
     * @return self
     */
    public static function instance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_filter('pre_update_option_metasync_options', array($this, 'protect_recovery_password_update'), 10, 3);
        add_filter('pre_update_option_metasync_options', array($this, 'preserve_auth_token_on_partial_update'), 10, 3);
        add_action('updated_option_metasync_options', array($this, 'release_settings_recovery_lock'), PHP_INT_MAX, 0);
        add_action('wp_ajax_metasync_save_headless_settings', array($this, 'ajax_save_headless_settings'));
    }

    /**
     * Carry the stored plugin auth token through partial options writes.
     *
     * The token under general.apikey is generated and rotated only by trusted
     * flows (connect, refresh, settings reset). Any internal writer that saves
     * the aggregate options array without the apikey key — a merge bug, not an
     * intentional clear — previously wiped the token, which then silently
     * regenerated on the next admin request and invalidated every integration
     * holding the old value. Writers that set the key explicitly (refresh,
     * reset, ensure-before-connect) are unaffected; the settings-form guard in
     * sanitize_option() runs before this filter and already strips masked or
     * forged values, so by the time a write reaches here an apikey present in
     * $new_value is a trusted write.
     *
     * @param mixed $new_value The options array about to be stored (filters
     *                          can receive anything, guards below narrow it).
     * @param mixed $old_value The previously stored options array.
     * @param string $option   The option name.
     * @return mixed The options array with the stored token carried forward.
     */
    public function preserve_auth_token_on_partial_update($new_value, $old_value, $option)
    {
        if (!is_array($new_value) || !is_array($old_value)) {
            return $new_value;
        }
        if (isset($new_value['general']) || array_key_exists('general', $new_value)) {
            if (!is_array($new_value['general'])) {
                return $new_value;
            }
            if (array_key_exists('apikey', $new_value['general'])) {
                // Safety net: any writer that supplies a plaintext Plugin Auth
                // Token (legacy code path, import, third-party update_option)
                // gets it encrypted at rest. Already-encrypted values pass through.
                $incoming = $new_value['general']['apikey'];
                if (is_string($incoming) && $incoming !== '' && !Metasync::is_encrypted_secret($incoming)) {
                    $new_value['general']['apikey'] = Metasync::encrypt_secret($incoming);
                }
                return $new_value;
            }
        }
        $stored_token = $old_value['general']['apikey'] ?? null;
        if (!is_string($stored_token) || $stored_token === '') {
            return $new_value;
        }
        if (!isset($new_value['general'])) {
            $new_value['general'] = [];
        }
        $new_value['general']['apikey'] = $stored_token;
        return $new_value;
    }

    private function acquire_settings_recovery_lock()
    {
        if (self::$settings_recovery_lock_owner !== '') {
            self::$abort_locked_settings_update = false;
            Metasync_Admin_Ajax::instance()->refresh_recovery_state_cache();
            return true;
        }

        $owner = '';
        if (!Metasync_Admin_Ajax::instance()->acquire_recovery_lock($owner)) {
            self::$abort_locked_settings_update = true;
            return false;
        }

        self::$settings_recovery_lock_owner = $owner;
        self::$abort_locked_settings_update = false;
        register_shutdown_function(array($this, 'force_release_settings_recovery_lock'));
        Metasync_Admin_Ajax::instance()->refresh_recovery_state_cache();
        return true;
    }

    public function release_settings_recovery_lock()
    {
        if (self::$defer_settings_recovery_lock_release) {
            return;
        }
        if (self::$settings_recovery_lock_owner === '') {
            return;
        }

        Metasync_Admin_Ajax::instance()->release_recovery_lock(self::$settings_recovery_lock_owner);
        self::$settings_recovery_lock_owner = '';
        self::$options_generation_at_sanitize = null;
        self::$allow_recovery_password_write = false;
    }

    public function force_release_settings_recovery_lock()
    {
        self::$defer_settings_recovery_lock_release = false;
        $this->release_settings_recovery_lock();
    }

    public function protect_recovery_password_update($new_value, $old_value, $option)
    {
        if (self::$allow_recovery_password_write) {
            return $new_value;
        }
        if (self::$options_generation_at_sanitize === null && is_array($new_value) && is_array($old_value)
            && isset($new_value['whitelabel']) && is_array($new_value['whitelabel'])
            && array_key_exists('settings_password', $new_value['whitelabel'])) {
            if (!$this->acquire_settings_recovery_lock()) {
                self::$abort_locked_settings_update = false;
                return $old_value;
            }
            Metasync_Admin_Ajax::instance()->refresh_recovery_state_cache();
            $fresh = Metasync::get_option('whitelabel');
            if (is_array($fresh) && array_key_exists('settings_password', $fresh)) {
                $proposed = (string) $new_value['whitelabel']['settings_password'];
                $fresh_value = (string) $fresh['settings_password'];
                if (self::proposed_password_repackages_stored_secret($proposed, $fresh_value)) {
                    return $new_value;
                }
                $new_value['whitelabel']['settings_password'] = $fresh['settings_password'];
            }
        }
        if (self::$abort_locked_settings_update) {
            self::$abort_locked_settings_update = false;
            return $old_value;
        }
        if (self::$options_generation_at_sanitize === null || !is_array($new_value) || !is_array($old_value)) return $new_value;
        $current_generation = (int) get_option('metasync_pw_reset_generation', 0);
        if ($current_generation !== (int) self::$options_generation_at_sanitize
            && isset($new_value['whitelabel'])
            && is_array($new_value['whitelabel'])
            && array_key_exists('settings_password', $new_value['whitelabel'])) {
            // Returning the same value update_option() already considers old
            // prevents any database write, even if this request's option cache
            // predates the completed recovery request.
            return $old_value;
        }
        return $new_value;
    }

    /**
     * Decide whether a proposed settings_password value re-represents the
     * SAME stored secret in a stronger at-rest format, and may therefore be
     * written without the recovery authorization.
     *
     * Allowed upgrades (the plaintext secret is proven, never guessed):
     *   - plaintext at rest -> enc_v1: whose decryption equals the stored value
     *     (legacy migration);
     *   - plaintext at rest -> hash_v1: that verifies against the stored value;
     *   - enc_v1 at rest    -> hash_v1: that verifies against the decrypted
     *     stored value.
     *
     * Anything else — including a hash of a DIFFERENT password — is rejected
     * by the caller and swapped back to the stored value.
     *
     * @param string $proposed
     * @param string $fresh_value
     * @return bool
     */
    private static function proposed_password_repackages_stored_secret($proposed, $fresh_value)
    {
        if (Metasync::is_encrypted_secret($proposed) && !Metasync::is_encrypted_secret($fresh_value)) {
            return Metasync::decrypt_secret($proposed) === $fresh_value;
        }

        if (Metasync::is_whitelabel_password_hash($proposed)
            && !Metasync::is_whitelabel_password_hash($fresh_value)) {
            $stored_plaintext = Metasync::is_encrypted_secret($fresh_value)
                ? Metasync::decrypt_secret($fresh_value)
                : $fresh_value;
            if (!is_string($stored_plaintext) || $stored_plaintext === '') {
                return false;
            }
            return Metasync::verify_whitelabel_password_hash($stored_plaintext, $proposed);
        }

        return false;
    }

    /**
     * Helper – replicate Metasync_Admin::get_effective_menu_title() without
     * needing an admin instance.
     */
    private function get_effective_menu_title()
    {
        $whitelabel_company_name = Metasync::get_whitelabel_company_name();
        if ($whitelabel_company_name) {
            return $whitelabel_company_name . ' SEO';
        }
        return Metasync::get_effective_plugin_name();
    }

    /**
     * Handle saving the delete-data-on-uninstall toggle from the Reset
     * Settings section. Stored in a dedicated option (not the main options
     * blob) so the main settings form's sanitizer can never drop it and
     * uninstall.php can read it directly.
     */
    private function handle_uninstall_data_toggle_save()
    {
        if (!isset($_POST['metasync_uninstall_data_toggle_form'])) {
            return;
        }

        if (!isset($_POST['uninstall_data_toggle_nonce'])
            || !wp_verify_nonce(sanitize_key(wp_unslash($_POST['uninstall_data_toggle_nonce'])), 'metasync_uninstall_data_toggle_nonce')
            || !current_user_can('manage_options')) {
            return;
        }

        update_option(
            'metasync_delete_data_on_uninstall',
            isset($_POST['metasync_delete_data_on_uninstall']) ? 'yes' : 'no',
            false
        );
    }

    /**
     * Handle saving plugin access roles from Advanced Settings.
     * Moved from Metasync_Admin – only called from settings_page_init().
     */
    private function handle_plugin_access_roles_save()
    {
        if (isset($_POST['save_plugin_access_roles']) && $_POST['save_plugin_access_roles'] === 'yes') {
            $access_roles_nonce = isset($_POST['plugin_access_roles_nonce']) ? sanitize_text_field(wp_unslash($_POST['plugin_access_roles_nonce'])) : '';
            if (wp_verify_nonce($access_roles_nonce, 'metasync_plugin_access_roles_nonce')) {

                if (!Metasync::current_user_has_plugin_access()) {
                    wp_safe_redirect(admin_url('admin.php?page=' . Metasync_Admin::$page_slug . '&tab=advanced&access_roles_error=1&message=' . urlencode('Insufficient permissions')));
                    exit;
                }

                self::$defer_settings_recovery_lock_release = true;
                if (!$this->acquire_settings_recovery_lock()) {
                    self::$defer_settings_recovery_lock_release = false;
                    wp_die('Password recovery is being processed. Please try again later.');
                }
                self::$defer_settings_recovery_lock_release = false;

                $metasync_options = Metasync::get_option();
                if (!is_array($metasync_options)) {
                    $metasync_options = array();
                }
                if (!isset($metasync_options['general']) || !is_array($metasync_options['general'])) {
                    $metasync_options['general'] = array();
                }

                if (isset($_POST['plugin_access_roles']) && is_array($_POST['plugin_access_roles'])) {
                    $metasync_options['general']['plugin_access_roles'] = array_map('sanitize_text_field', wp_unslash($_POST['plugin_access_roles']));
                } else {
                    $metasync_options['general']['plugin_access_roles'] = array();
                }

                Metasync::set_option($metasync_options);

                $redirect_url = admin_url('admin.php?page=' . Metasync_Admin::$page_slug . '&tab=advanced&access_roles_saved=1');
                wp_safe_redirect($redirect_url);
                exit;
            } else {
                $redirect_url = admin_url('admin.php?page=' . Metasync_Admin::$page_slug . '&tab=advanced&access_roles_error=1&message=' . urlencode('Invalid security token'));
                wp_safe_redirect($redirect_url);
                exit;
            }
        }
    }

    /**
     * Register and add settings – formerly Metasync_Admin::settings_page_init().
     */
    public function settings_page_init()
    {
        Metasync_Connect_Manager::instance()->handle_session_management_early();

        Metasync_Debug_Manager::instance()->handle_debug_mode_operations();
        Metasync_Debug_Manager::instance()->handle_error_log_operations();
        Metasync_Debug_Manager::instance()->handle_clear_all_settings();

        $this->handle_plugin_access_roles_save();
        $this->handle_uninstall_data_toggle_save();

        $SECTION_FEATURES               = Metasync_Admin::SECTION_FEATURES;
        $SECTION_METASYNC               = Metasync_Admin::SECTION_METASYNC;
        $SECTION_SEARCHENGINE           = Metasync_Admin::SECTION_SEARCHENGINE;
        $SECTION_LOCALSEO               = Metasync_Admin::SECTION_LOCALSEO;
        $SECTION_CODESNIPPETS           = Metasync_Admin::SECTION_CODESNIPPETS;
        $SECTION_SITE_SETTINGS          = Metasync_Admin::SECTION_SITE_SETTINGS;
        $SECTION_COMMON_SETTINGS        = Metasync_Admin::SECTION_COMMON_SETTINGS;
        $SECTION_COMMON_META_SETTINGS   = Metasync_Admin::SECTION_COMMON_META_SETTINGS;
        $SECTION_SOCIAL_META            = Metasync_Admin::SECTION_SOCIAL_META;
        $SECTION_SEO_CONTROLS           = Metasync_Admin::SECTION_SEO_CONTROLS;
        $SECTION_SEO_CONTROLS_ADVANCED  = Metasync_Admin::SECTION_SEO_CONTROLS_ADVANCED;
        $SECTION_SEO_CONTROLS_INSTANT_INDEX = Metasync_Admin::SECTION_SEO_CONTROLS_INSTANT_INDEX;
        $SECTION_PLUGIN_VISIBILITY      = Metasync_Admin::SECTION_PLUGIN_VISIBILITY;
        $SECTION_LLMS_TXT               = Metasync_Admin::SECTION_LLMS_TXT;

        $option_key = Metasync_Admin::option_key;
        $page_slug  = Metasync_Admin::$page_slug;

        # Use whitelabel OTTO name if configured, fallback to 'OTTO'
        $whitelabel_otto_name = Metasync::get_whitelabel_otto_name();

        register_setting(
            Metasync_Admin::option_group,
            Metasync_Admin::option_key,
            array(self::instance(), 'sanitize')
        );

        // Analytics consent is deliberately NOT registered in the shared option
        // group: options.php writes null for every registered-but-absent field,
        // so saving any other page in the group would silently flip consent to
        // 'no'. It is persisted only by the General tab AJAX save path, which
        // handles both opt-in and opt-out explicitly.

        // LLMs.txt settings are stored in a dedicated option so MCP tools and
        // the admin UI share one source of truth.
        register_setting(
            Metasync_Admin::option_group,
            'metasync_llms_txt_settings',
            array(
                'sanitize_callback' => array(self::instance(), 'sanitize_llms_txt_settings'),
                'default'           => array(),
            )
        );


        add_settings_section(
            $SECTION_METASYNC, // ID
            '', // Title - removed to prevent duplication with dashboard card
            function(){}, // Callback
            $page_slug . '_general' // Page
        );

        add_settings_section(
            $SECTION_LLMS_TXT,
            esc_html__('LLMs.txt Settings', 'metasync'),
            function () {
                echo '<p>' . esc_html__('Publish a standards-compliant /llms.txt so AI search engines and assistants can discover your most important pages.', 'metasync') . '</p>';
            },
            $page_slug . '_general'
        );

        add_settings_field(
            'llms_txt_enabled',
            esc_html__('Enable /llms.txt', 'metasync'),
            function () {
                $settings = get_option('metasync_llms_txt_settings', array());
                $checked = !empty($settings['enabled']);
                printf(
                    '<input type="checkbox" id="llms_txt_enabled" name="metasync_llms_txt_settings[enabled]" value="1" %s />',
                    $checked ? 'checked' : ''
                );
                echo '<span class="description">' . esc_html__('Serve /llms.txt via a virtual route.', 'metasync') . '</span>';
            },
            $page_slug . '_general',
            $SECTION_LLMS_TXT
        );

        add_settings_field(
            'llms_txt_post_types',
            esc_html__('Post types to include', 'metasync'),
            function () {
                $settings = get_option('metasync_llms_txt_settings', array());
                $selected = isset($settings['post_types']) && is_array($settings['post_types'])
                    ? $settings['post_types']
                    : array('page', 'post');
                $public_types = get_post_types(array('public' => true), 'objects');
                echo '<div class="llms-txt-dependent">';
                foreach ($public_types as $type) {
                    if (in_array($type->name, array('attachment'), true)) {
                        continue;
                    }
                    printf(
                        '<label style="display:inline-block;margin-right:12px;"><input type="checkbox" name="metasync_llms_txt_settings[post_types][]" value="%1$s" %2$s /> %3$s</label>',
                        esc_attr($type->name),
                        in_array($type->name, $selected, true) ? 'checked' : '',
                        esc_html($type->labels->singular_name ?: $type->name)
                    );
                }
                echo '</div>';
            },
            $page_slug . '_general',
            $SECTION_LLMS_TXT
        );

        add_settings_field(
            'llms_txt_max_posts',
            esc_html__('Max posts to include', 'metasync'),
            function () {
                $settings = get_option('metasync_llms_txt_settings', array());
                $value = isset($settings['max_posts']) ? (int) $settings['max_posts'] : 50;
                echo '<div class="llms-txt-dependent">';
                printf(
                    '<input type="number" id="llms_txt_max_posts" name="metasync_llms_txt_settings[max_posts]" min="1" max="500" value="%d" />',
                    absint($value)
                );
                echo '</div>';
            },
            $page_slug . '_general',
            $SECTION_LLMS_TXT
        );

        add_settings_field(
            'llms_txt_excluded_ids',
            esc_html__('Excluded post/page IDs', 'metasync'),
            function () {
                $settings = get_option('metasync_llms_txt_settings', array());
                $ids = isset($settings['excluded_ids']) && is_array($settings['excluded_ids'])
                    ? implode(', ', array_map('absint', $settings['excluded_ids']))
                    : '';
                echo '<div class="llms-txt-dependent">';
                printf(
                    '<input type="text" id="llms_txt_excluded_ids" name="metasync_llms_txt_settings[excluded_ids]" value="%s" size="40" />',
                    esc_attr($ids)
                );
                echo '<p class="description">' . esc_html__('Comma-separated list of IDs to exclude from the listing.', 'metasync') . '</p>';
                echo '</div>';
            },
            $page_slug . '_general',
            $SECTION_LLMS_TXT
        );

        add_settings_field(
            'llms_txt_custom_description',
            esc_html__('Custom description', 'metasync'),
            function () {
                $settings = get_option('metasync_llms_txt_settings', array());
                $value = isset($settings['custom_description']) ? (string) $settings['custom_description'] : '';
                echo '<div class="llms-txt-dependent">';
                printf(
                    '<input type="text" id="llms_txt_custom_description" name="metasync_llms_txt_settings[custom_description]" value="%s" size="60" />',
                    esc_attr($value)
                );
                echo '<p class="description">' . esc_html__('Overrides the site tagline in the /llms.txt header.', 'metasync') . '</p>';
                echo '</div>';
            },
            $page_slug . '_general',
            $SECTION_LLMS_TXT
        );

        add_settings_field(
            'llms_full_enabled',
            esc_html__('Enable /llms-full.txt', 'metasync'),
            function () {
                $settings = get_option('metasync_llms_txt_settings', array());
                $checked = !empty($settings['llms_full_enabled']);
                echo '<div class="llms-txt-dependent">';
                printf(
                    '<input type="checkbox" id="llms_full_enabled" name="metasync_llms_txt_settings[llms_full_enabled]" value="1" %s />',
                    $checked ? 'checked' : ''
                );
                echo '<span class="description">' . esc_html__('Also serve /llms-full.txt with full post bodies converted to markdown.', 'metasync') . '</span>';
                echo '</div>';
            },
            $page_slug . '_general',
            $SECTION_LLMS_TXT
        );

        add_settings_field(
            'llms_txt_max_posts_full',
            esc_html__('Max posts for full-text', 'metasync'),
            function () {
                $settings = get_option('metasync_llms_txt_settings', array());
                $value = isset($settings['max_posts_full']) ? (int) $settings['max_posts_full'] : 25;
                echo '<div class="llms-full-dependent">';
                printf(
                    '<input type="number" id="llms_txt_max_posts_full" name="metasync_llms_txt_settings[max_posts_full]" min="1" max="500" value="%d" />',
                    absint($value)
                );
                echo '<p class="description">' . esc_html__('Maximum posts for /llms-full.txt (lower than summary to protect server performance).', 'metasync') . '</p>';
                echo '</div>';
            },
            $page_slug . '_general',
            $SECTION_LLMS_TXT
        );


        add_settings_section(
            $SECTION_METASYNC, // ID
            '', // Title - removed to prevent duplication with dashboard card
            function(){}, // Callback
            $page_slug . '_branding' // Page
        );

        add_settings_section(
            $SECTION_METASYNC, // ID
           $this->get_effective_menu_title() . ' Caching Settings:', // Title
            function(){}, // Callback
            $page_slug . '_otto_cache' // Page
        );

        add_settings_section(
            $SECTION_SEO_CONTROLS, // ID
            '', // Title - removed to prevent duplication with dashboard card
            function(){}, // Callback
            $page_slug . '_seo-controls' // Page
        );

        // Archive Indexation Control Fields
        add_settings_field(
            'noindex_empty_archives',
            'Noindex Empty Archives',
            function() use ($option_key) {
                $noindex_empty_archives = Metasync::get_option('seo_controls')['noindex_empty_archives'] ?? 'false';
                printf(
                    '<input type="checkbox" id="noindex_empty_archives" name="%s[seo_controls][noindex_empty_archives]" value="true" %s />', esc_attr($option_key),
                    isset($noindex_empty_archives) && $noindex_empty_archives == 'true' ? 'checked' : ''
                );
                echo '<span class="description"><strong>Empty Archives:</strong> When checked, automatically adds noindex to category, tag, author, and format archive pages that have no posts. This does not block crawling in robots.txt. Once posts are added to these archives, they will automatically be allowed for indexing. This prevents thin content pages from being indexed.</span>';
            },
            $page_slug . '_seo-controls',
            $SECTION_SEO_CONTROLS
        );

        add_settings_field(
            'index_date_archives',
            'Noindex Date Archives',
            function() use ($option_key) {
                $index_date_archives = Metasync::get_option('seo_controls')['index_date_archives'] ?? 'false';
                printf(
                    '<input type="checkbox" id="index_date_archives" name="%s[seo_controls][index_date_archives]" value="true" %s />', esc_attr($option_key),
                    isset($index_date_archives) && $index_date_archives == 'true' ? 'checked' : ''
                );
                echo '<span class="description"><strong>Date Archives:</strong> When checked, adds a noindex robots meta tag to date-based archive pages (e.g., /2024/01/, /2024/01/15/). This does not block crawling in robots.txt. These pages often have thin content and can dilute your site\'s SEO value. Recommended for most sites.</span>';
            },
            $page_slug . '_seo-controls',
            $SECTION_SEO_CONTROLS
        );

        add_settings_field(
            'index_tag_archives',
            'Noindex Tag Archives',
            function() use ($option_key) {
                $index_tag_archives = Metasync::get_option('seo_controls')['index_tag_archives'] ?? 'false';
                printf(
                    '<input type="checkbox" id="index_tag_archives" name="%s[seo_controls][index_tag_archives]" value="true" %s />', esc_attr($option_key),
                    isset($index_tag_archives) && $index_tag_archives == 'true' ? 'checked' : ''
                );
                echo '<span class="description"><strong>Tag Archives:</strong> When checked, adds a noindex robots meta tag to tag archive pages (e.g., /tag/technology/). This does not block crawling in robots.txt. Useful if you have many low-quality tag pages or want to focus on category-based organization instead.</span>';
            },
            $page_slug . '_seo-controls',
            $SECTION_SEO_CONTROLS
        );

        add_settings_field(
            'index_author_archives',
            'Noindex Author Archives',
            function() use ($option_key) {
                $index_author_archives = Metasync::get_option('seo_controls')['index_author_archives'] ?? 'false';
                printf(
                    '<input type="checkbox" id="index_author_archives" name="%s[seo_controls][index_author_archives]" value="true" %s />', esc_attr($option_key),
                    isset($index_author_archives) && $index_author_archives == 'true' ? 'checked' : ''
                );
                echo '<span class="description"><strong>Author Archives:</strong> When checked, adds a noindex robots meta tag to author archive pages (e.g., /author/john-doe/). This does not block crawling in robots.txt. Recommended for single-author sites or when author pages don\'t provide unique value. Multi-author sites may want to keep this unchecked.</span>';
            },
            $page_slug . '_seo-controls',
            $SECTION_SEO_CONTROLS
        );

        add_settings_field(
            'index_format_archives',
            'Noindex Format Archives',
            function() use ($option_key) {
                $index_format_archives = Metasync::get_option('seo_controls')['index_format_archives'] ?? 'false';
                printf(
                    '<input type="checkbox" id="index_format_archives" name="%s[seo_controls][index_format_archives]" value="true" %s />', esc_attr($option_key),
                    isset($index_format_archives) && $index_format_archives == 'true' ? 'checked' : ''
                );
                echo '<span class="description"><strong>Format Archives:</strong> When checked, adds a noindex robots meta tag to post format archive pages (e.g., /type/aside/, /type/gallery/). This does not block crawling in robots.txt. These are rarely useful for SEO and can create duplicate content issues. Recommended for most sites.</span>';
            },
            $page_slug . '_seo-controls',
            $SECTION_SEO_CONTROLS
        );

        add_settings_field(
            'index_category_archives',
            'Noindex Category Archives',
            function() use ($option_key) {
                $index_category_archives = Metasync::get_option('seo_controls')['index_category_archives'] ?? 'false';
                printf(
                    '<input type="checkbox" id="index_category_archives" name="%s[seo_controls][index_category_archives]" value="true" %s />', esc_attr($option_key),
                    isset($index_category_archives) && $index_category_archives == 'true' ? 'checked' : ''
                );
                echo '<span class="description"><strong>Category Archives:</strong> When checked, adds a noindex robots meta tag to category archive pages (e.g., /category/news/). This does not block crawling in robots.txt. This may be useful if your category pages have thin content or if you want to consolidate SEO value on main pages instead. Use with caution as category pages can be valuable for site organization.</span>';
            },
            $page_slug . '_seo-controls',
            $SECTION_SEO_CONTROLS
        );

        add_settings_field(
            'add_nofollow_to_external_links',
            'Add No-follow to External Links',
            function() use ($option_key) {
                $add_nofollow_to_external_links = Metasync::get_option('seo_controls')['add_nofollow_to_external_links'] ?? 'false';
                printf(
                    '<input type="checkbox" id="add_nofollow_to_external_links" name="%s[seo_controls][add_nofollow_to_external_links]" value="true" %s />', esc_attr($option_key),
                    isset($add_nofollow_to_external_links) && $add_nofollow_to_external_links == 'true' ? 'checked' : ''
                );
                printf('<span class="description"><strong>No-follow External Links:</strong> When checked, automatically adds <code>rel="nofollow"</code> attribute to all external links appearing in posts, pages, and other post types when rendered by %s. This tells search engines not to follow these links, which can help preserve your site\'s SEO value and prevent passing link juice to external sites.</span>', esc_html(Metasync::get_whitelabel_otto_name()));
            },
            $page_slug . '_seo-controls',
            $SECTION_SEO_CONTROLS
        );

        // Advanced SEO Controls Section
        add_settings_section(
            $SECTION_SEO_CONTROLS_ADVANCED, // ID
            '', // Title - will be handled by custom rendering
            function(){
                echo '</div>'; // Close main Indexation Control card
                echo '<div class="dashboard-card" style="margin-top: 20px;">';
                echo '<h2>SEO Plugin Compatibility</h2>';
                echo '<p style="color: var(--dashboard-text-secondary); margin-bottom: 20px;">Configure how ' . esc_html(Metasync_Settings_Registration::instance()->get_effective_menu_title()) . ' interacts with other SEO plugins.</p>';
            },
            $page_slug . '_seo-controls' // Page
        );

        add_settings_field(
            'override_robots_tags',
            'Override Other Plugins\' Robots Tags',
            function() use ($option_key) {
                $override_robots_tags = Metasync::get_option('seo_controls')['override_robots_tags'] ?? 'false';
                printf(
                    '<input type="checkbox" id="override_robots_tags" name="%s[seo_controls][override_robots_tags]" value="true" %s />', esc_attr($option_key),
                    isset($override_robots_tags) && $override_robots_tags == 'true' ? 'checked' : ''
                );
                echo '<span class="description"><strong>Override Robots Tags:</strong> When checked, ' . esc_html(Metasync_Settings_Registration::instance()->get_effective_menu_title()) . ' will take precedence over robots meta tags from other SEO plugins (Yoast, Rank Math, All in One SEO, etc.). This removes their noindex tags when you want to allow indexing on archive pages. Only enable this if other plugins are conflicting with your indexation settings.</span>';
            },
            $page_slug . '_seo-controls',
            $SECTION_SEO_CONTROLS_ADVANCED
        );

        // Google Instant Indexing Section
        add_settings_section(
            $SECTION_SEO_CONTROLS_INSTANT_INDEX, // ID
            '', // Title - will be handled by custom rendering
            function(){
                echo '</div>'; // Close SEO Plugin Compatibility card
                echo '<div class="dashboard-card" style="margin-top: 20px;">';
                echo '<h2>Google Instant Indexing</h2>';
                echo '<p style="color: var(--dashboard-text-secondary); margin-bottom: 20px;">Configure Google Indexing API for faster URL indexing. Enable this feature, then configure it in the settings below.</p>';
            },
            $page_slug . '_seo-controls' // Page
        );

        add_settings_field(
            'enable_googleinstantindex',
            'Enable Google Instant Indexing',
            function() use ($option_key) {
                $enable_googleinstantindex = Metasync::get_option('seo_controls')['enable_googleinstantindex'] ?? 'false';
                printf(
                    '<input type="checkbox" id="enable_googleinstantindex" name="%s[seo_controls][enable_googleinstantindex]" value="true" %s />', esc_attr($option_key),
                    isset($enable_googleinstantindex) && $enable_googleinstantindex == 'true' ? 'checked' : ''
                );
                Metasync::render_tooltip_icon('enable_googleinstantindex', 'Turns on direct URL submission to Google. It only works after you add a service-account key below and verify your site in Search Console — set those up first.');
                echo '<span class="description" style="margin-left:8px;"><strong>Enable Instant Indexing:</strong> When checked, enables the Google Instant Indexing feature which allows you to submit URLs directly to Google for faster indexing. Configure it in the Google Instant Indexing section below.</span>';
            },
            $page_slug . '_seo-controls',
            $SECTION_SEO_CONTROLS_INSTANT_INDEX
        );

        add_settings_field(
            'google_index_api_config',
            'Google Index API Configuration',
            array(Metasync_Settings_Fields::instance(), 'render_google_index_section'),
            $page_slug . '_seo-controls',
            $SECTION_SEO_CONTROLS_INSTANT_INDEX
        );

        // Bing Instant Indexing Section
        add_settings_section(
            'seo_controls_bing_instant_index', // ID
            '', // Title - will be handled by custom rendering
            function(){
                echo '</div>'; // Close Google Instant Indexing card
                echo '<div class="dashboard-card" style="margin-top: 20px;">';
                echo '<h2>Bing Instant Indexing (IndexNow)</h2>';
                echo '<p style="color: var(--dashboard-text-secondary); margin-bottom: 20px;">Configure IndexNow API for instant URL submission to Bing, Yandex, and other search engines that support the IndexNow protocol.</p>';
            },
            $page_slug . '_seo-controls' // Page
        );

        add_settings_field(
            'enable_binginstantindex',
            'Enable Bing Instant Indexing',
            function() use ($option_key) {
                // Auto-enable if API key is configured
                $bing_settings = get_option('metasync_options_bing_instant_indexing', []);
                $has_api_key = !empty($bing_settings['api_key']);

                $enable_binginstantindex = Metasync::get_option('seo_controls')['enable_binginstantindex'] ?? 'false';

                // Auto-check if API key exists
                if ($has_api_key && $enable_binginstantindex !== 'true') {
                    $enable_binginstantindex = 'true';
                }

                printf(
                    '<input type="checkbox" id="enable_binginstantindex" name="%s[seo_controls][enable_binginstantindex]" value="true" %s %s />', esc_attr($option_key),
                    isset($enable_binginstantindex) && $enable_binginstantindex == 'true' ? 'checked' : '',
                    $has_api_key ? 'data-auto-enabled="true"' : ''
                );
                echo '<span class="description"><strong>Enable Bing Instant Indexing:</strong> Automatically enabled when you configure an API key below. When enabled, this activates the IndexNow protocol to instantly notify Bing, Yandex, and other search engines about URL changes.</span>';
            },
            $page_slug . '_seo-controls',
            'seo_controls_bing_instant_index'
        );

        // Bing Index API configuration
        add_settings_field(
            'bing_index_api_config',
            'IndexNow API Configuration',
            array(Metasync_Settings_Fields::instance(), 'render_bing_index_section'),
            $page_slug . '_seo-controls',
            'seo_controls_bing_instant_index'
        );

        add_settings_field(
            'searchatlas_api_key',
            $this->get_effective_menu_title() .  ' API Key',
            array(Metasync_Settings_Fields::instance(), 'searchatlas_api_key_callback'),
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        add_settings_field(
            'apikey', // ID
            'Plugin Auth Token', // Title
            array(Metasync_Settings_Fields::instance(), 'metasync_settings_genkey_callback'), // Callback
            $page_slug . '_general', // Page
            $SECTION_METASYNC, // Section
            array('label_for' => 'apikey') // Args — give the readonly input an accessible name
        );

        /**
         * SERVER SIDE RENDERING SETTING OPTIONS 
         * @see SSR functionality
         * Note: OTTO SSR is always enabled by default when connected
         */

        # field to accept the otto pixel
        # Read-only: the UUID is populated only by the trusted Search
        # Atlas / heartbeat flows. The input stays in the DOM (readonly, like
        # the apikey field) so metasync-admin.js can keep
        # targeting it by name to reflect connect/disconnect state, and the
        # server rejects any submitted value regardless.
        add_settings_field(
            'otto_pixel_uuid',
            $whitelabel_otto_name . ' Pixel UUID',
            function() use ($option_key, $whitelabel_otto_name) {
                $value = Metasync::get_option('general')['otto_pixel_uuid'] ?? '';
                printf(
                    '<input type="text" id="otto_pixel_uuid" size="40" value="%s" name="%s" readonly="readonly" />',
                    esc_attr($value),
                    esc_attr($option_key . '[general][otto_pixel_uuid]')
                );
                printf(
                    '<p class="description">%s</p>',
                    esc_html(sprintf(
                        'Read-only. This UUID is assigned automatically by %s when you connect your account.',
                        $whitelabel_otto_name
                    ))
                );
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );


        # check box to toggle on and off disabling OTTO for logged in users
        add_settings_field(
            'otto_disable_on_loggedin',
            'Disable ' . $whitelabel_otto_name . ' for Logged in Users',
            function() use ($whitelabel_otto_name, $option_key) {
                $otto_disable_on_loggedin = Metasync::get_option('general')['otto_disable_on_loggedin'] ?? '';
                printf(
                    '<input type="checkbox" id="otto_disable_on_loggedin" name="%s[general][otto_disable_on_loggedin]" value="true" %s />', esc_attr($option_key),
                    isset($otto_disable_on_loggedin) && $otto_disable_on_loggedin == 'true' ? 'checked' : ''
                );
                echo '<span class="description"> This disables '.esc_html($whitelabel_otto_name).' when logged in to allow editing original page contents</span>';
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        # check box to disable OTTO frontend toolbar
        add_settings_field(
            'otto_disable_preview_button',
            'Disable ' . $whitelabel_otto_name . ' Frontend Toolbar',
            function() use ($whitelabel_otto_name, $option_key) {
                $otto_disable_toolbar = Metasync::get_option('general')['otto_disable_preview_button'] ?? false;
                printf(
                    '<input type="checkbox" id="otto_disable_preview_button" name="%s[general][otto_disable_preview_button]" value="true" %s />', esc_attr($option_key),
                    filter_var($otto_disable_toolbar, FILTER_VALIDATE_BOOLEAN) ? 'checked' : ''
                );
                printf('<span class="description"> Hide the entire frontend toolbar (status indicator, preview button, and debug button) on the frontend. %s functionality will still work, but the toolbar controls will be hidden.</span>', esc_html($whitelabel_otto_name));
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        # Global SEO title & description priority.
        #
        # Unchecked (the default) is the behaviour every site already runs: a
        # value the customer typed in the sidebar outranks OTTO's suggestion.
        # Checked hands precedence to OTTO, which is what makes a successful
        # OTTO deployment visible on a page that also holds a custom value.
        #
        # This only re-orders what RENDERS. Nothing is written to or deleted
        # from the stored post meta, so unchecking it restores the custom value
        # untouched. Applies to the SEO title, meta description, focus keyword
        # and the Open Graph / Twitter title and description. Social images
        # are not included.
        add_settings_field(
            'seo_priority',
            'SEO Meta Priority',
            function() use ($whitelabel_otto_name, $option_key) {
                $seo_priority = Metasync::get_option('general')['seo_priority'] ?? '';
                $checked = $seo_priority === Metasync_Seo_Precedence::PRIORITY_OTTO ? 'checked' : '';
                $name    = $option_key . '[general][seo_priority]';

                echo '<div class="metasync-seo-priority-control">';
                printf(
                    '<label for="seo_priority"><input type="checkbox" id="seo_priority" name="%s" value="otto" %s /> <strong>Prioritize approved %s values</strong></label>',
                    esc_attr($name),
                    esc_attr($checked),
                    esc_html($whitelabel_otto_name)
                );
                printf(
                    '<p class="description" id="seo_priority_description"><strong>Off:</strong> Your custom SEO title, description, focus keyword and social (Open Graph / Twitter) title and description — the values you edit on the post/page edit screen — appear first; %1$s fills in only where you have no value.<br><strong>On:</strong> Approved %1$s values appear first; your custom values remain the fallback.<br><span class="metasync-seo-priority-note">Your saved values are never deleted or overwritten.</span></p>',
                    esc_html($whitelabel_otto_name)
                );
                echo '</div>';
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        # ───────────────────────────────────────────────────────────────
        # Plugin-compatibility toggles live on the dedicated Compatibility
        # page (admin.php?page=<slug>-compatibility), not the General tab.
        # Each toggle is registered only while its related plugin is active,
        # so the page never offers a control for a plugin that is not
        # present. The stored value survives while the field is hidden —
        # the save loop is isset-guarded and keeps absent keys.
        # ───────────────────────────────────────────────────────────────
        $compat_page_slug = $page_slug . '_compatibility';

        add_settings_section(
            'metasync_compat_toggles',
            '',
            function() {},
            $compat_page_slug
        );

        # WP Rocket compatibility toggle.
        # Only registered when WP Rocket is actually present.
        # WP Rocket defines WP_ROCKET_VERSION; a WP_Rocket class only exists in
        # some builds, so check both.
        if (defined('WP_ROCKET_VERSION') || class_exists('WP_Rocket')) {
            add_settings_field(
                'otto_wp_rocket_compat',
                'WP Rocket Compatibility',
                function() use ($whitelabel_otto_name, $option_key) {
                    $value = Metasync::get_option('general')['otto_wp_rocket_compat'] ?? 'auto';

                    echo '<select id="otto_wp_rocket_compat" name="' . esc_attr($option_key) . '[general][otto_wp_rocket_compat]">';
                    echo '<option value="auto"' . selected($value, 'auto', false) . '>Auto (Recommended)</option>';
                    echo '<option value="buffer"' . selected($value, 'buffer', false) . '>Buffer Mode (Faster)</option>';
                    echo '<option value="http"' . selected($value, 'http', false) . '>HTTP Mode (Safer)</option>';
                    echo '<option value="disable_otto"' . selected($value, 'disable_otto', false) . '>Disable ' . esc_html($whitelabel_otto_name) . ' when WP Rocket is active</option>';
                    echo '</select>';

                    echo '<p class="description" style="color: #0073aa; margin-top: 8px;">✓ WP Rocket detected - compatibility mode active</p>';

                    echo '<p class="description" style="margin-top: 8px;">';
                    echo '<strong>Auto (Recommended):</strong> Allows both ' . esc_html($whitelabel_otto_name) . ' and WP Rocket to work together. Does not set DONOTCACHEPAGE unless required (Brizy pages, SG Optimizer conflicts).<br>';
                    echo '<strong>Buffer Mode:</strong> Forces output buffering method. Fastest but may conflict with some configurations.<br>';
                    echo '<strong>HTTP Mode:</strong> Forces internal HTTP fetch method. Slower but more compatible.<br>';
                    echo '<strong>Disable ' . esc_html($whitelabel_otto_name) . ':</strong> Completely disables ' . esc_html($whitelabel_otto_name) . ' when WP Rocket is detected. Use if issues persist.';
                    echo '</p>';
                },
                $compat_page_slug,
                'metasync_compat_toggles'
            );
        }

        # SiteGround Optimizer compatibility toggle.
        # Only registered when SiteGround Optimizer is actually present.
        if (defined('SiteGround_Optimizer\VERSION') || class_exists('SiteGround_Optimizer\Parser\Parser')) {
            add_settings_field(
                'otto_sg_optimizer_compat',
                'SiteGround Optimizer Compatibility',
                function() use ($option_key) {
                    $value = Metasync::get_option('general')['otto_sg_optimizer_compat'] ?? 'auto';

                    echo '<select id="otto_sg_optimizer_compat" name="' . esc_attr($option_key) . '[general][otto_sg_optimizer_compat]">';
                    echo '<option value="auto"' . selected($value, 'auto', false) . '>Auto (Recommended)</option>';
                    echo '<option value="buffer"' . selected($value, 'buffer', false) . '>Buffer Mode (Faster)</option>';
                    echo '</select>';

                    echo '<p class="description" style="color: #0073aa; margin-top: 8px;">✓ SiteGround Optimizer detected - compatibility mode active</p>';

                    echo '<p class="description" style="margin-top: 8px;">';
                    echo '<strong>Auto (Recommended):</strong> Uses the internal HTTP fetch method with SG Optimizer, protecting themes that defer inline CSS to the footer (e.g. Divi).<br>';
                    echo '<strong>Buffer Mode (Faster):</strong> Renders in-process with no internal page fetch, roughly halving uncached render time. Best when pages can never be host-cached anyway (e.g. a plugin starts a PHP session on every request — though ' . esc_html(Metasync::get_effective_plugin_name()) . ' already removes that automatically for BookingPress). May conflict with Divi-style themes.';
                    echo '</p>';
                },
                $compat_page_slug,
                'metasync_compat_toggles'
            );
        }

        # The Buffer Compatibility Limit (otto_max_buffer_level) lives with
        # the other execution settings on the Advanced page (see
        # Metasync_Settings_Fields::render_execution_settings_section and
        # ajax_save_execution_settings), not on this compatibility page: it is
        # an execution parameter any stack can need, not a per-plugin toggle.

        # BookingPress front-end session compatibility toggle.
        # Only registered when BookingPress is actually present on the site:
        # the shim no-ops without it, so the field would be noise for every
        # other install.
        if (class_exists('bookingpress_spam_protection')) {
            add_settings_field(
                'bookingpress_session_compat',
                'BookingPress Session Compatibility',
                function() use ($option_key) {
                    $value = Metasync::get_option('general')['bookingpress_session_compat'] ?? 'auto';

                    echo '<select id="bookingpress_session_compat" name="' . esc_attr($option_key) . '[general][bookingpress_session_compat]">';
                    echo '<option value="auto"' . selected($value, 'auto', false) . '>Auto (Recommended)</option>';
                    echo '<option value="off"' . selected($value, 'off', false) . '>Disabled</option>';
                    echo '</select>';

                    echo '<p class="description" style="color: #0073aa; margin-top: 8px;">✓ BookingPress detected - its front-end session start is removed so pages can be host-cached</p>';

                    echo '<p class="description" style="margin-top: 8px;">';
                    echo 'BookingPress starts a PHP session on every public page, which makes hosts (e.g. SiteGround) skip their page cache for the whole site. Its booking forms run through admin-ajax and manage their own sessions there, so the page session is not needed. Visitors with an active BookingPress cart keep the session until their cart cookie clears.<br>';
                    echo '<strong>Auto (Recommended):</strong> Removes the unnecessary session start on public pages so page caching can work.<br>';
                    echo '<strong>Disabled:</strong> Leaves BookingPress exactly as installed (no page caching while it stays active).';
                    echo '</p>';
                },
                $compat_page_slug,
                'metasync_compat_toggles'
            );
        }

        /**
         * BOT DETECTION SETTINGS FOR OTTO
         * @since 1.0.0
         */

        # Checkbox to disable OTTO for bot traffic
        add_settings_field(
            'otto_disable_for_bots',
            'Disable ' . $whitelabel_otto_name . ' for Bot Traffic',
            function() use ($whitelabel_otto_name, $option_key) {
                $otto_disable_for_bots = Metasync::get_option('general')['otto_disable_for_bots'] ?? false;
                printf(
                    '<input type="checkbox" id="otto_disable_for_bots" name="%s[general][otto_disable_for_bots]" value="true" %s />', esc_attr($option_key),
                    filter_var($otto_disable_for_bots, FILTER_VALIDATE_BOOLEAN) ? 'checked' : ''
                );
                printf('<span class="description"> Skip %s processing for detected bots (search engines, crawlers, SEO tools) to reduce unnecessary API calls. View bot statistics in the Bot Statistics page under the SEO dropdown.</span>', esc_html($whitelabel_otto_name));
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        # Textarea for bot whitelist
        add_settings_field(
            'otto_bot_whitelist',
            'Bot Whitelist',
            function() use ($whitelabel_otto_name, $option_key) {
                $otto_bot_whitelist = Metasync::get_option('general')['otto_bot_whitelist'] ?? '';
                printf(
                    '<textarea id="otto_bot_whitelist" name="%s[general][otto_bot_whitelist]" rows="5" cols="50" style="width: 100%%; max-width: 500px; font-family: monospace;">%s</textarea>', esc_attr($option_key),
                    esc_textarea($otto_bot_whitelist)
                );
                echo '<p class="description">';
                echo 'Enter bot names or user-agent patterns (one per line) that should <strong>always</strong> be processed by ' . esc_html($whitelabel_otto_name) . ', even when "Disable for Bots" is enabled.<br>';
                echo '<strong>Example:</strong><br>';
                echo 'Googlebot<br>';
                echo 'Bingbot';
                echo '</p>';
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        # Textarea for bot blacklist
        add_settings_field(
            'otto_bot_blacklist',
            'Bot Blacklist',
            function() use ($whitelabel_otto_name, $option_key) {
                $otto_bot_blacklist = Metasync::get_option('general')['otto_bot_blacklist'] ?? '';
                printf(
                    '<textarea id="otto_bot_blacklist" name="%s[general][otto_bot_blacklist]" rows="5" cols="50" style="width: 100%%; max-width: 500px; font-family: monospace;">%s</textarea>', esc_attr($option_key),
                    esc_textarea($otto_bot_blacklist)
                );
                echo '<p class="description">';
                echo 'Enter bot names or user-agent patterns (one per line) that should <strong>always</strong> be blocked from ' . esc_html($whitelabel_otto_name) . ' processing, regardless of other settings.<br>';
                echo '<strong>Example:</strong><br>';
                echo 'BadBot<br>';
                echo 'MaliciousCrawler';
                echo '</p>';
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );


        # Link button to Bot Statistics page
        add_settings_field(
            'otto_bot_statistics_link',
            'Bot Detection Statistics',
            function() use ($page_slug) {
                printf(
                    '<a href="%s" class="button button-secondary"><span class="dashicons dashicons-chart-bar" style="margin-top:3px;font-size:15px;width:15px;height:15px;"></span> View Bot Statistics</a>',
                    esc_url(admin_url('admin.php?page=' . $page_slug . '-bot-statistics'))
                );
                echo '<p class="description">View detailed bot detection statistics, breakdown by bot type, and unique bot entries with hit counts.</p>';
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        # END BOT DETECTION SETTINGS

        add_settings_field(
            'periodic_clear_ottopage_cache',
            'Clear Page Cache',
            function() use ($option_key) {
                $periodic_clear_ottopage_cache = Metasync::get_option('general')['periodic_clear_ottopage_cache'] ?? 'default';
                echo '<select style = "width : 250px" name="' . esc_attr($option_key) . '[general][periodic_clear_ottopage_cache]" id="heading_style">';
                echo '<option value="24" '. selected($periodic_clear_ottopage_cache, '24', false) . '>Clear Daily</option>';
                echo '<option value="36" '. selected($periodic_clear_ottopage_cache, '36', false) . '>Clear Every 2 days</option>';
                echo '<option value="40" '. selected($periodic_clear_ottopage_cache, '40', false) . '>Clear Weekly</option>';
                echo '<option value="0"'.selected($periodic_clear_ottopage_cache, '0', false).'>Clear Monthly (Default)</option>';
                echo '</select>';

                # get last cleared timestamp
                $timestamp = get_option('metasync_refresh_all_caches')['pages'] ?? false;
                
                if($timestamp > 0){
                    echo '<p class="descriptionValue">last Cleared : '.esc_html(gmdate('y-m-d H:i:s', $timestamp)).'</p>';
                }

            },
            $page_slug . '_otto_cache',
            $SECTION_METASYNC
        );

        add_settings_field(
            'periodic_clear_ottopost_cache',
            'Clear Post Cache',
            function() use ($option_key) {
                $periodic_clear_ottopost_cache = Metasync::get_option('general')['periodic_clear_ottopost_cache'] ?? 'default';
                echo '<select style = "width : 250px" name="' . esc_attr($option_key) . '[general][periodic_clear_ottopost_cache]" id="heading_style">';
                echo '<option value="24" '. selected($periodic_clear_ottopost_cache, '24', false) . '>Clear Daily</option>';
                echo '<option value="36" '. selected($periodic_clear_ottopost_cache, '36', false) . '>Clear Every 2 days</option>';
                echo '<option value="40" '. selected($periodic_clear_ottopost_cache, '40', false) . '>Clear Weekly</option>';
                echo '<option value="0"'.selected($periodic_clear_ottopost_cache, '0', false).'>Clear Monthly (Default)</option>';
                echo '</select>';

                # get last cleared timestamp
                $timestamp = get_option('metasync_refresh_all_caches')['posts'] ?? false;
                
                if($timestamp > 0){
                    echo '<p class="descriptionValue">last Cleared : '.esc_html(gmdate('y-m-d H:i:s', $timestamp)).'</p>';
                }
            },
            $page_slug . '_otto_cache',
            $SECTION_METASYNC
        );

        add_settings_field(
            'periodic_clear_otto_cache',
            'Clear all cache',
            function() use ($option_key) {
                $periodic_clear_otto_cache = Metasync::get_option('general')['periodic_clear_otto_cache'] ?? 'default';
                echo '<select style = "width : 250px" name="' . esc_attr($option_key) . '[general][periodic_clear_otto_cache]" id="heading_style">';
                echo '<option value="24" '. selected($periodic_clear_otto_cache, '24', false) . '>Clear Daily</option>';
                echo '<option value="36" '. selected($periodic_clear_otto_cache, '36', false) . '>Clear Every 2 days</option>';
                echo '<option value="40" '. selected($periodic_clear_otto_cache, '40', false) . '>Clear Weekly</option>';
                echo '<option value="0"'.selected($periodic_clear_otto_cache, '0', false).'>Clear Monthly (Default)</option>';
                echo '</select>';

                # get last cleared timestamp
                $timestamp = get_option('metasync_refresh_all_caches')['general'] ?? false;
                
                if($timestamp > 0){
                    echo '<p class="descriptionValue">last Cleared : '.esc_html(gmdate('y-m-d H:i:s', $timestamp)).'</p>';
                }

            },
            $page_slug . '_otto_cache',
            $SECTION_METASYNC
        );

        # END SERVER SIDE RENDERING SETTINGS

        // Meta Box Visibility Controls
        add_settings_field(
            'disable_common_robots_metabox',
            'Disable Common Robots Meta Box',
            function() use ($option_key) {
                $disabled = Metasync::get_option('general')['disable_common_robots_metabox'] ?? false;
                printf(
                    '<input type="checkbox" id="disable_common_robots_metabox" name="%s[general][disable_common_robots_metabox]" value="1" %s />', esc_attr($option_key),
                    $disabled ? 'checked' : ''
                );
                printf('<span class="description"> Hide the Common Robots meta box and stop %1$s emitting index/follow robots directives on the front end. While disabled, %1$s does not manage or override this data — another SEO plugin, or none, is free to handle it. Saved values are kept.</span>', esc_html(Metasync::get_effective_plugin_name()));
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        add_settings_field(
            'disable_advance_robots_metabox',
            'Disable Advance Robots Meta Box',
            function() use ($option_key) {
                $disabled = Metasync::get_option('general')['disable_advance_robots_metabox'] ?? false;
                printf(
                    '<input type="checkbox" id="disable_advance_robots_metabox" name="%s[general][disable_advance_robots_metabox]" value="1" %s />', esc_attr($option_key),
                    $disabled ? 'checked' : ''
                );
                printf('<span class="description"> Hide the Advance Robots meta box and stop %1$s emitting max-snippet, max-image-preview and max-video-preview directives. While disabled, %1$s does not manage or override this data — another SEO plugin, or none, is free to handle it. Saved values are kept.</span>', esc_html(Metasync::get_effective_plugin_name()));
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        add_settings_field(
            'disable_redirection_metabox',
            'Disable Redirection Meta Box',
            function() use ($option_key) {
                $disabled = Metasync::get_option('general')['disable_redirection_metabox'] ?? false;
                printf(
                    '<input type="checkbox" id="disable_redirection_metabox" name="%s[general][disable_redirection_metabox]" value="1" %s />', esc_attr($option_key),
                    $disabled ? 'checked' : ''
                );
                echo '<span class="description"> Hide the Redirection meta box and stop redirects created by it from running. Rules added on the Redirections screen are unaffected. Saved redirects are kept.</span>';
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        add_settings_field(
            'disable_canonical_metabox',
            'Disable Canonical Meta Box',
            function() use ($option_key) {
                $disabled = Metasync::get_option('general')['disable_canonical_metabox'] ?? false;
                printf(
                    '<input type="checkbox" id="disable_canonical_metabox" name="%s[general][disable_canonical_metabox]" value="1" %s />', esc_attr($option_key),
                    $disabled ? 'checked' : ''
                );
                printf('<span class="description"> Hide the Canonical meta box and stop %1$s emitting or overriding the canonical URL. While disabled, %1$s does not manage or override this data — another SEO plugin, or none, is free to handle it. Saved values are kept.</span>', esc_html(Metasync::get_effective_plugin_name()));
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        add_settings_field(
            'disable_social_opengraph_metabox',
            'Disable Social Media & Open Graph Meta Box',
            function() use ($option_key) {
                $disabled = Metasync::get_option('general')['disable_social_opengraph_metabox'] ?? false;
                printf(
                    '<input type="checkbox" id="disable_social_opengraph_metabox" name="%s[general][disable_social_opengraph_metabox]" value="1" %s />', esc_attr($option_key),
                    $disabled ? 'checked' : ''
                );
                printf('<span class="description"> Hide the Social Media &amp; Open Graph meta box and stop %1$s emitting Open Graph and Twitter tags. While disabled, %1$s does not manage or override this data — another SEO plugin, or none, is free to handle it. Saved values are kept.</span>', esc_html(Metasync::get_effective_plugin_name()));
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        add_settings_field(
            'disable_schema_markup_metabox',
            'Disable Schema Markup Meta Box',
            function() use ($option_key) {
                $disabled = Metasync::get_option('general')['disable_schema_markup_metabox'] ?? false;
                printf(
                    '<input type="checkbox" id="disable_schema_markup_metabox" name="%s[general][disable_schema_markup_metabox]" value="1" %s />', esc_attr($option_key),
                    $disabled ? 'checked' : ''
                );
                printf('<span class="description"> Hide the Schema Markup meta box and stop %1$s emitting any JSON-LD, including site-wide Local SEO markup. While disabled, %1$s does not manage or override this data — another SEO plugin, or none, is free to handle it. Saved values are kept.</span>', esc_html(Metasync::get_effective_plugin_name()));
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        add_settings_field(
            'disable_language_alternates_metabox',
            'Disable Language Alternates Meta Box',
            function() use ($option_key) {
                $disabled = Metasync::get_option('general')['disable_language_alternates_metabox'] ?? false;
                printf(
                    '<input type="checkbox" id="disable_language_alternates_metabox" name="%s[general][disable_language_alternates_metabox]" value="1" %s />', esc_attr($option_key),
                    $disabled ? 'checked' : ''
                );
                printf('<span class="description"> Hide the Language Alternates (hreflang) panel in the block editor and stop %1$s emitting any %2$slink rel=&quot;alternate&quot; hreflang%3$s tags on the front end, including the auto-detected WPML entries. While disabled, %1$s does not manage or override this data — another SEO plugin, or WPML itself, is free to handle it. Saved values are kept and restored if you re-enable this.</span>', esc_html(Metasync::get_effective_plugin_name()), '&lt;', '&gt;');
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        add_settings_field(
            'disable_seo_metabox',
            'Disable SEO Meta Box',
            function() use ($option_key) {
                $disabled = Metasync::get_option('general')['disable_seo_metabox'] ?? false;
                printf(
                    '<input type="checkbox" id="disable_seo_metabox" name="%s[general][disable_seo_metabox]" value="1" %s />', esc_attr($option_key),
                    $disabled ? 'checked' : ''
                );
                echo '<span class="description"> Hide the SEO Title & Meta Description meta box on post/page edit screens</span>';
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        add_settings_field(
            'open_external_links',
            'Open External Links in New Tab/Window',
            function() use ($option_key) {
                $enabled = Metasync::get_option('general')['open_external_links'] ?? false;
                printf(
                    '<input type="checkbox" id="open_external_links" name="%s[general][open_external_links]" value="1" %s />', esc_attr($option_key),
                    $enabled ? 'checked' : ''
                );
                printf('<span class="description"> Automatically add <code>target="_blank"</code> attribute to external links appearing in your posts, pages, and other post types when rendered by %s. The attribute is applied when the url is displayed.</span>', esc_html(Metasync::get_whitelabel_otto_name()));
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        add_settings_field(
            'permalink_structure',
            'The Permalink setting of website',
            function() {
                
                $current_permalink_structure = get_option('permalink_structure');
                $current_rewrite_rules = get_option('rewrite_rules');
                // Check if the current permalink structure is set to "Plain"
                if (($current_permalink_structure == '/%post_id%/' || $current_permalink_structure == '') && $current_rewrite_rules == '') {
                    echo '<span class="description" style="color:#ff0000;opacity:1;">To ensure compatibility, Please Update your Permalink structure to any option other than "plain. For any Inquiries contact support <a href="' . esc_url(get_admin_url() . 'options-permalink.php') . '">Check Setting</a> </span>';
                } else {
                    echo '<span class="description" style="color:#008000;opacity:1;">Permalink is Okay </span>';
                }
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        # Add Hide Dashboard Framework setting
        add_settings_field(
            'hide_dashboard_framework',
            'Hide Dashboard',
            function() use ($option_key) {
                $hide_dashboard = Metasync::get_option('general')['hide_dashboard_framework'] ?? '';
                printf(
                    '<input type="checkbox" id="hide_dashboard_framework" name="%s[general][hide_dashboard_framework]" value="true" %s />', esc_attr($option_key),
                    isset($hide_dashboard) && $hide_dashboard == 'true' ? 'checked' : ''
                );
                printf('<span class="description"> Hide the %s dashboard</span>', esc_html(Metasync_Settings_Registration::instance()->get_effective_menu_title()));
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        // REMOVED (CVE-2025-14386): disable_single_signup_login setting was removed

        # Adding the "Show Admin Bar Status" setting
        add_settings_field(
            'show_admin_bar_status',
            'Show ' . $this->get_effective_menu_title() . ' Status in Admin Bar',
            function() use ($option_key) {
                $show_admin_bar = Metasync::get_option('general')['show_admin_bar_status'] ?? true;
                printf(
                    '<input type="checkbox" id="show_admin_bar_status" name="%s[general][show_admin_bar_status]" value="true" %s />', esc_attr($option_key),
                    $show_admin_bar ? 'checked' : ''
                );
                printf('<span class="description">Show the %s status indicator in the WordPress admin bar.</span>', esc_html(Metasync::get_effective_plugin_name()));
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        # Add User Role Sync Setting
        add_settings_field(
            'content_genius_sync_roles',
            'Content Genius User Roles to Sync',
            function() use ($option_key) {
                $selected_roles = Metasync::get_option('general')['content_genius_sync_roles'] ?? array();
                
                # If it's a string (single role from old version), convert to array
                if (!is_array($selected_roles)) {
                    $selected_roles = array($selected_roles);
                }
                
                # Get all WordPress user roles safely
                if (!function_exists('wp_roles')) {
                    require_once(ABSPATH . 'wp-admin/includes/user.php');
                }
                global $wp_roles;
                
                # Safety check for $wp_roles
                if (!isset($wp_roles) || !is_object($wp_roles)) {
                    $wp_roles = new WP_Roles();
                }
                
                $all_roles = $wp_roles->roles;
                
                # Start container
                ?>
                <div class="metasync-role-selector-container">
                    
                    <!-- All Roles Option -->
                    <label class="metasync-role-option-all">
                        <input type="checkbox" 
                               name="<?php echo esc_attr($option_key); ?>[general][content_genius_sync_roles][]" 
                               value="all" 
                               <?php checked(empty($selected_roles) || in_array('all', $selected_roles), true); ?> />
                        <strong>All Roles</strong>
                    </label>
                    
                    <!-- Divider -->
                    <hr class="metasync-role-divider">
                    
                    <?php
                    # Display each role as a checkbox
                    if (!empty($all_roles) && is_array($all_roles)) {
                        foreach ($all_roles as $role_key => $role_details) {
                            # Safety check for role data
                            if (!isset($role_details['name'])) {
                                continue;
                            }

                            # Only list roles that can author content (have the edit_posts capability).
                            # Keep any role already in the saved selection even if it lacks the cap,
                            # so existing configurations are preserved and not silently dropped on re-save.
                            $caps = isset($role_details['capabilities']) ? $role_details['capabilities'] : array();
                            if (empty($caps['edit_posts']) && !in_array($role_key, $selected_roles)) {
                                continue;
                            }

                            $is_checked = in_array($role_key, $selected_roles);
                            $role_name = translate_user_role($role_details['name']);
                            ?>
                            <label class="metasync-role-option">
                                <input type="checkbox" 
                                       name="<?php echo esc_attr($option_key); ?>[general][content_genius_sync_roles][]" 
                                       value="<?php echo esc_attr($role_key); ?>" 
                                       <?php checked($is_checked, true); ?> />
                                <span class="metasync-role-label"><?php echo esc_html($role_name); ?></span>
                            </label>
                            <?php
                        }
                    }
                    ?>
                    
                </div>
                
                <!-- Description -->
                <p class="description" style="margin-top: 10px;">
                    <strong>How it works:</strong>
                    Select which user roles should be synced with Content Genius.
                    If <strong>"All Roles"</strong> is selected or none are selected, all users will be synced.
                    Otherwise, only users with the selected roles will be included in the sync.
                    A role with no users cannot be saved. If a saved role later loses its last user, the user sync pauses instead of sending other users, and the site stays connected.
                </p>
                <?php
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        # Update an existing page or post when a published article's URL matches it
        add_settings_field(
            'cg_update_existing_content',
            'Update Existing Pages When the URL Matches',
            function() use ($option_key) {
                $enabled = self::stored_cg_update_opt_in(Metasync::get_option());
                $can_change = current_user_can('manage_options');
                printf(
                    '<input type="checkbox" id="cg_update_existing_content" name="%s[general][cg_update_existing_content]" value="1" %s %s />',
                    esc_attr($option_key),
                    $enabled ? 'checked' : '',
                    $can_change ? '' : 'disabled'
                );
                if (!$can_change) {
                    echo '<span class="description"> Only a site administrator can change this setting.</span><br />';
                }
                printf(
                    '<span class="description"> If an article published from %1$s has the same URL as a page or post already on this site, update that page or post with the new content. Turn this on if updating an article you already published is being refused. Without it, %1$s can only update pages and posts that the plugin created itself.</span>',
                    esc_html(Metasync::get_effective_plugin_name())
                );
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        # Default Page Builder setting
        add_settings_field(
            'default_page_builder',
            'Default Page Builder',
            function() use ($option_key) {
                require_once plugin_dir_path(dirname(__FILE__)) . 'custom-pages/class-metasync-html-to-builder-converter.php';
                $current = Metasync::get_option('general')['default_page_builder'] ?? '';
                $builders = Metasync_HTML_To_Builder_Converter::get_available_builders();
                $auto_detected = Metasync_HTML_To_Builder_Converter::auto_detect_builder();

                echo '<div class="metasync-page-builder-setting">';
                echo '<select id="default_page_builder" name="' . esc_attr($option_key) . '[general][default_page_builder]" style="min-width: 300px;">';

                foreach ($builders as $key => $builder) {
                    $is_detected = $builder['detected'];
                    $label = $builder['label'];
                    if ($is_detected && $key !== 'gutenberg') {
                        $label .= ' — Detected';
                    } elseif (!$is_detected) {
                        $label .= ' — Not Detected';
                    }
                    if ($key === 'gutenberg' && empty($current)) {
                        $label .= ' — Default';
                    }
                    printf(
                        '<option value="%s" %s%s>%s</option>',
                        esc_attr($key),
                        selected(empty($current) ? 'gutenberg' : $current, $key, false),
                        $is_detected ? '' : ' disabled',
                        esc_html($label)
                    );
                }

                echo '</select>';
                echo '<p class="description" style="margin-top: 6px;">Only theme builders detected on your site can be selected. Undetected builders are shown as disabled.</p>';

                # Show current auto-detection result
                if (!empty($builders[$auto_detected]) && $auto_detected !== 'gutenberg') {
                    printf(
                        '<p class="description" style="margin-top: 8px; color: #0073aa;">🔍 Auto-detected: <strong>%s</strong> is active on this site.</p>',
                        esc_html($builders[$auto_detected]['label'])
                    );
                }

                # Show description for the selected builder
                echo '<div id="metasync-builder-descriptions" style="margin-top: 10px;">';
                foreach ($builders as $key => $builder) {
                    $is_visible = (empty($current) ? 'gutenberg' : $current) === $key;
                    printf(
                        '<p class="description metasync-builder-desc" data-builder="%s" style="%s">%s</p>',
                        esc_attr($key),
                        $is_visible ? '' : 'display:none;',
                        esc_html($builder['description'])
                    );
                }
                echo '</div>';

                # Inline JS to toggle description on select change
                ?>
                <script>
                document.getElementById('default_page_builder')?.addEventListener('change', function() {
                    document.querySelectorAll('.metasync-builder-desc').forEach(function(el) {
                        el.style.display = el.dataset.builder === this.value ? '' : 'none';
                    }.bind(this));
                });
                </script>
                <?php
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        add_settings_field(
            'import_external_data',
            'Import settings and data from SEO Plugins',
            function() {
                printf(
                    '<a href="%s" class="button button-secondary"><span class="dashicons dashicons-download" style="margin-top:3px;font-size:15px;width:15px;height:15px;"></span> Import from SEO Plugins</a>',
                    esc_url(admin_url('admin.php?page=' . Metasync_Admin::$page_slug . '-import-external'))
                );
                echo '<p class="description">Import settings and data from other SEO plugins (Yoast, Rank Math, AIOSEO, etc).</p>';
            },
            $page_slug . '_general',
            $SECTION_METASYNC
        );



        /*
        add field to save color for elementor and assign custom color to the heading
        */
        if(is_admin()){
        add_settings_field(
            'white_label_plugin_name',
            'Plugin Name' . Metasync::get_tooltip_icon_html('wl_plugin_name_tooltip', 'The name shown for this plugin throughout the WordPress admin — menus, page titles, and system messages. Replace it with your own brand name (max 18 characters).'),
           function() use ($option_key) {
            $value = Metasync::get_option('general')['white_label_plugin_name'] ?? '';
            echo '<input type="text" name="' . esc_attr($option_key) . '[general][white_label_plugin_name]" value="' . esc_attr($value) . '" maxlength="18" />';
            echo '<p class="description">This name will be used for general plugin branding (WordPress menus, page titles, and system messages). Maximum 18 characters.</p>';
           },
           $page_slug . '_branding',
                $SECTION_METASYNC
        );

        add_settings_field(
            'whitelabel_otto_name',
                'OTTO Name' . Metasync::get_tooltip_icon_html('wl_otto_name_tooltip', 'The name used wherever OTTO is mentioned in the plugin (e.g. "Enable [Name] Server Side Rendering"). Rename it to match your own product branding.'),
            function() use ($option_key) {
                $value = Metasync::get_option('general')['whitelabel_otto_name'] ?? '';
                echo '<input type="text" name="' . esc_attr($option_key) . '[general][whitelabel_otto_name]" value="' . esc_attr($value) . '" />';
                $example_name = !empty($value) ? $value : 'OTTO';
                printf('<p class="description">This name will be used for OTTO feature references (e.g., "Enable %s Server Side Rendering").</p>', esc_html($example_name));
            },
            $page_slug . '_branding',
            $SECTION_METASYNC
        );

        add_settings_field(
            'whitelabel_logo_light_url',
            'Logo (Light Theme)' . Metasync::get_tooltip_icon_html('wl_logo_light_tooltip', 'Your logo shown in the admin dashboard when it\'s set to light mode. Leave blank to use the default logo.'),
            function() use ($option_key) {
                // Prefill from the EFFECTIVE value (the legacy whitelabel.logo
                // key included) rather than the raw logo_light key: the form
                // must show what the dashboard actually renders, so leaving
                // the field untouched cannot silently drop a logo while
                // clearing it remains a real, persisted clear.
                $value = (string) Metasync::get_whitelabel_logo_light();
                echo '<input type="url" name="' . esc_attr($option_key) . '[whitelabel][logo_light]" value="' . esc_attr($value) . '" size="60" />';
                printf('<p class="description">Displayed when the admin UI is in light mode. Leave blank to use the default %s logo.</p>', esc_html(Metasync::get_effective_plugin_name()));
            },
            $page_slug . '_branding',
            $SECTION_METASYNC
        );

        add_settings_field(
            'whitelabel_logo_dark_url',
            'Logo (Dark Theme)' . Metasync::get_tooltip_icon_html('wl_logo_dark_tooltip', 'Your logo shown in the admin dashboard when it\'s set to dark mode. Leave blank to use the default logo.'),
            function() use ($option_key) {
                // Same effective prefill as the light-theme field above.
                $value = (string) Metasync::get_whitelabel_logo_dark();
                echo '<input type="url" name="' . esc_attr($option_key) . '[whitelabel][logo_dark]" value="' . esc_attr($value) . '" size="60" />';
                printf('<p class="description">Displayed when the admin UI is in dark mode. Leave blank to use the default %s logo.</p>', esc_html(Metasync::get_effective_plugin_name()));
            },
            $page_slug . '_branding',
            $SECTION_METASYNC
        );

                add_settings_field(
            'whitelabel_domain_url',
            'Dashboard URL' . Metasync::get_tooltip_icon_html('wl_dashboard_url_tooltip', 'The web address of your own branded dashboard, shown to clients instead of the Search Atlas dashboard link. This is cosmetic only — it doesn\'t change where your data is actually stored.'),
            function() use ($option_key) {
                $whitelabel_settings = Metasync::get_whitelabel_settings();
                $value = $whitelabel_settings['domain'] ?? '';
                echo '<input type="url" name="' . esc_attr($option_key) . '[whitelabel][domain]" value="' . esc_attr($value) . '" size="60" />';
                echo '<p class="description">Enter your whitelabel dashboard URL (e.g., https://yourdashboard.com). Used for branding purposes.</p>';
           },
           $page_slug . '_branding',
                $SECTION_METASYNC
        );
        add_settings_field(
            'white_label_plugin_description',
            'Plugin Description',
            function() use ($option_key) {
                $value = Metasync::get_option('general')['white_label_plugin_description'] ?? '';   
                echo '<input type="text" name="' . esc_attr($option_key) . '[general][white_label_plugin_description]" value="' . esc_attr($value) . '" />';
               },
            $page_slug . '_branding',
            $SECTION_METASYNC
        );
    
        add_settings_field(
            'white_label_plugin_author',
            'Author',
           function() use ($option_key) {
            $value = Metasync::get_option('general')['white_label_plugin_author'] ?? '';   
            echo '<input type="text" name="' . esc_attr($option_key) . '[general][white_label_plugin_author]" value="' . esc_attr($value) . '" />';
           },
            $page_slug . '_branding',
            $SECTION_METASYNC
        );
            
        add_settings_field(
            'white_label_plugin_author_uri',
            'Author URI',
            function() use ($option_key) {
                $value = Metasync::get_option('general')['white_label_plugin_author_uri'] ?? '';   
               # printf('<input type="text" name="' . esc_attr($option_key) . '[general][white_label_plugin_author_uri]" value="' . esc_attr($value) . '" />');
               # Fixed printf usage
                printf('<input type="text" name="%s" value="%s" />',  esc_attr($option_key . '[general][white_label_plugin_author_uri]'),  esc_attr($value) );
              
            },
            $page_slug . '_branding',
            $SECTION_METASYNC
        );
        add_settings_field(
            'white_label_plugin_uri',
            'Plugin URI',
            function() use ($option_key) {
                $value = Metasync::get_option('general')['white_label_plugin_uri'] ?? ''; // New option for Plugin URI
                echo '<input type="text" name="' . esc_attr($option_key) . '[general][white_label_plugin_uri]" value="' . esc_attr($value) . '" />';
            },
            $page_slug . '_branding',
            $SECTION_METASYNC
        );
            register_setting(Metasync_Admin::option_group,
            Metasync_Admin::option_key,
            array(self::instance(), 'sanitize')
            );  

            // DEPRECATED: Menu Name and Menu Title fields removed
            add_settings_field(
                'white_label_plugin_menu_slug',
                'Menu Slug',
                function() use ($option_key) {
                    $value = Metasync::get_option('general')['white_label_plugin_menu_slug'] ?? '';
                    echo '<input type="text" name="' . esc_attr($option_key) . '[general][white_label_plugin_menu_slug]" value="' . esc_attr($value) . '" placeholder="hip-advanced-seo" />';
                    echo '<p class="description">Short identifier for the plugin\'s admin URL &mdash; lowercase letters, numbers, and dashes only (e.g. <code>hip-advanced-seo</code>). Don\'t paste a full web address.</p>';
                },
                $page_slug . '_branding',
                $SECTION_METASYNC
            );
            add_settings_field(
                'white_label_plugin_menu_icon',
                'Menu Icon',
                function() use ($option_key) {
                    $value = Metasync::get_option('general')['white_label_plugin_menu_icon'] ?? '';   
                    echo '<input type="text" name="' . esc_attr($option_key) . '[general][white_label_plugin_menu_icon]" value="' . esc_attr($value) . '" />';
                },
                $page_slug . '_branding',
                $SECTION_METASYNC
            );
        }
        add_settings_field(
            'enabled_elementor_plugin_css',
            'Choose Elementor Font Style',
            function() use ($option_key) {
                $enabled_elementor_plugin_css = Metasync::get_option('general')['enabled_elementor_plugin_css'] ?? 'default';
                echo '<select name="' . esc_attr($option_key) . '[general][enabled_elementor_plugin_css]" id="heading_style">';
                echo '<option value="default"'.selected($enabled_elementor_plugin_css, 'default', false).'>Default</option>';
                echo '<option value="custom" '. selected($enabled_elementor_plugin_css, 'custom', false) . '>Custom</option>';
                echo '</select>';
            },
            $page_slug . '_branding',
            $SECTION_METASYNC
        );
        add_settings_field(
            'enabled_elementor_plugin_css_color',
            'Choose Elementor Font Color',
            function() use ($option_key) {
                $enabled_elementor_plugin_css_color = Metasync::get_option('general')['enabled_elementor_plugin_css_color'] ?? '#000000';                          
                echo '<input type="color" id="elementor_default_color_metasync" name="' . esc_attr($option_key) . '[general][enabled_elementor_plugin_css_color]" value="'.esc_attr($enabled_elementor_plugin_css_color).'">';
            },
            $page_slug . '_branding',
            $SECTION_METASYNC
        );

        add_settings_field(
            'whitelabel_settings_password',
            'Settings Password' . Metasync::get_tooltip_icon_html('whitelabel_settings_password_tooltip', 'Set a password to lock the plugin\'s white-label and settings tabs so your clients can\'t change your branding. You\'ll also need a recovery email in case you forget it.'),
            function() use ($option_key) {
                // Only a one-way hash of the password exists at rest, so the
                // current value can never be prefilled. This field only
                // renders after the whitelabel password gate has been passed.
                // String-aware so the literal password "0" counts as set.
                $has_password = isset(Metasync::get_whitelabel_settings()['settings_password'])
                    && is_string(Metasync::get_whitelabel_settings()['settings_password'])
                    && Metasync::get_whitelabel_settings()['settings_password'] !== '';
                echo '<input type="password" name="' . esc_attr($option_key) . '[whitelabel][settings_password]" value="" size="30" autocomplete="new-password" placeholder="' . ($has_password ? 'Leave blank to keep the current password' : '') . '" />';
                echo '<p class="description">' . ($has_password ? 'A password is set. Type a new one to change it; leave blank to keep it.' : 'Set a custom password to protect the branding settings section.') . '</p>';
                if ($has_password) {
                    echo '<p class="description"><label><input type="checkbox" name="' . esc_attr($option_key) . '[whitelabel][settings_password_remove]" value="1" /> Remove the settings password (disables the lock)</label></p>';
                }
            },
            $page_slug . '_branding',
            $SECTION_METASYNC
        );

        add_settings_field(
            'whitelabel_recovery_email',
            'Recovery Email' . Metasync::get_tooltip_icon_html('whitelabel_recovery_email_tooltip', 'The email where we\'ll send a reset link if you forget your white-label settings password. Required whenever a password is set.'),
            function() use ($option_key) {
                $whitelabel_settings = Metasync::get_whitelabel_settings();
                $value = $whitelabel_settings['recovery_email'] ?? '';
                $stored_password = $whitelabel_settings['settings_password'] ?? '';
                $has_password = is_string($stored_password) && $stored_password !== '';
                printf('<input type="email" name="%s[whitelabel][recovery_email]" value="%s" size="30" autocomplete="email" %s />', esc_attr($option_key), esc_attr($value), $has_password ? 'required' : '');
                echo '<p class="description">Email address to receive password recovery. <strong>Required when password is set.</strong></p>';
            },
            $page_slug . '_branding',
            $SECTION_METASYNC
        );

        add_settings_field(
            'whitelabel_quick_links',
            'Quick Links',
            function() use ($option_key) {
                $whitelabel_settings = Metasync::get_whitelabel_settings();
                $links = isset($whitelabel_settings['quick_links']) && is_array($whitelabel_settings['quick_links'])
                    ? $whitelabel_settings['quick_links']
                    : [];
                // Ensure at least 5 rows
                while (count($links) < 5) {
                    $links[] = ['label' => '', 'url' => '', 'external' => false];
                }
                echo '<p class="description" style="margin-bottom:8px;">Add up to 5 links to show in the sidebar Quick Links widget. Leave blank to hide the widget when whitelabeling is active.</p>';
                echo '<style>.metasync-quick-links-table.widefat, .metasync-quick-links-table.widefat th, .metasync-quick-links-table.widefat td { background:transparent; border-color:var(--dashboard-border, #374151); }</style>';
                echo '<table class="widefat metasync-quick-links-table" style="max-width:560px;">';
                echo '<thead><tr><th>Label</th><th>URL</th><th>Open in new tab</th></tr></thead><tbody>';
                foreach (array_slice($links, 0, 5) as $i => $link) {
                    $label    = esc_attr($link['label'] ?? '');
                    $url      = esc_attr($link['url'] ?? '');
                    $external = !empty($link['external']);
                    printf(
                        '<tr>
                            <td data-label="Label"><input type="text" name="%s[whitelabel][quick_links][%d][label]" value="%s" placeholder="Link label" style="width:100%%" /></td>
                            <td data-label="URL"><input type="url"  name="%s[whitelabel][quick_links][%d][url]"   value="%s" placeholder="https://…"  style="width:100%%" /></td>
                            <td data-label="Open in new tab" style="text-align:center"><input type="checkbox" name="%s[whitelabel][quick_links][%d][external]" value="1" %s /></td>
                        </tr>',
                        esc_attr($option_key), esc_attr($i), esc_attr($label),
                        esc_attr($option_key), esc_attr($i), esc_attr($url),
                        esc_attr($option_key), esc_attr($i), checked($external, true, false)
                    );
                }
                echo '</tbody></table>';
            },
            $page_slug . '_branding',
            $SECTION_METASYNC
        );

        // ======================================================================
        // Schema Markup Settings — dedicated page (SEO → Schema Markup)
        // ======================================================================
        $schema_page = $page_slug . '_schema-markup';

        add_settings_section(
            'metasync_schema_org',
            'Organization Schema (Site-Wide)',
            function() {
                echo '<p>This Organization schema is injected on every page of your site.</p>';
            },
            $schema_page
        );

        add_settings_field(
            'schema_org_name',
            'Organization Name',
            function() use ($option_key) {
                $schema = Metasync::get_option('schema') ?? [];
                $value = $schema['org_name'] ?? '';
                printf('<input type="text" name="%s[schema][org_name]" value="%s" size="40" placeholder="Your organization name" />', esc_attr($option_key), esc_attr($value));
            },
            $schema_page,
            'metasync_schema_org'
        );

        add_settings_field(
            'schema_org_url',
            'Organization URL',
            function() use ($option_key) {
                $schema = Metasync::get_option('schema') ?? [];
                $value = $schema['org_url'] ?? '';
                printf('<input type="url" name="%s[schema][org_url]" value="%s" size="40" placeholder="https://example.com" />', esc_attr($option_key), esc_attr($value));
            },
            $schema_page,
            'metasync_schema_org'
        );

        add_settings_field(
            'schema_org_logo',
            'Organization Logo URL' . Metasync::get_tooltip_icon_html('schema_org_logo_tooltip', 'A direct link to your logo image. Google uses this in your Organization knowledge panel — use a clear, square-ish image on a plain background, ideally at least 112x112 pixels.'),
            function() use ($option_key) {
                $schema = Metasync::get_option('schema') ?? [];
                $value = $schema['org_logo'] ?? '';
                printf('<input type="url" name="%s[schema][org_logo]" value="%s" size="40" placeholder="https://example.com/logo.png" />', esc_attr($option_key), esc_attr($value));
            },
            $schema_page,
            'metasync_schema_org'
        );

        add_settings_field(
            'schema_org_contact_telephone',
            'Contact Telephone',
            function() use ($option_key) {
                $schema = Metasync::get_option('schema') ?? [];
                $value = $schema['org_contact_telephone'] ?? '';
                printf('<input type="text" name="%s[schema][org_contact_telephone]" value="%s" size="30" placeholder="+1-555-1234" />', esc_attr($option_key), esc_attr($value));
            },
            $schema_page,
            'metasync_schema_org'
        );

        add_settings_field(
            'schema_org_contact_type',
            'Contact Type' . Metasync::get_tooltip_icon_html('schema_org_contact_type_tooltip', 'What this phone number is for, using schema.org wording such as "customer support", "sales", or "technical support". It tells search engines how the number should be labeled.'),
            function() use ($option_key) {
                $schema = Metasync::get_option('schema') ?? [];
                $value = $schema['org_contact_type'] ?? '';
                printf('<input type="text" name="%s[schema][org_contact_type]" value="%s" size="30" placeholder="customer support" />', esc_attr($option_key), esc_attr($value));
            },
            $schema_page,
            'metasync_schema_org'
        );

        add_settings_field(
            'schema_org_same_as',
            'Social Profile URLs' . Metasync::get_tooltip_icon_html('schema_org_same_as_tooltip', 'Links to your official profiles on other sites (Facebook, X/Twitter, LinkedIn, Wikipedia, etc.), one per line. This is the schema.org "sameAs" property — it helps search engines confirm these accounts are really you.'),
            function() use ($option_key) {
                $schema = Metasync::get_option('schema') ?? [];
                $value = $schema['org_same_as'] ?? '';
                printf('<textarea name="%s[schema][org_same_as]" rows="4" cols="50" placeholder="One URL per line&#10;https://facebook.com/...&#10;https://twitter.com/...">%s</textarea>', esc_attr($option_key), esc_textarea($value));
                echo '<p class="description">Enter one social profile URL per line.</p>';
            },
            $schema_page,
            'metasync_schema_org'
        );

        add_settings_section(
            'metasync_schema_website',
            'WebSite Schema (Homepage Only)',
            function() {
                echo '<p>This WebSite schema is injected on the homepage only.</p>';
            },
            $schema_page
        );

        add_settings_field(
            'schema_website_name',
            'WebSite Name',
            function() use ($option_key) {
                $schema = Metasync::get_option('schema') ?? [];
                $value = $schema['website_name'] ?? '';
                printf('<input type="text" name="%s[schema][website_name]" value="%s" size="40" placeholder="Your website name" />', esc_attr($option_key), esc_attr($value));
            },
            $schema_page,
            'metasync_schema_website'
        );

        add_settings_field(
            'schema_website_url',
            'WebSite URL',
            function() use ($option_key) {
                $schema = Metasync::get_option('schema') ?? [];
                $value = $schema['website_url'] ?? '';
                printf('<input type="url" name="%s[schema][website_url]" value="%s" size="40" placeholder="https://example.com" />', esc_attr($option_key), esc_attr($value));
            },
            $schema_page,
            'metasync_schema_website'
        );

        add_settings_field(
            'schema_website_searchbox',
            'Add SearchAction' . Metasync::get_tooltip_icon_html('schema_website_searchbox_tooltip', 'Adds a SearchAction to your homepage WebSite schema describing your site search URL pattern (for example /?s={search_term_string}). It does not change your actual site search.'),
            function() use ($option_key) {
                $schema = Metasync::get_option('schema') ?? [];
                $value = $schema['website_searchbox'] ?? false;
                // Hidden companion: an unchecked box is absent from the POST,
                // so this makes the key always present ('0') and lets the box
                // be unchecked through the layered merge in sanitize().
                printf('<input type="hidden" name="%s[schema][website_searchbox]" value="0" />', esc_attr($option_key));
                printf(
                    '<input type="checkbox" name="%s[schema][website_searchbox]" value="1" %s />', esc_attr($option_key),
                    checked($value, true, false)
                );
                echo '<span class="description">Adds a SearchAction to the WebSite schema.</span>';
            },
            $schema_page,
            'metasync_schema_website'
        );

        add_settings_section(
            'metasync_schema_compat',
            'Compatibility',
            function() {
                echo '<p>Control how ' . esc_html(Metasync::get_effective_plugin_name()) . ' interacts with other plugins that output structured data.</p>';
            },
            $schema_page
        );

        add_settings_field(
            'schema_override_woocommerce',
            'Override WooCommerce Product Schema' . Metasync::get_tooltip_icon_html('schema_override_woocommerce_tooltip', sprintf('By default %s stays out of the way and lets WooCommerce output Product schema, to avoid two copies. Turn this on only if you want %s to replace WooCommerce\'s product structured data with its own.', Metasync::get_effective_plugin_name(), Metasync::get_effective_plugin_name())),
            function() use ($option_key) {
                $schema = Metasync::get_option('schema') ?? [];
                $value = $schema['override_woocommerce_schema'] ?? false;
                // Hidden companion: an unchecked box is absent from the POST,
                // so this makes the key always present ('0') and lets the box
                // be unchecked through the layered merge in sanitize().
                printf('<input type="hidden" name="%s[schema][override_woocommerce_schema]" value="0" />', esc_attr($option_key));
                printf(
                    '<input type="checkbox" name="%s[schema][override_woocommerce_schema]" value="1" %s />', esc_attr($option_key),
                    checked($value, true, false)
                );
                echo '<span class="description">When unchecked (default), ' . esc_html(Metasync::get_effective_plugin_name()) . ' emits no Product schema on WooCommerce product pages. When checked, ' . esc_html(Metasync::get_effective_plugin_name()) . '\'s Product schema replaces WooCommerce\'s instead of adding a second copy.</span>';
            },
            $schema_page,
            'metasync_schema_compat'
        );

        // ----------------------------------------------------------------
        // Site Verification page
        // ----------------------------------------------------------------
        add_settings_section(
            $SECTION_SEARCHENGINE,
            '',
            function() {},
            $page_slug . '_searchengines-verification'
        );

        add_settings_field(
            'google_site_verification',
            'Google Search Console' . Metasync::get_tooltip_icon_html('google_site_verification_tooltip', 'Paste the verification code Google Search Console gave you. This lets Google confirm you own this site — it does not change anything visitors see.'),
            array( Metasync_Settings_Fields::instance(), 'google_site_verification_callback' ),
            $page_slug . '_searchengines-verification',
            $SECTION_SEARCHENGINE
        );

        add_settings_field(
            'bing_site_verification',
            'Bing Webmaster Tools' . Metasync::get_tooltip_icon_html('bing_site_verification_tooltip', 'Paste the verification code Bing Webmaster Tools gave you. This lets Bing confirm you own this site — it does not change anything visitors see.'),
            array( Metasync_Settings_Fields::instance(), 'bing_site_verification_callback' ),
            $page_slug . '_searchengines-verification',
            $SECTION_SEARCHENGINE
        );

        add_settings_field(
            'yandex_site_verification',
            'Yandex Webmaster' . Metasync::get_tooltip_icon_html('yandex_site_verification_tooltip', 'Paste the verification code Yandex Webmaster gave you. This lets Yandex confirm you own this site — it does not change anything visitors see.'),
            array( Metasync_Settings_Fields::instance(), 'yandex_site_verification_callback' ),
            $page_slug . '_searchengines-verification',
            $SECTION_SEARCHENGINE
        );

        add_settings_field(
            'pinterest_site_verification',
            'Pinterest' . Metasync::get_tooltip_icon_html('pinterest_site_verification_tooltip', 'Paste the verification code Pinterest gave you when you claimed your website. This lets Pinterest confirm you own this site — it does not change anything visitors see.'),
            array( Metasync_Settings_Fields::instance(), 'pinterest_site_verification_callback' ),
            $page_slug . '_searchengines-verification',
            $SECTION_SEARCHENGINE
        );

        add_settings_field(
            'baidu_site_verification',
            'Baidu' . Metasync::get_tooltip_icon_html('baidu_site_verification_tooltip', 'Paste the verification code Baidu Webmaster gave you. This lets Baidu confirm you own this site — it does not change anything visitors see.'),
            function() use ($option_key) {
                $value = Metasync::get_option('searchengines')['baidu_site_verification'] ?? '';
                printf( '<input type="text" id="baidu_site_verification" name="%s[searchengines][baidu_site_verification]" value="%s" size="50" />', esc_attr($option_key), esc_attr( $value ) );
            },
            $page_slug . '_searchengines-verification',
            $SECTION_SEARCHENGINE
        );

        add_settings_field(
            'alexa_site_verification',
            'Alexa' . Metasync::get_tooltip_icon_html('alexa_site_verification_tooltip', 'Paste the verification code your Alexa/site directory gave you. This confirms you own this site — it does not change anything visitors see.'),
            function() use ($option_key) {
                $value = Metasync::get_option('searchengines')['alexa_site_verification'] ?? '';
                printf( '<input type="text" id="alexa_site_verification" name="%s[searchengines][alexa_site_verification]" value="%s" size="50" />', esc_attr($option_key), esc_attr( $value ) );
            },
            $page_slug . '_searchengines-verification',
            $SECTION_SEARCHENGINE
        );

        add_settings_field(
            'norton_save_site_verification',
            'Norton Safe Web' . Metasync::get_tooltip_icon_html('norton_site_verification_tooltip', 'Paste the verification code Norton Safe Web gave you. This confirms you own this site — it does not change anything visitors see.'),
            function() use ($option_key) {
                $value = Metasync::get_option('searchengines')['norton_save_site_verification'] ?? '';
                printf( '<input type="text" id="norton_save_site_verification" name="%s[searchengines][norton_save_site_verification]" value="%s" size="50" />', esc_attr($option_key), esc_attr( $value ) );
            },
            $page_slug . '_searchengines-verification',
            $SECTION_SEARCHENGINE
        );

        // ----------------------------------------------------------------
        // Code Snippets page
        // ----------------------------------------------------------------
        add_settings_section(
            $SECTION_CODESNIPPETS,
            '',
            function() {},
            $page_slug . '_code-snippets'
        );

        add_settings_field(
            'header_snippet',
            'Header Code',
            array( Metasync_Settings_Fields::instance(), 'header_snippets_callback' ),
            $page_slug . '_code-snippets',
            $SECTION_CODESNIPPETS
        );

        add_settings_field(
            'footer_snippet',
            'Footer Code',
            array( Metasync_Settings_Fields::instance(), 'footer_snippets_callback' ),
            $page_slug . '_code-snippets',
            $SECTION_CODESNIPPETS
        );

        // ----------------------------------------------------------------
        // Local Business page
        // ----------------------------------------------------------------
        add_settings_section(
            $SECTION_LOCALSEO,
            '',
            function() {},
            $page_slug . '_local-seo'
        );

        $fields_instance = Metasync_Settings_Fields::instance();

        add_settings_field( 'local_seo_person_organization', 'Type' . Metasync::get_tooltip_icon_html('local_seo_type_tooltip', 'Pick whether this site represents a Person or an Organization/business. This sets the schema.org @type search engines use to describe you in results.'),           array( $fields_instance, 'local_seo_person_organization_callback' ), $page_slug . '_local-seo', $SECTION_LOCALSEO );
        add_settings_field( 'local_seo_name',                'Name',           array( $fields_instance, 'local_seo_name_callback' ),                $page_slug . '_local-seo', $SECTION_LOCALSEO );
        add_settings_field( 'local_seo_logo',                'Logo',           array( $fields_instance, 'local_seo_logo_callback' ),                $page_slug . '_local-seo', $SECTION_LOCALSEO );
        add_settings_field( 'local_seo_url',                 'Website URL',    array( $fields_instance, 'local_seo_url_callback' ),                 $page_slug . '_local-seo', $SECTION_LOCALSEO );
        add_settings_field( 'local_seo_email',               'Email',          array( $fields_instance, 'local_seo_email_callback' ),               $page_slug . '_local-seo', $SECTION_LOCALSEO );
        add_settings_field( 'local_seo_phone',               'Phone',          array( $fields_instance, 'local_seo_phone_callback' ),               $page_slug . '_local-seo', $SECTION_LOCALSEO );
        add_settings_field( 'local_seo_address',             'Address',        array( $fields_instance, 'local_seo_address_callback' ),             $page_slug . '_local-seo', $SECTION_LOCALSEO );
        add_settings_field( 'local_seo_business_type',       'Business Type' . Metasync::get_tooltip_icon_html('local_seo_business_type_tooltip', 'The category that best describes your business (for example Restaurant, LawFirm, Store). This maps to a schema.org LocalBusiness type so search engines can classify you correctly.'),  array( $fields_instance, 'local_seo_business_type_callback' ),       $page_slug . '_local-seo', $SECTION_LOCALSEO );
        add_settings_field( 'local_seo_opening_hours',       'Opening Hours' . Metasync::get_tooltip_icon_html('local_seo_opening_hours_tooltip', 'Your business hours, shown in search results and maps. Use the day/time format shown in the field so search engines can read it.'),  array( $fields_instance, 'local_seo_opening_hours_callback' ),       $page_slug . '_local-seo', $SECTION_LOCALSEO );
        add_settings_field( 'local_seo_phone_numbers',       'Phone Numbers',  array( $fields_instance, 'local_seo_phone_numbers_callback' ),       $page_slug . '_local-seo', $SECTION_LOCALSEO );
        add_settings_field( 'local_seo_price_range',         'Price Range' . Metasync::get_tooltip_icon_html('local_seo_price_range_tooltip', 'A rough indication of how expensive your business is, usually shown as $ to $$$$. This appears in your business listing in search results.'),    array( $fields_instance, 'local_seo_price_range_callback' ),         $page_slug . '_local-seo', $SECTION_LOCALSEO );
        add_settings_field( 'local_seo_about_page',          'About Page',     array( $fields_instance, 'local_seo_about_page_callback' ),          $page_slug . '_local-seo', $SECTION_LOCALSEO );
        add_settings_field( 'local_seo_contact_page',        'Contact Page',   array( $fields_instance, 'local_seo_contact_page_callback' ),        $page_slug . '_local-seo', $SECTION_LOCALSEO );
        add_settings_field( 'local_seo_map_key',             'Google Maps Key' . Metasync::get_tooltip_icon_html('local_seo_map_key_tooltip', 'A Google Maps API key from your Google Cloud account. Only needed if you want an embedded map; it lets Google bill and authorize the map requests.'), array( $fields_instance, 'local_seo_map_key_callback' ),            $page_slug . '_local-seo', $SECTION_LOCALSEO );
        add_settings_field( 'local_seo_geo_coordinates',     'Geo Coordinates' . Metasync::get_tooltip_icon_html('local_seo_geo_coordinates_tooltip', 'The exact latitude and longitude of your business. This helps search engines and maps pin your location precisely, especially when your street address is ambiguous.'), array( $fields_instance, 'local_seo_geo_coordinates_callback' ),    $page_slug . '_local-seo', $SECTION_LOCALSEO );

        // ----------------------------------------------------------------
        // Breadcrumbs page — intentionally registers no Settings API fields.
        // The dedicated Breadcrumbs admin page renders the richer controls
        // directly via Metasync_Settings_Fields::render_breadcrumbs_section()
        // and writes the same metasync_options[breadcrumbs] keys.
        // ----------------------------------------------------------------

        # Open Graph / Article meta toggles — surface each new tag family as its
        # own opt-out checkbox on the main Settings page (Open Graph accordion).
        add_settings_field(
            'og_image_dimensions',
            'OG Image Dimensions',
            array(Metasync_Settings_Fields::instance(), 'og_image_dimensions_callback'),
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        add_settings_field(
            'article_timestamps',
            'Article Timestamps',
            array(Metasync_Settings_Fields::instance(), 'article_timestamps_callback'),
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        add_settings_field(
            'article_author',
            'Article Author',
            array(Metasync_Settings_Fields::instance(), 'article_author_callback'),
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        add_settings_field(
            'article_section',
            'Article Section',
            array(Metasync_Settings_Fields::instance(), 'article_section_callback'),
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        add_settings_field(
            'article_tags',
            'Article Tags',
            array(Metasync_Settings_Fields::instance(), 'article_tags_callback'),
            $page_slug . '_general',
            $SECTION_METASYNC
        );

        add_settings_field(
            'twitter_image_alt',
            'Twitter Image Alt',
            array(Metasync_Settings_Fields::instance(), 'twitter_image_alt_callback'),
            $page_slug . '_general',
            $SECTION_METASYNC
        );

    }

    /**
     * Coerce a loosely-typed option value into an array.
     *
     * The value arrives untyped (a crafted or partial submission may send a
     * scalar for an option stored as an array), so the check lives behind an
     * untyped parameter instead of an inline is_array() guard on a value the
     * docblock already narrows.
     *
     * @param mixed $value Raw option value.
     * @return array The value as an array, or an empty array.
     */
    private static function coerce_to_array($value)
    {
        return is_array($value) ? $value : array();
    }

    /**
     * Whether a value is a non-empty string ("string-aware" so a stored
     * literal "0" still counts as content).
     *
     * @param mixed $value
     * @return bool
     */
    private static function value_is_nonempty_string($value)
    {
        return is_string($value) && $value !== '';
    }

    /**
     * Strict canonical Local Business opening-hours range: 24-hour HH:MM-HH:MM.
     *
     * Hours 00-23 (24:00 is accepted as a closing time only), minutes 00-59.
     * The front-end schema output (Metasync_Seo_Output::local_business_add_hours)
     * applies the same pattern, so a value accepted here is treated as canonical
     * by the output; a 24:00 close is emitted as Google's 23:59 end-of-day form.
     */
    const OPENING_HOURS_PATTERN = '/^(?:[01]\d|2[0-3]):[0-5]\d-(?:(?:[01]\d|2[0-3]):[0-5]\d|24:00)$/D';

    /**
     * Whether an opening-hours time is in the canonical HH:MM-HH:MM format.
     *
     * @param mixed $time Stored or submitted time value.
     * @return bool
     */
    public static function is_valid_opening_hours($time)
    {
        return is_string($time) && preg_match(self::OPENING_HOURS_PATTERN, $time) === 1;
    }

    /**
     * Normalize a Local Business opening-hours time to HH:MM-HH:MM.
     *
     * A value that is already canonical is returned byte-for-byte. Common,
     * unambiguous formats are converted, e.g.:
     *   "9am-5pm", "9 AM - 5 PM", "9:30am to 5:15pm" -> "09:00-17:00" style
     *   "09.00-17.00", "9:00 - 17:00", "9.00–17.00"  -> "09:00-17:00"
     * Anything else — notably ambiguous shapes such as "9-5" (no minutes and no
     * am/pm) or "9-5pm" (meridiem on one side only) — is returned trimmed but
     * otherwise unchanged, so the caller can flag it without losing the input.
     *
     * @param mixed $time Raw (already text-sanitized) time value.
     * @return string The canonical value, or the trimmed original when it
     *                cannot be normalized unambiguously.
     */
    public static function normalize_opening_hours($time)
    {
        $time = is_scalar($time) ? (string) $time : '';
        if (self::is_valid_opening_hours($time)) {
            return $time;
        }

        $trimmed = trim($time);
        if ($trimmed === '' || self::is_valid_opening_hours($trimmed)) {
            return $trimmed;
        }

        // No real opening-hours value is anywhere near this long. Bailing
        // early keeps the regexes below trivially linear even for hostile
        // input, instead of relying on the whitespace-collapse ordering.
        if (strlen($trimmed) > 64) {
            return $trimmed;
        }

        $value = strtolower((string) preg_replace('/\s+/u', ' ', $trimmed));
        // Unicode dashes (en/em dash, minus) and "to" all mean a range separator.
        $value = (string) preg_replace('/\s*(?:\x{2010}|\x{2011}|\x{2012}|\x{2013}|\x{2014}|\x{2212}|-|\bto\b)\s*/u', '-', $value);
        // "a.m." / "p.m." -> "am" / "pm".
        $value = (string) preg_replace('/(?<![a-z])([ap])\.?\s?m\b\.?/', '$1m', $value);

        $parts = explode('-', $value);
        if (count($parts) !== 2) {
            return $trimmed;
        }

        $start = self::parse_opening_hours_time($parts[0]);
        $end   = self::parse_opening_hours_time($parts[1]);
        if ($start === null || $end === null) {
            return $trimmed;
        }

        // Mixed notation ("9-5pm", "9am-17:00") is ambiguous: leave it alone.
        if (($start['meridiem'] === null) !== ($end['meridiem'] === null)) {
            return $trimmed;
        }
        // Bare 24-hour values need minutes: "9-5" could mean 09:00-17:00.
        if ($start['meridiem'] === null && (!$start['has_minutes'] || !$end['has_minutes'])) {
            return $trimmed;
        }

        $candidate = self::format_opening_hours_time($start) . '-' . self::format_opening_hours_time($end);

        return self::is_valid_opening_hours($candidate) ? $candidate : $trimmed;
    }

    /**
     * Parse one side of an opening-hours range ("9", "9am", "09.00", "5:30 pm").
     *
     * @param string $part
     * @return array{hour:int, minute:int, meridiem:?string, has_minutes:bool}|null
     */
    private static function parse_opening_hours_time($part)
    {
        if (!preg_match('/^(\d{1,2})(?:[:.](\d{2}))?\s?(am|pm)?$/', trim($part), $m)) {
            return null;
        }

        $hour        = (int) $m[1];
        $has_minutes = isset($m[2]) && $m[2] !== '';
        $minute      = $has_minutes ? (int) $m[2] : 0;
        $meridiem    = $m[3] ?? null;

        if ($minute > 59) {
            return null;
        }
        if ($meridiem !== null) {
            if ($hour < 1 || $hour > 12) {
                return null;
            }
            $hour = $hour % 12 + ($meridiem === 'pm' ? 12 : 0);
        } elseif ($hour > 24 || ($hour === 24 && $minute !== 0)) {
            return null;
        }

        return array(
            'hour'        => $hour,
            'minute'      => $minute,
            'meridiem'    => $meridiem,
            'has_minutes' => $has_minutes,
        );
    }

    /**
     * @param array{hour:int, minute:int} $time
     * @return string HH:MM
     */
    private static function format_opening_hours_time(array $time)
    {
        return sprintf('%02d:%02d', $time['hour'], $time['minute']);
    }

    /**
     * Sanitize and normalize the submitted Local Business times[] list.
     *
     * Every row is kept (the days[]/times[] arrays are parallel, so dropping
     * a row would misalign them, and the user must still see what they typed).
     * Recognised formats are rewritten to HH:MM-HH:MM; a non-empty value that
     * remains non-canonical raises ONE non-blocking settings warning per save,
     * so the rest of the option still saves.
     *
     * @param array $times Raw submitted times.
     * @return array Sanitized times, same keys and order.
     */
    public static function local_seo_normalize_opening_hours(array $times)
    {
        $invalid = array();
        foreach ($times as $i => $time) {
            $time      = self::normalize_opening_hours(sanitize_text_field(is_scalar($time) ? (string) $time : ''));
            $times[$i] = $time;
            if ($time !== '' && !self::is_valid_opening_hours($time)) {
                $invalid[] = $time;
            }
        }

        if (!empty($invalid) && function_exists('add_settings_error')) {
            add_settings_error(
                'metasync_messages',
                'metasync_local_seo_invalid_opening_hours',
                sprintf(
                    /* translators: %s: comma-separated list of the invalid opening-hours values */
                    __('Some Local Business opening hours are not in the 24-hour HH:MM-HH:MM format (e.g. 09:00-17:00) and will not appear in the schema markup: %s. The other settings were saved.', 'metasync'),
                    implode(', ', array_map(static function ($v) {
                        return '"' . $v . '"';
                    }, array_unique($invalid)))
                ),
                'warning'
            );
        }

        return $times;
    }

    /**
     * Sanitize posted Quick Links rows (up to 5).
     *
     * Shared by the native options.php sanitizer and the AJAX save handler
     * so clearing a row through the normal JavaScript save persists the
     * clear exactly like a no-JS submit does. Rows without a URL are
     * dropped (a blank row means "removed").
     *
     * @param mixed $posted
     * @return array
     */
    private static function sanitize_quick_links($posted)
    {
        $sanitized_links = array();
        if (!is_array($posted)) {
            return $sanitized_links;
        }
        foreach (array_slice($posted, 0, 5) as $link) {
            $url = (isset($link['url']) && is_string($link['url'])) ? esc_url_raw(trim($link['url'])) : '';
            if ($url === '') {
                continue; // skip blank rows
            }
            $label = isset($link['label']) && is_string($link['label']) ? sanitize_text_field($link['label']) : '';
            $sanitized_links[] = array(
                'label'    => $label,
                'url'      => $url,
                'external' => !empty($link['external']),
            );
        }
        return $sanitized_links;
    }

    /**
     * Whether a sanitized white-label state still carries branding content.
     *
     * Checks the white-label section AND the general-option branding keys:
     * the REST SSO connect stores a reseller brand purely in general keys
     * (plugin name, author, menu icon, OTTO name) with a whitelabel section
     * that holds nothing but the flag, so ignoring them would let a save
     * turn the presentation flag off under a site that still renders custom
     * branding everywhere.
     *
     * The dashboard colour palette counts as branding content only when it
     * differs from the shipped defaults: the palette card always submits a
     * full set of colour inputs (a colour input cannot be blank), so counting
     * any stored palette would make the flag impossible to clear through the
     * settings UI at all.
     *
     * @param array $whitelabel Sanitized white-label section.
     * @param array $general    Final general section (stored and/or submitted).
     * @return bool
     */
    private static function whitelabel_has_branding_content(array $whitelabel, array $general = array())
    {
        foreach (array('company_name', 'domain', 'logo', 'logo_light', 'logo_dark') as $branding_key) {
            if (self::value_is_nonempty_string($whitelabel[$branding_key] ?? null)) {
                return true;
            }
        }
        if (!empty($whitelabel['quick_links'])) {
            return true;
        }
        if (self::palette_differs_from_defaults($whitelabel['color_palette'] ?? null)) {
            return true;
        }
        if (class_exists('Metasync_Whitelabel_Preservation')) {
            foreach (Metasync_Whitelabel_Preservation::general_whitelabel_keys() as $general_key) {
                if (self::value_is_nonempty_string($general[$general_key] ?? null)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether a sanitized white-label state carries branding other than the
     * hidden company identity. The settings UI intentionally exposes Plugin
     * Name as the only branding-name control; a stale company_name must not
     * prevent a clear-all save from ending the white-label presentation.
     *
     * @param array $whitelabel Sanitized white-label section.
     * @param array $general    Final general section (stored and/or submitted).
     * @return bool
     */
    private static function whitelabel_has_visible_branding_content(array $whitelabel, array $general = array())
    {
        unset($whitelabel['company_name']);

        return self::whitelabel_has_branding_content($whitelabel, $general);
    }

    /**
     * Whether a stored palette holds at least one value that differs from the
     * shipped defaults (the values the Color Palette card pre-fills).
     *
     * Only keys that are present and non-empty are compared: a partial or
     * empty palette (an import or custom client can submit one; the palette
     * card itself always submits every value) simply means the missing
     * variables render their defaults, which is not customization. The
     * comparison is case-insensitive because a stored "#FFFFFF" and the
     * default "#ffffff" render identically.
     *
     * @param mixed $palette
     * @return bool
     */
    private static function palette_differs_from_defaults($palette)
    {
        if (!is_array($palette)) {
            return false;
        }
        if (!class_exists('Metasync_Admin_Pages')) {
            // Defensive only: real requests load the class via the plugin
            // boot; keep the check loadable in isolated unit harnesses.
            $pages_file = dirname(__FILE__) . '/class-metasync-admin-pages.php';
            if (is_readable($pages_file)) {
                require_once $pages_file;
            }
        }
        if (!class_exists('Metasync_Admin_Pages')) {
            // Without the default map, assume a stored palette is custom so
            // the flag can never be dropped while theming is unknown.
            return $palette !== array();
        }
        foreach (Metasync_Admin_Pages::default_color_palette() as $theme => $defaults) {
            $stored = isset($palette[$theme]) && is_array($palette[$theme]) ? $palette[$theme] : array();
            foreach ($defaults as $var_name => $default_value) {
                $stored_value = $stored[$var_name] ?? '';
                if (!is_string($stored_value) || $stored_value === '') {
                    continue;
                }
                if (strtolower($stored_value) !== strtolower((string) $default_value)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Recursively merge sanitized settings over raw and stored layers.
     *
     * Later layers win per-key; associative arrays merge key-by-key so
     * submitted values only replace their own field, while sequential
     * lists (rows of opening hours, phone numbers) replace wholesale
     * so deleted rows stay deleted.
     *
     * @param array $base Stored option layer (lowest precedence).
     * @param array ...$layers Layers to fold in, lowest precedence first
     *                         (raw input, then sanitized values).
     * @return array The merged option array.
     */
    private static function merge_option_layers(array $base, array ...$layers)
    {
        foreach ($layers as $layer) {
            foreach ($layer as $key => $value) {
                if (is_array($value)
                    && isset($base[$key])
                    && is_array($base[$key])
                    && !self::is_sequential_list($value)
                    && !self::clears_a_stored_list($value, $base[$key])
                ) {
                    $base[$key] = self::merge_option_layers($base[$key], $value);
                } else {
                    $base[$key] = $value;
                }
            }
        }
        return $base;
    }

    /**
     * Enforce the read-only contract on general.otto_pixel_uuid.
     *
     * The UUID is owned by trusted Search Atlas flows and explicit disconnect.
     * Any changed value submitted through the settings form is rejected and the
     * stored UUID is preserved verbatim. Programmatic trusted writers bypass
     * this form-submission guard.
     *
     * @param array $merged The layered-merge result about to be saved.
     * @param array $stored The stored option, used as the preserved value.
     * @return array The merged array with the stored otto_pixel_uuid kept.
     */
    private static function protect_otto_pixel_uuid(array $merged, array $stored)
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sanitize callback, the caller already verified the nonce
        if (!isset($_POST['metasync_options']['general'])
            || !is_array($_POST['metasync_options']['general'])
            || !array_key_exists('otto_pixel_uuid', $_POST['metasync_options']['general'])) {
            return $merged;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sanitize callback, the caller already verified the nonce
        $submitted = $_POST['metasync_options']['general']['otto_pixel_uuid'];
        if (is_string($submitted)) {
            $submitted = sanitize_text_field(wp_unslash($submitted));
        }
        $candidate = $merged['general']['otto_pixel_uuid'] ?? null;

        // A trusted flow may have replaced the submitted value after the form
        // was posted; such a value is not user-authored and must survive.
        // The trust inference must NOT rest on the inequality alone: the
        // merged candidate comes from the raw submission layer and can differ
        // from the sanitized $submitted merely because sanitization alters
        // the payload (tags, line breaks, repeated spaces). A mismatch on
        // its own must never authorize storing the raw value, so only a
        // sanctioned shape may pass through: the empty string (the
        // disconnected state) or a strictly valid UUID — the only values
        // trusted writers ever set. Everything else falls back to stored.
        if ($candidate !== $submitted
            && ($candidate === '' || Metasync::is_valid_uuid($candidate))) {
            return $merged;
        }

        $stored_value = $stored['general']['otto_pixel_uuid'] ?? null;
        if ($candidate === $stored_value) {
            return $merged;
        }

        if (is_string($stored_value)) {
            $merged['general']['otto_pixel_uuid'] = $stored_value;
        } else {
            unset($merged['general']['otto_pixel_uuid']);
        }

        add_settings_error(
            'metasync_messages',
            'metasync_otto_pixel_uuid_readonly',
            __('OTTO Pixel UUID is read-only and can only be assigned by the Search Atlas / heartbeat synchronization.', 'metasync'),
            'error'
        );
        return $merged;
    }

    /**
     * Whether the array is a numerically-indexed list (keys 0..n-1).
     *
     * Answers false for the empty array — range(0, -1) counts downwards and
     * yields [0, -1], not []. That is load-bearing rather than incidental: an
     * empty array is ambiguous, and clears_a_stored_list() is where the
     * ambiguity is resolved.
     *
     * @param array $value Array to inspect.
     * @return bool True for lists, false for associative maps.
     */
    private static function is_sequential_list(array $value)
    {
        return array_keys($value) === range(0, count($value) - 1);
    }

    /**
     * Whether an empty submitted value is a stored list being cleared.
     *
     * An empty array reaches the merge meaning one of two opposite things, and
     * only the stored value tells them apart.
     *
     * When what is stored is a list — the roles of a multi-select, the rows of
     * a repeater — an empty submission means the user removed every entry, and
     * it has to replace the stored value or the clear is silently ignored.
     *
     * When what is stored is an associative map, an empty submission means the
     * form carried nothing for that section: a tab whose every checkbox is
     * unchecked posts no fields at all. Replacing there would wipe the section,
     * API key included, which is the whole failure this merge exists to
     * prevent. So that case still merges, leaving the stored keys standing.
     *
     * @param array $value  The submitted value.
     * @param array $stored The value already in the option.
     * @return bool True when the submission is clearing a list.
     */
    private static function clears_a_stored_list(array $value, array $stored)
    {
        return $value === array() && self::is_sequential_list($stored);
    }

    /**
     * Stored value of the "Update Existing Pages When the URL Matches"
     * opt-in as a strict bool (anything but a true-ish value is off).
     *
     * @param array $stored_option The stored metasync_options array.
     * @return bool
     */
    private static function stored_cg_update_opt_in($stored_option)
    {
        $general = (isset($stored_option['general']) && is_array($stored_option['general']))
            ? $stored_option['general']
            : array();
        return filter_var($general['cg_update_existing_content'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Sanitize each setting field as needed.
     *
     * Formerly Metasync_Admin::sanitize().
     *
     * @param array $input Contains all settings fields as array keys
     * @return array Sanitized settings
     */
    public function sanitize($input)
    {
        $submitted_generation = isset($_POST['metasync_pw_reset_generation']) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sanitize callback, the caller already verified the nonce
            ? absint($_POST['metasync_pw_reset_generation']) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sanitize callback, the caller already verified the nonce
            : null;
        // Legacy/stale forms that include a password or a removal request but
        // no reset generation must never be allowed to overwrite or clear a
        // newer recovery password.
        if (!self::$allow_recovery_password_write
            && $submitted_generation === null
            && (isset($input['whitelabel']['settings_password'])
                || isset($input['whitelabel']['settings_password_remove']))) {
            unset($input['whitelabel']['settings_password'], $input['whitelabel']['settings_password_remove']);
            add_settings_error(
                'metasync_messages',
                'metasync_password_generation_missing',
                __('This settings form is stale. Reload the page before changing the password.', 'metasync'),
                'error'
            );
        }
        // Every settings save rewrites the aggregate option, including its
        // current password value. Serialize the full save with recovery even
        // when the submitted tab does not expose the password field.
        if (!$this->acquire_settings_recovery_lock()) {
            add_settings_error(
                'metasync_messages',
                'metasync_password_update_busy',
                __('Password recovery is being processed. No settings were saved; please try again.', 'metasync'),
                'error'
            );
        } else {
            self::$options_generation_at_sanitize = $submitted_generation !== null
                ? $submitted_generation
                : (int) get_option('metasync_pw_reset_generation', 0);
        }
        $input = self::coerce_to_array($input);

        // The saved option is assembled from three layers (see the merge at
        // the end of this method): the stored option, the raw submission,
        // and the sanitized values collected in $new_input. Sanitization
        // therefore wins over raw input, a submitted field without a
        // sanitizer still beats its stored value, and stored keys the
        // submission omits survive instead of being dropped.
        $stored_option = self::coerce_to_array(Metasync::get_option());
        $new_input = array();
        $whitelabel_validation_failed = false;
        $whitelabel_reset = false;

        # Determine which tab is being submitted (same logic as AJAX handler)
        # Check POST first (from AJAX), then GET (from form action URL)
        $active_tab = 'general';
        if (isset($_POST['active_tab'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sanitize callback, the caller already verified the nonce
            $active_tab = sanitize_text_field(wp_unslash($_POST['active_tab'])); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sanitize callback, the caller already verified the nonce
        } elseif (isset($_GET['tab'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- sanitize callback, the caller already verified the nonce
            $active_tab = sanitize_text_field(wp_unslash($_GET['tab'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- sanitize callback, the caller already verified the nonce
        } elseif (isset($_POST['_wp_http_referer'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sanitize callback, the caller already verified the nonce
            # Parse referer URL to get tab parameter
            $referer = wp_parse_url(esc_url_raw(wp_unslash($_POST['_wp_http_referer']))); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sanitize callback, the caller already verified the nonce
            if (isset($referer['query'])) {
                parse_str($referer['query'], $referer_params);
                if (isset($referer_params['tab'])) {
                    $active_tab = sanitize_text_field($referer_params['tab']);
                }
            }
        }
        $general_tab_submitted = ($active_tab === 'general');
        $whitelabel_tab_submitted = ($active_tab === 'whitelabel');
        $compatibility_tab_submitted = ($active_tab === 'compatibility');

        // General Settings
        if (isset($input['general']['apikey'])) {
            $new_input['general']['apikey'] = sanitize_text_field($input['general']['apikey']);
        }

        # Plugin-compatibility toggles live on the Compatibility page, which
        # saves through options.php with a hidden active_tab=compatibility so
        # the General-tab-gated blocks below never fire. Sanitize the two
        # toggles explicitly so the raw submission never reaches storage
        # unsanitized, and so a value that is absent (toggle hidden because
        # its plugin is not active) keeps its stored value via the merge.
        if ($compatibility_tab_submitted) {
            if (isset($input['general']['otto_wp_rocket_compat'])) {
                $new_input['general']['otto_wp_rocket_compat'] = sanitize_text_field($input['general']['otto_wp_rocket_compat']);
            }
            if (isset($input['general']['otto_sg_optimizer_compat'])) {
                $new_input['general']['otto_sg_optimizer_compat'] = sanitize_text_field($input['general']['otto_sg_optimizer_compat']);
            }
            if (isset($input['general']['bookingpress_session_compat'])) {
                $new_input['general']['bookingpress_session_compat'] = sanitize_text_field($input['general']['bookingpress_session_compat']);
            }
        }

        // Meta Box Visibility Settings
        if (isset($input['general']) && $general_tab_submitted) {
            $checkbox_fields = [
                'disable_common_robots_metabox',
                'disable_advance_robots_metabox',
                'disable_redirection_metabox',
                'disable_canonical_metabox',
                'disable_social_opengraph_metabox',
                'disable_schema_markup_metabox',
                'disable_language_alternates_metabox',
                'disable_seo_metabox',
                'open_external_links',
                'cg_update_existing_content',
                // Consent switch for writing into other SEO plugins. Absent from
                // the POST means unchecked, which must resolve to off — a
                // permanent write into another plugin's data is never inferred.
                Metasync_Seo_Backup::CONSENT_OPTION_KEY
            ];

            foreach ($checkbox_fields as $field) {
                if ($field === 'cg_update_existing_content' && !current_user_can('manage_options')) {
                    // Administrator-only: it widens what the sync API key may
                    // change. A plugin-access role, or a write with no user at
                    // all (cron, heartbeat), keeps the stored value.
                    $new_input['general'][$field] = self::stored_cg_update_opt_in($stored_option);
                    continue;
                }
                if (isset($input['general'][$field])) {
                    $new_input['general'][$field] = filter_var($input['general'][$field], FILTER_VALIDATE_BOOLEAN);
                } else {
                    // Unchecked HTML checkboxes are absent from the submission;
                    // persist an explicit false so the stored value cannot leak
                    // back through the layered merge.
                    $new_input['general'][$field] = false;
                }
            }

            // SEO priority is a checkbox whose stored value is a string, so it
            // cannot ride the boolean loop above. Only the exact opt-in value
            // is accepted; unchecked (absent) or anything else resolves to
            // custom-first. Writing an explicit value rather than leaving the
            // key absent matters for the same reason the loop above writes
            // false: the layered merge would otherwise let the stored 'otto'
            // leak back and the box could never be unticked.
            $new_input['general']['seo_priority'] =
                (isset($input['general']['seo_priority'])
                    && $input['general']['seo_priority'] === Metasync_Seo_Precedence::PRIORITY_OTTO)
                    ? Metasync_Seo_Precedence::PRIORITY_OTTO
                    : 'custom';
        }

        // Site Verification Settings
        if (isset($input['searchengines']['bing_site_verification'])) {
            $new_input['searchengines']['bing_site_verification'] = sanitize_text_field($input['searchengines']['bing_site_verification']);
        }
        if (isset($input['searchengines']['baidu_site_verification'])) {
            $new_input['searchengines']['baidu_site_verification'] = sanitize_text_field($input['searchengines']['baidu_site_verification']);
        }
        if (isset($input['searchengines']['alexa_site_verification'])) {
            $new_input['searchengines']['alexa_site_verification'] = sanitize_text_field($input['searchengines']['alexa_site_verification']);
        }
        if (isset($input['searchengines']['yandex_site_verification'])) {
            $new_input['searchengines']['yandex_site_verification'] = sanitize_text_field($input['searchengines']['yandex_site_verification']);
        }
        if (isset($input['searchengines']['google_site_verification'])) {
            $new_input['searchengines']['google_site_verification'] = sanitize_text_field($input['searchengines']['google_site_verification']);
        }
        if (isset($input['searchengines']['pinterest_site_verification'])) {
            $new_input['searchengines']['pinterest_site_verification'] = sanitize_text_field($input['searchengines']['pinterest_site_verification']);
        }
        if (isset($input['searchengines']['norton_save_site_verification'])) {
            $new_input['searchengines']['norton_save_site_verification'] = sanitize_text_field($input['searchengines']['norton_save_site_verification']);
        }

        // Local Business SEO Settings
        if (isset($input['localseo']['local_seo_person_organization'])) {
            $new_input['localseo']['local_seo_person_organization'] = sanitize_text_field($input['localseo']['local_seo_person_organization']);
        }
        if (isset($input['localseo']['local_seo_name'])) {
            $new_input['localseo']['local_seo_name'] = sanitize_text_field($input['localseo']['local_seo_name']);
        }
        if (isset($input['localseo']['local_seo_logo'])) {
            // The logo may be either a media-library attachment ID (what the
            // media picker stores) or a raw URL. sanitize_url() is esc_url_raw(),
            // which prepends a scheme to any value that has none — so an ID like
            // "45589" would be rewritten to "http://45589" and the image lost.
            // Keep the two formats apart so the ID survives a save.
            $logo = trim((string) $input['localseo']['local_seo_logo']);
            $new_input['localseo']['local_seo_logo'] = is_numeric($logo)
                ? absint($logo)
                : sanitize_url($logo);
        }
        if (isset($input['localseo']['local_seo_url'])) {
            $new_input['localseo']['local_seo_url'] = sanitize_url($input['localseo']['local_seo_url']);
        }
        if (isset($input['localseo']['local_seo_email'])) {
            $new_input['localseo']['local_seo_email'] = sanitize_email($input['localseo']['local_seo_email']);
        }
        if (isset($input['localseo']['local_seo_phone'])) {
            $new_input['localseo']['local_seo_phone'] = sanitize_text_field($input['localseo']['local_seo_phone']);
        }
        if (isset($input['localseo']['address']['street'])) {
            $new_input['localseo']['address']['street'] = sanitize_text_field($input['localseo']['address']['street']);
        }
        if (isset($input['localseo']['address']['locality'])) {
            $new_input['localseo']['address']['locality'] = sanitize_text_field($input['localseo']['address']['locality']);
        }
        if (isset($input['localseo']['address']['region'])) {
            $new_input['localseo']['address']['region'] = sanitize_text_field($input['localseo']['address']['region']);
        }
        if (isset($input['localseo']['address']['postalcode'])) {
            $new_input['localseo']['address']['postalcode'] = sanitize_text_field($input['localseo']['address']['postalcode']);
        }
        if (isset($input['localseo']['address']['country'])) {
            $new_input['localseo']['address']['country'] = sanitize_text_field($input['localseo']['address']['country']);
        }
        if (isset($input['localseo']['local_seo_business_type'])) {
            $new_input['localseo']['local_seo_business_type'] = sanitize_text_field($input['localseo']['local_seo_business_type']);
        }
        if (isset($input['localseo']['local_seo_hours_format'])) {
            $new_input['localseo']['local_seo_hours_format'] = sanitize_text_field($input['localseo']['local_seo_hours_format']);
        }
        if (isset($input['localseo']['days'])) {
            // Index-paired with times: never dedupe/combine, so repeated days
            // (mid-day breaks) survive. Legacy 'Tuseday' typo is normalized.
            $new_input['localseo']['days'] = array_map(
                function ($day) {
                    $day = sanitize_text_field($day);
                    return $day === 'Tuseday' ? 'Tuesday' : $day;
                },
                (array) $input['localseo']['days']
            );
        }
        if (isset($input['localseo']['times'])) {
            // Normalizes recognised formats to HH:MM-HH:MM and warns (without
            // blocking the save) about rows that stay non-canonical.
            $new_input['localseo']['times'] = self::local_seo_normalize_opening_hours((array) $input['localseo']['times']);
        }
        // The opening-hours form always posts this sentinel. When every row was
        // deleted no days/times keys are posted at all, so write an explicit
        // empty list; clears_a_stored_list() in merge_option_layers() then
        // replaces the stored sequential list instead of keeping it. Writers
        // that post no sentinel (other tabs, the wizard/MCP writers) leave the
        // stored hours alone. The sentinel is removed from the raw $input layer
        // so it is never persisted.
        if (isset($input['localseo']['opening_hours_present'])) {
            if (!isset($new_input['localseo']['days'])) {
                $new_input['localseo']['days'] = array();
            }
            if (!isset($new_input['localseo']['times'])) {
                $new_input['localseo']['times'] = array();
            }
            unset($input['localseo']['opening_hours_present']);
        }
        if (isset($input['localseo']['phonetype'])) {
            $new_input['localseo']['phonetype'] = array_map('sanitize_text_field', (array) $input['localseo']['phonetype']);
        }
        if (isset($input['localseo']['phonenumber'])) {
            $new_input['localseo']['phonenumber'] = array_map('sanitize_text_field', (array) $input['localseo']['phonenumber']);
        }
        if (isset($input['localseo']['local_seo_price_range'])) {
            $new_input['localseo']['local_seo_price_range'] = sanitize_text_field($input['localseo']['local_seo_price_range']);
        }
        if (isset($input['localseo']['local_seo_about_page'])) {
            $new_input['localseo']['local_seo_about_page'] = sanitize_text_field($input['localseo']['local_seo_about_page']);
        }
        if (isset($input['localseo']['local_seo_contact_page'])) {
            $new_input['localseo']['local_seo_contact_page'] = sanitize_text_field($input['localseo']['local_seo_contact_page']);
        }
        if (isset($input['localseo']['local_seo_map_key'])) {
            $new_input['localseo']['local_seo_map_key'] = sanitize_text_field($input['localseo']['local_seo_map_key']);
        }
        if (isset($input['localseo']['local_seo_geo_coordinates'])) {
            $new_input['localseo']['local_seo_geo_coordinates'] = sanitize_text_field($input['localseo']['local_seo_geo_coordinates']);
        }

        // Breadcrumbs Settings
        if (isset($input['breadcrumbs'])) {
            // Checkbox fields are only written when the submitting form
            // actually rendered them. render_breadcrumbs_section() pairs every
            // checkbox with a hidden companion input, so the key is always
            // present there and unchecking works. A missing key means the form
            // does not manage that field, so the stored value is preserved
            // instead of being silently reset to false.
            foreach (array('enabled', 'show_current_page', 'disable_schema') as $breadcrumb_flag) {
                if (isset($input['breadcrumbs'][$breadcrumb_flag])) {
                    $new_input['breadcrumbs'][$breadcrumb_flag] = !empty($input['breadcrumbs'][$breadcrumb_flag]);
                }
            }
            // The Custom radio always renders and can submit an empty value
            // when selected without typing. An empty separator would render
            // a blank gap between breadcrumb links, so it is dropped and the
            // stored value survives, exactly like an absent key.
            if (isset($input['breadcrumbs']['separator'])) {
                $breadcrumb_separator = sanitize_text_field($input['breadcrumbs']['separator']);
                if ('' !== $breadcrumb_separator) {
                    $new_input['breadcrumbs']['separator'] = $breadcrumb_separator;
                }
            }
            if (isset($input['breadcrumbs']['home_label'])) {
                $new_input['breadcrumbs']['home_label'] = sanitize_text_field($input['breadcrumbs']['home_label']);
            }
            if (isset($input['breadcrumbs']['home_url'])) {
                $new_input['breadcrumbs']['home_url'] = esc_url_raw($input['breadcrumbs']['home_url']);
            }
            if (isset($input['breadcrumbs']['prefix_text'])) {
                $new_input['breadcrumbs']['prefix_text'] = sanitize_text_field($input['breadcrumbs']['prefix_text']);
            }
            if (isset($input['breadcrumbs']['archive_label_format'])) {
                $new_input['breadcrumbs']['archive_label_format'] = sanitize_text_field($input['breadcrumbs']['archive_label_format']);
            }
            // Drop the raw section: the sanitized copies above (including the
            // explicit checkbox booleans) are authoritative for the merge.
            unset($input['breadcrumbs']);
        }

        // Schema Markup page checkboxes. The Schema page pairs each checkbox
        // with a hidden companion input (value '0'), so the key is always
        // present when that page is saved and unchecking resolves to false.
        // An absent key means the submitting form or partial writer (another
        // tab, the AJAX save, MCP/wizard) does not manage the field, so the
        // stored value is kept through merge_option_layers rather than reset.
        // $input['schema'] is deliberately not unset: the schema text fields
        // (website_name, website_url, org_*) rely on the raw merge layer.
        foreach (array('website_searchbox', 'override_woocommerce_schema') as $schema_flag) {
            if (isset($input['schema'][$schema_flag])) {
                $new_input['schema'][$schema_flag] = filter_var($input['schema'][$schema_flag], FILTER_VALIDATE_BOOLEAN);
            }
        }

        // Code Snippets Settings. These fields intentionally hold raw markup
        // (analytics scripts, verification tags, inline styles) that is echoed
        // verbatim on the front end, so only the request slashes are stripped —
        // tag-stripping sanitizers would destroy the snippet. The form is
        // restricted to users with plugin settings access.
        if (isset($input['codesnippets']['header_snippet'])) {
            $snippet = wp_unslash($input['codesnippets']['header_snippet']);
            $new_input['codesnippets']['header_snippet'] = is_string($snippet) ? trim($snippet) : '';
        }
        if (isset($input['codesnippets']['footer_snippet'])) {
            $snippet = wp_unslash($input['codesnippets']['footer_snippet']);
            $new_input['codesnippets']['footer_snippet'] = is_string($snippet) ? trim($snippet) : '';
        }

        // Common Setting - Global Settings
        $common_robots_field = isset($input['common_robots_meta']) ? 'common_robots_meta' : 'common_robots_mata';

        if (isset($input[$common_robots_field]['noindex'])) {
            $new_input['common_robots_meta']['noindex'] = boolval($input[$common_robots_field]['noindex']);
        }
        if (isset($input[$common_robots_field]['nofollow'])) {
            $new_input['common_robots_meta']['nofollow'] = boolval($input[$common_robots_field]['nofollow']);
        }
        if (isset($input[$common_robots_field]['noarchive'])) {
            $new_input['common_robots_meta']['noarchive'] = boolval($input[$common_robots_field]['noarchive']);
        }
        if (isset($input[$common_robots_field]['noimageindex'])) {
            $new_input['common_robots_meta']['noimageindex'] = boolval($input[$common_robots_field]['noimageindex']);
        }
        if (isset($input[$common_robots_field]['nosnippet'])) {
            $new_input['common_robots_meta']['nosnippet'] = boolval($input[$common_robots_field]['nosnippet']);
        }

        // Advance Setting - Global Settings
        $advance_robots_field = isset($input['advance_robots_meta']) ? 'advance_robots_meta' : 'advance_robots_mata';

        if (isset($input[$advance_robots_field]['max-snippet']['enable'])) {
            $new_input['advance_robots_meta']['max-snippet']['enable'] = boolval($input[$advance_robots_field]['max-snippet']['enable']);
        }
        if (isset($input[$advance_robots_field]['max-snippet']['length'])) {
            $new_input['advance_robots_meta']['max-snippet']['length'] = sanitize_text_field($input[$advance_robots_field]['max-snippet']['length']);
        }
        if (isset($input[$advance_robots_field]['max-video-preview']['enable'])) {
            $new_input['advance_robots_meta']['max-video-preview']['enable'] = boolval($input[$advance_robots_field]['max-video-preview']['enable']);
        }
        if (isset($input[$advance_robots_field]['max-video-preview']['length'])) {
            $new_input['advance_robots_meta']['max-video-preview']['length'] = sanitize_text_field($input[$advance_robots_field]['max-video-preview']['length']);
        }
        if (isset($input[$advance_robots_field]['max-image-preview']['enable'])) {
            $new_input['advance_robots_meta']['max-image-preview']['enable'] = boolval($input[$advance_robots_field]['max-image-preview']['enable']);
        }
        if (isset($input[$advance_robots_field]['max-image-preview']['length'])) {
            $new_input['advance_robots_meta']['max-image-preview']['length'] = sanitize_text_field($input[$advance_robots_field]['max-image-preview']['length']);
        }

        // Social meta settings
        if (isset($input['social_meta']['facebook_page_url'])) {
            $new_input['social_meta']['facebook_page_url'] = sanitize_text_field($input['social_meta']['facebook_page_url']);
        }
        if (isset($input['social_meta']['facebook_authorship'])) {
            $new_input['social_meta']['facebook_authorship'] = sanitize_text_field($input['social_meta']['facebook_authorship']);
        }
        if (isset($input['social_meta']['facebook_admin'])) {
            $new_input['social_meta']['facebook_admin'] = sanitize_text_field($input['social_meta']['facebook_admin']);
        }
        if (isset($input['social_meta']['facebook_app'])) {
            $new_input['social_meta']['facebook_app'] = sanitize_text_field($input['social_meta']['facebook_app']);
        }
        if (isset($input['social_meta']['facebook_secret'])) {
            $new_input['social_meta']['facebook_secret'] = sanitize_text_field($input['social_meta']['facebook_secret']);
        }
        if (isset($input['social_meta']['twitter_username'])) {
            $new_input['social_meta']['twitter_username'] = sanitize_text_field($input['social_meta']['twitter_username']);
        }

        // Common Meta Settings — Open Graph / article toggle checkboxes.
        // Unchecked HTML checkboxes are absent from $input, so an explicit
        // 'true'/'false' round-trip is required to persist opt-outs.
        if (isset($input['common_meta_settings'])) {
            $og_toggle_fields = [
                'og_image_dimensions',
                'article_timestamps',
                'article_author',
                'article_section',
                'article_tags',
                'twitter_image_alt',
            ];
            foreach ($og_toggle_fields as $field) {
                $new_input['common_meta_settings'][$field] = (isset($input['common_meta_settings'][$field]) && $input['common_meta_settings'][$field] === 'true') ? 'true' : 'false';
            }
            // Drop the raw section so only the sanitized toggle values reach
            // the stored option.
            unset($input['common_meta_settings']);
        }

        # Handle whitelabel URL fields with improved empty value handling
        if (isset($input['whitelabel'])) {
            $existing_whitelabel = Metasync::get_option()['whitelabel'] ?? [];

            $general_input = $input['general'] ?? [];
            $plugin_name = isset($general_input['white_label_plugin_name']) ? trim((string) $general_input['white_label_plugin_name']) : '';
            $logo_light = isset($input['whitelabel']['logo_light']) && is_string($input['whitelabel']['logo_light']) ? trim($input['whitelabel']['logo_light']) : '';
            $logo_dark = isset($input['whitelabel']['logo_dark']) && is_string($input['whitelabel']['logo_dark']) ? trim($input['whitelabel']['logo_dark']) : '';
            $author = isset($general_input['white_label_plugin_author']) ? trim((string) $general_input['white_label_plugin_author']) : '';
            $author_uri = isset($general_input['white_label_plugin_author_uri']) ? trim((string) $general_input['white_label_plugin_author_uri']) : '';
            $plugin_uri = isset($general_input['white_label_plugin_uri']) ? trim((string) $general_input['white_label_plugin_uri']) : '';
            $domain = isset($input['whitelabel']['domain']) && is_string($input['whitelabel']['domain']) ? trim($input['whitelabel']['domain']) : '';
            $description = isset($general_input['white_label_plugin_description']) && is_string($general_input['white_label_plugin_description']) ? trim($general_input['white_label_plugin_description']) : '';
            $company_name = isset($input['whitelabel']['company_name']) && is_string($input['whitelabel']['company_name']) ? trim($input['whitelabel']['company_name']) : '';

            $has_core_field = (!empty($plugin_name) || (!empty($logo_light) && filter_var($logo_light, FILTER_VALIDATE_URL)) || (!empty($logo_dark) && filter_var($logo_dark, FILTER_VALIDATE_URL)) || !empty($author) || !empty($company_name));
            $has_optional_only = (!empty($author_uri) || !empty($plugin_uri) || (!empty($domain) && filter_var($domain, FILTER_VALIDATE_URL)) || !empty($description));

            if ($has_optional_only && !$has_core_field) {
                add_settings_error(
                    'metasync_options',
                    'whitelabel_partial',
                    'Add at least one of: Plugin Name, Logo URL, or Author to save whitelabel settings.',
                    'error'
                );
                $new_input['whitelabel'] = $existing_whitelabel;
                $whitelabel_validation_failed = true;
            } else {
            $new_input['whitelabel'] = $existing_whitelabel;

            // The settings form never submits the legacy `logo` key (the UI
            // renders only logo_light/logo_dark), but an imported white-label
            // package can leave a stale value there — and the logo_light and
            // logo_dark readers fall back to it. Clearing the visible logo
            // fields must therefore clear the legacy key too, or the previous
            // branding survives an intentional clear. A submitted non-empty
            // logo (legacy client or a future input) still wins. Restricted
            // to a White Label tab submit (or an explicit submitted value):
            // a programmatic writer passing a partial section without a logo
            // key must not wipe the stored legacy logo.
            $submitted_logo = isset($input['whitelabel']['logo']) && is_string($input['whitelabel']['logo']) ? trim($input['whitelabel']['logo']) : '';
            if ($whitelabel_tab_submitted || $submitted_logo !== '') {
                if ($submitted_logo !== '' && filter_var($submitted_logo, FILTER_VALIDATE_URL)) {
                    $new_input['whitelabel']['logo'] = esc_url_raw($submitted_logo);
                } else {
                    $new_input['whitelabel']['logo'] = '';
                }
            }

            if (isset($input['whitelabel']['logo_light'])) {
                $logo_light_value = is_string($input['whitelabel']['logo_light']) ? trim($input['whitelabel']['logo_light']) : '';

                if (!empty($logo_light_value) && filter_var($logo_light_value, FILTER_VALIDATE_URL)) {
                    $new_input['whitelabel']['logo_light'] = esc_url_raw($logo_light_value);
                } else {
                    $new_input['whitelabel']['logo_light'] = '';
                }
            }

            if (isset($input['whitelabel']['logo_dark'])) {
                $logo_dark_value = is_string($input['whitelabel']['logo_dark']) ? trim($input['whitelabel']['logo_dark']) : '';

                if (!empty($logo_dark_value) && filter_var($logo_dark_value, FILTER_VALIDATE_URL)) {
                    $new_input['whitelabel']['logo_dark'] = esc_url_raw($logo_dark_value);
                } else {
                    $new_input['whitelabel']['logo_dark'] = '';
                }
            }

            if (isset($input['whitelabel']['domain'])) {
                $domain_value = is_string($input['whitelabel']['domain']) ? trim($input['whitelabel']['domain']) : '';

                if (!empty($domain_value) && filter_var($domain_value, FILTER_VALIDATE_URL)) {
                    $new_input['whitelabel']['domain'] = esc_url_raw($domain_value);

                } else {
                    $old_domain = $existing_whitelabel['domain'] ?? '';
                    $new_input['whitelabel']['domain'] = '';

                    if (!empty($old_domain)) {
                        $new_input['_trigger_heartbeat_after_save'] = 'Domain cleared from: ' . $old_domain;
                    }
                }
            }

            // The company name is branding content: an empty submit is an
            // intentional clear and must persist as '' so the menu title and
            // dashboard links fall back to the standard plugin name instead of
            // keeping a previously imported name alive. String-aware so a
            // crafted non-scalar payload cannot produce an "Array" value, and
            // capped at the 100 characters the field documents.
            if (isset($input['whitelabel']['company_name'])) {
                $company_name_raw = $input['whitelabel']['company_name'];
                if (is_string($company_name_raw)) {
                    $company_name_clean = sanitize_text_field(trim($company_name_raw));
                    $new_input['whitelabel']['company_name'] = function_exists('mb_substr') ? mb_substr($company_name_clean, 0, 100) : substr($company_name_clean, 0, 100);
                } else {
                    $new_input['whitelabel']['company_name'] = '';
                }
            }
            
            if (isset($input['whitelabel']['settings_password']) || isset($input['whitelabel']['settings_password_remove'])) {
                // WordPress unslashes registered settings before invoking the
                // sanitize callback. Preserve the resulting password exactly.
                $password_value = isset($input['whitelabel']['settings_password']) ? (string) $input['whitelabel']['settings_password'] : '';
                $remove_requested = !empty($input['whitelabel']['settings_password_remove']);
                // The removal control is an instruction, not stored data.
                unset($input['whitelabel']['settings_password_remove']);

                if ($remove_requested && $password_value === '') {
                    // Explicit removal control: clear the stored password.
                    $new_input['whitelabel']['settings_password'] = '';
                } elseif ($password_value === '') {
                    // The field is never prefilled with the current password
                    // (only its one-way hash exists), so an empty submit means
                    // "keep the current password" — the same rule the
                    // JavaScript save path already follows by only sending
                    // the field when it holds a value.
                    if (isset($existing_whitelabel['settings_password'])) {
                        $new_input['whitelabel']['settings_password'] = $existing_whitelabel['settings_password'];
                    }
                } elseif (Metasync::is_valid_whitelabel_password_representation($password_value)
                    && self::$allow_recovery_password_write) {
                    // WordPress runs this sanitizer on EVERY
                    // update_option('metasync_options'), not only on form
                    // submits. Trusted in-request writers (the JSON import,
                    // the recovery reset, the reset-restore, the early
                    // writer and the AJAX save) hash the password BEFORE
                    // calling update_option while holding the recovery
                    // authorization, so their freshly salted hash must pass
                    // through here or every one of those writes would be
                    // reverted to the previous value.
                    $new_input['whitelabel']['settings_password'] = $password_value;
                } elseif (Metasync::is_valid_whitelabel_password_representation($password_value)
                    && $password_value === (string) ($existing_whitelabel['settings_password'] ?? '')) {
                    // Byte-identical to the stored representation: an
                    // idempotent re-save, not a newly typed password. Any
                    // OTHER representation-prefixed value is rejected below —
                    // accepting a pasted hash verbatim would store a value
                    // whose preimage nobody knows (permanent lock).
                    $new_input['whitelabel']['settings_password'] = $password_value;
                } elseif (strpos($password_value, 'hash_v1:') === 0 || strpos($password_value, 'enc_v1:') === 0) {
                    // A typed value that only looks like a stored-format
                    // prefix must not be persisted verbatim.
                    $new_input['whitelabel']['settings_password'] = $existing_whitelabel['settings_password'] ?? '';
                    add_settings_error(
                        'metasync_messages',
                        'metasync_password_prefix_rejected',
                        __('Unable to save this password. Please choose a different password.', 'metasync'),
                        'error'
                    );
                } else {
                    $hashed_password = Metasync::hash_whitelabel_password($password_value);
                    if (Metasync::is_whitelabel_password_hash($hashed_password) && $hashed_password !== $password_value) {
                        $new_input['whitelabel']['settings_password'] = $hashed_password;
                    } else {
                        $new_input['whitelabel']['settings_password'] = $existing_whitelabel['settings_password'] ?? '';
                        add_settings_error(
                            'metasync_messages',
                            'metasync_password_hashing_failed',
                            __('Unable to securely save the password. Please choose a different password.', 'metasync'),
                            'error'
                        );
                    }
                }
            } else {
                if (isset($existing_whitelabel['settings_password'])) {
                    $new_input['whitelabel']['settings_password'] = $existing_whitelabel['settings_password'];
                }
            }

            if (isset($input['whitelabel']['recovery_email'])) {
                $recovery_email = trim($input['whitelabel']['recovery_email']);
                if (!empty($recovery_email)) {
                    $sanitized_email = sanitize_email($recovery_email);
                    if (is_email($sanitized_email)) {
                        $new_input['whitelabel']['recovery_email'] = $sanitized_email;
                    } else {
                        add_settings_error(
                            'metasync_messages',
                            'metasync_message',
                            __('Invalid recovery email address.', 'metasync'),
                            'error'
                        );
                    }
                } else {
                    $new_input['whitelabel']['recovery_email'] = '';
                }
            } else {
                if (isset($existing_whitelabel['recovery_email'])) {
                    $new_input['whitelabel']['recovery_email'] = $existing_whitelabel['recovery_email'];
                }
            }

            $stored_password = $new_input['whitelabel']['settings_password'] ?? '';
            $has_password = is_string($stored_password) && $stored_password !== '';
            $has_recovery_email = !empty($new_input['whitelabel']['recovery_email']);
            if ($has_password && !$has_recovery_email && !self::$allow_recovery_password_write) {
                // Form saves require a recovery email with a password.
                // Trusted in-request writers (whitelabel ZIP import, password
                // recovery, reset-restore, settings-transfer import) hold
                // the recovery-password authorization; they write through
                // this sanitizer on every update_option() and must not have
                // the stored lock stripped just because the site has no
                // recovery email on file.
                add_settings_error(
                    'metasync_messages',
                    'metasync_message',
                    __('Password Recovery Email is required when a password is set.', 'metasync'),
                    'error'
                );
                $new_input['whitelabel']['settings_password'] = '';
            }

            // "Hide Settings" only protects anything while a password exists.
            // When this save leaves no password (explicit removal or a
            // rejected save), mirror the AJAX path and turn the toggle off
            // instead of leaving a no-op promise on screen. The options.php
            // path never sanitizes hide_settings into $new_input, so read the
            // submitted value directly; string-aware so a kept legacy
            // plaintext "0" still counts as a set password.
            $resolved_password = $new_input['whitelabel']['settings_password'] ?? '';
            if (!empty($input['whitelabel']['hide_settings'])
                && (!is_string($resolved_password) || $resolved_password === '')) {
                $new_input['whitelabel']['hide_settings'] = 0;
            }

            if (isset($input['whitelabel']['access_control'])) {
                $new_input['whitelabel']['access_control'] = Metasync_Access_Control::sanitize_access_control($input['whitelabel']['access_control']);
            }

            // Sanitize quick_links (up to 5 entries)
            if (isset($input['whitelabel']['quick_links'])) {
                $new_input['whitelabel']['quick_links'] = self::sanitize_quick_links($input['whitelabel']['quick_links']);
            } else {
                // Preserve existing links when not submitted
                if (isset($existing_whitelabel['quick_links'])) {
                    $new_input['whitelabel']['quick_links'] = $existing_whitelabel['quick_links'];
                }
            }

            // Sanitize color palette
            if (isset($input['whitelabel']['color_palette']) && is_array($input['whitelabel']['color_palette'])) {
                $allowed_vars = array(
                    'dashboard-bg', 'dashboard-card-bg', 'dashboard-card-hover',
                    'dashboard-text-primary', 'dashboard-text-secondary',
                    'dashboard-accent', 'dashboard-accent-hover',
                    'dashboard-success', 'dashboard-warning', 'dashboard-error',
                    'dashboard-border',
                    'dashboard-gradient-primary-from', 'dashboard-gradient-primary-to',
                    'dashboard-gradient-accent-from', 'dashboard-gradient-accent-to'
                );
                $sanitized_palette = array();
                foreach (array('dark', 'light') as $theme_key) {
                    if (isset($input['whitelabel']['color_palette'][$theme_key]) && is_array($input['whitelabel']['color_palette'][$theme_key])) {
                        $sanitized_palette[$theme_key] = array();
                        foreach ($input['whitelabel']['color_palette'][$theme_key] as $var_name => $color_value) {
                            if (in_array($var_name, $allowed_vars, true)) {
                                $color_value = trim(sanitize_text_field($color_value));
                                if ($color_value !== '' && preg_match('/^#[0-9a-fA-F]{3,8}$/', $color_value)) {
                                    $sanitized_palette[$theme_key][$var_name] = $color_value;
                                }
                            }
                        }
                    }
                }
                $new_input['whitelabel']['color_palette'] = $sanitized_palette;
            } else {
                if (isset($existing_whitelabel['color_palette'])) {
                    $new_input['whitelabel']['color_palette'] = $existing_whitelabel['color_palette'];
                }
            }

            $new_input['whitelabel']['updated_at'] = time();
            }
        } else {
            $existing_whitelabel = Metasync::get_option()['whitelabel'] ?? [];
            $has_existing_whitelabel = !empty($existing_whitelabel['domain']) || !empty($existing_whitelabel['logo']);
            
            if ($has_existing_whitelabel) {
                // A reset replaces the whole section (password ciphertext,
                // palette, quick links and all) rather than merging leaves.
                $whitelabel_reset = true;
                $new_input['whitelabel'] = [
                    'is_whitelabel' => false,
                    'domain' => '',
                    'logo' => '',
                    'company_name' => '',
                    'updated_at' => time()
                ];
                
                if (!empty($existing_whitelabel['domain'])) {
                    delete_transient('metasync_heartbeat_status_cache');
                    do_action('metasync_trigger_immediate_heartbeat', 'Whitelabel settings cleared - domain changed to default');
                }
            }
        }

        // Indexation Control Settings. Stored as the strings 'true'/'false' (the form,
        // the setup wizard and count_index_rule_changes() all compare against those);
        // boolval('false') is true, which silently turned every unchecked box on.
        foreach (array('index_date_archives', 'index_tag_archives', 'index_author_archives', 'index_format_archives') as $index_field) {
            if (isset($input['seo_controls'][$index_field])) {
                $new_input['seo_controls'][$index_field] = filter_var($input['seo_controls'][$index_field], FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
            }
        }

        // Handle post-save heartbeat trigger for domain changes
        if (isset($new_input['_trigger_heartbeat_after_save'])) {
            $context = $new_input['_trigger_heartbeat_after_save'];
            unset($new_input['_trigger_heartbeat_after_save']);
            
            add_action('updated_option_metasync_options', function() use ($context) {
                delete_transient('metasync_heartbeat_status_cache');
                do_action('metasync_trigger_immediate_heartbeat', 'Whitelabel domain change - ' . $context);
            });
        }

        // Headless settings are never written through this form. They are owned by
        // Metasync_Headless_Config and saved by their own handler, so anything
        // arriving here under that key is a stale form or a hand-built request.
        // The merge below would let it write over the stored block key by key —
        // switching the mode off that way removes the GraphQL field and breaks
        // every persisted query a headless frontend holds, so the key is dropped
        // rather than merged.
        //
        // Except when the owner is the one writing. register_setting() makes this
        // method a `sanitize_option_metasync_options` filter, and WordPress runs
        // it on every update_option() call for the option, not only on Settings
        // API form posts — so dropping the key unconditionally also dropped
        // Metasync_Headless_Config's own writes, and the Headless Mode block
        // could never save anything on a real request.
        if (!Metasync_Headless_Config::is_writing()) {
            unset($input[Metasync_Headless_Config::SETTINGS_KEY]);
        }

        // Keep the fully sanitized/encrypted white-label values. The layered
        // merge below already lets them win; mirroring them into the raw
        // layer also excludes stray raw whitelabel keys from the saved option.
        if (isset($input['whitelabel'], $new_input['whitelabel'])) {
            $input['whitelabel'] = $new_input['whitelabel'];
        }

        // The branding contract must also hold on the native options.php
        // submit (administrators with JavaScript disabled or broken — the
        // AJAX handler never runs for them): a value that could not be
        // written to metasync.php must not be persisted either. A rejected
        // key is stripped from the raw layer so the layered merge keeps the
        // stored value, leaving options and the physical header untouched.
        // The AJAX save and the JSON import already enforce this contract
        // before their writes, so for them this is a consistent no-op.
        if (!class_exists('Metasync_Activator')) {
            // Defensive only: real requests always have the activator via the
            // plugin boot / Composer classmap. Plain dirname() (not
            // plugin_dir_path()) keeps this loadable in the isolated unit
            // harnesses that define neither.
            $activator_file = dirname(__FILE__) . '/class-metasync-activator.php';
            if (is_readable($activator_file)) {
                require_once $activator_file;
            }
        }
        if (class_exists('Metasync_Activator') && isset($input['general']) && is_array($input['general'])) {
            $branding_contract_fields = array(
                'white_label_plugin_name' => false,
                'white_label_plugin_description' => false,
                'white_label_plugin_author' => false,
                'white_label_plugin_author_uri' => true,
                'white_label_plugin_uri' => true,
            );
            foreach ($branding_contract_fields as $branding_key => $branding_is_url) {
                if (!array_key_exists($branding_key, $input['general']) || !is_string($input['general'][$branding_key])) {
                    continue;
                }
                $branding_value = trim(wp_unslash($input['general'][$branding_key]));
                if ($branding_value === ''
                    || Metasync_Activator::is_valid_plugin_header_value($branding_value, $branding_is_url)) {
                    continue;
                }
                add_settings_error(
                    'metasync_messages',
                    'metasync_branding_' . $branding_key,
                    $branding_is_url
                        ? sprintf('%s must be a valid http:// or https:// address.', $branding_key === 'white_label_plugin_author_uri' ? 'Author URL' : 'Plugin URL')
                        : sprintf('%s contains characters that cannot be saved (line breaks, control or invisible characters, "*/", or PHP tags are not allowed).', $branding_key === 'white_label_plugin_name' ? 'Plugin Name' : ($branding_key === 'white_label_plugin_description' ? 'Plugin Description' : 'Author')),
                    'error'
                );
                unset($input['general'][$branding_key]);
            }
        }

        // Layered merge: stored option, then the raw submission, then the
        // sanitized values. Replaces the former shallow array_merge(), which
        // let the raw submission overwrite every sanitized section wholesale.
        $result = self::merge_option_layers($stored_option, $input, $new_input);

        // otto_pixel_uuid is read-only. The field is populated only by
        // the trusted Search Atlas / heartbeat flows, and sanitize_option runs
        // on every update_option() of this option — including the AJAX save and
        // a forged POST that smuggles the key in — so this is the last line of
        // defence for the shape of the stored value. An empty string (the
        // disconnected state) and a valid UUID pass through; anything else
        // (a username or other arbitrary text) falls back to the stored value.
        // The disconnect flow is unaffected: it unsets the key and writes
        // through write_options_without_stored_merge(), never through here.
        $result = self::protect_otto_pixel_uuid($result, $stored_option);

        // The auth token is generated and rotated by trusted flows. Settings
        // forms only display a mask and must never overwrite it with that mask.
        if (isset($_POST['metasync_options']['general'])
            && is_array($_POST['metasync_options']['general'])
            && array_key_exists('apikey', $_POST['metasync_options']['general'])) {
            $stored = $stored_option['general']['apikey'] ?? null;
            if ($stored !== null) {
                $result['general']['apikey'] = $stored;
            } else {
                unset($result['general']['apikey']);
            }
        }

        if ($whitelabel_reset) {
            $result['whitelabel'] = $new_input['whitelabel'];
        }

        // A White Label tab save owns the presentation flag. Clearing every
        // branding field ends the white-label presentation (the menu falls
        // back to the standard name, the bundled default logo returns,
        // notices and connect flows treat the site as a normal install);
        // saving a backend/import company name re-arms it so the compatibility
        // path remains functional even though the settings UI does not expose
        // that hidden carrier.
        //
        // Restrictions, all load-bearing:
        //  - Only a real White Label submit may decide the flag. The sanitize
        //    filter also runs on programmatic full-option writes (heartbeats,
        //    connect flows, option timestamps) whose arrays merely pass the
        //    stored section through, and those must not flip it. The tab
        //    alone is not enough: $_GET['tab'] can carry 'whitelabel' on a
        //    plain page view, so the posted form must carry the section too.
        //  - defer_whitelabel_flag_decision() suppresses the decision for
        //    the AJAX handler's intermediate writes (see that method): only
        //    the write that actually carries the submitted section decides.
        //  - The evaluation happens AFTER the layered merge, against the
        //    final saved state, so an associative value the merge resurrects
        //    from the stored option (a stored palette, kept general branding)
        //    is counted exactly as it will be stored.
        //  - The re-arm requires the SUBMITTED company name to differ from
        //    the stored one: an untouched save on a stale flag-off-but-named
        //    state must not silently turn the presentation on.
        if (!self::$defer_whitelabel_flag_decision
            && $whitelabel_tab_submitted
            && isset($_POST['metasync_options']['whitelabel']) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sanitize callback, the caller already verified the nonce
            && isset($result['whitelabel'])
            && is_array($result['whitelabel'])) {
            // Company Name remains a supported backend/import key, but is not
            // exposed in the settings UI. If every visible branding control is
            // clear, remove any stale hidden company identity as part of the
            // same clear-all operation.
            if (!is_array($_POST['metasync_options']['whitelabel'])
                || (!array_key_exists('company_name', $_POST['metasync_options']['whitelabel'])
                    && !self::whitelabel_has_visible_branding_content(
                    $result['whitelabel'],
                    isset($result['general']) && is_array($result['general']) ? $result['general'] : array()
                ))) {
                $result['whitelabel']['company_name'] = '';
            }

            if (isset($result['whitelabel']['is_whitelabel'])
                && $result['whitelabel']['is_whitelabel'] === true
                && !self::whitelabel_has_branding_content(
                    $result['whitelabel'],
                    isset($result['general']) && is_array($result['general']) ? $result['general'] : array()
                )) {
                $result['whitelabel']['is_whitelabel'] = false;
            } elseif (self::value_is_nonempty_string($result['whitelabel']['company_name'] ?? null)
                && $result['whitelabel']['company_name'] !== (string) ($stored_option['whitelabel']['company_name'] ?? '')) {
                $result['whitelabel']['is_whitelabel'] = true;
            }
        }

        if ($whitelabel_validation_failed) {
            $result['whitelabel'] = Metasync::get_option()['whitelabel'] ?? [];
        }

        delete_transient('metasync_otto_js_detected');

        return $result;
    }

    /**
     * Whether the saved options differ in a way that needs a customer sync.
     *
     * Scalars are compared as strings, because a form post sends "1" where the
     * stored value may be true. Keys the plugin rewrites on its own (sync and
     * heartbeat bookkeeping) are ignored, so they never count as a change.
     *
     * @param array $before Options as saved before this request.
     * @param array $after  Options as saved now.
     * @return bool
     */
    private static function synced_options_changed($before, $after)
    {
        // The stored API key is ciphertext with a random IV, so the same key gives a
        // different value on every save. Key changes are caught by $api_key_changed.
        $volatile = array(
            'searchatlas_api_key',
            'send_auth_token_timestamp',
            'last_manual_sync',
            'heartbeat_state',
            'heartbeat_state_changed_at',
        );
        $normalize = static function ($value) use (&$normalize, $volatile) {
            if (!is_array($value)) {
                return is_scalar($value) ? (string) $value : '';
            }
            $out = array();
            foreach ($value as $key => $item) {
                if (in_array($key, $volatile, true)) {
                    continue;
                }
                $out[$key] = $normalize($item);
            }
            ksort($out);
            return $out;
        };

        return $normalize((array) $before) !== $normalize((array) $after);
    }

    /**
     * Roles in a Content Genius sync selection that have no users.
     *
     * "All Roles" and an empty selection sync everyone, so neither can be
     * empty. A role that does not exist on the site also counts as empty: it
     * can never match a user. The count function is injectable so the rule can
     * be tested without a WordPress user table.
     *
     * @param array         $roles      Submitted role slugs.
     * @param callable|null $user_count Returns the number of users in a role.
     * @return array<int,string> Role slugs that have no users.
     */
    public static function content_genius_roles_without_users(array $roles, ?callable $user_count = null)
    {
        // A selection that includes "all" syncs every user regardless of the
        // other entries, so it can never be an empty-role selection.
        if (in_array('all', array_map('sanitize_key', $roles), true)) {
            return array();
        }

        $roles = array_values(array_filter(array_map('sanitize_key', $roles), static function ($role) {
            return $role !== '' && $role !== 'all';
        }));
        if ($roles === array()) {
            return array();
        }

        if ($user_count === null) {
            $user_count = static function ($role) {
                if (!function_exists('get_users')) {
                    return 1;
                }
                $count = get_users(array(
                    'role' => $role,
                    'number' => 1,
                    'fields' => 'ID',
                    'count_total' => false,
                ));
                return count($count);
            };
        }

        $empty = array();
        foreach ($roles as $role) {
            if ((int) $user_count($role) < 1) {
                $empty[] = $role;
            }
        }
        return $empty;
    }

    /**
     * AJAX handler for saving general/whitelabel/advanced settings.
     *
     * Moved from Metasync_Admin – the admin class now delegates here.
     */
    public function meta_sync_save_settings()
    {
        $meta_sync_nonce = isset($_POST['meta_sync_nonce']) ? sanitize_text_field(wp_unslash($_POST['meta_sync_nonce'])) : '';
        if (!wp_verify_nonce($meta_sync_nonce, 'meta_sync_general_setting_nonce')) {
            wp_send_json_error(array('message' => 'Invalid nonce'));
            return;
        }

        if (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
            return;
        }

        self::$defer_settings_recovery_lock_release = true;
        if (!$this->acquire_settings_recovery_lock()) {
            self::$defer_settings_recovery_lock_release = false;
            self::$abort_locked_settings_update = false;
            return wp_send_json_error(array('message' => 'Password recovery is being processed. No settings were saved; please try again.'), 409);
        }

        $current_generation = (int) get_option('metasync_pw_reset_generation', 0);
        $password_submitted = isset($_POST['metasync_options']['whitelabel']['settings_password'])
            || isset($_POST['metasync_options']['whitelabel']['settings_password_remove']);
        if ($password_submitted && !isset($_POST['metasync_pw_reset_generation'])) {
            $this->force_release_settings_recovery_lock();
            return wp_send_json_error(array('message' => 'A settings password update requires a current page generation. Reload the page and try again.'), 409);
        }
        if (isset($_POST['metasync_pw_reset_generation'])) {
            self::$options_generation_at_sanitize = absint($_POST['metasync_pw_reset_generation']);
            if ((int) self::$options_generation_at_sanitize !== $current_generation) {
                $this->force_release_settings_recovery_lock();
                return wp_send_json_error(array('message' => 'The settings password changed while this page was open. Reload the page and try again.'), 409);
            }
        } else {
            self::$options_generation_at_sanitize = $current_generation;
        }

        $text_fields = [
            'searchatlas_api_key',
            'white_label_plugin_name', 'white_label_plugin_description',
            'white_label_plugin_author', 'white_label_plugin_menu_slug',
            'white_label_plugin_menu_icon', 'enabled_plugin_css',
            'enabled_elementor_plugin_css_color','enabled_elementor_plugin_css',
            // The OTTO Pixel UUID is deliberately NOT listed here. It is
            // read-only and populated only by the trusted Search Atlas /
            // heartbeat flows; sanitize() preserves the stored value.
            'periodic_clear_otto_cache','periodic_clear_ottopage_cache',
            'periodic_clear_ottopost_cache', 'whitelabel_otto_name', 'otto_wp_rocket_compat',
            'otto_sg_optimizer_compat',
            'bookingpress_session_compat'
        ];

        $url_fields = [
            'white_label_plugin_author_uri', 'white_label_plugin_uri'
        ];

        $bool_fields = ['otto_disable_on_loggedin', 'otto_disable_preview_button', 'otto_disable_for_bots' , 'hide_dashboard_framework', 'show_admin_bar_status','disable_common_robots_metabox', 'disable_advance_robots_metabox', 'disable_redirection_metabox', 'disable_canonical_metabox', 'disable_social_opengraph_metabox', 'disable_schema_markup_metabox', 'disable_language_alternates_metabox', 'disable_seo_metabox', 'open_external_links', 'cg_update_existing_content', Metasync_Seo_Backup::CONSENT_OPTION_KEY];

        $url_fields = ['white_label_plugin_author_uri', 'white_label_plugin_uri'];

        $metasync_options = Metasync::get_option();
        if (!is_array($metasync_options)) {
            $metasync_options = array();
        }
        // Snapshot of the saved options before this request changes anything,
        // used below to skip the customer sync when nothing synced changed.
        $options_before_save = $metasync_options;
        if (!isset($metasync_options['general']) || !is_array($metasync_options['general'])) {
            $metasync_options['general'] = array();
        }

        // From here until the white-label section below is applied, every
        // options write this handler performs (API-key save/revert, ping
        // UUID update) re-enters sanitize() while $metasync_options still
        // carries the STORED white-label section next to the SUBMITTED
        // general keys. Deciding the presentation flag on those
        // intermediate writes poisons the final result (a stale company
        // name re-arms it; branding that is about to be saved disappears
        // from the stored state first and drops it), so the decision is
        // deferred until the write that actually carries the submitted
        // section.
        self::defer_whitelabel_flag_decision(true);

        $validation_errors = [];

        $active_tab = isset($_POST['active_tab']) ? sanitize_text_field(wp_unslash($_POST['active_tab'])) : 'general';
        $general_tab_submitted = ($active_tab === 'general');
        $whitelabel_tab_submitted = ($active_tab === 'whitelabel');

        // Whitelabel field validation issues are collected per-field and reported back
        // without blocking the rest of the settings save.
        $whitelabel_errors = [];

        // Branding field errors use the same contract as the physical
        // plugin-header updater; they are blocking because a value that cannot
        // be written to metasync.php must not be persisted to the options
        // either (that divergence is exactly what WP-636 closes).
        $branding_errors = [];

        // The five white-label branding fields share the plugin-header
        // validation contract, so the activator (which owns that contract)
        // must be available before the field loops run.
        if (!class_exists('Metasync_Activator')) {
            require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-metasync-activator.php';
        }

        foreach ($text_fields as $field) {

            if (isset($_POST['metasync_options']['general'][$field])) {

                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every storing branch below sanitises via sanitize_text_field/sanitize_title/esc_url_raw before the value reaches the option.
                $value = trim(wp_unslash($_POST['metasync_options']['general'][$field]));

                // searchatlas_api_key must be clearable to support key removal
                $clearable_fields = [
                    'searchatlas_api_key',
                    'white_label_plugin_name',
                    'white_label_plugin_description',
                    'white_label_plugin_author',
                    'white_label_plugin_menu_slug',
                    'white_label_plugin_menu_icon',
                    'whitelabel_otto_name'
                ];

                if ($value === '' && !in_array($field, $clearable_fields)) {
                    continue;
                }

                if ($field === 'white_label_plugin_name') {
                    $stored_name = (string) ($metasync_options['general']['white_label_plugin_name'] ?? '');
                    // Only enforce the 18-char limit when the value actually changes so an
                    // already-saved longer legacy name can be re-saved without an error.
                    if (strlen($value) > 18 && $value !== $stored_name && wp_unslash($value) !== $stored_name) {
                        $whitelabel_errors[$field] = 'Plugin name must not exceed 18 characters';
                        continue;
                    }
                }

                // Branding text must satisfy the plugin-header contract. The
                // raw value is checked before sanitisation so multiline or
                // control-character input is rejected with an error instead of
                // being silently mangled into something else that gets saved.
                $branding_text_fields = [
                    'white_label_plugin_name' => 'Plugin Name',
                    'white_label_plugin_description' => 'Plugin Description',
                    'white_label_plugin_author' => 'Author',
                ];
                if (isset($branding_text_fields[$field])
                    && $value !== ''
                    && !Metasync_Activator::is_valid_plugin_header_value($value, false)) {
                    $branding_errors[$field] = $branding_text_fields[$field]
                        . ' contains characters that cannot be saved (line breaks, control or invisible characters, "*/", or PHP tags are not allowed).';
                    continue;
                }

                if ($field === 'white_label_plugin_menu_icon') {

                    if ($value === '') {
                        $metasync_options['general'][$field] = '';
                    } elseif (preg_match('/^dashicons-[a-z0-9-]+$/', $value)) {
                        // Accept dashicon names (e.g. dashicons-location) in addition to image URLs
                        $metasync_options['general'][$field] = sanitize_text_field($value);
                    } elseif (filter_var($value, FILTER_VALIDATE_URL)) {

                        $image_extensions = ['png', 'svg'];

                        $path = wp_parse_url($value, PHP_URL_PATH);
                        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

                        if (in_array($extension, $image_extensions, true)) {
                            $metasync_options['general'][$field] = esc_url_raw($value);
                        } else {
                            $whitelabel_errors[$field] = 'Invalid Menu icon format. Only PNG, SVG, or a dashicon name (e.g. dashicons-location) are allowed.';
                        }
                    } else {
                        $whitelabel_errors[$field] = 'Invalid Menu icon URL format.';
                    }
                } elseif ($field === 'white_label_plugin_menu_slug') {
                    // Self-correcting slug: a URL-shaped value is reduced to a valid WP
                    // menu slug so it can never break sidebar link generation.
                    $metasync_options['general'][$field] = sanitize_title($value);
                } else {
                    $metasync_options['general'][$field] = sanitize_text_field(wp_unslash($_POST['metasync_options']['general'][$field]));
                }
            }
        }

        $textarea_fields = ['otto_bot_whitelist', 'otto_bot_blacklist'];
        if ($general_tab_submitted) {
            foreach ($textarea_fields as $field) {
                if (isset($_POST['metasync_options']['general'][$field])) {
                    $metasync_options['general'][$field] = sanitize_textarea_field(wp_unslash($_POST['metasync_options']['general'][$field]));
                } else {
                    $metasync_options['general'][$field] = '';
                }
            }
        }

        if ($general_tab_submitted) {
            foreach ($bool_fields as $field) {
                if ($field === 'cg_update_existing_content' && !current_user_can('manage_options')) {
                    // Administrator-only (see sanitize()): leave the stored value alone.
                    continue;
                }
                if (isset($_POST['metasync_options']['general'][$field])) {
                    $metasync_options['general'][$field] = filter_var(wp_unslash($_POST['metasync_options']['general'][$field]), FILTER_VALIDATE_BOOLEAN);
                }else {
                    $metasync_options['general'][$field] = false;
                }
            }

            // SEO priority is a checkbox that stores a string rather than a
            // bool, so it cannot ride the loop above. Only the exact opt-in
            // value is stored; an unchecked box (or any tampered payload)
            // falls back to custom-first, which is the pre-existing behaviour.
            $metasync_options['general']['seo_priority'] =
                (isset($_POST['metasync_options']['general']['seo_priority'])
                    && $_POST['metasync_options']['general']['seo_priority'] === Metasync_Seo_Precedence::PRIORITY_OTTO)
                    ? Metasync_Seo_Precedence::PRIORITY_OTTO
                    : 'custom';
        }

        if ($general_tab_submitted || $whitelabel_tab_submitted) {
            foreach ($url_fields as $field) {
            if (isset($_POST['metasync_options']['general'][$field])) {

                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every storing branch below sanitises via sanitize_text_field/sanitize_title/esc_url_raw before the value reaches the option.
                $value = trim(wp_unslash($_POST['metasync_options']['general'][$field]));

                $whitelabel_clearable_url_fields = [
                    'white_label_plugin_author_uri',
                    'white_label_plugin_uri'
                ];

                if ($value === '' && !in_array($field, $whitelabel_clearable_url_fields)) {
                    continue;
                }

                if ($value === '' && in_array($field, $whitelabel_clearable_url_fields)) {
                    $metasync_options['general'][$field] = '';
                    continue;
                }

                if (filter_var($value, FILTER_VALIDATE_URL)) {

                    $parsed_url = wp_parse_url($value);
                    $host = isset($parsed_url['host']) ? $parsed_url['host'] : '';

                    if (strpos($host, '.') !== false || filter_var($host, FILTER_VALIDATE_IP)) {
                        // Branding URLs must additionally satisfy the plugin-header
                        // contract (http/https scheme, no embedded control characters);
                        // anything else would be saved but silently fail to reach
                        // metasync.php, leaving options inconsistent with the Plugins
                        // screen branding.
                        $branding_url_field_names = [
                            'white_label_plugin_author_uri' => 'Author URL',
                            'white_label_plugin_uri' => 'Plugin URL',
                        ];
                        if (!Metasync_Activator::is_valid_plugin_header_value($value, true)) {
                            $branding_errors[$field] = $branding_url_field_names[$field]
                                . ' must be a valid http:// or https:// address.';
                        } else {
                            $metasync_options['general'][$field] = esc_url_raw($value);
                        }
                    } else {
                        $field_name = ($field === 'white_label_plugin_author_uri') ? 'Author URL' : 'Plugin URL';
                        // Pushed into $branding_errors only: the blocking
                        // merge below appends every branding message to the
                        // response errors, so a second direct push would render
                        // the same message twice.
                        $branding_errors[$field] = 'Invalid ' . $field_name . ' format. Please use a proper domain name (e.g., example.com).';
                    }
                } else {
                    $field_name = ($field === 'white_label_plugin_author_uri') ? 'Author URL' : 'Plugin URL';
                    $branding_errors[$field] = $field_name . ' must be a valid http:// or https:// address.';
                }
            }
            }
        }

        if ($general_tab_submitted) {
            if (isset($_POST['metasync_options']['general']['content_genius_sync_roles']) && is_array($_POST['metasync_options']['general']['content_genius_sync_roles'])) {
                $submitted_roles = array_map('sanitize_text_field', wp_unslash($_POST['metasync_options']['general']['content_genius_sync_roles']));
                // A role with no users cannot be synced, and letting it save
                // would only surface later as a failed sync. Reject it here,
                // where the owner can see why and pick a role that has users.
                $empty_roles = self::content_genius_roles_without_users($submitted_roles);
                if ($empty_roles !== array()) {
                    $validation_errors[] = 'Content Genius user sync was not saved. These roles have no users: ' . implode(', ', $empty_roles) . '. Pick roles that have users, or choose All Roles.';
                } else {
                    $metasync_options['general']['content_genius_sync_roles'] = $submitted_roles;
                }
            } else {
                $metasync_options['general']['content_genius_sync_roles'] = array();
            }
        }

        // Breadcrumb settings live on their own admin page, which saves through
        // options.php -> sanitize() rather than this AJAX handler. Only touch
        // them here if the submitted form actually carried breadcrumb fields,
        // otherwise a General-tab save would reset every breadcrumb option.
        if ($general_tab_submitted
            && isset($_POST['metasync_options']['breadcrumbs'])
            && is_array($_POST['metasync_options']['breadcrumbs'])
        ) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each key is sanitised below (bool cast for flags, sanitize_text_field for the separator).
            $breadcrumbs_input = wp_unslash($_POST['metasync_options']['breadcrumbs']);

            if (!isset($metasync_options['breadcrumbs']) || !is_array($metasync_options['breadcrumbs'])) {
                $metasync_options['breadcrumbs'] = array();
            }

            foreach (array('enabled', 'disable_schema', 'show_current_page') as $breadcrumb_flag) {
                if (isset($breadcrumbs_input[$breadcrumb_flag])) {
                    $metasync_options['breadcrumbs'][$breadcrumb_flag] = !empty($breadcrumbs_input[$breadcrumb_flag]);
                }
            }
            // An empty separator (Custom radio selected blank) keeps the
            // stored value instead of rendering a blank gap between links.
            if (isset($breadcrumbs_input['separator'])) {
                $breadcrumb_separator = sanitize_text_field($breadcrumbs_input['separator']);
                if ('' !== $breadcrumb_separator) {
                    $metasync_options['breadcrumbs']['separator'] = $breadcrumb_separator;
                }
            }
            if (isset($breadcrumbs_input['home_label'])) {
                $metasync_options['breadcrumbs']['home_label'] = sanitize_text_field($breadcrumbs_input['home_label']);
            }
            if (isset($breadcrumbs_input['home_url'])) {
                $metasync_options['breadcrumbs']['home_url'] = esc_url_raw($breadcrumbs_input['home_url']);
            }
            if (isset($breadcrumbs_input['prefix_text'])) {
                $metasync_options['breadcrumbs']['prefix_text'] = sanitize_text_field($breadcrumbs_input['prefix_text']);
            }
            if (isset($breadcrumbs_input['archive_label_format'])) {
                $metasync_options['breadcrumbs']['archive_label_format'] = sanitize_text_field($breadcrumbs_input['archive_label_format']);
            }
        }

        // Open Graph / article toggle checkboxes live under common_meta_settings.
        // Unchecked HTML checkboxes are absent from $_POST, so we explicitly
        // write 'false' for any missing toggle to persist opt-outs.
        if ($general_tab_submitted) {
            $og_toggle_fields = [
                'open_graph_meta_tags',
                'facebook_meta_tags',
                'twitter_meta_tags',
                'og_image_dimensions',
                'article_timestamps',
                'article_author',
                'article_section',
                'article_tags',
                'twitter_image_alt',
            ];
            if (!isset($metasync_options['common_meta_settings']) || !is_array($metasync_options['common_meta_settings'])) {
                $metasync_options['common_meta_settings'] = [];
            }
            foreach ($og_toggle_fields as $field) {
                $posted = isset($_POST['metasync_options']['common_meta_settings'][$field])
                    ? sanitize_text_field(wp_unslash($_POST['metasync_options']['common_meta_settings'][$field]))
                    : '';
                $metasync_options['common_meta_settings'][$field] = ($posted === 'true') ? 'true' : 'false';
            }
        }

        if ($general_tab_submitted && isset($_POST['metasync_options']['general']['default_page_builder'])) {
            require_once plugin_dir_path(dirname(__FILE__)) . 'custom-pages/class-metasync-html-to-builder-converter.php';
            $available_builders = Metasync_HTML_To_Builder_Converter::get_available_builders();
            $builder_value = sanitize_text_field(wp_unslash($_POST['metasync_options']['general']['default_page_builder']));
            if (isset($available_builders[$builder_value]) && $available_builders[$builder_value]['detected']) {
                $metasync_options['general']['default_page_builder'] = $builder_value;
            } else {
                $metasync_options['general']['default_page_builder'] = 'gutenberg';
                if (isset($available_builders[$builder_value]) && !$available_builders[$builder_value]['detected']) {
                    /* translators: %s: page builder name. */
                    $validation_errors[] = sprintf(__('Builder "%s" is not detected on this site. Reverted to Gutenberg.', 'metasync'), $available_builders[$builder_value]['label']);
                }
            }
        }

        if ($whitelabel_tab_submitted && isset($_POST['metasync_options']['whitelabel'])) {
            // Values are only previewed from the just-sanitised $metasync_options below; nothing here is stored.
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- preview-only read
            $gp = isset($_POST['metasync_options']['general']) && is_array($_POST['metasync_options']['general']) ? wp_unslash($_POST['metasync_options']['general']) : [];
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- preview-only read
            $wp = isset($_POST['metasync_options']['whitelabel']) && is_array($_POST['metasync_options']['whitelabel']) ? wp_unslash($_POST['metasync_options']['whitelabel']) : [];
            $plugin_name = isset($gp['white_label_plugin_name']) ? trim((string) $gp['white_label_plugin_name']) : '';
            $logo_light = isset($wp['logo_light']) && is_string($wp['logo_light']) ? trim($wp['logo_light']) : '';
            $logo_dark = isset($wp['logo_dark']) && is_string($wp['logo_dark']) ? trim($wp['logo_dark']) : '';
            $author = isset($gp['white_label_plugin_author']) ? trim((string) $gp['white_label_plugin_author']) : '';
            $author_uri = isset($gp['white_label_plugin_author_uri']) ? trim((string) $gp['white_label_plugin_author_uri']) : '';
            $plugin_uri = isset($gp['white_label_plugin_uri']) ? trim((string) $gp['white_label_plugin_uri']) : '';
            $domain = isset($wp['domain']) && is_string($wp['domain']) ? trim($wp['domain']) : '';
            $description = isset($gp['white_label_plugin_description']) && is_string($gp['white_label_plugin_description']) ? trim($gp['white_label_plugin_description']) : '';
            $company_name = isset($wp['company_name']) && is_string($wp['company_name']) ? trim($wp['company_name']) : '';

            $has_core_field = (!empty($plugin_name) || (!empty($logo_light) && filter_var($logo_light, FILTER_VALIDATE_URL)) || (!empty($logo_dark) && filter_var($logo_dark, FILTER_VALIDATE_URL)) || !empty($author) || !empty($company_name));
            $has_optional_only = (!empty($author_uri) || !empty($plugin_uri) || (!empty($domain) && filter_var($domain, FILTER_VALIDATE_URL)) || !empty($description));

            if ($has_optional_only && !$has_core_field) {
                $validation_errors[] = 'Add at least one of: Plugin Name, Logo URL, or Author to save whitelabel settings.';
            }
        }

        // Branding errors block the whole save: an invalid value must never
        // be persisted, and the response carries the field keys so the client
        // can render the error beside each offending input.
        foreach ($branding_errors as $branding_error) {
            $validation_errors[] = $branding_error;
        }

        if (!empty($validation_errors)) {
            $this->force_release_settings_recovery_lock();
            wp_send_json_error([
                'errors' => $validation_errors,
                'field_errors' => $branding_errors,
            ]);
            return;
        }

        // The analytics consent toggle posts at the top level (hidden fallback
        // plus checkbox), not under metasync_options, so persist it here. This
        // is the "turn it off at any time" path promised in the readme.
        // The form always carries the fallback value, so an unrelated save on
        // this tab (e.g. changing the API key) must not count as an explicit
        // decline: only a real change of the checkbox stores a durable,
        // explicit choice. An unchanged value writes nothing and the consent
        // notice stays free to return after its snooze window.
        if ($general_tab_submitted && isset($_POST['metasync_analytics_opt_in'])) {
            $consent = sanitize_key(wp_unslash($_POST['metasync_analytics_opt_in'])) === 'yes' ? 'yes' : 'no';
            if (get_option('metasync_analytics_opt_in', 'no') !== $consent) {
                update_option('metasync_analytics_opt_in', $consent);
                update_option('metasync_analytics_consent_explicit', 'yes');
            }
        }

        $old_options = Metasync::get_option('general') ?? [];

        // White-label branding is persisted twice — into the options and into
        // the physical metasync.php header — so the header update is applied
        // BEFORE any option write. On failure nothing has been persisted and
        // both the file and the stored options still carry the previous
        // branding; the save is rejected instead of ending up inconsistent.
        $branding_headers_written = false;
        $original_plugin_file_content = false;
        $plugin_header_file = Metasync_Activator::plugin_header_file_path();
        if ($general_tab_submitted || $whitelabel_tab_submitted) {
            $original_plugin_file_content = file_get_contents($plugin_header_file);
            $headers_applied = Metasync_Activator::apply_plugin_file_headers_for_save(
                $metasync_options['general'],
                is_array($old_options) ? $old_options : array()
            );
            if ($headers_applied === false) {
                $this->force_release_settings_recovery_lock();
                wp_send_json_error([
                    'errors' => array(
                        'White-label branding could not be written to the plugin file (metasync.php may be read-only or damaged). Nothing was saved; the previous branding is unchanged.',
                    ),
                ]);
                // The return is unreachable in WordPress (wp_send_json_error
                // terminates the request) but keeps the handler safe under the
                // non-terminating stubs the unit tests run with.
                // @phpstan-ignore-next-line deadCode.unreachable
                return;
            }
            if ($headers_applied === true && is_string($original_plugin_file_content)) {
                $branding_headers_written = file_get_contents($plugin_header_file) !== $original_plugin_file_content;
            }
        }

        // Stored value is encrypted at rest (or legacy plaintext/empty). Keep it as-is
        // for preserve/revert, and decrypt a separate copy for plaintext comparison.
        $old_stored_api_key = $old_options['searchatlas_api_key'] ?? '';
        $old_api_key        = Metasync::get_searchatlas_api_key();
        if ( $old_api_key === false ) {
            // Stored key could not be decrypted (salts changed). Treat as no usable key.
            $old_api_key = '';
        }

        $api_key_field_present = isset( $_POST['metasync_options']['general']['searchatlas_api_key'] );
        $api_key_validated     = null;  // null = not checked, true = valid, false = rejected
        $is_connected          = null;
        $api_key_warning       = null;

        // The submitted key arrives as plaintext; capture it for comparison before
        // encrypting it for storage. When the field is absent, preserve the existing
        // encrypted value untouched so a normal settings save never disturbs the key.
        $proposed_new_api_key = $api_key_field_present ? ( $metasync_options['general']['searchatlas_api_key'] ?? '' ) : '';
        if ( $api_key_field_present ) {
            // encrypt_api_key('') === '' so this also handles key removal.
            $metasync_options['general']['searchatlas_api_key'] = Metasync::encrypt_api_key( $proposed_new_api_key );
        } else {
            $metasync_options['general']['searchatlas_api_key'] = $old_stored_api_key;
        }

        // When the API key changes, save it first, then POST heartbeat to register
        // the WPWebsiteHeartbeat row on the backend, then GET ping to verify.
        // The old flow did GET ping first, which failed because the row didn't exist yet.
        if ( $api_key_field_present && $proposed_new_api_key !== '' && $proposed_new_api_key !== $old_api_key ) {
            // Step 1: Save the new (encrypted) key so SyncCustomerParams can use it
            Metasync::set_option($metasync_options);
            Metasync::invalidate_api_key_cache();

            // Step 2: POST heartbeat to register the site (creates WPWebsiteHeartbeat row)
            $sync_request = new Metasync_Sync_Requests();
            $sync_response = $sync_request->SyncCustomerParams();
            $sync_status = Metasync_Sync_Requests::get_response_code($sync_response);

            if ( $sync_status == 200 ) {
                // Step 3: GET ping to verify registration succeeded
                $ping = Metasync_Heartbeat_Manager::instance()->validate_api_key( $proposed_new_api_key );

                if ( $ping['connected'] === true ) {
                    $api_key_validated = true;
                    $is_connected      = true;
                    // Trusted ping flow: only a real UUID is stored. The
                    // form itself can no longer submit this field, so this ping is
                    // one of the few remaining sanctioned write paths for it.
                    if ( ! empty( $ping['otto_pixel_uuid'] ) && Metasync::is_valid_uuid( $ping['otto_pixel_uuid'] ) ) {
                        $existing_uuid = $metasync_options['general']['otto_pixel_uuid'] ?? '';
                        if ( empty( $existing_uuid ) || $existing_uuid !== $ping['otto_pixel_uuid'] ) {
                            $metasync_options['general']['otto_pixel_uuid'] = sanitize_text_field( $ping['otto_pixel_uuid'] );
                            Metasync::set_option($metasync_options);
                        }
                    } elseif ( ! empty( $ping['otto_pixel_uuid'] ) ) {
                        error_log('MetaSync: ignoring invalid otto_pixel_uuid from connection ping (not a UUID)');
                    }
                } else {
                    // POST succeeded but ping didn't confirm — keep the key, warn user
                    $api_key_validated = true;
                    $is_connected      = true;
                    $api_key_warning = 'API key saved and heartbeat sent. Connection verification will complete on the next heartbeat.';
                }
            } elseif ( is_wp_error($sync_response) ) {
                // Network error during POST — keep the key, warn user
                $api_key_warning = 'Could not register with the server (network error). The key was saved — it will be verified on the next heartbeat.';
            } else {
                // POST returned non-200 — the key is likely invalid, revert to the
                // previously stored (already-encrypted) value.
                $metasync_options['general']['searchatlas_api_key'] = $old_stored_api_key;
                Metasync::set_option($metasync_options);
                Metasync::invalidate_api_key_cache();
                $api_key_validated = false;
                $is_connected      = false;
                $api_key_warning   = empty( $old_api_key )
                    ? 'The API key could not be verified. Please check it and try again.'
                    : 'The API key could not be verified. Your API key has been reverted to the previously saved key.';
            }
        } else {
            // Key unchanged, removed, or field absent — just save options.
            // $metasync_options already holds the correct stored value: the
            // re-encrypted submission (present) or the preserved encrypted value
            // (absent); removal stored encrypt_api_key('') === ''.
            Metasync::set_option($metasync_options);
            Metasync::invalidate_api_key_cache();
        }

        // Update connection state immediately when validated
        if ( $api_key_validated === true ) {
            update_option( 'metasync_last_known_connection_state', true );
            set_transient( 'metasync_heartbeat_status_cache', [
                'status'       => true,
                'timestamp'    => time(),
                'cached_until' => time() + 300,
                'updated_by'   => 'manual_save_ping_connected',
            ], 300 );
        }

        // Compare decrypted plaintext values — the stored value is ciphertext.
        Metasync::invalidate_api_key_cache();
        $new_api_key = Metasync::get_searchatlas_api_key();
        if ( $new_api_key === false ) {
            $new_api_key = '';
        }

        $api_key_changed = $old_api_key !== $new_api_key;
        $api_key_added = empty($old_api_key) && !empty($new_api_key);
        $api_key_removed = !empty($old_api_key) && empty($new_api_key);

        if ( $api_key_removed ) {
            Metasync_PostHog::feature('searchatlas_disconnected', array(
                'method' => 'key_removed',
                'was_connected' => true,
            ));
        }

        if ( $api_key_validated === true ) {
            # Use current_time('mysql') so the value is consistent with the
            # cron heartbeat writer and renders correctly via time_elapsed_string.
            $send_auth_token_timestamp = Metasync::get_option();
            $send_auth_token_timestamp['general']['send_auth_token_timestamp'] = current_time('mysql');
            Metasync::set_option($send_auth_token_timestamp);

            Metasync_Heartbeat_Manager::instance()->maybe_schedule_heartbeat_cron();
            do_action('metasync_trigger_immediate_heartbeat', 'Manual API key update - validated via ping');
        } elseif ( ! $api_key_changed && ! self::synced_options_changed( $options_before_save, Metasync::get_option() ) ) {
            // Nothing the platform syncs changed (key and every saved value are
            // identical), so skip the blocking customer sync and leave the
            // last-sync timestamp alone. A real sync only happens when a value changed.
        } else {
            // Key changed or removed, or a saved value changed — run the sync
            $sync_request = new Metasync_Sync_Requests();
            $response = $sync_request->SyncCustomerParams();
            $responseCode = Metasync_Sync_Requests::get_response_code($response);

            if ($responseCode == 200) {
                # Use current_time('mysql') for consistency with cron heartbeat.
                $send_auth_token_timestamp = Metasync::get_option();
                $send_auth_token_timestamp['general']['send_auth_token_timestamp'] = current_time('mysql');
                Metasync::set_option($send_auth_token_timestamp);

                if ($api_key_added) {
                    Metasync_Heartbeat_Manager::instance()->maybe_schedule_heartbeat_cron();
                    do_action('metasync_trigger_immediate_heartbeat', 'Manual API key update - new key added');
                } elseif ($api_key_removed) {
                    Metasync_Heartbeat_Manager::instance()->unschedule_heartbeat_cron();
                    delete_transient('metasync_heartbeat_status_cache');
                } elseif ($api_key_changed && !empty($new_api_key)) {
                    do_action('metasync_trigger_immediate_heartbeat', 'Manual API key update - key changed');
                }
            }
        }

        // The submitted white-label section is applied from here on; the
        // flag decision resumes with the write that carries it.
        self::defer_whitelabel_flag_decision(false);

        if (isset($_POST['metasync_options']['whitelabel'])) {

            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every stored key below is validated/sanitised (FILTER_VALIDATE_URL + esc_url_raw for logos, sanitize_* for text).
            $whitelabel_data = wp_unslash($_POST['metasync_options']['whitelabel']);
            $existing_whitelabel = $metasync_options['whitelabel'] ?? [];

            // The settings form never submits the legacy `logo` key (the UI
            // renders only logo_light/logo_dark), but an imported white-label
            // package can leave a stale value there — and the logo_light and
            // logo_dark readers fall back to it. Clearing the visible logo
            // fields must therefore clear the legacy key too, or the previous
            // branding survives an intentional clear. A submitted non-empty
            // logo (legacy client or a future input) still wins. Restricted
            // to a White Label tab submit (or an explicit submitted value):
            // a request from another client posting a single whitelabel key
            // must not wipe the stored legacy logo.
            $submitted_logo = isset($whitelabel_data['logo']) && is_string($whitelabel_data['logo']) ? trim($whitelabel_data['logo']) : '';
            if ($whitelabel_tab_submitted || $submitted_logo !== '') {
                if ($submitted_logo !== '' && filter_var($submitted_logo, FILTER_VALIDATE_URL)) {
                    $metasync_options['whitelabel']['logo'] = esc_url_raw($submitted_logo);
                } else {
                    $metasync_options['whitelabel']['logo'] = '';
                }
            }

            if (isset($whitelabel_data['logo_light'])) {
                $logo_light_value = is_string($whitelabel_data['logo_light']) ? trim($whitelabel_data['logo_light']) : '';

                if (!empty($logo_light_value) && filter_var($logo_light_value, FILTER_VALIDATE_URL)) {
                    $metasync_options['whitelabel']['logo_light'] = esc_url_raw($logo_light_value);
                } else {
                    $metasync_options['whitelabel']['logo_light'] = '';
                }
            }

            if (isset($whitelabel_data['logo_dark'])) {
                $logo_dark_value = is_string($whitelabel_data['logo_dark']) ? trim($whitelabel_data['logo_dark']) : '';

                if (!empty($logo_dark_value) && filter_var($logo_dark_value, FILTER_VALIDATE_URL)) {
                    $metasync_options['whitelabel']['logo_dark'] = esc_url_raw($logo_dark_value);
                } else {
                    $metasync_options['whitelabel']['logo_dark'] = '';
                }
            }

            if (isset($whitelabel_data['domain'])) {
                $domain_value = is_string($whitelabel_data['domain']) ? trim($whitelabel_data['domain']) : '';
                if (!empty($domain_value) && filter_var($domain_value, FILTER_VALIDATE_URL)) {
                    $metasync_options['whitelabel']['domain'] = esc_url_raw($domain_value);
                } else {
                    $metasync_options['whitelabel']['domain'] = '';
                }
            }

            // The company name is branding content: an empty submit is an
            // intentional clear and must persist as '' so the menu title and
            // dashboard links fall back to the standard plugin name instead of
            // keeping a previously imported name alive. String-aware so a
            // crafted non-scalar payload cannot produce an "Array" value, and
            // capped at the 100 characters the field documents. Like the
            // legacy-logo clear, only a White Label tab submit may set it.
            if ($whitelabel_tab_submitted && isset($whitelabel_data['company_name'])) {
                $company_name_raw = $whitelabel_data['company_name'];
                if (is_string($company_name_raw)) {
                    $company_name_clean = sanitize_text_field(trim($company_name_raw));
                    $metasync_options['whitelabel']['company_name'] = function_exists('mb_substr') ? mb_substr($company_name_clean, 0, 100) : substr($company_name_clean, 0, 100);
                } else {
                    $metasync_options['whitelabel']['company_name'] = '';
                }
            }

            if (isset($whitelabel_data['settings_password']) || isset($whitelabel_data['settings_password_remove'])) {
                $password_value = isset($whitelabel_data['settings_password']) ? (string) $whitelabel_data['settings_password'] : '';

                $hide_settings_enabled = isset($whitelabel_data['hide_settings']) && $whitelabel_data['hide_settings'] == '1';
                $remove_requested = !empty($whitelabel_data['settings_password_remove']);
                // The removal control is an instruction, not stored data.
                unset($whitelabel_data['settings_password_remove']);

                if ($remove_requested && $password_value === '') {
                    // Explicit removal control: clear the stored password.
                    // Keep the control in the assembled array so the
                    // re-entrant sanitize() run (update_option applies it)
                    // sees the removal intent instead of treating the now
                    // empty value as "keep the current password"; the
                    // sanitizer strips the key before persisting.
                    $metasync_options['whitelabel']['settings_password'] = '';
                    $metasync_options['whitelabel']['settings_password_remove'] = '1';
                } elseif ($password_value === '') {
                    // Empty submit keeps the current password: the field is
                    // never prefilled (only its one-way hash exists at rest)
                    // and the JavaScript save path follows the same rule.
                    if (isset($existing_whitelabel['settings_password'])) {
                        $metasync_options['whitelabel']['settings_password'] = $existing_whitelabel['settings_password'];
                    }
                } elseif (Metasync::is_valid_whitelabel_password_representation($password_value)
                    && self::$allow_recovery_password_write) {
                    // Trusted in-request writers hash before they write and
                    // hold the recovery authorization (see the sanitize-path
                    // comment above): this run is the re-entry through
                    // sanitize_option_metasync_options inside update_option.
                    $metasync_options['whitelabel']['settings_password'] = $password_value;
                } elseif (Metasync::is_valid_whitelabel_password_representation($password_value)
                    && $password_value === (string) ($existing_whitelabel['settings_password'] ?? '')) {
                    // Byte-identical re-save of the stored representation.
                    $metasync_options['whitelabel']['settings_password'] = $password_value;
                } elseif (strpos($password_value, 'hash_v1:') === 0 || strpos($password_value, 'enc_v1:') === 0) {
                    $metasync_options['whitelabel']['settings_password'] = $existing_whitelabel['settings_password'] ?? '';
                    $whitelabel_errors['settings_password'] = 'Unable to save this password. Please choose a different password.';
                } else {
                    $hashed_password = Metasync::hash_whitelabel_password($password_value);
                    if (Metasync::is_whitelabel_password_hash($hashed_password) && !hash_equals($password_value, $hashed_password)) {
                        $metasync_options['whitelabel']['settings_password'] = $hashed_password;
                    } else {
                        $metasync_options['whitelabel']['settings_password'] = $existing_whitelabel['settings_password'] ?? '';
                        $whitelabel_errors['settings_password'] = 'Unable to securely save the password. Please choose a different password.';
                    }
                }
            } else {
                if (isset($existing_whitelabel['settings_password'])) {
                    $metasync_options['whitelabel']['settings_password'] = $existing_whitelabel['settings_password'];
                }
            }

            if (isset($whitelabel_data['hide_settings'])) {
                $metasync_options['whitelabel']['hide_settings'] = filter_var($whitelabel_data['hide_settings'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
            } else {
                $metasync_options['whitelabel']['hide_settings'] = 0;
            }

            if (isset($whitelabel_data['recovery_email'])) {
                $recovery_email = trim($whitelabel_data['recovery_email']);
                if (!empty($recovery_email)) {
                    $sanitized_email = sanitize_email($recovery_email);
                    if (is_email($sanitized_email)) {
                        $metasync_options['whitelabel']['recovery_email'] = $sanitized_email;
                    }
                } else {
                    $metasync_options['whitelabel']['recovery_email'] = '';
                }
            } else {
                if (isset($existing_whitelabel['recovery_email'])) {
                    $metasync_options['whitelabel']['recovery_email'] = $existing_whitelabel['recovery_email'];
                }
            }

            $stored_password = $metasync_options['whitelabel']['settings_password'] ?? '';
            $has_password = is_string($stored_password) && $stored_password !== '';
            $has_recovery_email = !empty($metasync_options['whitelabel']['recovery_email']);
            if ($has_password && !$has_recovery_email) {
                $metasync_options['whitelabel']['settings_password'] = '';
            }

            if (isset($whitelabel_data['access_control'])) {
                // Import path: do not record a settings error (this is not
                // options.php). An incomplete Restricted selection keeps the
                // previous feature config inside the sanitizer; surface that
                // rejection here so the import response is visible. Valid
                // features in the same payload are still updated.
                $submitted_access_control = is_array($whitelabel_data['access_control'])
                    ? $whitelabel_data['access_control']
                    : array();
                $sanitized_access_control = Metasync_Access_Control::sanitize_access_control($submitted_access_control, false);
                foreach ($submitted_access_control as $feature_key => $submitted_feature) {
                    if (!is_array($submitted_feature) || empty($submitted_feature['enabled'])) {
                        continue;
                    }
                    $submitted_type = isset($submitted_feature['type']) ? $submitted_feature['type'] : '';
                    $roles = isset($submitted_feature['allowed_roles']) && is_array($submitted_feature['allowed_roles'])
                        ? array_filter($submitted_feature['allowed_roles'], static function ($role) {
                            return strlen((string) $role) > 0;
                        })
                        : array();
                    $users = isset($submitted_feature['allowed_users']) && is_array($submitted_feature['allowed_users'])
                        ? array_filter(array_map('intval', $submitted_feature['allowed_users']))
                        : array();
                    $incomplete = !in_array($submitted_type, array('all', 'role', 'user', 'none'), true)
                        || ($submitted_type === 'role' && empty($roles))
                        || ($submitted_type === 'user' && empty($users));
                    if ($incomplete) {
                        $whitelabel_errors['access_control'] = 'The restricted selection was incomplete. The previous access control was kept.';
                        break;
                    }
                }
                $metasync_options['whitelabel']['access_control'] = $sanitized_access_control;
            }

            $stored_password = $metasync_options['whitelabel']['settings_password'] ?? '';
            if (!empty($metasync_options['whitelabel']['hide_settings'])
                && (!is_string($stored_password) || $stored_password === '')) {
                $metasync_options['whitelabel']['hide_settings'] = 0;
            }

            // Sanitize quick_links (up to 5 entries). Cleared rows must
            // persist through the normal JavaScript save exactly like a
            // no-JS submit, and their absence must not block the flag
            // decision with stale links.
            if (isset($whitelabel_data['quick_links'])) {
                $metasync_options['whitelabel']['quick_links'] = self::sanitize_quick_links($whitelabel_data['quick_links']);
            } else {
                if (isset($existing_whitelabel['quick_links'])) {
                    $metasync_options['whitelabel']['quick_links'] = $existing_whitelabel['quick_links'];
                }
            }

            // Sanitize color palette
            if (isset($whitelabel_data['color_palette']) && is_array($whitelabel_data['color_palette'])) {
                $allowed_vars = array(
                    'dashboard-bg', 'dashboard-card-bg', 'dashboard-card-hover',
                    'dashboard-text-primary', 'dashboard-text-secondary',
                    'dashboard-accent', 'dashboard-accent-hover',
                    'dashboard-success', 'dashboard-warning', 'dashboard-error',
                    'dashboard-border',
                    'dashboard-gradient-primary-from', 'dashboard-gradient-primary-to',
                    'dashboard-gradient-accent-from', 'dashboard-gradient-accent-to'
                );
                $sanitized_palette = array();
                foreach (array('dark', 'light') as $theme_key) {
                    if (isset($whitelabel_data['color_palette'][$theme_key]) && is_array($whitelabel_data['color_palette'][$theme_key])) {
                        $sanitized_palette[$theme_key] = array();
                        foreach ($whitelabel_data['color_palette'][$theme_key] as $var_name => $color_value) {
                            if (in_array($var_name, $allowed_vars, true)) {
                                $color_value = trim(sanitize_text_field($color_value));
                                if ($color_value !== '' && preg_match('/^#[0-9a-fA-F]{3,8}$/', $color_value)) {
                                    $sanitized_palette[$theme_key][$var_name] = $color_value;
                                }
                            }
                        }
                    }
                }
                $metasync_options['whitelabel']['color_palette'] = $sanitized_palette;
            } else {
                if (isset($existing_whitelabel['color_palette'])) {
                    $metasync_options['whitelabel']['color_palette'] = $existing_whitelabel['color_palette'];
                }
            }

            // A White Label tab save owns the presentation flag (see the
            // matching block in sanitize(): clear-everything turns it off,
            // saving a company name turns it on, anything else leaves the
            // flag as stored). Gated to the White Label tab for the same
            // reason: only a real form submit may decide the flag. The
            // assembled $metasync_options is the final state of this write,
            // so general-section branding counts exactly as stored here.
            // Like sanitize(), the re-arm requires the submitted company
            // name to differ from the stored one.
            // Company Name remains a supported backend/import key, but is not
            // exposed in the settings UI. If every visible branding control is
            // clear, remove any stale hidden company identity as part of the
            // same clear-all operation.
            if ($whitelabel_tab_submitted
                && !array_key_exists('company_name', $whitelabel_data)
                && !self::whitelabel_has_visible_branding_content(
                    $metasync_options['whitelabel'],
                    $metasync_options['general']
                )) {
                $metasync_options['whitelabel']['company_name'] = '';
            }

            if ($whitelabel_tab_submitted) {
                if (isset($metasync_options['whitelabel']['is_whitelabel'])
                    && $metasync_options['whitelabel']['is_whitelabel'] === true
                    && !self::whitelabel_has_branding_content(
                        $metasync_options['whitelabel'],
                        $metasync_options['general']
                    )) {
                    $metasync_options['whitelabel']['is_whitelabel'] = false;
                } elseif (self::value_is_nonempty_string($metasync_options['whitelabel']['company_name'] ?? null)
                    && $metasync_options['whitelabel']['company_name'] !== (string) ($existing_whitelabel['company_name'] ?? '')) {
                    $metasync_options['whitelabel']['is_whitelabel'] = true;
                }
            }

            $metasync_options['whitelabel']['updated_at'] = time();

            // The password value assembled above is the final at-rest
            // representation (hash, '' after an explicit removal, or the
            // kept stored value). This update_option re-enters sanitize()
            // through the sanitize_option filter; authorize the write so
            // the freshly salted hash passes through unchanged.
            Metasync_Settings_Registration::authorize_recovery_password_write(true);
            try {
                Metasync::set_option($metasync_options);
            } finally {
                Metasync_Settings_Registration::authorize_recovery_password_write(false);
            }

        }

        $redirect_url = isset($_GET['tab']) ?
                        admin_url('admin.php?page=' . Metasync_Admin::$page_slug . '-settings&tab=' . sanitize_text_field(wp_unslash($_GET['tab']))) :
                        admin_url('admin.php?page=' . Metasync_Admin::$page_slug . '-settings');

        // Also save edge cache settings if present in the payload (section renders inside this form)
        if (class_exists('Metasync_Edge_Cache_Settings')) {
            Metasync_Edge_Cache_Settings::save_from_post();
        }

        if ($general_tab_submitted && isset($_POST['metasync_llms_txt_settings'])) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised by sanitize_llms_txt_settings() before storage.
            $llms_input = wp_unslash($_POST['metasync_llms_txt_settings']);
            if (is_array($llms_input)) {
                update_option('metasync_llms_txt_settings', $this->sanitize_llms_txt_settings($llms_input));
            }
        }

        // The plugin file already carries the new branding; confirm the
        // options write landed the same values. On divergence, roll the file
        // back to the captured content so the Plugins screen never shows
        // branding the stored options contradict, and report the save as
        // rejected rather than a success.
        if ($branding_headers_written) {
            $stored_branding = Metasync::get_option('general');
            $stored_branding = is_array($stored_branding) ? $stored_branding : array();
            $proposed_branding = $metasync_options['general'];
            foreach (Metasync_Activator::BRANDING_HEADER_FIELDS as $branding_key) {
                if ((string) ($stored_branding[$branding_key] ?? '') !== (string) ($proposed_branding[$branding_key] ?? '')) {
                    $restored = Metasync_Activator::restore_plugin_file_content($plugin_header_file, $original_plugin_file_content);
                    $this->force_release_settings_recovery_lock();
                    wp_send_json_error([
                        'errors' => array(
                            $restored
                                ? 'White-label branding could not be saved. The previous settings and plugin branding were left unchanged.'
                                : 'White-label branding could not be saved and the plugin file branding could not be rolled back (metasync.php may be read-only). Re-save once the file is writable so the plugin header matches the stored settings.',
                        ),
                    ]);
                    // The return is unreachable in WordPress (wp_send_json_error
                    // terminates the request) but keeps the handler safe under the
                    // non-terminating stubs the unit tests run with.
                    // @phpstan-ignore-next-line deadCode.unreachable
                    return;
                }
            }
        }

        $response_payload = array(
            'message'      => 'Settings saved successfully!',
            'redirect_url' => $redirect_url,
        );

        // Per-field whitelabel validation issues (non-blocking): the save succeeded for all
        // other fields, but the user must be told which values were rejected.
        if (!empty($whitelabel_errors)) {
            $response_payload['whitelabel_errors'] = $whitelabel_errors;
        }

        // Final slug after sanitization so the client redirects to the page WP actually
        // registered, even when the submitted value was cleaned up.
        if (isset($_POST['metasync_options']['general']['white_label_plugin_menu_slug'])) {
            $response_payload['saved_menu_slug'] = $metasync_options['general']['white_label_plugin_menu_slug'] ?? '';
        }

        if ( $api_key_field_present && $proposed_new_api_key !== '' && $proposed_new_api_key !== $old_api_key ) {
            if ( $api_key_validated !== null ) {
                $response_payload['api_key_validated'] = $api_key_validated;
                $response_payload['is_connected']      = $is_connected;
            }
            if ( $api_key_warning !== null ) {
                $response_payload['warning'] = $api_key_warning;
            }
            // Note: the previous key is intentionally NOT returned. The key is now
            // managed via one-click auth and shown masked, so the cleartext value
            // must never be sent to the browser.
        } elseif ( $api_key_field_present && $proposed_new_api_key === '' && $old_api_key !== '' ) {
            $response_payload['api_key_removed'] = true;
            $response_payload['warning'] = 'The API key has been removed. The plugin will no longer sync with the server.';
        }

        delete_transient('metasync_otto_js_detected');

        $this->force_release_settings_recovery_lock();

        wp_send_json_success( $response_payload );
    }

    /**
     * AJAX handler for saving execution settings.
     *
     * Moved from Metasync_Admin – the admin class now delegates here.
     */
    public function ajax_save_execution_settings()
    {
        $execution_nonce = isset($_POST['execution_settings_nonce']) ? sanitize_text_field(wp_unslash($_POST['execution_settings_nonce'])) : '';
        if (!wp_verify_nonce($execution_nonce, 'metasync_execution_settings_nonce')) {
            wp_send_json_error(array('message' => 'Invalid security token. Please refresh the page and try again.'));
            return;
        }

        if (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error(array('message' => 'Insufficient permissions to save settings.'));
            return;
        }

        $existing_settings = get_option('metasync_execution_settings', array());

        $settings = array(
            'max_execution_time' => isset($_POST['max_execution_time']) ? absint($_POST['max_execution_time']) : 30,
            'max_memory_limit' => isset($_POST['max_memory_limit']) ? absint($_POST['max_memory_limit']) : 256,
            'log_batch_size' => isset($_POST['log_batch_size']) ? absint($_POST['log_batch_size']) : 1000,
            'action_scheduler_batches' => isset($_POST['action_scheduler_batches']) ? absint($_POST['action_scheduler_batches']) : 1,
            'otto_rate_limit' => isset($_POST['otto_rate_limit']) ? absint($_POST['otto_rate_limit']) : 10,
            'otto_cache_ttl' => isset($existing_settings['otto_cache_ttl']) ? absint($existing_settings['otto_cache_ttl']) : 30,
            'queue_cleanup_days' => isset($_POST['queue_cleanup_days']) ? absint($_POST['queue_cleanup_days']) : 31,
            // Preserved from storage when the posted form predates this field;
            // an explicitly emptied field means "back to default", not the
            // most aggressive cutoff.
            'otto_max_buffer_level' => isset($_POST['otto_max_buffer_level'])
                ? (($_POST['otto_max_buffer_level'] === '') ? 5 : absint($_POST['otto_max_buffer_level']))
                : (isset($existing_settings['otto_max_buffer_level']) ? absint($existing_settings['otto_max_buffer_level']) : 5)
        );

        $server_limits = Metasync_Settings_Fields::instance()->get_server_limits();

        if ($settings['max_execution_time'] < 1 || $settings['max_execution_time'] > 300) {
            wp_send_json_error(array('message' => 'Max Execution Time must be between 1 and 300 seconds.'));
            return;
        }

        if ((int)$server_limits['max_execution_time_raw'] !== -1 && (int)$settings['max_execution_time'] > (int)$server_limits['max_execution_time_raw']) {
            wp_send_json_error(array('message' => sprintf('Max Execution Time exceeds server limit of %d seconds. Please reduce the value.', (int)$server_limits['max_execution_time_raw'])));
            return;
        }

        $can_change_memory = Metasync_Settings_Fields::instance()->can_change_memory_limit();
        $memory_range = Metasync_Settings_Fields::instance()->get_memory_limit_allowed_range();
        if ($can_change_memory && $settings['max_memory_limit'] < $memory_range['min']) {
            wp_send_json_error(array('message' => sprintf('Max Memory Limit must be at least %d MB.', $memory_range['min'])));
            return;
        }

        if ($can_change_memory && $memory_range['max'] !== null && $settings['max_memory_limit'] > $memory_range['max']) {
            wp_send_json_error(array('message' => sprintf('Max Memory Limit must be between %d and %d MB.', $memory_range['min'], $memory_range['max'])));
            return;
        }

        if (!$can_change_memory) {
            $settings['max_memory_limit'] = isset($existing_settings['max_memory_limit'])
                ? $existing_settings['max_memory_limit']
                : 256;
        }

        if ($settings['log_batch_size'] < 100 || $settings['log_batch_size'] > 5000) {
            wp_send_json_error(array('message' => 'Log Batch Size must be between 100 and 5000 lines.'));
            return;
        }

        if ($settings['action_scheduler_batches'] < 1 || $settings['action_scheduler_batches'] > 10) {
            wp_send_json_error(array('message' => 'Action Scheduler Concurrent Batches must be between 1 and 10.'));
            return;
        }

        if ($settings['otto_rate_limit'] < 1 || $settings['otto_rate_limit'] > 60) {
            wp_send_json_error(array('message' => 'OTTO API Calls Per Minute must be between 1 and 60.'));
            return;
        }

        if ($settings['queue_cleanup_days'] < 7 || $settings['queue_cleanup_days'] > 90) {
            wp_send_json_error(array('message' => 'Queue Auto-Cleanup Days must be between 7 and 90 days.'));
            return;
        }

        if ($settings['otto_max_buffer_level'] < 1 || $settings['otto_max_buffer_level'] > 20) {
            wp_send_json_error(array('message' => 'Buffer Compatibility Limit must be between 1 and 20.'));
            return;
        }

        // update_option() returns false both on real failure AND when the
        // submitted values are identical to what's already stored (a no-op
        // write). An unchanged save is not an error, so short-circuit to
        // success when nothing actually changed. This also covers the case
        // where the form fires twice in quick succession: the second request
        // sees no change and would otherwise report a spurious failure.
        if ($settings == $existing_settings) {
            wp_send_json_success(array(
                'message' => 'Execution settings saved successfully!'
            ));
            return;
        }

        $saved = update_option('metasync_execution_settings', $settings);

        if ($saved !== false) {
            wp_send_json_success(array(
                'message' => 'Execution settings saved successfully!'
            ));
        } else {
            wp_send_json_error(array('message' => 'Failed to save settings. Please try again.'));
        }
    }

    # ------------------------------------------------------------------
    #  Headless Mode settings on the Advanced tab
    # ------------------------------------------------------------------
    #  Metasync_Headless_Config is the only sanitiser for these four values.
    #  Nothing here validates a domain, a policy or a prefix — it collects
    #  what was submitted, hands it to update_settings(), and then shows back
    #  whatever that stored, so a value the sanitiser refused reads as refused
    #  instead of being echoed back as though it saved.
    # ------------------------------------------------------------------

    /**
     * Field prefix shared by every control in the Headless Mode block.
     *
     * The controls sit inside the Advanced tab's outer form, which posts to
     * options.php. Naming them outside `metasync_options[...]` keeps them out
     * of sanitize() entirely, so an unrelated save of that form can neither
     * store them unsanitised nor clear them.
     */
    const HEADLESS_FIELD_PREFIX = 'metasync_headless_';

    /**
     * Nonce action and request field for the Headless Mode save.
     */
    const HEADLESS_NONCE_ACTION = 'metasync_headless_settings_nonce';
    const HEADLESS_NONCE_FIELD  = 'headless_settings_nonce';

    /**
     * Render the Headless Mode section of the Advanced settings accordion.
     *
     * Values come from Metasync_Headless_Config::get_settings(), which is the
     * sanitised stored state rather than anything the operator typed.
     *
     * @return void
     */
    public function render_headless_mode_section()
    {
        $settings = Metasync_Headless_Config::get_settings();
        $enabled  = !empty($settings['enabled']);
        $active   = Metasync_Headless_Config::is_active();
        $prefix   = self::HEADLESS_FIELD_PREFIX;

        $policy_labels = array(
            Metasync_Headless_Config::SLASH_PRESERVE => 'Preserve — hand back whatever WordPress produced (default)',
            Metasync_Headless_Config::SLASH_STRIP    => 'Strip — no trailing slash',
            Metasync_Headless_Config::SLASH_ADD      => 'Add — always end with a trailing slash',
        );
        ?>
        <div style="background: var(--dashboard-card-bg); padding: 20px; border-radius: 8px;">
            <p style="color: var(--dashboard-text-secondary); margin: 0 0 20px 0;">
                Headless Mode describes a separate frontend that serves the public site, so this plugin can build
                URLs on that host instead of this one. With the mode off nothing here changes how the site behaves.
            </p>

            <div style="background: rgba(59, 130, 246, 0.1); border: 1px solid rgba(59, 130, 246, 0.3); border-radius: 8px; padding: 16px; margin-bottom: 20px;">
                <p style="color: var(--dashboard-text-secondary); margin: 0;">
                    Headless Mode is for sites where WordPress manages content and a separate frontend serves the public pages.
                    Set the public frontend URL below, then choose how <?php echo esc_html(Metasync::get_effective_plugin_name()); ?> should build those public URLs.
                </p>
            </div>

            <div id="metasync-headless-settings-message" style="display: none; margin-bottom: 20px;"></div>

            <form id="metasync-headless-settings-form" method="post" data-headless-active="<?php echo $active ? '1' : '0'; ?>">
                <?php wp_nonce_field(self::HEADLESS_NONCE_ACTION, self::HEADLESS_NONCE_FIELD); ?>

                <div style="background: var(--dashboard-card-bg-alt, rgba(255,255,255,0.05)); border: 1px solid var(--dashboard-border); border-radius: 8px; padding: 20px; margin-bottom: 20px;">
                    <label for="<?php echo esc_attr($prefix . 'enabled'); ?>" style="display: flex; align-items: center; gap: 10px; color: var(--dashboard-text-primary); font-weight: 500; cursor: pointer;">
                        <?php
                        # Hidden field first, checkbox second, same name. An unchecked
                        # checkbox posts nothing at all, and normalize() reads an absent
                        # `enabled` key as false — so without this pair, a submission that
                        # simply did not include the checkbox would switch the mode off as
                        # a side effect. With it, "off" arrives as an explicit 0.
                        ?>
                        <input type="hidden" name="<?php echo esc_attr($prefix . 'enabled'); ?>" value="0" />
                        <input type="checkbox"
                               id="<?php echo esc_attr($prefix . 'enabled'); ?>"
                               name="<?php echo esc_attr($prefix . 'enabled'); ?>"
                               value="1"
                               style="width: 18px; height: 18px; cursor: pointer;"
                               <?php checked($enabled, true); ?> />
                        <span>Enable Headless Mode</span>
                    </label>

                    <div style="background: rgba(245, 158, 11, 0.1); border: 1px solid rgba(245, 158, 11, 0.3); border-radius: 8px; padding: 16px; margin: 16px 0 0 0;">
                        <p style="color: var(--dashboard-text-secondary); margin: 0; font-size: 13px;">
                            <strong style="color: var(--dashboard-warning, #f59e0b);">Changing this can affect your public frontend.</strong><br />
                            When Headless Mode is active, the GraphQL SEO field and generated URLs follow the settings below.
                            Coordinate with whoever maintains the frontend before disabling it or changing its public URL.
                        </p>
                    </div>

                    <p style="color: var(--dashboard-text-secondary); font-size: 12px; margin: 12px 0 0 0;">
                        Current state:
                        <strong style="color: var(--dashboard-text-primary);"><?php echo $enabled ? 'enabled' : 'disabled'; ?></strong><?php
                        if ($enabled && !$active) {
                            ?> &mdash; but not yet in effect: a frontend domain is required before any headless URL can be built.<?php
                        }
                        ?>
                    </p>
                </div>

                <div style="background: var(--dashboard-card-bg-alt, rgba(255,255,255,0.05)); border: 1px solid var(--dashboard-border); border-radius: 8px; padding: 20px; margin-bottom: 20px;">
                    <div style="margin-bottom: 24px;">
                        <label for="<?php echo esc_attr($prefix . 'frontend_domain'); ?>" style="display: block; color: var(--dashboard-text-primary); margin-bottom: 8px; font-weight: 500;">
                            Public frontend URL:
                        </label>
                        <input type="url"
                               id="<?php echo esc_attr($prefix . 'frontend_domain'); ?>"
                               name="<?php echo esc_attr($prefix . 'frontend_domain'); ?>"
                               value="<?php echo esc_attr($settings['frontend_domain']); ?>"
                               placeholder="https://www.example.com"
                               style="width: 100%; max-width: 420px; padding: 8px; border: 1px solid var(--dashboard-border); border-radius: 6px; background: var(--dashboard-card-bg); color: var(--dashboard-text-primary);" />
                        <p style="color: var(--dashboard-text-secondary); font-size: 12px; margin: 4px 0 0 0;">
                            Scheme and host only &mdash; for example <code>https://www.example.com</code>. A path is
                            refused: <code>https://example.com/blog</code> will not save, because only per-post-type
                            prefixes exist and a shared path segment could never be put back on terms, archives or
                            the homepage. Use a path prefix below instead. A bare host is treated as https.
                        </p>
                    </div>

                    <div style="margin-bottom: 24px;">
                        <label for="<?php echo esc_attr($prefix . 'slash_policy'); ?>" style="display: block; color: var(--dashboard-text-primary); margin-bottom: 8px; font-weight: 500;">
                            Trailing Slash Policy:
                        </label>
                        <select id="<?php echo esc_attr($prefix . 'slash_policy'); ?>"
                                name="<?php echo esc_attr($prefix . 'slash_policy'); ?>"
                                style="max-width: 420px; padding: 8px; border: 1px solid var(--dashboard-border); border-radius: 6px; background: var(--dashboard-card-bg); color: var(--dashboard-text-primary);">
                            <?php foreach (Metasync_Headless_Config::slash_policies() as $policy) { ?>
                                <option value="<?php echo esc_attr($policy); ?>" <?php selected($settings['slash_policy'], $policy); ?>>
                                    <?php echo esc_html(isset($policy_labels[$policy]) ? $policy_labels[$policy] : $policy); ?>
                                </option>
                            <?php } ?>
                        </select>
                        <p style="color: var(--dashboard-text-secondary); font-size: 12px; margin: 4px 0 0 0;">
                            Choose how generated public URLs end. For example, <code>/about</code> stays unchanged with Preserve,
                            becomes <code>/about</code> with Strip, or <code>/about/</code> with Add. Match your frontend router.
                        </p>
                    </div>

                    <div>
                        <label for="<?php echo esc_attr($prefix . 'path_prefixes'); ?>" style="display: block; color: var(--dashboard-text-primary); margin-bottom: 8px; font-weight: 500;">
                            Path Prefixes:
                        </label>
                        <textarea id="<?php echo esc_attr($prefix . 'path_prefixes'); ?>"
                                  name="<?php echo esc_attr($prefix . 'path_prefixes'); ?>"
                                  rows="4"
                                  placeholder="post = blog"
                                  style="width: 100%; max-width: 420px; padding: 8px; border: 1px solid var(--dashboard-border); border-radius: 6px; background: var(--dashboard-card-bg); color: var(--dashboard-text-primary); font-family: monospace;"><?php echo esc_textarea(self::format_headless_path_prefixes($settings['path_prefixes'])); ?></textarea>
                        <p style="color: var(--dashboard-text-secondary); font-size: 12px; margin: 4px 0 0 0;">
                            Map WordPress content types to frontend URL folders:
                        </p>
                        <p style="color: var(--dashboard-text-secondary); font-size: 12px; margin: 8px 0 0 0;">
                            One per line, for example <code>post = blog</code> produces <code>/blog/example-post</code>.
                            Leave empty when your frontend uses the same paths as WordPress.
                        </p>
                    </div>

                    <details style="margin-top: 24px;">
                        <summary style="color: var(--dashboard-text-primary); font-weight: 500; cursor: pointer;">Advanced refresh settings</summary>
                        <div style="padding-top: 16px;">
                            <label for="<?php echo esc_attr($prefix . 'refresh_interval_minutes'); ?>" style="display: block; color: var(--dashboard-text-primary); margin-bottom: 8px;">
                                Background refresh interval (minutes):
                            </label>
                        <input type="number"
                               id="<?php echo esc_attr($prefix . 'refresh_interval_minutes'); ?>"
                               name="<?php echo esc_attr($prefix . 'refresh_interval_minutes'); ?>"
                               value="<?php echo esc_attr($settings['refresh_interval_minutes']); ?>"
                               min="<?php echo esc_attr((string) Metasync_Headless_Config::REFRESH_INTERVAL_MIN_MINUTES); ?>"
                               max="<?php echo esc_attr((string) Metasync_Headless_Config::REFRESH_INTERVAL_MAX_MINUTES); ?>"
                               step="1"
                               style="width: 100%; max-width: 200px; padding: 8px; border: 1px solid var(--dashboard-border); border-radius: 6px; background: var(--dashboard-card-bg); color: var(--dashboard-text-primary);" />
                        <p style="color: var(--dashboard-text-secondary); font-size: 12px; margin: 4px 0 0 0;">
                            How often the background job re-checks a URL's stored <?php echo esc_html(Metasync::get_whitelabel_otto_name()); ?> data against <?php echo esc_html(Metasync::get_whitelabel_otto_name()); ?> directly, for
                            any post or term <?php echo esc_html(Metasync::get_whitelabel_otto_name()); ?>'s deployment webhook missed. Does not affect the webhook, which stays
                            the primary, immediate update path. Between
                            <?php echo esc_html((string) Metasync_Headless_Config::REFRESH_INTERVAL_MIN_MINUTES); ?> and
                            <?php echo esc_html((string) Metasync_Headless_Config::REFRESH_INTERVAL_MAX_MINUTES); ?> minutes;
                            defaults to <?php echo esc_html((string) Metasync_Headless_Config::REFRESH_INTERVAL_DEFAULT_MINUTES); ?>.
                        </p>
                        </div>
                    </details>
                </div>

                <button type="button"
                        id="metasync-headless-settings-save-btn"
                        class="metasync-btn-primary"
                        style="background: var(--dashboard-gradient-primary); color: #ffffff; border: none; padding: 12px 24px; border-radius: 8px; font-weight: 500; cursor: pointer; transition: all 0.3s ease; box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);">
                    <span class="save-text">Save Headless Settings</span>
                </button>
            </form>
        </div>
        <script>
        jQuery(document).ready(function ($) {
            // Click, not submit: this form is nested inside #metaSyncGeneralSetting,
            // so the browser drops the inner form tag and a submit handler would
            // never fire on its own.
            var $saveBtn = $('#metasync-headless-settings-save-btn');
            var $message = $('#metasync-headless-settings-message');
            var headlessModeWasActive = <?php echo $active ? 'true' : 'false'; ?>;
            var headlessDisableWarning = 'Turning off Headless Mode removes the metasyncSeo field from the GraphQL schema. Any frontend querying it will error until it is redeployed. Continue?';
            var headlessDomainWarning = 'The metasyncSeo field stays in the GraphQL schema, but every URL it returns will be empty until a frontend domain is set again. Continue?';
            var headlessModeSavedSettings = <?php echo wp_json_encode(array(
                'enabled'         => !empty($settings['enabled']),
                'frontend_domain' => $settings['frontend_domain'],
                'slash_policy'    => $settings['slash_policy'],
                'path_prefixes'   => self::format_headless_path_prefixes($settings['path_prefixes']),
                'refresh_interval_minutes' => $settings['refresh_interval_minutes'],
            )); ?>;

            // This mirrors normalize_domain()'s shape rules so a value the
            // server will refuse cannot look active here. Keep this deliberately
            // small: it is a confirmation decision, not a client-side validator,
            // and the server remains authoritative. Mirrors can drift.
            function isUsableFrontendDomain(value) {
                // PHP's trim() strips only space, tab, newline, carriage return,
                // NUL and vertical tab, while $.trim() and String.trim() strip the
                // whole Unicode set. Trimming a non-breaking space or BOM that the
                // server keeps would make a pasted domain look usable while
                // normalize_domain() rejects it — the guard stays silent and the
                // mode deactivates anyway. Match the server charlist exactly.
                var candidate = (value || '').replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '');
                var parsed;
                var authority;
                var host;
                var path;

                if (candidate === '') {
                    return false;
                }

                if (candidate.indexOf('//') === -1) {
                    candidate = 'https://' + candidate.replace(/^\/+/, '');
                }

                parsed = candidate.match(/^(?:([a-z][a-z0-9+.-]*):)?\/\/([^/?#]*)([^?#]*)/i);
                if (!parsed || (parsed[1] && parsed[1].toLowerCase() !== 'http' && parsed[1].toLowerCase() !== 'https')) {
                    return false;
                }

                path = parsed[3] || '';
                if (path.replace(/^\/+|\/+$/g, '') !== '') {
                    return false;
                }

                authority = parsed[2].replace(/^.*@/, '');
                if (authority.charAt(0) === '[') {
                    return /^\[[0-9a-f:.]+\](?::\d+)?$/i.test(authority);
                }

                host = authority.replace(/:\d+$/, '');
                if (!/^[\p{L}\p{N}._-]+$/u.test(host) || host.indexOf('..') !== -1) {
                    return false;
                }

                return !/^[.-]|[.-]$/.test(host) && /[\p{L}\p{N}]/u.test(host);
            }

            function showMessage(lines, type) {
                var $list = $('<div/>');
                $.each(lines, function (i, line) {
                    $list.append($('<p/>').css('margin', i === 0 ? '0' : '8px 0 0 0').text(line));
                });

                $message
                    .css({
                        'background': type === 'success' ? 'rgba(34, 197, 94, 0.1)' : 'rgba(239, 68, 68, 0.1)',
                        'border': '1px solid ' + (type === 'success' ? 'rgba(34, 197, 94, 0.3)' : 'rgba(239, 68, 68, 0.3)'),
                        'color': type === 'success' ? '#22c55e' : '#ef4444',
                        'padding': '12px 16px',
                        'border-radius': '6px',
                        'font-size': '14px',
                        'line-height': '1.5'
                    })
                    .empty()
                    .append($list)
                    .show();
            }

            // Repaint from what was actually stored, never from what was typed, so a
            // refused value reads as refused rather than looking saved.
            function applyStoredSettings(settings) {
                if (!settings) {
                    return;
                }
                headlessModeSavedSettings = $.extend({}, settings);
                headlessModeWasActive = !!settings.enabled && isUsableFrontendDomain(settings.frontend_domain);
                $('#<?php echo esc_js(self::HEADLESS_FIELD_PREFIX . 'enabled'); ?>').prop('checked', !!settings.enabled);
                $('#<?php echo esc_js(self::HEADLESS_FIELD_PREFIX . 'frontend_domain'); ?>').val(settings.frontend_domain);
                $('#<?php echo esc_js(self::HEADLESS_FIELD_PREFIX . 'slash_policy'); ?>').val(settings.slash_policy);
                $('#<?php echo esc_js(self::HEADLESS_FIELD_PREFIX . 'path_prefixes'); ?>').val(settings.path_prefixes);
                $('#<?php echo esc_js(self::HEADLESS_FIELD_PREFIX . 'refresh_interval_minutes'); ?>').val(settings.refresh_interval_minutes);
            }

            $saveBtn.on('click', function (e) {
                e.preventDefault();

                var data = {
                    action: 'metasync_save_headless_settings',
                    <?php echo esc_js(self::HEADLESS_NONCE_FIELD); ?>: $('#<?php echo esc_js(self::HEADLESS_NONCE_FIELD); ?>').val(),
                    <?php echo esc_js(self::HEADLESS_FIELD_PREFIX . 'enabled'); ?>: $('#<?php echo esc_js(self::HEADLESS_FIELD_PREFIX . 'enabled'); ?>').is(':checked') ? '1' : '0',
                    <?php echo esc_js(self::HEADLESS_FIELD_PREFIX . 'frontend_domain'); ?>: $('#<?php echo esc_js(self::HEADLESS_FIELD_PREFIX . 'frontend_domain'); ?>').val(),
                    <?php echo esc_js(self::HEADLESS_FIELD_PREFIX . 'slash_policy'); ?>: $('#<?php echo esc_js(self::HEADLESS_FIELD_PREFIX . 'slash_policy'); ?>').val(),
                    <?php echo esc_js(self::HEADLESS_FIELD_PREFIX . 'path_prefixes'); ?>: $('#<?php echo esc_js(self::HEADLESS_FIELD_PREFIX . 'path_prefixes'); ?>').val(),
                    <?php echo esc_js(self::HEADLESS_FIELD_PREFIX . 'refresh_interval_minutes'); ?>: $('#<?php echo esc_js(self::HEADLESS_FIELD_PREFIX . 'refresh_interval_minutes'); ?>').val()
                };

                var submittedModeIsEnabled = data['<?php echo esc_js(self::HEADLESS_FIELD_PREFIX . 'enabled'); ?>'] === '1';
                var submittedDomain = data['<?php echo esc_js(self::HEADLESS_FIELD_PREFIX . 'frontend_domain'); ?>'];
                var submittedModeIsActive = submittedModeIsEnabled
                    && isUsableFrontendDomain(submittedDomain);

                if (submittedModeIsEnabled && !submittedModeIsActive) {
                    showMessage(['Enter a valid public frontend URL before enabling Headless Mode. Use a scheme and host only, for example https://www.example.com.'], 'error');
                    $('#<?php echo esc_js(self::HEADLESS_FIELD_PREFIX . 'frontend_domain'); ?>').trigger('focus');
                    return;
                }

                var confirmationMessage = submittedModeIsEnabled ? headlessDomainWarning : headlessDisableWarning;

                if (headlessModeWasActive && !submittedModeIsActive && !window.confirm(confirmationMessage)) {
                    applyStoredSettings(headlessModeSavedSettings);
                    return;
                }

                $saveBtn.prop('disabled', true);
                $saveBtn.find('.save-text').text('Saving...');
                $message.hide();

                $.ajax({
                    url: window.ajaxurl,
                    type: 'POST',
                    data: data,
                    success: function (response) {
                        if (response && response.success) {
                            applyStoredSettings(response.data.settings);
                            var lines = [response.data.message];
                            if (response.data.notes && response.data.notes.length) {
                                lines = lines.concat(response.data.notes);
                            }
                            showMessage(lines, response.data.notes && response.data.notes.length ? 'error' : 'success');
                        } else {
                            showMessage([(response && response.data && response.data.message) || 'Error saving Headless Mode settings.'], 'error');
                        }
                        $saveBtn.prop('disabled', false);
                        $saveBtn.find('.save-text').text('Save Headless Settings');
                    },
                    error: function () {
                        showMessage(['An error occurred while saving Headless Mode settings. Please try again.'], 'error');
                        $saveBtn.prop('disabled', false);
                        $saveBtn.find('.save-text').text('Save Headless Settings');
                    }
                });
            });
        });
        </script>
        <?php
    }

    /**
     * Render the stored post-type => prefix map back into the textarea format.
     *
     * @param mixed $prefixes Stored prefix map.
     * @return string One `post_type = prefix` entry per line.
     */
    public static function format_headless_path_prefixes($prefixes)
    {
        if (!is_array($prefixes)) {
            return '';
        }

        $lines = array();

        foreach ($prefixes as $post_type => $prefix) {
            $lines[] = $post_type . ' = ' . $prefix;
        }

        return implode("\n", $lines);
    }

    /**
     * Read the textarea format back into a post-type => prefix map.
     *
     * One entry per line, `post_type = prefix`. A plain text format is enough
     * for a demo and needs no repeater UI. A line with no `=` names no post
     * type, so it is skipped rather than guessed at; everything that does
     * survive is still handed to Metasync_Headless_Config::normalize(), which
     * is what actually decides whether a post type and prefix are usable.
     *
     * @param mixed $text Raw textarea contents.
     * @return array<string,string> Unsanitised map, keyed by post type.
     */
    public static function parse_headless_path_prefixes($text)
    {
        $map = array();

        if (!is_string($text)) {
            return $map;
        }

        foreach (preg_split('/\R/', $text) as $line) {
            if (strpos($line, '=') === false) {
                continue;
            }

            list($post_type, $prefix) = explode('=', $line, 2);

            $post_type = trim($post_type);
            if ($post_type === '') {
                continue;
            }

            $map[$post_type] = trim($prefix);
        }

        return $map;
    }

    /**
     * Merge a Headless Mode submission over the stored settings and persist it.
     *
     * Additive on purpose: a key the request did not carry keeps whatever is
     * already stored. normalize() treats an absent `enabled` as false, so a
     * submission that omitted the checkbox would otherwise switch the mode off
     * as a side effect of saving something else. The hidden field in front of
     * the checkbox is the other half of that guard — it makes "off" an explicit
     * `0` rather than an absence, so unticking the box still works.
     *
     * Sanitising is left entirely to Metasync_Headless_Config.
     *
     * @param mixed $submitted Raw request data, normally $_POST.
     * @return array The settings that were actually stored.
     */
    public function save_headless_settings($submitted)
    {
        if (!is_array($submitted)) {
            $submitted = array();
        }

        $prefix = self::HEADLESS_FIELD_PREFIX;
        $input  = Metasync_Headless_Config::get_settings();

        if (isset($submitted[$prefix . 'enabled'])) {
            $input['enabled'] = $submitted[$prefix . 'enabled'];
        }

        if (isset($submitted[$prefix . 'frontend_domain'])) {
            $input['frontend_domain'] = wp_unslash($submitted[$prefix . 'frontend_domain']);
        }

        if (isset($submitted[$prefix . 'slash_policy'])) {
            $input['slash_policy'] = $submitted[$prefix . 'slash_policy'];
        }

        if (isset($submitted[$prefix . 'path_prefixes'])) {
            $input['path_prefixes'] = self::parse_headless_path_prefixes(
                wp_unslash($submitted[$prefix . 'path_prefixes'])
            );
        }

        if (isset($submitted[$prefix . 'refresh_interval_minutes'])) {
            $input['refresh_interval_minutes'] = $submitted[$prefix . 'refresh_interval_minutes'];
        }

        return Metasync_Headless_Config::update_settings($input);
    }

    /**
     * AJAX handler for the Headless Mode block on the Advanced tab.
     *
     * Same nonce-then-capability shape as the other Advanced tab handlers.
     *
     * @return void
     */
    /**
     * Did the last write actually land?
     *
     * update_settings() hands back what it meant to store, not proof that it
     * reached the database: a full disk, a failing object cache or a read-only
     * replica all produce a silent no-op. Telling an operator their headless
     * settings saved when they did not is worse than telling them nothing —
     * they would go on to wonder why the frontend sees none of it.
     *
     * @param array $intended What the save call reported storing.
     * @return bool
     */
    private function headless_settings_persisted(array $intended)
    {
        Metasync_Headless_Config::flush();

        return Metasync_Headless_Config::get_settings() == $intended;
    }

    public function ajax_save_headless_settings()
    {
        $prefix = self::HEADLESS_FIELD_PREFIX;

        $headless_nonce = isset($_POST[self::HEADLESS_NONCE_FIELD]) ? sanitize_text_field(wp_unslash($_POST[self::HEADLESS_NONCE_FIELD])) : '';
        if (!wp_verify_nonce($headless_nonce, self::HEADLESS_NONCE_ACTION)) {
            wp_send_json_error(array('message' => 'Invalid security token. Please refresh the page and try again.'));
        } elseif (!Metasync::current_user_has_plugin_access()) {
            wp_send_json_error(array('message' => 'Insufficient permissions to save settings.'));
        } else {
            // phpcs:disable WordPress.Security.ValidatedSanitizedInput -- sanitised via Metasync_Headless_Config::normalize_domain() inside save_headless_settings().
            $submitted_domain = isset($_POST[$prefix . 'frontend_domain'])
                ? trim((string) wp_unslash($_POST[$prefix . 'frontend_domain']))
                : '';
            // phpcs:enable WordPress.Security.ValidatedSanitizedInput

            $stored = $this->save_headless_settings($_POST);

            if (!$this->headless_settings_persisted($stored)) {
                wp_send_json_error(array(
                    'message' => 'Those settings could not be saved. Nothing has changed — please try again, and check the site error log if it keeps happening.',
                ));
            }

            # Say so when the sanitiser refused something, rather than leaving the
            # operator to spot that a field came back empty.
            $notes = array();

            if ($submitted_domain !== '' && $stored['frontend_domain'] === '') {
                $notes[] = 'That frontend domain was not saved. Give a scheme and host only, with no path — for example https://www.example.com.';
            }

            if (!empty($stored['enabled']) && $stored['frontend_domain'] === '') {
                $notes[] = 'Headless Mode is switched on but has no usable frontend domain, so nothing behaves as headless yet.';
            }

            wp_send_json_success(array(
                'message'  => 'Headless Mode settings saved.',
                'notes'    => $notes,
                'settings' => array(
                    'enabled'         => !empty($stored['enabled']),
                    'frontend_domain' => $stored['frontend_domain'],
                    'slash_policy'    => $stored['slash_policy'],
                    'path_prefixes'   => self::format_headless_path_prefixes($stored['path_prefixes']),
                    'refresh_interval_minutes' => $stored['refresh_interval_minutes'],
                ),
            ));
        }
    }

    /**
     * How many indexation rules a SEO Controls save actually changed.
     *
     * Older saves stored real booleans, this handler stores 'true'/'false'
     * strings, so the stored side is normalised before comparing.
     *
     * @param array $before Stored seo_controls before the save.
     * @param array $after  seo_controls as just saved ('true'/'false').
     * @param array $fields Field names the save handled.
     * @return int
     */
    public static function count_index_rule_changes(array $before, array $after, array $fields)
    {
        $changed = 0;
        foreach ($fields as $field) {
            if (strpos($field, 'index_') !== 0 && $field !== 'noindex_empty_archives') {
                continue;
            }
            $was = filter_var($before[$field] ?? false, FILTER_VALIDATE_BOOLEAN);
            $now = ($after[$field] ?? 'false') === 'true';
            if ($was !== $now) {
                $changed++;
            }
        }
        return $changed;
    }

    /**
     * AJAX handler for saving SEO / Indexation Control settings.
     *
     * Moved from Metasync_Admin – the admin class now delegates here.
     */
    public function meta_sync_save_seo_controls()
    {
        try {
            $seo_controls_nonce = isset($_POST['meta_sync_seo_controls_nonce']) ? sanitize_text_field(wp_unslash($_POST['meta_sync_seo_controls_nonce'])) : '';
            if (!wp_verify_nonce($seo_controls_nonce, 'meta_sync_seo_controls_nonce')) {
                wp_send_json_error(array('message' => 'Invalid nonce'));
                return;
            }

            // Same nonce-then-capability shape as the other settings save
            // handlers: the nonce is not authorization, so a logged-in user
            // without plugin access must still be refused here.
            if (!Metasync::current_user_has_plugin_access()) {
                wp_send_json_error(array('message' => 'Insufficient permissions.'), 403);
                // The return is unreachable in WordPress (wp_send_json_error
                // terminates the request) but keeps the handler safe under the
                // non-terminating stubs the unit tests run with.
                // @phpstan-ignore-next-line deadCode.unreachable
                return;
            }

            $current_options = Metasync::get_option();

            $original_options = json_decode(json_encode($current_options), true);

        if (!isset($current_options['seo_controls'])) {
            $current_options['seo_controls'] = [];
        }

         $seo_control_fields = [
            'index_date_archives',
            'index_tag_archives',
            'index_author_archives',
            'index_category_archives',
            'index_format_archives',
            'override_robots_tags',
            'add_nofollow_to_external_links',
            'enable_googleinstantindex',
            'enable_binginstantindex',
            'noindex_empty_archives'
            ];

        foreach ($seo_control_fields as $field) {
            if (isset($_POST['metasync_options']['seo_controls'][$field]) && $_POST['metasync_options']['seo_controls'][$field] === 'true') {
                $current_options['seo_controls'][$field] = 'true';
            } else {
                $current_options['seo_controls'][$field] = 'false';
            }
        }

        $bing_save_result = true;
        if (isset($_POST['metasync_bing_api_key_inline'])) {
            $bing_save_result = $this->save_bing_inline_settings_ajax();
        }

        // Save Google Instant Indexing post types
        if (isset($_POST['metasync_post_types']) && is_array($_POST['metasync_post_types'])) {
            $google_post_types = array_values(array_map('sanitize_title', wp_unslash($_POST['metasync_post_types'])));
            $google_settings = get_option('metasync_options_instant_indexing', ['post_types' => []]);
            $google_settings['post_types'] = $google_post_types;
            update_option('metasync_options_instant_indexing', $google_settings);
        }

        $options_changed = (json_encode($original_options) !== json_encode($current_options));

        $result = Metasync::set_option($current_options);

        if (!$result && !$options_changed) {
            $result = true;
        }

            if ($result && $bing_save_result) {
                // Consent-gated analytics: only when an indexation rule really
                // changed. Firing from the options sanitize callback counted
                // every unrelated write of metasync_options as a change.
                $rules_changed = self::count_index_rule_changes(
                    $original_options['seo_controls'] ?? array(),
                    $current_options['seo_controls'],
                    $seo_control_fields
                );
                if ($rules_changed > 0) {
                    Metasync_PostHog::feature('indexation_rule_changed', array(
                        'rules_changed' => $rules_changed,
                    ));
                }

                $success_message = 'Indexation Control settings saved successfully!';
                if (isset($_POST['metasync_bing_api_key_inline'])) {
                    $success_message = 'Indexation Control and Bing Instant Indexing settings saved successfully!';
                }
                wp_send_json_success(array(
                    'message' => $success_message,
                    'saved_data' => $current_options['seo_controls']
                ));
            } else {
                $error_message = 'Failed to save Indexation Control settings';
                if (!$bing_save_result) {
                    $error_message = 'Failed to save Bing Instant Indexing settings';
                }
                wp_send_json_error(array('message' => $error_message));
            }
        } catch (Exception $e) {
            error_log('Indexation Control AJAX Exception: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
            wp_send_json_error(array('message' => 'Error saving settings: ' . $e->getMessage()));
        }
    }

    /**
     * Save Bing IndexNow inline settings from SEO Controls page.
     *
     * Moved from Metasync_Admin – the admin class now delegates here.
     *
     * @return bool True on success, false on failure
     */
    public function save_bing_inline_settings_ajax()
    {
        $api_key = isset($_POST['metasync_bing_api_key_inline']) ? sanitize_text_field(wp_unslash($_POST['metasync_bing_api_key_inline'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- caller verifies the SEO controls nonce first
        $endpoint = isset($_POST['metasync_bing_endpoint_inline']) ? sanitize_text_field(wp_unslash($_POST['metasync_bing_endpoint_inline'])) : 'indexnow'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- caller verifies the SEO controls nonce first
        $post_types = isset($_POST['metasync_bing_post_types_inline']) && is_array($_POST['metasync_bing_post_types_inline']) ? array_map('sanitize_title', wp_unslash($_POST['metasync_bing_post_types_inline'])) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- caller verifies the SEO controls nonce first
        $disable_other_plugins = isset($_POST['metasync_bing_disable_other_plugins_inline']) ? true : false; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- caller verifies the SEO controls nonce first

        $existing_settings = get_option('metasync_options_bing_instant_indexing', []);

        $new_settings = [
            'api_key'    => $api_key,
            'endpoint'   => $endpoint,
            'post_types' => array_values($post_types),
            'disable_other_plugins' => $disable_other_plugins,
        ];

        $settings = array_merge($existing_settings, $new_settings);

        $settings_changed = (json_encode($existing_settings) !== json_encode($settings));

        $result = update_option('metasync_options_bing_instant_indexing', $settings);

        if (!$result && !$settings_changed) {
            $result = true;
        }

        if (!empty($api_key)) {
            $safe_key = sanitize_file_name( $api_key );
            $file_path = ABSPATH . $safe_key . '.txt';
            $real_path = realpath( ABSPATH );
            if ( false === $real_path || 0 !== strpos( realpath( dirname( $file_path ) ), $real_path ) ) {
                error_log( 'Bing IndexNow: Refusing to write outside ABSPATH' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
                return false;
            }
            // serve the key virtually via template_redirect instead of
            // writing a physical {key}.txt. An on-disk file is served statically
            // by the web server and 403'd before PHP on some nginx setups, and
            // cannot be written on read-only roots. Register the key (the saved
            // api_key is also always part of the served set) and remove any stale
            // physical file so the PHP route governs.
            if (!class_exists('Metasync_Bing_Instant_Index')) {
                require_once plugin_dir_path(dirname(__FILE__)) . 'bing-index/class-metasync-bing-instant-index.php';
            }
            // Remove a stale physical {key}.txt only for a key that validated.
            // An invalid or reserved name (e.g. "ads") must never delete the
            // operator's real root file.
            $key_registered = Metasync_Bing_Instant_Index::register_virtual_key($safe_key);
            if ($key_registered && file_exists($file_path)) { // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- false positive: $file_path is realpath-confined to ABSPATH above and the stem validated via is_valid_key()
                @wp_delete_file($file_path);
            }

            $current_options = Metasync::get_option();
            if (!isset($current_options['seo_controls']['enable_binginstantindex']) || $current_options['seo_controls']['enable_binginstantindex'] !== 'true') {
                $current_options['seo_controls']['enable_binginstantindex'] = 'true';
                Metasync::set_option($current_options);
            }
        }

        return $result;
    }

    /**
     * Sanitize the metasync_llms_txt_settings option.
     *
     * The Settings API delivers raw form data; we coerce it into a predictable
     * shape so the generator and MCP tools can rely on the structure.
     *
     * @param mixed $input Raw form data.
     * @return array
     */
    public function sanitize_llms_txt_settings($input)
    {
        if (!is_array($input)) {
            $input = array();
        }

        $existing = get_option('metasync_llms_txt_settings', array());
        if (!is_array($existing)) {
            $existing = array();
        }

        $output = $existing;

        $output['enabled'] = !empty($input['enabled'])
            ? (bool) filter_var($input['enabled'], FILTER_VALIDATE_BOOLEAN)
            : false;

        if (isset($input['post_types']) && is_array($input['post_types'])) {
            $output['post_types'] = array_values(array_filter(array_map('sanitize_text_field', $input['post_types'])));
        } else {
            $output['post_types'] = array('page', 'post');
        }

        if (isset($input['max_posts'])) {
            $max = absint($input['max_posts']);
            if ($max < 1) {
                $max = 1;
            }
            if ($max > 500) {
                $max = 500;
            }
            $output['max_posts'] = $max;
        }

        if (isset($input['excluded_ids'])) {
            if (is_array($input['excluded_ids'])) {
                $ids = $input['excluded_ids'];
            } else {
                $ids = preg_split('/[\s,]+/', (string) $input['excluded_ids']);
            }
            $output['excluded_ids'] = array_values(array_filter(array_map('absint', (array) $ids)));
        }

        if (isset($input['custom_description'])) {
            $output['custom_description'] = sanitize_text_field((string) $input['custom_description']);
        }

        $output['llms_full_enabled'] = !empty($input['llms_full_enabled'])
            ? (bool) filter_var($input['llms_full_enabled'], FILTER_VALIDATE_BOOLEAN)
            : false;

        if (isset($input['max_posts_full'])) {
            $max_full = absint($input['max_posts_full']);
            if ($max_full < 1) {
                $max_full = 1;
            }
            if ($max_full > 500) {
                $max_full = 500;
            }
            $output['max_posts_full'] = $max_full;
        }

        return $output;
    }
}
