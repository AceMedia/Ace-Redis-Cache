<?php
/**
 * Cloudflare purge: an optional integration, off by default, that asks Cloudflare to drop
 * its copy of a page when this plugin invalidates it.
 *
 * Nothing is sent to Cloudflare unless the site owner switches the integration on and
 * supplies an API token (Cache Purge permission) and a zone ID. When it is on, the plugin
 * sends, to https://api.cloudflare.com/client/v4/ only:
 *   - the zone ID (in the request address) and the API token (in the Authorization header);
 *   - the URLs of the pages that were invalidated, or the cache tags that were invalidated,
 *     or this site's hostname when the whole site is cleared.
 * Requests are collected during the page load and sent once at shutdown, after the response
 * has been handed to the visitor, with a five second timeout and no retries.
 *
 * Config (wp-config.php), both winning over the saved settings:
 *   ACEREDIS_CLOUDFLARE_TOKEN  the API token
 *   ACEREDIS_CLOUDFLARE_ZONE   the zone ID (32 hexadecimal characters)
 *
 * Filters:
 *   aceredis_cloudflare_max_urls               most URLs purged one by one in a request (300); beyond it the host is purged
 *   aceredis_cloudflare_batch_size             URLs per API call (100, the documented limit below Enterprise; capped at 500)
 *   aceredis_cloudflare_schemes                schemes to purge for (the home URL's scheme)
 *   aceredis_cloudflare_hosts                  hostnames to purge for (the home URL's host)
 *   aceredis_cloudflare_tags                   cache tags about to be purged
 *   aceredis_cloudflare_purge_by_tag           false ignores cache tags and purges by URL (true)
 *   aceredis_cloudflare_purge_urls_with_tags   true also purges the URLs when tags are purged (false)
 *   aceredis_cloudflare_allow_purge_everything true lets a refused host purge fall back to purging the whole zone (false)
 *   aceredis_cloudflare_finish_request         false keeps the response open while the purge is sent (true)
 *
 * @package AceMedia\RedisCache
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) {
    exit;
}

class CloudflarePurge {

    // Links shown beside the settings, so the site owner can read the service's terms. Nothing is loaded from them.
    const TERMS_URL = 'https://www.cloudflare.com/terms/'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- A link for the reader, not a loaded asset.
    const PRIVACY_URL = 'https://www.cloudflare.com/privacypolicy/'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- A link for the reader, not a loaded asset.


    const API_BASE = 'https://api.cloudflare.com/client/v4';

    const STATUS_OPTION = 'aceredis_cloudflare_status';

    /** Documented "max operations per request" for purge by URL on Free, Pro and Business. */
    const URL_BATCH = 100;

    /** Documented limit for purge by tag and by hostname on every plan. */
    const TAG_BATCH = 100;

    const TIMEOUT = 5;

    /** Leading part of the placeholder shown in place of a stored token. */
    const MASK = '************';

    /** @var array<string,mixed> The three settings this class owns. */
    private static $settings = [];

    private static $booted = false;

    /** @var array<string,true> Paths invalidated in this request. */
    private static $paths = [];

    /** @var array<string,true> Cache tags invalidated in this request. */
    private static $tags = [];

    private static $site = false;

    private static $queued = false;

    /** Set once the API answers 429: nothing more is sent in this request. */
    private static $rate_limited = false;

    /** @var callable|null Replaces the WordPress HTTP API in tests. */
    private static $transport = null;

    /* ---------------------------------------------------------------------
     * Settings
     * ------------------------------------------------------------------- */

    /** @return array<string,mixed> */
    public static function default_settings() {
        return [
            'cloudflare_enabled' => 0,
            'cloudflare_zone_id' => '',
            'cloudflare_api_token' => '',
        ];
    }

    /**
     * Sanitise the three Cloudflare settings out of a submitted settings array.
     *
     * A key that was not submitted keeps its saved value, and so does a token field that is
     * empty or still holds the placeholder, so no form ever has to send the token back.
     * Ticking "cloudflare_clear_token" is the way to forget a saved token.
     *
     * @param array $input    Submitted settings.
     * @param array $existing Saved settings.
     * @return array<string,mixed> Only this class's keys.
     */
    public static function sanitize_settings(
        array $input,
        #[\SensitiveParameter]
        array $existing
    ): array {
        $defaults = self::default_settings();
        $out = [];
        foreach ($defaults as $key => $default) {
            $out[$key] = array_key_exists($key, $existing) ? $existing[$key] : $default;
        }
        $out['cloudflare_enabled'] = empty($out['cloudflare_enabled']) ? 0 : 1;
        $out['cloudflare_zone_id'] = self::valid_zone((string) $out['cloudflare_zone_id']);
        $out['cloudflare_api_token'] = is_string($out['cloudflare_api_token']) ? $out['cloudflare_api_token'] : '';

        if (array_key_exists('cloudflare_enabled', $input)) {
            $out['cloudflare_enabled'] = empty($input['cloudflare_enabled']) ? 0 : 1;
        }

        if (array_key_exists('cloudflare_zone_id', $input) && is_scalar($input['cloudflare_zone_id'])) {
            $zone = trim((string) $input['cloudflare_zone_id']);
            if ($zone === '') {
                $out['cloudflare_zone_id'] = '';
            } elseif (self::valid_zone($zone) !== '') {
                $out['cloudflare_zone_id'] = self::valid_zone($zone);
            }
            // Anything else is not a zone ID: the saved one stays.
        }

        if (!empty($input['cloudflare_clear_token'])) {
            $out['cloudflare_api_token'] = '';
        } elseif (array_key_exists('cloudflare_api_token', $input) && is_scalar($input['cloudflare_api_token'])) {
            $token = trim((string) $input['cloudflare_api_token']);
            if ($token !== '' && !self::is_placeholder($token) && self::valid_token($token)) {
                $out['cloudflare_api_token'] = $token;
            }
        }

        return $out;
    }

    /**
     * Replace the token with its placeholder. Apply to any settings array that leaves the
     * server: a REST response, an export, a page.
     *
     * @param array $settings
     * @return array
     */
    public static function redact(
        #[\SensitiveParameter]
        array $settings
    ): array {
        if (array_key_exists('cloudflare_api_token', $settings)) {
            $settings['cloudflare_api_token'] = self::placeholder(
                is_string($settings['cloudflare_api_token']) ? $settings['cloudflare_api_token'] : ''
            );
        }
        return $settings;
    }

    /**
     * The fixed placeholder for a token: a row of asterisks and its last four characters.
     *
     * @param string $token
     * @return string Empty when there is no token.
     */
    public static function placeholder(
        #[\SensitiveParameter]
        $token
    ) {
        $token = (string) $token;
        if ($token === '') {
            return '';
        }
        return self::MASK . (strlen($token) >= 12 ? substr($token, -4) : '');
    }

    /** @return bool Whether a submitted value is the placeholder and not a new token. */
    public static function is_placeholder($value) {
        return strpos((string) $value, self::MASK) === 0;
    }

    private static function valid_zone($zone) {
        $zone = strtolower(trim((string) $zone));
        return preg_match('/^[a-f0-9]{32}$/', $zone) ? $zone : '';
    }

    /** Printable ASCII without spaces, so it can never break out of the header it is sent in. */
    private static function valid_token(
        #[\SensitiveParameter]
        $token
    ) {
        return (bool) preg_match('/^[\x21-\x7e]{8,255}$/', (string) $token);
    }

    /**
     * Hand the saved settings to this class. Call before boot().
     *
     * @param array $settings The plugin's settings array.
     */
    public static function configure(
        #[\SensitiveParameter]
        array $settings
    ) {
        self::$settings = array_intersect_key($settings, self::default_settings()) + self::default_settings();
    }

    /** Hook the invalidation actions, when the integration is on and has a token and a zone. */
    public static function boot() {
        if (self::$booted || !self::active()) {
            return;
        }
        self::$booted = true;
        add_action('aceredis_paths_invalidated', [__CLASS__, 'on_paths_invalidated'], 10, 1);
        add_action('aceredis_cache_tags_invalidated', [__CLASS__, 'on_tags_invalidated'], 10, 1);
        add_action('aceredis_cache_cleared', [__CLASS__, 'on_site_invalidated'], 10, 0);
        add_action('aceredis_page_epoch_bumped', [__CLASS__, 'on_site_invalidated'], 10, 0);
    }

    /** @return bool Whether the checkbox is ticked. */
    public static function enabled() {
        return !empty(self::$settings['cloudflare_enabled']);
    }

    /** @return bool Whether purges will be sent: switched on, with a usable token and zone. */
    public static function active() {
        return self::enabled() && self::token() !== '' && self::zone() !== '';
    }

    /** @return bool */
    public static function token_from_constant() {
        return defined('ACEREDIS_CLOUDFLARE_TOKEN') && is_string(ACEREDIS_CLOUDFLARE_TOKEN) && ACEREDIS_CLOUDFLARE_TOKEN !== '';
    }

    /** @return bool */
    public static function zone_from_constant() {
        return defined('ACEREDIS_CLOUDFLARE_ZONE') && is_string(ACEREDIS_CLOUDFLARE_ZONE) && ACEREDIS_CLOUDFLARE_ZONE !== '';
    }

    private static function token() {
        $token = self::token_from_constant()
            ? trim((string) ACEREDIS_CLOUDFLARE_TOKEN)
            : (isset(self::$settings['cloudflare_api_token']) && is_string(self::$settings['cloudflare_api_token']) ? self::$settings['cloudflare_api_token'] : '');
        return self::valid_token($token) ? $token : '';
    }

    private static function zone() {
        return self::valid_zone(self::zone_from_constant()
            ? (string) ACEREDIS_CLOUDFLARE_ZONE
            : (isset(self::$settings['cloudflare_zone_id']) ? (string) self::$settings['cloudflare_zone_id'] : ''));
    }

    /* ---------------------------------------------------------------------
     * Collecting
     * ------------------------------------------------------------------- */

    /** @param array $paths URL paths on this site. */
    public static function on_paths_invalidated($paths) {
        if (!self::active()) {
            return;
        }
        foreach ((array) $paths as $path) {
            $path = self::clean_path($path);
            if ($path !== null) {
                self::$paths[$path] = true;
            }
        }
        if (self::$paths) {
            self::queue();
        }
    }

    /** @param array $tags Cache tags such as post-123. */
    public static function on_tags_invalidated($tags) {
        if (!self::active() || !apply_filters('aceredis_cloudflare_purge_by_tag', true)) {
            return;
        }
        foreach ((array) $tags as $tag) {
            $tag = self::clean_tag($tag);
            if ($tag !== null) {
                self::$tags[$tag] = true;
            }
        }
        if (self::$tags) {
            self::queue();
        }
    }

    /** The whole site was cleared. */
    public static function on_site_invalidated() {
        if (!self::active()) {
            return;
        }
        self::$site = true;
        self::queue();
    }

    private static function queue() {
        if (self::$queued) {
            return;
        }
        self::$queued = true;
        add_action('shutdown', [__CLASS__, 'flush'], 1000);
    }

    /** A path with an optional query string, or null when it could not be part of a URL. */
    private static function clean_path($path) {
        if (!is_string($path) || $path === '' || $path[0] !== '/' || strlen($path) > 2000) {
            return null;
        }
        if (strpos($path, '//') === 0 || preg_match('/[\s\x00-\x1f\x7f#]/', $path)) {
            return null;
        }
        return $path;
    }

    /** Cloudflare accepts printable ASCII without spaces, up to 1,024 characters. Commas separate tags in the header. */
    private static function clean_tag($tag) {
        if (!is_scalar($tag)) {
            return null;
        }
        $tag = strtolower(trim((string) $tag));
        return preg_match('/^[\x21-\x2b\x2d-\x7e]{1,1024}$/', $tag) ? $tag : null;
    }

    /** @return string[] Hostnames this site answers on, lower case. */
    private static function hosts() {
        $host = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        $hosts = [];
        foreach ((array) apply_filters('aceredis_cloudflare_hosts', $host !== '' ? [$host] : []) as $candidate) {
            $candidate = is_string($candidate) ? strtolower(trim($candidate)) : '';
            if ($candidate !== '' && preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/', $candidate)) {
                $hosts[$candidate] = true;
            }
        }
        return array_keys($hosts);
    }

    /** @return string[] */
    private static function schemes() {
        $scheme = strtolower((string) wp_parse_url(home_url(), PHP_URL_SCHEME));
        $scheme = $scheme === 'http' ? 'http' : 'https';
        $schemes = [];
        foreach ((array) apply_filters('aceredis_cloudflare_schemes', [$scheme]) as $candidate) {
            if ($candidate === 'http' || $candidate === 'https') {
                $schemes[$candidate] = true;
            }
        }
        return $schemes ? array_keys($schemes) : [$scheme];
    }

    /**
     * Absolute URLs for a list of paths: every scheme and host this site answers on.
     *
     * @param string[] $paths
     * @return string[] Without duplicates.
     */
    public static function build_urls(array $paths) {
        $port = wp_parse_url(home_url(), PHP_URL_PORT);
        $port = $port ? ':' . (int) $port : '';
        $urls = [];
        foreach ($paths as $path) {
            $path = self::clean_path($path);
            if ($path === null) {
                continue;
            }
            foreach (self::hosts() as $host) {
                foreach (self::schemes() as $scheme) {
                    $urls[$scheme . '://' . $host . $port . $path] = true;
                }
            }
        }
        return array_keys($urls);
    }

    /* ---------------------------------------------------------------------
     * Sending
     * ------------------------------------------------------------------- */

    /** Send everything collected in this request. Runs once, at shutdown. */
    public static function flush() {
        $paths = array_keys(self::$paths);
        $tags = array_keys(self::$tags);
        $site = self::$site;
        self::$paths = [];
        self::$tags = [];
        self::$site = false;
        self::$queued = false;

        if (!self::active() || (!$site && !$paths && !$tags)) {
            return;
        }

        try {
            self::finish_request();
            if ($site) {
                self::record(self::purge_hosts());
                return;
            }

            $result = null;
            if ($tags) {
                $tags = array_values(array_filter(array_map([__CLASS__, 'clean_tag'], (array) apply_filters('aceredis_cloudflare_tags', $tags))));
            }
            if ($tags) {
                $result = self::purge_tags(array_values(array_unique($tags)));
                // The tags cover the pages of the post that changed, more exactly than its URLs do.
                if (!apply_filters('aceredis_cloudflare_purge_urls_with_tags', false)) {
                    $paths = [];
                }
            }
            if ($paths) {
                $urls = self::build_urls($paths);
                $max = max(1, (int) apply_filters('aceredis_cloudflare_max_urls', 300));
                if (count($urls) > $max) {
                    $result = self::merge($result, self::purge_hosts());
                } elseif ($urls) {
                    $result = self::merge($result, self::purge_urls($urls));
                }
            }
            if ($result !== null) {
                self::record($result);
            }
        } catch (\Throwable $e) {
            // A purge must never surface to the visitor.
            self::log('Cloudflare purge failed: ' . $e->getMessage());
        }
    }

    /** Let the visitor go before the API is called. */
    private static function finish_request() {
        if (function_exists('fastcgi_finish_request') && apply_filters('aceredis_cloudflare_finish_request', true)) {
            fastcgi_finish_request();
        }
    }

    private static function blank_result() {
        return ['ok' => true, 'urls' => 0, 'tags' => 0, 'hosts' => [], 'everything' => false, 'requests' => 0, 'http_code' => 0, 'rate_limited' => false, 'error' => ''];
    }

    private static function merge($a, array $b) {
        if ($a === null) {
            return $b;
        }
        return [
            'ok' => $a['ok'] && $b['ok'],
            'urls' => $a['urls'] + $b['urls'],
            'tags' => $a['tags'] + $b['tags'],
            'hosts' => array_values(array_unique(array_merge($a['hosts'], $b['hosts']))),
            'everything' => $a['everything'] || $b['everything'],
            'requests' => $a['requests'] + $b['requests'],
            'http_code' => $b['http_code'] ? $b['http_code'] : $a['http_code'],
            'rate_limited' => $a['rate_limited'] || $b['rate_limited'],
            'error' => $a['error'] !== '' ? $a['error'] : $b['error'],
        ];
    }

    /**
     * Send one list in batches, stopping at the first failure.
     *
     * @param string   $field  files | tags | hosts
     * @param string[] $values
     * @param int      $size   Values per API call.
     * @return array Result, with the number accepted under 'sent'.
     */
    private static function purge_batches($field, array $values, $size) {
        $result = self::blank_result();
        $result['sent'] = 0;
        foreach (array_chunk($values, max(1, (int) $size)) as $chunk) {
            if (self::$rate_limited) {
                $result['ok'] = false;
                $result['rate_limited'] = true;
                if ($result['error'] === '') {
                    $result['error'] = 'Cloudflare asked the site to slow down (HTTP 429); the rest of this purge was not sent.';
                }
                break;
            }
            $response = self::api('POST', '/zones/' . self::zone() . '/purge_cache', [$field => array_values($chunk)]);
            $result['requests']++;
            $result['http_code'] = $response['code'];
            if (!$response['ok']) {
                $result['ok'] = false;
                $result['rate_limited'] = $response['code'] === 429;
                $result['error'] = $response['message'];
                $result['reached'] = $response['reached'];
                break;
            }
            $result['sent'] += count($chunk);
        }
        return $result;
    }

    private static function purge_urls(array $urls) {
        $size = min(500, max(1, (int) apply_filters('aceredis_cloudflare_batch_size', self::URL_BATCH)));
        $result = self::purge_batches('files', $urls, $size);
        $result['urls'] = $result['sent'];
        unset($result['sent'], $result['reached']);
        return $result;
    }

    private static function purge_tags(array $tags) {
        $result = self::purge_batches('tags', $tags, self::TAG_BATCH);
        $result['tags'] = $result['sent'];
        unset($result['sent'], $result['reached']);
        return $result;
    }

    /**
     * Purge everything Cloudflare holds for this site's hostname. The zone may hold other
     * sites, so the whole zone is only purged when the site owner has allowed it with the
     * aceredis_cloudflare_allow_purge_everything filter, and only after Cloudflare has
     * refused the host purge.
     */
    private static function purge_hosts() {
        $hosts = self::hosts();
        if (!$hosts) {
            $result = self::blank_result();
            $result['ok'] = false;
            $result['error'] = 'This site has no hostname to purge.';
            return $result;
        }
        $result = self::purge_batches('hosts', $hosts, self::TAG_BATCH);
        $refused = !$result['ok'] && !$result['rate_limited'] && !empty($result['reached']);
        if ($result['ok']) {
            $result['hosts'] = $hosts;
        }
        unset($result['sent'], $result['reached']);

        if ($refused && !self::$rate_limited && apply_filters('aceredis_cloudflare_allow_purge_everything', false) === true) {
            $response = self::api('POST', '/zones/' . self::zone() . '/purge_cache', ['purge_everything' => true]);
            $result['requests']++;
            $result['http_code'] = $response['code'];
            $result['rate_limited'] = $response['code'] === 429;
            if ($response['ok']) {
                $result['ok'] = true;
                $result['everything'] = true;
                $result['error'] = '';
            } else {
                $result['error'] = $response['message'];
            }
        }
        return $result;
    }

    /**
     * One call to the Cloudflare API. Never throws.
     *
     * @param string     $method GET | POST
     * @param string     $path   Path under the API base, starting with a slash.
     * @param array|null $body   Sent as JSON.
     * @return array{ok:bool,reached:bool,code:int,message:string,result:mixed}
     */
    private static function api($method, $path, $body = null) {
        $out = ['ok' => false, 'reached' => false, 'code' => 0, 'message' => '', 'result' => null];
        $token = self::token();
        if ($token === '') {
            $out['message'] = 'No API token.';
            return $out;
        }
        $args = [
            'method' => $method,
            'timeout' => self::TIMEOUT,
            'redirection' => 0,
            'user-agent' => 'ace-redis-cache' . (defined('ACEREDIS_CACHE_VERSION') ? '/' . ACEREDIS_CACHE_VERSION : ''),
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ],
        ];
        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = function_exists('wp_json_encode') ? wp_json_encode($body) : json_encode($body); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Fallback for when WordPress is not loaded.
        }

        try {
            $response = self::http(self::API_BASE . $path, $args);
        } catch (\Throwable $e) {
            $out['message'] = self::scrub($e->getMessage());
            self::log('Cloudflare API call failed: ' . $out['message']);
            return $out;
        }

        if (!is_array($response)) {
            $message = is_object($response) && method_exists($response, 'get_error_message') ? (string) $response->get_error_message() : 'No response.';
            $out['message'] = self::scrub($message);
            self::log('Cloudflare API could not be reached: ' . $out['message']);
            return $out;
        }

        $out['reached'] = true;
        $out['code'] = isset($response['response']['code']) ? (int) $response['response']['code'] : 0;
        $data = json_decode(isset($response['body']) ? (string) $response['body'] : '', true);
        $out['result'] = is_array($data) && array_key_exists('result', $data) ? $data['result'] : null;
        $out['ok'] = $out['code'] >= 200 && $out['code'] < 300 && is_array($data) && !empty($data['success']);

        if ($out['code'] === 429) {
            self::$rate_limited = true;
        }
        if (!$out['ok']) {
            $message = '';
            if (is_array($data) && !empty($data['errors'][0]) && is_array($data['errors'][0])) {
                $error = $data['errors'][0];
                $message = (isset($error['message']) && is_scalar($error['message']) ? (string) $error['message'] : '')
                    . (isset($error['code']) && is_scalar($error['code']) ? ' (code ' . (int) $error['code'] . ')' : '');
            }
            if ($out['code'] === 429) {
                $message = trim('Cloudflare asked the site to slow down (HTTP 429). ' . $message);
            } elseif (trim($message) === '') {
                $message = 'HTTP ' . $out['code'];
            }
            $out['message'] = self::scrub($message);
            self::log('Cloudflare API refused ' . $method . ' ' . preg_replace('/[a-f0-9]{32}/', '{zone}', $path) . ': ' . $out['message']);
        }
        return $out;
    }

    /**
     * The only place a request leaves the site. Tests replace the transport.
     *
     * @param string $url
     * @param array  $args Arguments for the WordPress HTTP API.
     * @return array|object A response array, or a WP_Error.
     */
    private static function http(
        $url,
        #[\SensitiveParameter]
        array $args
    ) {
        if (is_callable(self::$transport)) {
            return call_user_func(self::$transport, $url, $args);
        }
        return wp_remote_request($url, $args);
    }

    /** A message that is safe to store, log and show: one line, no markup, no token. */
    private static function scrub($message) {
        $message = (string) $message;
        $token = self::token();
        if ($token !== '') {
            $message = str_replace($token, '[token]', $message);
        }
        $message = trim((string) preg_replace('/[\x00-\x1f\x7f<>]+/', ' ', $message));
        return strlen($message) > 300 ? substr($message, 0, 300) : $message;
    }

    private static function log($message) {
        $message = 'AceRedisCache ' . self::scrub($message);
        if (defined('WP_DEBUG') && WP_DEBUG) {
            Logger::problem($message);
        } else {
            Logger::trace($message);
        }
    }

    /* ---------------------------------------------------------------------
     * Status
     * ------------------------------------------------------------------- */

    private static function network() {
        return function_exists('is_multisite') && is_multisite() && SettingsStore::is_network_mode();
    }

    private static function read_status() {
        $stored = self::network() ? get_site_option(self::STATUS_OPTION, []) : get_option(self::STATUS_OPTION, []);
        return is_array($stored) ? $stored : [];
    }

    private static function write_status(array $status) {
        if (self::network()) {
            update_site_option(self::STATUS_OPTION, $status);
            return;
        }
        update_option(self::STATUS_OPTION, $status, false);
    }

    /** Keep the outcome of the last purge. */
    private static function record(array $result) {
        $status = self::read_status();
        $status['last_purge'] = [
            'time' => time(),
            'ok' => !empty($result['ok']),
            'urls' => (int) $result['urls'],
            'tags' => (int) $result['tags'],
            'hosts' => array_values((array) $result['hosts']),
            'everything' => !empty($result['everything']),
            'requests' => (int) $result['requests'],
            'http_code' => (int) $result['http_code'],
            'rate_limited' => !empty($result['rate_limited']),
            'error' => self::scrub($result['error']),
        ];
        self::write_status($status);
        Logger::trace('AceRedisCache Cloudflare purge: ' . self::summary($status['last_purge']));
    }

    /** One plain sentence for a recorded purge. */
    private static function summary(array $purge) {
        $parts = [];
        if (!empty($purge['everything'])) {
            $parts[] = __('everything in the zone', 'ace-redis-cache');
        }
        if (!empty($purge['hosts'])) {
            /* translators: %s: one or more hostnames. */
            $parts[] = sprintf(__('everything for %s', 'ace-redis-cache'), implode(', ', array_map('strval', (array) $purge['hosts'])));
        }
        if (!empty($purge['tags'])) {
            /* translators: %d: number of cache tags. */
            $parts[] = sprintf(_n('%d cache tag', '%d cache tags', (int) $purge['tags'], 'ace-redis-cache'), (int) $purge['tags']);
        }
        if (!empty($purge['urls'])) {
            /* translators: %d: number of URLs. */
            $parts[] = sprintf(_n('%d URL', '%d URLs', (int) $purge['urls'], 'ace-redis-cache'), (int) $purge['urls']);
        }
        $what = $parts ? implode(', ', $parts) : __('nothing', 'ace-redis-cache');
        if (!empty($purge['ok'])) {
            /* translators: %s: what was purged, for example "12 URLs". */
            return sprintf(__('Purged %s.', 'ace-redis-cache'), $what);
        }
        /* translators: 1: what was purged before the failure, 2: the error from Cloudflare. */
        return sprintf(__('Purge failed (%1$s accepted): %2$s', 'ace-redis-cache'), $what, isset($purge['error']) ? (string) $purge['error'] : '');
    }

    /**
     * Where the integration stands, for the settings page and the REST route.
     * The token only ever appears as its placeholder.
     *
     * @return array<string,mixed>
     */
    public static function status(): array {
        $stored = self::read_status();
        $purge = isset($stored['last_purge']) && is_array($stored['last_purge']) ? $stored['last_purge'] : null;
        $test = isset($stored['last_test']) && is_array($stored['last_test']) ? $stored['last_test'] : null;
        if ($purge !== null) {
            $purge['summary'] = self::summary($purge);
        }
        return [
            'enabled' => self::enabled(),
            'active' => self::active(),
            'zone_id' => self::zone(),
            'zone_source' => self::zone_from_constant() ? 'constant' : 'settings',
            'token' => self::placeholder(self::token()),
            'token_source' => self::token_from_constant() ? 'constant' : 'settings',
            'last_purge' => $purge,
            'last_test' => $test,
        ];
    }

    /**
     * Check the token and the zone with read-only calls. Sends nothing while the
     * integration is switched off.
     *
     * @return array{ok:bool,code:string,message:string}
     */
    public static function test(): array {
        if (!self::enabled()) {
            return self::test_result(false, 'disabled', __('The Cloudflare integration is switched off, so nothing was sent. Switch it on and save the settings, then test again.', 'ace-redis-cache'));
        }
        if (self::token() === '' || self::zone() === '') {
            return self::test_result(false, 'not_configured', __('Save an API token and a 32 character zone ID first. Nothing was sent.', 'ace-redis-cache'));
        }

        $zone = self::api('GET', '/zones/' . self::zone());
        if ($zone['ok']) {
            $name = is_array($zone['result']) && isset($zone['result']['name']) && is_scalar($zone['result']['name']) ? strtolower((string) $zone['result']['name']) : '';
            $message = $name !== ''
                /* translators: %s: the zone's domain name. */
                ? sprintf(__('It works: Cloudflare accepted the token for the zone %s.', 'ace-redis-cache'), $name)
                : __('It works: Cloudflare accepted the token for this zone.', 'ace-redis-cache');
            $covered = $name === '';
            foreach (self::hosts() as $host) {
                if ($host === $name || substr($host, -strlen('.' . $name)) === '.' . $name) {
                    $covered = true;
                }
            }
            if (!$covered) {
                $message .= ' ' . __('That zone does not look like this site\'s domain, so check the zone ID.', 'ace-redis-cache');
            }
            return self::test_result(true, 'ok', $message);
        }
        if (!$zone['reached']) {
            return self::test_result(false, 'unreachable', __('Could not reach the Cloudflare API from this server.', 'ace-redis-cache'));
        }
        if ($zone['code'] === 429) {
            return self::test_result(false, 'rate_limited', __('Cloudflare asked the site to slow down. Try again in a minute.', 'ace-redis-cache'));
        }

        // The zone could not be read. Ask whether the token itself is good.
        $verify = self::$rate_limited ? ['ok' => false, 'reached' => true, 'code' => 429, 'result' => null] : self::api('GET', '/user/tokens/verify');
        if (!$verify['reached']) {
            return self::test_result(false, 'unreachable', __('Could not reach the Cloudflare API from this server.', 'ace-redis-cache'));
        }
        $state = is_array($verify['result']) && isset($verify['result']['status']) ? (string) $verify['result']['status'] : '';
        if ($verify['ok'] && $state === 'active') {
            return self::test_result(false, 'zone_denied', __('The token is valid, but the zone was not found or this token is not allowed to read it. Check the zone ID, and note that this test needs the Zone Read permission as well as Cache Purge.', 'ace-redis-cache'));
        }
        return self::test_result(false, 'token_rejected', __('Cloudflare rejected the token. Check that it was copied in full, is still active and has not expired.', 'ace-redis-cache'));
    }

    private static function test_result($ok, $code, $message) {
        $result = ['ok' => (bool) $ok, 'code' => (string) $code, 'message' => self::scrub($message)];
        if ($code !== 'disabled' && $code !== 'not_configured') {
            $status = self::read_status();
            $status['last_test'] = $result + ['time' => time()];
            self::write_status($status);
        }
        return $result;
    }

    /* ---------------------------------------------------------------------
     * REST
     * ------------------------------------------------------------------- */

    /**
     * @param string   $namespace  The plugin's REST namespace.
     * @param callable $permission Permission callback shared with the other routes.
     */
    public static function register_routes($namespace, callable $permission) {
        register_rest_route($namespace, '/cloudflare/status', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'rest_status'],
            'permission_callback' => $permission,
        ]);
        register_rest_route($namespace, '/cloudflare/test', [
            'methods' => 'POST',
            'callback' => [__CLASS__, 'rest_test'],
            'permission_callback' => $permission,
        ]);
    }

    public static function rest_status() {
        return rest_ensure_response(['success' => true, 'data' => self::status()]);
    }

    public static function rest_test() {
        $result = self::test();
        return rest_ensure_response(['success' => $result['ok'], 'data' => $result, 'status' => self::status()]);
    }

    /* ---------------------------------------------------------------------
     * Settings page
     * ------------------------------------------------------------------- */

    /**
     * Print the settings block. The saved token is never printed: its field shows the
     * placeholder, and an untouched field keeps the saved token.
     *
     * @param array $settings The plugin's settings array.
     */
    public static function render_settings_section(
        #[\SensitiveParameter]
        array $settings
    ) {
        $settings = array_intersect_key($settings, self::default_settings()) + self::default_settings();
        $token_constant = self::token_from_constant();
        $zone_constant = self::zone_from_constant();
        $saved_token = is_string($settings['cloudflare_api_token']) ? $settings['cloudflare_api_token'] : '';
        $placeholder = self::placeholder($token_constant ? (string) ACEREDIS_CLOUDFLARE_TOKEN : $saved_token);
        $zone = $zone_constant ? self::valid_zone((string) ACEREDIS_CLOUDFLARE_ZONE) : self::valid_zone((string) $settings['cloudflare_zone_id']);
        ?>
        <div class="ace-redis-cloudflare" id="ace-redis-cloudflare">
            <h2><?php esc_html_e('Cloudflare', 'ace-redis-cache'); ?></h2>
            <p class="description">
                <?php esc_html_e('Optional, and off by default. When this is switched on, each time the plugin invalidates pages it asks Cloudflare to drop its copies too. The request goes to api.cloudflare.com after the page has been sent to the visitor, and contains your zone ID, your API token and the URLs or cache tags that were invalidated, or this site\'s hostname when the whole cache is cleared. Nothing is sent while this is switched off.', 'ace-redis-cache'); ?>
                <a href="<?php echo esc_url(self::TERMS_URL); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Cloudflare terms of service', 'ace-redis-cache'); ?></a>
                |
                <a href="<?php echo esc_url(self::PRIVACY_URL); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Cloudflare privacy policy', 'ace-redis-cache'); ?></a>
            </p>

            <div class="setting-field">
                <input type="hidden" name="aceredis_cache_settings[cloudflare_enabled]" value="0" />
                <label for="aceredis_cloudflare_enabled">
                    <input type="checkbox" name="aceredis_cache_settings[cloudflare_enabled]" id="aceredis_cloudflare_enabled" value="1" <?php checked(!empty($settings['cloudflare_enabled'])); ?> />
                    <?php esc_html_e('Purge Cloudflare when pages are invalidated', 'ace-redis-cache'); ?>
                </label>
            </div>

            <div class="setting-field">
                <label for="aceredis_cloudflare_zone_id"><?php esc_html_e('Zone ID', 'ace-redis-cache'); ?></label>
                <input type="text" name="aceredis_cache_settings[cloudflare_zone_id]" id="aceredis_cloudflare_zone_id" value="<?php echo esc_attr($zone); ?>" class="regular-text code" maxlength="32" pattern="[A-Fa-f0-9]{32}" autocomplete="off" spellcheck="false" <?php disabled($zone_constant); ?> />
                <p class="description">
                    <?php esc_html_e('The 32 character ID on the zone\'s overview page in the Cloudflare dashboard.', 'ace-redis-cache'); ?>
                    <?php if ($zone_constant) : ?>
                        <strong><?php esc_html_e('Set by the ACEREDIS_CLOUDFLARE_ZONE constant in wp-config.php, which wins over this field.', 'ace-redis-cache'); ?></strong>
                    <?php endif; ?>
                </p>
            </div>

            <div class="setting-field">
                <label for="aceredis_cloudflare_api_token"><?php esc_html_e('API token', 'ace-redis-cache'); ?></label>
                <input type="password" name="aceredis_cache_settings[cloudflare_api_token]" id="aceredis_cloudflare_api_token" value="" placeholder="<?php echo esc_attr($placeholder); ?>" class="regular-text" autocomplete="new-password" spellcheck="false" <?php disabled($token_constant); ?> />
                <p class="description">
                    <?php esc_html_e('A token with the Zone: Cache Purge permission for this zone; add Zone: Read if you want the Test button to confirm the zone. The saved token is never shown again: leave the field empty to keep it.', 'ace-redis-cache'); ?>
                    <?php if ($token_constant) : ?>
                        <strong><?php esc_html_e('Set by the ACEREDIS_CLOUDFLARE_TOKEN constant in wp-config.php, which wins over this field.', 'ace-redis-cache'); ?></strong>
                    <?php endif; ?>
                </p>
                <?php if (!$token_constant && $saved_token !== '') : ?>
                    <label for="aceredis_cloudflare_clear_token">
                        <input type="checkbox" name="aceredis_cache_settings[cloudflare_clear_token]" id="aceredis_cloudflare_clear_token" value="1" />
                        <?php esc_html_e('Forget the saved token', 'ace-redis-cache'); ?>
                    </label>
                <?php endif; ?>
            </div>

            <div class="setting-field">
                <button type="button" class="button" id="ace-redis-cloudflare-test"><?php esc_html_e('Test', 'ace-redis-cache'); ?></button>
                <span class="description"><?php esc_html_e('Checks the saved token and zone with a read-only request. Save your changes first.', 'ace-redis-cache'); ?></span>
                <div id="ace-redis-cloudflare-status" class="ace-redis-cloudflare-status" role="status" aria-live="polite"></div>
            </div>
        </div>
        <?php
    }
}
