<?php
// If this file is called directly, abort.
if (!defined('ABSPATH')) {
	exit;
}


/**
 * Custom HTML Pages Handler
 *
 * Allows users to upload HTML files and serve them directly on WordPress
 * without theme templating.
 *
 * @package    Metasync
 * @subpackage Metasync/custom-pages
 * @since      1.0.0
 */

class Metasync_Custom_Pages
{
    /**
     * Meta key for storing raw HTML content
     */
    const META_HTML_CONTENT = '_metasync_raw_html_content';
    
    /**
     * Meta key for enabling raw HTML mode
     */
    const META_HTML_ENABLED = '_metasync_raw_html_enabled';
    
    /**
     * Meta key for storing original filename
     */
    const META_HTML_FILENAME = '_metasync_raw_html_filename';
    
    /**
     * Meta key to mark pages as custom HTML pages (to show meta box)
     */
    const META_IS_CUSTOM_HTML_PAGE = '_metasync_is_custom_html_page';

    /**
     * Meta key to mark pages as created via API
     */
    const META_CREATED_VIA_API = '_metasync_created_via_api';

    /**
     * Meta key to mark a page as an LPS (Landing Page Studio) ZIP import.
     * This is the unique marker the importer checks before overwriting: only
     * pages carrying this flag may be replaced by a re-import. Manual custom
     * HTML pages and other API-created pages never carry it, so they are never
     * touched by the LPS importer.
     */
    const META_LPS_IMPORT = '_metasync_lps_import';

    /**
     * Meta key storing the on-disk assets folder name a page's bundle was
     * extracted to (under wp-content/uploads/metasync-pages/). Lets delete and
     * future multi-page cleanup target the correct folder even when it differs
     * from the page slug.
     */
    const META_ASSETS_FOLDER = '_metasync_lps_assets_folder';

    /**
     * Meta key marking a page as the LPS home page that is set as the site's
     * static front page. Its value is the project's assets_folder, so a
     * re-publish of the same project finds and updates its own home (instead of
     * creating a duplicate), regardless of the page's slug.
     */
    const META_LPS_HOME = '_metasync_lps_home';

    // Stable per-project LPS UUID; primary key for home-page dedup when external_ref is present.
    const META_LPS_PROJECT_REF = '_metasync_lps_project_ref';

    // Stable per-page manifest path (e.g. "blog/2026/launch"), written on every
    // imported non-home page + auto-created parent. Combined with the project key
    // (external_ref / assets_folder) it identifies a page across re-imports
    // regardless of the slug WordPress actually stored — so a re-import updates the
    // same page instead of creating duplicates when a slug was renamed.
    const META_LPS_PAGE_PATH = '_metasync_lps_page_path';

    /**
     * True when a metabox save dropped the user's HTML because the shared
     * per-page save lock was held elsewhere; drives the follow-up notice.
     */
    private $html_lock_dropped = false;

    /**
     * True when the byte-exact store could not verify the HTML landed; the
     * screen must not claim the page was updated when it was not.
     */
    private $html_store_failed = false;

    /**
     * Run a read on the primary server. MySQL named locks are per-connection
     * and replica reads can lag a write that just landed on the primary:
     * with a HyperDB/LudicrousDB read-splitting drop-in, a GET_LOCK routed
     * to a replica serializes against nothing, and a stored read taken
     * after the lock can still observe the pre-write value. Reads are
     * forced to the primary for the statement when the drop-in exposes its
     * switch; stock wpdb runs on a single server and is untouched. The
     * statement arrives as a closure so each caller keeps its
     * $wpdb->get_var($wpdb->prepare(...)) pair in one place — the security
     * sniffs (and readers) must see the prepare at the query it belongs to.
     *
     * The drop-ins differ in how the switch is exposed, so all three real
     * shapes are handled: LudicrousDB 5.2+ routes via
     * send_reads_to_primaries() (checked first — its deprecated
     * send_reads_to_masters() wrapper would raise a doing-it-wrong notice),
     * HyperDB via send_reads_to_masters() flipping an internal srtm flag,
     * and older drop-ins exposed the flag as a plain property.
     *
     * @param callable $statement Prepared read statement to run.
     * @return mixed Raw scalar result of the statement.
     */
    public static function on_primary(callable $statement)
    {
        global $wpdb;
        if (!is_object($wpdb)) {
            // wp-less embeds — the LPS import child processes load this
            // class with function doubles and no wpdb object at all — are
            // single-connection by definition: there is no replica routing
            // to bypass and no connection a statement could run on. Callers
            // already treat a null result as "no row found / trivially
            // acquired", so short-circuit instead of probing (a bare
            // property_exists() on null would fatal the whole process).
            return null;
        }
        $enable = null;
        $flag_property = null;
        if (self::db_exposes($wpdb, 'send_reads_to_primaries')) {
            $enable = 'send_reads_to_primaries';
            // LudicrousDB may expose the method without the like-named
            // property (the HyperDB lineage keeps the flag as `srtm`); fall
            // back so the finally-restore below has something real to save.
            $flag_property = property_exists($wpdb, 'send_reads_to_primaries') ? 'send_reads_to_primaries' : 'srtm';
        } elseif (self::db_exposes($wpdb, 'send_reads_to_masters')) {
            $enable = 'send_reads_to_masters';
            $flag_property = 'srtm';
        } elseif (property_exists($wpdb, 'send_reads_to_masters')) {
            $flag_property = 'send_reads_to_masters';
        }
        // Both drop-ins declare the flag property (as an array) before the
        // method sets it to true, so the pre-call value can always be saved.
        $saved = null === $flag_property || !isset($wpdb->{$flag_property})
            ? null
            : $wpdb->{$flag_property};
        try {
            if (null !== $enable) {
                $wpdb->{$enable}();
            } elseif (null !== $flag_property) {
                $wpdb->{$flag_property} = true;
            }
            return $statement();
        } finally {
            if (null !== $flag_property && null !== $saved) {
                $wpdb->{$flag_property} = $saved;
            }
        }
    }

