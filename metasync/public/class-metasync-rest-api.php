<?php
// If this file is called directly, abort.
if (!defined('ABSPATH')) {
	exit;
}

/**
 * REST API functionality of the plugin.
 *
 * @link       https://searchatlas.com
 * @since      1.0.0
 *
 * @package    Metasync
 * @subpackage Metasync/public
 */

/**
 * REST API functionality extracted from Metasync_Public.
 *
 * Handles all REST API route registration and endpoint callbacks.
 *
 * @package    Metasync
 * @subpackage Metasync/public
 * @author     Engineering Team <support@searchatlas.com>
 */

class Metasync_Rest_Api
{

	/**
	 * The ID of this plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 * @var      string    $plugin_name    The ID of this plugin.
	 */
	private $plugin_name;

	/**
	 * The version of this plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 * @var      string    $version    The current version of this plugin.
	 */
	private $version;

	private const namespace = "metasync/v1";

	private $common;
	private $allowed_attributes;
	private $schema;
	private $metasync_option_data;

	public function __construct($plugin_name, $version)
	{
		$this->plugin_name = $plugin_name;
		$this->version = $version;
		$this->allowed_attributes = array(
			'ID',
			'meta_description',
			'meta_robots',
			'meta_canonical',
			'permalink',
			'post_id',
			'post_title',
			'post_type',
			'post_content',
			'post_author',
			'post_date',
			'post_modified',
			'post_name',
			'post_parent',
			'post_status',
		);
		$this->common = new Metasync_Common();
		// get all options
		$this->metasync_option_data = Metasync::get_option('general');
	}


	private function filter_post_attributes($posts)
	{
		$pi = -1;
		foreach ($posts as $post) {
			$pi++;
			if ($post == null)
				return false; // post not found

			foreach ($post as $key => $value) {
				if (!in_array($key, $this->allowed_attributes)) {
					unset($posts[$pi]->{$key});
				}
			}
			$posts[$pi]->post_id = $posts[$pi]->ID;
			$posts[$pi]->permalink = get_permalink($posts[$pi]->ID);
		}
		return $posts;
	}


