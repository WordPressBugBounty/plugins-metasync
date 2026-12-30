<?php
/**
 * MCP Tool Base Class
 *
 * Abstract base class for all MCP tools. Provides structure for
 * tool registration, schema validation, and execution.
 *
 * @package    MetaSync
 * @subpackage MCP_Server
 */

if (!defined('ABSPATH')) {
    exit;
}

abstract class MCP_Tool_Base {

    /**
     * Get tool name
     *
     * Must be unique across all tools
     *
     * @return string
     */
    abstract public function get_name();

    /**
     * Get tool description
     *
     * @return string
     */
    abstract public function get_description();

    /**
     * Get input schema
     *
     * JSON Schema format describing expected parameters
     *
     * @return array
     */
    abstract public function get_input_schema();

    /**
     * Execute the tool
     *
     * @param array $params Input parameters
     * @return array Result data
     * @throws InvalidArgumentException If parameters are invalid
     * @throws Exception If execution fails
     */
    abstract public function execute($params);

    /**
     * Get full tool definition (for tools/list)
     *
     * @return array
     */
    public function get_definition() {
        $definition = [
            'name' => $this->get_name(),
            'description' => $this->get_description(),
            'inputSchema' => $this->get_input_schema()
        ];

        if (!class_exists('Metasync_MCP_Tool_Access')) {
            require_once dirname(__DIR__) . '/includes/class-metasync-mcp-tool-access.php';
        }
        $definition['annotations'] = Metasync_MCP_Tool_Access::get_tool_annotations($definition['name']);

        return $definition;
    }

