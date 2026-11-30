<?php
/**
 * Ace Redis Cache advanced-cache drop-in.
 *
 * Install to WP_CONTENT_DIR/advanced-cache.php and set WP_CACHE=true.
 * Serves Redis page-cache hits before full WordPress bootstrap.
 */

if (!defined('ABSPATH')) {
    return;
}

// Emergency off switch: define('ACEREDIS_DISABLED', true) in wp-config.php.
if (defined('ACEREDIS_DISABLED') && ACEREDIS_DISABLED) {
    return;
}

// aceredis-source-only:start
// Sites set these in wp-config.php under the names used before 0.10.0.
foreach (array('ACE_FORCE_TRANSIENT_FLUSH', 'ACE_OC_ADMIN_CACHE_SUSPENDED', 'ACE_OC_ADMIN_READ', 'ACE_OC_BYPASS', 'ACE_OC_FLUSHDB_ON_SAVE', 'ACE_OC_FLUSH_ON_POST_CHANGE', 'ACE_OC_MAX_TTL', 'ACE_OC_MEMBER_READ', 'ACE_OC_NO_PUBLIC_AJAX', 'ACE_OC_PROF', 'ACE_OC_RUNTIME_ONLY', 'ACE_OC_SHARED_TRANSIENTS', 'ACE_OC_SLOW_LOG', 'ACE_OC_SLOW_LOG_MS', 'ACE_OC_WC_READ', 'ACE_RC_BLOCK_CACHE', 'ACE_RC_EXIT_ON_HIT', 'ACE_RC_VARNISH', 'ACE_RC_VARNISH_HOST', 'ACE_REDIS_DB', 'ACE_REDIS_EARLY_REFRESH_ADDR', 'ACE_REDIS_EARLY_SERVE', 'ACE_REDIS_EARLY_STALE', 'ACE_REDIS_EARLY_STALE_BLOCKS', 'ACE_REDIS_HOST', 'ACE_REDIS_MAX_RETRIES', 'ACE_REDIS_OP_TIMEOUT', 'ACE_REDIS_PAGE_DB', 'ACE_REDIS_PAGE_HOST', 'ACE_REDIS_PAGE_PASSWORD', 'ACE_REDIS_PAGE_PORT', 'ACE_REDIS_PASSWORD', 'ACE_REDIS_PORT', 'ACE_REDIS_READ_TIMEOUT', 'ACE_REDIS_SOCKET', 'ACE_REDIS_TIMEOUT', 'ACE_REDIS_USE_TLS', 'ACE_REDIS_VERIFY_TLS') as $aceredis_old) {
    $aceredis_new = 'ACEREDIS_' . substr($aceredis_old, 0 === strpos($aceredis_old, 'ACE_REDIS_') ? 10 : (0 === strpos($aceredis_old, 'ACE_OC_') ? 4 : (0 === strpos($aceredis_old, 'ACE_RC_') ? 7 : 4)));
    if (defined($aceredis_old) && !defined($aceredis_new)) { define($aceredis_new, constant($aceredis_old)); }
}
unset($aceredis_old, $aceredis_new);
// aceredis-source-only:end

// Older WordPress versions use live page rendering; never replay an old stored page.
if (empty($GLOBALS['wp_version']) || version_compare($GLOBALS['wp_version'], '6.9', '<')) return;

if (php_sapi_name() === 'cli') {
    return;
}

if (!function_exists('aceredis_sentinel_list')) {
    /**
     * Sentinel addresses from a constant or setting (one per line, or separated by commas) as
     * valid, unique "host:port" strings. The same code as Sentinel::parse() in the plugin.
     */
    function aceredis_sentinel_list($raw) {
        // aceredis-sentinel-parse:start
        if (is_array($raw)) {
            $raw = implode("\n", array_filter($raw, 'is_scalar'));
        }
        $out = [];
        foreach (preg_split('/[\s,;]+/', is_scalar($raw) ? (string) $raw : '') as $entry) {
            $entry = trim((string) $entry);
            if ($entry === '') {
                continue;
            }
            if (preg_match('/^\[([0-9A-Fa-f:]+)\](?::(\d{1,5}))?$/', $entry, $m)) {
                $host = '[' . strtolower($m[1]) . ']';
            } elseif (preg_match('/^([A-Za-z0-9._-]+)(?::(\d{1,5}))?$/', $entry, $m)) {
                $host = strtolower($m[1]);
            } else {
                continue;
            }
            // A sentinel listens on 26379 unless told otherwise.
            $port = isset($m[2]) ? (int) $m[2] : 26379;
            if ($port < 1 || $port > 65535) {
                continue;
            }
            $out[$host . ':' . $port] = true;
            // Ten sentinels are plenty; more only slows a request down when they are all unreachable.
            if (count($out) >= 10) {
                break;
            }
        }
        return array_keys($out);
        // aceredis-sentinel-parse:end
    }
}

