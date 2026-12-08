<?php
/**
 * Metasync_JS_Defer_Delay
 * Orchestrates JS defer/async/delay for non-essential scripts.
 *
 * @package     Search Atlas SEO
 * @copyright   Copyright (C) 2021-2025, Search Atlas Group - support@searchatlas.com
 * @since       2.5.23
 */

if (!defined('ABSPATH')) {
    exit;
}

class Metasync_JS_Defer_Delay {

    /** @var array */
    private $settings;

    /** @var array Handles that must never be deferred or delayed. */
    private $defer_excluded_handles = [];

    /** @var array Explicit handles to delay. */
    private $delay_handles = [];

    /** @var array URL patterns that trigger delay. */
    private $delay_patterns = [];

    /** @var bool Whether the delay loader has been enqueued. */
    private $loader_enqueued = false;

    /** @var bool Whether JS delay is active for this request. */
    private $has_delayed_scripts = false;

    /** @var array|null Handles eligible for the delay placeholder this print batch. */
    private $delay_eligible = null;

    /** @var array Handles never to defer/delay (core + OTTO). */
    private static $system_excluded = [
        'jquery',
        'jquery-core',
        'jquery-migrate',
        'wp-i18n',
        'wp-hooks',
        'wp-element',
        'wp-polyfill',
        'admin-bar',
        'metasync-tracker',
        'metasync',
    ];

    public function __construct(array $settings) {
        $this->settings = $settings;

        // Parse defer exclusions
        $user_excludes = array_filter(
            array_map('trim', explode(',', $settings['js_defer_exclude_handles'] ?? ''))
        );
        $this->defer_excluded_handles = array_unique(array_merge(self::$system_excluded, $user_excludes));

        // Parse delay handles
        $this->delay_handles = array_filter(
            array_map('trim', explode(',', $settings['js_delay_handles'] ?? ''))
        );

        // Parse delay URL patterns
        $this->delay_patterns = array_filter(
            array_map('trim', explode(',', $settings['js_delay_patterns'] ?? ''))
        );

        // Login/register pages keep blocking order for parity with the JS
        // minifier: their inline chains (password strength, profile) assume
        // parse-time globals.
        if (!is_admin() && !$this->is_login_page()) {
            // Assign loading strategies before each print batch. Core fires
            // the wp_print_scripts action exactly once (guarded by
            // did_action, at head print), and the footer batch prints
            // through do_footer_items() WITHOUT firing it again - so the
            // wp_print_footer_scripts action (priority 5, before the
            // default-10 printer) carries the footer pass, including
            // handles enqueued during page rendering.
            add_action('wp_print_scripts', [$this, 'assign_loading_strategies']);
            add_action('wp_print_footer_scripts', [$this, 'assign_loading_strategies'], 5);
            // Priority 20: after OTTO defer at priority 10.
            add_filter('script_loader_tag', [$this, 'process_script_tag'], 20, 3);
            add_action('wp_footer', [$this, 'maybe_output_loader'], 999);
        }
    }

