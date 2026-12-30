<?php
/**
 * Bot Detection Service for OTTO
 *
 * Detects and identifies search engine crawlers and bots to allow
 * selective processing of OTTO requests based on traffic source.
 *
 * @package    Metasync
 * @subpackage Metasync/otto
 * @since      1.0.0
 */

// If this file is called directly, abort.
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Bot Detection Service Class
 *
 * Provides bot detection functionality with whitelisting and blacklisting support.
 * Implements singleton pattern for efficient memory usage.
 *
 * @since 1.0.0
 */
class Metasync_Otto_Bot_Detector {

    /**
     * Singleton instance
     *
     * @var Metasync_Otto_Bot_Detector|null
     */
    private static $instance = null;

    /**
     * Known bot signatures, each mapped to an explicit category.
     *
     * The key is a user-agent substring matched case-insensitively; the value is
     * the category. Every entry carries an intentional category — nothing relies
     * on an implicit fallthrough — because the category decides whether OTTO's
     * render throttle applies (see metasync_start_otto() in otto_pixel.php).
     *
     * Categories, and the policy each one encodes:
     *
     *   search_engine  Never throttled. A crawler that builds a search index we
     *                  want to rank in must always receive the full OTTO output,
     *                  or it indexes un-optimized HTML.
     *   cache_warmer   Never throttled. Host page-cache preloaders exist purely
     *                  to populate the cache; a throttled response also sets
     *                  DONOTCACHEPAGE, so throttling one means the cache can
     *                  never fill and every human visitor pays an uncached render.
     *   perf_auditor   Never throttled. Synthetic auditors are what customers
     *                  measure the site with, so they must see what a real
     *                  visitor sees.
     *   seo_tool       Throttled, deliberately. Third-party SEO crawlers do not
     *                  feed any search index, so serving them a throttled page
     *                  cannot affect rankings, and their crawl volume is high
     *                  enough that exempting them would defeat the throttle.
     *   social_media   Throttled. Share-preview crawlers read the OG/Twitter
     *                  tags, which the throttled response still carries:
     *                  metasync_otto_emit_throttled_social_card()
     *                  re-serves the merged social card without OTTO's
     *                  DOM rewrite.
     *   archiver       Throttled. Snapshot/AI-training crawlers do not influence
     *                  ranking for this site.
     *   generic        Throttled. Unrecognized or low-value crawlers.
     *
     * Order matters: the first substring that matches wins, so a more specific
     * signature must precede a broader one that would also match it
     * (e.g. 'Applebot-Extended' before 'Applebot').
     *
     * Note that no needle is a bare brand word. Matching on bare brands is what
     * previously mis-sorted crawlers whose product token omits the brand name
     * (Yahoo's 'Slurp', Sogou, Exalead's 'Exabot', Apple's 'Applebot').
     *
     * Reverse-DNS verification of the Googlebot/Bingbot claim is deliberately NOT
     * performed here. detect() runs inline on every front-end request, and a
     * reverse lookup costs a blocking DNS round trip — on a timeout, seconds —
     * on the render-critical path, which is a worse regression than the spoofing
     * it would prevent. Spoofing a search-engine UA only buys an attacker the
     * unthrottled render path (more of our CPU), not content access or data, so
     * the trade is not worth paying on every request. Doing it safely needs a
     * cached, non-blocking resolver, which is left to dedicated work; the
     * coarse is_bot_ip() range check remains the cheap first-pass filter.
     *
     * @var array<string, string> Map of user-agent substring => category.
     */
    private $common_bots = array(
        // Search engines — crawlers that build an index we want to rank in.
        'Googlebot'             => 'search_engine',
        'Googlebot-Image'       => 'search_engine',
        'Googlebot-News'        => 'search_engine',
        'Googlebot-Video'       => 'search_engine',
        'Google-InspectionTool' => 'search_engine', // Search Console live test
        'Storebot-Google'       => 'search_engine',
        'GoogleOther'           => 'search_engine',
        'AdsBot-Google'         => 'search_engine',
        'Mediapartners-Google'  => 'search_engine',
        'APIs-Google'           => 'search_engine',
        'Bingbot'               => 'search_engine',
        'BingPreview'           => 'search_engine',
        'Slurp'                 => 'search_engine', // Yahoo
        'DuckDuckBot'           => 'search_engine', // DuckDuckGo
        'Baiduspider'           => 'search_engine', // Baidu
        'YandexBot'             => 'search_engine', // Yandex
        'Sogou'                 => 'search_engine', // Sogou
        'Exabot'                => 'search_engine', // Exalead
        'Applebot-Extended'     => 'archiver',      // Apple AI training, not search
        'Applebot'              => 'search_engine', // Apple (Siri/Spotlight)
        'PetalBot'              => 'search_engine', // Huawei Petal Search
        'Qwantify'              => 'search_engine', // Qwant
        'SeekportBot'           => 'search_engine', // Seekport

        // Cache warmers — host preloaders that populate the page cache.
        'PageCacheBot'          => 'cache_warmer',  // WP Cloud (Desktop|Mobile)
        'WP Rocket'             => 'cache_warmer',  // WP Rocket preload
        'wprocket'              => 'cache_warmer',
        'lscache_runner'        => 'cache_warmer',  // LiteSpeed Cache crawler
        'SG Optimizer'          => 'cache_warmer',  // SiteGround
        'sg-optimizer'          => 'cache_warmer',
        'NitroPack'             => 'cache_warmer',

        // Performance auditors — what customers measure the site with.
        'Chrome-Lighthouse'     => 'perf_auditor',
        'lighthouse'            => 'perf_auditor',
        'pagespeed'             => 'perf_auditor',  // PageSpeed Insights
        'GTmetrix'              => 'perf_auditor',
        'WebPageTest'           => 'perf_auditor',
        'Pingdom'               => 'perf_auditor',

        // SEO tools — throttled on purpose; they feed no search index.
        'AhrefsBot'             => 'seo_tool',
        'SemrushBot'            => 'seo_tool',
        'MJ12bot'               => 'seo_tool',      // Majestic
        'DotBot'                => 'seo_tool',      // Moz
        'rogerbot'              => 'seo_tool',      // Moz
        'Screaming Frog'        => 'seo_tool',
        'SiteAuditBot'          => 'seo_tool',
        'serpstatbot'           => 'seo_tool',
        'DataForSeoBot'         => 'seo_tool',
        'SEOkicks'              => 'seo_tool',
        'SiteImprove'           => 'seo_tool',

        // Social media — share-preview crawlers.
        'facebot'               => 'social_media',  // Facebook
        'facebookexternalhit'   => 'social_media',
        'LinkedInBot'           => 'social_media',
        'Twitterbot'            => 'social_media',
        'PinterestBot'          => 'social_media',

        // Archivers and snapshot/AI-training crawlers.
        'ia_archiver'           => 'archiver',      // Internet Archive / Alexa
        'archive.org_bot'       => 'archiver',
        'ArchiveBot'            => 'archiver',
        'CCBot'                 => 'archiver',      // Common Crawl

        // Recognized but low-value crawlers.
        'BLEXBot'               => 'generic',
        'MauiBot'               => 'generic',
        'AlphaBot'              => 'generic',
        'ZoominfoBot'           => 'generic',
        'WhatWeb'               => 'generic',
    );

