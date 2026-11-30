<?php
/**
 * Varnish bridge: when the page cache is invalidated, ban the same pages in a
 * Varnish sitting in front of the site, so the two layers never disagree.
 *
 * Auto-detects Varnish on 127.0.0.1:6081 (a common control panel default). Sites not
 * behind Varnish are unaffected: a ban for a host Varnish never cached is a no-op.
 *
 * Config (wp-config.php):
 *   ACEREDIS_VARNISH       true | false | 'auto' (default 'auto')
 *   ACEREDIS_VARNISH_HOST  'host:port' (default '127.0.0.1:6081')
 * Filters: aceredis_varnish_enabled, aceredis_varnish_hosts (Host headers to ban for),
 *          aceredis_varnish_ban_on_refresh (false keeps Varnish's copy after a background refresh).
 *
 * The VCL turns `PURGE <regex>` into `ban(req.http.host == <host> && req.url ~ <regex>)`,
 * so the request-target is sent raw (an HTTP client would prefix it with "/").
 *
 * @package AceMedia\RedisCache
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) {
    exit;
}

class VarnishBridge {

    /** @var array<string,true> Pending ban regexes, sent once at shutdown. */
    private static $pending = [];

    private static $booted = false;

    private static $available = null;

    public static function boot() {
        if (self::$booted) {
            return;
        }
        self::$booted = true;
        add_action('aceredis_paths_invalidated', [__CLASS__, 'on_paths_invalidated'], 10, 1);
        add_action('aceredis_cache_cleared', [__CLASS__, 'ban_site'], 10, 0);
        add_action('aceredis_page_epoch_bumped', [__CLASS__, 'ban_site'], 10, 0);
        add_action('aceredis_cache_varnish_ban_site', [__CLASS__, 'ban_site'], 10, 0);
    }

    public static function on_paths_invalidated($paths) {
        foreach ((array) $paths as $path) {
            $regex = self::path_regex((string) $path);
            if ($regex !== null) {
                self::queue($regex);
            }
        }
    }

    /**
     * A background refresh has just replaced the stored copy of one page. Varnish still holds
     * the copy it fetched earlier and would keep serving it until its own lifetime ran out, so
     * the refresh reached nobody for up to that long. Ban that page there now.
     *
     * Sent at once, not at shutdown: the page is stored from the output buffer, which can be
     * flushed after the shutdown hook has run.
     *
     * @param string $request_uri The refreshed request's URI (path, with or without a query).
     * @return bool True when at least one ban was accepted.
     */
    public static function refreshed($request_uri) {
        $regex = self::path_regex((string) $request_uri);
        if ($regex === null || !apply_filters('aceredis_varnish_ban_on_refresh', true, (string) $request_uri) || !self::enabled()) {
            return false;
        }
        $sent = false;
        foreach (self::hosts() as $host) {
            $sent = self::send($host, $regex) || $sent;
        }
        return $sent;
    }

    /** Ban every URL for this site. */
    public static function ban_site() {
        self::queue('.');
    }

    /**
     * Anchored regex for one path, ignoring a trailing slash and any query string.
     * Returns null for anything that could not be sent safely as a request-target.
     */
    public static function path_regex($path) {
        $path = (string) wp_parse_url($path, PHP_URL_PATH);
        if ($path === '' || $path[0] !== '/' || preg_match('/[\s\x00-\x1f\x7f]/', $path)) {
            return null;
        }
        $path = rtrim($path, '/');
        return '^' . preg_quote($path, '') . '/?(\?.*)?$';
    }

    private static function queue($regex) {
        if (empty(self::$pending)) {
            add_action('shutdown', [__CLASS__, 'flush'], 100);
        }
        self::$pending[$regex] = true;
    }

    public static function flush() {
        $regexes = array_keys(self::$pending);
        self::$pending = [];
        if (!$regexes || !self::enabled()) {
            return;
        }
        // A site-wide ban covers everything else.
        if (in_array('.', $regexes, true)) {
            $regexes = ['.'];
        }
        foreach (self::hosts() as $host) {
            foreach ($regexes as $regex) {
                self::send($host, $regex);
            }
        }
    }

    private static function enabled() {
        $mode = defined('ACEREDIS_VARNISH') ? ACEREDIS_VARNISH : 'auto';
        if ($mode === 'auto') {
            $mode = self::detect();
        }
        return (bool) apply_filters('aceredis_varnish_enabled', (bool) $mode);
    }

    /** Is something listening on the Varnish port? Cached for 10 minutes. */
    private static function detect() {
        if (self::$available !== null) {
            return self::$available;
        }
        $cached = get_transient('aceredis_varnish_present');
        if ($cached !== false) {
            return self::$available = ($cached === 'yes');
        }
        [$addr, $port] = self::endpoint();
        $sock = @fsockopen($addr, $port, $errno, $errstr, 0.1); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fsockopen -- Varnish PURGE uses a raw regex request-target which the WordPress URL transport would normalise.
        self::$available = (bool) $sock;
        if ($sock) {
            fclose($sock); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Varnish PURGE uses a raw regex request-target which the WordPress URL transport would normalise.
        }
        set_transient('aceredis_varnish_present', self::$available ? 'yes' : 'no', 10 * MINUTE_IN_SECONDS);
        return self::$available;
    }

    private static function endpoint() {
        $hp = defined('ACEREDIS_VARNISH_HOST') ? (string) ACEREDIS_VARNISH_HOST : '127.0.0.1:6081';
        $port = 6081;
        if (preg_match('/^(.+):(\d+)$/', $hp, $m)) {
            $hp = $m[1];
            $port = (int) $m[2];
        }
        return [$hp, $port];
    }

    private static function hosts() {
        $host = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        $hosts = $host !== '' ? [$host] : [];
        if ($host !== '' && strpos($host, 'www.') !== 0) {
            $hosts[] = 'www.' . $host;
        }
        return array_values(array_unique(array_filter((array) apply_filters('aceredis_varnish_hosts', $hosts))));
    }

    private static function send($host, $regex) {
        if (preg_match('/[\s\x00-\x1f\x7f]/', $host . $regex)) {
            return false;
        }
        [$addr, $port] = self::endpoint();
        $sock = @fsockopen($addr, $port, $errno, $errstr, 0.5); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fsockopen -- Varnish PURGE uses a raw regex request-target which the WordPress URL transport would normalise.
        if (!$sock) {
            return false;
        }
        stream_set_timeout($sock, 1);
        fwrite($sock, "PURGE {$regex} HTTP/1.1\r\nHost: {$host}\r\nConnection: close\r\nContent-Length: 0\r\n\r\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Varnish PURGE uses a raw regex request-target which the WordPress URL transport would normalise.
        $status = (string) fgets($sock, 64);
        fclose($sock); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Varnish PURGE uses a raw regex request-target which the WordPress URL transport would normalise.
        $ok = (bool) preg_match('#^HTTP/\S+ 200#', $status);
        if (!$ok && defined('WP_DEBUG') && WP_DEBUG) {
            Logger::problem('AceRedisCache Varnish ban failed for ' . $host . ' ' . $regex . ': ' . trim($status));
        }
        return $ok;
    }
}
