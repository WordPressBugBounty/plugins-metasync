<?php
/**
 * MCP Tool: Robots.txt and Sitemap
 *
 * Provides tools for managing robots.txt and sitemap.
 *
 * @package    MetaSync
 * @subpackage MCP_Server/Tools
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Helper: describe headless mode alongside a sitemap URL.
 *
 * The sitemap XML lives on this WordPress install and nowhere else — a headless
 * frontend does not proxy /sitemap_index.xml, so rewriting the URL to the public
 * domain would hand an agent a 404. The URL is therefore reported unchanged and
 * annotated instead:
 *
 *   - `headless_mode` is always present, so an agent can tell "not headless"
 *     apart from "an older build that never reported this".
 *   - `headless_notice` appears only when headless is active, and says plainly
 *     that the URL addresses the backend and must not be advertised to search
 *     engines. The public robots.txt and sitemap belong to the frontend.
 *
 * Suppressing the URL was the alternative. It was rejected because the value is
 * factually correct — it is where the XML is fetched from, which is exactly what
 * an agent verifying a regeneration needs — and a missing key communicates
 * nothing about why it is missing.
 *
 * Nothing changes for a non-headless site beyond the added `headless_mode`
 * false: no existing key changes meaning or value.
 *
 * @param array $info Tool payload, annotated in place.
 * @return void
 */
if (!function_exists('metasync_mcp_annotate_headless_sitemap')) {
    function metasync_mcp_annotate_headless_sitemap(array &$info) {
        $active = class_exists('Metasync_Headless_Config') && Metasync_Headless_Config::is_active();

        $info['headless_mode'] = $active;

        if ($active) {
            // Under headless the runtime filter turns core sitemaps off on the
            // backend regardless of what the stored option says, because the
            // public frontend serves its own sitemap from the GraphQL data.
            // The report must match the runtime, or an agent reading
            // "enabled: true" would fetch /wp-sitemap.xml and get nothing.
            if (isset($info['wordpress_core_sitemap_enabled'])) {
                $info['wordpress_core_sitemap_enabled'] = false;
            }

            $info['headless_notice'] = 'Headless mode is active. This sitemap URL is served by the WordPress backend only; '
                . 'the public site is a separate frontend that publishes its own sitemap and robots.txt. '
                . 'Use this URL to fetch or verify the generated XML, but do not advertise it to search engines '
                . 'or add it to robots.txt. The WordPress core sitemap (/wp-sitemap.xml) is disabled on this backend '
                . 'while headless mode is active.';
        }
    }
}

/**
 * Get Robots.txt Tool
 */
class MCP_Tool_Get_Robots_Txt extends MCP_Tool_Base {

    public function get_name() {
        return 'wordpress_get_robots_txt';
    }

    public function get_description() {
        return 'Get the current robots.txt content and where it is served from (source: physical file, MetaSync virtual storage, or the generated default; file_exists means physical-or-virtual, physical_file_exists reports the file itself)';
    }

    public function get_input_schema() {
        return [
            'type' => 'object',
            'properties' => (object)[],
            'required' => []
        ];
    }

    public function execute($params) {
        $this->validate_params($params);
        $this->require_capability('manage_options');

        // Load MetaSync Robots.txt class
        if (!class_exists('Metasync_Robots_Txt')) {
            require_once plugin_dir_path(dirname(dirname(__FILE__))) . 'robots-txt/class-metasync-robots-txt.php';
        }

        $robots_txt = Metasync_Robots_Txt::get_instance();

        // Report the content exactly as /robots.txt serves it: virtual
        // content goes through the same disabled-sitemap-line strip the
        // serving filter applies, so what the tool returns matches what
        // crawlers fetch.
        $content = $robots_txt->get_served_content();

        if (is_wp_error($content)) {
            throw new Exception($content->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON-RPC error payload, JSON-encoded on output, never rendered as HTML; escaping here would corrupt message bytes
        }

        // scope/file_path describe what is actually served, from the same
        // source the content came from: 'physical' only when the live source
        // is the file. Otherwise file_path stays null so an agent does not
        // reasonably conclude it can edit that file (multisite subsites under
        // the network-shared file, and virtual-only hosts).
        $source = $robots_txt->get_content_source();

        return $this->success([
            'content' => $content,
            // Backward-compatible name: true when a physical file OR MetaSync
            // virtual content exists. physical_file_exists disambiguates.
            'file_exists' => $robots_txt->file_exists(),
            'physical_file_exists' => $robots_txt->has_physical_file(),
            'source' => $source,
            'file_path' => ('physical' === $source) ? ABSPATH . 'robots.txt' : null,
            'scope' => $source,
            'url' => site_url('robots.txt'),
            'is_writable' => $robots_txt->is_writable()
        ]);
    }
}

/**
 * Update Robots.txt Tool
 */
class MCP_Tool_Update_Robots_Txt extends MCP_Tool_Base {