	public function rest_authorization_middleware($request = null)
	{
		$api_key = '';

		// Primary: Authorization: Bearer <token>
		if ($request instanceof \WP_REST_Request) {
			$auth_header = $request->get_header('authorization');
			if (!empty($auth_header) && preg_match('/^Bearer\s+(.+)$/i', $auth_header, $matches)) {
				$api_key = sanitize_text_field($matches[1]);
			}
		}

		// Secondary: X-API-Key header
		if (empty($api_key) && isset($_SERVER['HTTP_X_API_KEY'])) {
			$api_key = sanitize_text_field(wp_unslash($_SERVER['HTTP_X_API_KEY']));
		}

		// Fallback: ?apikey= query param (deprecated, kept for platform compatibility)
		if (empty($api_key) && isset($_GET['apikey'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- API key credential in REST auth, not cookie auth
			$api_key = sanitize_text_field(wp_unslash($_GET['apikey'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- API key credential in REST auth, not cookie auth
		}

		if (empty($api_key)) {
			return false;
		}

		$stored_key = $this->get_stored_api_key();

		if (empty($stored_key)) {
			return false;
		}

		return hash_equals($stored_key, $api_key);
	}

	/**
	 * The plugin API key configured in MetaSync settings.
	 *
	 * Single source for the stored key so every auth path compares against the
	 * same value.
	 *
	 * @return string|null Configured key, or null when the plugin is unlinked.
	 */
	protected function get_stored_api_key()
	{
		// Decrypted plaintext; '' (unset or undecryptable) maps to null so the
		// callers' empty() check denies access.
		$token = Metasync::get_plugin_auth_token();

		return $token !== '' ? $token : null;
	}

	/**
	 * Coexist with third-party JWT authentication plugins.
	 *
	 * A global JWT auth plugin (e.g. Tmeister's "JWT Authentication for WP-API")
	 * validates any "Authorization: Bearer ..." header as a JWT. MetaSync sends
	 * its plugin API key as a Bearer token, so the JWT plugin rejects it with a
	 * 403 (jwt_auth_invalid_token). That plugin surfaces the error from its
	 * rest_pre_dispatch callback (priority 10), short-circuiting the request
	 * before MetaSync's own permission_callback ever runs.
	 *
	 * This filter is registered on rest_pre_dispatch at a later priority (11) so
	 * it runs after the JWT plugin. When a prior error exists for a metasync/v1
	 * request and our own API key validates, it clears the error (returns null)
	 * so dispatch continues to the route and rest_authorization_middleware can
	 * authorize it. Every other route — and every request without a valid
	 * MetaSync key — is left untouched, preserving the JWT plugin's behaviour.
	 *
	 * @param mixed                 $result  Prior dispatch result (WP_Error to short-circuit, otherwise null).
	 * @param WP_REST_Server|null   $server  REST server instance (unused).
	 * @param WP_REST_Request|null  $request Current request.
	 * @return mixed Cleared (null) only when our key validates on a metasync/v1
	 *               route; otherwise the input $result unchanged.
	 */
	public function allow_metasync_rest_auth($result, $server = null, $request = null)
	{
		// No prior error means normal flow — never alter it.
		if (!is_wp_error($result)) {
			return $result;
		}

		// We need the request to know which route is being dispatched.
		if (!($request instanceof \WP_REST_Request)) {
			return $result;
		}

		// Only intervene for our own namespace; preserve the JWT plugin's
		// behaviour for every other (core/third-party) route. Case-insensitive,
		// like the router itself (@^route$@i).
		$route = $request->get_route();
		$prefix = '/' . self::namespace;
		if (stripos($route, $prefix . '/') !== 0 && strcasecmp($route, $prefix) !== 0) {
			return $result;
		}

		// The read-only headless SEO routes are anonymously readable by design,
		// exactly like the GraphQL delivery of the same payload — the anonymous
		// frontend they exist for carries no API key. Narrow by method and exact
		// route so every other route keeps the site's restriction.
		if ($this->is_headless_seo_read_request($route, $request->get_method())) {
			return null;
		}

		// Clear the error only when our own API key validates, so MetaSync's
		// permission_callback gets to authorize the request normally.
		if ($this->rest_authorization_middleware($request) === true) {
			return null;
		}

		return $result;
	}

	/**
	 * Coexist with site-wide "authenticated users only" REST restrictions.
	 *
	 * Security plugins and copy-pasted snippets commonly hook
	 * rest_authentication_errors to reject any request without a logged-in user
	 * (typically WP_Error 'rest_cannot_access', 401). That filter is applied by
	 * WP_REST_Server::check_authentication(), which runs BEFORE dispatch:
	 *
	 *     $result = $this->check_authentication();
	 *     if ( ! is_wp_error( $result ) ) {
	 *         $result = $this->dispatch( $request );
	 *     }
	 *
	 * So an error here short-circuits the whole request: rest_pre_dispatch never
	 * fires, no permission_callback runs, and even routes registered with
	 * __return_true answer 401. MetaSync authenticates with a plugin API key
	 * rather than a WordPress session, so is_user_logged_in() is false for every
	 * legitimate SearchAtlas call and article publishing fails site-wide.
	 *
	 * This filter runs late (priority 99) and clears such an error only when the
	 * request both targets metasync/v1 and carries a valid MetaSync API key —
	 * the key is itself proof of authentication. Any other namespace, and any
	 * request without a valid key, keeps the site's restriction intact.
	 *
	 * The filter receives no WP_REST_Request (check_authentication() passes only
	 * the prior result), so route and credentials are read from the request
	 * globals instead.
	 *
	 * @param mixed $result Prior authentication result: null (no opinion), true, or WP_Error.
	 * @return mixed Cleared (null) only when our key validates on a metasync/v1
	 *               route; otherwise the input $result unchanged.
	 */
	public function allow_metasync_rest_authentication($result)
	{
		// Only a WP_Error blocks the request; true and null are already passing.
		if (!is_wp_error($result)) {
			return $result;
		}

		$route = $this->get_current_rest_route();
		if ($route === '') {
			return $result;
		}

		// Only intervene for our own namespace, so the site's restriction still
		// applies to core and third-party routes. Case-insensitive, like the
		// router itself (@^route$@i).
		$prefix = '/' . self::namespace;
		if (stripos($route, $prefix . '/') !== 0 && strcasecmp($route, $prefix) !== 0) {
			return $result;
		}

		// Same anonymous-read carve-out for the headless SEO routes as in
		// allow_metasync_rest_auth above; the request method comes from the
		// globals because this filter receives no request object.
		if ($this->is_headless_seo_read_request($route, $this->current_request_method())) {
			return null;
		}

		if ($this->request_has_valid_api_key($route)) {
			return null;
		}

		return $result;
	}

	/**
	 * Resolve the REST route being served, without a WP_REST_Request.
	 *
	 * @return string Route with a leading slash (e.g. "/metasync/v1/createItem"),
	 *                or '' when this is not a resolvable REST request.
	 */
	protected function get_current_rest_route()
	{
		// rest_api_loaded() stores the resolved route on the main query.
		if (isset($GLOBALS['wp']) && is_object($GLOBALS['wp'])
			&& !empty($GLOBALS['wp']->query_vars['rest_route'])) {
			return '/' . ltrim((string) $GLOBALS['wp']->query_vars['rest_route'], '/');
		}

		// ?rest_route= form, used when pretty permalinks are disabled.
		if (!empty($_GET['rest_route'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only route check for REST auth
			return '/' . ltrim(sanitize_text_field(wp_unslash($_GET['rest_route'])), '/'); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only route check for REST auth
		}

		// Last resort: the request path with the /wp-json/ prefix stripped.
		$uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '';
		if ($uri === '') {
			return '';
		}

		$path = (string) wp_parse_url($uri, PHP_URL_PATH);
		$url_prefix = function_exists('rest_get_url_prefix') ? rest_get_url_prefix() : 'wp-json';
		$needle = '/' . trim((string) $url_prefix, '/') . '/';

		$pos = strpos($path, $needle);
		if ($pos === false) {
			return '';
		}

		return '/' . ltrim(substr($path, $pos + strlen($needle)), '/');
	}

	/**
	 * The current request method, uppercased, for filters that receive no
	 * WP_REST_Request.
	 *
	 * @return string E.g. "GET", or '' when unavailable (CLI).
	 */
	private function current_request_method()
	{
		return isset($_SERVER['REQUEST_METHOD'])
			? strtoupper((string) wp_unslash($_SERVER['REQUEST_METHOD']))
			: '';
	}

	/**
	 * Whether this is an anonymous read of a headless SEO route.
	 *
	 * The REST lockdown rescue filters clear a site-wide restriction only for
	 * holders of the plugin API key — the right default for every write route.
	 * The six read-only SEO routes are the deliberate exception: they exist so
	 * an anonymous headless frontend can fetch the same SEO payload the
	 * WPGraphQL delivery serves it without any credential, and a headless site
	 * that locks REST down (common exactly there, since the frontend never
	 * touches REST) would otherwise 401 the very requests this route set was
	 * built for.
	 *
	 * Kept as narrow as the promise: headless mode must be enabled (the routes
	 * do not even exist otherwise — the carve-out cannot widen the surface by a
	 * single route), the method must be a read (GET/HEAD), and the route must
	 * match one of the six exact shapes the registrar registers — letter case
	 * aside, because core dispatches routes case-insensitively — so no other
	 * path in this namespace is affected.
	 *
	 * @param string $route  Route path with a leading slash.
	 * @param string $method Request method, any case.
	 * @return bool
	 */
	private function is_headless_seo_read_request($route, $method)
	{
		if (!in_array(strtoupper((string) $method), array('GET', 'HEAD'), true)) {
			return false;
		}

		if (!class_exists('Metasync_Headless_Config') || !Metasync_Headless_Config::is_enabled()) {
			return false;
		}

		// WP_REST_Server::dispatch matches route patterns case-insensitively
		// (@^route$@i), so the carve-out follows the router's letter case: a
		// case-variant URL serves on an open site and must not stay locked
		// down under a lockdown.
		$prefix = '/' . self::namespace . '/';
		if (stripos($route, $prefix) !== 0) {
			return false;
		}

		$path = substr($route, strlen($prefix));

		if (strcasecmp($path, 'seo/home') === 0 || strcasecmp($path, 'seo/posts-page') === 0) {
			return true;
		}

		# The two llms.txt document routes join the carve-out: they are the
		# same anonymous, read-only headless delivery as the six above, and a
		# site that locks REST down would otherwise 401 the very document the
		# frontend is trying to publish.
		if (strcasecmp($path, 'seo/llms-txt') === 0 || strcasecmp($path, 'seo/llms-full-txt') === 0) {
			return true;
		}

		return (bool) preg_match('#^seo/(post|term|author)/\d+$#i', $path)
			|| (bool) preg_match('#^seo/post-type/[A-Za-z0-9_-]+$#i', $path);
	}

	/**
	 * Whether the current request carries a valid MetaSync API key.
	 *
	 * Reads credentials from the request globals so it works in filters that get
	 * no WP_REST_Request. Accepts Authorization: Bearer and X-API-Key headers,
	 * matching rest_authorization_middleware().
	 *
	 * MCP client keys (msk_...) are honoured only for the MCP routes themselves,
	 * where the MCP server's permission callback re-validates the key in full
	 * (owner, expiry, feature access, access level). On every other metasync/v1
	 * route an MCP key does not authenticate anything: the rescue falls through
	 * to the stored plugin API key comparison and fails.
	 *
	 * @param string $route Current REST route with a leading slash, or '' to resolve it.
	 * @return bool True only when a presented key is valid for the route.
	 */
	protected function request_has_valid_api_key($route = '')
	{
		if ($route === '') {
			$route = $this->get_current_rest_route();
		}

		$api_key = '';
		$from_bearer = false;

		// Primary: Authorization: Bearer <token>. Some Apache/FastCGI setups
		// only expose the header under the REDIRECT_ prefix.
		$auth_header = '';
		if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
			$auth_header = (string) wp_unslash($_SERVER['HTTP_AUTHORIZATION']);
		} elseif (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
			$auth_header = (string) wp_unslash($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
		}
		if ($auth_header !== '' && preg_match('/^Bearer\s+(.+)$/i', $auth_header, $matches)) {
			$api_key = sanitize_text_field($matches[1]);
			$from_bearer = true;
		}

		// Secondary: X-API-Key header.
		if ($api_key === '' && !empty($_SERVER['HTTP_X_API_KEY'])) {
			$api_key = sanitize_text_field(wp_unslash($_SERVER['HTTP_X_API_KEY']));
		}

		if ($api_key === '') {
			return false;
		}

		// MCP client keys (msk_...) live in their own store and are accepted
		// only in the Bearer header form, never as X-API-Key or ?apikey=. They
		// only ever clear auth restrictions on the MCP routes, not the wider
		// metasync/v1 REST namespace.
		if ($from_bearer && strpos($api_key, 'msk_') === 0) {
			$mcp_base = '/' . self::namespace . '/mcp';
			$is_mcp_route = ($route === $mcp_base || strpos($route, $mcp_base . '/') === 0);
			if (!$is_mcp_route) {
				return false;
			}
			require_once plugin_dir_path(dirname(__FILE__)) . 'wp-mcp-server/class-metasync-mcp-keys.php';
			return Metasync_MCP_Keys::is_valid_bearer_key($api_key);
		}

		$stored_key = $this->get_stored_api_key();
		if (empty($stored_key)) {
			return false;
		}

		return hash_equals((string) $stored_key, $api_key);
	}


	public function metasync_register_rest_routes()
	{
		// Critical Routes
		/*
				  createItem
				  createPage
				  updateItems
				  updatePage
				  deleteItem
				  getPagesList
				  getPostByURL
			  */
		register_rest_route(
				$this::namespace ,
			'getItems',
			array(
				array(
					'methods' => 'GET',
					'callback' => array($this, 'get_items'),
					'permission_callback' => array($this, 'rest_authorization_middleware')
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);


		
			register_rest_route($this::namespace , 'postCategories',array(
					array(
						'methods' => 'GET',
						'callback' => array($this, 'post_categories'),
						'permission_callback' => array($this, 'rest_authorization_middleware')
					),
					'schema' => array($this, 'get_item_schema'),
				)
			);
		

		register_rest_route(
				$this::namespace ,
			'updateItems',
			array(
				array(
					'methods' => 'POST',
					'callback' => array($this, 'update_items'),
					'permission_callback' => array($this, 'rest_authorization_middleware')
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);

		# add otto pixel rest route
		register_rest_route(
			$this::namespace ,
			'otto_crawl_notify',
			array(
				array(
					'methods' => 'POST',
					'callback' => 'metasync_otto_crawl_notify',
					'permission_callback' => array($this, 'rest_authorization_middleware')
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);

		register_rest_route(
				$this::namespace ,
			'createItem',
			array(
				array(
					'methods' => 'POST',
					'callback' => array($this, 'create_item'),
					'permission_callback' => array($this, 'rest_authorization_middleware')
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);

		register_rest_route(
				$this::namespace ,
			'setLandingPage',
			array(
				array(
					'methods' => 'POST',
					'callback' => array($this, 'set_landing_page'),
					'permission_callback' => array($this, 'rest_authorization_middleware')
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);

		register_rest_route(
				$this::namespace ,
			'deleteItem',
			array(
				array(
					'methods' => 'DELETE',
					'callback' => array($this, 'delete_item'),
					'permission_callback' => array($this, 'rest_authorization_middleware')
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);

		register_rest_route(
				$this::namespace ,
			'getPagesList',
			array(
				array(
					'methods' => 'GET',
					'callback' => function () {
						$pagesList = array();
						$pages = get_posts([
							'post_type' => 'page',
							'post_status' => array('publish'),
							'nopaging' => true
						]);
						foreach ($pages as $page) {
							array_push($pagesList, array(
								'post_id' => $page->ID,
								'post_title' => $page->post_title,
								'post_url' => get_permalink($page->ID), //$page->guid
							)
							);
						}
						return rest_ensure_response($pagesList);
					},
					'permission_callback' => array($this, 'rest_authorization_middleware')
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);

		register_rest_route(
				$this::namespace ,
			'getPostByURL',
			array(
				array(
					'methods' => 'GET',
					'callback' => function () {
						$requested_url = isset($_GET['url']) ? sanitize_url(wp_unslash($_GET['url'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- REST route authenticated by API key, not cookies
						if ($requested_url === '') {
							return new WP_Error(
								'rest_invalid_param',
								esc_html__('The url parameter is required.', 'metasync'),
								array('status' => 400)
							);
						}
						$getPostID = url_to_postid($requested_url);
						$response = array();
						if ($getPostID) {
							$response = $this->filter_post_attributes(array(get_post($getPostID)));
						}

						if (!$getPostID || empty($response) || empty($response[0])) {
							# A miss is a real 404, not a 200 with a -1 sentinel:
							# the platform uses this endpoint to confirm posts are
							# live, and "success but not found" misreports it.
							return new WP_Error(
								'rest_post_not_found',
								esc_html__('No post found for the given URL.', 'metasync'),
								array('status' => 404)
							);
						}
						return rest_ensure_response($response[0]);
					},
					'permission_callback' => array($this, 'rest_authorization_middleware')
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);

		register_rest_route(
				$this::namespace ,
			'createPage',
			array(
				array(
					'methods' => 'POST',
					'callback' => array($this, 'create_page'),
					'permission_callback' => array($this, 'rest_authorization_middleware')
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);

		register_rest_route(
				$this::namespace ,
			'updatePage',
			array(
				array(
					'methods' => 'POST',
					'callback' => array($this, 'update_page'),
					'permission_callback' => array($this, 'rest_authorization_middleware')
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);

		register_rest_route(
				$this::namespace ,
			'deletePage',
			array(
				array(
					'methods' => 'DELETE',
					'callback' => array($this, 'delete_page'),
					'permission_callback' => array($this, 'rest_authorization_middleware')
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);

		register_rest_route(
				$this::namespace ,
			'posts',
			array(
				array(
					'methods' => 'GET',
					'callback' => function () {
						$query = new WP_Query(
							array(
								'nopaging' => true,
								'post_type' => array('post', 'page')
							)
						);
						return rest_ensure_response(
							$this->filter_post_attributes(
								$query->posts
							)
						);
					},
					'permission_callback' => array($this, 'rest_authorization_middleware')
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);



		register_rest_route(
				$this::namespace ,
			'syncHeartbeatData',
			array(
				array(
					'methods' => 'POST',
					'callback' => array($this, 'sync_heartbeat_data'),
					'permission_callback' => array($this, 'rest_authorization_middleware')
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);

		register_rest_route(
				$this::namespace ,
			'getHeartbeatErrorLogs',
			array(
				array(
					'methods' => 'GET',
					'callback' => array($this, 'get_heartbeat_errorlogs'),
					'permission_callback' => array($this, 'rest_authorization_middleware')
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);

		register_rest_route(
				$this::namespace ,
			'getErrorLogs',
			array(
				array(
					'methods' => 'GET',
					'callback' => array($this, 'get_errorlogs'),
					'permission_callback' => array($this, 'rest_authorization_middleware')
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);

		register_rest_route(
			$this::namespace ,
		'getPostByID',
		array(
				array(
					'methods' => 'GET',
					'callback' => function ($request) {
						$getPostID = $request->get_param('ID');
						if (is_null($getPostID) || !is_numeric($getPostID)) {
							return new WP_Error('rest_invalid_param', esc_html__('ID is missing or invalid', 'metasync'), array('status' => 400));
						}
						$post = get_post((int) $getPostID);
						if ($post === null) {
							return new WP_Error('rest_post_not_found', esc_html__('Post not found', 'metasync'), array('status' => 404));
						}
						# Return the real post data — especially post_status, so a
						# draft or trashed post can never verify as "published".
						return rest_ensure_response(array(
							'success' => true,
							'post_id' => (int) $post->ID,
							'post_title' => $post->post_title,
							'post_status' => $post->post_status,
							'post_type' => $post->post_type,
							'permalink' => get_permalink($post->ID),
							'message' => 'ID is valid',
						));
						},
						'permission_callback' => array($this, 'rest_authorization_middleware')
					),
					'schema' => array($this, 'get_item_schema'),
				)
		);
		
		register_rest_route($this::namespace, 'pageList', array(
			'methods' => 'POST',
			'callback' => array($this, 'get_pages_list'),
			'args' => array(
				'post_type' => array(
					'required' => true,
					'validate_callback' => function ($param, $request, $key) {
						return is_string($param) && ($param === 'page' || $param === 'post');
					}
				)
			),
			'permission_callback' => array($this, 'rest_authorization_middleware'),
			'schema' => array($this, 'get_item_schema'),
		));

		# Add the new getPostData endpoint
		register_rest_route(
			$this::namespace,
			'getPostData',
			array(
				array(
					'methods' => 'GET',
					'callback' => array($this, 'get_post_data'),
					'permission_callback' => array($this, 'rest_authorization_middleware')
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);

		# Search Atlas Connect callback endpoint - SA platform calls this with API key and Otto UUID
		register_rest_route(
			$this::namespace,
			'searchatlas/connect/callback',
			array(
				array(
					'methods' => 'POST',
					'callback' => array($this, 'handle_searchatlas_api_callback'),
					'permission_callback' => array($this, 'validate_searchatlas_callback_permission')
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);

		# Key file creation endpoint
		register_rest_route(
			$this::namespace,
			'createKeyFile',
			array(
				array(
					'methods' => 'POST',
					'callback' => array($this, 'create_key_file'),
					'permission_callback' => array($this, 'rest_authorization_middleware')
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);

		# OTTO SSR Status endpoint - Public endpoint to check if OTTO SSR is enabled
		register_rest_route(
			$this::namespace,
			'otto_ssr_status',
			array(
				array(
					'methods' => 'GET',
					'callback' => array($this, 'get_otto_ssr_status'),
					'permission_callback' => '__return_true' // Public access
				),
				array(
					'methods' => 'POST',
					'callback' => array($this, 'set_otto_ssr_status'),
					'permission_callback' => array($this, 'rest_authorization_middleware')
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);

		# OTTO Configuration Status endpoint - Check if OTTO is active and properly configured
		register_rest_route(
			$this::namespace,
			'otto_config_status',
			array(
				array(
					'methods' => 'GET',
					'callback' => array($this, 'get_otto_config_status'),
					'permission_callback' => '__return_true' // Public access
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);

		# Plugin Version endpoint - Returns the active plugin version
		register_rest_route(
			$this::namespace,
			'version',
			array(
				array(
					'methods' => 'GET',
					'callback' => array($this, 'get_plugin_version'),
					'permission_callback' => '__return_true' // Public access
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);

		# OTTO Gateway zero-touch connect: completes the plugin's Search Atlas
		# connection on behalf of OTTO's one-click installer. The installer holds
		# the customer's WordPress Application Password (an administrator
		# credential) and a one-time CA-issued token; it never sees the API key.
		# The staged payload is redeemed and persisted through the exact paths
		# the SSO popup uses, so storage and the immediate heartbeat behave
		# identically for both entry points.
		register_rest_route(
			$this::namespace,
			'otto_gateway_connect',
			array(
				array(
					'methods' => 'POST',
					'callback' => array($this, 'handle_otto_gateway_connect'),
					'permission_callback' => array($this, 'otto_gateway_connect_permission_check')
				),
				'schema' => array($this, 'get_item_schema'),
			)
		);

		# Support Token Authentication endpoint

		$this->maybe_register_headless_seo_routes();
	}


	/**
	 * Register the headless SEO routes when headless mode is enabled.
	 *
	 * The read-only, publicly readable REST delivery of the resolved SEO
	 * payload, for headless frontends that do not run WPGraphQL. Gated exactly
	 * like the GraphQL delivery: with the mode off the routes do not exist and
	 * this file's behaviour is byte-identical to a site without them.
	 *
	 * The class_exists leg is the update-window case: this class and the
	 * headless config class are separate files in the same auto-update, and
	 * WordPress copies them one at a time. A request landing between the two
	 * copies must degrade to the no-headless path rather than fatal on every
	 * REST request.
	 *
	 * @return void
	 */
	private function maybe_register_headless_seo_routes()
	{
		if (!class_exists('Metasync_Headless_Config') || !Metasync_Headless_Config::is_enabled()) {
			return;
		}

		# Read-only lookup routes, one per surface entry point. The path
		# segments constrain the arguments (digits for ids, post-type-name
		# characters for the type), so the callbacks receive values already
		# narrowed to a shape the surface can consume.
		$routes = array(
			array('seo/post/(?P<id>\d+)', 'get_headless_seo_post'),
			array('seo/term/(?P<id>\d+)', 'get_headless_seo_term'),
			array('seo/author/(?P<id>\d+)', 'get_headless_seo_author'),
			array('seo/post-type/(?P<post_type>[A-Za-z0-9_-]+)', 'get_headless_seo_post_type'),
			array('seo/home', 'get_headless_seo_home'),
			array('seo/posts-page', 'get_headless_seo_posts_page'),
		);

		foreach ($routes as $route) {
			register_rest_route(
				$this::namespace,
				$route[0],
				array(
					array(
						'methods' => 'GET',
						'callback' => array($this, $route[1]),
						# Public read, matching the WPGraphQL delivery (which has
						# no auth gate) and the other public GET endpoints in this
						# file. Only render-facing values are served; the surface
						# itself refuses non-public objects.
						'permission_callback' => '__return_true' // Public access
					),
					'schema' => array($this, 'get_headless_seo_schema'),
				)
			);
		}

		# The two llms.txt document routes: site-level documents rather than
		# object payloads, so they carry their own schema and their own
		# fail-closed funnel, but the same registration gate, method and
		# public-read permission as the six above. llms.txt is public marketing
		# data, the same class of content as the sitemap.
		$llms_routes = array(
			array('seo/llms-txt', 'get_headless_seo_llms_txt'),
			array('seo/llms-full-txt', 'get_headless_seo_llms_full_txt'),
		);

		foreach ($llms_routes as $route) {
			register_rest_route(
				$this::namespace,
				$route[0],
				array(
					array(
						'methods' => 'GET',
						'callback' => array($this, $route[1]),
						'permission_callback' => '__return_true' // Public access
					),
					'schema' => array($this, 'get_headless_llms_schema'),
				)
			);
		}
	}

	/**
	 * SEO payload for one post, over REST.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_headless_seo_post($request)
	{
		return $this->headless_seo_response('post', (int) $request->get_param('id'));
	}

	/**
	 * SEO payload for one taxonomy term archive, over REST.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_headless_seo_term($request)
	{
		return $this->headless_seo_response('term', (int) $request->get_param('id'));
	}

	/**
	 * SEO payload for one author archive, over REST.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_headless_seo_author($request)
	{
		return $this->headless_seo_response('author', (int) $request->get_param('id'));
	}

	/**
	 * SEO payload for one post type's archive, over REST.
	 *
	 * `post` is answered by the blog index entry point, mirroring the GraphQL
	 * ContentType routing: the surface refuses `post` as an archive type (its
	 * listing is the blog index), and the two delivery surfaces must not
	 * disagree on the same question.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_headless_seo_post_type($request)
	{
		$post_type = (string) $request->get_param('post_type');

		return $this->headless_seo_response($post_type === 'post' ? 'blog_index' : 'post_type', $post_type);
	}

	/**
	 * SEO payload for the site front page, over REST.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_headless_seo_home()
	{
		return $this->headless_seo_response('home', '');
	}

	/**
	 * SEO payload for the blog index when a static page holds it, over REST.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_headless_seo_posts_page()
	{
		return $this->headless_seo_response('posts_page', '');
	}

	/**
	 * The llms.txt document, over REST.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_headless_seo_llms_txt()
	{
		return $this->headless_llms_response(false);
	}

	/**
	 * The llms-full.txt document, over REST.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_headless_seo_llms_full_txt()
	{
		return $this->headless_llms_response(true);
	}

	/**
	 * Serve one llms.txt document request, fail-closed.
	 *
	 * The document analogue of headless_seo_response(): every failure — the
	 * mode off, the feature disabled, an empty generation, a resolution that
	 * threw — becomes the same 404. Never a 500, never a partial document.
	 *
	 * The response is a one-field envelope rather than raw text so the
	 * document arrives as JSON like every other route in this namespace; a
	 * frontend serves it at its own /llms.txt route as text/plain.
	 *
	 * @param bool $full True for llms-full.txt.
	 * @return WP_REST_Response|WP_Error
	 */
	private function headless_llms_response($full)
	{
		try {
			$document = $this->headless_llms_document($full);
		} catch (Throwable $e) {
			$this->log_headless_seo_failure($full ? 'llms_full_txt' : 'llms_txt', $e);
			$document = null;
		}

		if (!is_string($document) || $document === '') {
			return new WP_Error(
				'rest_seo_not_found',
				esc_html__('No llms.txt document is available for this site.', 'metasync'),
				array('status' => 404)
			);
		}

		return rest_ensure_response(array('content' => $document));
	}

	/**
	 * Resolve the llms.txt document for a headless request.
	 *
	 * The single point where the REST transport meets the document resolver.
	 * Every gate — headless active, feature enabled, full-variant switch, URL
	 * rehosting — lives in the generator method both transports share, so the
	 * REST and WPGraphQL deliveries cannot drift.
	 *
	 * @param bool $full True for llms-full.txt.
	 * @return string|null
	 */
	protected function headless_llms_document($full)
	{
		if (!class_exists('Metasync_Llms_Txt_Generator')) {
			return null;
		}

		return (new Metasync_Llms_Txt_Generator())->get_headless_document($full);
	}

	/**
	 * The response schema for the llms.txt document routes.
	 *
	 * @return array
	 */
	public function get_headless_llms_schema()
	{
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'metasync_headless_llms_txt',
			'type'       => 'object',
			'properties' => array(
				'content' => array(
					'description' => 'The llms.txt (or llms-full.txt) document, ready to serve as text/plain. Every URL in it is on the public frontend domain.',
					'type'        => 'string',
					'context'     => array('view'),
					'readonly'    => true,
				),
			),
		);
	}

	/**
	 * Serve one headless SEO request, fail-closed.
	 *
	 * Every headless SEO callback funnels through here so the failure shape is
	 * one answer rather than six: a payload the surface refused or could not
	 * produce, and anything that threw mid-resolution, all become the same 404 —
	 * the REST analogue of the GraphQL field resolving to null, which withholds
	 * the data rather than exposing an error to the caller. Never a 500, never
	 * a partial payload.
	 *
	 * Shaping runs inside the guard, not after it: the payload class and this
	 * one are separate files in the same auto-update, and a request landing
	 * between the two copies must degrade to the 404, not fatal on an undefined
	 * method. (The registration gate defends the same window against a missing
	 * config class; this defends it against a stale payload class.)
	 *
	 * @param string $kind  Which surface entry point: post, term, author,
	 *                      post_type, blog_index, home or posts_page.
	 * @param mixed  $param Route argument already narrowed by the path regex.
	 * @return WP_REST_Response|WP_Error
	 */
	private function headless_seo_response($kind, $param)
	{
		try {
			$payload = $this->headless_seo_payload($kind, $param);
			$payload = $this->headless_seo_live_refresh($kind, $param, $payload);
			$data = $payload instanceof Metasync_Headless_Seo_Data ? $payload->to_delivery_shape() : null;
		} catch (Throwable $e) {
			$this->log_headless_seo_failure($kind, $e);
			$data = null;
		}

		if ($data === null) {
			return new WP_Error(
				'rest_seo_not_found',
				esc_html__('No SEO payload is available for this object.', 'metasync'),
				array('status' => 404)
			);
		}

		return rest_ensure_response($data);
	}

	/**
	 * Resolve the payload for one headless SEO request.
	 *
	 * The single point where the REST transport meets the resolver surface, one
	 * case per surface entry point. No resolution logic lives here — the surface
	 * owns precedence, visibility and URL rehosting, and refusing non-public or
	 * unknown objects is its job, returning null for both. Which entry point a
	 * route names is decided by the callback above, not here, so the routing
	 * stays observable from outside this class.
	 *
	 * @param string $kind  Which surface entry point: post, term, author,
	 *                      post_type, blog_index, home or posts_page.
	 * @param mixed  $param Post/term/user id or post type name.
	 * @return Metasync_Headless_Seo_Data|null
	 */
	protected function headless_seo_payload($kind, $param)
	{
		switch ($kind) {
			case 'post':
				return Metasync_Headless_Seo_Surface::for_post((int) $param);
			case 'term':
				return Metasync_Headless_Seo_Surface::for_term((int) $param);
			case 'author':
				return Metasync_Headless_Seo_Surface::for_author((int) $param);
			case 'post_type':
				return Metasync_Headless_Seo_Surface::for_post_type_archive($param);
			case 'blog_index':
				return Metasync_Headless_Seo_Surface::for_blog_index();
			case 'home':
				return Metasync_Headless_Seo_Surface::for_home_page();
			case 'posts_page':
				return Metasync_Headless_Seo_Surface::for_posts_page();
		}

		return null;
	}

	/**
	 * Give one stored payload the request-driven refresh the GraphQL post and
	 * term resolvers already get, before it is shaped for the response.
	 *
	 * Scope is decided by the payload, not the route: a home, posts-page or
	 * blog-index payload backed by a static page carries the page's id in
	 * object_id, so those routes gain the behaviour through the same check a
	 * post route passes, while the storage-less variants — a posts-on-front
	 * homepage, author archives, post-type archives — read live WordPress
	 * state and pass through untouched whatever route asked.
	 *
	 * Every guard stays inside the job: the staleness fast-path returns before
	 * any network when the stored values are fresh, and the rate limit,
	 * per-object lock, circuit breaker and API backoff bound the rest. Only
	 * OUTCOME_REFRESHED re-resolves; every other outcome serves the stored
	 * payload, and which one it was is ours to know, not the caller's.
	 *
	 * @param string                          $kind    Which route asked.
	 * @param mixed                           $param   Route argument.
	 * @param Metasync_Headless_Seo_Data|null $payload Stored payload as resolved.
	 * @return Metasync_Headless_Seo_Data|null The payload to serve.
	 */
	protected function headless_seo_live_refresh($kind, $param, $payload)
	{
		if (!$this->headless_live_refresh_available($payload)) {
			return $payload;
		}

		$type = (string) $payload->get('object_type');
		$id = (int) $payload->get('object_id');

		if ($type === 'home' || $type === 'posts_page') {
			# The root shapes' storage lives on the backing page, and the job
			# addresses that page as a post — the same translation the GraphQL
			# root fields make through answer('post', <page id>).
			$type = 'post';
		}

		$taxonomy = $type === 'term' ? (string) $payload->get('object_sub_type') : null;
		$started = microtime(true);

		try {
			$outcome = $this->headless_refresh_one($type, $id, $taxonomy);
		} catch (Throwable $e) {
			$this->log_headless_seo_failure('refresh:' . $kind, $e);

			return $payload;
		}

		if ($outcome !== Metasync_Headless_Refresh_Job::OUTCOME_FRESH) {
			# The same bookkeeping the GraphQL delivery keeps: every outcome
			# that did work (or tried and failed) leaves a history row, so a
			# REST-triggered refresh is as observable as a GraphQL-triggered
			# one. FRESH skipped before any work, and is skipped here for the
			# same reason — it would be a row per request on a healthy site.
			$this->headless_record_refresh(
				$type,
				$id,
				$outcome,
				(int) round((microtime(true) - $started) * 1000)
			);
		}

		if ($outcome !== Metasync_Headless_Refresh_Job::OUTCOME_REFRESHED) {
			return $payload;
		}

		// The re-read below must see the write the refresh just made, so drop
		// this object's per-request memo first — the same per-object
		// invalidation the GraphQL transport performs before its re-read
		// (Metasync_Headless_Graphql::refresh_then_publish()). Without it the
		// response carries the payload resolved before the write.
		Metasync_Headless_Seo_Surface::forget($type, $id);

		$reread = $this->headless_seo_payload($kind, $param);

		return $reread instanceof Metasync_Headless_Seo_Data ? $reread : $payload;
	}

	/**
	 * Whether the request-driven refresh step may run for this payload.
	 *
	 * The class_exists leg covers the auto-update window between this file and
	 * the job's, the same window the registration gate defends. The filter is
	 * the REST transport's kill-switch, symmetric to the GraphQL class's
	 * metasync_headless_graphql_live_refresh.
	 *
	 * @param mixed $payload
	 * @return bool
	 */
	private function headless_live_refresh_available($payload)
	{
		if (!($payload instanceof Metasync_Headless_Seo_Data)
			|| !class_exists('Metasync_Headless_Refresh_Job')) {
			return false;
		}

		$type = (string) $payload->get('object_type');
		$id = (int) $payload->get('object_id');

		if (($type !== 'post' && $type !== 'term' && $type !== 'home' && $type !== 'posts_page') || $id <= 0) {
			return false;
		}

		return (bool) apply_filters('metasync_headless_rest_live_refresh', true);
	}

	/**
	 * Refresh one object, the single point where the REST transport calls the job.
	 *
	 * A seam for the same reason as the GraphQL class's refresh_one(): the
	 * transport tests drive the trigger without a live OTTO round trip, and
	 * the timeout matches that path's 2 seconds.
	 *
	 * @param string      $type     'post' or 'term'.
	 * @param int         $id       WordPress object ID.
	 * @param string|null $taxonomy Taxonomy name, terms only.
	 * @return string One of the job's OUTCOME_* constants.
	 */
	protected function headless_refresh_one($type, $id, $taxonomy)
	{
		return Metasync_Headless_Refresh_Job::refresh_single_object($type, (int) $id, $taxonomy, 2);
	}

	/**
	 * Record one REST-triggered refresh in the shared history table.
	 *
	 * A seam for the same reason as headless_refresh_one(): the transport
	 * tests observe the row without a database, and the real call is
	 * Throwable-safe by construction (the facade catches its own). The
	 * class_exists leg covers the auto-update window between this file and
	 * the history class's, the same window the availability gate defends.
	 *
	 * @param string $type       'post' or 'term'.
	 * @param int    $id         WordPress object ID.
	 * @param string $outcome    One of the job's OUTCOME_* constants.
	 * @param int    $duration_ms Wall-clock duration of the refresh attempt.
	 * @return void
	 */
	protected function headless_record_refresh($type, $id, $outcome, $duration_ms)
	{
		if (!class_exists('Metasync_Headless_Refresh_History')) {
			return;
		}

		Metasync_Headless_Refresh_History::record(
			$type,
			(int) $id,
			$outcome,
			Metasync_Headless_Refresh_History::reason_for($outcome),
			(int) $duration_ms,
			1
		);
	}

	/**
	 * Record a headless SEO REST failure without surfacing it to the caller.
	 *
	 * Wrapped for the same reason the GraphQL delivery wraps its logging: this
	 * runs inside a catch block, and a logger that fails would send the original
	 * exception straight on as a 500 — the one thing this route set must never
	 * do. Losing a log line is survivable; withholding the payload is the
	 * intended behaviour, breaking the request is not.
	 *
	 * @param string    $kind Which route failed.
	 * @param Throwable $e
	 * @return void
	 */
	private function log_headless_seo_failure($kind, $e)
	{
		try {
			if (!class_exists('Metasync_Error_Logger')) {
				return;
			}

			Metasync_Error_Logger::log(
				Metasync_Error_Logger::CATEGORY_HEADLESS_DELIVERY,
				Metasync_Error_Logger::SEVERITY_WARNING,
				'Headless REST SEO route failed for ' . $kind,
				array(
					'kind'      => $kind,
					'exception' => $e->getMessage(),
				)
			);
		} catch (Throwable $ignored) {
			return;
		}
	}

	/**
	 * The response schema for the headless SEO routes.
	 *
	 * Describes the 18-field public delivery shape the routes serve — the same
	 * set the WPGraphQL metasyncSeo field exposes — so an OPTIONS request or
	 * schema explorer sees what the routes actually return rather than the
	 * generic post schema the write endpoints use.
	 *
	 * @return array
	 */
	public function get_headless_seo_schema()
	{
		$string_field = static function ($description) {
			return array(
				'description' => $description,
				'type'        => 'string',
				'context'     => array('view'),
				'readonly'    => true,
			);
		};

		$fields = array(
			'title'              => 'Document title.',
			'description'        => 'Meta description.',
			'keywords'           => 'Focus keyword or keywords.',
			'canonical'          => 'Canonical URL, on the public frontend domain.',
			'robots'             => 'Robots directives, ready for a meta robots tag.',
			'ogTitle'            => 'og:title.',
			'ogDescription'      => 'og:description.',
			'ogImage'            => 'og:image URL.',
			'ogUrl'              => 'og:url. Always the same value as canonical.',
			'ogType'             => 'og:type.',
			'ogSiteName'         => 'og:site_name.',
			'ogLocale'           => 'og:locale.',
			'twitterCard'        => 'twitter:card type.',
			'twitterTitle'       => 'twitter:title.',
			'twitterDescription' => 'twitter:description.',
			'twitterImage'       => 'twitter:image URL.',
		);

		$properties = array();
		foreach ($fields as $name => $description) {
			$properties[$name] = $string_field($description);
		}

		# schema then publicUrl, in the exact order the delivery shape emits
		# them, so the route schema reads like the response it describes.
		$properties['schema'] = array(
			'description' => 'JSON-LD for this object, serialised. Render verbatim inside an application/ld+json script tag.',
			'type'        => array('string', 'null'),
			'context'     => array('view'),
			'readonly'    => true,
		);

		$properties['publicUrl'] = $string_field('URL this object is served from on the public frontend.');

		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'metasync_headless_seo',
			'type'       => 'object',
			'properties' => $properties,
		);
	}


	/**
	 * Get post data endpoint
	 * Accepts post_id or post_url and returns post details
	 * Only returns data for post type 'post'
	 */
	public function get_post_data($request) {
		$get_data = $request->get_params();
		$post_id = null;
		$post = null;

		# Fetch post
		if (!empty($get_data['post_id'])) {
			$post_id = intval($get_data['post_id']);
			$post = get_post($post_id);
		} elseif (!empty($get_data['post_url'])) {
			$post_id = url_to_postid(sanitize_url($get_data['post_url']));
			if ($post_id > 0) {
				$post = get_post($post_id);
			}
		}

		# Check if post exists
		if (!$post || $post_id <= 0) {
			return new WP_REST_Response(array('error' => 'no blog post found'), 404);
		}

		# Check if post type is 'post', return error if not
		if ($post->post_type !== 'post') {
			return new WP_REST_Response(array('error' => 'only post type is supported'), 400);
		}

		# Render content
  		$post_content = $post->post_content;
		if (strpos($post_content, '[et_pb_') !== false) {
			# Load Divi modules if available
			if (function_exists('et_builder_add_main_elements')) {
				et_builder_add_main_elements();
			}
			# Render Divi content to HTML
			if (function_exists('et_builder_render_layout')) {
				$post_content = et_builder_render_layout($post_content);
			} else {
				$post_content = 'Divi render function not found';
			}
		} else {
			# Standard WP content filter
			$post_content = apply_filters('the_content', $post_content);
		}

		# Get featured image URL (full size, or null)
        $featured_image = null;
        if (has_post_thumbnail($post_id)) {
            $featured_image = [
                'url'  => get_the_post_thumbnail_url($post_id, 'full'),
                'id'   => get_post_thumbnail_id($post_id),
                'alt'  => get_post_meta(get_post_thumbnail_id($post_id), '_wp_attachment_image_alt', true) ?: ''
            ];
        }

		# Get post categories
		$categories = get_the_category($post_id);
		$category_names = array();
		if (!empty($categories)) {
			foreach ($categories as $category) {
				$category_names[] = $category->name;
			}
		}

		# Prepare response data
		$response_data = array(
			'post_content' => $post_content,
			'post_title' => $post->post_title,
			'post_status' => $post->post_status,
			'otto_ai_page' => get_post_meta($post_id, '_metasync_otto_ai_page', true) === 'yes',
			'comment_status' => $post->comment_status,
			'permalink' => get_permalink($post_id),
			'is_landing_page' => class_exists('Metasync_Template') ? get_page_template_slug($post_id) === Metasync_Template::TEMPLATE_NAME : false,
			'post_categories' => $category_names,
			'post_id' => $post_id,
			'post_type' => $post->post_type,
			'post_parent' => $post->post_parent,
			'featured_image'   => $featured_image
		);

		return rest_ensure_response($response_data);
	}

	/**
	 * Get OTTO SSR status endpoint
	 * Public endpoint to check if OTTO Server Side Rendering is enabled
	 * 
	 * @param WP_REST_Request $request Request object
	 * @return WP_REST_Response Response with active status
	 */
	public function get_otto_ssr_status($request) {
		# OTTO SSR is always enabled by default
		# Prepare response - always return active as true
		$response_data = array(
			'active' => 'true'
		);
		
		return rest_ensure_response($response_data);
	}

	/**
	 * Set OTTO SSR status endpoint
	 * Authenticated endpoint to activate or deactivate OTTO Server Side Rendering
	 * 
	 * @param WP_REST_Request $request Request object
	 * @return WP_REST_Response Response with updated active status
	 */
	public function set_otto_ssr_status($request) {
		# OTTO SSR is always enabled by default - this endpoint is kept for backwards compatibility
		# Prepare response - SSR is always active
		$response_data = array(
			'active' => 'true',
			'message' => 'OTTO SSR is always enabled by default.',
			'success' => true
		);
		
		return rest_ensure_response($response_data);
	}

	/**
	 * Get OTTO Configuration Status endpoint
	 * Public endpoint to check if OTTO is active and API Key/UUID are correctly set
	 * 
	 * @param WP_REST_Request $request Request object
	 * @return WP_REST_Response Response with configuration status
	 */
	public function get_otto_config_status($request) {
		# Get MetaSync options
		$metasync_options = get_option('metasync_options');
		$general_options = $metasync_options['general'] ?? array();
		
		# OTTO SSR is always enabled by default
		$is_otto_active = true;
		
		# Check if API Key is set (not empty)
		$api_key = $general_options['searchatlas_api_key'] ?? '';
		$has_api_key = !empty($api_key);
		
		# Check if UUID is set (not empty)
		$otto_uuid = $general_options['otto_pixel_uuid'] ?? '';
		$has_uuid = !empty($otto_uuid);
		
		# Determine if fully configured (API key and UUID set - SSR always active)
		$is_configured = $has_api_key && $has_uuid;
		
		# Granular status for backend messaging (PR1: heartbeat reliability)
		if ($has_api_key && $has_uuid) {
			$status = 'configured';
		} elseif ($has_api_key && !$has_uuid) {
			$status = 'plugin_active_sso_partial';
		} else {
			$status = 'plugin_active_no_sso';
		}
		
		# Plugin version and timestamps (ISO 8601 UTC where set)
		$plugin_version = defined('METASYNC_VERSION') ? METASYNC_VERSION : 'unknown';
		$_throttle = Metasync::get_heartbeat_throttle();
		$last_heartbeat_at = $_throttle['last_heartbeat_at'] ?? ($general_options['last_heartbeat_at'] ?? null);
		$sso_completed_at = $general_options['sso_completed_at'] ?? null;
		
		# Prepare response (backward compatible + new fields)
		$response_data = array(
			'status' => $status,
			'configured' => $is_configured,
			'otto_active' => $is_otto_active,
			'has_api_key' => $has_api_key,
			'has_uuid' => $has_uuid,
			'otto_uuid' => $has_uuid ? $otto_uuid : null,
			'plugin_version' => $plugin_version,
			'last_heartbeat_at' => $last_heartbeat_at,
			'sso_completed_at' => $sso_completed_at,
		);

		$response = rest_ensure_response($response_data);

		# Public unauthenticated GET: page caches and CDNs will happily serve a
		# stale copy to OTTO's installer poll and pin a pre-connect state for the
		# cache's whole TTL. Forbid intermediary storage so every poll reads live
		# option state.
		$response->header('Cache-Control', 'no-store');

		return $response;
	}

	/**
	 * Permission callback for the OTTO gateway zero-touch connect route.
	 *
	 * The gateway authenticates with the customer's WordPress Application
	 * Password, which WordPress resolves to a real authenticated user before
	 * any permission callback runs. Only administrators may bind the site to a
	 * Search Atlas project — the same capability bar the wp-admin Connect page
	 * enforces.
	 *
	 * The plugin's own rest_authorization_middleware is deliberately NOT used
	 * here: it compares the Search Atlas plugin API key, a secret this site
	 * does not have yet (the plugin is by definition not connected), so every
	 * legitimate gateway call would 401.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return true|WP_Error True when the caller may bind the site.
	 */
	public function otto_gateway_connect_permission_check($request = null)
	{
		if (!function_exists('current_user_can') || !current_user_can('manage_options')) {
			return new WP_Error(
				'metasync_gateway_connect_forbidden',
				__('Only a WordPress administrator can connect this site to Search Atlas.', 'metasync'),
				array('status' => 403)
			);
		}

		return true;
	}

	/**
	 * OTTO gateway zero-touch connect: exchange a one-time CA token for the
	 * staged connect payload and persist it.
	 *
	 * Request body: { "token": "<one-time CA token>", "expected_uuid": "<optional OTTO project uuid>" }.
	 *
	 * State machine, in order:
	 *  - configured + expected_uuid matches (or is absent) -> 200, idempotent,
	 *    returns the otto_config_status shape; nothing is redeemed or written;
	 *  - configured + different expected_uuid -> 409 already_configured with the
	 *    existing uuid; nothing is redeemed or written (a second token would be
	 *    wasted and the conflict belongs to the customer, not the installer);
	 *  - otherwise -> redeem the token against the CA pull endpoint. A ready
	 *    payload is validated by the same validator the push callback uses and
	 *    stored via mark_searchatlas_nonce_used(), which fires the immediate
	 *    heartbeat. Any non-ready answer is terminal (the CA row burns on first
	 *    claim): 422 redeem_failed tells the installer to fall back to the
	 *    manual "Finish in WordPress" step.
	 *
	 * A non-authenticated or non-admin caller never reaches this handler. A
	 * best-effort in-flight guard below additionally narrows the window for
	 * overlapping installer retries: it is a check-then-set on an option, not a
	 * hard mutex, and it is released when the request ends - its job is to make
	 * accidental double-fire the rare path, not to rate-limit a determined one
	 * (the admin-capability requirement already bounds abuse).
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_otto_gateway_connect($request)
	{
		$lock_option = 'metasync_gateway_connect_lock';
		$locked_at = (int) get_option($lock_option, 0);
		$lock_fresh = $locked_at > 0 && (time() - $locked_at) < 60;
		if ($lock_fresh) {
			return new WP_Error(
				'metasync_gateway_connect_busy',
				__('A connect attempt is already in progress. Try again in a minute.', 'metasync'),
				array('status' => 429)
			);
		}
		if ($locked_at > 0) {
			update_option($lock_option, time());
		} else {
			add_option($lock_option, time(), '', false);
		}

		try {
			$general = Metasync::get_option('general') ?? array();
			$existing_key = !empty($general['searchatlas_api_key']);
			$existing_uuid = isset($general['otto_pixel_uuid']) ? (string) $general['otto_pixel_uuid'] : '';

			$body = $request->get_json_params();
			$expected_uuid = isset($body['expected_uuid']) ? strtolower(trim((string) $body['expected_uuid'])) : '';

			if ($existing_key && $existing_uuid !== '') {
				if ($expected_uuid === '' || $expected_uuid === strtolower($existing_uuid)) {
					# Already connected to this project: nothing to redeem. The
					# 200 is idempotent so an installer retry after a lost
					# response is harmless.
					return $this->get_otto_config_status($request);
				}
				return new WP_Error(
					'metasync_gateway_connect_already_configured',
					__('This site is already connected to a different Search Atlas project.', 'metasync'),
					array('status' => 409, 'otto_uuid' => $existing_uuid)
				);
			}

			$token = isset($body['token']) ? (string) $body['token'] : '';
			# CA mints urlsafe tokens; a tighter charset check here keeps
			# header-injection-shaped junk from ever reaching wp_remote_*.
			# The D modifier rejects a trailing newline ($ must match the very
			# end of the string, not the last line).
			if (!preg_match('/^[A-Za-z0-9\-_]{32,512}$/D', $token)) {
				return new WP_Error(
					'metasync_gateway_connect_bad_token',
					__('The connect token is missing or malformed.', 'metasync'),
					array('status' => 422)
				);
			}

			$pull = Metasync_Connect_Manager::instance()->redeem_gateway_connect_token($token);
			$pull_status = (is_array($pull) && isset($pull['status'])) ? $pull['status'] : '';
			if ($pull_status !== 'ready') {
				return new WP_Error(
					'metasync_gateway_connect_redeem_failed',
					__('The connect token could not be redeemed. Finish connecting in WordPress.', 'metasync'),
					array('status' => 422)
				);
			}

			$connect = isset($pull['connect']) && is_array($pull['connect']) ? $pull['connect'] : array();
			$validated = $this->extract_and_validate_searchatlas_params($connect);
			if (is_wp_error($validated)) {
				return new WP_Error(
					'metasync_gateway_connect_invalid_payload',
					__('The staged connection payload failed validation.', 'metasync'),
					array('status' => 422)
				);
			}

			# The staged payload belongs to the project the installer named.
			# CA binds them at mint time, but this is the single point where a
			# staging bug could write another project's identity onto the site,
			# so the route refuses the mismatch itself instead of trusting it.
			if ($expected_uuid !== '' && strtolower((string) $validated['uuid']) !== $expected_uuid) {
				return new WP_Error(
					'metasync_gateway_connect_uuid_mismatch',
					__('The staged connection payload belongs to a different project.', 'metasync'),
					array('status' => 422)
				);
			}

			# No wp-admin page has ever loaded on this site, so the auth token
			# the immediate heartbeat signs itself with may not exist yet. The
			# connect manager's ensure path would do the same; call the static
			# primitives directly to keep this handler free of admin-page deps.
			if (Metasync::get_plugin_auth_token() === '') {
				Metasync::store_plugin_auth_token(wp_generate_password(32, false, false));
			}

			$stored = $this->mark_searchatlas_nonce_used(
				$token,
				$validated['api_key'],
				$validated['uuid'],
				$validated['status_code'],
				$validated['is_whitelabel'],
				$validated['whitelabel_domain'],
				$validated['whitelabel_logo'],
				$validated['whitelabel_company_name'],
				$validated['whitelabel_otto']
			);

			if (!$stored) {
				return new WP_Error(
					'metasync_gateway_connect_store_failed',
					__('The connection payload could not be stored.', 'metasync'),
					array('status' => 500)
				);
			}

			# The shared storage helper reports success even when the options
			# write failed (it only logs), and this redeem is single-shot: the
			# CA row is already burned. Confirm the key really landed before
			# telling the installer this site is configured, so a silent write
			# failure surfaces as a 500 and falls back to the manual step
			# instead of installing a "configured" site with no credentials.
			$general_after = Metasync::get_option('general') ?? array();
			# Both halves must land: a partial site (key set, uuid empty) enters
			# this redeem to be COMPLETED, so verifying only the key would let a
			# silent uuid write failure answer 200 while the site stays
			# plugin_active_sso_partial.
			if (empty($general_after['searchatlas_api_key']) || empty($general_after['otto_pixel_uuid'])) {
				return new WP_Error(
					'metasync_gateway_connect_store_failed',
					__('The connection payload could not be stored.', 'metasync'),
					array('status' => 500)
				);
			}

			return $this->get_otto_config_status($request);
		} finally {
			delete_option($lock_option);
		}
	}

	/**
	 * Get Plugin Version endpoint
	 * Public endpoint that returns the active plugin version
	 * 
	 * @param WP_REST_Request $request Request object
	 * @return WP_REST_Response Response with version information
	 * @since 2.5.15
	 */
	public function get_plugin_version($request) {
		# Get the plugin version from the constant
		$plugin_version = defined('METASYNC_VERSION') ? METASYNC_VERSION : 'unknown';
		
		# Get plugin name and other metadata
		$plugin_name = Metasync::get_effective_plugin_name();
		$plugin_slug = 'metasync';
		
		# Get plugin file path to retrieve additional metadata if needed
		$plugin_file = plugin_dir_path(dirname(__FILE__)) . 'metasync.php';
		$plugin_data = array();
		
		if (file_exists($plugin_file) && function_exists('get_plugin_data')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			$plugin_data = get_plugin_data($plugin_file, false, false);
		}
		
		# Prepare response
		$response_data = array(
			'version' => $plugin_version,
			'plugin_name' => $plugin_name,
			'plugin_slug' => $plugin_slug,
			'wordpress_version' => get_bloginfo('version'),
			'php_version' => PHP_VERSION,
			'plugin_uri' => !empty($plugin_data['PluginURI']) ? $plugin_data['PluginURI'] : '',
			'author' => !empty($plugin_data['Author']) ? $plugin_data['Author'] : 'Search Atlas',
			'author_uri' => !empty($plugin_data['AuthorURI']) ? $plugin_data['AuthorURI'] : 'https://searchatlas.com',
		);
		
		return rest_ensure_response($response_data);
	}
	
	public function post_categories() {
		$categories = get_categories(array(
			'hide_empty' => false,
		));
	
		$categories = array_map(function($category) {
			return [
				'id' => $category->term_id,
				'name' => $category->name,
				'parent' => $category->parent,
			];
		}, $categories);
	
		$hierarchy = $this->build_category_hierarchy($categories);
	
		return new WP_REST_Response($hierarchy, 200);
	}
	
	public function build_category_hierarchy($categories, $parentId = 0) {
		$result = [];
		foreach ($categories as $category) {
			if ($category['parent'] == $parentId) {
				$children =  $this->build_category_hierarchy($categories, $category['id']);
				if ($children) {
					$category['children'] = $children;
				}
				$result[] = $category;
			}
		}
		return $result;
	}
	
	public function get_errorlogs()
	{
		$get_data = metasync_sanitize_input_array($_GET); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- REST route authenticated by API key, not cookies
		if (!isset($get_data['limit']))
			return false;
		$limit = sanitize_text_field($get_data['limit']) ?? null;

		require_once plugin_dir_path(__DIR__) . 'includes/class-metasync-errorlogs.php';

		$errorLogClass = new ErrorLog();
		$response = $errorLogClass->getParsedLogFile();

		if (!empty($response)) {
			// "all" and -1 mean the whole log. A numeric limit arrives as a
			// string from the query string; array_slice() would TypeError on it.
			$return_all = ($limit === 'all' || (is_numeric($limit) && (int) $limit === -1));
			if ($return_all) {
				$logsToReturn = $response;
			} elseif (is_numeric($limit) && (int) $limit === 0) {
				$logsToReturn = array();
			} elseif (is_numeric($limit)) {
				$logsToReturn = array_slice($response, -abs((int) $limit));
			} else {
				$logsToReturn = $response;
			}

			// Reverse the order of the logs
			$logsToReturn = array_reverse($logsToReturn);

			return rest_ensure_response($logsToReturn);
		}
	}





	

	
	/*
		Added $landing_page_option variable and set default value false to check 
		if metasync_upload_post_content is called for set_landing_page by following function that are below
		# create_item
		# update_items
		Added $otto_enable variable and set default value false to check 
		if metasync_upload_post_content is called otto AI landing page by following function that are below
		# create_page
		# update_page
	*/
	/**
	 * Upload post content and convert to builder format
	 *
	 * This method now delegates to the new HTML to Builder Converter class
	 * for improved maintainability and CSS preservation.
	 *
	 * @param array $item Item data with 'post_content' key
	 * @param bool $landing_page_option Whether this is for a landing page
	 * @param bool $otto_enable Whether this is for Otto AI
	 * @return array Result with 'content' and optional builder meta data
	 */
	public function metasync_upload_post_content($item,$landing_page_option=false,$otto_enable=false)
	{
		// Load the new converter class
		require_once plugin_dir_path(dirname(__FILE__)) . 'custom-pages/class-metasync-html-to-builder-converter.php';
		$converter = new Metasync_HTML_To_Builder_Converter();

		// Delegate to converter's legacy method for backward compatibility
		return $converter->convert_legacy($item, $landing_page_option, $otto_enable);
	}

	public function metasync_handle_post_category($post_id, $post_categories, $append)
	{
		$post_categories = array_map('sanitize_text_field', $post_categories);
		$post_categories = wp_create_categories($post_categories, $post_id);
		wp_set_post_categories($post_id, $post_categories, $append);

		$categories = get_the_category($post_id);
		$fine_categories = array();
		foreach ($categories as $category) {
			$fine_categories[] = [
				"id" => $category->cat_ID,
				"name" => $category->name
			];
		}
		return $fine_categories;
	}

	public function metasync_set_post_tags($post_id, $post_tags, $append_tags)
	{
		$post_tags = array_map('sanitize_text_field', $post_tags);
		wp_set_post_tags($post_id, $post_tags, $append_tags);

		$tags = wp_get_post_tags(
			$post_id,
			array(
				'orderby' => 'name'
			)
		);

		$parse_tags = array();
		foreach ($tags as $tag) {
			$parse_tags[] = [
				"id" => $tag->term_id,
				"name" => $tag->name
			];
		}
		return $parse_tags;
	}

	public function metasync_handle_hero_image($post_id, $hero_image_url, $hero_image_alt_text)
	{
		$attachment_id = '';
		$hero_image_url = sanitize_url($hero_image_url);
		if (filter_var($hero_image_url, FILTER_VALIDATE_URL)) {
			$attachment_id = $this->common->upload_image_by_url($hero_image_url);
			if ($attachment_id) {
				set_post_thumbnail($post_id, $attachment_id);
			}
		}
		if (has_post_thumbnail($post_id) && isset($hero_image_alt_text) && !empty($hero_image_alt_text)) {
			$hero_image_id = get_post_thumbnail_id($post_id);
			update_post_meta($hero_image_id, '_wp_attachment_image_alt', $hero_image_alt_text);
		}
		return $attachment_id;
	}

	/**
	 * Remove a leading <h1> from post content when it duplicates the post title.
	 *
	 * Themes that render post_title as an H1 produce a duplicate heading when the
	 * synced body also opens with the title. Counterpart of the guard, which
	 * only prevents prepending a second H1 but never removes one supplied in the body.
	 *
	 * @param string $content Post body HTML
	 * @param string $title   Post title
	 * @return string Content without the duplicated leading H1
	 */
	private function strip_leading_title_h1($content, $title)
	{
		if (!is_string($content) || trim($content) === '' || trim((string) $title) === '') {
			return $content;
		}

		$trimmed = ltrim($content);
		if (!preg_match('/^<h1[^>]*>(.*?)<\/h1>\s*/is', $trimmed, $h1_match)) {
			return $content;
		}

		# Entity-decode both sides so "Mobility &amp; Recovery" matches "Mobility & Recovery"
		$h1_text = trim(html_entity_decode(wp_strip_all_tags($h1_match[1]), ENT_QUOTES | ENT_HTML5));
		$title_text = trim(html_entity_decode((string) $title, ENT_QUOTES | ENT_HTML5));
		if ($h1_text === '' || strcasecmp($h1_text, $title_text) !== 0) {
			return $content;
		}

		return substr($trimmed, strlen($h1_match[0]));
	}

	/**
	 * Decide whether the synced body should carry a prepended <h1> title.
	 *
	 * Replaces the unreliable 7-day hidden-post probe (title_in_headings) as the
	 * source of truth for the prepend decision. We only prepend when we have a
	 * POSITIVE, render-verified verdict that the active theme does NOT render the
	 * post title itself. When the verdict is unknown we default to NOT prepending,
	 * because a duplicate H1 (theme title + body title) is a worse, more visible
	 * defect than a one-time missing body title on the rare no-title theme. The
	 * verdict is learned per post-type by record_theme_title_verdict() after the
	 * first sync renders the real post.
	 *
	 * @param string $post_type Post type being synced
	 * @return bool True only when the theme is known to omit the title
	 */
	private function should_prepend_title($post_type)
	{
		$general = Metasync::get_option('general');
		if (isset($general['theme_renders_title'][$post_type])) {
			# Verdict known: prepend only when the theme does NOT render the title.
			return $general['theme_renders_title'][$post_type] === false;
		}
		# Unknown verdict: do not prepend (avoid duplicate H1).
		return false;
	}

	/**
	 * After a post is saved, render its live URL once and record whether
	 * the active theme outputs the post title in a heading. The verdict is cached
	 * per post-type so subsequent syncs skip the round-trip. Best-effort: any
	 * inconclusive fetch (non-200, cache/challenge page, wrong post) records
	 * nothing and is retried on the next sync.
	 *
	 * @param int    $post_id    Saved post ID
	 * @param string $permalink  Public permalink of the saved post
	 * @param string $post_title Post title to look for
	 * @param string $post_type  Post type (verdict cache key)
	 */
	private function record_theme_title_verdict($post_id, $permalink, $post_title, $post_type)
	{
		if (empty($permalink) || trim((string) $post_title) === '' || empty($post_type)) {
			return;
		}

		$general = Metasync::get_option('general');
		# Already learned for this post type — nothing to do.
		if (isset($general['theme_renders_title'][$post_type])) {
			return;
		}

		$verdict = $this->detect_theme_renders_title($permalink, (int) $post_id, $post_title);
		if ($verdict === null) {
			# Inconclusive fetch: do not poison the cache, retry next sync.
			return;
		}

		# Re-read to avoid clobbering concurrent option writes, then persist.
		$options = Metasync::get_option();
		if (!isset($options['general']) || !is_array($options['general'])) {
			$options['general'] = [];
		}
		if (!isset($options['general']['theme_renders_title']) || !is_array($options['general']['theme_renders_title'])) {
			$options['general']['theme_renders_title'] = [];
		}
		$options['general']['theme_renders_title'][$post_type] = $verdict;
		Metasync::set_option($options);
	}

	/**
	 * Fetch the rendered post and detect whether the theme outputs the
	 * title in a heading.
	 *
	 * @param string $permalink  Public permalink
	 * @param int    $post_id    Saved post ID (used to confirm we fetched the right page)
	 * @param string $post_title Title to look for
	 * @return bool|null True = theme renders the title; false = it does not;
	 *                   null = inconclusive (do not cache).
	 */
	private function detect_theme_renders_title($permalink, $post_id, $post_title)
	{
		# Cache-bust so a full-page cache (LiteSpeed, etc.) returns a fresh render
		# rather than a stale 404/challenge — the original cause of the bad verdict.
		$url = add_query_arg('metasync_nocache', (string) time(), $permalink);

		$response = wp_remote_get($url, array(
			'timeout'     => 10,
			'redirection' => 3,
			'sslverify'   => false,
			'headers'     => array(
				'Cache-Control' => 'no-cache',
				'Pragma'        => 'no-cache',
			),
		));

		if (is_wp_error($response)) {
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code($response);
		$html = wp_remote_retrieve_body($response);
		if ($code !== 200 || empty($html)) {
			return null;
		}

		# Confirm we actually rendered THIS post (WordPress emits these on body/article).
		# Without this a cached 404 or bot challenge would falsely record "omits".
		$is_our_post = (stripos($html, 'postid-' . $post_id) !== false)
			|| (stripos($html, 'page-id-' . $post_id) !== false)
			|| (stripos($html, 'id="post-' . $post_id . '"') !== false);
		if (!$is_our_post) {
			return null;
		}

		return $this->title_present_in_headings($html, $post_title);
	}

	/**
	 * Return true if $title appears within any heading (h1–h6) of $html.
	 *
	 * @param string $html  Rendered page HTML
	 * @param string $title Title text to match
	 * @return bool
	 */
	private function title_present_in_headings($html, $title)
	{
		$title = trim(html_entity_decode((string) $title, ENT_QUOTES | ENT_HTML5));
		if ($title === '' || !class_exists('DOMDocument')) {
			return false;
		}

		$dom = new DOMDocument();
		libxml_use_internal_errors(true);
		$dom->loadHTML($html);
		libxml_clear_errors();

		$xpath = new DOMXPath($dom);
		$headings = $xpath->query('//h1 | //h2 | //h3 | //h4 | //h5 | //h6');
		if ($headings === false) {
			return false;
		}

		foreach ($headings as $heading) {
			$heading_text = trim($heading->textContent);
			if ($heading_text !== '' && stripos($heading_text, $title) !== false) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Find a post this plugin created that has the given title.
	 *
	 * Only posts flagged metasync_post=yes are considered, so a customer's own
	 * page that happens to share the title is never picked up and overwritten.
	 *
	 * @param string $title     Post title to match exactly
	 * @param string $post_type Post type to search
	 * @return int|null Matching post ID, or null when there is none
	 */
	private function find_plugin_post_by_title($title, $post_type)
	{
		$query = new WP_Query(
			array(
				'post_type'      => $post_type,
				'title'          => $title,
				# Retry dedupe must see every status a normalized create can
				# produce — a private/future plugin post is still the same
				# article a platform retry is trying to update.
				'post_status'    => array('publish', 'draft', 'pending', 'private', 'future'),
				'meta_key'       => 'metasync_post',
				'meta_value'     => 'yes',
				'posts_per_page' => 2,
				'no_found_rows'  => true,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);

		// Never guess when duplicate flagged posts share a title.
		return 1 === count($query->posts) ? (int) $query->posts[0] : null;
	}

	/**
	 * Limit what a create call may change on a post it only matched by title.
	 *
	 * A title match is a guess, so it must never take a page offline or move
	 * its URL. A post that is live keeps its status, slug and parent. A post
	 * that has never been published may be published, and may take the
	 * requested slug because nothing links to it yet.
	 *
	 * @param array  $post_args       Arguments about to be passed to wp_update_post()
	 * @param string $existing_status Current status of the matched post
	 * @return array Arguments with any unsafe status/slug/parent change removed
	 */
	private function protect_title_matched_post(array $post_args, $existing_status)
	{
		if (!in_array($existing_status, array('draft', 'pending'), true)) {
			# Reparenting rewrites a live page's URL (/parent/child/ -> /child/),
			# so a live post keeps its parent for the same reason it keeps its
			# slug: the title match is only a guess about identity.
			unset($post_args['post_status'], $post_args['post_name'], $post_args['post_parent']);
			return $post_args;
		}

		if (isset($post_args['post_status']) && 'publish' !== $post_args['post_status']) {
			unset($post_args['post_status']);
		}

		return $post_args;
	}

	/**
	 * Normalize a requested post status to a WordPress-supported one.
	 *
	 * The platform can send "published" (past tense), which WordPress does not
	 * register. Storing it verbatim leaves the post in a state the frontend
	 * cannot serve (the URL 404s) while the API still reports it as published.
	 * Map the known alias and return null for anything unknown so the caller
	 * can report a real error instead of a phantom publish.
	 *
	 * @param string $status Requested status (already sanitized).
	 * @return string|null Supported status, or null when unknown.
	 */
	private function normalize_post_status($status)
	{
		$status = strtolower(trim((string) $status));
		if ($status === 'published') {
			$status = 'publish';
		}
		$supported = array('publish', 'draft', 'pending', 'private', 'future');
		return in_array($status, $supported, true) ? $status : null;
	}

	/**
	 * Whether a site administrator allowed Content Genius to update existing
	 * posts the plugin did not create (General settings > Content Genius).
	 *
	 * Off by default. Only the settings form writes it; the MCP settings tool
	 * and the sync API cannot, so a leaked API key cannot switch it on.
	 *
	 * @return bool
	 */
	private function is_unmanaged_update_allowed()
	{
		$general = Metasync::get_option('general');
		return is_array($general)
			&& filter_var($general['cg_update_existing_content'] ?? false, FILTER_VALIDATE_BOOLEAN);
	}

	/**
	 * Whether a post type may be published through the sync API.
	 *
	 * Unregistered names (e.g. "coord_bogus") would otherwise be stored
	 * verbatim, creating a phantom row that 404s on its permalink while
	 * the API reports success. Internal types (attachment, revision,
	 * nav_menu_item, and any non-public CPT) are not publishable content
	 * either. Public CPTs stay allowed. The decision uses the public flag,
	 * not whether the type is exposed on the REST API — plus a blocklist,
	 * because core registers attachment as public (its single views are
	 * publicly reachable), so the flag alone would let it through.
	 *
	 * @param string $type Requested post type (already sanitized).
	 * @return bool
	 */
	private function is_publishable_post_type($type)
	{
		if ($type === '') {
			return false;
		}
		# attachment and friends are internal storage types: never publishable,
		# whatever their public flag says. wp_update_post also coerces a post
		# converted to attachment down to "inherit", taking it off the site.
		$internal = array(
			'attachment',
			'revision',
			'nav_menu_item',
			'custom_css',
			'customize_changeset',
			'oembed_cache',
			'user_request',
			'wp_block',
			'wp_global_styles',
			'wp_navigation',
			'wp_template',
			'wp_template_part',
			'wp_font_family',
			'wp_font_face',
		);
		if (in_array($type, $internal, true)) {
			return false;
		}
		if (!post_type_exists($type)) {
			return false;
		}
		$object = get_post_type_object($type);
		return is_object($object) && !empty($object->public);
	}

	/**
	 * Purge page and edge caches for a URL after a publish-path write.
	 *
	 * A freshly published URL is often still cached as a 404 or a stale body,
	 * and the platform verifies the live page right after publishing, so the
	 * first fetch must be fresh. Purge failures must never fail the publish
	 * itself.
	 *
	 * @param string|false $permalink Live URL of the written post.
	 */
	private function purge_after_publish($permalink)
	{
		if (empty($permalink)) {
			return;
		}
		try {
			if (class_exists('Metasync_Cache_Purge')) {
				Metasync_Cache_Purge::purge_single_url($permalink);
			}
		} catch (Throwable $e) {
			error_log('MetaSync cache purge failed after publish: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
		}
		try {
			if (class_exists('Metasync_Edge_Cache_Purge')) {
				Metasync_Edge_Cache_Purge::purge(array($permalink));
			}
		} catch (Throwable $e) {
			error_log('MetaSync edge cache purge failed after publish: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
		}
	}

	public function create_item($request)
	{
		// Checking for type of object for response type
		$array_response = true;
		if (gettype($request) == "object")
			$array_response = false;

		// Getting JSON Params
		$request_data = array($request);
		if ($array_response == false) {
			$request_data = $request->get_json_params();

			# Payload-shape guard (REST path only). The contract is a JSON
			# array of post objects. A missing/invalid JSON body (null) or a
			# bare scalar cannot be processed at all, and a single post object
			# sent without the [ ] wrapper would otherwise be iterated value by
			# value, feeding plain strings into the per-item pipeline. Reject
			# both up front with a structured 400 — before any author switch,
			# content conversion or insert — mirroring updateItems.
			if (!is_array($request_data)) {
				return new WP_Error(
					'rest_post_invalid_payload',
					'createItem expects a JSON array of post objects, e.g. [{"post_title":"..."}].',
					array('status' => 400)
				);
			}
			if ($request_data !== array_values($request_data)) {
				foreach ($request_data as $top_level_value) {
					if (!is_array($top_level_value)) {
						return new WP_Error(
							'rest_post_invalid_payload',
							'createItem expects a JSON array of post objects; wrap a single post object in [ ].',
							array('status' => 400)
						);
					}
				}
			}
		}

		// Looping for payload for posts
		$respCreatePosts = array();
		foreach ($request_data as $index => $item) {
			# A malformed non-array item (a bare scalar in the JSON body) can
			# only be reported, never processed: every read and write below
			# assumes an array, and on PHP 8 the first offset write would
			# otherwise fatal the request mid-batch, after earlier items were
			# already mutated. Per-item error, batch continues — same contract
			# as the post_type guard below.
			if (!is_array($item)) {
				$respCreatePosts[$index] = array(
					'error' => 'rest_post_invalid_item',
					'message' => 'Each item in the publish payload must be a JSON object.',
					'post_title' => '',
				);
				continue;
			}
			# Reject unregistered and non-public types before ANY per-item work:
			# the author switch, content conversion and media sideloading below
			# must not run for an item that will never be written. An omitted or
			# empty type means "post", matching the insert payload further down.
			$requested_post_type = !empty($item['post_type']) ? sanitize_text_field($item['post_type']) : 'post';
			if (!$this->is_publishable_post_type($requested_post_type)) {
				$respCreatePosts[$index] = array(
					'error' => 'rest_post_invalid_post_type',
					'message' => sprintf('Unsupported post_type "%s". Only public post types can be published through the sync API.', $requested_post_type),
					'post_title' => isset($item['post_title']) ? sanitize_text_field($item['post_title']) : '',
				);
				continue;
			}

			$post_author = isset($item['post_author']) ? sanitize_text_field($item['post_author']) : '1';
			wp_set_current_user($post_author);
			$current_user = wp_get_current_user();
			$current_user_id = '1';
			if ($current_user->ID > 0) {
				$current_user_id = $current_user->ID;
			}

			$users = get_users(array('role__in' => array('author'), 'fields' => 'ids'));
			$post_author = $current_user_id;
			if (!empty($users)) {
				$key = array_rand($users);
				$post_author = $users[$key];
			}
			/*
			check if the create_item is called by set_landing_page function or not
			by doing this we will prevent html from going into builder page option
			*/
			$isOttoAiPage = !empty($item['otto_ai_page']) && filter_var($item['otto_ai_page'], FILTER_VALIDATE_BOOLEAN);
			$content = [];
			if(!isset($item['is_landing_page']) && !$isOttoAiPage && empty($item['style_data']) ){

				# Get Current Post type
				$current_post_type = isset($item['post_type']) ? sanitize_text_field($item['post_type']) : 'post';
				/**
				 * Check if current theme is Flatsome using SAVED theme info (not wp_get_theme())
				 * Theme info is saved by admin hooks, so no security triggers during REST API
				 */
				$metasync_general = Metasync::get_option('general');
				$theme_name = $metasync_general['current_theme_name'] ?? '';
				$theme_template = $metasync_general['current_theme_template'] ?? '';

				$is_flatsome_theme = false;
				if (!empty($theme_name) && stripos($theme_name, 'Flatsome') !== false) {
					$is_flatsome_theme = true;
				} elseif (!empty($theme_template) && stripos($theme_template, 'flatsome') !== false) {
					$is_flatsome_theme = true;
				}

				# Always strip a leading H1 that duplicates the title. The
				# theme renders post_title in its header on virtually every theme, so a
				# title H1 at the top of the body is a duplicate. Whether we then put one
				# back is decided by should_prepend_title() below.
				if (isset($item['post_title'])) {
					$item['post_content'] = $this->strip_leading_title_h1($item['post_content'], $item['post_title']);
				}

				# Skip title/image prepending for Flatsome (it displays them by default)
				if (!$is_flatsome_theme) {
					# Get the setting for the post template (feature-image detection)
					$title_and_feature_image = $this->append_content_if_missing_elements($current_post_type);

					# Prepend the feature image when the template does not already show it
					if(!$title_and_feature_image['image_in_content'] && !empty($item['hero_image_url'])){
						$item['post_content'] = '<img src="' . esc_url_raw($item['hero_image_url']) . '" />'.$item['post_content'] ;
					}

					# Only prepend the title H1 when the theme is render-verified to
					# omit it. Unknown verdict defaults to NOT prepending (see should_prepend_title).
					if(isset($item['post_title']) && $this->should_prepend_title($current_post_type)){
						$item['post_content'] = '<h1>'.$item['post_title'].'</h1>'.$item['post_content'] ;
					}
				}
				#  This will be used by create_page function
				$content = $this->metasync_upload_post_content($item,false,false);
			}elseif(isset($item['is_landing_page']) && $item['is_landing_page'] == true){
				$content = $this->metasync_upload_post_content($item,true); // This will be used by set_landing_page function
			}
			/*
			Check if the otto_ai_page is payload is set in the api or not.
			If it is please set the third parameter to true.
			*/
			if($isOttoAiPage && !empty($item['style_data'])){
				$content = $this->metasync_upload_post_content($item,true,true);
			}

			# Validate the status up front: an unregistered status (e.g. the
			# platform's "published") would be stored verbatim and the post
			# would 404 on the frontend while this API reports success.
			# An explicitly empty status means the same as an absent one.
			$post_status_requested = !empty($item['post_status']) ? sanitize_text_field($item['post_status']) : 'publish';
			$post_status_normalized = $this->normalize_post_status($post_status_requested);
			if ($post_status_normalized === null) {
				$respCreatePosts[$index] = array(
					'error' => 'rest_post_invalid_status',
					'message' => sprintf('Unsupported post_status "%s". Supported: publish, draft, pending, private, future.', $post_status_requested),
					'post_title' => isset($item['post_title']) ? sanitize_text_field($item['post_title']) : '',
				);
				continue;
			}

			$new_post = array(
				'post_author' => $post_author,
				'post_title' => sanitize_text_field($item['post_title']),
				'post_content' => ($content['content'] ?? '') ?  $content['content'] : ($item['post_content'] ?? ''),
				'post_excerpt' => isset($item['meta_description']) ? sanitize_text_field($item['meta_description']) : '',
				'post_type' => $requested_post_type,
				'post_status' => $post_status_normalized,
				'comment_status' => isset($item['comment_status']) ? sanitize_text_field($item['comment_status']) : 'open',
				'post_parent' =>  isset($item['post_parent']) ?$item['post_parent'] : 0
			);

			if (isset($item['post_author']) && !empty($item['post_author'])) {
				$new_post['post_author'] = sanitize_text_field($item['post_author']);
			}

			// adding custom permalink
			if (isset($item['permalink']) && !empty($item['permalink'])) {
				$new_post['post_name'] = sanitize_title($item['permalink']);
			}

			if (isset($item['post_date']) && !empty($item['post_date'])) {
				$raw_date = is_string($item['post_date']) ? $item['post_date'] : '';
				# Keep the accepted formats tight (Y-m-d, optionally with a
				# time part): permissive parsing alone would silently reinterpret
				# ambiguous strings like 03/04/2026.
				$is_valid_date = (bool) preg_match('/^\d{4}-\d{2}-\d{2}($|[T ]\d{2}:\d{2}(:\d{2})?)/', $raw_date);
				$wp_tz = function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone('UTC');
				$parsed_date = false;
				if ($is_valid_date) {
					try {
						$parsed_date = new DateTimeImmutable($raw_date, $wp_tz);
					} catch (Exception $e) {
						$parsed_date = false;
					}
				}
				if ($parsed_date === false) {
					$respCreatePosts[$index] = array(
						'error' => 'rest_post_invalid_date',
						'message' => 'Post date is not valid',
						'post_id' => null,
						'post_title' => $new_post['post_title'],
					);
					continue;
				}

				// Default timezone-less dates to the site timezone while honoring
				// explicit offsets/timezones. WordPress expects post_date in
				// site-local time and post_date_gmt in UTC for the same instant.
				$new_post['post_date'] = $parsed_date->setTimezone($wp_tz)->format('Y-m-d H:i:s');
				$new_post['post_date_gmt'] = $parsed_date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
			}

			// Adding condition to check if the post is already exist
			$item['permalink'] = isset($item['permalink']) ? sanitize_title($item['permalink']) : sanitize_title($new_post['post_title']);

			# $getPostID_byURL = @get_page_by_path($item['permalink'], OBJECT, $new_post['post_type'])->ID;
			# Fix to avoid PHP error if the get_page_by_path returns null
			$getPostID_byURL = @get_page_by_path($item['permalink'], OBJECT, $new_post['post_type']);
			# An explicit Content Genius type switch can target the same
			# plugin-owned slug while changing Page <-> Post. Look across both
			# supported built-in types before deciding to create a duplicate.
			if (!$getPostID_byURL && in_array($new_post['post_type'], array('post', 'page'), true)) {
				$getPostID_byURL = @get_page_by_path($item['permalink'], OBJECT, array('post', 'page'));
			}
			$matched_by_path = false;
			if ($getPostID_byURL) {
				# A slug match is only ours to update when the plugin created the
				# post. A customer's own post on the same slug must never be
				# overwritten — drop the match and let WordPress uniquify a fresh
				# slug below instead.
				if (get_post_meta($getPostID_byURL->ID, 'metasync_post', true) !== 'yes') {
					$getPostID_byURL = null;
				} else {
					$matched_by_path = true;
				}
			}
			$getPostID_byURL = $getPostID_byURL ? $getPostID_byURL->ID : null;
			$matched_by_title = false;
			if ($getPostID_byURL == NULL) {
				// check if the post_title is set and not empty when called by otto_ai_page
				if(isset($new_post['post_title']) && $new_post['post_title']!==''){
					$getPostID_byURL = $this->find_plugin_post_by_title($new_post['post_title'], $new_post['post_type']);
					$matched_by_title = (NULL !== $getPostID_byURL);
				}
			}

			// Allow HTML code for landing page — scoped to THIS item's write.
			# kses_remove_filters() is request-global: without the matching
			# restore below, one landing-page item would disable content
			# filtering for every later item in the same batch.
			$is_landing_page_item = isset($item['is_landing_page']) && $item['is_landing_page'] == true;
			if ($is_landing_page_item) {
				kses_remove_filters();
			}

			if (isset($item['post_parent']) && !empty($item['post_parent']) && $item['post_parent'] != 0) {
				if ($new_post['post_type'] == 'page') {
					$new_post['post_parent'] = $item['post_parent'];
				} else {
					$item['post_parent'] = $item['post_parent'];
				}
			}

			if ($getPostID_byURL === NULL) {
				$post_id = wp_insert_post($new_post, true);

				# A failed insert must never be reported as a publish. Before
				# this check, a 0/WP_Error fell through and the response carried
				# a phantom post_id/permalink with HTTP 200.
				if (is_wp_error($post_id)) {
					$respCreatePosts[$index] = array(
						'error' => 'rest_post_create_fail',
						# Generic message to the client; the raw detail (which
						# can include database error text) goes to the log only.
						'message' => 'The post could not be created.',
						'post_id' => null,
						'post_title' => $new_post['post_title'],
					);
					metasync_log_sync_history(array(
						'title' => 'Post Create Failed (' . mb_substr($new_post['post_title'], 0, 30) . ')',
						'source' => 'Content Genius',
						'status' => 'failed',
						'content_type' => ucfirst($new_post['post_type']),
						'url' => '',
						'meta_data' => wp_json_encode(array(
							'post_title' => $new_post['post_title'],
							'post_type' => $new_post['post_type'],
							'action' => 'create',
							'error' => $post_id->get_error_message(),
						)),
					));
					if ($is_landing_page_item) {
						# kses_init() is capability-aware: it re-adds the filters
						# only when the current user lacks unfiltered_html.
						# kses_init_filters() would re-add them unconditionally
						# and strip embeds from later items in this batch.
						kses_init();
					}
					continue;
				}

				# Add a custom meta field
				update_post_meta($post_id, 'metasync_post', 'yes');
				if ($isOttoAiPage) {
					update_post_meta($post_id, '_metasync_otto_ai_page', 'yes');
				}

				# Report what was actually saved, not what was requested.
				$new_post['post_status'] = get_post_status($post_id);
				$permalink = get_permalink($post_id);

				# When WordPress uniquified the requested slug (another post
				# owns it), tell the platform the live URL differs from the one
				# it asked for.
				if (strcasecmp((string) get_post_field('post_name', $post_id), (string) $item['permalink']) !== 0) {
					$new_post['slug_adjusted'] = true;
				}
			} else {
				$post_id = $getPostID_byURL;
				$update_post = $new_post;
				$update_post['ID'] = $post_id;
				# $new_post is built for an INSERT: fields the payload omitted
				# are filled with insert defaults (root parent, random author,
				# open comments, empty excerpt). Applying them to a post that
				# already exists would move a wp-admin-nested page back to the
				# root, reassign its byline to a random author-role user and
				# reopen comments on a routine platform re-send. Drop every
				# defaulted field the payload did not explicitly send; fields
				# the platform did send are legitimate corrections and stay.
				if (empty($item['post_author'])) {
					unset($update_post['post_author']);
				}
				if (!isset($item['comment_status'])) {
					unset($update_post['comment_status']);
				}
				if (!isset($item['post_parent'])) {
					unset($update_post['post_parent']);
				}
				if (!isset($item['meta_description'])) {
					unset($update_post['post_excerpt']);
				}
				# A title match is a guess about identity: never take a live
				# post offline or move its URL. A path match identified OUR OWN
				# post by its exact slug, so the platform may legitimately
				# correct its status or URL there.
				if ($matched_by_title) {
					$update_post = $this->protect_title_matched_post($update_post, get_post_status($post_id));
				}
				$updated = wp_update_post($update_post, true);
				if (is_wp_error($updated)) {
					$respCreatePosts[$index] = array(
						'error' => 'rest_post_update_fail',
						'message' => 'The post could not be updated.',
						'post_id' => (int) $post_id,
						'post_title' => $new_post['post_title'],
					);
					metasync_log_sync_history(array(
						'title' => 'Post Update Failed (' . mb_substr($new_post['post_title'], 0, 30) . ')',
						'source' => 'Content Genius',
						'status' => 'failed',
						'content_type' => ucfirst($new_post['post_type']),
						'url' => '',
						'meta_data' => wp_json_encode(array(
							'post_id' => (int) $post_id,
							'post_title' => $new_post['post_title'],
							'action' => 'update',
							'error' => $updated->get_error_message(),
						)),
					));
					if ($is_landing_page_item) {
						# kses_init() is capability-aware: it re-adds the filters
						# only when the current user lacks unfiltered_html.
						# kses_init_filters() would re-add them unconditionally
						# and strip embeds from later items in this batch.
						kses_init();
					}
					continue;
				}
				// Report what was actually saved, not what was requested.
				$new_post['post_status'] = get_post_status($post_id);
				$permalink = get_permalink($post_id);

				# Fields the payload omitted were NOT written, so the insert
				# defaults still sitting in $new_post (root parent, random
				# pool author, open comments, empty excerpt) misreport the
				# stored post. Echo the post that is actually on disk.
				$saved_post = get_post($post_id);
				if ($saved_post) {
					$new_post['post_author'] = (string) $saved_post->post_author;
					$new_post['post_excerpt'] = (string) $saved_post->post_excerpt;
					$new_post['comment_status'] = (string) $saved_post->comment_status;
					$new_post['post_parent'] = (int) $saved_post->post_parent;
				}

				# Same honesty as the insert path: if WP had to uniquify the
				# requested slug, or protection kept the old slug on a live
				# post, flag that the live URL differs from the request.
				if (!empty($item['permalink']) && strcasecmp((string) get_post_field('post_name', $post_id), (string) $item['permalink']) !== 0) {
					$new_post['slug_adjusted'] = true;
				}
			}

			# Restore kses filtering as soon as this item's write is done so
			# later items in the same batch are filtered normally. kses_init()
			# is capability-aware; kses_init_filters() would re-add the filters
			# even for users with unfiltered_html.
			if ($is_landing_page_item) {
				kses_init();
			}

			$post_meta = array();
			if(isset($content['elementor_meta_data'])){
				$post_meta = array_merge($post_meta,$content['elementor_meta_data']);
			}else if(isset($content['divi_meta_data'])){
				$post_meta = array_merge($post_meta,$content['divi_meta_data']);
				$post_meta['_et_pb_ab_current_shortcode']='[et_pb_split_track id="'.$post_id.'" /]';
				$post_meta['_et_pb_use_builder']='on';
				$post_meta['_et_pb_built_for_post_type']=isset($item['post_type']) ? sanitize_text_field($item['post_type']) : 'post';
			}
			
			if (isset($item['meta_description']) && !empty($item['meta_description'])) {
				$post_meta['meta_description'] = sanitize_text_field($item['meta_description']);
			}
			if (isset($item['meta_robots']) && !empty($item['meta_robots'])) {
				$post_meta['meta_robots'] = sanitize_text_field($item['meta_robots']);
			}

			// Add custom field for post header section
			if (isset($item['custom_post_header'])) { //  && !empty($item['custom_post_header'])
				$post_meta['custom_post_header'] = $item['custom_post_header'];
			}
			// Add custom field for post footer section
			if (isset($item['custom_post_footer'])) { //  && !empty($item['custom_post_footer'])
				$post_meta['custom_post_footer'] = $item['custom_post_footer'];
			}

			// Add custom field for searchatlas top
			if (isset($item['searchatlas_embed_top'])) { //  && !empty($item['searchatlas_embed_top'])
				$post_meta['searchatlas_embed_top'] = $item['searchatlas_embed_top'];
			}
			// Add custom field for searchatlas bottom
			if (isset($item['searchatlas_embed_bottom'])) { //  && !empty($item['searchatlas_embed_bottom'])
				$post_meta['searchatlas_embed_bottom'] = $item['searchatlas_embed_bottom'];
			}

			// Add custom fields to posts and pages
			$this->metasync_apply_builder_meta($post_id, $post_meta, false);

			# CA publish payload SEO fields (schema_jsonld / canonical_url /
			# html_lang). Written after the builder meta with update semantics so
			# a republish that matched this same post refreshes them. The loop's
			# non-array guard above guarantees $item is an array here.
			$this->apply_ca_seo_payload_fields($post_id, $item);

			// A freshly inserted post has no template of its own yet; match it to
			// the one this site uses for its other posts.
			$this->metasync_adopt_site_post_template(
				$post_id,
				isset($new_post['post_type']) ? $new_post['post_type'] : 'post',
				(NULL === $getPostID_byURL)
			);
			

			$attachment_id = '';
			if (isset($item['hero_image_url']) && !empty($item['hero_image_url'])) {
				$attachment_id = $this->metasync_handle_hero_image($post_id, $item['hero_image_url'], $item['hero_image_alt_text']);
			}

			$redirection = array();
			if (isset($item['redirection_enable']) && !empty($item['redirection_enable'])) {
				$redirection['enable'] = sanitize_text_field($item['redirection_enable']);
			}
			if (isset($item['redirection_type']) && !empty($item['redirection_type'])) {
				$redirection['type'] = sanitize_text_field($item['redirection_type']);
			}
			if (isset($item['redirection_url']) && !empty($item['redirection_url'])) {
				$redirection['url'] = sanitize_url($item['redirection_url']);
			}
			if (!empty($redirection)) {
				update_post_meta($post_id, 'metasync_post_redirection_meta', $redirection);
				// REST/Gutenberg saves never reach the metabox nonce path, so
				// the stored meta would never materialize a redirect row.
				// Sync it here, same as the classic save hook does.
				if (class_exists('Metasync_Post_Meta_Settings')) {
					Metasync_Post_Meta_Settings::sync_post_redirect_rule($post_id, $redirection);
				}
			}

			$post_cattegories = [];
			# if ($new_post['post_type'] === 'post' && is_array(@$item['post_categories'])) {

			# fixed Undefined array key issue
			if ($new_post['post_type'] === 'post' && isset($item['post_categories']) && is_array($item['post_categories'])) {
				$append_categories = isset($item['append_categories']) && $item['append_categories'] == true ? true : false;
				$post_cattegories = $this->metasync_handle_post_category($post_id, $item['post_categories'], $append_categories);
			}
			if (isset($content['elementor_meta_data']) && did_action( 'elementor/loaded' )) {
				// Clear Elementor cache for the specified post ID
				\Elementor\Plugin::instance()->files_manager->clear_cache();

			}

			$post_tags = [];
			# if ($new_post['post_type'] === 'post' && is_array(@$item['post_tags'])) {

			# fixed Undefined array key 'post_tags issue
			if ($new_post['post_type'] === 'post' && isset($item['post_tags']) && is_array($item['post_tags'])) {
				$append_tags = isset($item['append_tags']) && $item['append_tags'] == true ? true : false;
				$post_tags = $this->metasync_set_post_tags($post_id, $item['post_tags'], $append_tags);
			}

			$new_post['post_categories'] = $post_cattegories;
			$new_post['post_tags'] = $post_tags;
			unset($new_post['post_name']);
			$new_post['post_id'] = $post_id;
			$new_post['permalink'] = $permalink;

			# Serve the fresh URL to the platform's verifier: purge the page
			# and edge caches so a cached 404/stale body cannot fail it.
			$this->purge_after_publish($permalink);
			$new_post['hero_image_url'] = wp_get_attachment_url($attachment_id);
			$new_post['hero_image_alt_text'] = get_post_meta($attachment_id, '_wp_attachment_image_alt', true);

			# Log sync history for Content Genius post creation/update
			if (!is_wp_error($post_id) && $post_id > 0) {
				$action = ($getPostID_byURL === NULL) ? 'Created' : 'Updated';
				$title_preview = mb_strlen($new_post['post_title']) > 30 ? mb_substr($new_post['post_title'], 0, 30) . '...' : $new_post['post_title'];

				# Use appropriate title based on post type
				$content_type_label = ($new_post['post_type'] === 'page') ? 'Page' : 'Post';
				$sync_status = ($new_post['post_status'] === 'publish') ? 'published' : $new_post['post_status'];

				metasync_log_sync_history([
					'title' => "{$content_type_label} {$action} ({$title_preview})",
					'source' => 'Content Genius',
					'status' => $sync_status,
					'content_type' => ucfirst($new_post['post_type']),
					'url' => $permalink,
					'meta_data' => json_encode([
						'post_id' => $post_id,
						'post_title' => $new_post['post_title'],
						'post_type' => $new_post['post_type'],
						'post_status' => $new_post['post_status'],
						'action' => strtolower($action)
					])
				]);

				# Both pipelines roll Content Genius syncs up to one hourly event
				# with counts so a bulk sync of N articles stays a single send.
				try {
					Metasync_GA4::get_instance()->track_content_genius_event($post_id, strtolower($action));
					Metasync_PostHog::content_genius_sync($new_post['post_type'], strtolower($action), !empty($item['is_landing_page']));
				} catch (Exception $e) {
					error_log('MetaSync: Analytics tracking failed for Content Genius - ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
				}
			}

			# For standard synced posts, learn (once per post-type) whether the
			# theme renders the title, so future syncs prepend only when genuinely needed.
			if (!is_wp_error($post_id) && $post_id > 0
				&& !isset($item['is_landing_page']) && empty($isOttoAiPage) && empty($item['style_data'])
				&& $new_post['post_status'] === 'publish') {
				try {
					$this->record_theme_title_verdict($post_id, $permalink, $new_post['post_title'], $new_post['post_type']);
				} catch (Exception $e) {
					error_log('MetaSync title verdict failed: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
				}
			}

			$respCreatePosts[$index] = array_merge($new_post, $post_meta);
			ksort($respCreatePosts[$index]);
		}

		# A batch where EVERY item failed must not answer 200: clients that
		# only check the status code would read it as "published".
		$successful_items = 0;
		foreach ($respCreatePosts as $resp_item) {
			if (!isset($resp_item['error'])) {
				$successful_items++;
			}
		}
		if (!empty($respCreatePosts) && $successful_items === 0) {
			$first_error = reset($respCreatePosts);
			return new WP_Error(
				isset($first_error['error']) ? $first_error['error'] : 'rest_post_create_fail',
				isset($first_error['message']) ? $first_error['message'] : 'No post could be created.',
				array('status' => 400)
			);
		}

		if ($array_response == false)
			return rest_ensure_response($respCreatePosts);
		return $respCreatePosts;
	}

	public function set_landing_page($request)
	{
		$params = $request->get_json_params();

		if (!isset($params[0]) || empty($params[0])) {
			return new WP_Error(
				'validation_error',
				'Invalid request data. Empty Payload Provided',
				array('status' => 400)
			);
		}

		$payload = $params[0];
		$payload['permalink'] = "metasync-landing-page"; // hardcoding to avoid duplicates
		$payload['post_type'] = "page";
		$payload['post_status'] = "publish";
		$payload['is_landing_page'] = true;
		$createPages = $this->create_item($payload); // creating landing page

		if (is_wp_error($createPages)) {
			return $createPages;
		}

		$post_id = $createPages[0]['post_id'] ?? null;
		# create_item can now return an error entry instead of a post — never
		# write a null/garbage ID into the homepage option.
		if (!is_numeric($post_id) || (int) $post_id <= 0) {
			return new WP_Error(
				'rest_landing_page_create_fail',
				esc_html__('The landing page could not be created.', 'metasync'),
				array('status' => 500)
			);
		}
		$post_id = (int) $post_id;
		update_option('page_on_front', $post_id);
		update_option('show_on_front', 'page');	

		require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-metasync-template.php';
		update_post_meta($post_id, '_wp_page_template', Metasync_Template::TEMPLATE_NAME);
		return rest_ensure_response($createPages);
	}

	public function delete_item($request = null)
	{
		$get_data = metasync_sanitize_input_array($_GET); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- REST route authenticated by API key, not cookies
		$post_id = isset($get_data['ID']) ? sanitize_text_field($get_data['ID']) : null;

		# REST clients naturally send the ID in the JSON body; honour both
		# the legacy query param and the body (previously a body-only call
		# silently did nothing and still returned 200).
		if (empty($post_id) && $request instanceof \WP_REST_Request) {
			$body_id = $request->get_param('ID');
			if (!empty($body_id)) {
				$post_id = sanitize_text_field($body_id);
			}
		}

		if (empty($post_id)) {
			return new WP_Error(
				'rest_post_delete_missing_id',
				esc_html__('The ID parameter is required.', 'metasync'),
				array('status' => 400)
			);
		}

		if (!is_numeric($post_id)) {
			return new WP_Error(
				'rest_post_delete_invalid_id',
				esc_html__('The ID parameter must be numeric.', 'metasync'),
				array('status' => 400)
			);
		}

		$post = get_post((int) $post_id);
		if (!$post) {
			return new WP_Error(
				'rest_post_delete_not_found',
				esc_html__('No post found in the database with requested ID.', 'metasync'),
				array('status' => 404)
			);
		}

		# The sync API only manages plugin-created content: keep the blast
		# radius of a leaked key to plugin-synced posts.
		if (get_post_meta($post->ID, 'metasync_post', true) !== 'yes') {
			return new WP_Error(
				'rest_post_delete_forbidden',
				esc_html__('This post was not created through the plugin and cannot be deleted via the sync API.', 'metasync'),
				array('status' => 403)
			);
		}

		$permalink = get_permalink($post->ID);
		$post_title = $post->post_title;

		$deleted = wp_delete_post($post->ID);
		if (!$deleted) {
			return new WP_Error(
				'rest_post_delete_fail',
				esc_html__('The post could not be deleted.', 'metasync'),
				array('status' => 500)
			);
		}

		# Deleted URLs must stop being served from cache, and deletes belong in
		# the sync history like creates and updates do.
		$this->purge_after_publish($permalink);
		metasync_log_sync_history(array(
			'title' => 'Post Deleted (' . mb_substr($post_title, 0, 30) . ')',
			'source' => 'Content Genius',
			'status' => 'deleted',
			'content_type' => ucfirst($post->post_type),
			'url' => $permalink ?: '',
			'meta_data' => wp_json_encode(array(
				'post_id' => (int) $post->ID,
				'post_title' => $post_title,
				'post_type' => $post->post_type,
				'action' => 'deleted',
			)),
		));

		// A true 204 with no body: success was previously modelled as an
		// empty WP_Error envelope, which serialises as an error object.
		return new WP_REST_Response(null, 204);
	}

	public function get_items($request)
	{
		$get_data = metasync_sanitize_input_array($_GET); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- REST route authenticated by API key, not cookies

		# let us check if request send post id and is valid int
		if(isset($get_data['post_id']) AND intval($get_data['post_id']) > 0){

			#get the post id
			$post_id = $get_data['post_id'];

			#get the elementor items of the post
			$elementor_items = $this->elementor_getItems($post_id);
			
			#return the elementor items in response
			return rest_ensure_response($elementor_items);
		}

		return rest_ensure_response(
			array(
				'posts' => $this->filter_post_attributes(
					get_posts(
						array(
							'numberposts' => -1
						)
					)
				),
				'pages' => $this->filter_post_attributes(
					get_pages(
						array(
							'numberposts' => -1
						)
					)
				)
			)
		);
	}

	private function elementor_getItems($post_id)
	{
		$data_array = array();
		$elementorData = get_post_meta($post_id, '_elementor_data', true);
		if (!empty($elementorData)) {
			$elementorData = json_decode($elementorData);
			$this->elementor_getElement($elementorData, $data_array);
		}
		// echo $this->elementor_convertToXML($data_array);
		return $this->elementor_convertToDraftJS($data_array);
	}

	private function elementor_getElement($elements, &$data_array)
	{
		$elements_allowedWidgetTypes = ['heading', 'text-editor', 'image'];
		$elements_groupItems = ['section', 'column'];
		foreach ($elements as $element) {
			if (in_array($element->elType, $elements_groupItems)) {
				$this->elementor_getElement($element->elements, $data_array);
				continue;
			}

			#check that we process only widgets
			if($element->elType !== 'widget'){

				#go to next
				continue;
			}

			switch ($element->widgetType) {
				case 'heading':
					$data_array[$element->id] = ['value' => trim($element->settings->title), 'type' => 'heading'];
					break;
				case 'image':
					$data_array[$element->id] = ['value' => $element->settings->image->url, 'type' => 'url'];
					break;
				case 'text-editor':
					$data_array[$element->id] = ['value' => trim($element->settings->editor), 'type' => 'text-editor'];
					break;

				default:
			}
		}
	}	

	private function elementor_convertToDraftJS($data_array)
	{
		$response = array(
			"blocks" => [],
		);

		foreach ($data_array as $id => $item) {
			$this->convertFromHTMLToContentBlocks($id, $item['value'], $response['blocks']);
		}
		return $response;
	}

	private function convertFromHTMLToContentBlocks($key, $html, &$contentBlocks)
	{
		$dom = new DOMDocument();
		libxml_use_internal_errors(true); // Disable error reporting for HTML5 tags
		$dom->loadHTML($html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
		libxml_use_internal_errors(false); // Enable error reporting again

		$blockLevel = [];
		// Iterate through each node in the body
		foreach ($dom->getElementsByTagName('*')->item(0)->childNodes as $node) {
			// Process each node and convert it to a content block
			$block = $this->convertNodeToContentBlock($key, $node, $blockLevel);
			if ($block) {
				$contentBlocks[] = $block;
			}
		}
		// return $contentBlocks;
	}

	private function convertNodeToContentBlock($id, $node, &$blockLevel)
	{
		if($blockLevel[$id] == null) {
			$blockLevel[$id] = 0;
		}
		$blockLevel[$id]++;
		$id = $id . '-' . $blockLevel[$id];
		

		// Check node type
		switch ($node->nodeType) {
			case XML_TEXT_NODE:
				// Text node
				$text = trim($node->nodeValue);
				if ($text !== '') {
					return [
						'key' => $id,
						'type' => 'unstyled',
						'text' => $text,
						'depth' => 0,
						'inlineStyleRanges' => [],
						'entityRanges' => [],
						'data' => [],
					];
				}
				break;

			case XML_ELEMENT_NODE:
				// Element node
				$tagName = strtolower($node->tagName);

				// Map HTML tags to Draft.js block types
				$blockTypeMap = [
					'p' => 'unstyled',
					'h1' => 'header-one',
					'h2' => 'header-two',
					'h3' => 'header-three',
					// Add more block types as needed
				];

				$blockType = isset($blockTypeMap[$tagName]) ? $blockTypeMap[$tagName] : $tagName; //'unstyled';

				$block = [
					'key' => $id,
					'type' => $blockType,
					'text' => '',
					'depth' => 0,
					'inlineStyleRanges' => [],
					'entityRanges' => [],
					'data' => [],
				];

				// Process child nodes recursively
				foreach ($node->childNodes as $childNode) {
					$childBlock = $this->convertNodeToContentBlock($id, $childNode, $blockLevel);
					if ($childBlock) {
						// Append child block's text and inline styles
						$block['text'] .= $childBlock['text'];
						$block['inlineStyleRanges'] = array_merge(
							$block['inlineStyleRanges'],
							$childBlock['inlineStyleRanges']
						);
					}
				}

				// Handle inline styles
				$inlineStyleMap = [
					'strong' => 'BOLD',
					'em' => 'ITALIC',
					// Add more inline styles as needed
				];

				if (isset($inlineStyleMap[$tagName])) {
					$inlineStyle = $inlineStyleMap[$tagName];
					$startIndex = strlen($block['text']);
					$endIndex = $startIndex + strlen($node->textContent);

					$block['inlineStyleRanges'][] = [
						'offset' => $startIndex,
						'length' => $endIndex - $startIndex,
						'style' => $inlineStyle,
					];
				}

				return $block;
		}

		return null;
	}


	/**
	 * User id that may store unfiltered HTML, used for platform sync writes.
	 *
	 * kses strips iframe/style embeds from users without unfiltered_html.
	 * Preference: an administrator (conventionally user 1), then any user
	 * with the capability, then 0. Returning 0 makes wp_set_current_user
	 * switch to the anonymous user, so kses stays active and the write
	 * behaves like the old code (fail-closed) when no capable user exists.
	 * On multisite only super admins hold unfiltered_html, so the capability
	 * lookup resolves to one there.
	 *
	 * @return int User id, or 0 when no capable user exists.
	 */
	private function metasync_unfiltered_html_user_id()
	{
		$admins = get_users(array(
			'role__in' => array('administrator'),
			'fields' => 'ids',
			'number' => 1,
		));
		if (!empty($admins) && user_can((int) $admins[0], 'unfiltered_html')) {
			return (int) $admins[0];
		}

		$capable = get_users(array(
			'capability' => 'unfiltered_html',
			'fields' => 'ids',
			'number' => 1,
		));
		if (!empty($capable)) {
			return (int) $capable[0];
		}

		return 0;
	}

	private function update_object($object_id, $update_params)
	{
		$post_params = ['ID' => $object_id];

		if (!empty($update_params['post_title']) && !is_null($update_params['post_title'])) {
			$post_params['post_title'] = $update_params['post_title'];
			unset($update_params['post_title']);
		}
		if (!empty($update_params['post_excerpt']) && !is_null($update_params['post_excerpt'])) {
			$post_params['post_excerpt'] = $update_params['post_excerpt'];
			unset($update_params['post_excerpt']);
		}
		if (!empty($update_params['post_content']) && !is_null($update_params['post_content'])) {
			$post_params['post_content'] = $update_params['post_content'];
			unset($update_params['post_content']);
		}
		if (!empty($update_params['post_status']) && !is_null($update_params['post_status'])) {
			$post_params['post_status'] = $update_params['post_status'];
			unset($update_params['post_status']);
		}
		if (!empty($update_params['post_name']) && !is_null($update_params['post_name'])) {
			$post_params['post_name'] = $update_params['post_name'];
			unset($update_params['post_name']);
		}
		if (!empty($update_params['post_category']) && !is_null($update_params['post_category'])) {
			$post_params['post_category'] = $update_params['post_category'];
			unset($update_params['post_category']);
		}
		if (!empty($update_params['post_author']) && !is_null($update_params['post_author'])) {
			$post_params['post_author'] = $update_params['post_author'];
			unset($update_params['post_author']);
		}
		if (!empty($update_params['comment_status']) && !is_null($update_params['comment_status'])) {
			$post_params['comment_status'] = $update_params['comment_status'];
			unset($update_params['comment_status']);
		}
		if (!empty($update_params['post_date']) && !is_null($update_params['post_date'])) {
			$post_params['post_date'] = $update_params['post_date'];
			unset($update_params['post_date']);
		}
		if (!empty($update_params['post_parent']) && !is_null($update_params['post_parent'])) {			
			$update_params['post_parent'] = isset($update_params['post_parent']) ? $update_params['post_parent']: 0;
			$post_params['post_parent'] = $update_params['post_parent'];
			unset($update_params['post_parent']);
		}
		// Update Post and Page content
		
		$tryUpdatePost = wp_update_post($post_params, true);
		// Update Elementor post content
		// $this->elementor_update_content($object_id, $post_params['post_content']);
		// Update Post and Page meta data
		$resp_meta = array(
			'post_content' => false,
			'post_meta' => array()
		);

		if (!is_wp_error($tryUpdatePost))
			$resp_meta['post_content'] = true;

		foreach ($update_params as $key => $value) {
			// var_dump($object_id, $key, $value);
			// if (!empty($value) && !is_null($value)) {
				$response = update_post_meta($object_id, $key, $value);
				if ($response == false) {
					$resp_meta['post_meta'][$object_id][$key] = 'NO_CHANGE';
				} else {
					$resp_meta['post_meta'][$object_id][$key] = 'UPDATED'; //$response;
				}
			// }
		}
		return $resp_meta;
	}

	public function update_items($request)
	{
		$data = array();

		$array_response = true;
		if (gettype($request) == "object")
			$array_response = false;

		$request_data = array($request);
		if ($array_response == false)
			$request_data = $request->get_json_params();

		foreach ($request_data as $post) {
			$update_params = array();
			$post_id = 0;

			// Gettin post id from payload
			if ($post_id == 0 && isset($post['post_id']) && !empty($post['post_id'])) {
				$post_id = sanitize_text_field($post['post_id']);
			} else {
				// Getting post id via URL
				if (isset($post['post_url']) && !empty($post['post_url'])) {
					$safe_url = sanitize_url($post['post_url']);
					$post_id = url_to_postid($safe_url);

					if ($post_id == 0) {
						// try to get post_id by permalink
						# $post_id = @get_page_by_path(sanitize_text_field($post['permalink']), OBJECT, 'post')->ID;
						# Fix to avoid PHP error if the get_page_by_path returns null
						$post_by_path = @get_page_by_path(sanitize_text_field($post['permalink']), OBJECT, 'post');
						$post_id = $post_by_path ? $post_by_path->ID : 0;
					}

					if ($post_id == 0) {
						// try to get permalink from URL
						$url_to_permalink = $this->common->get_permalink_from_url($safe_url);
						# $post_id = @get_page_by_path($url_to_permalink, OBJECT, 'post')->ID;
						# Fix to avoid PHP error if the get_page_by_path returns null
						$post_by_path = @get_page_by_path($url_to_permalink, OBJECT, 'post');
						$post_id = $post_by_path ? $post_by_path->ID : 0;
					}
				}
			}
			$post_data = get_post($post_id);
			if (!$post_data) {
				# Per-item error so one unresolvable item cannot abort the whole
				# batch after earlier items were already mutated.
				$data[] = array(
					'error' => 'rest_post_update_fail',
					'message' => 'No post found in the database with the requested ID or URL.',
					'post_id' => $post_id > 0 ? (int) $post_id : null,
					'post_title' => isset($post['post_title']) ? sanitize_text_field($post['post_title']) : '',
				);
				continue;
			}

			# This namespace exists for platform-synced content only: a post
			# the plugin did not create must never be mutated through it, even
			# when addressed by exact ID or URL -- unless a site administrator
			# opted in (General settings > Content Genius). That opt-in covers
			# rewriting the content of an existing, publicly visible post or page
			# in place. It never lets the sync API change the post's type, status,
			# author, slug or parent, or delete it.
			if (get_post_meta($post_id, 'metasync_post', true) !== 'yes') {
				if (!$this->is_unmanaged_update_allowed()) {
					$data[] = array(
						'error' => 'rest_post_not_managed',
						'message' => 'This post was not created through the plugin and cannot be updated via the sync API. A site administrator can allow this in the General settings of the plugin, in the Content Rendering section ("Update Existing Pages When the URL Matches").',
						'post_id' => (int) $post_id,
					);
					continue;
				}
				if (!in_array($post_data->post_type, array('post', 'page'), true)) {
					$data[] = array(
						'error' => 'rest_post_invalid_post_type',
						'message' => sprintf('Existing content of type "%s" cannot be updated through the sync API. Only posts and pages can.', $post_data->post_type),
						'post_id' => (int) $post_id,
					);
					continue;
				}
				if ($post_data->post_status !== 'publish' || !empty($post_data->post_password)) {
					$data[] = array(
						'error' => 'rest_post_not_published',
						'message' => 'Only published, non-password-protected content that was not created through the plugin can be updated through the sync API.',
						'post_id' => (int) $post_id,
					);
					continue;
				}
				if (isset($post['post_type']) && !empty($post['post_type'])
					&& sanitize_text_field($post['post_type']) !== $post_data->post_type) {
					$data[] = array(
						'error' => 'rest_post_type_locked',
						'message' => sprintf('This existing %s was not created through the plugin, so its post type cannot be changed through the sync API.', $post_data->post_type),
						'post_id' => (int) $post_id,
					);
					continue;
				}
				# Rewrite the content in place: a live post keeps its status,
				# author, slug and parent. Changing any of them would move or
				# unpublish a page that has inbound links and traffic.
				# It is also written as ordinary content: no landing-page mode, which
				# would swap the page's template and delete its builder meta.
				unset($post['post_status'], $post['post_author'], $post['permalink'], $post['post_parent'], $post['otto_ai_page']);
				# Never plant a redirect on a live URL, and leave the owner's own
				# categories and tags alone (the category helper replaces them even
				# in append mode because wp_create_categories assigns them first).
				unset($post['redirection_enable'], $post['redirection_type'], $post['redirection_url']);
				unset($post['post_categories'], $post['post_tags']);
			}

			# An explicit Content Genius post_type selection is allowed to
			# convert a plugin-owned Page to Post (or Post to Page). An omitted
			# type must never trigger the old accidental coercion.
			if (isset($post['post_type']) && !empty($post['post_type'])) {
				$requested_post_type = sanitize_text_field($post['post_type']);
				if (!$this->is_publishable_post_type($requested_post_type)) {
					$data[] = array(
						'error' => 'rest_post_invalid_post_type',
						'message' => sprintf('Unsupported post_type "%s". Only public post types can be published through the sync API.', $requested_post_type),
						'post_id' => (int) $post_id,
					);
					continue;
				}
				if ($post_data->post_type !== $requested_post_type) {
					$type_update = wp_update_post(array(
						'ID' => (int) $post_id,
						'post_type' => $requested_post_type,
				), true);
					if (is_wp_error($type_update)) {
						$data[] = array(
							'error' => 'rest_post_type_update_fail',
							'message' => 'The post type could not be changed.',
							'post_id' => (int) $post_id,
						);
						continue;
					}
					$post_data = get_post($post_id);
				}
			}

			# Validate the status before any remaining mutation: an invalid status
			# must not leave the post half-updated when the item is rejected.
			$normalized_status = null;
			if (isset($post['post_status']) && !empty($post['post_status'])) {
				$post_status_requested = sanitize_text_field($post['post_status']);
				$normalized_status = $this->normalize_post_status($post_status_requested);
				if ($normalized_status === null) {
					$data[] = array(
						'error' => 'rest_post_invalid_status',
						'message' => sprintf('Unsupported post_status "%s". Supported: publish, draft, pending, private, future.', $post_status_requested),
						'post_id' => (int) $post_id,
					);
					continue;
				}
			}

			$post_author = isset($post['post_author']) && !empty($post['post_author']) ?
				$update_params['post_author'] = sanitize_text_field($post['post_author']) :
				$update_params['post_author'] = $post_data->post_author;

			// kses strips iframe/style embeds for users without unfiltered_html,
			// and wp_update_post re-sanitizes the FULL stored body under the
			// current user — so even a title-only update used to strip embeds from
			// content the request never touched. Run the write as a user that has
			// unfiltered_html; attribution stays on post_author above.
			$previous_user_id = function_exists('get_current_user_id') ? get_current_user_id() : 0;
			wp_set_current_user($this->metasync_unfiltered_html_user_id());

			if (isset($post['post_title']) && !empty($post['post_title'])) {
				$update_params['post_title'] = sanitize_text_field($post['post_title']);
			}
			if (isset($post['post_parent']) && !empty($post['post_parent'])) {
				$update_params['post_parent'] = (int) $post['post_parent'];
			}
			if (isset($post['meta_description']) && !empty($post['meta_description'])) {
				$get_desc_meta = get_post_meta($post_id, 'meta_description', true);
				$update_params['meta_description'] = $post['meta_description'] ?
					sanitize_text_field($post['meta_description']) : $get_desc_meta;
			}
			if (isset($post['meta_robots']) && !empty($post['meta_robots'])) {
				$get_robots_meta = get_post_meta($post_id, 'meta_robots', true);
				$update_params['meta_robots'] = $post['meta_robots'] ?
					sanitize_text_field($post['meta_robots']) : $get_robots_meta;
			}
			if (isset($post['meta_canonical']) && !empty($post['meta_canonical'])) {
				// Validate as a URL: drop unusable values instead of
				// storing text that would later be emitted as a canonical.
				$clean_canonical = Metasync_Canonical_Sanitizer::sanitize_for_save($post['meta_canonical']);
				if ($clean_canonical !== '') {
					$update_params['meta_canonical'] = $clean_canonical;
				}
			}

			$isOttoAiPage = !empty($post['otto_ai_page']) && filter_var($post['otto_ai_page'], FILTER_VALIDATE_BOOLEAN);
			$content = [];
			$permalink = '';
			if (isset($post['post_content']) && !empty($post['post_content']) && !$isOttoAiPage) {

				# Above we are updating the post so we have to get latest value that could have changed on the server
				$post_fresh_data = get_post($post_id);

				/**
				 * Check if current theme is Flatsome using SAVED theme info (not wp_get_theme())
				 * Theme info is saved by admin hooks, so no security triggers during REST API
				 */
				$metasync_general = Metasync::get_option('general');
				$theme_name = $metasync_general['current_theme_name'] ?? '';
				$theme_template = $metasync_general['current_theme_template'] ?? '';

				$is_flatsome_theme = false;
				if (!empty($theme_name) && stripos($theme_name, 'Flatsome') !== false) {
					$is_flatsome_theme = true;
				} elseif (!empty($theme_template) && stripos($theme_template, 'flatsome') !== false) {
					$is_flatsome_theme = true;
				}

				# Title to compare against — payload may omit post_title on update
				$compare_title = isset($post['post_title']) && !empty($post['post_title']) ? $post['post_title'] : $post_fresh_data->post_title;

				# Always strip a leading H1 that duplicates the title; the theme
				# renders post_title in its header, so a body title H1 is a duplicate.
				$post['post_content'] = $this->strip_leading_title_h1($post['post_content'], $compare_title);

				# Skip title/image prepending for Flatsome (it displays them by default)
				if (!$is_flatsome_theme) {
					# Get the setting for the post template (feature-image detection)
					$title_and_feature_image = $this->append_content_if_missing_elements($post_fresh_data->post_type);

					# Prepend the feature image when the template does not already show it
					if(!$title_and_feature_image['image_in_content'] && !empty($post['hero_image_url'])){
						$post['post_content'] = '<img src="' . esc_url_raw($post['hero_image_url']) . '" />'.$post['post_content'] ;
					}

					# Only prepend the title H1 when the theme is render-verified to
					# omit it. Unknown verdict defaults to NOT prepending (see should_prepend_title).
					if($this->should_prepend_title($post_fresh_data->post_type)){
						$post['post_content'] = '<h1>'.$compare_title.'</h1>'.$post['post_content'] ;
					}
				}
				// This will be used by update_page function
				$content = $this->metasync_upload_post_content($post,false,false);
				$update_params['post_content'] = $content['content'];
			}
			/*
			check if the create_item is called by set_landing_page function or not
			by doing this we will prevent html from going into builder page option
			*/
			if($isOttoAiPage){
				$content = $this->metasync_upload_post_content($post,true,true);
				$update_params['post_content'] = $content['content'];
				// delete the elementor related meta data so that it won't get proccess by elementor
				delete_post_meta( $post_id, '_elementor_data' );
				delete_post_meta( $post_id, '_elementor_version' );
				delete_post_meta( $post_id, '_elementor_css' );
				delete_post_meta( $post_id, '_elementor_page_assets' );
			}

			// Add custom field for post header section
			if (isset($post['custom_post_header'])) { //  && !empty($post['custom_post_header'])
				$update_params['custom_post_header'] = $post['custom_post_header'];
			}
			
			if (isset($post['custom_post_footer'])) { //  && !empty($post['custom_post_footer'])
				$update_params['custom_post_footer'] = $post['custom_post_footer'];
			}
			
			if (isset($post['searchatlas_embed_top'])) { //  && !empty($post['searchatlas_embed_top'])
				$update_params['searchatlas_embed_top'] = $post['searchatlas_embed_top'];
			}

			if (isset($post['searchatlas_embed_bottom'])) { //  && !empty($post['searchatlas_embed_bottom'])
				$update_params['searchatlas_embed_bottom'] = $post['searchatlas_embed_bottom'];
			}

			if (isset($post['meta_description']) && !empty($post['meta_description'])) {
				$update_params['post_excerpt'] = sanitize_text_field($post['meta_description']);			

			}

			if ($normalized_status !== null) {
				$update_params['post_status'] = $normalized_status;
			}
			if (!empty($post['permalink'])) {
				$update_params['post_name'] = sanitize_title($post['permalink']);
			}
			if (isset($post['post_parent']) ) {				
				$update_params['post_parent'] = isset($post['post_parent']) ? sanitize_text_field($post['post_parent']) : 0;
				
				wp_update_post(
					array(
						'ID' =>$post_id, 
						'post_parent' => $update_params['post_parent']
					)
				);
			}
			

			$post_cattegories = [];
			# if ($post_data && $post_data->post_type === 'post' && is_array(@$post['post_categories'])) {

			# fixed Undefined array key issue
			if ($post_data && $post_data->post_type === 'post' && isset($post['post_categories']) && is_array($post['post_categories'])) {
				$append_categories = isset($post['append_categories']) && $post['append_categories'] == true ? true : false;
				$post_cattegories = $this->metasync_handle_post_category($post_id, $post['post_categories'], $append_categories);
			}
			
			$post_tags = [];
			# if ($post_data && $post_data->post_type === 'post' && is_array(@$post['post_tags'])) {

			# fixed Undefined array key 'post_tags' issue
			if ($post_data && $post_data->post_type === 'post' && isset($post['post_tags']) && is_array($post['post_tags'])) {
				$append_tags = isset($post['append_tags']) && $post['append_tags'] == true ? true : false;
				$post_tags = $this->metasync_set_post_tags($post_id, $post['post_tags'], $append_tags);
			}

			$attachment_id = '';
			if (isset($post['hero_image_url']) && !empty($post['hero_image_url'])) {
				$attachment_id = $this->metasync_handle_hero_image($post_id, $post['hero_image_url'], $post['hero_image_alt_text']);
			}

			$resp_update = $this->update_object($post_id, $update_params);
			// Read the permalink only after the new slug and status are saved;
			// before that it is the old URL (or ?p=ID for a draft).
			$permalink = get_permalink($post_id);
			if(isset($content['elementor_meta_data'])){
				$this->metasync_apply_builder_meta($post_id, $content['elementor_meta_data']);
				if ( did_action( 'elementor/loaded' ) ) {
					// Clear Elementor cache for the specified post ID
					\Elementor\Plugin::instance()->files_manager->clear_cache();
				}
			} elseif (!$isOttoAiPage && get_post_meta($post_id, '_elementor_data', true)) {
				// Content was NOT converted to Elementor format (e.g. Oxygen is the active
				// builder), but stale Elementor meta exists from a previous sync. Clear it
				// so Elementor doesn't override the page builder's rendering.
				delete_post_meta($post_id, '_elementor_data');
				delete_post_meta($post_id, '_elementor_edit_mode');
				delete_post_meta($post_id, '_elementor_version');
				delete_post_meta($post_id, '_elementor_css');
				delete_post_meta($post_id, '_elementor_page_assets');
				delete_post_meta($post_id, '_elementor_page_settings');
			}

			// Existing post: records the template decision without changing it.
			$this->metasync_adopt_site_post_template(
				$post_id,
				get_post_type($post_id),
				false
			);

			$redirection = array();
			if (!empty($post['redirection_enable']) && !is_null($post['redirection_enable'])) {
				$redirection['enable'] = sanitize_text_field($post['redirection_enable']);
			}
			if (!empty($post['redirection_type']) && !is_null($post['redirection_type'])) {
				$redirection['type'] = sanitize_text_field($post['redirection_type']);
			}
			if (!empty($post['redirection_url']) && !is_null($post['redirection_url'])) {
				$redirection['url'] = sanitize_url($post['redirection_url']);
			}
			if (!empty($redirection)) {
				update_post_meta($post_id, 'metasync_post_redirection_meta', $redirection);
				// REST/Gutenberg saves never reach the metabox nonce path, so
				// the stored meta would never materialize a redirect row.
				// Sync it here, same as the classic save hook does.
				if (class_exists('Metasync_Post_Meta_Settings')) {
					Metasync_Post_Meta_Settings::sync_post_redirect_rule($post_id, $redirection);
				}
			}

			# CA publish payload SEO fields (schema_jsonld / canonical_url /
			# html_lang), same handling as the create path.
			$this->apply_ca_seo_payload_fields($post_id, $post);

			$post_revisions = wp_get_post_revisions($post_id);
			// Sync post categories to customer dashboard
			$this->lgSendCustomerPostParams();

			unset($update_params['post_name']);

			$update_params['post_categories'] = $post_cattegories;
			$update_params['post_tags'] = $post_tags;
			$update_params['post_id'] = (int) $post_id;
			$update_params['permalink'] = $permalink;

			$update_params['hero_image_url'] = wp_get_attachment_url($attachment_id);
			$update_params['hero_image_alt_text'] = get_post_meta($attachment_id, '_wp_attachment_image_alt', true);
			$update_params['post_revisions'] = gettype($post_revisions) == 'array' ? count($post_revisions) : (int)$post_revisions;
			$update_params['post_updated'] = $resp_update;

			
			// check if the content is added or not
			# Only save content when this request actually carried some. A
			# content-less update (title/meta/status only) used to write null
			# here and wipe the stored post while reporting success.
			$post_content_payload = isset($post['post_content']) && !empty($post['post_content']) ? $post['post_content'] : null;
			if (empty($post['is_landing_page']) && (!empty($content['content']) || null !== $post_content_payload)) {

				# update the content
				$postContent = array(
					'ID' =>  $post_id,
					'post_content' => (($content['content'] ?? '') ?  $content['content'] : $post_content_payload),
				);
				 wp_update_post($postContent );
				 #rename the variable to avoide confusion
				 $post_meta_data = array();
					if(isset($content['elementor_meta_data'])){
						$post_meta_data = array_merge($post_meta_data,$content['elementor_meta_data']);
					}else if(isset($content['divi_meta_data'])){
						$post_meta_data = array_merge($post_meta_data,$content['divi_meta_data']);
						
					}
				# update the content
					// add and update the post meta
				$this->metasync_apply_builder_meta($post_id, $post_meta_data);
				#check if the elementor plugin is active
				if ( did_action( 'elementor/loaded' ) ) {
					# Clear Elementor cache for the specified post ID
					\Elementor\Plugin::instance()->files_manager->clear_cache();

				}
            }
			// Content (if any) is saved. Return to the caller's user before
			// cache purges and sync-history hooks run, so nothing downstream
			// executes as the privileged sync user.
			wp_set_current_user($previous_user_id);

			# Serve the fresh URL to the platform's verifier: purge the page
			# and edge caches so a cached stale body cannot fail it.
			$this->purge_after_publish($permalink);

			# Log sync history for Content Genius post update
			if ($post_id > 0 && !empty($update_params)) {
				$post_title = $update_params['post_title'] ?? $post_data->post_title ?? 'Untitled';
				$title_preview = mb_strlen($post_title) > 30 ? mb_substr($post_title, 0, 30) . '...' : $post_title;
				# Log the saved state, not the requested one: an update that
				# failed mid-way or was normalized must not be audited as
				# "published".
				$post_status = get_post_field('post_status', $post_id) ?: 'unknown';
				$post_type = $post_data->post_type ?? 'post';

				# Use appropriate title based on post type
				$content_type_label = ($post_type === 'page') ? 'Page' : 'Post';
				$sync_status = ($post_status === 'publish') ? 'published' : $post_status;

				metasync_log_sync_history([
					'title' => "{$content_type_label} Updated ({$title_preview})",
					'source' => 'Content Genius',
					'status' => $sync_status,
					'content_type' => ucfirst($post_type),
					'url' => $permalink ?: get_permalink($post_id),
					'meta_data' => json_encode([
						'post_id' => $post_id,
						'post_title' => $post_title,
						'post_type' => $post_type,
						'post_status' => $post_status,
						'action' => 'updated',
						'updated_fields' => array_keys($update_params)
					])
				]);

				# Track Content Genius event in GA4 and PostHog
				try {
					Metasync_GA4::get_instance()->track_content_genius_event($post_id, 'updated');
					Metasync_PostHog::content_genius_sync($post_type, 'updated', !empty($post['is_landing_page']));
				} catch (Exception $e) {
					error_log('MetaSync: Analytics tracking failed for Content Genius - ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
				}

				# Learn (once per post-type) whether the theme renders the title,
				# so future syncs prepend only when the theme genuinely omits it.
				if ($post_id > 0 && empty($post['is_landing_page']) && empty($isOttoAiPage)
					&& $sync_status === 'published') {
					try {
						$this->record_theme_title_verdict($post_id, ($permalink ?? get_permalink($post_id)), $post_title, $post_type);
					} catch (Exception $e) {
						error_log('MetaSync title verdict failed: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
					}
				}
			}

			ksort($update_params);
			$data[] = $update_params;
		}

		# A batch where EVERY item failed must not answer 200.
		$successful_updates = 0;
		foreach ($data as $data_item) {
			if (!isset($data_item['error'])) {
				$successful_updates++;
			}
		}
		if (!empty($data) && $successful_updates === 0) {
			$first_error = reset($data);
			return new WP_Error(
				isset($first_error['error']) ? $first_error['error'] : 'rest_post_update_fail',
				isset($first_error['message']) ? $first_error['message'] : 'No post could be updated.',
				array('status' => 400)
			);
		}

		return rest_ensure_response($data);
	}
	/*
		Populate the style data into post meta or update the data
	*/
	private function style_meta_data($styleData,$post_id,$update = false){
		// check if $styleData is an array
		if(is_array($styleData)){
			//loop through every key present in the $styleData
			foreach($styleData as $key=> $styleItem){
				// store the post meta on the basis of the key check if it comes from page_update or page_create function
				if($update){
					update_post_meta((int)$post_id, $key, json_encode($styleItem)); // update the style data
				}else{
					add_post_meta((int)$post_id, $key, json_encode($styleItem), true ); // store the style data					
				}
				
			}
		}
	}

	public function create_page($request)
	{
		$payload = $request->get_json_params();
	
		#check if we have the params set
		if (!isset($payload[0]) || empty($payload[0])) {
			# Return an error response for invalid request data
			return new WP_Error(
				'validation_error',
				'Invalid request data. Empty Payload Provided',
				array('status' => 400)
			);
		}
	
		#set the payload 
		$payload = $payload[0];
	
		$payload['post_type'] = "page";
		$createPages = $this->create_item($payload); // creating page

		if (is_wp_error($createPages)) {
			return $createPages;
		}

		$post_ids = array();

		if (is_array($createPages) !== true) {
			$createPages = $createPages->data;
		}
		foreach ($createPages as $item) {
			# Skip per-item error entries — they carry no post to template.
			if (!isset($item['post_id']) || !is_numeric($item['post_id']) || (int) $item['post_id'] <= 0) {
				continue;
			}
			array_push($post_ids, (int) $item['post_id']);
		}

		$payloadIndex = 0;
		$pageTemplate = 'default';
		$isOttoAiPage = !empty($payload['otto_ai_page']) && filter_var($payload['otto_ai_page'], FILTER_VALIDATE_BOOLEAN);
		foreach ($post_ids as $post_id) {
			/*
			check if the payload for style_data and otto_ai_page is set or not
			Also Check if the otto_ai_page is true or not if set true set Metasync Template for the page
			*/
			if(isset($payload['style_data']) && $isOttoAiPage){
			// Change the page template from default to  Metasync Template
			$pageTemplate = Metasync_Template::TEMPLATE_NAME;
			// store the style_date in a variable to ease the process
			$styleData = $payload['style_data'];
			// check if $styleData is an array
			if(is_array($styleData)){
				// add the post meta by calling the style_meta_data function
				$this->style_meta_data($styleData,$post_id);
			}
			// delete the elementor data so that it won't create problem in rendering
			delete_post_meta( $post_id, '_elementor_data' );
			delete_post_meta( $post_id, '_elementor_version' );
			delete_post_meta( $post_id, '_elementor_css' );
			delete_post_meta( $post_id, '_elementor_page_assets' );
			}
			if (
				isset($payload[$payloadIndex]['is_blank']) &&
				!empty($payload[$payloadIndex]['is_blank']) &&
				$payload[$payloadIndex]['is_blank'] != 'false'
			) {
				require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-metasync-template.php';
				$pageTemplate = Metasync_Template::TEMPLATE_NAME;
			}
			if($isOttoAiPage){
				// Change the page template from default to  Metasync Template
				$pageTemplate = Metasync_Template::TEMPLATE_NAME;
			}
			$this->metasync_write_page_template($post_id, $pageTemplate);
		}

		return rest_ensure_response($createPages);
	}

	public function update_page($request)
	{
		$payload = $request->get_json_params();

		if (!isset($payload[0]) || empty($payload[0])) {
			return new WP_Error(
				'validation_error',
				'Invalid request data. Empty Payload Provided',
				array('status' => 400)
			);
		}

		$payload = $payload[0];
		$payload['post_type'] = "page";

		$post_data = get_post($payload['post_id']);
		if(!isset($post_data->post_type)){				
			return new WP_Error(
				'rest_page_type_fail',
				esc_html__('No page found in the database with requested ID.', 'metasync'),
				array('status' => 400)
			);
		}
		if ($post_data->post_type !== 'page') {
			// Only convert posts the plugin owns — the sync API must not
			// change the type of customer-created content (which the update
			// path below would then refuse to touch anyway).
			if (get_post_meta($post_data->ID, 'metasync_post', true) === 'yes') {
				// Update the post type
				$post_data->post_type = 'page';
				// Save the changes
				wp_update_post($post_data);
			}
		}

		$updatePages = $this->update_items($payload); // updating page

		if (is_wp_error($updatePages)) {
			return $updatePages;
		}

		$post_ids = array();
		foreach ($updatePages->data as $item) {
			# Skip per-item error entries — they carry no post to template.
			if (!isset($item['post_id']) || !is_numeric($item['post_id']) || (int) $item['post_id'] <= 0) {
				continue;
			}
			array_push($post_ids, (int) $item['post_id']);
		}

		$payloadIndex = 0;
		$pageTemplate = 'default';
		$isOttoAiPage = !empty($payload['otto_ai_page']) && filter_var($payload['otto_ai_page'], FILTER_VALIDATE_BOOLEAN);
		foreach ($post_ids as $post_id) {
			# A customer's page updated in place (admin opt-in) keeps the template
			# and style data its owner chose; only plugin-owned pages are templated.
			if (get_post_meta($post_id, 'metasync_post', true) !== 'yes') {
				continue;
			}
			/*
			check if the payload for style_data and otto_ai_page is set or not
			Also Check if the otto_ai_page is true or not if set true
			Update the  Metasync Template for the page with css and js
			*/
			if(isset($payload['style_data']) && $isOttoAiPage){
				// Change the page template from default to  Metasync Template
				$pageTemplate = Metasync_Template::TEMPLATE_NAME;
				// store the style_date in a variable to ease the process
				$styleData = $payload['style_data'];
				// check if $styleData is an array
				if(is_array($styleData)){
					// update the post meta by calling the style_meta_data function
					$this->style_meta_data($styleData,$post_id,true);
				}
			}
			if (
				isset($payload[$payloadIndex]['is_blank']) &&
				!empty($payload[$payloadIndex]['is_blank']) &&
				$payload[$payloadIndex]['is_blank'] != 'false'
			) {
				require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-metasync-template.php';
				$pageTemplate = Metasync_Template::TEMPLATE_NAME;
			}
			if($isOttoAiPage){
				// Change the page template from default to  Metasync Template
				$pageTemplate = Metasync_Template::TEMPLATE_NAME;
			}
			$this->metasync_write_page_template($post_id, $pageTemplate);
		}
		return rest_ensure_response($updatePages->data);
	}

	/**
	 * The page template this site actually uses for a given post type.
	 *
	 * Content Genius has no idea which template a site's posts are built on, and
	 * neither does the converter. Hardcoding one downgraded every synced post;
	 * leaving the field empty is no better, because WordPress then falls back to
	 * the theme's default single template -- on a theme-builder site that is a
	 * bare, unstyled layout.
	 *
	 * So infer it: whatever the clear majority of this site's existing published
	 * entries of the same type already use.
	 *
	 * @param string $post_type
	 * @return string Template slug, or '' when the site has no clear convention.
	 */
	private function metasync_prevailing_post_template($post_type)
	{
		$post_type = sanitize_key($post_type);

		if ('' === $post_type) {
			return '';
		}

		$cache_key = 'metasync_prevailing_tpl_' . $post_type;
		$cached    = get_transient($cache_key);

		if (false !== $cached) {
			return is_string($cached) ? $cached : '';
		}

		global $wpdb;

		// Never propagate a template this plugin wrote itself.
		$owned = $this->metasync_plugin_owned_templates();

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- REST admin endpoint over the plugin custom table — no WordPress API exists
			$wpdb->prepare(
				'SELECT pm.meta_value AS tpl, COUNT(*) AS hits
				 FROM ' . $wpdb->postmeta . ' pm
				 INNER JOIN ' . $wpdb->posts . " p ON p.ID = pm.post_id
				 WHERE pm.meta_key = '_wp_page_template'
				   AND pm.meta_value <> ''
				   AND pm.meta_value <> 'default'
				   AND pm.meta_value NOT IN (" . implode(',', array_fill(0, count($owned), '%s')) . ")
				   AND p.post_type = %s
				   AND p.post_status = 'publish'
				 GROUP BY pm.meta_value
				 ORDER BY hits DESC",
				array_merge($owned, array($post_type))
			)
		);

		$prevailing = '';

		if (!empty($rows)) {
			// Measure the majority against every published entry of this type,
			// not just the ones that set a template. Counting only the latter
			// would let a handful of outliers on a special template read as a
			// site-wide convention on a site whose posts otherwise use the
			// theme default.
			$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- REST admin endpoint over the plugin custom table — no WordPress API exists
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'",
					$post_type
				)
			);

			$top = (int) $rows[0]->hits;

			// Only adopt a convention that is genuinely a convention: several
			// posts, and a clear majority of the site's published entries.
			if ($top >= 3 && $total > 0 && ($top / $total) >= 0.6) {
				$prevailing = (string) $rows[0]->tpl;
			}
		}

		set_transient($cache_key, $prevailing, 6 * HOUR_IN_SECONDS);

		return $prevailing;
	}

	/**
	 * Give a synced post the template the rest of the site uses.
	 *
	 * Only ever fills a blank -- an existing choice is never touched.
	 *
	 * Beyond brand-new inserts this also covers two cases that cannot regress
	 * anything a visitor is currently seeing: posts this plugin created itself
	 * (marked with `metasync_post`), and posts that have never been published.
	 * Everything else -- content the site author built by hand -- is left alone.
	 *
	 * @param int    $post_id
	 * @param string $post_type
	 * @param bool   $is_new    Whether this sync actually inserted the post.
	 * @return void
	 */
	private function metasync_adopt_site_post_template($post_id, $post_type, $is_new)
	{
		if (!$post_id) {
			return;
		}

		$current = (string) get_post_meta($post_id, '_wp_page_template', true);

		if ('' !== $current && 'default' !== $current) {
			return;
		}

		$is_plugin_post  = ('yes' === get_post_meta($post_id, 'metasync_post', true));
		$never_published = in_array(get_post_status($post_id), array('draft', 'pending', 'auto-draft'), true);

		if (!$is_new && !$is_plugin_post && !$never_published) {
			return;
		}

		$prevailing = $this->metasync_prevailing_post_template($post_type);

		if ('' === $prevailing) {
			return;
		}

		update_post_meta($post_id, '_wp_page_template', $prevailing);
	}

	/**
	 * Page templates this plugin writes itself.
	 *
	 * Only these may be cleared when a sync carries the neutral 'default' value.
	 * Anything else stored in `_wp_page_template` was chosen in the editor and
	 * has to survive the sync -- notably 'elementor_header_footer' (Elementor
	 * Full Width), which the plugin never writes, so finding it there always
	 * means the user selected it.
	 *
	 * @return array
	 */
	private function metasync_plugin_owned_templates()
	{
		require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-metasync-template.php';

		return array(Metasync_Template::TEMPLATE_NAME, 'elementor_canvas');
	}

	/**
	 * Whether converter-generated builder meta may set `_wp_page_template`.
	 *
	 * Everything reaching this point was asserted by the converter, not chosen
	 * by anyone -- including 'elementor_canvas', which it emits for every page.
	 * So the incoming value carries no authority: builder meta may fill a blank
	 * and may replace a template this plugin wrote itself, but it must never
	 * overwrite one selected in the editor.
	 *
	 * Deliberate templates (OTTO pages, landing pages) do not come through here;
	 * they are written by metasync_write_page_template().
	 *
	 * @param int $post_id
	 * @return bool
	 */
	private function metasync_can_write_page_template($post_id)
	{
		$current = get_post_meta($post_id, '_wp_page_template', true);

		// Nothing worth keeping.
		if ('' === $current || 'default' === $current) {
			return true;
		}

		// Only replace leftovers this plugin put there in the first place.
		return in_array($current, $this->metasync_plugin_owned_templates(), true);
	}

	/**
	 * Store a page template, preserving one the user selected.
	 *
	 * @param int    $post_id
	 * @param string $pageTemplate
	 * @return void
	 */
	private function metasync_write_page_template($post_id, $pageTemplate)
	{
		if ('default' !== $pageTemplate) {
			update_post_meta($post_id, '_wp_page_template', $pageTemplate);
			return;
		}

		$current = get_post_meta($post_id, '_wp_page_template', true);

		if ('' !== $current && in_array($current, $this->metasync_plugin_owned_templates(), true)) {
			delete_post_meta($post_id, '_wp_page_template');
		}
	}

	/**
	 * Apply builder meta while protecting the post's chosen page template.
	 *
	 * @param int   $post_id
	 * @param array $meta
	 * @param bool  $overwrite Replace existing meta, or only add when absent.
	 * @return void
	 */
	private function metasync_apply_builder_meta($post_id, array $meta, $overwrite = true)
	{
		foreach ($meta as $key => $value) {
			if ('_wp_page_template' === $key && !$this->metasync_can_write_page_template($post_id)) {
				continue;
			}

			if ($overwrite) {
				update_post_meta($post_id, $key, $value);
			} else {
				add_post_meta($post_id, $key, $value, true);
			}
		}
	}

	/**
	 * Persist the three Content Genius SEO payload fields for a publish.
	 *
	 * schema_jsonld  -> _metasync_ca_schema_jsonld (rendered as-is by
	 *                   Metasync_Schema_Markup::output_schema_markup())
	 * canonical_url  -> _metasync_canonical_url (top tier of the canonical
	 *                   precedence chain, rendered by the SEO output)
	 * html_lang      -> _metasync_html_lang (applied to <html lang> via the
	 *                   language_attributes filter)
	 *
	 * Every field is optional and validated independently; an absent or
	 * unusable value never touches stored meta, so publishes that omit these
	 * fields (untyped/English articles) render exactly as before. Writes use
	 * update semantics so a republish refreshes all three values.
	 *
	 * @param int   $post_id Post the payload belongs to.
	 * @param array $payload One createItem/updateItems payload item.
	 * @return void
	 */
	private function apply_ca_seo_payload_fields($post_id, array $payload)
	{
		if (isset($payload['schema_jsonld']) && is_string($payload['schema_jsonld'])) {
			$jsonld = trim($payload['schema_jsonld']);
			$decoded = ($jsonld !== '') ? json_decode($jsonld) : null;
			# Only a JSON object or array is a schema document; scalars and
			# parse failures are dropped rather than stored and emitted.
			if (is_object($decoded) || is_array($decoded)) {
				# wp_slash(): update_post_meta() runs wp_unslash() on the value,
				# and this string comes from get_json_params() already unslashed —
				# without re-slashing, every backslash escape (\", \n, \uXXXX)
				# would be stripped on the way to the DB, corrupting (often
				# invalidating) the stored JSON after it passed validation.
				# Same convention as the OTTO persistence layer.
				update_post_meta($post_id, '_metasync_ca_schema_jsonld', wp_slash($jsonld));
			}
		}
		if (isset($payload['canonical_url']) && $payload['canonical_url'] !== '') {
			$canonical = Metasync_Canonical_Sanitizer::sanitize_for_save($payload['canonical_url']);
			if ($canonical !== '') {
				update_post_meta($post_id, '_metasync_canonical_url', $canonical);
			}
		}
		if (isset($payload['html_lang']) && $payload['html_lang'] !== '') {
			$html_lang = $this->sanitize_ca_html_lang($payload['html_lang']);
			if ($html_lang !== '') {
				update_post_meta($post_id, '_metasync_html_lang', $html_lang);
			}
		}
	}

	/**
	 * Validate a Content Genius html_lang payload value.
	 *
	 * Accepts language tags shaped like the WP <html lang> attribute itself
	 * writes ("en", "en-US", "pt-BR", "zh-Hans"): a 2-3 letter primary tag
	 * followed by optional dash-separated subtags. Anything else is dropped —
	 * an invalid value must never replace the tag WP would have emitted.
	 *
	 * @param mixed $value Raw payload value.
	 * @return string Valid language tag, or '' when unusable.
	 */
	private function sanitize_ca_html_lang($value)
	{
		$value = is_string($value) ? sanitize_text_field($value) : '';
		return (1 === preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $value)) ? $value : '';
	}

	public function delete_page($request = null)
	{
		# delete_item() already returns a full REST response (204/400/404/500);
		# wrapping it in rest_ensure_response again mangles WP_Error envelopes.
		return $this->delete_item($request); // deleting page
	}

	/**
	 * Data or Response received from HeartBeat API for admin area.
	 */
	public function lgSendCustomerPostParams()
	{
		$sync_request = new Metasync_Sync_Requests();
		$response = $sync_request->SyncCustomerParams();

		$responseCode = Metasync_Sync_Requests::get_response_code($response);
		if ($responseCode == 200) {
			# Use current_time('mysql') for consistency with cron heartbeat.
			$send_auth_token_timestamp = Metasync::get_option();
			$send_auth_token_timestamp['general']['send_auth_token_timestamp'] = current_time('mysql');
			Metasync::set_option($send_auth_token_timestamp);
		}
	}

	public function sync_heartbeat_data()
	{
		$sync_heartbeat_data = new Metasync_Sync_Requests();
		$response = $sync_heartbeat_data->SyncCustomerParams();

		$responseCode = Metasync_Sync_Requests::get_response_code($response);
		if ($responseCode == 200) {
			return rest_ensure_response($response);
		}
		return rest_ensure_response($response);
	}

	public function get_heartbeat_errorlogs()
	{
		$heartbeat_error_db = new Metasync_HeartBeat_Error_Monitor_Database();
		$response = $heartbeat_error_db->getAllRecords();

		if (!empty($response)) {
			return rest_ensure_response($response);
		}
		return rest_ensure_response(['Error logs not found']);
	}

	/**
	 * Search Atlas Connect Callback Permission Validation
	 *
	 * Validates the nonce token before Search Atlas delivers the API key and Otto UUID.
	 * Does NOT create a WordPress login session.
	 * Validates the nonce token in the x-api-key header
	 */
	public function validate_searchatlas_callback_permission($request)
	{
		try {
			// Step 1: Validate nonce token format from header
			$nonce_token = $request->get_header('x-api-key');
			$format_validation = $this->validate_searchatlas_nonce_format($nonce_token);

			if (is_wp_error($format_validation)) {
				return $format_validation;
			}

			// Step 2: Validate token exists and is not expired (READ-ONLY check)
			// BUGFIX: Don't call validate_deterministic_searchatlas_token() here because it marks token as used!
			// Just check if token exists and hasn't expired
			if (empty($nonce_token) || strlen($nonce_token) < 32) {
				return new WP_Error(
					'invalid_nonce_token',
					'Invalid nonce token format',
					array('status' => 401)
				);
			}

			// Check token exists in transients (read-only - don't modify)
			// Try transient first, then fall back to wp_options (handles object cache issues)
			$transient_key = get_transient('metasync_sa_connect_active_' . $nonce_token);

			if (empty($transient_key) && wp_using_ext_object_cache()) {
				$transient_key = $this->get_sso_token_from_db($nonce_token);
			}

			if (empty($transient_key)) {
				return new WP_Error(
					'invalid_nonce_token',
					'Invalid or expired nonce token',
					array('status' => 401)
				);
			}

			// Check token metadata exists (read-only)
			$token_metadata = get_transient($transient_key);

			if ((empty($token_metadata) || !is_array($token_metadata)) && wp_using_ext_object_cache()) {
				$token_metadata = $this->get_sso_metadata_from_db($transient_key);
			}

			if (empty($token_metadata) || !is_array($token_metadata)) {
				return new WP_Error(
					'invalid_nonce_token',
					'Invalid nonce token',
					array('status' => 401)
				);
			}

			// Check not expired (read-only)
			if (isset($token_metadata['expires']) && time() > $token_metadata['expires']) {
				return new WP_Error(
					'invalid_nonce_token',
					'Nonce token expired',
					array('status' => 401)
				);
			}

			// Permission granted - but don't mark token as used yet!
			// The main handler will do that after successful processing
			return true;
		} catch (Exception $e) {
			return new WP_Error(
				'permission_validation_error',
				'Internal error during permission validation',
				array('status' => 500)
			);
		}
	}

	/**
	 * Read SSO active token directly from DB, bypassing object cache.
	 *
	 * On sites with external object cache (Redis, Memcached, LiteSpeed), the
	 * transient set during the admin AJAX request may not be visible to the
	 * REST callback from SA servers (different process/cache context).
	 *
	 * Checks the companion _transient_timeout_ row to honor expiry.
	 *
	 * @param string $nonce_token The nonce token from the x-api-key header
	 * @return string|false The metadata transient key, or false
	 */
	private function get_sso_token_from_db($nonce_token)
	{
		global $wpdb;

		$option_name = '_transient_metasync_sa_connect_active_' . $nonce_token;
		$timeout_name = '_transient_timeout_metasync_sa_connect_active_' . $nonce_token;

		// Check expiry first
		$timeout = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- REST admin endpoint — manual transient/option surgery with no API equivalent
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
				$timeout_name
			)
		);

		if ($timeout && (int) $timeout < time()) {
			// Expired — clean up orphan rows
			$wpdb->delete($wpdb->options, array('option_name' => $option_name)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- REST admin endpoint — manual transient/option surgery with no API equivalent
			$wpdb->delete($wpdb->options, array('option_name' => $timeout_name)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- REST admin endpoint — manual transient/option surgery with no API equivalent
			return false;
		}

		$value = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- REST admin endpoint — manual transient/option surgery with no API equivalent
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
				$option_name
			)
		);

		return $value ?: false;
	}

	/**
	 * Read SSO token metadata directly from DB, bypassing object cache.
	 *
	 * Checks the companion _transient_timeout_ row to honor expiry.
	 *
	 * @param string $transient_key The transient key holding the token metadata
	 * @return array|false The token metadata array, or false
	 */
	private function get_sso_metadata_from_db($transient_key)
	{
		global $wpdb;

		$option_name = '_transient_' . $transient_key;
		$timeout_name = '_transient_timeout_' . $transient_key;

		// Check expiry first
		$timeout = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- REST admin endpoint — manual transient/option surgery with no API equivalent
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
				$timeout_name
			)
		);

		if ($timeout && (int) $timeout < time()) {
			$wpdb->delete($wpdb->options, array('option_name' => $option_name)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- REST admin endpoint — manual transient/option surgery with no API equivalent
			$wpdb->delete($wpdb->options, array('option_name' => $timeout_name)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- REST admin endpoint — manual transient/option surgery with no API equivalent
			return false;
		}

		$value = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- REST admin endpoint — manual transient/option surgery with no API equivalent
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
				$option_name
			)
		);

		if ($value) {
			$unserialized = maybe_unserialize($value);
			return is_array($unserialized) ? $unserialized : false;
		}

		return false;
	}

	/**
	 * Delete an SSO transient and its DB fallback rows.
	 *
	 * When external object cache is active, delete_transient() only removes
	 * the cache entry. This also removes the wp_options rows written by the
	 * DB fallback in create_searchatlas_nonce_token().
	 *
	 * @param string $transient_name Transient name (without _transient_ prefix)
	 */
	private function delete_sso_transient($transient_name)
	{
		delete_transient($transient_name);
		if (wp_using_ext_object_cache()) {
			global $wpdb;
			$wpdb->delete($wpdb->options, array('option_name' => '_transient_' . $transient_name)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- REST admin endpoint — manual transient/option surgery with no API equivalent
			$wpdb->delete($wpdb->options, array('option_name' => '_transient_timeout_' . $transient_name)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- REST admin endpoint — manual transient/option surgery with no API equivalent
		}
	}

	/**
	 * Set an SSO transient and its DB fallback rows.
	 *
	 * When external object cache is active, set_transient() only writes to
	 * cache. This also writes to wp_options so cross-process reads work.
	 *
	 * @param string $transient_name Transient name (without _transient_ prefix)
	 * @param mixed  $value          Value to store
	 * @param int    $expiration     Expiration in seconds
	 */
	private function set_sso_transient($transient_name, $value, $expiration)
	{
		set_transient($transient_name, $value, $expiration);
		if (wp_using_ext_object_cache()) {
			global $wpdb;
			$wpdb->replace($wpdb->options, array( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- REST admin endpoint — manual transient/option surgery with no API equivalent
				'option_name'  => '_transient_' . $transient_name,
				'option_value' => maybe_serialize($value),
				'autoload'     => 'no',
			));
			$wpdb->replace($wpdb->options, array( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- REST admin endpoint — manual transient/option surgery with no API equivalent
				'option_name'  => '_transient_timeout_' . $transient_name,
				'option_value' => time() + $expiration,
				'autoload'     => 'no',
			));
		}
	}

    /**
     * Validate Search Atlas connect token for callback
     * SECURITY FIX (CVE-2025-14386): Only validates against time-limited transient tokens
     * Tokens must be created by generate_searchatlas_connect_url() and stored in transients
     */
    private function validate_deterministic_searchatlas_token($token)
    {
        if (empty($token) || strlen($token) < 32) {
            return false;
        }

        // SECURITY FIX: Token MUST exist in transients (created by generate_searchatlas_connect_url)
        // We do NOT fall back to apikey - this was the vulnerability!
        $transient_key = get_transient('metasync_sa_connect_active_' . $token);

        // Fallback: read directly from DB when object cache misses
        if (empty($transient_key) && wp_using_ext_object_cache()) {
            $transient_key = $this->get_sso_token_from_db($token);
        }

        if (empty($transient_key)) {
            return false;
        }

        // Token found - validate metadata
        $token_metadata = get_transient($transient_key);

        // Fallback: read metadata directly from DB
        if ((empty($token_metadata) || !is_array($token_metadata)) && wp_using_ext_object_cache()) {
            $token_metadata = $this->get_sso_metadata_from_db($transient_key);
        }

        if (empty($token_metadata) || !is_array($token_metadata)) {
            $this->delete_sso_transient('metasync_sa_connect_active_' . $token);
            return false;
        }

        // Check expiration
        if (isset($token_metadata['expires']) && time() > $token_metadata['expires']) {
            $this->delete_sso_transient($transient_key);
            $this->delete_sso_transient('metasync_sa_connect_active_' . $token);
            return false;
        }

        // Check if already used for callback (single-use enforcement)
        if (isset($token_metadata['callback_used']) && $token_metadata['callback_used'] === true) {
            return false;
        }

        // Mark token as used for callback (single-use)
        // Uses set_sso_transient to propagate callback_used to DB on object cache sites
        $token_metadata['callback_used'] = true;
        $token_metadata['callback_at'] = time();
        $this->set_sso_transient($transient_key, $token_metadata, 300);

        // BUGFIX: Only delete the active token mapping if BOTH operations are complete
        // This allows user login and API callback to happen in any order without race conditions
        if (isset($token_metadata['used']) && $token_metadata['used'] === true) {
            // Both callback and login are done - safe to delete mapping
            $this->delete_sso_transient('metasync_sa_connect_active_' . $token);
        }
        // Otherwise, keep the mapping so user login can still find the token

        return true;
    }

    /**
     * Check if token is an enhanced SALT-based token
     */

    /**
     * Validate enhanced SALT-based Search Atlas connect token
     */

    /**
     * Validate legacy Search Atlas connect token (backward compatibility)
     */




	/**
	 * Handle Search Atlas Connect Callback (REST API)
	 *
	 * Called by the Search Atlas platform after admin authenticates on their dashboard.
	 * Receives the Search Atlas API key and Otto UUID and stores them in WordPress options.
	 * Does NOT create a WordPress login session.
	 * Processes the callback from Search Atlas platform with new API key
	 */
	public function handle_searchatlas_api_callback($request)
	{
		try {
			// Step 1: Validate nonce token from header
			$nonce_token = $request->get_header('x-api-key');
			$nonce_validation = $this->validate_searchatlas_nonce_format($nonce_token);
			
			if (is_wp_error($nonce_validation)) {
				return $nonce_validation;
			}
			
			// Step 2: Validate request body structure
			$body_params = $request->get_json_params();
			$body_validation = $this->validate_searchatlas_request_body($body_params);
			
			if (is_wp_error($body_validation)) {
				return $body_validation;
			}
			
			// Step 3: Extract and validate individual parameters
			$validated_params = $this->extract_and_validate_searchatlas_params($body_params);
			
			if (is_wp_error($validated_params)) {
				return $validated_params;
			}
			
			// Step 4: Validate nonce token by regenerating it
			if (!$this->validate_deterministic_searchatlas_token($nonce_token)) {
				return new WP_Error(
					'invalid_nonce', 
					'Invalid nonce token',
					array('status' => 401)
				);
			}
			
			// Step 5: Process the callback and update settings
			$success = $this->mark_searchatlas_nonce_used(
				$nonce_token,
				$validated_params['api_key'],
				$validated_params['uuid'],
				$validated_params['status_code'],
				$validated_params['is_whitelabel'],
				$validated_params['whitelabel_domain'],
				$validated_params['whitelabel_logo'],
				$validated_params['whitelabel_company_name'],
				$validated_params['whitelabel_otto']
			);
			
			if (!$success) {
				return new WP_Error(
					'update_failed',
					'Failed to update plugin settings',
					array('status' => 500)
				);
			}
			
			// Step 6: Return success response
			return rest_ensure_response(array(
				'success' => true,
				'message' => 'Search Atlas connect callback processed successfully',
				'data' => array(
					'status_code' => $validated_params['status_code'],
					'api_key_updated' => $validated_params['status_code'] === 200,
					'whitelabel_enabled' => $validated_params['is_whitelabel'],
					'effective_domain' => Metasync::get_dashboard_domain()
				)
			));

		} catch (Exception $e) {
			return new WP_Error(
				'internal_error',
				'Internal server error occurred while processing Search Atlas connect callback',
				array('status' => 500)
			);
		}
	}

	/**
	 * Validate Search Atlas connect nonce token format
	 * 
	 * @param string $nonce_token The nonce token to validate
	 * @return true|WP_Error True if valid, WP_Error if invalid
	 */
	private function validate_searchatlas_nonce_format($nonce_token)
	{
		// Check if nonce token is provided
		if (empty($nonce_token)) {
			return new WP_Error(
				'missing_nonce_token',
				'Missing x-api-key header with nonce token',
				array('status' => 401, 'field' => 'x-api-key')
			);
		}
		
		// Check nonce token format (should be Plugin Auth Token - at least 8 characters)
		if (strlen($nonce_token) < 8) {
			return new WP_Error(
				'invalid_nonce_format',
				'Invalid nonce token format. Token too short',
				array('status' => 400, 'field' => 'x-api-key')
			);
		}
		
		return true;
	}
	
	/**
	 * Validate Search Atlas connect request body structure
	 * 
	 * @param mixed $body_params Request body parameters
	 * @return true|WP_Error True if valid, WP_Error if invalid
	 */
	private function validate_searchatlas_request_body($body_params)
	{
		// Check if body exists and is valid JSON
		if (empty($body_params)) {
			return new WP_Error(
				'empty_request_body',
				'Request body is empty or invalid JSON',
				array('status' => 400)
			);
		}
		
		// Check if body is an array (parsed JSON object)
		if (!is_array($body_params)) {
			return new WP_Error(
				'invalid_request_body',
				'Request body must be a valid JSON object',
				array('status' => 400)
			);
		}
		
		return true;
	}
	
	/**
	 * Extract and validate individual Search Atlas connect parameters
	 * 
	 * @param array $body_params Request body parameters
	 * @return array|WP_Error Validated parameters array or WP_Error
	 */
	public function extract_and_validate_searchatlas_params($body_params)
	{
		$validation_errors = array();
		
		// Extract parameters
		$api_key = isset($body_params['api_key']) ? trim($body_params['api_key']) : '';
		$uuid = isset($body_params['uuid']) ? trim($body_params['uuid']) : '';
		$status_code = isset($body_params['status_code']) ? $body_params['status_code'] : 200;
		
		// Validate api_key
		if (empty($api_key)) {
			$validation_errors['api_key'] = 'API key is required';
		} elseif (!is_string($api_key)) {
			$validation_errors['api_key'] = 'API key must be a string';
		} elseif (strlen($api_key) < 10) {
			$validation_errors['api_key'] = 'API key must be at least 10 characters long';
		} elseif (strlen($api_key) > 255) {
			$validation_errors['api_key'] = 'API key must not exceed 255 characters';
		} elseif (!preg_match('/^[a-zA-Z0-9\-_\.]+$/', $api_key)) {
			$validation_errors['api_key'] = 'API key contains invalid characters. Only alphanumeric, dash, underscore, and dot allowed';
		}
		
		// Validate uuid
		// The OTTO Pixel UUID must be a real UUID. Anything else (a WordPress
		// username such as "raza.imran" from an unregistered-project SSO, or any
		// other arbitrary text) breaks OTTO SSR authentication once stored, so a
		// non-UUID is rejected with 422 and nothing is persisted.
		if (empty($uuid)) {
			$validation_errors['uuid'] = 'UUID is required';
		} elseif (!is_string($uuid)) {
			$validation_errors['uuid'] = 'UUID must be a string';
		} elseif (!Metasync::is_valid_uuid($uuid)) {
			$validation_errors['uuid'] = 'UUID must be a valid UUID';
		}
		
		// Validate status_code
		if (!is_numeric($status_code)) {
			$validation_errors['status_code'] = 'Status code must be a number';
		} else {
			$status_code = intval($status_code);
			if ($status_code < 100 || $status_code >= 600) {
				$validation_errors['status_code'] = 'Status code must be between 100 and 599';
			}
		}
		
		// Extract and validate whitelabel fields
		$is_whitelabel = isset($body_params['is_whitelabel']) ? $body_params['is_whitelabel'] : false;
		
		// Validate is_whitelabel
		if (isset($body_params['is_whitelabel']) && !is_bool($body_params['is_whitelabel'])) {
			// Handle string representations of boolean
			if (is_string($body_params['is_whitelabel'])) {
				$whitelabel_string = strtolower($body_params['is_whitelabel']);
				if (in_array($whitelabel_string, ['true', '1', 'yes', 'on'])) {
					$is_whitelabel = true;
				} elseif (in_array($whitelabel_string, ['false', '0', 'no', 'off', ''])) {
					$is_whitelabel = false;
				} else {
					$validation_errors['is_whitelabel'] = 'is_whitelabel must be a boolean value (true/false)';
				}
			} else {
				$validation_errors['is_whitelabel'] = 'is_whitelabel must be a boolean value';
			}
		}
		
		// BUSINESS RULE: If is_whitelabel is false/null, disregard all other whitelabel fields
		if (!$is_whitelabel) {
			// Force all whitelabel fields to empty when is_whitelabel is false
			$whitelabel_domain = '';
			$whitelabel_logo = '';
			$whitelabel_company_name = '';
			$whitelabel_otto = '';
		} else {
			// Only extract and validate whitelabel fields when is_whitelabel is true
			$whitelabel_domain = isset($body_params['whitelabel_domain']) ? trim($body_params['whitelabel_domain']) : '';
			$whitelabel_logo = isset($body_params['whitelabel_logo']) ? trim($body_params['whitelabel_logo']) : '';
			$whitelabel_company_name = isset($body_params['whitelabel_company_name']) ? trim($body_params['whitelabel_company_name']) : '';
			$whitelabel_otto = isset($body_params['whitelabel_otto']) ? trim($body_params['whitelabel_otto']) : '';
			
			// Validate whitelabel_domain (optional but must be valid URL if provided)
			if (!empty($whitelabel_domain)) {
				if (!is_string($whitelabel_domain)) {
					$validation_errors['whitelabel_domain'] = 'Whitelabel domain must be a string';
				} elseif (strlen($whitelabel_domain) > 255) {
					$validation_errors['whitelabel_domain'] = 'Whitelabel domain must not exceed 255 characters';
				} elseif (!filter_var($whitelabel_domain, FILTER_VALIDATE_URL)) {
					$validation_errors['whitelabel_domain'] = 'Whitelabel domain must be a valid URL';
				} elseif (!in_array(wp_parse_url($whitelabel_domain, PHP_URL_SCHEME), ['http', 'https'])) {
					$validation_errors['whitelabel_domain'] = 'Whitelabel domain must use http or https protocol';
				}
			}
			
			// Validate whitelabel_logo (permissive validation - invalid URLs won't fail POST)
			if (!empty($whitelabel_logo)) {
				// Basic validation - only fail POST for serious issues
				if (!is_string($whitelabel_logo)) {
					$validation_errors['whitelabel_logo'] = 'Whitelabel logo must be a string';
				} elseif (strlen($whitelabel_logo) > 1000) {
					$validation_errors['whitelabel_logo'] = 'Whitelabel logo URL must not exceed 500 characters';
				} else {
					// If URL is invalid, we'll clear it later but not fail the POST
					if (!filter_var($whitelabel_logo, FILTER_VALIDATE_URL) || 
						!in_array(wp_parse_url($whitelabel_logo, PHP_URL_SCHEME), ['http', 'https'])) {
						// Don't add to validation_errors - let POST succeed but clear the field
					}
				}
			}
			
			// Validate whitelabel_company_name (maps to Plugin Name)
			if (!empty($whitelabel_company_name)) {
				if (!is_string($whitelabel_company_name)) {
					$validation_errors['whitelabel_company_name'] = 'Whitelabel company name must be a string';
				} elseif (strlen($whitelabel_company_name) > 100) {
					$validation_errors['whitelabel_company_name'] = 'Whitelabel company name must not exceed 100 characters';
				} elseif (
						(
							!preg_match('/^[A-Za-z0-9.!#$%&\'*+\/?^_{}|~-]+@[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)+$/', $whitelabel_company_name)
							|| filter_var($whitelabel_company_name, FILTER_VALIDATE_EMAIL) === false
						)
						&& !preg_match('/^[a-zA-Z0-9\s\-\.\&\(\)\,\'\"]+$/', $whitelabel_company_name)
					) {
					$validation_errors['whitelabel_company_name'] = 'Whitelabel company name contains invalid characters. Only letters, numbers, spaces, and common punctuation allowed';
				}
			}
		}
		
		// Return validation errors if any
		if (!empty($validation_errors)) {
			return new WP_Error(
				'validation_failed',
				'Request validation failed',
				array(
					'status' => 422,
					'validation_errors' => $validation_errors
				)
			);
		}
		
		// Return sanitized and validated parameters
		return array(
			'api_key' => sanitize_text_field($api_key),
			'uuid' => sanitize_text_field($uuid),
			'status_code' => $status_code,
			'is_whitelabel' => $is_whitelabel,
			'whitelabel_domain' => !empty($whitelabel_domain) ? esc_url_raw($whitelabel_domain) : '',
			// Only store logo if it's a valid URL, otherwise store empty string
			'whitelabel_logo' => (!empty($whitelabel_logo) && filter_var($whitelabel_logo, FILTER_VALIDATE_URL)) ? esc_url_raw($whitelabel_logo) : '',
			'whitelabel_company_name' => !empty($whitelabel_company_name) ? sanitize_text_field($whitelabel_company_name) : '',
			'whitelabel_otto' => !empty($whitelabel_otto) ? sanitize_text_field($whitelabel_otto) : ''
		);
	}

	/**
	 * Create standardized error response for Search Atlas connect endpoints
	 * 
	 * @param string $error_code Error code identifier
	 * @param string $message Human-readable error message
	 * @param int $status_code HTTP status code
	 * @param array $additional_data Additional error context
	 * @return WP_Error Formatted error response
	 */

    /**
     * Mark Search Atlas connect nonce as used and store the API key and Otto UUID
     * Enhanced with whitelabel support including logo and company name
     */
    public function mark_searchatlas_nonce_used($token, $new_api_key, $new_otto_uuid, $status_code = 200, $is_whitelabel = false, $whitelabel_domain = '', $whitelabel_logo = '', $whitelabel_company_name = '', $whitelabel_otto = '')
    {
        try {
            // DEBUG: Log that callback processing started

            // Validate token parameter
            if (empty($token)) {
                return false;
            }

            // No need to validate stored token data - token is deterministic
            // Simply proceed with updating plugin settings
            
            // Update plugin settings
            $options = Metasync::get_option();
            
            if (!is_array($options)) {
                $options = array();
            }
            
            if (!isset($options['general'])) {
                $options['general'] = array();
            }
            // Only update the API key in settings if status_code is 200 (success)
            if ($status_code === 200) {
                // Encrypt the API key at rest; never store it in cleartext.
                $options['general']['searchatlas_api_key'] = Metasync::encrypt_api_key($new_api_key);

                // Defense-in-depth: the validator upstream already rejects a
                // non-UUID with 422, but this method is also called directly
                // (pull-based connect, tests, future callers), so the UUID is
                // only stored when it passes the shared shape check. Anything
                // else — a username landing here from an unregistered-project
                // SSO — fails safe: the key is saved, the UUID is not.
                if (Metasync::is_valid_uuid($new_otto_uuid)) {
                    $options['general']['otto_pixel_uuid'] = $new_otto_uuid;
                } else {
                    error_log('MetaSync SA Connect: mark_searchatlas_nonce_used - refusing to store invalid OTTO Pixel UUID');
                }
                // Note: OTTO SSR is always enabled by default, no need to set

                // Granular otto_config_status: record when SSO completed (ISO 8601 UTC)
                $options['general']['sso_completed_at'] = gmdate('Y-m-d\TH:i:s\Z');

                // Update authentication timestamp for polling detection (legacy - keeping for compatibility)
                $options['general']['send_auth_token_timestamp'] = current_time('mysql');

                // Set nonce-specific success flag for polling detection
                // This ensures only the specific nonce that was authenticated reports success
                // Uses set_sso_transient to also write to DB on object cache sites
                $success_key = 'metasync_sa_connect_success_' . md5($token);
                $this->set_sso_transient($success_key, true, 300);

                // The terminal analytics claim is made when the successful
                // heartbeat event is emitted, after the connection is stored.

                // Clear JWT token cache when API key is updated to ensure fresh tokens
                $this->clear_jwt_token_cache();

            } else {
            }
            
            // Map whitelabel fields consistently (regardless of status_code).
            // Platform values only ever OVERWRITE local branding when they are
            // actually sent — a plain (non-whitelabel) connect must not blank
            // locally configured white-label identity, the same preservation
            // rule the reset flows follow. Both readers
            // (get_effective_plugin_name(), get_whitelabel_otto_name()) test
            // with !empty(), so an omitted key keeps whatever was stored.
            if (!empty($whitelabel_company_name)) {
                $options['general']['white_label_plugin_name'] = $whitelabel_company_name;
            }

            // whitelabel_otto → OTTO Features naming (separate from plugin name)
            if (!empty($whitelabel_otto)) {
                $options['general']['whitelabel_otto_name'] = $whitelabel_otto;
            }
            
            // Store whitelabel settings (hidden from UI but accessible to plugin logic).
            // Same preservation rule: a non-whitelabel connect leaves an
            // existing local white-label configuration untouched; platform
            // values only land when the platform actually reports them.
            if ($is_whitelabel) {
                if (!isset($options['whitelabel'])) {
                    $options['whitelabel'] = array();
                }

                $options['whitelabel']['is_whitelabel'] = true;
                if (!empty($whitelabel_domain)) {
                    $options['whitelabel']['domain'] = $whitelabel_domain;
                }
                if (!empty($whitelabel_logo)) {
                    $options['whitelabel']['logo'] = $whitelabel_logo;
                }
                $options['whitelabel']['updated_at'] = time();
            }
            
            // Log whitelabel configuration
            if ($is_whitelabel) {
                $log_parts = array('Whitelabel mode enabled');
                if (!empty($whitelabel_domain)) {
                    $log_parts[] = 'domain: ' . $whitelabel_domain;
                }
                if (!empty($whitelabel_logo)) {
                    $log_parts[] = 'logo: ' . $whitelabel_logo;
                }
                if (!empty($whitelabel_company_name)) {
                    $log_parts[] = 'company: ' . $whitelabel_company_name;
                }
                if (!empty($whitelabel_otto)) {
                    $log_parts[] = 'otto: ' . $whitelabel_otto;
                }
                
            }
            
            $save_result = Metasync::set_option($options);
            Metasync::invalidate_api_key_cache();

            if (!$save_result) {
                error_log('MetaSync SA Connect: mark_searchatlas_nonce_used - Failed to save plugin options'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
            } else {
                if ($status_code === 200) {
                    // Option 1: Set heartbeat cache and last-known to CONNECTED so dashboard shows iframe immediately.
                    // If the immediate heartbeat then fails (e.g. backoff), Option 2 prevents overwriting this to DISCONNECTED.
                    $cache_data = array(
                        'status' => true,
                        'timestamp' => time(),
                        'cached_until' => time() + 300,
                        'updated_by' => 'callback_success_optimistic',
                    );
                    set_transient('metasync_heartbeat_status_cache', $cache_data, 300);
                    update_option('metasync_last_known_connection_state', true);
                    do_action('metasync_heartbeat_state_key_pending'); // PR3: burst mode
                    $this->trigger_immediate_heartbeat_after_sa_connect($token);
                }
            }

            return true;
            
        } catch (Exception $e) {
            error_log('MetaSync SA Connect: mark_searchatlas_nonce_used Error - ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
        return false;
        }
    }
    
    /**
     * Clear cached JWT tokens
     * Useful when authentication is reset or API key changes
     */
    private function clear_jwt_token_cache()
    {
        global $wpdb;
        
        // Clear all JWT token transients
        $deleted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- REST admin endpoint — manual transient/option surgery with no API equivalent
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                '_transient_metasync_jwt_token_%'
            )
        );
        
        // Also clear timeout transients
        $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- REST admin endpoint — manual transient/option surgery with no API equivalent
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                '_transient_timeout_metasync_jwt_token_%'
            )
        );
        

    }
    
    /**
     * Trigger immediate heartbeat check after successful Search Atlas connect authentication
     * This provides immediate feedback to the user about connection status
     *
     * @param string $token Connect token; keys the once-per-connect analytics dedupe.
     */
    private function trigger_immediate_heartbeat_after_sa_connect($token)
    {
        try {
            // Claim before the synchronous heartbeat so a slow heartbeat cannot
            // let the browser's timeout or page-leave outcome win first.
            $claimed = !class_exists('Metasync_Connect_Manager')
                || Metasync_Connect_Manager::instance()->claim_connect_outcome($token, 'success');

            // Use WordPress action system to trigger immediate heartbeat check
            // This is more reliable than trying to access admin class directly
            do_action('metasync_trigger_immediate_heartbeat', 'Search Atlas Connect - API key and UUID retrieved');

            // Consent-gated product analytics: the real activation moment.
            // The pull-based poll can persist the same staged result more than once;
            // one event per connect attempt.
            if ($claimed) {
                Metasync_PostHog::feature_once('searchatlas_connected', array('success' => true, 'reason' => 'connected'), md5('connected|' . $token), 15 * MINUTE_IN_SECONDS);
            }

            // Also ensure heartbeat cron is scheduled now that we have an API key
            do_action('metasync_ensure_heartbeat_cron_scheduled');
            
        } catch (Exception $e) {
            error_log('MetaSync SA Connect: Error triggering immediate heartbeat check - ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
        }
    }

	public function get_item_schema()
	{
		if (isset($this->schema)) {
			// Since WordPress 5.3, the schema can be cached in the $schema property.
			return $this->schema;
		}

		$this->schema = array(
			// This tells the spec of JSON Schema we are using which is draft 4.
			'$schema' => 'http://json-schema.org/draft-04/schema#',
			// The title property marks the identity of the resource.
			'title' => 'post',
			'type' => 'object',
			// In JSON Schema you can specify object properties in the properties attribute.
			'properties' => array(
				'id' => array(
					'description' => esc_html__('Unique identifier for the object.', 'metasync'),
					'type' => 'integer',
					'context' => array('view', 'edit', 'embed'),
					'readonly' => true,
				),
				'content' => array(
					'description' => esc_html__('The content for the object.', 'metasync'),
					'type' => 'string',
				),
			),
		);

		return $this->schema;
	}

	// Callback function to retrieve pages tree
	public function get_pages_list($data) {
		$post_type = $data['post_type'];
	
		// Fetch the top-level posts or pages
		$query = new WP_Query(array(
			'post_type' => $post_type,				
			'post_status' => array('publish', 'draft'),	
			'order' => 'ASC',
			'posts_per_page' => -1,
		));
	
		$posts_array = array();
		
		// Build the array of posts
		while ($query->have_posts()) {
			$query->the_post();
			$posts_array[] = array(
				'id' => get_the_ID(),
				'title' => get_the_title(),
				'parent' => wp_get_post_parent_id(get_the_ID()),
			);
		}
		
		// Reset post data
		wp_reset_postdata();		
		return new WP_REST_Response($posts_array, 200);
	}

	/*
	* Get post title and post feature image setting
	* Add a New key to return value on the basis of post type
	*/
	public function append_content_if_missing_elements($post_type) {

		# Run the MetaSyncHiddenPostManager folder
		# apply_filters('metasync_hidden_post_manager', '');
		# Get Latest Metasync Option
		$metasyncData = Metasync::get_option();

		# Default value for post title setting
		$title_in_headings = true;	

		# Default value for post feature image setting
		$image_in_content = true;

		# Check if the title setting is added in the setting.
		# Per-type keys are optional: a missing type (or a legacy scalar
		# value from an older version) keeps the default instead of reading
		# an undefined index.
		if (isset($metasyncData['general']['title_in_headings'][$post_type])) {

			# Change the default value from the setting
			$title_in_headings = $metasyncData['general']['title_in_headings'][$post_type];

		}

		# Check if the post feature setting is added in the setting
		if (isset($metasyncData['general']['image_in_content'][$post_type])) {

			# Change the default value from the setting
			$image_in_content = $metasyncData['general']['image_in_content'][$post_type];

		}
			# Return the array of setting
			return array(
				'title_in_headings'=>$title_in_headings,
				'image_in_content'=>$image_in_content
			);

		
	}

	/**
	 * Create key file endpoint for Bing Webmaster Tools. It's called by OTTO/UCMS.
	 * Creates a .txt file in WordPress root with the provided key as filename and content
	 * 
	 * @param WP_REST_Request $request The REST request object
	 * @return WP_REST_Response|WP_Error Response object
	 */
	public function create_key_file($request) {
		# Get the JSON data from the request
		$data = $request->get_json_params();
		
		# Try alternative parameter methods
		$body_params = $request->get_body_params();
		$key_param = $request->get_param('key');
		$post_key = $_POST['key'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- REST route authenticated by API key, not cookies
		$request_key = $_REQUEST['key'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- REST route authenticated by API key, not cookies
		$get_key = $_GET['key'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- REST route authenticated by API key, not cookies
		
		# Try to get key from multiple sources
		$key_value = null;
		
		# Try JSON first
		if (!empty($data['key'])) {
			$key_value = $data['key'];
		}
		# Try body params (form data)
		elseif (!empty($body_params['key'])) {
			$key_value = $body_params['key'];
		}
		# Try direct parameter
		elseif (!empty($key_param)) {
			$key_value = $key_param;
		}
		# Try $_POST (for multipart/form-data)
		elseif (!empty($post_key)) {
			$key_value = $post_key;
		}
		# Try $_REQUEST (fallback)
		elseif (!empty($request_key)) {
			$key_value = $request_key;
		}
		# Try $_GET (query parameters)
		elseif (!empty($get_key)) {
			$key_value = $get_key;
		}
		
		# Validate that key is provided
		if (empty($key_value)) {
			return new WP_REST_Response(array(
				'error' => 'Key parameter is required',
				'code' => 'missing_key'
			), 400);
		}

		# A non-scalar key (JSON array, nested object) would reach
		# sanitize_file_name() as an array and fatal with a TypeError.
		if (!is_string($key_value)) {
			return new WP_REST_Response(array(
				'error' => 'Key parameter must be a string',
				'code' => 'invalid_key'
			), 400);
		}
		
		# Use the found key value
		$data['key'] = $key_value;
		
		# Sanitize the key to ensure it's safe for filename
		$key = basename(sanitize_file_name($data['key']));

		# Validate key is not empty after sanitization and contains no path separators
		if (empty($key) || preg_match('/[\/\\\\]/', $key) || strpos($key, '..') !== false) {
			return new WP_REST_Response(array(
				'error' => 'Invalid key provided',
				'code' => 'invalid_key'
			), 400);
		}

		# Get WordPress root directory
		$wp_root = ABSPATH;

		# Sanitize the key for use as a filename and validate path stays within ABSPATH
		$safe_key = sanitize_file_name( $key );
		$file_path = $wp_root . $safe_key . '.txt';
		$real_root = realpath( $wp_root );
		if ( false === $real_root || 0 !== strpos( realpath( dirname( $file_path ) ), $real_root ) ) {
			return new WP_REST_Response(array(
				'error' => 'Invalid file path',
				'code' => 'invalid_path'
			), 400);
		}

		# Load the IndexNow key validator/serving helper. The key format check
		# below must run BEFORE any file write or virtual-key registration so
		# a name like "ads" or "robots" can never touch the operator's real
		# ads.txt / robots.txt.
		if (!class_exists('Metasync_Bing_Instant_Index')) {
			$bing_file = plugin_dir_path(dirname(__FILE__)) . 'bing-index/class-metasync-bing-instant-index.php';
			if (file_exists($bing_file)) {
				require_once $bing_file;
			}
		}
		if (!class_exists('Metasync_Bing_Instant_Index')) {
			# Fail closed: without the validator we cannot prove the key is safe.
			return new WP_REST_Response(array(
				'error' => 'Key validator unavailable',
				'code' => 'validator_unavailable'
			), 500);
		}

		# Only real IndexNow keys (8-128 chars of letters/digits/hyphens/
		# underscores, not a reserved root-file name) may own a {key}.txt.
		if (!Metasync_Bing_Instant_Index::is_valid_key($safe_key)) {
			return new WP_REST_Response(array(
				'error' => 'Invalid key provided: must be 8-128 characters (letters, digits, hyphens, underscores) and not a reserved file name',
				'code' => 'invalid_key'
			), 400);
		}

		# Decide how {key}.txt is served, then confirm it end-to-end.
		#
		# Two host families must both work:
		#  - Static-serving hosts (e.g. cPanel Apache-behind-nginx): a missing .txt
		#    is 404'd by the web server before WordPress runs, so ONLY a physical
		#    file at the root is reachable.
		#  - nginx hosts that 403 direct static .txt: a physical file is blocked AND
		#    shadows the PHP route, so the key must be served virtually via
		#    template_redirect (no physical file present).
		#
		# Strategy: write the physical file when the root is writable and the
		# file does not already exist, then probe it. Keep it only on a clean
		# 200-with-matching-body; on 403/404/wrong body delete it (only when
		# this request created it, or an earlier request of this endpoint did
		# — see the ownership check below) so it stops shadowing the virtual
		# route and let WordPress serve the key from PHP instead. A
		# pre-existing file is never overwritten; when it already holds the
		# key the request re-probes (self-heal) but never deletes a file this
		# endpoint did not write, and when it holds anything else the request
		# is refused (409) — an operator's ads.txt/robots.txt must survive a
		# mis-keyed or replayed call intact.
		$serving = 'virtual';
		$created = false;
		$owned_preexisting = false;

		if (file_exists($file_path)) {
			# Tolerate a UTF-8 BOM: a key file an operator edited and saved
			# with one still holds the same key, not a conflict.
			$existing = trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) @file_get_contents($file_path)));
			if ($existing !== $safe_key) {
				# A different file already lives at {key}.txt — refuse rather
				# than clobber it, and register nothing.
				return new WP_REST_Response(array(
					'error' => 'A different file already exists at this path',
					'code' => 'file_exists'
				), 409);
			}
			# Matching pre-existing file. When metasync_indexnow_serving
			# records THIS key as physically served, the file was written by
			# this endpoint on an earlier call, so the re-probe below may
			# also delete it (host started blocking static .txt since the
			# first verification — fall back to virtual). A matching file
			# with no such record was put there by someone else: probe or
			# not, it is never deleted; the file keeps being served as-is.
			$prior = get_option('metasync_indexnow_serving', array());
			$owned_preexisting = is_array($prior)
				&& isset($prior['key'], $prior['strategy'])
				&& $prior['key'] === $safe_key
				&& $prior['strategy'] === 'physical';
			$serving = 'physical';
		} elseif (wp_is_writable($wp_root) && false !== @file_put_contents($file_path, $safe_key)) {
			$created = true;
		}

		# ABSPATH is intentional and verified: the Bing site-verification key
		# must be served from the site's web root exactly as Bing fetches it
		# (/{key}.txt). $safe_key is basename()+sanitize_file_name()'d, confined
		# by the realpath check above, and validated by is_valid_key(), so this
		# cannot escape the root or claim a reserved file. Plugin Check's
		# ABSPATHDetected warning is a false positive — a verification file
		# cannot live in the uploads directory.
		if ($created || $owned_preexisting) {
			# Cache-buster avoids a stale 404 cached by a CDN/nginx for this path.
			$probe = wp_remote_get(
				home_url('/' . $safe_key . '.txt?_msverify=' . time()),
				array('timeout' => 10, 'sslverify' => false)
			);
			$code = is_wp_error($probe) ? 0 : (int) wp_remote_retrieve_response_code($probe);
			$body = is_wp_error($probe) ? '' : trim((string) wp_remote_retrieve_body($probe));

			if ($code === 200 && $body === $safe_key) {
				$serving = 'physical';
			} else {
				# 403 / 404 / wrong body — the file shadows the virtual
				# route, so remove it and let WordPress serve the key
				# instead. Runs only for a file this request wrote ($created)
				# or one this endpoint verified on an earlier call
				# ($owned_preexisting); never deletes a foreign file.
				@wp_delete_file($file_path);
				$serving = 'virtual';
			}
		}

		# Register the key for virtual serving via template_redirect as a
		# FALLBACK for read-only web roots and hosts that 403 direct static .txt.
		Metasync_Bing_Instant_Index::register_virtual_key($safe_key);

		# Record the last published key and its serving strategy. Read back
		# by the ownership check above so a later re-send can tell a file
		# this endpoint verified (safe to remove on a failed re-probe) from
		# an operator-placed one (never removed). Single-slot by design:
		# only the newest key is actionable.
		update_option('metasync_indexnow_serving', array(
			'key'      => $safe_key,
			'strategy' => $serving,
			'ts'       => time(),
		), false);


		# Return success response
		return new WP_REST_Response(array(
			'success'   => true,
			'message'   => 'Key file created successfully',
			'file_path' => $file_path,
			'file_url'  => home_url('/' . $safe_key . '.txt'),
			'key'       => $key,
			'serving'   => $serving, // 'virtual' = served by WordPress, 'physical' = on-disk file remains
		), 200);
	}

}
