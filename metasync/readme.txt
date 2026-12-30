=== Search Atlas SEO - OTTO AI SEO Automation for WordPress ===
Contributors: shahrukhlinkgraph
Tags: seo, ai seo, otto, otto seo, schema
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 2.7.12
License: GPL v3
License URI: https://www.gnu.org/licenses/gpl-3.0.txt

AI-powered SEO & GEO for WordPress: OTTO auto-optimizes meta, schema & content, and helps you rank on Google and in AI search.

== Description ==

**AI-powered SEO for WordPress — built for Google rankings and the new era of AI search.**

Search Atlas connects your WordPress site to the Search Atlas platform and its OTTO AI optimization engine, automating the technical SEO work that used to take hours. Optimize for traditional search engines and for AI answer engines (GEO — Generative Engine Optimization), publish content in one click, and manage your entire on-page SEO from a single dashboard.

### OTTO — AI SEO on autopilot
OTTO server-side optimizes your pages for search crawlers and AI engines: meta titles and descriptions, image alt text, headings, and internal links are applied automatically, without changing your theme. Roll fixes out across up to 100 pages at once, exclude any URL, and optionally save optimizations into native WordPress fields so they persist even if you switch tools.

### Get found in AI search (GEO)
A built-in /llms.txt endpoint serves clean, AI-readable content to AI crawlers such as ChatGPT and Perplexity — so your site can surface in AI answers and AI Overviews, not just classic search results.

### One-click publishing from Search Atlas
Push blog posts, landing pages, and content updates straight from the Search Atlas dashboard to WordPress — complete with optimized titles, meta descriptions, image alt text, formatted headings, and internal links.

### Bulk AI optimization
- AI bulk meta updates — rewrite titles and descriptions across your whole site in one pass
- AI alt-text generation & auditing — find missing or weak alt text and fix it library-wide
- Bulk status and content operations to manage many posts at once

### A complete on-page SEO toolkit
- 15 schema / structured-data types (Article, FAQ, Product, Recipe, Event, LocalBusiness, HowTo, VideoObject, and more) with JSON-LD output
- XML sitemaps, including dedicated news and video sitemaps
- Virtual robots.txt editor — manage rules with no file editing
- Redirection manager — 5 match types (exact, wildcard, regex, contains, start/end) and 5 status codes (301/302/307/410/451), with automatic redirects on slug changes
- 404 monitoring with hit tracking and smart redirect suggestions
- Breadcrumb schema, canonical URLs, and hreflang (multi-language) support
- Open Graph and Twitter Card meta with automatic de-duplication

### Instant indexing
Submit new and updated URLs directly to Google (Instant Indexing API) and Bing (IndexNow) for faster crawling — one at a time or in bulk.

### MCP server — control WordPress with AI agents
A built-in Model Context Protocol (MCP) server exposes 138 tools across 31 categories, letting AI assistants create and edit content, manage SEO and schema, submit URLs for indexing, handle redirects, and audit your site — secured with API-key or token authentication.

### Media & performance
- Convert images to WebP/AVIF, smart lazy-loading, and automatic width/height attributes to reduce layout shift (CLS)
- Automatic cache purging for popular caching plugins (WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, WP Fastest Cache, and more)
- Edge/CDN cache purging for Cloudflare, Fastly, Akamai, and Sucuri

### Works with your stack
- Page builders: Gutenberg, Elementor, Divi, Oxygen, and Bricks
- WooCommerce breadcrumbs and shop pages
- Coexistence and migration with Yoast SEO, Rank Math, and All in One SEO
- Google Search Console and GA4 integration
- Agency-ready white-label settings to show or hide features per client