    public function get_name() {
        return 'wordpress_update_robots_txt';
    }

    public function get_description() {
        return 'Update the robots.txt file content';
    }

    public function get_input_schema() {
        return [
            'type' => 'object',
            'properties' => [
                'content' => [
                    'type' => 'string',
                    'description' => 'New robots.txt content'
                ]
            ],
            'required' => ['content']
        ];
    }

    public function execute($params) {
        $this->validate_params($params);
        $this->require_capability('manage_options');

        $content = $params['content']; // Don't sanitize - preserve exact formatting

        // Load MetaSync Robots.txt class
        if (!class_exists('Metasync_Robots_Txt')) {
            require_once plugin_dir_path(dirname(dirname(__FILE__))) . 'robots-txt/class-metasync-robots-txt.php';
        }

        $robots_txt = Metasync_Robots_Txt::get_instance();

        // Write using plugin's method (backs up previous content when one applies)
        $result = $robots_txt->write_robots_file($content);

        if (is_wp_error($result)) {
            throw new Exception($result->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON-RPC error payload, JSON-encoded on output, never rendered as HTML; escaping here would corrupt message bytes
        }

        // Report what the writer actually did instead of predicting it.
        $outcome = $robots_txt->get_last_write_outcome();

        if ($outcome['unchanged']) {
            $message = 'Robots.txt content unchanged (no backup created)';
        } elseif ($outcome['backup_created']) {
            $message = 'Robots.txt updated successfully (backup created)';
        } elseif ($outcome['backup_attempted']) {
            $message = 'Robots.txt updated successfully (previous content already in backup history)';
        } else {
            $message = 'Robots.txt updated successfully (no previous content to back up)';
        }

        return $this->success([
            // Null after a virtual-only write: nothing landed in the physical
            // file (multisite subsites and hosts without a writable root).
            'file_path' => ('physical' === $outcome['mode']) ? ABSPATH . 'robots.txt' : null,
            'bytes_written' => $outcome['written'] ? strlen($content) : 0,
            // 'physical' = the real file on disk, 'virtual' = option storage
            // on hosts where no physical robots.txt can exist. Reported so an
            // agent can tell a served change from a virtual-only one.
            'write_mode' => $outcome['mode'],
            'url' => site_url('robots.txt'),
            'backup_created' => $outcome['backup_created']
        ], $message);
    }
}

/**
 * Get Sitemap Status Tool
 */
class MCP_Tool_Get_Sitemap_Status extends MCP_Tool_Base {

    public function get_name() {
        return 'wordpress_get_sitemap_status';
    }

    public function get_description() {
        return 'Get MetaSync sitemap status and configuration';
    }

    public function get_input_schema() {
        return [
            'type' => 'object',
            'properties' => (object)[],
            'required' => []
        ];
    }

