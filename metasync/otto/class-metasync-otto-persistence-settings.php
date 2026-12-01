<?php
/**
 * OTTO Persistence Settings
 *
 * Manages configuration for which OTTO data types should be persisted
 * to native WordPress fields (surviving plugin uninstallation).
 *
 * Each persistence flag controls whether stored data is RETAINED when OTTO
 * is disabled or paused. OTTO always writes to its own _metasync_otto_* keys
 * during an active sync regardless of these flags.
 *
 * The flags DO gate one thing: copying an OTTO-generated value into a
 * third-party SEO plugin's storage (Yoast / Rank Math / AIOSEO), for posts
 * and terms alike. That is a permanent write into another plugin's data which
 * outlives MetaSync, so it happens only while the matching flag is enabled.
 * Manually entered values are never gated.
 *
 * @package MetaSync
 * @since 2.5.14
 */

if (!defined('ABSPATH')) {
    exit;
}

class Metasync_Otto_Persistence_Settings {

    /**
     * Option name for storing persistence settings
     */
    private const OPTION_NAME = 'metasync_otto_persistence_settings';

    /**
     * REST API namespace
     */
    private const REST_NAMESPACE = 'metasync/v1';

    /**
     * Default persistence settings
     * All values default to false (no persistence) until platform enables them
     */
    private static $default_settings = [
        'meta_title' => false,
        'meta_description' => false,
        'meta_keywords' => false,
        'og_title' => false,
        'og_description' => false,
        'twitter_title' => false,
        'twitter_description' => false,
        'canonical_url' => false,
        'image_alt_text' => false,
        'link_corrections' => false,
        'heading_changes' => false,
        'structured_data' => false, // Controls whether otto_jsonld in metasync_schema_markup survives OTTO being disabled/paused. During active syncs, otto_jsonld is always written regardless of this flag.
    ];

    /**
     * Singleton instance
     */
    private static $instance = null;

    /**
     * Get singleton instance
     */
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor
     */
    private function __construct() {
        add_action('rest_api_init', [$this, 'register_rest_routes']);
    }

    /**
     * Initialize the class (call this from plugin init)
     */
    public static function init() {
        return self::get_instance();
    }

    /**
     * Register REST API routes
     */
    public function register_rest_routes() {
        # GET endpoint - Retrieve current persistence settings
        register_rest_route(
            self::REST_NAMESPACE,
            '/otto_persistence_settings',
            [
                [
                    'methods' => 'GET',
                    'callback' => [$this, 'handle_get_settings'],
                    'permission_callback' => [$this, 'authorize_request'],
                ],
                [
                    'methods' => 'POST',
                    'callback' => [$this, 'handle_update_settings'],
                    'permission_callback' => [$this, 'authorize_request'],
                    'args' => $this->get_endpoint_args(),
                ],
            ]
        );

        # Individual setting endpoint for granular updates
        register_rest_route(
            self::REST_NAMESPACE,
            '/otto_persistence_settings/(?P<setting_key>[a-z_]+)',
            [
                [
                    'methods' => 'GET',
                    'callback' => [$this, 'handle_get_single_setting'],
                    'permission_callback' => [$this, 'authorize_request'],
                    'args' => [
                        'setting_key' => [
                            'required' => true,
                            'type' => 'string',
                            'validate_callback' => [$this, 'validate_setting_key'],
                        ],
                    ],
                ],
                [
                    'methods' => 'PUT',
                    'callback' => [$this, 'handle_update_single_setting'],
                    'permission_callback' => [$this, 'authorize_request'],
                    'args' => [
                        'setting_key' => [
                            'required' => true,
                            'type' => 'string',
                            'validate_callback' => [$this, 'validate_setting_key'],
                        ],
                        'value' => [
                            'required' => true,
                            'type' => 'boolean',
                            'validate_callback' => [__CLASS__, 'validate_bool_value'],
                            'sanitize_callback' => [__CLASS__, 'parse_bool'],
                        ],
                    ],
                ],
            ]
        );
    }

    /**
     * Define endpoint arguments for POST request
     */
    private function get_endpoint_args() {
        $args = [];
        foreach (array_keys(self::$default_settings) as $key) {
            $args[$key] = [
                'required' => false,
                'type' => 'boolean',
                'validate_callback' => [__CLASS__, 'validate_bool_value'],
                'sanitize_callback' => [__CLASS__, 'parse_bool'],
                'description' => sprintf('Whether to persist %s to native WordPress fields', str_replace('_', ' ', $key)),
            ];
        }
        return $args;
    }