if (!function_exists('aceredis_sentinel_primary')) {
    /**
     * Ask Redis Sentinel which server is the primary of a service: host and port, or null.
     * The same code as Sentinel::primary() in the plugin, which cannot be loaded this early.
     */
    function aceredis_sentinel_primary(array $sentinels, $service, $timeout = 0.5, $password = '') {
        // aceredis-sentinel-primary:start
        if (!class_exists('Redis', false) || $service === '') {
            return null;
        }
        foreach ($sentinels as $sentinel) {
            $cut = strrpos((string) $sentinel, ':');
            if ($cut === false) {
                continue;
            }
            $sentinel_host = trim(substr((string) $sentinel, 0, $cut), '[]');
            $sentinel_port = (int) substr((string) $sentinel, $cut + 1);
            $client = null;
            try {
                $client = new \Redis();
                if (!@$client->connect($sentinel_host, $sentinel_port, (float) $timeout, null, 0, (float) $timeout)) {
                    continue;
                }
                if ((string) $password !== '') {
                    @$client->auth((string) $password);
                }
                $answer = $client->rawCommand('SENTINEL', 'get-master-addr-by-name', (string) $service);
                if (is_array($answer) && count($answer) >= 2 && is_string($answer[0]) && $answer[0] !== '' && (int) $answer[1] > 0) {
                    return [$answer[0], (int) $answer[1]];
                }
            } catch (\Throwable $e) {
                // This sentinel cannot help: ask the next one.
            } finally {
                if ($client) {
                    try { $client->close(); } catch (\Throwable $e) {}
                }
            }
        }
        return null;
        // aceredis-sentinel-primary:end
    }
}

