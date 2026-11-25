<?php
/**
 * OTTO Visitor Analytics loader tag.
 *
 * The otto-url-details API answer carries a site-level `analytics` block when
 * OTTO Visitor Analytics is switched on for the site. The plugin applies OTTO
 * changes on the server and never runs the browser pixel that normally starts
 * analytics, so it has to print the loader <script> tag itself.
 *
 * Responsibilities, and nothing more:
 *  - sanitize the block into a fixed set of keys (same rules as the Cloudflare
 *    worker's sanitizeOttoAnalyticsConfig);
 *  - remember the last good config in one transient (the OTTO cache);
 *  - print the tag in <head> on front-end pages.
 *
 * It never collects, stores or displays visitor data, and it has no consent
 * logic: the loader handles consent, GPC, DNT and bots itself.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Metasync_Otto_Analytics {

    /**
     * Transient holding the last sanitized config for this site.
     */
    const TRANSIENT_KEY = 'metasync_otto_analytics_config';

    /**
     * How long the last good config survives when no API answer arrives.
     *
     * A successful answer always replaces or deletes it, so this only bounds
     * how long a dead site keeps printing the tag when the API is unreachable.
     */
    const FALLBACK_TTL = 24 * HOUR_IN_SECONDS;

    /**
     * Loader path on the dashboard host.
     */
    const LOADER_PATH = '/scripts/otto-analytics/otto-analytics.js';

    /**
     * Turn a raw API `analytics` block into the safe config, or null.
     *
     * Only these keys are ever returned: enabled, token, api_host, sample_rate,
     * replay{enabled,sample_rate}, heatmaps. Anything else is dropped. Null
     * means "print nothing": block absent, not enabled, or token/host invalid.
     *
     * @param mixed $block Decoded `analytics` value from the API response.
     * @return array|null
     */
    public static function sanitize_config($block) {
        if (!is_array($block) || ($block['enabled'] ?? null) !== true) {
            return null;
        }

        $token = $block['token'] ?? null;
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9_-]{1,200}$/', $token)) {
            return null;
        }

        $api_host = self::sanitize_api_host($block['api_host'] ?? null);
        if ($api_host === null) {
            return null;
        }

        $replay_in      = (isset($block['replay']) && is_array($block['replay'])) ? $block['replay'] : [];
        $replay_enabled = ($replay_in['enabled'] ?? false) === true;

        return [
            'enabled'     => true,
            'token'       => $token,
            'api_host'    => $api_host,
            'sample_rate' => self::clamp_rate($block['sample_rate'] ?? 1, 1.0),
            'replay'      => [
                'enabled'     => $replay_enabled,
                'sample_rate' => $replay_enabled ? self::clamp_rate($replay_in['sample_rate'] ?? 0, 0.0) : 0,
            ],
            'heatmaps'    => ($block['heatmaps'] ?? false) === true,
        ];
    }

    /**
     * https only, no user/password, no query, no fragment; trailing "/" removed.
     *
     * @param mixed $host Raw api_host value.
     * @return string|null
     */
    private static function sanitize_api_host($host) {
        if (!is_string($host) || $host === '' || strlen($host) > 2048 || preg_match('/[\s\x00-\x1f]/', $host)) {
            return null;
        }

        $parts = wp_parse_url($host);
        if (!is_array($parts)
            || ($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || strpos($host, '?') !== false
            || strpos($host, '#') !== false
        ) {
            return null;
        }

        return rtrim($host, '/');
    }

    /**
     * Number clamped to 0..1; non-numbers fall back to $default.
     *
     * @param mixed $value   Raw rate.
     * @param float $default Used when $value is not numeric.
     * @return int|float
     */
    private static function clamp_rate($value, $default) {
        if (!is_int($value) && !is_float($value)) {
            $value = $default;
        }
        $value = max(0.0, min(1.0, (float) $value));

        return $value == (int) $value ? (int) $value : $value;
    }

    /**
     * Record what a successful otto-url-details answer said about analytics.
     *
     * Call ONLY for a definitive answer (200 with a JSON body, 404, 204). A
     * failure or timeout says nothing, so it must not call this: the last good
     * config stays. A definitive answer with no valid block means analytics is
     * off, so the stored config is deleted and the tag stops printing.
     *
     * @param mixed $block The `analytics` value from the response, or null.
     * @return void
     */
    public static function record($block) {
        $config = self::sanitize_config($block);

        if ($config === null) {
            delete_transient(self::TRANSIENT_KEY);
            return;
        }

        set_transient(self::TRANSIENT_KEY, $config, self::FALLBACK_TTL);
    }

    /**
     * The stored config, or null when analytics is off or unknown.
     *
     * @return array|null
     */
    public static function get_config() {
        $config = get_transient(self::TRANSIENT_KEY);

        return (is_array($config) && !empty($config['token'])) ? $config : null;
    }

    /**
     * Build the loader tag, or '' when it cannot be built.
     *
     * @param array|null $config         Sanitized config.
     * @param string     $uuid           OTTO UUID.
     * @param string     $dashboard_base Dashboard origin (production or staging).
     * @return string
     */
    public static function build_tag($config, $uuid, $dashboard_base) {
        if (!is_array($config) || $uuid === '' || $dashboard_base === '') {
            return '';
        }

        $json = wp_json_encode($config);
        if (!is_string($json)) {
            return '';
        }

        # The extra data-* attributes are the opt-out markers the optimisers
        # read (WP Rocket, LiteSpeed/SG Optimizer, Autoptimize, Rocket Loader).
        # The tag stays a plain async <script src>; the loader reads
        # document.currentScript, which any combine/inline/delay would lose.
        return '<script async data-otto-analytics'
            . ' data-cfasync="false" data-no-optimize="1" data-noptimize="1" data-nowprocket'
            . ' src="' . esc_url(rtrim($dashboard_base, '/') . self::LOADER_PATH) . '"'
            . ' data-uuid="' . esc_attr($uuid) . '"'
            . ' data-config="' . esc_attr($json) . '"></script>' . "\n";
    }

    /**
     * Front-end page that should carry the tag?
     *
     * @return bool
     */
    private static function is_trackable_request() {
        if (is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return false;
        }
        if (is_feed() || is_robots() || is_embed() || is_preview() || is_customize_preview()) {
            return false;
        }
        # Staff visits are not customer traffic.
        if (is_user_logged_in() && current_user_can('edit_others_posts')) {
            return false;
        }

        return true;
    }

    /**
     * wp_head callback: print the loader tag when analytics is on.
     *
     * Printed on every trackable front-end page, including pages OTTO does not
     * change, so it is independent of OTTO rendering.
     *
     * @return void
     */
    public static function print_tag() {
        if (!self::is_trackable_request() || !Metasync_Otto_Config::is_otto_enabled()) {
            return;
        }

        $config = self::get_config();
        if ($config === null) {
            return;
        }

        $dashboard = class_exists('Metasync_Endpoint_Manager')
            ? Metasync_Endpoint_Manager::get_endpoint('DASHBOARD_DOMAIN')
            : 'https://dashboard.searchatlas.com';

        # phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- build_tag() escapes every interpolated value (esc_url / esc_attr)
        echo self::build_tag($config, (string) Metasync_Otto_Config::get_otto_uuid(), (string) $dashboard);
    }

    /**
     * Keep optimiser plugins away from the loader script.
     *
     * @return void
     */
    public static function register_optimizer_exclusions() {
        $needle = 'otto-analytics';

        # WP Rocket: minify/combine, delay-until-interaction, defer.
        foreach (['rocket_exclude_js', 'rocket_delay_js_exclusions', 'rocket_exclude_defer_js'] as $hook) {
            add_filter($hook, static function ($list) use ($needle) {
                $list   = is_array($list) ? $list : [];
                $list[] = $needle;
                return $list;
            });
        }

        # LiteSpeed Cache.
        foreach (['litespeed_optimize_js_excludes', 'litespeed_optm_js_defer_exc'] as $hook) {
            add_filter($hook, static function ($list) use ($needle) {
                $list   = is_array($list) ? $list : [];
                $list[] = $needle;
                return $list;
            });
        }

        # SG Optimizer: only this filter matches by script URL (the others take
        # enqueued handles, which an echoed tag never has).
        foreach (['sgo_javascript_combine_excluded_external_paths'] as $hook) {
            add_filter($hook, static function ($list) use ($needle) {
                $list   = is_array($list) ? $list : [];
                $list[] = $needle;
                return $list;
            });
        }

        # Autoptimize takes a comma-separated string.
        add_filter('autoptimize_filter_js_exclude', static function ($list) use ($needle) {
            $list = is_string($list) ? trim($list) : '';
            return $list === '' ? $needle : $list . ',' . $needle;
        });
    }
}
