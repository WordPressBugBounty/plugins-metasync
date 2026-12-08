<?php
// If this file is called directly, abort.
if (!defined('ABSPATH')) {
	exit;
}

/**
 * WordPress Site Health Integration for MetaSync
 *
 * Provides comprehensive WordPress cron queue health monitoring across all plugins,
 * themes, and core functionality. Helps administrators identify queue overflow issues
 * from any source while showing MetaSync's contribution.
 *
 * @link       https://searchatlas.com
 * @since      1.0.0
 *
 * @package    Metasync
 * @subpackage Metasync/includes
 */

/**
 * Site Health integration class.
 *
 * Monitors the entire WordPress cron system and provides detailed statistics
 * about pending jobs, recurring events, and plugin-specific contributions.
 *
 * @since      1.0.0
 * @package    Metasync
 * @subpackage Metasync/includes
 * @author     Engineering Team <support@searchatlas.com>
 */
class Metasync_Site_Health
{
	/**
	 * Maximum safe cron option size (3MB)
	 * Above this size, we won't attempt to load the cron array
	 */
	const MAX_SAFE_CRON_SIZE = 3145728; // 3MB

	/**
	 * Maximum jobs to count before early exit
	 * Prevents excessive processing on sites with huge queues
	 */
	const MAX_COUNT_THRESHOLD = 5000;

	/**
	 * Threshold for recommended status warning
	 * One-time pending jobs above this trigger a warning
	 */
	const PENDING_JOBS_THRESHOLD = 1000;

	/**
	 * Memory usage threshold for critical status (90%)
	 * Memory usage above this percentage triggers critical warning
	 */
	const MEMORY_CRITICAL_THRESHOLD = 90;

	/**
	 * OTTO API rate limit hits in 24h that trigger a recommended warning
	 */
	const RATE_LIMIT_WARNING_THRESHOLD = 5;

	/**
	 * OTTO API rate limit hits in 24h that trigger a critical warning
	 */
	const RATE_LIMIT_CRITICAL_THRESHOLD = 20;

	/**
	 * Failed MetaSync cron actions in 24h that trigger a recommended warning
	 */
	const FAILED_ACTIONS_THRESHOLD = 100;

	/**
	 * Initialize the Site Health integration
	 *
	 * @since    1.0.0
	 */
	public function __construct()
	{
		// Register debug information for Site Health Info tab
		$this->register_debug_information();
	}

	/**
	 * Register MetaSync debug information for the Site Health Info tab
	 *
	 * @since    1.0.0
	 */
	private function register_debug_information()
	{
		add_filter( 'debug_information', [ $this, 'add_debug_info' ] );
	}

