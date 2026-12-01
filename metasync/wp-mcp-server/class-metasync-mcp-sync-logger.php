<?php
/**
 * MCP Sync Logger
 *
 * Logs all write operations performed via MCP tools into the metasync_sync_history
 * table so they are visible in the Sync Log admin page.  Before-state is captured
 * and stored in meta_data JSON to enable rollback.
 *
 * @package    MetaSync
 * @subpackage MCP_Server
 */

if (!defined('ABSPATH')) {
    exit;
}

class Metasync_MCP_Sync_Logger {

    /**
     * Post meta key holding a post's schema markup configuration.
     *
     * Shared with the schema MCP tools (class-mcp-tool-schema-markup.php) so
     * the before-state capture and the rollback below can never drift from
     * the key the tools actually read and write.
     */
    const SCHEMA_MARKUP_META_KEY = 'metasync_schema_markup';

    /**
     * Request param => term meta key map for wordpress_update_term_meta.
     *
     * Mirrors the writes in class-mcp-tool-taxonomy-meta.php so the captured
     * before-state covers exactly the meta rows the tool may change.
     *
     * @var array<string, string>
     */
    private const TERM_META_KEY_MAP = [
        'meta_title'          => '_metasync_metatitle',
        'meta_description'    => '_metasync_metadesc',
        'focus_keyword'       => '_metasync_focus_keyword',
        'robots_index'        => '_metasync_robots_index',
        'canonical_url'       => '_metasync_canonical_url',
        'og_enabled'          => '_metasync_og_enabled',
        'og_title'            => '_metasync_og_title',
        'og_description'      => '_metasync_og_description',
        'og_image'            => '_metasync_og_image',
        'twitter_card'        => '_metasync_twitter_card',
        'twitter_title'       => '_metasync_twitter_title',
        'twitter_description' => '_metasync_twitter_description',
        'twitter_image'       => '_metasync_twitter_image',
    ];

    /**
     * Determine whether a tool execution is a write operation.
     *
     * The authoritative source is the MCP tool access classification: every
     * tool not classified read-only is a write, including unlisted and
     * third-party tools. Deriving this from name prefixes silently drifted
     * from the access map and left writable tools (bulk operations, cache
     * purges, sitemap regeneration, instant indexing, schema removal, OTTO
     * optimization, custom-page import, ...) unlogged.
     *
     * @param string $tool_name
     * @return bool
     */
    public static function is_write_tool($tool_name) {
        if (!class_exists('Metasync_MCP_Tool_Access')) {
            require_once __DIR__ . '/../includes/class-metasync-mcp-tool-access.php';
        }

        return !Metasync_MCP_Tool_Access::is_read_only_tool($tool_name);
    }

    /**
     * Source label for the sync history row.
     *
     * Client-key requests are attributed to the key that made them
     * ("MCP · <key name>") so the Sync Log shows which agent acted.
     *
     * @return string At most 50 characters (the source column width).
     */
    private static function current_source() {
        $identity = null;
        if (isset($GLOBALS['metasync_mcp_server']) && method_exists($GLOBALS['metasync_mcp_server'], 'get_authenticated_identity')) {
            $identity = $GLOBALS['metasync_mcp_server']->get_authenticated_identity();
        }

        if (is_array($identity) && isset($identity['type']) && $identity['type'] === 'mcp_key' && !empty($identity['key_name'])) {
            return substr('MCP · ' . $identity['key_name'], 0, 50);
        }

        return 'MCP Client';
    }

    /**
     * Auth attribution for meta_data, when the request used a client key.
     *
     * @return array|null
     */
    private static function current_auth_meta() {
        $identity = null;
        if (isset($GLOBALS['metasync_mcp_server']) && method_exists($GLOBALS['metasync_mcp_server'], 'get_authenticated_identity')) {
            $identity = $GLOBALS['metasync_mcp_server']->get_authenticated_identity();
        }

        if (!is_array($identity) || !isset($identity['type']) || $identity['type'] !== 'mcp_key') {
            return null;
        }

        return [
            'key_id'   => isset($identity['key_id']) ? (int) $identity['key_id'] : 0,
            'key_name' => isset($identity['key_name']) ? $identity['key_name'] : '',
        ];
    }

    /**
     * Temporarily holds before-state keyed by tool name while the tool executes.
     * @var array
     */
    private $before_states = [];

