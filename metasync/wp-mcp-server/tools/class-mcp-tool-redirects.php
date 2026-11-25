<?php
/**
 * MCP Tool: Redirect Management
 *
 * Provides tools for managing WordPress redirects.
 *
 * @package    MetaSync
 * @subpackage MCP_Server/Tools
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Create Redirect Tool
 */
class MCP_Tool_Create_Redirect extends MCP_Tool_Base {

    public function get_name() {
        return 'wordpress_create_redirect';
    }

    public function get_description() {
        return 'Create a 301 or 302 redirect from one URL to another';
    }

    public function get_input_schema() {
        return [
            'type' => 'object',
            'properties' => [
                'source' => [
                    'type' => 'string',
                    'description' => 'Source URL path (e.g., /old-page or https://example.com/old-page)'
                ],
                'destination' => [
                    'type' => 'string',
                    'description' => 'Destination URL (full URL or path)'
                ],
                'type' => [
                    'type' => 'integer',
                    'description' => 'Redirect HTTP code',
                    'enum' => [301, 302],
                    'default' => 301
                ],
                'description' => [
                    'type' => 'string',
                    'description' => 'Optional description of the redirect',
                    'default' => ''
                ]
            ],
            'required' => ['source', 'destination']
        ];
    }

    public function execute($params) {
        $this->validate_params($params);
        $this->require_capability('manage_options');

        // Load database class
        require_once plugin_dir_path(dirname(dirname(__FILE__))) . 'redirections/class-metasync-redirection-database.php';
        require_once plugin_dir_path(dirname(dirname(__FILE__))) . 'redirections/class-metasync-redirection-validator.php';
        $db = new Metasync_Redirection_Database();

        $source = $this->sanitize_url($params['source']);
        $destination = $this->sanitize_url($params['destination']);
        $http_code = isset($params['type']) ? $this->sanitize_integer($params['type']) : 301;
        $description = isset($params['description']) ? $this->sanitize_textarea($params['description']) : '';

        if (!empty($destination) && !Metasync_Redirection_Validator::is_safe_destination_syntax($destination)) {
            // Backslashes and protocol-relative hosts bypass host validation in
            // browsers while looking internal to wp_validate_redirect.
            return [
                'error' => 'invalid_destination_syntax',
                'message' => 'Destination URL contains invalid characters (backslashes or protocol-relative hosts are not accepted).',
            ];
        }
        if (!get_option('metasync_allow_external_redirects', 0) && !empty($destination) && !Metasync_Redirection_Validator::is_internal_destination($destination)) {
            return [
                'error' => 'external_destination',
                'message' => 'Destination URL must be on this site. Enable "Allow External Redirects" in plugin settings to permit off-site redirects.',
            ];
        }

        // Parse source to get path
        $source_path = wp_parse_url($source, PHP_URL_PATH) ?: $source;

        // Loop detection — refuse to create a redirect whose chain resolves back to the source
        require_once plugin_dir_path(dirname(dirname(__FILE__))) . 'redirections/class-metasync-redirection.php';
        $db_ref = $db;
        $redirection_helper = new Metasync_Redirection($db_ref);
        $loop_chain = [];
        // The stored rule is exact-match (see pattern_type below), so the loop
        // check evaluates that pattern.
        if ($redirection_helper->would_create_loop($source_path, $destination, $loop_chain, null, 'exact')) {
            return [
                'error' => 'loop_detected',
                // The walk probes placeholders with a sentinel segment; show
                // the placeholder the caller actually sent.
                'chain' => str_replace('metasync-loop-probe', '*', $loop_chain),
            ];
        }

        // Create redirect
        $result = $db->add([
            'sources_from' => [$source_path],
            'url_redirect_to' => $destination,
            'http_code' => $http_code,
            'description' => $description,
            'status' => 'active',
            'pattern_type' => 'exact'
        ]);

        if ($result === false) {
            throw new Exception('Failed to create redirect');
        }

        // Non-blocking destination reachability check — surface a warning, never block creation.
        $dest_warning = $redirection_helper->destination_resolves_warning($destination, $http_code);

        $response_data = [
            'redirect_id' => $result,
            'source' => $source_path,
            'destination' => $destination,
            'type' => $http_code,
            'status' => 'active'
        ];
        if ($dest_warning !== null) {
            $response_data['warning'] = $dest_warning;
        }

        return $this->success($response_data, 'Redirect created successfully');
    }
}

