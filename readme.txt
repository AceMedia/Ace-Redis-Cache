=== Ace Redis Cache ===
Contributors: shanerounce
Tags: cache, redis, performance, object cache, page cache
Requires at least: 5.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.10.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Smart Redis-powered caching with WordPress Block API support and configurable exclusions for any plugins.

== Description ==

High-performance full-page, block-aware and object caching layer for WordPress with dynamic placeholder expansion, micro-caching, intelligent minification, and Brotli/Gzip compression. Designed for edge-grade throughput while preserving dynamic user-facing fragments safely.

Includes a Redis object cache drop-in, an advanced-cache page cache drop-in, a block HTML cache with per-profile TTLs, Varnish ban integration, circuit-breaker reliability and AWS ElastiCache/Valkey TLS+SNI support.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install the zip from Plugins > Add New.
2. Activate it through the Plugins screen.
3. Configure it from the plugin's settings screen where one exists.

== Frequently Asked Questions ==

= Where do I report a bug or ask for a feature? =

Open an issue on the plugin's GitHub repository.

= What does clearing a URL remove? =

Clearing a URL with meaningful query parameters removes that exact normalised query, including its trailing-slash alternative. Tracking parameters are ignored. Clearing a clean path removes its recorded query variants too; clearing the clean root therefore includes plain-permalink variants such as `/?p=123`. A post edit uses the post's own recorded URLs to avoid clearing other plain-permalink posts unnecessarily.

The registry is scoped to the configured site and path, with up to 256 live variants per path. Expired members make room for new entries. If the registry is full or Redis cannot record a URL, that response is served live. No global Redis scan or database flush is needed. Related archive refreshes also invalidate recorded query variants; identifying additional related archives remains the site's existing hook/filter behaviour.

= What happens if the PHP Redis extension or the Redis server is missing? =

Nothing breaks. Without the extension, or with no server answering, every request is served uncached. The cache cannot be switched on until a connection test passes: saving the settings with the cache enabled, or with a new host, port, password or TLS setting, tries the connection first, and if it fails your previous settings stay and the message says what failed (extension missing, connection refused, authentication or timeout). The Test Connection button is unchanged. On a host where wp-admin cannot reach Redis but the front end can, add `define('ACEREDIS_SKIP_CONNECTION_TEST', true);` to wp-config.php.

= How do I switch everything off in an emergency? =

Add `define('ACEREDIS_DISABLED', true);` to wp-config.php. The plugin then opens no Redis connection and registers no caching hooks, object-cache.php hands over to WordPress's own in-memory cache, and advanced-cache.php returns at once. The settings screen still loads and says the off switch is set. Remove the line to switch back on.

= What happens to the drop-ins when I deactivate or delete the plugin? =

Deactivating removes object-cache.php and advanced-cache.php from wp-content, but only the copies that carry this plugin's signature: a drop-in that belongs to another plugin or to your host is never touched. On a multisite network they are removed when the plugin is deactivated for the network. Activating again puts them back as your saved settings ask. Deleting the plugin removes them too if they are still there. The plugin never writes the `WP_CACHE` line to wp-config.php, so if you added it yourself, take it out yourself.

= Why was a page not cached? =

The `X-AceRedisCache` response header says. A page served from the cache is `HIT`. Anything else carries one short reason, for example `BYPASS; reason=logged_in` or `MISS; reason=empty_main`. To leave the reason out, return false from the `aceredis_expose_bypass_reason` filter.

`BYPASS` means the cache was not used for this request:

* `logged_in`: a signed-in visitor (unless the signed-in page cache covers their group).
* `cookie`: a basket, session, comment author or protected post cookie.
* `query_string`: a query parameter that changes the response (basket actions, password reset, `?aceredis_nocache=1`).
* `excluded_path`: basket, checkout and account pages, sitemaps and any path a site excludes.
* `method`: not a GET request.
* `crawler`: a search crawler on a route the site renders differently for crawlers.
* `preview`: a preview or the Customizer.
* `private_response`: the response is marked private, no-store or no-cache.
* `donotcachepage`: a plugin set `DONOTCACHEPAGE` for this page.
* `warming`: the short pause after a post is saved.
* `redis_unavailable`: Redis, or the PHP Redis extension, could not be reached.
* `outage_recovery`: an invalidation was missed while Redis was down, so the stored pages are being cleared first.

`MISS` with a reason means the page was rendered but not stored:

* `first_view`: with the transient cache off, a page is stored on its second view.
* `empty_main`: the main content did not render.
* `empty_body`: the response had no body.
* `is_404`, `status_not_200`, `is_search`, `is_feed`: not a normal page.
* `protected_post`: a password protected or unpublished post.
* `host_mismatch`, `ip_host`: the request came in on an address that is not the site's own.
* `local_dev_asset_reference`: the page links to assets on a local development address.

A site's own `aceredis_page_store_block_reason` filter can add reasons of its own.

= Does a cached page answer conditional requests? =

Yes. Each page cache hit carries an `ETag` naming the stored copy. A request that sends it back in `If-None-Match` (or a matching `If-Modified-Since`) gets `304 Not Modified` with no body, from the drop-in and from WordPress alike, with the cache status header still present. `Last-Modified` is sent only when Browser Cache Headers is on. Signed-in copies and pages with live blocks always send the full page. `define('ACEREDIS_CONDITIONAL', false);` or the `aceredis_conditional_requests` filter switches it off.

= What happens if Redis goes down while I am editing? =

A delete or flush that cannot reach Redis leaves a small marker file in wp-content. The first request that reconnects flushes this site's own keys once (object cache and cached pages, never another site's or the whole server), then removes the marker, so the old entries cannot come back.

= My debug.log is full of Ace Redis Cache lines. =

From 0.10.4 the plugin's internal trace lines are only written when wp-config.php has `define('ACEREDIS_DEBUG_TRACE', true);` as well as `WP_DEBUG`. Real problems (a connection that failed, a value that could not be read) are still logged under `WP_DEBUG`.

= Which WP-CLI commands are there? =

* `wp aceredis status [--format=json]`: whether the cache is on, whether Redis answers, and the state of each drop-in. Exits with an error when the cache is on but Redis is not answering.
* `wp aceredis flush [--pages] [--objects] [--blocks]`: flush this site's cached data. With no option, everything.
* `wp aceredis purge <url>...`: delete the stored copies of one or more pages.
* `wp aceredis warm [<url>...] [--mark-only]`: refresh pages in place. With no URL, the home page.
* `wp aceredis dropin status|install|remove [object|advanced|all]`: manage the plugin's own drop-ins. A drop-in that belongs to something else is never touched.
* `wp aceredis enable [--skip-test]` and `wp aceredis disable`.
* `wp aceredis settings export [<file>] [--with-password]` and `wp aceredis settings import <file> [--dry-run]`.
* `wp aceredis block-cache stats|flush`, `wp aceredis autoload-top` and `wp aceredis trim-autoload --names=...`.

On multisite add `--url=` for the site you mean.

= Can I copy my settings to another site? =

Yes. On the Diagnostics tab, Export settings downloads a JSON file and Import settings reads one back; `wp aceredis settings export` and `import` do the same. The Redis password is left out unless you ask for it, and a file without one keeps the password the site already has. Only settings this version knows are imported. An import that would switch the cache on, or point it at another Redis, tests the connection first.

= Does it report to Site Health? =

Yes. Tools > Site Health has four tests: whether Redis answers, whether the drop-ins are installed and current (and `WP_CACHE` is set), whether OPcache is on and has room, and whether a cache invalidation is still waiting for Redis. The Info tab lists the plugin's settings, without the password.

= How do I keep my own cache group in Redis? =

The object cache keeps a fixed list of groups in Redis. From a plugin or mu-plugin, add yours once the object cache is running:

`if ( function_exists( 'aceredis_add_persistent_groups' ) ) { aceredis_add_persistent_groups( array( 'my_group' ) ); }`

`aceredis_add_write_through_groups()` does the same for groups whose writes must reach Redis from signed-in and editing requests too. Both exist only while this plugin's object-cache.php is the object cache, so keep the `function_exists()` check.

== Changelog ==

= 0.10.5 =
* New WP-CLI commands: `status`, `flush`, `purge`, `warm`, `dropin`, `enable`, `disable` and `settings export|import`. See the FAQ.
* Settings can be exported to a JSON file and imported on another site, from the Diagnostics tab or WP-CLI. The password is left out unless asked for.
* Site Health tests for the Redis connection, the drop-ins, OPcache and waiting invalidations, plus the plugin's settings on the Info tab.
* `aceredis_add_persistent_groups()` and `aceredis_add_write_through_groups()` let a plugin or mu-plugin keep its own object cache groups in Redis.
* On PHP 8.2 and later the Redis password is kept out of error stack traces.
* The changelog, comments and tests no longer point at particular sites.