// Everything below runs inside a function so that none of its variables are left in the global scope.
(static function () {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Runs before WordPress loads its sanitising functions; only compared against fixed values.
    if ($method !== 'GET' && $method !== 'HEAD') {
        return;
    }

    $request_uri = $_SERVER['REQUEST_URI'] ?? '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Runs before WordPress loads its sanitising functions; only matched against patterns and used to build the lookup key.
    if ($request_uri === '') {
        $request_uri = '/';
    }

    // The opt-in assistant preview includes a short-lived signed grant in the
    // rendered page. It must reach WordPress, never an early Redis page-cache hit.
    // The plugin separately limits the preview to the main site's homepage.
    $beta_path = parse_url($request_uri, PHP_URL_PATH); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Drop-in runs before wp_parse_url is available.
    if ($beta_path === '/' && array_key_exists('beta', $_GET) && is_scalar($_GET['beta']) && in_array((string) $_GET['beta'], ['', '1'], true)) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Anonymous page views carry no nonce; the query string is only tested to decide whether the page may come from the cache.
        return;
    }

    if (preg_match('#/(wp-login\.php|wp-admin(?:/|$)|xmlrpc\.php|wp-cron\.php)#i', $request_uri)) {
        return;
    }

    // From here on the request is a front-end page. When it is handed to WordPress uncached, say
    // why in the response header (same wording as the plugin, which may replace it with its own
    // answer for the page it then renders).
    $aceredis_bypass = function ($reason) {
        if (!headers_sent()) {
            header('X-AceRedisCache: BYPASS; reason=' . $reason);
        }
    };

    // Primers and refreshers must reach WordPress so it re-renders and re-stores the page.
    if (!empty($_SERVER['HTTP_X_ACEREDIS_PRIME']) || !empty($_SERVER['HTTP_X_ACEREDIS_SITEMAP_PRIME']) || !empty($_SERVER['HTTP_X_ACEREDIS_REFRESH'])) {
        return;
    }

    // So must the request this file makes for itself after serving a live block's older copy (see
    // "stale blocks" below): WordPress serves the stored page as usual, renders the expired block and
    // refills its microcache.
    if (!empty($_SERVER['HTTP_X_ACEREDIS_DYN'])) {
        // The requesting worker stops waiting after a few seconds (see the refresh below) so it is
        // free for visitors again; this render carries on and refills the block regardless.
        ignore_user_abort(true);
        return;
    }

    // LOGGED_IN_COOKIE is NOT defined this early (wp-settings defines cookie constants
    // after advanced-cache loads), so a constant-gated check is dead code — which served
    // cached guest pages to logged-in users the moment early-serve went live. Match the
    // literal WP auth-cookie prefixes instead; they are stable across WP versions.
    if (!empty($_COOKIE)) {
        foreach (array_keys($_COOKIE) as $cookie_name) {
            if (preg_match('/^(wordpress_logged_in_|wordpress_sec_|wordpressuser_)/', (string) $cookie_name)) {
                $aceredis_bypass('logged_in');
                return;
            }
            if (preg_match('/^(wp-postpass_|comment_author_)/', (string) $cookie_name)) {
                $aceredis_bypass('cookie');
                return;
            }
        }
    }

    if (isset($_COOKIE['woocommerce_cart_hash']) && $_COOKIE['woocommerce_cart_hash'] !== '') {
        $aceredis_bypass('cookie');
        return;
    }

    if (isset($_COOKIE['woocommerce_items_in_cart']) && $_COOKIE['woocommerce_items_in_cart'] !== '') {
        $aceredis_bypass('cookie');
        return;
    }

    foreach (array_keys($_COOKIE) as $cookie_name) {
        if (strpos((string) $cookie_name, 'wp_woocommerce_session_') === 0) {
            $aceredis_bypass('cookie');
            return;
        }
    }

    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Anonymous page views carry no nonce; the query string is only tested to decide whether the page may come from the cache.
    if (isset($_GET['wc-ajax']) || isset($_GET['add-to-cart']) || isset($_GET['remove_item']) || isset($_GET['undo_item'])) {
        $aceredis_bypass('query_string');
        return;
    }

    if (
        (isset($_GET['action']) && is_string($_GET['action']) && in_array($_GET['action'], ['register', 'lostpassword', 'resetpass', 'logout'], true)) ||
        isset($_GET['password-reset']) ||
        isset($_GET['key'])
    ) {
        $aceredis_bypass('query_string');
        return;
    }
    // phpcs:enable WordPress.Security.NonceVerification.Recommended

    if ($request_uri !== '' && preg_match('#[?&](wc-ajax|add-to-cart|remove_item|undo_item|password-reset|key)=#i', $request_uri)) {
        $aceredis_bypass('query_string');
        return;
    }

    $request_path = (string) parse_url($request_uri, PHP_URL_PATH); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Drop-in runs before wp_parse_url is available.
    // Same normalisation as Ace_Redis_Cache::normalize_request_uri(): drop tracking parameters, sort the rest.
    $key_uri = $request_uri;
    if (($q = strpos($key_uri, '?')) !== false) {
        parse_str(substr($key_uri, $q + 1), $key_params);
        foreach (array_keys($key_params) as $k) {
            if (preg_match('/^(utm_|fbclid$|gclid$|gclsrc$|gbraid$|wbraid$|gad_source$|gad_campaignid$|dclid$|srsltid$|msclkid$|mc_cid$|mc_eid$|_ga$|_gl$|ref$|via$|tfn_s$|igshid$|twclid$|ttclid$|li_fat_id$|epik$|yclid$|hsa_|_hsenc$|_hsmi$|_kx$|v$)/i', (string) $k)) unset($key_params[$k]);
        }
        ksort($key_params);
        $key_uri = substr($key_uri, 0, $q) . ($key_params ? '?' . http_build_query($key_params) : '');
    }
    $rest_route = isset($_GET['rest_route']) && is_string($_GET['rest_route']) ? urldecode($_GET['rest_route']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Anonymous page views carry no nonce; runs before WordPress loads its sanitising functions; only matched against patterns.
    // REST responses are never served as cached pages: they carry their own cache policy
    // and REST_REQUEST is not defined this early, so the path and query var are checked.
    if ($rest_route !== '' || ($request_path !== '' && preg_match('#^/wp-json(/|$)#i', $request_path))) {
        return;
    }
    if ($request_path !== '' && preg_match('#(^|/)(basket|cart|checkout|my-account|register|lost-password|customer-logout|order-pay|order-received|view-order|edit-account|add-payment-method|payment-methods|set-default-payment-method|delete-payment-method)(/|$)#i', $request_path)) {
        $aceredis_bypass('excluded_path');
        return;
    }

    if (
        ($request_path !== '' && preg_match('#/(?:wp-json/)?wc/store/v1/(cart|checkout)(?:/|$)#i', $request_path)) ||
        ($rest_route !== '' && preg_match('#^/wc/store/v1/(cart|checkout)(?:/|$)#i', $rest_route)) ||
        ($request_uri !== '' && preg_match('#[?&]rest_route=(?:%2F|/)?wc(?:%2F|/)store(?:%2F|/)v1(?:%2F|/)(cart|checkout)(?:%2F|/|[&\#]|$)#i', $request_uri))
    ) {
        return;
    }

    // phpcs:disable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Runs before WordPress loads its sanitising functions; these request headers are only compared, matched against patterns or used to build the lookup key.
    $accept_encoding = $_SERVER['HTTP_ACCEPT_ENCODING'] ?? '';
    $accepts_br = stripos($accept_encoding, 'br') !== false;
    $accepts_gzip = stripos($accept_encoding, 'gzip') !== false;

    $https = false;
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        $https = true;
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        $https = true;
    } elseif (!empty($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443) {
        $https = true;
    }
    $scheme = $https ? 'https' : 'http';

    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $mobile = preg_match('~Mobile|Android|Silk/|Kindle|BlackBerry|Opera Mini|Opera Mobi~i', (string) $ua) === 1;
    $device = $mobile ? 'mobile' : 'desktop';

    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:\d+$/', '', $host);
    // phpcs:enable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

    $redis_host = defined('ACEREDIS_HOST') ? ACEREDIS_HOST : (defined('WP_REDIS_HOST') ? WP_REDIS_HOST : '127.0.0.1');
    $redis_port = defined('ACEREDIS_PORT') ? (int) ACEREDIS_PORT : (defined('WP_REDIS_PORT') ? (int) WP_REDIS_PORT : 6379);
    $redis_pass = defined('ACEREDIS_PASSWORD') ? ACEREDIS_PASSWORD : (defined('WP_REDIS_PASSWORD') ? WP_REDIS_PASSWORD : '');
    // ACL username (Redis 6 or later). This file runs before WordPress and cannot read the plugin's
    // settings, so a username set on the settings screen needs this constant in wp-config.php too.
    $redis_user = defined('ACEREDIS_USERNAME') ? (string) ACEREDIS_USERNAME : '';
    $redis_timeout = defined('ACEREDIS_TIMEOUT') ? (float) ACEREDIS_TIMEOUT : 0.5;
    $redis_db = defined('ACEREDIS_DB') ? (int) ACEREDIS_DB : 0;
    $redis_socket = defined('ACEREDIS_SOCKET') ? ACEREDIS_SOCKET : '/var/run/redis/redis.sock';
    // Page cache on a different Redis from the object cache (e.g. ElastiCache for pages while the object
    // cache stays on a local socket): ACEREDIS_PAGE_* points this file at the page store only, without
    // moving object-cache.php, which also reads ACEREDIS_HOST. Use 'tls://host' for TLS endpoints.
    if (defined('ACEREDIS_PAGE_HOST') && ACEREDIS_PAGE_HOST !== '') {
        $redis_host = ACEREDIS_PAGE_HOST;
        $redis_socket = '';
        if (defined('ACEREDIS_PAGE_PORT')) { $redis_port = (int) ACEREDIS_PAGE_PORT; }
        if (defined('ACEREDIS_PAGE_PASSWORD')) { $redis_pass = ACEREDIS_PAGE_PASSWORD; }
        if (defined('ACEREDIS_PAGE_USERNAME')) { $redis_user = (string) ACEREDIS_PAGE_USERNAME; }
        if (defined('ACEREDIS_PAGE_DB')) { $redis_db = (int) ACEREDIS_PAGE_DB; }
    }

    if (!class_exists('Redis')) {
        $aceredis_bypass('redis_unavailable');
        return;
    }

    // An invalidation could not reach Redis during an outage (see OutageMarker in the plugin), so
    // a stored page may be out of date. Serve nothing from here until WordPress has cleared this
    // site's pages, which the first request that reaches it does.
    if (@file_exists((defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : ABSPATH . 'wp-content') . '/.aceredis-outage-page')) {
        $aceredis_bypass('outage_recovery');
        return;
    }

    // Early-serve is DARK-LAUNCHED by default: advanced-cache reconstructs the key, looks it up, and emits an
    // X-Ace-Early: HIT/MISS diagnostic header — but only short-circuits WordPress when ACEREDIS_EARLY_SERVE is
    // defined and true. This lets the key-match rate be validated on live (and requires the page entries to be
    // raw, i.e. the SERIALIZER_NONE end-state) before any request is actually served pre-boot.
    $early_serve = defined('ACEREDIS_EARLY_SERVE') && ACEREDIS_EARLY_SERVE;
    $emit = function($label) use ($early_serve) {
        if (!headers_sent()) {
            header('X-Ace-Early: ' . $label . ($early_serve ? '' : '; dark-launch'));
        }
    };

    // Behind Sentinel the sentinels name the primary. Constants only: this file runs before
    // WordPress can read the plugin's settings. Not combined with ACEREDIS_PAGE_HOST, which
    // points the page cache at a server of its own.
    if (defined('ACEREDIS_SENTINELS') && defined('ACEREDIS_SENTINEL_SERVICE') && !(defined('ACEREDIS_PAGE_HOST') && ACEREDIS_PAGE_HOST !== '')) {
        $sentinel_list = aceredis_sentinel_list(ACEREDIS_SENTINELS);
        $sentinel_service = is_scalar(ACEREDIS_SENTINEL_SERVICE) ? (string) preg_replace('/[^A-Za-z0-9._-]+/', '', (string) ACEREDIS_SENTINEL_SERVICE) : '';
        if ($sentinel_list && $sentinel_service !== '') {
            $sentinel_primary = aceredis_sentinel_primary($sentinel_list, $sentinel_service, $redis_timeout, defined('ACEREDIS_SENTINEL_PASSWORD') && is_scalar(ACEREDIS_SENTINEL_PASSWORD) ? (string) ACEREDIS_SENTINEL_PASSWORD : '');
            if (!$sentinel_primary) {
                $emit('MISS no-connection');
                $aceredis_bypass('redis_unavailable');
                return;
            }
            $redis_host = $sentinel_primary[0];
            $redis_port = (int) $sentinel_primary[1];
            $redis_socket = '';
        }
    }

    try {
        $redis = new Redis();
        // Mirror the object cache's connect order: unix socket first, then TCP. A TCP-only connect can land
        // on a different/empty endpoint than where the plugin writes (the object cache prefers the socket),
        // which is why every reconstructed key missed. ($redis_socket defaults to /var/run/redis/redis.sock.)
        $connected = false;
        if ($redis_socket !== '' && @is_readable($redis_socket)) {
            $connected = @$redis->connect($redis_socket, 0, $redis_timeout);
        }
        if (!$connected) {
            $connected = @$redis->connect($redis_host, $redis_port, $redis_timeout);
        }
        if (!$connected) {
            $emit('MISS no-connection');
            $aceredis_bypass('redis_unavailable');
            return;
        }

        if ($redis_user !== '') {
            @$redis->auth([$redis_user, (string) $redis_pass]);
        } elseif ($redis_pass !== '') {
            @$redis->auth($redis_pass);
        }
        if ($redis_db > 0) {
            @$redis->select($redis_db);
        }

        // Inputs published raw by the plugin (rawCommand SET, no serializer) so they read as plain strings.
        // The suffix carries the global ace-te-*/ace-pc-hl-* key parts the writer appends via filter.
        // Use === false (key absent), NOT a falsy/!is_string check: site_version is legitimately "0" on
        // this site, and the suffix can be an empty string — both are valid published values.
        // Tokens are namespaced per host (the plugin writes ace:1:pagekey:{host}:*) so sites sharing
        // this Redis can't clobber each other's suffix. $host here is the same normalised HTTP_HOST the
        // plugin derives via normalize_cache_host, so the segments match.
        $token_ns = 'ace:1:pagekey:' . ($host !== '' ? $host . ':' : '');
        $site_version = $redis->get($token_ns . 'site_version');
        $suffix = $redis->get($token_ns . 'suffix');
        if ($site_version === false || $suffix === false) {
            $emit('MISS no-tokens');
            return;
        }

        // Paths the plugin says must never come from cache (WooCommerce basket/checkout/account under
        // this site's own slugs; see maybe_publish_page_key_inputs()). Prefix match on the path.
        $bypass_paths = $redis->get($token_ns . 'bypass_paths');
        if (is_string($bypass_paths) && $bypass_paths !== '') {
            $req_path = '/' . trim((string) parse_url($request_uri, PHP_URL_PATH), '/'); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Drop-in runs before wp_parse_url is available.
            foreach (explode("\n", $bypass_paths) as $bp) {
                if ($bp !== '' && ($req_path === $bp || strpos($req_path . '/', rtrim($bp, '/') . '/') === 0)) {
                    $emit('BYPASS path');
                    $aceredis_bypass('excluded_path');
                    return;
                }
            }
        }

        // A search crawler on a route the site renders differently for bots goes through to WordPress
        // (which will not serve or store it either): the reader's copy is never the right page for it.
        $crawler_agents = $redis->get($token_ns . 'crawler_agents');
        $crawler_paths = $redis->get($token_ns . 'crawler_paths');
        if (is_string($crawler_agents) && $crawler_agents !== '' && is_string($crawler_paths) && $crawler_paths !== ''
            && (string) $ua !== '' && @preg_match('~' . str_replace('~', '\\~', $crawler_agents) . '~i', (string) $ua) === 1) {
            $req_path = '/' . trim((string) parse_url($request_uri, PHP_URL_PATH), '/'); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Drop-in runs before wp_parse_url is available.
            foreach (explode("\n", $crawler_paths) as $bp) {
                if ($bp !== '' && ($req_path === $bp || strpos($req_path . '/', rtrim($bp, '/') . '/') === 0)) {
                    $emit('BYPASS crawler');
                    $aceredis_bypass('crawler');
                    return;
                }
            }
        }

        $core_key = 'page_cache:' . $key_uri . ':' . $scheme . ':' . $device . ':' . $host . ':v' . (int) $site_version . ':p3';
        if ($suffix !== '') {
            $core_key .= ':' . $suffix;
        }

        $candidates = [
            'page_cache_min:' . $core_key,
            'page_cache:' . $core_key,
            $core_key, // minification-off sites store under the bare core key
        ];

        // Stale-while-revalidate, served from here. A page is stale past its fresh-until time, or when
        // it was stored before the site's last soft purge (pages stored before the plugin wrote
        // freshness markers count as stale once a soft purge has happened). A stale page used to go to
        // WordPress, which booted in full only to serve the same stored copy and queue a refresh, so
        // after every deploy or import purge the whole site lost this fast path until the one-at-a-time
        // refresher got round to each page. Now the stored copy is served here and the refresh is
        // queued in Redis (one per page per 45s); the plugin drains that queue into its refresher.
        // Define ACEREDIS_EARLY_STALE false to hand stale pages to WordPress as before.
        $stale = '';
        $fresh = $redis->get('ace:1:fresh:' . $core_key);
        $epoch = $redis->get($token_ns . 'epoch');
        $now   = time();
        $stored_at = 0;
        if (is_string($fresh) && strpos($fresh, ':') !== false) {
            list($stored_at, $fresh_until) = array_map('intval', explode(':', $fresh, 2));
            if ($now > $fresh_until || ($epoch !== false && $stored_at < (int) $epoch)) {
                $stale = 'stale';
            }
        } elseif ($epoch !== false) {
            $stale = 'stale-unmarked';
        }
        if ($stale !== '' && defined('ACEREDIS_EARLY_STALE') && !ACEREDIS_EARLY_STALE) {
            $emit('MISS ' . $stale);
            return;
        }

        $browser_cache = $redis->get($token_ns . 'browser_cache');

        $payload = false;
        foreach ($candidates as $candidate) {
            $payload = $redis->get($candidate);
            if ($payload !== false) {
                break;
            }
        }

        if (!is_string($payload) || $payload === '') {
            $emit('MISS no-key');
            return;
        }

        // Unwrap whatever serializer the host's phpredis is configured with. We read with
        // no serializer set (there is no WordPress here to ask), so a site whose connection
        // uses PHP or igbinary hands us the wrapped bytes rather than the marker string.
        //
        // This is read tolerance only — nothing about how entries are written changes — so
        // it is safe on any setup: sites already storing raw strings fall straight through,
        // and sites on either serializer now decode instead of being treated as foreign.
        // The declared length also cannot exceed the bytes we are holding, and that
        // is worth checking before unserialize() is asked to allocate for it: a
        // corrupt s:4294967296:"... header is an allocation request, not a cache
        // value. It took a production site down for eighty seconds.
        $unwrap = function ($value) {
            if (preg_match('/^s:(\d{1,10}):"/', $value, $aceredis_len) === 1
                && (int) $aceredis_len[1] <= strlen($value)) {
                $decoded = @unserialize($value);
                if (is_string($decoded)) {
                    return $decoded;
                }
            } elseif (strncmp($value, "\x00\x00\x00\x02", 4) === 0 && function_exists('igbinary_unserialize')) {
                // igbinary's header is a 4-byte format version. Only attempt it when the
                // extension is actually loaded, otherwise leave the payload alone and let the
                // marker check below fail cleanly into 'MISS undecodable'.
                $decoded = @igbinary_unserialize($value);
                if (is_string($decoded)) {
                    return $decoded;
                }
            }
            return $value;
        };
        $payload = $unwrap($payload);

        // Decode the self-describing marker into [body, encoding]; foreign/undecodable (e.g. an igbinary-wrapped
        // value before the NONE cutover) leaves $body null -> treated as a miss, never served.
        $body = null;
        $encoding = '';
        if (preg_match('/^br\d{0,2}:(.*)$/s', $payload, $m) === 1) {
            $bytes = $m[1];
            if ($accepts_br) {
                $body = $bytes;
                $encoding = 'br';
            } elseif (function_exists('brotli_uncompress')) {
                $plain = @brotli_uncompress($bytes);
                if (is_string($plain)) {
                    $body = $plain;
                }
            }
        } elseif (preg_match('/^gz\d{0,2}:(.*)$/s', $payload, $m) === 1) {
            $bytes = $m[1];
            if ($accepts_gzip && strlen($bytes) >= 2 && substr($bytes, 0, 2) === "\x1f\x8b") {
                $body = $bytes;
                $encoding = 'gzip';
            } else {
                $plain = @gzdecode($bytes);
                if (!is_string($plain) && function_exists('gzuncompress')) {
                    $plain = @gzuncompress($bytes);
                }
                if (is_string($plain)) {
                    $body = $plain;
                }
            }
        } elseif (strpos($payload, 'raw:') === 0) {
            $body = substr($payload, 4);
        }

        if ($body === null) {
            $emit('MISS undecodable');
            return;
        }

        if (!$early_serve) {
            // Dark-launch: a real early-serve hit was confirmed — record it and let WordPress serve normally.
            $emit($stale !== '' ? 'HIT ' . $stale : 'HIT');
            return;
        }

        // WordPress must expand dynamic blocks before the page reaches a visitor. The
        // early cache has no block renderer, so never send its stored placeholders.
        $inspect_body = $body;
        if ($encoding === 'gzip') {
            $inspect_body = @gzdecode($body);
        } elseif ($encoding === 'br') {
            $inspect_body = function_exists('brotli_uncompress') ? @brotli_uncompress($body) : false;
        }
        if (!is_string($inspect_body)) {
            $emit('MISS uninspectable');
            return;
        }
        // Blocks the site keeps live (a live scores ticker in the header, say) are stored as
        // placeholders, and WordPress fills each one from its short-lived microcache copy
        // when there is one. That paste is all a hit needed WordPress for, so it is done
        // here: when every placeholder on the page has a microcache copy, the page is
        // served without booting WordPress, exactly as fresh as WordPress would have
        // served it. A copy that has expired needs a real render, so the request goes on
        // to WordPress, which renders the block and refills the microcache.
        //
        // Stale blocks: on a quiet page that meant the first visitor after every expiry
        // (30 seconds, say) waited for a full WordPress boot. WordPress now also keeps an
        // older copy of each block (dyn_block_st:, some minutes). When only that one is
        // left the page is served with it, and once the visitor has their response this
        // request asks WordPress for the same page in the background, which renders the
        // block and refills both copies. One such request per block per 20 seconds; with
        // no older copy either, the request goes to WordPress as before. It needs PHP-FPM
        // (to finish the response first) and curl; without them nothing changes. Define
        // ACEREDIS_EARLY_STALE_BLOCKS false to switch it off.
        $filled = '';
        $stale_blocks = [];
        $can_refresh_blocks = function_exists('fastcgi_finish_request') && function_exists('curl_init')
            && !(defined('ACEREDIS_EARLY_STALE_BLOCKS') && !ACEREDIS_EARLY_STALE_BLOCKS);
        if (strpos($inspect_body, '<!--ACE_BLOCK_DYNAMIC:') !== false) {
            $emit('MISS dynamic');
            return;
        }
        if (strpos($inspect_body, '<!--ACE_DYNAMIC blk:') !== false) {
            preg_match_all('/<!--ACE_DYNAMIC blk:([a-f0-9]{32}):v1-->/', $inspect_body, $aceredis_dyn);
            $hashes = array_values(array_unique($aceredis_dyn[1]));
            $keys = [];
            foreach ($hashes as $hash) {
                $keys[] = 'dyn_block:' . $hash;
                $keys[] = 'dyn_block_mc:' . $hash;
                $keys[] = 'dyn_block_st:' . $hash;
            }
            // One GET per key in a single pipeline, not MGET: a cluster-mode server (ElastiCache
            // Serverless) refuses an MGET whose keys hash to different slots, and these always do,
            // which sent every page with a live block to WordPress there.
            $values = [];
            if ($keys) {
                try {
                    $pipe = $redis->multi(Redis::PIPELINE);
                    foreach ($keys as $key) {
                        $pipe->get($key);
                    }
                    $values = $pipe->exec();
                } catch (Throwable $e) {
                    try { $redis->discard(); } catch (Throwable $e2) {}
                    $values = false;
                }
                if (!is_array($values) || count($values) !== count($keys)) {
                    $values = [];
                    foreach ($keys as $key) {
                        $values[] = $redis->get($key);
                    }
                }
            }
            $blocks = [];
            foreach ($hashes as $i => $hash) {
                // WordPress only uses the microcache copy while the block's descriptor exists.
                $descriptor = $values[$i * 3] ?? false;
                $copy = $values[$i * 3 + 1] ?? false;
                if ((!is_string($copy) || $copy === '') && $can_refresh_blocks) {
                    $copy = $values[$i * 3 + 2] ?? false;
                    $stale_blocks[] = $hash;
                }
                if (!is_string($descriptor) || $descriptor === '' || !is_string($copy) || $copy === '') {
                    $blocks = null;
                    break;
                }
                $copy = $unwrap($copy);
                $html = null;
                if (preg_match('/^br\d{0,2}:(.*)$/s', $copy, $m) === 1) {
                    $html = function_exists('brotli_uncompress') ? @brotli_uncompress($m[1]) : false;
                } elseif (preg_match('/^gz\d{0,2}:(.*)$/s', $copy, $m) === 1) {
                    $html = @gzdecode($m[1]);
                    if (!is_string($html) && function_exists('gzuncompress')) {
                        $html = @gzuncompress($m[1]);
                    }
                } elseif (strpos($copy, 'raw:') === 0) {
                    $html = substr($copy, 4);
                }
                if (!is_string($html) || $html === '') {
                    $blocks = null;
                    break;
                }
                $blocks['<!--ACE_DYNAMIC blk:' . $hash . ':v1-->'] = $html;
            }
            if (!$blocks) {
                $emit('MISS dynamic');
                return;
            }
            $plain = strtr($inspect_body, $blocks);
            if ($encoding === 'br') {
                $body = function_exists('brotli_compress') ? @brotli_compress($plain, 5) : false;
            } elseif ($encoding === 'gzip') {
                $body = @gzencode($plain, 6);
            } else {
                $body = $plain;
            }
            if (!is_string($body)) {
                $body = $plain;
                $encoding = '';
            }
            $filled = $stale_blocks ? ' filled stale-block' : ' filled';
        }

        if ($stale !== '') {
            // First stale hit for this page in 45s queues its refresh (same lock window the plugin uses).
            // Best effort: a failure here only means the page is refreshed on a later hit.
            try {
                if ($redis->set('ace:1:swrlock:' . $core_key, '1', ['nx', 'ex' => 45])) {
                    // #mobile: the refresher renders the mobile copy with a mobile user agent.
                    $redis->sAdd($token_ns . 'refresh', $scheme . '://' . $host . $key_uri . ($mobile ? '#mobile' : ''));
                    $redis->expire($token_ns . 'refresh', 86400);
                }
            } catch (Throwable $e) {}
        }

        // Conditional requests: a browser or crawler that already holds this stored copy gets 304
        // Not Modified and no body. The validator names the copy by when it was stored (the plugin
        // builds the same ETag). Not for pages with live blocks filled in above, whose body differs
        // between requests. Define ACEREDIS_CONDITIONAL false to switch it off.
        $etag = '';
        $not_modified = false;
        if ($stored_at > 0 && $filled === '' && !(defined('ACEREDIS_CONDITIONAL') && !ACEREDIS_CONDITIONAL)) {
            $etag = 'W/"arc-' . $stored_at . '-' . substr(md5($core_key), 0, 12) . '"';
            // phpcs:disable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Runs before WordPress loads its sanitising functions; only compared against the stored validator and date.
            $if_none_match = isset($_SERVER['HTTP_IF_NONE_MATCH']) && is_string($_SERVER['HTTP_IF_NONE_MATCH']) ? trim($_SERVER['HTTP_IF_NONE_MATCH']) : '';
            $if_modified_since = isset($_SERVER['HTTP_IF_MODIFIED_SINCE']) && is_string($_SERVER['HTTP_IF_MODIFIED_SINCE']) ? trim($_SERVER['HTTP_IF_MODIFIED_SINCE']) : '';
            // phpcs:enable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            if ($if_none_match !== '') {
                // If-None-Match decides when present (RFC 9110).
                if ($if_none_match === '*') {
                    $not_modified = true;
                } else {
                    foreach (explode(',', $if_none_match) as $aceredis_tag) {
                        if (preg_replace('#^W/#', '', trim($aceredis_tag)) === substr($etag, 2)) {
                            $not_modified = true;
                            break;
                        }
                    }
                }
            } elseif ($if_modified_since !== '') {
                $aceredis_since = strtotime($if_modified_since);
                $not_modified = $aceredis_since !== false && $aceredis_since >= $stored_at;
            }
        }

        if (!headers_sent()) {
            if ($not_modified) {
                http_response_code(304);
            } else {
                header('Content-Type: text/html; charset=UTF-8');
            }
            if ($encoding !== '') {
                if (!$not_modified) {
                    header('Content-Encoding: ' . $encoding);
                }
                header('Vary: Accept-Encoding');
            }
            header('X-Ace-Early: ' . ($stale !== '' ? 'HIT ' . $stale : 'HIT') . $filled);
            header('X-AceRedisCache: HIT (advcache' . ($stale !== '' ? ', stale' : '') . ')');
            if ($etag !== '') {
                header('ETag: ' . $etag);
            }
            // Edge cache headers stored beside the page (CDN-Cache-Control, Cache-Tag, Surrogate-Key).
            // Only whole lines with a known name and a plain value are sent, so a damaged value
            // cannot add a header.
            try {
                $aceredis_edge = $redis->get('ace:1:edge:' . $core_key);
            } catch (Throwable $e) {
                $aceredis_edge = false;
            }
            if (is_string($aceredis_edge) && $aceredis_edge !== '' && strlen($aceredis_edge) <= 65536) {
                foreach (explode("\n", $aceredis_edge) as $aceredis_edge_line) {
                    if (preg_match('/^(CDN-Cache-Control|Cache-Tag|Surrogate-Key): [A-Za-z0-9_.,=\- ]{1,16384}$/D', $aceredis_edge_line)) {
                        header($aceredis_edge_line, true);
                    }
                }
            }
            if (is_string($browser_cache) && preg_match('/^(\d+):(\d+)$/', $browser_cache, $ages) === 1) {
                header('Cache-Control: public, max-age=' . $ages[1] . ', s-maxage=' . $ages[2]);
                header('Expires: ' . gmdate('D, d M Y H:i:s', $now + (int) $ages[1]) . ' GMT');
                header('Vary: Cookie', false);
                // Last-Modified only beside explicit cache headers: on its own it lets a browser
                // guess a freshness lifetime and reuse a page without asking.
                if ($etag !== '') {
                    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $stored_at) . ' GMT');
                }
            }
            if (function_exists('header_remove')) {
                header_remove('Content-Length');
            }
            if (!$not_modified) {
                header('Content-Length: ' . strlen($body));
            }
        }
        // Count the hit for the Redis health panel: one command. Define ACEREDIS_HEALTH_COUNT false to skip it.
        if ($host !== '' && !(defined('ACEREDIS_HEALTH_COUNT') && !ACEREDIS_HEALTH_COUNT)) {
            try {
                $aceredis_health_key = 'ace:1:health:' . $host . ':' . gmdate('Ymd') . ':hit';
                $aceredis_hits = $redis->incr($aceredis_health_key);
                if ($aceredis_hits === 1 || (is_int($aceredis_hits) && $aceredis_hits % 500 === 0)) {
                    $redis->expire($aceredis_health_key, 259200);
                }
            } catch (Throwable $e) {}
        }
        if ($not_modified) {
            exit;
        }
        echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Replay the complete site-generated HTML or compressed response; escaping corrupts the page.

        if ($stale_blocks) {
            // The visitor has the page. Whoever wins a block's lock asks WordPress to render it again.
            $refresh = false;
            try {
                foreach ($stale_blocks as $hash) {
                    if ($redis->set('ace:1:dynlock:' . $hash, '1', ['nx', 'ex' => 20])) {
                        $refresh = true;
                    }
                }
            } catch (Throwable $e) {}
            if ($refresh) {
                fastcgi_finish_request();
                // phpcs:disable WordPress.WP.AlternativeFunctions -- WordPress is not loaded here.
                $ch = curl_init($scheme . '://' . $host . $request_uri);
                if (!$ch) {
                    exit;
                }
                $refresh_opts = [
                    CURLOPT_HTTPHEADER => ['X-AceRedis-Dyn: 1'],
                    CURLOPT_USERAGENT => 'AceRedisCache block refresh',
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_NOBODY => false,
                    CURLOPT_FOLLOWLOCATION => false,
                    // Only long enough to hand the request over: the render it starts ignores the
                    // disconnect and finishes on its own, so this worker isn't held for the whole
                    // render (on a small pool that queued visitors behind slow renders).
                    CURLOPT_CONNECTTIMEOUT => 2,
                    CURLOPT_TIMEOUT => 3,
                    // The site is asking itself; a local or self-signed certificate must not stop it.
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => 0,
                ];
                // Behind a CDN or WAF that turns away a server's own requests, send the render
                // straight to this web server instead (ACEREDIS_EARLY_REFRESH_ADDR, e.g. '127.0.0.1').
                if (defined('ACEREDIS_EARLY_REFRESH_ADDR') && is_string(ACEREDIS_EARLY_REFRESH_ADDR) && ACEREDIS_EARLY_REFRESH_ADDR !== '') {
                    $refresh_opts[CURLOPT_RESOLVE] = [$host . ':' . ($scheme === 'https' ? 443 : 80) . ':' . ACEREDIS_EARLY_REFRESH_ADDR];
                }
                curl_setopt_array($ch, $refresh_opts);
                curl_exec($ch);
                // phpcs:enable
            }
        }
        exit;
    } catch (Throwable $e) {
        return;
    }
})();