    /**
     * Action: assign loading strategies for the batch about to print.
     *
     * Defer is requested through the core script-strategy API (available
     * since the plugin's minimum WordPress version) instead of rewriting
     * markup. Core renders the attribute itself and its eligibility logic
     * keeps every ordering hazard safe that naive tag rewriting broke:
     * a handle with an inline after script stays blocking (its inline code
     * keeps running against the loaded library), and a handle with blocking
     * dependents is demoted to blocking so no dependent can execute before
     * its dependency.
     *
     * The same pass builds the delay-eligible set: a handle may only become
     * a metasync/delayed placeholder when it has no inline after script and
     * every enqueued dependent is delayed too.
     */
    public function assign_loading_strategies(): void {
        $wp_scripts = $this->wp_scripts();
        if ($wp_scripts === null) {
            // Without a scripts object nothing can be vetted; an empty set
            // also stops the lazy fallback from re-running per tag.
            $this->delay_eligible = [];
            return;
        }

        // The queue at this moment plus every registered dependency of it:
        // exactly the handles that may print in this batch.
        $candidates = $this->collect_printable_handles($wp_scripts);

        $this->delay_eligible = $this->build_delay_eligible_set($wp_scripts, $candidates);

        if (empty($this->settings['enable_js_defer'])) {
            return;
        }

        foreach ($candidates as $handle) {
            // A handle that will become a delay placeholder must not also
            // be stamped with a core strategy: our own stamp would look
            // like a pre-existing strategy to the next batch's delay vetting
            // and silently un-delay the handle.
            if (isset($this->delay_eligible[$handle])) {
                continue;
            }
            if ($this->is_excluded($handle)) {
                continue;
            }
            // Aliases and inline-only handles print no external tag.
            if (empty($wp_scripts->registered[$handle]->src)) {
                continue;
            }
            // Never override a strategy the theme or another plugin set,
            // whatever spelling it carries.
            if ((string) $wp_scripts->get_data($handle, 'strategy') !== '') {
                continue;
            }
            // An inline after script runs at parse time; deferring the
            // library would break it, and core would only demote the
            // request again - so do not even ask. (Core's own eligibility
            // still guards every case we cannot see here, like blocking
            // dependents of a handle.)
            if (!empty($wp_scripts->get_data($handle, 'after'))) {
                continue;
            }
            $wp_scripts->add_data($handle, 'strategy', 'defer');
        }
    }

    /**
     * Process each script tag for delay.
     *
     * @param string $tag    The script tag.
     * @param string $handle The script handle.
     * @param string $src    The script source URL.
     * @return string Modified or original script tag.
     */
    public function process_script_tag(string $tag, string $handle, string $src): string {
        // Never modify excluded handles
        if ($this->is_excluded($handle)) {
            return $tag;
        }

        // Only handles vetted by assign_loading_strategies() may be delayed.
        // If a printing path bypassed the wp_print_scripts action, build the
        // set now rather than delaying blindly.
        if ($this->delay_eligible === null) {
            $this->assign_loading_strategies();
        }
        if (!isset($this->delay_eligible[$handle])) {
            return $tag;
        }

        return $this->delay_script($tag, $src);
    }

    /**
     * Convert a script tag to a delayed script.
     * Replaces type with metasync/delayed and src with data-metasync-src.
     * The original type attribute (e.g. "module") is stashed as
     * data-metasync-type so the delay loader can restore it, and every
     * other attribute (nonce, integrity, crossorigin, async, data-*)
     * is left in place for the loader to copy over.
     *
     * WordPress passes inline before/after scripts, translations and the
     * main tag through the filter as one concatenated string, so BOTH
     * rewrites (type placeholder and src rename) are scoped to the
     * script open tag that actually carries this script's src attribute.
     */
    private function delay_script(string $tag, string $src): string {
        $this->has_delayed_scripts = true;

        // Walk top-level script elements only (open tag + body + close).
        // A script-open-tag string inside an inline block's JavaScript is
        // part of that block's body and must never become a candidate of
        // its own.
        if (!preg_match_all('~<script\b.*?</script>~is', $tag, $elements, PREG_OFFSET_CAPTURE)) {
            return $tag;
        }

        // WP reports $src with raw ampersands while the tag markup carries
        // them entity-encoded (esc_url emits &#038; before 6.x-era builds
        // and htmlspecialchars-style &amp; in others), so match every
        // spelling.
        $src_pattern = '~[\s/]src\s*=\s*(["\'])(' . implode('|', array_map(static function ($v) {
            return preg_quote($v, '~');
        }, $this->src_spellings($src))) . ')\1~';

        $open = null;
        $src_carrier = null;
        foreach ($elements[0] as $element) {
            // Quote-aware open tag at the element start: quoted attribute
            // values may legally contain > characters.
            if (!preg_match('~^<script\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>~i', $element[0], $om)) {
                continue;
            }
            // A real open tag never contains a closing tag; one that does
            // is a dangling quote swallowing the element's closer.
            if (strpos($om[0], '</script') !== false) {
                continue;
            }
            if (preg_match($src_pattern, $om[0])) {
                $open = [$om[0], $element[1]];
                break;
            }
            // Remember the last candidate carrying any src attribute at
            // all. Third-party filters sometimes rewrite the URL, and the
            // external tag is still the only candidate with a src while
            // inline before/after blocks carry none.
            if (preg_match('~[\s/]src\s*=~i', $om[0])) {
                $src_carrier = [$om[0], $element[1]];
            }
        }
        // Fallback when no candidate carries $src in any spelling: the
        // last candidate with any src attribute (a rewritten URL). When
        // no candidate carries a src at all, delaying is meaningless for
        // a loader keyed on data-metasync-src: leave the markup untouched
        // rather than placeholder-izing an inline block whose code the
        // loader would destroy (it copies attributes, never text).
        if ($open === null) {
            $open = $src_carrier;
        }
        if ($open === null) {
            return $tag;
        }

        $new_open = $this->stash_type_in_open_tag($open[0]);
        $new_open = $this->rename_src_in_open_tag($new_open, $src);

        return substr_replace($tag, $new_open, $open[1], strlen($open[0]));
    }