### Search Atlas account & external service
Search Atlas is a companion plugin for the Search Atlas platform, an external service. A Search Atlas account is required to use the AI optimization, OTTO, and content-publishing features. When connected, your site sends and receives data from Search Atlas servers to provide these features. Learn more in the Search Atlas [Terms of Service](https://searchatlas.com/terms/) and [Privacy Policy](https://searchatlas.com/privacy-policy/).

### Usage analytics (optional, off by default)
The plugin can send limited usage analytics to Search Atlas so we can see which features are used and find problems. It is off until a site administrator clicks "Allow" in the admin notice, and it can be turned off anytime in Settings. When on, events are sent to a PostHog analytics instance hosted by Search Atlas (posthog.internal.searchatlas.com). The data includes your site URL, plugin version, WordPress and PHP versions, the user's role, and feature usage, linked to a hashed site ID. We do not collect passwords, API keys, post content, names, or email addresses. This data is covered by the Search Atlas [Privacy Policy](https://searchatlas.com/privacy-policy/).

### Visitor analytics (per site, off by default)
When OTTO Visitor Analytics is switched on for your site in Search Atlas, the plugin adds a small analytics script from Search Atlas (dashboard.searchatlas.com) to your public pages. It measures real visitor traffic so OTTO can report on it, and depending on your settings it can include session replay and heatmaps. The script handles visitor consent, Global Privacy Control and Do Not Track signals itself, and it is not added for logged-in users who can edit other people's posts, such as administrators and editors. The plugin itself does not read or store visitor data. You can switch visitor analytics off anytime in Search Atlas, and the script stops being added to your pages. This data is covered by the Search Atlas [Privacy Policy](https://searchatlas.com/privacy-policy/).

### Error and performance reports (always on)
To help us find and fix bugs, the plugin automatically sends error and performance reports to Search Atlas. When the plugin hits a PHP error, or runs slowly, it sends the error message, performance timings, the plugin, WordPress and PHP versions, and the site address to a Sentry error-tracking service hosted by Search Atlas (wordpress.telemetry.infra.searchatlas.com). These reports are not optional and are separate from the usage analytics above. We do not collect passwords, API keys, post content, names, or email addresses. This data is covered by the Search Atlas [Privacy Policy](https://searchatlas.com/privacy-policy/).

== Installation ==
1. In your WordPress admin, go to Plugins, then Add New, and search for Search Atlas SEO. Click Install Now, then Activate.
2. You need a Search Atlas account. If you do not have one, start a free trial at searchatlas.com.
3. In Search Atlas, add your site as a project. Then, in WordPress, open the Search Atlas menu and click Connect to Search Atlas. The plugin will automatically complete the secure SSO connection.
4. Switch OTTO on.

Installing by hand: download the ZIP, upload the `metasync` folder to `/wp-content/plugins/`, then activate it from the Plugins menu. After that, continue from step 2.

== Frequently Asked Questions ==

= What does the Search Atlas SEO plugin do? =
It connects your WordPress site to Search Atlas so OTTO, our AI optimization engine, can work on your pages. It applies titles, descriptions, alt text, headings, internal links and schema, and it lets you publish content straight from Search Atlas into WordPress in one click. You need a Search Atlas account to use it.

= Do I need a paid Search Atlas account to use this plugin? =
Yes. The plugin connects to your Search Atlas account, and OTTO's AI-driven SEO features are available on paid Search Atlas plans.

= Where do I get my API key? =
You don't need to enter one manually. Use the "Connect to Search Atlas" option in the plugin settings, and it will generate your API key and connect your account automatically.

= Does it work alongside Yoast SEO or Rank Math? =
Yes. The plugin detects Yoast SEO, Rank Math, and All in One SEO, avoids duplicate meta tags and schema conflicts, and includes an "Import from Other SEO Plugins" feature that imports meta titles, descriptions, canonical tags, schema, and redirects from those plugins directly into Search Atlas SEO.

= How do I turn OTTO off for one page? =
You can exclude individual URLs from OTTO processing in the plugin's OTTO settings, so those pages render as they normally would without OTTO's changes.

= Can I manage 404 errors and redirects with this plugin? =
Yes. The 404 Monitor logs every not-found URL with hit counts and suggests redirects, and the Redirections manager supports 5 match types (exact, wildcard, regex, contains, start/end) with 301, 302, 307, 410 and 451 status codes. You can create a redirect straight from a logged 404, and slug changes are redirected automatically. Both screens are in the Search Atlas menu in your admin.

== Screenshots ==
1. Dashboard
2. Robots.txt Editor
3. Connection & Authentication
4. 404 Monitor
5. Redirections
6. SEO Health
7. Code Minification
8. Media Optimization
9. Compatibility
10. Bot Statistics
11. Import External Data
12. White Label Branding

== Upgrade Notice ==
= 2.7.8 =
2.7.8 brings important fixes for SEO output, OTTO behavior and settings, plus stability improvements. Updating takes about a minute and all of your settings are preserved.

== Changelog ==
= 2.7.12 =
* Fix: CSS and JavaScript minification no longer publishes PHP source when an asset URL points at a PHP file, and previously cached copies are purged
* Fix: Redirects work correctly on subdirectory installs, and relative destinations stay inside the site
* Fix: Social crawlers receive Open Graph and Twitter tags on repeat visits to OTTO pages that are throttled
* Fix: OTTO de-duplication no longer removes tags that use data- attributes
* Fix: Author archives no longer show the SEO title and description of a post that shares the same ID
* Fix: Bing IndexNow auto-submission respects its off setting
* Fix: Scheduled tasks are removed when the plugin is deactivated or uninstalled
* Fix: Issue reports no longer send blank white-label fields
* Improvement: Plugin settings can be exported and imported between sites by token or file, with a preview before applying and an undo option
* Improvement: Every Search Atlas connection attempt now records its outcome, including timeouts and cancellations
* Improvement: MCP tools declare standard annotations (title, read-only, destructive) so AI clients can handle them correctly

= 2.7.11 =
* Fix: The OTTO HTTP fallback no longer serves optimized pages to crawlers when the page's robots meta blocks indexing
* Fix: OTTO server-side rendering no longer fails on pages with very large inline styles
* Fix: Sitemap requests no longer trigger rebuild-and-retry loops after a timeout
* Fix: OTTO manual-exclusion URL matching works correctly on subdirectory installs and with encoded URLs
* Fix: Adding an OTTO exclusion manually promotes the existing auto-excluded URL to a manual exclusion instead of duplicating it
* Fix: robots.txt operations on multisite only affect the current site, and backup imports require proper authorization
* Fix: The SEO Health top pagination bar no longer overlaps the table header
* Fix: Headless live refresh batches count only still-stale objects so the walk resumes from the correct position
* Fix: Google Instant Indexing auto-submission is deferred to a scheduled job with quota guards
* Fix: Clone-meta cleanup detects duplicates created through NinjaTeam bulk actions
* Fix: The create item MCP tool validates its payload and reports clear errors instead of failing silently
* Fix: The visual editor preserves complete documents, including content outside the main body
* Improvement: The SEO Meta Priority setting now covers Open Graph and Twitter title and description, so approved values can take precedence with your custom text kept as the fallback
* Improvement: The XML sitemap can be split per post type and taxonomy for large sites (ships disabled behind a setting)
* Improvement: Report an Issue can include your contact email and site details with the report
* Improvement: Admins can allow Content Genius to update existing content
* Improvement: Revoked MCP keys are deleted automatically after a short retention window

= 2.7.10 =
* Fix: OTTO cache keys are built from a normalized URL so host, port and path variants of the same page share one cache entry and forged Host headers cannot drain API calls
* Fix: Pages that merely contain the text "Fatal error" or "Parse error" are no longer wrongly excluded from OTTO optimization and caching
* Fix: OTTO title de-duplication no longer removes inline SVG title elements
* Fix: OTTO rendering repairs double-encoded HTML entities without altering correctly escaped content
* Fix: Taxonomy archive schema suppression follows term-level structured data instead of a same-numbered post's meta
* Fix: Product schema sync respects Rank Math ownership and no longer duplicates Product nodes on the frontend
* Fix: Paginated pages get their own canonical URL and og:url instead of pointing back to page 1
* Fix: Search visibility noindex settings are honored consistently across storage formats by sitemaps and MCP tools
* Fix: Password-protected content is excluded from sitemaps, custom HTML pages and the video sitemap
* Fix: robots.txt gains and removes the News and Video Sitemap lines correctly when those sitemaps are toggled
* Fix: MCP robots tools read and validate the virtual robots.txt when no physical file exists
* Fix: IndexNow submission events are cleared from the cron queue when the plugin is deactivated
* Fix: The IndexNow key file writer refuses to overwrite protected root files such as ads.txt and robots.txt
* Fix: LPS ZIP imports enforce an extension allowlist that blocks PHP and other executable variants
* Fix: Headless GraphQL and REST SEO queries return freshly saved values instead of stale memoized ones
* Fix: Headless live refresh now covers the home page, posts page, author and archive queries
* Fix: The get custom page MCP tool requires a lookup identifier and rejects identifier-less calls with a clear validation error
* Fix: Platform republish operations preserve fields that are not present in the update payload
* Fix: The SEO inventory API no longer returns draft or private posts through status or type parameter bypasses
* Fix: CSS minification rewrites relative url() and @import paths so relocated stylesheets keep loading their assets
* Fix: Deferred JavaScript preserves execution order for scripts followed by inline scripts
* Fix: Deleting an attachment no longer removes converted WebP/AVIF files belonging to another attachment
* Fix: Schema markup saves preserve backslashes and stored JSON exactly through the block editor
* Fix: Local Business opening hours are normalized and validated at save time with admin warnings for invalid rows
* Fix: Clearing all Local Business opening-hours rows removes them from storage and schema output cleanly
* Improvement: Local Business schema now emits openingHoursSpecification alongside openingHours
* Improvement: Zero-touch Connect can accept an OTTO-initiated connection without manual key entry (ships disabled behind a platform feature flag)
* Improvement: Update nudges escalate for outdated plugin versions with clearer calls to action
* Improvement: The review request notice renders only on plugin screens and dismissal sticks per version
* Fix: White-label settings saves report truthful per-field errors instead of generic success
* Fix: White-label import failure notices explain the cooldown and retry behavior accurately on every path
* Improvement: Report an Issue submissions are mirrored to product analytics with redaction and rate limiting
* Improvement: The readme listing wording for Visitor analytics now matches the actual capability check

= 2.7.9 =
* Fix: The JavaScript minifier now uses a literal-aware scanner that preserves valid code across strings, comments, line endings, statement boundaries and escaped content
* Fix: JavaScript minification hardening prevents corruption in additional valid syntax and keeps minified output parseable and behaviorally equivalent
* Fix: Single-URL Hummingbird cache purges are scoped to the requested URL path without wiping unrelated cache entries
* Fix: Local Business phone repeater rows preserve duplicate contact types by pairing rows by position during save
* Fix: Local Business opening hours now handle repeated days, Tuesday values and schema.org output correctly
* Fix: WooCommerce Product schema ownership prevents duplicate Product schema when WooCommerce owns the product output
* Fix: MCP Sync Log rollback restores schema, term and term-meta changes using the correct stored keys
* Fix: Robots.txt writes now report an error when the physical file cannot be written instead of reporting false success
* Fix: OTTO persistence settings now parse boolean values strictly across REST and MCP, including correct handling of no and off
* Improvement: The OTTO comparison sheet now shows a clear empty state when no suggestions are available
* Fix: White-label settings restore the default Search Atlas branding when white-label fields are cleared
* Improvement: Indexation Control wording now clearly describes the archive-disallow settings
* Fix: The 404 Monitor search control remains usable at affected desktop widths
* Fix: Schema settings checkboxes persist both checked and unchecked values correctly
* Fix: MCP term metadata listing honors descending order for non-ID fields and preserves pagination behavior
* Improvement: Changes Log records cleanup events for empty structured data, image alt text and headings
* Improvement: The plugin package no longer ships unused WordPress.org listing screenshots
* Improvement: Headless sites can serve llms.txt and llms-full.txt through REST and WPGraphQL

= 2.7.8 =
* Fix: Sync History duplicate detection uses the site-local clock and the operation key, so valid entries are no longer dropped when local time disagrees with UTC
* Fix: The MCP missing-meta finder applies result limits after filtering, so "any" and typed filters return complete results, and the query is much faster on large sites
* Fix: Redirect loop detection now catches self-matching start, contains and wildcard patterns before a rule can be saved
* Fix: Redirect destinations may again use regex capture placeholders such as $1, so valid regex destinations are no longer rejected
* Fix: In headless mode, the SEO title and description follow the global SEO priority setting and each post's OTTO toggle, matching the rendered WordPress page
* Fix: In headless mode, keywords and Open Graph/Twitter fields also honor the SEO priority setting and the OTTO toggle, keeping the headless payload consistent with the rendered page
* Fix: The CSS minifier keeps zero values with units inside custom properties and math functions, preserving Elementor background overlays and similar computed styles
* Fix: Keyword demotion anchors are now applied when OTTO-persisted content has priority, instead of being skipped
* Fix: Telemetry and error reports identify the plugin by its current name, including white-label names, instead of the retired brand
* Fix: The white-label settings file is deleted from the plugin directory once imported, so its credentials are never left web-readable
* Fix: The white-label gate password is verified by a one-way hash instead of comparing plaintext
* Improvement: Feature settings and usage are tracked with product analytics across the plugin's admin screens
* Improvement: Low-volume analytics now cover upgrades, the setup wizard, OTTO health and MCP outcomes
* Improvement: In headless mode, the sitemap is now also published as GraphQL data
* Improvement: The headless SEO surface is now available over REST as well as GraphQL, serving the same data under the same priority rules
* Improvement: Redirections gain a Contains match type, matching the documented behavior
* Improvement: The feedback notice is shown at most once per month
* Improvement: An OTTO Visitor Analytics loader tag can be served on plugin sites
* Improvement: The connect screen notes that only account owners or admins can connect a site

= 2.7.7 =
* Fix: When OTTO delivers only part of its optimization data, the missing title or description now falls back to its normal source instead of being dropped
* Fix: Robots directives no longer conflict with third-party SEO plugins — a page set to noindex outputs a single robots tag and the third-party plugin's competing tag is suppressed
* Fix: OTTO heading replacements preserve inline markup such as links and emphasis, and image alt text is now applied to srcset-only images, fixing optimization on Showit and similar builder markup
* Fix: Content sync runs only for the roles selected in Content Genius settings and never widens the selection
* Fix: Platform-published post dates without a timezone are interpreted in the site's timezone instead of UTC
* Fix: The CSS minifier preserves quoted content such as data-URI images and SVGs when stripping comments, and serves malformed CSS untouched
* Fix: The CSS minifier keeps the space before a colon that follows a selector, so descendant-combinator selectors like `.menu :focus` keep matching
* Fix: The MCP import tool now enforces white-label Custom Pages access control
* Fix: The rollback UI is restored for Sync History rows attributed to MCP keys
* Fix: Expired and revoked keys no longer count toward the authentication failure budget, so one stale key cannot lock out valid ones
* Improvement: Per-client keys for AI agents — each key is issued as full-access or read-only, and every writable MCP action is attributed to its key
* Improvement: Platform-published posts can carry schema JSON-LD, a canonical URL and an HTML language attribute, each rendered exactly once on the frontend
* Improvement: In headless mode, the XML sitemap now publishes the site's frontend URLs
* Improvement: Schema eligibility scans stream with keyset pagination instead of loading every post, keeping memory bounded on large sites
* Improvement: Edge cache purge now authenticates Fastly API-token invalidation and Akamai signed-URL invalidation
* Improvement: Repeated bot hits on 404 URLs are throttled through the object cache instead of writing database rows
* Improvement: Every writable MCP tool call is now recorded in Sync History
* Improvement: MCP term-with-meta listings are paginated with deterministic ordering instead of returning every term in one unbounded response
* Improvement: The OTTO trigger MCP tool is temporarily disabled and will return in a future release
* Improvement: The analytics version check runs only in admin and cron requests, no longer on public page views
* Improvement: The plugin header description and copyright year are refreshed
* Improvement: WordPress 6.3 is now the minimum supported version

= 2.7.6 =
* Security: The Plugin Auth Token is now encrypted at rest with the same AES-256-GCM mechanism as the Search Atlas API key, reading legacy plaintext values transparently during migration
* Security: A dead legacy credential relay is removed and any token it had stored is purged
* Fix: Saving a page or deploying OTTO purges only the affected pages instead of the entire site cache
* Fix: The OTTO url-details endpoint now includes its trailing slash, removing a 301 redirect round trip on every OTTO cache miss
* Fix: OTTO no longer rewrites the Avada Live Builder editor
* Fix: OTTO footer HTML can no longer be inserted twice on the same page
* Fix: Delaying JavaScript execution preserves module, nonce, integrity and other script attributes
* Fix: Content sync updates no longer strip embeds and style blocks from posts
* Fix: Every Search Atlas connect attempt now reports one final outcome, including timeouts and abandoned attempts
* Fix: The wizard checkbox for Enable Automatic Schema Markup no longer renders as ticked when it was saved unticked
* Fix: Access control no longer accepts a "Restricted" setting with no roles or users selected
* Fix: White-label name and other white-label settings survive plugin updates
* Fix: White-label mode no longer times out authentication when the callback name contains valid email-style characters
* Fix: Sitemap directives for old domains no longer accumulate in the robots.txt UI, and the preview modal closes with Escape
* Fix: Settings help text no longer exposes an internal meta key, and the white-label plugin name is used consistently
* Fix: Missing search engine settings no longer trigger PHP warnings in SEO output, and legacy error-reporting cleanup runs once instead of on every request
* Fix: Opted-in delete-all-data uninstall now drops the real legacy Zapier subscriptions table and the headless refresh history, with correct multisite cleanup
* Improvement: Admin screens are now responsive on mobile
* Improvement: Admin screens shift less after first paint and do less redundant work per page load, with admin scripts moved to the footer
* Improvement: Non-admin requests skip admin-only plugin objects and hooks, reducing frontend overhead
* Improvement: The MCP SEO health scan is bounded and cached instead of loading every post into memory
* Improvement: Saving settings without changes no longer triggers a customer sync
* Improvement: Post formats are excluded from the taxonomy sitemap by default, matching Yoast SEO, Rank Math, and All in One SEO
* Improvement: Schema markup copy no longer offers the retired Google Sitelinks Searchbox and reads more clearly

= 2.7.5 =
* Security: The OTTO dashboard now loads only the public, read-only view and never embeds an authenticated session; if the view is unavailable, a clear status message with a way to retry or reconnect is shown instead
* Fix: The Search Atlas support contact is hidden in white-label mode, including connection-error dialogs and authentication tips
* Fix: The SEO Health table no longer breaks "Publish" mid-word or clips the last column header
* Fix: Empty Schema cells in the SEO Health table now read "Missing", matching the other columns
* Fix: Preview and Save button icons in the visual HTML editor are now vertically aligned with their labels
* Improvement: Package metadata cleanup — composer.json now declares the GPL-3.0-only license and the current plugin description

= 2.7.4 =
* Fix: The plugin authorization token is now masked in the settings UI and protected on write — re-spelled or token-only MCP settings writes can no longer leak or wipe it, and the token survives partial options saves
* Fix: The OTTO dashboard no longer blocks page render while token lookups run — deferred loading is hardened and the plugin no longer falls back to a JWT when the public hash cache expires
* Fix: The REST publish path rejects unregistered and non-public post types instead of accepting and mishandling them
* Fix: A lost platform connection is only reported after two consecutive failed heartbeats, with the underlying error detail preserved
* Fix: Importing a sitemap or robots.txt file with nothing to import now reports success, and unsupported import plugins are rejected up front
* Fix: OTTO link swaps are applied before body-bottom insertion, so body edits are preserved across insertions
* Fix: Alt-text context suggestions keep numeric-only filenames
* Fix: Setup wizard checkbox choices, including archive indexing, are preserved
* Fix: A leftover debug AJAX probe is removed from production
* Improvement: Product analytics now also records when the plugin is deactivated and reports per-tool usage counts for MCP tools, still consent-gated and fully suppressed on opt-out
* Improvement: Release metadata and plugin docs cleanup — corrected analytics privacy wording and redirect status documentation, updated the copyright year, and gitleaks configuration is excluded from release packages

= 2.7.3 =
* New Feature: The Report Issue page now also accepts questions, feedback and feature requests with structured fields, image attachments, per-user rate limiting and clear fallback messaging when remote reporting is unavailable; eligible administrators see a one-time, dismissible feedback invitation after updating
* New Feature: Approved product analytics events now cover more admin surfaces (SEO Health, SEO sidebar, instant indexing, custom pages, redirects, schema and settings saves), still sent only after the site owner consents and fully suppressed on opt-out
* Fix: Publishing through the platform now reports truthful results — a post saved as published actually publishes and its live URL serves correctly, posts and pages owned by other plugins can no longer be modified through the sync API, the cache is purged after publish, and missing, unauthorized or failed operations return proper error codes instead of false success
* Fix: Sitemaps are now rebuilt on the next request instead of inline during post and product saves, so large catalogs no longer stall the editor; the previous sitemap keeps serving during a rebuild, rebuilds that fail pause retries for five minutes, and a first-ever build under load returns a retryable response instead of an error page
* Fix: Open Graph and Twitter tags can no longer vanish or duplicate — a single precedence owner now decides each tag across OTTO, third-party SEO plugins, the Open Graph metabox and the sidebar fields, and titles are always filled from the effective page title
* Fix: Duplicate meta description tags on sites running the Hello Elementor theme are now emitted exactly once
* Fix: The SEO sidebar no longer fatals in the block editor on custom post types that do not support custom fields
* Fix: Sitemap entries no longer show an invalid year for posts with zero modified dates, and video sitemap entries survive provider thumbnail outages (Vimeo entries are preserved with a fallback image) with accurate skip notices
* Fix: Redirects whose stored sources contain percent-encoded characters now fire when the decoded URL is requested, in both encoded and decoded form
* Fix: Settings values containing percent signs no longer break settings screens or save incorrectly
* Fix: Saving robots.txt without changes is now a true no-op — no redundant backups are created, line-ending differences are ignored, and reporting stays consistent
* Fix: White-label branding no longer leaks the real product or OTTO names into public page source, the SEO Suite box, Open Graph metabox, Custom Pages, Setup Wizard, Compatibility notes, Settings descriptions, Site Health labels or the Updates screen icon
* Fix: Duplicating a post with a duplicate-page plugin no longer copies stale OTTO and social metadata onto the new copy
* Fix: Content utility fixes across breadcrumbs, link suggestions, HTML-to-Markdown conversion, the external SEO importer and the MCP tools — including authorization checks before cached link suggestions, correct import of Rank Math snippet preview directives, preserved robots directives on import, and truthful success reporting from the bulk and converter tools
* Improvement: SEO Health scans are cached between pages, so large filtered scans stay fast, and edited posts are picked up on the next scan
* Improvement: The SEO Health table shows a working Schema column with the Open Graph image and Alt Text columns removed, and clearer length filters
* Improvement: The Most Frequent 404 Errors chart labels are fixed-width and aligned, with full URLs on hover
* Improvement: Removed verified dead code and an internal QA hostname reference from the shipped source

= 2.7.2 =
* New Feature: Opt-in product analytics for the plugin admin, sent only after the site owner gives consent; existing installs are asked once through a dismissible notice that can be snoozed
* New Feature: The Classic Editor SEO box now includes the Breadcrumb Title, Language Alternates and Primary Category fields
* New Feature: OTTO webhook deliveries are now recorded in an audit log that is kept for seven days
* Fix: OTTO's canonical URL is now kept on every render path instead of falling back to the permalink when the full OTTO render is skipped
* Fix: OTTO no longer saves the og:description as the page's meta description
* Fix: OTTO deployments are no longer lost when a cache warm-up fails, and stored OTTO titles, descriptions and keywords now refresh when the OTTO cache expires, so a missed OTTO notification no longer leaves stale SEO values behind
* Fix: Fresh OTTO titles and descriptions now take priority over older persisted copies, and focus keywords follow the same priority order with duplicate meta keywords tags removed
* Fix: Persisted OTTO keywords are now stored separately and no longer overwrite the customer's own keyword; the global priority setting is now named SEO Meta Priority
* Fix: OTTO is now skipped on paginated archive pages only on Divi sites instead of on every site
* Fix: Invalid values can no longer be stored as the OTTO Pixel UUID, and the UUID field is now read-only
* Fix: The OTTO crawl data option no longer grows without limit, and the old stored data is cleaned up on upgrade
* Fix: External schema import now reports accurate eligibility and results for Yoast, Rank Math and AIOSEO, and schema fields are no longer lost when a schema type is saved before its fields finish loading
* Fix: Content publishing no longer takes over and unpublishes an existing post with the same title, and updates now return the correct permalink
* Fix: White-label branding is now preserved when the plugin settings are reset, and invalid branding can no longer be saved, with each field showing its own error
* Fix: The old Instant Indexing admin URL now redirects to Indexation Control instead of showing an access error
* Fix: Indexation Controls now save each checkbox correctly instead of switching other archive rules on
* Fix: Maintenance and diagnostics tasks can no longer be triggered by anonymous visitors, and access checks, error logging, sitemap size reporting and the blank page template have been hardened
* Fix: Redirects that have never been used now show "Never" instead of a zero date, and the redirect form no longer saves empty rows
* Fix: MCP category and tag creation now returns the existing term instead of failing when it already exists
* Fix: Resolved the remaining errors from WordPress.org Plugin Check scans
* Improvement: Media, REST API and 404 Monitor queries are optimized for large sites, and the 404 log is now capped
* Improvement: Redirects that share the same source path now show a "Shadowed" badge and a warning on save
* Improvement: The 404 Monitor now has clearer summary labels, short and distinct chart labels (including for non-ASCII URLs), and a cleaner toolbar and pagination
* Improvement: Compatibility toggles have moved to the Compatibility page, the unused HTTP option was removed from the SiteGround setting, and WP Rocket is now detected reliably
* Improvement: The robots.txt "Never block your entire site" warning now appears at the top of the editor sidebar, and the Excluded URLs Recheck button and match type badges are now consistently sized
* Improvement: The Breadcrumb Title Override is now hidden when breadcrumbs are disabled
* Improvement: Plugin issue reports now include white-label context, and white-label settings are no longer exposed through the MCP plugin settings tool
* Improvement: Removed the orphaned standalone Instant Indexing save path and obsolete temporary admin access code

= 2.7.1 =
* Fix: The Changes Log admin page no longer shows misaligned headings or inconsistent toolbar control sizing
* Fix: A "%" character in a saved settings value no longer fatals the page, and the plugin now survives partially-completed upgrades
* Fix: Direct-access protection was added to PHP files that were missing it
* Fix: Discouraged PHP functions were replaced with WordPress-native APIs across the codebase, confirmed dead code was removed, and the remaining intentional native calls are now documented
* Fix: Audited and resolved SQL query safety findings across the plugin
* Fix: Audited and resolved input sanitization and output escaping gaps across admin and public-facing code, including AJAX and settings save paths
* Fix: Added missing nonce and capability checks across admin endpoints, AJAX handlers, and settings page actions
* Fix: Redirects are now routed through safe WordPress redirect functions, data-directory writes are centralized, and legacy redirect rows with un-sanitized source URLs are healed automatically
* Fix: Removed stray production debug logging and correctly scoped error handlers
* Fix: The plugin FAQ now uses American spelling ("optimization"), matching the rest of the listing
* Fix: Audited direct database queries, caching, and schema changes for WordPress.org compliance
* Fix: Resolved internationalization findings so plugin text is properly translatable
* Fix: Resolved the remaining zero-risk and newly-reported findings from ongoing WordPress.org Plugin Check scans
* Improvement: Compatibility-checker plugin icons are now bundled locally instead of loaded from an external host

= 2.7.0 =
* New Feature: Headless WordPress support — the WordPress backend and a decoupled public frontend now stay in sync through SSO and heartbeat, with SEO data exposed over WPGraphQL, frontend-aware canonical and og:url rehosting, taxonomy canonical overrides, bulk payload resolution, and a dedicated Headless Mode section in Advanced settings
* New Feature: Safe OTTO Persistence restore — original Yoast, Rank Math and AIOSEO values are backed up before OTTO writes to them, nothing is written without explicit consent, and a restore action rolls every value back to its original state
* New Feature: Language Alternates (hreflang) can now be switched on or off per post and page from the editor settings
* New Feature: A global setting now controls whether OTTO or custom SEO values take priority across the site
* Fix: Core infrastructure sweep — resolved deactivation data loss, wp-config fatals and media metadata corruption across the plugin
* Fix: SEO Health now credits titles and descriptions that OTTO has already applied instead of reporting them as missing
* Fix: Classic Editor post saves no longer discard persisted OTTO schema
* Fix: OTTO titles and descriptions containing curly quotes or dashes now save correctly instead of failing silently
* Fix: OTTO renders now keep third-party og:title and twitter:title instead of stripping them
* Fix: Sitemaps no longer include URLs that redirect elsewhere, whether the redirect comes from MetaSync, Rank Math or Yoast
* Fix: The Visual HTML Editor now refuses saves that cannot preserve the stored document, protecting landing pages and full-document templates
* Fix: Redirect destination and loop guards now apply on every write path, closing the gaps that allowed self-referencing and looping redirects
* Fix: Language Alternates no longer emit duplicate tags on WPML sites, always include a self-reference, and validate their entries
* Fix: The Instant Indexing service account file can now be saved, with clear upload confirmation and the ability to remove or reselect it
* Fix: Plugin updates no longer fatal on a stale admin class during a White Label import
* Improvement: SEO Health missing title and description filters are now optimized for large catalogues
* Improvement: SEO Health exclusion queries, counting and CSV export are optimized for sites with heavy post metadata
* Improvement: Frontend assets are now loaded only where they are needed, and duplicate WebPage schema nodes are removed
* Improvement: The third-party SEO plugin sync screen has been redesigned and now respects white-label branding
* Improvement: The duplicate Instant Indexing admin page has been removed and its functionality consolidated into Indexation Control
* Improvement: The duplicate Primary Category control has been removed from the MetaSync editor sidebar
* Improvement: The redirection list no longer repeats the match type in the From column
* Improvement: The Changes Log now distinguishes OTTO cleanup events from new SEO deployments, so log entries reflect what actually happened

= 2.6.26 =
* Fix: Yoast schema conflict handling no longer emits invalid JSON-LD on OTTO-covered pages
* Fix: Third-party SEO sync now reports success only when SEO data was actually written, preventing stale titles from being treated as current
* Fix: The Gutenberg SEO sidebar no longer uses OTTO suggestions as field values, so pages are not silently frozen out of OTTO
* Improvement: Breadcrumb settings are now managed from one dedicated settings page instead of duplicate controls
* Fix: News and video sitemaps now use consistent source ordering and regenerate news entries within the required freshness window
* Improvement: The Visual HTML Editor now bundles its own runtime, so it loads correctly for raw-HTML pages without relying on a CDN
* Fix: Redirection and 404 list filters no longer trigger a selected bulk action accidentally
* Fix: Open Graph opt-out now suppresses all matching MetaSync social output paths
* Fix: The Gutenberg SEO sidebar no longer shows a duplicate URL Slug field
* Fix: Social titles and descriptions no longer persist pre-filled post defaults, so renamed posts and edited excerpts update their social metadata correctly
* Security: White Label JSON imports no longer lock out the settings password recovery flow, so Forgot Password keeps working when a new whitelabel-settings.json is deployed

Older release notes are available in the CHANGELOG.md file included with the plugin.
