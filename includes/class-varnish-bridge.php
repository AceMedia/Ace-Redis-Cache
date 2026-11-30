<?php
/**
 * Varnish bridge: when the page cache is invalidated, ban the same pages in a
 * Varnish sitting in front of the site, so the two layers never disagree.
 *
 * With no settings at all it looks for Varnish on 127.0.0.1:6081 (a common default). Sites not
 * behind Varnish are unaffected: a ban for a host Varnish never cached is a no-op.
 *
 * Settings (Settings screen): varnish_mode ('auto', 'on', 'off') and varnish_servers
 * (one host:port per line; empty means the default address).
 *
 * Config (wp-config.php), which wins over the settings:
 *   ACEREDIS_VARNISH       true | false | 'auto' (default 'auto')
 *   ACEREDIS_VARNISH_HOST  'host:port', or several separated by commas (default '127.0.0.1:6081')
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

    const DEFAULT_SERVER = '127.0.0.1:6081';
    const DEFAULT_PORT = 6081;
    const MAX_SERVERS = 10;
    const STATUS_OPTION = 'aceredis_varnish_status';
    const PRESENT_TRANSIENT = 'aceredis_varnish_present';

    /** Seconds allowed to open a connection, and to wait for the status line. */
    const CONNECT_TIMEOUT = 0.5;
    const DETECT_TIMEOUT = 0.1;
    const READ_TIMEOUT = 1;

    /** @var array<string,true> Pending ban regexes, sent once at shutdown. */
    private static $pending = [];

    private static $booted = false;

    private static $available = null;

    /** @var array{varnish_mode:string,varnish_servers:string} Settings handed over by configure(). */
    private static $settings = ['varnish_mode' => 'auto', 'varnish_servers' => ''];

    /** @var array<string,string> Servers that could not be reached in this request (server => reason). */
    private static $failed = [];

    /** @var array<string,array> What was sent to each server in this request. */
    private static $round = [];

    private static $persisted = false;

    private static $persist_hooked = false;

    /**
     * Test seam. A callable(array $server, ?string $payload, float $connect_timeout, int $read_timeout)
     * returning ['error' => '', 'detail' => '', 'status_line' => '']. Null uses the raw socket.
     *
     * @var callable|null
     */
    private static $transport = null;

    /** @var array|null Test seam: an in-memory store used in place of options and transients. */
    private static $memory = null;

    /** @var array|null Test seam: constant values used in place of the real constants. */
    private static $constants = null;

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

    /* ---------------------------------------------------------------------
     * Settings
     * ------------------------------------------------------------------- */

    /** @return array{varnish_mode:string,varnish_servers:string} */
    public static function default_settings() {
        return ['varnish_mode' => 'auto', 'varnish_servers' => ''];
    }

    /**
     * Hand the saved settings to the bridge. Call before boot(); safe to call again.
     *
     * @param array $settings The plugin settings (only varnish_mode and varnish_servers are read).
     */
    public static function configure(array $settings) {
        $clean = self::sanitize_settings($settings, false);
        self::$settings = array_merge(self::default_settings(), $clean);
        self::$available = null;
    }

    /**
     * Clean the two Varnish settings. Only the keys present in the input come back, so a form
     * whose fields are disabled (a constant is in charge) leaves the stored values alone.
     *
     * @param array $input          Raw settings.
     * @param bool  $forget_detected Forget the remembered detection result (the default; used on save).
     * @return array Any of varnish_mode, varnish_servers.
     */
    public static function sanitize_settings(array $input, $forget_detected = true): array {
        $out = [];
        if (array_key_exists('varnish_mode', $input)) {
            $out['varnish_mode'] = self::normalise_mode($input['varnish_mode']);
        }
        if (array_key_exists('varnish_servers', $input)) {
            $out['varnish_servers'] = implode("\n", self::parse_servers($input['varnish_servers']));
        }
        if ($forget_detected && $out) {
            // The address list may have changed: look again on the next purge.
            self::$available = null;
            self::forget(self::PRESENT_TRANSIENT);
        }
        return $out;
    }

    /**
     * Turn a list of addresses (one per line, or separated by commas) into valid, unique
     * "host:port" strings. Bad entries are dropped; a missing port means 6081.
     *
     * @param string|array $raw
     * @return string[]
     */
    public static function parse_servers($raw) {
        if (is_array($raw)) {
            $raw = implode("\n", array_filter($raw, 'is_scalar'));
        }
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $out = [];
        foreach (preg_split('/[\r\n,;]+/', $raw) as $line) {
            $server = self::parse_server($line);
            if ($server !== null && !isset($out[$server['key']])) {
                $out[$server['key']] = true;
                if (count($out) >= self::MAX_SERVERS) {
                    break;
                }
            }
        }
        return array_keys($out);
    }

    /**
     * @param string $line "host", "host:port", "[ipv6]" or "[ipv6]:port".
     * @return array{host:string,port:int,key:string}|null
     */
    private static function parse_server($line) {
        $line = strtolower(trim((string) $line));
        if ($line === '' || strlen($line) > 270) {
            return null;
        }
        if (preg_match('/^\[([0-9a-f:.]+)\](?::(\d{1,5}))?$/', $line, $m)) {
            if (!filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                return null;
            }
            $host = '[' . $m[1] . ']';
        } elseif (preg_match('/^([a-z0-9._-]+)(?::(\d{1,5}))?$/', $line, $m)) {
            $host = $m[1];
            if (preg_match('/^[0-9.]+$/', $host)) {
                if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    return null;
                }
            } elseif (strlen($host) > 253 || !preg_match('/^[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?(\.[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?)*$/', $host)) {
                return null;
            }
        } else {
            return null;
        }
        $port = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : self::DEFAULT_PORT;
        if ($port < 1 || $port > 65535) {
            return null;
        }
        return ['host' => $host, 'port' => $port, 'key' => $host . ':' . $port];
    }

    private static function normalise_mode($mode) {
        if (is_string($mode)) {
            $mode = strtolower(trim($mode));
        }
        if ($mode === 'auto') {
            return 'auto';
        }
        if ($mode === true || $mode === 1 || in_array($mode, ['on', '1', 'true', 'yes'], true)) {
            return 'on';
        }
        if ($mode === false || $mode === null || $mode === 0 || in_array($mode, ['off', '0', 'false', 'no', ''], true)) {
            return 'off';
        }
        return is_string($mode) ? 'auto' : ($mode ? 'on' : 'off');
    }

    /** A constant's value, or null when it is not defined. */
    private static function constant_value($name) {
        if (is_array(self::$constants)) {
            return array_key_exists($name, self::$constants) ? self::$constants[$name] : null;
        }
        return defined($name) ? constant($name) : null;
    }

    /** @return string 'auto', 'on' or 'off', after the constant has had its say. */
    private static function mode() {
        $constant = self::constant_value('ACEREDIS_VARNISH');
        if ($constant !== null) {
            // As before the settings existed: 'auto' is automatic, anything else is on or off by truth.
            return $constant === 'auto' ? 'auto' : (is_string($constant) ? self::normalise_constant_string($constant) : ($constant ? 'on' : 'off'));
        }
        return self::normalise_mode(self::$settings['varnish_mode']);
    }

    private static function normalise_constant_string($value) {
        $mode = self::normalise_mode($value);
        // An unrecognised non-empty string was truthy, so it switched the bridge on.
        return ($mode === 'auto' && strtolower(trim($value)) !== 'auto') ? 'on' : $mode;
    }

    /** @return string[] The "host:port" addresses purges go to; never empty. */
    public static function server_list() {
        $constant = self::constant_value('ACEREDIS_VARNISH_HOST');
        $list = $constant !== null ? self::parse_servers($constant) : self::parse_servers(self::$settings['varnish_servers']);
        return $list ? $list : [self::DEFAULT_SERVER];
    }

    /** @return array<int,array{host:string,port:int,key:string}> */
    private static function servers() {
        $out = [];
        foreach (self::server_list() as $key) {
            $server = self::parse_server($key);
            if ($server !== null) {
                $out[] = $server;
            }
        }
        return $out;
    }

    /* ---------------------------------------------------------------------
     * Purging
     * ------------------------------------------------------------------- */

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
        self::finish();
        return $sent;
    }

    /** Ban every URL for this site (queued, sent at shutdown). */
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
            add_action('shutdown', [__CLASS__, 'send_pending'], 100);
        }
        self::$pending[$regex] = true;
    }

    /** Shutdown: send what was queued during the request to every server. */
    public static function send_pending() {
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
        self::finish();
    }

    /**
     * Full flush: ban the whole site on every server now, and record what each one said.
     * Anything still queued is covered by the site-wide ban and dropped.
     *
     * Asked for on purpose, so in automatic mode it is sent even when no Varnish was detected.
     * Nothing is sent when Varnish support is off.
     *
     * @return bool True when every server accepted the ban for every host name.
     */
    public static function flush(): bool {
        self::$pending = [];
        if (self::mode() === 'off') {
            return false;
        }
        $hosts = self::hosts();
        $servers = self::server_list();
        if (!$hosts) {
            return false;
        }
        // A deliberate flush gets a fresh try at servers that failed earlier in this request.
        self::$failed = [];
        self::$persisted = false;
        foreach ($servers as $key) {
            unset(self::$round[$key]);
        }
        foreach ($hosts as $host) {
            self::send($host, '.');
        }
        self::finish();
        foreach ($servers as $key) {
            if (empty(self::$round[$key]['ok'])) {
                return false;
            }
        }
        return true;
    }

    private static function enabled() {
        $mode = self::mode();
        $on = $mode === 'on' || ($mode === 'auto' && self::detect());
        return (bool) apply_filters('aceredis_varnish_enabled', $on);
    }

    /** Is something listening on any configured address? Remembered for 10 minutes. */
    private static function detect() {
        if (self::$available !== null) {
            return self::$available;
        }
        $cached = self::recall(self::PRESENT_TRANSIENT);
        if ($cached === 'yes' || $cached === 'no') {
            return self::$available = ($cached === 'yes');
        }
        return self::$available = (bool) self::probe();
    }

    /**
     * Open and close a connection to each server, sending nothing, and remember whether any answered.
     *
     * @return string[] The servers that are listening.
     */
    private static function probe() {
        $listening = [];
        foreach (self::servers() as $server) {
            $raw = self::transport($server, null, self::DETECT_TIMEOUT, self::READ_TIMEOUT);
            if ($raw['error'] === '') {
                $listening[] = $server['key'];
            }
        }
        self::$available = (bool) $listening;
        self::remember(self::PRESENT_TRANSIENT, $listening ? 'yes' : 'no', 600);
        return $listening;
    }

    private static function hosts() {
        $host = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        $hosts = $host !== '' ? [$host] : [];
        if ($host !== '' && strpos($host, 'www.') !== 0) {
            $hosts[] = 'www.' . $host;
        }
        return array_values(array_unique(array_filter((array) apply_filters('aceredis_varnish_hosts', $hosts))));
    }

    /**
     * Send one ban to every server. A server that could not be reached earlier in this request
     * is not tried again.
     *
     * @return bool True when at least one server accepted it.
     */
    private static function send($host, $regex) {
        if (preg_match('/[\s\x00-\x1f\x7f]/', $host . $regex)) {
            return false;
        }
        $accepted = false;
        foreach (self::servers() as $server) {
            $key = $server['key'];
            if (isset(self::$failed[$key])) {
                if (isset(self::$round[$key])) {
                    self::$round[$key]['skipped']++;
                }
                continue;
            }
            $result = self::request($server, $host, $regex);
            self::record($key, $regex === '.' ? 'site' : 'path', $result);
            if ($result['ok']) {
                $accepted = true;
                continue;
            }
            if (!$result['reachable']) {
                self::$failed[$key] = $result['reason'];
            }
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Logger::problem('AceRedisCache Varnish ban failed at ' . $key . ' for ' . $host . ' ' . $regex . ': ' . ($result['status_line'] !== '' ? $result['status_line'] : $result['reason']));
            }
        }
        return $accepted;
    }

    /**
     * Send one PURGE to one server and say what happened.
     *
     * @return array{ok:bool,reachable:bool,reason:string,status_line:string,detail:string}
     */
    private static function request(array $server, $host, $target) {
        $payload = "PURGE {$target} HTTP/1.1\r\nHost: {$host}\r\nConnection: close\r\nContent-Length: 0\r\n\r\n";
        return self::classify(self::transport($server, $payload, self::CONNECT_TIMEOUT, self::READ_TIMEOUT));
    }

    /**
     * Reasons: ok, refused (answered, would not take the method), unexpected (answered with
     * something else), no_response, no_listener, timeout, unreachable.
     */
    private static function classify(array $raw) {
        $line = trim(isset($raw['status_line']) ? (string) $raw['status_line'] : '');
        $line = (string) preg_replace('/[^\x20-\x7e]/', '', substr($line, 0, 120));
        $error = isset($raw['error']) ? (string) $raw['error'] : '';
        $out = ['ok' => false, 'reachable' => false, 'reason' => $error, 'status_line' => $line, 'detail' => isset($raw['detail']) ? (string) $raw['detail'] : ''];
        if ($error !== '') {
            if (!in_array($error, ['no_listener', 'timeout', 'unreachable'], true)) {
                $out['reason'] = 'unreachable';
            }
            return $out;
        }
        if (!preg_match('#^HTTP/\S+ (\d{3})#', $line, $m)) {
            $out['reason'] = 'no_response';
            return $out;
        }
        $out['reachable'] = true;
        $code = (int) $m[1];
        if ($code >= 200 && $code < 300) {
            $out['ok'] = true;
            $out['reason'] = 'ok';
        } elseif (in_array($code, [401, 403, 405, 501], true)) {
            $out['reason'] = 'refused';
        } else {
            $out['reason'] = 'unexpected';
        }
        return $out;
    }

    /**
     * Talk to one server. With no payload the connection is opened and closed, nothing is sent.
     *
     * @return array{error:string,detail:string,status_line:string}
     */
    private static function transport(array $server, $payload, $connect_timeout, $read_timeout) {
        if (self::$transport !== null) {
            $raw = call_user_func(self::$transport, $server, $payload, $connect_timeout, $read_timeout);
            return array_merge(['error' => '', 'detail' => '', 'status_line' => ''], is_array($raw) ? $raw : ['error' => 'unreachable']);
        }
        $out = ['error' => '', 'detail' => '', 'status_line' => ''];
        $errno = 0;
        $errstr = '';
        $started = microtime(true);
        $sock = @fsockopen($server['host'], $server['port'], $errno, $errstr, $connect_timeout); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fsockopen -- Varnish PURGE uses a raw regex request-target which the WordPress URL transport would normalise.
        if (!$sock) {
            $refused = defined('SOCKET_ECONNREFUSED') ? SOCKET_ECONNREFUSED : 111;
            $timed_out = defined('SOCKET_ETIMEDOUT') ? SOCKET_ETIMEDOUT : 110;
            $out['detail'] = trim((string) $errstr);
            if ($errno === $refused || stripos($errstr, 'refused') !== false) {
                $out['error'] = 'no_listener';
            } elseif ($errno === $timed_out || stripos($errstr, 'timed out') !== false || (microtime(true) - $started) >= $connect_timeout) {
                $out['error'] = 'timeout';
            } else {
                $out['error'] = 'unreachable';
            }
            return $out;
        }
        if ($payload !== null) {
            stream_set_timeout($sock, (int) $read_timeout);
            fwrite($sock, $payload); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Varnish PURGE uses a raw regex request-target which the WordPress URL transport would normalise.
            $out['status_line'] = (string) fgets($sock, 128);
            $meta = stream_get_meta_data($sock);
            if ($out['status_line'] === '' && !empty($meta['timed_out'])) {
                $out['error'] = 'timeout';
            }
        }
        fclose($sock); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Varnish PURGE uses a raw regex request-target which the WordPress URL transport would normalise.
        return $out;
    }

    /* ---------------------------------------------------------------------
     * Status
     * ------------------------------------------------------------------- */

    /** Note what one server said. Several sends in a request are folded into one entry. */
    private static function record($key, $kind, array $result) {
        if (!isset(self::$round[$key])) {
            self::$round[$key] = ['time' => time(), 'kind' => $kind, 'ok' => true, 'reason' => 'ok', 'status_line' => '', 'sent' => 0, 'accepted' => 0, 'skipped' => 0];
        }
        $entry = &self::$round[$key];
        $entry['sent']++;
        if ($kind === 'site') {
            $entry['kind'] = 'site';
        }
        if ($result['ok']) {
            $entry['accepted']++;
            if ($entry['ok']) {
                $entry['status_line'] = $result['status_line'];
            }
        } elseif ($entry['ok']) {
            // Keep the first failure: it is the one that explains the rest.
            $entry['ok'] = false;
            $entry['reason'] = $result['reason'];
            $entry['status_line'] = $result['status_line'];
        }
        unset($entry);
    }

    /** Store this request's results: now if shutdown is under way, otherwise once at shutdown. */
    private static function finish() {
        if (!self::$round || self::$persisted) {
            return;
        }
        if (is_array(self::$memory) || !function_exists('did_action') || did_action('shutdown')) {
            self::persist();
            return;
        }
        if (!self::$persist_hooked) {
            self::$persist_hooked = true;
            add_action('shutdown', [__CLASS__, 'persist'], 101);
        }
    }

    /** Write the status option. At most once per request. */
    public static function persist() {
        if (self::$persisted || !self::$round) {
            return;
        }
        self::$persisted = true;
        $stored = self::stored_status();
        $next = [];
        $changed = false;
        foreach (self::server_list() as $key) {
            if (isset(self::$round[$key])) {
                $next[$key] = self::$round[$key];
                $old = isset($stored[$key]) ? $stored[$key] : null;
                // Busy sites purge all day: do not rewrite an unchanged happy result within a minute.
                if (!$old || empty($old['ok']) || !$next[$key]['ok'] || $old['kind'] !== $next[$key]['kind'] || ($next[$key]['time'] - (int) $old['time']) >= 60) {
                    $changed = true;
                }
            } elseif (isset($stored[$key])) {
                $next[$key] = $stored[$key];
            }
        }
        if (count($next) !== count($stored)) {
            $changed = true;
        }
        if ($changed) {
            self::remember(self::STATUS_OPTION, ['servers' => $next], 0);
        }
    }

    /** @return array<string,array> The stored last result per server. */
    private static function stored_status() {
        $stored = self::recall(self::STATUS_OPTION);
        $servers = (is_array($stored) && isset($stored['servers']) && is_array($stored['servers'])) ? $stored['servers'] : [];
        $out = [];
        foreach ($servers as $key => $entry) {
            if (is_string($key) && is_array($entry) && isset($entry['time'], $entry['kind'], $entry['reason'])) {
                $out[$key] = array_merge(['ok' => false, 'status_line' => '', 'sent' => 0, 'accepted' => 0, 'skipped' => 0], $entry);
            }
        }
        return $out;
    }

    private static function recall($name) {
        if (is_array(self::$memory)) {
            return array_key_exists($name, self::$memory) ? self::$memory[$name] : false;
        }
        if ($name === self::STATUS_OPTION) {
            return function_exists('get_option') ? get_option($name, false) : false;
        }
        return function_exists('get_transient') ? get_transient($name) : false;
    }

    private static function remember($name, $value, $ttl) {
        if (is_array(self::$memory)) {
            self::$memory[$name] = $value;
            return;
        }
        if ($name === self::STATUS_OPTION) {
            if (function_exists('update_option')) {
                update_option($name, $value, false);
            }
            return;
        }
        if (function_exists('set_transient')) {
            set_transient($name, $value, $ttl);
        }
    }

    private static function forget($name) {
        if (is_array(self::$memory)) {
            unset(self::$memory[$name]);
            return;
        }
        if (function_exists('delete_transient')) {
            delete_transient($name);
        }
    }

    /**
     * Everything the settings screen and WP-CLI show.
     *
     * @param bool $probe Open a connection to each server now (nothing is sent) to see which are
     *                    listening. Without it the remembered detection result is reported.
     * @return array
     */
    public static function status($probe = false) {
        $mode_constant = self::constant_value('ACEREDIS_VARNISH') !== null;
        $servers_constant = self::constant_value('ACEREDIS_VARNISH_HOST') !== null;
        $servers = self::server_list();
        $listening = null;
        if ($probe) {
            $listening = self::probe();
            $detected = (bool) $listening;
            $how = 'probe';
        } else {
            $cached = self::$available !== null ? (self::$available ? 'yes' : 'no') : self::recall(self::PRESENT_TRANSIENT);
            $detected = ($cached === 'yes' || $cached === 'no') ? ($cached === 'yes') : null;
            $how = $detected === null ? 'not_checked' : 'remembered';
        }
        $mode = self::mode();
        $stored = self::stored_status();
        $last = [];
        foreach ($servers as $key) {
            $entry = isset(self::$round[$key]) ? self::$round[$key] : (isset($stored[$key]) ? $stored[$key] : null);
            if ($entry !== null) {
                $entry['message'] = self::sentence($entry['reason'], $entry['status_line']);
            }
            $last[$key] = $entry;
        }
        return [
            'mode' => $mode,
            'mode_setting' => self::normalise_mode(self::$settings['varnish_mode']),
            'servers' => $servers,
            'constants' => [
                'any' => $mode_constant || $servers_constant,
                'mode' => $mode_constant,
                'servers' => $servers_constant,
            ],
            'detected' => $detected,
            'detected_how' => $how,
            'listening' => $listening,
            'active' => $mode === 'on' || ($mode === 'auto' && $detected === true),
            'hosts' => self::hosts(),
            'last' => $last,
        ];
    }

    /**
     * The status as plain sentences, for the settings screen and WP-CLI.
     *
     * @param array|null $status A status() result; fetched (without probing) when omitted.
     * @return string[]
     */
    public static function describe($status = null) {
        if (!is_array($status)) {
            $status = self::status();
        }
        $lines = [];
        if ($status['mode'] === 'off') {
            $lines[] = __('Varnish support is off. Nothing is sent.', 'ace-redis-cache');
        } elseif ($status['mode'] === 'on') {
            $lines[] = __('Varnish support is on. Purges are always sent.', 'ace-redis-cache');
        } else {
            $lines[] = __('Varnish support is automatic. Purges are sent when a server is listening.', 'ace-redis-cache');
        }
        if (!empty($status['constants']['any'])) {
            $lines[] = __('A constant in wp-config.php is in charge of part of this and wins over the settings.', 'ace-redis-cache');
        }
        if ($status['detected'] === true) {
            $lines[] = is_array($status['listening'])
                /* translators: %s: list of server addresses */
                ? sprintf(__('Detected: a connection opened just now to %s.', 'ace-redis-cache'), implode(', ', $status['listening']))
                : __('Detected: a server was listening when last checked (checked every 10 minutes).', 'ace-redis-cache');
        } elseif ($status['detected'] === false) {
            $lines[] = is_array($status['listening'])
                ? __('Not detected: none of the addresses accepted a connection just now.', 'ace-redis-cache')
                : __('Not detected: nothing was listening when last checked (checked every 10 minutes).', 'ace-redis-cache');
        } else {
            $lines[] = __('Not checked yet.', 'ace-redis-cache');
        }
        foreach ($status['last'] as $server => $entry) {
            if (!is_array($entry)) {
                /* translators: %s: server address */
                $lines[] = sprintf(__('%s: nothing has been sent yet.', 'ace-redis-cache'), $server);
                continue;
            }
            $what = $entry['kind'] === 'site' ? __('whole site ban', 'ace-redis-cache') : __('page purge', 'ace-redis-cache');
            $when = function_exists('wp_date') ? wp_date('Y-m-d H:i:s', (int) $entry['time']) : gmdate('Y-m-d H:i:s', (int) $entry['time']);
            /* translators: 1: server address, 2: what was sent, 3: date and time, 4: outcome sentence */
            $line = sprintf(__('%1$s: last sent a %2$s at %3$s. %4$s', 'ace-redis-cache'), $server, $what, $when, self::sentence($entry['reason'], $entry['status_line']));
            if ($entry['status_line'] !== '') {
                $line .= ' (' . $entry['status_line'] . ')';
            }
            $lines[] = $line;
        }
        return $lines;
    }

    /** What an outcome means, in a plain sentence. */
    private static function sentence($reason, $status_line = '') {
        switch ($reason) {
            case 'ok':
                return __('The server answered and accepted the request.', 'ace-redis-cache');
            case 'refused':
                return __('The server answered but refused the request. This usually means its access list does not allow this address.', 'ace-redis-cache');
            case 'unexpected':
                return __('The server answered, but not the way a purge is answered. Check that it is a Varnish set up to handle PURGE requests.', 'ace-redis-cache');
            case 'no_response':
                return __('The connection opened but nothing readable came back.', 'ace-redis-cache');
            case 'no_listener':
                return __('Nothing is listening at this address.', 'ace-redis-cache');
            case 'timeout':
                return __('The server did not answer in time.', 'ace-redis-cache');
            default:
                return __('The address could not be reached.', 'ace-redis-cache');
        }
    }

    /**
     * Send each server a PURGE for a path that cannot exist, which changes nothing, and report
     * what came back. Runs whatever the mode, so an address can be checked before switching on.
     *
     * @return array<int,array{server:string,reachable:bool,ok:bool,reason:string,status_line:string,message:string}>
     */
    public static function test() {
        $hosts = self::hosts();
        $host = $hosts ? $hosts[0] : 'localhost';
        $token = function_exists('wp_generate_password') ? wp_generate_password(12, false) : bin2hex(random_bytes(6));
        $target = '^/__aceredis-varnish-test-' . preg_replace('/[^A-Za-z0-9]/', '', $token) . '$';
        $out = [];
        $any = false;
        foreach (self::servers() as $server) {
            $result = self::request($server, $host, $target);
            if ($result['reachable']) {
                $any = true;
                unset(self::$failed[$server['key']]);
            }
            $out[] = [
                'server' => $server['key'],
                'reachable' => $result['reachable'],
                'ok' => $result['ok'],
                'reason' => $result['reason'],
                'status_line' => $result['status_line'],
                'message' => self::sentence($result['reason'], $result['status_line']),
            ];
        }
        // The test is fresher than the remembered detection result.
        self::$available = $any;
        self::remember(self::PRESENT_TRANSIENT, $any ? 'yes' : 'no', 600);
        return $out;
    }

    /* ---------------------------------------------------------------------
     * REST
     * ------------------------------------------------------------------- */

    /**
     * @param string   $namespace  REST namespace, such as 'ace-redis-cache/v1'.
     * @param callable $permission Permission callback: administrators only, nonce checked on POST.
     */
    public static function register_routes($namespace, callable $permission) {
        register_rest_route($namespace, '/varnish/status', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'rest_status'],
            'permission_callback' => $permission,
        ]);
        register_rest_route($namespace, '/varnish/test', [
            'methods' => 'POST',
            'callback' => [__CLASS__, 'rest_test'],
            'permission_callback' => $permission,
        ]);
        register_rest_route($namespace, '/varnish/flush', [
            'methods' => 'POST',
            'callback' => [__CLASS__, 'rest_flush'],
            'permission_callback' => $permission,
        ]);
    }

    public static function rest_status() {
        $status = self::status(true);
        return rest_ensure_response(['success' => true, 'data' => $status, 'lines' => self::describe($status)]);
    }

    public static function rest_test() {
        $results = self::test();
        $lines = [];
        foreach ($results as $row) {
            $lines[] = $row['server'] . ': ' . $row['message'] . ($row['status_line'] !== '' ? ' (' . $row['status_line'] . ')' : '');
        }
        return rest_ensure_response(['success' => true, 'data' => ['results' => $results], 'lines' => $lines]);
    }

    public static function rest_flush() {
        $ok = self::flush();
        $status = self::status();
        if (self::mode() === 'off') {
            $message = __('Varnish support is off, so nothing was sent.', 'ace-redis-cache');
        } elseif ($ok) {
            $message = __('The whole site was banned on every server.', 'ace-redis-cache');
        } else {
            $message = __('The flush was not accepted by every server.', 'ace-redis-cache');
        }
        $lines = [$message];
        foreach ($status['last'] as $server => $entry) {
            if (is_array($entry)) {
                $lines[] = $server . ': ' . $entry['message'] . ($entry['status_line'] !== '' ? ' (' . $entry['status_line'] . ')' : '');
            }
        }
        return rest_ensure_response(['success' => $ok, 'message' => $message, 'data' => $status, 'lines' => $lines]);
    }

    /* ---------------------------------------------------------------------
     * Settings screen
     * ------------------------------------------------------------------- */

    /**
     * Echo the Varnish block for the settings form. Behaviour comes from
     * assets/src/js/components/varnish-panel.js; there is no inline script.
     *
     * @param array $settings The saved plugin settings.
     */
    public static function render_settings_section(array $settings) {
        $saved = array_merge(self::default_settings(), self::sanitize_settings($settings, false));
        $mode_locked = self::constant_value('ACEREDIS_VARNISH') !== null;
        $servers_locked = self::constant_value('ACEREDIS_VARNISH_HOST') !== null;
        $mode = $mode_locked ? self::mode() : $saved['varnish_mode'];
        $servers = $servers_locked ? implode("\n", self::server_list()) : $saved['varnish_servers'];
        $modes = [
            'auto' => __('Automatic: use Varnish when a server is listening', 'ace-redis-cache'),
            'on' => __('On: always send purges', 'ace-redis-cache'),
            'off' => __('Off: never send purges', 'ace-redis-cache'),
        ];
        ?>
        <div id="ace-redis-varnish-panel" class="ace-redis-varnish-panel"
            data-working="<?php echo esc_attr__('Working...', 'ace-redis-cache'); ?>"
            data-failed="<?php echo esc_attr__('The request failed. Reload the page and try again.', 'ace-redis-cache'); ?>"
            data-confirm="<?php echo esc_attr__('Ban every page of this site in Varnish? Pages are fetched again as they are next visited.', 'ace-redis-cache'); ?>">
            <h3><?php esc_html_e('Varnish', 'ace-redis-cache'); ?></h3>
            <p class="description"><?php esc_html_e('When pages are cleared here, the same pages are cleared in a Varnish in front of the site. The server must be set up to accept PURGE requests from this address: the plugin never changes server configuration.', 'ace-redis-cache'); ?></p>
            <div class="settings-form">
                <div class="setting-row">
                    <div class="setting-label">
                        <label for="aceredis_varnish_mode"><?php esc_html_e('Varnish support', 'ace-redis-cache'); ?></label>
                    </div>
                    <div class="setting-field">
                        <select name="aceredis_cache_settings[varnish_mode]" id="aceredis_varnish_mode" <?php disabled($mode_locked); ?>>
                            <?php foreach ($modes as $value => $label) : ?>
                                <option value="<?php echo esc_attr($value); ?>" <?php selected($mode, $value); ?>><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($mode_locked) : ?>
                            <p class="description"><strong><?php esc_html_e('Set by the ACEREDIS_VARNISH constant in wp-config.php, which wins over this setting.', 'ace-redis-cache'); ?></strong></p>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="setting-row">
                    <div class="setting-label">
                        <label for="aceredis_varnish_servers"><?php esc_html_e('Varnish servers', 'ace-redis-cache'); ?></label>
                    </div>
                    <div class="setting-field">
                        <textarea name="aceredis_cache_settings[varnish_servers]" id="aceredis_varnish_servers" rows="3" cols="40" class="regular-text code" placeholder="<?php echo esc_attr(self::DEFAULT_SERVER); ?>" spellcheck="false" <?php disabled($servers_locked); ?>><?php echo esc_textarea($servers); ?></textarea>
                        <p class="description"><?php
                            /* translators: 1: default server address, 2: maximum number of servers */
                            echo esc_html(sprintf(__('One address per line, as host:port. Leave empty for %1$s. Up to %2$d servers; every purge goes to each of them.', 'ace-redis-cache'), self::DEFAULT_SERVER, self::MAX_SERVERS));
                        ?></p>
                        <?php if ($servers_locked) : ?>
                            <p class="description"><strong><?php esc_html_e('Set by the ACEREDIS_VARNISH_HOST constant in wp-config.php, which wins over this setting.', 'ace-redis-cache'); ?></strong></p>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="setting-row">
                    <div class="setting-label"><label for="aceredis_enable_esi"><?php esc_html_e('Public edge fragments', 'ace-redis-cache'); ?></label></div>
                    <div class="setting-field">
                        <input type="hidden" name="aceredis_cache_settings[enable_esi]" value="0" />
                        <label><input type="checkbox" id="aceredis_enable_esi" name="aceredis_cache_settings[enable_esi]" value="1" <?php checked($settings['enable_esi'] ?? PublicFragments::has_token()); ?> /> <?php esc_html_e('Serve registered public text fragments through Varnish ESI', 'ace-redis-cache'); ?></label>
                        <p class="description"><?php esc_html_e('Requires matching Varnish configuration and ACEREDIS_PUBLIC_ESI_TOKEN in wp-config.php. Private and signed-in requests bypass shared fragments.', 'ace-redis-cache'); ?></p>
                    </div>
                </div>
                <div class="setting-row">
                    <div class="setting-label"><?php esc_html_e('Check and flush', 'ace-redis-cache'); ?></div>
                    <div class="setting-field">
                        <p>
                            <button type="button" class="button button-secondary" id="ace-redis-varnish-test"><?php esc_html_e('Test Varnish', 'ace-redis-cache'); ?></button>
                            <button type="button" class="button button-secondary" id="ace-redis-varnish-flush"><?php esc_html_e('Flush Varnish', 'ace-redis-cache'); ?></button>
                        </p>
                        <p class="description"><?php esc_html_e('The test sends a purge for a page that cannot exist, so nothing is removed. Both use the saved settings: save first after changing the addresses.', 'ace-redis-cache'); ?></p>
                        <div id="ace-redis-varnish-result" role="status" aria-live="polite"></div>
                        <div id="ace-redis-varnish-status" role="status" aria-live="polite"></div>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    /* ---------------------------------------------------------------------
     * WP-CLI
     * ------------------------------------------------------------------- */

    /**
     * Show, test or flush the Varnish in front of the site.
     *
     * ## OPTIONS
     *
     * <action>
     * : What to do. status shows the mode, the servers and the last purge sent to each.
     * test sends each server a purge for a page that cannot exist and reports the answer.
     * flush bans the whole site on every server.
     * ---
     * options:
     *   - status
     *   - test
     *   - flush
     * ---
     *
     * [--format=<format>]
     * : table or json.
     * ---
     * default: table
     * options:
     *   - table
     *   - json
     * ---
     *
     * ## EXAMPLES
     *
     *     wp aceredis varnish status
     *     wp aceredis varnish test --format=json
     *     wp aceredis varnish flush
     */
    public static function cli($args, $assoc) {
        $action = isset($args[0]) ? (string) $args[0] : 'status';
        $json = (isset($assoc['format']) ? $assoc['format'] : 'table') === 'json';

        if ($action === 'status') {
            $status = self::status(true);
            if ($json) {
                \WP_CLI::line(wp_json_encode($status));
                return;
            }
            foreach (self::describe($status) as $line) {
                \WP_CLI::line($line);
            }
            return;
        }

        if ($action === 'test') {
            $results = self::test();
            if ($json) {
                \WP_CLI::line(wp_json_encode($results));
            } else {
                $rows = [];
                foreach ($results as $row) {
                    $rows[] = [
                        'server' => $row['server'],
                        'reachable' => $row['reachable'] ? 'yes' : 'no',
                        'answer' => $row['status_line'] !== '' ? $row['status_line'] : '-',
                        'meaning' => $row['message'],
                    ];
                }
                \WP_CLI\Utils\format_items('table', $rows, ['server', 'reachable', 'answer', 'meaning']);
            }
            // A server that does not accept purges is a failure for scripts.
            foreach ($results as $row) {
                if (!$row['ok']) {
                    \WP_CLI::halt(1);
                }
            }
            return;
        }

        if ($action === 'flush') {
            $ok = self::flush();
            $status = self::status();
            if ($json) {
                \WP_CLI::line(wp_json_encode(['success' => $ok, 'last' => $status['last']]));
                if (!$ok) {
                    \WP_CLI::halt(1);
                }
                return;
            }
            if ($status['mode'] === 'off') {
                \WP_CLI::error('Varnish support is off, so nothing was sent.');
            }
            foreach ($status['last'] as $server => $entry) {
                if (is_array($entry)) {
                    \WP_CLI::line($server . ': ' . $entry['message'] . ($entry['status_line'] !== '' ? ' (' . $entry['status_line'] . ')' : ''));
                }
            }
            if (!$ok) {
                \WP_CLI::error('The flush was not accepted by every server.');
            }
            \WP_CLI::success('The whole site was banned on every server.');
            return;
        }

        \WP_CLI::error('Unknown action. Use status, test or flush.');
    }
}