    /**
     * Generic bot patterns
     *
     * @var array
     */
    private $bot_patterns = array(
        '/bot/i',
        '/crawl/i',
        '/spider/i',
        '/slurp/i',
        '/mediapartners/i',
        '/scanner/i',
        '/scraper/i',
        '/checker/i',
        '/validator/i',
        '/fetcher/i',
        '/archiver/i',
        '/lighthouse/i',
        '/pagespeed/i'
    );

    /**
     * IP-based bot detection patterns
     * Common IP ranges for known bots
     *
     * @var array
     */
    private $bot_ip_ranges = array(
        // Google IP ranges (partial list - full list is extensive)
        '66.249.',
        '66.102.',
        '64.233.',
        '72.14.',
        '74.125.',
        '209.85.',
        '216.239.',
        // Bing IP ranges
        '40.77.',
        '157.55.',
        '207.46.',
        // Yandex
        '5.255.',
        '77.88.',
        '95.108.',
        '100.43.',
        '130.193.',
        '141.8.',
        '178.154.'
    );

    /**
     * Current detection result cache
     *
     * @var array|null
     */
    private $detection_cache = null;

    /**
     * Get singleton instance
     *
     * @return Metasync_Otto_Bot_Detector
     */
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Private constructor to prevent direct instantiation
     */
    private function __construct() {
        // Private constructor for singleton
    }

