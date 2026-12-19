<?php
/**
 * MetaSync HTML Visual Editor
 *
 * Provides a visual editing interface for raw HTML pages with:
 * - Click to edit text
 * - Color picker for backgrounds/colors
 * - Image uploader
 * - Drag and drop reordering
 * - Live preview
 *
 * @package    Metasync
 * @subpackage Metasync/admin
 * @since      2.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class Metasync_HTML_Visual_Editor
{
    /**
     * Pinned version of the bundled GrapesJS core.
     *
     * @var string
     */
    const GRAPESJS_VERSION = '0.21.7';

    /**
     * Pinned version of the bundled grapesjs-blocks-basic plugin.
     *
     * Releases before 1.0.0 registered themselves by calling
     * grapesjs.plugins.add('gjs-blocks-basic'); 1.0.x only exposes a UMD
     * export, so the editor passes the plugin by reference rather than by
     * that legacy global name.
     *
     * @var string
     */
    const GRAPESJS_BLOCKS_BASIC_VERSION = '1.0.2';

    /**
     * Meta key marking a page as a Landing Page Studio (LPS) ZIP import.
     *
     * Mirrors Metasync_Custom_Pages::META_LPS_IMPORT. The literal is used here
     * for the same reason includes/class-metasync-seo-suite.php does: this
     * class is loaded by the admin bootstrap, which does not guarantee the
     * Custom Pages class is present, and a guard that reads the marker must
     * never be skipped just because a class failed to load.
     *
     * @var string
     */
    const META_LPS_IMPORT = '_metasync_lps_import';

    /**
     * Plugin name
     *
     * @var string
     */
    private $plugin_name;

    /**
     * Plugin version
     *
     * @var string
     */
    private $version;

    /**
     * Initialize the class
     *
     * @param string $plugin_name Plugin name
     * @param string $version Plugin version
     */
    public function __construct($plugin_name, $version)
    {
        $this->plugin_name = $plugin_name;
        $this->version = $version;
    }

    /**
     * Register hooks
     */
    public function init()
    {
        // Add "Edit HTML" button to post row actions
        add_filter('post_row_actions', array($this, 'add_edit_html_button'), 10, 2);
        add_filter('page_row_actions', array($this, 'add_edit_html_button'), 10, 2);

        // Add admin menu page for the editor
        add_action('admin_menu', array($this, 'add_editor_page'));

        // Enqueue editor assets during the normal asset phase so stylesheets
        // land in <head> rather than being flushed late from the page body.
        add_action('admin_enqueue_scripts', array($this, 'maybe_enqueue_editor_assets'));

        // Register AJAX handlers
        add_action('wp_ajax_metasync_save_html', array($this, 'ajax_save_html'));
        add_action('wp_ajax_metasync_upload_image', array($this, 'ajax_upload_image'));
    }

    /**
     * Admin page slug for the visual editor.
     *
     * @return string
     */
    private function get_editor_page_slug()
    {
        return Metasync_Admin::$page_slug . '-html-editor';
    }

    /**
     * Enqueue the editor assets when the current request is the editor page.
     *
     * Keyed on the request rather than on the hook suffix because the editor is
     * registered as a hidden submenu page, so its generated suffix is not
     * stable to match against.
     */
    public function maybe_enqueue_editor_assets()
    {
        $page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check to enqueue editor assets

        if ($page !== $this->get_editor_page_slug()) {
            return;
        }

        if (!current_user_can('edit_pages')) {
            return;
        }

        $this->enqueue_editor_assets();
    }

    /**
     * Whether a page is a Landing Page Studio import.
     *
     * LPS pages are owned by the importer: a re-import replaces their stored
     * HTML wholesale, and they are always complete documents. Visual editing
     * them would both destroy the document and put the page out of sync with
     * the project it was imported from, so they are excluded from this editor
     * entirely rather than merely blocked at save.
     *
     * @param int $post_id Page being inspected.
     * @return bool
     */
    public static function is_lps_page($post_id)
    {
        return get_post_meta($post_id, self::META_LPS_IMPORT, true) === '1';
    }

    /**
     * Whether stored HTML carries content the visual canvas cannot round-trip.
     *
     * GrapesJS builds body fragments. Handing it anything document-level makes
     * it parse what it can and discard the rest, and the editor then saves that
     * reduced result over the original — so the loss happens when the page is
     * parsed into the canvas, before the user edits anything.
     *
     * Two classes of content are unsafe:
     *
     * - Document structure (doctype, <html>, <head>): dropped outright,
     *   because a fragment builder has nowhere to put it.
     * - Scripts: dropped even inside an otherwise ordinary body fragment, so a
     *   check limited to document structure would still let a scripted page
     *   lose its behaviour silently.
     *
     * <body> is the exception that has to be judged on its attributes. The
     * canvas emits a bare <body> wrapper around everything it serializes, so
     * treating the element itself as unsafe would make every page this editor
     * saves lock itself out of the editor on the next visit. What the canvas
     * does destroy is the element's attributes — a class, inline style, a data
     * attribute a script or stylesheet depends on — so an opening <body> tag
     * is unsafe when it carries any.
     *
     * With one exception of its own: styling the body in the Styles panel
     * makes GrapesJS mint an id for it (`<body id="ir4h">`) purely so its
     * generated stylesheet has something to target. That id is the editor's
     * own bookkeeping, not authored content, and refusing it would lock a page
     * out of the editor the first time anyone edited a style — the very thing
     * the bare-wrapper allowance exists to prevent.
     *
     * Detection is deliberately a scan for opening tags rather than a parse:
     * the question is only whether unsupported constructs are present, and a
     * malformed document must answer yes as readily as a well-formed one.
     *
     * @param mixed $html Stored page HTML. Typed loosely because post meta can
     *                    come back as false when absent, or as an array from a
     *                    corrupted row, and neither is an unsafe document.
     * @param array $comment_spans Optional collector: every comment is
     *                    appended as array{0: int offset, 1: int end} so the
     *                    managed-CSS block logic can require its markers to be
     *                    real comment tokens rather than text inside an
     *                    attribute value. Unchanged for callers that omit it.
     * @return array<int, array{name: string, closing: bool, raw: string, offset: int, attr_names: string[], handler_attr: bool}>|null
     */
    public static function scan_document($html, array &$comment_spans = array())
    {
        if (!is_string($html)) {
            return array();
        }
        $tokens = array();
        $length = strlen($html);
        // <style> and friends are raw text only in HTML content. Inside SVG
        // or MathML foreign content they are ordinary markup whose children
        // are live elements — and a linear scanner cannot count where the
        // browser's foreign content really ends: a mismatched closer
        // (</math> inside <svg>) is ignored by the tree builder, and
        // integration points and breakout tags hand parsing back to HTML
        // mid-tree. Once any non-self-closed <svg>/<math> has opened, the
        // two readings of a later raw-text name only agree when its content
        // holds no '<' (checked below); anything richer is refused instead
        // of tracking a depth the browser does not actually follow.
        $foreign_seen = false;
        for ($offset = 0; $offset < $length; $offset++) {
            if ('<' !== $html[$offset]) {
                continue;
            }
            // HTML tokenizer rule: '<' opens markup only before a letter,
            // '/', '!' or '?'. Anything else is prose text; letting it into
            // the tag scan lets an apostrophe there swallow every later '>'
            // until the next apostrophe, hiding the markup between them from
            // every guard that reads these tokens.
            $after = $html[$offset + 1] ?? '';
            if ('/' !== $after && '!' !== $after && '?' !== $after && !preg_match('/[a-z]/i', $after)) {
                continue;
            }
            if (substr($html, $offset, 4) === '<!--') {
                // Comments also close at '--!>' and at the abrupt '<!-->'
                // '<!--->' forms; honouring only '-->' would treat markup
                // hidden after those as comment text the browser still runs.
                $comment_start = $offset;
                $next = $html[$offset + 4] ?? '';
                $next_two = $html[$offset + 5] ?? '';
                if ('>' === $next) {
                    $comment_spans[] = array($comment_start, $offset + 5);
                    $offset += 4;
                    continue;
                }
                if ('-' === $next && '>' === $next_two) {
                    $comment_spans[] = array($comment_start, $offset + 6);
                    $offset += 5;
                    continue;
                }
                $end = strpos($html, '-->', $offset + 4);
                $bang = strpos($html, '--!>', $offset + 4);
                if (false === $end || (false !== $bang && $bang < $end)) {
                    $end = $bang;
                }
                if (false === $end) {
                    return null;
                }
                $offset = '!' === ($html[$end + 2] ?? '') ? $end + 3 : $end + 2;
                $comment_spans[] = array($comment_start, $offset + 1);
                continue;
            }
            $is_doctype = 0 === strcasecmp(substr($html, $offset, 9), '<!doctype');
            if ($foreign_seen && 0 === strcasecmp(substr($html, $offset, 9), '<![cdata[')) {
                // In foreign content the browser ends a CDATA section at
                // ']]>', not at the first '>' the bogus-comment rule below
                // would use. Markup between those two readings is live to
                // the browser and invisible here, so refuse the document.
                return null;
            }
            $slash_bogus = '/' === $after && !preg_match('/[a-z]/i', $html[$offset + 2] ?? '');
            if (('!' === $after && !$is_doctype) || '?' === $after || $slash_bogus) {
                // Bogus comments: the browser ends them at the first '>' and
                // never parses their content as markup, so neither may the
                // scanner — a quote inside must not swallow what follows.
                $bogus_end = strpos($html, '>', $offset + 2);
                if (false === $bogus_end) {
                    return null;
                }
                $offset = $bogus_end;
                continue;
            }
            if ($is_doctype) {
                $gt = strpos($html, '>', $offset + 9);
                if (false === $gt) {
                    return null;
                }
                $tokens[] = array('name' => 'doctype', 'closing' => false, 'raw' => substr($html, $offset, $gt - $offset + 1), 'offset' => $offset, 'attr_names' => array(), 'handler_attr' => false);
                $offset = $gt;
                continue;
            }
            $tag = self::parse_html_tag($html, $offset);
            if (null === $tag) {
                // An unterminated tag or quote is malformed input; fail closed
                // rather than return the tokens so far, which would silently
                // drop everything after it from every guard that reads them.
                return null;
            }
            $name = $tag['name'];
            if (('svg' === $name || 'math' === $name) && !$tag['closing'] && !$tag['self_closing']) {
                $foreign_seen = true;
            }
            $tokens[] = array('name' => $name, 'closing' => $tag['closing'], 'raw' => $tag['raw'], 'offset' => $offset, 'attr_names' => $tag['attr_names'], 'attr_values' => $tag['attr_values'], 'handler_attr' => $tag['handler_attr']);
            $offset = $tag['end'];
            if ($tag['closing']) {
                continue;
            }
            if (!$foreign_seen && 'plaintext' === $name) {
                // Everything after <plaintext> is text to the browser.
                break;
            }
            if ($foreign_seen && (self::is_raw_text_element($name) || 'plaintext' === $name)) {
                // The browser hands parsing back to the HTML rules inside
                // SVG/MathML integration points (foreignObject, desc, title,
                // mi/mtext, …) and on HTML breakout tags, where these names
                // ARE raw text again; everywhere else in foreign content the
                // same name is ordinary markup. The raw-text reading and the
                // markup reading place no element boundary inside the content
                // when it contains no '<' — that case is safe to skip over.
                // Richer content could hide live elements from every guard,
                // and <plaintext> never ends at all, so both fail closed.
                if ('plaintext' === $name) {
                    return null;
                }
                // The close-tag start (not its '>') bounds the '<'-free check:
                // the close tag's own '<' must not count as content.
                $close_start = self::find_raw_text_close_start($html, $tag['end'] + 1, $name);
                if (null === $close_start) {
                    return null;
                }
                if (false !== ($lt = strpos($html, '<', $tag['end'] + 1)) && $lt < $close_start) {
                    return null;
                }
                $close_tag = self::parse_html_tag($html, $close_start);
                if (null === $close_tag) {
                    return null;
                }
                $offset = $close_tag['end'];
            }
            if (!$foreign_seen && self::is_raw_text_element($name)) {
                $raw_end = self::find_raw_text_end($html, $tag['end'] + 1, $name);
                if (null === $raw_end) {
                    return null;
                }
                $offset = $raw_end;
            }
        }
        return $tokens;
    }

    /**
     * ASCII whitespace per the HTML spec. Kept as an explicit set because
     * regex \s differs between PHP (ASCII) and JavaScript (Unicode, includes
     * U+00A0), and the two tokenizers must agree byte-for-byte on where a
     * tag name or an unquoted attribute value ends. Vertical tab (0x0B) is
     * deliberately absent: no HTML tokenizer state treats it as whitespace,
     * so after '=' the browser reads it as the first byte of an unquoted
     * value — treating it as a gap let a quote there swallow live markup.
     */
    const TAG_WHITESPACE = " \t\n\r\f";

    /**
     * Elements whose content the HTML tokenizer treats as text in HTML
     * content. Markup written inside them never executes, so the scanner
     * must skip to their real end tag instead of tokenizing it. The parser
     * only enters these states outside SVG/MathML foreign content, hence
     * the depth gate at the call site. <script> is in the set for structure
     * only: its start tag is emitted (and flagged) before the skip.
     *
     * @param string $name Lowercase tag name.
     * @return bool
     */
    private static function is_raw_text_element($name)
    {
        return in_array($name, array('title', 'textarea', 'style', 'xmp', 'iframe', 'noembed', 'noframes', 'noscript', 'script'), true);
    }

    /**
     * Parse one tag from $html starting at '<'.
     *
     * A small state machine over the spec's attribute states: a quote opens
     * a value only right after '=', a solidus separates attributes (and
     * self-closes only when '>' follows immediately — a slash inside an
     * unquoted value is part of that value, so <svg id=x/> stays open).
     *
     * @param string $html Document being scanned.
     * @param int    $start Offset of the '<'.
     * @return array{name: string, closing: bool, self_closing: bool, raw: string, end: int, attr_names: string[], attr_values: array<string, string>, handler_attr: bool}|null Null on an unterminated tag or quote.
     */
    private static function parse_html_tag($html, $start)
    {
        $length = strlen($html);
        $pos = $start + 1;
        $closing = false;
        if ('/' === ($html[$pos] ?? '')) {
            $closing = true;
            $pos++;
        }
        $name_start = $pos;
        while ($pos < $length) {
            $char = $html[$pos];
            if ('>' === $char || '/' === $char || false !== strpos(self::TAG_WHITESPACE, $char)) {
                break;
            }
            $pos++;
        }
        if ($pos >= $length) {
            return null;
        }
        $name = strtolower(substr($html, $name_start, $pos - $name_start));
        if ('' === $name) {
            return null;
        }
        $attr_names = array();
        $attr_values = array();
        $handler_attr = false;
        $self_closing = false;
        while ($pos < $length) {
            $char = $html[$pos];
            if ('>' === $char) {
                break;
            }
            if ('/' === $char) {
                $self_closing = '>' === ($html[$pos + 1] ?? '');
                $pos++;
                continue;
            }
            if (false !== strpos(self::TAG_WHITESPACE, $char)) {
                $pos++;
                continue;
            }
            $attr_start = $pos;
            if ('=' === $html[$pos]) {
                // Spec: an '=' where an attribute name should start begins
                // a name that includes it (unexpected-equals-sign-before-
                // attribute-name). Consuming it as the value separator
                // instead let a following quote swallow real markup —
                // <p ="x><img onerror=…>"> parsed the img as attribute text.
                $pos++;
            }
            while ($pos < $length) {
                $char = $html[$pos];
                if ('>' === $char || '/' === $char || '=' === $char || false !== strpos(self::TAG_WHITESPACE, $char)) {
                    break;
                }
                $pos++;
            }
            $attr_name = strtolower(substr($html, $attr_start, $pos - $attr_start));
            if ('' !== $attr_name) {
                $attr_names[] = $attr_name;
                // Event handlers are refused from the name itself, so a
                // valueless handler (`<div onclick>`) and one carrying a
                // value are flagged alike; GrapesJS drops every attribute
                // whose name starts with "on" either way.
                if (!$handler_attr && 1 === preg_match('/^on/', $attr_name)) {
                    $handler_attr = true;
                }
            }
            // Optional whitespace may sit between an attribute name and its
            // '=' — onload = "x" is one attribute, not onload plus a stray
            // value, and the handler linkage must survive the gap.
            while ($pos < $length && false !== strpos(self::TAG_WHITESPACE, $html[$pos])) {
                $pos++;
            }
            if ('=' !== ($html[$pos] ?? '')) {
                continue;
            }
            $pos++;
            while ($pos < $length && false !== strpos(self::TAG_WHITESPACE, $html[$pos])) {
                $pos++;
            }
            $quote = $html[$pos] ?? '';
            if ("'" === $quote || '"' === $quote) {
                $pos++;
                $value_end = strpos($html, $quote, $pos);
                if (false === $value_end) {
                    return null;
                }
                if ('' !== $attr_name) {
                    // Duplicate attributes: the HTML parser keeps the FIRST
                    // occurrence and drops the rest, so the value map must
                    // too — the scheme guard reads this map, and keeping the
                    // last value would let a dangerous first href hide
                    // behind a benign second one.
                    if (!array_key_exists($attr_name, $attr_values)) {
                        $attr_values[$attr_name] = substr($html, $pos, $value_end - $pos);
                    }
                }
                $pos = $value_end + 1;
            } else {
                $value_start = $pos;
                while ($pos < $length) {
                    $char = $html[$pos];
                    if ('>' === $char || false !== strpos(self::TAG_WHITESPACE, $char)) {
                        break;
                    }
                    $pos++;
                }
                if ('' !== $attr_name) {
                    // First occurrence wins — see the quoted-value branch.
                    if (!array_key_exists($attr_name, $attr_values)) {
                        $attr_values[$attr_name] = substr($html, $value_start, $pos - $value_start);
                    }
                }
            }
        }
        if ($pos >= $length) {
            return null;
        }
        return array(
            'name' => $name,
            'closing' => $closing,
            'self_closing' => $self_closing,
            'raw' => substr($html, $start, $pos - $start + 1),
            'end' => $pos,
            'attr_names' => $attr_names,
            'attr_values' => $attr_values,
            'handler_attr' => $handler_attr,
        );
    }

    /**
     * Offset of the '<' that starts the first browser-honoured end tag for a
     * raw-text element at or after $from. The end tag must be followed by
     * '>', '/' or whitespace (so </stylex> does not close <style>).
     *
     * @param string $html Document being scanned.
     * @param int    $from Offset to start searching at.
     * @param string $name Lowercase element name.
     * @return int|null Close-tag '<' offset, or null when none is honoured.
     */
    private static function find_raw_text_close_start($html, $from, $name)
    {
        $needle = '</' . $name;
        $needle_len = strlen($needle);
        $at = $from;
        while (false !== ($at = stripos($html, $needle, $at))) {
            $next = $html[$at + $needle_len] ?? "\0";
            if ('>' === $next || '/' === $next || false !== strpos(self::TAG_WHITESPACE, $next)) {
                return $at;
            }
            $at += $needle_len;
        }
        return null;
    }

    /**
     * Offset of the '>' that ends the first browser-honoured end tag for a
     * raw-text element at or after $from.
     *
     * The end tag is matched with the attribute state machine because it may
     * carry attributes, and it may be spelled with any case.
     *
     * @param string $html Document being scanned.
     * @param int    $from Offset just past the raw-text start tag.
     * @param string $name Lowercase element name.
     * @return int|null Offset of the end tag's '>', or null when unterminated.
     */
    private static function find_raw_text_end($html, $from, $name)
    {
        $at = self::find_raw_text_close_start($html, $from, $name);
        if (null === $at) {
            return null;
        }
        $end_tag = self::parse_html_tag($html, $at);
        return null === $end_tag ? null : $end_tag['end'];
    }

    /**
     * Whether a tag carries a URL attribute whose scheme executes script.
     *
     * The endpoint refuses active content (scripts, handlers, srcdoc), and a
     * javascript:/vbscript: URL or a data:text/html frame is exactly that.
     * The check runs on the entity-DECODED value with whitespace and control
     * bytes stripped, because that is what the browser resolves:
     * href="&#106;avascript:…" and href="jav&#x0A;ascript:…" both execute.
     *
     * @param array $token Token from scan_document().
     * @return bool
     */
    private static function token_has_active_url_scheme(array $token)
    {
        if ($token['closing'] || empty($token['attr_values']) || !is_array($token['attr_values'])) {
            return false;
        }
        $url_attrs = array('href', 'src', 'action', 'formaction', 'data', 'xlink:href', 'poster', 'background', 'cite', 'longdesc', 'usemap', 'srcset', 'ping', 'values');
        // SVG animation elements retarget a URL attribute through their
        // SMIL payloads: <set attributeName="href" to="javascript:…"> makes
        // the click run the script even though no href attribute exists.
        if (in_array($token['name'], array('set', 'animate'), true)) {
            $url_attrs[] = 'to';
            $url_attrs[] = 'from';
            $url_attrs[] = 'by';
        }
        foreach ($token['attr_values'] as $name => $value) {
            if (!in_array((string) $name, $url_attrs, true)) {
                continue;
            }
            $decoded = self::decode_url_attribute_entities((string) $value);
            $compact = strtolower(preg_replace('/[\x00-\x20]+/', '', $decoded));
            foreach (array('javascript:', 'vbscript:', 'data:text/html', 'data:application/xhtml', 'data:image/svg+xml') as $scheme) {
                if (0 === strncmp($compact, $scheme, strlen($scheme))) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Decode an attribute value the way a browser resolves it into a URL.
     * PHP's html_entity_decode() leaves two browser-real forms untouched:
     * control-character references (&#x0D;, &#13;) and numeric references
     * missing their semicolon (&#106;) — the HTML tokenizer consumes a
     * semicolon-less reference before an alphanumeric in attribute values
     * (a parse error it recovers from by decoding anyway). Chrome and Edge
     * resolve both, and the URL parser then strips CR/LF/tab, so
     * "java&#x0D;script:" and "&#106avascript:" both become live
     * javascript: URLs. Every numeric reference is decoded here, semicolon
     * or not, before the named-entity pass; out-of-range and surrogate
     * codepoints stay literal (they cannot form a scheme).
     *
     * @param string $value Raw attribute value from the tokenizer.
     * @return string Browser-parity decoded value (for scheme checks only).
     */
    private static function decode_url_attribute_entities($value)
    {
        $decoded = preg_replace_callback(
            '/&#[xX]([0-9A-Fa-f]+);?|&#([0-9]+);?/',
            static function ($match) {
                $code = '' !== $match[1] ? (int) hexdec($match[1]) : (int) $match[2];
                if ($code < 1 || $code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF)) {
                    return $match[0];
                }
                if ($code < 0x80) {
                    return chr($code);
                }
                if ($code < 0x800) {
                    return chr(0xC0 | ($code >> 6)) . chr(0x80 | ($code & 0x3F));
                }
                if ($code < 0x10000) {
                    return chr(0xE0 | ($code >> 12)) . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F));
                }
                return chr(0xF0 | ($code >> 18)) . chr(0x80 | (($code >> 12) & 0x3F)) . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F));
            },
            (string) $value
        );
        return html_entity_decode((string) $decoded, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Whether a <style> open tag carries attributes the canvas cannot
     * round-trip. GrapesJS lifts body <style> elements into its composer and
     * re-emits their rules bare, so a media qualifier (print styles) would
     * silently become unconditional; a type="text/css" declaration alone is
     * semantically identical to no attribute and stays editable, and so do
     * attributes with no effect on CSS application (<style/x>, data-*).
     *
     * @param array $token Token from scan_document().
     * @return bool
     */
    private static function token_has_lossy_style_attributes(array $token)
    {
        if ($token['closing'] || 'style' !== $token['name']) {
            return false;
        }
        // Only attributes that change how the CSS applies are lossy when the
        // canvas drops them. A meaningless attribute (<style/x>, <style
        // data-flag>) survives the round-trip with no observable change, so
        // the fragment stays editable — the corpus pins that verdict.
        foreach ($token['attr_names'] as $name) {
            $lower = strtolower($name);
            if ('type' === $lower) {
                $value = isset($token['attr_values'][$name]) ? $token['attr_values'][$name] : '';
                if (0 === strcasecmp(trim($value), 'text/css')) {
                    continue;
                }
                return true;
            }
            if (in_array($lower, array('media', 'disabled', 'nonce', 'scoped', 'layer'), true)) {
                return true;
            }
        }
        return false;
    }

    public static function is_unsafe_for_visual_editor($html)
    {
        if (!is_string($html) || '' === trim($html)) {
            return false;
        }
        $tokens = self::scan_document($html);
        if (null === $tokens) {
            return true;
        }
        foreach ($tokens as $token) {
            if (!$token['closing'] && in_array($token['name'], array('doctype', 'html', 'head', 'script'), true)) {
                return true;
            }
            // Event handlers are detected from the tokenizer's own attribute
            // list, so a solidus separator (<img/onerror=…>, <img src="x"/onerror=…>)
            // is caught exactly like whitespace, and a quote or '?' inside an
            // attribute value can no longer impersonate — or hide — one.
            if (!$token['closing'] && !empty($token['handler_attr'])) {
                return true;
            }
            // srcdoc content is live HTML the browser parses on attach; the
            // canvas cannot round-trip it, and an entity-encoded payload
            // there is invisible to every text-level scan. Refuse it like
            // any other active content.
            if (!$token['closing'] && in_array('srcdoc', $token['attr_names'], true)) {
                return true;
            }
            // A javascript:/vbscript:/HTML-data URL is active content on the
            // same terms as a handler attribute.
            if (!$token['closing'] && self::token_has_active_url_scheme($token)) {
                return true;
            }
            // Style qualifiers (media="print") cannot survive the canvas.
            if (self::token_has_lossy_style_attributes($token)) {
                return true;
            }
            if (!$token['closing'] && 'body' === $token['name']) {
                $attrs = trim(substr($token['raw'], strlen($token['name']) + 1, -1));
                if ('' !== $attrs && !preg_match('/^id=("|\')i[a-z0-9]{2,7}\\1$/i', $attrs)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether stored HTML is a complete document that can be split safely.
     *
     * The decisive structure is exactly one <body>…</body> pair: the shell
     * (doctype/html/head) is preserved bytes, never required for the split
     * itself. Pages this editor's previous versions and the canvas emitted
     * as a bare body wrapper (`<body><p>…</p></body>`, `<body id="iXYZ">…`)
     * must keep their wrapper byte-for-byte too — treating them as
     * fragments let the canvas absorb the body element and rewrite the page
     * without it.
     *
     * @param mixed $html Stored HTML.
     * @return bool
     */
    public static function is_complete_document($html)
    {
        if (!is_string($html) || '' === trim($html)) {
            return false;
        }
        $tokens = self::scan_document($html);
        if (null === $tokens) {
            return false;
        }
        $open = $close = 0;
        foreach ($tokens as $token) {
            if ('body' === $token['name']) {
                $token['closing'] ? $close++ : $open++;
            }
        }
        return 1 === $open && 1 === $close;
    }

    /**
     * Whether stored HTML contains scripts the canvas cannot round-trip.
     *
     * @param mixed $html Stored page HTML.
     * @return bool
     */
    public static function has_unsupported_scripts($html)
    {
        if (!is_string($html)) {
            return false;
        }

        $tokens = self::scan_document($html);
        if (null === $tokens) {
            return (bool) preg_match('/<\\/?script(?:\\b|\\/)/i', $html);
        }

        foreach ($tokens as $token) {
            // The tokenizer ends a tag name at '/', so both <script> and
            // legacy <script/x> spellings land here.
            if (!$token['closing'] && 'script' === $token['name']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether stored HTML may be opened and saved by the visual editor.
     *
     * @param mixed $html Stored page HTML.
     * @return bool
     */
    public static function is_safe_for_visual_editor($html)
    {
        if (self::has_unsupported_scripts($html)) {
            return false;
        }

        if (self::is_complete_document($html)) {
            // A stored managed-CSS block that is not in the canonical shape
            // cannot round-trip: every save would strip a different span than
            // the client inserted and fail the shell comparison with a 409.
            // Refuse at open with a clear recovery path (code editor) instead
            // of trapping the user in a save loop.
            if (false !== strpos((string) $html, '<!-- metasync-editor-css:start -->')
                && !self::has_only_canonical_managed_css((string) $html)) {
                return false;
            }
            return null !== self::split_document($html)
                && !self::has_unsafe_body_content($html);
        }

        return !self::is_unsafe_for_visual_editor($html);
    }

    /**
     * Whether scripts appear to generate the visible document body.
     *
     * Such pages cannot be represented by a static canvas snapshot.
     *
     * @param mixed $html Stored HTML.
     * @return bool
     */
    public static function is_javascript_generated_document($html)
    {
        if (!self::is_complete_document($html)) {
            return false;
        }

        if (self::has_unsafe_body_content($html)) {
            return true;
        }

        // The generating-API scan runs only inside script tags, where those
        // calls would actually execute. Matching them in visible text — a
        // tutorial in a <pre> block, a page about innerHTML — blocked
        // editable documents whose markup never runs anything. Pages that do
        // carry scripts are already refused by has_unsupported_scripts();
        // this only classifies the reason for the blocked notice.
        if ((bool) preg_match_all('/<script\b[^>]*>(.*?)<\/script>/is', (string) $html, $script_interiors)
            && preg_match('/(?:document\s*\.\s*(?:write|writeln|body)|innerHTML|outerHTML|insertAdjacentHTML|createElement|appendChild|replaceChildren)\b/i', implode("\n", $script_interiors[1]))
        ) {
            return true;
        }

        return false;
    }

    /**
     * Split a complete document using byte offsets so the original shell stays
     * byte-for-byte intact when the body is replaced.
     *
     * @param string $html Complete document.
     * @return array|null
     */
    public static function split_document($html)
    {
        if (!self::is_complete_document($html)) {
            return null;
        }
        $tokens = self::scan_document($html);
        if (null === $tokens) {
            return null;
        }
        $open = $close = null;
        foreach ($tokens as $token) {
            if ('body' !== $token['name']) {
                continue;
            }
            if ($token['closing']) {
                $close = $token;
            } elseif (null === $open) {
                $open = $token;
            }
        }
        if (null === $open || null === $close) {
            return null;
        }
        $open_end = $open['offset'] + strlen($open['raw']);
        // First open, last close: a stray </body> before the real <body>
        // opens would give the substr() calls a negative span. The client
        // splitter refuses this shape; refuse it here too.
        if ($close['offset'] < $open_end) {
            return null;
        }
        return array(
            'prefix' => substr($html, 0, $open_end),
            'body' => substr($html, $open_end, $close['offset'] - $open_end),
            'suffix' => substr($html, $close['offset']),
            'open_tag' => $open['raw'],
            'original' => $html,
            // Tokenizer offset of '<body', so callers splice by token, not
            // by a text search that can land inside an attribute value.
            'body_start' => $open['offset'],
        );
    }

    /**
     * Detect unsupported active content inside a complete document body.
     *
     * @param string $html Document HTML.
     * @return bool True when the body contains unsupported active content.
     */
    public static function has_unsafe_body_content($html)
    {
        $parts = self::split_document($html);
        if (null === $parts) {
            return false;
        }
        // The open tag carries the body's own event handlers (onload and
        // friends). They are active content the canvas cannot represent,
        // exactly like a handler on an element inside the body, but they live
        // outside the interior the scan below covers. Re-tokenizing the tag
        // reuses the same attribute state machine, so solidus-separated
        // handlers are caught here too.
        $open_tokens = self::scan_document($parts['open_tag']);
        if (null === $open_tokens) {
            return true;
        }
        foreach ($open_tokens as $token) {
            if (!$token['closing'] && !empty($token['handler_attr'])) {
                return true;
            }
        }
        $tokens = self::scan_document($parts['body']);
        if (null === $tokens) {
            return true;
        }
        foreach ($tokens as $token) {
            if (!$token['closing'] && 'script' === $token['name']) {
                return true;
            }
            if (!$token['closing'] && !empty($token['handler_attr'])) {
                return true;
            }
            // srcdoc runs live HTML in the frame the browser attaches; the
            // canvas cannot represent it, entity-encoded or not.
            if (!$token['closing'] && in_array('srcdoc', $token['attr_names'], true)) {
                return true;
            }
            // Executable URL schemes are active content in the body too.
            if (!$token['closing'] && self::token_has_active_url_scheme($token)) {
                return true;
            }
            // A body <style> with a media qualifier would be re-emitted
            // unconditionally by the canvas lift.
            if (self::token_has_lossy_style_attributes($token)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Remove an editor-generated body wrapper from a canvas payload.
     *
     * The wrapper's tag is parsed with the tokenizer, not a [^>]* scan: a
     * quoted attribute containing '>' would truncate the naive match and
     * splice a partial tag into the merged document.
     *
     * @param string $body Canvas HTML.
     * @return string
     */
    public static function normalize_canvas_body($body)
    {
        $body = (string) $body;
        $tokens = self::scan_document($body);
        if (!is_array($tokens) || !isset($tokens[0]) || !isset($tokens[count($tokens) - 1])) {
            return $body;
        }
        $first = $tokens[0];
        $last = $tokens[count($tokens) - 1];
        $lead = strlen($body) - strlen(ltrim($body));
        $tail = strlen(rtrim($body, " \t\n\r\f\0\x0B"));
        if ($first['closing'] || 'body' !== $first['name'] || $first['offset'] !== $lead
            || !$last['closing'] || 'body' !== $last['name'] || $last['offset'] + strlen($last['raw']) !== $tail
            || $tail <= $lead
        ) {
            return $body;
        }
        return substr($body, $lead + strlen($first['raw']), $last['offset'] - ($lead + strlen($first['raw'])));
    }

    /**
     * Escape literal '</style' byte sequences in editor CSS so the managed
     * block stays a single style element. A value like content:"</style>"
     * would otherwise end the block early, make it non-canonical, and turn
     * every save into a 409. In CSS strings '\3c ' is the escape for '<'
     * (the trailing space terminates it), and in comments the escape text
     * is inert, so both contexts round-trip to the same rendered value.
     *
     * @param string $css Editor-generated CSS.
     * @return string
     */
    private static function escape_style_close_sequences($css)
    {
        // str_ireplace, not preg_replace: the replacement must be literal
        // bytes, where a PCRE replacement would read '\3' as a backreference.
        return str_ireplace('</style', '\\3c /style', (string) $css);
    }

    /**
     * Offset of the last real closing </head> tag in a prefix, from the
     * tokenizer: a '</head>' literal inside a head comment or a quoted
     * attribute value is not markup, and inserting the managed block there
     * would produce a document whose every save fails the shell comparison.
     *
     * @param string $prefix Document prefix (everything through <body …>).
     * @return int|false Byte offset, or false when the prefix has none.
     */
    private static function last_head_close_offset($prefix)
    {
        $tokens = self::scan_document((string) $prefix);
        if (null === $tokens) {
            return false;
        }
        $last = false;
        foreach ($tokens as $token) {
            if ($token['closing'] && 'head' === $token['name']) {
                $last = $token['offset'];
            }
        }
        return $last;
    }

    /**
     * Replace only the body and editor-owned CSS in a complete document.
     *
     * @param string $original Stored document.
     * @param string $body New body content.
     * @param string $css Editor-generated CSS.
     * @return string|null Merged document, or null for an invalid shell.
     */
    public static function merge_document($original, $body, $css = '')
    {
        $parts = self::split_document($original);
        if (null === $parts) {
            return null;
        }
        // An <html> open tag in the replacement body means the client handed
        // over a whole document where a body belongs. The check runs on
        // tokenizer tokens, not a text search: a literal '<html' inside an
        // attribute value (data-x="<html>") is inert prose and must not
        // refuse an otherwise valid merge.
        $body_tokens = self::scan_document((string) $body);
        if (null === $body_tokens) {
            return null;
        }
        foreach ($body_tokens as $token) {
            if (!$token['closing'] && 'html' === $token['name']) {
                return null;
            }
        }

        $managed = '<!-- metasync-editor-css:start -->';
        $managed_end = '<!-- metasync-editor-css:end -->';
        $css_block = '';
        // Token-level strip: the old regex also mangled marker text inside
        // attribute values, which desynced the merged shell from the client.
        $stripped = self::strip_managed_blocks($parts['prefix']);
        $prefix = $stripped[0];
        $removed = $stripped[1];
        if ('' !== trim((string) $css)) {
            $css_block = "\n{$managed}\n<style>" . self::escape_style_close_sequences(trim((string) $css)) . "</style>\n{$managed_end}\n";
        }

        // The insertion point comes from the tokenizer's closing </head>
        // token, never a text search: a '</head>' literal inside a head
        // comment would otherwise place the managed CSS inside that
        // comment, and every later save would fail the shell comparison.
        $head_end = self::last_head_close_offset($prefix);
        if ('' !== $css_block) {
            if (false !== $head_end) {
                $prefix = substr($prefix, 0, $head_end) . $css_block . substr($prefix, $head_end);
            } else {
                // Splice at the tokenizer's <body> open, not a text search:
                // a '<body' inside an attribute value (data-x="<body") would
                // otherwise place the managed CSS inside that value. The
                // strip above may have shifted the offset, so rebase it by
                // the bytes removed before it.
                $insert_at = $parts['body_start'];
                foreach ($removed as $range) {
                    if ($range[0] < $insert_at) {
                        $insert_at -= $range[1] - $range[0];
                    }
                }
                // A body-only wrapper starts at offset 0: appending keeps the
                // block inside the body instead of ahead of its open tag.
                $prefix = $insert_at <= 0
                    ? $prefix . $css_block
                    : substr($prefix, 0, $insert_at) . $css_block . substr($prefix, $insert_at);
            }
        }

        return $prefix . self::normalize_canvas_body($body) . $parts['suffix'];
    }

    /**
     * Remove canonical managed blocks from a document (or prefix), byte
     * exactly: one optional newline before the marker and any whitespace
     * after the end marker go with the block, mirroring the client's
     * insertion shape so a stripped candidate equals the authored original.
     *
     * @param string $value Document or prefix to strip.
     * @return array{0: string, 1: array<int, array{0: int, 1: int}>} The
     *               stripped value plus the removed ranges as original-offset
     *               [start, end) pairs (callers with offsets into the
     *               original must shift them by the removed lengths).
     */
    private static function strip_managed_blocks($value)
    {
        $spans = self::canonical_managed_block_spans($value);
        if (null === $spans || array() === $spans) {
            return array((string) $value, array());
        }
        $removed = array();
        $length = strlen($value);
        foreach (array_reverse($spans) as $span) {
            $start = $span[0];
            if ($start > 0 && "\n" === $value[$start - 1]) {
                $start--;
            }
            $end = $span[1];
            while ($end < $length && false !== strpos(self::TAG_WHITESPACE, $value[$end])) {
                $end++;
            }
            $removed[] = array($start, $end);
            $value = substr($value, 0, $start) . substr($value, $end);
        }
        return array($value, $removed);
    }

    /**
     * Compare the protected shell of two complete documents.
     *
     * @param string $original Original document.
     * @param string $candidate Candidate document.
     * @return bool
     */
    public static function has_same_document_shell($original, $candidate)
    {
        $left = self::split_document($original);
        $right = self::split_document($candidate);
        if (null === $left || null === $right) {
            return false;
        }

        $strip = static function ($value) {
            return self::strip_managed_blocks($value)[0];
        };

        return $strip($left['prefix']) === $strip($right['prefix'])
            && $left['suffix'] === $right['suffix'];
    }

    /**
     * Byte spans of every canonical managed editor-CSS block, located through
     * the tokenizer instead of raw-text search: the start and end markers
     * must be real comment tokens at markup positions, so marker text inside
     * an attribute value never forms a block. A block is canonical when it is
     * exactly start-marker comment, whitespace, a bare <style> open tag, its
     * raw-text CSS closed by the first end tag the browser would honour
     * (case-insensitive, optional attributes), whitespace, end-marker comment
     * — nothing else between any of those.
     *
     * @param string $html Document (or document prefix) to inspect.
     * @return array<int, array{0: int, 1: int}>|null Block spans as
     *               [start, end) pairs; null when the input cannot be scanned.
     */
    private static function canonical_managed_block_spans($html)
    {
        $html = (string) $html;
        $comments = array();
        $tokens = self::scan_document($html, $comments);
        if (null === $tokens) {
            return null;
        }
        $marker = '<!-- metasync-editor-css:start -->';
        $end_marker = '<!-- metasync-editor-css:end -->';
        $spans = array();
        $token_at = static function ($from) use ($tokens) {
            foreach ($tokens as $token) {
                if ($token['offset'] >= $from) {
                    return $token;
                }
            }
            return null;
        };
        foreach ($comments as $comment) {
            $comment_start = $comment[0];
            $comment_end = $comment[1];
            if (substr($html, $comment_start, $comment_end - $comment_start) !== $marker) {
                continue;
            }
            // The very next markup after the marker must be the bare <style>.
            $style = $token_at($comment_end);
            if (null === $style || $style['closing'] || 'style' !== $style['name'] || '<style>' !== $style['raw']) {
                return null;
            }
            $gap = substr($html, $comment_end, $style['offset'] - $comment_end);
            if ('' !== $gap && !preg_match('/^\s+$/D', $gap)) {
                return null;
            }
            // First browser-honoured '</style' after the open tag closes the
            // block (shared needle rule), and it must be the byte-exact
            // spelling the client writes — see below.
            $css_from = $style['offset'] + strlen($style['raw']);
            $close_at = self::find_raw_text_close_start($html, $css_from, 'style');
            if (null === $close_at) {
                return null;
            }
            $close_tag = self::parse_html_tag($html, $close_at);
            if (null === $close_tag || !$close_tag['closing']) {
                return null;
            }
            // The close must be the byte-exact spelling the client writes and
            // strips. The browser also honours '</STYLE >'-style variants, and
            // those are found above — but leaving them canonical would desync
            // this strip from the client's byte-level one, so a variant close
            // makes the whole block non-canonical and the document is refused.
            if ('</style>' !== $close_tag['raw']) {
                return null;
            }
            // Only whitespace may sit between that close and the end marker,
            // and the end marker must be the next comment token — no markup,
            // no second <style>, no stray text.
            $after_close = $close_tag['end'] + 1;
            $end_comment = null;
            foreach ($comments as $candidate) {
                if ($candidate[0] >= $after_close) {
                    $end_comment = $candidate;
                    break;
                }
            }
            if (null === $end_comment || substr($html, $end_comment[0], $end_comment[1] - $end_comment[0]) !== $end_marker) {
                return null;
            }
            $tail_gap = substr($html, $after_close, $end_comment[0] - $after_close);
            if ('' !== $tail_gap && !preg_match('/^\s+$/D', $tail_gap)) {
                return null;
            }
            $between = $token_at($after_close);
            if (null !== $between && $between['offset'] < $end_comment[0]) {
                return null;
            }
            $spans[] = array($comment_start, $end_comment[1]);
        }
        return $spans;
    }

    /**
     * Reject managed editor-CSS blocks that are not in the canonical editor
     * shape, or marker text that is not a block at all. The shell comparison
     * strips the managed block before comparing prefixes, so anything that
     * mimics marker text — inside an attribute value, a different case,
     * with a second <style> inside the markers, or closed by a '</style>'
     * variant the byte-level search skipped past — must be refused here or
     * it would be invisible to that comparison. The client only ever writes
     * the canonical start → <style> → css → </style> → end shape, so any
     * other shape in a save payload is not editor output and the head it
     * carries must not be stored.
     *
     * @param string $html Document to inspect.
     * @return bool True when every managed block is canonical.
     */
    public static function has_only_canonical_managed_css($html)
    {
        $html = (string) $html;
        $marker = '<!-- metasync-editor-css:start -->';
        $spans = self::canonical_managed_block_spans($html);
        // Every occurrence of the marker text must be the start of exactly
        // one canonical block; an unscannable document with marker text in
        // it has no canonical blocks at all.
        $offset = 0;
        while (false !== ($at = strpos($html, $marker, $offset))) {
            $found = false;
            if (null !== $spans) {
                foreach ($spans as $span) {
                    if ($span[0] === $at) {
                        $found = true;
                        break;
                    }
                }
            }
            if (!$found) {
                return false;
            }
            $offset = $at + strlen($marker);
        }
        return true;
    }


    public static function can_edit_visually($post_id)
    {
        if (self::is_lps_page($post_id)) {
            return false;
        }

        $html = get_post_meta($post_id, '_metasync_raw_html_content', true);

        return !self::is_javascript_generated_document($html)
            && (!self::is_unsafe_for_visual_editor($html) || self::is_complete_document($html));
    }

    /**
     * Add "Edit HTML" button to row actions
     *
     * @param array $actions Row actions
     * @param WP_Post $post Post object
     * @return array Modified actions
     */
    public function add_edit_html_button($actions, $post)
    {
        // Check if this is a raw HTML page
        $has_raw_html = get_post_meta($post->ID, '_metasync_raw_html_enabled', true);

        if (!$has_raw_html) {
            return $actions;
        }

        // LPS pages are never editable here; the importer owns their content.
        // Non-LPS pages keep the action even when their HTML is a complete
        // document: the editor page explains why it cannot save and points at
        // the lossless editor, which is more useful than a button that simply
        // vanishes with no explanation.
        if (self::is_lps_page($post->ID)) {
            return $actions;
        }

        $edit_url = admin_url('admin.php?page=' . Metasync_Admin::$page_slug . '-html-editor&post_id=' . $post->ID);
        $label = Metasync::get_whitelabel_company_name() ?: 'SearchAtlas';

        $actions['edit_html'] = sprintf(
            '<a href="%s" title="%s">%s</a>',
            esc_url($edit_url),
            /* translators: %s: company name (whitelabel-aware). */
            esc_attr(sprintf(__('Edit with %s Visual Editor', 'metasync'), $label)),
            __('Edit HTML', 'metasync')
        );

        return $actions;
    }

    /**
     * Add editor admin page
     */
    public function add_editor_page()
    {
        $label = Metasync::get_whitelabel_company_name() ?: 'SearchAtlas';
        /* translators: %s: company name (whitelabel-aware). */
        $page_title = sprintf(__('%s HTML Editor', 'metasync'), $label);

        add_submenu_page(
            '', // Hidden from menu
            $page_title,
            $page_title,
            'edit_pages',
            Metasync_Admin::$page_slug . '-html-editor',
            array($this, 'render_editor_page')
        );
    }

    /**
     * Render the visual editor page
     */
    public function render_editor_page()
    {
        // Check permissions
        if (!current_user_can('edit_pages')) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'metasync'));
        }

        // Get post ID
        $post_id = isset($_GET['post_id']) ? intval($_GET['post_id']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only post ID, capability checked, view only

        if (!$post_id) {
            wp_die(esc_html__('Invalid page ID.', 'metasync'));
        }

        if (!current_user_can('edit_post', $post_id)) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'metasync'));
        }

        // Get post
        $post = get_post($post_id);

        if (!$post) {
            wp_die(esc_html__('Page not found.', 'metasync'));
        }

        // Check if raw HTML is enabled
        $has_raw_html = get_post_meta($post_id, '_metasync_raw_html_enabled', true);

        if (!$has_raw_html) {
            wp_die(esc_html__('This page is not a raw HTML page.', 'metasync'));
        }

        // LPS pages are owned by the importer and are always complete
        // documents, so the canvas is refused outright rather than opened in a
        // state where nothing can be saved.
        if (self::is_lps_page($post_id)) {
            wp_die(
                esc_html__('This page was imported from Website Studio and cannot be edited with the visual editor. Edit it from the page editor, or re-publish it from Website Studio.', 'metasync')
            );
        }

        // Get HTML content
        $html_content = get_post_meta($post_id, '_metasync_raw_html_content', true);

        if (empty($html_content)) {
            // A body fragment, not a document: the canvas builds fragments, so
            // seeding a page with <html>/<body> would make a brand-new empty
            // page register as unsafe and lock the editor against itself.
            $html_content = '<h1>Start editing...</h1>';
        }

        // Get label for branding
        $label = Metasync::get_whitelabel_company_name() ?: 'SearchAtlas AI';

        // Render editor UI. Assets are enqueued on admin_enqueue_scripts.
        include plugin_dir_path(__FILE__) . 'partials/metasync-html-editor-page.php';
    }

    /**
     * Enqueue editor assets (GrapesJS + custom scripts)
     *
     * The editor runtime is served from the plugin's own bundled copies at
     * pinned versions. It used to be pulled from public CDNs, which made any
     * blocked, throttled or offline request render the editor as an empty
     * canvas with no explanation.
     */
    private function enqueue_editor_assets()
    {
        $lib_url  = plugin_dir_url(__FILE__) . 'lib/';
        $lib_path = plugin_dir_path(__FILE__) . 'lib/';

        // Bundled libraries, in load order. Anything missing from disk is
        // reported to the client so the editor can explain itself instead of
        // rendering blank. Handles are namespaced so a theme or plugin
        // registering a bare "grapesjs" handle cannot collide with ours.
        $libraries = array(
            'metasync-grapesjs' => array(
                'version' => self::GRAPESJS_VERSION,
                'style'   => 'grapesjs/grapes.min.css',
                'script'  => 'grapesjs/grapes.min.js',
            ),
            'metasync-grapesjs-blocks-basic' => array(
                'version' => self::GRAPESJS_BLOCKS_BASIC_VERSION,
                'script'  => 'grapesjs-blocks-basic/grapesjs-blocks-basic.min.js',
                'deps'    => array('metasync-grapesjs'),
            ),
        );

        $missing = array();

        foreach ($libraries as $handle => $library) {
            if (file_exists($lib_path . $library['script'])) {
                wp_enqueue_script(
                    $handle,
                    $lib_url . $library['script'],
                    isset($library['deps']) ? $library['deps'] : array(),
                    $library['version'],
                    true
                );
            } else {
                $missing[] = $handle;
            }

            if (!isset($library['style'])) {
                continue;
            }

            if (file_exists($lib_path . $library['style'])) {
                wp_enqueue_style(
                    $handle,
                    $lib_url . $library['style'],
                    array(),
                    $library['version']
                );
            } else {
                $missing[] = $handle;
            }
        }

        $missing = array_values(array_unique($missing));

        // The editor bundle depends on the bundled core only when that core
        // was actually enqueued. When a library file is absent from disk it is
        // never registered, and a dependency on an unregistered handle makes
        // WordPress suppress the editor bundle itself — including the localized
        // `missing` list, so the failure would go back to being a blank canvas
        // with no explanation.
        $editor_script_deps = array('jquery');
        // The editor chrome and the sidebar's panel switcher label their
        // buttons with dashicons glyphs, so the stylesheet is a real
        // dependency rather than something to inherit from the admin page.
        $editor_style_deps = array('dashicons');
        if (wp_script_is('metasync-grapesjs', 'registered')) {
            $editor_script_deps[] = 'metasync-grapesjs';
            $editor_style_deps[] = 'metasync-grapesjs';
        }

        wp_enqueue_script(
            'metasync-html-editor',
            plugins_url('js/metasync-html-editor.js', __FILE__),
            $editor_script_deps,
            $this->version,
            true
        );

        wp_enqueue_style(
            'metasync-html-editor',
            plugins_url('css/metasync-html-editor.css', __FILE__),
            $editor_style_deps,
            $this->version
        );

        $post_id = isset($_GET['post_id']) ? intval($_GET['post_id']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only post ID passed to script data

        // Localize script with data
        wp_localize_script('metasync-html-editor', 'metasyncEditor', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('metasync_html_editor'),
            'post_id' => $post_id,
            'preview_url' => get_permalink($post_id),
            // Names of bundled libraries that are absent from disk, so the
            // client can name the failing dependency without exposing paths
            // or other sensitive detail.
            'missing' => $missing,
            // Non-empty when the page's stored HTML cannot survive the canvas,
            // so the client can disable saving before the document is parsed
            // into it rather than after.
            'blocked_reason' => $post_id ? $this->get_blocked_reason($post_id) : '',
            'document_mode' => $post_id && self::is_complete_document(get_post_meta($post_id, '_metasync_raw_html_content', true)) ? 'full_document' : 'fragment',
            'source_html_base64' => $post_id ? base64_encode((string) get_post_meta($post_id, '_metasync_raw_html_content', true)) : '',
            'source_hash' => $post_id ? hash('sha256', (string) get_post_meta($post_id, '_metasync_raw_html_content', true)) : '',
            // Where the user can edit this page without loss.
            'direct_edit_url' => $post_id ? get_edit_post_link($post_id, 'raw') : '',
            'i18n' => array(
                'saving' => __('Saving...', 'metasync'),
                'saved' => __('Saved!', 'metasync'),
                'error' => __('Error saving', 'metasync'),
                'session_expired' => __('Your session has expired. Copy your work before reloading the page.', 'metasync'),
                'ready' => __('Ready', 'metasync'),
                'unsaved_changes' => __('Unsaved changes', 'metasync'),
                'confirm_exit' => __('You have unsaved changes. Are you sure you want to leave?', 'metasync'),
                'confirm_preview' => __('You have unsaved changes. Preview will show the last saved version. Continue?', 'metasync'),
                'panel_styles' => __('Styles', 'metasync'),
                'panel_settings' => __('Settings', 'metasync'),
                'panel_layers' => __('Layers', 'metasync'),
                'panel_blocks' => __('Blocks', 'metasync'),
                'load_failed_title' => __('The visual editor could not start', 'metasync'),
                'load_failed_core' => __('The visual editor library could not be loaded, so this page cannot be edited visually. Reload the page, and if the problem continues check whether a browser extension, proxy or content security policy is blocking plugin scripts.', 'metasync'),
                'load_failed_blocks' => __('The editor loaded, but its extra block library is unavailable, so the Blocks panel only offers the built-in blocks. Existing page content can still be edited and saved normally.', 'metasync'),
                'load_failed_init' => __('The visual editor failed to start while loading this page. Reload to try again; the saved page content has not been changed.', 'metasync'),
                'load_failed_encoding' => __('This page contains text that is not valid UTF-8, so the visual editor cannot load it without corrupting it. Use Edit HTML Directly on the page editor.', 'metasync'),
                /* translators: %s: name of the missing component. */
                'load_failed_detail' => __('Missing component: %s', 'metasync'),
                'reload' => __('Reload page', 'metasync'),
                'dismiss' => __('Dismiss', 'metasync'),
                'save_disabled' => __('Saving is disabled because the editor did not load', 'metasync'),
                'blocked_title' => __('This page cannot be saved from the visual editor', 'metasync'),
                'blocked_full_document' => __('This page is a complete HTML document. The visual editor preserves its protected shell while you edit the body.', 'metasync'),
                'blocked_js_generated' => __('This page contains scripts or active markup and must be edited with Edit HTML Directly on the page editor.', 'metasync'),
                'blocked_unsupported_document' => __('This document is incomplete or contains markup the visual editor cannot preserve. Use Edit HTML Directly on the page editor.', 'metasync'),
                'blocked_lps' => __('This page was imported from Website Studio, which owns its content. Re-publish it from Website Studio, or use Edit HTML Directly on the page editor.', 'metasync'),
                'blocked_save_disabled' => __('Saving is disabled to protect this page from being rewritten', 'metasync'),
                'open_direct_editor' => __('Edit HTML Directly', 'metasync'),
                'upload_failed' => __('Image upload failed', 'metasync'),
                'preview_unavailable' => __('No preview is available for this page yet. Save it first, then open the permalink.', 'metasync'),
            )
        ));
    }

    /**
     * Why a page cannot be saved through the visual canvas, if it cannot.
     *
     * Returned to the client so the canvas can refuse before it parses the
     * document, rather than letting the user edit a reduced copy and discover
     * at save time that the original is unrecoverable.
     *
     * @param int $post_id Page being opened.
     * @return string Machine-readable reason, or '' when the page is editable.
     */
    private function get_blocked_reason($post_id)
    {
        if (self::is_lps_page($post_id)) {
            return 'lps';
        }

        $html = get_post_meta($post_id, '_metasync_raw_html_content', true);

        // Scripts and event-handler attributes are not represented by the
        // canvas, regardless of whether the script generates the body.
        if (self::has_unsupported_scripts($html) || self::has_unsafe_body_content($html)) {
            return 'js_generated';
        }

        // JavaScript-generated pages have no stable body snapshot to edit.
        if (self::is_javascript_generated_document($html)) {
            return 'js_generated';
        }

        // A complete document whose stored managed-CSS block is not in the
        // canonical shape can never pass the save-time shell comparison:
        // opening it anyway would let the user edit for an hour and then
        // refuse every save. Block at open with the recovery route instead.
        if (self::is_complete_document($html)
            && false !== strpos((string) $html, '<!-- metasync-editor-css:start -->')
            && !self::has_only_canonical_managed_css((string) $html)) {
            return 'unsupported_document';
        }

        // An empty page is seeded with a body fragment, so there is nothing
        // to lose and the canvas may open normally.
        if ('' === (string) $html) {
            return '';
        }

        if (self::is_unsafe_for_visual_editor($html) && !self::is_complete_document($html)) {
            return 'unsupported_document';
        }

        // Complete documents are now split and edited losslessly.
        return '';
    }

    /**
     * AJAX handler for saving HTML
     *
     * The payload is stored verbatim, matching the contract of every other
     * writer of this meta key: the Custom Pages metabox stores the raw value
     * for users who can edit the page, and the front-end renderer echoes it
     * as authored. Filtering here with kses would silently strip the very
     * elements raw HTML pages exist to carry (doctype, head assets, forms,
     * iframes, inline SVG), and re-filtering an already-filtered value is
     * what let entity-encoded markup re-materialize as live tags.
     *
     * Storing verbatim is also why the guards below refuse whole saves rather
     * than trying to repair a payload: by the time it arrives, the canvas has
     * already discarded whatever it could not represent, and nothing here can
     * tell a deliberate deletion from a parser casualty.
     */
    public function ajax_save_html()
    {
        // Check nonce
        check_ajax_referer('metasync_html_editor', 'nonce');

        // Check permissions
        if (!current_user_can('edit_pages')) {
            wp_send_json_error(array('message' => __('Permission denied', 'metasync')), 403);
        }

        // Get data
        $post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;

        if (!$post_id) {
            wp_send_json_error(array('message' => __('No page selected', 'metasync')));
        }

        if (!current_user_can('edit_post', $post_id)) {
            wp_send_json_error(array('message' => __('Permission denied', 'metasync')), 403);
        }

        // The client disables saving for these pages before the canvas parses
        // them, but the endpoint is reachable on its own, and the decision is
        // about what the stored document can survive rather than about what
        // the browser did. Both checks read the value already in the database,
        // not the payload: what matters is whether the page being overwritten
        // is one the canvas could have represented faithfully.
        if (self::is_lps_page($post_id)) {
            Metasync_PostHog::rollup('visual_editor_saved', array('blocked_lps' => 1));
            wp_send_json_error(
                array('message' => __('This page was imported from Website Studio and cannot be saved from the visual editor.', 'metasync')),
                409
            );
        }

        global $wpdb;

        // Serialize complete-document saves per page. The source hash check and
        // the recovery/primary writes must share one database lock; otherwise
        // two requests can both validate the same hash and then overwrite one
        // another while recording the wrong recovery snapshot. The lock lives
        // with the shared writer helpers so every raw-HTML writer (metabox,
        // REST, MCP, editor) excludes every other by the same name.
        $source_hash = isset($_POST['source_hash']) ? sanitize_text_field(wp_unslash($_POST['source_hash'])) : '';
        $lock_name = Metasync_Custom_Pages::acquire_html_save_lock($post_id);
        if ('' === $lock_name) {
            wp_send_json_error(array('message' => __('Another save is in progress. Try again.', 'metasync')), 409);
        }
        $lock_released = false;
        $release_lock = static function () use ($lock_name, &$lock_released) {
            if ($lock_released) {
                return;
            }
            $lock_released = true;
            Metasync_Custom_Pages::release_html_save_lock($lock_name);
        };

        // Read the database value after acquiring the lock. This bypasses a
        // possibly stale object-cache value from before another request's
        // write, so the hash check observes the same state the write will
        // use. The read also runs on the primary: the lock was taken on the
        // primary's connection, and a replica still lagging the previous
        // write would hand the hash check the pre-write value and let this
        // save clobber it. The prepare stays inline at the query it belongs
        // to, matching the shared lock helpers.
        $stored_query = Metasync_Custom_Pages::on_primary(
            static function () use ($wpdb, $post_id) {
                return $wpdb->get_var($wpdb->prepare(
                    "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1",
                    $post_id,
                    '_metasync_raw_html_content'
                ));
            }
        );
        if (null !== $stored_query) {
            $stored = (string) $stored_query;
            // Readers decode the column exactly once (get_post_meta runs
            // maybe_unserialize), and the client's hash is taken from that
            // decoded source. A page whose HTML merely looks serialized is
            // stored double-wrapped by update_metadata(), so hashing the
            // raw column disagreed with what the editor loaded and every
            // save 409'd forever. Decode once here — exactly once, because
            // a page that itself contains serialized-string text would be
            // over-decoded by a second pass. ASC matches the row core's
            // meta cache serves to readers.
            $decoded_stored = maybe_unserialize($stored);
            if (is_string($decoded_stored)) {
                $stored = $decoded_stored;
            }
        } elseif (empty($wpdb->dbh)) {
            $stored = (string) get_post_meta($post_id, '_metasync_raw_html_content', true);
        } else {
            // A null read with a live connection and no SQL error is a
            // genuinely missing row; the error-state refusal below handles
            // the failed-query case.
            $stored = '';
        }

        // A null read with a live connection is a failed query, not an empty
        // page: treating it as empty content would let a hash-less legacy
        // client overwrite a complete document with no snapshot taken.
        // A genuinely missing meta row also reads null, but leaves
        // last_error empty, so only an error state refuses here.
        if (null === $stored_query && !empty($wpdb->dbh) && '' !== (string) $wpdb->last_error) {
            $release_lock();
            wp_send_json_error(array('message' => __('The page could not be read from the database, so it was not changed.', 'metasync')), 500);
        }

        // Fragments keep last-write-wins so clients predating the hash still
        // save, but a complete document is only ever edited under the
        // optimistic lock: the client that loaded it always echoes the hash,
        // so a missing one means the request did not come from this editor
        // and must not silently win a concurrent edit.
        $stored_hash = hash('sha256', $stored);
        if (('' !== $source_hash && $source_hash !== $stored_hash)
            || ('' === $source_hash && self::is_complete_document($stored))
        ) {
            $release_lock();
            wp_send_json_error(array('message' => __('The page changed in another window. Reload before saving again.', 'metasync')), 409);
        }

        if (self::has_unsupported_scripts($stored)) {
            Metasync_PostHog::rollup('visual_editor_saved', array('blocked_full_document' => 1));
            $release_lock();
            wp_send_json_error(
                array('message' => __('This page contains scripts or markup that the visual editor cannot preserve. Use Edit HTML Directly.', 'metasync')),
                409
            );
        }

        if (self::is_javascript_generated_document($stored)) {
            Metasync_PostHog::rollup('visual_editor_saved', array('blocked_full_document' => 1));
            $release_lock();
            wp_send_json_error(
                array('message' => __('This page generates its visible content with JavaScript and must be edited with Edit HTML Directly.', 'metasync')),
                409
            );
        }

        if (self::is_unsafe_for_visual_editor($stored) && !self::is_complete_document($stored)) {
            Metasync_PostHog::rollup('visual_editor_saved', array('blocked_full_document' => 1));
            $release_lock();
            wp_send_json_error(array('message' => __('This document is incomplete or contains content the visual editor cannot preserve. Use Edit HTML Directly.', 'metasync')), 409);
        }

        // An array payload (`html[]=x`) would slip past every guard's
        // is_string exits and store the literal "Array" over the page.
        if (!isset($_POST['html']) || !is_string($_POST['html'])) {
            $release_lock();
            wp_send_json_error(array('message' => __('Nothing to save', 'metasync')));
        }

        $html_content = wp_unslash($_POST['html']);

        if (empty($html_content)) {
            $release_lock();
            wp_send_json_error(array('message' => __('Nothing to save', 'metasync')));
        }

        // The payload is guarded on every save, fragment or document: the
        // canvas cannot produce scripts, handler attributes or srcdoc frames,
        // so anything of the kind in a payload did not come from this editor
        // and must not be stored through it. Complete documents additionally
        // run the body-content scan and the shell comparison below.
        if (self::has_unsupported_scripts($html_content)
            || (!self::is_complete_document($stored) && self::is_unsafe_for_visual_editor($html_content))
            || (self::is_complete_document($stored) && self::has_unsafe_body_content($html_content))
        ) {
            $release_lock();
            wp_send_json_error(
                array('message' => __('This page contains scripts or markup that the visual editor cannot preserve. Use Edit HTML Directly.', 'metasync')),
                409
            );
        }

        if (self::is_complete_document($stored)
            && (!self::has_same_document_shell($stored, $html_content)
                || !self::has_only_canonical_managed_css($html_content))
        ) {
            $release_lock();
            wp_send_json_error(
                array('message' => __('The protected document shell changed. Use Edit HTML Directly to change the doctype, head, scripts, or body attributes.', 'metasync')),
                409
            );
        }

        $is_noop = (string) $stored === (string) $html_content;

        // Store a meta value and verify the exact bytes landed. WordPress dev
        // builds (7.1.3) run wp_unslash() inside update_metadata(), silently
        // stripping backslashes that would then mismatch the read-back and
        // fail every save of a page whose CSS carries icon-font escapes.
        // Metasync_Custom_Pages::store_post_meta_exact() rewrites the row
        // directly when the read-back differs, so stored bytes are identical
        // on every environment and every writer of this meta shares one
        // implementation. The PHPUnit wpdb stub has no dbh: the helper falls
        // back to its in-memory meta.
        $store_meta_exact = static function ($meta_key, $value) use ($post_id) {
            return Metasync_Custom_Pages::store_post_meta_exact($post_id, $meta_key, $value);
        };

        if (!$is_noop) {
            // Verify the recovery snapshot before touching primary content.
            $previous = (string) $stored;
            if ('' !== $previous) {
                if (!$store_meta_exact('_metasync_raw_html_content_previous', $previous)) {
                    $release_lock();
                    wp_send_json_error(array('message' => __('The recovery snapshot could not be written, so the page was not changed.', 'metasync')), 500);
                }

                // Fixed-width microsecond epoch: the trimming sort below is a
                // plain string sort, which is only chronologically correct
                // when every key has the same number of digits.
                $revision_key = '_metasync_raw_html_content_revision_' . sprintf('%016d', (int) round(microtime(true) * 1000000));
                if (!$store_meta_exact($revision_key, $previous)) {
                    $release_lock();
                    wp_send_json_error(array('message' => __('The recovery revision could not be written, so the page was not changed.', 'metasync')), 500);
                }

                $all_meta = get_post_meta($post_id, '', false);
                $revision_keys = array();
                foreach ((array) $all_meta as $key => $value) {
                    if (0 === strpos((string) $key, '_metasync_raw_html_content_revision_')) {
                        $revision_keys[] = (string) $key;
                    }
                }
                sort($revision_keys, SORT_STRING);
                while (count($revision_keys) > 10) {
                    delete_post_meta($post_id, array_shift($revision_keys));
                }
            }

            if (!$store_meta_exact('_metasync_raw_html_content', (string) $html_content)) {
                // Best-effort restore so the failure message stays truthful.
                if ('' !== (string) $stored) {
                    $store_meta_exact('_metasync_raw_html_content', (string) $stored);
                }
                $release_lock();
                wp_send_json_error(array('message' => __('The page could not be saved, so the original content was preserved.', 'metasync')), 500);
            }

            // The meta writes are complete and verified; release the lock
            // before wp_update_post so its save_post hooks (which may make
            // remote calls) cannot extend the lock's hold time.
            $release_lock();

            // Update modified date
            wp_update_post(array(
                'ID' => $post_id,
                'post_modified' => current_time('mysql'),
                'post_modified_gmt' => current_time('mysql', 1)
            ));

            // Consent-gated analytics: daily counts, not one event per save.
            Metasync_PostHog::rollup('visual_editor_saved', array('saved' => 1));
        }

        $release_lock();
        wp_send_json_success(array(
            'message' => $is_noop ? __('Page is already up to date', 'metasync') : __('Page saved successfully', 'metasync'),
            'preview_url' => get_permalink($post_id),
            'html' => $html_content,
            'source_hash' => hash('sha256', (string) $html_content)
        ));
    }

    /**
     * AJAX handler for uploading images
     *
     * File validation is delegated entirely to the WordPress media pipeline
     * (wp_handle_upload + wp_check_filetype_and_ext via media_handle_upload),
     * the same chain the core media uploader uses; the capability gate
     * matches core's async-upload endpoint (upload_files).
     */
    public function ajax_upload_image()
    {
        // Check nonce
        check_ajax_referer('metasync_html_editor', 'nonce');

        // Check permissions
        if (!current_user_can('upload_files')) {
            wp_send_json_error(array('message' => __('Permission denied', 'metasync')), 403);
        }

        // Tie the upload to the page being edited, when the editor names one.
        $post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;
        if ($post_id && !current_user_can('edit_post', $post_id)) {
            wp_send_json_error(array('message' => __('Permission denied', 'metasync')), 403);
        }

        // Handle file upload
        if (!isset($_FILES['file'])) {
            wp_send_json_error(array('message' => __('No file uploaded', 'metasync')));
        }

        require_once(ABSPATH . 'wp-admin/includes/image.php');
        require_once(ABSPATH . 'wp-admin/includes/file.php');
        require_once(ABSPATH . 'wp-admin/includes/media.php');

        $attachment_id = media_handle_upload('file', 0);

        if (is_wp_error($attachment_id)) {
            wp_send_json_error(array('message' => $attachment_id->get_error_message()));
        }

        $image_url = wp_get_attachment_url($attachment_id);

        // The editor's asset manager adds response.data to the asset list
        // directly, and an asset's source attribute is called `src`. The
        // attachment is exposed as `attachment_id` rather than `id` — `id` is
        // the Backbone collection's identity key, so reusing it would make
        // repeated uploads of the same attachment silently dedupe.
        wp_send_json_success(array(
            'src' => $image_url,
            'attachment_id' => $attachment_id
        ));
    }
}
