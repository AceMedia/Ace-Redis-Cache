=== Ace Redis Cache ===
Contributors: shanerounce
Tags: cache, redis, performance, object cache, page cache
Requires at least: 5.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.15.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Cache WordPress pages, blocks and objects in Redis, with configurable exclusions for plugins.

== Description ==

Redis is the default cache back end and the one I recommend. It keeps cached pages, rendered blocks and WordPress objects available across PHP restarts, and multiple web servers can share the same cache. You can use a single Redis server, Redis Sentinel or Redis Cluster.

Full-page caching supports dynamic placeholders, micro-caching, minification and Brotli/Gzip compression. If Redis is unavailable on your hosting plan and your site runs on a single server, you can select APCu in the plugin settings. Its cache starts empty after PHP restarts.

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
* `preview`: a preview, the Customizer or an editor request with `?context=edit`.
* `private_response`: the response is marked private, no-store or no-cache.
* `donotcachepage`: a plugin set `DONOTCACHEPAGE` for this page.
* `warming`: the short pause after a post is saved.
* `redis_unavailable`: Redis, or the PHP Redis extension, could not be reached.
* `outage_recovery`: an invalidation was missed while Redis was down, so the stored pages are being cleared first.

`MISS` with a reason means the page was rendered but not stored:

* `first_view`: the site has asked for pages to be stored on their second view (the `aceredis_enable_first_pass_skip` filter), or the post was saved a moment ago.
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

= My Redis server needs a username, a socket or a different database. How do I set that? =

Open the connection settings and fill in the username, the Unix socket path or the database number, then save. The plugin tests the connection first and tells you which part failed if it cannot connect. A key prefix can be set there too, to keep the object caches of two installs on one Redis database apart. The page cache drop-in runs before WordPress and cannot read the settings, so if you use the page cache add the matching constants to wp-config.php as well (`ACEREDIS_USERNAME`, `ACEREDIS_SOCKET`, `ACEREDIS_DB` and so on); the settings screen and Site Health list the exact lines. Any constant you define takes priority over the setting.

= What does the Redis Health panel tell me? =

It shows how often Redis finds what it is asked for, how much memory is used against the server's limit, how many keys Redis has had to evict, and which eviction policy is set. It warns you when the policy would refuse writes once memory is full or throw keys away at random, and when memory is nearly full or evictions are climbing. It also counts this site's cached pages in small background steps, so it never blocks Redis. Some managed Redis services do not allow the INFO or CONFIG commands. The panel then says those figures are not available and caching carries on as normal.

= Can I build critical CSS for a public page? =

Under Caching, Critical CSS is off by default. It is for static, cacheable guest templates with one local, immutable, content-hashed stylesheet in the active theme. It needs the WordPress response buffer used by the full page cache (WordPress 6.9 or later). Each enrolled HTML snapshot and its stylesheet must match the build. Pages without a matching build keep their ordinary stylesheet.

In your theme build environment, use Node and Playwright with the matching ARC source release. Save the complete, unmodified guest response as a UTF-8 HTML file. The linked stylesheet must have a name such as `main.SHA256.css`, with its real 64-character SHA-256 digest. Build the manifest with this command, replacing the filenames and viewport dimensions with your own:

`node bin/build-critical-css.cjs page.html main.SHA256.css /path/to/theme/arc-critical-css 390x844 1365x768`

The build compares first-screen pixels at every declared viewport before writing the manifest. It accepts two to six exact dimensions and one stylesheet, and rejects unverified inputs, including scripts, additional styles, images, web fonts, CSS imports and interactive selectors. For another viewport, an unavailable browser feature or a blocked loader, the original link loads normally. The full stylesheet always loads for the rest of the page.

Deploy the matching theme files and clear previously cached pages. Rebuild after changing the HTML, CSS or measured viewports. Keep older content-hashed CSS files while an old page can still be cached by WordPress, the browser or your CDN. To turn the feature off, untick it and clear cached copies. A visitor request never starts a browser or downloads a stylesheet on the server.

= Why does clearing OPcache from the command line not change my site? =

PHP on the command line keeps its own OPcache, separate from the one your web server uses. `wp aceredis opcache flush` and `wp aceredis opcache warm` therefore send a short-lived signed request to your own site, so the web server does the work. Turn on OPcache Helpers in the settings first. With that setting on, the plugin also drops changed files from OPcache after a plugin, theme, core or translation update, and the Diagnostics tab shows whether OPcache is full and which php.ini setting to raise. Only code inside this site is ever invalidated, so a shared copy of WordPress or another site's files are left alone.