    /**
     * Prevent cloning of the instance
     */
    private function __clone() {
        // Prevent cloning
    }

    /**
     * Prevent unserialization of the instance
     */
    public function __wakeup() {
        // Prevent unserialization
    }

    /**
     * Detect if current request is from a bot
     *
     * @param string|null $user_agent Optional user agent to check (defaults to current request)
     * @param string|null $ip Optional IP address to check (defaults to current request)
     * @return array Detection result with bot status and details
     */
    public function detect($user_agent = null, $ip = null) {
        // Use cache if available and no custom parameters provided
        if ($this->detection_cache !== null && $user_agent === null && $ip === null) {
            return $this->detection_cache;
        }

        // Get user agent from request if not provided
        if ($user_agent === null) {
            $user_agent = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '';
        }

        // Get IP from request if not provided
        if ($ip === null) {
            $ip = $this->get_client_ip();
        }

        // Initialize result
        $result = array(
            'is_bot' => false,
            'bot_name' => null,
            'bot_type' => null,
            'user_agent' => $user_agent,
            'ip_address' => $ip,
            'detection_method' => null
        );

        // Check if user agent is empty (likely a bot)
        if (empty($user_agent)) {
            $result['is_bot'] = true;
            $result['bot_name'] = 'Unknown Bot';
            $result['bot_type'] = 'unknown';
            $result['detection_method'] = 'empty_user_agent';

            // Cache and return
            $this->detection_cache = $result;
            return $result;
        }

        // Check against the known bot signatures.
        $match = $this->match_bot_signature($user_agent);
        if ($match !== null) {
            $result['is_bot'] = true;
            $result['bot_name'] = $match[0];
            $result['bot_type'] = $match[1];
            $result['detection_method'] = 'user_agent_match';

            // Cache and return
            $this->detection_cache = $result;
            return $result;
        }

        // Check against bot patterns
        foreach ($this->bot_patterns as $pattern) {
            if (preg_match($pattern, $user_agent)) {
                $result['is_bot'] = true;
                $result['bot_name'] = $this->extract_bot_name($user_agent);
                $result['bot_type'] = 'generic';
                $result['detection_method'] = 'pattern_match';

                // Cache and return
                $this->detection_cache = $result;
                return $result;
            }
        }

        // Check IP-based detection
        if ($this->is_bot_ip($ip)) {
            $result['is_bot'] = true;
            $result['bot_name'] = 'Bot (IP-based detection)';
            $result['bot_type'] = 'ip_based';
            $result['detection_method'] = 'ip_range_match';

            // Cache and return
            $this->detection_cache = $result;
            return $result;
        }

        // Cache and return
        $this->detection_cache = $result;
        return $result;
    }

    /**
     * Check if current request should skip OTTO processing
     * Takes into account settings, whitelist, and blacklist
     *
     * @return bool True if OTTO should be skipped, false otherwise
     */
    public function should_skip_otto() {
        // Get plugin settings
        $options = get_option('metasync_options', array());
        $general = isset($options['general']) ? $options['general'] : array();

        // Check if bot filtering is enabled
        $disable_for_bots = isset($general['otto_disable_for_bots']) ? (bool)$general['otto_disable_for_bots'] : false;

        if (!$disable_for_bots) {
            return false; // Feature is disabled, don't skip
        }

        // Detect bot
        $detection = $this->detect();

        if (!$detection['is_bot']) {
            return false; // Not a bot, don't skip
        }

        // Check whitelist
        $whitelist = isset($general['otto_bot_whitelist']) ? $general['otto_bot_whitelist'] : '';
        if (!empty($whitelist)) {
            $whitelist_array = array_map('trim', explode("\n", $whitelist));
            foreach ($whitelist_array as $whitelisted_bot) {
                if (empty($whitelisted_bot)) continue;

                if (stripos($detection['user_agent'], $whitelisted_bot) !== false ||
                    stripos($detection['bot_name'], $whitelisted_bot) !== false) {
                    return false; // Bot is whitelisted, don't skip
                }
            }
        }

        // Check blacklist
        $blacklist = isset($general['otto_bot_blacklist']) ? $general['otto_bot_blacklist'] : '';
        if (!empty($blacklist)) {
            $blacklist_array = array_map('trim', explode("\n", $blacklist));
            foreach ($blacklist_array as $blacklisted_pattern) {
                if (empty($blacklisted_pattern)) continue;

                if (stripos($detection['user_agent'], $blacklisted_pattern) !== false ||
                    stripos($detection['bot_name'], $blacklisted_pattern) !== false) {
                    return true; // Bot is explicitly blacklisted, skip OTTO
                }
            }
        }

        // Bot detected and no whitelist override, skip OTTO
        return true;
    }