    public function execute($params) {
        $this->validate_params($params);
        $this->require_capability('manage_options');

        // Load MetaSync sitemap generator for authoritative existence check
        require_once plugin_dir_path(dirname(dirname(__FILE__))) . 'sitemap/class-metasync-sitemap-generator.php';

        // Use the plugin's three-step check (virtual → tracked → physical)
        // instead of raw file_exists() which misses virtual/tracked sitemaps
        $sitemap_generator = new Metasync_Sitemap_Generator();

        // Get MetaSync sitemap info. get_sitemap_files() derives the list
        // from the split freshness set under the split layout, so a site
        // whose documents were built on request by crawlers (no manual warm
        // yet) is still described truthfully.
        $sitemap_files = $sitemap_generator->get_sitemap_files();
        $total_urls = get_option('metasync_sitemap_total_urls', 0);
        $last_generated = get_option('metasync_sitemap_last_generated', false);
        $auto_update = get_option('metasync_sitemap_auto_update', false);

        $sitemap_info = [
            'sitemap_index_url' => home_url('/sitemap_index.xml'),
            'sitemap_files' => $sitemap_files,
            'total_urls' => $total_urls,
            'last_generated' => $last_generated,
            'auto_update_enabled' => $auto_update,
            'sitemap_exists' => $sitemap_generator->sitemap_exists()
        ];

        // Split layout: describe the per-type layout and its pending
        // rebuilds so agents read a scoped bust as "refreshing", never as a
        // missing sitemap.
        $split_layout = Metasync_Sitemap_Generator::is_split_enabled();
        $sitemap_info['layout'] = $split_layout ? 'split' : 'flat';
        if ($split_layout) {
            $sitemap_info['split_pending_rebuild_files'] = $sitemap_generator->get_split_pending_rebuild_count();
        }

        // Check if WordPress XML sitemaps are enabled (WP 5.5+)
        $wp_sitemaps_enabled = function_exists('wp_sitemaps_get_server');
        $wp_sitemap_disabled = get_option('metasync_disable_wp_sitemap', false);

        $sitemap_info['wordpress_core_sitemap_disabled'] = $wp_sitemap_disabled;
        $sitemap_info['wordpress_core_sitemap_enabled'] = $wp_sitemaps_enabled && !$wp_sitemap_disabled;

        if ($wp_sitemaps_enabled && !$wp_sitemap_disabled) {
            // Get post types in sitemap
            $post_types = get_post_types(['public' => true], 'names');
            $sitemap_info['post_types'] = array_values($post_types);

            // Check if sitemaps are disabled
            $sitemap_info['disabled'] = (bool) get_option('blog_public') === false;
        }

        // Check for common sitemap plugins
        $sitemap_plugins = [
            'yoast' => defined('WPSEO_VERSION'),
            'rank_math' => defined('RANK_MATH_VERSION'),
            'all_in_one_seo' => defined('AIOSEO_VERSION')
        ];

        $sitemap_info['plugins'] = $sitemap_plugins;
        $sitemap_info['has_sitemap_plugin'] = in_array(true, $sitemap_plugins, true);

        metasync_mcp_annotate_headless_sitemap($sitemap_info);

        return $this->success($sitemap_info);
    }
}

/**
 * Regenerate Sitemap Tool
 */
class MCP_Tool_Regenerate_Sitemap extends MCP_Tool_Base {

    public function get_name() {
        return 'wordpress_regenerate_sitemap';
    }

    public function get_description() {
        return 'Regenerate MetaSync XML sitemap (generates sitemap_index.xml and individual sitemap files)';
    }

    public function get_input_schema() {
        return [
            'type' => 'object',
            'properties' => (object)[],
            'required' => []
        ];
    }

    public function execute($params) {
        $this->validate_params($params);
        $this->require_capability('manage_options');

        // Load MetaSync sitemap generator
        require_once plugin_dir_path(dirname(dirname(__FILE__))) . 'sitemap/class-metasync-sitemap-generator.php';

        if (!class_exists('Metasync_Sitemap_Generator')) {
            throw new Exception('MetaSync sitemap generator is not available');
        }

        $sitemap_generator = new Metasync_Sitemap_Generator();

        // Generate the sitemap
        $result = $sitemap_generator->generate_sitemap();

        if (is_wp_error($result)) {
            throw new Exception($result->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON-RPC error payload, JSON-encoded on output, never rendered as HTML; escaping here would corrupt message bytes
        }

        if (false === $result) {
            throw new Exception('Sitemap generation failed: the sitemap data could not be stored, so no sitemap is being served.');
        }

        // Get sitemap info
        $sitemap_url = home_url('/sitemap_index.xml');
        $last_generated = $sitemap_generator->get_last_generated_time();

        $payload = [
            'regenerated' => true,
            'sitemap_url' => $sitemap_url,
            'sitemap_index' => $sitemap_url,
            'last_generated' => $last_generated,
            // Under the split layout "regenerate" means the manual warm:
            // every per-type file plus the index is rebuilt and swapped in
            // through the staged-commit machinery. Under the flat layout it
            // regenerates the single file set. Scoped invalidation (a save
            // marking one type stale) is NOT a regeneration and never
            // reports through this tool.
            'layout' => Metasync_Sitemap_Generator::is_split_enabled() ? 'split' : 'flat',
            'message' => 'MetaSync sitemap generated successfully'
        ];

        metasync_mcp_annotate_headless_sitemap($payload);

        return $this->success($payload, 'Sitemap regenerated successfully');
    }
}

/**
 * Exclude from Sitemap Tool
 */
class MCP_Tool_Exclude_From_Sitemap extends MCP_Tool_Base {