    /**
     * Authorize REST API request using apikey
     * Uses same pattern as rest_authorization_middleware in Metasync_Public
     * 
     * @param WP_REST_Request $request
     * @return bool|WP_Error
     */
    public function authorize_request($request) {
        # Accept Authorization: Bearer header (preferred), X-API-Key header, or ?apikey= query param for backward compat
        $api_key = '';

        $auth_header = $request->get_header('authorization');
        if (!empty($auth_header) && preg_match('/^Bearer\s+(.+)$/i', $auth_header, $matches)) {
            $api_key = sanitize_text_field($matches[1]);
        }

        if (empty($api_key)) {
            $header_key = $request->get_header('x-api-key');
            if (!empty($header_key)) {
                $api_key = sanitize_text_field($header_key);
            }
        }

        if (empty($api_key)) {
            $get_data = array_map('sanitize_text_field', $_GET); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- API key credential in a REST permission check, not cookie auth
            if (!empty($get_data['apikey'])) {
                $api_key = $get_data['apikey'];
                // Deprecated: ?apikey= query-param auth — switch callers to Authorization: Bearer
            }
        }

        if (empty($api_key)) {
            return new WP_Error(
                'rest_forbidden',
                'API key is required. Pass Authorization: Bearer header, X-API-Key header, or ?apikey= query parameter.',
                ['status' => 401]
            );
        }

        $stored_api_key = Metasync::get_plugin_auth_token();

        if (empty($stored_api_key)) {
            return new WP_Error(
                'rest_forbidden',
                'No API key configured in MetaSync settings.',
                ['status' => 401]
            );
        }

        if (!hash_equals($stored_api_key, $api_key)) {
            return new WP_Error(
                'rest_forbidden',
                'Invalid API key.',
                ['status' => 401]
            );
        }

        return true;
    }

    /**
     * Validate setting key exists
     *
     * @param string $key
     * @return bool
     */
    public function validate_setting_key($key) {
        return array_key_exists($key, self::$default_settings);
    }

