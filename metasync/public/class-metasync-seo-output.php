<?php
// If this file is called directly, abort.
if (!defined('ABSPATH')) {
	exit;
}

/**
 * SEO/front-end output functionality of the plugin.
 *
 * Handles all SEO meta tag output, structured data, robots directives,
 * and sitemap filtering for the public-facing side of the site.
 *
 * @link       https://searchatlas.com
 * @since      1.0.0
 *
 * @package    Metasync
 * @subpackage Metasync/public
 * @author     Engineering Team <support@searchatlas.com>
 */

class Metasync_Seo_Output
{
	private $plugin_name;
	private $version;
	private $common;
	private $metasync_option_data;
	private $missing_seo_buffer_level = null;

	public function __construct($plugin_name, $version)
	{
		$this->plugin_name = $plugin_name;
		$this->version = $version;
		$this->common = new Metasync_Common();
		$this->metasync_option_data = Metasync::get_option('general');

		// Filter permalink to use primary category (for canonical URLs and sitemaps)
		add_filter('post_link_category', array($this, 'filter_post_link_category_primary'), 10, 3);

		// Safety net for themes that omit <title> or a standard description.
		// The buffer is scoped to wp_head, so it adds no work to the page body and
		// only reads post data when a tag is actually missing.
		add_action('wp_head', array($this, 'start_missing_seo_buffer'), 0);
		add_action('wp_head', array($this, 'end_missing_seo_buffer'), PHP_INT_MAX);

		// Content Genius html_lang override on the <html> tag
		add_filter('language_attributes', array($this, 'filter_language_attributes'));
	}