/**
 * List Redirects Tool
 */
class MCP_Tool_List_Redirects extends MCP_Tool_Base {

    public function get_name() {
        return 'wordpress_list_redirects';
    }

    public function get_description() {
        return 'List all redirects with optional status filter';
    }

    public function get_input_schema() {
        return [
            'type' => 'object',
            'properties' => [
                'status' => [
                    'type' => 'string',
                    'description' => 'Filter by status',
                    'enum' => ['active', 'inactive', 'all'],
                    'default' => 'active'
                ],
                'limit' => [
                    'type' => 'integer',
                    'description' => 'Maximum number of results',
                    'default' => 50,
                    'minimum' => 1,
                    'maximum' => 200
                ]
            ],
            'required' => []
        ];
    }

    public function execute($params) {
        $this->validate_params($params);
        $this->require_capability('manage_options');

        require_once plugin_dir_path(dirname(dirname(__FILE__))) . 'redirections/class-metasync-redirection-database.php';
        $db = new Metasync_Redirection_Database();

        $status = isset($params['status']) ? $params['status'] : 'active';

        // Get redirects
        if ($status === 'active') {
            $redirects = $db->getAllActiveRecords();
        } else {
            $redirects = $db->getAllRecords();
        }

        // Filter by status if needed
        if ($status !== 'all' && $status !== 'active') {
            $redirects = array_filter($redirects, function($r) use ($status) {
                return $r->status === $status;
            });
        }

        // Limit results
        $limit = isset($params['limit']) ? $this->sanitize_integer($params['limit']) : 50;
        $redirects = array_slice($redirects, 0, $limit);

        // Format results (sources_from may be JSON or legacy serialized in DB)
        $result = array_map(function($redirect) {
            $sources_raw = $redirect->sources_from;
            $source = null;
            if ( ! empty( $sources_raw ) ) {
                // Try JSON first; fall back to unserialize for legacy DB records
                $sources = json_decode( $sources_raw, true );
                if ( $sources === null && $sources_raw !== 'null' ) {
                    $sources = unserialize( $sources_raw, ['allowed_classes' => false] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
                }
                if ( is_array( $sources ) && ! empty( $sources ) ) {
                    $keys = array_keys( $sources );
                    $source = is_int( $keys[0] ) ? $sources[ $keys[0] ] : $keys[0];
                }
            }
            return [
                'id' => $redirect->id,
                'source' => $source,
                'destination' => $redirect->url_redirect_to,
                'type' => $redirect->http_code,
                'hits' => $redirect->hits_count,
                'status' => $redirect->status,
                'pattern_type' => $redirect->pattern_type ?? 'exact',
                'description' => $redirect->description ?? '',
                'created_at' => $redirect->created_at ?? null
            ];
        }, $redirects);

        return $this->success([
            'redirects' => $result,
            'total' => count($result)
        ]);
    }
}

/**
 * Delete Redirect Tool
 */
class MCP_Tool_Delete_Redirect extends MCP_Tool_Base {

    public function get_name() {
        return 'wordpress_delete_redirect';
    }

    public function get_description() {
        return 'Delete a redirect by ID';
    }

    public function get_input_schema() {
        return [
            'type' => 'object',
            'properties' => [
                'redirect_id' => [
                    'type' => 'integer',
                    'description' => 'Redirect ID to delete',
                    'minimum' => 1
                ]
            ],
            'required' => ['redirect_id']
        ];
    }