    public function get_name() {
        return 'wordpress_exclude_from_sitemap';
    }

    public function get_description() {
        return 'Exclude a post or page from the sitemap by setting noindex';
    }

    public function get_input_schema() {
        return [
            'type' => 'object',
            'properties' => [
                'post_id' => [
                    'type' => 'integer',
                    'description' => 'Post or page ID to exclude',
                    'minimum' => 1
                ],
                'exclude' => [
                    'type' => 'boolean',
                    'description' => 'True to exclude, false to include',
                    'default' => true
                ]
            ],
            'required' => ['post_id']
        ];
    }

    public function execute($params) {
        $this->validate_params($params);
        $this->require_capability('edit_posts');

        $post_id = $this->sanitize_integer($params['post_id']);
        $exclude = isset($params['exclude']) ? (bool)$params['exclude'] : true;

        // Verify post exists
        $post = $this->verify_post_exists($post_id);

        // Set robots meta (noindex excludes from sitemap)
        $robots_value = $exclude ? 'noindex' : '';
        update_post_meta($post_id, '_metasync_robots_index', $robots_value);

        // Noindex is stored under two keys, and the sitemap/llms.txt
        // exclusion reads both: the scalar above and the classic Common
        // Robots meta box array (metasync_common_robots). Re-including a
        // post must clear the meta-box noindex too, or the post stays
        // excluded from the sitemap while this tool reports success —
        // the exact inversion this tool exists to perform.
        if (!$exclude) {
            $common = get_post_meta($post_id, 'metasync_common_robots', true);
            if (is_array($common) && array_key_exists('noindex', $common)) {
                unset($common['noindex']);
                if (empty($common)) {
                    delete_post_meta($post_id, 'metasync_common_robots');
                } else {
                    update_post_meta($post_id, 'metasync_common_robots', $common);
                }
            }
        }

        // Report the EFFECTIVE state read back from both keys, not the
        // requested one, so the response can never claim an exclusion (or
        // inclusion) the stored meta does not back up. The message rides the
        // same verdict — echoing the request would let "Post included in
        // sitemap" sit next to excluded_from_sitemap: true on the rare path
        // where a noindex survives the clearing above.
        $effective_noindex = get_post_meta($post_id, '_metasync_robots_index', true) === 'noindex';
        if (!$effective_noindex) {
            $common = get_post_meta($post_id, 'metasync_common_robots', true);
            $effective_noindex = is_array($common) && !empty($common['noindex']);
        }

        return $this->success([
            'post_id' => $post_id,
            'post_title' => $post->post_title,
            'excluded_from_sitemap' => $effective_noindex,
            'robots_setting' => $effective_noindex ? 'noindex' : 'index'
        ], $effective_noindex ? 'Post excluded from sitemap' : 'Post included in sitemap');
    }
}

/**
 * Add Robots Rule Tool
 */
class MCP_Tool_Add_Robots_Rule extends MCP_Tool_Base {

    public function get_name() {
        return 'wordpress_add_robots_rule';
    }

    public function get_description() {
        return 'Add a specific rule to robots.txt';
    }

    public function get_input_schema() {
        return [
            'type' => 'object',
            'properties' => [
                'rule' => [
                    'type' => 'string',
                    'description' => 'The robots.txt rule to add (e.g., "Disallow: /admin/")',
                ],
                'user_agent' => [
                    'type' => 'string',
                    'description' => 'User-agent for the rule (default: *)',
                ],
            ],
            'required' => ['rule']
        ];
    }