	/**
	 * Apply a Content Genius per-post language to the <html> tag.
	 *
	 * Non-English articles published through the sync API carry an html_lang
	 * payload field, stored as _metasync_html_lang (see
	 * Metasync_Rest_Api::apply_ca_seo_payload_fields). When present and
	 * well-formed, it replaces the lang="..." segment WP would have emitted;
	 * everything else in the attribute string (dir="rtl" etc.) is preserved.
	 * Posts without the meta — every existing publish — render unchanged.
	 *
	 * @param string $output The attributes WP generated for the <html> tag.
	 * @return string Filtered attribute string.
	 */
	public function filter_language_attributes($output)
	{
		if (!is_singular()) {
			return $output;
		}
		$post = get_queried_object();
		if (!is_object($post) || empty($post->ID)) {
			return $output;
		}
		$lang = get_post_meta((int) $post->ID, '_metasync_html_lang', true);
		if (!is_string($lang) || $lang === '') {
			return $output;
		}
		# Same shape the REST layer validated on save; re-checked so a value
		# injected by hand into post meta can never emit a broken attribute.
		if (1 !== preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $lang)) {
			return $output;
		}
		if (strpos($output, 'lang=') !== false) {
			$new = (string) preg_replace('/lang="[^"]*"/', 'lang="' . esc_attr($lang) . '"', $output, 1);
			return ($new === '') ? $output : $new;
		}
		return 'lang="' . esc_attr($lang) . '" ' . $output;
	}

	/**
	 * Filter the category used in post permalinks to respect the primary category.
	 * Falls back to Yoast SEO or Rank Math primary category if MetaSync's is not set.
	 *
	 * @param WP_Term $cat  The category to use in the permalink
	 * @param array   $cats Array of all categories associated with the post
	 * @param WP_Post $post The post object
	 * @return WP_Term The primary category term or the original category
	 */
	public function filter_post_link_category_primary($cat, $cats, $post)
	{
		// When the sitemap generator is collecting URLs on a %category% permalink
		// site, it primes a per-chunk prefetch map of the primary-category meta
		// keys (because update_post_meta_cache is disabled there to avoid memory
		// exhaustion on large catalogs). Read from that map first and only fall
		// back to get_post_meta() — which lazily fetches on a cache miss — when
		// the map has no entry for this post. Outside sitemap generation the map
		// is empty, so behaviour is unchanged.
		$prefetch = (class_exists('Metasync_Sitemap_Generator') && !empty(Metasync_Sitemap_Generator::$primary_category_prefetch))
			? Metasync_Sitemap_Generator::$primary_category_prefetch
			: [];

		$primary_id = (int) self::primary_meta_lookup($post->ID, '_metasync_primary_category', $prefetch);

		// Fallback to Yoast SEO primary category
		if ($primary_id === 0 && defined('WPSEO_VERSION')) {
			$primary_id = (int) self::primary_meta_lookup($post->ID, '_yoast_wpseo_primary_category', $prefetch);
		}

		// Fallback to Rank Math primary category
		if ($primary_id === 0 && defined('RANK_MATH_VERSION')) {
			$primary_id = (int) self::primary_meta_lookup($post->ID, 'rank_math_primary_category', $prefetch);
		}

		if ($primary_id === 0 || empty($cats)) {
			return $cat;
		}

		foreach ($cats as $category) {
			if ((int) $category->term_id === $primary_id) {
				return $category;
			}
		}

		return $cat;
	}

	/**
	 * Resolve a single primary-category meta value, preferring the sitemap
	 * generator's per-chunk prefetch map (populated on %category% permalink
	 * sites where the WP_Query post-meta cache prime is disabled) and falling
	 * back to get_post_meta() when the map has no entry for the post/key.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $key      Meta key to resolve.
	 * @param array  $prefetch Map of post_id => [meta_key => value].
	 * @return string The scalar meta value (empty string when not set).
	 */
	private static function primary_meta_lookup($post_id, $key, array $prefetch)
	{
		$pid = (int) $post_id;
		if (isset($prefetch[$pid]) && is_array($prefetch[$pid]) && array_key_exists($key, $prefetch[$pid])) {
			return (string) $prefetch[$pid][$key];
		}
		return (string) get_post_meta($post_id, $key, true);
	}

	function metasync_wp_robots_meta($robots)
	{
		// Both robots features switched off — MetaSync emits no robots tag of its
		// own, so blanking core's directives here would leave the page with no
		// robots tag at all. Hand core's array back untouched.
		if (Metasync_Feature_Flags::robots_fully_disabled()) {
			return $robots;
		}
		// When the site is set to discourage search engines, core already
		// emits noindex; blanking every directive here would strip that and
		// make a discouraged site indexable. Leave the tags untouched.
		if ((int) get_option('blog_public', 1) === 0) {
			return $robots;
		}
		// On a singular view MetaSync only owns the tag when it actually resolves
		// a value. With one robots half switched off the resolved value can come
		// back empty — every directive the post had belonged to the disabled half
		// — and blanking core here would leave the page with no robots tag at all.
		if (function_exists('is_singular') && is_singular()) {
			$post_id = get_the_ID();
			if ($post_id && $this->resolve_robots_value(get_post_meta($post_id)) === '') {
				return $robots;
			}
		}
		foreach ($robots as $key => $value) {
			$robots[$key] = false;
		}
		return $robots;
	}

	public function print_metatag($name, $value, $valueAttrib = "content", $nameAttrib = "name", $tagName = "meta")
	{
		// Safety: extract string from array values (fixes legacy meta stored as
		// arrays). Recursive — a single reset() on a nested array
		// returns another array and printf would emit the literal "Array".
		if (is_array($value)) {
			$value = Metasync_Canonical_Sanitizer::extract_scalar($value);
		}

		if (empty($value))
			return false;

		printf(
			"\t<%s %s=\"%s\" %s=\"%s\" />\n",
			esc_attr($tagName),
			esc_attr($nameAttrib),
			esc_attr($name),
			esc_attr($valueAttrib),
			esc_attr($value)
		);
	}

	/**
	 * Check if the current page is an AMP page
	 *
	 * @return bool True if AMP page, false otherwise
	 */
	public function is_amp_page()
	{
		// Check if URL path contains /amp/
		$current_url = $_SERVER['REQUEST_URI'] ?? '';
		if (strpos($current_url, '/amp/') !== false) {
			return true;
		}

		// Check if URL ends with /amp
		if (preg_match('/\/amp\/?$/', $current_url)) {
			return true;
		}

		// Check if amp=1 query parameter is present
		if (isset($_GET['amp']) && $_GET['amp'] == '1') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only AMP detection
			return true;
		}

		// Check for other common AMP query parameters
		if (isset($_GET['amp']) && !empty($_GET['amp'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only AMP detection
			return true;
		}

		return false;
	}

	/**
	 * Remove metasync_optimized attribute from head tag on AMP pages
	 * This function uses output buffering to clean the head content
	 */
	public function cleanup_amp_head_attribute()
	{
		// Only run on AMP pages
		if (!$this->is_amp_page()) {
			return;
		}

		// Start output buffering to capture and modify the head content
		ob_start(function($buffer) {
			// Remove metasync_optimized attribute from head tag
			$cleaned_buffer = preg_replace('/(<head[^>]*)\s*metasync_optimized(?:="[^"]*")?([^>]*>)/i', '$1$2', $buffer);

			return $cleaned_buffer;
		});
	}

	/**
	 * End output buffering for AMP cleanup
	 */
	public function end_amp_head_cleanup()
	{
		// Only run on AMP pages
		if (!$this->is_amp_page()) {
			return;
		}

		// End output buffering
		if (ob_get_level()) {
			ob_end_flush();
		}
	}

	public function start_missing_seo_buffer()
	{
		if (function_exists('is_singular') && is_singular()) {
			ob_start();
			$this->missing_seo_buffer_level = ob_get_level();
		}
	}

	public function end_missing_seo_buffer()
	{
		if (!function_exists('is_singular') || !is_singular()
			|| $this->missing_seo_buffer_level === null
			|| ob_get_level() !== $this->missing_seo_buffer_level) {
			return;
		}
		$this->missing_seo_buffer_level = null;
		$html = ob_get_clean();
		if (!is_string($html) || $html === '') { return; }
		$post_id = (int) get_queried_object_id();
		if (!$post_id) {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Preserve the complete wp_head HTML fragment, not a text value.
                echo $html;
                return;
            }
					$title_probe = preg_replace('/<svg\b[^>]*>.*?<\/svg>/is', '', $html);
						if (preg_match('/<title\b[^>]*>.*?<\/title>/is', (string) $title_probe) !== 1) {
			$title = function_exists('wp_get_document_title') ? wp_get_document_title() : '';
			$title = $title !== '' ? $title : get_the_title($post_id) . ' | ' . get_bloginfo('name');
			$tag = '<title>' . esc_html($title) . '</title>';
			$html = $tag . "\n" . $html;
		}
		if (preg_match('/<meta\s[^>]*(?<![-\w])name\s*=\s*["\']description["\'][^>]*\/?>/i', $html) !== 1) {
			$description = '';
			try {
				if (function_exists('YoastSEO')) {
					$yoast = YoastSEO();
					$meta = is_object($yoast) && isset($yoast->meta) ? $yoast->meta->for_current_page() : null;
					$description = is_object($meta) ? (string) ($meta->description ?? '') : '';
				}
				if ($description === '' && class_exists('RankMath\\Paper\\Paper')) { $description = (string) \RankMath\Paper\Paper::get()->get_description(); }
				if ($description === '' && function_exists('aioseo')) {
					$aioseo = aioseo();
					if (is_object($aioseo) && isset($aioseo->meta->description)
						&& is_object($aioseo->meta->description)
						&& method_exists($aioseo->meta->description, 'getDescription')) {
						$description = (string) $aioseo->meta->description->getDescription((int) $post_id);
					}
				}
			} catch (\Throwable $e) { $description = ''; }
			if ($description === '') {
				$post = get_post($post_id);
				$content = $post ? wp_strip_all_tags(strip_shortcodes($post->post_content)) : '';
				$description = wp_trim_words(preg_replace('/\s+/', ' ', $content), 30, '');
			}
			if ($description !== '') {
				$tag = '<meta name="description" content="' . esc_attr($description) . '" />';
				$html = $tag . "\n" . $html;
			}
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- complete buffered HTML
		echo $html;
	}

	public function hook_metasync_metatags()
	{
		$conflict_handler = Metasync_SEO_Conflict_Handler::get_instance();

		// On archive pages (category, tag, author, date, blog home) get_the_ID()
		// returns the first post in the loop — not the archive itself. Guard here so
		// we never use that first-post ID for canonical / og:url on archives.
		// Instead, emit the correct archive URL and return early.
		if (!is_singular()) {
			if (!$conflict_handler->has_active_seo_plugin()) {
				$archive_url = $this->get_archive_canonical_url();
				if (!empty($archive_url)) {
					// The canonical link and og:url are owned by two different
					// feature switches, so each is emitted on its own terms.
					if (Metasync_Feature_Flags::is_enabled(Metasync_Feature_Flags::CANONICAL)) {
						printf("\t<link rel=\"canonical\" href=\"%s\" />\n", esc_url($archive_url));
					}
					if (Metasync_Feature_Flags::is_enabled(Metasync_Feature_Flags::SOCIAL_OG)) {
						printf("\t<meta property=\"og:url\" content=\"%s\" />\n", esc_url($archive_url));
					}
				}
			}
			return;
		}

		// Singular post/page: suppress WP core's canonical and let MetaSync handle it.
		// With the canonical feature switched off MetaSync emits none of its own, so
		// core's must be left in place rather than removed.
		if (!$conflict_handler->has_active_seo_plugin()
			&& Metasync_Feature_Flags::is_enabled(Metasync_Feature_Flags::CANONICAL)) {
			remove_action('wp_head', 'rel_canonical');
		}

		$get_page_meta = get_post_meta(get_the_ID());

		// When a third-party SEO plugin is active, only output our description
		// if MetaSync has an intentional value (OTTO or sidebar). Otherwise let
		// the other plugin handle it to avoid duplicates.
		$include_description = $conflict_handler->should_output_legacy_description();

		$list_page_meta = array();

		// Skip MetaSync's own robots output only when the post was synced to a
		// plugin that is still active — that plugin emits the tag from its own
		// storage. A stamp left by a plugin the user has since switched away
		// from must not silence MetaSync too: the suppression side only passes
		// through for the synced AND active plugin, so skipping here as well
		// would leave the page with no robots tag at all.
		$post_id = get_the_ID();
		$is_synced_to_plugin = $post_id && $conflict_handler->synced_plugin_is_active($post_id);

		// Robots: resolve from both meta_robots (REST API) and metasync_common_robots (checkbox).
		// When a third-party SEO plugin is active:
		//   - MetaSync has robots value  → output ours, AIOSEO suppressed via filter
		//   - MetaSync has NO value      → skip, let the other plugin handle it
		// When no third-party plugin → always output if we have a value.
		if (!$is_synced_to_plugin) {
			$robots_value = $this->resolve_robots_value($get_page_meta);
			if (!empty($robots_value)) {
				if (!$conflict_handler->has_active_seo_plugin()) {
					$list_page_meta['robots'] = $robots_value;
				} else {
					// Third-party active but MetaSync has intentional robots — output ours
					// (the conflict handler filter suppresses the other plugin's robots tag)
					if ($post_id && $conflict_handler->metasync_has_robots($post_id)) {
						$list_page_meta['robots'] = $robots_value;
					}
				}
			}
		}

		if ($include_description) {
			$list_page_meta['description'] = $get_page_meta['meta_description'][0] ?? '';
		}

		// Note: enable_metadesc is always enabled by default - no check needed

		$getSearchEngineOptions = Metasync::get_option('searchengines');
		$keysSearchEngines = [
			'bing_site_verification' => 'msvalidate.01',
			'baidu_site_verification' => 'baidu-site-verification',
			'alexa_site_verification' => 'alexaVerifyID',
			'yandex_site_verification' => 'yandex-verification',
			'google_site_verification' => 'google-site-verification',
			'pinterest_site_verification' => 'p:domain_verify',
			'norton_save_site_verification' => 'norton-safeweb-site-verification',
		];

		$post = get_post(get_the_ID());
		if (empty($post))
			return;

		# Keywords: resolve through the precedence chain rather than the customer
		# tier alone. OTTO writes its suggestion to a staging key on every active
		# sync; reading only the customer tier meant the suggestion rendered solely
		# on pages OTTO server-side renders itself, and vanished on every path OTTO
		# bails out of (404, search, paged archive, cart, AJAX, throttled bot).
		# resolve() also honours the per-post "Disable OTTO" toggle, so a post OTTO
		# has stood down from leaks no keyword of OTTO's — not the staging value,
		# not the copy the meta_keywords persistence flag saved to its own key.
		# The global SEO priority setting orders the customer and OTTO tiers the
		# same way it orders title and description. A value the flag already
		# copied into _metasync_focus_keyword before the tiers were separated is
		# the customer tier by then and still renders — the toggle drops OTTO's
		# own tiers, not everything OTTO ever wrote.
		$focus_keyword = Metasync_Seo_Precedence::value($post->ID, Metasync_Seo_Precedence::FIELD_FOCUS_KEYWORD);
		if (!empty($focus_keyword)) {
			$list_page_meta['keywords'] = sanitize_text_field($focus_keyword);
		}

		# Canonical: output <link rel="canonical"> only when no third-party SEO plugin
		# handles it, to avoid duplicate canonical tags in the page source.
		if (!$conflict_handler->has_active_seo_plugin()
			&& Metasync_Feature_Flags::is_enabled(Metasync_Feature_Flags::CANONICAL)) {
			$list_page_meta['canonical'] = $this->get_canonical_url($post);
		}

		# $post_text = wp_trim_words(get_the_content(), 30, '');

		# Check if the post has content, then apply WordPress content filters
		# $post_content = !empty($post->post_content) ? apply_filters('the_content', $post->post_content) : '';
		# $post_text = wp_trim_words($post_content, 30, '');

		/**
		 * Extract post content safely for meta descriptions
		 * This solution addresses three critical issues:
		 * 1. Timber compatibility - works without WordPress loop
		 * 2. Plugin conflicts - prevents shortcode execution (e.g., Hostify-booking function redeclaration)
		 * 3. Performance - lightweight content extraction for meta tags
		 */

		$post_text = '';

		# Get content safely without executing shortcodes
		$content = get_the_content(null, false, $post);

		# Validate content exists
		if (!empty($content)) {
			# Clean content for meta description - multi-layer approach for reliability
			$content = strip_shortcodes($content);           # Remove shortcode tags (e.g., [hostify-booking])
			$content = wp_strip_all_tags($content);          # Remove HTML tags
			$content = preg_replace('/\s+/', ' ', $content); # Normalize whitespace
			$post_text = wp_trim_words(trim($content), 30, '');
		}

		$site_info = Metasync::get_option('optimal_settings')['site_info'] ?? [];

		$facebook_page_url = Metasync::get_option('social_meta')['facebook_page_url'] ?? '';
		$facebook_authorship = Metasync::get_option('social_meta')['facebook_authorship'] ?? '';
		$facebook_admin = Metasync::get_option('social_meta')['facebook_admin'] ?? '';

		$twitter_username = Metasync::get_option('social_meta')['twitter_username'] ?? '';

		$image = [];
		$image_mime_type = '';

		// Resolve the Open Graph image from attachment metadata only — no disk
		// reads, no HTTP calls. This path is READ-ONLY: it must never mutate post
		// meta while rendering wp_head. Media-offload plugins (WP Stateless, WP
		// Offload Media / S3) store the actual files in remote object storage, so
		// the local file is legitimately absent. A missing local file is NOT proof
		// of an orphaned attachment and must never trigger deletion of the featured
		// image association.
		if ($post) {
			$image_id = get_post_thumbnail_id($post->ID);
			if ($image_id) {
				$og_image = $this->build_og_image_from_attachment($image_id);
				if ($og_image) {
					$image           = [$og_image['url'], $og_image['width'], $og_image['height']];
					$image_mime_type = $og_image['mime'];
				}
			}
		}

		// Fallback to site default image if post has no featured image.
		if (empty($image) && $site_info && !empty($site_info['social_share_image'])) {
			$og_image = $this->build_og_image_from_attachment($site_info['social_share_image']);
			if ($og_image) {
				$image           = [$og_image['url'], $og_image['width'], $og_image['height']];
				$image_mime_type = $og_image['mime'];
			}
		}


		// When a third-party SEO plugin handles OG/Twitter, omit our description
		// from those tags to avoid duplicates.
		$og_description = ($include_description) ? ($post_text ?? '') : '';

		$ogMetaKeys = [
			'og:locale' => get_locale(),
			'og:type' => 'article',
			'og:title' => $post->post_title . ' - ' . get_bloginfo('name'),
			'og:description' => $og_description,
			// Do not resolve a social URL when its owning feature emits no tags.
			'og:url' => Metasync_Feature_Flags::is_enabled(Metasync_Feature_Flags::SOCIAL_OG)
				? $this->get_canonical_url($post) : '',
			'og:site_name' => get_bloginfo('name'),
			'og:updated_time' => $post->post_modified,
			'og:image' => $image ? $image[0] : '',
			'og:image:width' => $image ? $image[1] : '',
			'og:image:height' => $image ? $image[2] : '',
			'og:image:type' => $image ? $image_mime_type : '',
			'og:image:alt' => $image ? $post->post_title : '',
		];

		$facebookMetaKeys = [
			'article:publisher' => $facebook_page_url && !filter_var($facebook_page_url, FILTER_VALIDATE_URL) ? 'https://' . $facebook_page_url : $facebook_page_url,
			'article:author' => $facebook_authorship && !filter_var($facebook_authorship, FILTER_VALIDATE_URL) ? 'https://' . $facebook_authorship : $facebook_authorship,
			'fb:admins' => $facebook_admin,
		];

		$twitter_card_type = Metasync::get_option('twitter_card_type') ?? [];

		$twitterMetaKeys = [
			'twitter:card' => $twitter_card_type ? $twitter_card_type : 'summary_large_image',
			'twitter:title' => $post->post_title . ' - ' . get_bloginfo('name'),
			'twitter:site' => $twitter_username ? '@' . $twitter_username : '',
			'twitter:creator' => $twitter_username ? '@' . $twitter_username : '',
			'twitter:description' => $og_description,
			'twitter:image' => $image ? $image[0] : '',
		];

		// echo "\t<!-- MetaSync metadata -->\n";

		foreach ($list_page_meta as $item => $value) {
			if ($item == 'canonical') {
				$this->print_metatag($item, $value, 'href', 'rel', 'link');
				continue;
			}
			$this->print_metatag($item, $value);
		}

		if ($getSearchEngineOptions !== null) { // check if searchengine verification options are set
			foreach ($keysSearchEngines as $optionKey => $metaKey) {
				$this->print_metatag($metaKey, $getSearchEngineOptions[$optionKey] ?? '');
			}
		}

		if ($post) {

			// When OTTO is active AND has OG/Twitter data for this post, skip
			// legacy output. For dynamic pixel injection (where specific OTTO OG
			// meta is empty), the buffer-level dedup in
			// Otto_html_class::deduplicate_og_twitter_tags() handles cleanup.
			$otto_has_og = false;
			$otto_has_twitter = false;
			if (class_exists('Metasync_Otto_Config') && Metasync_Otto_Config::is_otto_enabled()) {
				$otto_has_og = !empty(get_post_meta($post->ID, '_metasync_otto_og_title', true))
					|| !empty(get_post_meta($post->ID, '_metasync_otto_og_description', true));
				$otto_has_twitter = !empty(get_post_meta($post->ID, '_metasync_otto_twitter_title', true))
					|| !empty(get_post_meta($post->ID, '_metasync_otto_twitter_description', true));
			}

			// When the canonical emitter (Metasync_OpenGraph::output_opengraph_tags, wp_head
			// priority 5) will emit for this post, suppress these legacy og:*/twitter:* blocks
			// so a MetaSync-only page outputs exactly one OG set and one Twitter set, preferring
			// the persisted/OTTO values that emitter resolves. The Facebook block
			// (article:publisher / article:author / fb:admins) is NOT gated on it — the canonical
			// emitter never outputs those tags, so they never duplicate.
			$og2_will_emit = apply_filters('metasync_opengraph_will_emit', false);

			// When a third-party SEO plugin (Yoast / Rank Math / AIOSEO) is active it owns the
			// social tags — suppress ALL legacy Facebook/OG/Twitter output so MetaSync never
			// duplicates the other plugin's og:*/twitter:*/article:* tags.
			$has_seo_plugin = $conflict_handler->has_active_seo_plugin();

			// The Social Media & Open Graph feature owns every tag emitted below —
			// Facebook, Open Graph and Twitter alike. Switched off, this legacy
			// fallback must stay silent just like the canonical emitter does.
			$social_enabled = Metasync_Feature_Flags::is_enabled(Metasync_Feature_Flags::SOCIAL_OG);
				$social_output_disabled = class_exists('Metasync_OpenGraph') && Metasync_OpenGraph::is_social_output_disabled($post->ID);

			$common_meta_settings = Metasync::get_option('common_meta_settings') ?? [];

			if ($social_enabled && !$social_output_disabled &&!$otto_has_og && !$has_seo_plugin && isset($common_meta_settings['facebook_meta_tags'])) {
				foreach ($facebookMetaKeys as $metaKey => $metaValue) {
					$this->print_metatag($metaKey, $metaValue, 'content', 'property');
				}
			}

			if ($social_enabled && !$social_output_disabled &&!$otto_has_og && !$og2_will_emit && !$has_seo_plugin && isset($common_meta_settings['open_graph_meta_tags'])) {
				foreach ($ogMetaKeys as $metaKey => $metaValue) {
					$this->print_metatag($metaKey, $metaValue, 'content', 'property');
				}
			}
			if ($social_enabled && !$social_output_disabled &&!$otto_has_twitter && !$og2_will_emit && !$has_seo_plugin && isset($common_meta_settings['twitter_meta_tags'])) {
				foreach ($twitterMetaKeys as $metaKey => $metaValue) {
					$this->print_metatag($metaKey, $metaValue, 'content', 'name');
				}
			}
		}
	}

	/**
	 * Build Open Graph image data for an attachment using database metadata only.
	 *
	 * Intentionally avoids `file_exists()`/disk access and any HTTP validation so
	 * it works for media-offload setups (WP Stateless, WP Offload Media / S3) where
	 * the file lives in remote object storage rather than on the local filesystem.
	 * It is strictly read-only and never mutates post or attachment meta.
	 *
	 * The image URL is resolved via `wp_get_attachment_url()`, which offload plugins
	 * filter to the correct remote URL; it falls back to building the URL from the
	 * upload directory and stored metadata when needed.
	 *
	 * @param int|string $attachment_id Attachment ID.
	 * @return array|null ['url' => string, 'width' => int, 'height' => int, 'mime' => string] or null.
	 */
	private function build_og_image_from_attachment($attachment_id)
	{
		$attachment_id = (int) $attachment_id;
		if ($attachment_id <= 0) {
			return null;
		}

		$attachment = get_post($attachment_id);
		if (!$attachment || $attachment->post_type !== 'attachment') {
			return null;
		}

		// Read dimensions from stored metadata — no disk or network access.
		$metadata = wp_get_attachment_metadata($attachment_id);
		$width    = (is_array($metadata) && !empty($metadata['width'])) ? (int) $metadata['width'] : 0;
		$height   = (is_array($metadata) && !empty($metadata['height'])) ? (int) $metadata['height'] : 0;

		// Prefer wp_get_attachment_url() so offload plugins (WP Stateless / S3)
		// return the correct remote URL; fall back to upload dir + metadata file.
		$image_url = wp_get_attachment_url($attachment_id);
		if (!$image_url && is_array($metadata) && !empty($metadata['file'])) {
			$upload_dir = wp_upload_dir();
			if (empty($upload_dir['error'])) {
				$image_url = trailingslashit($upload_dir['baseurl']) . ltrim($metadata['file'], '/');
			}
		}

		if (!$image_url) {
			return null;
		}

		// Determine MIME type from the file extension (safe, no HTTP calls).
		$mime_types = [
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'png'  => 'image/png',
			'gif'  => 'image/gif',
			'webp' => 'image/webp',
			'svg'  => 'image/svg+xml',
		];
		$file_ext        = strtolower(pathinfo(wp_parse_url($image_url, PHP_URL_PATH) ?: $image_url, PATHINFO_EXTENSION));
		$image_mime_type = $mime_types[$file_ext] ?? 'image/jpeg';

		return [
			'url'    => $image_url,
			'width'  => $width,
			'height' => $height,
			'mime'   => $image_mime_type,
		];
	}

	public function add_ld_json()
	{
		$post = get_post(get_the_ID());
		if (empty($post))
			return;

		$site_info = Metasync::get_option('optimal_settings')['site_info'] ?? '';

		$site_logo_id = $site_info['google_logo'] ?? '';
		$custom_logo_id = get_theme_mod('custom_logo');
		$logo_id = $custom_logo_id != '' ? $custom_logo_id : $site_logo_id;

		$site_image_id = $site_info['social_share_image'] ?? '';
		$post_thumbnail_id = get_post_thumbnail_id($post->ID);
		$thumbnail_id = $post_thumbnail_id > 0 ? $post_thumbnail_id : $site_image_id;

		$schema = array(
			'@context' => "http://schema.org",
			'@type' => "Article",
			'headline' => $post->post_title ?? '',
			'image' => wp_get_attachment_image_url($thumbnail_id, 'full'),
			'url' => get_permalink(),
			'datePublished' => $post->post_modified,
			'author' => array(
				'@type' => "Person",
				'name' => get_the_author_meta('display_name', $post->post_author),
				'url' => get_author_posts_url($post->post_author),
			),
			'publisher' => array(
				'@type' => "Organization",
				'name' => get_bloginfo('name') ?? '',
				'url' => get_site_url(),
				'logo' => array(
					'@type' => "ImageObject",
					'url' => wp_get_attachment_image_url($logo_id, 'full'),
				)
			)
		);

		return $schema;
	}

	/**
	 * Output the LocalBusiness / Organization / Person JSON-LD built from the
	 * Local Business settings page (metasync_options['localseo']).
	 *
	 * Hooked to wp_head so the saved Local Business data appears in the
	 * front-end page source as valid schema.org structured data. Emits nothing
	 * on admin screens, feeds, or when the Local Business page is unconfigured.
	 */
	public function output_local_business_schema()
	{
		if (is_admin() || is_feed()) {
			return;
		}

		// The Schema Markup switch covers every JSON-LD block MetaSync owns,
		// site-wide Local SEO markup included — not just the per-post editor box.
		if (Metasync_Feature_Flags::is_disabled(Metasync_Feature_Flags::SCHEMA)) {
			return;
		}

		$schema = $this->build_local_business_schema();
		if (empty($schema)) {
			return;
		}

		$json = metasync_safe_json_ld_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (empty($json)) {
			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-LD document; metasync_safe_json_ld_encode() produces the JSON payload for a <script> context
		echo "\t<script type=\"application/ld+json\">" . $json . "</script>\n";
	}

	/**
	 * Build the LocalBusiness structured-data entity from the saved localseo
	 * option. Returns null when the page has never been configured (no Person/
	 * Organization type selected), so unconfigured sites emit no empty schema.
	 *
	 * @param array|null $options Saved localseo options; when null they are
	 *                            read from metasync_options['localseo'].
	 * @return array|null JSON-LD entity, or null when nothing is configured.
	 */
	public function build_local_business_schema($options = null)
	{
		if ($options === null) {
			$options = Metasync::get_option('localseo');
		}
		if (empty($options) || !is_array($options)) {
			return null;
		}

		$type = $options['local_seo_person_organization'] ?? '';
		if ($type !== 'Organization' && $type !== 'Person') {
			return null;
		}

		$url = !empty($options['local_seo_url']) ? $options['local_seo_url'] : get_home_url();

		$entity = array(
			'@context' => 'https://schema.org',
			'@type'    => '',
			'name'     => '',
			'url'      => $url,
		);

		if (!empty($options['local_seo_email'])) {
			$entity['email'] = $options['local_seo_email'];
		}

		if ($type === 'Person') {
			$entity = $this->local_business_person($entity, $options);
		} else {
			$entity = $this->local_business_organization($entity, $options);
		}

		return $entity;
	}

	/**
	 * Populate an Organization / LocalBusiness entity.
	 *
	 * @param array $entity  Base JSON-LD entity.
	 * @param array $options Saved localseo options.
	 * @return array
	 */
	private function local_business_organization($entity, $options)
	{
		$name = (string) ($options['local_seo_name'] ?? '');
		$entity['name'] = $name !== '' ? $name : (string) get_bloginfo('name');

		// The Business Type field stores a human-readable label (e.g. "Local
		// Business", "Art Gallery"). schema.org @type tokens have no spaces, so
		// collapse them ("Local Business" -> "LocalBusiness") to stay valid.
		// A truthy value can never be the string '0', which is itself falsy, so
		// the truthiness check alone already covers the "0" case.
		$business_type = $options['local_seo_business_type'] ?? '';
		$schema_type = $business_type
			? str_replace(' ', '', $business_type)
			: 'Organization';
		$entity['@type'] = $schema_type;

		if (!empty($options['local_seo_logo'])) {
			$logo_url = $this->resolve_local_seo_logo_url($options['local_seo_logo'], 'full');
			if ($logo_url) {
				$entity['logo'] = $logo_url;
			}
		}

		if (!empty($options['local_seo_price_range'])) {
			$entity['priceRange'] = $options['local_seo_price_range'];
		}

		$this->local_business_add_geo($entity, $options);
		$this->local_business_add_address($entity, $options);
		$this->local_business_add_contact_points($entity, $options);
		$this->local_business_add_hours($entity, $options);

		return $entity;
	}

	/**
	 * Populate a Person entity.
	 *
	 * @param array $entity  Base JSON-LD entity.
	 * @param array $options Saved localseo options.
	 * @return array
	 */
	private function local_business_person($entity, $options)
	{
		$name = (string) ($options['local_seo_name'] ?? '');
		$entity['@type'] = 'Person';
		$entity['name'] = $name !== '' ? $name : (string) get_bloginfo('name');

		if (!empty($options['local_seo_phone'])) {
			$entity['telephone'] = $options['local_seo_phone'];
		}

		if (!empty($options['local_seo_logo'])) {
			$logo_url = $this->resolve_local_seo_logo_url($options['local_seo_logo'], 'full');
			if ($logo_url) {
				$entity['image'] = $logo_url;
			}
		}

		$this->local_business_add_geo($entity, $options);
		$this->local_business_add_address($entity, $options);

		return $entity;
	}

	/**
	 * Resolve the stored Local Business logo to a publishable image URL.
	 *
	 * The setting holds either a media-library attachment ID or a raw URL.
	 * Rows saved by the legacy sanitizer hold the corrupted form of an
	 * ID ("http://45589"), which is neither numeric nor a resolvable URL, and
	 * would otherwise be published verbatim as broken structured data. Repair
	 * that shape first, then resolve the ID or trust the URL as stored.
	 *
	 * @param mixed  $logo Stored logo value.
	 * @param string $size Registered image size to request for an attachment.
	 * @return string|false Resolved image URL, or false when there is none.
	 */
	private function resolve_local_seo_logo_url($logo, $size = 'full')
	{
		$logo = metasync_repair_scheme_prefixed_media_id($logo);

		if (is_numeric($logo)) {
			$url = wp_get_attachment_image_url($logo, $size);
			return $url ? $url : false;
		}

		return $logo ? $logo : false;
	}

	/**
	 * Add a PostalAddress from the saved address sub-array.
	 */
	private function local_business_add_address(&$entity, $options)
	{
		$address = $options['address'] ?? array();
		if (empty($address) || !is_array($address)) {
			return;
		}

		$street   = $address['street'] ?? '';
		$locality = $address['locality'] ?? '';
		$region   = $address['region'] ?? '';
		$postal   = $address['postalcode'] ?? '';
		$country  = $address['country'] ?? '';

		// Skip entirely if every address field is empty.
		if ($street === '' && $locality === '' && $region === '' && $postal === '' && $country === '') {
			return;
		}

		$entity['address'] = array(
			'@type'           => 'PostalAddress',
			'streetAddress'   => $street,
			'addressLocality' => $locality,
			'addressRegion'   => $region,
			'postalCode'      => $postal,
			'addressCountry'  => $country,
		);
	}

	/**
	 * Add GeoCoordinates + hasMap from "lat,lng" saved coordinates.
	 */
	private function local_business_add_geo(&$entity, $options)
	{
		$coords = $options['local_seo_geo_coordinates'] ?? '';
		if (empty($coords)) {
			return;
		}

		// explode() always yields at least one element, so only the second index
		// needs an existence check (a value with no comma has no longitude).
		$geo = array_map('trim', explode(',', $coords));
		if (!isset($geo[1]) || $geo[0] === '' || $geo[1] === '') {
			return;
		}

		$entity['geo'] = array(
			'@type'     => 'GeoCoordinates',
			'latitude'  => $geo[0],
			'longitude' => $geo[1],
		);
		$entity['hasMap'] = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($geo[0] . ',' . $geo[1]);
	}

	/**
	 * Add ContactPoint entries from the parallel phonetype[] / phonenumber[] arrays.
	 */
	private function local_business_add_contact_points(&$entity, $options)
	{
		$types   = $options['phonetype'] ?? '';
		$numbers = $options['phonenumber'] ?? '';
		if (!is_array($types) || !is_array($numbers) || empty($types) || empty($numbers)) {
			return;
		}

		$contacts = array();
		foreach ($types as $i => $contact_type) {
			$number = $numbers[$i] ?? '';
			if ($contact_type === '' || $number === '') {
				continue;
			}
			$contacts[] = array(
				'@type'       => 'ContactPoint',
				'telephone'   => $number,
				'contactType' => $contact_type,
			);
		}

		if (!empty($contacts)) {
			$entity['contactPoint'] = $contacts;
		}
	}

	/**
	 * Add openingHours (text) and openingHoursSpecification (structured) from
	 * the parallel days[] / times[] arrays.
	 *
	 * Both properties are built from the same validated rows in one pass, so
	 * they can never contradict each other. The text form keeps the schema.org
	 * openingHours strings ("Tu 09:00-12:00"): two-letter
	 * day codes and zero-padded HH:MM-HH:MM ranges. Days and times are paired
	 * by row index, so repeated days (e.g. a mid-day break expressed as two
	 * Tuesday rows) are preserved, and a skipped row never shifts later pairs.
	 * Only rows whose time normalizes to a strict 24-hour HH:MM-HH:MM range
	 * (24:00 allowed as a close) are emitted; anything else is skipped so the
	 * JSON-LD stays valid. Stored values run through the shared normalizer
	 * first, so legacy unambiguous rows still emit without a re-save. The admin
	 * flags rows that survive normalization unparseable (inline on the Opening
	 * Hours field and as a save-time warning), and the settings sanitizer
	 * normalizes common formats (9am-5pm, 09.00-17.00) on save. Keep the strict
	 * pattern identical to Metasync_Settings_Registration::OPENING_HOURS_PATTERN.
	 * The legacy 'Tuseday' value stored by older versions is mapped to 'Tu'.
	 *
	 * The structured form (dayOfWeek + opens/closes) is the one Google
	 * documents for LocalBusiness rich results; it is emitted one specification
	 * per row, so a split shift becomes two specifications on the same day and
	 * a "24:00" close uses Google's 23:59 end-of-day pattern in both forms.
	 *
	 * @param array $entity  JSON-LD entity (by reference).
	 * @param array $options Saved localseo options.
	 */
	private function local_business_add_hours(&$entity, $options)
	{
		$days  = $options['days'] ?? '';
		$times = $options['times'] ?? '';
		if (!is_array($days) || !is_array($times) || empty($days) || empty($times)) {
			return;
		}

		$day_map = array(
			'monday'    => 'Mo',
			'tuesday'   => 'Tu',
			'tuseday'   => 'Tu', // Legacy typo stored by older versions.
			'wednesday' => 'We',
			'thursday'  => 'Th',
			'friday'    => 'Fr',
			'saturday'  => 'Sa',
			'sunday'    => 'Su',
			'mo'        => 'Mo',
			'tu'        => 'Tu',
			'we'        => 'We',
			'th'        => 'Th',
			'fr'        => 'Fr',
			'sa'        => 'Sa',
			'su'        => 'Su',
		);

		// Full schema.org day names for the structured form, keyed by the same
		// two-letter code $day_map produces, so both properties are derived
		// from one validated row and can never disagree.
		$day_names = array(
			'Mo' => 'Monday',
			'Tu' => 'Tuesday',
			'We' => 'Wednesday',
			'Th' => 'Thursday',
			'Fr' => 'Friday',
			'Sa' => 'Saturday',
			'Su' => 'Sunday',
		);

		$hours = array();
		$specs = array();
		foreach ($days as $i => $day) {
			$time = $times[$i] ?? '';
			if (!is_string($day) || !is_string($time) || $day === '' || $time === '') {
				continue;
			}
			// Values saved before the format rules existed (or written by other
			// tools) are normalized here too, so an unambiguous legacy row still
			// emits instead of silently disappearing until the next settings
			// save rewrites it.
			if (class_exists('Metasync_Settings_Registration')) {
				$normalized = Metasync_Settings_Registration::normalize_opening_hours($time);
				if ($normalized !== '') {
					$time = $normalized;
				}
			}
			if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d-(?:(?:[01]\d|2[0-3]):[0-5]\d|24:00)$/D', $time)) {
				continue;
			}

			$day_key = strtolower(trim($day));
			if (!isset($day_map[$day_key])) {
				continue;
			}

			if (!preg_match('/^\s*(\d{1,2}):([0-5]\d)\s*-\s*(\d{1,2}):([0-5]\d)\s*$/', $time, $m)) {
				continue;
			}
			$open_h  = (int) $m[1];
			$close_h = (int) $m[3];
			$open_m  = (int) $m[2];
			$close_m = (int) $m[4];
			// Hour 24 is only valid as a "24:00" close (end of day); anything
			// else with hour 24 is not a real time. Google's documented
			// patterns use 23:59 for all-day openings, so a 24:00 close is
			// emitted as 23:59 rather than "24:00".
			if ($open_h > 24 || $close_h > 24) {
				continue;
			}
			if ($open_h === 24) {
				continue;
			}
			if ($close_h === 24 && $close_m > 0) {
				continue;
			}
			if ($close_h === 24) {
				$close_h = 23;
				$close_m = 59;
			}

			$hours[] = sprintf('%s %02d:%02d-%02d:%02d', $day_map[$day_key], $open_h, $open_m, $close_h, $close_m);
			$specs[] = array(
				'@type'     => 'OpeningHoursSpecification',
				'dayOfWeek' => $day_names[$day_map[$day_key]],
				'opens'     => sprintf('%02d:%02d', $open_h, $open_m),
				'closes'    => sprintf('%02d:%02d', $close_h, $close_m),
			);
		}

		if (!empty($hours)) {
			$entity['openingHours'] = $hours;
		}
		if (!empty($specs)) {
			$entity['openingHoursSpecification'] = $specs;
		}
	}

	/*
	* This will hide the title on single posts and pages
	* if they were created with the "metasync" system.
	* Passes default values for $title and $id to avoid errors.
	*/

	/**
	 * Drop serving/appearance directives when the page is set to noindex.
	 *
	 * max-snippet, max-image-preview, max-video-preview, nosnippet, noarchive
	 * and noimageindex only affect how an indexed page is displayed, so they
	 * are meaningless once the page is excluded from the index. When noindex is
	 * present we keep only the indexing/crawling directives (noindex, nofollow)
	 * so the emitted tag stays clean, e.g. "noindex, nofollow" rather than
	 * "noindex, nofollow, noarchive, nosnippet, max-snippet:100, ...".
	 *
	 * @param  string[] $directives
	 * @return string[]
	 */
	private static function strip_serving_directives_if_noindex($directives) {
		$has_noindex = false;
		foreach ($directives as $d) {
			if (strcasecmp((string) $d, 'noindex') === 0) {
				$has_noindex = true;
				break;
			}
		}
		if (!$has_noindex) {
			return $directives;
		}
		return array_values(array_filter($directives, function ($d) {
			$d = strtolower((string) $d);
			return $d === 'noindex' || $d === 'nofollow';
		}));
	}

	/**
	 * Resolve the robots meta value, honouring the two robots feature switches.
	 *
	 * Common and advanced directives share one `<meta name="robots">` tag, and
	 * they can arrive together from any single storage format — a REST
	 * `meta_robots` string may hold "noindex, max-snippet:50". So rather than
	 * gate each storage branch, the full value is resolved first and then the
	 * directives belonging to a disabled half are dropped. That way every
	 * storage path is covered, including the ones that return early.
	 *
	 * @param  array $all_meta Result of get_post_meta($id) (all meta as arrays).
	 * @return string Robots directive string, or empty.
	 */
	private function resolve_robots_value($all_meta) {
		// Neither half is enabled: contribute nothing at all, so core's own
		// robots tag survives untouched.
		if (Metasync_Feature_Flags::robots_fully_disabled()) {
			return '';
		}

		return self::filter_robots_by_enabled_features(
			self::resolve_robots_value_raw($all_meta),
			$all_meta
		);
	}

	/**
	 * Whether MetaSync holds a per-post robots value — the single "is the
	 * tag ours to claim" decision shared by the emit gate and the
	 * third-party suppression filters.
	 *
	 * Defined as "the emitter would render a non-empty value from this
	 * post's OWN storage", so it can never drift from what the page actually
	 * shows for a post-specific choice: every storage format the resolver
	 * reads counts (meta_robots, metasync_common_robots,
	 * metasync_advance_robots, _metasync_robots_index, _metasync_robots_advanced),
	 * and the feature switches are honoured the same way emission honours
	 * them. Site-wide defaults deliberately do NOT count — the emitter ships
	 * max-image-preview:large everywhere, but that is configuration, not a
	 * per-post value, and letting it claim the tag would suppress every
	 * third-party robots tag on the site. A post whose only stored value is
	 * an implicit "index" holds no value either — the dedicated sidebar key
	 * and the meta-box checkbox contribute nothing for it, and suppressing
	 * the third party's tag while emitting nothing would leave the page with
	 * no robots tag at all. An explicit `meta_robots` string ("index" PUT via
	 * the REST API) is different: the emitter renders the stored string
	 * verbatim, so that string counts as a value here and claims the tag.
	 *
	 * @param  array $all_meta Result of get_post_meta($id) (all meta as arrays).
	 * @return bool
	 */
	public static function holds_robots_value(array $all_meta) {
		if (Metasync_Feature_Flags::robots_fully_disabled()) {
			return false;
		}

		return self::filter_robots_by_enabled_features(
			self::resolve_robots_value_raw($all_meta, false),
			$all_meta
		) !== '';
	}

	/**
	 * Read a post's robot storage in the shape resolve_robots_value_raw()
	 * expects, one key at a time.
	 *
	 * Reading the five robot keys individually instead of via a full
	 * get_post_meta($id)/get_post_custom() dump keeps this usable from
	 * hook contexts where those whole-post helpers are not stubbed — the
	 * delete bridge being the notable one. WordPress memoises meta reads,
	 * so the per-key calls cost nothing beyond the first.
	 *
	 * @param  int $post_id Post ID.
	 * @return array<string, array<int, mixed>> Meta map in get_post_meta($id) shape.
	 */
	public static function robots_meta_snapshot($post_id) {
		$meta = [];
		foreach ([
			'meta_robots',
			'metasync_common_robots',
			'metasync_advance_robots',
			'_metasync_robots_index',
			'_metasync_robots_advanced',
		] as $key) {
			$value = get_post_meta($post_id, $key, true);
			if ($value !== '' && $value !== null) {
				$meta[$key] = [$value];
			}
		}

		return $meta;
	}

	/**
	 * True when MetaSync's own robots resolution for a post includes noindex.
	 *
	 * Shared with the language-alternates emitter: Google discards a hreflang
	 * cluster whose member page is noindex, so annotating such a page only
	 * invites "alternate page with improper canonical/noindex" noise. Only
	 * MetaSync's own directives count — when the robots features are switched
	 * off, or the noindex comes from another plugin, the cluster is not
	 * MetaSync's to withhold.
	 *
	 * @param  int $post_id Post ID.
	 * @return bool
	 */
	public function is_noindex($post_id) {
		$value = $this->resolve_robots_value(get_post_meta($post_id));

		foreach (explode(',', (string) $value) as $directive) {
			if (strcasecmp(trim($directive), 'noindex') === 0) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Drops directives owned by a disabled robots feature.
	 *
	 * The three max-* directives are the "advanced" half; everything else
	 * (noindex, nofollow, noarchive, nosnippet, noimageindex) is "common".
	 *
	 * The raw resolver already dropped serving directives when the post carries
	 * noindex. If the common half is then switched off that noindex disappears
	 * too, so the strip no longer has anything to justify it — the advanced
	 * directives it removed belong to a half the user left enabled. They are
	 * therefore re-derived from the raw meta once the surviving directives are
	 * known.
	 *
	 * @param  string $value    Fully resolved robots string.
	 * @param  array  $all_meta Raw meta, used to recover stripped directives.
	 * @return string Filtered robots string, or empty when nothing survives.
	 */
	private static function filter_robots_by_enabled_features($value, $all_meta = []) {
		$value = (string) $value;
		if ($value === '') {
			return '';
		}

		$common_enabled   = Metasync_Feature_Flags::is_enabled(Metasync_Feature_Flags::COMMON_ROBOTS);
		$advanced_enabled = Metasync_Feature_Flags::is_enabled(Metasync_Feature_Flags::ADVANCE_ROBOTS);
		if ($common_enabled && $advanced_enabled) {
			return $value;
		}

		$kept = [];
		foreach (explode(',', $value) as $directive) {
			$directive = trim($directive);
			if ($directive === '') {
				continue;
			}
			$is_advanced = stripos($directive, 'max-snippet') === 0
				|| stripos($directive, 'max-image-preview') === 0
				|| stripos($directive, 'max-video-preview') === 0;

			if ($is_advanced ? $advanced_enabled : $common_enabled) {
				$kept[] = $directive;
			}
		}

		// Advanced still on, but the noindex that suppressed its serving
		// directives has just been filtered out with the common half. Re-resolve
		// them from the raw meta, since nothing on the page justifies the strip
		// any more. Reaching here with an empty $kept means the common half is
		// off (both-enabled returned early above), so this is exactly the
		// stripped case and not a genuinely empty robots value.
		if ($advanced_enabled && empty($kept) && !empty($all_meta)) {
			foreach (explode(',', self::resolve_advanced_directives($all_meta)) as $directive) {
				$directive = trim($directive);
				if ($directive !== '') {
					$kept[] = $directive;
				}
			}
		}

		return !empty($kept) ? implode(', ', array_unique($kept)) : '';
	}

	/**
	 * Resolves only the advanced (max-*) directives, ignoring noindex.
	 *
	 * Mirrors the advanced branches of resolve_robots_value_raw() without its
	 * serving-directive strip, so a post whose noindex belongs to a disabled
	 * feature keeps the max-* directives the user still has switched on.
	 *
	 * @param  array $all_meta Result of get_post_meta($id) (all meta as arrays).
	 * @return string Comma-separated advanced directives, or empty.
	 */
	private static function resolve_advanced_directives($all_meta) {
		$directives = [];

		$advanced_raw = $all_meta['_metasync_robots_advanced'][0] ?? '';
		if (!empty($advanced_raw)) {
			$advanced = json_decode($advanced_raw, true);
			if (is_array($advanced) && !empty($advanced)) {
				if (isset($advanced['max_snippet'])) {
					$directives[] = 'max-snippet:' . (int) $advanced['max_snippet'];
				}
				if (isset($advanced['max_image_preview'])) {
					$directives[] = 'max-image-preview:' . esc_attr($advanced['max_image_preview']);
				}
				if (isset($advanced['max_video_preview'])) {
					$directives[] = 'max-video-preview:' . (int) $advanced['max_video_preview'];
				}
				if (!empty($directives)) {
					return implode(', ', $directives);
				}
			}
		}

		$adv_raw = $all_meta['metasync_advance_robots'][0] ?? '';
		if (!empty($adv_raw)) {
			$adv = maybe_unserialize($adv_raw);
			if (is_array($adv)) {
				if (!empty($adv['max-snippet']['enable'])) {
					$length = isset($adv['max-snippet']['length']) ? (int) $adv['max-snippet']['length'] : -1;
					$directives[] = 'max-snippet:' . $length;
				}
				if (!empty($adv['max-video-preview']['enable'])) {
					$length = isset($adv['max-video-preview']['length']) ? (int) $adv['max-video-preview']['length'] : -1;
					$directives[] = 'max-video-preview:' . $length;
				}
				if (!empty($adv['max-image-preview']['enable'])) {
					$length = isset($adv['max-image-preview']['length']) ? sanitize_text_field($adv['max-image-preview']['length']) : 'large';
					$directives[] = 'max-image-preview:' . $length;
				}
			}
		}

		return !empty($directives) ? implode(', ', $directives) : '';
	}

	/**
	 * Resolve the robots meta value from all storage formats.
	 *
	 * Priority order:
	 *   1. _metasync_robots_advanced (JSON)
	 *   2. meta_robots (string, e.g. "noindex, nofollow") — set via REST API
	 *   3. metasync_common_robots (array) + metasync_advance_robots (array) — admin checkboxes
	 *   4. Global defaults from metasync_options['advance_robots_meta']
	 *
	 * The noindex directive is sourced from _metasync_robots_index (separate key)
	 * and merged into the final string regardless of which storage format is used.
	 *
	 * @param  array $all_meta Result of get_post_meta($id) (all meta as arrays).
	 * @param  bool  $include_global_defaults When false, only per-post storage
	 *                counts: the site-wide advance-robots defaults and the
	 *                AC-1 max-image-preview:large fallback are skipped, so an
	 *                empty answer genuinely means "this post holds no robots
	 *                value". The suppression decision and the sync collector
	 *                rely on that distinction — a global default is not a
	 *                per-post choice and must neither suppress a third
	 *                party's tag nor be written into its storage.
	 * @return string Robots directive string (e.g. "nofollow, noarchive, max-snippet:-1") or empty.
	 */
	public static function resolve_robots_value_raw($all_meta, $include_global_defaults = true) {
		$directives = [];

		// Merge noindex from _metasync_robots_index (separate key, not part of advanced JSON)
		$robots_index = $all_meta['_metasync_robots_index'][0] ?? '';
		if ($robots_index === 'noindex') {
			$directives[] = 'noindex';
		}

		// Also honor noindex from the classic Common Robots meta box, which stores
		// it in metasync_common_robots. Without seeding it here, a noindex set via
		// that meta box is lost whenever the advanced-JSON path below short-circuits.
		if (!in_array('noindex', $directives, true)) {
			$common_index_raw = $all_meta['metasync_common_robots'][0] ?? '';
			if (!empty($common_index_raw)) {
				$common_index = maybe_unserialize($common_index_raw);
				if (is_array($common_index) && !empty($common_index['noindex'])) {
					$directives[] = 'noindex';
				}
			}
		}

		// 1. Check _metasync_robots_advanced (JSON)
		$advanced_raw = $all_meta['_metasync_robots_advanced'][0] ?? '';
		if (!empty($advanced_raw)) {
			$advanced = json_decode($advanced_raw, true);
			if (is_array($advanced) && !empty($advanced)) {
				// Boolean directives
				foreach (['nofollow', 'noarchive', 'nosnippet', 'noimageindex'] as $dir) {
					if (!empty($advanced[$dir])) {
						$directives[] = $dir;
					}
				}
				// max-* directives
				if (isset($advanced['max_snippet'])) {
					$directives[] = 'max-snippet:' . (int) $advanced['max_snippet'];
				}
				if (isset($advanced['max_image_preview'])) {
					$directives[] = 'max-image-preview:' . esc_attr($advanced['max_image_preview']);
				}
				if (isset($advanced['max_video_preview'])) {
					$directives[] = 'max-video-preview:' . (int) $advanced['max_video_preview'];
				}
				$directives = self::strip_serving_directives_if_noindex($directives);
				return !empty($directives) ? implode(', ', $directives) : '';
			}
		}

		// 2. Check meta_robots (REST API / direct string)
		$meta_robots = $all_meta['meta_robots'][0] ?? '';
		if (!empty($meta_robots)) {
			// Prepend noindex from _metasync_robots_index if not already in the string
			if (!empty($directives) && stripos($meta_robots, 'noindex') === false) {
				return implode(', ', $directives) . ', ' . $meta_robots;
			}
			return $meta_robots;
		}

		// 3. Check metasync_common_robots (admin checkbox array)
		$raw = $all_meta['metasync_common_robots'][0] ?? '';
		if (!empty($raw)) {
			$common = maybe_unserialize($raw);
			if (is_array($common) && !empty($common)) {
				$common_directives = array_values(array_filter($common, function ($v) {
					return !empty($v);
				}));
				// 'index' is the implicit default and must never be emitted as a
				// directive. Dropping it here also de-conflicts legacy posts saved
				// with both Index and No Index checked, so noindex always wins.
				$common_directives = array_values(array_filter($common_directives, function ($v) {
					return strcasecmp((string) $v, 'index') !== 0;
				}));
				$directives = array_merge($directives, $common_directives);
			}
		}

		// Also check metasync_advance_robots (admin per-post advanced checkboxes)
		// Structure: ['max-snippet' => ['enable' => '1', 'length' => 100], ...]
		$adv_raw = $all_meta['metasync_advance_robots'][0] ?? '';
		if (!empty($adv_raw)) {
			$adv = maybe_unserialize($adv_raw);
			if (is_array($adv)) {
				if (!empty($adv['max-snippet']['enable'])) {
					$length = isset($adv['max-snippet']['length']) ? (int) $adv['max-snippet']['length'] : -1;
					$directives[] = 'max-snippet:' . $length;
				}
				if (!empty($adv['max-video-preview']['enable'])) {
					$length = isset($adv['max-video-preview']['length']) ? (int) $adv['max-video-preview']['length'] : -1;
					$directives[] = 'max-video-preview:' . $length;
				}
				if (!empty($adv['max-image-preview']['enable'])) {
					$length = isset($adv['max-image-preview']['length']) ? sanitize_text_field($adv['max-image-preview']['length']) : 'large';
					$directives[] = 'max-image-preview:' . $length;
				}
			}
		}

		if (!empty($directives)) {
			$directives = self::strip_serving_directives_if_noindex($directives);
			return implode(', ', array_unique($directives));
		}

		// Everything below is site-wide configuration, not a per-post choice.
		// Callers asking "does this post hold a robots value?" stop here: an
		// empty per-post answer must stay empty even though the emitter would
		// still ship the global defaults.
		if (!$include_global_defaults) {
			return '';
		}

		// 4. Global defaults from metasync_options['advance_robots_meta']
		$global_options = Metasync::get_option('advance_robots_meta');
		if (empty($global_options)) {
			$global_options = Metasync::get_option('advance_robots_mata');
		}
		if (is_array($global_options)) {
			if (!empty($global_options['max-snippet']['enable'])) {
				$length = isset($global_options['max-snippet']['length']) ? (int) $global_options['max-snippet']['length'] : -1;
				$directives[] = 'max-snippet:' . $length;
			}
			if (!empty($global_options['max-video-preview']['enable'])) {
				$length = isset($global_options['max-video-preview']['length']) ? (int) $global_options['max-video-preview']['length'] : -1;
				$directives[] = 'max-video-preview:' . $length;
			}
			if (!empty($global_options['max-image-preview']['enable'])) {
				$length = isset($global_options['max-image-preview']['length']) ? sanitize_text_field($global_options['max-image-preview']['length']) : 'large';
				$directives[] = 'max-image-preview:' . $length;
			}
		}

		// AC-1: max-image-preview:large outputs by default even with no configuration.
		// If no per-post or global setting included max-image-preview, apply the default.
		$has_max_image = false;
		foreach ($directives as $d) {
			if (strpos($d, 'max-image-preview') !== false) {
				$has_max_image = true;
				break;
			}
		}
		if (!$has_max_image) {
			$directives[] = 'max-image-preview:large';
		}

		return !empty($directives) ? implode(', ', array_unique($directives)) : '';
	}

	/**
	 * Get the correct canonical URL for archive pages.
	 *
	 * Handles: Posts page (is_home), category, tag, custom taxonomy,
	 * author, year/month/day date archives.
	 *
	 * @return string Archive URL or empty string if not determinable.
	 */
	private function get_archive_canonical_url() {
		if (is_home()) {
			$blog_page_id = (int) get_option('page_for_posts');
			// page_for_posts is only meaningful when the front page is a static
			// page. With a latest-posts homepage a stale page_for_posts row must
			// not steal the homepage canonical, so gate the posts-page branch on
			// show_on_front the same way WordPress core does.
			if ($blog_page_id > 0 && get_option('show_on_front') === 'page') {
				// Honour a manual MetaSync canonical override on the Posts page
				// (validated — corrupted legacy rows are ignored,).
				$override = Metasync_Canonical_Sanitizer::sanitize(
					get_post_meta($blog_page_id, '_metasync_canonical_url', true)
				);
				if ($override === '') {
					$override = Metasync_Canonical_Sanitizer::sanitize(
						get_post_meta($blog_page_id, 'meta_canonical', true)
					);
				}
				if ($override !== '') {
					return esc_url($override);
				}
				return $this->append_archive_page($this->maybe_build_headless_url(get_permalink($blog_page_id), 'page'));
			}
			if ($this->headless_is_active()) {
				return $this->get_headless_home_url();
			}
			return $this->append_archive_page(home_url('/'));
		}

		if (is_category() || is_tag() || is_tax()) {
			$term = get_queried_object();
			if ($term instanceof WP_Term) {
				$override = Metasync_Canonical_Sanitizer::sanitize(
					get_term_meta($term->term_id, '_metasync_canonical_url', true)
				);
				if ($override === '') {
					$override = Metasync_Canonical_Sanitizer::sanitize(
						get_term_meta($term->term_id, 'meta_canonical', true)
					);
				}
				if ($override !== '') {
					return esc_url($override);
				}

				$link = get_term_link($term);
				return is_wp_error($link) ? '' : $this->append_archive_page($this->maybe_build_headless_url($link));
			}
			return '';
		}

		if (is_author()) {
			return $this->append_archive_page($this->maybe_build_headless_url(get_author_posts_url(get_queried_object_id())));
		}

		if (is_day()) {
			return $this->append_archive_page($this->maybe_build_headless_url(get_day_link(get_query_var('year'), get_query_var('monthnum'), get_query_var('day'))));
		}

		if (is_month()) {
			return $this->append_archive_page($this->maybe_build_headless_url(get_month_link(get_query_var('year'), get_query_var('monthnum'))));
		}

		if (is_year()) {
			return $this->append_archive_page($this->maybe_build_headless_url(get_year_link(get_query_var('year'))));
		}

		return '';
	}

	/**
	 * Append the current archive page number to a resolved archive URL so
	 * paginated archive pages (blog home, taxonomy, author, date) self-
	 * canonicalise instead of every page declaring page 1.
	 *
	 * Mirrors core's pagination URL shapes: a /{pagination_base}/N/ segment
	 * under pretty permalinks, ?paged=N without them. Manual canonical
	 * overrides never reach this helper (they return earlier in the callers),
	 * so a pinned URL stays verbatim. Headless-rehosted URLs are left alone:
	 * the headless surface owns its own pagination story, and appending a WP
	 * segment to a rehosted URL could name a page the frontend never serves.
	 *
	 * @param string $url Resolved archive URL (may be empty).
	 * @return string
	 */
	private function append_archive_page($url) {
		# Guarded like the paged-singular block below: a harness without core's
		# query functions keeps the page-1 behaviour instead of fataling.
		if (!function_exists('get_query_var')) {
			return $url;
		}

		$paged = (int) get_query_var('paged');
		if ($paged < 2 || $url === '') {
			return $url;
		}

		if ($this->headless_is_active()) {
			return $url;
		}

		global $wp_rewrite;
		if (is_object($wp_rewrite) && method_exists($wp_rewrite, 'using_permalinks') && $wp_rewrite->using_permalinks()) {
			$base = (is_string($wp_rewrite->pagination_base) && $wp_rewrite->pagination_base !== '')
				? $wp_rewrite->pagination_base
				: 'page';

			# Append to the PATH and pass core's 'paged' slash type: a query
			# string already on the archive URL (a language filter from a
			# multilingual plugin, say) must end up after the page segment,
			# not inside it, and no-trailing-slash permalink structures must
			# get core's unslashed paged form instead of naming a URL that
			# redirect_canonical would immediately 301.
			$query_pos = strpos($url, '?');
			$query = $query_pos === false ? '' : substr($url, $query_pos);
			$path_url = $query === '' ? $url : substr($url, 0, $query_pos);

			return user_trailingslashit(trailingslashit($path_url) . $base . '/' . $paged, 'paged') . $query;
		}

		return add_query_arg('paged', (string) $paged, $url);
	}

	/**
	 * Build the public homepage URL for the active headless path.
	 *
	 * Kept as a small seam so the archive caller's fail-closed behaviour can be
	 * verified independently of the builder's current homepage invariants.
	 *
	 * @return string Public homepage URL, or an empty string on builder failure.
	 */
	protected function get_headless_home_url() {
		return Metasync_Headless_Url_Builder::home();
	}

	/**
	 * Get the canonical URL for a post
	 *
	 * Resolves through Metasync_Seo_Precedence::FIELD_CANONICAL — the persisted
	 * or imported value (_metasync_canonical_url), then the Canonical meta box
	 * value the customer typed, then OTTO's volatile staging key
	 * (_metasync_otto_canonical, written on every active sync) — so a
	 * deliberate OTTO canonical renders even on the paths OTTO itself bails out
	 * of, instead of silently degrading to the permalink. The staging tier sits
	 * below both manual keys because OTTO's SSR injection stands down when
	 * either of them is set; any other order would render a different canonical
	 * than SSR does. The chain also honours the per-post "Disable OTTO" toggle:
	 * with OTTO stood down the staging tier is dropped.
	 *
	 * Every value is validated so legacy rows corrupted to the literal "Array"
	 * (or stored as arrays) are never emitted. The permalink fallback below the
	 * chain preserves the pre-existing behaviour when nothing is stored.
	 */
	private function get_canonical_url($post) {
		# Resolve the precedence chain first. include_otto defaults to the
		# per-post "Disable OTTO" toggle inside resolve(), so a stood-down
		# suggestion is never served. A partial install without the resolver
		# degrades to the direct reads of the two manual keys it replaced.
		$metasync_canonical = '';
		if (class_exists('Metasync_Seo_Precedence')) {
			$metasync_canonical = Metasync_Canonical_Sanitizer::sanitize(
				Metasync_Seo_Precedence::value(
					$post->ID,
					Metasync_Seo_Precedence::FIELD_CANONICAL
				)
			);
		} else {
			$metasync_canonical = Metasync_Canonical_Sanitizer::sanitize(
				get_post_meta($post->ID, '_metasync_canonical_url', true)
			);
			if ($metasync_canonical === '') {
				$metasync_canonical = Metasync_Canonical_Sanitizer::sanitize(
					get_post_meta($post->ID, 'meta_canonical', true)
				);
			}
		}

		if ($metasync_canonical !== '') {
			return esc_url($metasync_canonical);
		}

		# Paged singular views (a post split with <!--nextpage-->, or comment
		# pages) must self-canonicalise the way core does. MetaSync removes
		# core's rel_canonical on singular pages, so without this the permalink
		# emitted below would declare page 1 on every page of the post — a
		# regression against core's own wp_get_canonical_url(). A manual
		# override (returned above) still wins verbatim. The function_exists
		# guards keep a test harness without core loaded on the old behaviour
		# instead of fataling.
		if (function_exists('get_query_var') && function_exists('wp_get_canonical_url')) {
			$page = (int) get_query_var('page', 1);
			$cpage = (int) get_query_var('cpage', 1);
			if ($page > 1 || $cpage > 1) {
				$core_canonical = wp_get_canonical_url($post);
				if (is_string($core_canonical) && $core_canonical !== '') {
					# Rehost like the permalink fallback below does: on a
					# headless site a builder failure returns an empty string,
					# so the WordPress backend host can never leak into public
					# metadata and canonical/og:url stay on one host per page.
					return esc_url($this->maybe_build_headless_url($core_canonical, $post->post_type));
				}
			}
		}

		# Try to get the permalink using WordPress function
		$permalink = get_permalink($post->ID);

		# If permalink is not available or is the default query URL, try alternative methods
		if (!$permalink || strpos($permalink, '?p=') !== false || strpos($permalink, '?page_id=') !== false) {
			# Force WordPress to generate the proper permalink by temporarily setting post status
			$original_status = $post->post_status;
			if ($post->post_status === 'auto-draft') {
				$post->post_status = 'publish';
			}

			# Try get_permalink again with the updated status
			$permalink = get_permalink($post->ID);

			# Restore original status
			$post->post_status = $original_status;
		}

		# If still not working, use WordPress core functions to build proper permalink
		if (!$permalink || strpos($permalink, '?p=') !== false || strpos($permalink, '?page_id=') !== false) {
			# Use WordPress core function that respects permalink structure
			# This properly handles custom structures, hierarchies, and post types
			# Load admin function if not already available, Without this it is causing error on post the preview page
			if (!function_exists('get_sample_permalink')) {
				require_once ABSPATH . 'wp-admin/includes/post.php';
			}
			$permalink = get_sample_permalink($post->ID);

			if (is_array($permalink)) {
				# get_sample_permalink returns array with template and slug
				# Replace %postname% or %pagename% with actual slug
				$permalink = str_replace(
					array('%pagename%', '%postname%'),
					$post->post_name,
					$permalink[0]
				);
			}

			# Final fallback: if still problematic, construct URL respecting post type structure
			if (!$permalink || strpos($permalink, '?p=') !== false || strpos($permalink, '?page_id=') !== false) {
				if (!empty($post->post_name)) {
					# For pages, check if there's a parent hierarchy
					if ($post->post_type === 'page' && $post->post_parent) {
						# Get parent page path for proper hierarchy
						$parent = get_post($post->post_parent);
						$parent_path = '';

						# Build full path including all parent pages
						while ($parent) {
							$parent_path = $parent->post_name . '/' . $parent_path;
							$parent = $parent->post_parent ? get_post($parent->post_parent) : null;
						}

						$permalink = home_url('/' . $parent_path . $post->post_name . '/');
					} else {
						# For posts and pages without parents, use post type archive base
						$post_type_obj = get_post_type_object($post->post_type);
						$slug = $post_type_obj->rewrite['slug'] ?? '';

						if ($slug && $post->post_type !== 'page') {
							$permalink = home_url('/' . $slug . '/' . $post->post_name . '/');
						} else {
							$permalink = home_url('/' . $post->post_name . '/');
						}
					}
				} else {
					# Fallback to post ID format if no slug available
					$permalink = home_url('/?p=' . $post->ID);
				}
			}
		}

		return $this->maybe_build_headless_url($permalink, $post->post_type);
	}

	/**
	 * Rehost a derived WordPress URL when headless mode is active.
	 *
	 * Explicit canonical overrides bypass this helper, so they remain authoritative.
	 * While active, a builder failure returns an empty string so the WordPress URL
	 * cannot leak into public metadata.
	 *
	 * @param mixed  $url       Derived URL from WordPress.
	 * @param string $post_type Post type for an optional frontend path prefix.
	 * @return mixed Original URL when inactive; public URL or empty string when active.
	 */
	/**
	 * Is headless mode active?
	 *
	 * Delegates to metasync_headless_is_active() (includes/metasync-helpers.php),
	 * which treats a class that the Composer classmap cannot resolve mid-upgrade
	 * as "not headless" instead of fataling. function_exists() because this class
	 * is also loaded directly — by tests and by early bootstrap paths — where the
	 * helpers file may not have been required yet.
	 *
	 * @return bool
	 */
	private function headless_is_active() {
		if (function_exists('metasync_headless_is_active')) {
			return metasync_headless_is_active();
		}

		return class_exists('Metasync_Headless_Config') && Metasync_Headless_Config::is_active();
	}

	private function maybe_build_headless_url($url, $post_type = '') {
		if (!$this->headless_is_active()) {
			return $url;
		}

		return Metasync_Headless_Url_Builder::from_wp_url($url, $post_type);
	}

	/**
	 * Set up indexation controls for archive pages
	 *
	 * Called via template_redirect hook to set up early before any output.
	 * This ensures we can capture and clean robots tags from other plugins.
	 *
	 * Logic:
	 * 1. If user wants to add noindex - always do it (override other plugins)
	 * 2. If user wants to allow indexing - only remove other plugins' tags if override setting is enabled
	 *
	 * @since 1.0.0
	 */
	public function inject_archive_seo_controls() {
		// Check if we're on a managed archive type
		if (!$this->is_managed_archive()) {
			return;
		}

		// Get settings
		$seo_controls = Metasync::get_option('seo_controls', array());
		$should_noindex = $this->should_noindex_archive();
		$override_enabled = ($seo_controls['override_robots_tags'] ?? 'false') === 'true' || ($seo_controls['override_robots_tags'] ?? false) === true;

		// Run buffer if either:
		// 1. User wants to add noindex (always override other plugins), OR
		// 2. User wants to allow indexing AND override setting is enabled
		if ($should_noindex || $override_enabled) {
			// Override WordPress core robots tag
			add_filter('wp_robots', array($this, 'override_wp_robots'), 999);

			// Start buffering to remove other plugins' robots tags
			add_action('wp_head', array($this, 'start_robots_buffer'), 0);
			add_action('wp_head', array($this, 'end_robots_buffer'), PHP_INT_MAX);
		}
		// Otherwise: User wants to allow indexing AND override is disabled - don't interfere
	}

	/**
	 * Check if current page is a managed archive type
	 *
	 * Returns true if we're on any archive type that has indexation controls,
	 * regardless of whether noindex is enabled or not.
	 *
	 * @since 1.0.0
	 * @return bool True if on a managed archive type, false otherwise
	 */
	private function is_managed_archive() {
		return is_date() || is_tag() || is_author() || is_category() || is_tax('post_format');
	}

	/**
	 * Check if current archive is empty (has no posts)
	 *
	 * Applies to category, tag, author, and post format archives.
	 * Date archives are excluded as they're typically either indexed
	 * or not entirely (less meaningful to check for empty state).
	 *
	 * @since 1.0.0
	 * @return bool True if archive is empty (0 posts)
	 */
	private function is_empty_archive() {
		global $wp_query;

		// Check taxonomy and author archives (excluding date archives)
		if (!is_category() && !is_tag() && !is_author() && !is_tax('post_format')) {
			return false;
		}

		// Check if the archive has no posts
		return $wp_query->post_count === 0;
	}

	/**
	 * Check if current archive should be noindexed
	 *
	 * @since 1.0.0
	 * @return bool True if should add noindex, false otherwise
	 */
	private function should_noindex_archive() {
		// Get indexation control settings
		$seo_controls = Metasync::get_option('seo_controls', array());

		// Check empty archives setting first (applies to categories/tags only)
		$noindex_empty_archives = $seo_controls['noindex_empty_archives'] ?? false;
		if (($noindex_empty_archives === 'true' || $noindex_empty_archives === true) && $this->is_empty_archive()) {
			return true;
		}

		// Date Archives
		if (is_date()) {
			$index_date_archives = $seo_controls['index_date_archives'] ?? false;
			// Handle both string and boolean values for compatibility
			if ($index_date_archives === 'true' || $index_date_archives === true) {
				return true;
			}
		}

		// Tag Archives
		elseif (is_tag()) {
			$index_tag_archives = $seo_controls['index_tag_archives'] ?? false;
			// Handle both string and boolean values for compatibility
			if ($index_tag_archives === 'true' || $index_tag_archives === true) {
				return true;
			}
		}

		// Author Archives
		elseif (is_author()) {
			$index_author_archives = $seo_controls['index_author_archives'] ?? false;
			// Handle both string and boolean values for compatibility
			if ($index_author_archives === 'true' || $index_author_archives === true) {
				return true;
			}
		}

		// Category Archives
		elseif (is_category()) {
			$index_category_archives = $seo_controls['index_category_archives'] ?? false;
			// Handle both string and boolean values for compatibility
			if ($index_category_archives === 'true' || $index_category_archives === true) {
				return true;
			}
		}

		// Format Archives (post format taxonomy)
		elseif (is_tax('post_format')) {
			$index_format_archives = $seo_controls['index_format_archives'] ?? false;
			if ($index_format_archives === 'true' || $index_format_archives === true) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Override WordPress core robots directives
	 *
	 * Handles both cases:
	 * 1. When noindex is enabled: Add noindex directive
	 * 2. When indexing is allowed: Return empty array (removes WP core robots tag)
	 *
	 * @since 1.0.0
	 * @param array $robots Associative array of robots directives
	 * @return array Modified robots directives
	 */
	public function override_wp_robots($robots) {
		if ($this->should_noindex_archive()) {
			// Case 1: Add noindex directive
			return array(
				'noindex' => true,
				'follow' => true,
				'max-image-preview' => 'large', // Maintain good image preview for social sharing
			);
		} else {
			// Case 2: Allow indexing - return empty array to remove WP core robots tag
			// Default behavior without robots tag is to index
			return array();
		}
	}

	/**
	 * Start output buffering to capture robots meta tags from other plugins
	 *
	 * @since 1.0.0
	 */
	public function start_robots_buffer() {
		ob_start();
	}

	/**
	 * End output buffering, remove existing robots tags, and optionally add ours
	 *
	 * This handles BOTH cases:
	 * 1. When noindex is enabled: Remove other tags and add noindex tag
	 * 2. When indexing is allowed: Remove other plugins' noindex tags
	 *
	 * This ensures our indexation settings always take precedence over other plugins.
	 *
	 * @since 1.0.0
	 */
	public function end_robots_buffer() {
		// Only proceed if we're on a managed archive
		if (!$this->is_managed_archive()) {
			ob_end_flush();
			return;
		}

		// Get buffered content
		$content = ob_get_clean();

		// Remove all existing robots meta tags (handles various formats)
		// This is done for BOTH noindex and index cases to ensure clean slate

		// Pattern 1: name="robots" content="..."
		$content = preg_replace(
			'/<meta\s+name=["\']robots["\']\s+content=["\'][^"\']*["\']\s*\/?>\s*/i',
			'',
			$content
		);

		// Pattern 2: content="..." name="robots"
		$content = preg_replace(
			'/<meta\s+content=["\'][^"\']*["\']\s+name=["\']robots["\']\s*\/?>\s*/i',
			'',
			$content
		);

		// Pattern 3: Single quotes or no quotes (rare but possible)
		$content = preg_replace(
			"/<meta\s+name='robots'\s+content='[^']*'\s*\/?>\s*/i",
			'',
			$content
		);

		// Pattern 4: property="robots" (some plugins use property attribute)
		$content = preg_replace(
			'/<meta\s+property=["\']robots["\']\s+content=["\'][^"\']*["\']\s*\/?>\s*/i',
			'',
			$content
		);

		// Pattern 5: Search engine specific directives (googlebot, bingbot, etc.)
		$content = preg_replace(
			'/<meta\s+name=["\'](?:googlebot|bingbot|googlebot-news|slurp)["\']\s+content=["\'][^"\']*["\']\s*\/?>\s*/i',
			'',
			$content
		);

		// Output cleaned content
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the page's own HTML content passthrough after the robots-meta strip; escaping would corrupt the document
		echo $content;

		// Add our robots tag or comment based on settings
		if ($this->should_noindex_archive()) {
			// Case 1: User wants to disallow indexing - add noindex tag
			echo '<!-- ' . esc_html(Metasync::get_effective_plugin_name()) . ' Indexation Control: Noindex Applied (Overriding other plugins) -->' . "\n";
			echo '<meta name="robots" content="noindex, follow">' . "\n";
		} else {
			// Case 2: User wants to allow indexing AND override is enabled
			// Just remove other plugins' tags, don't add our own
			// Default behavior without robots tag is to allow indexing
			echo '<!-- ' . esc_html(Metasync::get_effective_plugin_name()) . ' Indexation Control: Index Allowed (Override enabled - Other noindex tags removed) -->' . "\n";
		}
	}

	/**
	 * Filter taxonomy sitemap entries to exclude disabled archive types
	 *
	 * @since 1.0.0
	 * @param array $taxonomies Array of taxonomy objects
	 * @return array Modified array of taxonomy objects
	 */
	public function filter_sitemap_taxonomies($taxonomies) {
		// Get indexation control settings
		$seo_controls = Metasync::get_option('seo_controls', array());

		// Check if tag archives are disabled
		$index_tag_archives = $seo_controls['index_tag_archives'] ?? false;
		if ($index_tag_archives === 'true' || $index_tag_archives === true) {
			// Remove post_tag taxonomy from sitemap
			unset($taxonomies['post_tag']);
		}

		// Check if category archives are disabled
		$index_category_archives = $seo_controls['index_category_archives'] ?? false;
		if ($index_category_archives === 'true' || $index_category_archives === true) {
			// Remove category taxonomy from sitemap
			unset($taxonomies['category']);
		}

		// Check if format archives are disabled
		$index_format_archives = $seo_controls['index_format_archives'] ?? false;
		if ($index_format_archives === 'true' || $index_format_archives === true) {
			// Remove post_format taxonomy from sitemap
			unset($taxonomies['post_format']);
		}

		return $taxonomies;
	}

	/**
	 * Filter user sitemap entries to exclude disabled author archives
	 *
	 * @since 1.0.0
	 * @param array $entry Sitemap entry for user
	 * @param WP_User $user User object
	 * @return array|false Modified sitemap entry or false to exclude
	 */
	public function filter_sitemap_users($entry, $user) {
		// Get indexation control settings
		$seo_controls = Metasync::get_option('seo_controls', array());

		// Check if author archives are disabled
		$index_author_archives = $seo_controls['index_author_archives'] ?? false;
		if ($index_author_archives === 'true' || $index_author_archives === true) {
			// Exclude this user from sitemap
			return false;
		}

		// The loc core built is get_author_posts_url() — a public archive URL on
		// the WordPress host, so it needs the same rehosting as a post or term.
		return $this->rehost_sitemap_entry($entry);
	}

	/**
	 * Filter sitemap providers to exclude disabled archive types
	 *
	 * @since 1.0.0
	 * @param bool $provider Whether to add the provider
	 * @param string $name Provider name
	 * @return bool Whether to add the provider
	 */
	public function filter_sitemap_providers($provider, $name) {
		// Get indexation control settings
		$seo_controls = Metasync::get_option('seo_controls', array());

		// Check if users/authors sitemap provider should be disabled
		if ($name === 'users') {
			$index_author_archives = $seo_controls['index_author_archives'] ?? false;
			if ($index_author_archives === 'true' || $index_author_archives === true) {
				return false;  // Exclude users sitemap provider entirely
			}
		}

		return $provider;
	}

	/**
	 * Filter sitemap index entries to exclude disabled archive types
	 *
	 * @since 1.0.0
	 * @param array $sitemap_entry Sitemap entry array
	 * @param string $object_type Object type (posts, taxonomies, users)
	 * @param string $subtype Subtype (post type or taxonomy name)
	 * @param int $page Page number
	 * @return array|false Modified sitemap entry or false to exclude
	 */
	public function filter_sitemap_index_entries($sitemap_entry, $object_type, $subtype, $page) {
		// Get indexation control settings
		$seo_controls = Metasync::get_option('seo_controls', array());

		// Handle taxonomy sitemaps
		if ($object_type === 'taxonomies') {
			// Check if tag archives are disabled
			if ($subtype === 'post_tag') {
				$index_tag_archives = $seo_controls['index_tag_archives'] ?? false;
				if ($index_tag_archives === 'true' || $index_tag_archives === true) {
					return false; // Exclude from sitemap index
				}
			}

			// Check if category archives are disabled
			if ($subtype === 'category') {
				$index_category_archives = $seo_controls['index_category_archives'] ?? false;
				if ($index_category_archives === 'true' || $index_category_archives === true) {
					return false; // Exclude from sitemap index
				}
			}

			// Check if format archives are disabled
			if ($subtype === 'post_format') {
				$index_format_archives = $seo_controls['index_format_archives'] ?? false;
				if ($index_format_archives === 'true' || $index_format_archives === true) {
					return false; // Exclude from sitemap index
				}
			}
		}

		// Handle user/author sitemaps
		if ($object_type === 'users') {
			$index_author_archives = $seo_controls['index_author_archives'] ?? false;
			if ($index_author_archives === 'true' || $index_author_archives === true) {
				return false; // Exclude from sitemap index
			}
		}

		return $sitemap_entry;
	}

	/**
	 * Rehost the permalink in a WordPress core post sitemap entry
	 *
	 * WordPress core's posts provider fills `loc` with get_permalink(), which names
	 * the WordPress host. On a headless site that host is the backend nobody should
	 * reach, so the URL search engines are handed has to name the frontend instead.
	 *
	 * @since 1.0.0
	 * @param array $sitemap_entry Sitemap entry for the post
	 * @param WP_Post $post Post object
	 * @param string $post_type Name of the post type
	 * @return array|false Modified sitemap entry or false to exclude
	 */
	public function filter_sitemap_posts_entry($sitemap_entry, $post, $post_type) {
		return $this->rehost_sitemap_entry($sitemap_entry, $post_type);
	}

	/**
	 * Rehost the term link in a WordPress core taxonomy sitemap entry
	 *
	 * Core's taxonomies provider fills `loc` with get_term_link(). A term archive
	 * belongs to no single post type, so no per-post-type path prefix applies.
	 *
	 * @since 1.0.0
	 * @param array $sitemap_entry Sitemap entry for the term
	 * @param int $term_id Term ID
	 * @param string $taxonomy Taxonomy name
	 * @param WP_Term $term Term object
	 * @return array|false Modified sitemap entry or false to exclude
	 */
	public function filter_sitemap_taxonomies_entry($sitemap_entry, $term_id, $taxonomy, $term) {
		return $this->rehost_sitemap_entry($sitemap_entry);
	}

	/**
	 * Move a core sitemap entry's `loc` onto the public frontend domain
	 *
	 * Shared by the post, term and author entry filters, which differ only in
	 * whether a post type is available to resolve a path prefix from.
	 *
	 * Only reached when WordPress core owns the sitemap: MetaSync's own sitemap
	 * feature forces wp_sitemaps_enabled to false while it is on, and under
	 * ACTIVE headless the generator suppresses core sitemaps entirely
	 * (core_sitemaps_off_under_headless), so core's providers — and therefore
	 * these filters — never run in either configuration.
	 *
	 * Headless off, or on without a frontend domain stored, hands the entry back
	 * exactly as core built it. Only an active headless install is rewritten, and
	 * then a URL the builder refuses to translate drops the whole entry rather than
	 * publishing an empty `loc` or leaking the backend host.
	 *
	 * @since 1.0.0
	 * @param mixed $sitemap_entry Sitemap entry as core built it. Typed loosely
	 *                             because any filter earlier in the chain may
	 *                             have replaced it — with false to exclude the
	 *                             entry, or with something else entirely — so
	 *                             the guards below cover a real boundary.
	 * @param string $post_type Post type for an optional frontend path prefix
	 * @return array|false Modified sitemap entry or false to exclude
	 */
	private function rehost_sitemap_entry($sitemap_entry, $post_type = '') {
		// Same-statement guard: this file can render before the headless
		// boot classes are loadable (upgrade window), and an absent class
		// must mean "not headless", not a fatal.
		if (!class_exists('Metasync_Headless_Config') || !Metasync_Headless_Config::is_active()) {
			return $sitemap_entry;
		}

		// Another filter may already have replaced the entry with false, or dropped
		// the key. Neither carries a URL, so there is nothing here to rehost.
		if (!is_array($sitemap_entry) || !isset($sitemap_entry['loc']) || !is_string($sitemap_entry['loc'])) {
			return $sitemap_entry;
		}

		$public_url = Metasync_Headless_Url_Builder::from_wp_url($sitemap_entry['loc'], $post_type);
		if ($public_url === '') {
			return false;
		}

		$sitemap_entry['loc'] = $public_url;

		return $sitemap_entry;
	}
}
