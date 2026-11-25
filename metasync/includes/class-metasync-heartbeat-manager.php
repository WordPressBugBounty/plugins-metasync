<?php
if (!defined('ABSPATH')) {
	exit;
}

/**
 * Heartbeat / connection-monitoring manager.
 *
 * Extracted from Metasync_Admin to keep the admin class focused on UI concerns.
 * All cron scheduling, heartbeat API connectivity checks, public-hash fetching,
 * burst-mode logic, and related logging live here.
 *
 * @package    Metasync
 * @subpackage Metasync/includes
 */
class Metasync_Heartbeat_Manager
{
    /** @var self|null */
    private static $instance = null;

    /** @var array Failure class of the last heartbeat test, for analytics. */
    private $last_failure = array();

    /** @var string Why the last fetch_public_hash() call failed: 'not_found' or ''. */
    private $last_public_hash_failure = '';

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

    private function __construct() {}

    // ------------------------------------------------------------------
    //  Heartbeat connectivity (cache-only for frontend)
    // ------------------------------------------------------------------

    /**
     * Check if heartbeat API is properly connected (frontend – cache only).
     * Frontend should NEVER trigger API calls – only use cached results from cron job.
     * Returns false immediately if plugin API key is not configured.
     * Uses graceful fallback to last known state when cache is missing.
     */
    public function is_heartbeat_connected($general_settings = null)
    {
        if ($general_settings === null) {
            $general_settings = Metasync::get_option('general') ?? [];
        }

        $searchatlas_api_key = Metasync::get_searchatlas_api_key();
        if ($searchatlas_api_key === false) {
            $searchatlas_api_key = '';
        }

        if (empty($searchatlas_api_key)) {
            return false;
        }

        $cache_key = 'metasync_heartbeat_status_cache';
        $cached_result = get_transient($cache_key);

        if ($cached_result !== false) {
            return $cached_result['status'];
        }

        $last_known_state = $this->get_last_known_connection_state();

        if ($last_known_state !== null) {
            return $last_known_state;
        }

        return false;
    }

    /**
     * Single source of truth for the admin connection status badge.
     *
     * Derives the label from the heartbeat round-trip RESULT that the cron
     * records in is_heartbeat_connected() — NOT from mere API-key presence,
     * which stays truthy after Search Atlas revokes a key and is the root cause
     * of's misleading "Connected" badge.
     *
     * Deliberately result-based (200 → connected, non-200/401 → disconnected)
     * with no time-based "stale" tier: last_heartbeat_at only advances when the
     * 2h WP-cron actually fires, and WP-cron only fires on traffic, so a
     * low-traffic-but-healthy site would otherwise be wrongly flagged degraded.
     *
     * @param array|null $general_settings Optional pre-loaded general options.
     * @return array{class:string,text:string,state:string} Badge CSS modifier, label, machine state.
     */
    public function get_connection_badge($general_settings = null)
    {
        if ($general_settings === null) {
            $general_settings = Metasync::get_option('general') ?? [];
        }

        if (!$this->is_heartbeat_connected($general_settings)) {
            return array('class' => 'disconnected', 'text' => 'Not Connected', 'state' => 'disconnected');
        }

        return array('class' => 'connected', 'text' => 'Connected', 'state' => 'connected');
    }

    // ------------------------------------------------------------------
    //  Public-hash fetching (OTTO API)
    // ------------------------------------------------------------------