    /**
     * Find the first known bot signature contained in a user agent.
     *
     * Single source of truth for turning a user agent into a signature and a
     * category: both detect() and categorize_bot() resolve through this method,
     * so the two can never disagree.
     *
     * @param string $user_agent Raw user agent string.
     * @return array|null array(0 => matched signature, 1 => category), or null when
     *                    no known signature is present.
     */
    private function match_bot_signature($user_agent) {
        // categorize_bot() is public, so loose input is normalized here rather
        // than letting a non-string reach stripos(), where passing null has been
        // deprecated since PHP 8.1.
        $user_agent = (string) $user_agent;

        if ($user_agent === '') {
            return null;
        }

        foreach ($this->common_bots as $signature => $category) {
            if (stripos($user_agent, $signature) !== false) {
                return array($signature, $category);
            }
        }

        return null;
    }

    /**
     * Categorize a bot from its user agent.
     *
     * Matching is performed against the user agent itself, using the explicit
     * $common_bots map. It deliberately does NOT match brand names against the
     * detected bot's name: a crawler's product token frequently omits its
     * brand (Yahoo ships 'Slurp', Exalead 'Exabot', Apple 'Applebot'), so
     * brand matching silently mis-sorted real search engines into the throttled
     * bucket and served them un-optimized HTML.
     *
     * An unrecognized crawler is 'generic', which is throttled — the safe
     * default, since every category that bypasses the throttle is enumerated.
     *
     * @param string $user_agent Raw user agent string.
     * @return string One of: search_engine, cache_warmer, perf_auditor, seo_tool,
     *                social_media, archiver, generic.
     */
    public function categorize_bot($user_agent) {
        $match = $this->match_bot_signature($user_agent);

        return $match === null ? 'generic' : $match[1];
    }

    /**
     * Categories whose requests must never hit OTTO's render throttle.
     *
     * Exposed so the throttle gate in otto_pixel.php and this classifier cannot
     * drift apart: the gate asks this method rather than hard-coding the list.
     *
     * @return string[] Category names exempt from the render throttle.
     */
    public static function get_unthrottled_categories() {
        return array('search_engine', 'cache_warmer', 'perf_auditor');
    }

    /**
     * Whether a detected category is exempt from OTTO's render throttle.
     *
     * @param string|null $bot_type Category from detect()'s 'bot_type'.
     * @return bool True when the request must bypass the render throttle.
     */
    public static function is_unthrottled_category($bot_type) {
        return in_array($bot_type, self::get_unthrottled_categories(), true);
    }

    /**
     * Extract bot name from user agent string
     *
     * @param string $user_agent User agent string
     * @return string Extracted bot name
     */
    private function extract_bot_name($user_agent) {
        // Try to extract a meaningful name from the user agent
        if (preg_match('/([a-zA-Z]+[bB]ot[a-zA-Z]*)/i', $user_agent, $matches)) {
            return $matches[1];
        }

        if (preg_match('/([a-zA-Z]+[sS]pider)/i', $user_agent, $matches)) {
            return $matches[1];
        }

        if (preg_match('/([a-zA-Z]+[cC]rawler)/i', $user_agent, $matches)) {
            return $matches[1];
        }

        return 'Unknown Bot';
    }