= Does it work with Varnish? =

Yes. When a page is cleared from the page cache the same page is banned in Varnish, and clearing the whole cache bans the whole site. By default the plugin looks for Varnish on 127.0.0.1:6081 and does nothing if it is not there. On the Caching tab you can switch this on or off, add up to ten server addresses, run a test and flush Varnish; `wp aceredis varnish status|test|flush` does the same. Your Varnish must be configured to accept PURGE requests from the web server: the plugin never changes server configuration. The `ACEREDIS_VARNISH` and `ACEREDIS_VARNISH_HOST` constants in wp-config.php win over the settings.

= Can I purge my CDN or proxy by tag? =

Yes. Turn on Cache tag headers and every cached page is sent with `Cache-Tag` and `Surrogate-Key` headers naming the post, its type, its terms and its author, or for a listing the archive and each post it shows, plus one tag for the whole site. When a post changes, the plugin fires the `aceredis_cache_tags_invalidated` action with the tags for that post and the listings that may show it, so an integration can purge exactly those. Tags start with a short code for the site, so two sites behind one edge cache never share a tag. A separate switch sends `CDN-Cache-Control` with the shared lifetime. Both are off by default and neither contacts an outside service.

= Can I use Ace Image Enhancer with Redis? =

Yes. Under Caching, Image optimisation shows whether Ace Image Enhancer is active or installed. I can open its settings under Media, activate an installed copy, or follow the product link to get its ZIP and use WordPress's Upload Plugin screen. WordPress checks my permissions. Image Enhancer converts images to WebP or AVIF. ARC refreshes cached markup when the selected format or an existing image changes.

= How do I use browser resource hints? =

On the Caching tab, switch on Browser resource hints. On WordPress 6.1 or later with a block theme, I look for the local WOFF2 face matching the theme's default body font, style and weight. If the theme already preloads a font I leave that choice alone. For asset hosts, enter the HTTPS hostnames you approve, highest priority first. WordPress already supplies DNS hints for queued external assets. ARC adds a preconnect for up to two listed hosts that actually have assets queued on that page. Clear existing cached pages before comparing the browser Network waterfall on a fresh visit.

= Does the plugin clear Cloudflare's cache? =

Only if you ask it to. In the Cloudflare section of the Caching tab, switch the integration on and enter your zone ID and an API token that has the Cache Purge permission for that zone (add Zone Read if you want the Test button to confirm the zone). From then on, whenever the plugin invalidates pages it asks Cloudflare to purge the same URLs, or the same cache tags when cache tag headers are on, and a full clear purges everything Cloudflare holds for your hostname. It never purges the whole zone unless you allow it with a filter, because a zone can hold other sites. Nothing is sent to Cloudflare while the integration is switched off.

= Can AI agents manage the cache? =

On WordPress 6.9 and later the plugin registers four abilities: check the cache status, flush the cache, purge pages and refresh pages in place. Only users who can manage the plugin's settings can run them. They are not offered to AI agents unless you turn that on by adding `add_filter( 'aceredis_abilities_expose_to_agents', '__return_true' );` to your site. Even then each request must come from a user with permission to manage the cache, and the Redis host and port are never included in the status report.

= Does it work with Redis Sentinel? =

Yes, from 0.10.8. On the Connection tab enter your sentinels (one host:port per line) and the service name they know the primary by. The plugin then asks the sentinels which server is the primary each time it connects, and connects to that, so the host and port fields are not used. After a failover the next request finds the new primary by itself, and `wp aceredis status` shows which server is the primary and when that last changed. If no sentinel can name a primary the site carries on uncached, as it does when Redis is unreachable. The page cache drop-in runs before WordPress and cannot read the settings, so with the page cache on also add `ACEREDIS_SENTINELS` (addresses separated by commas) and `ACEREDIS_SENTINEL_SERVICE` to wp-config.php; the settings screen and Site Health print the exact lines. If the sentinels have a password of their own, define `ACEREDIS_SENTINEL_PASSWORD`. The Redis username and password settings are still the Redis server's own. Sentinel is not combined with `ACEREDIS_PAGE_HOST`.

= Does it work with Redis Cluster? =

It works with managed services that present a cluster behind a single address, because every command the plugin sends names one key. A self-managed cluster, where the client has to follow redirects between nodes, is supported from 0.11.0: list some of its nodes in the Redis Cluster nodes setting.

= Can ARC warm popular posts or refresh part of a Varnish page? =

