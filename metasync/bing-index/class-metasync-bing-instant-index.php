<?php

/**
 * The Bing Instant Indexing functionality of the Metasync plugin.
 *
 * Uses the IndexNow API protocol which is supported by Bing and other search engines.
 *
 * @link       https://searchatlas.com
 * @since      1.0.0
 * @package    Metasync
 * @subpackage Metasync/bing-index
 * @author     Engineering Team <support@searchatlas.com>
 */

// Abort if this file is accessed directly.
if (!defined('ABSPATH')) {
	exit;
}

class Metasync_Bing_Instant_Index
{
	/**
	 * Option storing IndexNow key-file names registered for virtual serving.
	 *
	 * @var string
	 */
	const KEY_FILES_OPTION = 'metasync_indexnow_key_files';

	/**
	 * Root-file names that must never be claimed by an IndexNow key.
	 *
	 * These are well-known operator files served from the web root. A key
	 * matching one of them would overwrite or shadow the real file
	 * (ads.txt, robots.txt, llms.txt, ...) with the bare key word.
	 * "llms-full", "security" and "changelog" clear the 8-character
	 * minimum, so the length rule alone cannot keep them out.
	 *
	 * Defense-in-depth only: the 409 existing-file branch in
	 * create_key_file() is the primary guard for files that already exist;
	 * this list exists so a reserved NAME can never even be registered or
	 * written on a site where the real file does not exist yet. It is not
	 * meant to be exhaustive — new well-known names are cheap to add.
	 *
	 * @var string[]
	 */
	const RESERVED_ROOT_FILES = [
		'robots',
		'ads',
		'app-ads',
		'llms',
		'llms-full',
		'sellers',
		'humans',
		'security',
		'changelog',
		'crossdomain',
	];

	/**
	 * Holds the default settings.
	 *
	 * @var array
	 */
	public $default_settings = [];

	/**
	 * URL of the IndexNow setup guide
	 *
	 * @var string
	 */
	public $indexnow_guide_url = 'https://www.indexnow.org/documentation';

	/**
	 * IndexNow API endpoint
	 *
	 * @var string
	 */
	public $indexnow_endpoint = 'https://api.indexnow.org/indexnow';

	/**
	 * Bing-specific IndexNow endpoint (alternative)
	 *
	 * @var string
	 */
	public $bing_endpoint = 'https://www.bing.com/indexnow';

	/**
	 * Constructor method.
	 */
	public function __construct()
	{
		$this->default_settings = [
			'api_key'    => '',
			'post_types' => [],
			'endpoint'   => 'indexnow', // 'indexnow' or 'bing'
			'disable_other_plugins' => true, // Prevent other plugins from submitting
		];

		// Hook to disable other IndexNow plugins if setting is enabled
		$this->maybe_disable_other_plugins();
	}

	/**
	 * Register an IndexNow key so it can be served virtually at /{key}.txt.
	 *
	 * Keys are stored in a capped option and served from PHP via
	 * template_redirect, so ownership verification works even when the web root
	 * is not writable or the host 403s direct static .txt access.
	 *
	 * @param string $key The IndexNow key (also the filename stem).
	 * @return bool True when the key is stored or already present.
	 */
	public static function register_virtual_key($key)
	{
		$key = sanitize_file_name($key);
		if (!self::is_valid_key($key)) {
			return false;
		}

		$keys = get_option(self::KEY_FILES_OPTION, []);
		if (!is_array($keys)) {
			$keys = [];
		}

		if (!in_array($key, $keys, true)) {
			$keys[] = $key;
			// Cap growth from rotated keys; keep the most recent entries.
			if (count($keys) > 20) {
				$keys = array_slice($keys, -20);
			}
			update_option(self::KEY_FILES_OPTION, $keys, false);
		}

		return true;
	}