    /**
     * Spellings of a src URL as it may appear in tag markup.
     *
     * @param string $src Source URL as reported by WordPress.
     * @return string[] Raw, htmlspecialchars-escaped and esc_url (&#038;) variants.
     */
    private function src_spellings(string $src): array {
        return array_values(array_unique([
            $src,
            htmlspecialchars($src, ENT_QUOTES),
            str_replace('&', '&#038;', $src),
        ]));
    }

    /**
     * Rename src to data-metasync-src within ONE open tag. Returns the
     * open tag unchanged when the src cannot be matched in any spelling,
     * so the placeholder keeps a live src and the loader's attribute
     * copy still delivers it.
     *
     * @param string $open The script open tag markup.
     * @param string $src Source URL as reported by WordPress.
     * @return string Rewritten open tag.
     */
    private function rename_src_in_open_tag(string $open, string $src): string {
        foreach ($this->src_spellings($src) as $spelling) {
            // The [\s/] boundary keeps data-src= and friends intact while
            // still catching defer/src= spellings.
            $out = preg_replace(
                '~([\s/])src\s*=\s*(["\'])(' . preg_quote($spelling, '~') . ')\2~',
                '$1data-metasync-src=$2$3$2',
                $open,
                1
            );
            if (is_string($out) && strpos($out, 'data-metasync-src') !== false) {
                return $out;
            }
        }
        return $open;
    }

    /**
     * Within a single <script ...> open tag, stash the existing type
     * attribute (if any) as data-metasync-type and set the delayed
     * placeholder type. Attributes are tokenized as name/value units so
     * attribute VALUES that merely contain "type=" are never rewritten,
     * and quoted values may safely contain newlines and > characters.
     *
     * @param string $open The script open tag markup.
     * @return string Rewritten open tag.
     */
    private function stash_type_in_open_tag(string $open): string {
        if (!preg_match_all('~([^\s=/>"\'<]+)(\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+))?~', $open, $attrs, PREG_OFFSET_CAPTURE)) {
            return $open;
        }

        foreach ($attrs[0] as $i => $match) {
            if (strtolower($attrs[1][$i][0]) !== 'type' || empty($attrs[2][$i][0])) {
                continue;
            }
            $value = $attrs[3][$i][0];
            // Strip the surrounding quotes from quoted values.
            if (strlen($value) >= 2 && $value[0] === '"' && substr($value, -1) === '"') {
                $value = substr($value, 1, -1);
            } elseif (strlen($value) >= 2 && $value[0] === "'" && substr($value, -1) === "'") {
                $value = substr($value, 1, -1);
            }
            $stashed = 'data-metasync-type="' . esc_attr($value) . '" type="metasync/delayed"';
            // Replace only this attribute's span, not every textual
            // occurrence of it across the tag.
            return substr_replace($open, $stashed, $match[1], strlen($match[0]));
        }

        // No type attribute: add the placeholder type right after <script.
        return preg_replace('/^<script\b/i', '<script type="metasync/delayed"', $open, 1);
    }