    /**
     * Fetch public hash from OTTO API for the given pixel UUID.
     *
     * @param string $otto_pixel_uuid The OTTO pixel UUID to fetch hash for.
     * @param string $jwt_token       The JWT authentication token.
     * @param int    $max_retries     Retry budget; default 3 for foreground paths.
     *                                Background callers (dashboard iframe URL AJAX)
     *                                pass a smaller budget so a failing endpoint
     *                                bounds the user-visible wait instead of
     *                                approaching the 48s worst case.
     * @param int    $api_timeout     Per-attempt HTTP timeout in seconds.
     * @return string|false           The public hash on success, false on failure.
     */
    public function fetch_public_hash($otto_pixel_uuid, $jwt_token, $max_retries = 3, $api_timeout = 15)
    {
        $cache_duration = 3600;
        $base_retry_delay = 1;
        $max_retries = max(1, (int) $max_retries);
        $api_timeout = max(1, (int) $api_timeout);
        $this->last_public_hash_failure = '';

        if (!$this->validate_fetch_hash_inputs($otto_pixel_uuid, $jwt_token)) {
            $this->log_fetch_hash_error('error', 'Invalid input parameters provided', [
                'uuid_provided' => !empty($otto_pixel_uuid),
                'token_provided' => !empty($jwt_token)
            ]);
            return false;
        }

        $otto_pixel_uuid = sanitize_text_field(trim($otto_pixel_uuid));
        $jwt_token = sanitize_text_field(trim($jwt_token));

        $cached_hash = $this->get_cached_public_hash($otto_pixel_uuid);
        if ($cached_hash !== false) {
            $this->log_fetch_hash_error('info', 'Public hash retrieved from cache', [
                'uuid' => substr($otto_pixel_uuid, 0, 8) . '...'
            ]);
            return $cached_hash;
        }

        $api_url = $this->build_otto_api_url($otto_pixel_uuid);
        $headers = $this->prepare_api_headers($jwt_token);

        # Bail before the retry loop if the host is already known to be bad.
        #
        # Backoff case: without this, all three attempts are rejected instantly by the
        # pre_http_request filter, but the loop still sleeps 1s + 2s between them,
        # holding a PHP worker for 3s to accomplish nothing. Measured at 3.01s.
        #
        # Breaker case: the retry loop's worst case against a hanging endpoint is
        # 3 x 15s timeout + 1s + 2s of sleep = 48s of one worker. The suggestions
        # path runs on the same host, so if its breaker has tripped we already know
        # this call cannot succeed. This only helps when page traffic has tripped the
        # breaker first — an admin loading this page on an idle site still pays the
        # full 48s, which is why the retry budget itself is flagged for follow-up.
        #
        # Both helpers are checked with class_provides() rather than class_exists():
        # they live in files separate from this one, so a partially updated install
        # can leave a previous copy of either class loaded that predates the method
        # being called. See class_provides() for why that matters here.
        $endpoint_unhealthy = (self::class_provides('Metasync_API_Backoff_Manager', 'is_endpoint_in_backoff')
                && Metasync_API_Backoff_Manager::get_instance()->is_endpoint_in_backoff($api_url))
            || (self::class_provides('Metasync_Otto_Transient_Cache', 'is_host_breaker_open')
                && Metasync_Otto_Transient_Cache::is_host_breaker_open($api_url));

        if ($endpoint_unhealthy) {
            $this->log_fetch_hash_error('error', 'Public hash fetch skipped - endpoint unhealthy', [
                'uuid' => substr($otto_pixel_uuid, 0, 8) . '...'
            ]);
            return false;
        }

        for ($attempt = 1; $attempt <= $max_retries; $attempt++) {
            $this->log_fetch_hash_error('info', 'Attempting to fetch public hash from API', [
                'attempt' => $attempt,
                'max_retries' => $max_retries,
                'uuid' => substr($otto_pixel_uuid, 0, 8) . '...'
            ]);

            $response = wp_remote_get($api_url, [
                'headers' => $headers,
                'timeout' => $api_timeout,
                'sslverify' => true,
                'redirection' => 2,
                'user-agent' => 'WordPress MetaSync Plugin/' . (defined('METASYNC_VERSION') ? METASYNC_VERSION : '1.0.0')
            ]);

            if (is_wp_error($response)) {
                $error_message = $response->get_error_message();
                $error_code = $response->get_error_code();

                if (class_exists('Metasync_Error_Logger')) {
                    Metasync_Error_Logger::log(
                        Metasync_Error_Logger::CATEGORY_NETWORK_ERROR,
                        Metasync_Error_Logger::SEVERITY_ERROR,
                        'OTTO API network request failed',
                        [
                            'attempt' => $attempt,
                            'error_code' => $error_code,
                            'error_message' => $error_message,
                            'api_endpoint' => 'OTTO Projects API',
                            'operation' => 'fetch_public_hash',
                            'will_retry' => $attempt < $max_retries,
                            'max_retries' => $max_retries
                        ]
                    );
                }

                $this->log_fetch_hash_error('error', 'HTTP request failed', [
                    'attempt' => $attempt,
                    'error_code' => $error_code,
                    'error_message' => $error_message,
                    'will_retry' => $attempt < $max_retries
                ]);

                # A backoff block is not a transient network blip — the
                # endpoint is deliberately closed for minutes. Retrying (and
                # sleeping between retries) can only burn worker time.
                if ($error_code === 'api_backoff_active') {
                    return false;
                }

                if ($attempt < $max_retries) {
                    $this->apply_exponential_backoff($attempt, $base_retry_delay);
                    continue;
                }

                return false;
            }

            $result = $this->process_api_response($response, $attempt, $max_retries);

            if ($result === 'retry' && $attempt < $max_retries) {
                $this->apply_exponential_backoff($attempt, $base_retry_delay);
                continue;
            }

            if ($result !== false && $result !== 'retry') {
                $this->cache_public_hash($otto_pixel_uuid, $result, $cache_duration);
                $this->log_fetch_hash_error('info', 'Public hash successfully retrieved and cached', [
                    'uuid' => substr($otto_pixel_uuid, 0, 8) . '...',
                    'attempt' => $attempt
                ]);
                return $result;
            }

            break;
        }

        $this->log_fetch_hash_error('error', 'Failed to fetch public hash after all retry attempts', [
            'uuid' => substr($otto_pixel_uuid, 0, 8) . '...',
            'total_attempts' => $max_retries
        ]);

        return false;
    }

    /**
     * Why the most recent fetch_public_hash() call returned false.
     *
     * Lets the dashboard tell a deleted OTTO project ('not_found', from an API
     * 404) apart from a temporary failure (''), so it can show a reconnect
     * prompt instead of a Retry button that can never succeed.
     *
     * @return string 'not_found' or ''.
     */
    public function get_last_public_hash_failure()
    {
        return $this->last_public_hash_failure;
    }

    // ------------------------------------------------------------------
    //  Public-hash helpers (private)
    // ------------------------------------------------------------------

    /**
     * Is $method actually available on $class in this process right now?
     *
     * A partially updated install can leave a newer copy of one plugin file
     * beside an older copy of another — stale opcache bytecode for a single file
     * is enough. class_exists() is satisfied by the older copy, and calling a
     * method it does not declare is a fatal: that is how the health checks in
     * fetch_public_hash() brought down the whole Dashboard admin page with
     * "Call to undefined method ...::is_host_breaker_open()".
     *
     * $class and $method are parameters rather than literals at the call site so
     * the check survives static analysis, which would otherwise narrow a literal
     * method_exists() on a known class to a constant true — the skew this guards
     * against exists only at runtime.
     *
     * @param string $class  Class about to be called.
     * @param string $method Method about to be called on it.
     * @return bool
     */
    private static function class_provides($class, $method)
    {
        return class_exists($class) && method_exists($class, $method);
    }

    private function validate_fetch_hash_inputs($uuid, $token)
    {
        if (empty($uuid) || empty($token)) {
            return false;
        }
        if (!is_string($uuid) || strlen($uuid) < 10) {
            return false;
        }
        if (!is_string($token) || substr_count($token, '.') < 2) {
            return false;
        }
        return true;
    }

    /**
     * Build the transient key used to cache the OTTO public hash.
     *
     * Centralised so that get / set / clear paths cannot drift apart and so
     * the two non-heartbeat callers (connect manager, otto debug admin page)
     * can re-use the same derivation.
     *
     * @param string $uuid OTTO pixel UUID.
     * @return string
     */
    public static function public_hash_cache_key($uuid)
    {
        return 'metasync_public_hash_' . hash('sha256', $uuid . get_current_blog_id());
    }

    /**
     * Read the cached public hash without any network activity.
     *
     * Public so the dashboard page render can take the fast warm path
     * (dashboard load-time work): render the iframe URL server-side only
     * when the hash is
     * already cached, and defer to the AJAX resolver otherwise.
     *
     * @param string $uuid OTTO pixel UUID.
     * @return string|false Cached hash, or false on a miss.
     */
    public function get_cached_public_hash($uuid)
    {
        $cache_key = self::public_hash_cache_key($uuid);
        return get_transient($cache_key);
    }

    private function cache_public_hash($uuid, $hash, $duration)
    {
        $cache_key = self::public_hash_cache_key($uuid);
        set_transient($cache_key, sanitize_text_field($hash), $duration);
    }