    /**
     * Constructor — wire up action hooks.
     */
    public function __construct() {
        add_action('metasync_mcp_tool_before_execute', [ $this, 'capture_before_state' ], 10, 2);
        add_action('metasync_mcp_tool_executed',       [ $this, 'log_tool_execution'  ], 10, 4);
    }

    /**
     * Capture before-state immediately before the tool executes.
     * Fires on metasync_mcp_tool_before_execute.
     *
     * @param string $tool_name
     * @param array  $params
     */
    public function capture_before_state($tool_name, $params) {
        if (!self::is_write_tool($tool_name)) {
            return;
        }
        $this->before_states[$tool_name] = $this->fetch_before_state($tool_name, $params);
    }

    /**
     * Log the tool execution after it completes.
     * Fires on metasync_mcp_tool_executed.
     *
     * @param string $tool_name
     * @param array  $params
     * @param mixed  $result
     * @param float  $execution_time
     */
    public function log_tool_execution($tool_name, $params, $result, $execution_time) {
        if (!self::is_write_tool($tool_name)) {
            return;
        }

        // Only log successful operations.
        if (is_array($result) && isset($result['success']) && $result['success'] === false) {
            return;
        }

        try {
            $before_state = isset($this->before_states[$tool_name])
                ? $this->before_states[$tool_name]
                : null;

            // Free memory immediately.
            unset($this->before_states[$tool_name]);

            $sync_db = new Metasync_Sync_History_Database();

            $post_id = isset($params['post_id']) ? intval($params['post_id']) : null;
            $url     = $post_id ? get_permalink($post_id) : null;

            $meta = [
                'tool'   => $tool_name,
                'params' => self::redact_sensitive_params($params),
                'before' => $before_state,
            ];
            $auth = self::current_auth_meta();
            if ($auth !== null) {
                $meta['auth'] = $auth;
            }

            $sync_db->add([
                'title'        => $this->build_log_title($tool_name, $params, $before_state),
                'source'       => self::current_source(),
                'status'       => 'published',
                'content_type' => $tool_name,
                'url'          => $url ?: '',
                'meta_data'    => wp_json_encode($meta),
                'created_at'   => current_time('mysql'),
            ]);
        } catch (Exception $e) {
            // Never break MCP execution because of logging.
            error_log('MetaSync MCP Sync Logger error: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
        }
    }

    /**
     * Fetch the current (before) state for a write tool based on its params.
     *
     * @param string $tool_name
     * @param array  $params
     * @return array|null
     */
    private function fetch_before_state($tool_name, $params) {
        // Post meta (single key update)
        if ($tool_name === 'wordpress_update_post_meta') {
            $post_id  = isset($params['post_id'])  ? intval($params['post_id'])  : 0;
            $meta_key = isset($params['meta_key']) ? sanitize_text_field($params['meta_key']) : '';
            if ($post_id && $meta_key) {
                return [
                    'post_id'    => $post_id,
                    'meta_key'   => $meta_key,
                    'meta_value' => get_post_meta($post_id, $meta_key, true),
                ];
            }
        }

        // Schema markup (wordpress_set_schema_content writes the same meta
        // key as the two update tools, so it shares the branch).
        if (in_array($tool_name, ['wordpress_update_schema_markup', 'wordpress_add_schema_type', 'wordpress_set_schema_content'], true)) {
            $post_id = isset($params['post_id']) ? intval($params['post_id']) : 0;
            if ($post_id) {
                return [
                    'post_id' => $post_id,
                    'schema'  => get_post_meta($post_id, self::SCHEMA_MARKUP_META_KEY, true),
                    'exists'  => metadata_exists('post', $post_id, self::SCHEMA_MARKUP_META_KEY),
                ];
            }
        }

        // Post tags / categories (relationship)
        if (in_array($tool_name, ['wordpress_set_post_tags', 'wordpress_set_post_categories'], true)) {
            $post_id  = isset($params['post_id']) ? intval($params['post_id']) : 0;
            $taxonomy = ($tool_name === 'wordpress_set_post_tags') ? 'post_tag' : 'category';
            if ($post_id) {
                $terms = wp_get_object_terms($post_id, $taxonomy, ['fields' => 'ids']);
                return [
                    'post_id'  => $post_id,
                    'taxonomy' => $taxonomy,
                    'term_ids' => is_wp_error($terms) ? [] : $terms,
                ];
            }
        }

        // Category / tag update or delete. These tools take category_id /
        // tag_id (class-mcp-tool-taxonomies.php); keep id as a fallback.
        if (in_array($tool_name, [
            'wordpress_update_category', 'wordpress_delete_category',
            'wordpress_update_tag',      'wordpress_delete_tag',
        ], true)) {
            $taxonomy = strpos($tool_name, 'category') !== false ? 'category' : 'post_tag';
            $id_key   = ($taxonomy === 'category') ? 'category_id' : 'tag_id';
            $term_id  = 0;
            if (isset($params[$id_key])) {
                $term_id = intval($params[$id_key]);
            } elseif (isset($params['id'])) {
                $term_id = intval($params['id']);
            }
            if ($term_id) {
                $term = get_term($term_id, $taxonomy);
                if ($term && !is_wp_error($term)) {
                    return [
                        'term_id'     => $term_id,
                        'taxonomy'    => $taxonomy,
                        'name'        => $term->name,
                        'slug'        => $term->slug,
                        'description' => $term->description,
                    ];
                }
            }
        }

        // Term meta (per-field update on a taxonomy term)
        if ($tool_name === 'wordpress_update_term_meta') {
            $term_id = isset($params['term_id']) ? intval($params['term_id']) : 0;
            if ($term_id) {
                $meta_before = [];
                foreach (self::TERM_META_KEY_MAP as $param_key => $meta_key) {
                    if (isset($params[$param_key])) {
                        $meta_before[$param_key] = [
                            'meta_key' => $meta_key,
                            'value'    => get_term_meta($term_id, $meta_key, true),
                            'exists'   => metadata_exists('term', $term_id, $meta_key),
                        ];
                    }
                }
                if (!empty($meta_before)) {
                    return [
                        'term_id' => $term_id,
                        'meta'    => $meta_before,
                    ];
                }
            }
        }

        // For all other write tools just record the params as before-state
        // context. Redact exactly like meta.params so this snapshot never
        // becomes the one unredacted copy of a credential in sync history.
        return [ 'params_snapshot' => self::redact_sensitive_params($params) ];
    }

    /**
     * Build a human-readable log title.
     *
     * @param string $tool_name
     * @param array  $params
     * @param array|null $before_state Captured before-state, when the tool has one.
     * @return string
     */
    private function build_log_title($tool_name, $params, $before_state = null) {
        $post_id  = isset($params['post_id']) ? intval($params['post_id']) : null;
        $post_title = $post_id ? get_the_title($post_id) : null;

        // Field-specific titles for post meta updates
        if ($tool_name === 'wordpress_update_post_meta') {
            $meta_key = isset($params['meta_key']) ? sanitize_text_field($params['meta_key']) : '';
            $meta_field_map = [
                '_metasync_metatitle'        => 'Meta Title',
                '_metasync_metadesc'         => 'Meta Description',
                '_metasync_focus_keyword'    => 'Focus Keyword',
                '_metasync_robots_index'     => 'Robots Index',
                '_metasync_canonical_url'    => 'Canonical URL',
                '_metasync_og_enabled'       => 'Open Graph',
                '_metasync_og_title'         => 'OG Title',
                '_metasync_og_description'   => 'OG Description',
                '_metasync_og_image'         => 'OG Image',
                '_metasync_og_url'           => 'OG URL',
                '_metasync_og_type'          => 'OG Type',
            ];

            $field_name = isset($meta_field_map[$meta_key])
                ? $meta_field_map[$meta_key]
                : ucwords(str_replace(['_metasync_', '_'], ['', ' '], $meta_key));

            if ($post_title) {
                return $field_name . ' Updated: ' . $post_title;
            }
            return $field_name . ' Updated via MCP';
        }

        // Schema-specific titles
        if ($tool_name === 'wordpress_add_schema_type') {
            $schema_type = isset($params['schema_type']) ? sanitize_text_field($params['schema_type']) : 'Schema';
            if ($post_title) {
                return 'Added ' . $schema_type . ' schema: ' . $post_title;
            }
            return 'Added ' . $schema_type . ' schema via MCP';
        }

        if ($tool_name === 'wordpress_update_schema_markup') {
            if ($post_title) {
                return 'Updated schema markup: ' . $post_title;
            }
            return 'Updated schema markup via MCP';
        }

        // Tag-specific titles
        if ($tool_name === 'wordpress_create_tag') {
            $name = isset($params['name']) ? sanitize_text_field($params['name']) : 'Tag';
            return 'Created tag: ' . $name;
        }

        if ($tool_name === 'wordpress_update_tag') {
            $tag_name = $this->term_name_from_context($before_state, $params, 'tag_id', 'post_tag');
            return 'Updated tag: ' . $tag_name;
        }

        if ($tool_name === 'wordpress_delete_tag') {
            $tag_name = $this->term_name_from_context($before_state, $params, 'tag_id', 'post_tag');
            return 'Deleted tag: ' . $tag_name;
        }

        if ($tool_name === 'wordpress_set_post_tags') {
            if ($post_title) {
                return 'Set post tags: ' . $post_title;
            }
            return 'Set post tags via MCP';
        }

        // Category-specific titles
        if ($tool_name === 'wordpress_create_category') {
            $name = isset($params['name']) ? sanitize_text_field($params['name']) : 'Category';
            return 'Created category: ' . $name;
        }

        if ($tool_name === 'wordpress_update_category') {
            $cat_name = $this->term_name_from_context($before_state, $params, 'category_id', 'category');
            return 'Updated category: ' . $cat_name;
        }

        if ($tool_name === 'wordpress_delete_category') {
            $cat_name = $this->term_name_from_context($before_state, $params, 'category_id', 'category');
            return 'Deleted category: ' . $cat_name;
        }

        if ($tool_name === 'wordpress_set_post_categories') {
            if ($post_title) {
                return 'Set post categories: ' . $post_title;
            }
            return 'Set post categories via MCP';
        }

        // Fallback for unknown tools
        $action = ucwords(str_replace(['wordpress_', '_'], ['', ' '], $tool_name));
        if ($post_title) {
            return $action . ': ' . $post_title;
        }
        if (isset($params['name'])) {
            return $action . ': ' . sanitize_text_field($params['name']);
        }
        return $action . ' via MCP';
    }

    /**
     * Resolve the term name shown in a log title.
     *
     * The title is built after the tool ran, so a fresh term lookup shows the
     * NEW name after an update, or nothing after a delete. The captured
     * before-state name is authoritative when present; the lookup by the
     * tool's id param (category_id / tag_id) is only a fallback.
     *
     * @param array|null $before_state
     * @param array      $params
     * @param string     $id_key
     * @param string     $taxonomy
     * @return string
     */
    private function term_name_from_context($before_state, $params, $id_key, $taxonomy) {
        $fallback = ($taxonomy === 'post_tag') ? 'Tag' : 'Category';
        if (is_array($before_state) && isset($before_state['name']) && $before_state['name'] !== '') {
            return $before_state['name'];
        }
        $term_id = 0;
        if (isset($params[$id_key])) {
            $term_id = intval($params[$id_key]);
        } elseif (isset($params['id'])) {
            $term_id = intval($params['id']);
        }
        if ($term_id) {
            $term = get_term($term_id, $taxonomy);
            if ($term && !is_wp_error($term)) {
                return $term->name;
            }
        }
        return $fallback;
    }

    /**
     * Redact sensitive values from params before logging.
     *
     * Keys matching common credential patterns are replaced with '***REDACTED***'.
     *
     * @param mixed $params
     * @return mixed
     */
    private static function redact_sensitive_params($params) {
        if (!is_array($params)) {
            return $params;
        }

        $sensitive_keys = ['apikey', 'api_key', 'token', 'password', 'secret', 'access_key', 'private_key'];
        $redacted = [];

        foreach ($params as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), $sensitive_keys, true)) {
                $redacted[$key] = '***REDACTED***';
            } elseif (is_array($value)) {
                $redacted[$key] = self::redact_sensitive_params($value);
            } else {
                $redacted[$key] = $value;
            }
        }

        return $redacted;
    }

    /**
     * Whether a Sync History source label represents an MCP-originated change.
     *
     * Covers the legacy plugin-token source ("MCP Client") and the
     * client-key attributed form ("MCP · <key name>"). The Changes Log view
     * and the rollback checks share this so key-attributed rows keep the
     * MCP indicator and the rollback action.
     *
     * @param mixed $source
     * @return bool
     */
    public static function is_mcp_source($source) {
        return is_string($source) && strncmp($source, 'MCP', 3) === 0;
    }

    /**
     * Rollback a single sync history entry that was logged by MCP Client.
     *
     * Reads the `before` state stored in meta_data and restores it.
     *
     * @param int $sync_history_id
     * @return array ['success' => bool, 'message' => string]
     */
    public static function rollback($sync_history_id) {
        $sync_db = new Metasync_Sync_History_Database();
        $record  = $sync_db->get_by_id(intval($sync_history_id));

        if (!$record) {
            return [ 'success' => false, 'message' => 'Sync history record not found.' ];
        }

        // Covers both "MCP Client" and attributed "MCP · <key name>" sources.
        if (!self::is_mcp_source($record->source)) {
            return [ 'success' => false, 'message' => 'Only MCP Client entries can be rolled back.' ];
        }

        $meta = json_decode($record->meta_data, true);

        if (empty($meta['before'])) {
            return [ 'success' => false, 'message' => 'No before-state available for rollback.' ];
        }

        $tool_name = isset($meta['tool']) ? $meta['tool'] : '';
        $before    = $meta['before'];

        try {
            $result = self::apply_rollback($tool_name, $before);
            if ($result) {
                return [ 'success' => true, 'message' => 'Rollback applied successfully.' ];
            }
            return [ 'success' => false, 'message' => 'Rollback not supported for this tool.' ];
        } catch (Exception $e) {
            return [ 'success' => false, 'message' => 'Rollback failed: ' . $e->getMessage() ];
        }
    }

    /**
     * Apply the rollback using the before-state data.
     *
     * @param string $tool_name
     * @param array  $before
     * @return bool
     */
    private static function apply_rollback($tool_name, $before) {
        // Restore single post meta value
        if ($tool_name === 'wordpress_update_post_meta') {
            if (isset($before['post_id'], $before['meta_key'])) {
                update_post_meta($before['post_id'], $before['meta_key'], $before['meta_value']);
                return true;
            }
        }

        // Restore schema markup. The 'exists' flag distinguishes "had no
        // schema" (delete the row) from "had this schema" (restore it).
        // Rows logged before that flag existed carry a provably unreliable
        // before-state (always the wrong meta key's empty string), so they
        // roll back nowhere.
        if (in_array($tool_name, ['wordpress_update_schema_markup', 'wordpress_add_schema_type', 'wordpress_set_schema_content'], true)) {
            if (isset($before['post_id']) && array_key_exists('exists', $before)) {
                if (empty($before['exists'])) {
                    delete_post_meta($before['post_id'], self::SCHEMA_MARKUP_META_KEY);
                } else {
                    update_post_meta($before['post_id'], self::SCHEMA_MARKUP_META_KEY, wp_slash($before['schema']));
                }
                return true;
            }
        }

        // Restore post term relationships
        if (in_array($tool_name, ['wordpress_set_post_tags', 'wordpress_set_post_categories'], true)) {
            if (isset($before['post_id'], $before['taxonomy'], $before['term_ids'])) {
                wp_set_object_terms($before['post_id'], $before['term_ids'], $before['taxonomy']);
                return true;
            }
        }

        // Restore a term (category or tag) that was updated
        if (in_array($tool_name, ['wordpress_update_category', 'wordpress_update_tag'], true)) {
            if (isset($before['term_id'], $before['taxonomy'], $before['name'], $before['slug'], $before['description'])) {
                wp_update_term($before['term_id'], $before['taxonomy'], [
                    'name'        => $before['name'],
                    'slug'        => $before['slug'],
                    'description' => $before['description'],
                ]);
                return true;
            }
        }

        // Restore term meta written by wordpress_update_term_meta
        if ($tool_name === 'wordpress_update_term_meta') {
            if (isset($before['term_id'], $before['meta']) && is_array($before['meta'])) {
                $restored = false;
                foreach ($before['meta'] as $entry) {
                    if (!is_array($entry) || !isset($entry['meta_key']) || !array_key_exists('exists', $entry)) {
                        continue;
                    }
                    if (empty($entry['exists'])) {
                        delete_term_meta($before['term_id'], $entry['meta_key']);
                    } else {
                        update_term_meta($before['term_id'], $entry['meta_key'], $entry['value']);
                    }
                    $restored = true;
                }
                if ($restored) {
                    return true;
                }
            }
        }

        return false;
    }
}