    /**
     * Check if IP belongs to a known bot
     *
     * @param string $ip IP address
     * @return bool True if IP is from a known bot
     */
    private function is_bot_ip($ip) {
        if (empty($ip)) {
            return false;
        }

        foreach ($this->bot_ip_ranges as $range) {
            if (strpos($ip, $range) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get client IP address.
     *
     * Resolves the visitor's IP using a Cloudflare-first priority order so that
     * attacker-controlled headers cannot be used to spoof crawler IPs and bypass
     * the IP-range step of bot detection:
     *
     *   1. HTTP_CF_CONNECTING_IP — trusted, but only when HTTP_CF_RAY confirms
     *      the request actually traversed Cloudflare.
     *   2. HTTP_X_FORWARDED_FOR — fallback for non-Cloudflare reverse proxies.
     *      The chain is walked right-to-left and the first public IP is used;
     *      the leftmost value is attacker-controlled and must not be trusted.
     *   3. REMOTE_ADDR — TCP peer; final fallback for direct (non-proxied) hits.
     *
     * Non-standard, attacker-controllable headers are intentionally not
     * consulted at any point in this resolution chain.
     *
     * @return string Client IP address, or '' if none could be validated.
     */
    private function get_client_ip() {
        // 1. Cloudflare-proxied request: HTTP_CF_RAY is the canonical marker
        //    that Cloudflare actually handled the connection, which means
        //    HTTP_CF_CONNECTING_IP was set by Cloudflare and is trustworthy.
        if (!empty($_SERVER['HTTP_CF_RAY']) && !empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
            $cf_ip = $_SERVER['HTTP_CF_CONNECTING_IP'];
            if (filter_var($cf_ip, FILTER_VALIDATE_IP)) {
                return $cf_ip;
            }
        }

        // 2. Non-Cloudflare reverse proxy: walk X-Forwarded-For right-to-left
        //    and return the first public IP. The trusted proxy appends to the
        //    right; everything to the left of that may have been supplied by
        //    the client and cannot be relied on.
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $ips = array_reverse(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']));
            foreach ($ips as $candidate) {
                $candidate = trim($candidate);
                if ($candidate === '') {
                    continue;
                }
                if (filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    return $candidate;
                }
            }
        }

        // 3. Direct connection: TCP peer.
        if (!empty($_SERVER['REMOTE_ADDR']) && filter_var($_SERVER['REMOTE_ADDR'], FILTER_VALIDATE_IP)) {
            return $_SERVER['REMOTE_ADDR'];
        }

        return '';
    }

    /**
     * Log bot detection event
     *
     * @param array $detection Detection result
     * @return void
     */
    public function log_detection($detection) {
        // Only log if bot was detected
        if (!$detection['is_bot']) {
            return;
        }

        // Get database instance
        require_once plugin_dir_path(__FILE__) . 'class-metasync-otto-bot-statistics-database.php';
        $db = Metasync_Otto_Bot_Statistics_Database::get_instance();

        // Log the detection
        $db->add_detection(
            $detection['bot_name'],
            $detection['bot_type'],
            $detection['user_agent'],
            $detection['ip_address'],
            $detection['detection_method']
        );
    }

    /**
     * Is $method actually available on $class in this process right now?
     *
     * A partially updated install can leave a newer copy of one plugin file
     * beside an older copy of another — stale opcache bytecode for a single file
     * is enough. class_exists() is satisfied by the older copy, and calling a
     * method it does not declare is a fatal. This runs on the front end, so that
     * fatal is a white screen rather than a degraded feature.
     *
     * $class and $method are parameters rather than literals at the call site so
     * the check survives static analysis, which would otherwise narrow a literal
     * method_exists() on a known class to a constant true — the skew this guards
     * against exists only at runtime.
     *
     * @param string $class  Class about to be called.
     * @param string $method Method about to be called on it.
     * @return bool
     */
    private static function class_provides( $class, $method ) {
        return class_exists( $class ) && method_exists( $class, $method );
    }

    /**
     * Push bot crawl log to SearchAtlas backend API (non-blocking fire-and-forget).
     *
     * Real search engine bots do not execute JavaScript, so the JS tracker
     * (otto-tracker.js) never captures them. This method sends crawl monitoring
     * data server-side via a non-blocking wp_remote_post so that the SA Crawl
     * Monitoring dashboard is populated regardless of whether the bot runs JS.
     *
     * @param array  $detection Detection result from detect()
     * @param string $url       The full URL being crawled
     * @return void
     */
    public function push_crawl_log_to_sa( $detection, $url ) {
        if ( ! $detection['is_bot'] ) {
            return;
        }

        // Require a configured OTTO UUID
        if ( ! class_exists( 'Metasync_Otto_Config' ) ) {
            return;
        }
        $otto_uuid = Metasync_Otto_Config::get_otto_uuid();
        if ( empty( $otto_uuid ) ) {
            return;
        }

        // This POST is documented below as non-blocking, but `blocking =>
        // false` only skips waiting for the *response* — cURL still performs DNS
        // resolution, the TCP connect and the TLS handshake synchronously. Measured
        // against an unresponsive endpoint it blocked for 1.01s, on every bot
        // request, on top of the OTTO suggestions call.
        //
        // So: if the endpoint is already known to be degraded, do not attempt it.
        // Checked before the throttle transient is claimed, so a skipped push does
        // not burn the 30-minute window and the crawl is still reported once the
        // endpoint recovers.
        // Resolve endpoint — respects production/staging mode toggle. Hoisted above
        // the throttle so the health gate below can consult it.
        if ( class_exists( 'Metasync_Endpoint_Manager' ) ) {
            $endpoint = Metasync_Endpoint_Manager::get_endpoint( 'OTTO_CRAWL_LOGS' );
        } else {
            $endpoint = 'https://sa.searchatlas.com/api/v2/otto-page-crawl-logs';
        }
        if ( empty( $endpoint ) ) {
            return;
        }

        // Backoff covers explicit 429/503 responses...
        if (self::class_provides('Metasync_API_Backoff_Manager', 'is_endpoint_in_backoff')
            && Metasync_API_Backoff_Manager::get_instance()->is_endpoint_in_backoff($endpoint)) {
            return;
        }

        // ...and the circuit breaker covers what backoff is blind to: timeouts,
        // refused connections and DNS failures. Same host, so the suggestions
        // path's breaker is authoritative for this endpoint too.
        //
        // class_provides() rather than class_exists(): a partially updated install
        // can leave an older copy of the cache class loaded that predates
        // is_host_breaker_open(), and calling it would fatal on the front end.
        if (self::class_provides('Metasync_Otto_Transient_Cache', 'is_host_breaker_open')
            && Metasync_Otto_Transient_Cache::is_host_breaker_open($endpoint)) {
            return;
        }

        // Throttle outbound POSTs to at most one per URL+bot every 30 minutes.
        // Bot bursts can otherwise produce thousands of redundant requests to
        // the crawl-log endpoint. Key includes bot_name so different crawlers
        // hitting the same URL are each recorded once per window.
        //
        // Query string is stripped before hashing so a spoofed-bot scanner
        // hitting /page?x=1, /page?x=2, ... cannot generate unbounded unique
        // throttle keys (which would flood wp_options or evict legitimate
        // entries from a persistent object cache).
        $normalized_url = strtok( $url, '?' );
        if ( $normalized_url === false ) {
            $normalized_url = $url;
        }
        // Lowercase + length cap so attacker-controlled bot_name variations
        // collapse to a bounded key space and cannot flood wp_options.
        $bot_name     = substr( strtolower( $detection['bot_name'] ?? 'unknown' ), 0, 32 );
        $throttle_key = 'metasync_crawl_log_' . md5( $normalized_url . '|' . $bot_name );
        if ( is_404() ) {
            // No transient fallback: scanner URL cardinality must not churn wp_options.
            // Persistent object caches deduplicate across requests; core's default
            // nonpersistent cache deliberately deduplicates only within this request.
            if ( ! wp_cache_add( $throttle_key, 1, 'metasync_otto_404_crawl', 30 * MINUTE_IN_SECONDS ) ) {
                return;
            }
        } else {
            if ( get_transient( $throttle_key ) ) {
                return;
            }
            set_transient( $throttle_key, 1, 30 * MINUTE_IN_SECONDS );
        }

        $payload = array(
            'otto_uuid'  => $otto_uuid,
            'url'        => $url,
            'user_agent' => $detection['user_agent'],
            'context'    => null,
        );

        // Fire-and-forget: blocking=false means we never wait for the response body.
        //
        // `blocking => false` does NOT make the call free — cURL still does
        // DNS + TCP connect + TLS handshake inline, which measured 1.01s against an
        // unresponsive endpoint. connect_timeout caps that handshake explicitly;
        // the health gate above is what removes it entirely once we know the host
        // is bad. Together these bound this call at ~1s worst case for the first
        // few failures, then ~0.
        wp_remote_post(
            trailingslashit( $endpoint ),
            array(
                'method'          => 'POST',
                'timeout'         => 0.01,
                'connect_timeout' => 1,
                'blocking'        => false,
                'headers'         => array( 'Content-Type' => 'application/json' ),
                'body'            => wp_json_encode( $payload ),
                'data_format'     => 'body',
            )
        );
    }

    /**
     * Clear detection cache
     *
     * @return void
     */
    public function clear_cache() {
        $this->detection_cache = null;
    }
}