	/**
	 * All keys eligible for virtual serving: the configured api_key plus any
	 * keys explicitly registered via register_virtual_key().
	 *
	 * @return string[] Sanitized, de-duplicated key list.
	 */
	public static function get_virtual_keys()
	{
		$keys = get_option(self::KEY_FILES_OPTION, []);
		if (!is_array($keys)) {
			$keys = [];
		}

		$settings = get_option('metasync_options_bing_instant_indexing', []);
		if (is_array($settings) && !empty($settings['api_key'])) {
			$keys[] = sanitize_file_name($settings['api_key']);
		}

		// Filter out anything that is not a valid key so legacy entries that
		// predate validation (e.g. a stored "ads" from an earlier call) are
		// never served at /{name}.txt.
		$keys = array_filter($keys, [self::class, 'is_valid_key']);

		return array_values(array_unique($keys));
	}

	/**
	 * Serve the IndexNow key file virtually at /{key}.txt.
	 *
	 * Registered on template_redirect from the public bootstrap so it runs for
	 * every front-end request. Serving the key from PHP (rather than a physical
	 * file) avoids the 403 some nginx setups return for direct static .txt
	 * access, and works on read-only web roots.
	 *
	 * The handler only responds when the requested basename exactly matches a
	 * configured/registered key, so it never shadows robots.txt, llms.txt, or
	 * any unrelated .txt request.
	 *
	 * @return void
	 */
	public static function serve_virtual_key_file()
	{
		if (is_admin()) {
			return;
		}

		$request_uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
		$key = self::match_virtual_key_request($request_uri);
		if ($key === null) {
			return;
		}

		metasync_discard_buffered_output();
		status_header(200);
		header('Content-Type: text/plain; charset=utf-8');
		header('X-Robots-Tag: noindex');
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain-text endpoint (Content-Type: text/plain above); the raw value is the payload
		echo $key;
		exit;
	}

	/**
	 * Resolve the IndexNow key a request should be served, or null if none.
	 *
	 * Extracted from serve_virtual_key_file() so the matching rules (extension,
	 * charset, key membership, physical-file shadowing) are unit-testable
	 * without the header/echo/exit side effects.
	 *
	 * @param string $request_uri Raw REQUEST_URI, possibly with a query string.
	 * @return string|null The key stem to serve, or null when the request is not
	 *                     a servable virtual key file.
	 */
	public static function match_virtual_key_request($request_uri)
	{
		$request_uri = strtok((string) $request_uri, '?');
		$path = wp_parse_url($request_uri, PHP_URL_PATH);
		if (!is_string($path) || substr($path, -4) !== '.txt') {
			return null;
		}

		// Filename stem without the .txt extension. basename() keeps this correct
		// for subdirectory installs, where the path carries the subdir prefix.
		$requested = basename(substr($path, 0, -4));
		// Allow hyphens and underscores, not just bare alphanumerics: SearchAtlas
		// registers IndexNow keys in the form "index-now-<uuid>", which
		// the previous alnum-only guard rejected, causing /index-now-<uuid>.txt to
		// 404 even though the key was registered. This is only a cheap pre-filter;
		// the in_array() membership check below is the real security boundary, and
		// the candidate keys are already sanitized via sanitize_file_name().
		if ($requested === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $requested)) {
			return null;
		}

		// Only serve when the request matches one of our keys. IndexNow keys are
		// public by design, so a strict membership check is the security boundary.
		if (!in_array($requested, self::get_virtual_keys(), true)) {
			return null;
		}

		// Never shadow a physical file (served directly by the web server where allowed).
		if (file_exists(ABSPATH . $requested . '.txt')) {
			return null;
		}