    /**
     * Output the delay loader script if we have delayed scripts.
     */
    public function maybe_output_loader(): void {
        if (!$this->has_delayed_scripts || $this->loader_enqueued) {
            return;
        }

        $this->loader_enqueued = true;
        ?>
<script id="metasync-delay-loader">
(function(){
    var loaded=false;
    var events=['mousemove','scroll','keydown','touchstart','click'];
    function load(){
        if(loaded)return;
        loaded=true;
        events.forEach(function(e){document.removeEventListener(e,load);});
        document.querySelectorAll('script[type="metasync/delayed"]').forEach(function(el){
            var s=document.createElement('script');
            var origType=el.getAttribute('data-metasync-type');
            var src=el.getAttribute('data-metasync-src');
            for(var i=0;i<el.attributes.length;i++){
                var attr=el.attributes[i];
                if(attr.name==='type'||attr.name==='data-metasync-type'||attr.name==='data-metasync-src')continue;
                s.setAttribute(attr.name,attr.value);
            }
            if(src!==null){s.setAttribute('src',src);}
            if(origType!==null){s.setAttribute('type',origType);}
            // Browsers scrub the nonce content attribute after parse; the
            // nonce property still exposes it, so re-assign from there.
            if(el.nonce){s.nonce=el.nonce;}
            // Set defer only for classic scripts that had no async. Note
            // dynamically-inserted scripts execute in fetch-completion
            // order regardless; defer is kept for tag parity.
            if(!s.hasAttribute('async')&&origType!=='module'){s.defer=true;}
            el.parentNode.replaceChild(s,el);
        });
    }
    events.forEach(function(e){document.addEventListener(e,load,{once:true,passive:true});});
    setTimeout(load,5000);
})();
</script>
        <?php
    }

    /**
     * Check if a handle is excluded from defer/delay.
     */
    private function is_excluded(string $handle): bool {
        return in_array($handle, $this->defer_excluded_handles, true);
    }

    /**
     * Check if current request is the login page.
     */
    private function is_login_page(): bool {
        return in_array($GLOBALS['pagenow'] ?? '', ['wp-login.php', 'wp-register.php'], true);
    }

    /**
     * The global WP_Scripts instance, or null when unavailable.
     *
     * @return object|null
     */
    private function wp_scripts() {
        if (!function_exists('wp_scripts')) {
            return null;
        }
        $wp_scripts = wp_scripts();
        return is_object($wp_scripts) ? $wp_scripts : null;
    }

    /**
     * Handles that may print in this batch: the current queue plus every
     * registered dependency reachable from it.
     *
     * Handle spellings carry a legacy ?args suffix in some registrations
     * (the handle?ver=1 feature); core's dependency walk strips it, so the
     * edges resolve there and must resolve here too. Non-string dep
     * entries (corrupted registrations) are ignored rather than fataling.
     *
     * @param object $wp_scripts
     * @return string[]
     */
    private function collect_printable_handles($wp_scripts): array {
        $seen = [];
        $stack = is_array($wp_scripts->queue) ? $wp_scripts->queue : [];
        while ($stack !== []) {
            $raw = array_pop($stack);
            if (!is_string($raw)) {
                continue;
            }
            $handle = explode('?', $raw, 2)[0];
            if ($handle === '' || isset($seen[$handle])) {
                continue;
            }
            $seen[$handle] = true;
            if (isset($wp_scripts->registered[$handle]->deps) && is_array($wp_scripts->registered[$handle]->deps)) {
                foreach ($wp_scripts->registered[$handle]->deps as $dep) {
                    if (is_string($dep) && $dep !== '' && !isset($seen[$dep])) {
                        $stack[] = $dep;
                    }
                }
            }
        }
        return array_keys($seen);
    }