Under Cache warming, enable the popularity option to reserve up to ten slots for eligible posts with aggregate views from Ace Popular Posts. The rest of the batch continues through the site's usual list. If recent demand is a poor guide to future traffic, leave the option off. To see how many ranked URLs a run checked, use `wp aceredis warm status --format=json` and look for `last.popular_checked`.

Varnish users can register a public text fragment such as shop opening hours. Varnish can then refresh the hours while retaining the page around them. The [integration guide and example VCL](https://github.com/AceMedia/Ace-Redis-Cache/blob/v0.12.0/examples/public-fragments.md) explain the origin token, per-fragment lifetimes and invalidation. Personalised content stays outside this integration.

= Can I show a message when the home page is offline? =

Under Caching, enable Offline home page and enter a short public message. Visit the public home page over HTTPS while online to install its service worker. On browsers with cookie-store support, a signed-out return to that same address can then show the offline message if the network fails. The offline screen and its icon are the only items stored. Public articles, account pages, basket contents and form submissions stay on the network.

An existing application manifest or overlapping service worker takes priority. If a custom web app registers its own worker elsewhere in the same path, return true from the aceredis_offline_provider_active filter. On multisite, list the site IDs that should opt in. Each site uses its own scope and cache. The root of a path-based network is excluded so its worker cannot control sibling sites. Turning the setting off retires ARC’s registration on the next browser update or online home-page status check. Existing offline browsers need to reconnect to receive the change.

== Changelog ==

= 0.15.3 =
* HTML minification no longer deletes a line break inside a tag: one inside a quoted attribute value is kept as a character reference, so a description written over several lines no longer has its lines run together, and one between two attributes becomes a space.
* Clear old object cache copies after a burst of flushes: each flush is now counted in Redis, and the next cron request queues the clean-up if any are waiting. Before, a flush only queued it from the process that made it, so flushes from processes that end early could leave old copies filling Redis until they expired.
* Drop the site's loaded-on-every-request options from Redis as soon as its object cache is flushed, instead of leaving the old copy until the clean-up. On a site with large autoloaded options, a fast run of flushes left one large copy per flush and could fill Redis within minutes.
* Log one line when a site's object cache is flushed 50 times without a clean-up, naming the request and the code that asked for the flush, so the cause of a flush storm can be found.

= 0.15.2 =
* Stop log-in page and admin requests emptying the shared object cache: these requests cannot read Redis, and each entry they loaded from the database used to delete the stored copy, about a hundred keys per request on a busy site. The stored copy is now compared first and kept when it is the same; a copy that differs is still removed.
* Keep the "last changed" stamps steady: requests that cannot read Redis may now read these stamps, so WordPress no longer makes a new one on each of them and query caches keyed on the stamp stay valid until content really changes.

= 0.15.1 =
* Refresh edited pages behind a CDN or firewall: background page renders now use ACEREDIS_EARLY_REFRESH_ADDR too. Without it a firewall could turn them away, so a page changed by an edit, or by saving a synced pattern it shows, kept its old copy.

= 0.15.0 =
* Read ahead on page views: the object cache remembers which entries each section of the site uses and fetches them in a few batches instead of one at a time. A busy front page went from 533 Redis commands to 37. Standalone Redis and Sentinel primaries only. Define ACEREDIS_OC_PRELOAD as false to turn it off.
* Share WordPress's list of options that do not exist between requests, so pages no longer query the database for each one. Adding an option retires the list at once, and it lives for 10 minutes at most. ACEREDIS_OC_NOTOPTIONS_TTL changes that; 0 turns sharing off.
* Serve cached attachments to guests instead of querying and rewriting each one on every page.
* Answer a repeated add from memory when the request already holds the entry.
* Fall back to pipelined reads when a clustered endpoint refuses a multi-key read.

= 0.14.1 =
* Keep the page cache when a new image is uploaded alongside Ace Image Enhancer. Only a change to an existing image, a deleted image or a format change now retires cached pages.
* Remove pages from a superseded image revision from Redis shortly after the revision changes, instead of leaving them until they expire.

= 0.14.0 =
* Batch eligible WordPress object reads on standalone Redis and Sentinel primaries. Redis Cluster, APCu and larger transient values retain their existing read paths.
* Honour groups registered as non-persistent for single and bulk reads, writes and group flushes.
* Keep freshly warmed objects when a flush overlaps background clean-up of older cache generations.
* Let themes opt in to prioritising a measured LCP image on guest page-cache fills. The source checkout includes the browser measurement tool. Existing responsive image sources and Lens formats are preserved.
* Add a reproducible public archive prefetch benchmark to the source repository. The reference archive already loads its terms in two batches, so predictive object prefetch remains an experiment.

= 0.13.1 =
* Switch public edge fragments on or off in the Varnish settings. Existing token-configured sites retain their previous behaviour until the setting is saved.
* Compare next-post prefetch against WordPress's normal behaviour using a repeatable browser benchmark in the source repository. The benchmark measures navigation time and bytes transferred for correct and missed predictions.

= 0.13.0 =
* Report Redis server cache hits, misses, memory, keys and circuit-breaker state through Site Health and the status ability.
* Add a privileged ability to set the object cache preference. Keep admin-bar assets during production builds.
* Recognise registered dynamic blocks with context-independent public text for Varnish fragments.
* Optionally prefetch one likely next-post link using locally supplied aggregate counts and native WordPress speculation rules.
* Pair with Lens 1.4.4 for responsive WebP or AVIF with retained originals in the same cached page.

= 0.12.0 =
* ARC respects gzip and Brotli refusals in the browser's Accept-Encoding header. WordPress and early cache hits validate compressed page data before sending it. ARC preserves existing Vary fields.
* When Ace Popular Posts is available, the warmer can use its existing aggregate rankings for up to a quarter of each batch, capped at ten eligible pages. ARC collects no visitor histories. This option is off by default.
* An optional offline home page offers a short public message to returning signed-out visitors in supported browsers. It stores the offline screen and icon. It respects existing web apps and requires explicit site IDs on multisite.
* Theme developers can build critical CSS for an exact guest page and measured viewport. It requires one immutable local stylesheet, uses the ordinary link when a build does not match, and is off by default.
* Varnish can assemble explicitly registered public text fragments with individual lifetimes. It requires matching origin and Varnish configuration. Direct visitors receive the inline text.

= 0.11.1 =
* The Caching tab recognises Ace Image Enhancer and offers the appropriate settings, activation or download link. Its image conversion can now work alongside ARC's page cache.
* I added optional browser resource hints. ARC can preload the theme's local body font and prioritise connections to two approved HTTPS asset hosts. The feature is off by default.
* A site page flush now removes the stored page timestamps alongside the pages, including after a Redis outage.
* I now bypass the early page cache for previews, Customizer changesets and editor requests with `?context=edit`. The same editor rule applies after WordPress loads.
* When I prime OPcache, the plugin skips files PHP has already loaded, cached files and duplicate paths to the same file. The REST response lists the files it actually compiled.

= 0.11.0 =
* Redis is now optional. A site without Redis can cache in the server's own memory with APCu, chosen on the settings screen or offered when no Redis answers at set-up. It works on one server only and starts empty after PHP restarts, so Redis is still what I recommend.
* Redis Cluster support. List some of the cluster's nodes in the new Redis Cluster nodes setting, or in `ACEREDIS_CLUSTER_NODES` in wp-config.php, and the plugin, the object cache and the page cache all use the cluster. Status and Site Health show every primary and treat the cluster as down while any primary is.
* New: an optional local memory tier that keeps the autoloaded options in APCu for a few seconds. It is off by default and only pays when Redis is on another server or the autoloaded options are large.
* The settings screen has a new look, with quick actions in the sidebar: Clear Block Cache, Test Connection and Refresh OPcache. It uses the Press Start 2P font by Cody Boisclair (SIL Open Font License 1.1), bundled with the plugin.
* New: an optional cache warmer, off by default. When I switch it on under Cache warming, it checks the next forty pages every ten minutes (home, archives, terms, then the newest posts) and queues the ones that are not stored for the background refresher. It stands down above a load limit or when the `aceredis_warm_paused` filter says so, and the list of pages can be changed with `aceredis_warm_urls`. `wp aceredis warm status` and `wp aceredis warm run` show it and drive it.
* Wording: the settings screen, the REST field descriptions and this file say security token throughout.

= 0.10.8 =
* Redis Sentinel support. Give the plugin your sentinels and the service name and it asks them for the current primary whenever it connects, in the plugin and in both drop-ins, and finds the new primary by itself after a failover. New settings on the Connection tab, and `ACEREDIS_SENTINELS`, `ACEREDIS_SENTINEL_SERVICE` and `ACEREDIS_SENTINEL_PASSWORD` constants. The connection test says when no sentinel could name a primary, and `wp aceredis status` shows which server is the primary and when it last changed.

= 0.10.7 =
* Code review pass for the WordPress.org plugin checks: every place the plugin reads the request is either sanitised or carries a note saying why it is read as it is, and the page cache drop-in no longer leaves its working variables behind as globals. No change to what is cached or how.
* The background refresh queue only ever takes this site's own address, so a request arriving under another host name cannot add that name to it.
* The slow request log strips control characters from the values it records.
* On a page the drop-in passes on to WordPress, its Redis connection is closed straight away instead of staying open for the rest of the request.

= 0.10.6 =
* A page is now stored the first time it is viewed, so the second view is a hit. Before, with the transient cache off, a page was only stored on its second view. Return true from the `aceredis_enable_first_pass_skip` filter for the old behaviour.
* New connection settings: Redis ACL username, Unix socket path, database number and an object cache key prefix. The connection test and the test run on save use all of them and say whether the socket, the sign in or the database was the part that failed. New `ACEREDIS_USERNAME` and `ACEREDIS_PREFIX` constants; constants still win over settings.
* New Redis Health panel on the Diagnostics tab: hit ratios, memory against the server's limit, evicted keys, the eviction policy with a plain warning when it is unsuitable for a cache, and this site's page count, counted in the background with SCAN.
* OPcache, behind the existing OPcache Helpers setting: a health panel with plain advice, automatic invalidation of changed files after plugin, theme, core and translation updates, a background warm of the active theme and plugins, and `wp aceredis opcache status|flush|warm`, which act on the web server's OPcache.
* Varnish now has settings: on, off or automatic, one or more servers, a test, the last purge result for each server and a flush, on the settings screen and as `wp aceredis varnish status|test|flush`.
* Optional edge cache headers, off by default: `CDN-Cache-Control`, and `Cache-Tag` and `Surrogate-Key` headers on every cached page, with the tags for a changed post passed to the new `aceredis_cache_tags_invalidated` action.
* Optional Cloudflare integration, off by default. With your own API token and zone ID, pages the plugin invalidates are also purged at Cloudflare after the response has been sent. A full clear purges your hostname only. See External services below.
* On WordPress 6.9 and later the cache status, flush, purge and refresh operations are registered as abilities.
* After an update or a deploy the plugin now refreshes its own drop-ins on the first request of any kind. Before, they stayed on the previous version until an administrator visited wp-admin.
* The `aceredis_dynamic_block_patterns` filter now runs when the Block Exclusions setting is empty, so a block can be kept live from code alone.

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
* `ACEREDIS_EARLY_REFRESH_ADDR` (e.g. `'127.0.0.1'`) sends the background block and page renders straight to this web server. Without it the render goes out by the site's public name, which a CDN or WAF in front of the site may turn away.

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
* New setting, off by default: serve cached pages to logged-in users on the front end. Each group (administrators, editors, members who cannot edit, WooCommerce customers) has its own copy, apart from the guest copy; the toolbar is rendered fresh and every security token is swapped for the viewer's own on each hit. Previews, the Customizer, POST requests and ?aceredis_nocache=1 always bypass, a copy is served only while fresh, and purges drop every variant.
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

Cloudflare (optional, off by default). This plugin can ask Cloudflare to clear its cached copies of your pages when the plugin clears its own. Nothing is sent to Cloudflare unless you switch the integration on in the settings and supply your own API token and zone ID. When it is switched on, the plugin sends requests to the Cloudflare API at https://api.cloudflare.com/client/v4/. When pages are invalidated (for example when a post is published, updated or deleted) it sends your zone ID, your API token and the list of page URLs on your site that were invalidated, or the cache tags that were invalidated if cache tag headers are switched on. When the whole page cache is cleared it sends your zone ID, your API token and your site's hostname, so Cloudflare clears what it holds for that hostname; it never asks Cloudflare to clear the whole zone unless you allow that with the `aceredis_cloudflare_allow_purge_everything` filter. When you press the Test button it sends your zone ID and your API token in two read-only requests that check the zone and the token. The requests are sent from your server after the page has been delivered. No visitor data, cookies, personal data or page content are sent. The token is stored in your site's database with the other plugin settings, or you can keep it out of the database by defining `ACEREDIS_CLOUDFLARE_TOKEN` and `ACEREDIS_CLOUDFLARE_ZONE` in wp-config.php. This service is provided by Cloudflare, Inc.: terms of service https://www.cloudflare.com/terms/ and privacy policy https://www.cloudflare.com/privacypolicy/.

OPcache command line commands send a signed request to this site's own address, so that the web server acts on its own OPcache. Nothing is sent anywhere else.

JavaScript and CSS sources are included under assets/src. The [source for this release](https://github.com/AceMedia/Ace-Redis-Cache/tree/v0.15.3) includes package.json and webpack.config.js for rebuilding the distributed assets with npm ci and npm run build.