    /**
     * True when the database object exposes the named routing switch. Kept
     * as a helper taking the method name as data: a literal method_exists()
     * on wpdb makes PHPStan treat the guarded call as always-false on the
     * base class and flag the branch as dead.
     *
     * @param object|null $db     Database object, usually $wpdb.
     * @param string      $method Routing switch method name.
     * @return bool
     */
    private static function db_exposes($db, $method)
    {
        return is_object($db) && method_exists($db, $method);
    }
    /**
     * Acquire the per-page HTML save lock shared with the visual editor and
     * the REST/MCP writers, so no two writers race the same raw meta. Returns
     * the lock name on success (release it with release_html_save_lock()) or
     * an empty string when another writer holds it. The wpdb test stub has no
     * dbh and returns null, which counts as acquired for unit tests.
     *
     * @param int $page_id Page the HTML belongs to.
     * @return string Lock name, or '' when not acquired.
     */
    public static function acquire_html_save_lock($page_id)
    {
        global $wpdb;
        // MySQL named locks are server-global and post IDs are only unique
        // per site, so the blog id joins the name: without it two subsites
        // saving their own page 42 serialize behind each other for no
        // reason (and the loser's save is dropped after the 5s wait). The
        // id comes from wpdb itself — get_current_blog_id() would need a
        // stub in every isolated test process, and wpdb::$blogid is always
        // current after switch_to_blog().
        $blog_id = isset($wpdb->blogid) ? (int) $wpdb->blogid : 0;
        $lock_name = 'metasync_html_save_' . $blog_id . '_' . (int) $page_id;
        $lock_result = self::on_primary(static function () use ($wpdb, $lock_name) {
            return $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock_name));
        });
        // A null result with no connection object at all is the unit-test
        // stub — trivially acquired. A null result from a real wpdb whose
        // query just failed (a dropped connection after template_redirect,
        // where check_connection() no longer dies) must NOT read as a held
        // lock: a SQL error means the lock was never taken, and treating it
        // as acquired would let two requests both "hold" it and interleave
        // raw-meta writes. last_error is read isset()-guarded because the
        // test stubs do not declare the property.
        $lock_acquired = null === $lock_result && empty($wpdb->dbh)
            ? ((isset($wpdb->last_error) && '' !== (string) $wpdb->last_error) ? 0 : 1)
            : (int) $lock_result;
        return 1 === $lock_acquired ? $lock_name : '';
    }

    /**
     * Release a lock acquired by acquire_html_save_lock(); safe to call with
     * an empty name (never acquired). Runs on the primary like the acquire,
     * because a named lock is only visible to the connection that took it.
     *
     * @param string $lock_name Lock name from acquire_html_save_lock().
     */
    public static function release_html_save_lock($lock_name)
    {
        global $wpdb;
        if ('' !== $lock_name) {
            self::on_primary(static function () use ($wpdb, $lock_name) {
                return $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
            });
        }
    }

    /**
     * Store a post meta row with the exact bytes given. update_post_meta()
     * fires hooks and is tried first, but core runs wp_unslash() inside
     * update_metadata(), so a value that was not request-slashed — REST and
     * MCP JSON payloads, file imports, or request shapes that arrive
     * pre-unslashed — silently loses backslashes (CSS escapes like "\f101").
     * When the read-back does not match, the row is repaired with a direct
     * write so every writer of the raw HTML meta stores byte-exact content.
     *
     * @param int    $post_id  Post the meta belongs to.
     * @param string $meta_key Meta key to write.
     * @param string $value    Exact bytes to store.
     * @return bool True when the stored value matches the given bytes.
     */
    public static function store_post_meta_exact($post_id, $meta_key, $value)
    {
        global $wpdb;

        if (!is_object($wpdb)) {
            // No wpdb object: this class is running inside a harness that
            // stubs the WP function layer with no storage behind it (the
            // LPS zip-import child processes). The wrapper IS the whole
            // storage layer there — there is no raw row to verify against
            // and no update_metadata() serialization semantics to defeat —
            // so store through it and report its result.
            $slashed = function_exists('wp_slash') ? wp_slash($value) : $value;
            if (wp_unslash($slashed) !== $value) {
                $slashed = $value;
            }
            return (bool) update_post_meta($post_id, $meta_key, $slashed);
        }

        $read_back = static function () use ($post_id, $wpdb, $meta_key) {
            // The verification read must observe the write this helper just
            // made: with a read-splitting drop-in, a replica still lagging
            // that write would report a mismatch and trigger a needless
            // repair pass (or a false failure), so the read is forced to the
            // primary exactly like the editor's save-path read.
            $raw = self::on_primary(static function () use ($wpdb, $post_id, $meta_key) {
                return $wpdb->get_var($wpdb->prepare(
                    "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id DESC LIMIT 1",
                    $post_id,
                    $meta_key
                ));
            });
            if (null === $raw && empty($wpdb->dbh)) {
                return (string) get_post_meta($post_id, $meta_key, true);
            }
            // The column may hold the SERIALIZED form of a string value that
            // merely looks like serialized data (update_metadata() runs
            // maybe_serialize()). Readers get the inner string back, so the
            // byte the comparison must use is the decoded one — comparing
            // the raw column made this helper "repair" a healthy double
            // encoding by overwriting it with the raw bytes, after which
            // every reader unserialized the page into an array.
            $decoded = maybe_unserialize($raw);
            return is_string($decoded) ? $decoded : (string) $raw;
        };

        // Slash the value for the API write so the FIRST write carries the
        // exact bytes: core runs wp_unslash() inside update_metadata(), and
        // handing it an unslashed value meant every backslash-carrying page
        // was first stored stripped — hooks and front-end reads observed the
        // corrupted bytes for the window before the repair, and a crash in
        // that window left them permanent. wp_slash() does not round-trip
        // NUL bytes, so the guard falls back to the raw value for those.
        $slashed = function_exists('wp_slash') ? wp_slash($value) : $value;
        if (wp_unslash($slashed) !== $value) {
            $slashed = $value;
        }
        update_post_meta($post_id, $meta_key, $slashed);
        if ($read_back() === (string) $value) {
            return true;
        }

        if (!empty($wpdb->dbh)) {
            // The repair writes the serialized form of the value, exactly
            // what update_metadata() would have stored for it: a value that
            // looks like serialized data must stay wrapped, or every reader
            // unserializes it into the wrong type.
            $stored_form = maybe_serialize($value);
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE post_id = %d AND meta_key = %s",
                $stored_form,
                $post_id,
                $meta_key
            ));
            if ($read_back() !== (string) $value) {
                // A read-back that still disagrees after the UPDATE means
                // either a replica-stale read (the row exists and already
                // matches) or a genuinely missing row. Inserting on the stale
                // case would mint a duplicate row on every save, so the row's
                // existence is confirmed before the insert — on the primary,
                // like every other verification read here.
                $meta_id = self::on_primary(static function () use ($wpdb, $post_id, $meta_key) {
                    return $wpdb->get_var($wpdb->prepare(
                        "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1",
                        $post_id,
                        $meta_key
                    ));
                });
                if (null === $meta_id) {
                    $wpdb->insert(
                        $wpdb->postmeta,
                        array('post_id' => $post_id, 'meta_key' => $meta_key, 'meta_value' => $stored_form),
                        array('%d', '%s', '%s')
                    );
                }
            }
            if (function_exists('wp_cache_delete')) {
                wp_cache_delete($post_id, 'post_meta');
            }
        }
        return $read_back() === (string) $value;
    }

    /**
     * Initialize the custom pages functionality
     */
    public function __construct()
    {
        // Add meta boxes for page editor (only on marked custom HTML pages)
        add_action('add_meta_boxes', array($this, 'add_custom_html_meta_box'));

        // Mark new pages as custom HTML pages when created from dashboard
        add_action('load-post-new.php', array($this, 'mark_new_custom_html_page'));

        // Save post meta
        add_action('save_post', array($this, 'save_custom_html_meta'), 10, 2);

        // Surface a dropped metabox save on the redirected edit screen
        add_filter('redirect_post_location', array($this, 'flag_html_lock_redirect'));
        add_action('admin_notices', array($this, 'print_html_lock_notice'));

        // Template redirect to serve raw HTML
        add_action('template_redirect', array($this, 'serve_raw_html'), 5);

        // Handle file uploads
        add_action('wp_ajax_metasync_upload_html', array($this, 'handle_html_upload'));

        // Add admin scripts and styles
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));

        // Clear this custom page's cache on save (custom HTML pages only)
        add_action('save_post', array($this, 'clear_page_cache'), 20, 2);

        // Slug, parent or trash change: also purge the old URL
        add_action('post_updated', array($this, 'purge_old_url_on_update'), 10, 3);

        // REST and MCP updates can change the HTML without firing save_post
        add_action('added_post_meta', array($this, 'purge_cache_on_html_meta'), 10, 3);
        add_action('updated_post_meta', array($this, 'purge_cache_on_html_meta'), 10, 3);
        add_action('deleted_post_meta', array($this, 'purge_cache_on_html_meta'), 10, 3);

        // Add custom column to pages list to identify HTML pages
        add_filter('manage_pages_columns', array($this, 'add_custom_html_column'));
        add_action('manage_pages_custom_column', array($this, 'render_custom_html_column'), 10, 2);

        // Initialize REST API endpoints
        $this->init_api();
    }

    /**
     * Initialize REST API endpoints
     */
    private function init_api()
    {
        require_once plugin_dir_path(__FILE__) . 'class-metasync-custom-pages-api.php';
        new Metasync_Custom_Pages_API();
    }

    /**
     * Mark new pages as custom HTML pages when created from dashboard
     */
    public function mark_new_custom_html_page()
    {
        // Check if this is a page being created
        if (isset($_GET['post_type']) && $_GET['post_type'] === 'page') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- core gates post-new.php, this only flags the new auto-draft
            // Check if the metasync_html_page parameter is set
            if (isset($_GET['metasync_html_page']) && $_GET['metasync_html_page'] === '1') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- core gates post-new.php, this only flags the new auto-draft
                // Set a flag in session or add a filter to mark this page on first save
                add_filter('wp_insert_post_data', array($this, 'flag_custom_html_page_on_insert'), 10, 2);
            }
        }
    }
    
    /**
     * Flag to mark the page as custom HTML page on first insert
     */
    public function flag_custom_html_page_on_insert($data, $postarr)
    {
        // Only mark if this is a new page (no ID yet)
        if (empty($postarr['ID'])) {
            // We'll use a transient to mark this page needs the flag
            // The transient will be checked in save_post
            set_transient('metasync_mark_as_html_page_' . get_current_user_id(), true, 60);
        }
        
        return $data;
    }
    
    /**
     * Add meta box for custom HTML upload/edit
     * Only shows on pages marked as custom HTML pages or new pages being created
     */
    public function add_custom_html_meta_box()
    {
        // Don't show meta box if user's role doesn't have plugin access
        if (!Metasync::current_user_has_plugin_access()) {
            return;
        }

        // Get all pages
        global $post;
        
        // Check if this is a marked custom HTML page
        $is_custom_html_page = get_post_meta($post->ID, self::META_IS_CUSTOM_HTML_PAGE, true) === '1';
        
        // OR check if this is a new page being created from dashboard (transient set)
        $transient_key = 'metasync_mark_as_html_page_' . get_current_user_id();
        $is_new_custom_page = get_transient($transient_key) ? true : false;
        
        // Show meta box if either condition is true
        if ($post && ($is_custom_html_page || $is_new_custom_page)) {
            add_meta_box(
                'metasync_custom_html',
                'Custom HTML Settings',
                array($this, 'render_custom_html_meta_box'),
                'page',
                'normal',
                'high'
            );
        }
    }

    /**
     * Render the custom HTML meta box
     */
    public function render_custom_html_meta_box($post)
    {
        // Add nonce for security
        wp_nonce_field('metasync_custom_html_nonce', 'metasync_custom_html_nonce');

        // Get current values
        $html_enabled = get_post_meta($post->ID, self::META_HTML_ENABLED, true);
        $html_content = get_post_meta($post->ID, self::META_HTML_CONTENT, true);
        $html_filename = get_post_meta($post->ID, self::META_HTML_FILENAME, true);
        
        // Debug: Check if content exists
        $content_length = strlen($html_content);
        $has_content = !empty($html_content);

        ?>
        <div class="metasync-custom-html-container">
            <div class="metasync-html-mode">
                <label>
                    <input type="checkbox" 
                           name="metasync_html_enabled" 
                           id="metasync_html_enabled" 
                           value="1" 
                           <?php checked($html_enabled, '1'); ?> />
                    <strong>Enable Raw HTML Mode</strong>
                    <span class="description">(When enabled, the page will display your custom HTML without theme styling)</span>
                </label>
            </div>

            <div id="metasync-html-controls" style="<?php echo $html_enabled ? '' : 'display:none;'; ?>">
                <hr style="margin: 20px 0;">
                
                <div class="metasync-html-upload">
                    <h3>Upload HTML File</h3>
                    <p class="description">Upload a complete HTML file (including &lt;html&gt;, &lt;head&gt;, and &lt;body&gt; tags)</p>
                    
                    <input type="file" 
                           name="metasync_html_file" 
                           id="metasync_html_file" 
                           accept=".html,.htm" 
                           class="metasync-file-input" />
                    
                    <?php if ($html_filename): ?>
                        <p class="current-file">
                            <strong>Current file:</strong> <?php echo esc_html($html_filename); ?>
                        </p>
                    <?php endif; ?>
                </div>

                <div class="metasync-html-editor" style="margin-top: 20px;">
                    <h3>Or Edit HTML Directly</h3>
                    <p class="description">Edit your HTML code directly in the editor below</p>
                    
                    <?php if ($has_content): ?>
                        <p style="padding: 10px; background: #d7f1e0; border-left: 4px solid #00a32a; margin-bottom: 10px;">
                            ✅ <strong>HTML Content Loaded:</strong> <?php echo number_format($content_length); ?> characters
                        </p>
                    <?php else: ?>
                        <p style="padding: 10px; background: #fff3cd; border-left: 4px solid #ffc107; margin-bottom: 10px;">
                            ℹ️ <strong>Tip:</strong> Upload an HTML file above or paste your HTML code in the editor below.
                        </p>
                    <?php endif; ?>
                    
                    <textarea name="metasync_html_content" 
                              id="metasync_html_content" 
                              class="large-text code" 
                              rows="20"
                              style="font-family: Consolas, Monaco, monospace; width: 100%;"><?php 
                              // Output HTML content - don't use esc_textarea as it might break large HTML
                              echo htmlspecialchars($html_content, ENT_QUOTES, 'UTF-8'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- htmlspecialchars(ENT_QUOTES) is the escaping call (esc_textarea equivalent for large HTML)
                    ?></textarea>
                </div>

                <div class="metasync-html-preview" style="margin-top: 15px;">
                    <button type="button" class="button button-secondary" id="metasync-preview-html">
                        Preview HTML
                    </button>
                    <span class="description">Preview your custom HTML page in a new window</span>
                </div>
            </div>

        </div>
        <?php
    }

    /**
     * Save custom HTML meta data
     */
    public function save_custom_html_meta($post_id, $post)
    {
        // Check if post object is valid and has post_type property
        if (!is_object($post) || !isset($post->post_type)) {
            return;
        }
        
        // Check if this is a page
        if ('page' !== $post->post_type) {
            return;
        }
        
        // Check if this is a new page created from Custom Pages dashboard
        $transient_key = 'metasync_mark_as_html_page_' . get_current_user_id();
        if (get_transient($transient_key)) {
            // Mark this page as a custom HTML page
            update_post_meta($post_id, self::META_IS_CUSTOM_HTML_PAGE, '1');
            // Delete the transient
            delete_transient($transient_key);
            // Auto-enable HTML mode for new custom HTML pages
            update_post_meta($post_id, self::META_HTML_ENABLED, '1');
        }
        
        // Only process HTML settings if this is a marked custom HTML page
        if (get_post_meta($post_id, self::META_IS_CUSTOM_HTML_PAGE, true) !== '1') {
            return;
        }

        // Verify nonce
        if (!isset($_POST['metasync_custom_html_nonce']) || 
            !wp_verify_nonce($_POST['metasync_custom_html_nonce'], 'metasync_custom_html_nonce')) {
            return;
        }

        // Check autosave
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        // Check permissions
        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        $html_enabled = isset($_POST['metasync_html_enabled']) ? '1' : '0';

        // Save HTML content. The enabled flag is written under the same lock
        // as the content it gates: flipping it first would leave the page
        // marked enabled while the save that carried the new content was
        // dropped by the lock, half-applying one editor action.
        if (isset($_POST['metasync_html_content'])) {
            // Share the visual editor's per-page advisory lock: both admin
            // writers update the same raw meta and must not race its hash check.
            $lock_name = self::acquire_html_save_lock($post_id);
            if ('' === $lock_name) {
                $this->html_lock_dropped = true;
                return;
            }

            // Don't sanitize HTML content - we trust admin users
            $html_content = wp_unslash($_POST['metasync_html_content']);
            $stored_ok = self::store_post_meta_exact($post_id, self::META_HTML_CONTENT, $html_content);
            if (!$stored_ok) {
                $this->html_store_failed = true;
                self::release_html_save_lock($lock_name);
                return;
            }
            update_post_meta($post_id, self::META_HTML_ENABLED, $html_enabled);
            self::release_html_save_lock($lock_name);
        } else {
            update_post_meta($post_id, self::META_HTML_ENABLED, $html_enabled);
        }

        // Handle file upload
        if (isset($_FILES['metasync_html_file']) && $_FILES['metasync_html_file']['size'] > 0) {
            $file = $_FILES['metasync_html_file'];
            
            // Validate file type
            $allowed_extensions = array('html', 'htm');
            $file_extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            
            if (in_array($file_extension, $allowed_extensions)) {
                $html_content = file_get_contents($file['tmp_name']);
                
                if ($html_content !== false && !empty($html_content)) {
                    $lock_name = self::acquire_html_save_lock($post_id);
                    if ('' === $lock_name) {
                        $this->html_lock_dropped = true;
                        return;
                    }
                    if (!self::store_post_meta_exact($post_id, self::META_HTML_CONTENT, $html_content)) {
                        $this->html_store_failed = true;
                        self::release_html_save_lock($lock_name);
                        return;
                    }
                    update_post_meta($post_id, self::META_HTML_FILENAME, sanitize_file_name($file['name']));
                    self::release_html_save_lock($lock_name);

                    // Set admin notice
                    add_action('admin_notices', function() use ($file) {
                        echo '<div class="notice notice-success is-dismissible">';
                        echo '<p><strong>Success!</strong> HTML file "' . esc_html($file['name']) . '" uploaded and saved.</p>';
                        echo '</div>';
                    });
                } else {
                    // File was empty or couldn't be read
                    add_action('admin_notices', function() use ($file) {
                        echo '<div class="notice notice-error is-dismissible">';
                        echo '<p><strong>Error:</strong> Could not read HTML file "' . esc_html($file['name']) . '". Please try again.</p>';
                        echo '</div>';
                    });
                }
            } else {
                // Invalid file type
                add_action('admin_notices', function() use ($file) {
                    echo '<div class="notice notice-error is-dismissible">';
                    echo '<p><strong>Error:</strong> Invalid file type. Only .html and .htm files are allowed.</p>';
                    echo '</div>';
                });
            }
        }
    }

    /**
     * Flag the post-save redirect when a metabox save was dropped because the
     * per-page HTML lock was held elsewhere. The notice itself cannot be
     * hooked from save_custom_html_meta(): save_post runs before the editor
     * redirects, and admin_notices for that request has already fired — the
     * query arg carries the fact to the request that renders the screen.
     *
     * @param string $location Redirect target.
     * @return string
     */
    public function flag_html_lock_redirect($location)
    {
        if ($this->html_lock_dropped) {
            $location = add_query_arg('metasync_html_lock_failed', '1', $location);
        }
        if ($this->html_store_failed) {
            $location = add_query_arg('metasync_html_store_failed', '1', $location);
        }
        return $location;
    }

    /**
     * Print the follow-up notice for a dropped metabox save. Without it the
     * screen shows "Page updated" while the submitted HTML was never stored.
     */
    public function print_html_lock_notice()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag set by this class on the save redirect
        if (isset($_GET['metasync_html_lock_failed'])) {
            echo '<div class="notice notice-error is-dismissible"><p><strong>'
                . esc_html__('Save skipped:', 'metasync') . '</strong> '
                . esc_html__('another HTML save was still in progress, so your changes were not stored. Please try again.', 'metasync')
                . '</p></div>';
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag set by this class on the save redirect
        if (isset($_GET['metasync_html_store_failed'])) {
            echo '<div class="notice notice-error is-dismissible"><p><strong>'
                . esc_html__('Save failed:', 'metasync') . '</strong> '
                . esc_html__('the HTML could not be stored reliably, so the page kept its previous content. Please try again.', 'metasync')
                . '</p></div>';
        }
    }

    /**
     * Serve raw HTML content instead of WordPress template
     * 
     * This function intercepts the WordPress template loading process and serves
     * raw HTML content directly. It's fully compatible with OTTO, which fetches
     * the raw HTML, enhances it with SEO metadata, and serves the optimized version.
     * 
     * @since 1.0.0
     */
    public function serve_raw_html()
    {
        // Only process single page requests
        if (!is_page()) {
            return;
        }

        global $post;
        
        // Verify post object exists
        if (!$post || !isset($post->ID)) {
            return;
        }
        
        // Check if raw HTML mode is enabled for this page
        $html_enabled = get_post_meta($post->ID, self::META_HTML_ENABLED, true);
        
        if ($html_enabled !== '1') {
            return; // Use normal WordPress template
        }
        
        /**
         * OTTO COMPATIBILITY:
         * 
         * When OTTO is enabled and processing a page, it:
         * 1. Makes an internal wp_remote_get() request with ?is_otto_page_fetch=1
         * 2. Receives the raw HTML from this function
         * 3. Processes it (adds meta tags, schema, AI enhancements)
         * 4. Serves the enhanced HTML to the end-user
         * 
         * This ensures both custom HTML design AND OTTO's SEO features work together.
         */
        # Same three-signal detection as the render strategy: a redirect that
        # rebuilds the URL strips the query parameter, and the followed hop would
        # otherwise be mistaken for a visitor request and emit cache headers into
        # OTTO's internal fetch.
        # @phpstan-ignore-next-line function.alreadyNarrowedType
        $has_fetch_detector = class_exists('Metasync_Otto_Render_Strategy') && method_exists('Metasync_Otto_Render_Strategy', 'is_internal_fetch');

        $is_otto_fetch = $has_fetch_detector
            ? Metasync_Otto_Render_Strategy::is_internal_fetch()
            : (isset($_GET['is_otto_page_fetch']) && $_GET['is_otto_page_fetch'] === '1'); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only per-request flag to skip cache headers

        // Permission check for draft/pending pages
        if ($post->post_status !== 'publish') {
            // Allow preview for users with edit permissions
            if (!current_user_can('edit_post', $post->ID)) {
                wp_die(
                    esc_html__('You do not have permission to view this page.', 'metasync'),
                    403
                );
            }
        }

        // Password-protected pages must never leak their raw HTML to visitors
        // who do not have the password. Fall through to the normal WordPress
        // template, which renders the password form via the_content() until the
        // visitor submits the correct password (post password cookie check is
        // done inside post_password_required()).
        if (post_password_required($post)) {
            return;
        }

        // Retrieve HTML content
        $html_content = get_post_meta($post->ID, self::META_HTML_CONTENT, true);

        // Handle empty content gracefully
        if (empty($html_content)) {
            $message = current_user_can('edit_post', $post->ID)
                ? 'No HTML content available for this page. Please edit the page and add HTML content.'
                : 'This page is not yet available.';
                
            wp_die(
                esc_html($message),
                404
            );
        }

        // Set proper headers for HTML content
        header('Content-Type: text/html; charset=utf-8');
        
        // Cache control headers (prevent caching of preview/draft pages).
        //
        // Nothing is emitted on OTTO's internal fetch: that response is consumed by the
        // plugin itself and is never served to a visitor or stored under the public URL,
        // so a cache header there is meaningless. It is also actively harmful now — the
        // HTTP render path reads the internal response's Cache-Control as a "this page
        // declared itself uncacheable" signal, so emitting one here would mark every
        // custom page uncacheable and remove host caching for the whole feature.
        if (!$is_otto_fetch) {
            if ($post->post_status !== 'publish') {
                header('Cache-Control: no-cache, must-revalidate, max-age=0');
                header('Pragma: no-cache');
            } else {
                // Allow caching for published pages (CDN friendly)
                header('Cache-Control: private, max-age=3600');
            }
        }
        
        // Output raw HTML and stop WordPress processing
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw HTML is intentional
        echo $html_content;
        exit;
    }

    /**
     * Handle AJAX HTML file upload
     * 
     * Validates and processes HTML file uploads via AJAX
     * 
     * @since 1.0.0
     */
    public function handle_html_upload()
    {
        // Verify nonce for security
        check_ajax_referer('metasync_upload_html', 'nonce');

        // Check user permissions
        if (!current_user_can('edit_posts')) {
            wp_send_json_error(array(
                'message' => esc_html__('Insufficient permissions to upload files.', 'metasync')
            ));
        }

        // Uploading raw HTML requires the unfiltered_html capability
        if (!current_user_can('unfiltered_html')) {
            wp_send_json_error(array(
                'message' => esc_html__('You do not have permission to upload unfiltered HTML content.', 'metasync')
            ));
        }

        // Verify file was uploaded
        if (!isset($_FILES['html_file']) || empty($_FILES['html_file']['tmp_name'])) {
            wp_send_json_error(array(
                'message' => esc_html__('No file uploaded. Please select an HTML file.', 'metasync')
            ));
        }

        $file = $_FILES['html_file'];
        
        // Validate file type
        $allowed_extensions = array('html', 'htm');
        $file_ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        
        if (!in_array($file_ext, $allowed_extensions, true)) {
            wp_send_json_error(array(
                'message' => sprintf(
                    /* translators: %s: list of allowed file extensions. */
                    esc_html__('Invalid file type. Only %s files are allowed.', 'metasync'),
                    implode(', ', $allowed_extensions)
                )
            ));
        }
        
        // Check file size (max 10MB)
        $max_size = 10 * 1024 * 1024; // 10MB in bytes
        if ($file['size'] > $max_size) {
            wp_send_json_error(array(
                'message' => esc_html__('File is too large. Maximum size is 10MB.', 'metasync')
            ));
        }

        // Validate upload error
        if ($file['error'] !== UPLOAD_ERR_OK) {
            wp_send_json_error(array(
                'message' => esc_html__('File upload failed. Please try again.', 'metasync')
            ));
        }

        // Read file contents
        $html_content = @file_get_contents($file['tmp_name']);
        
        if ($html_content === false || empty($html_content)) {
            wp_send_json_error(array(
                'message' => esc_html__('Could not read file contents. Please verify the file is valid.', 'metasync')
            ));
        }

        // Clean up temp file
        @wp_delete_file($file['tmp_name']);

        // Return success with content
        wp_send_json_success(array(
            'content' => $html_content,
            'filename' => sanitize_file_name($file['name']),
            'size' => size_format($file['size'])
        ));
    }

    /**
     * Enqueue admin assets
     */
    public function enqueue_admin_assets($hook)
    {
        global $post_type, $post;
        
        if ('page' !== $post_type) {
            return;
        }
        
        // Only enqueue on custom HTML pages
        if ($post) {
            $is_custom_html_page = get_post_meta($post->ID, self::META_IS_CUSTOM_HTML_PAGE, true) === '1';
            $transient_key = 'metasync_mark_as_html_page_' . get_current_user_id();
            $is_new_custom_page = get_transient($transient_key) ? true : false;
            
            if (!$is_custom_html_page && !$is_new_custom_page) {
                return; // Not a custom HTML page, don't load assets
            }
        }

        // Enqueue CodeMirror for syntax highlighting
        $cm_settings = wp_enqueue_code_editor(array('type' => 'text/html'));
        
        // Check if CodeMirror loaded successfully
        if ($cm_settings === false) {
            return;
        }
        
        // Enqueue custom scripts for enhanced editor
        wp_enqueue_script(
            'metasync-custom-pages-editor',
            plugin_dir_url(__FILE__) . 'js/custom-pages-editor.js',
            array('jquery', 'code-editor'),
            '1.0.2', // Fixed: CodeMirror now syncs content to textarea before save
            true
        );
        
        // Pass CodeMirror settings to our script
        wp_localize_script(
            'metasync-custom-pages-editor',
            'metasyncCustomPagesSettings',
            array(
                'codeEditorSettings' => $cm_settings,
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('metasync_upload_html')
            )
        );
        
        // Enqueue custom styles
        wp_enqueue_style(
            'metasync-custom-pages-editor',
            plugin_dir_url(__FILE__) . 'css/custom-pages-editor.css',
            array(),
            '1.0.0'
        );
    }

    /**
     * Purge a custom HTML page's own URL when it is saved.
     *
     * Only MetaSync custom HTML pages are handled. Ordinary pages are left to
     * the cache plugin's own save handling. The whole site is never purged.
     *
     * @param int          $post_id Post ID.
     * @param WP_Post|null $post    Post object (hooks can pass anything).
     * @return void
     */
    public function clear_page_cache($post_id, $post)
    {
        if (!($post instanceof WP_Post) || 'page' !== $post->post_type) {
            return;
        }
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id) || 'auto-draft' === $post->post_status) {
            return;
        }
        if (!self::is_custom_html_page($post_id)) {
            return;
        }
        self::purge_page_url($post_id, (string) get_permalink($post));
    }

    /**
     * When a custom HTML page's URL changes (slug, parent or trash), also
     * purge the URL it was served at before.
     *
     * @param int          $post_id     Post ID.
     * @param WP_Post|null $post_after  Post after the update.
     * @param WP_Post|null $post_before Post before the update.
     * @return void
     */
    public function purge_old_url_on_update($post_id, $post_after, $post_before)
    {
        if (!($post_after instanceof WP_Post) || !($post_before instanceof WP_Post) || 'page' !== $post_after->post_type) {
            return;
        }
        if (!self::is_custom_html_page($post_id)) {
            return;
        }
        $old_url = (string) get_permalink($post_before);
        if ($old_url !== '' && $old_url !== (string) get_permalink($post_after)) {
            self::purge_page_url($post_id, $old_url);
        }
    }

    /**
     * Purge a page's URL when its custom HTML changes through a direct meta
     * write. REST and MCP updates do this without firing save_post.
     *
     * @param int|array $meta_id   Meta ID(s). Unused.
     * @param int       $object_id Post ID.
     * @param string    $meta_key  Meta key.
     * @return void
     */
    public function purge_cache_on_html_meta($meta_id, $object_id, $meta_key)
    {
        if (!in_array($meta_key, array(self::META_HTML_CONTENT, self::META_HTML_ENABLED), true)) {
            return;
        }
        $post = get_post($object_id);
        if (!($post instanceof WP_Post) || 'page' !== $post->post_type || 'auto-draft' === $post->post_status) {
            return;
        }
        self::purge_page_url((int) $object_id, (string) get_permalink($post));
    }

    /**
     * Whether a page is a MetaSync custom HTML page.
     *
     * @param int $post_id Post ID.
     * @return bool
     */
    private static function is_custom_html_page($post_id)
    {
        return get_post_meta($post_id, self::META_IS_CUSTOM_HTML_PAGE, true) === '1'
            || get_post_meta($post_id, self::META_HTML_ENABLED, true) === '1';
    }

    /**
     * Purge one URL of a page.
     *
     * Not deduplicated: a REST or MCP update can save the post and then write
     * the HTML meta, and the purge after the meta write is the one that
     * matters. A save costs at most a few single-URL purges.
     *
     * @param int    $post_id Post ID.
     * @param string $url     URL to purge.
     * @return void
     */
    private static function purge_page_url($post_id, $url)
    {
        wp_cache_delete($post_id, 'posts');
        wp_cache_delete($post_id, 'post_meta');

        if ($url === '') {
            return;
        }
        Metasync_Cache_Purge::purge_single_url($url);
    }

    /**
     * Get all custom HTML pages (pages marked as custom HTML pages)
     */
    public static function get_custom_pages($args = array())
    {
        $defaults = array(
            'post_type'      => 'page',
            'post_status'    => array('publish', 'draft', 'pending'),
            'posts_per_page' => -1,
            'orderby'        => 'title',
            'order'          => 'ASC',
            'meta_query'     => array(
                array(
                    'key'     => self::META_IS_CUSTOM_HTML_PAGE,
                    'value'   => '1',
                    'compare' => '='
                )
            )
        );

        $args = wp_parse_args($args, $defaults);
        return get_posts($args);
    }
    
    /**
     * Add custom column to pages list
     */
    public function add_custom_html_column($columns)
    {
        $new_columns = array();
        
        foreach ($columns as $key => $value) {
            $new_columns[$key] = $value;
            
            // Add our column after the title
            if ($key === 'title') {
                $new_columns['metasync_html'] = '🌐 HTML Mode';
            }
        }
        
        return $new_columns;
    }
    
    /**
     * Render custom column content
     */
    public function render_custom_html_column($column, $post_id)
    {
        if ($column === 'metasync_html') {
            $is_custom_html_page = get_post_meta($post_id, self::META_IS_CUSTOM_HTML_PAGE, true);
            $html_enabled = get_post_meta($post_id, self::META_HTML_ENABLED, true);
            
            if ($is_custom_html_page === '1' && $html_enabled === '1') {
                echo '<span style="display:inline-block;padding:3px 8px;background:#2271b1;color:#fff;border-radius:3px;font-size:11px;font-weight:600;">RAW HTML</span>';
            } elseif ($is_custom_html_page === '1') {
                echo '<span style="display:inline-block;padding:3px 8px;background:#999;color:#fff;border-radius:3px;font-size:11px;font-weight:600;">HTML PAGE</span>';
            } else {
                echo '<span style="color:#999;">—</span>';
            }
        }
    }

    /**
     * Get custom page URL
     */
}

