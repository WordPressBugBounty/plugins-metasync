<?php

/**
 * This file is read by WordPress to generate the plugin information in the plugin
 * admin area. This file also includes all of the dependencies used by the plugin,
 * registers the activation and deactivation functions, and defines a function
 * that starts the plugin.
 *
 * @package     Search Atlas SEO
 * @copyright   Copyright (C) 2021-2026, Search Atlas Group - support@searchatlas.com
 * @link		https://searchatlas.com/
 * @since		1.0.0
 *
 * @wordpress-plugin
 * Plugin Name:       Search Atlas SEO - OTTO AI SEO Automation for WordPress
 * Plugin URI:        https://searchatlas.com/
 * Description:       AI-powered SEO & GEO for WordPress: OTTO auto-optimizes meta, schema & content, and helps you rank on Google and in AI search.
 * Version:           2.7.12
 * Requires at least: 6.3
 * Requires PHP:      8.1
 * Author:            Search Atlas
 * Author URI:        https://searchatlas.com
 * License:           GPL v3
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.txt
 * Text Domain:       metasync
 */

// If this file is called directly, abort.
if (!defined('WPINC')) {
	die;
}

// Composer classmap autoloader — loads all plugin classes on demand.
require_once __DIR__ . '/vendor/autoload.php';

// Canonical sanitizer — required explicitly (not via the committed classmap)
// so it is guaranteed loadable everywhere canonicals are read or written.
require_once __DIR__ . '/includes/class-metasync-canonical-sanitizer.php';

// Editor-settings feature flags — required explicitly for the same reason: they
// gate output in the OTTO buffer and in third-party filter callbacks, both of
// which can run before the classmap has resolved anything else.
require_once __DIR__ . '/includes/class-metasync-feature-flags.php';
Metasync_Feature_Flags::register_invalidation();

// Consent gate and write-once backup for third-party SEO storage — required
// explicitly for the same reason: every writer into Yoast / Rank Math / AIOSEO
// consults it, and a class that fails to load would read as "no consent" and
// silently stop those writes.
require_once __DIR__ . '/includes/class-metasync-seo-backup.php';

// Loaded beside the backup class because it is the only reader of what that
// class writes. Restore is inert until something calls it, so loading it early
// costs nothing and keeps the pair together.
require_once __DIR__ . '/includes/class-metasync-seo-restore.php';

/**
 * Currently plugin version.
 * Start at version 1.0.0 and use SemVer - https://semver.org
 * Rename this for your plugin and update it as you release new versions.
 */
$metasync_version = '2.7.12';
define('METASYNC_VERSION', preg_match('/^\d+\.\d+/', $metasync_version) ? $metasync_version : '9.9.9');
/**
 * Define the current required php version 
 * This will be used to validate whether the user can install the plugin or not
 */
define('METASYNC_MIN_PHP', '8.1');

/**
 * Define the current required WordPress version
 * This will be used to validate whether the user can activate the plugin or not.
 * Must stay in sync with "Requires at least" in the header above and with
 * readme.txt ("Requires at least") on the published build.
 */
define('METASYNC_MIN_WP', '6.3');

/**
 * Telemetry Configuration Constants
 * These replace the old database options for better security and consistency
 */
define('METASYNC_SENTRY_PROJECT_ID', '4509950439849985');
define('METASYNC_SENTRY_ENVIRONMENT', 'production');
define('METASYNC_SENTRY_RELEASE', METASYNC_VERSION);

/**
 * GA4 Analytics Configuration
 * Measurement ID for Google Analytics 4 event tracking (format: G-XXXXXXXX)
 *
 * IMPORTANT: This constant is REQUIRED for GA4 tracking to function.
 * If not defined or empty, all GA4 analytics tracking will be disabled.
 *
 * GA4_API_SECRET is required for server-side Measurement Protocol events
 * (Content Genius, OTTO optimization). Generate it in GA4:
 * Admin → Data Streams → (stream) → Measurement Protocol → Create
 */
define('METASYNC_GA4_MEASUREMENT_ID', 'G-SBLWW1EMTJ');
define('METASYNC_GA4_API_SECRET', 'nMGs22mxQ3qVUy-aInqfZA');

/**
 * PostHog product analytics configuration.
 * The write key is a public project key embedded by design (same precedent
 * as the GA4 secret above); set METASYNC_POSTHOG_API_KEY in the environment
 * to override it - including to an empty string, which disables PostHog.
 */
define('METASYNC_POSTHOG_HOST', 'https://posthog.internal.searchatlas.com');
$metasync_posthog_key = getenv('METASYNC_POSTHOG_API_KEY');
define('METASYNC_POSTHOG_API_KEY', false !== $metasync_posthog_key ? $metasync_posthog_key : 'phc_ntSayCJE7Ad9eBHRG6ygBaY4BJMa8rFjXcXESun9ftkh'); // gitleaks:allow -- public write-only PostHog project key