		return $requested;
	}

	/**
	 * Disable other IndexNow plugins to prevent duplicate submissions
	 *
	 * @return void
	 */
	private function maybe_disable_other_plugins()
	{
		// Check if API key is configured first
		$api_key = $this->get_setting('api_key');
		if (empty($api_key)) {
			return;
		}

		// Check if setting is enabled (default: true)
		if (!$this->get_setting('disable_other_plugins', true)) {
			return;
		}

		// Disable Yoast SEO IndexNow integration
		add_filter('wpseo_indexnow_integration', '__return_false', 999);
		add_filter('Yoast\WP\SEO\integrations\index_now_integration_active', '__return_false', 999);

		// Disable Rank Math IndexNow integration
		add_filter('rank_math/indexnow/enabled', '__return_false', 999);

		// Disable IndexNow plugin (official WordPress plugin)
		add_filter('indexnow_enabled', '__return_false', 999);

		// Disable Instant Indexing plugin
		add_filter('instant_indexing_enabled', '__return_false', 999);

		// Generic hook for other plugins to detect and disable their IndexNow features
		add_filter('metasync_indexnow_exclusive_mode', '__return_true', 999);
	}

	/**
	 * Get User-Agent string for IndexNow API requests
	 *
	 * @return string User-Agent header value
	 */
	private function get_user_agent()
	{
		// Use existing static method for plugin name with full whitelabel support
		$plugin_name = class_exists('Metasync') ? Metasync::get_effective_plugin_name('Search Atlas') : 'Search Atlas';
		$version = defined('METASYNC_VERSION') ? METASYNC_VERSION : '1.0.0';
		$site_url = get_site_url();

		// Format: PluginName/Version (+SiteURL)
		$user_agent = sprintf('%s/%s (+%s)', $plugin_name, $version, $site_url);

		return $user_agent;
	}

	/**
	 * Add links of Update and get status to posts for Bing instant indexing.
	 *
	 * @param array $actions Current actions.
	 * @param WP_Post $post Current post object.
	 * @return array Modified actions.
	 */
	public function bing_instant_index_post_link($actions, $post)
	{
		// Check if Bing Instant Indexing is enabled
		$seo_controls = Metasync::get_option('seo_controls');
		if (($seo_controls['enable_binginstantindex'] ?? '') !== 'true') {
			return $actions;
		}

		$post_types = $this->get_setting('post_types', []);

		if (in_array($post->post_type, $post_types) && $post->post_status == 'publish') {
			$link = get_permalink($post);

			// Get menu slug (support white label)
			$general_options = Metasync::get_option('general') ?? [];
			$menu_slug = !empty($general_options['white_label_plugin_menu_slug']) ? $general_options['white_label_plugin_menu_slug'] : 'searchatlas';
			$page_slug = $menu_slug . '-bing-console';

			$actions['bing-index-submit'] = '<a href="' . admin_url("admin.php?page=" . $page_slug . "&postaction=submit&posturl=" . rawurlencode($link)) . '" title="" rel="permalink">Submit to Bing IndexNow</a>';
		}
		return $actions;
	}


	/**
	 * Output Bing Indexing Console page UI.
	 *
	 * @return void
	 */
	public function show_bing_instant_indexing_console()
	{
		include_once plugin_dir_path(__FILE__) . '../views/metasync-bing-console.php';
	}

	/**
	 * Normalize textarea input URLs.
	 *
	 * @return array Input URLs.
	 */
	public function get_input_urls()
	{
		if (!isset($_POST['metasync_bing_url'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- caller runs check_ajax_referer() and an access check first
			return [];
		}
		return array_values(array_filter(array_map('trim', explode("\n", sanitize_textarea_field(wp_unslash($_POST['metasync_bing_url'])))))); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- caller runs check_ajax_referer() and an access check first
	}

	/**
	 * Send the URLs to Bing via IndexNow API
	 *
	 * @return void
	 */
	public function send()
	{
		if (!isset($_POST['metasync_bing_url'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- caller runs check_ajax_referer() and an access check first
			wp_send_json([
				'success' => false,
				'message' => 'No URLs provided for submission.'
			]);
			wp_die();
		}

		$send_url = $this->get_input_urls();

		if (empty($send_url)) {
			wp_send_json([
				'success' => false,
				'message' => 'No valid URLs found to submit.'
			]);
			wp_die();
		}

		header('Content-type: application/json');

		$result = $this->submit_urls_chunked($send_url);
		// Count against the URLs that were actually eligible (same-host,
		// de-duplicated), not the raw pasted list the console submitted.
		$valid_urls = $this->filter_indexnow_urls($send_url);
		$submitted = isset($result['submitted']) ? (int) $result['submitted'] : (!empty($result['success']) ? count($valid_urls) : 0);
		Metasync_PostHog::feature('indexation_submission_completed', array(
			'provider' => 'bing_indexnow',
			'success' => !empty($result['success']),
			'submitted' => $submitted,
			'failed' => max(0, count($valid_urls) - $submitted),
		));
		wp_send_json($result);
		wp_die();
	}

	/**
	 * Filter a URL list down to valid IndexNow submissions for this site.
	 *
	 * IndexNow rejects a whole request when any URL in it is malformed or
	 * belongs to a different host, so one stray line in the console textarea
	 * used to sink every other URL in the batch.
	 *
	 * @param array $urls Raw URL list.
	 * @return array Filtered, de-duplicated list of this site's URLs.
	 */
	private function filter_indexnow_urls($urls)
	{
		$site_host = strtolower((string) wp_parse_url(get_site_url(), PHP_URL_HOST));
		if ('' === $site_host) {
			return [];
		}

		$filtered = [];
		foreach ((array) $urls as $url) {
			$url = trim((string) $url);
			if ('' === $url) {
				continue;
			}
			$host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
			if ($host !== $site_host) {
				continue;
			}
			// Key-cast de-dupes while preserving first-seen order.
			$filtered[$url] = $url;
		}
		return array_values($filtered);
	}

	/**
	 * Submit a URL list through IndexNow, chunked to the protocol limit.
	 *
	 * IndexNow accepts at most 10,000 URLs per request; larger lists must be
	 * split. URLs are first filtered to this site's host. A single chunk is
	 * passed straight through so the existing duplicate-detection behavior
	 * and message shapes are preserved verbatim.
	 *
	 * @param array $urls URLs to submit.
	 * @return array Response data.
	 */
	public function submit_urls_chunked($urls)
	{
		$urls = $this->filter_indexnow_urls($urls);

		if (empty($urls)) {
			return [
				'success' => false,
				'message' => 'No valid URLs from this site found to submit.',
			];
		}

		$chunks = array_chunk($urls, 10000);

		if (1 === count($chunks)) {
			return $this->indexnow_api($chunks[0]);
		}

		$success = true;
		$submitted = 0;
		$failed_messages = [];
		foreach ($chunks as $chunk) {
			$result = $this->indexnow_api($chunk);
			if (!empty($result['success'])) {
				$submitted += count($chunk);
			} else {
				$success = false;
				$failed_messages[] = isset($result['message'])
					? (string) $result['message']
					: 'Unknown error';
			}
		}

		if ($success) {
			return [
				'success' => true,
				'message' => sprintf('Submitted %d URLs across %d IndexNow requests.', $submitted, count($chunks)),
				'submitted' => $submitted,
			];
		}

		return [
			'success' => false,
			'message' => sprintf(
				'Submitted %d of %d URLs. Failures: %s',
				$submitted,
				count($urls),
				implode(' | ', array_slice(array_unique($failed_messages), 0, 3))
			),
			'submitted' => $submitted,
		];
	}

	/**
	 * Send one or more URLs to IndexNow API (Bing).
	 *
	 * @param array $urls URLs to submit.
	 * @param bool $skip_duplicate_check Skip duplicate submission check (default: false).
	 * @param int $retry_count Current retry attempt (default: 0).
	 * @return array Response data.
	 */
	public function indexnow_api($urls, $skip_duplicate_check = false, $retry_count = 0)
	{
		$urls = (array) $urls;
		$api_key = $this->get_setting('api_key');
		$max_retries = 3;

		if (empty($api_key)) {
			return [
				'success' => false,
				'message' => 'API key is not configured. Please configure your IndexNow API key in the settings.',
			];
		}

		// Validate API key format before sending
		if (!$this->validate_api_key_format($api_key)) {
			return [
				'success' => false,
				'message' => 'Invalid API key format. Please check your IndexNow API key configuration.',
			];
		}

		// Prevent duplicate submissions from other plugins (optional optimization)
		if (!$skip_duplicate_check && $this->is_duplicate_submission($urls)) {
			return [
				'success' => false,
				'message' => 'URLs already submitted recently. Skipping duplicate submission.',
				'skipped' => true,
			];
		}

		$endpoint_type = $this->get_setting('endpoint', 'indexnow');
		$endpoint = $endpoint_type === 'bing' ? $this->bing_endpoint : $this->indexnow_endpoint;

		$site_url = get_site_url();
		$host = wp_parse_url($site_url, PHP_URL_HOST);

		// Prepare the request payload
		$payload = [
			'host' => $host,
			'key' => $api_key,
			'urlList' => $urls,
		];

		// Get User-Agent for source identification
		$user_agent = $this->get_user_agent();

		// Get plugin name and version for additional headers
		$plugin_name = class_exists('Metasync') ? Metasync::get_effective_plugin_name('Search Atlas') : 'Search Atlas';
		$version = defined('METASYNC_VERSION') ? METASYNC_VERSION : '1.0.0';

		// Prepare request arguments
		$request_args = [
			'headers' => [
				'Content-Type' => 'application/json; charset=utf-8',
				'User-Agent' => $user_agent,
				'X-Source-Plugin' => $plugin_name,
				'X-Plugin-Version' => $version,
			],
			'body' => wp_json_encode($payload),
			'timeout' => 30,
			'user-agent' => $user_agent, // WordPress also checks lowercase 'user-agent' key
		];

		// Send the request to IndexNow API with User-Agent for source identification
		$response = wp_remote_post($endpoint, $request_args);

		// Handle network errors with retry logic
		if (is_wp_error($response)) {
			$error_message = $response->get_error_message();

			// Retry on network errors (timeout, connection issues)
			if ($retry_count < $max_retries && $this->should_retry_on_error($response)) {
				sleep(pow(2, $retry_count)); // Exponential backoff: 1s, 2s, 4s
				return $this->indexnow_api($urls, $skip_duplicate_check, $retry_count + 1);
			}

			return [
				'success' => false,
				'message' => 'Error: ' . $error_message . ($retry_count > 0 ? ' (Failed after ' . $retry_count . ' retries)' : ''),
				'urls' => $urls,
			];
		}

		$response_code = wp_remote_retrieve_response_code($response);
		$response_body = wp_remote_retrieve_body($response);

		// IndexNow returns 200 for success, 202 for accepted
		if (in_array($response_code, [200, 202])) {
			// Record successful submission to prevent duplicates
			if (!$skip_duplicate_check) {
				$this->record_submission($urls);
			}

			$success_message = 'URLs successfully submitted to IndexNow (Bing). Response code: ' . $response_code;
			if ($retry_count > 0) {
				$success_message .= ' (Succeeded after ' . $retry_count . ' retries)';
			}

			return [
				'success' => true,
				'message' => $success_message,
				'urls' => $urls,
				'response_code' => $response_code,
			];
		} else {
			// Retry on rate limiting (429) or server errors (5xx)
			if ($retry_count < $max_retries && $this->should_retry_on_response_code($response_code)) {
				sleep(pow(2, $retry_count)); // Exponential backoff
				return $this->indexnow_api($urls, $skip_duplicate_check, $retry_count + 1);
			}

			return [
				'success' => false,
				'message' => 'Failed to submit URLs. Response code: ' . $response_code . ($retry_count > 0 ? ' (Failed after ' . $retry_count . ' retries)' : ''),
				'urls' => $urls,
				'response_code' => $response_code,
				'response_body' => $response_body,
			];
		}
	}

	/**
	 * Determine if we should retry based on WP_Error.
	 *
	 * @param WP_Error $error WordPress error object.
	 * @return bool True if error is retryable.
	 */
	private function should_retry_on_error($error)
	{
		$error_code = $error->get_error_code();

		// Retry on network-related errors
		$retryable_errors = ['http_request_failed', 'http_request_timeout', 'connect_error'];

		return in_array($error_code, $retryable_errors);
	}

	/**
	 * Determine if we should retry based on HTTP response code.
	 *
	 * @param int $response_code HTTP response code.
	 * @return bool True if response code is retryable.
	 */
	private function should_retry_on_response_code($response_code)
	{
		// Retry on rate limiting (429) or server errors (500-599)
		if ($response_code == 429) {
			return true;
		}

		if ($response_code >= 500 && $response_code < 600) {
			return true;
		}

		return false;
	}

	/**
	 * Check if URLs were recently submitted to prevent duplicates
	 *
	 * @param array $urls URLs to check.
	 * @return bool True if URLs were recently submitted.
	 */
	private function is_duplicate_submission($urls)
	{
		$recent_submissions = get_transient('metasync_bing_recent_submissions');

		if (!is_array($recent_submissions)) {
			return false;
		}

		// Check if any URL was submitted in the last 5 minutes
		foreach ($urls as $url) {
			$url_hash = md5($url);
			if (isset($recent_submissions[$url_hash])) {
				$submission_time = $recent_submissions[$url_hash];
				// Check if submitted within last 5 minutes
				if ((time() - $submission_time) < 300) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Record URLs as submitted to prevent duplicate submissions
	 *
	 * @param array $urls URLs that were submitted.
	 * @return void
	 */
	private function record_submission($urls)
	{
		$recent_submissions = get_transient('metasync_bing_recent_submissions');

		if (!is_array($recent_submissions)) {
			$recent_submissions = [];
		}

		// Clean up old entries (older than 10 minutes)
		$current_time = time();
		foreach ($recent_submissions as $hash => $timestamp) {
			if (($current_time - $timestamp) > 600) {
				unset($recent_submissions[$hash]);
			}
		}

		// Add new submissions
		foreach ($urls as $url) {
			$url_hash = md5($url);
			$recent_submissions[$url_hash] = $current_time;
		}

		// Store for 15 minutes
		set_transient('metasync_bing_recent_submissions', $recent_submissions, 900);
	}

	/**
	 * Submit URL automatically when post is published or updated.
	 *
	 * @param int $post_id Post ID.
	 * @param WP_Post $post Post object.
	 * @param bool $update Whether this is an update.
	 * @return void
	 */
	public function auto_submit_on_publish($post_id, $post, $update)
	{
		// Respect the Indexation Control on/off toggle: auto-submit must stay
		// silent when the feature is disabled, mirroring the row-action gate.
		$seo_controls = Metasync::get_option('seo_controls');
		if (($seo_controls['enable_binginstantindex'] ?? '') !== 'true') {
			return;
		}

		$post_types = $this->get_setting('post_types', []);

		// Only submit if post type is in the enabled list and post is published
		if (!in_array($post->post_type, $post_types) || $post->post_status !== 'publish') {
			return;
		}

		// Get the permalink
		$url = get_permalink($post_id);
		if (!is_string($url) || '' === $url) {
			return;
		}

		// Hand the URL to a single immediate cron event instead of submitting
		// inline. The synchronous path ran a 30-second-timeout HTTP call with
		// up to three retry sleeps inside save_post, so one slow IndexNow
		// round-trip stalled the editor save (and REST writes) behind it.
		// wp_next_scheduled guards against piling duplicates when save_post
		// fires more than once for the same URL in quick succession.
		if (!wp_next_scheduled('metasync_bing_indexnow_submit_event', [$url])) {
			wp_schedule_single_event(time(), 'metasync_bing_indexnow_submit_event', [$url]);
		}
	}

	/**
	 * Run a scheduled IndexNow submission for one URL.
	 *
	 * Registered as a static hook callback: this class is only loaded (not
	 * instantiated) on most loads, so the handler boots its own instance.
	 * The constructor does no I/O beyond merging default settings.
	 *
	 * @param string $url URL to submit.
	 * @return void
	 */
	public static function run_scheduled_submit($url)
	{
		$instance = new self();
		$instance->submit_url_scheduled($url);
	}

	/**
	 * Submit one URL from the scheduled event, re-checking the feature toggle.
	 *
	 * The toggle may have been switched off between the save_post scheduling
	 * and the cron run; a scheduled submission must respect it exactly like
	 * the synchronous path did.
	 *
	 * @param string $url URL to submit.
	 * @return void
	 */
	private function submit_url_scheduled($url)
	{
		$seo_controls = Metasync::get_option('seo_controls');
		if (($seo_controls['enable_binginstantindex'] ?? '') !== 'true') {
			return;
		}

		$result = $this->submit_urls_chunked([$url]);
		// The 15-minute duplicate-skip is an expected outcome, not a failure.
		$is_duplicate_skip = stripos((string) ($result['message'] ?? ''), 'duplicate') !== false;
		if (empty($result['success']) && !$is_duplicate_skip) {
			$message = isset($result['message']) ? (string) $result['message'] : 'Unknown error';
			if (class_exists('Metasync_Error_Logger')) {
				Metasync_Error_Logger::log(
					Metasync_Error_Logger::CATEGORY_NETWORK_ERROR,
					Metasync_Error_Logger::SEVERITY_WARNING,
					'IndexNow auto-submit failed: ' . $message,
					['url' => $url]
				);
			} else {
				error_log('MetaSync IndexNow auto-submit failed for ' . $url . ': ' . $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
			}
		}
	}

	/**
	 * Get saved plugin setting.
	 *
	 * @param string $setting Setting key.
	 * @param mixed $default Default value if setting doesn't exist.
	 * @return mixed Settings.
	 */
	public function get_setting($setting, $default = null)
	{
		$settings = $this->get_settings();

		return (isset($settings[$setting]) ? $settings[$setting] : $default);
	}

	/**
	 * Get all settings.
	 *
	 * @return array Settings.
	 */
	private function get_settings()
	{
		$setting = get_option('metasync_options_bing_instant_indexing', []);

		$settings = array_merge($this->default_settings, $setting);

		return $settings;
	}

	/**
	 * Validate API key format.
	 *
	 * IndexNow API keys are 8-128 character tokens. Classic keys are
	 * hexadecimal, but the platform provisions keys in the form
	 * "index-now-<uuid>", so hyphens and underscores must be accepted too —
	 * the same charset the virtual key-serving path already allows. Rejecting
	 * those shapes here aborted every submission before any HTTP call while
	 * key verification still showed green.
	 *
	 * @param string $api_key The API key to validate.
	 * @return bool True if valid, false otherwise.
	 */
	private function validate_api_key_format($api_key)
	{
		// Must be between 8 and 128 characters
		$length = strlen($api_key);
		if ($length < 8 || $length > 128) {
			return false;
		}

		// Hexadecimal keys (0-9, a-f, A-F) plus platform-provisioned
		// "index-now-<uuid>" style tokens (hyphens/underscores allowed).
		return (bool) preg_match('/^[A-Za-z0-9_-]{8,128}$/', $api_key);
	}

	/**
	 * Validate a key that will own a root filename (the {key}.txt file).
	 *
	 * Stricter than validate_api_key_format(): besides the 8-128 character
	 * [A-Za-z0-9_-] token shape, the name must not collide with a well-known
	 * root file (ads.txt, robots.txt, llms.txt, ...). The REST createKeyFile
	 * endpoint, register_virtual_key() and get_virtual_keys() all gate on
	 * this, so a name like "ads" can never be written to, deleted from, or
	 * virtually served at the site root.
	 *
	 * @param string $key The candidate key (already sanitize_file_name()'d by callers).
	 * @return bool True when the key may own a root filename.
	 */
	public static function is_valid_key($key)
	{
		$key = (string) $key;

		// Same token shape as the submission-path validator: 8-128 chars of
		// letters, digits, hyphens, underscores. Short reserved words ("ads",
		// "robots") fail here already; longer ones are caught below.
		$length = strlen($key);
		if ($length < 8 || $length > 128) {
			return false;
		}
		if (!preg_match('/^[A-Za-z0-9_-]+$/', $key)) {
			return false;
		}

		// Names that would claim a well-known operator file. Case-insensitive:
		// sanitize_file_name() does not lowercase, and match_virtual_key_request()
		// compares exactly, so a stored "ADS" must not slip through either.
		if (in_array(strtolower($key), self::RESERVED_ROOT_FILES, true)) {
			return false;
		}

		return true;
	}

	/**
	 * Verify API key file exists and is accessible.
	 *
	 * @return array Status information.
	 */

	/**
	 * Get submission statistics.
	 *
	 * @return array Statistics about recent submissions.
	 */

	/**
	 * Generate a random API key for IndexNow.
	 *
	 * @return string Random API key (32 characters, hex).
	 */
}