    public function execute($params) {
        $this->validate_params($params);
        $this->require_capability('manage_options');

        require_once plugin_dir_path(dirname(dirname(__FILE__))) . 'redirections/class-metasync-redirection-database.php';
        $db = new Metasync_Redirection_Database();

        $redirect_id = $this->sanitize_integer($params['redirect_id']);

        // Verify redirect exists
        $redirect = $db->find($redirect_id);
        if (!$redirect) {
            throw new Exception(sprintf("Redirect not found: %d", absint($redirect_id)));
        }

        // Delete redirect
        $result = $db->delete([$redirect_id]);

        if ($result === false) {
            throw new Exception('Failed to delete redirect');
        }

        return $this->success([
            'redirect_id' => $redirect_id,
            'deleted' => true
        ], 'Redirect deleted successfully');
    }
}

/**
 * Update Redirect Tool
 */
class MCP_Tool_Update_Redirect extends MCP_Tool_Base {

    public function get_name() {
        return 'wordpress_update_redirect';
    }

    public function get_description() {
        return 'Update an existing redirect';
    }

    public function get_input_schema() {
        return [
            'type' => 'object',
            'properties' => [
                'redirect_id' => [
                    'type' => 'integer',
                    'description' => 'Redirect ID to update',
                    'minimum' => 1
                ],
                'destination' => [
                    'type' => 'string',
                    'description' => 'New destination URL (optional)'
                ],
                'type' => [
                    'type' => 'integer',
                    'description' => 'New redirect HTTP code (optional)',
                    'enum' => [301, 302]
                ],
                'status' => [
                    'type' => 'string',
                    'description' => 'New status (optional)',
                    'enum' => ['active', 'inactive']
                ]
            ],
            'required' => ['redirect_id']
        ];
    }