/**
 * Define whether to show the plugin status in WordPress admin top navigation bar
 * Set to false to hide the status indicator
 */
define('METASYNC_SHOW_ADMIN_BAR_STATUS', true);

/**
 * Sanitize POST/GET/REQUEST data recursively
 * 
 * @param array $data Data to sanitize
 * @return array Sanitized data
 */
if (!function_exists('metasync_sanitize_input_array')) {
	function metasync_sanitize_input_array($data) {
		if (!is_array($data)) {
			return sanitize_text_field($data);
		}

		$sanitized = [];
		foreach ($data as $key => $value) {
			if (is_array($value)) {
				$sanitized[$key] = metasync_sanitize_input_array($value);
			} else {
				// Check if it's a URL
				if (filter_var($value, FILTER_VALIDATE_URL)) {
					$sanitized[$key] = esc_url_raw($value);
				} else {
					$sanitized[$key] = sanitize_text_field($value);
				}
			}
		}
		return $sanitized;
	}
}

// Skip heavy MetaSync init on admin-ajax requests that don't target our own actions (Sentry issue 7441226449).
if (!function_exists('metasync_is_non_metasync_admin_ajax')) {
	function metasync_is_non_metasync_admin_ajax() {
		static $result = null;
		if ($result !== null) {
			return $result;
		}
		// The MCP bridge intentionally boots WordPress with DOING_AJAX set, but it
		// is a MetaSync entry point rather than an unrelated admin AJAX request.
		// The constant is only ever defined as true by the bridge bootstraps.
		if (defined('METASYNC_MCP_BRIDGE')) {
			return ($result = false);
		}
		if (!defined('DOING_AJAX') || !DOING_AJAX) {
			return ($result = false);
		}
		$action = isset($_POST['action']) ? sanitize_text_field(wp_unslash($_POST['action'])) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only action-name prefix check during boot
				: (isset($_GET['action']) ? sanitize_text_field(wp_unslash($_GET['action'])) : ''); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only action-name prefix check during boot
		if ($action === '') {
			return ($result = true);
		}
		if (strpos($action, 'metasync_') === 0 || strpos($action, 'meta_sync_') === 0 || $action === 'sample-permalink') {
			return ($result = false);
		}
		return ($result = true);
	}
}

// Lazy-load guard: only initialise the MCP server when the request is actually targeting
// the MCP REST route (or its sibling SEO-inventory route, which depends on $metasync_mcp_server
// for its permission callback). Saves ~2-5 MB / 10-50 ms on the 99.9% of requests that never
// touch MCP.
if (!function_exists('metasync_is_mcp_rest_request')) {
	function metasync_is_mcp_rest_request(): bool {
		$uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
		if ($uri === '') {
			return false;
		}
		$prefix = function_exists('rest_get_url_prefix') ? rest_get_url_prefix() : 'wp-json';
		$needles = [
			'/' . $prefix . '/metasync/v1/mcp',
			'/' . $prefix . '/metasync/v1/seo-inventory',
			'rest_route=/metasync/v1/mcp',
			'rest_route=/metasync/v1/seo-inventory',
			'rest_route=%2Fmetasync%2Fv1%2Fmcp',
			'rest_route=%2Fmetasync%2Fv1%2Fseo-inventory',
		];
		foreach ($needles as $needle) {
			if (stripos($uri, $needle) !== false) {
				return true;
			}
		}
		return false;
	}
}

// Phase 2 — these files have file-level side effects (add_action outside class body)
// and must remain as explicit require_once until refactored.
require_once plugin_dir_path( __FILE__ ) . 'includes/class-metasync-api-backoff-rest.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-metasync-data-store.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-metasync-error-logger.php';

// Shared helpers (custom/LPS page detection + query exclusion) — loaded in all
// request contexts (admin, REST, MCP, AJAX) so every SEO surface uses one rule.
require_once plugin_dir_path( __FILE__ ) . 'includes/metasync-helpers.php';

// Shared "results per page" selector helper used by the Redirections, 404
// Monitor, Changes Log and Media Library admin list tables. Loaded early so
// the helper class is available before any list table instantiates.
require_once plugin_dir_path( __FILE__ ) . 'includes/class-metasync-per-page-helper.php';

/**
 * Include the Otto Pixel Php Code
 */
if (!metasync_is_non_metasync_admin_ajax()) {
    require_once plugin_dir_path( __FILE__ ) . '/otto/otto_pixel.php';
    require_once plugin_dir_path( __FILE__ ) . '/otto/class-metasync-otto-clone-meta-cleaner.php';
    Metasync_Otto_Clone_Meta_Cleaner::register();
}


/**
 * Initialize OTTO Persistence Settings (registers REST API endpoints)
 */
add_action('init', function() {
    if (metasync_is_non_metasync_admin_ajax()) {
        return;
    }
    Metasync_Otto_Persistence_Settings::init();
}, 5);

/**
 * The code that runs during plugin activation.
 * This action is documented in includes/class-metasync-activator.php
 */
