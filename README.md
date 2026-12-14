<div align="center">

<a href="https://arc.acemedia.ninja/">
<picture>
<source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/wiki/AceMedia/Ace-Redis-Cache/img/brand/arc-banner-dark.png">
<source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/wiki/AceMedia/Ace-Redis-Cache/img/brand/arc-banner-light.png">
<img alt="Ace Redis Cache: WordPress, answered from memory. A free Redis page cache and object cache for WordPress. No paid tier, no upsell." src="https://raw.githubusercontent.com/wiki/AceMedia/Ace-Redis-Cache/img/brand/arc-banner-dark.png" width="100%">
</picture>
</a>

# Ace Redis Cache

<a href="readme.txt"><img alt="Version 0.15.1" src="https://img.shields.io/badge/version-0.15.1-f39510?style=flat-square&labelColor=1b1d1e"></a>
<a href="https://wordpress.org/"><img alt="WordPress 5.0 or later" src="https://img.shields.io/badge/WordPress-5.0%2B-f39510?style=flat-square&labelColor=1b1d1e"></a>
<a href="https://www.php.net/"><img alt="PHP 7.4 to 8.6" src="https://img.shields.io/badge/PHP-7.4%20to%208.6-f39510?style=flat-square&labelColor=1b1d1e"></a>
<a href="https://github.com/AceMedia/Ace-Redis-Cache/wiki/Requirements-and-hosting"><img alt="Redis recommended" src="https://img.shields.io/badge/Redis-recommended-f39510?style=flat-square&labelColor=1b1d1e"></a>
<a href="LICENSE"><img alt="Licence GPLv2 or later" src="https://img.shields.io/badge/licence-GPLv2%2B-f39510?style=flat-square&labelColor=1b1d1e"></a>