    public function execute($params) {
        $this->validate_params($params);
        $this->require_capability('manage_options');

        $rule = trim($params['rule']);
        $user_agent = isset($params['user_agent']) ? trim($params['user_agent']) : '*';

        // Load MetaSync Robots.txt class
        if (!class_exists('Metasync_Robots_Txt')) {
            require_once plugin_dir_path(dirname(dirname(__FILE__))) . 'robots-txt/class-metasync-robots-txt.php';
        }

        $robots_txt = Metasync_Robots_Txt::get_instance();

        // Get current content through the plugin's reader so virtual-mode
        // content is seen; writing through the plugin's writer so a backup
        // row is recorded and the virtual fallback is available. A raw
        // file_put_contents here created a physical file that shadowed all
        // virtual content on read-only hosts.
        $read = $robots_txt->read_robots_file();
        $content = is_wp_error($read) ? '' : $read;

        // Normalise line endings before parsing. Splitting CRLF content on
        // "\n" leaves "\r" on every line, which broke the user-agent
        // comparison below: the rule was inserted before "User-agent: *"
        // (outside any group) because "User-agent: *\r" never equaled the
        // plain comparison string.
        $content = str_replace(array("\r\n", "\r"), "\n", $content);

        // Parse content to find or create user-agent block
        $lines = explode("\n", $content);
        $new_lines = [];
        $found_user_agent = false;
        $rule_exists = false;
        $added = false;

        foreach ($lines as $line) {
            $new_lines[] = $line;

            // Check if we found the matching user-agent. The comparison is
            // an exact (case-insensitive) directive match: a substring match
            // also targeted "Googlebot" when the caller asked for "Google".
            if (strcasecmp(trim($line), "User-agent: $user_agent") === 0) {
                $found_user_agent = true;
            } elseif ($found_user_agent && trim($line) === $rule) {
                // Adding the same directive twice is not useful and makes
                // repeated automation calls non-idempotent.
                $rule_exists = true;
            }

            // If we found the user-agent and hit a blank line or another user-agent, add rule before
            if ($found_user_agent && !$added && !$rule_exists) {
                $is_other_user_agent = stripos(trim($line), 'User-agent:') === 0
                    && strcasecmp(trim($line), "User-agent: $user_agent") !== 0;
                if (trim($line) === '' || $is_other_user_agent) {
                    array_pop($new_lines); // Remove the blank/user-agent line temporarily
                    $new_lines[] = $rule;
                    $new_lines[] = $line; // Add it back
                    $added = true;
                    $found_user_agent = false;
                }
            }
        }

        // If user-agent not found and the rule is not already present, add new block
        if (!$added && !$rule_exists) {
            if (!empty($content) && substr($content, -1) !== "\n") {
                $new_lines[] = '';
            }
            $new_lines[] = "User-agent: $user_agent";
            $new_lines[] = $rule;
        }

        $new_content = implode("\n", $new_lines);

        // Write through the plugin's writer (backup + virtual fallback)
        $result = $robots_txt->write_robots_file($new_content);

        if (is_wp_error($result)) {
            throw new Exception($result->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON-RPC error payload, JSON-encoded on output, never rendered as HTML; escaping here would corrupt message bytes
        }

        $outcome = $robots_txt->get_last_write_outcome();

        return $this->success([
            'rule' => $rule,
            'user_agent' => $user_agent,
            'robots_txt_length' => strlen($new_content),
            // 'physical' = the real file on disk, 'virtual' = option storage.
            'write_mode' => $outcome['mode'],
            'message' => 'Rule added to robots.txt successfully',
        ]);
    }
}

/**
 * Remove Robots Rule Tool
 */
class MCP_Tool_Remove_Robots_Rule extends MCP_Tool_Base {

    public function get_name() {
        return 'wordpress_remove_robots_rule';
    }

    public function get_description() {
        return 'Remove a specific rule from robots.txt';
    }

    public function get_input_schema() {
        return [
            'type' => 'object',
            'properties' => [
                'rule' => [
                    'type' => 'string',
                    'description' => 'The exact rule to remove (e.g., "Disallow: /admin/")',
                ],
            ],
            'required' => ['rule']
        ];
    }