function activate_metasync()
{
    # Include WordPress plugin functions to access plugin metadata
    if (!function_exists('get_plugin_data')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }

    # Get plugin data
    $plugin_data = get_plugin_data(__FILE__);
	
	# Get the plugin name
    $plugin_name = $plugin_data['Name']; 

    # Get the current WordPress
    global $wp_version;

	# Get the current php version
    $php_version = PHP_VERSION;

    # Check for incompatible WordPress version
    if (version_compare($wp_version, METASYNC_MIN_WP, '<')) {
		
		#show error
		wp_die(

			#craft the message
            sprintf(
                '%s requires WordPress version %s or later. You are currently using version %s. Please update WordPress to activate this plugin.',
                esc_html($plugin_name),
                esc_html(METASYNC_MIN_WP),
                esc_html($wp_version)
            ),

			#the plugin title as page title
            esc_html($plugin_name).'Plugin Activation Error',

			#include the back link
            ['back_link' => true]
        );
    }

    # Check for incompatible PHP version
    if (version_compare($php_version, METASYNC_MIN_PHP, '<')) {
        
		#show error message
		wp_die(

			#craft the message
            sprintf(
                '%s requires PHP version %s or later. You are currently using version %s. Please update PHP to activate this plugin.',
                esc_html($plugin_name),
                esc_html(METASYNC_MIN_PHP),
                esc_html($php_version)
            ),

			#the plugin title as page title
            esc_html($plugin_name).'Plugin Activation Error',

			#include the back link
            ['back_link' => true]
        );
    }

	Metasync_Activator::activate();
    // class name is changed at class-db-migrations.php
	MetaSync_DBMigration::activation();
	
	// Set initial version
	update_option('metasync_version', METASYNC_VERSION);

	// Record activation timestamp so Divi CSS fix transients
	// auto-invalidate after plugin deactivate/reactivate cycles.
	update_option('metasync_activated_at', (string) time());

	// Clear all cache plugins to ensure fresh start
	Metasync_Cache_Purge::purge_all('plugin_activation');

	// Migrate physical sitemap files on activation.
	metasync_migrate_physical_sitemaps();

	// Consent-gated analytics: the activation event only fires if the user
	// previously opted in (re-activation) — a brand-new install is OFF.
	Metasync_PostHog::get_instance()->track('plugin_activated', array());
}

// Log-sync removed - error monitoring now handled by Sentry
// require_once plugin_dir_path(__FILE__) . 'log-sync/log-sync.php';

/**
 * Initialize telemetry system for error monitoring and Sentry integration
 */
if (!metasync_is_non_metasync_admin_ajax()) {
    require_once plugin_dir_path(__FILE__) . 'telemetry/telemetry-init.php';
}

/**
 * The code that runs during plugin deactivation.
 * This action is documented in includes/class-metasync-deactivator.php
 */
function deactivate_metasync($network_wide = false)
{
	Metasync_Deactivator::deactivate($network_wide);
	// class name is changed at class-db-migrations.php
	MetaSync_DBMigration::deactivation();

	// Consent-gated churn signal, fired last so tracking can never block the
	// cleanup above. Uninstall tracking lives in uninstall.php; deactivation
	// (temporary churn, debugging) was previously invisible.
	$activated_at = (int) get_option('metasync_activated_at', 0);
	$general = Metasync::get_option('general');
	$stored_key = is_array($general) ? ($general['searchatlas_api_key'] ?? '') : '';
	Metasync_PostHog::get_instance()->track('plugin_deactivated', array(
		// -1 = activation timestamp never recorded (pre-2.7 install).
		'days_since_activation' => $activated_at > 0 ? max(0, (int) floor((time() - $activated_at) / DAY_IN_SECONDS)) : -1,
		'was_connected' => (bool) get_option('metasync_last_known_connection_state', false),
		// Raw stored presence only: get_searchatlas_api_key() would run the
		// legacy plaintext->encrypted migration (an option write) here, and
		// reports false for a stored-but-undecryptable key (rotated salts).
		'had_api_key' => $stored_key !== '',
		'seo_plugin' => Metasync_PostHog::active_seo_plugin(),
	));
}

register_activation_hook(__FILE__, 'activate_metasync');
register_deactivation_hook(__FILE__, 'deactivate_metasync');

/**
 * Migrate physical sitemap .xml files into transients and delete them.
 *
 * Physical files in ABSPATH cause nginx/Plesk to 403 before WordPress can
 * serve them. Called from both the activation hook and the version-gate
 * migration so it covers fresh activations and auto-updates.
 */