**[Install](https://github.com/AceMedia/Ace-Redis-Cache/wiki/Installation)** · **[Manual](https://github.com/AceMedia/Ace-Redis-Cache/wiki)** · **[Troubleshooting](https://github.com/AceMedia/Ace-Redis-Cache/wiki/Troubleshooting)** · **[FAQ](https://github.com/AceMedia/Ace-Redis-Cache/wiki/FAQ)** · **[Website](https://arc.acemedia.ninja/)**

</div>

---

I wrote Ace Redis Cache for the sites I run, and I recommend Redis for both the page cache and the WordPress object cache. ARC can serve a finished page from Redis before WordPress loads and refresh it in the background when content changes. If your host doesn’t offer Redis and your site runs on a single server, ARC also supports APCu.

Everything is in the free plugin. There is no premium version, no licence key and no feature held back. No account and no telemetry either.

## One plugin, two caches, three ways a page comes back

| | What the visitor gets | What it costs you |
|---|---|---|
| **Hit** | The stored page, straight from Redis | Almost nothing. With early serve on, WordPress never boots. |
| **Stale** | The stored page, at once, while a new copy is built behind the scenes | One background render, however many visitors arrive |
| **Miss** | A freshly rendered page, which is then stored | One full render, helped by the object cache |

The **page cache** stores whole pages. The **object cache** stores the posts, terms, options and transients WordPress would otherwise fetch again on every request. Use either, or both.

## What’s new in 0.14.0

On standalone Redis and Sentinel primaries, bulk object reads collect outstanding keys into bounded batches after checking the request cache and local tier. The drop-in uses the existing read path for Redis Cluster, APCu and large transient values.

Groups registered with `wp_cache_add_non_persistent_groups()` stay in the current request, including on forced reads. When a flush overlaps background clean-up, the clean-up retains objects warmed in the new generation.

Theme developers can measure a public URL in Chromium and let ARC raise the priority of its existing responsive image on guest page-cache fills. Lens and the browser keep choosing the image format and size. See the [measurement and canary instructions](examples/measured-lcp-images.md).

The [archive benchmark](tests/benchmark-object-bulk-archive.sh) compares a full WordPress listing across two drop-ins. A separate [object prefetch experiment](tests/archive-prefetch/README.md) found that the standard category archive already fetched its terms in two batches. Predictive object prefetch remains a test fixture.

## What’s new in 0.13.1

In the Varnish settings, **Public edge fragments** controls assembly of registered public text. Existing token-configured sites keep their behaviour on upgrade. [Varnish setup](examples/public-fragments.md)

The [next-post browser benchmark](tests/navigation-benchmark/README.md) compares predicted hits and misses against WordPress's normal speculation rules. It records navigation timing and transferred bytes so an unused prefetch counts towards the cost.

## What changed in 0.13.0

- **Redis diagnostics.** Site Health and the status ability report Redis server hits, misses, memory, key counts and the circuit breaker. Administrators can set the object cache preference through the WordPress Abilities API.
- **Varnish.** A registered, context-independent dynamic block can keep its wrapper while Varnish refreshes its public text separately. [Configuration and example](examples/public-fragments.md)
- **Next-post prefetch.** Train an optional site model on aggregate post-to-post counts you already have. WordPress can prefetch one eligible link from a public post. ARC records no browsing history. [Training and evaluation](examples/navigation-predictions.md)
- **Image fallback.** With Lens 1.4.4, one Redis page can serve WebP or AVIF and a retained JPEG or PNG. The browser chooses its format. [Ace Image Enhancer](https://lens.acemedia.ninja/)

## What changed in 0.12.0

- **Compression.** Redis can keep a compressed copy while ARC delivers readable HTML to a browser that declines gzip or Brotli. ARC checks stored compressed data before replaying it.
- **Popular pages.** With cache warming enabled, you can separately switch on popularity prioritisation. It reserves up to a quarter of each batch, capped at ten slots, for eligible posts which already have aggregate views in Ace Popular Posts. The remaining slots keep the rest of the site moving through the queue.
- **Offline home page.** Enable **Offline home page** under **Caching** to show a short public message when a returning signed-out visitor loses their connection in a supported browser. It is off by default. ARC stores the message and icon, and leaves an existing web app in control.
- **Critical CSS.** A theme developer can build first-screen styles for an exact public page with one content-hashed stylesheet. A different page or an unmeasured screen size keeps the original stylesheet.
- **Varnish fragments.** Give small pieces of public text their own cache lifetime within a cached Varnish page. This requires a registered fragment and a matching proxy configuration. [Varnish integration guide](examples/public-fragments.md)

## Where it parts company with other page caches

**Signed-in visitors get cached pages too.** Most page caches stop at the login cookie. Switch this on and each visitor group shares its own stored copy, with the toolbar rendered fresh and every security token replaced for the person viewing. [Logged-in page cache](https://github.com/AceMedia/Ace-Redis-Cache/wiki/Logged-in-page-cache)

**Stale pages are served while they refresh.** An edit refreshes pages rather than wiping them. Visitors keep getting the stored copy while the replacement is built in the background, so nobody queues behind a rebuild. [Purging and refresh](https://github.com/AceMedia/Ace-Redis-Cache/wiki/Purging-and-refresh)

**Drop-ins that step aside.** If Redis cannot be reached or a read fails, the page renders normally and the cache stays out of the way. A cache fault should never become a white screen. [Drop-ins](https://github.com/AceMedia/Ace-Redis-Cache/wiki/Drop-ins)

**Choose how you run Redis.** Use a local Redis server, Redis Sentinel, a self-managed Redis Cluster or a managed Redis or Valkey endpoint. For Redis Cluster, enter seed nodes on the Connection tab and use database 0. Connection settings can live in `wp-config.php`, so they deploy with your code. [Requirements and hosting](https://github.com/AceMedia/Ace-Redis-Cache/wiki/Requirements-and-hosting)

## What is in the box

| | |
|---|---|
| **Live blocks** | Choose blocks to render fresh inside a cached page, with an optional short microcache |
| **Block cache** | Reuse the rendered HTML of expensive blocks (query loops, latest posts, product grids) with their scripts, styles and state |
| **WooCommerce awareness** | Basket, checkout and account pages are never cached. Anyone with something in their basket gets live pages. Catalogue changes trigger refreshes. |
| **Varnish support** | Every purge is mirrored to a Varnish in front of the site, with settings for up to ten servers, a test and a flush |
| **Edge caches** | Optional `Cache-Tag`, `Surrogate-Key` and `CDN-Cache-Control` headers, and an optional Cloudflare integration that purges the pages the plugin invalidates. All off by default. |
| **Cache warmer** | Check the next batch of pages on a schedule and queue missing pages for the background refresher. Off by default. |
| **Local memory tier for Redis** | Optionally keep autoloaded options in APCu for a few seconds to save a round trip to remote Redis. Off by default. |
| **Bounded object caching** | A size guard and a maximum lifetime keep stored objects in check. A flush is one counter increment, never a scan of the database. |
| **Minification and compression** | Optional HTML minification, Brotli or gzip for stored pages, and browser cache headers |
| **Diagnostics and WP-CLI** | A connection test, response headers that say what happened to each request, and commands for block cache figures and autoloaded options |
| **Multisite** | Network activate it and the settings live at network level |
| **No telemetry** | It talks to the Redis you configure, a Varnish you run, your own site when warming pages, and Cloudflare only if you switch that on. Nothing is sent to me. |

Optional layers stay off until you enable them.

## Shaped by very busy weekends

The caching behind Ace Redis Cache has been in production for four years: three as hand-written Redis code on the sites I look after, then as this plugin. Across the sites running it, it has answered more than 5.6 billion cache hits from Redis. On the busiest of them it has served 2.7 million requests in a single hour, about 770 every second, with a median response of one millisecond across that whole day, and its Redis has not evicted a key in fifteen months. It runs on managed Redis services as well as a Redis on the same machine. The figures are set out on the [Tested at scale](https://github.com/AceMedia/Ace-Redis-Cache/wiki/Tested-at-scale) page. Most of what is in the changelog came from something that happened under that traffic: a flush that blocked Redis, a purge that sent every visitor to a cold render, a cluster endpoint that refused a multi-key read. Each one was fixed in the plugin and stays fixed for everyone.

## What it needs

| Need | Detail |
|---|---|
| PHP | 7.4 is the oldest version supported. The newest, PHP 8.6, is supported too, along with everything in between. |
| WordPress | 5.0 or later for the object and transient caches. The page cache and HTML minification need WordPress 6.9 or later. The block cache needs 6.5 or later. |
| PHP Redis extension | `phpredis` (`ext-redis`). Required for the Redis back end. |
| A Redis server | Redis or Valkey that your web server can reach: on the same machine, on your network, or a managed service such as Amazon ElastiCache. Single servers, Sentinel, Redis Cluster and managed endpoints are supported. |
| Optional | PHP's Brotli or zlib extension, if you want stored pages compressed. |

Redis is the default back end and the one I recommend. Multiple web servers can share it, and restarting PHP leaves the cache in place. If your host does not offer Redis and your site runs on a single server, you can choose APCu under **Connection > Back end**. It uses that server’s memory and starts empty after PHP restarts. See [Requirements and hosting](https://github.com/AceMedia/Ace-Redis-Cache/wiki/Requirements-and-hosting).

## Image optimisation

In **Caching → Image optimisation**, ARC shows whether Ace Image Enhancer is active, installed or available to download. I can open its Media settings, activate the installed copy if I have permission, or get its release ZIP and upload it through WordPress. Image Enhancer handles the WebP or AVIF conversion. ARC handles the cached pages that reference those images. [Ace Image Enhancer](https://lens.acemedia.ninja/)

## Browser resource hints

On the Caching tab I can enable a preload for the local WOFF2 font that matches my block theme’s body text. WordPress 6.1 or later prints the hint. An existing font preload takes precedence. I can also list my HTTPS asset hosts in priority order. ARC adds a preconnect for up to two when WordPress has queued their assets. To measure the effect, clear the page cache, open a fresh browser session and compare the font request start and completion times in the Network panel.

## Installation

1. Put the plugin in `wp-content/plugins/` (clone this repository or upload a release zip) and activate it. On multisite, network activate it.
2. Open **Settings > Ace Redis Cache** (**Network Admin > Settings > Ace Redis Cache** on a network).
3. On the **Connection** tab enter the Redis host, port and password, and tick **TLS Encryption** if your server needs it.
4. Tick **Enable Cache** and save. The plugin tests the connection before enabling the cache. Once enabled, use **Test Connection** in the sidebar to run the test again.
5. On the **Caching** tab choose what to cache: the page cache, the object cache and the transient cache each have their own switch and lifetime.
6. Add `define('WP_CACHE', true);` to `wp-config.php` so WordPress loads the page cache drop-in.
7. Load a page twice while signed out and look for `X-AceRedisCache: HIT` on the second response. A page is stored the first time it is viewed.

The plugin installs and updates its two drop-ins itself: `wp-content/advanced-cache.php` when the page cache is on, and `wp-content/object-cache.php` when the transient cache is on. It never overwrites a drop-in that belongs to something else, and it leaves symlinks alone. If your deploy process builds `wp-content` from version control, copy both files from `assets/dropins/` as part of the deploy.

More detail: [Installation](https://github.com/AceMedia/Ace-Redis-Cache/wiki/Installation) and [Drop-ins](https://github.com/AceMedia/Ace-Redis-Cache/wiki/Drop-ins).

## Configuration

Everything is on the settings screen, in five tabs: Connection, Caching, Exclusions, WooCommerce (only when WooCommerce is active) and Diagnostics. The defaults that matter:

| Setting | Default |
|---|---|
| Enable Cache | off |
| Page cache | on once the cache is enabled, 3600 seconds |
| Stale-while-revalidate grace | 3600 seconds past the page lifetime |
| Object cache | off, 3600 seconds |
| Object cache maximum lifetime | 86400 seconds |
| Transient cache | off |
| Minification, compression, browser cache headers | off |
| Block cache | off, 12 hours |
| Logged-in page cache | off |
| Dynamic microcache | off, 10 seconds |

[![The v0.13.0 settings screen with Redis selected](https://raw.githubusercontent.com/wiki/AceMedia/Ace-Redis-Cache/img/settings/settings-connection.png)](https://github.com/AceMedia/Ace-Redis-Cache/wiki/Configuration-reference)

Every setting is listed in the [Configuration reference](https://github.com/AceMedia/Ace-Redis-Cache/wiki/Configuration-reference).

## wp-config constants

All optional. The drop-ins run before WordPress has read its settings, so anything they need early is a constant.

**Connection**

| Constant | What it does |
|---|---|
| `ACEREDIS_HOST`, `ACEREDIS_PORT`, `ACEREDIS_PASSWORD`, `ACEREDIS_USERNAME` | Redis address and sign in. Defaults: `127.0.0.1`, `6379`, none. These can also be set on the Connection tab, where a constant wins over the setting. The page cache drop-in reads Redis connection details before WordPress loads, so the settings screen prints the lines it needs. `WP_REDIS_HOST`, `WP_REDIS_PORT` and `WP_REDIS_PASSWORD` are read as fallbacks. |
| `ACEREDIS_PREFIX` | Object cache key prefix, to keep two installs on one Redis database apart. |
| `ACEREDIS_CLUSTER_NODES` | Comma-separated seed addresses for a self-managed Redis Cluster. Takes precedence over Sentinel and single-host settings. |
| `ACEREDIS_BACKEND` | Defaults to `redis`. Set to `apcu` only for a single-server site without Redis. |
| `ACEREDIS_LOCAL_TIER`, `ACEREDIS_LOCAL_TIER_TTL` | Enable the optional local copy of autoloaded options in front of Redis and set its lifetime (1 to 30 seconds, default 5). |
| `ACEREDIS_SENTINELS`, `ACEREDIS_SENTINEL_SERVICE`, `ACEREDIS_SENTINEL_PASSWORD` | Redis Sentinel: the sentinel addresses (separated by commas), the service name, and the sentinels' own password if they have one. The plugin asks the sentinels for the current primary each time it connects. |
| `ACEREDIS_SOCKET` | Unix socket path. Default `/var/run/redis/redis.sock`. A readable socket is tried before TCP. |
| `ACEREDIS_DB` | Redis database number for this site (default 0). Keeps the plugin and both drop-ins in the same database. |
| `ACEREDIS_USE_TLS` | Connect the object cache over TLS when settings are not readable. |
| `ACEREDIS_VERIFY_TLS` | Verify the server certificate on object cache TLS connections. |
| `ACEREDIS_TIMEOUT`, `ACEREDIS_READ_TIMEOUT` | Connect and read timeouts in seconds. Default 0.5 each. |
| `ACEREDIS_OP_TIMEOUT`, `ACEREDIS_MAX_RETRIES` | Time allowed per Redis operation (0.5) and attempts (2) inside the plugin. |
| `ACEREDIS_SKIP_CONNECTION_TEST` | `true` lets the settings be saved with the cache on without testing the connection first, for hosts where wp-admin cannot reach Redis but the front end can. |
| `ACEREDIS_DISABLED` | `true` is the emergency off switch: the plugin opens no Redis connection and registers no caching hooks, `object-cache.php` hands over to WordPress's own in-memory cache and `advanced-cache.php` returns at once. The settings screen still loads and says the switch is set. |
| `ACEREDIS_PAGE_HOST`, `ACEREDIS_PAGE_PORT`, `ACEREDIS_PAGE_PASSWORD`, `ACEREDIS_PAGE_USERNAME`, `ACEREDIS_PAGE_DB` | Point the page cache drop-in at a different Redis from the object cache. Use `'tls://host'` for TLS. |

**Page cache**

| Constant | What it does |
|---|---|
| `WP_CACHE` | WordPress's own switch. Must be `true` for `advanced-cache.php` to load. |
| `ACEREDIS_EARLY_SERVE` | `true` serves page cache hits from the drop-in, before WordPress boots. Without it the drop-in only reports what it would have done, in the `X-Ace-Early` header. |
| `ACEREDIS_EARLY_STALE` | `false` sends stale pages to WordPress instead of serving the stored copy from the drop-in. |
| `ACEREDIS_EARLY_STALE_BLOCKS` | `false` stops the drop-in filling live blocks from their older copies. |
| `ACEREDIS_EARLY_REFRESH_ADDR` | Address (for example `'127.0.0.1'`) background block and page renders are sent to, for sites behind a CDN or firewall that would turn the request away. |
| `ACEREDIS_EXIT_ON_HIT` | `false` lets WordPress carry on after a page cache hit. Default `true`. |
| `ACEREDIS_BLOCK_CACHE` | `true` or `false` overrides the block cache setting. |
| `ACEREDIS_VARNISH` | `true`, `false` or `'auto'`. Wins over the Varnish setting. |
| `ACEREDIS_VARNISH_HOST` | `'host:port'` of the Varnish to purge. Wins over the setting. Default `127.0.0.1:6081`. |
| `ACEREDIS_CLOUDFLARE_ZONE`, `ACEREDIS_CLOUDFLARE_TOKEN` | Your Cloudflare zone ID and API token, kept out of the database. |
| `ACEREDIS_HEALTH_COUNT` | `false` stops the drop-in counting hits for the Redis Health panel. |
| `ACEREDIS_CONDITIONAL` | `false` stops page cache hits answering `If-None-Match` and `If-Modified-Since` with `304 Not Modified`. |
| `ACEREDIS_BACKGROUND_LOCK` | Path of a lock file shared by every site on a server, so background page warming takes turns. Unset by default. |
| `ACEREDIS_DEBUG_TRACE` | `true` (with `WP_DEBUG`) writes the plugin's internal trace lines to debug.log. Off by default; real problems are logged under `WP_DEBUG` either way. |

**Object cache**

| Constant | What it does |
|---|---|
| `ACEREDIS_OC_BYPASS` | `true` turns the object cache off for the request. The emergency switch. |
| `ACEREDIS_OC_MAX_TTL` | Longest lifetime of any object cache key, in seconds. Wins over the setting. 0 turns the cap off. |
| `ACEREDIS_OC_MEMBER_READ` | Signed-in front-end requests read the shared object cache. Default on. |
| `ACEREDIS_OC_NOTOPTIONS_TTL` | Seconds the shared list of options that do not exist may live (default 600). 0 keeps the list per request. |
| `ACEREDIS_OC_PRELOAD` | Guest and signed-in page views read the entries recent pages used in a few batches instead of one at a time. Default on. |
| `ACEREDIS_OC_ADMIN_READ` | wp-admin screens read the shared object cache. Default off. |
| `ACEREDIS_OC_WC_READ` | Basket and checkout requests read the shared object cache. Default off. |
| `ACEREDIS_OC_SHARED_TRANSIENTS` | `false` stops transients being stored in Redis from signed-in and admin requests. |
| `ACEREDIS_OC_NO_PUBLIC_AJAX` | `true` treats anonymous `admin-ajax.php` requests as admin requests again. |
| `ACEREDIS_OC_FLUSH_ON_POST_CHANGE` | `true` brings back a full object cache flush on every post save. |
| `ACEREDIS_OC_PROF` | `true` records object cache timings for the Diagnostics tab. |
| `ACEREDIS_OC_SLOW_LOG`, `ACEREDIS_OC_SLOW_LOG_MS` | Log file path and threshold (default 1500 ms) for slow requests. |
| `ACEREDIS_FORCE_TRANSIENT_FLUSH` | `true` runs the transient flush that follows a post change in wp-admin requests too. |

The full list, with the filters that do the same job, is in [Constants and filters](https://github.com/AceMedia/Ace-Redis-Cache/wiki/Constants-and-filters).

## Response headers

| Header | Values |
|---|---|
| `X-AceRedisCache` | `HIT`, `HIT-COMPRESSED`, `HIT (advcache)`, `HIT (advcache, stale)`, `MISS`, or `BYPASS`. When a page was not cached the value ends with why, for example `BYPASS; reason=logged_in` or `MISS; reason=empty_main`. |
| `ETag` | Names the stored copy on a page cache hit. Send it back in `If-None-Match` for a `304 Not Modified` with no body. `Last-Modified` is added when Browser Cache Headers is on. |
| `Cache-Tag`, `Surrogate-Key` | Sent on cached pages when Cache tag headers is on: tags for the post, its type, terms and author, or for a listing the archive and each post shown. |
| `CDN-Cache-Control` | The shared lifetime, when that header is switched on. |
| `X-Ace-Early` | What the drop-in did before WordPress loaded: `HIT`, `HIT stale`, `MISS` with a reason (`no-connection`, `no-tokens`, `no-key`, `dynamic` and others) or `BYPASS` with a reason. Ends `; dark-launch` when `ACEREDIS_EARLY_SERVE` is not set. |
| `X-AceRedisCache-Variant` | The signed-in group a logged-in copy belongs to. |
| `X-AceRedisCache-Skip` | Why a signed-in response was not stored. |
| `X-Ace-Block-Cache` | `hit`, `miss`, `skip` or `live-<reason>` for each cached block type on the page. |
| `Cache-Control`, `Expires`, `Vary: Cookie` | Sent on hits when Browser Cache Headers is on. |

With "cache meta headers" switched on you also get `X-AceRedisCache-Age`, `Age`, `X-AceRedisCache-TTL-Remaining`, `X-AceRedisCache-Orig-TTL`, `X-AceRedisCache-Compression` and the `X-AceRedisCache-Dynamic-*` counters. See [Response headers](https://github.com/AceMedia/Ace-Redis-Cache/wiki/Response-headers).

Previews, Customizer changesets and editor requests with `?context=edit` reach WordPress even when early page caching is enabled. A site page flush also clears the Redis timestamps for those pages. Hot-file OPcache priming skips files already loaded or cached and resolves duplicate theme paths before compiling.

`BYPASS` reasons (the cache was not used): `logged_in`, `cookie`, `query_string`, `excluded_path`, `method`, `crawler`, `preview`, `private_response`, `donotcachepage`, `warming`, `redis_unavailable`, `outage_recovery`.

`MISS` reasons (rendered but not stored): `first_view`, `empty_main`, `empty_body`, `is_404`, `status_not_200`, `is_search`, `is_feed`, `protected_post`, `host_mismatch`, `ip_host`, `local_dev_asset_reference`, plus any a site adds with the `aceredis_page_store_block_reason` filter. Each one is explained in the plugin's readme.txt. Return false from the `aceredis_expose_bypass_reason` filter to leave reasons out.

To skip the page cache for one request, add `?aceredis_nocache=1`.

## WP-CLI

```bash
wp aceredis status
```

```bash
wp aceredis flush --pages
```

```bash
wp aceredis purge https://example.com/pricing/
```

```bash
wp aceredis warm https://example.com/news/
```

```bash
wp aceredis dropin install all
```

| Command | Does |
|---|---|
| `status [--format=json]` | Whether the cache is on, whether Redis answers, and the state of each drop-in. Exits with an error when the cache is on but Redis is not answering. |
| `flush [--pages] [--objects] [--blocks]` | Flushes this site's cached data. With no option, everything. |
| `purge <url>...` | Deletes the stored copies of pages |
| `warm status [--format=json]` | Shows the warmer settings, schedule and last run. |
| `warm run [--limit=<n>] [--now]` | Checks a batch and queues missing pages. Add `--now` to run the refresher immediately. |
| `warm [<url>...] [--mark-only]` | Refreshes pages in place. With no URL, the home page. |
| `dropin status\|install\|remove [object\|advanced\|all]` | Manages the plugin's own drop-ins |
| `enable [--skip-test]`, `disable` | Switches the cache on or off |
| `settings export [<file>] [--with-password]`, `settings import <file> [--dry-run]` | Copies settings between sites |
| `varnish status\|test\|flush [--format=json]` | Lists, tests and flushes the Varnish servers |
| `opcache status\|flush\|warm [--wait]` | Acts on the web server's OPcache, through a signed request to the site itself |
| `block-cache stats\|flush` | Block cache figures and flush |
| `autoload-top`, `trim-autoload --names=...` | Lists the largest autoloaded options, and stops named ones autoloading |

On multisite add `--url=` for the site you mean. See [WP-CLI](https://github.com/AceMedia/Ace-Redis-Cache/wiki/WP-CLI).

The plugin also reports to **Tools > Site Health**, the Diagnostics tab has Redis Health and OPcache panels, and settings can be exported and imported there.

On WordPress 6.9 and later the status, flush, purge and refresh operations are also registered as abilities, for users who can manage the cache. They are not offered to AI agents unless you add `add_filter( 'aceredis_abilities_expose_to_agents', '__return_true' );`.

## For developers

```php
// Refresh known pages in place, desktop and mobile copies.
aceredis_refresh_urls( array( home_url( '/news/' ) ) );

// Mark every cached page stale without deleting it (deploys, imports).
aceredis_soft_purge_page_cache();

// Delete one page's stored copies.
do_action( 'aceredis_cache_purge_url', home_url( '/news/' ) );

// Opt a custom route into the page cache before it prints anything.
do_action( 'aceredis_start_page_cache' );

// Keep an object cache group of your own in Redis.
if ( function_exists( 'aceredis_add_persistent_groups' ) ) {
	aceredis_add_persistent_groups( array( 'my_group' ) );
}
```

HTML rewrites that must survive a cache hit belong on WordPress's `wp_template_enhancement_output_buffer` filter, not in an output buffer of your own: the page is stored from that filter.

Filters cover page lifetimes (`aceredis_page_ttl`, `aceredis_page_grace`), key parts (`aceredis_cache_page_cache_key_parts`), URL exclusions (`aceredis_cache_excluded_urls`), which pages an edit refreshes (`aceredis_recache_urls`, `aceredis_post_invalidation_paths`), block cache profiles (`aceredis_block_cache_profiles`) and more. The list is in [Constants and filters](https://github.com/AceMedia/Ace-Redis-Cache/wiki/Constants-and-filters), and there are fifteen worked [hook examples](https://github.com/AceMedia/Ace-Redis-Cache/wiki/Hook-examples) to paste from.

## Building from source

```bash
npm ci
```

```bash
npm run build
```

Sources for the admin scripts and styles are in `assets/src`. `bin/build-release.py` builds the release zip. The PHP tests run with `phpunit -c phpunit.xml.dist`; the Redis-backed ones are skipped unless `ARC_TEST_REDIS=1` is set, and should only ever be pointed at a throwaway Redis.

## Getting help

- Read the [Troubleshooting](https://github.com/AceMedia/Ace-Redis-Cache/wiki/Troubleshooting) and [FAQ](https://github.com/AceMedia/Ace-Redis-Cache/wiki/FAQ) pages first. Most "it never says HIT" questions are answered there.
- Found a bug or want a feature? [Open an issue](https://github.com/AceMedia/Ace-Redis-Cache/issues). Include your PHP, WordPress and plugin versions, where Redis runs, and the response headers of the page in question.
- Questions and ideas are welcome in [Discussions](https://github.com/AceMedia/Ace-Redis-Cache/discussions).
- Please report a security problem to me privately, not in a public issue.

## Changelog

Every release is described in [`readme.txt`](readme.txt).

## Free. All of it.

GPLv2 or later, with nothing held back for a paid version. See [LICENSE](LICENSE).

<div align="center">

Written and maintained by Shane Rounce at <a href="https://acemedia.ninja">AceMedia</a>.

</div>