    private function build_otto_api_url($uuid)
    {
        $base_url = class_exists('Metasync_Endpoint_Manager')
            ? Metasync_Endpoint_Manager::get_endpoint('OTTO_PROJECTS')
            : 'https://sa.searchatlas.com/api/v2/otto-projects';

        $base_url = rtrim($base_url, '/') . '/';

        return $base_url . urlencode($uuid) . '/';
    }

    private function prepare_api_headers($jwt_token)
    {
        return [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $jwt_token,
            'Content-Type' => 'application/json',
            'User-Agent' => 'WordPress MetaSync Plugin/' . (defined('METASYNC_VERSION') ? METASYNC_VERSION : '1.0.0'),
            'Cache-Control' => 'no-cache',
            'X-Requested-With' => 'XMLHttpRequest'
        ];
    }

    private function process_api_response($response, $attempt, $max_retries)
    {
        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        switch ($status_code) {
            case 200:
                return $this->extract_public_hash_from_response($body);

            case 401:
            case 403:
                if (class_exists('Metasync_Error_Logger')) {
                    Metasync_Error_Logger::log(
                        Metasync_Error_Logger::CATEGORY_AUTHENTICATION_FAILURE,
                        Metasync_Error_Logger::SEVERITY_ERROR,
                        'OTTO API authentication failed',
                        [
                            'status_code' => $status_code,
                            'attempt' => $attempt,
                            'api_endpoint' => 'OTTO Projects API',
                            'operation' => 'fetch_public_hash',
                            'http_status' => $status_code === 401 ? 'Unauthorized' : 'Forbidden'
                        ]
                    );
                }

                $this->log_fetch_hash_error('error', 'Authentication failed', [
                    'status_code' => $status_code,
                    'attempt' => $attempt
                ]);
                return false;

            case 404:
                $this->last_public_hash_failure = 'not_found';
                $this->log_fetch_hash_error('error', 'OTTO project not found', [
                    'status_code' => $status_code,
                    'attempt' => $attempt
                ]);
                return false;

            case 429:
                if (class_exists('Metasync_Error_Logger')) {
                    Metasync_Error_Logger::log(
                        Metasync_Error_Logger::CATEGORY_API_RATE_LIMIT,
                        Metasync_Error_Logger::SEVERITY_WARNING,
                        'OTTO API throttled upstream',
                        [
                            'status_code' => $status_code,
                            'attempt' => $attempt,
                            'will_retry' => $attempt < $max_retries,
                            'api_endpoint' => 'OTTO Projects API',
                            'operation' => 'fetch_public_hash',
                            'max_retries' => $max_retries
                        ]
                    );
                }

                $this->log_fetch_hash_error('warning', 'API rate limit exceeded', [
                    'status_code' => $status_code,
                    'attempt' => $attempt,
                    'will_retry' => $attempt < $max_retries
                ]);
                return 'retry';

            case 500:
            case 502:
            case 503:
            case 504:
                $this->log_fetch_hash_error('warning', 'Server error encountered', [
                    'status_code' => $status_code,
                    'attempt' => $attempt,
                    'will_retry' => $attempt < $max_retries
                ]);
                return 'retry';

            default:
                $this->log_fetch_hash_error('error', 'Unexpected HTTP status code', [
                    'status_code' => $status_code,
                    'attempt' => $attempt,
                    'response_body' => substr($body, 0, 200)
                ]);
                return false;
        }
    }

    private function extract_public_hash_from_response($body)
    {
        if (empty($body)) {
            $this->log_fetch_hash_error('error', 'Empty response body received');
            return false;
        }

        $data = json_decode($body, true);
        $json_error = json_last_error();

        if ($json_error !== JSON_ERROR_NONE) {
            $this->log_fetch_hash_error('error', 'Invalid JSON response', [
                'json_error' => $json_error,
                'json_error_msg' => json_last_error_msg(),
                'body_preview' => substr($body, 0, 200)
            ]);
            return false;
        }

        if (!is_array($data)) {
            $this->log_fetch_hash_error('error', 'Response data is not an array', [
                'data_type' => gettype($data)
            ]);
            return false;
        }

        $possible_hash_fields = [
            'public_share_hash',
            'public_hash',
            'publicHash',
            'hash',
            'public_key',
            'publicKey'
        ];

        foreach ($possible_hash_fields as $field) {
            if (isset($data[$field]) && !empty($data[$field]) && is_string($data[$field])) {
                $hash = sanitize_text_field(trim($data[$field]));

                if (preg_match('/^[a-zA-Z0-9_-]{10,}$/', $hash)) {
                    $this->log_fetch_hash_error('info', 'Public hash extracted successfully', [
                        'field_name' => $field,
                        'hash_length' => strlen($hash)
                    ]);
                    return $hash;
                }
            }
        }

        $this->log_fetch_hash_error('error', 'Public hash not found in response', [
            'available_fields' => array_keys($data),
            'searched_fields' => $possible_hash_fields
        ]);

        return false;
    }

    private function apply_exponential_backoff($attempt, $base_delay)
    {
        $delay = $base_delay * pow(2, $attempt - 1);
        $max_delay = 30;
        $delay = min($delay, $max_delay);

        if (class_exists('Metasync_Error_Logger')) {
            Metasync_Error_Logger::log(
                Metasync_Error_Logger::CATEGORY_API_BACKOFF,
                Metasync_Error_Logger::SEVERITY_INFO,
                'Retry scheduled - applying backoff delay',
                [
                    'attempt' => $attempt,
                    'delay_seconds' => $delay,
                    'base_delay' => $base_delay,
                    'max_delay' => $max_delay,
                    'api_endpoint' => 'OTTO Projects API',
                    'operation' => 'fetch_public_hash'
                ]
            );
        }

        $this->log_fetch_hash_error('info', 'Applying retry delay', [
            'attempt' => $attempt,
            'delay_seconds' => $delay
        ]);

        sleep($delay);
    }