function metasync_migrate_physical_sitemaps()
{
    update_option('metasync_sitemap_virtual_mode', true, false);

    $candidates = [];
    $globbed = glob(ABSPATH . 'sitemap*.xml');
    if (is_array($globbed)) {
        foreach ($globbed as $file) {
            $basename = basename($file);
            if ($basename === 'sitemap_index.xml' || preg_match('/^sitemap\d*\.xml$/', $basename)) {
                $candidates[] = $file;
            }
        }
    }
    foreach (['news-sitemap.xml', 'video-sitemap.xml'] as $extra) {
        $path = ABSPATH . $extra;
        if (file_exists($path)) {
            $candidates[] = $path;
        }
    }

    if (empty($candidates)) {
        return;
    }

    // Ownership gate: other plugins (Yoast and friends) write files with the
    // exact same names (sitemap_index.xml, sitemap1.xml, ...), so a name match
    // alone must never authorize deleting a physical file. A file is only
    // migrated when this plugin left evidence it wrote it.
    $tracked_names = [];
    $tracked_files = get_option('metasync_sitemap_files', []);
    if (is_array($tracked_files)) {
        foreach ($tracked_files as $entry) {
            $name = is_array($entry) && isset($entry['filename']) ? $entry['filename'] : $entry;
            if (is_string($name) && '' !== $name) {
                $tracked_names[] = $name;
            }
        }
    }
    $virtual_index = get_option('metasync_sitemap_virtual_index', []);
    if (!is_array($virtual_index)) {
        $virtual_index = [];
    }
    $parked_names = array_keys($virtual_index);
    $generator_ran = !empty($tracked_names) && false !== get_option('metasync_sitemap_last_generated');

    $ours = [];
    $metasync_files_found = false;
    foreach ($candidates as $file) {
        $bn = basename($file);

        // A parked name proves MetaSync owned the file at an earlier point, but
        // an expired transient no longer proves that a file currently on disk
        // is ours. A different plugin may have recreated the same basename.
        if (in_array($bn, $parked_names, true)) {
            if (false !== get_transient('metasync_vsm_' . md5($bn))) {
                continue;
            }
            continue;
        }

        // Chunk, index, news, and video files are migratable only when their
        // exact basename is recorded by MetaSync's generator/configuration.
        if (in_array($bn, $tracked_names, true) && $generator_ran) {
            $ours[] = $file;
            $metasync_files_found = true;
            continue;
        }

        if ($bn === 'news-sitemap.xml' && null !== get_option('metasync_news_sitemap_settings', null)) {
            $ours[] = $file;
            $metasync_files_found = true;
            continue;
        }
        if ($bn === 'video-sitemap.xml' && null !== get_option('metasync_video_sitemap_settings', null)) {
            $ours[] = $file;
            $metasync_files_found = true;
        }
    }

    // Do not infer ownership of sitemap_index.xml from another sitemap: Yoast,
    // Rank Math, and other SEO plugins commonly use the same root filename.
    // It must be explicitly recorded in MetaSync's tracked file list.
    $ours = array_values(array_unique($ours));

    if (empty($ours)) {
        return;
    }

    $migrated_files = [];

    foreach ($ours as $file) {
        $bn = basename($file);
        $content = @file_get_contents($file);
        if (false !== $content) {
            $tkey = 'metasync_vsm_' . md5($bn);
            // The news sitemap's entries are only valid inside Google News'
            // 48-hour window, so it must not be migrated in under a 30-day
            // TTL — that would re-introduce the staleness the generator's
            // own bounded TTL exists to prevent. Regenerate-on-miss rebuilds
            // it with a fresh date_query when this expires.
            $ttl = ('news-sitemap.xml' === $bn) ? (int) (DAY_IN_SECONDS / 4) : 30 * DAY_IN_SECONDS;
            set_transient($tkey, $content, $ttl);
            if (false !== get_transient($tkey)) {
                // The parked transient doubles as a 30-day backup of the
                // content before the file is removed from disk.
                @wp_delete_file($file);
                $virtual_index[$bn] = $tkey;
                if ($bn !== 'sitemap_index.xml' && $bn !== 'news-sitemap.xml' && $bn !== 'video-sitemap.xml') {
                    $migrated_files[] = [
                        'filename' => $bn,
                        'url'      => home_url('/' . $bn),
                        'lastmod'  => current_time('mysql', true),
                    ];
                }
            }
        }
    }

    update_option('metasync_sitemap_virtual_index', $virtual_index, false);

    if (!empty($migrated_files)) {
        update_option('metasync_sitemap_files', $migrated_files);
        update_option('metasync_sitemap_last_generated', current_time('mysql'));
    }
}

/**
 * Consent-gated failure signal for a migration step; the caller rethrows, so
 * behavior is unchanged. Step is a fixed label, never an exception message.
 */
function metasync_track_upgrade_failure($from, $to, $step)
{
    try {
        // Deduped per step per day: a migration that keeps failing never stores
        // the new version, so this runs again on every request.
        Metasync_PostHog::get_instance(); // Registers the handler (init:1 ordering).
        Metasync_PostHog::feature_once('plugin_upgrade_result', array(
            'from_version' => substr((string) $from, 0, 20),
            'to_version' => substr((string) $to, 0, 20),
            'success' => false,
            'failed_step' => $step,
            'duration_bucket' => '',
        ), 'fail:' . $step . ':' . substr((string) $from, 0, 20) . ':' . substr((string) $to, 0, 20), DAY_IN_SECONDS);
    } catch (\Throwable $ignored) {
        // Tracking must never mask the original failure.
    }
}