    /**
     * Validate parameters against schema
     *
     * Supports top-level 'required', top-level 'anyOf' (each branch may list
     * 'required' fields; at least one branch must be satisfied; a malformed
     * branch is unsatisfiable, never vacuously true), per-property 'type',
     * 'enum', integer 'minimum'/'maximum' and string 'minLength' (measured
     * after trimming whitespace, applied whenever the value is a string).
     * anyOf/oneOf nested inside 'properties' or 'items' is intentionally not
     * interpreted.
     *
     * @param array $params Parameters to validate
     * @return bool
     * @throws InvalidArgumentException If validation fails
     */
    protected function validate_params($params) {
        $schema = $this->get_input_schema();

        // Check required fields
        if (isset($schema['required'])) {
            foreach ($schema['required'] as $required_field) {
                if (!isset($params[$required_field])) {
                    throw new InvalidArgumentException("Missing required parameter: {$required_field}"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON-RPC error payload, JSON-encoded on output, never rendered as HTML; escaping here would corrupt message bytes
                }
            }
        }

        // Check top-level anyOf: at least one branch's required fields must all be present
        if (!empty($schema['anyOf']) && is_array($schema['anyOf'])) {
            $any_satisfied = false;
            $any_fields = [];

            foreach ($schema['anyOf'] as $branch) {
                // A malformed branch (not an array, or without a non-empty
                // array 'required' list) is unsatisfiable, never vacuously
                // true: schemas are developer-authored, so a typo must fail
                // closed here instead of silently disabling the requirement.
                if (!is_array($branch) || !isset($branch['required']) || !is_array($branch['required']) || $branch['required'] === []) {
                    continue;
                }
                $branch_required = $branch['required'];

                $branch_ok = true;
                foreach ($branch_required as $branch_field) {
                    $any_fields[] = $branch_field;
                    if (!isset($params[$branch_field])) {
                        $branch_ok = false;
                    }
                }

                if ($branch_ok) {
                    $any_satisfied = true;
                }
            }

            if (!$any_satisfied) {
                $fields = implode(', ', array_values(array_unique($any_fields)));
                $message = ($fields !== '')
                    ? "Missing required parameter: at least one of [{$fields}] must be provided"
                    : 'Invalid tool schema: anyOf declares no usable required branch';
                throw new InvalidArgumentException($message); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON-RPC error payload, JSON-encoded on output, never rendered as HTML; escaping here would corrupt message bytes
            }
        }

        // Validate types
        if (isset($schema['properties'])) {
            foreach ($schema['properties'] as $field => $field_schema) {
                if (!isset($params[$field])) {
                    continue;
                }

                $value = $params[$field];
                $expected_type = isset($field_schema['type']) ? $field_schema['type'] : null;

                if ($expected_type && !$this->validate_type($value, $expected_type)) {
                    throw new InvalidArgumentException("Invalid type for parameter '{$field}': expected {$expected_type}"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON-RPC error payload, JSON-encoded on output, never rendered as HTML; escaping here would corrupt message bytes
                }

                // Validate minLength whenever the value is a string, even if
                // the property declares no exact 'string' type, so the server
                // never advertises a constraint it silently does not enforce.
                if (is_string($value) && isset($field_schema['minLength']) && strlen(trim($value)) < $field_schema['minLength']) {
                    throw new InvalidArgumentException("Parameter '{$field}' must be at least {$field_schema['minLength']} character(s)"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON-RPC error payload, JSON-encoded on output, never rendered as HTML; escaping here would corrupt message bytes
                }

                // Validate enum
                if (isset($field_schema['enum']) && !in_array($value, $field_schema['enum'], true)) {
                    $allowed = implode(', ', $field_schema['enum']);
                    throw new InvalidArgumentException("Invalid value for parameter '{$field}': must be one of [{$allowed}]"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON-RPC error payload, JSON-encoded on output, never rendered as HTML; escaping here would corrupt message bytes
                }

                // Validate min/max for integers
                if ($expected_type === 'integer') {
                    if (isset($field_schema['minimum']) && $value < $field_schema['minimum']) {
                        throw new InvalidArgumentException("Parameter '{$field}' must be >= {$field_schema['minimum']}"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON-RPC error payload, JSON-encoded on output, never rendered as HTML; escaping here would corrupt message bytes
                    }
                    if (isset($field_schema['maximum']) && $value > $field_schema['maximum']) {
                        throw new InvalidArgumentException("Parameter '{$field}' must be <= {$field_schema['maximum']}"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON-RPC error payload, JSON-encoded on output, never rendered as HTML; escaping here would corrupt message bytes
                    }
                }
            }
        }

        return true;
    }

    /**
     * Validate value type
     *
     * @param mixed  $value Value to validate
     * @param string $type  Expected type
     * @return bool
     */
    private function validate_type($value, $type) {
        switch ($type) {
            case 'string':
                return is_string($value);
            case 'integer':
                return is_int($value);
            case 'number':
                return is_numeric($value);
            case 'boolean':
                return is_bool($value);
            case 'array':
                return is_array($value);
            case 'object':
                return is_array($value) || is_object($value);
            default:
                return true;
        }
    }

    /**
     * Sanitize string parameter
     *
     * @param string $value Value to sanitize
     * @return string
     */
    protected function sanitize_string($value) {
        return sanitize_text_field($value);
    }

    /**
     * Sanitize integer parameter
     *
     * @param mixed $value Value to sanitize
     * @return int
     */
    protected function sanitize_integer($value) {
        return intval($value);
    }

    /**
     * Sanitize URL parameter
     *
     * @param string $value Value to sanitize
     * @return string
     */
    protected function sanitize_url($value) {
        return esc_url_raw($value);
    }

    /**
     * Sanitize textarea/content parameter
     *
     * @param string $value Value to sanitize
     * @return string
     */
    protected function sanitize_textarea($value) {
        return sanitize_textarea_field($value);
    }

    /**
     * Check if user has required capability
     *
     * @param string $capability Required capability (default: manage_options)
     * @return bool
     * @throws Exception If user lacks capability
     */
    protected function require_capability($capability = 'manage_options') {
        // Skip capability check if authenticated via API key
        if (defined('METASYNC_MCP_API_KEY_AUTH') && METASYNC_MCP_API_KEY_AUTH) {
            return true;
        }

        // For WordPress user sessions, check actual capabilities
        if (!current_user_can($capability)) {
            throw new Exception('Insufficient permissions');
        }
        return true;
    }

    /**
     * Check if user can edit a specific post
     *
     * Accounts for API key authentication where there is no WordPress user.
     * Should be used instead of direct current_user_can('edit_post', $post_id) calls.
     *
     * @param int $post_id Post ID to check
     * @return bool
     * @throws Exception If user lacks permission
     */
    protected function check_post_permission($post_id) {
        // Skip check if authenticated via API key (already verified at REST API level)
        if (defined('METASYNC_MCP_API_KEY_AUTH') && METASYNC_MCP_API_KEY_AUTH) {
            return true;
        }

        // For WordPress user sessions, check post-level permission
        if (!current_user_can('edit_post', $post_id)) {
            throw new Exception('You do not have permission to edit this post');
        }
        return true;
    }

    /**
     * Check if the current actor has plugin access
     *
     * API-key-aware gate. Under API-key auth there is no WordPress user, so
     * Metasync::current_user_has_plugin_access() would return false; in that
     * case access has already been verified at the REST API level.
     *
     * @return bool
     * @throws Exception If the user lacks plugin access
     */
    protected function require_plugin_access() {
        // Skip check if authenticated via API key (already verified at REST API level)
        if (defined('METASYNC_MCP_API_KEY_AUTH') && METASYNC_MCP_API_KEY_AUTH) {
            return true;
        }

        // For WordPress user sessions, check plugin access
        if (!Metasync::current_user_has_plugin_access()) {
            throw new Exception('Insufficient permissions');
        }
        return true;
    }

    /**
     * Verify a post exists by ID
     *
     * @param int $post_id Post ID to verify
     * @return WP_Post The post object
     * @throws Exception If post not found
     */
    protected function verify_post_exists($post_id) {
        $post = get_post(absint($post_id));
        if (!$post) {
            throw new Exception(sprintf("Post not found: %d", absint($post_id)));
        }
        return $post;
    }

    /**
     * Format success result
     *
     * @param mixed  $data    Result data
     * @param string $message Optional message
     * @return array
     */
    protected function success($data, $message = null) {
        $result = [
            'success' => true,
            'data' => $data
        ];

        if ($message) {
            $result['message'] = $message;
        }

        return $result;
    }

    /**
     * Format error result
     *
     * @param string $message Error message
     * @param string $code    Optional error code
     * @return array
     * @throws Exception
     */
    protected function error($message, $code = 'error') {
        throw new Exception($message); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON-RPC error payload, JSON-encoded on output, never rendered as HTML; escaping here would corrupt message bytes
    }
}