= 0.10.4 =
* The cache can only be switched on once Redis answers. Saving with the cache enabled, or with a new host, port, password or TLS setting, tests the connection first; if it fails the previous settings stay and the message says what failed. `ACEREDIS_SKIP_CONNECTION_TEST` skips the test.
* New emergency off switch: `define('ACEREDIS_DISABLED', true);` in wp-config.php makes the plugin and both drop-ins stand aside for every request.
* If a delete or flush cannot reach Redis, the first request that reconnects flushes this site's keys once, so nothing stale comes back after an outage.
* Deactivating removes the plugin's own object-cache.php and advanced-cache.php (never another plugin's), activating puts them back, and deleting leaves no file behind.
* Page cache hits answer `If-None-Match` and `If-Modified-Since` with `304 Not Modified`, from the drop-in and from WordPress.
* The `X-AceRedisCache` header now says why a page was not cached, for example `BYPASS; reason=logged_in`. The reasons are listed in the FAQ; the `aceredis_expose_bypass_reason` filter leaves them out.
* A new site on the default theme now gets its home page cached. A short main area that holds real content (a heading, a paragraph, a list) counts as a rendered page; an empty one is still refused.
* Internal trace lines stay out of debug.log unless `ACEREDIS_DEBUG_TRACE` is set.
* The shared background lock file used when warming pages is now set with `ACEREDIS_BACKGROUND_LOCK` or the `aceredis_background_lock_file` filter.

= 0.10.3 =
* Fixed a fatal error on servers without the PHP Redis extension (`Class "Redis" not found`). With the extension missing the plugin now behaves as it does when no Redis server answers: every request is served uncached.

= 0.10.2 =
* When a background refresh stores a new copy of a page, clear that page in a Varnish in front of the site, so visitors get the refreshed copy without waiting for Varnish's own lifetime to run out.

= 0.10.1 =
* New `aceredis_refresh_urls()` function for other plugins: refresh a list of known pages in place, desktop and mobile, instead of marking the whole site stale.

= 0.10.0 =
* Every option, hook, function, constant, scheduled event and WP-CLI command now uses the single `aceredis` prefix. Constants set in wp-config.php are now `ACEREDIS_*`, and the WP-CLI commands are `wp aceredis ...`.
* Cached pages and objects already in Redis are unaffected.

= 0.9.11 =
* Keep cache-clear and sitemap-primer work budgets steady when the system clock changes.
* Preserve real-date freshness, expiry and continuation schedules, queue formats and PHP 7.4 support.

= 0.9.10 =
* Check complete managed Apache rule writes and preserve existing rules when publication fails.
* Report a saved setting separately from a failed rules update, including unchanged-setting retries.
* Keep SaveBar failure instructions visible and retryable in manual and automatic saves.
* Use the current plugin version for admin asset URLs so browsers load the updated save handling.

= 0.9.9 =
* Unreadable compressed entries now become cache misses, so a missing decoder or corrupt value triggers a fresh response instead of exposing compressed bytes. Healthy gzip/Brotli responses, ordinary strings, stored false and empty strings keep their existing behaviour.
* An unavailable root object class also becomes a cache miss. This does not validate every nested object graph.
* Compatibility checks cover PHP 8.6 and WordPress 7.1 while retaining PHP 7.4 support. Unit connection checks stay isolated from real Redis services.

= 0.9.8 =
* WooCommerce catalogue edits now recache what they change. Adding, renaming or deleting a product attribute, or changing one of its terms, recaches the whole site (every product, filter and comparison shows it); before, only the pages of the products you re-saved were refreshed, so a renamed attribute stayed on every other page until the cache was cleared by hand.
* With Composite Products, saving a product or variation (or a stock change) recaches every composite whose components offer it, including components that offer a whole category. Before, the composite's own page kept the old component options.
* These run in every request context, so wp-admin, REST and WP-CLI saves count. `aceredis_recache_on_edit` still turns them off.

= 0.9.7 =
* WP-Cron runs keep what they write to the object cache. Cron used to count as an update operation, so every cron run ignored Redis and deleted each key it wrote instead of storing it: whatever a scheduled job cached was thrown away at once and rebuilt by the next visitor. Plugin and theme updates still bypass the cache.

= 0.9.6 =
* The background block render no longer holds the worker that asked for it. That worker used to wait up to 20 seconds for the render to finish; it now hands the request over and lets go after 3 seconds, and the render ignores the disconnect and finishes on its own. On a small PHP-FPM pool with slow page builds, the held workers queued visitors' cache hits behind them.