/**
 * Remove minification cache files that older versions may have generated from
 * PHP-backed asset URLs. A failed or interrupted purge remains retryable.
 */
function metasync_purge_php_source_minification_cache(): void
{
	$status = get_option('metasync_speed_cache_php_source_purge_done', false);
	if ('done' === $status) {
		return;
	}

	$now = time();
	if (is_array($status)) {
		if ('verify' === ($status['state'] ?? '') && $now < (int) ($status['verify_after'] ?? 0)) {
			return;
		}
		if ('failed' === ($status['state'] ?? '') && $now < (int) ($status['retry_after'] ?? 0)) {
			return;
		}
		if ('running' === ($status['state'] ?? '') && $now - (int) ($status['started_at'] ?? 0) < 300) {
			return;
		}
	}

	if (false === $status) {
		if (!add_option('metasync_speed_cache_php_source_purge_done', array('state' => 'running', 'started_at' => $now), '', false)) {
			return;
		}
	} else {
		update_option('metasync_speed_cache_php_source_purge_done', array('state' => 'running', 'started_at' => $now), false);
	}

	if (class_exists('Metasync_Minification_Cache') && Metasync_Minification_Cache::purge_all()) {
		// Verify once after a short grace period so an in-flight legacy request
		// that finishes after this purge cannot leave a stale source copy behind.
		if (is_array($status) && 'verify' === ($status['state'] ?? '')) {
			update_option('metasync_speed_cache_php_source_purge_done', 'done', false);
		} else {
			update_option('metasync_speed_cache_php_source_purge_done', array('state' => 'verify', 'verify_after' => $now + 60), false);
		}
	} else {
		update_option('metasync_speed_cache_php_source_purge_done', array('state' => 'failed', 'retry_after' => $now + 300), false);
	}
}

/**
 * Check for plugin updates and run migrations if needed
 */
