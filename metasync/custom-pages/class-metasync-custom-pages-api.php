<?php
// If this file is called directly, abort.
if (!defined('ABSPATH')) {
	exit;
}


/**
 * Custom HTML Pages REST API Handler
 *
 * Provides REST API endpoints for creating and managing custom HTML pages
 *
 * @package    Metasync
 * @subpackage Metasync/custom-pages
 * @since      2.5.10
 */

class Metasync_Custom_Pages_API
{
	/**
	 * REST API namespace
	 */
	private const NAMESPACE = 'metasync/v1';

	/**
	 * File extensions allowed inside an imported LPS bundle.
	 *
	 * Static web assets only. The previous extension BLOCKLIST could never be
	 * complete — every executable extension a host's handler maps (.php8, .pht,
	 * .phps, host-specific mappings, …) had to be enumerated ahead of time — so
	 * the import accepts ONLY the types a static bundle actually contains.
	 * Anything else is rejected with zip_unsafe_entry.
	 *
	 * The media / subtitle / document tail (wav, vtt, md, csv, …) is deliberate:
	 * the pre-allowlist blocklist legitimately imported those types, so legacy
	 * bundles that shipped them must keep importing — the allowlist may only
	 * add restrictions for executable/script/server-config extensions
	 * (LPS_EVIL_EXT_PATTERN), never for assets the released gate accepted.
	 * That includes a generic final ".ini" (config.ini, desktop.ini): it is in
	 * the list, with the user.ini/.user.ini basenames rejected explicitly in
	 * lps_zip_entry_name_is_unsafe() (the actual PHP user_ini.filename threat).
	 */
	private const LPS_ALLOWED_EXTS = array(
		'html', 'htm', 'css', 'js', 'mjs', 'cjs', 'map', 'json', 'jsonl', 'txt', 'xml', 'svg', 'webmanifest', 'manifest',
		'png', 'apng', 'jpg', 'jpeg', 'jfif', 'gif', 'webp', 'avif', 'heic', 'heif', 'jxl', 'tif', 'tiff', 'ico', 'bmp', 'cur',
		'woff', 'woff2', 'ttf', 'otf', 'eot',
		'mp4', 'webm', 'mp3', 'ogg', 'oga', 'ogv', 'wav', 'flac', 'aac', 'opus',
		'm4a', 'm4v', 'mov', 'flv', 'pdf',
		'vtt', 'srt', 'csv', 'md', 'wasm', 'ini',
	);

	/**
	 * Extensions (as final extension OR as any interior dot-separated segment)
	 * that are executable, script or server-config types: every extension the
	 * released extension BLOCKLIST named (php, phtml, php3-5, php7, phar, pl,
	 * py, jsp, asp, aspx, cgi, sh, htaccess) plus the handler variants it
	 * demonstrably missed (php\d* beyond php7 — php8/php9/php2/php6 — pht,
	 * phps, shtm, fcgi) and the server-config family (ini, htpasswd) that
	 * covers user.ini-style threats.
	 *
	 * Two consumers, one list so they can never drift:
	 *  - the import gate's executable-interior-segment check;
	 *  - the one-time legacy sweep, which may DELETE only files whose names
	 *    match this pattern — i.e. only what the released blocklist SHOULD
	 *    have blocked. Everything else in an existing bundle (media,
	 *    subtitles, readmes, notes, extensionless files the released gate
	 *    legitimately imported) must survive the upgrade untouched.
	 */
	private const LPS_EVIL_EXT_PATTERN = '/^(php\d*|phtml|pht|phps|phar|shtm|shtml|ini|htaccess|htpasswd|cgi|fcgi|pl|py|asp|aspx|jsp|sh)$/';

	/**
	 * Import quota: maximum ZIP entry count and total UNCOMPRESSED size.
	 *
	 * Real LPS bundles are a pre-rendered page plus hashed static assets —
	 * dozens of files and a few MB. These caps keep >100x headroom over
	 * that while bounding a zip bomb before extraction: without them the
	 * 50 MB compressed-size cap still admits roughly 50 GB of zeros
	 * (deflate compresses them ~1000:1) or hundreds of thousands of
	 * entries, exhausting disk or inodes after a single import.
	 */
	private const LPS_MAX_ZIP_ENTRIES = 2000;
	private const LPS_MAX_UNCOMPRESSED_BYTES = 67108864; // 64 MB

	/**
	 * Initialize the API handler
	 */
	public function __construct()
	{
		add_action('rest_api_init', array($this, 'register_routes'));
	}

	/**
	 * Register REST API routes
	 */
	public function register_routes()
	{
		// Create custom HTML page
		register_rest_route(
			self::NAMESPACE,
			'/custom-pages/create',
			array(
				'methods' => 'POST',
				'callback' => array($this, 'create_custom_html_page'),
				'permission_callback' => array($this, 'validate_api_key'),
				'args' => $this->get_create_page_args()
			)
		);

		// Update custom HTML page
		register_rest_route(
			self::NAMESPACE,
			'/custom-pages/update',
			array(
				'methods' => 'POST',
				'callback' => array($this, 'update_custom_html_page'),
				'permission_callback' => array($this, 'validate_api_key'),
				'args' => $this->get_update_page_args()
			)
		);

		// Get custom HTML page
		register_rest_route(
			self::NAMESPACE,
			'/custom-pages/get',
			array(
				'methods' => 'GET',
				'callback' => array($this, 'get_custom_html_page'),
				'permission_callback' => array($this, 'validate_api_key'),
				'args' => array(
					'page_id' => array(
						'required' => false,
						'type' => 'integer',
						'description' => 'Page ID'
					),
					'slug' => array(
						'required' => false,
						'type' => 'string',
						'description' => 'Page slug'
					)
				)
			)
		);

		// List all custom HTML pages
		register_rest_route(
			self::NAMESPACE,
			'/custom-pages/list',
			array(
				'methods' => 'GET',
				'callback' => array($this, 'list_custom_html_pages'),
				'permission_callback' => array($this, 'validate_api_key')
			)
		);

		// Delete custom HTML page
		register_rest_route(
			self::NAMESPACE,
			'/custom-pages/delete',
			array(
				'methods' => 'DELETE',
				'callback' => array($this, 'delete_custom_html_page'),
				'permission_callback' => array($this, 'validate_api_key'),
				'args' => array(
					'page_id' => array(
						'required' => true,
						'type' => 'integer',
						'description' => 'Page ID to delete'
					)
				)
			)
		);

		// Import LPS ZIP as custom HTML page
		register_rest_route(
			self::NAMESPACE,
			'/custom-pages/import-zip',
			array(
				'methods' => 'POST',
				'callback' => array($this, 'import_lps_page'),
				'permission_callback' => array($this, 'validate_api_key'),
				'args' => $this->get_import_zip_args()
			)
		);
	}

	/**
	 * Validate API key from request
	 * Uses the same authentication as otto_crawl_notify endpoint
	 */
	public function validate_api_key($request)
	{
		// Get API key from Authorization: Bearer header, x-api-key header, or apikey query parameter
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
			$param_key = $request->get_param('apikey');
			if (!empty($param_key)) {
				$api_key = sanitize_text_field($param_key);
				// Deprecated: ?apikey= query-param auth — switch callers to Authorization: Bearer
			}
		}

		if (empty($api_key)) {
			return new WP_Error(
				'missing_api_key',
				'API key is required. Provide it via Authorization: Bearer header, x-api-key header, or apikey query parameter.',
				array('status' => 401)
			);
		}

		// Get stored API key from settings
		$stored_api_key = Metasync::get_plugin_auth_token();

		if (empty($stored_api_key)) {
			return new WP_Error(
				'api_key_not_configured',
				'API key is not configured in MetaSync settings.',
				array('status' => 500)
			);
		}

		// Validate API key
		if (!hash_equals($stored_api_key, $api_key)) {
			return new WP_Error(
				'invalid_api_key',
				'Invalid API key provided.',
				array('status' => 403)
			);
		}