	/**
	 * Site Health test: is the installed plugin version current?
	 *
	 * Registered with the other direct tests in register_tests(). Uses the
	 * same data source as the admin update banner (the wordpress.org update
	 * transient and the stored plugin version), so both surfaces agree. A
	 * major/minor gap reports critical, a patch-only gap recommended, and a
	 * current install good. Copy stays brand-neutral for white-labelled sites.
	 *
	 * @since    1.0.0
	 * @return   array    Site Health test result.
	 */
	public function run_version_status_test() {
		$plugin_name       = Metasync::get_effective_plugin_name();
		$installed_version = get_option( 'metasync_version', '0.0.0' );

		$result = [
			'label'       => sprintf(
				/* translators: %s: plugin name. */
				__( '%s is up to date', 'metasync' ),
				$plugin_name
			),
			'status'      => 'good',
			'badge'       => [
				'label' => __( 'Security', 'metasync' ),
				'color' => 'blue',
			],
			'description' => sprintf(
				'<p>%s</p>',
				esc_html(
					sprintf(
						/* translators: 1: plugin name, 2: version number. */
						__( 'You are running %1$s version %2$s.', 'metasync' ),
						$plugin_name,
						$installed_version
					)
				)
			),
			'actions'     => '',
			'test'        => 'metasync_version',
		];

		$plugin_file    = plugin_basename( dirname( __DIR__ ) . '/metasync.php' );
		$update_plugins = get_site_transient( 'update_plugins' );
		$latest_version = '';
		if ( $update_plugins
			&& isset( $update_plugins->response[ $plugin_file ]->new_version )
			&& is_string( $update_plugins->response[ $plugin_file ]->new_version ) ) {
			$latest_version = $update_plugins->response[ $plugin_file ]->new_version;
		}

		if ( ! ( $latest_version !== '' && version_compare( $installed_version, $latest_version, '<' ) ) ) {
			return $result;
		}

		$critical = Metasync::is_version_minor_or_more_behind( $installed_version, $latest_version );

		$result['status'] = $critical ? 'critical' : 'recommended';
		$result['label']  = $critical
			? sprintf(
				/* translators: %s: plugin name. */
				__( '%s is significantly out of date', 'metasync' ),
				$plugin_name
			)
			: sprintf(
				/* translators: %s: plugin name. */
				__( '%s has an update available', 'metasync' ),
				$plugin_name
			);
		$result['badge']['color'] = $critical ? 'red' : 'orange';
		$result['description']    = sprintf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: installed version, 2: available version. */
					__( 'You are running version %1$s while version %2$s is available. The update includes fixes for known issues that can affect how search engines see your site.', 'metasync' ),
					$installed_version,
					$latest_version
				)
			)
		);
		$result['actions'] = sprintf(
			'<p><a class="button button-primary" href="%s">%s</a></p>',
			esc_url( admin_url( 'update-core.php' ) ),
			__( 'Update now', 'metasync' )
		);

		return $result;
	}

	/**
	 * Build an HTML anchor tag pointing to a MetaSync admin page.
	 *
	 * Uses the whitelabel-aware static page slug from Metasync_Admin so that
	 * links remain correct on white-labelled installs.
	 *
	 * @since    1.0.0
	 * @param    string    $path     URL fragment appended after the page slug (e.g. '&tab=general' or '-sync-log').
	 *                               Use an empty string to link to the plugin root page.
	 * @param    string    $label    Visible link text shown to the administrator.
	 * @return   string              HTML anchor tag, ready to embed in a description string.
	 */
	private function get_admin_link( string $path, string $label ): string
	{
		$url = admin_url( 'admin.php?page=' . Metasync_Admin::$page_slug . $path );
		return sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html( $label ) );
	}

	/**
	 * Add MetaSync debug information section to the Site Health Info tab
	 *
	 * Registers a debug information group with the whitelabeled plugin name.
	 *
	 * @since    1.0.0
	 * @param    array    $info    Existing debug information
	 * @return   array             Updated debug information with MetaSync fields
	 */
	public function add_debug_info( $info )
	{
		$plugin_name = Metasync::get_effective_plugin_name();

		$queue_stats        = $this->get_queue_stats();
		$failed_stats       = $this->get_failed_actions_stats();
		$performance_fields = $this->get_performance_settings();

		$sync_db         = new Metasync_Sync_History_Database();
		$sync_stats      = $sync_db->get_statistics();
		$completed_count = isset( $sync_stats->published_count ) ? (int) $sync_stats->published_count : 0;

		$memory_stats = $this->get_memory_stats();
		$unlimited    = $memory_stats['limit_bytes'] === -1;

		$rate_limit_log    = get_option( 'metasync_otto_rate_limit_log', [] );
		$last_backoff_time = ! empty( $rate_limit_log ) ? max( $rate_limit_log ) : null;
		$last_backoff_value = $last_backoff_time
			? wp_date( 'Y-m-d H:i:s', $last_backoff_time ) . ' (' . human_time_diff( $last_backoff_time ) . ' ago)'
			: __( 'Never', 'metasync' );

		$otto_job_counts = class_exists( 'Metasync_Otto_Job_Status' ) ? Metasync_Otto_Job_Status::counts() : [];
		$otto_job_fields = [];
		if ( ! empty( $otto_job_counts ) ) {
			$otto_job_fields = [
				'otto_jobs_accepted' => [
					'label' => __( 'Crawl Jobs - Accepted', 'metasync' ),
					'value' => (int) $otto_job_counts['accepted'],
				],
				'otto_jobs_retrying' => [
					'label' => __( 'Crawl Jobs - Retrying', 'metasync' ),
					'value' => (int) $otto_job_counts['retrying'],
				],
				'otto_jobs_completed' => [
					'label' => __( 'Crawl Jobs - Completed', 'metasync' ),
					'value' => (int) $otto_job_counts['completed'],
				],
				'otto_jobs_failed' => [
					'label' => __( 'Crawl Jobs - Failed', 'metasync' ),
					'value' => (int) $otto_job_counts['failed'],
				],
				'otto_jobs_pending' => [
					'label' => __( 'Crawl Jobs - Queued Overflow', 'metasync' ),
					'value' => (int) $otto_job_counts['pending'],
				],
			];
		}

		$info['metasync'] = [
			'label'  => $plugin_name,
			'fields' => [
				'version' => [
					'label' => __( 'Plugin Version', 'metasync' ),
					'value' => METASYNC_VERSION,
				],
				'queue_pending' => [
					'label' => __( 'Queue - Pending Jobs', 'metasync' ),
					'value' => isset( $queue_stats['metasync_pending'] ) ? (int) $queue_stats['metasync_pending'] : 0,
				],
				'queue_completed' => [
					'label' => __( 'Queue - Completed Jobs', 'metasync' ),
					'value' => $completed_count,
				],
				'queue_failed_24h' => [
					'label' => __( 'Queue - Failed Jobs (last 24h)', 'metasync' ),
					'value' => isset( $failed_stats['count'] ) ? (int) $failed_stats['count'] : 0,
				],
			] + $performance_fields + $otto_job_fields + [
				'last_api_backoff' => [
					'label' => __( 'Last API Backoff Event', 'metasync' ),
					'value' => $last_backoff_value,
				],
				'memory_limit' => [
					'label' => __( 'Memory - PHP Limit', 'metasync' ),
					'value' => $memory_stats['limit_formatted'],
				],
				'memory_current' => [
					'label' => __( 'Memory - Current Usage', 'metasync' ),
					'value' => $memory_stats['current_formatted'],
				],
				'memory_peak' => [
					'label' => __( 'Memory - Peak Usage', 'metasync' ),
					'value' => $memory_stats['peak_formatted'],
				],
				'memory_percentage' => [
					'label' => __( 'Memory - Usage Percentage', 'metasync' ),
					'value' => $unlimited ? __( 'N/A (unlimited)', 'metasync' ) : $memory_stats['percentage'] . '%',
				],
				'memory_available' => [
					'label' => __( 'Memory - Available', 'metasync' ),
					'value' => $memory_stats['available_formatted'],
				],
			],
		];

		return $info;
	}

	/**
	 * Register Site Health tests with WordPress
	 *
	 * Hooks into the site_status_tests filter to add our custom tests.
	 * Uses 'direct' test type which runs immediately when the Site Health page is loaded.
	 *
	 * @since    1.0.0
	 */
	public function register_tests()
	{
		add_filter('site_status_tests', function ($tests) {
			// WordPress Cron Queue Health Check
			$tests['direct']['metasync_queue_size'] = [
				'label' => __('WordPress Cron Queue Health', 'metasync'),
				'test' => [$this, 'queue_size_check']
			];
			
			// Memory Usage Health Check
			$tests['direct']['metasync_memory_usage'] = [
				'label' => __('PHP Memory Usage', 'metasync'),
				'test' => [$this, 'memory_usage_check']
			];

			// OTTO API Rate Limit Health Check
			$tests['direct']['metasync_otto_rate_limit'] = [
				/* translators: 1: effective plugin name, 2: OTTO name. */
				'label' => sprintf(__('%1$s %2$s API Rate Limit', 'metasync'), Metasync::get_effective_plugin_name(), Metasync::get_whitelabel_otto_name()),
				'test' => [$this, 'otto_rate_limit_check']
			];

			// Debug Mode Health Check
			$tests['direct']['metasync_debug_mode'] = [
				'label' => __('WordPress Debug Mode', 'metasync'),
				'test'  => [$this, 'debug_mode_check']
			];

			// Failed Actions Health Check
			$tests['direct']['metasync_failed_actions'] = [
				/* translators: %s: effective plugin name (whitelabel-aware). */
				'label' => sprintf(__('%s Failed Actions', 'metasync'), Metasync::get_effective_plugin_name()),
				'test'  => [$this, 'failed_actions_check']
			];

			// OTTO Crawl Job Reliability Health Check
			$tests['direct']['metasync_otto_job_reliability'] = [
				/* translators: %s: OTTO name (whitelabel). */
				'label' => sprintf(__('%s Crawl Job Reliability', 'metasync'), Metasync::get_whitelabel_otto_name()),
				'test'  => [$this, 'otto_job_reliability_check']
			];

			// Plugin Version Health Check (current vs the wordpress.org advertised one)
			$tests['direct']['metasync_version'] = [
				'label' => __('Plugin Version', 'metasync'),
				'test'  => [$this, 'run_version_status_test']
			];

			return $tests;
		});
	}

	/**
	 * Get the size of the cron option in the database using direct SQL
	 *
	 * This method checks the byte size of the serialized cron data WITHOUT
	 * loading and unserializing it, providing excellent performance even
	 * on sites with bloated cron queues.
	 *
	 * @since    1.0.0
	 * @return   int    Size in bytes of the cron option_value
	 */
	private function get_cron_option_size()
	{
		global $wpdb;
		
		$size = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Site Health diagnostic — live on-demand size probe in wp-admin; caching would serve stale sizes
			$wpdb->prepare(
				"SELECT LENGTH(option_value) FROM {$wpdb->options} WHERE option_name = %s",
				'cron'
			)
		);
		
		return (int) $size;
	}

	/**
	 * Get comprehensive queue statistics with bifurcated breakdown
	 *
	 * Analyzes the entire WordPress cron system and categorizes jobs:
	 * - One-time events (true pending jobs that are removed after execution)
	 * - Recurring events (permanent schedule entries that never get removed)
	 * - MetaSync-specific contribution (subset of the above)
	 *
	 * Uses performance-safe approach with early size check and count limits.
	 *
	 * @since    1.0.0
	 * @return   array    Array containing statistics or error information
	 */
	private function get_queue_stats()
	{
		// First check size for safety - don't load huge cron arrays
		$size = $this->get_cron_option_size();
		
		// If cron data is excessively large (>3MB), don't try to load it
		if ($size > self::MAX_SAFE_CRON_SIZE) {
			return [
				'error' => 'excessive_size',
				'size' => $size,
				'one_time' => -1,
				'recurring' => -1,
				'metasync_pending' => -1
			];
		}
		
		// Safe to load the cron array now
		$cron = _get_cron_array();
		
		if (empty($cron)) {
			return [
				'one_time' => 0,
				'recurring' => 0,
				'metasync_pending' => 0
			];
		}
		
		$one_time = 0;
		$recurring = 0;
		$metasync_pending = 0;
		
		// Loop through ALL WordPress cron jobs (core, plugins, themes, custom)
		foreach ($cron as $hooks) {
			foreach ($hooks as $hook => $events) {  // ALL hooks from ALL sources
				foreach ($events as $event) {
					// Distinguish by schedule property
					// schedule === false means one-time event (true pending job)
					// schedule !== false means recurring event (permanent schedule)
					if ($event['schedule'] === false) {
						// One-time event (true pending job)
						$one_time++;
						
						// Track MetaSync's contribution separately
						if (strpos($hook, 'metasync_') === 0) {
							$metasync_pending++;
						}
					} else {
						// Recurring event (permanent schedule entry)
						$recurring++;
					}
					
					// Early exit for performance - stop counting after threshold
					if ($one_time > self::MAX_COUNT_THRESHOLD) {
						return [
							'one_time' => self::MAX_COUNT_THRESHOLD,
							'recurring' => $recurring,
							'metasync_pending' => $metasync_pending,
							'truncated' => true
						];
					}
				}
			}
		}
		
		return [
			'one_time' => $one_time,
			'recurring' => $recurring,
			'metasync_pending' => $metasync_pending
		];
	}

	/**
	 * Main Site Health test for WordPress cron queue
	 *
	 * Performs comprehensive health check of the entire WordPress cron system.
	 * Returns formatted result array for WordPress Site Health UI.
	 *
	 * Status levels:
	 * - good: <=1,000 pending jobs
	 * - critical: >1,000 pending jobs or cron data excessively large (>3MB)
	 *
	 * @since    1.0.0
	 * @return   array    Site Health test result
	 */
	public function queue_size_check()
	{
		$stats = $this->get_queue_stats();
		
		// Handle excessive size error
		if (isset($stats['error']) && $stats['error'] === 'excessive_size') {
			return [
				'label' => __('WordPress cron queue is excessively large', 'metasync'),
				'status' => 'critical',
				'badge' => [
					'label' => Metasync::get_effective_plugin_name(),
					'color' => 'red'
				],
				'description' => sprintf(
					/* translators: %s: formatted size of the cron data. */
					'<p>' . __('The WordPress cron data is excessively large (%s). This can cause severe performance issues including slow page loads, high memory usage, and potential timeouts.', 'metasync') . '</p>' .
					'<p>' . __('This typically occurs when cron jobs accumulate from deactivated plugins or failed operations.', 'metasync') . '</p>',
					size_format($stats['size'])
				),
				'actions' => sprintf(
					'<p><strong>%s</strong></p>' .
					'<ul>' .
					'<li>%s</li>' .
					'<li>%s</li>' .
					'<li>%s</li>' .
					'</ul>',
					__('Recommended Actions:', 'metasync'),
					__('Use WP-CLI to list and clean up old cron jobs: <code>wp cron event list</code>', 'metasync'),
					__('Install a cron management plugin to identify and remove orphaned jobs', 'metasync'),
					__('Consider clearing the cron option and letting WordPress rebuild it from active plugins', 'metasync')
				),
				'test' => 'metasync_queue_size'
			];
		}
		
		$one_time_count = $stats['one_time'];
		$recurring_count = $stats['recurring'];
		$metasync_count = $stats['metasync_pending'];
		$truncated = isset($stats['truncated']) && $stats['truncated'];
		
		// Determine status based on TOTAL system-wide ONE-TIME jobs from ALL sources
		// This includes WordPress core, all plugins, themes, and custom code
		if ($one_time_count <= self::PENDING_JOBS_THRESHOLD) {
			$status = 'good';
			$label = __('WordPress cron queue is healthy', 'metasync');
		} else {
			$status = 'critical';
			$label = __('WordPress cron queue has high pending job count', 'metasync');
		}
		
		// Build detailed description showing system-wide statistics
		$description = sprintf(
			'<p><strong>%s</strong></p>' .
			'<ul>' .
			'<li>%s <strong>%s</strong></li>' .
			'<li>%s %d</li>' .
			'<li>%s %d</li>' .
			'</ul>',
			__('WordPress Cron Queue Statistics (All Sources):', 'metasync'),
			__('Total pending jobs (one-time events):', 'metasync'),
			/* translators: %d: number of pending one-time cron events. */
			$truncated ? sprintf(__('%d+', 'metasync'), $one_time_count) : number_format($one_time_count),
			__('Total scheduled events (recurring):', 'metasync'),
			$recurring_count,
			/* translators: %s: effective plugin name (whitelabel-aware). */
			sprintf(__('%s pending jobs:', 'metasync'), Metasync::get_effective_plugin_name()),
			$metasync_count
		);
		
		// Add context about what these numbers mean
		$description .= sprintf(
			'<p><em>%s</em></p>',
			__('Pending jobs are one-time tasks awaiting execution. Recurring events are permanent schedules that run automatically.', 'metasync')
		);
		
		// If status is not good, provide actionable recommendations. The
		// status is only ever 'good' or 'critical' here, so the previous
		// '=== recommended' comparison made this entire guidance block dead
		// code — exactly when the queue went critical, operators got no
		// diagnostics at all.
		if ($status !== 'good') {
			$description .= sprintf(
				'<p><strong>%s</strong></p>' .
				'<ul>' .
				'<li>%s</li>' .
				'<li>%s</li>' .
				'<li>%s</li>' .
				'</ul>',
				__('A high number of pending jobs may indicate:', 'metasync'),
				__('WordPress cron is not running properly (check if WP-Cron is disabled or blocked)', 'metasync'),
				__('High volume of scheduled tasks from plugins creating jobs faster than they can be processed', 'metasync'),
				__('Slow server performance or resource constraints preventing timely job execution', 'metasync')
			);
			
			// If MetaSync is a significant contributor, add specific guidance
			if ($metasync_count > 500) {
				$description .= sprintf(
					'<p><strong>%s</strong> %s</p>',
					/* translators: %s: effective plugin name (whitelabel-aware). */
					sprintf(__('%s Contribution:', 'metasync'), Metasync::get_effective_plugin_name()),
					sprintf(
						/* translators: 1: effective plugin name (whitelabel-aware), 2: formatted job count, 3: OTTO name (whitelabel). */
						__('%1$s has %2$s pending %3$s SEO processing jobs. This may indicate high crawl volume from %3$s or slow processing. Consider reviewing %3$s crawl settings if this number continues to grow.', 'metasync'),
						Metasync::get_effective_plugin_name(),
						number_format($metasync_count),
						Metasync::get_whitelabel_otto_name()
					)
				);
			}
			
			// Add helpful actions
			$description .= sprintf(
				'<p><strong>%s</strong></p>' .
				'<ul>' .
				'<li>%s</li>' .
				'<li>%s</li>' .
				'<li>%s</li>' .
				'</ul>',
				__('Recommended Actions:', 'metasync'),
				__('Verify WordPress cron is functioning: Tools → Site Health → Info → WordPress Constants → DISABLE_WP_CRON should be false', 'metasync'),
				__('Check server logs for cron execution errors or timeouts', 'metasync'),
				__('Consider using a real system cron instead of WP-Cron for better reliability', 'metasync')
			);

			$description .= sprintf(
				'<p>%s %s</p>',
				__( 'Quick link:', 'metasync' ),
				sprintf(
					'<a href="%s">%s</a>',
					esc_url( admin_url( 'site-health.php?tab=debug' ) ),
					esc_html( __( 'Site Health Info (check DISABLE_WP_CRON)', 'metasync' ) )
				)
			);
		}
		
		return [
			'label' => $label,
			'status' => $status,
			'badge' => [
				'label' => Metasync::get_effective_plugin_name(),
				'color' => $status === 'good' ? 'green' : 'red'
			],
			'description' => $description,
			'test' => 'metasync_queue_size'
		];
	}

	/**
	 * Convert PHP memory notation (e.g., "256M", "1G") to bytes
	 *
	 * @since    1.0.0
	 * @param    string    $value    Memory value from PHP configuration
	 * @return   int                 Memory value in bytes
	 */
	private function convert_to_bytes($value)
	{
		$value = trim($value);
		$last = strtolower($value[strlen($value) - 1]);
		$value = (int) $value;
		
		switch ($last) {
			case 'g':
				$value *= 1024;
				// Fall through
			case 'm':
				$value *= 1024;
				// Fall through
			case 'k':
				$value *= 1024;
				break;
			default:
				// Value is already in bytes or has no unit suffix
				break;
		}
		
		return $value;
	}

	/**
	 * Get comprehensive memory usage statistics
	 *
	 * Retrieves PHP memory configuration and current usage, calculating
	 * percentage and providing formatted human-readable values.
	 *
	 * @since    1.0.0
	 * @return   array    Array containing memory statistics
	 */
	private function get_memory_stats()
	{
		// Get memory limit from PHP configuration
		$memory_limit = ini_get('memory_limit');
		
		// Handle unlimited memory (-1)
		if ($memory_limit === '-1') {
			return [
				'limit' => -1,
				'limit_bytes' => -1,
				'limit_formatted' => __('Unlimited', 'metasync'),
				'current' => memory_get_usage(true),
				'current_formatted' => size_format(memory_get_usage(true)),
				'peak' => memory_get_peak_usage(true),
				'peak_formatted' => size_format(memory_get_peak_usage(true)),
				'percentage' => 0,
				'available' => -1,
				'available_formatted' => __('Unlimited', 'metasync')
			];
		}
		
		// Convert limit to bytes
		$limit_bytes = $this->convert_to_bytes($memory_limit);
		
		// Get current memory usage
		$current_usage = memory_get_usage(true);
		$peak_usage = memory_get_peak_usage(true);
		
		// Calculate percentage
		$percentage = ($current_usage / $limit_bytes) * 100;
		
		// Calculate available memory
		$available = $limit_bytes - $current_usage;
		
		return [
			'limit' => $memory_limit,
			'limit_bytes' => $limit_bytes,
			'limit_formatted' => size_format($limit_bytes),
			'current' => $current_usage,
			'current_formatted' => size_format($current_usage),
			'peak' => $peak_usage,
			'peak_formatted' => size_format($peak_usage),
			'percentage' => round($percentage, 2),
			'available' => $available,
			'available_formatted' => size_format($available)
		];
	}

	/**
	 * Main Site Health test for PHP memory usage
	 *
	 * Monitors PHP memory consumption and warns when approaching the limit.
	 * Helps prevent out-of-memory errors and performance issues.
	 *
	 * Status levels:
	 * - good: <=90% memory usage
	 * - critical: >90% memory usage
	 *
	 * @since    1.0.0
	 * @return   array    Site Health test result
	 */
	public function memory_usage_check()
	{
		$stats = $this->get_memory_stats();
		
		// Handle unlimited memory
		if ($stats['limit_bytes'] === -1) {
			return [
				'label' => __('PHP memory limit is unlimited', 'metasync'),
				'status' => 'good',
				'badge' => [
					'label' => Metasync::get_effective_plugin_name(),
					'color' => 'green'
				],
				'description' => sprintf(
					'<p>%s</p>' .
					'<p><strong>%s</strong></p>' .
					'<ul>' .
					'<li>%s %s</li>' .
					'<li>%s %s</li>' .
					'</ul>',
					__('PHP memory limit is set to unlimited. While this prevents memory errors, it may allow poorly optimized code to consume excessive server resources.', 'metasync'),
					__('Current Memory Usage:', 'metasync'),
					__('Current usage:', 'metasync'),
					$stats['current_formatted'],
					__('Peak usage:', 'metasync'),
					$stats['peak_formatted']
				),
				'test' => 'metasync_memory_usage'
			];
		}
		
		$percentage = $stats['percentage'];
		
		// Determine status based on memory usage percentage
		if ($percentage > self::MEMORY_CRITICAL_THRESHOLD) {
			$status = 'critical';
			$label = __('PHP memory usage is critically high', 'metasync');
		} else {
			$status = 'good';
			$label = __('PHP memory usage is healthy', 'metasync');
		}
		
		// Build detailed description
		$description = sprintf(
			'<p><strong>%s</strong></p>' .
			'<ul>' .
			'<li>%s %s (%s)</li>' .
			'<li>%s %s</li>' .
			'<li>%s %s</li>' .
			'<li>%s <strong>%.2f%%</strong></li>' .
			'<li>%s %s</li>' .
			'</ul>',
			__('PHP Memory Statistics:', 'metasync'),
			__('Memory limit:', 'metasync'),
			$stats['limit_formatted'],
			$stats['limit'],
			__('Current usage:', 'metasync'),
			$stats['current_formatted'],
			__('Peak usage:', 'metasync'),
			$stats['peak_formatted'],
			__('Usage percentage:', 'metasync'),
			$percentage,
			__('Available memory:', 'metasync'),
			$stats['available_formatted']
		);
		
		// Add context about memory usage
		if ($status === 'good') {
			$description .= sprintf(
				'<p><em>%s</em></p>',
				__('Memory usage is within acceptable limits. The site has sufficient memory available for normal operations.', 'metasync')
			);
		} else {
			// Critical status - provide actionable recommendations
			$description .= sprintf(
				'<p><strong>%s</strong></p>' .
				'<p>%s</p>' .
				'<ul>' .
				'<li>%s</li>' .
				'<li>%s</li>' .
				'<li>%s</li>' .
				'<li>%s</li>' .
				'</ul>',
				__('Critical Memory Usage Detected:', 'metasync'),
				__('PHP memory usage is critically high (>90%). This may cause:', 'metasync'),
				__('Fatal errors: "Allowed memory size exhausted"', 'metasync'),
				__('Failed page loads and white screens', 'metasync'),
				__('Incomplete plugin/theme operations', 'metasync'),
				__('Performance degradation and slow response times', 'metasync')
			);
			
			$description .= sprintf(
				'<p><strong>%s</strong></p>' .
				'<ul>' .
				'<li>%s</li>' .
				'<li>%s</li>' .
				'<li>%s</li>' .
				'<li>%s</li>' .
				'<li>%s</li>' .
				'</ul>',
				__('Recommended Actions:', 'metasync'),
				sprintf(
					/* translators: %s: current PHP memory limit. */
					__('Increase PHP memory limit in wp-config.php: <code>define(\'WP_MEMORY_LIMIT\', \'256M\');</code> (current: %s)', 'metasync'),
					$stats['limit']
				),
				__('Contact your hosting provider to increase server memory limits', 'metasync'),
				__('Deactivate unnecessary plugins that consume excessive memory', 'metasync'),
				__('Optimize images and reduce media library size', 'metasync'),
				__('Consider upgrading to a hosting plan with more resources', 'metasync')
			);
			
			// Add warning if peak usage is also high
			if ($stats['peak'] > ($stats['limit_bytes'] * 0.95)) {
				$description .= sprintf(
					'<p><strong>%s</strong> %s</p>',
					__('Warning:', 'metasync'),
					sprintf(
						/* translators: %s: formatted peak memory usage. */
						__('Peak memory usage (%s) is very close to the limit. Memory errors may occur during high-traffic periods or resource-intensive operations.', 'metasync'),
						$stats['peak_formatted']
					)
				);
			}

			$description .= sprintf(
				'<p>%s %s</p>',
				__( 'Quick link:', 'metasync' ),
				sprintf(
					'<a href="%s">%s</a>',
					esc_url( admin_url( 'plugins.php' ) ),
					esc_html( __( 'Manage Plugins (deactivate memory-heavy plugins)', 'metasync' ) )
				)
			);
		}
		
		return [
			'label' => $label,
			'status' => $status,
			'badge' => [
				'label' => Metasync::get_effective_plugin_name(),
				'color' => $status === 'critical' ? 'red' : 'green'
			],
			'description' => $description,
			'test' => 'metasync_memory_usage'
		];
	}

	/**
	 * Get OTTO API rate limit statistics for the last 24 hours
	 *
	 * Reads the rolling timestamp log written by metasync_record_otto_rate_limit_hit()
	 * and counts how many 429 responses were received in the past 24 hours.
	 *
	 * @since    1.0.0
	 * @return   array    Array with 'hits_24h' (int) and 'last_hit' (int|null)
	 */
	private function get_rate_limit_stats()
	{
		$log    = get_option('metasync_otto_rate_limit_log', []);
		$cutoff = time() - DAY_IN_SECONDS;

		$recent = array_filter($log, function($t) use ($cutoff) { return $t > $cutoff; });

		return [
			'hits_24h' => count($recent),
			'last_hit' => !empty($recent) ? max($recent) : null,
		];
	}

	/**
	 * Main Site Health test for SearchAtlas OTTO API rate limits
	 *
	 * Checks how frequently the OTTO_URL_DETAILS endpoint has returned HTTP 429
	 * (Too Many Requests) in the last 24 hours and surfaces a warning when the
	 * rate limit is being hit too often.
	 *
	 * Status levels:
	 * - good:        < 5 hits in the last 24 hours
	 * - recommended: 5–19 hits in the last 24 hours
	 * - critical:    >= 20 hits in the last 24 hours
	 *
	 * @since    1.0.0
	 * @return   array    Site Health test result
	 */
	public function otto_rate_limit_check()
	{
		$stats    = $this->get_rate_limit_stats();
		$hits     = $stats['hits_24h'];
		$last_hit = $stats['last_hit'];

		// Format the last hit timestamp if available
		$last_hit_text = $last_hit
			? sprintf(
				/* translators: %s: date and time of the last occurrence. */
				__('Last occurrence: %s', 'metasync'),
				date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $last_hit)
			)
			: __('No rate limit hits recorded.', 'metasync');

		if ($hits >= self::RATE_LIMIT_CRITICAL_THRESHOLD) {
			$status = 'critical';
			$label  = sprintf(
				/* translators: 1: effective plugin name, 2: OTTO name (both whitelabel-aware), 3: number of rate limit hits. */
				__('%1$s %2$s API is being rate limited frequently (%3$d times in 24h)', 'metasync'),
				Metasync::get_effective_plugin_name(),
				Metasync::get_whitelabel_otto_name(),
				$hits
			);
		} elseif ($hits >= self::RATE_LIMIT_WARNING_THRESHOLD) {
			$status = 'recommended';
			$label  = sprintf(
				/* translators: 1: effective plugin name, 2: OTTO name (both whitelabel-aware), 3: number of rate limit hits. */
				__('%1$s %2$s API rate limit hit %3$d times in the last 24 hours', 'metasync'),
				Metasync::get_effective_plugin_name(),
				Metasync::get_whitelabel_otto_name(),
				$hits
			);
		} else {
			$status = 'good';
			/* translators: 1: effective plugin name, 2: OTTO name (both whitelabel-aware). */
			$label  = sprintf(__('%1$s %2$s API rate limits are within normal range', 'metasync'), Metasync::get_effective_plugin_name(), Metasync::get_whitelabel_otto_name());
		}

		// Build description
		$description = sprintf(
			'<p><strong>%s</strong></p>' .
			'<ul>' .
			'<li>%s <strong>%d</strong></li>' .
			'<li>%s</li>' .
			'</ul>',
			/* translators: %s: OTTO name (whitelabel). */
			sprintf(__('%s API Rate Limit Statistics (last 24 hours):', 'metasync'), Metasync::get_whitelabel_otto_name()),
			__('HTTP 429 responses received:', 'metasync'),
			$hits,
			$last_hit_text
		);

		if ($status === 'good') {
			$description .= sprintf(
				'<p><em>%s</em></p>',
				/* translators: %s: OTTO name (whitelabel). */
				sprintf(__('The %s API is responding normally. No action required.', 'metasync'), Metasync::get_whitelabel_otto_name())
			);
		} else {
			$description .= sprintf(
				'<p><strong>%s</strong></p>' .
				'<p>%s</p>' .
				'<ul>' .
				'<li>%s</li>' .
				'<li>%s</li>' .
				'<li>%s</li>' .
				'</ul>',
				/* translators: %s: OTTO name (whitelabel). */
				sprintf(__('Frequent rate limiting can degrade %s SEO data delivery on your site.', 'metasync'), Metasync::get_whitelabel_otto_name()),
				__('Recommended Actions:', 'metasync'),
				/* translators: 1: OTTO name (whitelabel), 2: effective plugin name (whitelabel-aware). */
				sprintf(__('Review your %1$s crawl frequency settings in the %2$s dashboard to reduce request volume.', 'metasync'), Metasync::get_whitelabel_otto_name(), Metasync::get_effective_plugin_name()),
				/* translators: %s: OTTO name (whitelabel). */
				sprintf(__('Check if multiple server processes are triggering %s jobs simultaneously.', 'metasync'), Metasync::get_whitelabel_otto_name()),
				/* translators: %s: effective plugin name (whitelabel-aware). */
				sprintf(__('Contact %s support if rate limiting persists despite low crawl volume.', 'metasync'), Metasync::get_effective_plugin_name())
			);

			$description .= sprintf(
				'<p>%s %s</p>',
				__( 'Quick link:', 'metasync' ),
				$this->get_admin_link( '&tab=general', __( 'Review API Settings', 'metasync' ) )
			);
		}

		return [
			'label'       => $label,
			'status'      => $status,
			'badge'       => [
				'label' => Metasync::get_effective_plugin_name(),
				'color' => $status === 'critical' ? 'red' : ( $status === 'recommended' ? 'orange' : 'green' ),
			],
			'description' => $description,
			'test'        => 'metasync_otto_rate_limit',
		];
	}

	/**
	 * Get current debug mode status across all relevant constants.
	 *
	 * Reads live PHP constants so the result reflects what PHP is
	 * actually executing, even when wp-config.php was edited manually.
	 *
	 * @since  1.0.0
	 * @return array {
	 *     @type bool $wp_debug         True if WP_DEBUG is defined and truthy.
	 *     @type bool $wp_debug_log     True if WP_DEBUG_LOG is defined and truthy.
	 *     @type bool $wp_debug_display True if WP_DEBUG_DISPLAY is defined and truthy.
	 *     @type bool $metasync_debug   True if METASYNC_DEBUG is defined and truthy.
	 * }
	 */
	private function get_debug_stats()
	{
		return [
			'wp_debug'         => defined('WP_DEBUG') && WP_DEBUG,
			'wp_debug_log'     => defined('WP_DEBUG_LOG') && WP_DEBUG_LOG,
			'wp_debug_display' => defined('WP_DEBUG_DISPLAY') && WP_DEBUG_DISPLAY,
			'metasync_debug'   => defined('METASYNC_DEBUG') && constant('METASYNC_DEBUG'),
		];
	}

	/**
	 * Main Site Health test for WordPress debug mode.
	 *
	 * Checks whether WP_DEBUG, WP_DEBUG_LOG, WP_DEBUG_DISPLAY, or
	 * METASYNC_DEBUG are active. Debug mode is normal in development
	 * but should be disabled on production sites to avoid exposing
	 * server internals to visitors and incurring performance overhead.
	 *
	 * Status levels:
	 * - good:        No debug constants are active.
	 * - recommended: One or more debug constants are active.
	 *
	 * The 'recommended' (not 'critical') status is intentional: debug mode
	 * is a configuration choice, not a breakage, and should not alarm users
	 * who are legitimately running a staging environment.
	 *
	 * @since  1.0.0
	 * @return array    Site Health test result
	 */
	public function debug_mode_check()
	{
		$stats        = $this->get_debug_stats();
		$any_debug_on = $stats['wp_debug'] || $stats['metasync_debug'];

		// Good state: no debug constants active
		if ( ! $any_debug_on ) {
			return [
				'label'       => __('Debug mode is disabled', 'metasync'),
				'status'      => 'good',
				'badge'       => [
					'label' => Metasync::get_effective_plugin_name(),
					'color' => 'green',
				],
				'description' => sprintf(
					'<p>%s</p>',
					__('WordPress debug mode is not active. This is the recommended configuration for production sites.', 'metasync')
				),
				'test'        => 'metasync_debug_mode',
			];
		}

		// Recommended state: one or more debug constants are active
		if ( $stats['wp_debug_display'] ) {
			$label = __('Debug mode is enabled with error display active', 'metasync');
		} else {
			$label = __('Debug mode is enabled on this site', 'metasync');
		}

		// Status table showing each flag's current state
		$description = sprintf(
			'<p><strong>%s</strong></p>' .
			'<ul>' .
			'<li>%s <strong>%s</strong></li>' .
			'<li>%s <strong>%s</strong></li>' .
			'<li>%s <strong>%s</strong></li>' .
			'</ul>',
			__('Active Debug Configuration:', 'metasync'),
			__('WP_DEBUG:', 'metasync'),
			$stats['wp_debug'] ? __('Enabled', 'metasync') : __('Disabled', 'metasync'),
			__('WP_DEBUG_LOG:', 'metasync'),
			$stats['wp_debug_log'] ? __('Enabled', 'metasync') : __('Disabled', 'metasync'),
			__('WP_DEBUG_DISPLAY:', 'metasync'),
			$stats['wp_debug_display'] ? __('Enabled', 'metasync') : __('Disabled', 'metasync')
		);

		// Call out METASYNC_DEBUG if it is separately active
		if ( $stats['metasync_debug'] ) {
			$description .= sprintf(
				'<p>%s</p>',
				__('The <code>METASYNC_DEBUG</code> constant is also active. This enables additional MetaSync diagnostic output.', 'metasync')
			);
		}

		// Escalated warning when WP_DEBUG_DISPLAY is on (errors visible to site visitors)
		if ( $stats['wp_debug_display'] ) {
			$description .= sprintf(
				'<p><strong>%s</strong> %s</p>',
				__('Warning:', 'metasync'),
				__('WP_DEBUG_DISPLAY is active. PHP errors and notices may be visible to your site visitors, potentially exposing file paths, database details, and plugin internals. This should be disabled on any publicly accessible site.', 'metasync')
			);
		}

		$description .= sprintf(
			'<p><em>%s</em></p>',
			__('Debug mode is intended for development environments. On a production site, disabling it prevents information leakage and removes the performance overhead of error collection.', 'metasync')
		);

		$description .= sprintf(
			'<p><strong>%s</strong></p>' .
			'<ul>' .
			'<li>%s</li>' .
			'<li>%s</li>' .
			'</ul>',
			__('Recommended Actions:', 'metasync'),
			__('Set <code>define(\'WP_DEBUG\', false);</code> in your wp-config.php if this is a live production site.', 'metasync'),
			__('If error logging is needed in production, avoid WP_DEBUG_LOG — it writes to <code>wp-content/debug.log</code> which is publicly accessible via browser and can expose file paths, database details, and API keys. Use a dedicated logging solution that writes outside the webroot instead.', 'metasync')
		);

		$description .= sprintf(
			'<p>%s %s</p>',
			__( 'Quick link:', 'metasync' ),
			$this->get_admin_link( '&tab=advanced', __( 'Advanced Settings', 'metasync' ) )
		);

		return [
			'label'       => $label,
			'status'      => 'recommended',
			'badge'       => [
				'label' => Metasync::get_effective_plugin_name(),
				'color' => 'orange',
			],
			'description' => $description,
			'test'        => 'metasync_debug_mode',
		];
	}

	/**
	 * Get current performance settings for display in the Site Health Info tab
	 *
	 * Reads PHP configuration, WordPress constants, class constants, and scheduled
	 * event timing to give administrators a single-glance view of the settings that
	 * most directly affect MetaSync's runtime performance.
	 *
	 * @since    1.0.0
	 * @return   array    Associative array of performance setting fields ready for the info tab
	 */
	private function get_performance_settings()
	{
		// WP-Cron mode
		$wp_cron_disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$wp_cron_mode     = $wp_cron_disabled
			? __( 'System Cron (DISABLE_WP_CRON = true)', 'metasync' )
			: __( 'WP-Cron (default)', 'metasync' );

		// PHP max execution time
		$max_exec_raw = ini_get( 'max_execution_time' );
		$max_exec     = $max_exec_raw === '0' || $max_exec_raw === 0
			? __( 'Unlimited (0)', 'metasync' )
			: (int) $max_exec_raw . 's';

		// Next scheduled transient cleanup
		$next_cleanup_ts  = wp_next_scheduled( 'metasync_cleanup_transients' );
		$next_cleanup_val = $next_cleanup_ts
			? wp_date( 'Y-m-d H:i:s', $next_cleanup_ts ) . ' (in ' . human_time_diff( $next_cleanup_ts ) . ')'
			: __( 'Not scheduled', 'metasync' );

		// Telemetry flush interval label
		$flush_interval       = Metasync_Telemetry_Config::QUEUE_FLUSH_INTERVAL;
		$schedules            = wp_get_schedules();
		$flush_interval_label = isset( $schedules[ $flush_interval ]['display'] )
			? $schedules[ $flush_interval ]['display']
			: $flush_interval;

		// OTTO suggestions cache TTL (stored in seconds, display as minutes)
		$otto_cache_ttl_sec = Metasync_Otto_Config::get_otto_cache_ttl_seconds();
		$otto_cache_ttl_val = ( $otto_cache_ttl_sec / MINUTE_IN_SECONDS ) . ' ' . __( 'minutes', 'metasync' );

		return [
			'perf_wp_cron' => [
				'label' => __( 'Performance - WP-Cron Mode', 'metasync' ),
				'value' => $wp_cron_mode,
			],
			'perf_php_max_exec' => [
				'label' => __( 'Performance - PHP Max Execution Time', 'metasync' ),
				'value' => $max_exec,
			],
			'perf_otto_request_timeout' => [
				/* translators: %s: OTTO name (whitelabel). */
				'label' => sprintf(__('Performance - %s API Request Timeout', 'metasync'), Metasync::get_whitelabel_otto_name()),
				'value' => '30s',
			],
			'perf_otto_cache_ttl' => [
				/* translators: %s: OTTO name (whitelabel). */
				'label' => sprintf(__('Performance - %s Suggestions Cache TTL', 'metasync'), Metasync::get_whitelabel_otto_name()),
				'value' => $otto_cache_ttl_val,
			],
			'perf_otto_max_calls' => [
				/* translators: %s: OTTO name (whitelabel). */
				'label' => sprintf(__('Performance - %s Max API Calls/Min', 'metasync'), Metasync::get_whitelabel_otto_name()),
				'value' => Metasync_Otto_Transient_Cache::MAX_API_CALLS_PER_MINUTE,
			],
			'perf_telemetry_queue_max' => [
				'label' => __( 'Performance - Telemetry Max Queue Size', 'metasync' ),
				'value' => Metasync_Telemetry_Config::MAX_QUEUE_SIZE,
			],
			'perf_telemetry_batch' => [
				'label' => __( 'Performance - Telemetry Batch Size', 'metasync' ),
				'value' => Metasync_Telemetry_Config::QUEUE_BATCH_SIZE,
			],
			'perf_telemetry_flush' => [
				'label' => __( 'Performance - Telemetry Queue Flush Interval', 'metasync' ),
				'value' => $flush_interval_label,
			],
			'perf_api_max_retries' => [
				'label' => __( 'Performance - API Max Retry Attempts', 'metasync' ),
				'value' => Metasync_Telemetry_Config::MAX_RETRY_ATTEMPTS,
			],
			'perf_next_cleanup' => [
				'label' => __( 'Performance - Next Transient Cleanup', 'metasync' ),
				'value' => $next_cleanup_val,
			],
		];
	}

	/**
	 * Get failed MetaSync cron action statistics for the last 24 hours
	 *
	 * Reads the rolling timestamp log written by metasync_record_failed_action()
	 * and counts how many failures were recorded in the past 24 hours.
	 *
	 * @since    1.0.0
	 * @return   array    Array with 'count' (int) and 'last_hit' (int|null)
	 */
	private function get_failed_actions_stats()
	{
		$log    = get_option( 'metasync_failed_actions_log', [] );
		$cutoff = time() - DAY_IN_SECONDS;

		$recent = array_filter( $log, function( $t ) use ( $cutoff ) { return $t > $cutoff; } );

		return [
			'count'    => count( $recent ),
			'last_hit' => ! empty( $recent ) ? max( $recent ) : null,
		];
	}

	/**
	 * Main Site Health test for MetaSync failed cron actions
	 *
	 * Checks how many MetaSync OTTO SEO processing jobs have failed in the last
	 * 24 hours and surfaces a warning when failures exceed the threshold.
	 * Failures are recorded by metasync_record_failed_action() in otto_pixel.php
	 * when metasync_process_otto_seo_data() encounters an API error or exception.
	 *
	 * Status levels:
	 * - good:        <= 100 failures in the last 24 hours
	 * - recommended: > 100 failures in the last 24 hours
	 *
	 * @since    1.0.0
	 * @return   array    Site Health test result
	 */
	public function failed_actions_check()
	{
		$stats    = $this->get_failed_actions_stats();
		$count    = $stats['count'];
		$last_hit = $stats['last_hit'];

		$last_hit_text = $last_hit
			? sprintf(
				/* translators: %s: date and time of the last failure. */
				__( 'Last failure: %s', 'metasync' ),
				date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last_hit )
			  )
			: __( 'No failed actions recorded in the last 24 hours.', 'metasync' );

		if ( $count > self::FAILED_ACTIONS_THRESHOLD ) {
			$status = 'recommended';
			$label  = sprintf(
				/* translators: 1: effective plugin name (whitelabel-aware), 2: number of failed actions. */
				__( '%1$s has %2$d failed SEO processing actions in the last 24 hours', 'metasync' ),
				Metasync::get_effective_plugin_name(),
				$count
			);
		} else {
			$status = 'good';
			/* translators: %s: effective plugin name (whitelabel-aware). */
			$label  = sprintf(__('%s SEO action queue is healthy', 'metasync'), Metasync::get_effective_plugin_name());
		}

		$description = sprintf(
			'<p><strong>%s</strong></p>' .
			'<ul>' .
			'<li>%s <strong>%d</strong></li>' .
			'<li>%s</li>' .
			'</ul>',
			/* translators: %s: effective plugin name (whitelabel-aware). */
			sprintf(__('%s Failed Actions Statistics (last 24 hours):', 'metasync'), Metasync::get_effective_plugin_name()),
			/* translators: %s: OTTO name (whitelabel). */
			sprintf(__('Failed %s SEO processing jobs:', 'metasync'), Metasync::get_whitelabel_otto_name()),
			$count,
			$last_hit_text
		);

		if ( $status === 'good' ) {
			$description .= sprintf(
				'<p><em>%s</em></p>',
				/* translators: %s: OTTO name (whitelabel). */
				sprintf(__('%s SEO processing jobs are completing successfully. No action required.', 'metasync'), Metasync::get_whitelabel_otto_name())
			);
		} else {
			$description .= sprintf(
				'<p><strong>%s</strong></p>' .
				'<ul>' .
				'<li>%s</li>' .
				'<li>%s</li>' .
				'<li>%s</li>' .
				'</ul>',
				__( 'Recommended Actions:', 'metasync' ),
				/* translators: 1: effective plugin name (whitelabel-aware). */
				sprintf(__('Check your %1$s API connection in %1$s → Settings.', 'metasync'), Metasync::get_effective_plugin_name()),
				/* translators: %s: OTTO name (whitelabel). */
				sprintf(__('Review your PHP error log for %s processing exceptions.', 'metasync'), Metasync::get_whitelabel_otto_name()),
				/* translators: 1: OTTO name (whitelabel), 2: effective plugin name (whitelabel-aware). */
				sprintf(__('Verify your %1$s UUID is correctly configured and the %2$s API is reachable.', 'metasync'), Metasync::get_whitelabel_otto_name(), Metasync::get_effective_plugin_name())
			);

			$description .= sprintf(
				'<p>%s %s &middot; %s</p>',
				__( 'Quick links:', 'metasync' ),
				$this->get_admin_link( '&tab=general', __( 'Review API Settings', 'metasync' ) ),
				$this->get_admin_link( '-sync-log', __( 'View Changes Log', 'metasync' ) )
			);
		}

		return [
			'label'       => $label,
			'status'      => $status,
			'badge'       => [
				'label' => Metasync::get_effective_plugin_name(),
				'color' => $status === 'recommended' ? 'orange' : 'green',
			],
			'description' => $description,
			'test'        => 'metasync_failed_actions',
		];
	}

	/**
	 * Site Health test for OTTO crawl-notify background job reliability
	 *
	 * Reads the bounded per-URL status store (Metasync_Otto_Job_Status) that
	 * the crawl-notify pipeline writes as its background jobs run, so an
	 * administrator can see what actually happened to notified URLs — not just
	 * that the webhook was acknowledged.
	 *
	 * Status levels:
	 * - good:        no failed URLs and fewer than the threshold stuck retrying
	 * - recommended: failed URLs exist or retrying count exceeds the threshold
	 *
	 * When WP-Cron is disabled (DISABLE_WP_CRON) without a visible system
	 * crontab entry the pipeline cannot run at all, so an advisory is always
	 * included in that case.
	 *
	 * @since    1.0.0
	 * @return   array    Site Health test result
	 */
	public function otto_job_reliability_check()
	{
		$otto_name = Metasync::get_whitelabel_otto_name();

		if ( ! class_exists( 'Metasync_Otto_Job_Status' ) ) {
			return [
				/* translators: %s: OTTO name (whitelabel). */
				'label'       => sprintf( __( '%s crawl job tracking is unavailable', 'metasync' ), $otto_name ),
				'status'      => 'good',
				'badge'       => [
					'label' => Metasync::get_effective_plugin_name(),
					'color' => 'green',
				],
				'description' => '<p>' . esc_html__( 'The status store class is not loaded; nothing to report.', 'metasync' ) . '</p>',
				'test'        => 'metasync_otto_job_reliability',
			];
		}

		$counts = Metasync_Otto_Job_Status::counts();

		$retrying_threshold = 25;
		if ( $counts['failed'] > 0 || $counts['retrying'] > $retrying_threshold ) {
			$status = 'recommended';
			$label  = sprintf(
				/* translators: 1: OTTO name (whitelabel), 2: number of failed jobs, 3: number of retrying jobs. */
				__( '%1$s crawl jobs need attention (%2$d failed, %3$d retrying)', 'metasync' ),
				$otto_name,
				$counts['failed'],
				$counts['retrying']
			);
		} else {
			$status = 'good';
			/* translators: %s: OTTO name (whitelabel). */
			$label  = sprintf( __( '%s crawl jobs are completing normally', 'metasync' ), $otto_name );
		}

		$description = sprintf(
			'<p><strong>%s</strong></p><ul><li>%s <strong>%d</strong></li><li>%s <strong>%d</strong></li><li>%s <strong>%d</strong></li><li>%s <strong>%d</strong></li><li>%s <strong>%d</strong></li></ul>',
			/* translators: %s: OTTO name (whitelabel). */
			sprintf( __( '%s crawl job status (last 48 hours):', 'metasync' ), $otto_name ),
			__( 'Accepted, awaiting run:', 'metasync' ),
			$counts['accepted'],
			__( 'Retrying after transient failures:', 'metasync' ),
			$counts['retrying'],
			__( 'Completed:', 'metasync' ),
			$counts['completed'],
			__( 'Failed (retries exhausted):', 'metasync' ),
			$counts['failed'],
			__( 'Queued past the per-batch cap:', 'metasync' ),
			$counts['pending']
		);

		if ( $this->constant_is_truthy( 'DISABLE_WP_CRON' ) ) {
			$description .= sprintf(
				'<p><strong>%s</strong> %s</p>',
				__( 'WP-Cron is disabled on this site.', 'metasync' ),
				sprintf(
					/* translators: %s: OTTO product name */
					__( 'Background jobs only run if a system crontab (or equivalent) calls wp-cron.php. Without it, %s crawl notifications are queued but never processed.', 'metasync' ),
					$otto_name
				)
			);
		}

		if ( $status !== 'good' ) {
			$description .= sprintf(
				'<p>%s %s &middot; %s</p>',
				__( 'Quick links:', 'metasync' ),
				$this->get_admin_link( '&tab=general', __( 'Review API Settings', 'metasync' ) ),
				$this->get_admin_link( '-sync-log', __( 'View Changes Log', 'metasync' ) )
			);
		}

		return [
			'label'       => $label,
			'status'      => $status,
			'badge'       => [
				'label' => Metasync::get_effective_plugin_name(),
				'color' => $status === 'recommended' ? 'orange' : 'green',
			],
			'description' => $description,
			'test'        => 'metasync_otto_job_reliability',
		];
	}

	/**
	 * Whether a named constant is defined and evaluates truthy.
	 *
	 * The constant name arrives as data so the value is resolved through
	 * constant() at runtime; some constants are also loaded from WP stubs
	 * with fixed values, which makes a direct `defined() && CONST` check
	 * statically redundant even though the live value varies per site.
	 *
	 * @since 1.0.0
	 * @param string $name Constant name, without the leading backslash.
	 * @return bool
	 */
	private function constant_is_truthy( $name ) {
		return defined( $name ) && filter_var( constant( $name ), FILTER_VALIDATE_BOOLEAN );
	}
}