function check_metasync_updates()
{
    static $checked = false;
    if ($checked) return;
    $checked = true;

    $current_version = get_option('metasync_version', '0.0.0');
    $plugin_version = METASYNC_VERSION;

	metasync_purge_php_source_minification_cache();
    
    // If versions don't match, run migration. Dev builds store the 9.9.9
    // placeholder version, which compares greater than every real release —
    // once stored, a plain "<" comparison never fires again and migrations
    // are silently skipped forever. Also enter when the stored version is the
    // placeholder but the running version is a real release, so the migration
    // runner's dev-build escape hatch becomes reachable and the stored version
    // is corrected to the real release.
    if (version_compare($current_version, $plugin_version, '<')
        || ('9.9.9' === $current_version && '9.9.9' !== $plugin_version)) {
        // Import whitelabel settings only if the JSON file is new or changed
        // (prevents overwriting admin UI changes on every version check)
        Metasync_Activator::check_whitelabel_settings_update();

        // A normal WordPress.org update removes the bundled JSON file. Reapply
        // the branding stored in the database so ZIP-installed white-label
        // sites keep their header branding after the normal update completes.
        Metasync_Activator::sync_plugin_file_headers(true);

        $upgrade_started = microtime(true);

        // Run version-specific migrations first
        try {
            MetaSync_DBMigration::run_version_migrations($current_version, $plugin_version);
        } catch (\Throwable $e) {
            metasync_track_upgrade_failure($current_version, $plugin_version, 'version_migrations');
            throw $e;
        }

        // Sitemap caches outlive the update: the entries transient lasts 30
        // days and the news/video XML documents persist until a rebuild is
        // flagged. Enumeration-logic changes (e.g. password-protected URLs
        // now excluded) must reach sites that publish nothing for weeks, so
        // drop the caches once on version change instead of waiting for the
        // next post save. Mirrors
        // Metasync_Sitemap_Generator::mark_sitemaps_stale() without
        // instantiating the generator (its constructor re-registers
        // front-end hooks that the loader may already have registered).
        require_once plugin_dir_path(__FILE__) . 'sitemap/class-metasync-sitemap-generator.php';
        delete_transient(Metasync_Sitemap_Generator::ENTRIES_TRANSIENT);
        $upgrade_news_settings = get_option('metasync_news_sitemap_settings', array());
        $upgrade_video_settings = get_option('metasync_video_sitemap_settings', array());
        update_option('metasync_sitemap_stale', array(
            'general' => true,
            'news'    => !empty($upgrade_news_settings['enabled']),
            'video'   => !empty($upgrade_video_settings['enabled']),
        ), false);

        // The developer endpoint-switching panel has been removed. Reset its
        // persisted staging mode so upgrades cannot keep routing API requests
        // to staging without a visible warning or a supported recovery path.
        delete_option('metasync_dev_endpoint_mode');

        // The one-time Beaver Builder sitemap regeneration that used to run on
        // 'init' after this upgrade has been removed: it ran a full sitemap
        // rebuild inside ordinary page requests, and on hosts where the build
        // exceeded max_execution_time its done-flag was never written, so the
        // rebuild repeated on every page view until the site 503'd. The Beaver
        // Builder exclusion itself lives in the generator. This upgrade already
        // marks the sitemaps stale (see above), so the next crawler request or
        // admin Generate rebuilds them without the template entries. Drop the
        // leftover done-flag: on sites stuck in the retry loop the unset flag
        // is what kept re-arming it.
        delete_option('metasync_sitemap_bb_exclusion_applied');

        // Migration for v2.7.0+: Remove AI Agent, switch to plugin auth token, make MCP always-on
        if (version_compare($current_version, '2.7.0', '<')) {
            // Remove old MCP API key option
            delete_option('metasync_mcp_api_key');

            // Remove MCP enabled/disabled toggle option (MCP is now always enabled)
            delete_option('metasync_mcp_enabled');

            // Remove AI Agent settings (AI Agent has been removed)
            delete_option('metasync_ai_agent_mcp_config');
            delete_option('metasync_ai_agent_ai_config');
            delete_option('metasync_ai_agent_enabled');

            // Ensure plugin auth token exists
            if (Metasync::get_plugin_auth_token() === '') {
                Metasync::store_plugin_auth_token(wp_generate_password(32, false, false));
            }
        }

        // One-time purge of stale OTTO SEO cron backlog.
        // Prior versions could accumulate thousands of metasync_process_seo_job and
        // metasync_process_otto_crawl_url_job events due to unbounded rescheduling.
        // Clear the backlog once on update; the new code prevents re-accumulation.
        if (!get_option('metasync_wp299_cron_cleanup_done')) {
            wp_unschedule_hook('metasync_process_seo_job');
            wp_unschedule_hook('metasync_process_otto_crawl_url_job');
            wp_unschedule_hook('metasync_process_otto_batch_cache_job');
            update_option('metasync_wp299_cron_cleanup_done', true, false);
        }

        // One-time cleanup of canonical values corrupted to the literal
        // "Array" (emitted as http://Array once the 2.6.16 canonical filters
        // started reading them). The sanitizer prevents new corruption; this
        // repairs the rows already in the database. Cache purge below pushes
        // the clean pages live. Claimed via add_option() — it fails if the row
        // already exists, so concurrent requests can't run the cleanup twice,
        // and the claim lands BEFORE the work: everything inside is idempotent
        // and the read-side sanitizer already protects output if a run is
        // interrupted.
        if (false === get_option('metasync_canonical_cleanup_done')
            && add_option('metasync_canonical_cleanup_done', 'running', '', false)) {
            MetaSync_DBMigration::cleanup_corrupted_canonicals();
            update_option('metasync_canonical_cleanup_done', 'done', false);
        }

        // One-time repair of Local Business logos corrupted to "http://<id>".
        // The sanitizer fix stopped new corruption; this restores the
        // attachment ID on sites that saved a logo before it. The corrupted
        // value encodes the original ID exactly, so the rewrite is lossless.
        // Claimed via add_option() — it fails when the row already exists, so
        // concurrent requests can't run the repair twice, and the claim lands
        // BEFORE the work: the repair itself is idempotent, and the read-side
        // normalisation in the schema output and admin preview already
        // protects output if a run is interrupted.
        if (false === get_option('metasync_local_seo_logo_repair_done')
            && add_option('metasync_local_seo_logo_repair_done', 'running', '', false)) {
            MetaSync_DBMigration::repair_corrupted_local_seo_logo();
            update_option('metasync_local_seo_logo_repair_done', 'done', false);
        }

        // One-time removal of the legacy LinkGraph token / customer ID from
        // the stored settings. The login that populated them is gone; this
        // clears the leftover credential. Claimed via add_option() before the
        // work, like the cleanups above; the purge itself is idempotent.
        if (false === get_option('metasync_linkgraph_credentials_purge_done')
            && add_option('metasync_linkgraph_credentials_purge_done', 'running', '', false)) {
            MetaSync_DBMigration::purge_legacy_linkgraph_credentials();
            update_option('metasync_linkgraph_credentials_purge_done', 'done', false);
        }


        // Migrate physical sitemap files on version update.
        metasync_migrate_physical_sitemaps();

        // Run full migration to ensure all tables are up to date
        try {
            MetaSync_DBMigration::run_migrations();
        } catch (\Throwable $e) {
            metasync_track_upgrade_failure($current_version, $plugin_version, 'table_migrations');
            throw $e;
        }
        
        // Update stored version
        update_option('metasync_version', $plugin_version);

        // Once per upgrade: the stored version above stops this block re-running.
        $elapsed = microtime(true) - $upgrade_started;
        Metasync_PostHog::get_instance(); // Registers the handler: this runs at init:1, before the analytics init.
        Metasync_PostHog::feature('plugin_upgrade_result', array(
            'from_version' => substr((string) $current_version, 0, 20),
            'to_version' => substr((string) $plugin_version, 0, 20),
            'success' => true,
            'failed_step' => '',
            'duration_bucket' => $elapsed < 1 ? 'under_1s' : ($elapsed < 5 ? '1_5s' : ($elapsed < 30 ? '5_30s' : 'over_30s')),
        ));
        
        // Clear all cache plugins after update
        Metasync_Cache_Purge::purge_all('plugin_update');
        
        // Log the update
        //error_log("MetaSync: Plugin updated from {$current_version} to {$plugin_version}. Database migration completed.");
    }
}