    public function execute($params) {
        $this->validate_params($params);
        $this->require_capability('manage_options');

        require_once plugin_dir_path(dirname(dirname(__FILE__))) . 'redirections/class-metasync-redirection-database.php';
        $db = new Metasync_Redirection_Database();

        $redirect_id = $this->sanitize_integer($params['redirect_id']);

        // Verify redirect exists
        $redirect = $db->find($redirect_id);
        if (!$redirect) {
            throw new Exception(sprintf("Redirect not found: %d", absint($redirect_id)));
        }

        // Build update args
        if (!class_exists('Metasync_Redirection_Validator')) {
            require_once plugin_dir_path(dirname(dirname(__FILE__))) . 'redirections/class-metasync-redirection-validator.php';
        }
        $update_args = ['updated_at' => current_time('mysql')];
        // Declared up front so the later loop-guard and reachability blocks —
        // which run under the same isset() condition — have a defined value.
        $destination = '';

        if (isset($params['destination'])) {
            $destination = $this->sanitize_url($params['destination']);
            if (!empty($destination) && !Metasync_Redirection_Validator::is_safe_destination_syntax($destination)) {
                return [
                    'error' => 'invalid_destination_syntax',
                    'message' => 'Destination URL contains invalid characters (backslashes or protocol-relative hosts are not accepted).',
                ];
            }
            if (!get_option('metasync_allow_external_redirects', 0) && !empty($destination) && !Metasync_Redirection_Validator::is_internal_destination($destination)) {
                return [
                    'error' => 'external_destination',
                    'message' => 'Destination URL must be on this site. Enable "Allow External Redirects" in plugin settings to permit off-site redirects.',
                ];
            }
            $update_args['url_redirect_to'] = $destination;
        }

        if (isset($params['type'])) {
            $update_args['http_code'] = $this->sanitize_integer($params['type']);
        }

        if (isset($params['status'])) {
            $update_args['status'] = $this->sanitize_string($params['status']);
        }

        // Loop guard, mirroring the create tool: updating A→B while B→A
        // already exists wires up an instant ping-pong. 410/451 send no
        // Location header, so they are exempt.
        if (isset($params['destination'])) {
            $effective_code = isset($update_args['http_code']) ? (int) $update_args['http_code'] : (int) $redirect->http_code;
            if (!in_array($effective_code, [410, 451], true)) {
                require_once plugin_dir_path(dirname(dirname(__FILE__))) . 'redirections/class-metasync-redirection.php';
                $db_ref = $db;
                $redirection_helper = new Metasync_Redirection($db_ref);
                $stored_sources = json_decode((string) $redirect->sources_from, true);
                if ($stored_sources === null && (string) $redirect->sources_from !== 'null') {
                    $stored_sources = unserialize($redirect->sources_from, ['allowed_classes' => false]); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
                }
                if (is_array($stored_sources)) {
                    // Row-level fallback the same way the matcher resolves it.
                    $row_pattern_type = isset($redirect->pattern_type) && $redirect->pattern_type
                        ? $redirect->pattern_type
                        : 'exact';
                    foreach ($stored_sources as $stored_key => $stored_value) {
                        $source = is_int($stored_key) ? (string) $stored_value : (string) $stored_key;
                        // Per-source type wins when it is a valid match type
                        // (the sources_from map stores type strings); numeric
                        // legacy rows fall back to the row-level type.
                        $per_source_type = is_string($stored_value) && in_array($stored_value, ['exact', 'contain', 'start', 'end', 'wildcard', 'regex'], true)
                            ? $stored_value
                            : $row_pattern_type;
                        $loop_chain = [];
                        if ($redirection_helper->would_create_loop($source, $destination, $loop_chain, null, $per_source_type, isset($redirect->regex_pattern) ? $redirect->regex_pattern : null)) {
                            return [
                                'error' => 'loop_detected',
                                // The walk probes placeholders with a sentinel segment; show
                                // the placeholder the caller actually sent.
                                'chain' => str_replace('metasync-loop-probe', '*', $loop_chain),
                            ];
                        }
                    }
                }
            }
        }

        // Update redirect
        $result = $db->update($update_args, $redirect_id);

        if ($result === false) {
            throw new Exception('Failed to update redirect');
        }

        // Non-blocking destination reachability check — surface a warning, never block the update.
        $dest_warning = null;
        if (isset($params['destination'])) {
            require_once plugin_dir_path(dirname(dirname(__FILE__))) . 'redirections/class-metasync-redirection.php';
            $db_ref = $db;
            $effective_code = isset($update_args['http_code']) ? (int) $update_args['http_code'] : (int) $redirect->http_code;
            $effective_pattern = isset($redirect->pattern_type) ? $redirect->pattern_type : 'exact';
            $dest_warning = (new Metasync_Redirection($db_ref))->destination_resolves_warning($destination, $effective_code, $effective_pattern);
        }

        // Get updated redirect (sources_from may be JSON or legacy serialized in DB)
        $updated = $db->find($redirect_id);
        $source = null;
        if ( ! empty( $updated->sources_from ) ) {
            // Try JSON first; fall back to unserialize for legacy DB records
            $sources = json_decode( $updated->sources_from, true );
            if ( $sources === null && $updated->sources_from !== 'null' ) {
                $sources = unserialize( $updated->sources_from, ['allowed_classes' => false] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
            }
            if ( is_array( $sources ) && ! empty( $sources ) ) {
                $keys = array_keys( $sources );
                $source = is_int( $keys[0] ) ? $sources[ $keys[0] ] : $keys[0];
            }
        }

        $success_data = [
            'redirect_id' => $redirect_id,
            'source' => $source,
            'destination' => $updated->url_redirect_to,
            'type' => $updated->http_code,
            'status' => $updated->status
        ];
        if ($dest_warning !== null) {
            $success_data['warning'] = $dest_warning;
        }

        return $this->success($success_data, 'Redirect updated successfully');
    }
}
