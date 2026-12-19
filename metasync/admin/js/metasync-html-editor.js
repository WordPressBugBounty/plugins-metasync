/**
 * MetaSync HTML Visual Editor
 *
 * Initializes GrapesJS editor with custom configuration
 * for editing raw HTML pages with full visual capabilities.
 * 
 * @global grapesjs - Loaded from GrapesJS library script
 * @global metasyncEditor - Injected via wp_localize_script
 */
/* eslint-env browser */
/* global grapesjs, metasyncEditor */

(function($) {
    'use strict';

    let editor;
    let hasUnsavedChanges = false;
    let editGeneration = 0;
    let saveInFlight = false;
    let sourceHtml = '';
    // A live rich-text edit the instant Save is clicked. GrapesJS commits it
    // to the model through an async chain (rte.disable → getContent →
    // syncContent) started by the blur, so by the time the click handler
    // serializes, the model may still be one edit behind — the save then
    // posts the previous content and silently skips the newest keystrokes.
    // The Save button's mousedown runs before the blur moves focus out of
    // the canvas, so it is the last reliable witness of the edit session.
    let pendingRteEdit = null;
    // What the composer serialized when the canvas last agreed with what is
    // stored. GrapesJS serialization is deterministic, so an untouched canvas
    // reproduces these bytes exactly; a differing serialization is a real
    // edit even when the asynchronous changesCount flag has not landed yet.
    let lastSerializedHtml = '';
    let lastSerializedCss = '';
    // Rule blocks the composer held, attributed to the authored <head> when
    // the session began. Only those are subtracted at save: body <style>
    // elements are lifted out of the HTML by GrapesJS, so their rules survive
    // nowhere but the managed block. See captureSessionCssBaseline.
    let sessionHeadCssItems = null;
    // Every composer rule block at session start, for telling a rule the user
    // reshaped from one the session merely re-serialized.
    let sessionLoadCssItems = null;
    // The canvas reset rules (protectedCss) the composer holds before any
    // source style is loaded; never published into the managed block.
    let sessionResetCssItems = null;
    // The baseline is derived once per session, before any user edit.
    let sessionBaselineLocked = false;
    // Guards reconcileComposerDuplicates against its own style writes.
    let reconcilingComposer = false;

    // Set when the base64 source could not be decoded as strict UTF-8. The
    // editor must refuse to start on such a page: a lenient decode replaces
    // every undecodable byte with U+FFFD, and saving that would silently
    // rewrite the page with corrupted text.
    let sourceDecodeFailed = false;

    function decodeSourceHtml() {
        const encoded = metasyncEditor.source_html_base64 || '';
        if (!encoded) {
            return '';
        }
        const bytes = Uint8Array.from(atob(encoded), function(char) { return char.charCodeAt(0); });
        try {
            // fatal: a page that is not valid UTF-8 fails loudly instead of
            // being decoded with U+FFFD replacement characters whose save
            // would corrupt the stored bytes. ignoreBOM: the decoded string
            // must stay byte-faithful to what the server hashed — stripping
            // a leading BOM would desync the client's shell from the stored
            // one and turn every save into a spurious 409.
            return new TextDecoder('utf-8', { fatal: true, ignoreBOM: true }).decode(bytes);
        } catch (error) {
            sourceDecodeFailed = true;
            return '';
        }
    }

    $(document).ready(function() {
        // Bind the header controls first so Back and Preview keep working even
        // if the canvas never starts.
        initializeEventHandlers();

        if (!startEditor()) {
            return;
        }

        preventAccidentalExit();
    });

    /**
     * Start the editor, reporting any dependency or start-up failure to the
     * user instead of leaving an unexplained empty canvas behind.
     *
     * @return {boolean} True when the canvas initialized.
     */
    function startEditor() {
        // Dependencies absent from disk (reported by PHP) plus any whose
        // request failed in the browser (blocked by CSP, an extension, etc).
        const missing = (metasyncEditor.missing || []).slice();
        const failed = (window.metasyncEditorAssets && window.metasyncEditorAssets.failed) || [];

        failed.forEach(function(name) {
            if (missing.indexOf(name) === -1) {
                missing.push(name);
            }
        });
        // The editor script is ordered after GrapesJS but WordPress cannot
        // guarantee the file actually arrived, so verify the global exists.
        if (typeof grapesjs === 'undefined') {
            if (missing.indexOf('grapesjs') === -1) {
                missing.push('grapesjs');
            }
            showLoadFailure(
                metasyncEditor.i18n.load_failed_core,
                missing,
                { fatal: true }
            );
            return false;
        }

        // Decode the stored source once up front: a page that is not valid
        // UTF-8 must stop here, before the canvas parses anything, or the
        // first save would store corrupted bytes over the original.
        const decodedSource = decodeSourceHtml();
        if (sourceDecodeFailed) {
            showLoadFailure(
                t('load_failed_encoding', 'This page contains text that is not valid UTF-8, so the visual editor cannot load it without corrupting it. Use Edit HTML Directly on the page editor.'),
                [],
                { fatal: true }
            );
            return false;
        }

        // A full-document page the client cannot split is a tokenizer
        // disagreement with the server that cleared it: loading the whole raw
        // document into the canvas would parse it as a body fragment and the
        // next save would rewrite the shell from that bad parse. Fail closed
        // into the blocked notice instead of starting the editor.
        if (metasyncEditor.document_mode === 'full_document' && !splitDocument(decodedSource || $('#metasync-html-content').val())) {
            metasyncEditor.blocked_reason = metasyncEditor.blocked_reason || 'unsupported_document';
            showBlockedNotice();
            return false;
        }

        try {
            initializeEditor();
        } catch (err) {
            console.error('MetaSync HTML Editor failed to initialize:', err);
            showLoadFailure(
                metasyncEditor.i18n.load_failed_init,
                missing,
                { fatal: true }
            );
            return false;
        }

        // The blocks library is optional: without it the canvas still loads and
        // the page stays editable, only the extra block palette is missing.
        if (!resolveBlocksPlugin()) {
            if (missing.indexOf('grapesjs-blocks-basic') === -1) {
                missing.push('grapesjs-blocks-basic');
            }
            showLoadFailure(
                metasyncEditor.i18n.load_failed_blocks,
                missing,
                { fatal: false }
            );
        }

        // Pages the canvas cannot round-trip are announced after it starts, so
        // the layout stays visible for reference, but saving is disabled before
        // the user can edit: the document was already reduced when it was
        // parsed into the canvas, and saving that reduction is the data loss.
        showBlockedNotice();

        return true;
    }

    /**
     * Disable saving for a page the canvas cannot represent faithfully.
     *
     * GrapesJS builds body fragments. A complete document, or a page carrying
     * scripts, loses whatever the canvas cannot hold the moment it is parsed —
     * so the warning belongs at load, not at save, and the only honest action
     * is to send the user to the editor that can save the page intact.
     */
    function showBlockedNotice() {
        const reason = metasyncEditor.blocked_reason;

        if (!reason) {
            return;
        }

        const $panel = $('#metasync-editor-load-failure');

        const message = reason === 'lps'
            ? t('blocked_lps', 'This page was imported from Website Studio, which owns its content.')
            : reason === 'js_generated'
                ? t('blocked_js_generated', 'This page contains scripts or active markup and must be edited with Edit HTML Directly.')
                : reason === 'unsupported_document'
                    ? t('blocked_unsupported_document', 'This document is incomplete or contains markup the visual editor cannot preserve. Use Edit HTML Directly.')
                    : t('blocked_full_document', 'This page is a complete HTML document, so saving here would discard its protected shell.');

        $('.metasync-save-button')
            .prop('disabled', true)
            .attr('title', t('blocked_save_disabled', 'Saving is disabled to protect this page from being rewritten'));

        if (!$panel.length) {
            return;
        }

        $panel.find('.metasync-load-failure-title')
            .text(t('blocked_title', 'This page cannot be saved from the visual editor'));
        $panel.find('.metasync-load-failure-message').text(message);
        $panel.find('.metasync-load-failure-detail').hide();

        // Non-fatal styling: the canvas stays visible and usable for reading,
        // so the notice sits above it rather than covering it.
        $panel.removeClass('metasync-load-failure-fatal');

        // Reload cannot help here — the block is a property of the stored
        // page — so that button becomes the route to the lossless editor.
        const $primary = $panel.find('.metasync-load-failure-reload').off('click');

        if (metasyncEditor.direct_edit_url) {
            $primary
                .text(t('open_direct_editor', 'Edit HTML Directly'))
                .on('click', function(e) {
                    e.preventDefault();
                    // The URL is server-generated (get_edit_post_link), but the
                    // client still refuses to leave the site or sink the user
                    // onto a wrong same-origin path: only an absolute http(s)
                    // URL on this host navigates. Anything else — relative,
                    // another host, another scheme, or bare garbage — leaves
                    // the button inert. The host is compared rather than the
                    // origin: admin over https with the editor page on http
                    // (TLS-terminating proxy, force_ssl_admin) is the same
                    // site and must still work.
                    let editUrl;
                    try {
                        editUrl = new URL(metasyncEditor.direct_edit_url);
                    } catch (error) {
                        return;
                    }
                    if ((editUrl.protocol !== 'https:' && editUrl.protocol !== 'http:')
                        || editUrl.host !== document.location.host) {
                        return;
                    }
                    window.location.href = editUrl.href;
                })
                .show();
        } else {
            $primary.hide();
        }

        $panel.find('.metasync-load-failure-dismiss')
            .text(t('dismiss', 'Dismiss'))
            .off('click')
            .on('click', function(e) {
                e.preventDefault();
                $panel.attr('hidden', 'hidden');
            })
            .show();

        $panel.removeAttr('hidden');
        updateStatus('error');
    }

    /**
     * Resolve the grapesjs-blocks-basic plugin.
     *
     * Releases before 1.0.0 registered themselves under the name
     * 'gjs-blocks-basic'; 1.0.x only exposes a UMD export, so the plugin is
     * looked up by reference and the legacy registry name is only a fallback.
     *
     * @return {Function|undefined} The plugin function when available.
     */
    function resolveBlocksPlugin() {
        const exported = window['gjs-blocks-basic'];
        const plugin = exported && exported.default ? exported.default : exported;

        if (typeof plugin === 'function') {
            return plugin;
        }

        if (grapesjs.plugins && typeof grapesjs.plugins.get === 'function') {
            return grapesjs.plugins.get('gjs-blocks-basic');
        }

        return undefined;
    }

    /**
     * Report an asset-loading or start-up failure in the page.
     *
     * Only dependency names and the localized message are shown; no paths,
     * versions or server detail are exposed.
     *
     * @param {string} message Localized explanation.
     * @param {Array}  missing Names of the dependencies that did not load.
     * @param {Object} options Set fatal to true when the canvas is unusable.
     */
    function showLoadFailure(message, missing, options) {
        const settings = options || {};
        const $panel = $('#metasync-editor-load-failure');

        console.error('MetaSync HTML Editor: ' + message +
            (missing.length ? ' (' + missing.join(', ') + ')' : ''));

        if (!$panel.length) {
            return;
        }

        $panel.find('.metasync-load-failure-title').text(metasyncEditor.i18n.load_failed_title);
        $panel.find('.metasync-load-failure-message').text(message);

        const $detail = $panel.find('.metasync-load-failure-detail');
        if (missing.length) {
            $detail.text(
                (metasyncEditor.i18n.load_failed_detail || '%s').replace('%s', missing.join(', '))
            ).show();
        } else {
            $detail.hide();
        }

        $panel.find('.metasync-load-failure-reload')
            .text(metasyncEditor.i18n.reload)
            .off('click')
            .on('click', function(e) {
                e.preventDefault();
                window.location.reload();
            });

        $panel.toggleClass('metasync-load-failure-fatal', !!settings.fatal);
        // Clear `hidden` rather than calling .show(), which would set an inline
        // display and break the panel's flex centering.
        $panel.removeAttr('hidden');

        if (settings.fatal) {
            $('.metasync-save-button')
                .prop('disabled', true)
                .attr('title', metasyncEditor.i18n.save_disabled);
        } else {
            // Non-fatal: let the notice be dismissed and keep editing.
            $panel.find('.metasync-load-failure-dismiss')
                .text(metasyncEditor.i18n.dismiss)
                .off('click')
                .on('click', function(e) {
                    e.preventDefault();
                    $panel.hide();
                })
                .show();
        }

        updateStatus('error');
    }

    /**
     * Sidebar panels, in switcher order.
     *
     * Each entry maps a switcher button to the sidebar panel it reveals, the
     * command that activates it, and the localized-label key for its title.
     *
     * @type {Array<Object>}
     */
    const SIDEBAR_PANELS = [
        { id: 'styles', command: 'show-styles', icon: 'dashicons-art', labelKey: 'panel_styles', fallback: 'Styles' },
        { id: 'traits', command: 'show-traits', icon: 'dashicons-admin-generic', labelKey: 'panel_settings', fallback: 'Settings' },
        { id: 'layers', command: 'show-layers', icon: 'dashicons-menu', labelKey: 'panel_layers', fallback: 'Layers' },
        { id: 'blocks', command: 'show-blocks', icon: 'dashicons-grid-view', labelKey: 'panel_blocks', fallback: 'Blocks' }
    ];

    /**
     * Resolve a localized string with an English fallback.
     *
     * @param {string} key     Property under metasyncEditor.i18n.
     * @param {string} fallback Used when the payload predates the key.
     * @return {string}
     */
    function t(key, fallback) {
        return (metasyncEditor.i18n && metasyncEditor.i18n[key]) || fallback;
    }

    /**
     * Show a transient action notice in the page's live region.
     *
     * alert() blocks the UI thread, cannot be styled or dismissed by
     * keyboard, and is unreachable to screen-reader users mid-flow; the
     * notice element is announced automatically instead.
     *
     * @param {string} message Localized message to display.
     */
    let noticeTimer = null;
    // The "Saved!" → restore-label timer, cleared whenever a newer save
    // supersedes it.
    let savedRestoreTimer = null;
    // The button's idle label, captured once at handler-init (before any
    // save can relabel it). Capturing from the button at save time instead
    // would snapshot "Saved!" when saves overlap and never restore the real
    // idle label.
    let idleSaveButtonLabel = null;
    function showNotice(message) {
        const $notice = $('#metasync-editor-notice');

        if (!$notice.length) {
            window.alert(message);
            return;
        }

        $notice.text(message).removeAttr('hidden');

        if (noticeTimer) {
            clearTimeout(noticeTimer);
        }
        noticeTimer = setTimeout(function() {
            $notice.attr('hidden', true);
        }, 6000);
    }

    /**
     * Render the sidebar's panel switcher buttons.
     *
     * The buttons are created in the sidebar itself rather than as GrapesJS
     * panel buttons, so the editor re-rendering its panels cannot detach them.
     */
    function buildPanelSwitcher() {
        const $switcher = $('#metasync-editor-panel-switcher');

        if (!$switcher.length) {
            return;
        }

        $switcher.empty();

        SIDEBAR_PANELS.forEach(function(panel) {
            const label = t(panel.labelKey, panel.fallback);
            const $button = $('<button/>', {
                type: 'button',
                'class': 'metasync-panel-switch',
                'data-metasync-panel-target': panel.id,
                'aria-pressed': 'false',
                title: label
            });

            $button.append($('<span/>', { 'class': 'dashicons ' + panel.icon, 'aria-hidden': 'true' }));
            $button.append($('<span/>', { 'class': 'metasync-panel-switch-label', text: label }));
            $button.on('click', function() {
                editor.runCommand(panel.command);
            });

            $switcher.append($button);
        });

        showPanel('styles');
    }

    /**
     * Reveal one sidebar panel and mark its switcher button active.
     *
     * @param {string} panelId Identifier from SIDEBAR_PANELS.
     */
    function showPanel(panelId) {
        SIDEBAR_PANELS.forEach(function(panel) {
            const isActive = panel.id === panelId;
            const target = document.getElementById('metasync-panel-' + panel.id);

            if (target) {
                target.hidden = !isActive;
            }

            $('.metasync-panel-switch[data-metasync-panel-target="' + panel.id + '"]')
                .toggleClass('is-active', isActive)
                .attr('aria-pressed', isActive ? 'true' : 'false');
        });
    }

    // ASCII whitespace per the HTML spec, shared by every tokenizer decision
    // below. Deliberately not \s: JavaScript's \s matches U+00A0 and PHP's
    // does not, and the two tokenizers must agree on where a tag name or an
    // unquoted attribute value ends. Vertical tab (0x0B) is absent too — no
    // HTML tokenizer state treats it as whitespace, so after '=' the browser
    // reads it as the first byte of an unquoted value, and treating it as a
    // gap let a quote there swallow live markup.
    const TAG_WS = /[ \t\n\r\f]/;

    // Lowercase ASCII letters only. String.prototype.toLowerCase() is not
    // length-preserving (İ lowercases to two UTF-16 units), so any offset
    // found on a toLowerCase() copy is shifted against the original —
    // here offsets are always mapped back onto the real text.
    function asciiLower(value) {
        return value.replace(/[A-Z]/g, function (letter) { return letter.toLowerCase(); });
    }

    // Elements whose content the HTML tokenizer treats as text in HTML
    // content; markup inside them never executes. <script> is included for
    // structure only — callers emit its start tag before skipping.
    const RAW_TEXT_ELEMENTS = {
        title: 1, textarea: 1, style: 1, xmp: 1,
        iframe: 1, noembed: 1, noframes: 1, noscript: 1, script: 1
    };

    // Parse one tag starting at '<' with the spec's attribute states: a quote
    // opens a value only right after '=', a solidus separates attributes (and
    // self-closes only when '>' follows immediately — a slash inside an
    // unquoted value is part of that value). Mirrors the server's
    // parse_html_tag(); the two must stay in lockstep or the client splits a
    // document at different offsets than the server stored.
    function parseTagAt(value, start) {
        const length = value.length;
        let pos = start + 1;
        let closing = false;
        if (value[pos] === '/') {
            closing = true;
            pos++;
        }
        const nameStart = pos;
        while (pos < length) {
            const char = value[pos];
            if (char === '>' || char === '/' || TAG_WS.test(char)) {
                break;
            }
            pos++;
        }
        if (pos >= length) {
            return null;
        }
        const name = value.slice(nameStart, pos).toLowerCase();
        if (!name) {
            return null;
        }
        let selfClosing = false;
        while (pos < length) {
            const char = value[pos];
            if (char === '>') {
                break;
            }
            if (char === '/') {
                selfClosing = value[pos + 1] === '>';
                pos++;
                continue;
            }
            if (TAG_WS.test(char)) {
                pos++;
                continue;
            }
            const attrStart = pos;
            if (value[pos] === '=') {
                // Spec: an '=' where an attribute name should start begins
                // a name that includes it. Consuming it as the value
                // separator instead let a following quote swallow real
                // markup (<p ="x><img onerror=…>"> hid the img).
                pos++;
            }
            while (pos < length) {
                const char2 = value[pos];
                if (char2 === '>' || char2 === '/' || char2 === '=' || TAG_WS.test(char2)) {
                    break;
                }
                pos++;
            }
            // Optional whitespace may sit between an attribute name and its
            // '=' — onload = "x" is one attribute, not onload plus a stray
            // value — so the gap must not split them apart.
            while (pos < length && TAG_WS.test(value[pos])) {
                pos++;
            }
            if (value[pos] !== '=') {
                continue;
            }
            pos++;
            while (pos < length && TAG_WS.test(value[pos])) {
                pos++;
            }
            const quote = value[pos];
            if (quote === "'" || quote === '"') {
                pos++;
                const valueEnd = value.indexOf(quote, pos);
                if (valueEnd === -1) {
                    return null;
                }
                pos = valueEnd + 1;
            } else {
                while (pos < length) {
                    const char2 = value[pos];
                    if (char2 === '>' || TAG_WS.test(char2)) {
                        break;
                    }
                    pos++;
                }
            }
        }
        if (pos >= length) {
            return null;
        }
        return {
            name: name,
            closing: closing,
            selfClosing: selfClosing,
            end: pos,
            raw: value.slice(start, pos + 1)
        };
    }

    // Offset of the '<' starting the first browser-honoured end tag of a
    // raw-text element: the name must terminate at whitespace, '/', or
    // '>'. rawTextEndAt returns the '>' of that tag, parsed with the
    // attribute states because it may carry attributes.
    function rawTextCloseStartAt(value, from, name) {
        const needle = '</' + name.toLowerCase();
        const lower = asciiLower(value);
        let at = from;
        for (;;) {
            const found = lower.indexOf(needle, at);
            if (found === -1) {
                return null;
            }
            const next = value[found + needle.length];
            if (next === '>' || next === '/' || TAG_WS.test(next)) {
                return found;
            }
            at = found + needle.length;
        }
    }

    function rawTextEndAt(value, from, name) {
        const found = rawTextCloseStartAt(value, from, name);
        if (null === found) {
            return null;
        }
        const endTag = parseTagAt(value, found);
        return endTag ? endTag.end : null;
    }

    function splitDocument(html) {
        const value = String(html || '');
        let open = null;
        let close = null;
        // Raw text applies only in HTML content; inside SVG/MathML foreign
        // content those elements are ordinary markup. Where the browser's
        // foreign content ends is not countable by a linear scan (mismatched
        // closers are ignored, integration points and breakout tags return
        // to HTML mid-tree), so remember that foreign content was opened and
        // treat every later raw-text name as ambiguous.
        let foreignSeen = false;
        for (let i = 0; i < value.length; i++) {
            if (value[i] !== '<') {
                continue;
            }
            // HTML tokenizer rule: '<' opens markup only before a letter,
            // '/', '!' or '?'; anything else is prose text. The explicit
            // check matters: without it an apostrophe in prose ("It's")
            // would enter the tag parser and swallow everything up to the
            // next quote, failing the split for ordinary documents.
            const after = value[i + 1] || '';
            if (!(/[a-z]/i.test(after) || after === '/' || after === '!' || after === '?')) {
                continue;
            }
            if (value.slice(i, i + 4) === '<!--') {
                // Comments also close at '--!>' and the abrupt '<!-->' /
                // '<!--->' forms, matching the HTML spec and the server scan.
                const next = value[i + 4] || '';
                const next2 = value[i + 5] || '';
                if (next === '>' || (next === '-' && next2 === '>')) {
                    i += next === '>' ? 4 : 5;
                    continue;
                }
                const dashEnd = value.indexOf('-->', i + 4);
                const bangEnd = value.indexOf('--!>', i + 4);
                let end = dashEnd;
                if (end === -1 || (bangEnd !== -1 && bangEnd < end)) {
                    end = bangEnd;
                }
                if (end === -1) {
                    return null;
                }
                i = (value[end + 2] === '!') ? end + 3 : end + 2;
                continue;
            }
            const head = value.slice(i, i + 9).toLowerCase();
            const isDoctype = head === '<!doctype';
            if (foreignSeen && head === '<![cdata[') {
                // In foreign content the browser ends a CDATA section at
                // ']]>', not at the first '>' the bogus-comment rule below
                // would use. Markup between those two readings is live to
                // the browser and invisible here, so refuse the document.
                return null;
            }
            const slashBogus = after === '/' && !/[a-z]/i.test(value[i + 2] || '');
            if ((after === '!' && !isDoctype) || after === '?' || slashBogus) {
                // Bogus comments end at the first '>' — the browser never
                // parses their content as markup, so neither may the splitter;
                // a quote inside must not swallow what follows.
                const bogusEnd = value.indexOf('>', i + 2);
                if (bogusEnd === -1) {
                    return null;
                }
                i = bogusEnd;
                continue;
            }
            if (isDoctype) {
                const gt = value.indexOf('>', i + 9);
                if (gt === -1) {
                    return null;
                }
                i = gt;
                continue;
            }
            const tag = parseTagAt(value, i);
            if (!tag) {
                return null; // unterminated tag or quote: fail closed, like the server
            }
            if ((tag.name === 'svg' || tag.name === 'math') && !tag.closing && !tag.selfClosing) {
                foreignSeen = true;
            }
            if (tag.name === 'body') {
                // A trailing slash (`<body/>`) is an opening tag to the HTML
                // parser — the self-closing flag is ignored on non-void
                // elements — and to the server tokenizer. Accept it here so
                // both sides split the document at the same offset. Duplicate
                // handling mirrors the server: first open wins, last close
                // wins, and a close that lands before the open is refused
                // below rather than sliced as a negative span.
                if (tag.closing) {
                    close = { start: i, end: tag.end + 1 };
                } else if (!open) {
                    open = { start: i, end: tag.end + 1 };
                }
                i = tag.end;
                continue;
            }
            i = tag.end;
            if (tag.closing) {
                continue;
            }
            if (!foreignSeen && tag.name === 'plaintext') {
                break; // everything after <plaintext> is text
            }
            if (foreignSeen && (RAW_TEXT_ELEMENTS[tag.name] || tag.name === 'plaintext')) {
                // <plaintext> is unconditionally refused: everything after it
                // is text to the browser in both readings, and the splitter
                // has no honest way to bound the document.
                if (tag.name === 'plaintext') {
                    return null;
                }
                // Other raw-text names inside foreign content are accepted
                // only when the browser's two readings agree that no element
                // boundary lies inside: raw text containing no '<' has the
                // same token boundaries whether the element is parsed as
                // raw text or as ordinary foreign markup. Any '<' between
                // the open tag and the browser-honoured close means the
                // markup reading sees elements the raw-text reading hides,
                // so refuse.
                const closeStart = rawTextCloseStartAt(value, tag.end + 1, tag.name);
                if (null === closeStart) {
                    return null;
                }
                const closeTag = parseTagAt(value, closeStart);
                if (!closeTag) {
                    return null;
                }
                const lt = value.indexOf('<', tag.end + 1);
                if (-1 !== lt && lt < closeStart) {
                    return null;
                }
                i = closeTag.end;
                continue;
            }
            if (!foreignSeen && RAW_TEXT_ELEMENTS[tag.name]) {
                const rawEnd = rawTextEndAt(value, tag.end + 1, tag.name);
                if (null === rawEnd) {
                    return null;
                }
                i = rawEnd;
            }
        }
        if (!open || !close || close.start < open.end) {
            return null;
        }
        return {
            prefix: value.slice(0, open.end),
            body: value.slice(open.end, close.start),
            suffix: value.slice(close.start),
            bodyStart: open.start
        };
    }

    function stripBodyWrapper(html) {
        const value = String(html || '');
        const open = value.match(/^\s*<body\b/i);
        if (!open) {
            return value;
        }
        // Quote-aware search for the tag's real end: a value containing '>'
        // (`data-x="a>b"`) would end a naive [^>]* scan inside the attribute
        // and leave the wrapper unstripped, nesting a second body tag into
        // the merged document.
        let quote = '';
        let end = -1;
        for (let i = open[0].length; i < value.length; i++) {
            const char = value[i];
            if (quote) {
                if (char === quote) {
                    quote = '';
                }
            } else if (char === '"' || char === "'") {
                quote = char;
            } else if (char === '>') {
                end = i;
                break;
            }
        }
        if (end === -1) {
            return value;
        }
        const tail = value.match(/<\/body>\s*$/i);
        if (!tail) {
            return value;
        }
        return value.slice(end + 1, value.length - tail[0].length);
    }

    function mergeDocument(original, body, css) {
        const parts = splitDocument(original);
        if (!parts) {
            return null;
        }
        // The strip tracks how much it removed and where, so the splice
        // below can rebalance the splitter's <body> offset instead of
        // re-searching the already-stripped text.
        let removedBeforeBody = 0;
        let prefix = parts.prefix.replace(/\n?<!-- metasync-editor-css:start -->\s*<style>[\s\S]*?<\/style>\s*<!-- metasync-editor-css:end -->\s*/g, function (match) {
            // parts.prefix ends at the body open tag's '>', so any removal
            // happened before the body by construction.
            removedBeforeBody += match.length;
            return '';
        });
        if (css && css.trim()) {
            // '</style' inside the CSS (a content:"</style>" value, a
            // comment) would end the block's element early and make the
            // block non-canonical on the server, failing every save.
            const block = '\n<!-- metasync-editor-css:start -->\n<style>' + escapeStyleClose(css.trim()) + '</style>\n<!-- metasync-editor-css:end -->\n';
            // The insertion point is the tokenizer's closing </head> token,
            // never a text search: a '</head>' literal inside a head comment
            // would otherwise place the managed CSS inside that comment, and
            // every later save would fail the shell comparison.
            const headEnd = lastHeadCloseAt(prefix);
            if (headEnd === -1) {
                // Splice at the splitter's <body> offset, not a text search:
                // a '<body' inside an attribute value (data-x="<body") would
                // otherwise place the managed CSS inside that value.
                const bodyStart = parts.bodyStart - removedBeforeBody;
                prefix = bodyStart <= 0 ? prefix + block : prefix.slice(0, bodyStart) + block + prefix.slice(bodyStart);
            } else {
                prefix = prefix.slice(0, headEnd) + block + prefix.slice(headEnd);
            }
        }
        return prefix + stripBodyWrapper(body) + parts.suffix;
    }

    // Escape literal '</style' byte sequences so the managed block's style
    // element cannot end inside the CSS. '\3c ' is the CSS escape for '<'
    // inside strings (the trailing space terminates it) and is inert text
    // inside comments, so both contexts render the same value as before.
    function escapeStyleClose(css) {
        return String(css || '').replace(/<\/style/gi, '\\3c /style');
    }

    // Offset of the last real closing </head> tag in a prefix, from the
    // tokenizer walk — comments, quoted attribute values and raw-text
    // interiors cannot fake one.
    function lastHeadCloseAt(prefix) {
        const spans = findTagSpans(prefix, 'head', true);
        return spans.length ? spans[spans.length - 1].offset : -1;
    }

    // Collect every full opening tag of a name using the same tokenizer the
    // document splitter runs — bogus comments end at '>', quotes only open
    // values after '=', and raw-text interiors are skipped — so tag lists and
    // split offsets can never disagree with each other or with the server.
    function findAllOpenTags(html, tagName) {
        return findTagSpans(html, tagName, false).map(function (span) { return span.raw; });
    }

    // The shared tokenizer walk behind findAllOpenTags and lastHeadCloseAt:
    // collects every REAL tag of one name — open or closing — as spans.
    function findTagSpans(html, tagName, wantClosing) {
        const value = String(html || '');
        const wanted = String(tagName || '').toLowerCase();
        const closing = !!wantClosing;
        const spans = [];
        let foreignSeen = false;
        let i = 0;
        while (i < value.length) {
            if (value[i] !== '<') {
                i++;
                continue;
            }
            // Tokenizer rule: '<' before a letter, '/', '!' or '?' only.
            const after = value[i + 1] || '';
            if (!(/[a-z]/i.test(after) || after === '/' || after === '!' || after === '?')) {
                i++;
                continue;
            }
            if (value.slice(i, i + 4) === '<!--') {
                // Comments close at '-->', '--!>' and the abrupt '<!-->' /
                // '<!--->' forms, matching the HTML spec and the server scan.
                const next = value[i + 4] || '';
                const next2 = value[i + 5] || '';
                if (next === '>' || (next === '-' && next2 === '>')) {
                    i += next === '>' ? 5 : 6;
                    continue;
                }
                const dashEnd = value.indexOf('-->', i + 4);
                const bangEnd = value.indexOf('--!>', i + 4);
                let end = dashEnd;
                if (end === -1 || (bangEnd !== -1 && bangEnd < end)) {
                    end = bangEnd;
                }
                if (end === -1) {
                    break;
                }
                i = (value[end + 2] === '!') ? end + 4 : end + 3;
                continue;
            }
            const head = value.slice(i, i + 9).toLowerCase();
            const isDoctype = head === '<!doctype';
            if (foreignSeen && head === '<![cdata[') {
                // In foreign content a CDATA section runs to ']]>' while the
                // bogus-comment rule below stops at the first '>'; markup
                // between those readings is invisible to this scan. This
                // consumer is display-only, so stop scanning — same shape as
                // its other unterminated-input exits.
                break;
            }
            const slashBogus = after === '/' && !/[a-z]/i.test(value[i + 2] || '');
            if ((after === '!' && !isDoctype) || after === '?' || slashBogus) {
                // Bogus comments end at the first '>'.
                const bogusEnd = value.indexOf('>', i + 2);
                if (bogusEnd === -1) {
                    break;
                }
                i = bogusEnd + 1;
                continue;
            }
            if (isDoctype) {
                const gt = value.indexOf('>', i + 9);
                if (gt === -1) {
                    break;
                }
                i = gt + 1;
                continue;
            }
            const tag = parseTagAt(value, i);
            if (!tag) {
                break; // unterminated tag or quote
            }
            if ((tag.name === 'svg' || tag.name === 'math') && !tag.closing && !tag.selfClosing) {
                foreignSeen = true;
            }
            if (tag.closing === closing && tag.name === wanted) {
                spans.push({ raw: tag.raw, offset: i, end: tag.end });
            }
            i = tag.end;
            if (tag.closing) {
                continue;
            }
            if (!foreignSeen && tag.name === 'plaintext') {
                break;
            }
            if (foreignSeen && (RAW_TEXT_ELEMENTS[tag.name] || tag.name === 'plaintext')) {
                // Raw-text names after foreign content opened: accepted only
                // when the raw text holds no '<' (the two browser readings
                // then agree there is no element boundary inside), the same
                // rule as the splitter. Anything richer or unterminated stops
                // this display-only scan — same shape as its other exits.
                if (tag.name !== 'plaintext') {
                    const closeStart = rawTextCloseStartAt(value, tag.end + 1, tag.name);
                    const closeTag = null === closeStart ? null : parseTagAt(value, closeStart);
                    if (closeTag) {
                        const lt = value.indexOf('<', tag.end + 1);
                        if (-1 === lt || lt >= closeStart) {
                            i = closeTag.end;
                            continue;
                        }
                    }
                }
                break;
            }
            if (!foreignSeen && RAW_TEXT_ELEMENTS[tag.name]) {
                const rawEnd = rawTextEndAt(value, tag.end + 1, tag.name);
                if (null === rawEnd) {
                    break;
                }
                i = rawEnd;
            }
        }
        return spans;
    }

    function extractManagedCss(html) {
        // Every managed block, mirroring the global strip the server performs.
        const blocks = String(html || '').match(/<!--\s*metasync-editor-css:start\s*-->[\s\S]*?<!--\s*metasync-editor-css:end\s*-->/gi) || [];
        return blocks.map(function (block) {
            const style = block.match(/<style\b[^>]*>([\s\S]*?)<\/style>/i);
            return style ? style[1] : '';
        }).join('\n');
    }

    // Split a stylesheet into top-level rule blocks. At-rules with blocks
    // (@media, @supports) stay whole, comments are skipped, and quoted
    // strings never trip the brace counter.
    function splitCssRules(css) {
        const value = String(css || '');
        const rules = [];
        let start = 0;
        let depth = 0;
        let quote = '';
        const push = function (end) {
            const chunk = value.slice(start, end).replace(/\/\*[\s\S]*?\*\//g, '').trim();
            if (chunk && chunk !== ';') {
                rules.push(chunk);
            }
        };
        for (let i = 0; i < value.length; i++) {
            const char = value[i];
            if (quote) {
                if (char === '\\') {
                    i++;
                } else if (char === quote) {
                    quote = '';
                }
            } else if (char === '/' && value[i + 1] === '*') {
                const close = value.indexOf('*/', i + 2);
                i = close === -1 ? value.length : close + 1;
            } else if (char === '"' || char === "'") {
                quote = char;
            } else if (char === '{') {
                depth++;
            } else if (char === '}') {
                depth--;
                if (depth <= 0) {
                    depth = 0;
                    push(i + 1);
                    start = i + 1;
                }
            } else if (char === ';' && depth === 0) {
                push(i);
                start = i + 1;
            }
        }
        push(value.length);
        return rules;
    }

    // A rule's selector text, with comments and formatting noise removed, so
    // raw and composer-serialized spellings of the same selector compare
    // equal.
    function cssRuleSelector(rule) {
        const brace = rule.indexOf('{');
        const head = brace === -1 ? rule : rule.slice(0, brace);
        return head
            .replace(/\/\*[\s\S]*?\*\//g, '')
            .replace(/\s+/g, ' ')
            .trim();
    }

    // A stylesheet flattened into addressable items: top-level rules keep
    // their whole text, while @media/@supports wrappers are opened so the
    // rules inside them compare and re-emit individually — otherwise one
    // edited rule inside a wrapper drags the whole authored block into the
    // managed copy, and the copy count grows every reload cycle.
    function flattenCssItems(css) {
        const items = [];
        splitCssRules(String(css || '')).forEach(function (chunk) {
            const brace = chunk.indexOf('{');
            const head = cssRuleSelector(chunk);
            if (brace !== -1 && head.charAt(0) === '@' && /^@(media|supports|layer|container)\b/i.test(head)) {
                flattenCssItems(chunk.slice(brace + 1, chunk.lastIndexOf('}'))).forEach(function (item) {
                    items.push({ wrappers: [head].concat(item.wrappers), selector: item.selector, text: item.text });
                });
            } else {
                items.push({ wrappers: [], selector: head, text: chunk });
            }
        });
        return items;
    }

    function cssItemKey(item) {
        return item.wrappers.join('\u0001') + '\u0000' + item.text;
    }

    // Wrapper spelling drifts between the authored source ("@media print",
    // "@media(max-width:600px)") and GrapesJS serialisation ("@media print"),
    // and getCss() emits media blocks in reverse collection order, so
    // wrappers compare case- and whitespace-insensitively for attribution.
    function cssWrapperSignature(wrapper) {
        return String(wrapper).toLowerCase().replace(/\s+/g, '');
    }

    // Wrappers plus selector identify a rule's position in the document
    // regardless of how its declarations are serialized.
    function cssItemSignature(item) {
        return item.wrappers.map(cssWrapperSignature).join('\u0001') + '\u0001' + item.selector;
    }

    // Classify every <style> block of the source document: the managed block,
    // an authored head block (preserved verbatim on save), or a body block
    // (lifted out of the HTML by GrapesJS, so its rules must be re-emitted
    // through the managed block or they are lost).
    function sourceStyleRegions(html) {
        const value = String(html || '');
        const documentParts = splitDocument(value);
        const bodyAt = documentParts ? documentParts.bodyStart : value.length;
        const managedSpans = [];
        const marker = /<!--\s*metasync-editor-css:start\s*-->[\s\S]*?<!--\s*metasync-editor-css:end\s*-->/gi;
        let span;
        while ((span = marker.exec(value))) {
            managedSpans.push([span.index, span.index + span[0].length]);
        }
        const regions = [];
        // Real <style> elements come from the tokenizer walk, not a regex:
        // a '<style' inside a comment or a quoted attribute value is not
        // markup, and treating commented-out styles as live CSS silently
        // activated them on save.
        findTagSpans(value, 'style', false).forEach(function (span) {
            const managed = managedSpans.some(function (pair) {
                return span.offset >= pair[0] && span.offset < pair[1];
            });
            const contentStart = span.end + 1;
            const closeStart = rawTextCloseStartAt(value, contentStart, 'style');
            if (null === closeStart) {
                return; // unterminated style: the splitter already refused it
            }
            regions.push({
                region: managed ? 'managed' : (span.offset < bodyAt ? 'head' : 'body'),
                text: value.slice(contentStart, closeStart)
            });
        });
        return regions;
    }

    /**
     * Record which composer rules belong to the authored head.
     *
     * Styles reach the composer in document order — head styles, the managed
     * block, then body <style> elements — and each loaded rule is attributed
     * by matching its wrapper and selector against the source's expected
     * entries, keyed by signature because getCss() reorders @media blocks.
     * Attributed head rules (in the composer's own serialization, so
     * unchanged rules compare exactly at save time) form the base the editor
     * must not re-publish; managed and body rules are already owned by it.
     *
     * Runs once per session, before the first user edit.
     */
    function captureSessionCssBaseline() {
        if (!editor || hasUnsavedChanges || sessionBaselineLocked) {
            return;
        }
        const current = flattenCssItems(editor.getCss());
        // The canvas reset rules always lead the composer output; peel as
        // many as were captured before the source styles were loaded.
        const resets = (sessionResetCssItems || []).slice();
        let first = 0;
        while (first < current.length) {
            const key = cssItemKey(current[first]);
            if (!resets.some(function (reset) { return cssItemKey(reset) === key; })) {
                break;
            }
            resets.splice(resets.findIndex(function (reset) { return cssItemKey(reset) === key; }), 1);
            first++;
        }
        const loaded = current.slice(first);
        const expected = [];
        sourceStyleRegions(sourceHtml).forEach(function (region) {
            flattenCssItems(region.text).forEach(function (item) {
                expected.push({ region: region.region, signature: cssItemSignature(item) });
            });
        });
        // Attribute by signature, not position: getCss() reorders @media
        // blocks, so an in-order walk would strand a reordered rule as owned
        // and re-publish it. Each expected entry is consumed once; loaded
        // duplicates of one signature consume the source's entries for that
        // signature in document order.
        const expectedBySignature = {};
        expected.forEach(function (entry) {
            (expectedBySignature[entry.signature] = expectedBySignature[entry.signature] || []).push(entry.region);
        });
        const consumed = {};
        const headItems = [];
        loaded.forEach(function (item) {
            const signature = cssItemSignature(item);
            const regions = expectedBySignature[signature];
            const index = consumed[signature] || 0;
            if (!regions || index >= regions.length) {
                return; // reshaped or minted this session: owned, never base
            }
            consumed[signature] = index + 1;
            if (regions[index] === 'head') {
                headItems.push(item);
            }
        });
        sessionHeadCssItems = headItems;
        sessionLoadCssItems = loaded;
    }

    // Split a rule body into [property, value] pairs; quotes and parentheses
    // keep data URIs and content strings whole.
    function parseCssDeclarations(ruleText) {
        const brace = ruleText.indexOf('{');
        const inner = brace === -1 ? ruleText : ruleText.slice(brace + 1, ruleText.lastIndexOf('}'));
        const pairs = [];
        let start = 0;
        let quote = '';
        let parens = 0;
        const push = function (end) {
            const chunk = inner.slice(start, end).trim();
            const colon = chunk.indexOf(':');
            if (chunk && colon > 0) {
                pairs.push([chunk.slice(0, colon).trim(), chunk.slice(colon + 1).trim()]);
            }
        };
        for (let i = 0; i < inner.length; i++) {
            const char = inner[i];
            if (quote) {
                if (char === '\\') {
                    i++;
                } else if (char === quote) {
                    quote = '';
                }
            } else if (char === '"' || char === "'") {
                quote = char;
            } else if (char === '(') {
                parens++;
            } else if (char === ')') {
                parens--;
            } else if (char === ';' && parens <= 0) {
                push(i);
                start = i + 1;
            }
        }
        push(inner.length);
        return pairs;
    }

    function serializeCssRule(selector, pairs) {
        const merged = {};
        const order = [];
        pairs.forEach(function (pair) {
            if (!(pair[0] in merged)) {
                order.push(pair[0]);
                merged[pair[0]] = pair[1];
                return;
            }
            // Later declarations win, EXCEPT that an earlier !important
            // beats a later plain value — that is the cascade the source
            // document had, and folding it away silently flipped styling
            // like .x{margin-top:10px !important;margin-top:0}.
            const previous = merged[pair[0]];
            if (/!important/i.test(previous) && !/!important/i.test(pair[1])) {
                return;
            }
            merged[pair[0]] = pair[1];
        });
        if (!order.length) {
            return '';
        }
        return selector + '{' + order.map(function (prop) {
            return prop + ':' + merged[prop];
        }).join(';') + '}';
    }

    /**
     * Keep only the rules the editor owns: everything the composer holds
     * minus the canvas resets and the attributed head base. Owned duplicates
     * for one selector are the previous managed copy, a body rule, and the
     * user's edit colliding; their declarations merge in order (later wins
     * per property — exactly the cascade the document had), and one rule is
     * re-emitted per selector under each wrapper.
     */
    function removeAuthoredCssRules(css) {
        const current = flattenCssItems(String(css || ''));
        const pending = {};
        (sessionResetCssItems || []).concat(sessionHeadCssItems || []).forEach(function (item) {
            const key = cssItemKey(item);
            pending[key] = (pending[key] || 0) + 1;
        });
        const owned = current.filter(function (item) {
            const key = cssItemKey(item);
            if ((pending[key] || 0) > 0) {
                pending[key]--;
                return false;
            }
            return true;
        });
        const plain = [];
        const groups = {};
        const groupOrder = [];
        owned.forEach(function (item) {
            if (!item.selector || item.selector.charAt(0) === '@') {
                plain.push(item.text);
                return;
            }
            const key = cssItemSignature(item);
            if (!groups[key]) {
                groups[key] = [];
                groupOrder.push(key);
            }
            groups[key].push(item);
        });
        const parts = plain.slice();
        groupOrder.forEach(function (key) {
            const group = groups[key];
            const pairs = [];
            group.forEach(function (item) {
                parseCssDeclarations(item.text).forEach(function (pair) {
                    pairs.push(pair);
                });
            });
            const selector = serializeCssRule(group[0].selector, pairs);
            if (group[0].wrappers.length) {
                let wrapped = selector;
                for (let i = group[0].wrappers.length - 1; i >= 0; i--) {
                    wrapped = group[0].wrappers[i] + '{' + wrapped + '}';
                }
                parts.push(wrapped);
            } else {
                parts.push(selector);
            }
        });
        return parts.filter(Boolean).join('\n');
    }

    /**
     * Fold a same-selector duplicate into the rule the user just touched.
     *
     * Loading a document leaves the composer holding two rules for a styled
     * selector: the authored one and the managed one. A style-manager edit
     * then reshapes the first of them, so the stale loaded rule keeps
     * winning the cascade in the canvas — the user picks a color and the
     * canvas keeps the old one. Whenever a rule is added or its style
     * changes, its declarations are merged over any other rule with the
     * same selector and the old copies removed, leaving one rule carrying
     * the values the user chose. At-rule blocks (@media) are left alone:
     * their nested rules do not compare by selector alone.
     */
    function reconcileComposerDuplicates(changed) {
        if (reconcilingComposer) {
            return;
        }
        try {
            if (changed.get('atRule') || changed.get('mediaText')) {
                return;
            }
            const selector = changed.selectorsToString();
            const collection = editor.CssComposer.getAll();
            const merged = {};
            const stale = [];
            collection.forEach(function (rule) {
                if (rule === changed || rule.get('atRule') || rule.get('mediaText')) {
                    return;
                }
                if (rule.selectorsToString() !== selector) {
                    return;
                }
                Object.assign(merged, rule.getStyle());
                stale.push(rule);
            });
            if (!stale.length) {
                return;
            }
            Object.assign(merged, changed.getStyle());
            reconcilingComposer = true;
            changed.setStyle(merged);
            stale.forEach(function (rule) {
                collection.remove(rule);
            });
        } catch (error) {
            // Reconcile polishes live display and rule hygiene; it must never
            // break the edit that triggered it.
        } finally {
            reconcilingComposer = false;
        }
    }

    function readTagAttribute(tag, name) {
        const match = String(tag || '').match(new RegExp("(?:^|\\s)" + name + "\\s*=\\s*(?:\\\"([^\\\"]*)\\\"|'([^']*)'|([^\\s>]+))", 'i'));
        return match ? (match[1] || match[2] || match[3] || '') : '';
    }

    function authoredBodyAttributes(html) {
        // Reuse the save path's own quote- and comment-aware scanner so the
        // canvas mirrors the body tag the stored document carries. A naive
        // first-'>' match truncates inside a quoted value — `data-x="a>b"`
        // would surface on the canvas as `data-x="a` — and whatever the
        // canvas shows, storage must agree with.
        const parts = splitDocument(html);
        if (!parts) {
            return {};
        }
        const at = asciiLower(parts.prefix).lastIndexOf('<body');
        if (at === -1) {
            return {};
        }
        const tag = parts.prefix.slice(at);
        const attrs = {};
        const re = /([a-z_:][a-z0-9:._-]*)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+)))?/gi;
        let item;
        while ((item = re.exec(tag))) {
            if (item[1].toLowerCase() !== 'body') {
                attrs[item[1]] = item[2] || item[3] || item[4] || '';
            }
        }
        return attrs;
    }

    function applyAuthoredBodyAttributes() {
        // A blocked page's body carries active markup (handlers among its
        // attributes); the canvas is same-origin with the editor, so nothing
        // of it is copied over.
        if (metasyncEditor.blocked_reason) {
            return;
        }
        const attrs = authoredBodyAttributes(sourceHtml);
        const body = editor.Canvas.getBody && editor.Canvas.getBody();
        if (!body) {
            return;
        }
        Object.keys(attrs).forEach(function(name) {
            if (/^on/i.test(name)) {
                return; // event handlers are active content, never copied into the canvas
            }
            body.setAttribute(name, attrs[name]);
        });
    }

    // Split CSS into string / non-string segments, honouring backslash
    // escapes inside strings, so rewrites meant for selectors and property
    // names never touch the contents of a literal ('a:b', "A:hover").
    function splitCssStrings(value) {
        const segments = [];
        let buffer = '';
        let quote = '';
        let escaped = false;
        for (let i = 0; i < value.length; i++) {
            const char = value[i];
            if (quote) {
                buffer += char;
                if (escaped) {
                    escaped = false;
                } else if (char === '\\') {
                    escaped = true;
                } else if (char === quote) {
                    segments.push({ text: buffer, inString: true });
                    buffer = '';
                    quote = '';
                }
            } else if (char === "'" || char === '"') {
                if (buffer) {
                    segments.push({ text: buffer, inString: false });
                    buffer = '';
                }
                quote = char;
                buffer = char;
            } else {
                buffer += char;
            }
        }
        if (buffer) {
            // An unterminated string swallows the rest; treat it as a string
            // so nothing inside it is rewritten.
            segments.push({ text: buffer, inString: quote !== '' });
        }
        return segments;
    }

    // Rewrite ONLY the wrapper's own composer-minted id selector to `body`:
    // it is re-minted every session, so a saved `#<id>` selector would go
    // stale. The rewrite targets a selector chunk that is EXACTLY the id
    // (optionally with pseudo-classes) — the only shape the composer mints
    // for the Body. A substring rewrite would also hit authored selectors
    // that merely contain the same id string (`#intro .card` with a wrapper
    // id of "intro" would become `body .card` and silently restyle the
    // page), so anything with a descendant/child tail is left untouched.
    // Runs BEFORE owned-rule grouping so a rule minted this session folds
    // with the loaded `body` rule — otherwise the managed block gains one
    // extra body{} rule per session.
    function rewriteWrapperSelectors(css, wrapperId) {
        let value = String(css || '');
        if (wrapperId) {
            const escaped = String(wrapperId).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            // Selector chunk = start of stylesheet / after { } , — then the
            // bare id with optional pseudo-classes, up to the block or the
            // next selector in the list.
            const wrapperIdToBody = new RegExp('(^|[{},])\\s*#' + escaped + '((?::[^\\s{,}]+)*)\\s*(?=[{,])', 'g');
            value = splitCssStrings(value).map(function(segment) {
                return segment.inString ? segment.text : segment.text.replace(wrapperIdToBody, function(_, prefix, pseudos) {
                    return prefix + 'body' + pseudos;
                });
            }).join('');
        }
        return value;
    }

    function normalizeGeneratedBodyCss(css, wrapperId) {
        const value = rewriteWrapperSelectors(css, wrapperId);
        return splitCssStrings(value).map(function(segment) {
            if (segment.inString) {
                return segment.text;
            }
            // Declaration-position words are normalized for transport, but
            // only in the one shape that is safe to touch: a fully
            // uppercase word is case-insensitive CSS either way (DIV:hover,
            // COLOR:red) and becomes its lowercase spelling. camelCase words
            // are deliberately left alone — no composer path emits camelCase
            // properties, and rewriting them corrupted legal mixed-case type
            // selectors like myWidget:hover.
            return segment.text.replace(/(^|[;{]\s*)([a-zA-Z][a-zA-Z0-9]*)(?=\s*:)/g, function(_, prefix, word) {
                if (/^[A-Z]+$/.test(word)) {
                    return prefix + word.toLowerCase();
                }
                return prefix + word;
            });
        }).join('');
    }

    // The wrapper's composer id, re-minted each session; '' when unavailable.
    function currentWrapperId() {
        try {
            const wrapper = editor && editor.getWrapper && editor.getWrapper();
            return (wrapper && wrapper.getId && wrapper.getId()) || '';
        } catch (error) {
            return '';
        }
    }
    function initializeEditor() {
        const rawContent = $('#metasync-html-content').val();
        sourceHtml = decodeSourceHtml() || rawContent;
        const documentParts = metasyncEditor.document_mode === 'full_document'
            ? splitDocument(sourceHtml)
            : null;
        const htmlContent = documentParts ? documentParts.body : rawContent;
        const blocksPlugin = resolveBlocksPlugin();
        const canvasStyles = findAllOpenTags(sourceHtml, 'link')
            .filter(function(link) { return /(?:^|\s)rel\s*=\s*(?:["']?)[^>]*stylesheet/i.test(link); })
            .map(function(link) {
                const href = readTagAttribute(link, 'href');
                if (!href) { return null; }
                try { return new URL(href, metasyncEditor.preview_url || window.location.href).href; } catch (error) { return href; }
            })
            .filter(Boolean);

        editor = grapesjs.init({
            container: '#metasync-gjs-editor',
            fromElement: false,
            height: 'calc(100vh - 112px)',
            width: 'auto',
            storageManager: false, // Disable built-in storage

            // Plugins. Passed by reference so the editor does not depend on the
            // library registering itself under a legacy global name.
            plugins: blocksPlugin ? [blocksPlugin] : [],
            pluginsOpts: {},

            // Enable double-click to edit text
            allowScripts: 0,
            showOffsets: 1,
            noticeOnUnload: 0,

            // Make text components editable
            richTextEditor: {
                actions: ['bold', 'italic', 'underline', 'strikethrough', 'link']
            },

            // Upload images through the plugin's AJAX endpoint. Without this
            // the asset manager has no upload URL and its upload button does
            // nothing at all — no request, no asset, no error.
            assetManager: {
                upload: metasyncEditor.ajax_url,
                uploadName: 'file',
                // Values must stay flat strings: the uploader FormData-appends
                // each param verbatim, so a nested object would serialize as
                // the literal "[object Object]".
                params: {
                    action: 'metasync_upload_image',
                    nonce: metasyncEditor.nonce,
                    post_id: metasyncEditor.post_id
                },
                multiUpload: false,
                // The endpoint can fail two ways: a WordPress envelope that
                // reports the error with HTTP 200, and a non-200 response
                // (expired nonce answers "-1" with 403, a fatal answers HTML
                // with 500). Both must reject here, or the asset manager
                // would add the error payload as a broken, imageless asset.
                customFetch: function (url, options) {
                    return fetch(url, options)
                        .then(function (response) {
                            if (!response.ok) {
                                return response.text().then(function (text) {
                                    var body = null;
                                    try {
                                        body = JSON.parse(text);
                                    } catch (error) {
                                        body = null;
                                    }
                                    return Promise.reject(body || { data: { message: 'HTTP ' + response.status } });
                                });
                            }
                            return response.text();
                        })
                        .then(function (text) {
                            var body;
                            try {
                                body = JSON.parse(text);
                            } catch (error) {
                                return text;
                            }
                            if (body && body.success === false) {
                                return Promise.reject(body);
                            }
                            return text;
                        });
                }
            },

            // Canvas settings
            canvas: {
                styles: canvasStyles,
                scripts: []
            },

            // Block Manager
            blockManager: {
                appendTo: '#metasync-editor-blocks',
                blocks: [
                    {
                        id: 'section',
                        label: '<div class="gjs-block-label">Section</div>',
                        content: '<section class="section"><h2>Section</h2><p>Add your content here</p></section>',
                        category: 'Basic',
                        attributes: { class: 'gjs-block-section' }
                    },
                    {
                        id: 'text',
                        label: '<div class="gjs-block-label">Text</div>',
                        content: '<div data-gjs-type="text">Insert your text here</div>',
                        category: 'Basic'
                    },
                    {
                        id: 'image',
                        label: '<div class="gjs-block-label">Image</div>',
                        content: { type: 'image' },
                        category: 'Basic',
                        activate: true
                    },
                    {
                        id: 'button',
                        label: '<div class="gjs-block-label">Button</div>',
                        content: '<a class="button">Button</a>',
                        category: 'Basic'
                    },
                    {
                        id: 'divider',
                        label: '<div class="gjs-block-label">Divider</div>',
                        content: '<hr/>',
                        category: 'Basic'
                    }
                ]
            },

            // Style Manager
            styleManager: {
                appendTo: '#metasync-editor-styles',
                sectors: [
                    {
                        name: 'Colors',
                        open: true,
                        properties: [
                            {
                                name: 'Text Color',
                                property: 'color',
                                type: 'color',
                                defaults: '#000000',
                                list: [
                                    { value: '#000000', name: 'Black' },
                                    { value: '#ffffff', name: 'White' },
                                    { value: '#e53e3e', name: 'Red' },
                                    { value: '#dd6b20', name: 'Orange' },
                                    { value: '#d69e2e', name: 'Yellow' },
                                    { value: '#38a169', name: 'Green' },
                                    { value: '#3182ce', name: 'Blue' },
                                    { value: '#805ad5', name: 'Purple' },
                                    { value: '#d53f8c', name: 'Pink' },
                                    { value: '#718096', name: 'Gray' }
                                ]
                            },
                            {
                                name: 'Background Color',
                                property: 'background-color',
                                type: 'color',
                                defaults: 'transparent',
                                list: [
                                    { value: 'transparent', name: 'Transparent' },
                                    { value: '#ffffff', name: 'White' },
                                    { value: '#f7fafc', name: 'Gray 50' },
                                    { value: '#edf2f7', name: 'Gray 100' },
                                    { value: '#e2e8f0', name: 'Gray 200' },
                                    { value: '#cbd5e0', name: 'Gray 300' },
                                    { value: '#000000', name: 'Black' },
                                    { value: '#e53e3e', name: 'Red' },
                                    { value: '#dd6b20', name: 'Orange' },
                                    { value: '#d69e2e', name: 'Yellow' },
                                    { value: '#38a169', name: 'Green' },
                                    { value: '#3182ce', name: 'Blue' },
                                    { value: '#805ad5', name: 'Purple' }
                                ]
                            },
                            {
                                name: 'Border Color',
                                property: 'border-color',
                                type: 'color',
                                defaults: '#e2e8f0'
                            },
                            {
                                name: 'Gradient Background',
                                property: 'background',
                                type: 'stack',
                                layerLabel: function (layer, {values}) {
                                    const type = values.type || '';
                                    return type.charAt(0).toUpperCase() + type.slice(1);
                                },
                                list: [
                                    { value: 'linear-gradient(135deg, #667eea 0%, #764ba2 100%)', name: 'Purple Bliss' },
                                    { value: 'linear-gradient(135deg, #f093fb 0%, #f5576c 100%)', name: 'Pink Passion' },
                                    { value: 'linear-gradient(135deg, #4facfe 0%, #00f2fe 100%)', name: 'Blue Sky' },
                                    { value: 'linear-gradient(135deg, #43e97b 0%, #38f9d7 100%)', name: 'Green Beach' },
                                    { value: 'linear-gradient(135deg, #fa709a 0%, #fee140 100%)', name: 'Sunset' },
                                    { value: 'linear-gradient(135deg, #30cfd0 0%, #330867 100%)', name: 'Deep Ocean' },
                                    { value: 'linear-gradient(135deg, #a8edea 0%, #fed6e3 100%)', name: 'Pastel Dream' },
                                    { value: 'linear-gradient(135deg, #ff9a9e 0%, #fecfef 100%)', name: 'Pink Lady' },
                                    { value: 'linear-gradient(135deg, #ffecd2 0%, #fcb69f 100%)', name: 'Peach' },
                                    { value: 'linear-gradient(135deg, #ff6e7f 0%, #bfe9ff 100%)', name: 'Cool Sunset' }
                                ]
                            },
                            {
                                name: 'Opacity',
                                property: 'opacity',
                                type: 'slider',
                                defaults: 1,
                                step: 0.01,
                                max: 1,
                                min: 0
                            }
                        ]
                    },
                    {
                        name: 'General',
                        open: false,
                        properties: [
                            'display',
                            'position',
                            'top',
                            'right',
                            'left',
                            'bottom'
                        ]
                    },
                    {
                        name: 'Dimensions',
                        open: false,
                        properties: [
                            'width',
                            'height',
                            'max-width',
                            'min-width',
                            'max-height',
                            'min-height',
                            'margin',
                            'padding'
                        ]
                    },
                    {
                        name: 'Typography',
                        open: false,
                        properties: [
                            {
                                name: 'Font Family',
                                property: 'font-family',
                                type: 'select',
                                defaults: 'Arial, sans-serif',
                                list: [
                                    { value: 'Arial, sans-serif', name: 'Arial' },
                                    { value: 'Georgia, serif', name: 'Georgia' },
                                    { value: 'Impact, sans-serif', name: 'Impact' },
                                    { value: 'Tahoma, sans-serif', name: 'Tahoma' },
                                    { value: '"Times New Roman", serif', name: 'Times New Roman' },
                                    { value: 'Verdana, sans-serif', name: 'Verdana' },
                                    { value: '"Courier New", monospace', name: 'Courier New' },
                                    { value: '"Lucida Console", monospace', name: 'Lucida Console' },
                                    { value: '"Trebuchet MS", sans-serif', name: 'Trebuchet MS' },
                                    { value: '"Helvetica Neue", Helvetica, Arial, sans-serif', name: 'Helvetica' }
                                ]
                            },
                            'font-size',
                            'font-weight',
                            'letter-spacing',
                            'line-height',
                            'text-align',
                            'text-decoration',
                            {
                                name: 'Text Shadow',
                                property: 'text-shadow',
                                type: 'stack',
                                layerLabel: function (layer, {values}) {
                                    return 'Shadow';
                                },
                                list: [
                                    { value: '2px 2px 4px rgba(0,0,0,0.3)', name: 'Soft Shadow' },
                                    { value: '0 0 10px rgba(0,0,0,0.5)', name: 'Glow' },
                                    { value: '3px 3px 0px rgba(0,0,0,1)', name: 'Hard Shadow' },
                                    { value: '0 1px 0 #ccc, 0 2px 0 #c9c9c9, 0 3px 0 #bbb', name: '3D Text' }
                                ]
                            }
                        ]
                    },
                    {
                        name: 'Decorations',
                        open: false,
                        properties: [
                            {
                                name: 'Border Radius',
                                property: 'border-radius',
                                type: 'composite',
                                defaults: '0',
                                properties: [
                                    { name: 'Top Left', property: 'border-top-left-radius', type: 'integer', units: ['px', '%'], defaults: '0' },
                                    { name: 'Top Right', property: 'border-top-right-radius', type: 'integer', units: ['px', '%'], defaults: '0' },
                                    { name: 'Bottom Right', property: 'border-bottom-right-radius', type: 'integer', units: ['px', '%'], defaults: '0' },
                                    { name: 'Bottom Left', property: 'border-bottom-left-radius', type: 'integer', units: ['px', '%'], defaults: '0' }
                                ],
                                list: [
                                    { value: '0', name: 'None' },
                                    { value: '4px', name: 'Small' },
                                    { value: '8px', name: 'Medium' },
                                    { value: '16px', name: 'Large' },
                                    { value: '50%', name: 'Circle' }
                                ]
                            },
                            'border',
                            {
                                name: 'Box Shadow',
                                property: 'box-shadow',
                                type: 'stack',
                                layerLabel: function (layer, {values}) {
                                    return 'Shadow';
                                },
                                list: [
                                    { value: 'none', name: 'None' },
                                    { value: '0 1px 3px 0 rgba(0, 0, 0, 0.1)', name: 'Small' },
                                    { value: '0 4px 6px -1px rgba(0, 0, 0, 0.1)', name: 'Medium' },
                                    { value: '0 10px 15px -3px rgba(0, 0, 0, 0.1)', name: 'Large' },
                                    { value: '0 20px 25px -5px rgba(0, 0, 0, 0.1)', name: 'X-Large' },
                                    { value: '0 0 0 3px rgba(66, 153, 225, 0.5)', name: 'Outline Blue' },
                                    { value: '0 0 15px rgba(0, 0, 0, 0.2)', name: 'Glow' },
                                    { value: 'inset 0 2px 4px 0 rgba(0, 0, 0, 0.06)', name: 'Inner' }
                                ]
                            }
                        ]
                    },
                    {
                        name: 'Effects',
                        open: false,
                        properties: [
                            {
                                name: 'Transition',
                                property: 'transition',
                                type: 'stack',
                                list: [
                                    { value: 'all 0.3s ease', name: 'Fast' },
                                    { value: 'all 0.5s ease', name: 'Normal' },
                                    { value: 'all 0.8s ease', name: 'Slow' },
                                    { value: 'all 0.3s cubic-bezier(0.4, 0, 0.2, 1)', name: 'Smooth' }
                                ]
                            },
                            'perspective',
                            {
                                name: 'Transform',
                                property: 'transform',
                                type: 'composite',
                                properties: [
                                    { name: 'Rotate', property: 'rotate', type: 'integer', units: ['deg'], defaults: '0' },
                                    { name: 'Scale X', property: 'scale-x', type: 'number', defaults: '1' },
                                    { name: 'Scale Y', property: 'scale-y', type: 'number', defaults: '1' }
                                ]
                            },
                            {
                                name: 'Filter',
                                property: 'filter',
                                type: 'composite',
                                properties: [
                                    { name: 'Blur', property: 'blur', type: 'integer', units: ['px'], defaults: '0' },
                                    { name: 'Brightness', property: 'brightness', type: 'integer', units: ['%'], defaults: '100' },
                                    { name: 'Contrast', property: 'contrast', type: 'integer', units: ['%'], defaults: '100' },
                                    { name: 'Grayscale', property: 'grayscale', type: 'integer', units: ['%'], defaults: '0' },
                                    { name: 'Hue Rotate', property: 'hue-rotate', type: 'integer', units: ['deg'], defaults: '0' },
                                    { name: 'Saturate', property: 'saturate', type: 'integer', units: ['%'], defaults: '100' }
                                ]
                            }
                        ]
                    },
                    {
                        name: 'Flex',
                        open: false,
                        properties: [
                            'flex-direction',
                            'flex-wrap',
                            'justify-content',
                            'align-items',
                            'align-content',
                            'order',
                            'flex-basis',
                            'flex-grow',
                            'flex-shrink',
                            'align-self'
                        ]
                    }
                ]
            },

            // Layer Manager
            layerManager: {
                appendTo: '#metasync-editor-layers'
            },

            // Traits Manager - for editing element properties
            traitManager: {
                appendTo: '#metasync-editor-traits'
            },

            // Panels
            panels: {
                defaults: [
                    {
                        id: 'basic-actions',
                        el: '.gjs-pn-options',
                        buttons: [
                            {
                                id: 'visibility',
                                active: true,
                                className: 'btn-toggle-borders',
                                label: '<span class="dashicons dashicons-editor-table"></span>',
                                command: 'sw-visibility'
                            }
                        ]
                    },
                    {
                        id: 'panel-devices',
                        el: '.gjs-pn-devices',
                        buttons: [
                            {
                                id: 'device-desktop',
                                label: '<span class="dashicons dashicons-desktop"></span>',
                                command: 'set-device-desktop',
                                active: true,
                                togglable: false
                            },
                            {
                                id: 'device-tablet',
                                label: '<span class="dashicons dashicons-tablet"></span>',
                                command: 'set-device-tablet',
                                togglable: false
                            },
                            {
                                id: 'device-mobile',
                                label: '<span class="dashicons dashicons-smartphone"></span>',
                                command: 'set-device-mobile',
                                togglable: false
                            }
                        ]
                    }
                ]
            },

            // Device Manager
            deviceManager: {
                devices: [
                    {
                        name: 'Desktop',
                        width: ''
                    },
                    {
                        name: 'Tablet',
                        width: '768px',
                        widthMedia: '992px'
                    },
                    {
                        name: 'Mobile',
                        width: '375px',
                        widthMedia: '480px'
                    }
                ]
            },

            // Selector Manager
            selectorManager: {
                appendTo: '#metasync-editor-selectors'
            }
        });

        // Each manager was handed its own `appendTo` target above, so GrapesJS
        // renders the panels into the sidebar itself. Nothing is re-parented
        // here, and no sector is registered a second time: the container is
        // emptied on init, so anything appended to it by hand is discarded.

        // The canvas frame re-loads when the preview device changes, taking
        // the authored body attributes with it; GrapesJS 0.21 emits frame:load.
        editor.on('frame:load', applyAuthoredBodyAttributes);
        editor.on('load', applyAuthoredBodyAttributes);
        // The baseline is captured synchronously (the composer already holds
        // every loaded rule) and once more after load; it is then locked for
        // the session so a post-save re-derivation can never fold the user's
        // own edits into the base.
        editor.on('load', function () {
            captureSessionCssBaseline();
            sessionBaselineLocked = true;
            // Baseline of what an untouched canvas serializes to, for the
            // content-based dirty check in performSave. Both sides of that
            // comparison use the raw getHtml()/getCss() output.
            lastSerializedHtml = editor.getHtml();
            lastSerializedCss = editor.getCss();
        });

        // The composer's reset rules (protectedCss) are present before any
        // source style is loaded; recorded here so save-time output can drop
        // them by exact same-session text.
        sessionResetCssItems = flattenCssItems(editor.getCss());

        // Load HTML content
        editor.setComponents(htmlContent);
        applyAuthoredBodyAttributes();
        setTimeout(applyAuthoredBodyAttributes, 0);

        // Extract and load styles. The regions come from the same
        // tokenizer-backed classifier the save path uses: a '<style' inside
        // a comment or an attribute value is not markup, and loading it
        // would silently activate commented-out CSS on the next save.
        const styleRegions = sourceStyleRegions(sourceHtml);
        if (styleRegions.length) {
            editor.setStyle(styleRegions.map(function (region) { return region.text; }).join('\n'));
        }
        // Style-manager edits reshape one of several same-selector rules the
        // document loaded with; fold each reshaped rule into the loaded rule
        // it supersedes. Bound after setStyle so the rules loaded here do not
        // trigger it.
        const composerRules = editor.CssComposer.getAll();
        if (composerRules && typeof composerRules.on === 'function') {
            composerRules.on('add', reconcileComposerDuplicates);
            composerRules.on('change:style', reconcileComposerDuplicates);
        }
        captureSessionCssBaseline();

        // Enhance component types with better traits
        editor.DomComponents.addType('text', {
            model: {
                defaults: {
                    traits: [
                        {
                            type: 'text',
                            name: 'content',
                            label: 'Text Content',
                            changeProp: 1
                        }
                    ]
                }
            }
        });

        editor.DomComponents.addType('link', {
            model: {
                defaults: {
                    traits: [
                        {
                            type: 'text',
                            name: 'href',
                            label: 'URL',
                            placeholder: 'https://example.com'
                        },
                        {
                            type: 'text',
                            name: 'title',
                            label: 'Title'
                        },
                        {
                            type: 'select',
                            name: 'target',
                            label: 'Target',
                            options: [
                                { value: '', name: 'Same Window' },
                                { value: '_blank', name: 'New Window' },
                                { value: '_parent', name: 'Parent Frame' },
                                { value: '_top', name: 'Top Frame' }
                            ]
                        }
                    ]
                }
            }
        });

        editor.DomComponents.addType('image', {
            model: {
                defaults: {
                    traits: [
                        {
                            type: 'text',
                            name: 'src',
                            label: 'Image URL',
                            placeholder: 'https://example.com/image.jpg'
                        },
                        {
                            type: 'text',
                            name: 'alt',
                            label: 'Alt Text',
                            placeholder: 'Image description'
                        },
                        {
                            type: 'text',
                            name: 'title',
                            label: 'Title'
                        }
                    ]
                }
            }
        });

        // Add device switching commands
        editor.Commands.add('set-device-desktop', {
            run: function(editor) {
                editor.setDevice('Desktop');
            }
        });

        editor.Commands.add('set-device-tablet', {
            run: function(editor) {
                editor.setDevice('Tablet');
            }
        });

        editor.Commands.add('set-device-mobile', {
            run: function(editor) {
                editor.setDevice('Mobile');
            }
        });

        // Panel-switching commands.
        //
        // Each manager renders into its own sidebar mount point, so switching
        // is purely a matter of revealing the right panel. These used to also
        // call render() on the manager and toggle GrapesJS panel classes,
        // which fought with the editor's own rendering.
        SIDEBAR_PANELS.forEach(function(panel) {
            editor.Commands.add(panel.command, {
                run: function() {
                    showPanel(panel.id);
                }
            });
        });

        // Build the sidebar's panel switcher, now that the commands its
        // buttons run are registered.
        //
        // These were previously GrapesJS panel buttons that a timer tried to
        // re-parent into the sidebar. The buttons are plain markup in the
        // sidebar now, so they cannot be detached by the editor re-rendering
        // its own panels.
        buildPanelSwitcher();

        // When an element is selected, automatically show the Styles panel
        editor.on('component:selected', function(component) {
            // Name the selected element in the sidebar. The indicator is part
            // of the page template, so it does not need to be injected here.
            const elementType = component.get('type') || 'div';
            const elementName = component.getName() || elementType;
            const indicator = document.getElementById('metasync-selected-element');

            if (indicator) {
                indicator.hidden = false;
            }

            $('#metasync-element-name').text(elementName.charAt(0).toUpperCase() + elementName.slice(1));

            // Automatically switch to Styles panel when selecting an element
            editor.runCommand('show-styles');
        });

        // Hide indicator when no element is selected
        editor.on('component:deselected', function() {
            const indicator = document.getElementById('metasync-selected-element');

            if (indicator) {
                indicator.hidden = true;
            }
        });

        // Track changes
        editor.on('change:changesCount', function() {
            hasUnsavedChanges = true;
            editGeneration++;
            updateStatus('unsaved');
        });

        // Upload failures are rejected by the assetManager's customFetch and
        // surface here. Tell the user instead of failing silently.
        editor.on('asset:upload:error', function (error) {
            var message = error && error.data && error.data.message;
            showNotice(message || t('upload_failed', 'Image upload failed'));
        });
    }

    /**
     * Initialize event handlers
     */
    function initializeEventHandlers() {
        // Save button. The mousedown runs before the click's focus shift blurs
        // the canvas, so it is the last point where a live rich-text edit is
        // still observable; the click itself can already be too late (see
        // capturePendingRteEdit).
        if (idleSaveButtonLabel === null) {
            idleSaveButtonLabel = $('.metasync-save-button').first().text() || null;
        }
        $('.metasync-save-button').on('mousedown', capturePendingRteEdit);
        $('.metasync-save-button').on('click', saveHTML);

        // Preview button
        $('.metasync-preview-button').on('click', openPreview);

        // Keyboard shortcuts
        $(document).on('keydown', function(e) {
            // Ctrl/Cmd + S to save
            if ((e.ctrlKey || e.metaKey) && e.key === 's') {
                e.preventDefault();
                saveHTML();
            }
        });
    }

    /**
     * Record a live rich-text edit before the Save click can tear it down.
     * The button's mousedown handler runs before the focus shift blurs the
     * canvas, so the editable element is still active here; by the time the
     * click itself lands, GrapesJS may already have removed the editable
     * attribute, leaving no trace to detect.
     */
    function capturePendingRteEdit() {
        pendingRteEdit = null;
        if (!editor || !editor.Canvas) {
            return;
        }
        let doc = null;
        try {
            doc = editor.Canvas.getDocument();
        } catch (canvasError) {
            return;
        }
        const active = doc && doc.activeElement;
        if (active && active.isContentEditable) {
            pendingRteEdit = { el: active };
        }
    }

    /**
     * GrapesJS commits a live contenteditable edit to the component model
     * through an async chain (rte.disable → getContent → syncContent), so a
     * save fired the instant the editor is left — clicking Save right after
     * typing — can serialize the stale model and come back a silent no-op
     * while the newest keystrokes still exist only in the DOM. Run that chain
     * to completion before anything is serialized.
     */
    function flushPendingCanvasEdit() {
        return new Promise(function (resolve) {
            if (!editor || !editor.Canvas) {
                resolve();
                return;
            }
            var doc = null;
            try {
                doc = editor.Canvas.getDocument();
            } catch (canvasError) {
                resolve();
                return;
            }
            var active = doc && doc.activeElement;
            if (active && active.isContentEditable) {
                // Editing is still live (keyboard shortcut path): end it the
                // way the canvas itself does, which also commits the content.
                var selected = editor.getSelected();
                var view = selected && typeof selected.getView === 'function' ? selected.getView() : null;
                var finishLive = function () {
                    try {
                        if (doc.activeElement && typeof doc.activeElement.blur === 'function') {
                            doc.activeElement.blur();
                        }
                    } catch (blurError) {
                        // Best-effort; the model flush has already run.
                    }
                    resolve();
                };
                if (view && typeof view.disableEditing === 'function') {
                    try {
                        Promise.resolve(view.disableEditing({})).then(finishLive, finishLive);
                        return;
                    } catch (disableError) {
                        // Fall through to the plain blur below.
                    }
                }
                try {
                    active.blur();
                } catch (blurError) {
                    // Best-effort.
                }
                setTimeout(finishLive, 0);
                return;
            }
            // The blur already tore the editable down (mouse path): if the
            // mousedown witness saw an edit session, force the selected
            // component's view to re-read its element. syncContent with
            // force is only safe on a view still carrying the rich-text
            // editor — without one its getContent returns an empty string
            // and the sync would blank the component instead of committing
            // the edit it was meant to flush.
            if (pendingRteEdit) {
                var sel = editor.getSelected();
                var vw = sel && typeof sel.getView === 'function' ? sel.getView() : null;
                pendingRteEdit = null;
                if (vw && vw.rte && typeof vw.syncContent === 'function' && vw.el && vw.el.ownerDocument === doc) {
                    try {
                        Promise.resolve(vw.syncContent({ force: true })).then(resolve, resolve);
                        return;
                    } catch (syncError) {
                        // Fall through; the content-based dirty check in
                        // performSave still guards the send.
                    }
                }
            }
            resolve();
        });
    }

    /**
     * Save HTML via AJAX
     */
    function saveHTML() {
        // The save button is disabled after a fatal load, but the Ctrl/Cmd+S
        // binding still fires — there is no editor to read from then.
        if (!editor) {
            return;
        }
        if (saveInFlight) {
            return;
        }

        // Same reasoning for a page the canvas cannot round-trip: the button is
        // disabled, but the keyboard shortcut would otherwise still overwrite
        // the stored document with the canvas's reduced copy of it.
        if (metasyncEditor.blocked_reason) {
            showBlockedNotice();
            return;
        }

        const $button = $('.metasync-save-button');
        const originalText = null !== idleSaveButtonLabel ? idleSaveButtonLabel : $button.text();

        // A "Saved!" restore timer from the previous save must not fire
        // mid-flight: it would relabel the button "Save"/ready while this
        // request is still running, and a later error status would be
        // painted over as ready.
        if (savedRestoreTimer) {
            clearTimeout(savedRestoreTimer);
            savedRestoreTimer = null;
        }

        // Claim the save before the asynchronous flush so a second click, or
        // the Ctrl/Cmd+S binding, cannot start a parallel save against the
        // same model that is still absorbing the pending edit.
        saveInFlight = true;
        $button.prop('disabled', true).text(t('saving', 'Saving...'));
        updateStatus('saving');

        flushPendingCanvasEdit().then(function () {
            performSave($button, originalText);
        });
    }

    /**
     * Serialize and POST the save. Only reached through saveHTML(), which has
     * already passed the guards, claimed the in-flight slot, and flushed any
     * pending canvas edit into the component model.
     */
    function performSave($button, originalText) {
        const html = editor.getHtml();
        const css = editor.getCss();
        // Only full documents carry a managed CSS block; fragment pages keep
        // their whole composer output, as they always have. The wrapper id
        // is rewritten BEFORE grouping so this session's body rule folds
        // with the loaded one instead of accumulating a duplicate.
        const generatedCss = metasyncEditor.document_mode === 'full_document'
            ? normalizeGeneratedBodyCss(removeAuthoredCssRules(rewriteWrapperSelectors(css, currentWrapperId())))
            : '';

        // A no-edit full-document save is intentionally byte-identical. This
        // avoids letting GrapesJS serialization rewrite whitespace or quotes.
        // The dirty test is content-based, not just the changesCount flag:
        // the flag lands through an async chain, so a save fired the instant
        // editing ended can see a stale flag and would post the old document.
        // GrapesJS serialization is deterministic — an untouched canvas
        // reproduces the load-time bytes exactly — so a differing raw
        // serialization is a real edit even before the flag arrives. The CSS
        // side compares the raw getCss() output against its baseline for the
        // same reason (the processed generatedCss runs authored-rule removal
        // that could diverge independently of real edits).
        const canvasChanged = html !== lastSerializedHtml || css !== lastSerializedCss;
        const dirty = hasUnsavedChanges || canvasChanged;
        let fullHTML;
        if (metasyncEditor.document_mode === 'full_document') {
            fullHTML = dirty
                ? mergeDocument(sourceHtml, html, generatedCss)
                : sourceHtml;
        } else {
            fullHTML = html;
            if (css) {
                fullHTML = `<style>${css}</style>\n${html}`;
            }
        }

        if (!fullHTML) {
            showNotice(t('error', 'Error saving'));
            updateStatus('error');
            saveInFlight = false;
            $button.prop('disabled', false).text(originalText);
            return;
        }

        // Captured after the pending-edit flush: the flush itself bumps the
        // generation, and a request must only clear the dirty flag for edits
        // that predate it.
        const generationAtRequest = editGeneration;

        // Send AJAX request
        $.ajax({
            url: metasyncEditor.ajax_url,
            type: 'POST',
            data: {
                action: 'metasync_save_html',
                nonce: metasyncEditor.nonce,
                post_id: metasyncEditor.post_id,
                html: fullHTML,
                source_hash: metasyncEditor.source_hash || ''            },
            success: function(response) {
                if (response.success) {
                    sourceHtml = response.data && typeof response.data.html === 'string' ? response.data.html : fullHTML;
                    if (response.data && response.data.source_hash) {
                        metasyncEditor.source_hash = response.data.source_hash;
                    }
                    if (editGeneration === generationAtRequest) {
                        hasUnsavedChanges = false;
                        // Re-baseline the content side of the dirty check for
                        // the canvas as it now stands: this save serialized it,
                        // the server accepted it, so these exact bytes are the
                        // next no-op reference.
                        lastSerializedHtml = html;
                        lastSerializedCss = css;
                    }
                    updateStatus(hasUnsavedChanges ? 'unsaved' : 'saved');
                    $button.text(t('saved', 'Saved!'));

                    // A second save started before this timer fires would be
                    // relabelled "Ready" mid-flight; startSave clears the
                    // stale timer, and the callback still refuses to paint
                    // over an in-flight save (belt for any missed path).
                    if (savedRestoreTimer) {
                        clearTimeout(savedRestoreTimer);
                    }
                    savedRestoreTimer = setTimeout(function() {
                        savedRestoreTimer = null;
                        if (saveInFlight) {
                            return;
                        }
                        $button.text(originalText);
                        updateStatus('ready');
                    }, 2000);
                } else {
                    showNotice((response.data && response.data.message) || t('error', 'Error saving'));
                    updateStatus('error');
                    // A refused save must give the button back; only the
                    // success path keeps it through its "Saved!" lifecycle.
                    $button.text(originalText);
                }
            },
            error: function(xhr) {
                // An expired nonce answers "-1" (or "0" logged-out) outside
                // the JSON envelope; anything else is a real failure. The
                // session-expired message warns that reloading will lose the
                // canvas, which the generic error message does not.
                var body = xhr && xhr.responseText;
                if (body === '-1' || body === '0') {
                    showNotice(t('session_expired', 'Your session has expired. Copy your work before reloading the page.'));
                } else {
                    var message = null;
                    try {
                        message = JSON.parse(body).data.message;
                    } catch (parseError) {
                        message = null;
                    }
                    showNotice(message || t('error', 'Error saving'));
                }
                updateStatus('error');
                // Same as the refused-save branch above: restore the label
                // the button wore before this attempt claimed it.
                $button.text(originalText);
            },
            complete: function() {
                saveInFlight = false;
                $button.prop('disabled', false);
            }
        });
    }

    /**
     * Open preview in new tab
     */
    function openPreview() {
        // A page with no permalink yet (a draft, or one whose sample slug
        // could not be resolved) has nothing to preview: the URL constructor
        // below would otherwise resolve the editor page itself and open it.
        if (!metasyncEditor.preview_url) {
            showNotice(t('preview_unavailable', 'No preview is available for this page yet. Save it first, then open the permalink.'));
            return;
        }
        if (hasUnsavedChanges) {
            if (!window.confirm(t('confirm_preview', 'You have unsaved changes. Preview will show the last saved version. Continue?'))) {
                return;
            }
        }
        let previewUrl;
        try {
            previewUrl = new URL(metasyncEditor.preview_url, window.location.href);
        } catch (error) {
            showNotice(t('error', 'Error opening preview'));
            return;
        }
        if (previewUrl.origin !== window.location.origin) {
            showNotice(t('error', 'Error opening preview'));
            return;
        }
        const previewLink = document.createElement('a');
        previewLink.href = previewUrl.href;
        previewLink.target = '_blank';
        previewLink.rel = 'noopener noreferrer';
        previewLink.click();
    }

    /**
     * Update status indicator
     */
    function updateStatus(status) {
        const $indicator = $('.metasync-status-indicator');
        const $text = $('.metasync-status-text');

        $indicator.removeClass('unsaved saving saved error ready');
        $indicator.addClass(status);

        const statusText = {
            ready: t('ready', 'Ready'),
            unsaved: t('unsaved_changes', 'Unsaved changes'),
            saving: t('saving', 'Saving...'),
            saved: t('saved', 'Saved!'),
            error: t('error', 'Error saving')
        };

        $text.text(statusText[status] || t('ready', 'Ready'));
    }

    /**
     * Prevent accidental exit with unsaved changes
     */
    function preventAccidentalExit() {
        $(window).on('beforeunload', function(e) {
            // Nothing on a blocked page can be saved, so warning about unsaved
            // changes would only trap the user on a page they were told to
            // leave for the lossless editor.
            if (hasUnsavedChanges && !metasyncEditor.blocked_reason) {
                const message = metasyncEditor.i18n.confirm_exit;
                e.returnValue = message;
                return message;
            }
        });
    }

})(jQuery);