// Hook into WordPress init to check for updates
add_action('init', 'check_metasync_updates', 3);

/**
 * Handle whitelabel settings import after plugin is updated via WordPress admin
 * This hook fires when plugins are installed/updated through the WordPress updater
 *
 * @param WP_Upgrader $upgrader WP_Upgrader instance
 * @param array $hook_extra Extra arguments passed to hooked filters
 */
function metasync_handle_plugin_upgrade($upgrader, $hook_extra)
{
    // Only process plugin updates/installs
    if (!isset($hook_extra['type']) || $hook_extra['type'] !== 'plugin') {
        return;
    }

    // By the time upgrader_process_complete fires, the upgrader may have
    // deleted the directory this (old, still-in-memory) copy of the plugin was
    // loaded from — e.g. when the installed dir name differs from the package's
    // root dir ('metasync-develop' vs 'metasync'). The Composer classmap then
    // points at files that no longer exist, so autoloading Metasync_Activator
    // below would fatal. Bail instead; the whitelabel re-import runs on the next
    // request via check_metasync_updates() once the new copy is active.
    if (!class_exists('Metasync_Activator', false)) {
        $activator = __DIR__ . '/includes/class-metasync-activator.php';
        if (!is_file($activator)) {
            return;
        }
        require_once $activator;
    }

    // Only process install and update actions
    if (!isset($hook_extra['action']) || !in_array($hook_extra['action'], ['install', 'update'], true)) {
        return;
    }

    $this_plugin = plugin_basename(__FILE__);
    $this_plugin_slug = dirname($this_plugin); // Get 'metasync' from 'metasync/metasync.php'
    $should_import = false;
    $is_metasync_update = false;

    // Handle bulk updates
    if (isset($hook_extra['bulk']) && $hook_extra['bulk'] === true && isset($hook_extra['plugins'])) {
        foreach ($hook_extra['plugins'] as $plugin) {
            // Match by exact path OR by plugin slug/directory
            if ($plugin === $this_plugin || dirname($plugin) === $this_plugin_slug) {
                $should_import = true;
                $is_metasync_update = true;
                break;
            }
        }
    }

    // Handle single plugin update/install
    if (isset($hook_extra['plugin'])) {
        $plugin = $hook_extra['plugin'];
        // Match by exact path OR by plugin slug/directory
        if ($plugin === $this_plugin || dirname($plugin) === $this_plugin_slug) {
            $should_import = true;
            $is_metasync_update = true;
        }
    }

    // SPECIAL CASE: When uploading plugin via "Add New > Upload Plugin",
    // WordPress doesn't set the 'plugin' parameter during 'install' action.
    // Check if we can get the plugin info from the upgrader result or whitelabel file exists.
    if (!$should_import && $hook_extra['action'] === 'install') {
        // Check upgrader result for destination
        if (isset($upgrader->result) && isset($upgrader->result['destination'])) {
            $destination = $upgrader->result['destination'];
            // Check if destination contains our plugin slug
            if (strpos($destination, $this_plugin_slug) !== false) {
                $should_import = true;
                $is_metasync_update = true;
            }
        }

        // Fallback: Check if whitelabel file exists in our plugin directory
        // This means our plugin was just installed/updated with whitelabel settings
        if (!$should_import) {
            $whitelabel_file = Metasync_Activator::get_whitelabel_settings_file();
            if ($whitelabel_file !== false) {
                $should_import = true;
            }
        }
    }

    if ($should_import) {
        Metasync_Activator::check_whitelabel_settings_update(true);
    }

    // A normal update removes the bundled settings file. Reapply branding from
    // the database for the MetaSync plugin that was just replaced.
    if ($is_metasync_update && $hook_extra['action'] === 'update') {
        Metasync_Activator::sync_plugin_file_headers(true);
    }
}

// Hook into WordPress upgrader to detect plugin updates
add_action('upgrader_process_complete', 'metasync_handle_plugin_upgrade', 10, 2);

/**
 * Fallback: Check for whitelabel file changes on admin pages
 * This handles edge cases where upgrader_process_complete doesn't fire
 * (e.g., FTP uploads, manual file replacements)
 * Only checks once per admin request to minimize performance impact
 */