    public function execute($params) {
        $this->validate_params($params);
        $this->require_capability('manage_options');

        $rule = trim($params['rule']);

        // Load MetaSync Robots.txt class
        if (!class_exists('Metasync_Robots_Txt')) {
            require_once plugin_dir_path(dirname(dirname(__FILE__))) . 'robots-txt/class-metasync-robots-txt.php';
        }

        $robots_txt = Metasync_Robots_Txt::get_instance();

        // Read through the plugin's reader: on a virtual-mode site there is no
        // physical robots.txt, and a raw file_get_contents hard-failed here,
        // making virtual-stored rules impossible to remove through this tool.
        $content = $robots_txt->read_robots_file();

        if (is_wp_error($content)) {
            throw new Exception($content->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON-RPC error payload, JSON-encoded on output, never rendered as HTML; escaping here would corrupt message bytes
        }

        // Normalise line endings before matching, mirroring the add-rule
        // tool, so a CRLF file's rules compare cleanly and the rewritten
        // file keeps consistent LF endings.
        $content = str_replace(array("\r\n", "\r"), "\n", $content);

        $lines = explode("\n", $content);
        $new_lines = [];
        $removed = false;

        foreach ($lines as $line) {
            if (trim($line) === trim($rule)) {
                $removed = true;
                continue; // Skip this line
            }
            $new_lines[] = $line;
        }

        if (!$removed) {
            throw new Exception('Rule not found in robots.txt');
        }

        $new_content = implode("\n", $new_lines);

        // Write through the plugin's writer (backup + virtual fallback)
        $result = $robots_txt->write_robots_file($new_content);

        if (is_wp_error($result)) {
            throw new Exception($result->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON-RPC error payload, JSON-encoded on output, never rendered as HTML; escaping here would corrupt message bytes
        }

        $outcome = $robots_txt->get_last_write_outcome();

        return $this->success([
            'rule' => $rule,
            'robots_txt_length' => strlen($new_content),
            // 'physical' = the real file on disk, 'virtual' = option storage.
            'write_mode' => $outcome['mode'],
            'message' => 'Rule removed from robots.txt successfully',
        ]);
    }
}

/**
 * Parse Robots.txt Tool
 */
class MCP_Tool_Parse_Robots_Txt extends MCP_Tool_Base {

    public function get_name() {
        return 'wordpress_parse_robots_txt';
    }

    public function get_description() {
        return 'Parse robots.txt into structured format (reads the served robots.txt: physical file or MetaSync virtual storage; response reports which via source)';
    }

    public function get_input_schema() {
        return [
            'type' => 'object',
            'properties' => (object)[],
            'required' => []
        ];
    }

    public function execute($params) {
        $this->validate_params($params);
        $this->require_capability('manage_options');

        // Load MetaSync Robots.txt class
        if (!class_exists('Metasync_Robots_Txt')) {
            require_once plugin_dir_path(dirname(dirname(__FILE__))) . 'robots-txt/class-metasync-robots-txt.php';
        }

        $robots_txt = Metasync_Robots_Txt::get_instance();

        // Read through the plugin's reader. On a virtual-mode site there is
        // no physical robots.txt, so a raw file_exists() check here reported
        // "does not exist" with empty rules while /robots.txt was serving
        // the stored virtual content. exists now means physical-or-virtual,
        // the same definition the get tool reports.
        if (!$robots_txt->file_exists()) {
            return $this->success([
                'exists' => false,
                'parsed' => [],
                'source' => 'none',
                'message' => 'robots.txt file does not exist',
            ]);
        }

        $content = $robots_txt->get_served_content();

        if (is_wp_error($content)) {
            throw new Exception($content->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON-RPC error payload, JSON-encoded on output, never rendered as HTML; escaping here would corrupt message bytes
        }

        $lines = explode("\n", $content);

        $parsed = [];
        $current_agent = null;

        foreach ($lines as $line) {
            $line = trim($line);

            // Skip empty lines and comments
            if (empty($line) || $line[0] === '#') {
                continue;
            }

            // Check for User-agent
            if (stripos($line, 'User-agent:') === 0) {
                $agent = trim(substr($line, 11));
                $current_agent = $agent;
                if (!isset($parsed[$agent])) {
                    $parsed[$agent] = [
                        'allow' => [],
                        'disallow' => [],
                        'sitemap' => [],
                        'other' => [],
                    ];
                }
                continue;
            }

            // If no user-agent yet, treat as global
            if ($current_agent === null) {
                $current_agent = 'global';
                $parsed[$current_agent] = [
                    'allow' => [],
                    'disallow' => [],
                    'sitemap' => [],
                    'other' => [],
                ];
            }

            // Parse directives
            if (stripos($line, 'Allow:') === 0) {
                $parsed[$current_agent]['allow'][] = trim(substr($line, 6));
            } elseif (stripos($line, 'Disallow:') === 0) {
                $parsed[$current_agent]['disallow'][] = trim(substr($line, 9));
            } elseif (stripos($line, 'Sitemap:') === 0) {
                $parsed[$current_agent]['sitemap'][] = trim(substr($line, 8));
            } else {
                $parsed[$current_agent]['other'][] = $line;
            }
        }

        return $this->success([
            'exists' => true,
            'source' => $robots_txt->get_content_source(),
            'raw_content' => $content,
            'parsed' => $parsed,
            'user_agents' => array_keys($parsed),
        ]);
    }
}

/**
 * Validate Robots.txt Tool
 */
class MCP_Tool_Validate_Robots_Txt extends MCP_Tool_Base {

    public function get_name() {
        return 'wordpress_validate_robots_txt';
    }

    public function get_description() {
        return 'Validate robots.txt syntax and check for common issues (validates the served robots.txt when no content is given: physical file or MetaSync virtual storage; response reports which via source)';
    }

    public function get_input_schema() {
        return [
            'type' => 'object',
            'properties' => [
                'content' => [
                    'type' => 'string',
                    'description' => 'robots.txt content to validate (optional, validates the served robots.txt if not provided)',
                ],
            ],
        ];
    }

    public function execute($params) {
        $this->validate_params($params);
        $this->require_capability('manage_options');

        // Get content to validate
        $source = 'provided';
        if (isset($params['content'])) {
            $content = $params['content'];
        } else {
            // Load MetaSync Robots.txt class
            if (!class_exists('Metasync_Robots_Txt')) {
                require_once plugin_dir_path(dirname(dirname(__FILE__))) . 'robots-txt/class-metasync-robots-txt.php';
            }

            $robots_txt = Metasync_Robots_Txt::get_instance();

            // Read through the plugin's reader, matching the parse tool. On a
            // virtual-mode site a raw file_exists() check reported "file does
            // not exist" here while /robots.txt was serving stored rules —
            // validation must run against the content that is actually
            // served. exists means physical-or-virtual, like the get tool.
            if (!$robots_txt->file_exists()) {
                return $this->success([
                    'valid' => true,
                    'errors' => [],
                    'warnings' => [],
                    'source' => 'none',
                    'message' => 'robots.txt file does not exist',
                ]);
            }

            $content = $robots_txt->get_served_content();

            if (is_wp_error($content)) {
                throw new Exception($content->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON-RPC error payload, JSON-encoded on output, never rendered as HTML; escaping here would corrupt message bytes
            }

            $source = $robots_txt->get_content_source();
        }

        $lines = explode("\n", $content);
        $errors = [];
        $warnings = [];
        $has_user_agent = false;

        foreach ($lines as $line_num => $line) {
            $line = trim($line);
            $line_number = $line_num + 1;

            // Skip empty lines and comments
            if (empty($line) || $line[0] === '#') {
                continue;
            }

            // Check for User-agent
            if (stripos($line, 'User-agent:') === 0) {
                $has_user_agent = true;
                $agent = trim(substr($line, 11));
                if (empty($agent)) {
                    $errors[] = "Line {$line_number}: User-agent cannot be empty";
                }
                continue;
            }

            // Check for valid directives
            $valid_directives = ['Allow:', 'Disallow:', 'Sitemap:', 'Crawl-delay:'];
            $is_valid = false;
            foreach ($valid_directives as $directive) {
                if (stripos($line, $directive) === 0) {
                    $is_valid = true;
                    break;
                }
            }

            if (!$is_valid) {
                $warnings[] = "Line {$line_number}: Unrecognized directive: {$line}";
            }

            // Check if directive appears before User-agent
            if (!$has_user_agent && $is_valid) {
                $warnings[] = "Line {$line_number}: Directive appears before any User-agent declaration";
            }
        }

        // Check for common issues
        if (!$has_user_agent && !empty(array_filter($lines))) {
            $warnings[] = 'No User-agent directive found';
        }

        $is_valid = empty($errors);

        return $this->success([
            'valid' => $is_valid,
            'errors' => $errors,
            'warnings' => $warnings,
            'line_count' => count($lines),
            'source' => $source,
            'message' => $is_valid ? 'robots.txt is valid' : 'robots.txt has validation errors',
        ]);
    }
}

/**
 * Get News Sitemap Tool
 */
class MCP_Tool_Get_News_Sitemap extends MCP_Tool_Base {

    public function get_name() {
        return 'wordpress_get_news_sitemap';
    }

    public function get_description() {
        return 'Get the Google News sitemap XML content';
    }

    public function get_input_schema() {
        return [
            'type' => 'object',
            'properties' => (object)[],
            'required' => []
        ];
    }

    public function execute($params) {
        $this->validate_params($params);
        $this->require_capability('manage_options');

        $settings = get_option('metasync_news_sitemap_settings', []);
        $enabled = !empty($settings['enabled']);

        $xml = $this->get_sitemap_content('news-sitemap.xml');

        return $this->success([
            'content' => $xml,
            'url' => home_url('/news-sitemap.xml'),
            'enabled' => $enabled,
        ]);
    }

    /**
     * Read sitemap content through the generator's shared accessor.
     *
     * Delegating keeps this tool reporting the same document the served route
     * and the admin screen do. It used to prefer a physical file at ABSPATH
     * over the transient — the opposite of the admin screen — so a site
     * holding both handed each consumer different content.
     *
     * @param string $filename The sitemap filename.
     * @return string XML content or empty string.
     */
    private function get_sitemap_content($filename)
    {
        if (class_exists('Metasync_Sitemap_Generator')) {
            $generator = new Metasync_Sitemap_Generator();
            $content = $generator->get_sitemap_document($filename);
            if (false !== $content) {
                return $content;
            }
            return '';
        }

        // Generator unavailable: fall back to reading virtual storage directly
        // rather than reporting the sitemap missing.
        $content = get_transient('metasync_vsm_' . md5($filename));
        if (false !== $content) {
            return $content;
        }

        $virtual_sitemaps = get_option('metasync_sitemap_virtual', []);
        if (isset($virtual_sitemaps[$filename])) {
            return $virtual_sitemaps[$filename];
        }

        return '';
    }
}

/**
 * Get Video Sitemap Tool
 */
class MCP_Tool_Get_Video_Sitemap extends MCP_Tool_Base {

    public function get_name() {
        return 'wordpress_get_video_sitemap';
    }

    public function get_description() {
        return 'Get the video sitemap XML content';
    }

    public function get_input_schema() {
        return [
            'type' => 'object',
            'properties' => (object)[],
            'required' => []
        ];
    }

    public function execute($params) {
        $this->validate_params($params);
        $this->require_capability('manage_options');

        $settings = get_option('metasync_video_sitemap_settings', []);
        $enabled = !empty($settings['enabled']);

        $xml = $this->get_sitemap_content('video-sitemap.xml');

        return $this->success([
            'content' => $xml,
            'url' => home_url('/video-sitemap.xml'),
            'enabled' => $enabled,
        ]);
    }

    /**
     * Read sitemap content through the generator's shared accessor.
     *
     * Delegating keeps this tool reporting the same document the served route
     * and the admin screen do. It used to prefer a physical file at ABSPATH
     * over the transient — the opposite of the admin screen — so a site
     * holding both handed each consumer different content.
     *
     * @param string $filename The sitemap filename.
     * @return string XML content or empty string.
     */
    private function get_sitemap_content($filename)
    {
        if (class_exists('Metasync_Sitemap_Generator')) {
            $generator = new Metasync_Sitemap_Generator();
            $content = $generator->get_sitemap_document($filename);
            if (false !== $content) {
                return $content;
            }
            return '';
        }

        // Generator unavailable: fall back to reading virtual storage directly
        // rather than reporting the sitemap missing.
        $content = get_transient('metasync_vsm_' . md5($filename));
        if (false !== $content) {
            return $content;
        }

        $virtual_sitemaps = get_option('metasync_sitemap_virtual', []);
        if (isset($virtual_sitemaps[$filename])) {
            return $virtual_sitemaps[$filename];
        }

        return '';
    }
}