= 0.9.5 =
* Pages with live blocks are served before WordPress boots on cluster-mode servers too (ElastiCache Serverless, for one). The drop-in read each block's copies with one MGET, which such a server refuses when the keys hash to different slots, and they always do, so every such page went to WordPress there. The copies are now read with one GET per key in a single pipeline.
* `ACEREDIS_EARLY_REFRESH_ADDR` (e.g. `'127.0.0.1'`) sends the background block render straight to this web server. Without it the render goes out by the site's public name, which a CDN or WAF in front of the site may turn away.

= 0.9.4 =
* A page with a live block no longer makes the first visitor after the block's microcache copy expires wait for WordPress to boot. WordPress keeps an older copy of each live block as well (ten minutes by default, filter `aceredis_dynamic_stale_ttl`); when only that one is left the page is served with it before WordPress boots, and once the visitor has their response the block is rendered again in the background. At most one background render per block every 20 seconds. Needs PHP-FPM and curl; without them, or with `ACEREDIS_EARLY_STALE_BLOCKS` defined false, such a request goes to WordPress as before.

= 0.9.3 =
* Pages with live blocks (a live scores ticker in the header, say) are served before WordPress boots whenever every live block has a microcache copy. The drop-in pastes the copies in itself, which was all a hit needed WordPress for, so these pages are as fresh as before without a full WordPress start. An expired copy still goes to WordPress, which renders the block and refills the microcache. On a site where the ticker is on every page, every hit used to boot WordPress.
* A page served before WordPress boots now sends the same browser cache headers as a WordPress hit (Cache-Control, Expires, Vary: Cookie) when the site has them switched on.

= 0.9.2 =
* With minification on, a page is stored once, as its minified copy. The original was also written beside it as a fallback that the read path only reached when the minified key was missing, and both expired together, so it was never served: it doubled every minifying site's page cache (half of one site's cache, 590 MB, on a full 3 GB Redis). An older original left from before the upgrade is removed when the page is next cached.

= 0.9.1 =
* Saving a post no longer flushes the whole object cache. The drop-in invalidates that post's own keys and the posts query stamp, and the broad page purge clears page and block caches only. Importers that save posts in a loop were moving the generation a dozen times a minute, dropping every transient each time and filling a shared Redis with dead generations. Sites that need the old flush can set ACEREDIS_OC_FLUSH_ON_POST_CHANGE or the aceredis_oc_flush_on_post_change filter; it is then held to one flush a minute per process, plus one at shutdown.
* Stale generations are purged a couple of minutes after a flush (at most once every ten minutes), not only daily.
* The stale purge reads the live generation from Redis instead of the process's memo, so a long cron run can no longer remove the current generation, and overlapping purges stand down.

= 0.9.0 =
* New setting, off by default: serve cached pages to logged-in users on the front end. Each group (administrators, editors, members who cannot edit, WooCommerce customers) has its own copy, apart from the guest copy; the toolbar is rendered fresh and every nonce is swapped for the viewer's own on each hit. Previews, the Customizer, POST requests and ?aceredis_nocache=1 always bypass, a copy is served only while fresh, and purges drop every variant.
* New settings for signed-in object cache reads: signed-in front-end pages (on, as before) and wp-admin screens (off) read the shared object cache without writing to it; on WooCommerce sites, basket and checkout reads too.
* New wp-admin query cache, off by default: core's uncached admin reads (month filters, custom field keys, media checks) plus aceredis_admin_cache_remember() / aceredis_admin_cache_bump() for plugins.

= 0.8.16 =
* Clear retained query variants when a clean page or related archive is invalidated. Exact query URLs remain targeted.
* Bound the per-site path registry and refuse unindexed stores; retire older unindexed page entries without flushing object caches.

= 0.8.15 =
* Never cache password-protected posts or responses marked private/no-store/no-cache; track cached singular URL variants for immediate privacy-change invalidation. A new page-key policy retires older cached HTML without flushing Redis or object data.
* Preserve foreign cache drop-ins and symlinks; atomically update ARC-owned files and retry failed upgrades.
* Keep object-cache flushes and OPcache invalidation inside the site's own data and private code.
* Use WordPress-managed admin assets and the WordPress 6.9 template enhancement buffer.
* Validate admin requests, restore valid AJAX capability checks and restrict operational REST status to administrators.
* Start new installations with caching disabled until configured, and allow activation without Redis.
* Document external connections and compatibility; exclude standalone diagnostics from release packages.