    private function log_fetch_hash_error($level, $message, $context = [])
    {
        if ($level === 'info') {
            return;
        }

        $full_context = array_merge([
            'operation' => 'fetch_public_hash',
            'timestamp' => current_time('mysql'),
            'site_url' => get_site_url()
        ], $context);

        $log_message = sprintf(
            'OTTO_API_%s: %s',
            strtoupper($level),
            $message
        );

        if (!empty($full_context)) {
            $context_parts = [];
            foreach ($full_context as $key => $value) {
                if (is_array($value)) {
                    $value = json_encode($value);
                } elseif (is_bool($value)) {
                    $value = $value ? 'true' : 'false';
                } elseif (is_string($value) && strlen($value) > 100) {
                    $value = substr($value, 0, 100) . '...';
                }
                $context_parts[] = "{$key}={$value}";
            }
            $log_message .= ' | ' . implode(', ', $context_parts);
        }

        error_log($log_message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
    }

    public function clear_public_hash_cache($otto_pixel_uuid = '')
    {
        if (empty($otto_pixel_uuid)) {
            $general_options = Metasync::get_option('general');
            $otto_pixel_uuid = isset($general_options['otto_pixel_uuid']) ? $general_options['otto_pixel_uuid'] : '';
        }

        if (!empty($otto_pixel_uuid)) {
            $cache_key = self::public_hash_cache_key($otto_pixel_uuid);
            delete_transient($cache_key);
        }
    }

    // ------------------------------------------------------------------
    //  Connection state persistence
    // ------------------------------------------------------------------

    private function get_last_known_connection_state()
    {
        return get_option('metasync_last_known_connection_state', null);
    }

    private function set_last_known_connection_state($is_connected)
    {
        $success = update_option('metasync_last_known_connection_state', (bool) $is_connected);
        return $success;
    }

    // ------------------------------------------------------------------
    //  Logging helpers
    // ------------------------------------------------------------------

    private function log_heartbeat($level, $event, $details = array())
    {
        if ($level == 'info') {
            return;
        }
        if ($this->should_throttle_log($level, $event, $details)) {
            return;
        }

        $context = array(
            'event' => $event,
            'level' => strtoupper($level),
            'plugin_version' => defined('METASYNC_VERSION') ? METASYNC_VERSION : 'unknown',
            'site_url' => get_site_url(),
        );

        $context = array_merge($context, $details);

        $message = sprintf(
            'HEARTBEAT_%s: %s',
            strtoupper($level),
            $event
        );

        if (!empty($details)) {
            $details_formatted = array();
            foreach ($details as $key => $value) {
                if (is_array($value)) {
                    $value = json_encode($value);
                } elseif (is_bool($value)) {
                    $value = $value ? 'true' : 'false';
                } elseif (is_string($value) && strlen($value) > 200) {
                    $value = $this->smart_truncate($value, 200);
                }
                $details_formatted[] = "{$key}={$value}";
            }
            $message .= ' | ' . implode(', ', $details_formatted);
        }

        error_log($message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets

        if ($level === 'error' || $level === 'critical') {
            $this->store_heartbeat_error_log($event, $details);
        }
    }

    private function smart_truncate($string, $length = 200)
    {
        if (strlen($string) <= $length) {
            return $string;
        }

        $truncated = substr($string, 0, $length);
        $last_space = strrpos($truncated, ' ');

        if ($last_space !== false && $last_space > $length * 0.75) {
            $truncated = substr($truncated, 0, $last_space);
        }

        $truncated = wp_strip_all_tags($truncated);
        return $truncated . '... [truncated]';
    }

    private function should_throttle_log($level, $event, $details = array())
    {
        if ($level === 'error' || $level === 'critical') {
            return false;
        }

        if (strpos($event, 'Cache hit') !== false || strpos($event, 'No cached heartbeat status found') !== false) {
            static $last_cache_log_time = 0;
            static $last_cache_status = '';
            $current_time = time();

            $current_status = isset($details['status']) ? $details['status'] : 'UNKNOWN';

            if ($current_status !== $last_cache_status ||
                ($current_time - $last_cache_log_time) > 300 ||
                $last_cache_log_time === 0) {

                $last_cache_log_time = $current_time;
                $last_cache_status = $current_status;
                return false;
            }

            return true;
        }

        return false;
    }

    private function store_heartbeat_error_log($event, $details)
    {
        try {
            if (class_exists('Metasync_HeartBeat_Error_Monitor_Database')) {
                $error_db = new Metasync_HeartBeat_Error_Monitor_Database();
                $error_db->add(array(
                    'attribute_name' => 'heartbeat_connectivity',
                    'object_count' => 1,
                    'error_description' => json_encode(array(
                        'event' => $event,
                        'details' => $details,
                        'timestamp' => current_time('mysql')
                    )),
                    'created_at' => current_time('mysql')
                ));
            }
        } catch (Exception $e) {
            error_log('Failed to store heartbeat error log: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
        }
    }

    // ------------------------------------------------------------------
    //  Heartbeat API connectivity test
    // ------------------------------------------------------------------

    protected function test_heartbeat_api_connection($general_settings)
    {
        $searchatlas_api_key = Metasync::get_searchatlas_api_key();
        if ($searchatlas_api_key === false) {
            $searchatlas_api_key = '';
        }
        $apikey = Metasync::get_plugin_auth_token();

        $start_time = microtime(true);
        $api_key_type = strpos($searchatlas_api_key, 'pub-') === 0 ? 'publisher' : 'regular';

        $sync_request = new Metasync_Sync_Requests();
        $response = $sync_request->SyncCustomerParams($apikey);

        $request_duration = round((microtime(true) - $start_time) * 1000, 2);
        $this->last_failure = array();

		if ( is_wp_error( $response ) ) {
			$this->last_failure = array_merge(
				array(
					'error_class' => 'transport',
					'status_code' => 0,
				),
				$sync_request->get_last_sync_error()
			);
            $this->log_heartbeat('error', 'Heartbeat test via SyncCustomerParams failed', array(
                'error_code' => $response->get_error_code(),
                'error_message' => $response->get_error_message(),
                'request_duration_ms' => $request_duration,
                'error_type' => 'wp_error'
            ));
            return false;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

		if ( $status_code !== 200 ) {
			// SyncCustomerParams() returns null for transport errors and non-200
			// replies alike, so only a real response carries a status to report.
			// get_last_sync_error() still has the transport or HTTP detail.
			$sync_error = $sync_request->get_last_sync_error();
			if ( is_array( $response ) ) {
				$this->last_failure = array_merge(
					array(
						'error_class' => 'http',
						'status_code' => (int) $status_code,
					),
					$sync_error
				);
			} elseif ( $sync_error !== array() ) {
				$this->last_failure = array_merge(
					array(
						'error_class'   => 'no_response',
						'status_code'   => 0,
						'error_code'    => '',
						'error_message' => '',
					),
					$sync_error
				);
			} else {
				$this->last_failure = array(
					'error_class'   => 'no_response',
					'status_code'   => 0,
					'error_code'    => '',
					'error_message' => '',
				);
			}
            $this->log_heartbeat('error', 'Heartbeat test returned non-200 status', array(
                'status_code' => $status_code,
                'response_body' => $this->smart_truncate($body, 300),
                'request_duration_ms' => $request_duration,
                'error_type' => 'http_status_error'
            ));
            return false;
        }

        # Throttle timestamp lives in a dedicated option key so it never
        # round-trips the main blob.
        Metasync::set_heartbeat_throttle(['last_heartbeat_at' => gmdate('Y-m-d\TH:i:s\Z')]);

        # Re-read the fresh blob immediately before writing send_auth_token_timestamp
        # so a concurrent settings save during this code path is not clobbered.
        $_fresh = Metasync::get_option();
        if (!isset($_fresh['general'])) { $_fresh['general'] = []; }
        $_fresh['general']['send_auth_token_timestamp'] = current_time('mysql');
        Metasync::set_option($_fresh);

        return true;
    }

    // ------------------------------------------------------------------
    //  Cron scheduling
    // ------------------------------------------------------------------

    public function schedule_heartbeat_cron()
    {
        $this->unschedule_heartbeat_cron();

        if (!wp_next_scheduled('metasync_heartbeat_cron_check')) {
            $scheduled = wp_schedule_event(time(), 'metasync_every_2_hours', 'metasync_heartbeat_cron_check');

            if (!$scheduled) {
                $this->log_heartbeat('error', 'Failed to schedule heartbeat cron job');
            }
        }
    }

    /**
     * Build the heartbeat API URL for backoff check (same host as SyncCustomerParams uses).
     *
     * @param array $general_settings Plugin general options.
     * @return string|null Heartbeat URL or null if not determinable.
     */
    private function get_heartbeat_api_url_for_backoff_check($general_settings) {
        $api_key = Metasync::get_searchatlas_api_key();
        if ($api_key === false) {
            $api_key = '';
        }
        if (empty($api_key)) {
            return null;
        }
        if (strpos($api_key, 'pub-') === 0) {
            $domain = class_exists('Metasync_Endpoint_Manager')
                ? Metasync_Endpoint_Manager::get_endpoint('API_DOMAIN')
                : Metasync::API_DOMAIN;
            return $domain . '/api/publisher/one-click-publishing/wp-website-heartbeat/';
        }
        $domain = class_exists('Metasync_Endpoint_Manager')
            ? Metasync_Endpoint_Manager::get_endpoint('CA_API_DOMAIN')
            : Metasync::CA_API_DOMAIN;
        return $domain . '/api/wp-website-heartbeat/';
    }

    /**
     * Validate a candidate API key against the Search Atlas backend.
     *
     * Public wrapper around `connection_ping()` for use outside this class
     * (e.g. pre-save validation in the settings handler).
     *
     * @param string $api_key The API key to validate.
     * @return array{connected: bool, otto_pixel_uuid: string|null, network_error?: bool}
     */
    public function validate_api_key( string $api_key ): array
    {
        return $this->connection_ping( $api_key );
    }

    /**
     * Lightweight connection-ping — checks whether the site is registered on the backend
     * without sending any heavy payload or triggering Celery tasks.
     *
     * @param string|null $api_key_override Optional API key to use instead of the saved key.
     * @return array{connected: bool, otto_pixel_uuid: string|null, network_error?: bool}
     */
    private function connection_ping( ?string $api_key_override = null ): array
    {
        $default = ['connected' => false, 'otto_pixel_uuid' => null];

        $searchatlas_api_key = Metasync::get_searchatlas_api_key();
        if ($searchatlas_api_key === false) {
            $searchatlas_api_key = '';
        }

        if ( $api_key_override !== null && $api_key_override !== '' ) {
            $searchatlas_api_key = $api_key_override;
        }

        if (empty($searchatlas_api_key)) {
            $this->log_heartbeat('error', 'Connection ping skipped - no API key configured');
            return $default;
        }

        $raw_hostname = wp_parse_url(get_home_url(), PHP_URL_HOST);
        $bare_hostname = preg_replace('/^www\./i', '', $raw_hostname);

        // Try both original and www-stripped hostnames to support sites registered
        // with or without www on SearchAtlas.
        $hostnames_to_try = ($raw_hostname !== $bare_hostname)
            ? [$raw_hostname, $bare_hostname]
            : [$bare_hostname];

        if (strpos($searchatlas_api_key, 'pub-') === 0) {
            $domain = class_exists('Metasync_Endpoint_Manager')
                ? Metasync_Endpoint_Manager::get_endpoint('API_DOMAIN')
                : Metasync::API_DOMAIN;
            $base_url = $domain . '/api/publisher/one-click-publishing/wp-website-heartbeat/connection-ping/?hostname=';
        } else {
            $domain = class_exists('Metasync_Endpoint_Manager')
                ? Metasync_Endpoint_Manager::get_endpoint('CA_API_DOMAIN')
                : Metasync::CA_API_DOMAIN;
            $base_url = $domain . '/api/wp-website-heartbeat/connection-ping/?hostname=';
        }

        foreach ($hostnames_to_try as $hostname) {
            $url = $base_url . rawurlencode($hostname);

            $response = wp_remote_get($url, [
                'headers' => ['x-api-key' => $searchatlas_api_key],
                'timeout' => 10,
            ]);

            if (is_wp_error($response)) {
                $this->log_heartbeat('error', 'Connection ping failed (WP_Error)', [
                    'hostname' => $hostname,
                    'error_code' => $response->get_error_code(),
                    'error_message' => $response->get_error_message(),
                ]);
                $default['network_error'] = true;
                return $default;
            }

            $status_code = wp_remote_retrieve_response_code($response);
            if ($status_code !== 200) {
                $this->log_heartbeat('error', 'Connection ping returned non-200 status', [
                    'hostname' => $hostname,
                    'status_code' => $status_code,
                    'response_body' => $this->smart_truncate(wp_remote_retrieve_body($response), 300),
                ]);
                return $default;
            }

            $body = wp_remote_retrieve_body($response);
            $data = json_decode($body, true);

            if (!is_array($data)) {
                $this->log_heartbeat('error', 'Connection ping returned invalid JSON', [
                    'hostname' => $hostname,
                    'response_body' => $this->smart_truncate($body, 300),
                ]);
                return $default;
            }

            $connected = (bool) ($data['connected'] ?? false);
            $otto_pixel_uuid = $data['otto_pixel_uuid'] ?? null;

            if ($connected) {
                $this->log_heartbeat('info', 'Connection ping completed', [
                    'hostname' => $hostname,
                    'connected' => true,
                    'uuid_prefix' => $otto_pixel_uuid ? substr($otto_pixel_uuid, 0, 8) . '...' : 'none',
                ]);
                return ['connected' => true, 'otto_pixel_uuid' => $otto_pixel_uuid];
            }
        }

        $this->log_heartbeat('info', 'Connection ping completed — not connected on any hostname variant', [
            'hostnames_tried' => $hostnames_to_try,
        ]);

        return $default;
    }

    public function unschedule_heartbeat_cron()
    {
        $timestamp = wp_next_scheduled('metasync_heartbeat_cron_check');
        if ($timestamp) {
            wp_unschedule_event($timestamp, 'metasync_heartbeat_cron_check');
        }
    }

    /**
     * Background cron job execution – performs actual heartbeat check.
     * This method should ONLY be called by the cron job, never by frontend.
     */
    public function execute_heartbeat_cron_check()
    {
        $general_settings = Metasync::get_option('general') ?? [];

        $searchatlas_api_key = Metasync::get_searchatlas_api_key();
        if ($searchatlas_api_key === false) {
            $searchatlas_api_key = '';
        }

        if (empty($searchatlas_api_key)) {
            $cache_data = array(
                'status' => false,
                'timestamp' => time(),
                'cached_until' => time() + 300,
                'updated_by' => 'cron_job_no_api_key'
            );

            set_transient('metasync_heartbeat_status_cache', $cache_data, 300);

            $this->set_last_known_connection_state(false);
            delete_option('metasync_heartbeat_consecutive_failures');

            return false;
        }

        $is_connected = $this->test_heartbeat_api_connection($general_settings);

        // When heartbeat failed due to api_backoff_active, do not overwrite cache or last_known.
        // This preserves the optimistic CONNECTED state set after callback so the dashboard iframe stays visible.
        if (!$is_connected && class_exists('Metasync_API_Backoff_Manager')) {
            $heartbeat_url = $this->get_heartbeat_api_url_for_backoff_check($general_settings);
            $backoff_manager = Metasync_API_Backoff_Manager::get_instance();
            if ($heartbeat_url && $backoff_manager->is_endpoint_in_backoff($heartbeat_url)) {
                return false;
            }
        }

		// One failed POST is a blip, not a lost connection. Keep the cached and
		// last-known CONNECTED state until a second consecutive check also fails,
		// matching the api-backoff early return above.
		if ( ! $is_connected ) {
			$consecutive_failures = (int) get_option( 'metasync_heartbeat_consecutive_failures', 0 ) + 1;
			update_option( 'metasync_heartbeat_consecutive_failures', $consecutive_failures, false );
			if ( $consecutive_failures < 2 ) {
				return false;
			}
		} else {
			delete_option( 'metasync_heartbeat_consecutive_failures' );
		}

        $cache_data = array(
            'status' => $is_connected,
            'timestamp' => time(),
            'cached_until' => time() + 300,
            'updated_by' => 'cron_job'
        );

        set_transient('metasync_heartbeat_status_cache', $cache_data, 300);

        $was_connected = $this->get_last_known_connection_state();
        $this->set_last_known_connection_state($is_connected);
        $this->track_connection_change($was_connected, $is_connected);

        return $is_connected;
    }

    /**
     * Consent-gated analytics: only the connected -> disconnected edge, so a
     * site that stays down does not report on every cron tick.
     *
     * @param mixed $was_connected Stored state before this check. The stored
     *                             bool comes back from the DB as '1' / '',
     *                             hence the loose check.
     * @param bool  $is_connected  Result of this check.
     */
    private function track_connection_change($was_connected, $is_connected)
    {
        // Recovery edge: only after a connection_lost this site reported, so a
        // first-time connect is not mistaken for a recovery. Marker is a
        // short-lived transient holding a timestamp, nothing identifying.
        if ($is_connected && empty($was_connected)) {
            $lost_at = (int) get_transient('metasync_ph_connection_lost_at');
            if ($lost_at > 0) {
                delete_transient('metasync_ph_connection_lost_at');
                $hours = (int) floor(max(0, time() - $lost_at) / HOUR_IN_SECONDS);
                Metasync_PostHog::feature_once(
                    'connection_restored',
                    array(
                        'downtime_hours' => $hours,
                        'downtime_bucket' => $hours < 1 ? 'under_1h' : ($hours < 24 ? 'under_1d' : ($hours < 168 ? 'under_1w' : 'over_1w')),
                    ),
                    'heartbeat',
                    HOUR_IN_SECONDS
                );
            }
            return;
        }
        if (empty($was_connected) || $is_connected) {
            return;
        }
        set_transient('metasync_ph_connection_lost_at', time(), 30 * DAY_IN_SECONDS);
		Metasync_PostHog::feature_once(
			'connection_lost',
			array(
				'error_class'   => $this->last_failure['error_class'] ?? 'unknown',
				'status_code'   => $this->last_failure['status_code'] ?? 0,
				'error_code'    => mb_substr( (string) ( $this->last_failure['error_code'] ?? '' ), 0, 100, 'UTF-8' ),
				'error_message' => mb_substr( (string) ( $this->last_failure['error_message'] ?? '' ), 0, 100, 'UTF-8' ),
			),
			'heartbeat',
			DAY_IN_SECONDS
		);
    }

    /**
     * Add custom cron schedule for 2-hour intervals and daily cleanup.
     */
    public function add_heartbeat_cron_schedule($schedules)
    {
        $schedules['metasync_every_2_hours'] = array(
            'interval' => 2 * HOUR_IN_SECONDS,
            /* translators: %s: effective plugin name (whitelabel-aware). */
            'display' => esc_html(sprintf(__('Every 2 Hours (%s)', 'metasync'), Metasync::get_effective_plugin_name()))
        );

        $schedules['metasync_every_2_minutes'] = array(
            'interval' => 2 * MINUTE_IN_SECONDS,
            /* translators: %s: effective plugin name (whitelabel-aware). */
            'display' => esc_html(sprintf(__('Every 2 Minutes (%s Burst)', 'metasync'), Metasync::get_effective_plugin_name()))
        );
        $schedules['metasync_every_5_minutes'] = array(
            'interval' => 5 * MINUTE_IN_SECONDS,
            /* translators: %s: effective plugin name (whitelabel-aware). */
            'display' => esc_html(sprintf(__('Every 5 Minutes (%s)', 'metasync'), Metasync::get_effective_plugin_name()))
        );
        // 10-minute heartbeat cadence used for UNREGISTERED + KEY_PENDING short-interval behavior
        $schedules['metasync_every_10_minutes'] = array(
            'interval' => 10 * MINUTE_IN_SECONDS,
            /* translators: %s: effective plugin name (whitelabel-aware). */
            'display' => esc_html(sprintf(__('Every 10 Minutes (%s)', 'metasync'), Metasync::get_effective_plugin_name()))
        );

        $schedules['metasync_daily_cleanup'] = array(
            'interval' => DAY_IN_SECONDS,
            /* translators: %s: effective plugin name (whitelabel-aware). */
            'display' => esc_html(sprintf(__('Daily (%s Cleanup)', 'metasync'), Metasync::get_effective_plugin_name()))
        );

        $schedules['metasync_weekly'] = array(
            'interval' => 7 * DAY_IN_SECONDS,
            /* translators: %s: effective plugin name (whitelabel-aware). */
            'display' => esc_html(sprintf(__('Weekly (%s)', 'metasync'), Metasync::get_effective_plugin_name()))
        );

        return $schedules;
    }

    // ------------------------------------------------------------------
    //  Heartbeat state machine (PR3)
    // ------------------------------------------------------------------

    public function get_heartbeat_state()
    {
        $general = Metasync::get_option('general') ?? [];
        $api_key = Metasync::get_searchatlas_api_key();
        if ($api_key === false) {
            $api_key = '';
        }
        if (empty($api_key)) {
            return 'UNREGISTERED';
        }
        $state = $general['heartbeat_state'] ?? '';
        return ($state === 'CONNECTED') ? 'CONNECTED' : 'KEY_PENDING';
    }

    public function set_heartbeat_state_key_pending()
    {
        $options = Metasync::get_option();
        if (!isset($options['general'])) {
            $options['general'] = [];
        }
        $options['general']['heartbeat_state'] = 'KEY_PENDING';
        $options['general']['heartbeat_state_changed_at'] = time();
        Metasync::set_option($options);
        delete_option('metasync_burst_attempt_count');
        $this->maybe_schedule_heartbeat_cron();
    }

    /**
     * PR3: Burst cron — run heartbeat when state is KEY_PENDING.
     * After 5 attempts with no confirmation, stop burst and fall back to 2-hour cron.
     */
    public function execute_burst_heartbeat()
    {
        if ($this->get_heartbeat_state() !== 'KEY_PENDING') {
            return;
        }
        $count = (int) get_option('metasync_burst_attempt_count', 0);
        $count++;
        update_option('metasync_burst_attempt_count', $count);

        $ping = $this->connection_ping();

        if ($ping['connected'] === true) {
            $options = Metasync::get_option();
            $general = $options['general'] ?? [];
            $general['heartbeat_state'] = 'CONNECTED';
            $general['heartbeat_state_changed_at'] = time();

            // The UUID comes from the Search Atlas connection ping, but it is
            // still gated by the shared UUID check: a non-UUID (username or
            // other arbitrary text) must never be persisted here either.
            if (!empty($ping['otto_pixel_uuid']) && Metasync::is_valid_uuid($ping['otto_pixel_uuid'])
                && (empty($general['otto_pixel_uuid']) || $general['otto_pixel_uuid'] !== $ping['otto_pixel_uuid'])) {
                $general['otto_pixel_uuid'] = sanitize_text_field($ping['otto_pixel_uuid']);
            }

            $options['general'] = $general;
            Metasync::set_option($options);

            $cache_data = [
                'status' => true,
                'timestamp' => time(),
                'cached_until' => time() + 300,
                'updated_by' => 'burst_ping_connected',
            ];
            set_transient('metasync_heartbeat_status_cache', $cache_data, 300);

            $this->log_heartbeat('info', 'Burst ping: site is CONNECTED', [
                'attempt' => $count,
                'otto_pixel_uuid' => !empty($ping['otto_pixel_uuid']) ? substr($ping['otto_pixel_uuid'], 0, 8) . '...' : 'none',
            ]);

            delete_option('metasync_burst_attempt_count');
            $this->unschedule_burst_heartbeat_cron();
            $this->maybe_schedule_heartbeat_cron();
            return;
        }

        $this->log_heartbeat('info', 'Burst ping: not connected yet', ['attempt' => $count]);

        if ($count >= 5) {
            $this->unschedule_burst_heartbeat_cron();
            update_option('metasync_burst_gave_up', true);
            if (!wp_next_scheduled('metasync_heartbeat_cron_check')) {
                wp_schedule_event(time(), 'metasync_every_2_hours', 'metasync_heartbeat_cron_check');
            }
        }
    }

    /**
     * Announce cron — send pre-SSO announce when state is UNREGISTERED.
     * Hard cap of 5 total pings per activation lifecycle (ping 1 on activation, pings 2-5 here).
     */
    public function execute_announce_cron()
    {
        $general = Metasync::get_option('general') ?? [];
        $announce_api_key = Metasync::get_searchatlas_api_key();
        if ($announce_api_key === false) {
            $announce_api_key = '';
        }
        if (!empty($announce_api_key)) {
            $this->unschedule_announce_cron();
            return;
        }

        $count = (int) get_option('metasync_announce_attempt_count', 0);
        if ($count >= 5) {
            $this->unschedule_announce_cron();
            return;
        }

        $count++;
        update_option('metasync_announce_attempt_count', $count);

        if (!class_exists('Metasync_Activator')) {
            require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-metasync-activator.php';
        }
        Metasync_Activator::send_announce_ping();

        if ($count >= 5) {
            $this->unschedule_announce_cron();
        }
    }

    public function unschedule_burst_heartbeat_cron()
    {
        $timestamp = wp_next_scheduled('metasync_burst_heartbeat');
        if ($timestamp) {
            wp_unschedule_event($timestamp, 'metasync_burst_heartbeat');
        }
    }

    public function unschedule_announce_cron()
    {
        $timestamp = wp_next_scheduled('metasync_announce_cron');
        if ($timestamp) {
            wp_unschedule_event($timestamp, 'metasync_announce_cron');
        }
    }

    /**
     * Maybe schedule heartbeat cron job based on PR3 state.
     * UNREGISTERED: announce cron every 10 min. KEY_PENDING: burst every 10 min. CONNECTED: 2-hour only.
     *
     * Throttled to run at most once per 5 minutes to prevent concurrent page loads
     * from racing on the wp_cron option and producing `could_not_set` errors.
     */
    public function maybe_schedule_heartbeat_cron()
    {
        // Skip if already evaluated recently — avoids cron-option race conditions on busy sites
        if (get_transient('metasync_cron_schedule_checked')) {
            return;
        }
        // Atomic lock: only one process should schedule cron events at a time.
        // wp_schedule_event() modifies the shared cron option; concurrent calls
        // race on the same row and produce `could_not_set` DB errors.
        $lock_key = 'metasync_cron_schedule_lock';
        if (!get_transient($lock_key)) {
            set_transient($lock_key, 1, 30); // 30-second lock
        } else {
            return; // Another process is already scheduling
        }
        set_transient('metasync_cron_schedule_checked', 1, 5 * MINUTE_IN_SECONDS);

        $state = $this->get_heartbeat_state();

        if ($state === 'UNREGISTERED') {
            $this->unschedule_heartbeat_cron();
            $this->unschedule_burst_heartbeat_cron();
            if (!wp_next_scheduled('metasync_announce_cron') && (int) get_option('metasync_announce_attempt_count', 0) < 5) {
                wp_schedule_event(time(), 'metasync_every_10_minutes', 'metasync_announce_cron');
            }
            return;
        }

        $this->unschedule_announce_cron();

        if ($state === 'KEY_PENDING') {
            if (get_option('metasync_burst_gave_up')) {
                $this->unschedule_burst_heartbeat_cron();
                if (!wp_next_scheduled('metasync_heartbeat_cron_check')) {
                    wp_schedule_event(time(), 'metasync_every_2_hours', 'metasync_heartbeat_cron_check');
                }
                return;
            }
            $this->unschedule_heartbeat_cron();
            $this->unschedule_burst_heartbeat_cron();
            if (!wp_next_scheduled('metasync_burst_heartbeat')) {
                delete_option('metasync_burst_attempt_count');
                wp_schedule_event(time(), 'metasync_every_10_minutes', 'metasync_burst_heartbeat');
            }
            return;
        }

        if ($state === 'CONNECTED') {
            $this->unschedule_burst_heartbeat_cron();
            delete_option('metasync_burst_attempt_count');
            delete_option('metasync_burst_gave_up');
            $this->schedule_heartbeat_cron();
        }
    }


    // ------------------------------------------------------------------
    //  Immediate heartbeat trigger
    // ------------------------------------------------------------------

    public function trigger_immediate_heartbeat_check($context = 'Manual trigger')
    {
        static $last_immediate_check = 0;
        $current_time = time();

        if (($current_time - $last_immediate_check) < 10) {
            return true;
        }

        $last_immediate_check = $current_time;

        $general_settings = Metasync::get_option('general') ?? [];
        $searchatlas_api_key = Metasync::get_searchatlas_api_key();
        if ($searchatlas_api_key === false) {
            $searchatlas_api_key = '';
        }

        if (empty($searchatlas_api_key)) {
            delete_transient('metasync_heartbeat_status_cache');
            Metasync_Admin_Navigation::invalidate_admin_bar_status_cache();

            $cache_data = array(
                'status' => false,
                'timestamp' => time(),
                'cached_until' => time() + 300,
                'updated_by' => 'immediate_check_no_api_key'
            );

            set_transient('metasync_heartbeat_status_cache', $cache_data, 300);

            $this->set_last_known_connection_state(false);

            return false;
        }

        delete_transient('metasync_heartbeat_status_cache');
        Metasync_Admin_Navigation::invalidate_admin_bar_status_cache();

        $result = $this->execute_heartbeat_cron_check();

        return $result;
    }

    public function handle_immediate_heartbeat_trigger($context = 'WordPress action trigger')
    {
        $this->trigger_immediate_heartbeat_check($context);
    }

    // ------------------------------------------------------------------
    //  AJAX burst ping (PR3)
    // ------------------------------------------------------------------

    public function ajax_burst_ping()
    {
        if (!Metasync::current_user_has_plugin_access() || empty($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'metasync_burst_ping')) {
            wp_send_json_error(array('message' => 'Unauthorized'));
            return;
        }
        $state = $this->get_heartbeat_state();
        if ($state === 'KEY_PENDING') {
            $_POST['is_heart_beat'] = true;
            $_POST['is_burst'] = true;
            $apikey = Metasync::get_plugin_auth_token();
            $sync = new Metasync_Sync_Requests();
            $sync->SyncCustomerParams($apikey);
            $state = $this->get_heartbeat_state();
            if ($state === 'CONNECTED') {
                $this->maybe_schedule_heartbeat_cron();
            }
            wp_send_json_success(array('state' => $state, 'heartbeat_confirmed' => ($state === 'CONNECTED')));
            return;
        }
        wp_send_json_success(array('state' => $state, 'heartbeat_confirmed' => true));
    }

    // ------------------------------------------------------------------
    //  Heartbeat cache update after sync
    // ------------------------------------------------------------------

    public function update_heartbeat_cache_after_sync($is_connected, $context = 'Sync operation')
    {
        $cache_data = array(
            'status' => $is_connected,
            'timestamp' => time(),
            'cached_until' => time() + 300,
            'updated_by' => 'sync_operation'
        );

        set_transient('metasync_heartbeat_status_cache', $cache_data, 300);

        // A successful sync (manual "Sync Now", the 60s admin AJAX tick, REST)
        // is proof of connectivity even when the 2-hour cron check is not the
        // caller, so it breaks the consecutive-failure chain too.
        if ($is_connected) {
            delete_option('metasync_heartbeat_consecutive_failures');
        }

        return $is_connected;
    }
}
