<?php
/**
 * REST Endpoint: SEO Inventory
 *
 * Registers GET /wp-json/metasync/v1/seo-inventory
 * Returns all published posts/pages with their SEO metadata in bulk.
 *
 * @package    MetaSync
 * @subpackage Includes
 */

if (!defined('ABSPATH')) {
    exit;
}

class Metasync_REST_SEO_Inventory {

    const REST_NAMESPACE = 'metasync/v1';
    const REST_ROUTE     = '/seo-inventory';

    /**
     * Register the REST route on rest_api_init.
     */
    public function __construct() {
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    /**
     * Register routes.
     */
    public function register_routes(): void {
        register_rest_route(self::REST_NAMESPACE, self::REST_ROUTE, [
            'methods'             => 'GET',
            'callback'            => [$this, 'handle_request'],
            'permission_callback' => [$this, 'check_permissions'],
            'args'                => $this->get_endpoint_args(),
        ]);
    }

    /**
     * Permission check — delegates to the MCP server's check_permissions().
     *
     * This reuses the exact same auth logic (API key, JWT, nonce) and ensures
     * constants like METASYNC_MCP_API_KEY_AUTH are defined correctly.
     *
     * @param WP_REST_Request $request
     * @return bool|WP_Error
     */
    public function check_permissions(WP_REST_Request $request) {
        global $metasync_mcp_server;

        if ($metasync_mcp_server && method_exists($metasync_mcp_server, 'check_permissions')) {
            return $metasync_mcp_server->check_permissions($request);
        }

        return new WP_Error(
            'rest_forbidden',
            'MCP server not available for authentication.',
            ['status' => 500]
        );
    }

    /**
     * Handle the inventory request.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function handle_request(WP_REST_Request $request): WP_REST_Response {
        global $metasync_mcp_server;

        $post_status = $request->get_param('post_status') ?? 'publish';

        // Non-public statuses require an authorized identity, computed from the
        // authenticated identity the MCP server resolved for this request (see
        // Metasync_SEO_Inventory_Builder::identity_can_view_nonpublic()): a
        // WordPress user session with edit_posts, or a full-access MCP key.
        // Machine credentials (plugin API key, bridge key, API-key JWT) are
        // publish-only, and a read-only MCP key stays publish-only even though
        // key authentication impersonates the admin owner, so a bare
        // current_user_can() check would be vacuous for it.
        // Fail closed: only the exact string 'publish' is public, so any other
        // value — including crafted ones such as comma lists that could slip a
        // widened status set through to WP_Query — needs clearance.
        $can_view_nonpublic = Metasync_SEO_Inventory_Builder::identity_can_view_nonpublic(
            $metasync_mcp_server && method_exists($metasync_mcp_server, 'get_authenticated_identity')
                ? $metasync_mcp_server->get_authenticated_identity()
                : null
        );
        if ('publish' !== $post_status && !$can_view_nonpublic) {
            return new WP_REST_Response([
                'code'    => 'rest_forbidden',
                'message' => "Only 'publish' is available without edit_posts.",
            ], 403);
        }

        $args = [
            'post_type'      => $request->get_param('post_type') ?? 'any',
            'post_status'    => $post_status,
            'limit'          => $request->get_param('limit') ?? Metasync_SEO_Inventory_Builder::DEFAULT_LIMIT,
            'cursor'         => $request->get_param('cursor') ?? 0,
            'include_issues' => $request->get_param('include_issues') ?? true,
            'modified_after' => $request->get_param('modified_after') ?? '',
        ];

        $result = Metasync_SEO_Inventory_Builder::build($args, $can_view_nonpublic);

        return new WP_REST_Response($result, 200);
    }

    /**
     * Define query parameter schema for the endpoint.
     *
     * @return array
     */
    private function get_endpoint_args(): array {
        // Every arg declares a validate_callback so WordPress actually enforces
        // the schema (enum / type / min / max). A custom sanitize_callback alone
        // replaces rest_parse_request_arg() in WP_REST_Request::sanitize_params()
        // and has_valid_params() only runs an explicit validate_callback —
        // without one the enums below are documentation, not enforcement.
        return [
            'post_type' => [
                'type'              => 'string',
                'enum'              => ['post', 'page', 'any'],
                'default'           => 'any',
                'sanitize_callback' => 'sanitize_text_field',
                'validate_callback' => 'rest_validate_request_arg',
                'description'       => 'Filter by post type.',
            ],
            'post_status' => [
                'type'              => 'string',
                'enum'              => ['publish', 'draft', 'pending', 'private', 'any'],
                'default'           => 'publish',
                'sanitize_callback' => 'sanitize_text_field',
                'validate_callback' => 'rest_validate_request_arg',
                'description'       => 'Filter by post status.',
            ],
            'limit' => [
                'type'              => 'integer',
                'default'           => Metasync_SEO_Inventory_Builder::DEFAULT_LIMIT,
                'minimum'           => 1,
                'maximum'           => Metasync_SEO_Inventory_Builder::MAX_LIMIT,
                'sanitize_callback' => 'absint',
                'validate_callback' => 'rest_validate_request_arg',
                'description'       => 'Number of items per page (max 500).',
            ],
            'cursor' => [
                'type'              => 'integer',
                'default'           => 0,
                'minimum'           => 0,
                'sanitize_callback' => 'absint',
                'validate_callback' => 'rest_validate_request_arg',
                'description'       => 'Post ID to start after (keyset pagination).',
            ],
            'include_issues' => [
                'type'              => 'boolean',
                'default'           => true,
                'validate_callback' => 'rest_validate_request_arg',
                'description'       => 'Include pre-computed SEO issue flags.',
            ],
            'modified_after' => [
                'type'              => 'string',
                // No 'format' => 'date-time' on purpose: core merges arg
                // defaults BEFORE validation (match_request_to_handler ->
                // set_default_params -> has_valid_params), so the merged ''
                // default would fail rest_parse_date() and 400 every request
                // that omits the parameter. Garbage dates already fail safe:
                // WP_Date_Query silently drops an unparseable filter.
                'default'           => '',
                'sanitize_callback' => 'sanitize_text_field',
                'validate_callback' => 'rest_validate_request_arg',
                'description'       => 'Only return posts modified after this ISO 8601 date.',
            ],
        ];
    }
}