function metasync_check_whitelabel_on_admin()
{
    static $checked = false;
    if ($checked || !current_user_can('manage_options')) {
        return;
    }
    $checked = true;

    require_once plugin_dir_path(__FILE__) . 'includes/class-metasync-activator.php';

    // Surface a persistently failing White Label import instead of
    // retrying it silently on every admin request.
    add_action('admin_notices', array('Metasync_Activator', 'render_whitelabel_import_failure_notice'));

    Metasync_Activator::check_whitelabel_settings_update();
}

// Retry package imports on an authorized admin request when an update completed
// through the public version-check or stale-classmap fallback path.
add_action('admin_init', 'metasync_check_whitelabel_on_admin', 1);

// Include Media Optimization Module
if (!metasync_is_non_metasync_admin_ajax()) {
    require_once plugin_dir_path(__FILE__) . 'media-optimization/media-optimization-loader.php';
}

// Include Code Minification & Delivery Module
if (!metasync_is_non_metasync_admin_ajax()) {
    require_once plugin_dir_path(__FILE__) . 'code-minification/code-minification-loader.php';
}


function run_metasync()
{
	$plugin = new Metasync();
	$plugin->run();
}
run_metasync();

// MCP server bootstrap (server + tool registration) extracted to keep this entry file lean.
require_once plugin_dir_path( __FILE__ ) . 'includes/mcp-server-bootstrap.php';

/**
 * Schedule a daily cron event to auto-purge Sync History records older than 90 days.
 */
function metasync_schedule_sync_log_cleanup() {
	if (!wp_next_scheduled('metasync_sync_log_daily_cleanup')) {
		wp_schedule_event(time(), 'daily', 'metasync_sync_log_daily_cleanup');
	}
}
add_action('wp', 'metasync_schedule_sync_log_cleanup');

/**
 * Cron callback: delete Sync History records older than 90 days.
 */
function metasync_sync_log_cleanup_handler() {
	$sync_db = new Metasync_Sync_History_Database();
	$sync_db->delete_older_than_days(90);
}
add_action('metasync_sync_log_daily_cleanup', 'metasync_sync_log_cleanup_handler');

/**
 * Output DYO initialization flag to the frontend
 * Makes window.__SA_DYO_INITIALIZED__ = true available in the DOM
 * This indicates the Search Atlas plugin is active and initialized
 */
function metasync_output_dyo_init_flag() {
	echo '<script>window.__SA_DYO_INITIALIZED__=true;</script>' . "\n";
}
add_action('wp_head', 'metasync_output_dyo_init_flag', 1);

// Shared analytics helper is loaded in all request contexts so server-side feature
// events can use the same consent gate as admin analytics.
require_once plugin_dir_path( __FILE__ ) . 'includes/class-metasync-posthog.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-metasync-analytics-consent-notice.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-metasync-mcp-key-notice.php';

/**
 * Runtime feature initialisers (GA4, API backoff, review notice, JWT accessor,
 * debug mode) extracted to keep this entry file lean.
 */
require_once plugin_dir_path( __FILE__ ) . 'includes/metasync-runtime-init.php';

/**
 * Append a "Website Studio" post state to LPS-synced / MetaSync custom pages in
 * the admin Pages list, so site owners can tell at a glance which pages are
 * managed by Website Studio and shouldn't be hand-edited.
 *
 * Hooks WordPress core's display_post_states filter — the same mechanism that
 * renders the grey inline tags like "— Front Page" / "— Draft" — so the label
 * is native-styled and only appears next to relevant page titles, with no
 * custom admin column.
 *
 * @param string[] $post_states Existing post-state labels keyed by slug.
 * @param WP_Post  $post        The post being listed.
 * @return string[] Possibly-augmented post states.
 */
function metasync_add_lps_post_state($post_states, $post) {
	// metasync_is_custom_or_lps_page() lives in otto/otto_pixel.php, which is NOT
	// loaded on non-MetaSync admin-ajax requests (e.g. Quick Edit's inline-save,
	// where this filter still fires), so guard against the undefined function.
	if (!function_exists('metasync_is_custom_or_lps_page')) {
		return $post_states;
	}
	if (!metasync_is_custom_or_lps_page($post->ID)) {
		return $post_states;
	}
	$post_states['metasync_website_studio'] = __('Website Studio', 'metasync');
	return $post_states;
}


/**
 * Oxygen Builder Compatibility
 * Auto re-signs [oxygen] dynamic-data shortcodes when their HMAC signatures
 * are invalid (e.g. after design-set import or site migration).
 * Runs once on admin_init; skips entirely when Oxygen is inactive.
 */
if (is_admin()) {
	add_action('admin_init', ['Metasync_Oxygen_Compat', 'maybe_resign_shortcodes'], 20);
	add_filter('display_post_states', 'metasync_add_lps_post_state', 10, 2);
}