    /**
     * Parse a persistence-flag value into a strict boolean.
     *
     * Both REST routes and the MCP update tool share this parser so every
     * surface agrees on which value forms mean true and which mean false.
     * rest_sanitize_boolean() maps every string except 'false' and '0' to
     * true, so a caller asking to disable a flag with "no" or "off" would
     * silently enable it. Anything this parser does not recognize returns
     * null so callers can reject the request instead of guessing a boolean.
     *
     * @param mixed $value Raw value from a request or tool call.
     * @return bool|null Strict boolean, or null when the value is unrecognized.
     */
    public static function parse_bool($value) {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return ($value == 0 || $value == 1) ? (bool) $value : null;
        }
        if (!is_string($value)) {
            return null;
        }
        $value = strtolower(trim($value));
        if (in_array($value, ['true', '1', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($value, ['false', '0', 'no', 'off', ''], true)) {
            return false;
        }
        return null;
    }

    /**
     * REST validate callback for persistence-flag values.
     *
     * Declaring an explicit validate_callback replaces WordPress' own
     * boolean schema check, which would reject the accepted string forms
     * ("yes"/"no", "on"/"off") with a 400 before the shared parser could
     * read them. Unrecognized values fail validation here so the stored
     * setting is never changed by a request the parser cannot interpret.
     *
     * @param mixed $value Raw parameter value.
     * @return true|WP_Error
     */
    public static function validate_bool_value($value) {
        if (self::parse_bool($value) === null) {
            return new WP_Error(
                'rest_invalid_param',
                sprintf(
                    'Invalid boolean value %s. Use true/false, 1/0, yes/no, or on/off.',
                    is_scalar($value) ? var_export($value, true) : gettype($value)
                ),
                ['status' => 400]
            );
        }
        return true;
    }

    /**
     * Handle GET request - Retrieve all persistence settings
     * 
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function handle_get_settings($request) {
        $settings = self::get_settings();
        
        return rest_ensure_response([
            'success' => true,
            'data' => $settings,
            'message' => 'Persistence settings retrieved successfully',
        ]);
    }

    /**
     * Handle POST request - Update persistence settings
     * 
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function handle_update_settings($request) {
        $params = $request->get_json_params();
        
        if (empty($params)) {
            $params = $request->get_body_params();
        }

        if (empty($params)) {
            return rest_ensure_response([
                'success' => false,
                'message' => 'No settings provided',
            ]);
        }

        # Get current settings
        $current_settings = self::get_settings();
        $updated_keys = [];

        # Update only provided settings
        foreach ($params as $key => $value) {
            # Skip non-setting keys (like apikey)
            if (!array_key_exists($key, self::$default_settings)) {
                continue;
            }

            # Convert through the shared strict parser. Values that sanitization
            # already converted arrive as booleans. Reject unrecognized values
            # here as well as in the route validator so direct/internal handler
            # calls cannot report success while silently skipping a typo.
            $bool_value = self::parse_bool($value);

            if ($bool_value === null) {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => sprintf(
                        'Invalid boolean value for setting "%s". Use true/false, 1/0, yes/no, or on/off.',
                        $key
                    ),
                ], 400);
            }

            $current_settings[$key] = $bool_value;
            $updated_keys[] = $key;
        }

        # Save updated settings
        $saved = update_option(self::OPTION_NAME, $current_settings);

        # update_option returns false when value is unchanged (not an error) or on DB failure.
        # Verify by reading back:
        $verified = get_option(self::OPTION_NAME, []);
        $success = empty(array_diff_key($current_settings, $verified));

        return rest_ensure_response([
            'success' => $success,
            'data' => $current_settings,
            'updated_keys' => $updated_keys,
            'message' => $success
                ? sprintf('Updated %d persistence setting(s)', count($updated_keys))
                : 'Settings may not have been saved. Please try again.',
        ]);
    }

    /**
     * Handle GET request for single setting
     * 
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function handle_get_single_setting($request) {
        $key = $request->get_param('setting_key');
        $settings = self::get_settings();

        if (!isset($settings[$key])) {
            return new WP_REST_Response([
                'success' => false,
                'message' => sprintf('Unknown setting key: %s', $key),
            ], 404);
        }

        return rest_ensure_response([
            'success' => true,
            'data' => [
                'key' => $key,
                'value' => $settings[$key],
            ],
        ]);
    }

    /**
     * Handle PUT request for single setting
     * 
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function handle_update_single_setting($request) {
        $key = $request->get_param('setting_key');
        $value = $request->get_param('value');

        # Get body params if not in URL params
        if ($value === null) {
            $body = $request->get_json_params();
            $value = $body['value'] ?? null;
        }

        if ($value === null) {
            return new WP_REST_Response([
                'success' => false,
                'message' => 'Value is required',
            ], 400);
        }

        # Convert through the shared strict parser. Values that sanitize
        # already converted arrive as booleans; an unrecognized value is
        # rejected with a 400 so the stored setting is left unchanged
        # instead of being coerced to the opposite of what was asked.
        $bool_value = self::parse_bool($value);

        if ($bool_value === null) {
            return new WP_REST_Response([
                'success' => false,
                'message' => sprintf(
                    'Invalid boolean value for setting "%s". Use true/false, 1/0, yes/no, or on/off.',
                    $key
                ),
            ], 400);
        }

        # Update the specific setting
        $settings = self::get_settings();
        $settings[$key] = $bool_value;
        update_option(self::OPTION_NAME, $settings);

        return rest_ensure_response([
            'success' => true,
            'data' => [
                'key' => $key,
                'value' => $bool_value,
            ],
            'message' => sprintf('Setting "%s" updated to %s', $key, $bool_value ? 'true' : 'false'),
        ]);
    }

    /**
     * Get all persistence settings
     * 
     * @return array
     */
    public static function get_settings() {
        $saved_settings = get_option(self::OPTION_NAME, []);
        
        # Merge with defaults to ensure all keys exist
        return array_merge(self::$default_settings, $saved_settings);
    }

    /**
     * Get a specific persistence setting
     * 
     * @param string $key
     * @return bool
     */
    public static function get_setting($key) {
        $settings = self::get_settings();
        return $settings[$key] ?? false;
    }

    /**
     * Check if a specific data type should be persisted
     * 
     * @param string $key
     * @return bool
     */
    public static function should_persist($key) {
        return self::get_setting($key) === true;
    }

    /**
     * Set a specific persistence setting
     * 
     * @param string $key
     * @param bool $value
     * @return bool
     */
    public static function set_setting($key, $value) {
        if (!array_key_exists($key, self::$default_settings)) {
            return false;
        }

        $settings = self::get_settings();
        $settings[$key] = (bool) $value;
        
        return update_option(self::OPTION_NAME, $settings);
    }

    /**
     * Reset all settings to defaults
     * 
     * @return bool
     */
    public static function reset_settings() {
        return update_option(self::OPTION_NAME, self::$default_settings);
    }

    /**
     * Get available setting keys
     * 
     * @return array
     */

    /**
     * Delete all persistence settings (used on plugin uninstall)
     * 
     * @return bool
     */
}