    /**
     * Handles that may safely become metasync/delayed placeholders.
     *
     * A handle qualifies when it would delay (explicit handle or URL
     * pattern), carries no inline after script (the placeholder loader
     * cannot run inline code after the library), and every enqueued
     * dependent is delayed as well: a delayed library behind a blocking
     * dependent would execute after that dependent already ran. The
     * dependent rule is applied to a fixed point, because dropping a
     * dependent keeps that dependent blocking and can disqualify its own
     * dependencies.
     *
     * Known limitation, shared with core's own strategy feature: a handle
     * enqueued in a LATER print batch (for example a wp_footer-time
     * enqueue) cannot be seen when this batch is vetted, so a late
     * blocking dependent of an already-placeholder-ized library keeps
     * core's ordering semantics rather than ours.
     *
     * @param object   $wp_scripts
     * @param string[] $candidates Printable handles for this batch.
     * @return array<string, true>
     */
    private function build_delay_eligible_set($wp_scripts, array $candidates): array {
        $eligible = [];
        foreach ($candidates as $handle) {
            if (empty($wp_scripts->registered[$handle]->src)) {
                continue;
            }
            if ($this->is_excluded($handle)) {
                continue;
            }
            // Respect scripts with an explicit core loading strategy.
            if ((string) $wp_scripts->get_data($handle, 'strategy') !== '') {
                continue;
            }
            // Inline after code runs at parse time against a library that
            // would only load on interaction: never delay these. Core
            // stores the position data as an array of strings, so this
            // must be an emptiness check, never a string cast (casting an
            // array warns and would silently change the guard's meaning).
            if (!empty($wp_scripts->get_data($handle, 'after'))) {
                continue;
            }
            if (!$this->should_delay($handle, (string) $wp_scripts->registered[$handle]->src)) {
                continue;
            }
            $eligible[$handle] = true;
        }

        // Reverse dependency map over this batch (same ?args stripping and
        // non-string tolerance as the forward walk).
        $candidate_set = array_fill_keys($candidates, true);
        $dependents_of = [];
        foreach ($candidates as $handle) {
            if (isset($wp_scripts->registered[$handle]->deps) && is_array($wp_scripts->registered[$handle]->deps)) {
                foreach ($wp_scripts->registered[$handle]->deps as $dep) {
                    if (is_string($dep) && $dep !== '') {
                        $dependents_of[$dep][] = $handle;
                    }
                }
            }
        }

        // Drop any delayed handle with a dependent that stays blocking, and
        // keep dropping until the set is stable.
        do {
            $changed = false;
            foreach (array_keys($eligible) as $handle) {
                if (!isset($dependents_of[$handle])) {
                    continue;
                }
                foreach ($dependents_of[$handle] as $dependent) {
                    if (isset($candidate_set[$dependent]) && !isset($eligible[$dependent])) {
                        unset($eligible[$handle]);
                        $changed = true;
                        break;
                    }
                }
            }
        } while ($changed);

        return $eligible;
    }

    /**
     * Check if a script should be delayed (not just deferred).
     */
    private function should_delay(string $handle, string $src): bool {
        if (empty($this->settings['enable_js_delay'])) {
            return false;
        }

        // Check explicit delay handles
        if (in_array($handle, $this->delay_handles, true)) {
            return true;
        }

        // Check URL pattern matches
        if (!empty($src)) {
            foreach ($this->delay_patterns as $pattern) {
                if (!empty($pattern) && strpos($src, $pattern) !== false) {
                    return true;
                }
            }
        }

        return false;
    }
}