		return true;
	}

	/**
	 * Get arguments for create page endpoint
	 */
	private function get_create_page_args()
	{
		return array(
			'title' => array(
				'required' => true,
				'type' => 'string',
				'description' => 'Page title',
				'sanitize_callback' => 'sanitize_text_field'
			),
			'slug' => array(
				'required' => false,
				'type' => 'string',
				'description' => 'Page slug (URL-friendly name)',
				'sanitize_callback' => 'sanitize_title'
			),
			'html_content' => array(
				'required' => true,
				'type' => 'string',
				'description' => 'Raw HTML content'
			),
			'status' => array(
				'required' => false,
				'type' => 'string',
				'default' => 'publish',
				'enum' => array('publish', 'draft', 'pending'),
				'description' => 'Page status'
			),
			'enable_raw_html' => array(
				'required' => false,
				'type' => 'boolean',
				'default' => true,
				'description' => 'Enable raw HTML mode (bypass theme)'
			),
			'filename' => array(
				'required' => false,
				'type' => 'string',
				'description' => 'Original HTML filename (for reference)',
				'sanitize_callback' => 'sanitize_file_name'
			)
		);
	}

	/**
	 * Get arguments for update page endpoint
	 */
	private function get_update_page_args()
	{
		$args = $this->get_create_page_args();

		// Add page_id as required for updates
		$args['page_id'] = array(
			'required' => true,
			'type' => 'integer',
			'description' => 'Page ID to update'
		);

		// Make other fields optional for updates
		$args['title']['required'] = false;
		$args['html_content']['required'] = false;

		return $args;
	}

	/**
	 * Create a new custom HTML page
	 */
	public function create_custom_html_page($request)
	{
		$params = $request->get_params();

		// Prepare page data
		$page_data = array(
			'post_title' => sanitize_text_field($params['title']),
			'post_type' => 'page',
			'post_status' => sanitize_text_field($params['status'] ?? 'publish'),
			'post_content' => '', // We'll store HTML in meta
		);

		// Set slug if provided
		if (!empty($params['slug'])) {
			$page_data['post_name'] = sanitize_title($params['slug']);
		}

		// Check if page with same slug already exists
		if (!empty($page_data['post_name'])) {
			$existing_page = get_page_by_path($page_data['post_name'], OBJECT, 'page');
			if ($existing_page) {
				return new WP_Error(
					'page_exists',
					'A page with this slug already exists. Use the update endpoint instead.',
					array('status' => 409)
				);
			}
		}

		// Insert the page
		$page_id = wp_insert_post($page_data, true);

		if (is_wp_error($page_id)) {
			return new WP_Error(
				'page_creation_failed',
				'Failed to create page: ' . $page_id->get_error_message(),
				array('status' => 500)
			);
		}

		// Mark as custom HTML page
		update_post_meta($page_id, Metasync_Custom_Pages::META_IS_CUSTOM_HTML_PAGE, '1');

		// Mark as created via API
		update_post_meta($page_id, Metasync_Custom_Pages::META_CREATED_VIA_API, '1');

		// Enable raw HTML mode
		$enable_raw_html = isset($params['enable_raw_html']) ? (bool) $params['enable_raw_html'] : true;
		update_post_meta($page_id, Metasync_Custom_Pages::META_HTML_ENABLED, $enable_raw_html ? '1' : '0');

		// Store HTML content
		if (!empty($params['html_content'])) {
			// No sanitization for HTML content - admin users are trusted
			$stored_ok = Metasync_Custom_Pages::store_post_meta_exact($page_id, Metasync_Custom_Pages::META_HTML_CONTENT, $params['html_content']);
			if (!$stored_ok) {
				return new WP_Error(
					'html_store_failed',
					'The HTML content could not be stored reliably. Retry shortly.',
					array('status' => 500)
				);
			}
		}

		// Store filename if provided
		if (!empty($params['filename'])) {
			update_post_meta($page_id, Metasync_Custom_Pages::META_HTML_FILENAME, sanitize_file_name($params['filename']));
		}

		// Clear cache
		wp_cache_delete($page_id, 'posts');
		wp_cache_delete($page_id, 'post_meta');

		Metasync_PostHog::feature('custom_page_action_completed', array(
			'action' => 'created',
			'success' => true,
			'count' => 1,
		));

		// Return success response
		return rest_ensure_response(array(
			'success' => true,
			'message' => 'Custom HTML page created successfully',
			'data' => array(
				'page_id' => $page_id,
				'title' => get_the_title($page_id),
				'slug' => get_post_field('post_name', $page_id),
				'url' => get_permalink($page_id),
				'edit_url' => get_edit_post_link($page_id, 'raw'),
				'status' => get_post_status($page_id),
				'raw_html_enabled' => $enable_raw_html,
				'html_length' => strlen($params['html_content'] ?? ''),
				'created_at' => get_post_field('post_date', $page_id)
			)
		));
	}

	/**
	 * Update an existing custom HTML page
	 */
	public function update_custom_html_page($request)
	{
		$params = $request->get_params();
		$page_id = intval($params['page_id']);

		// Verify page exists
		$page = get_post($page_id);
		if (!$page || $page->post_type !== 'page') {
			return new WP_Error(
				'page_not_found',
				'Page not found with ID: ' . $page_id,
				array('status' => 404)
			);
		}

		// Verify it's a custom HTML page
		$is_custom_html_page = get_post_meta($page_id, Metasync_Custom_Pages::META_IS_CUSTOM_HTML_PAGE, true);
		if ($is_custom_html_page !== '1') {
			return new WP_Error(
				'not_custom_html_page',
				'This page is not a custom HTML page.',
				array('status' => 400)
			);
		}

		// Update page data if provided
		$update_data = array('ID' => $page_id);

		if (isset($params['title'])) {
			$update_data['post_title'] = sanitize_text_field($params['title']);
		}

		if (isset($params['slug'])) {
			$update_data['post_name'] = sanitize_title($params['slug']);
		}

		if (isset($params['status'])) {
			$update_data['post_status'] = sanitize_text_field($params['status']);
		}

		// Update page if there are changes
		if (count($update_data) > 1) {
			$result = wp_update_post($update_data, true);
			if (is_wp_error($result)) {
				return new WP_Error(
					'page_update_failed',
					'Failed to update page: ' . $result->get_error_message(),
					array('status' => 500)
				);
			}
		}

		// Update HTML content if provided
		if (isset($params['html_content'])) {
			// Share the per-page advisory lock with the visual editor and the
			// metabox writer so a concurrent editor save cannot interleave.
			$lock_name = Metasync_Custom_Pages::acquire_html_save_lock($page_id);
			if ('' === $lock_name) {
				return new WP_Error(
					'html_save_locked',
					'Another HTML save is in progress for this page. Retry shortly.',
					array('status' => 409)
				);
			}
			$stored_ok = Metasync_Custom_Pages::store_post_meta_exact($page_id, Metasync_Custom_Pages::META_HTML_CONTENT, $params['html_content']);
			Metasync_Custom_Pages::release_html_save_lock($lock_name);
			if (!$stored_ok) {
				return new WP_Error(
					'html_store_failed',
					'The HTML content could not be stored reliably. Retry shortly.',
					array('status' => 500)
				);
			}
		}

		// Update raw HTML mode if provided
		if (isset($params['enable_raw_html'])) {
			$enable_raw_html = (bool) $params['enable_raw_html'];
			update_post_meta($page_id, Metasync_Custom_Pages::META_HTML_ENABLED, $enable_raw_html ? '1' : '0');
		}

		// Update filename if provided
		if (isset($params['filename'])) {
			update_post_meta($page_id, Metasync_Custom_Pages::META_HTML_FILENAME, sanitize_file_name($params['filename']));
		}

		// Clear cache
		wp_cache_delete($page_id, 'posts');
		wp_cache_delete($page_id, 'post_meta');

		Metasync_PostHog::feature('custom_page_action_completed', array(
			'action' => 'updated',
			'success' => true,
			'count' => 1,
		));

		// Return success response
		return rest_ensure_response(array(
			'success' => true,
			'message' => 'Custom HTML page updated successfully',
			'data' => array(
				'page_id' => $page_id,
				'title' => get_the_title($page_id),
				'slug' => get_post_field('post_name', $page_id),
				'url' => get_permalink($page_id),
				'edit_url' => get_edit_post_link($page_id, 'raw'),
				'status' => get_post_status($page_id),
				'raw_html_enabled' => get_post_meta($page_id, Metasync_Custom_Pages::META_HTML_ENABLED, true) === '1',
				'html_length' => strlen(get_post_meta($page_id, Metasync_Custom_Pages::META_HTML_CONTENT, true)),
				'updated_at' => get_post_field('post_modified', $page_id)
			)
		));
	}

	/**
	 * Get a custom HTML page
	 */
	public function get_custom_html_page($request)
	{
		$page_id = $request->get_param('page_id');
		$slug = $request->get_param('slug');

		if (empty($page_id) && empty($slug)) {
			return new WP_Error(
				'missing_identifier',
				'Either page_id or slug must be provided.',
				array('status' => 400)
			);
		}

		// Get page by ID or slug
		if (!empty($page_id)) {
			$page = get_post(intval($page_id));
		} else {
			$page = get_page_by_path($slug, OBJECT, 'page');
		}

		if (!$page || $page->post_type !== 'page') {
			return new WP_Error(
				'page_not_found',
				'Page not found.',
				array('status' => 404)
			);
		}

		// Verify it's a custom HTML page
		$is_custom_html_page = get_post_meta($page->ID, Metasync_Custom_Pages::META_IS_CUSTOM_HTML_PAGE, true);
		if ($is_custom_html_page !== '1') {
			return new WP_Error(
				'not_custom_html_page',
				'This page is not a custom HTML page.',
				array('status' => 400)
			);
		}

		// Get HTML content
		$html_content = get_post_meta($page->ID, Metasync_Custom_Pages::META_HTML_CONTENT, true);
		$html_enabled = get_post_meta($page->ID, Metasync_Custom_Pages::META_HTML_ENABLED, true);
		$html_filename = get_post_meta($page->ID, Metasync_Custom_Pages::META_HTML_FILENAME, true);

		return rest_ensure_response(array(
			'success' => true,
			'data' => array(
				'page_id' => $page->ID,
				'title' => $page->post_title,
				'slug' => $page->post_name,
				'url' => get_permalink($page->ID),
				'edit_url' => get_edit_post_link($page->ID, 'raw'),
				'status' => $page->post_status,
				'raw_html_enabled' => $html_enabled === '1',
				'html_content' => $html_content,
				'html_filename' => $html_filename,
				'html_length' => strlen($html_content),
				'created_at' => $page->post_date,
				'updated_at' => $page->post_modified
			)
		));
	}

	/**
	 * List all custom HTML pages
	 */
	public function list_custom_html_pages($request)
	{
		$pages = Metasync_Custom_Pages::get_custom_pages();

		$pages_data = array();
		foreach ($pages as $page) {
			$html_enabled = get_post_meta($page->ID, Metasync_Custom_Pages::META_HTML_ENABLED, true);
			$html_content = get_post_meta($page->ID, Metasync_Custom_Pages::META_HTML_CONTENT, true);
			$html_filename = get_post_meta($page->ID, Metasync_Custom_Pages::META_HTML_FILENAME, true);

			$pages_data[] = array(
				'page_id' => $page->ID,
				'title' => $page->post_title,
				'slug' => $page->post_name,
				'url' => get_permalink($page->ID),
				'edit_url' => get_edit_post_link($page->ID, 'raw'),
				'status' => $page->post_status,
				'raw_html_enabled' => $html_enabled === '1',
				'html_filename' => $html_filename,
				'html_length' => strlen($html_content),
				'created_at' => $page->post_date,
				'updated_at' => $page->post_modified
			);
		}

		return rest_ensure_response(array(
			'success' => true,
			'count' => count($pages_data),
			'data' => $pages_data
		));
	}

	/**
	 * Delete a custom HTML page and clean up its on-disk assets.
	 *
	 * Shared implementation behind both the REST endpoint and the MCP delete tool
	 * so the two paths cannot drift. Performs: page validation, front-page reset
	 * (when the page is the static front page), permanent deletion, and
	 * reference-counted removal of the LPS asset folder.
	 *
	 * @param int $page_id
	 * @return array|WP_Error Result payload on success, WP_Error (with status) on failure.
	 */
	public function delete_custom_page_with_cleanup($page_id)
	{
		$page_id = intval($page_id);

		// Verify page exists
		$page = get_post($page_id);
		if (!$page || $page->post_type !== 'page') {
			return new WP_Error(
				'page_not_found',
				'Page not found with ID: ' . $page_id,
				array('status' => 404)
			);
		}

		// Verify it's a custom HTML page
		$is_custom_html_page = get_post_meta($page_id, Metasync_Custom_Pages::META_IS_CUSTOM_HTML_PAGE, true);
		if ($is_custom_html_page !== '1') {
			return new WP_Error(
				'not_custom_html_page',
				'This page is not a custom HTML page.',
				array('status' => 400)
			);
		}

		// Capture the on-disk assets folder BEFORE deleting the post — its meta is
		// gone afterwards. Prefer the recorded folder (it can differ from the slug);
		// fall back to the slug for pages imported before this was tracked.
		$assets_folder = get_post_meta($page_id, Metasync_Custom_Pages::META_ASSETS_FOLDER, true);
		if (empty($assets_folder)) {
			$assets_folder = $page->post_name;
		}

		// Capture whether this page is the static front page BEFORE deleting it -
		// WordPress/plugins may clear page_on_front during wp_delete_post(), so a
		// post-delete read could miss it.
		$was_front_page = ((int) get_option('page_on_front') === $page_id);

		// Delete the page permanently
		$result = wp_delete_post($page_id, true);

		if (!$result) {
			return new WP_Error(
				'delete_failed',
				'Failed to delete page.',
				array('status' => 500)
			);
		}

		// Reset the WordPress static front page when this page WAS it (captured
		// before the delete; some setups clear page_on_front during wp_delete_post(),
		// so reading it afterwards would miss the match). Idempotent + only on success.
		$front_page_reset = false;
		if ($was_front_page) {
			update_option('show_on_front', 'posts');
			delete_option('page_on_front');
			$front_page_reset = true;
		}

		// Remove the LPS asset folder associated with this page — but only if no
		// other page still references it. Multi-page imports share one folder across
		// many pages, so deleting one page must not wipe assets the remaining pages
		// still need (reference counting).
		$assets_removed = false;
		$assets_still_referenced = false;
		if (!empty($assets_folder) && strpos($assets_folder, '..') === false && strpos($assets_folder, '/') === false && strpos($assets_folder, '\\') === false) {
			$others = get_posts(array(
				'post_type'        => 'page',
				// 'any' + 'trash': bare 'any' excludes trashed posts, so a trashed
				// sibling sharing this folder would be missed and its assets wiped
				// (breaking it on restore). Listing 'trash' alongside 'any' removes it
				// from the exclusion set while still matching every other status —
				// including custom plugin statuses, which a hardcoded list would drop.
				'post_status'      => array('any', 'trash'),
				'numberposts'      => 1,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- identity lookup for the duplicate-assets guard; query-filter plugins (WPML/Polylang) must not narrow it
				'exclude'          => array($page_id),
				'meta_key'         => Metasync_Custom_Pages::META_ASSETS_FOLDER,
				'meta_value'       => $assets_folder,
			));
			if (!empty($others)) {
				// Other pages still use this folder — keep it.
				$assets_still_referenced = true;
			} else {
				$upload_dir = wp_upload_dir();
				if (empty($upload_dir['error'])) {
					$base_dir = trailingslashit($upload_dir['basedir']) . 'metasync-pages';
					$target_dir = trailingslashit($base_dir) . $assets_folder;
					$base_real = realpath($base_dir);
					$target_real = realpath($target_dir);
					if ($base_real !== false && $target_real !== false && strpos($target_real, $base_real) === 0) {
						$this->recursive_rmdir($target_real);
						$assets_removed = !file_exists($target_real);
					}
				}
			}
		}

		return array(
			'page_id' => $page_id,
			'title' => $page->post_title,
			'assets_removed' => $assets_removed,
			'assets_folder_still_referenced' => $assets_still_referenced,
			'front_page_reset' => $front_page_reset,
		);
	}

	/**
	 * Delete a custom HTML page (REST endpoint).
	 *
	 * Delegates to the shared delete_custom_page_with_cleanup() implementation.
	 */
	public function delete_custom_html_page($request)
	{
		$page_id = intval($request->get_param('page_id'));

		$result = $this->delete_custom_page_with_cleanup($page_id);
		if (is_wp_error($result)) {
			// Return the WP_Error directly so the REST framework maps its embedded
			// status (404/400/500) to the HTTP status code.
			return $result;
		}

		Metasync_PostHog::feature('custom_page_action_completed', array(
			'action' => 'deleted',
			'success' => true,
			'count' => 1,
		));

		return rest_ensure_response(array(
			'success' => true,
			'message' => 'Custom HTML page deleted successfully',
			'data' => $result
		));
	}

	/**
	 * Get arguments for the import-zip endpoint
	 */
	private function get_import_zip_args()
	{
		return array(
			'slug' => array(
				'required' => false,
				'type' => 'string',
				'description' => 'Page slug (single-page imports only). Required when the ZIP has no pages.manifest.json; ignored for multi-page bundles, which take slugs from the manifest.'
			),
			'title' => array(
				'required' => false,
				'type' => 'string',
				'description' => 'Page title (single-page imports only). Ignored for multi-page bundles, which take titles from the manifest.',
				'sanitize_callback' => 'sanitize_text_field'
			),
			'status' => array(
				'required' => false,
				'type' => 'string',
				'default' => 'publish',
				'enum' => array('publish', 'draft', 'pending'),
				'description' => 'Page status'
			),
			'overwrite' => array(
				'required' => false,
				'type' => 'boolean',
				'default' => true,
				'description' => 'When true, an existing page with the same slug is overwritten.'
			),
			'download_url' => array(
				'required' => false,
				'type' => 'string',
				'description' => 'URL to download the LPS ZIP from. If provided, the ZIP is fetched server-side instead of requiring a multipart upload.',
				'sanitize_callback' => 'esc_url_raw'
			),
			'assets_folder' => array(
				'required' => false,
				'type' => 'string',
				'description' => 'On-disk folder name the bundle is extracted to (under uploads/metasync-pages/). This is the path LPS bakes into the asset URLs at build time and is intentionally separate from the page slug. Defaults to the slug when omitted.'
			),
			'external_ref' => array(
				'required' => false,
				'type' => 'string',
				'description' => 'LPS project UUID used as the stable per-project home dedup key.',
				'sanitize_callback' => 'sanitize_text_field'
			)
		);
	}

	/**
	 * REST callback: import LPS ZIP as a custom HTML page.
	 *
	 * Accepts either a JSON body with download_url (preferred) or a multipart zip_file upload.
	 */
	public function import_lps_page($request)
	{
		// --- Audit tracking (one persistent record is written on every exit path) ---
		$_lps_start_ms = (int) round(microtime(true) * 1000);
		$_lps_result   = null;   // WP_Error|array — set before each return
		$_lps_http_st  = 500;    // updated before each return
		$_lps_input    = array(
			'source_type'       => 'unknown',
			'zip_size_bytes'    => 0,
			'assets_folder'     => '',
			'pages_in_manifest' => null,
		);

		// Re-derive the auth method + masked key prefix using the same precedence as
		// validate_api_key() (Bearer header, then x-api-key header, then apikey param).
		$_lps_auth_method    = '';
		$_lps_api_key_prefix = '';
		$_lps_matched_key    = '';
		$_lps_auth_header    = $request->get_header('authorization');
		if (!empty($_lps_auth_header) && preg_match('/^Bearer\s+(.+)$/i', $_lps_auth_header, $_lps_m)) {
			$_lps_auth_method = 'bearer';
			$_lps_matched_key = sanitize_text_field($_lps_m[1]);
		}
		if ($_lps_matched_key === '') {
			$_lps_hk = $request->get_header('x-api-key');
			if (!empty($_lps_hk)) {
				$_lps_auth_method = 'x-api-key';
				$_lps_matched_key = sanitize_text_field($_lps_hk);
			}
		}
		if ($_lps_matched_key === '') {
			$_lps_pk = $request->get_param('apikey');
			if (!empty($_lps_pk)) {
				$_lps_auth_method = 'apikey-query';
				$_lps_matched_key = sanitize_text_field($_lps_pk);
			}
		}
		if (strlen($_lps_matched_key) >= 8) {
			$_lps_api_key_prefix = substr($_lps_matched_key, 0, 8) . '...';
		}

		try {
			$raw_slug = $request->get_param('slug');
			if (is_string($raw_slug) && (strpos($raw_slug, '..') !== false || strpos($raw_slug, '/') !== false || strpos($raw_slug, '\\') !== false)) {
				$_lps_http_st = 400;
				$_lps_result  = new WP_Error(
					'invalid_slug_path',
					'Slug must not contain path separators or parent references.',
					array('status' => 400)
				);
				return $_lps_result;
			}

			$params = $request->get_params();
			$slug = isset($params['slug']) ? sanitize_title($params['slug']) : '';
			$title = isset($params['title']) ? sanitize_text_field($params['title']) : '';
			$status = isset($params['status']) ? sanitize_text_field($params['status']) : 'publish';
			$overwrite = isset($params['overwrite']) ? (bool) $params['overwrite'] : true;
			$download_url = isset($params['download_url']) ? $params['download_url'] : '';
			$assets_folder = isset($params['assets_folder']) ? $params['assets_folder'] : '';
			$_lps_input['assets_folder'] = $assets_folder;
			$external_ref = isset($params['external_ref']) ? sanitize_text_field($params['external_ref']) : '';
			$_lps_input['external_ref'] = $external_ref;

			$zip_path = '';
			$tmp_file = null;

			$max_zip_bytes = 50 * 1024 * 1024;

			try {
				if (!empty($download_url)) {
					$_lps_input['source_type'] = 'download_url';
					// wp_tempnam() lives in wp-admin/includes/file.php, which is NOT loaded
					// during a normal REST request — load it so this works in any context.
					if (!function_exists('wp_tempnam')) {
						require_once ABSPATH . 'wp-admin/includes/file.php';
					}
					$tmp_file = wp_tempnam('lps_import_');
					if (!$tmp_file) {
						$_lps_http_st = 500;
						$_lps_result  = new WP_Error('tmp_file_failed', 'Failed to create temporary file.', array('status' => 500));
						return $_lps_result;
					}

					$response = wp_safe_remote_get($download_url, array(
						'timeout' => 60,
						'stream' => true,
						'filename' => $tmp_file,
					));

					if (is_wp_error($response)) {
						$_lps_http_st = 400;
						$_lps_result  = new WP_Error('zip_download_failed', 'Failed to download ZIP: ' . $response->get_error_message(), array('status' => 400));
						return $_lps_result;
					}

					$code = wp_remote_retrieve_response_code($response);
					if ((int) $code !== 200) {
						$_lps_http_st = 400;
						$_lps_result  = new WP_Error('zip_download_http_error', 'ZIP download returned HTTP ' . intval($code), array('status' => 400));
						return $_lps_result;
					}

					$content_type = strtolower((string) wp_remote_retrieve_header($response, 'content-type'));
					if ($content_type !== '' && strpos($content_type, 'zip') === false && strpos($content_type, 'octet-stream') === false) {
						$_lps_http_st = 400;
						$_lps_result  = new WP_Error('invalid_zip_content_type', 'Downloaded file is not a ZIP (Content-Type: ' . sanitize_text_field($content_type) . ').', array('status' => 400));
						return $_lps_result;
					}

					$downloaded_size = file_exists($tmp_file) ? filesize($tmp_file) : 0;
					$_lps_input['zip_size_bytes'] = $downloaded_size;
					if ($downloaded_size === 0) {
						$_lps_http_st = 400;
						$_lps_result  = new WP_Error('zip_download_empty', 'Downloaded ZIP file is empty.', array('status' => 400));
						return $_lps_result;
					}
					if ($downloaded_size > $max_zip_bytes) {
						$_lps_http_st = 413;
						$_lps_result  = new WP_Error('zip_too_large', 'Downloaded ZIP exceeds the maximum allowed size (' . intval($max_zip_bytes / 1024 / 1024) . ' MB).', array('status' => 413));
						return $_lps_result;
					}

					$zip_path = $tmp_file;

				} elseif (!empty($_FILES['zip_file']) && is_array($_FILES['zip_file'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- REST route authenticated by API key, not cookies
					$file = $_FILES['zip_file']; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- REST route authenticated by API key, not cookies
					$_lps_input['source_type'] = 'upload';

					if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
						$_lps_http_st = 400;
						$_lps_result  = new WP_Error('zip_upload_error', 'Uploaded ZIP file has an error code: ' . (isset($file['error']) ? intval($file['error']) : 'unknown'), array('status' => 400));
						return $_lps_result;
					}

					if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
						$_lps_http_st = 400;
						$_lps_result  = new WP_Error('invalid_zip_upload', 'Invalid ZIP upload.', array('status' => 400));
						return $_lps_result;
					}

					$allowed_mime_types = array('application/zip', 'application/octet-stream', 'application/x-zip-compressed', 'multipart/x-zip');
					if (!empty($file['type']) && !in_array($file['type'], $allowed_mime_types, true)) {
						$_lps_http_st = 400;
						$_lps_result  = new WP_Error('invalid_zip_mime', 'Uploaded file is not a ZIP archive (type: ' . sanitize_text_field($file['type']) . ').', array('status' => 400));
						return $_lps_result;
					}

					$uploaded_size = isset($file['size']) ? (int) $file['size'] : 0;
					$_lps_input['zip_size_bytes'] = $uploaded_size;
					if ($uploaded_size > $max_zip_bytes) {
						$_lps_http_st = 413;
						$_lps_result  = new WP_Error('zip_too_large', 'Uploaded ZIP exceeds the maximum allowed size (' . intval($max_zip_bytes / 1024 / 1024) . ' MB).', array('status' => 413));
						return $_lps_result;
					}

					$zip_path = $file['tmp_name'];

				} else {
					$_lps_http_st = 400;
					$_lps_result  = new WP_Error('missing_zip_source', 'Provide either a download_url or a multipart zip_file upload.', array('status' => 400));
					return $_lps_result;
				}

				$result = $this->extract_and_create_lps_page($zip_path, $slug, $title, $status, $overwrite, $assets_folder, $external_ref);
				$_lps_result = $result;

				if (is_wp_error($result)) {
					$_err_data    = $result->get_error_data();
					$_lps_http_st = (int) ((is_array($_err_data) && isset($_err_data['status'])) ? $_err_data['status'] : 500);
					return $result;
				}

				// Map the import outcome to an HTTP status:
				//   200 — all pages created/updated
				//   207 — partial success (some pages failed)
				//   422 — every page failed
				// (Single-page slug conflicts already return 409 as a WP_Error above.)
				$status_code = 200;
				$data = (isset($result['data']) && is_array($result['data'])) ? $result['data'] : array();
				if (isset($data['mode']) && $data['mode'] === 'multi') {
					$_lps_input['pages_in_manifest'] = isset($data['pages_total']) ? (int) $data['pages_total'] : null;
					$succeeded = count(isset($data['created']) ? $data['created'] : array())
						+ count(isset($data['updated']) ? $data['updated'] : array());
					$failed = count(isset($data['failed']) ? $data['failed'] : array());
					if ($failed > 0 && $succeeded > 0) {
						$status_code = 207;
					} elseif ($failed > 0 && $succeeded === 0) {
						$status_code = 422;
						$result['success'] = false;
						$_lps_result = $result;
					}
				} elseif (isset($data['mode']) && $data['mode'] === 'single') {
					$_lps_input['pages_in_manifest'] = 1;
				}

				$_lps_http_st = $status_code;
				$response = rest_ensure_response($result);
				$response->set_status($status_code);
				return $response;

			} finally {
				if (!empty($tmp_file) && file_exists($tmp_file)) {
					@wp_delete_file($tmp_file);
				}
			}
		} finally {
			self::write_lps_import_audit(array(
				'result'         => $_lps_result,
				'http_status'    => $_lps_http_st,
				'input'          => $_lps_input,
				'start_ms'       => $_lps_start_ms,
				'auth_method'    => $_lps_auth_method,
				'api_key_prefix' => $_lps_api_key_prefix,
			));
			self::track_lps_import($_lps_result, $_lps_http_st, $_lps_input);
		}
	}

	/**
	 * Consent-gated analytics for Website Studio imports.
	 *
	 * Successes are rolled up hourly (a multi-page publish is one burst of
	 * work, not N events). Failures and partial imports send one event per
	 * error code per hour so a retry loop on the platform cannot flood it.
	 * Hooked here, not in extract_and_create_lps_page(), because the MCP tool
	 * also calls that and is already counted by the MCP rollup.
	 *
	 * @param WP_Error|array|null $result      Final import result.
	 * @param int                 $http_status HTTP status returned.
	 * @param array               $input       Audit input (pages_in_manifest).
	 */
	private static function track_lps_import($result, $http_status, array $input) {
		$data  = (is_array($result) && isset($result['data']) && is_array($result['data'])) ? $result['data'] : array();
		$mode  = (isset($data['mode']) && in_array($data['mode'], array('single', 'multi'), true)) ? $data['mode'] : 'unknown';
		$pages = isset($input['pages_in_manifest']) ? (int) $input['pages_in_manifest'] : 0;

		if ((int) $http_status === 200) {
			Metasync_PostHog::rollup('lps_page_imported', array(
				'imports_succeeded' => 1,
				'imports_' . $mode  => 1,
				'pages_total'       => $pages,
			), 'hour');
			return;
		}

		if (is_wp_error($result)) {
			$error_code = (string) $result->get_error_code();
		} elseif ((int) $http_status === 207) {
			$error_code = 'partial_failure';
		} elseif (is_array($result)) {
			$error_code = 'all_pages_failed';
		} else {
			// The import threw before producing a result.
			$error_code = 'unexpected_error';
		}

		Metasync_PostHog::feature_once('lps_page_imported', array(
			'outcome'     => (int) $http_status === 207 ? 'partial' : 'failed',
			'mode'        => $mode,
			'pages_total' => $pages,
			'error_code'  => substr(sanitize_key($error_code), 0, 60),
			'http_status' => (int) $http_status,
		), $error_code, HOUR_IN_SECONDS);
	}

	/**
	 * Decide whether a normalized ZIP entry name is safe to extract.
	 *
	 * Validation runs on the NORMALIZED entry name (backslashes already
	 * converted to forward slashes) and enforces an allowlist of static
	 * web-asset types:
	 *
	 *  - directory entries (trailing slash) carry no content and pass;
	 *  - dotfiles (.htaccess, .user.ini, …) and extensionless names are rejected;
	 *  - the FINAL extension must be in LPS_ALLOWED_EXTS, case-insensitively;
	 *  - ANY intermediate dot-separated segment that looks executable rejects the
	 *    name, because Apache's AddHandler matches every extension in a file
	 *    name — "shell.php8.css" executes as PHP on such hosts. The same rule
	 *    catches Windows-shaped traps: trailing dots/spaces ("x.php." /
	 *    "x.php ") and ADS-style colons ("x.php:$DATA") never survive the
	 *    allowlist because their mangled final segment is not a known extension.
	 *
	 * @param string $normalized Entry name with backslashes converted to slashes.
	 * @return bool True when the entry must be rejected.
	 */
	private static function lps_zip_entry_name_is_unsafe($normalized)
	{
		if (substr($normalized, -1) === '/') {
			return false; // Directory entry: materializes as a plain directory.
		}
		$base = strtolower(basename($normalized));
		if ($base === '' || $base[0] === '.') {
			return true; // Dotfiles (incl. .htaccess / .user.ini) and empty names.
		}
		// "user.ini" (no leading dot) is the other PHP user_ini.filename shape:
		// plain ".ini" is allowed as legacy static data, this basename is not.
		if ($base === 'user.ini') {
			return true;
		}
		$segments = explode('.', $base);
		$ext = end($segments);
		if (count($segments) < 2 || !in_array($ext, self::LPS_ALLOWED_EXTS, true)) {
			return true; // Extensionless or not an allowed static asset type.
		}
		// Executable-looking intermediate segments (php, php8, pht, phps, phar,
		// shtml, cgi, fcgi, …). AddHandler executes these too, so a safe final
		// extension ("shell.php8.css") must not smuggle them through. The set
		// is shared with the legacy sweep via LPS_EVIL_EXT_PATTERN.
		foreach (array_slice($segments, 1, -1) as $segment) {
			if (preg_match(self::LPS_EVIL_EXT_PATTERN, $segment)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Decide whether a legacy imported file name carries an executable,
	 * script or server-config EXTENSION — the only names the one-time sweep
	 * may delete.
	 *
	 * The released extension BLOCKlist legitimately imported everything it did
	 * not name: media (.wav), subtitles (.vtt), readmes and notes (README,
	 * .md, .csv) and other static assets. Those are real customer files, so
	 * the upgrade sweep must never key off the CURRENT import gate (which is
	 * intentionally stricter for NEW imports) — it deletes only names in the
	 * released gate's own target class (LPS_EVIL_EXT_PATTERN: the extensions
	 * it blocked plus the executable/server-config variants it demonstrably
	 * should have blocked, e.g. php8/pht/phps/shtml/user.ini) — with one
	 * deliberate carve-out: a generic final ".ini" (config.ini, desktop.ini)
	 * was legitimately importable customer data and is NOT swept; only the
	 * "user.ini"/".user.ini" basenames are — as the final
	 * extension or as any interior dot-separated segment (AddHandler executes
	 * "shell.php8.css" on multi-extension hosts).
	 *
	 * The root ".htaccess" also matches this test (its final dot-segment is
	 * "htaccess"); the sweep caller exempts it and rewrites it with the
	 * hardened content instead of deleting it. Nested .htaccess files match
	 * and are deleted — the released gate's basename check never allowed one
	 * to be imported anywhere in the tree.
	 *
	 * @param string $name File name or relative path (either separator style).
	 * @return bool True when the file falls in the released gate's blocked class.
	 */
	private static function lps_filename_is_known_evil($name)
	{
		$base = strtolower(basename(str_replace('\\', '/', $name)));
		if ($base === '') {
			return false;
		}
		$segments = explode('.', $base);
		$last = end($segments);
		// A generic final ".ini" is NOT in the released gate's target class:
		// the released blocklist never named "ini", so plain config.ini /
		// desktop.ini files were legitimately imported customer data. Only the
		// PHP user_ini.filename basenames (".user.ini" and hosts configured
		// with "user.ini") are an actual code-execution threat, so only those
		// may be swept. Interior ini segments ("x.ini.css") still match the
		// interior loop below for AddHandler defense-in-depth.
		$is_generic_ini_final = ($last === 'ini' && $base !== 'user.ini' && $base !== '.user.ini');
		if (!$is_generic_ini_final && preg_match(self::LPS_EVIL_EXT_PATTERN, $last)) {
			return true; // Final extension is an executable/script/config type.
		}
		foreach (array_slice($segments, 1, -1) as $segment) {
			if (preg_match(self::LPS_EVIL_EXT_PATTERN, $segment)) {
				return true; // Executable interior segment ("x.php8.css").
			}
		}
		return false;
	}

	/**
	 * Read each ZIP entry's external attributes straight from the raw central
	 * directory record.
	 *
	 * PHP's ZipArchive::statIndex() does not expose external_attributes, so the
	 * Unix mode bits that mark an entry as a symlink (0xA000) are invisible
	 * through the object API. Parsing the central directory recovers them.
	 *
	 * The parser must never trust a structure libzip does not use: an attacker
	 * can plant a fake EOCD ("PK\x05\x06") and a fake central directory inside
	 * the archive COMMENT, past the real EOCD. A plain strrpos() would anchor
	 * on that fake. Every candidate EOCD is therefore validated against the
	 * archive's real structure before its central directory is read:
	 *
	 *  - its comment length must run exactly to end-of-file;
	 *  - its central-directory offset/size must be in range and end before the
	 *    EOCD itself (the comment is no man's land);
	 *  - its entry count and EVERY parsed entry name must match the archive
	 *    ZipArchive itself opened (numFiles / getNameIndex), so the attributes
	 *    provably describe the very entries that will be extracted.
	 *
	 * A candidate that fails any check is discarded in favor of the next one
	 * scanning backward; libzip resolves the same ambiguity the same way.
	 *
	 * Returns an empty array for layouts this parser does not understand
	 * (zip64 overlays, spanned archives, candidates that cannot be matched to
	 * libzip's view). Callers then fall back to the name-based checks alone:
	 * that is safe BY DESIGN, not by accident — ZipArchive::extractTo() never
	 * creates symbolic links (a symlink-marked entry materializes as a regular
	 * file containing the target path), so the name gate alone still governs
	 * every file that reaches disk. The attribute scan only powers the
	 * best-effort early rejection below and for extractors with no symlink
	 * support at all its absence changes nothing about what is written.
	 *
	 * @param string   $zip_path    Path to the ZIP archive.
	 * @param string[] $entry_names Entry names as ZipArchive sees them (index => name).
	 * @param string|null $backslash_raw_name Out: raw central-directory name of the
	 *        first entry whose STORED name contains a backslash while libzip
	 *        reported a normalized (slash) view of it. Names without the UTF-8
	 *        flag are reported by libzip with every backslash converted to "/",
	 *        so a stored "evil.php8\" reaches the name gate as the benign
	 *        directory "evil.php8/" — invisible to any name-based check. The
	 *        raw bytes keep the backslash; the caller rejects the archive.
	 * @return int[] External attributes keyed by entry index.
	 */
	private static function read_zip_entry_attributes($zip_path, array $entry_names, &$backslash_raw_name = null)
	{
		$data = @file_get_contents($zip_path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local archive handle path, not a remote URL
		$size = is_string($data) ? strlen($data) : 0;
		if ($size < 22) {
			return array();
		}

		// Candidate EOCD signatures can only live in the last 22 + 65535 bytes
		// (a real EOCD plus its maximum-length comment).
		$search_from = max(0, $size - 22 - 65535);
		$candidates = array();
		$pos = $search_from;
		while (($pos = strpos($data, "PK\x05\x06", $pos)) !== false) {
			$candidates[] = $pos;
			$pos++;
		}

		// Prefer the LAST structurally consistent EOCD, as libzip does.
		foreach (array_reverse($candidates) as $eocd) {
			if ($eocd + 22 > $size) {
				continue;
			}
			$comment_len = unpack('v', substr($data, $eocd + 20, 2));
			$comment_len = is_array($comment_len) ? (int) $comment_len[1] : -1;
			if ($eocd + 22 + $comment_len !== $size) {
				continue; // Comment must run exactly to end-of-file.
			}
			$total_entries = unpack('v', substr($data, $eocd + 10, 2));
			$total_entries = is_array($total_entries) ? (int) $total_entries[1] : -1;
			if ($total_entries !== count($entry_names)) {
				continue; // Not the directory libzip opened.
			}
			$cd_size = unpack('V', substr($data, $eocd + 12, 4));
			$cd_off  = unpack('V', substr($data, $eocd + 16, 4));
			$cd_size = is_array($cd_size) ? (int) $cd_size[1] : 0;
			$cd_off  = is_array($cd_off) ? (int) $cd_off[1] : 0;
			if ($cd_off <= 0 || $cd_off + $cd_size > $eocd) {
				continue; // zip64 placeholders or a CD that overlaps the EOCD/comment.
			}

			$attributes = array();
			$pos   = $cd_off;
			$end   = $cd_off + $cd_size;
			$index = 0;
			$parsed_cleanly = true;
			while ($pos < $end) {
				if ($pos + 46 > $end || substr($data, $pos, 4) !== "PK\x01\x02") {
					$parsed_cleanly = false;
					break;
				}
				$name_len    = unpack('v', substr($data, $pos + 28, 2));
				$extra_len   = unpack('v', substr($data, $pos + 30, 2));
				$comment_len = unpack('v', substr($data, $pos + 32, 2));
				$name_len    = is_array($name_len) ? (int) $name_len[1] : -1;
				$extra_len   = is_array($extra_len) ? (int) $extra_len[1] : -1;
				$entry_comment_len = is_array($comment_len) ? (int) $comment_len[1] : -1;
				if ($name_len < 0 || $pos + 46 + $name_len + $extra_len + $entry_comment_len > $end) {
					$parsed_cleanly = false;
					break;
				}
				// The record must describe the SAME entry libzip will extract.
				$raw_name = substr($data, $pos + 46, $name_len);
				// A backslash in the STORED name that libzip reported without
				// one (it normalizes "\" to "/" for names lacking the UTF-8
				// flag) is the gate/extractor-disagreement shape: the name
				// gate saw a benign directory while the archive actually
				// carries a backslash-named entry. Surface it and stop — this
				// candidate anchored at the EOCD libzip resolves to (comment
				// runs to end-of-file, entry count matches numFiles), so an
				// earlier planted EOCD cannot describe a view libzip opens.
				if (strpos($raw_name, '\\') !== false) {
					$backslash_raw_name = $raw_name;
					return array();
				}
				if (!isset($entry_names[$index]) || $raw_name !== $entry_names[$index]) {
					$parsed_cleanly = false;
					break;
				}
				$attrs = unpack('V', substr($data, $pos + 38, 4));
				$attributes[$index++] = is_array($attrs) ? (int) $attrs[1] : 0;
				$pos += 46 + $name_len + $extra_len + $entry_comment_len;
			}
			if (!$parsed_cleanly || $pos !== $end || $index !== $total_entries) {
				continue; // Partial or over-long directory: try an earlier candidate.
			}
			return $attributes;
		}

		return array(); // No candidate matches libzip's view (zip64 overlay, …): documented fallback above.
	}

	/**
	 * The hardening .htaccess written into every imported bundle folder.
	 *
	 * Shared by the import path (written into staging so it travels with the
	 * swap) and the legacy sweep. Defense in depth only — the pre-extraction
	 * name allowlist already keeps executables out of the folder; this only
	 * matters on Apache hosts where AllowOverride is honored. The FilesMatch
	 * pattern is case-insensitive and matches an executable extension followed
	 * by a dot OR the end of the name, so multi-extension names
	 * ("shell.php8.css") and any casing are denied too. No php_flag engine off:
	 * it 500s PHP-FPM hosts.
	 *
	 * @return string File contents.
	 */
	private static function lps_hardening_htaccess_content()
	{
		return "# Auto-generated by MetaSync LPS import — do not edit.\n"
			. "<FilesMatch \"(?i)\\.(php\\d*|phtml|pht|phps|phar|shtm|shtml|cgi|pl|py|jsp|asp|aspx|sh|htaccess)(\\.|$)\">\n"
			. "    Require all denied\n"
			. "    Deny from all\n"
			. "</FilesMatch>\n"
			. "Options -ExecCGI\n"
			. "RemoveHandler .php .phtml .pht .phps .php2 .php3 .php4 .php5 .php6 .php7 .php8 .php9 .phar .shtm .shtml .cgi .pl .py .jsp .asp .aspx .sh\n"
			. "RemoveType .php .phtml .pht .phps .php2 .php3 .php4 .php5 .php6 .php7 .php8 .php9 .phar .shtm .shtml .cgi .pl .py .jsp .asp .aspx .sh\n";
	}

	/**
	 * One-time sweep of previously imported LPS bundle folders.
	 *
	 * The import gate only runs at import time, so a file an OLDER build let
	 * through (an x.php8 imported before the allowlist shipped) keeps sitting
	 * in uploads/metasync-pages/ and keeps being served after the update —
	 * the gate cannot retroactively protect it. Called once from the plugin's
	 * upgrade path ('init', flag-guarded in the main class), this walks every
	 * metasync-pages/<folder>/ and:
	 *
	 *  - DELETES only files whose name carries an executable/script/
	 *    server-config extension (lps_filename_is_known_evil: the released
	 *    blocklist's own target class, e.g. php variants, pht, phps, shtml,
	 *    user.ini). The released blocklist legitimately imported media
	 *    (.wav), subtitles (.vtt), readmes/notes (README, .md, .csv) and
	 *    other static assets — those are customer data and MUST survive the
	 *    upgrade, so the sweep deliberately does not apply the stricter
	 *    current import gate to existing folders.
	 *  - REWRITES the hardened .htaccess into every folder (and the
	 *    metasync-pages/ root, which Apache merges over the folders),
	 *    replacing the pre-widening copy older builds wrote (which did not
	 *    cover php8/pht/phps/php2/shtml). A .htaccess that is NOT the
	 *    plugin's own and whose every non-comment line is a benign
	 *    presentational directive (lps_htaccess_should_rewrite) is a hand
	 *    edit: it is left untouched (with a log line) rather than clobbered;
	 *    anything else is always replaced.
	 *
	 * Dot-prefixed siblings (.locks, .import-tmp-* staging leftovers) are not
	 * bundle folders and are skipped.
	 *
	 * @return bool True when the sweep ran to completion with no failures.
	 *              False when it could not even start (uploads error) or any
	 *              deletion / .htaccess write failed — the caller clears the
	 *              one-time done-flag so the next request retries. Sites whose
	 *              uploads dir is permanently unreadable pay one early-return
	 *              wp_upload_dir() call per retry, not a scan.
	 */
	public static function sweep_legacy_lps_imports()
	{
		$upload_dir = wp_upload_dir();
		if (!empty($upload_dir['error'])) {
			return false;
		}
		$base_dir = trailingslashit($upload_dir['basedir']) . 'metasync-pages';
		if (!is_dir($base_dir)) {
			return true; // Nothing ever imported here: nothing to sweep.
		}
		$clean = true;
		// The metasync-pages/ root itself can carry a planted .htaccess that
		// Apache merges over every bundle folder below it (the ZIP gate cannot
		// place one there, but any single write into the uploads tree can), so
		// it is swept with the same rules as a folder root.
		$base_htaccess = $base_dir . '/.htaccess';
		if (is_file($base_htaccess) && !self::lps_htaccess_should_rewrite($base_htaccess)) {
			error_log('[MetaSync] LPS legacy sweep left a custom (benign-only) .htaccess untouched in: ' . $base_dir);
		} elseif (is_file($base_htaccess)) {
			if (@file_put_contents($base_htaccess, self::lps_hardening_htaccess_content()) === false) {
				$clean = false;
				error_log('[MetaSync] LPS legacy sweep FAILED to rewrite the hardening .htaccess in: ' . $base_dir);
			}
		}
		$folders = glob($base_dir . '/*', GLOB_ONLYDIR);
		foreach (is_array($folders) ? $folders : array() as $folder) {
			try {
				$iterator = new RecursiveIteratorIterator(
					new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
					RecursiveIteratorIterator::LEAVES_ONLY
				);
				$folder_prefix_len = strlen($folder);
				foreach ($iterator as $file) {
					$rel = str_replace('\\', '/', substr((string) $file, $folder_prefix_len));
					$rel = ltrim($rel, '/');
					// The plugin's own hardening file is rewritten below, not deleted.
					if ($rel === '' || $rel === '.htaccess') {
						continue;
					}
					if (self::lps_filename_is_known_evil($rel)) {
						@wp_delete_file((string) $file);
						if (file_exists((string) $file)) {
							// Not silent: a failure here leaves an executable
							// in a served folder, so support must see it and
							// the sweep must retry on the next request.
							$clean = false;
							error_log('[MetaSync] LPS legacy sweep FAILED to remove executable/config file (check folder permissions): ' . $rel);
						} else {
							// Log what the one-time upgrade removed so support
							// can reconstruct deletions afterwards.
							error_log('[MetaSync] LPS legacy sweep removed executable/config file: ' . $rel);
						}
					}
				}
			} catch (UnexpectedValueException $e) {
				// An unreadable subtree must not abort the whole sweep — the
				// .htaccess rewrite for this folder still happens below — but
				// it means files may remain, so the sweep retries next request.
				$clean = false;
				error_log('[MetaSync] LPS legacy sweep could not read folder (will retry): ' . $folder);
			}
			$htaccess_path = trailingslashit($folder) . '.htaccess';
			if (is_file($htaccess_path) && !self::lps_htaccess_should_rewrite($htaccess_path)) {
				error_log('[MetaSync] LPS legacy sweep left a custom (benign-only) .htaccess untouched in: ' . $folder);
				continue;
			}
			if (@file_put_contents($htaccess_path, self::lps_hardening_htaccess_content()) === false) {
				$clean = false;
				error_log('[MetaSync] LPS legacy sweep FAILED to rewrite the hardening .htaccess in: ' . $folder);
			}
		}
		return $clean;
	}

	/**
	 * Decide whether a folder-root .htaccess may be replaced by the plugin's
	 * hardening copy during the legacy sweep.
	 *
	 * BENIGN-LINE ALLOWLIST, not a dangerous-directive blocklist: a name list
	 * can never be complete for the same reason the pre-fix extension blocklist
	 * was not (ForceType, AddOutputFilter, <If> wrappers, backslash line
	 * continuations, a UTF-8 BOM before the directive all evade it). A file is
	 * preserved ONLY when the plugin marker is absent AND every non-comment
	 * line is empty or one of the known-benign presentational directives
	 * (Header set/add/append/unset/merge, ServerSignature, ServerTokens,
	 * AddDefaultCharset). Anything else — plugin marker files, any unknown
	 * directive, any section wrapper, any continuation — is replaced with the
	 * hardened copy and the replacement logged. A marker-less file is not
	 * proof of user customization; the folder is web-served either way.
	 *
	 * @param string $path Absolute path to the .htaccess.
	 * @return bool True when the sweep may overwrite it.
	 */
	private static function lps_htaccess_should_rewrite($path)
	{
		$contents = (string) file_get_contents($path);
		if ($contents === '') {
			return true; // Empty or unreadable: nothing to preserve.
		}
		if (strpos($contents, '# Auto-generated by MetaSync LPS import') !== false) {
			return true; // The plugin's own file (any released build).
		}
		foreach (preg_split('/\r\n|\n|\r/', $contents) as $line) {
			$line = trim($line);
			if ($line === '' || $line[0] === '#') {
				continue; // Blank lines and comments carry no directives.
			}
			// Benign presentational directives only: Header set/add/append/merge
			// with a literal value (unset/edit/echo can strip security headers or
			// reflect request data, and %{…}/expr= values can leak server env).
			if (!preg_match('/^(?:Header\s+(?:set|add|append|merge)\s|ServerSignature\s|ServerTokens\s|AddDefaultCharset\s)/i', $line)
				|| strpos($line, '%{') !== false
				|| stripos($line, 'expr=') !== false) {
				// Unknown directive, section wrapper (<Files>/<If>/...), a
				// backslash continuation, a BOM-prefixed or expression-bearing
				// line: not provably benign, so it is treated as hostile or
				// stale, not a hand edit.
				error_log('[MetaSync] LPS legacy sweep replaced a non-plugin .htaccess whose content is not provably benign in: ' . $path);
				return true;
			}
		}
		return false; // Benign-only custom content: preserve it.
	}

	/**
	 * Shared helper: extract a ZIP archive and create or update a custom HTML page.
	 *
	 * Made public so the MCP tool (in a different class) can invoke it directly.
	 *
	 * @param string $zip_path  Filesystem path to the ZIP file.
	 * @param string $slug      Page slug (will be re-sanitized).
	 * @param string $title     Page title.
	 * @param string $status    Page status (publish|draft|pending).
	 * @param bool   $overwrite     If true, existing page+assets with same slug are overwritten.
	 * @param string $assets_folder On-disk folder name to extract into (under metasync-pages/).
	 *                              Defaults to the slug when empty. Must match the path LPS baked
	 *                              into the bundle's asset URLs at build time.
	 * @param string $external_ref Stable per-project LPS UUID. When non-empty it is stored as
	 *                              post meta and used as the primary home-page dedup key.
	 * @return array|WP_Error   Response array on success, WP_Error on failure.
	 */
	public function extract_and_create_lps_page($zip_path, $slug, $title, $status = 'publish', $overwrite = true, $assets_folder = '', $external_ref = '')
	{
		if (!class_exists('ZipArchive')) {
			return new WP_Error(
				'zip_unavailable',
				'ZipArchive PHP extension is not available on this server.',
				array('status' => 500)
			);
		}

		// Basic slug sanity (single-page slugs never contain path separators). Empty
		// is allowed here because multi-page imports take their slugs from the manifest.
		if (is_string($slug) && $slug !== '' && (strpos($slug, '..') !== false || strpos($slug, '/') !== false || strpos($slug, '\\') !== false)) {
			return new WP_Error(
				'invalid_slug_path',
				'Slug must not contain path separators or parent references.',
				array('status' => 400)
			);
		}
		$slug = is_string($slug) ? sanitize_title($slug) : '';

		$upload_dir = wp_upload_dir();
		if (!empty($upload_dir['error'])) {
			return new WP_Error(
				'upload_dir_error',
				'WordPress uploads directory error: ' . $upload_dir['error'],
				array('status' => 500)
			);
		}

		$base_dir = trailingslashit($upload_dir['basedir']) . 'metasync-pages';

		// Resolve the on-disk assets folder. LPS bakes this path into the bundle's
		// asset URLs (Vite `base`) at build time, so it is intentionally separate
		// from the page slug. Fall back to the slug for single-page imports that do
		// not send one. Do NOT transform the value (no sanitize_title) — it must
		// match exactly what LPS baked in — only reject anything unsafe.
		$assets_folder = is_string($assets_folder) ? trim($assets_folder) : '';
		if ($assets_folder === '') {
			$assets_folder = $slug;
		}
		if ($assets_folder === '' || !preg_match('#^[A-Za-z0-9._-]+$#', $assets_folder) || strpos($assets_folder, '..') !== false || $assets_folder[0] === '.') {
			return new WP_Error(
				'invalid_assets_folder',
				'A valid assets_folder (or a slug to derive it from) is required; it may contain only letters, numbers, dot, underscore and hyphen, must not start with a dot, and must not contain "..".',
				array('status' => 400)
			);
		}

		$target_dir = trailingslashit($base_dir) . $assets_folder;

		// Ensure the parent metasync-pages directory exists, then resolve it for
		// containment checks against the staging and target directories.
		if (!file_exists($base_dir)) {
			wp_mkdir_p($base_dir);
		}
		$base_real = realpath($base_dir);
		if ($base_real === false) {
			return new WP_Error(
				'uploads_dir_unwritable',
				'Could not create or resolve the metasync-pages uploads directory.',
				array('status' => 500)
			);
		}

		// Concurrency guard: serialize imports that target the same assets_folder so
		// two simultaneous requests cannot race on the same extract/swap. The lock is
		// an flock() on a per-folder lock file, explicitly released in the finally
		// block below; the OS also drops it if the request dies, so a crash can never
		// leave a stale lock behind.
		$lps_import_lock = $this->acquire_import_lock($assets_folder, $base_dir);
		if (is_wp_error($lps_import_lock)) {
			return $lps_import_lock;
		}

		// Everything below runs under the import lock; the finally block guarantees
		// the lock is explicitly released no matter which return path is taken.
		try {

		// Extract into a staging directory first. The live assets are only removed
		// and replaced once the new bundle is fully extracted AND validated, so a
		// failed or partial extraction can never destroy the currently-served page.
		$staging_dir = trailingslashit($base_dir) . '.import-tmp-' . $assets_folder . '-' . uniqid();
		if (!wp_mkdir_p($staging_dir)) {
			return new WP_Error(
				'staging_mkdir_failed',
				'Failed to create a staging directory for extraction.',
				array('status' => 500)
			);
		}
		$staging_real = realpath($staging_dir);
		if ($staging_real === false || strpos($staging_real, $base_real) !== 0) {
			$this->recursive_rmdir($staging_dir);
			return new WP_Error(
				'path_traversal_detected',
				'Resolved staging directory escapes the metasync-pages base.',
				array('status' => 400)
			);
		}

		$zip = new ZipArchive();
		$open_result = $zip->open($zip_path);
		if ($open_result !== true) {
			$this->recursive_rmdir($staging_dir);
			return new WP_Error(
				'zip_open_failed',
				'Failed to open ZIP archive (code: ' . intval($open_result) . ').',
				array('status' => 400)
			);
		}

		// ZIP Slip + content guard: validate every entry name and type BEFORE
		// extraction. Absolute paths and parent traversal are rejected, symbolic-
		// link entries are rejected outright, and every file entry must pass the
		// static-asset allowlist (lps_zip_entry_name_is_unsafe). A blocklist can
		// never enumerate every executable extension a host's handler maps, so
		// only known-static types are extracted.
		$entry_names = array();
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$entry_names[] = $zip->getNameIndex($i);
		}

		// Quota: bound the entry count and the total UNCOMPRESSED size before a
		// single byte is extracted (zip bombs otherwise pass the 50 MB compressed
		// cap while extracting gigabytes or flooding inodes).
		if ($zip->numFiles > self::LPS_MAX_ZIP_ENTRIES) {
			$zip->close();
			$this->recursive_rmdir($staging_dir);
			return new WP_Error(
				'zip_quota_exceeded',
				sprintf('ZIP contains more than %d entries.', self::LPS_MAX_ZIP_ENTRIES),
				array('status' => 400)
			);
		}

		// Raw central-directory scan: symlink attributes plus backslash names
		// that libzip normalized away before the name gate could see them
		// (python-written zips carry no UTF-8 flag, so a stored "evil.php8\"
		// is reported as the benign directory "evil.php8/").
		$backslash_raw_name = null;
		$entry_attributes = self::read_zip_entry_attributes($zip_path, $entry_names, $backslash_raw_name);
		if ($backslash_raw_name !== null) {
			$zip->close();
			$this->recursive_rmdir($staging_dir);
			return new WP_Error('zip_invalid_entry', 'ZIP contains an invalid entry name (backslash separator): ' . sanitize_text_field($backslash_raw_name), array('status' => 400));
		}
		$total_uncompressed = 0;
		foreach ($entry_names as $i => $entry) {
			if ($entry === false || $entry === '' || preg_match('/[\x00-\x1f]/', $entry)) {
				$zip->close();
				$this->recursive_rmdir($staging_dir);
				return new WP_Error('zip_invalid_entry', 'ZIP contains an invalid entry name.', array('status' => 400));
			}
			$normalized = str_replace('\\', '/', $entry);
			if ($normalized[0] === '/' || preg_match('#(^|/)\.\.(/|$)#', $normalized)) {
				$zip->close();
				$this->recursive_rmdir($staging_dir);
				return new WP_Error('zip_slip_detected', 'ZIP contains an entry with an unsafe path: ' . sanitize_text_field($entry), array('status' => 400));
			}
			// Backslashes are forbidden in ZIP entry names (the forward slash is
			// the only separator the format defines). Normalizing them to "/"
			// makes the gate and the extractor disagree — a trailing-backslash
			// name ("evil.php8\") classifies as a directory here but is silently
			// dropped by extractTo() on Windows and written as a literal-
			// backslash file on Linux — so such names are rejected outright with
			// a stated reason instead of being silently mis-handled. This catch
			// fires when libzip reports the name verbatim (UTF-8 flag set);
			// names libzip already normalized are caught by the raw
			// central-directory scan before the loop.
			if (strpos($entry, '\\') !== false) {
				$zip->close();
				$this->recursive_rmdir($staging_dir);
				return new WP_Error('zip_invalid_entry', 'ZIP contains an invalid entry name (backslash separator): ' . sanitize_text_field($entry), array('status' => 400));
			}

			$stat = $zip->statIndex($i);
			if (!is_array($stat)) {
				$zip->close();
				$this->recursive_rmdir($staging_dir);
				return new WP_Error('zip_invalid_entry', 'ZIP contains an unreadable entry.', array('status' => 400));
			}
			$total_uncompressed += (int) $stat['size'];
			if ($total_uncompressed > self::LPS_MAX_UNCOMPRESSED_BYTES) {
				$zip->close();
				$this->recursive_rmdir($staging_dir);
				return new WP_Error(
					'zip_quota_exceeded',
					sprintf('ZIP contents exceed the %d MB total uncompressed-size limit.', intval(self::LPS_MAX_UNCOMPRESSED_BYTES / 1048576)),
					array('status' => 400)
				);
			}

			// Entry type is decided from the NAME ONLY: ZipArchive::extractTo()
			// writes a directory when (and only when) the entry name ends in a
			// slash — it never consults the external attributes. Deciding
			// "directory" from attribute bits here would let an attacker set the
			// DOS directory bit (0x10) or a Unix dir mode on a regular file
			// ("shell.php8") and skip the allowlist for a file that extracts
			// WITH its content. Attributes are used solely for the best-effort
			// symlink rejection below; they can never change classification.
			$is_directory = substr($normalized, -1) === '/';

			// A directory entry named ".htaccess" would materialize as a real
			// DIRECTORY at the hardening file's path, and file_put_contents()
			// onto a directory fails silently — the finished bundle would ship
			// with NO hardening .htaccess at all while the import reports
			// success. Reject the entry explicitly so the hardening layer can
			// never be neutralized without a signal.
			if ($is_directory && basename(rtrim($normalized, '/')) === '.htaccess') {
				$zip->close();
				$this->recursive_rmdir($staging_dir);
				return new WP_Error('zip_unsafe_entry', 'ZIP contains an entry with an unsafe path (directory named .htaccess): ' . sanitize_text_field($entry), array('status' => 400));
			}

			$external_attributes = isset($entry_attributes[$i]) ? (int) $entry_attributes[$i] : 0;
			$unix_mode = ($external_attributes >> 16) & 0xF000;
			if ($unix_mode === 0xA000) {
				$zip->close();
				$this->recursive_rmdir($staging_dir);
				return new WP_Error('zip_unsafe_entry', 'ZIP contains a symbolic-link entry: ' . sanitize_text_field($entry), array('status' => 400));
			}
			if (!$is_directory && self::lps_zip_entry_name_is_unsafe($normalized)) {
				$zip->close();
				$this->recursive_rmdir($staging_dir);
				return new WP_Error('zip_unsafe_entry', 'ZIP contains a disallowed file type: ' . sanitize_text_field($entry), array('status' => 400));
			}
		}

		$extracted = $zip->extractTo($staging_dir);
		$zip->close();

		if (!$extracted) {
			$this->recursive_rmdir($staging_dir);
			return new WP_Error(
				'zip_extract_failed',
				'Failed to extract ZIP archive contents.',
				array('status' => 500)
			);
		}

		// Quota, part 2 — REAL bytes. The declared-size check above is only an
		// early bound: the central-directory sizes are attacker-written, so a
		// lying archive can declare 100 bytes while its deflate streams expand
		// to gigabytes. The same cap is therefore re-enforced on the bytes that
		// actually reached the staging disk: the extracted tree is measured and
		// the import is rejected (staging cleaned) when the real total exceeds
		// the quota. The bundle only moves into uploads/metasync-pages after
		// passing this check, so nothing over-quota is ever served or kept.
		$extracted_bytes = $this->directory_tree_byte_total($staging_dir);
		if ($extracted_bytes > self::LPS_MAX_UNCOMPRESSED_BYTES) {
			$this->recursive_rmdir($staging_dir);
			return new WP_Error(
				'zip_quota_exceeded',
				sprintf('ZIP contents exceed the %d MB total uncompressed-size limit.', intval(self::LPS_MAX_UNCOMPRESSED_BYTES / 1048576)),
				array('status' => 400)
			);
		}

		// Drop a hardening .htaccess to block any script execution from the directory.
		// (Apache-only; on Nginx the pre-extraction allowlist above is the real
		// guard.) Written into staging so it travels with the swap. Defense in
		// depth only — the allowlist already keeps executables out of the folder.
		// The FilesMatch pattern is case-insensitive and matches an executable
		// extension followed by a dot OR the end of the name, so multi-extension
		// names ("shell.php8.css") and any casing are denied too.
		// The write must not fail silently: a bundle without its hardening file
		// must never ship, so a failed write aborts the whole import.
		$htaccess_written = file_put_contents(trailingslashit($staging_dir) . '.htaccess', self::lps_hardening_htaccess_content());
		if ($htaccess_written === false) {
			$this->recursive_rmdir($staging_dir);
			return new WP_Error(
				'htaccess_write_failed',
				'Could not write the hardening .htaccess into the extracted bundle.',
				array('status' => 500)
			);
		}

		$assets_dir_url = trailingslashit($upload_dir['baseurl']) . 'metasync-pages/' . $assets_folder;

		// Decide mode: a pages.manifest.json at the bundle root means multi-page.
		$has_manifest = file_exists(trailingslashit($staging_dir) . 'pages.manifest.json');

		// ---- Multi-page import (manifest-driven) --------------------------------
		if ($has_manifest) {
			// Parse and validate the manifest while it is still only in staging, so a
			// broken manifest can neither leave an orphan folder nor destroy a prior
			// import — the live assets stay untouched until we know the bundle is good.
			$manifest_raw = file_get_contents(trailingslashit($staging_dir) . 'pages.manifest.json');
			if ($manifest_raw === false) {
				$this->recursive_rmdir($staging_dir);
				return new WP_Error('manifest_unreadable', 'Could not read pages.manifest.json.', array('status' => 500));
			}
			$manifest = json_decode($manifest_raw, true);
			if (!is_array($manifest) || empty($manifest['pages']) || !is_array($manifest['pages'])) {
				$this->recursive_rmdir($staging_dir);
				return new WP_Error('invalid_manifest', 'pages.manifest.json is missing a non-empty "pages" array.', array('status' => 422));
			}

			// Verify every page's pre-rendered HTML is present in staging BEFORE the
			// swap. A structurally incomplete bundle must be rejected here — otherwise
			// the swap would wipe a prior import's live assets and only then discover
			// the missing files, leaving the existing pages broken. (Slug conflicts are
			// different: they are reported per-page; a missing HTML file is a bad bundle.)
			foreach ($manifest['pages'] as $manifest_page) {
				if (!is_array($manifest_page)) {
					continue;
				}
				$mp_slug = isset($manifest_page['slug']) ? trim((string) $manifest_page['slug'], '/') : '';
				$mp_rel = ($mp_slug === '') ? 'index.html' : $mp_slug . '/index.html';
				if (!file_exists(trailingslashit($staging_dir) . $mp_rel)) {
					$this->recursive_rmdir($staging_dir);
					return new WP_Error(
						'incomplete_bundle',
						'Bundle is missing index.html for page "' . sanitize_text_field($mp_slug === '' ? '(home)' : $mp_slug) . '"; aborting before touching live assets.',
						array('status' => 422)
					);
				}
			}

			$swap = $this->swap_staging_into_place($staging_dir, $target_dir, $base_real);
			if (is_wp_error($swap)) {
				return $swap;
			}
			return $this->create_pages_from_manifest($manifest['pages'], $target_dir, $assets_folder, $assets_dir_url, $status, $overwrite, $external_ref);
		}

		// ---- Single-page import -------------------------------------------------
		if (empty($slug)) {
			$this->recursive_rmdir($staging_dir);
			return new WP_Error('invalid_slug', 'A non-empty slug is required for a single-page import.', array('status' => 400));
		}
		if (empty($title)) {
			$this->recursive_rmdir($staging_dir);
			return new WP_Error('missing_title', 'A non-empty title is required for a single-page import.', array('status' => 400));
		}

		// Validate the bundle in staging BEFORE touching the live directory.
		$index_path = trailingslashit($staging_dir) . 'index.html';
		if (!file_exists($index_path)) {
			$this->recursive_rmdir($staging_dir);
			return new WP_Error('missing_index_html', 'index.html was not found at the root of the extracted ZIP.', array('status' => 422));
		}
		$html = file_get_contents($index_path);
		if ($html === false) {
			$this->recursive_rmdir($staging_dir);
			return new WP_Error('index_html_unreadable', 'Could not read index.html from the extracted ZIP.', array('status' => 500));
		}

		// Ownership gate — checked while the new bundle is still only in staging, so
		// rejecting here leaves the live page and its assets completely untouched.
		// Only pages we previously created via LPS import may be overwritten.
		$existing_page = get_page_by_path($slug, OBJECT, 'page');
		if ($existing_page) {
			$is_lps_page = get_post_meta($existing_page->ID, Metasync_Custom_Pages::META_LPS_IMPORT, true) === '1';
			if (!$is_lps_page) {
				$this->recursive_rmdir($staging_dir);
				return new WP_Error(
					'slug_taken_by_existing_content',
					'A page already exists at this slug and was not created by LPS, so it will not be overwritten.',
					array(
						'status'         => 409,
						'conflict_with'  => array(
							'post_id'   => (int) $existing_page->ID,
							'post_type' => $existing_page->post_type,
							'title'     => $existing_page->post_title,
						),
						'suggested_slug' => $this->suggest_available_slug($slug),
					)
				);
			}
			if (!$overwrite) {
				$this->recursive_rmdir($staging_dir);
				return new WP_Error(
					'page_slug_exists',
					'An LPS page already exists at this slug. Pass overwrite=true to replace it.',
					array('status' => 409, 'suggested_slug' => $this->suggest_available_slug($slug))
				);
			}
		}

		// Bundle validated and ownership confirmed — swap into place.
		$swap = $this->swap_staging_into_place($staging_dir, $target_dir, $base_real);
		if (is_wp_error($swap)) {
			return $swap;
		}

		if ($existing_page) {
			$update_result = wp_update_post(array(
				'ID' => $existing_page->ID,
				'post_title' => $title,
				'post_status' => $status
			), true);
			if (is_wp_error($update_result)) {
				return new WP_Error('page_update_failed', 'Failed to update existing page: ' . $update_result->get_error_message(), array('status' => 500));
			}
			$page_id = $existing_page->ID;
		} else {
			$page_id = wp_insert_post(array(
				'post_title' => $title,
				'post_name' => $slug,
				'post_type' => 'page',
				'post_status' => $status,
				'post_content' => ''
			), true);
			if (is_wp_error($page_id)) {
				return new WP_Error('page_insert_failed', 'Failed to create page: ' . $page_id->get_error_message(), array('status' => 500));
			}
		}

		update_post_meta($page_id, Metasync_Custom_Pages::META_IS_CUSTOM_HTML_PAGE, '1');
		update_post_meta($page_id, Metasync_Custom_Pages::META_CREATED_VIA_API, '1');
		update_post_meta($page_id, Metasync_Custom_Pages::META_LPS_IMPORT, '1');
		update_post_meta($page_id, Metasync_Custom_Pages::META_ASSETS_FOLDER, $assets_folder);
		if ($external_ref !== '') {
			update_post_meta($page_id, Metasync_Custom_Pages::META_LPS_PROJECT_REF, $external_ref);
		}
		update_post_meta($page_id, Metasync_Custom_Pages::META_HTML_ENABLED, '1');
		// Re-imports update an existing page's HTML; share the per-page lock
		// so a concurrent editor or metabox save cannot interleave. New pages
		// acquire it instantly (nothing else knows the ID yet).
		$lock_name = Metasync_Custom_Pages::acquire_html_save_lock($page_id);
		if ('' === $lock_name) {
			return new WP_Error(
				'html_save_locked',
				'Another HTML save is in progress for this page. Retry shortly.',
				array('status' => 409)
			);
		}
		$stored_ok = Metasync_Custom_Pages::store_post_meta_exact($page_id, Metasync_Custom_Pages::META_HTML_CONTENT, $html);
		update_post_meta($page_id, Metasync_Custom_Pages::META_HTML_FILENAME, 'index.html');
		Metasync_Custom_Pages::release_html_save_lock($lock_name);
		if (!$stored_ok) {
			return new WP_Error(
				'html_store_failed',
				'The HTML content could not be stored reliably. Retry shortly.',
				array('status' => 500)
			);
		}

		wp_cache_delete($page_id, 'posts');
		wp_cache_delete($page_id, 'post_meta');

		// Purge page + edge caches so the re-published HTML references the new asset hashes.
		$this->purge_lps_page_caches(array(array('page_id' => $page_id, 'url' => get_permalink($page_id))));

		return array(
			'success' => true,
			'message' => 'LPS ZIP imported successfully',
			'data' => array(
				'mode' => 'single',
				'was_update' => (bool) $existing_page,
				'page_id' => $page_id,
				'slug' => get_post_field('post_name', $page_id),
				'url' => get_permalink($page_id),
				'edit_url' => get_edit_post_link($page_id, ''),
				'status' => get_post_status($page_id),
				'html_length' => strlen($html),
				'assets_folder' => $assets_folder,
				'assets_dir_url' => $assets_dir_url
			)
		);

		} finally {
			if (is_resource($lps_import_lock)) {
				@flock($lps_import_lock, LOCK_UN);
				@fclose($lps_import_lock); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- operates on a native stream handle
			}
		}
	}

	/**
	 * Acquire an exclusive, non-blocking lock for an assets_folder import.
	 *
	 * Uses flock() on a per-folder lock file under metasync-pages/.locks/. The
	 * returned handle must stay referenced for the duration of the import; the lock
	 * releases when the handle closes (on return / request end), so a crash cannot
	 * leave a stale lock. Returns a 423 WP_Error if another import for the same
	 * folder is already running.
	 *
	 * @param string $assets_folder Folder key to lock on.
	 * @param string $base_dir      The metasync-pages base directory.
	 * @return resource|WP_Error    Open file handle holding the lock, or WP_Error.
	 */
	private function acquire_import_lock($assets_folder, $base_dir)
	{
		$lock_dir = trailingslashit($base_dir) . '.locks';
		if (!file_exists($lock_dir)) {
			wp_mkdir_p($lock_dir);
		}
		$lock_path = trailingslashit($lock_dir) . md5($assets_folder) . '.lock';

		$handle = @fopen($lock_path, 'c'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming file I/O; WP_Filesystem cannot return a raw stream handle
		if ($handle === false) {
			return new WP_Error('lock_unavailable', 'Could not open the import lock file.', array('status' => 500));
		}
		if (!flock($handle, LOCK_EX | LOCK_NB)) {
			fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- operates on a native stream handle
			return new WP_Error(
				'import_in_progress',
				'Another import for this assets_folder is already in progress. Retry shortly.',
				array('status' => 423)
			);
		}
		return $handle;
	}

	/**
	 * Move a validated staging directory into its final place atomically.
	 *
	 * Removes any existing target dir, renames staging over it, then re-checks
	 * containment under the metasync-pages base.
	 *
	 * @return true|WP_Error
	 */
	private function swap_staging_into_place($staging_dir, $target_dir, $base_real)
	{
		if (file_exists($target_dir)) {
			$this->recursive_rmdir($target_dir);
		}
		if (!@rename($staging_dir, $target_dir)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic same-filesystem replace; WP_Filesystem::move() needs credential bootstrapping on non-direct hosts
			$this->recursive_rmdir($staging_dir);
			return new WP_Error(
				'assets_swap_failed',
				'Failed to move the extracted assets into place.',
				array('status' => 500)
			);
		}
		$target_real = realpath($target_dir);
		if ($target_real === false || strpos($target_real, $base_real) !== 0) {
			return new WP_Error(
				'path_traversal_detected',
				'Resolved target directory escapes the metasync-pages base.',
				array('status' => 400)
			);
		}
		return true;
	}

	/**
	 * Purge full-page and edge/CDN caches for imported LPS pages.
	 *
	 * LPS bundles use content-hashed asset filenames. A re-publish writes new
	 * hashes and deletes the old bundle, but a page-cache plugin or CDN may keep
	 * serving the OLD HTML — which references the now-deleted assets (404 →
	 * unstyled / white screen). This clears those layers for every created/updated
	 * page (and the front page when one was set/updated) so the served HTML always
	 * references the current asset hashes. Reuses the plugin's existing
	 * Metasync_Cache_Purge (page-cache plugins) and Metasync_Edge_Cache_Purge (CDN)
	 * subsystems, with the edge purge batched into a single call.
	 *
	 * Wrapped in a \Throwable guard so a purge failure can never abort or error the
	 * import (same pattern as the audit logger).
	 *
	 * @param array $page_records Records carrying 'page_id', 'url', and optional 'is_front_page'.
	 */
	private function purge_lps_page_caches(array $page_records)
	{
		try {
			$urls = array();
			$front_page_seen = false;

			foreach ($page_records as $rec) {
				if (!empty($rec['is_front_page'])) {
					$front_page_seen = true;
				}

				$url = !empty($rec['url']) ? $rec['url'] : '';
				if (empty($url) && !empty($rec['page_id'])) {
					$url = get_permalink((int) $rec['page_id']);
				}

				if (!empty($url) && !in_array($url, $urls, true)) {
					$urls[] = $url;
				}
			}

			// A front page is served at "/" — purge that URL too.
			if ($front_page_seen) {
				$home = home_url('/');
				if (!in_array($home, $urls, true)) {
					$urls[] = $home;
				}
			}

			if (empty($urls)) {
				return;
			}

			// Page-cache plugins: purge each URL individually.
			if (class_exists('Metasync_Cache_Purge')) {
				foreach ($urls as $url) {
					Metasync_Cache_Purge::purge_single_url($url);
				}
			}

			// Edge/CDN caches: one batched call for all URLs (avoids N API calls).
			if (class_exists('Metasync_Edge_Cache_Purge')) {
				Metasync_Edge_Cache_Purge::purge($urls);
			}
		} catch (\Throwable $e) {
			error_log('MetaSync: LPS import cache purge failed - ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- genuine failure path, bounded, no secrets
		}
	}

	/**
	 * Find this project's existing LPS home page by a stable per-project marker,
	 * independent of its slug, so a re-publish updates the same home instead of
	 * creating a duplicate.
	 *
	 * When $external_ref (the LPS project UUID) is supplied it is the primary key:
	 * matched on META_LPS_PROJECT_REF, robust to assets_folder/slug changes between
	 * publishes. When absent (i.e. before CA forwards external_ref) it falls back to
	 * the legacy META_LPS_HOME == assets_folder lookup — no regression.
	 *
	 * @param string $assets_folder Legacy per-project key (fallback).
	 * @param string $external_ref  LPS project UUID (preferred key when present).
	 * @return int Page ID, or 0 if none.
	 */
	private function find_lps_home_page($assets_folder, $external_ref = '')
	{
		if ($external_ref !== '') {
			// Match the project's HOME specifically: the page carrying this project's
			// UUID (written on every page) AND flagged as a home (META_LPS_HOME is
			// written only on the home). Without the home clause this matched any page.
			$ref_ids = get_posts(array(
				'post_type'        => 'page',
				'post_status'      => array('publish', 'future', 'draft', 'pending', 'private'),
				'numberposts'      => 1,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- LPS home-page identity lookup; language/query filters must not hide the tagged page
				'meta_query'       => array(
					'relation' => 'AND',
					array('key' => Metasync_Custom_Pages::META_LPS_PROJECT_REF, 'value' => $external_ref),
					array('key' => Metasync_Custom_Pages::META_LPS_HOME, 'compare' => 'EXISTS'),
				),
			));
			if (!empty($ref_ids)) {
				return (int) $ref_ids[0];
			}
		}

		$ids = get_posts(array(
			'post_type'        => 'page',
			'post_status'      => array('publish', 'future', 'draft', 'pending', 'private'),
			'numberposts'      => 1,
			'fields'           => 'ids',
			'no_found_rows'    => true,
			'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- LPS home-page identity lookup; language/query filters must not hide the tagged page
			'meta_key'         => Metasync_Custom_Pages::META_LPS_HOME,
			'meta_value'       => $assets_folder,
		));
		return !empty($ids) ? (int) $ids[0] : 0;
	}

	/**
	 * Create or update one WordPress page per entry in pages.manifest.json.
	 *
	 * All pages share the single $assets_folder. Slugs are created shallowest-first
	 * so parent pages exist before their children (e.g. "departments" before
	 * "departments/cardiology"); missing ancestors are auto-created as LPS-owned
	 * placeholder pages. Per-page conflicts with non-LPS content are skipped and
	 * reported with a suggested_slug rather than overwriting the user's content.
	 *
	 * @param array $pages Validated manifest "pages" array (parsed by the caller
	 *                     before the staging→live swap).
	 * @return array Response with created/updated/failed arrays.
	 */
	private function create_pages_from_manifest($pages, $target_dir, $assets_folder, $assets_dir_url, $status, $overwrite, $external_ref = '')
	{
		// Shallowest slugs first so parents are created before their children.
		usort($pages, function ($a, $b) {
			$da = isset($a['slug']) ? substr_count(trim((string) $a['slug'], '/'), '/') : 0;
			$db = isset($b['slug']) ? substr_count(trim((string) $b['slug'], '/'), '/') : 0;
			if ($da === $db) {
				return 0;
			}
			return ($da < $db) ? -1 : 1;
		});

		$created = array();
		$updated = array();
		$failed  = array();
		$slug_to_id = array(); // full slug path => page ID, for parent resolution

		// Resolve the bundle root once before the loop so we can verify every
		// per-page HTML path stays inside it. The string blocklist above rejects
		// literal "." and backslashes, but cannot catch symlinks in the bundle or
		// encoding tricks. realpath() gives the canonical on-disk path, making
		// containment provable regardless of how the path was constructed.
		$target_real = realpath($target_dir);
		if ($target_real === false) {
			// $target_dir must exist at this point (the swap already ran); if
			// realpath fails anyway, fail safe and bail out entirely.
			return array(
				'success' => false,
				'message' => 'Could not resolve the bundle directory path.',
				'data'    => array('mode' => 'multi', 'assets_folder' => $assets_folder, 'assets_dir_url' => $assets_dir_url, 'pages_total' => count($pages), 'created' => array(), 'updated' => array(), 'failed' => array()),
			);
		}
		// Ensure the prefix check below cannot match a sibling directory that
		// starts with the same characters as $target_real (e.g. /foo/bar vs
		// /foo/bar-extra). Adding DIRECTORY_SEPARATOR guarantees we match a real
		// path boundary.
		$target_real_prefix = rtrim($target_real, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

		foreach ($pages as $entry) {
			if (!is_array($entry)) {
				continue;
			}

			$is_home  = !empty($entry['isHome']);
			$raw_slug = isset($entry['slug']) ? trim((string) $entry['slug'], '/') : '';

			// Reject path-traversal slugs before $raw_slug is used to build the
			// on-disk HTML path below. A crafted manifest slug (e.g.
			// "././././some-dir") could otherwise escape $target_dir and have
			// file_get_contents() read an index.html from outside the bundle. The
			// raw value is checked as-is, before any normalization.
			if (strpos($raw_slug, '..') !== false || strpos($raw_slug, '\\') !== false) {
				$failed[] = array(
					'slug'    => $raw_slug,
					'code'    => 'invalid_slug_path',
					'message' => 'Slug contains unsafe path characters.',
				);
				continue;
			}

			// Home page (isHome / empty slug) is handled specially below: it is
			// created and set as the WordPress static front page so it serves at "/".
			$effective_slug = ($is_home && $raw_slug === '') ? 'home' : $raw_slug;

			// Normalize each segment exactly as WordPress will persist it, so the
			// get_page_by_path() lookups and stored records match what wp_insert_post
			// creates (a raw mixed-case slug would desync the object cache). The raw
			// slug is still used for the on-disk HTML path, which mirrors the bundle.
			$effective_slug = implode('/', array_map('sanitize_title', explode('/', $effective_slug)));

			if ($effective_slug === '') {
				$failed[] = array('slug' => '(home)', 'code' => 'invalid_slug', 'message' => 'Page has an empty slug.');
				continue;
			}

			// Per-page title from the manifest (name, then seo.title).
			$seo = (isset($entry['seo']) && is_array($entry['seo'])) ? $entry['seo'] : array();
			$title = '';
			if (!empty($entry['name'])) {
				$title = sanitize_text_field($entry['name']);
			} elseif (!empty($seo['title'])) {
				$title = sanitize_text_field($seo['title']);
			}
			if ($title === '') {
				$title = $effective_slug;
			}

			// Locate this page's pre-rendered HTML inside the bundle.
			$rel = ($raw_slug === '') ? 'index.html' : $raw_slug . '/index.html';
			$html_file = trailingslashit($target_dir) . $rel;
			if (!file_exists($html_file)) {
				$failed[] = array('slug' => $effective_slug, 'code' => 'missing_html', 'message' => 'No index.html for this page in the bundle.');
				continue;
			}
			// Containment check: verify the resolved, canonical path stays under
			// $target_dir. The string blocklist above catches literal "." and
			// backslashes, but realpath() is the authoritative guard — it resolves
			// any symlinks in the bundle and proves the final on-disk read is
			// inside the bundle directory regardless of how the path was built.
			// (Same pattern used at lines 1055-1056 for staging and 1353-1354 for
			// the post-swap target.)
			$html_real = realpath($html_file);
			if ($html_real === false || strpos($html_real, $target_real_prefix) !== 0) {
				$failed[] = array(
					'slug'    => $effective_slug,
					'code'    => 'invalid_slug_path',
					'message' => 'Resolved HTML path escapes the bundle directory.',
				);
				continue;
			}
			$html = file_get_contents($html_file);
			if ($html === false) {
				$failed[] = array('slug' => $effective_slug, 'code' => 'html_unreadable', 'message' => 'Could not read this page\'s index.html.');
				continue;
			}

			// --- Home page: create it and set it as the WordPress static front page
			// so it serves at "/" (the LPS app's router expects home at the root).
			// The page is identified per-project via the META_LPS_HOME marker (value =
			// assets_folder), so re-publishing the SAME project updates its own home
			// instead of creating duplicates — even if its slug was renamed. A DIFFERENT
			// project gets its own new home and takes over the front page; the previous
			// project's home is left in place (non-destructive). Home conflicts are NOT
			// reported to LPS — a taken 'home' slug just falls back to 'home-2'.
			// Home dedup keys on external_ref (the LPS project UUID) when present,
			// falling back to assets_folder for pre-external_ref imports.
			if ($is_home) {
				$home_id = $this->find_lps_home_page($assets_folder, $external_ref);
				$home_existing = $home_id > 0;
				if ($home_existing) {
					$res = wp_update_post(array('ID' => $home_id, 'post_title' => $title, 'post_status' => 'publish'), true);
					if (is_wp_error($res)) {
						$failed[] = array('slug' => 'home', 'code' => 'home_update_failed', 'message' => $res->get_error_message());
						continue;
					}
				} else {
					// 'home' if free; otherwise next available (home-2, ...). Front-page
					// makes the slug invisible, so any free slug is fine.
					$home_slug = get_page_by_path('home', OBJECT, 'page') ? $this->suggest_available_slug('home') : 'home';
					$home_id = wp_insert_post(array(
						'post_title'   => $title,
						'post_name'    => $home_slug,
						'post_type'    => 'page',
						'post_status'  => 'publish',
						'post_content' => ''
					), true);
					if (is_wp_error($home_id)) {
						$failed[] = array('slug' => 'home', 'code' => 'home_insert_failed', 'message' => $home_id->get_error_message());
						continue;
					}
				}

				update_post_meta($home_id, Metasync_Custom_Pages::META_IS_CUSTOM_HTML_PAGE, '1');
				update_post_meta($home_id, Metasync_Custom_Pages::META_CREATED_VIA_API, '1');
				update_post_meta($home_id, Metasync_Custom_Pages::META_LPS_IMPORT, '1');
				update_post_meta($home_id, Metasync_Custom_Pages::META_ASSETS_FOLDER, $assets_folder);
				update_post_meta($home_id, Metasync_Custom_Pages::META_LPS_HOME, $assets_folder);
				if ($external_ref !== '') {
					update_post_meta($home_id, Metasync_Custom_Pages::META_LPS_PROJECT_REF, $external_ref);
				}
				update_post_meta($home_id, Metasync_Custom_Pages::META_HTML_ENABLED, '1');
				// Share the per-page lock; a re-import of the home page races
				// any concurrent editor or metabox save of the same page.
				$home_lock = Metasync_Custom_Pages::acquire_html_save_lock($home_id);
				if ('' === $home_lock) {
					$failed[] = array('slug' => 'home', 'code' => 'html_save_locked', 'message' => 'Another HTML save is in progress for the home page. Retry shortly.');
					continue;
				}
				$stored_ok = Metasync_Custom_Pages::store_post_meta_exact($home_id, Metasync_Custom_Pages::META_HTML_CONTENT, $html);
				update_post_meta($home_id, Metasync_Custom_Pages::META_HTML_FILENAME, $rel);
				Metasync_Custom_Pages::release_html_save_lock($home_lock);
				if (!$stored_ok) {
					$failed[] = array('slug' => 'home', 'code' => 'html_store_failed', 'message' => 'The home page HTML could not be stored reliably. Retry shortly.');
					continue;
				}

				// Make it the site's static front page (serves at "/").
				update_option('show_on_front', 'page');
				update_option('page_on_front', $home_id);

				wp_cache_delete($home_id, 'posts');
				wp_cache_delete($home_id, 'post_meta');

				$rec = array('slug' => get_post_field('post_name', $home_id), 'page_id' => $home_id, 'url' => get_permalink($home_id), 'is_front_page' => true);
				if ($home_existing) {
					$updated[] = $rec;
				} else {
					$created[] = $rec;
				}
				continue;
			}

			// Split slug into ancestors + leaf; resolve/create the parent chain.
			$segments = explode('/', $effective_slug);
			$leaf = sanitize_title(array_pop($segments));
			if ($leaf === '') {
				$failed[] = array('slug' => $effective_slug, 'code' => 'invalid_slug', 'message' => 'Slug sanitized to empty.');
				continue;
			}

			$parent_id = 0;
			$parent_ok = true;
			$parent_fail_code = 'parent_failed';
			$parent_fail_extra = array();
			$ancestor_path = '';
			foreach ($segments as $seg) {
				$seg = sanitize_title($seg);
				if ($seg === '') {
					$parent_ok = false;
					break;
				}
				$ancestor_path = ($ancestor_path === '') ? $seg : $ancestor_path . '/' . $seg;
				if (isset($slug_to_id[$ancestor_path])) {
					$parent_id = $slug_to_id[$ancestor_path];
					continue;
				}
				// find our previously-created ancestor by stable tag (project +
				// path) first, so a re-import reuses it even if WordPress renamed its slug
				// on a collision — instead of auto-creating another placeholder each time.
				$tagged_ancestor = $this->find_lps_page_by_path($assets_folder, $external_ref, $ancestor_path);
				if ($tagged_ancestor > 0) {
					$parent_id = $tagged_ancestor;
					$slug_to_id[$ancestor_path] = $parent_id;
					continue;
				}
				$ancestor_page = get_page_by_path($ancestor_path, OBJECT, 'page');
				if ($ancestor_page) {
					// only nest under ancestors we own. If an existing page on this
					// path was NOT created by LPS, refuse to graft LPS content under the
					// user's content — consistent with the leaf ownership gate below.
					if (get_post_meta($ancestor_page->ID, Metasync_Custom_Pages::META_LPS_IMPORT, true) !== '1') {
						$parent_ok = false;
						$parent_fail_code = 'parent_not_owned';
						$parent_fail_extra = array(
							'conflict_with'  => array(
								'post_id'   => (int) $ancestor_page->ID,
								'post_type' => $ancestor_page->post_type,
								'title'     => $ancestor_page->post_title,
							),
							// Suggest an alternate for the CONFLICTING ANCESTOR (the actual blocker),
							// not the leaf — renaming the leaf wouldn't resolve an owned-ancestor clash.
							'suggested_slug' => $this->suggest_available_slug($ancestor_path),
						);
						break;
					}
					$parent_id = $ancestor_page->ID;
				} else {
					// Auto-create a minimal LPS-owned placeholder so the URL nests.
					$new_parent = wp_insert_post(array(
						'post_title'  => $seg,
						'post_name'   => $seg,
						'post_type'   => 'page',
						'post_status' => $status,
						'post_parent' => $parent_id,
						'post_content' => ''
					), true);
					if (is_wp_error($new_parent)) {
						$parent_ok = false;
						break;
					}
					update_post_meta($new_parent, Metasync_Custom_Pages::META_LPS_IMPORT, '1');
					update_post_meta($new_parent, Metasync_Custom_Pages::META_ASSETS_FOLDER, $assets_folder);
					if ($external_ref !== '') {
						update_post_meta($new_parent, Metasync_Custom_Pages::META_LPS_PROJECT_REF, $external_ref);
					}
					// tag the placeholder with its manifest path so re-imports find it.
					update_post_meta($new_parent, Metasync_Custom_Pages::META_LPS_PAGE_PATH, $ancestor_path);
					$parent_id = $new_parent;
				}
				$slug_to_id[$ancestor_path] = $parent_id;
			}
			if (!$parent_ok) {
				$failed[] = array_merge(
					array(
						'slug'    => $effective_slug,
						'code'    => $parent_fail_code,
						'message' => ($parent_fail_code === 'parent_not_owned')
							? 'A parent page on this path is owned by existing non-LPS content; LPS will not nest under it.'
							: 'Could not resolve the parent page hierarchy.',
					),
					$parent_fail_extra
				);
				continue;
			}

			// find our previously-imported page by its stable tag (project +
			// manifest path) first, so a re-import updates the SAME page even if WordPress
			// renamed its slug on a collision — instead of creating a duplicate. Only when
			// no tagged page exists do we fall back to the intended slug path, which is
			// also where a non-LPS ownership conflict is detected (a user page sitting on
			// the slug we want).
			$existing = null;
			$tagged_id = $this->find_lps_page_by_path($assets_folder, $external_ref, $effective_slug);
			if ($tagged_id > 0) {
				$existing = get_post($tagged_id);
			}
			if (!$existing) {
				$existing = get_page_by_path($effective_slug, OBJECT, 'page');
			}
			if ($existing) {
				$is_lps = get_post_meta($existing->ID, Metasync_Custom_Pages::META_LPS_IMPORT, true) === '1';
				if (!$is_lps) {
					$failed[] = array(
						'slug'           => $effective_slug,
						'code'           => 'slug_taken_by_existing_content',
						'conflict_with'  => array('post_id' => (int) $existing->ID, 'post_type' => $existing->post_type, 'title' => $existing->post_title),
						'suggested_slug' => $this->suggest_available_slug($effective_slug),
					);
					continue;
				}
				if (!$overwrite) {
					$failed[] = array('slug' => $effective_slug, 'code' => 'page_slug_exists', 'suggested_slug' => $this->suggest_available_slug($effective_slug));
					continue;
				}
			}

			// Create or update.
			if ($existing) {
				$res = wp_update_post(array(
					'ID' => $existing->ID,
					'post_title' => $title,
					'post_status' => $status,
					'post_parent' => $parent_id
				), true);
				if (is_wp_error($res)) {
					$failed[] = array('slug' => $effective_slug, 'code' => 'page_update_failed', 'message' => $res->get_error_message());
					continue;
				}
				$page_id = $existing->ID;
				$was_update = true;
			} else {
				$page_id = wp_insert_post(array(
					'post_title'  => $title,
					'post_name'   => $leaf,
					'post_type'   => 'page',
					'post_status' => $status,
					'post_parent' => $parent_id,
					'post_content' => ''
				), true);
				if (is_wp_error($page_id)) {
					$failed[] = array('slug' => $effective_slug, 'code' => 'page_insert_failed', 'message' => $page_id->get_error_message());
					continue;
				}
				$was_update = false;
			}

			update_post_meta($page_id, Metasync_Custom_Pages::META_IS_CUSTOM_HTML_PAGE, '1');
			update_post_meta($page_id, Metasync_Custom_Pages::META_CREATED_VIA_API, '1');
			update_post_meta($page_id, Metasync_Custom_Pages::META_LPS_IMPORT, '1');
			update_post_meta($page_id, Metasync_Custom_Pages::META_ASSETS_FOLDER, $assets_folder);
			if ($external_ref !== '') {
				update_post_meta($page_id, Metasync_Custom_Pages::META_LPS_PROJECT_REF, $external_ref);
			}
			// tag the page with its manifest path so re-imports find it by identity, not slug.
			update_post_meta($page_id, Metasync_Custom_Pages::META_LPS_PAGE_PATH, $effective_slug);
			update_post_meta($page_id, Metasync_Custom_Pages::META_HTML_ENABLED, '1');
			// Share the per-page lock; re-imports race concurrent editor or
			// metabox saves of the same page.
			$page_lock = Metasync_Custom_Pages::acquire_html_save_lock($page_id);
			if ('' === $page_lock) {
				$failed[] = array('slug' => $effective_slug, 'code' => 'html_save_locked', 'message' => 'Another HTML save is in progress for this page. Retry shortly.');
				continue;
			}
			$stored_ok = Metasync_Custom_Pages::store_post_meta_exact($page_id, Metasync_Custom_Pages::META_HTML_CONTENT, $html);
			update_post_meta($page_id, Metasync_Custom_Pages::META_HTML_FILENAME, $rel);
			Metasync_Custom_Pages::release_html_save_lock($page_lock);
			if (!$stored_ok) {
				$failed[] = array('slug' => $effective_slug, 'code' => 'html_store_failed', 'message' => 'The page HTML could not be stored reliably. Retry shortly.');
				continue;
			}
			wp_cache_delete($page_id, 'posts');
			wp_cache_delete($page_id, 'post_meta');

			$slug_to_id[$effective_slug] = $page_id;
			$record = array('slug' => $effective_slug, 'page_id' => $page_id, 'url' => get_permalink($page_id));
			if ($was_update) {
				$updated[] = $record;
			} else {
				$created[] = $record;
			}
		}

		// Purge page + edge caches so the re-published HTML references the new asset hashes.
		$this->purge_lps_page_caches(array_merge($created, $updated));

		return array(
			'success' => true,
			'message' => sprintf('LPS multi-page import complete: %d created, %d updated, %d failed.', count($created), count($updated), count($failed)),
			'data' => array(
				'mode'           => 'multi',
				'assets_folder'  => $assets_folder,
				'assets_dir_url' => $assets_dir_url,
				'pages_total'    => count($pages),
				'created'        => $created,
				'updated'        => $updated,
				'failed'         => $failed,
			)
		);
	}

	/**
	 * Find a previously-imported LPS page by its stable per-page identity
	 * (project key + manifest path), independent of the slug WordPress actually
	 * stored. This makes re-imports idempotent even when a slug was renamed on a
	 * collision (e.g. "2026" -> "2026-2"): we match on META_LPS_PAGE_PATH within
	 * the same project, so the existing page is updated instead of duplicated.
	 *
	 * The project is keyed on external_ref (the LPS project UUID) when present,
	 * falling back to assets_folder for pre-external_ref imports — mirroring
	 * find_lps_home_page().
	 *
	 * @param string $assets_folder Per-project key (fallback).
	 * @param string $external_ref  LPS project UUID (preferred key when present).
	 * @param string $page_path     Manifest path of the page (e.g. "blog/2026/launch").
	 * @return int Post ID of the matching LPS page, or 0 when none exists.
	 */
	private function find_lps_page_by_path($assets_folder, $external_ref, $page_path)
	{
		$page_path = (string) $page_path;
		if ($page_path === '') {
			return 0;
		}

		// Prefer the stable project UUID; fall back to assets_folder.
		if ($external_ref !== '') {
			$project_clause = array('key' => Metasync_Custom_Pages::META_LPS_PROJECT_REF, 'value' => $external_ref);
		} else {
			$project_clause = array('key' => Metasync_Custom_Pages::META_ASSETS_FOLDER, 'value' => $assets_folder);
		}

		// suppress_filters + explicit statuses mirror find_lps_home_page() so query
		// hooks (e.g. WPML/Polylang on pre_get_posts) cannot silently alter this
		// identity lookup and cause a missed match -> duplicate. The META_LPS_IMPORT
		// clause enforces the "tagged == LPS-owned" invariant rather than assuming it.
		$ids = get_posts(array(
			'post_type'        => 'page',
			'post_status'      => array('publish', 'future', 'draft', 'pending', 'private'),
			'posts_per_page'   => 1,
			'fields'           => 'ids',
			'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- identity lookup mirroring find_lps_home_page(); query hooks must not alter the match
			'no_found_rows'    => true,
			'meta_query'       => array(
				'relation' => 'AND',
				$project_clause,
				array('key' => Metasync_Custom_Pages::META_LPS_PAGE_PATH, 'value' => $page_path),
				array('key' => Metasync_Custom_Pages::META_LPS_IMPORT, 'value' => '1'),
			),
		));

		return !empty($ids) ? (int) $ids[0] : 0;
	}

	/**
	 * Find the next available page path by appending -2, -3, ... to the LEAF
	 * segment, when the requested slug is taken by content we may not overwrite.
	 *
	 * Accepts a full slug path. For a nested slug the suffix is applied to the
	 * last segment and the candidate is checked at its real position under the
	 * parent (e.g. "departments/cardiology" -> "departments/cardiology-2"), not
	 * at the site root.
	 *
	 * @param string $slug The desired (already sanitized) slug, possibly nested.
	 * @return string A full slug path that no existing page currently uses.
	 */
	private function suggest_available_slug($slug)
	{
		$slug = trim((string) $slug, '/');
		$pos = strrpos($slug, '/');
		$parent = ($pos === false) ? '' : substr($slug, 0, $pos + 1); // keeps trailing slash
		$leaf   = ($pos === false) ? $slug : substr($slug, $pos + 1);

		for ($i = 2; $i <= 100; $i++) {
			$candidate = $parent . $leaf . '-' . $i;
			if (!get_page_by_path($candidate, OBJECT, 'page')) {
				return $candidate;
			}
		}

		// Extremely unlikely fallback: append a random suffix.
		return $parent . $leaf . '-' . wp_rand(1000, 9999);
	}

	/**
	 * Sum the REAL byte size of every regular file under a directory.
	 *
	 * Used to enforce the uncompressed-size quota on the bytes that actually
	 * reached disk after extraction, instead of on the attacker-declared
	 * central-directory sizes the early bound has to trust: a lying archive
	 * cannot under-declare its way past the cap once the extracted tree is
	 * measured from the filesystem.
	 *
	 * @param string $dir Directory to measure recursively.
	 * @return int Total bytes of regular files found (partial count when a
	 *             subtree is unreadable — the entry-count quota already
	 *             bounds how many files an archive can plant).
	 */
	private function directory_tree_byte_total($dir)
	{
		$total = 0;
		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
				RecursiveIteratorIterator::LEAVES_ONLY
			);
			foreach ($iterator as $file) {
				$size = filesize((string) $file);
				if (is_int($size)) {
					$total += $size;
				}
			}
		} catch (UnexpectedValueException $e) {
			// Count what could be read; the caller compares against the quota.
		}
		return $total;
	}

	/**
	 * Recursively delete a directory and its contents.
	 *
	 * Safe to call only on paths under wp-content/uploads/metasync-pages/ —
	 * callers are responsible for that containment check.
	 */
	private function recursive_rmdir($dir)
	{
		if (!file_exists($dir)) {
			return true;
		}

		if (!is_dir($dir)) {
			return @unlink($dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- boolean return value is consumed
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ($iterator as $item) {
			if ($item->isDir()) {
				@rmdir($item->getPathname()); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- WP_Filesystem would prompt for FTP credentials on non-direct hosts
			} else {
				@wp_delete_file($item->getPathname());
			}
		}

		return @rmdir($dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- WP_Filesystem would prompt for FTP credentials on non-direct hosts
	}

	/**
	 * Write exactly one persistent audit record for an LPS ZIP import.
	 *
	 * Called from both the REST handler (import_lps_page) and the MCP tool on
	 * every exit path — success or failure. The record always lands in the
	 * existing metasync_sync_history table (covered by its bounded cleanup),
	 * independent of WP_DEBUG. Neither the ZIP bytes nor the page HTML are
	 * stored: only sizes, counts, slugs and short reasons.
	 *
	 * @param array $ctx {
	 *     @type WP_Error|array|null $result         Helper result (or WP_Error on failure).
	 *     @type int                 $http_status    Mapped HTTP status (200/207/422/409/423/...).
	 *     @type array               $input          source_type, zip_size_bytes, assets_folder, pages_in_manifest.
	 *     @type int                 $start_ms       Start time in ms for duration (0 to skip).
	 *     @type string              $auth_method    bearer|x-api-key|apikey-query|mcp-capability.
	 *     @type string              $api_key_prefix Masked key prefix (NEVER the full key).
	 *     @type string              $error_message  Optional externally-supplied error message.
	 * }
	 * @return void
	 */
	public static function write_lps_import_audit(array $ctx)
	{
		try {
			require_once dirname(__FILE__, 2) . '/sync-history/class-metasync-sync-history-database.php';

			$result         = isset($ctx['result']) ? $ctx['result'] : null;
			$http_status    = isset($ctx['http_status']) ? (int) $ctx['http_status'] : 500;
			$input          = (isset($ctx['input']) && is_array($ctx['input'])) ? $ctx['input'] : array();
			$start_ms       = isset($ctx['start_ms']) ? (int) $ctx['start_ms'] : 0;
			$auth_method    = isset($ctx['auth_method']) ? (string) $ctx['auth_method'] : '';
			$api_key_prefix = isset($ctx['api_key_prefix']) ? (string) $ctx['api_key_prefix'] : '';
			$ext_error      = isset($ctx['error_message']) ? (string) $ctx['error_message'] : '';
			$duration_ms    = $start_ms > 0 ? max(0, (int) round(microtime(true) * 1000) - $start_ms) : null;

			$per_page   = array();
			$counts     = array('created' => 0, 'updated' => 0, 'failed' => 0, 'skipped' => 0);
			$front_page = array('set' => false, 'page_id' => null);
			$error_msg  = $ext_error;

			if ($result instanceof WP_Error) {
				$error_msg = $result->get_error_message();
				$counts['failed'] = 1;
			} elseif (is_array($result) && isset($result['data']) && is_array($result['data'])) {
				$data = $result['data'];
				$mode = isset($data['mode']) ? $data['mode'] : '';

				if ($mode === 'multi') {
					foreach ((isset($data['created']) && is_array($data['created'])) ? $data['created'] : array() as $p) {
						$per_page[] = array(
							'slug'    => isset($p['slug']) ? $p['slug'] : '',
							'action'  => 'created',
							'page_id' => isset($p['page_id']) ? $p['page_id'] : null,
							'reason'  => null,
						);
						$counts['created']++;
						if (!empty($p['is_front_page'])) {
							$front_page = array('set' => true, 'page_id' => isset($p['page_id']) ? $p['page_id'] : null);
						}
					}
					foreach ((isset($data['updated']) && is_array($data['updated'])) ? $data['updated'] : array() as $p) {
						$per_page[] = array(
							'slug'    => isset($p['slug']) ? $p['slug'] : '',
							'action'  => 'updated',
							'page_id' => isset($p['page_id']) ? $p['page_id'] : null,
							'reason'  => null,
						);
						$counts['updated']++;
						if (!empty($p['is_front_page'])) {
							$front_page = array('set' => true, 'page_id' => isset($p['page_id']) ? $p['page_id'] : null);
						}
					}
					foreach ((isset($data['failed']) && is_array($data['failed'])) ? $data['failed'] : array() as $p) {
						$reason = isset($p['code']) ? $p['code'] : '';
						if (isset($p['message'])) {
							$reason .= ($reason !== '' ? ': ' : '') . $p['message'];
						}
						$per_page[] = array(
							'slug'    => isset($p['slug']) ? $p['slug'] : '',
							'action'  => 'failed',
							'page_id' => null,
							'reason'  => $reason !== '' ? $reason : 'failed',
						);
						$counts['failed']++;
					}
				} elseif ($mode === 'single') {
					$single_action = !empty($data['was_update']) ? 'updated' : 'created';
					$counts[$single_action] = 1;
					$per_page[] = array(
						'slug'    => isset($data['slug']) ? $data['slug'] : '',
						'action'  => $single_action,
						'page_id' => isset($data['page_id']) ? $data['page_id'] : null,
						'reason'  => null,
					);
				}
			} elseif ($result === null) {
				// Never reached the extraction helper (early validation failure).
				$counts['failed'] = 1;
			}

			if ($http_status === 200) {
				$overall_status = 'success';
			} elseif ($http_status === 207) {
				$overall_status = 'partial';
			} elseif ($http_status === 409) {
				$overall_status = 'conflict';
			} elseif ($http_status === 423) {
				$overall_status = 'locked';
			} else {
				$overall_status = 'failed';
			}

			$assets_folder = isset($input['assets_folder']) ? $input['assets_folder'] : '';
			$title_slug    = $assets_folder !== '' ? $assets_folder : (isset($per_page[0]['slug']) && $per_page[0]['slug'] !== '' ? $per_page[0]['slug'] : 'unknown');

			$site_url = function_exists('get_site_url') ? get_site_url() : '';

			$meta_payload = array(
				'timestamp'         => function_exists('current_time') ? current_time('mysql') : gmdate('Y-m-d H:i:s'),
				'site_url'          => $site_url,
				'api_key_prefix'    => $api_key_prefix,
				'plugin_version'    => defined('METASYNC_VERSION') ? METASYNC_VERSION : '',
				'auth_method'       => $auth_method,
				'source_type'       => isset($input['source_type']) ? $input['source_type'] : 'unknown',
				'assets_folder'     => $assets_folder,
				'external_ref'      => isset($input['external_ref']) ? (string) $input['external_ref'] : '',
				'zip_size_bytes'    => isset($input['zip_size_bytes']) ? (int) $input['zip_size_bytes'] : 0,
				'pages_in_manifest' => isset($input['pages_in_manifest']) ? $input['pages_in_manifest'] : null,
				'counts'            => $counts,
				'front_page'        => $front_page,
				'per_page'          => $per_page,
				'http_status'       => $http_status,
				'overall_status'    => $overall_status,
				'error_message'     => $error_msg !== '' ? substr($error_msg, 0, 500) : '',
				'duration_ms'       => $duration_ms,
			);

			// User-facing badge status: first import -> Published, re-sync -> Updated,
			// nothing imported -> failed. Per-page conflicts are intentionally NOT
			// surfaced here (Website Studio notifies the customer to republish).
			if ($counts['created'] > 0) {
			    $db_status = 'published';
			} elseif ($counts['updated'] > 0) {
			    $db_status = 'updated';
			} else {
			    $db_status = 'failed';
			}
			$db = new Metasync_Sync_History_Database();
			$db->add(array(
				'title'        => 'Website Studio (LPS) import: ' . $title_slug,
				'source'       => 'Website Studio (LPS)',
				'status'       => $db_status,
				'content_type' => 'lps_import',
				'url'          => $site_url,
				'meta_data'    => json_encode($meta_payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
			));

			// Optional deep-debug breadcrumb — the DB write above always happens
			// regardless of WP_DEBUG; this line is purely supplementary.
			if (defined('WP_DEBUG') && WP_DEBUG) {
				error_log(sprintf( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-gated, no secrets
					'Metasync LPS import audit: status=%s http=%d created=%d updated=%d failed=%d',
					$overall_status,
					$http_status,
					$counts['created'],
					$counts['updated'],
					$counts['failed']
				));
			}
		} catch (\Throwable $e) {
			if (defined('WP_DEBUG') && WP_DEBUG) {
				error_log('Metasync LPS audit log failed: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-gated, no secrets
			}
		}
	}
}