= 0.8.14 =
* A maximum TTL now caps every object cache write, explicit expiries included: set, add, set_multiple, incr/decr and the shared transient path all store for at most the cap. The default is 86400 seconds, so a plugin's week-long transient lives for a day and cold keys stop crowding the working set out of a shared Redis. Set it per site with the Object Cache Max TTL setting (`object_cache_max_ttl`, 0 turns it off, otherwise 60 to 2592000) or `ACEREDIS_OC_MAX_TTL` in wp-config, which wins. The generation counter key is exempt and keeps no TTL.
* A matching Page Cache Max TTL setting (`page_cache_max_ttl`) caps a page's Redis lifetime, fresh TTL plus stale-while-revalidate grace together. It is off (0) by default, since page TTLs are already short.

= 0.8.13 =
* Object cache keys written without an expiry now get a one day backstop TTL instead of seven days, so cold entries leave Redis within a day and the shared instance holds a smaller working set under its lower maxmemory.

= 0.8.12 =
* The object cache drop-in keys every value under a per-site generation number (`<namespace>v<gen>:`), held in Redis at `<namespace>gen`. A flush, including the one on publish, is now a single INCR instead of a SCAN of the whole Redis database: old keys are unreachable at once and expire by their TTL. Keys written with no expiry get the 7 day backstop, and `wp_cache_incr()`/`wp_cache_decr()` now set it too. A daily `aceredis_purge_stale_generations` cron UNLINKs superseded keys early. If the generation key cannot be read the drop-in falls back to the old key format and the SCAN flush. The key format changes, so the first request after the update starts from an empty object cache.

= 0.8.11 =
* The stale-while-revalidate check on a cached page hit reads the stored time, the freshness marker and the soft-purge epoch in one MGET (it falls back to separate reads if a cluster endpoint refuses MGET across slots).
* New `page_cache_ttl_jitter` setting (percent, 0 to 50, off by default) and `aceredis_page_ttl_jitter` filter: each stored page's fresh lifetime is cut by a random amount up to that percentage, so pages warmed together do not all refresh at once.
* The object cache drop-in fingerprints values for change detection with xxh128 where PHP has it, md5 otherwise.

= 0.8.10 =
* Page invalidation builds each path's keys once (the legacy unversioned keys were listed twice) and sends them as single-key UNLINKs in one pipelined round trip. The object cache flush and group flush UNLINK what SCAN finds in pipelined batches of 500. Servers older than Redis 4 get DEL instead. Every command still names one key, so cluster endpoints never see CROSSSLOT.

= 0.8.9 =
* Recognise a basket page as a WooCommerce cart route in the page and object cache guards.

= 0.8.8 =
* Render normally when a Redis page-cache read fails, and avoid further page-cache reads or writes during that request.

= 0.8.6 =
* Crawler bypass: the `aceredis_crawler_bypass` filter names search crawler user agents and the path prefixes where they are served live rather than from the page cache, in WordPress and in the pre-boot drop-in alike. Empty by default.

= 0.8.5 =
* Initial public release.

== Compatibility and external services ==

Full-page caching and standalone HTML minification require WordPress 6.9 or later. ARC uses WordPress's template enhancement buffer and never leaves its own response buffer open. On WordPress 5.0 to 6.8 pages render live; object and transient caches remain available. Block HTML caching requires the WordPress 6.5 Interactivity API; earlier versions render blocks live. Existing page-cache settings are retained for a later WordPress upgrade. Response compression is left to the web server for freshly rendered pages so other HTML filters receive HTML rather than compressed bytes.

Redis or Valkey is an administrator-configured cache service. ARC sends cache keys and the data being cached (which may include site content and WordPress object data) to the host and database you configure while caching is enabled. Install the PHP Redis extension before enabling a connection. No hosted Redis account is supplied or selected by this plugin. If using a hosted service, consult your chosen provider's terms and privacy policy before enabling it.

Optional Varnish integration sends purge requests containing site hosts and URL patterns when cached content changes. By default it detects a local proxy at 127.0.0.1:6081; an administrator can override that address with ACEREDIS_VARNISH_HOST or disable integration with ACEREDIS_VARNISH=false. No remote proxy is selected automatically. Same-site warming requests public URLs on this site's configured address when enabled; it does not send content to an ARC-operated service. ARC has no telemetry and unconfigured activation does not contact an external service.

JavaScript and CSS sources are included under assets/src. The source repository includes package.json and webpack.config.js for rebuilding the distributed assets with npm ci and npm run build.
