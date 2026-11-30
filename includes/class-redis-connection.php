<?php
/**
 * Redis Connection Management Class
 * 
 * Handles Redis connection management, circuit breaker pattern,
 * and connection retry logic with TLS support.
 *
 * Circuit Breaker Bypass Logic:
 * - Admin requests: Always bypass circuit breaker
 * - Local IP connections (127.0.0.1, localhost, private IPs): Always bypass
 * - Guest frontend requests: Respect circuit breaker to protect user experience
 *
 * @package AceMedia\RedisCache
 * @since 0.5.0
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

// This file is also loaded on its own (before the autoloader, and by the command line tools).
if (!class_exists(__NAMESPACE__ . '\\ConnectionSettings', false)) {
    require_once __DIR__ . '/class-connection-settings.php';
}
if (!class_exists(__NAMESPACE__ . '\\Sentinel', false)) {
    require_once __DIR__ . '/class-sentinel.php';
}
if (!class_exists(__NAMESPACE__ . '\\ClusterAdapter', false)) {
    require_once __DIR__ . '/class-cluster-adapter.php';
}

class RedisConnection {
    
    private $redis;
    private $settings;
    private $persistent_id = 'aceredis_cache';
    private const CIRCUIT_BREAKER_KEY = 'aceredis_circuit_breaker';
    private const CIRCUIT_BREAKER_WINDOW = 60; // Seconds to keep circuit open
    /** @var bool The last attempt to reach Redis from this object failed. */
    private $unavailable = false;
    /** @var float When a connection attempt from this object last failed (0 = it has not). */
    private $connect_failed_at = 0.0;
    /** @var callable|null Flushes this site's cached pages after an outage (see OutageMarker). */
    private static $page_recovery = null;
    /** @var array Results of probe() for this request, by connection details. */
    private static $probe_results = [];
    
    /**
     * Constructor
     *
     * @param array $settings Redis connection settings
     */
    public function __construct(
        #[\SensitiveParameter]
        $settings
    ) {
        $this->settings = $settings;
    }
    
    /**
     * Get Redis connection with circuit breaker pattern
     *
     * @param bool $force_reconnect Force a new connection
     * @param bool $bypass_circuit_breaker Bypass circuit breaker for admin/local requests
     * @return \Redis|null Redis instance or null if connection fails
     */
    public function get_connection($force_reconnect = false, $bypass_circuit_breaker = false) {
        // Use a DEDICATED page-cache connection — NOT the object cache's shared connection. The object
        // cache drop-in sets its connection to the igbinary serializer and publishes it to
        // $aceredis_shared_connection; reusing it made the page cache write igbinary-wrapped values while
        // advanced-cache.php reads them raw, so binary blobs reached the browser. Page-cache values are
        // self-describing strings (gz6:/br:/raw:) that this plugin serializes itself, so this connection is
        // pinned to SERIALIZER_NONE below. The global is shared only among this plugin's RedisConnection
        // instances.
        global $aceredis_page_connection;

        // APCu chosen as the back end (setting or ACEREDIS_BACKEND): it takes precedence over
        // Cluster, Sentinel and the single host, and needs no Redis extension.
        if (self::apcu_chosen((array) $this->settings)) {
            return $this->connect_apcu($force_reconnect);
        }

        // Without the PHP Redis extension there is nothing to connect with. Answer "no connection",
        // the same as an unreachable server, so every caller falls back to an uncached request.
        if (!class_exists('\\Redis', false)) {
            $this->unavailable = true;
            return null;
        }

        // One failed attempt is enough for a request: do not pay the connect timeout again for
        // every cache call, and never hand back the half-built client from the failed attempt.
        // A long-running process (WP-CLI, a cron loop) tries again after a few seconds.
        if ($this->connect_failed_at > 0 && !$force_reconnect && (microtime(true) - $this->connect_failed_at) < 5) {
            return null;
        }

        if (!$force_reconnect && (class_exists('\\Redis', false) && $aceredis_page_connection instanceof \Redis || $aceredis_page_connection instanceof ClusterAdapter)) {
            $this->redis = $aceredis_page_connection;
            return $this->redis;
        }

        // Check if circuit breaker should be bypassed
        if (!$bypass_circuit_breaker && !$this->should_bypass_circuit_breaker()) {
            if (self::is_circuit_breaker_open()) {
                $this->unavailable = true;
                return null;
            }
        }
        
        if (!$this->redis || $force_reconnect) {
            // Redis Cluster: seed nodes take precedence over Sentinel and the single host.
            $cluster_seeds = ClusterAdapter::seeds((array) $this->settings);
            if ($cluster_seeds) {
                return $this->connect_cluster($cluster_seeds);
            }
            try {
                $this->redis = new \Redis();
                
                // Prepare connection parameters
                $host = $this->settings['host'];
                $port = (int)$this->settings['port'];
                // Behind Sentinel the address is whichever server the sentinels name as primary.
                // A forced reconnect asks again: the primary may have changed since the last answer.
                $sentinel_endpoint = Sentinel::endpoint((array) $this->settings, (bool) $force_reconnect);
                if ($sentinel_endpoint === false) {
                    $this->record_redis_issue();
                    return $this->connect_failed();
                }
                if (is_array($sentinel_endpoint)) {
                    $host = $sentinel_endpoint['host'];
                    $port = (int) $sentinel_endpoint['port'];
                }
                // Keep timeouts short so a slow/unreachable Redis can't hang a PHP-FPM
                // worker. read_timeout = 0 (unbounded) previously let ping()/reads stall
                // for seconds; bound it. Defaults (0.5s) match the drop-ins
                // (advanced-cache.php uses ACEREDIS_TIMEOUT=0.5; object-cache.php uses
                // 0.5s connect / 0.3s read). Override per-site via the same ACEREDIS_*
                // constants the drop-ins honor.
                $timeout = defined('ACEREDIS_TIMEOUT') ? (float) ACEREDIS_TIMEOUT : 0.5;
                $reserved = null;
                $retry_interval = 0;
                $read_timeout = defined('ACEREDIS_READ_TIMEOUT') ? (float) ACEREDIS_READ_TIMEOUT : 0.5;
                
                // Configure TLS context options if TLS is enabled
                $context_options = [];
                if (!empty($this->settings['enable_tls'])) {
                    $context_options = [
                        'stream' => [
                            'verify_peer' => false,
                            'verify_peer_name' => false,
                        ]
                    ];
                }
                
                // Use regular connect() — pconnect() causes SIGSEGV on PHP 8.4 with phpredis 6.x.
                $connect_method = 'connect';
                $connect_params = [
                    $host,
                    $port,
                    $timeout,
                    $this->persistent_id,
                    $retry_interval,
                    $read_timeout
                ];
                
                // Add context options for TLS if enabled
                if (!empty($context_options)) {
                    $connect_params[] = $context_options;
                }
                
                // Username, socket and database: the setting, unless its constant is defined.
                $target = ConnectionSettings::effective($this->settings);

                // A configured socket is tried first, as both drop-ins do; when it cannot be
                // read or does not answer, fall back to the host and port.
                $connected = false;
                // Never a local socket when Sentinel decides where the primary is.
                $socket = is_array($sentinel_endpoint) ? '' : ConnectionSettings::page_store_socket($this->settings);
                if ($socket !== '' && @is_readable($socket)) {
                    try {
                        $connected = (bool) @$this->redis->connect($socket, 0, $timeout, $this->persistent_id, $retry_interval, $read_timeout);
                    } catch (\Throwable $t) {
                        $connected = false;
                    }
                    if (!$connected) {
                        try { $this->redis->close(); } catch (\Throwable $t) { /* never opened */ }
                    }
                }

                if (!$connected && !call_user_func_array([$this->redis, $connect_method], $connect_params)) {
                    $this->record_redis_issue();
                    return $this->connect_failed();
                }

                // Enforce a read timeout explicitly — the positional connect() arg is not
                // honored consistently across phpredis versions, so set it on the option too.
                try {
                    $this->redis->setOption(\Redis::OPT_READ_TIMEOUT, $read_timeout);
                } catch (\Throwable $t) {
                    // Non-fatal if the option is unsupported.
                }

                // INTERIM (2026-06-19) — mirrors the live emergency fix. Page-cache values *should* be
                // stored raw (cache-manager self-serialises self-describing gz6:/br:/raw: strings, line
                // ~526), and the long-term fix is to pin this to SERIALIZER_NONE. BUT the existing entries
                // were written igbinary-wrapped (a writer still routes page values through the object-cache
                // igbinary path), so a NONE reader served them as gz6:/binary blobs to guests. Until the
                // page cache is verified all-raw end-to-end (every page write through THIS connection, then
                // a one-time flush of page_cache*), match the serializer the entries were written with so
                // reads/writes stay self-consistent: igbinary where present (FPM), else PHP.
                try {
                    if (defined('\Redis::SERIALIZER_IGBINARY') && function_exists('igbinary_serialize')) {
                        $this->redis->setOption(\Redis::OPT_SERIALIZER, \Redis::SERIALIZER_IGBINARY);
                    } else {
                        $this->redis->setOption(\Redis::OPT_SERIALIZER, \Redis::SERIALIZER_PHP);
                    }
                } catch (\Throwable $t) {
                    // Non-fatal if the option is unsupported.
                }

                // Authenticate: username and password when an ACL username is set, else the
                // password alone when there is one.
                if ($target['username'] !== '' || !empty($this->settings['password'])) {
                    if (!ConnectionSettings::authenticate($this->redis, $target['username'], $this->settings['password'] ?? '')) {
                        $this->record_redis_issue();
                        $this->redis = null;
                        $this->unavailable = true;
                        return null;
                    }
                }

                // Select the per-site logical DB. ACEREDIS_DB (a wp-config constant, read pre-boot)
                // is canonical so this page-cache connection, the object-cache drop-in, and
                // advanced-cache all land in the SAME database for this site; the settings value is a
                // fallback for admin/CLI contexts. DB 0 = shared default (no SELECT needed).
                $aceredis_db = (int) $target['database'];
                if ($aceredis_db > 0) {
                    try { $this->redis->select($aceredis_db); } catch (\Throwable $t) { /* stays on db0 */ }
                }

                // Test the connection
                if (!$this->redis->ping()) {
                    $this->record_redis_issue();
                    return $this->connect_failed();
                }

                // Tag this connection for easier attribution in CLIENT LIST
                try {
                    // phpredis supports CLIENT SETNAME via client('SETNAME', ...)
                    $this->redis->client('SETNAME', 'ace-redis-cache');
                } catch (\Exception $e) {
                    // Non-fatal if not supported
                }
                
            } catch (\Exception $e) {
                $this->record_redis_issue();
                return $this->connect_failed();
            }

            // Populate the page-cache global so other RedisConnection instances skip reconnect this request.
            // Deliberately a different global from the object cache's $aceredis_shared_connection.
            $aceredis_page_connection = $this->redis;
            $this->unavailable = false;
            $this->connect_failed_at = 0.0;
            $this->recover_after_outage();
        }
        
        return $this->redis;
    }

    /** A connection attempt failed: drop the client and remember it for this request. */
    private function connect_failed() {
        $this->redis = null;
        $this->unavailable = true;
        $this->connect_failed_at = microtime(true);
        return null;
    }

    /** @return bool Whether the last attempt to reach Redis from this object failed. */
    public function is_unavailable() {
        return $this->unavailable;
    }

    /**
     * Register what flushes this site's cached pages once Redis is back after a missed
     * invalidation (CacheManager does, with its site-scoped flush).
     *
     * @param callable $flush Returns false when the flush could not be done.
     */
    public static function set_page_recovery(callable $flush) {
        self::$page_recovery = $flush;
    }

    /**
     * First connection after a delete or flush could not reach Redis: clear this site's cached
     * pages once, so a page that should have been invalidated during the outage is not served.
     */
    private function recover_after_outage() {
        static $running = false;
        if ($running || !class_exists(__NAMESPACE__ . '\\OutageMarker')) {
            return;
        }
        // The object cache marker belongs to our drop-in, which flushes its own namespace when
        // it reconnects. Without that drop-in there is no object cache of ours to flush.
        if (OutageMarker::pending('object')) {
            $ours = function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()
                && isset($GLOBALS['wp_object_cache']) && method_exists($GLOBALS['wp_object_cache'], 'purge_stale_generations');
            // Our drop-in may be on disk without being loaded in this process: activation
            // installs it part way through a request. The marker is then for the next request
            // to act on, so it must stay.
            if (!$ours && defined('WP_CONTENT_DIR')) {
                $dropin = WP_CONTENT_DIR . '/object-cache.php';
                $contents = (is_file($dropin) && !is_link($dropin)) ? @file_get_contents($dropin, false, null, 0, 2048) : false;
                $ours = is_string($contents) && strpos($contents, 'Ace Redis Cache Drop-In') !== false;
            }
            if (!$ours) {
                OutageMarker::recover('object', '__return_true');
            }
        }
        if (self::$page_recovery !== null && OutageMarker::pending('page')) {
            $running = true;
            OutageMarker::recover('page', self::$page_recovery);
            $running = false;
        }
    }

    /**
     * Options for ClusterAdapter::open() from the plugin settings: the same timeouts, password,
     * username and TLS as a single server.
     *
     * @param array $settings Plugin settings.
     * @param float $timeout  Connect and read timeout in seconds.
     * @return array
     */
    public static function cluster_options(
        #[\SensitiveParameter]
        array $settings,
        $timeout = 0.5
    ) {
        $target = ConnectionSettings::effective($settings);
        return [
            'timeout'      => (float) $timeout,
            'read_timeout' => (float) $timeout,
            'password'     => (string) ($settings['password'] ?? ''),
            'username'     => (string) $target['username'],
            'tls'          => !empty($settings['enable_tls']),
            'tls_context'  => ['verify_peer' => false, 'verify_peer_name' => false],
        ];
    }

    /** APCu chosen as the back end (false when the plugin's loader is not there to ask). */
    private static function apcu_chosen(array $settings) {
        return class_exists(__NAMESPACE__ . '\\Backend') && Backend::is_apcu($settings);
    }

    /**
     * The page cache store on APCu. Never chosen because Redis is down: only when APCu is the
     * chosen back end. Page values are plain strings, so no serializer is set.
     *
     * @return ApcuStore|null
     */
    private function connect_apcu($force_reconnect = false) {
        global $aceredis_page_connection;
        if (!$force_reconnect && $aceredis_page_connection instanceof ApcuStore) {
            return $this->redis = $aceredis_page_connection;
        }
        $store = ApcuStore::for_install();
        if (!$store->isConnected()) {
            $this->unavailable = true;
            $this->redis = null;
            return null;
        }
        $this->redis = $store;
        $aceredis_page_connection = $store;
        $this->unavailable = false;
        $this->connect_failed_at = 0.0;
        return $this->redis;
    }

    /**
     * Open the page cache connection to a Redis Cluster. A cluster with a primary that does not
     * answer counts as down: Redis refuses every key once its node timeout passes.
     *
     * @param string[] $seeds host:port seed nodes.
     * @return ClusterAdapter|null
     */
    private function connect_cluster(array $seeds) {
        global $aceredis_page_connection;
        $timeout = defined('ACEREDIS_TIMEOUT') ? (float) ACEREDIS_TIMEOUT : 0.5;
        try {
            $redis = ClusterAdapter::open($seeds, self::cluster_options((array) $this->settings, $timeout));
            if ($redis) {
                try {
                    $redis->setOption(\Redis::OPT_SERIALIZER, (defined('\Redis::SERIALIZER_IGBINARY') && function_exists('igbinary_serialize')) ? \Redis::SERIALIZER_IGBINARY : \Redis::SERIALIZER_PHP);
                } catch (\Throwable $t) {
                    // Non-fatal if the option is unsupported.
                }
            }
            if (!$redis || !$redis->ping()) {
                Logger::problem('Redis Cluster unavailable: ' . ($redis ? $redis->getLastError() : ClusterAdapter::$open_error));
                $this->redis = null;
                $this->record_redis_issue();
                return $this->connect_failed();
            }
            $redis->client('SETNAME', 'ace-redis-cache');
        } catch (\Throwable $e) {
            $this->redis = null;
            $this->record_redis_issue();
            return $this->connect_failed();
        }
        $this->redis = $redis;
        $aceredis_page_connection = $this->redis;
        $this->unavailable = false;
        $this->connect_failed_at = 0.0;
        $this->recover_after_outage();
        return $this->redis;
    }

    /**
     * The save-time test for a Redis Cluster: every primary must answer.
     *
     * @return array{ok:bool,reason:string,message:string}
     */
    private static function probe_cluster(
        array $seeds,
        #[\SensitiveParameter]
        array $settings,
        $database,
        $with_counters = false
    ) {
        $fail = function ($message) {
            return ['ok' => false, 'reason' => 'cluster', 'message' => $message];
        };
        if ((int) $database > 0) {
            return $fail(sprintf('A Redis Cluster only has database 0, and database %d is set. Set the database to 0.', (int) $database));
        }
        if (!class_exists('\\RedisCluster', false)) {
            return $fail('This server\'s PHP Redis extension has no Redis Cluster client. Ask your host for a current php-redis, then save again.');
        }
        $timeout = defined('ACEREDIS_TIMEOUT') ? max(1.0, (float) ACEREDIS_TIMEOUT) : 2.0;
        $redis = ClusterAdapter::open($seeds, self::cluster_options($settings, $timeout));
        if (!$redis) {
            return $fail(sprintf('None of the cluster nodes (%1$s) answered as a Redis Cluster (%2$s). Check the addresses, the password and that cluster mode is on.', implode(', ', $seeds), ClusterAdapter::$open_error));
        }
        try {
            if (!$redis->ping()) {
                return $fail(sprintf('The cluster answered, but not every primary did: %s. A cluster with a primary down refuses every key, so the cache cannot be switched on until it is back.', $redis->getLastError()));
            }
            $success = ['ok' => true, 'reason' => '', 'message' => ''];
            if ($with_counters) {
                $success['server_counters'] = RedisHealth::server_counters($redis);
            }
        } catch (\Throwable $e) {
            return $fail(sprintf('The cluster did not answer a test command (%s).', $e->getMessage()));
        } finally {
            $redis->close();
        }
        return $success;
    }

    /**
     * Try a connection with the given details and say plainly what failed. Used before the
     * cache is switched on or its connection details change; never touches the shared
     * connection, the circuit breaker or the issue counters.
     *
     * Reasons: extension_missing, invalid_address, socket, connection_refused, timeout,
     * authentication, database, no_answer.
     *
     * @param array $settings host, port, password, enable_tls, username, socket, database.
     * @return array{ok:bool,reason:string,message:string}
     */
    public static function probe(
        #[\SensitiveParameter]
        array $settings,
        $with_counters = false
    ) {
        $host = (string) ($settings['host'] ?? '127.0.0.1');
        $port = (int) ($settings['port'] ?? 6379);
        $password = (string) ($settings['password'] ?? '');
        $tls = !empty($settings['enable_tls']);
        // Username, socket and database: the setting, unless its constant is defined.
        $target = ConnectionSettings::effective($settings);
        $username = $target['username'];
        $socket = ConnectionSettings::page_store_socket($settings);
        $database = (int) $target['database'];
        $cluster = ClusterAdapter::seeds($settings);
        $sentinel = $cluster ? null : Sentinel::config($settings);
        if ($sentinel !== null || $cluster) {
            $socket = '';
        }
        $memo = md5($host . '|' . $port . '|' . $password . '|' . ($tls ? 1 : 0) . '|' . $username . '|' . $socket . '|' . $database . '|' . ($sentinel ? implode(',', $sentinel['sentinels']) . '/' . $sentinel['service'] : '') . '|' . implode(',', $cluster));
        $memo .= $with_counters ? ':counters' : '';
        if (isset(self::$probe_results[$memo])) {
            return self::$probe_results[$memo];
        }
        $where = $socket !== '' ? $socket : $host . ':' . $port;
        $fail = function ($reason, $message) use ($memo) {
            return self::$probe_results[$memo] = ['ok' => false, 'reason' => $reason, 'message' => $message];
        };
        if (self::apcu_chosen($settings)) {
            return Backend::probe();
        }
        if (!class_exists('\\Redis', false)) {
            return $fail('extension_missing', 'The PHP Redis extension (phpredis) is not installed on this server, so the cache cannot be switched on. Ask your host to enable php-redis, then save again.');
        }
        if ($cluster) {
            return self::$probe_results[$memo] = self::probe_cluster($cluster, $settings, $database, $with_counters);
        }
        if ($sentinel !== null) {
            // Ask the sentinels afresh: this is the moment the details are being checked.
            $primary = Sentinel::endpoint($settings, true);
            if (!$primary) {
                return $fail('sentinel', sprintf('None of the sentinels (%1$s) named a primary for the service "%2$s". Check the addresses, the service name and that this server is allowed to reach them.', implode(', ', $sentinel['sentinels']), $sentinel['service']));
            }
            $host = $primary['host'];
            $port = (int) $primary['port'];
            $where = $host . ':' . $port . ' (the primary named by Sentinel)';
        }
        if ($socket !== '') {
            if (!@file_exists($socket)) {
                return $fail('socket', sprintf('There is no Redis socket at %s. Check the path, or clear it to connect by host and port.', $socket));
            }
            if (!@is_readable($socket)) {
                return $fail('socket', sprintf('PHP is not allowed to read the Redis socket at %s. Check its permissions and that the web server user is in the Redis group.', $socket));
            }
        } elseif ($host === '' || $port <= 0) {
            return $fail('invalid_address', 'Enter the Redis host and port before switching the cache on.');
        }
        $redis = null;
        try {
            $redis = new \Redis();
            $timeout = defined('ACEREDIS_TIMEOUT') ? max(1.0, (float) ACEREDIS_TIMEOUT) : 2.0;
            $params = $socket !== '' ? [$socket, 0, $timeout, null, 0, $timeout] : [$host, $port, $timeout, null, 0, $timeout];
            if ($tls && $socket === '') {
                $params[] = ['stream' => ['verify_peer' => false, 'verify_peer_name' => false]];
            }
            $connected = false;
            $error = '';
            try {
                $connected = (bool) @call_user_func_array([$redis, 'connect'], $params);
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
            if (!$connected) {
                if (stripos($error, 'timed out') !== false || stripos($error, 'timeout') !== false) {
                    return $fail('timeout', sprintf('The connection to Redis at %s timed out. Check the address and that this server is allowed to reach it.', $where));
                }
                if ($socket !== '') {
                    return $fail('socket', sprintf('Nothing answered on the socket at %s (%s). Check that Redis is running and listening on that socket.', $where, $error !== '' ? $error : 'connection refused'));
                }
                return $fail('connection_refused', sprintf('Nothing answered at %s (%s). Check that Redis is running and the host and port are right.', $where, $error !== '' ? $error : 'connection refused'));
            }
            if ($username !== '' || $password !== '') {
                $authed = false;
                $error = '';
                try {
                    $authed = ConnectionSettings::authenticate($redis, $username, $password);
                    if (!$authed) {
                        $error = (string) $redis->getLastError();
                    }
                } catch (\Throwable $e) {
                    $authed = false;
                    $error = $e->getMessage();
                }
                if (!$authed) {
                    if ($username === '') {
                        return $fail('authentication', sprintf('Redis at %s did not accept the password.', $where));
                    }
                    if (stripos($error, 'wrong number of arguments') !== false || stripos($error, 'syntax error') !== false) {
                        return $fail('authentication', sprintf('Redis at %s does not take a username: usernames need Redis 6 or later. Clear the username to sign in with the password alone.', $where));
                    }
                    return $fail('authentication', sprintf('Redis at %s did not accept the username "%s" with that password. Check both, and that the user is switched on in the server\'s ACL.', $where, $username));
                }
            }
            if ($database > 0) {
                $selected = false;
                $error = '';
                try {
                    $selected = (bool) $redis->select($database);
                    if (!$selected) {
                        $error = (string) $redis->getLastError();
                    }
                } catch (\Throwable $e) {
                    $error = $e->getMessage();
                }
                if (!$selected) {
                    if (stripos($error, 'NOAUTH') !== false || stripos($error, 'WRONGPASS') !== false) {
                        return $fail('authentication', sprintf('Redis at %s needs a password, or did not accept the one given.', $where));
                    }
                    if (stripos($error, 'NOPERM') !== false) {
                        return $fail('database', sprintf('The Redis user is not allowed to use database %d at %s.', $database, $where));
                    }
                    return $fail('database', sprintf('Redis at %s would not open database %d%s. Most servers offer databases 0 to 15, and a cluster only has database 0.', $where, $database, $error !== '' ? ' (' . $error . ')' : ''));
                }
            }
            try {
                $pong = $redis->ping();
            } catch (\Throwable $e) {
                $message = $e->getMessage();
                if (stripos($message, 'NOAUTH') !== false || stripos($message, 'WRONGPASS') !== false || stripos($message, 'NOPERM') !== false) {
                    return $fail('authentication', sprintf('Redis at %s needs a password, or did not accept the one given.', $where));
                }
                if (stripos($message, 'timed out') !== false || stripos($message, 'read error') !== false) {
                    return $fail('timeout', sprintf('Redis at %s accepted the connection but did not answer in time.%s', $where, $tls ? '' : ' If the server expects TLS, switch TLS on.'));
                }
                return $fail('no_answer', sprintf('Redis at %s did not answer a test command (%s).', $where, $message));
            }
            if (!$pong) {
                return $fail('no_answer', sprintf('Redis at %s did not answer a test command.', $where));
            }
            $success = ['ok' => true, 'reason' => '', 'message' => ''];
            if ($with_counters) {
                $success['server_counters'] = RedisHealth::server_counters($redis);
            }
        } catch (\Throwable $e) {
            return $fail('connection_refused', sprintf('Could not connect to Redis at %s (%s).', $where, $e->getMessage()));
        } finally {
            if ($redis) {
                try { $redis->close(); } catch (\Throwable $e) {}
            }
        }
        return self::$probe_results[$memo] = $success;
    }

    /**
     * Should a settings save be refused because Redis does not answer? Tested when the cache
     * is being switched on, or is on and the host, port, password, TLS, username, socket or
     * database setting changes.
     * define('ACEREDIS_SKIP_CONNECTION_TEST', true) skips it, for hosts where wp-admin cannot
     * reach Redis but the front end workers can.
     *
     * @param mixed $old Settings as stored.
     * @param mixed $new Settings about to be stored.
     * @return array|null Null to let the save through, else the failed probe() result.
     */
    public static function save_blocked_by($old, $new) {
        if (defined('ACEREDIS_SKIP_CONNECTION_TEST') && ACEREDIS_SKIP_CONNECTION_TEST) {
            return null;
        }
        // The off switch promises that no Redis connection is opened, the test included.
        if (defined('ACEREDIS_DISABLED') && ACEREDIS_DISABLED) {
            return null;
        }
        if (!is_array($new) || empty($new['enabled'])) {
            return null;
        }
        $old = is_array($old) ? $old : [];
        $changed = empty($old['enabled']);
        foreach (['host' => '127.0.0.1', 'port' => 6379, 'password' => '', 'enable_tls' => 0, 'username' => '', 'socket' => '', 'database' => 0, 'sentinel_hosts' => '', 'sentinel_service' => '', 'cluster_nodes' => '', 'backend' => 'redis'] as $field => $default) {
            if ((string) ($old[$field] ?? $default) !== (string) ($new[$field] ?? $default)) {
                $changed = true;
            }
        }
        if (!$changed) {
            return null;
        }
        $result = self::probe($new);
        return $result['ok'] ? null : $result;
    }
    
    /**
     * Close Redis connection
     */
    public function close_connection() {
        if ($this->redis) {
            try {
                $this->redis->close();
            } catch (\Exception $e) {
                // Connection might already be closed
            }
            $this->redis = null;
        }
    }
    
    /**
     * Execute Redis operation with retry logic
     *
     * @param callable $fn Function to execute
     * @param bool $bypass_circuit_breaker Bypass circuit breaker for admin/local requests
     * @return mixed Result of function or null on failure
     */
    public function retry_operation(callable $fn, $bypass_circuit_breaker = false) {
        // Auto-detect if circuit breaker should be bypassed if not explicitly set
        if (!$bypass_circuit_breaker) {
            $bypass_circuit_breaker = $this->should_bypass_circuit_breaker();
        }
        
        // Bound the worst case. Previously 3 retries x 1.0s timeout (+ backoff) could reach
        // ~3.1s for a single cache op — enough on its own to trip the 3s PHP-FPM slow-log
        // threshold when Redis is flaky. 2 retries x 0.5s caps it near ~1s before failing
        // open to the DB. Override per-site via ACEREDIS_* constants (same convention as
        // the connection timeouts and the drop-ins).
        $max_retries = defined('ACEREDIS_MAX_RETRIES') ? max(1, (int) ACEREDIS_MAX_RETRIES) : 2;
        $op_timeout  = defined('ACEREDIS_OP_TIMEOUT') ? (float) ACEREDIS_OP_TIMEOUT : 0.5;
        $attempt = 0;
        
        while ($attempt < $max_retries) {
            try {
                $redis = $this->get_connection($attempt > 0, $bypass_circuit_breaker);
                if (!$redis) {
                    return null;
                }
                
                $result = $this->execute_with_timeout($fn, $redis, $op_timeout);
                
                // If we get here, operation succeeded
                return $result;
                
            } catch (\RedisException $e) {
                $attempt++;
                $this->record_redis_issue();
                
                if ($attempt >= $max_retries) {
                    // Only open circuit breaker for non-admin, non-local requests
                    if (!$bypass_circuit_breaker) {
                        $this->open_circuit_breaker();
                    }
                    return null;
                }
                
                // Wait before retry (exponential backoff)
                usleep(pow(2, $attempt) * 10000); // 20ms, 40ms, 80ms
            }
        }
        
        return null;
    }
    
    /**
     * Execute function with timeout protection
     *
     * @param callable $fn Function to execute
     * @param \Redis $redis Redis connection
     * @param float $max_time Maximum execution time
     * @return mixed Result of function
     * @throws \RedisException on timeout or failure
     */
    private function execute_with_timeout(callable $fn, $redis, $max_time) {
        // APCu answers in microseconds and has no read timeout. A call it cannot do (for example
        // a counter from WP-CLI) is an answer of "nothing", never a fatal error.
        if ($redis instanceof ApcuStore) {
            try {
                return $fn($redis);
            } catch (\RuntimeException $e) {
                Logger::trace('Ace Redis Cache: APCu store: ' . $e->getMessage());
                return null;
            }
        }

        $start_time = microtime(true);
        
        // Set Redis timeout for this operation
        $redis->setOption(\Redis::OPT_READ_TIMEOUT, $max_time);
        
        try {
            $result = $fn($redis);
            
            $execution_time = microtime(true) - $start_time;
            if ($execution_time > $max_time) {
                throw new \RedisException("Operation timeout: {$execution_time}s");
            }
            
            return $result;
            
        } catch (\RedisException $e) {
            // Check if we're under load and should be more conservative
            // But only open circuit breaker for non-admin, non-local requests
            if ($this->is_under_load() && !$this->should_bypass_circuit_breaker()) {
                $this->open_circuit_breaker();
            }
            throw $e;
        }
    }
    
    /**
     * Check if circuit breaker should be bypassed
     *
     * @return bool True if circuit breaker should be bypassed
     */
    private function should_bypass_circuit_breaker() {
        // Always bypass for admin users and admin requests
        if ($this->is_admin_request()) {
            return true;
        }
        
        // Bypass for local IP connections
        if ($this->is_local_ip_connection()) {
            return true;
        }
        
        return false;
    }
    
    /**
     * Check if current request is from admin or admin user
     *
     * @return bool True if admin request
     */
    private function is_admin_request() {
        // Check if we're in admin area
        if (is_admin()) {
            return true;
        }
        
        // Check if current user can manage options (admin capability)
        if (function_exists('current_user_can') && current_user_can('manage_options')) {
            return true;
        }
        
        // Check for admin AJAX requests
        if (defined('DOING_AJAX') && DOING_AJAX) {
            // Check if it's an admin AJAX request
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only reads the action name to recognise this plugin's own admin AJAX requests; every handler verifies its nonce and capability itself.
            if (isset($_POST['action']) && is_string($_POST['action']) && strpos(sanitize_key(wp_unslash($_POST['action'])), 'aceredis_') === 0) {
                return true;
            }
        }
        
        // Check for REST API admin endpoints
        if (defined('REST_REQUEST') && REST_REQUEST) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Raw request path, only tested for this plugin's REST namespace; never stored or output.
            if (isset($_SERVER['REQUEST_URI']) && strpos($_SERVER['REQUEST_URI'], '/ace-redis/') !== false) {
                return true;
            }
        }
        
        return false;
    }
    
    /**
     * Check if connection is to a local IP
     *
     * @return bool True if connecting to local IP
     */
    private function is_local_ip_connection() {
        $host = $this->settings['host'] ?? '127.0.0.1';
        
        // Check for localhost variations
        if (in_array($host, ['localhost', '127.0.0.1', '::1'])) {
            return true;
        }
        
        // Check for private IP ranges
        if ($this->is_private_ip($host)) {
            return true;
        }
        
        return false;
    }
    
    /**
     * Check if an IP address is in private ranges
     *
     * @param string $ip IP address to check
     * @return bool True if IP is in private range
     */
    private function is_private_ip($ip) {
        // Convert to long format for easier comparison
        $ip_long = ip2long($ip);
        if ($ip_long === false) {
            return false; // Invalid IP
        }
        
        // Private IP ranges:
        // 10.0.0.0 - 10.255.255.255 (10.0.0.0/8)
        // 172.16.0.0 - 172.31.255.255 (172.16.0.0/12)  
        // 192.168.0.0 - 192.168.255.255 (192.168.0.0/16)
        
        return (
            ($ip_long >= ip2long('10.0.0.0') && $ip_long <= ip2long('10.255.255.255')) ||
            ($ip_long >= ip2long('172.16.0.0') && $ip_long <= ip2long('172.31.255.255')) ||
            ($ip_long >= ip2long('192.168.0.0') && $ip_long <= ip2long('192.168.255.255'))
        );
    }

    /**
     * Check if circuit breaker is open
     *
     * @return bool True if circuit breaker is open
     */
    public static function is_circuit_breaker_open() {
        $breaker_time = get_transient(self::CIRCUIT_BREAKER_KEY);
        return $breaker_time && (time() - $breaker_time) < self::CIRCUIT_BREAKER_WINDOW;
    }
    
    /**
     * Open circuit breaker to prevent further Redis attempts
     */
    private function open_circuit_breaker() {
        set_transient(self::CIRCUIT_BREAKER_KEY, time(), self::CIRCUIT_BREAKER_WINDOW);
    }
    
    /**
     * Check if system is under load
     *
     * @return bool True if system is under high load
     */
    private function is_under_load() {
        // Check system load average (Linux only)
        if (function_exists('sys_getloadavg')) {
            $load = sys_getloadavg();
            if ($load && is_array($load) && $load[0] > 2.0) {
                return true;
            }
        }
        
        // Check memory usage
        $memory_limit = ini_get('memory_limit');
        if ($memory_limit && $memory_limit !== '-1') {
            $memory_limit_bytes = $this->parse_memory_limit($memory_limit);
            $memory_usage = memory_get_usage(true);
            
            if ($memory_usage / $memory_limit_bytes > 0.85) { // 85% memory usage
                return true;
            }
        }
        
        return false;
    }
    
    /**
     * Parse memory limit string to bytes
     *
     * @param string $memory_limit Memory limit string (e.g., "256M")
     * @return int Memory limit in bytes
     */
    private function parse_memory_limit($memory_limit) {
        $memory_limit = trim($memory_limit);
        $last = strtolower($memory_limit[strlen($memory_limit) - 1]);
        $memory_limit = (int)$memory_limit;
        
        switch ($last) {
            case 'g': $memory_limit *= 1024;
            case 'm': $memory_limit *= 1024;
            case 'k': $memory_limit *= 1024;
        }
        
        return $memory_limit;
    }
    
    /**
     * Check if there have been recent Redis issues
     *
     * @return bool True if there have been recent issues
     */
    private function has_recent_redis_issues() {
        $recent_issues = get_transient('aceredis_recent_issues');
        if (!$recent_issues) {
            return false;
        }
        
        // Check if we have more than 3 issues in the last 5 minutes
        $recent_count = 0;
        $five_minutes_ago = time() - 300;
        
        foreach ($recent_issues as $issue_time) {
            if ($issue_time > $five_minutes_ago) {
                $recent_count++;
            }
        }
        
        return $recent_count > 3;
    }
    
    /**
     * Record a Redis issue for monitoring
     *
     * @param string $issue_type Type of issue encountered
     */
    private function record_redis_issue($issue_type = 'connection_failure') {
        $recent_issues = get_transient('aceredis_recent_issues') ?: [];
        $recent_issues[] = time();
        
        // Keep only last 10 issues
        $recent_issues = array_slice($recent_issues, -10);
        
        set_transient('aceredis_recent_issues', $recent_issues, 600); // 10 minutes
    }
    
    /**
     * Get connection status and diagnostics
     *
     * @return array Connection status information
     */
    public function get_status() {
        try {
            // Always bypass circuit breaker for status checks (admin operation)
            $redis = $this->get_connection(false, true);
            if (!$redis) {
                return [
                    'connected' => false,
                    'status' => 'Connection failed',
                    'error' => 'Unable to connect to Redis server',
                    'size' => 0,
                    'size_kb' => 0
                ];
            }
            
            $info = $redis->info();
            // Try to fetch sectioned info explicitly (some providers restrict default info)
            try { $info_memory = $redis->info('memory'); } catch (\Exception $e) { $info_memory = null; }
            try { $info_clients = $redis->info('clients'); } catch (\Exception $e) { $info_clients = null; }
            try { $info_server = $redis->info('server'); } catch (\Exception $e) { $info_server = null; }
            // Normalize lookups across variants
            $memory_section = $info_memory ?: ($info['Memory'] ?? $info['memory'] ?? null);
            $clients_section = $info_clients ?: ($info['Clients'] ?? $info['clients'] ?? null);
            $server_section = $info_server ?: ($info['Server'] ?? $info['server'] ?? null);

            $memory_info = $memory_section['used_memory_human'] ?? ($info['used_memory_human'] ?? 'N/A');
            $memory_bytes = isset($memory_section['used_memory']) ? (int)$memory_section['used_memory'] : ((int)($info['used_memory'] ?? 0));
            // Fallbacks if used_memory is missing or zero
            if ($memory_bytes === 0) {
                if (isset($memory_section['used_memory_rss'])) {
                    $memory_bytes = (int) $memory_section['used_memory_rss'];
                } elseif (isset($info['used_memory_rss'])) {
                    $memory_bytes = (int) $info['used_memory_rss'];
                } elseif (isset($memory_section['used_memory_dataset'])) {
                    $memory_bytes = (int) $memory_section['used_memory_dataset'];
                } elseif (isset($info['used_memory_dataset'])) {
                    $memory_bytes = (int) $info['used_memory_dataset'];
                } else {
                    // As a last resort, try MEMORY STATS for total.allocated
                    try {
                        $memstats = $redis->rawCommand('MEMORY', 'STATS');
                        if (is_array($memstats)) {
                            // Convert alternating key/value list into assoc if needed
                            $assoc = [];
                            $is_kv_list = true;
                            $count = count($memstats);
                            for ($i = 0; $i < $count - 1; $i += 2) {
                                if (!is_string($memstats[$i])) { $is_kv_list = false; break; }
                                $assoc[$memstats[$i]] = $memstats[$i+1];
                            }
                            if ($is_kv_list) {
                                if (isset($assoc['total.allocated'])) {
                                    $memory_bytes = (int) $assoc['total.allocated'];
                                } elseif (isset($assoc['total_allocated'])) { // alternate naming
                                    $memory_bytes = (int) $assoc['total_allocated'];
                                }
                            } else {
                                // Already associative
                                if (isset($memstats['total.allocated'])) {
                                    $memory_bytes = (int) $memstats['total.allocated'];
                                } elseif (isset($memstats['total_allocated'])) {
                                    $memory_bytes = (int) $memstats['total_allocated'];
                                }
                            }
                        }
                    } catch (\Exception $e) {
                        // Silently ignore if not permitted
                    }
                }
            }
            $memory_kb = $memory_bytes > 0 ? round($memory_bytes / 1024, 2) : 0;
            
            // Get database size (number of keys)
            $db_size = 0;
            try {
                $db_size = $redis->dbSize();
            } catch (\Exception $e) {
                // Some Redis configurations might not allow DBSIZE
                $db_size = 'N/A';
            }
            
            // Detect server type and provide suggestions
            $server_suggestions = $this->get_server_suggestions($info);
            
            return [
                'connected' => true,
                'status' => 'Connected successfully',
                'version' => $server_section['redis_version'] ?? ($info['redis_version'] ?? 'Unknown'),
                'memory_usage' => $memory_info,
                'memory_usage_bytes' => $memory_bytes,
                'size' => $db_size, // Number of keys (for JS)
                'size_kb' => $memory_kb, // Memory in KB (for JS)
                'connected_clients' => (isset($clients_section['connected_clients']) ? $clients_section['connected_clients'] : (isset($info['connected_clients']) ? $info['connected_clients'] : (function() use ($redis) {
                    // Fallback: try CLIENT LIST and count lines
                    try { $list = $redis->rawCommand('CLIENT', 'LIST'); return is_string($list) ? max(0, substr_count(trim($list), "\n") + (trim($list) !== '' ? 1 : 0)) : 'N/A'; } catch (\Exception $e) { return 'N/A'; }
                })())),
                'uptime' => $server_section['uptime_in_seconds'] ?? ($info['uptime_in_seconds'] ?? (function() use ($redis) {
                    // Fallback: try INFO server directly
                    try { $srv = $redis->info('server'); return $srv['uptime_in_seconds'] ?? 'N/A'; } catch (\Exception $e) { return 'N/A'; }
                })()),
                'server_type' => $server_suggestions['type'],
                'suggestions' => $server_suggestions['suggestions']
            ];
            
        } catch (\Exception $e) {
            return [
                'connected' => false,
                'status' => 'Connection error',
                'error' => $e->getMessage(),
                'size' => 0,
                'size_kb' => 0
            ];
        }
    }
    
    /**
     * Detect Redis server type and provide suggestions
     *
     * @param array $info Redis INFO output
     * @return array Server type and suggestions
     */
    private function get_server_suggestions($info) {
        $suggestions = [];
        $type = 'Unknown';
        
        // The APCu store: none of the Redis server advice (persistence, clients, memory policy) applies.
        if (($info['redis_mode'] ?? '') === 'apcu') {
            $suggestions[] = __('Using APCu, this server\'s own memory: one server only, emptied whenever PHP restarts. Redis is recommended when you can run it.', 'ace-redis-cache');
            if (!empty($info['apcu_expunges'])) {
                /* translators: %d: number of times */
                $suggestions[] = sprintf(__('APCu has emptied itself %d times because it filled up. Raise apc.shm_size.', 'ace-redis-cache'), (int) $info['apcu_expunges']);
            }
            return ['type' => __('APCu (this server\'s memory)', 'ace-redis-cache'), 'suggestions' => $suggestions];
        }

        // Detect server type based on info
        if (isset($info['redis_mode'])) {
            $type = ucfirst($info['redis_mode']);
        } elseif (isset($info['server_type'])) {
            $type = $info['server_type'];
        } elseif (isset($info['redis_version'])) {
            $type = 'Redis ' . $info['redis_version'];
        }
        
        // Check for common cloud providers
        if (isset($info['os']) && $info['os']) {
            if (strpos($info['os'], 'Amazon') !== false) {
                $type = 'AWS ElastiCache';
                $suggestions[] = 'Consider enabling cluster mode for better scalability';
            } elseif (strpos($info['os'], 'Azure') !== false) {
                $type = 'Azure Cache for Redis';
                $suggestions[] = 'Monitor premium tier features for better performance';
            } elseif (strpos($info['os'], 'Google') !== false) {
                $type = 'Google Cloud Memorystore';
                $suggestions[] = 'Enable high availability for production workloads';
            }
        }
        
        // Memory usage suggestions
        if (isset($info['used_memory']) && isset($info['maxmemory'])) {
            $used = (int)$info['used_memory'];
            $max = (int)$info['maxmemory'];
            
            if ($max > 0) {
                $usage_percent = ($used / $max) * 100;
                
                if ($usage_percent > 90) {
                    $suggestions[] = '⚠️ Memory usage is high (' . round($usage_percent) . '%) - consider increasing memory limit';
                } elseif ($usage_percent > 75) {
                    $suggestions[] = '📊 Memory usage is moderate (' . round($usage_percent) . '%) - monitor closely';
                }
            }
        }
        
        // Performance suggestions based on connected clients
        if (isset($info['connected_clients'])) {
            $clients = (int)$info['connected_clients'];
            if ($clients > 100) {
                $suggestions[] = '🔗 High client connections (' . $clients . ') - consider connection pooling';
            }
        }
        
        // Persistence suggestions
        if (isset($info['rdb_last_save_time']) && isset($info['aof_enabled'])) {
            if ($info['aof_enabled'] == 0 && $info['rdb_last_save_time'] == 0) {
                $suggestions[] = '💾 No persistence configured - enable RDB or AOF for data safety';
            }
        }
        
        // TLS suggestions based on connection settings
        $host = $this->settings['host'] ?? '127.0.0.1';
        if (!$this->is_local_ip_connection() && empty($this->settings['enable_tls'])) {
            $suggestions[] = '🔒 Consider enabling TLS for remote connections';
        }
        
        // Local development suggestions
        if ($this->is_local_ip_connection()) {
            $suggestions[] = '🏠 Local development detected - TLS not required';
            if (empty($this->settings['password'])) {
                $suggestions[] = '🔓 No password set - okay for local development';
            }
        }
        
        // Default suggestions if none found
        if (empty($suggestions)) {
            $suggestions[] = '✅ Configuration looks good';
        }
        
        return [
            'type' => $type,
            'suggestions' => $suggestions
        ];
    }

    /**
     * Test write and read operations
     *
     * @return array Test results
     */
    public function test_operations() {
        $test_key = 'aceredis_test_' . uniqid();
        $test_value = 'test_value_' . time();
        
        try {
            // Always bypass circuit breaker for test operations (admin operation)
            $redis = $this->get_connection(false, true);
            if (!$redis) {
                return [
                    'success' => false,
                    'error' => 'No Redis connection available'
                ];
            }
            
            // Test write
            $write_result = $redis->setex($test_key, 30, $test_value);
            if (!$write_result) {
                return [
                    'success' => false,
                    'error' => 'Failed to write test value'
                ];
            }
            
            // Test read
            $read_value = $redis->get($test_key);
            if ($read_value !== $test_value) {
                return [
                    'success' => false,
                    'error' => 'Read value does not match written value'
                ];
            }
            
            // Clean up
            $redis->del($test_key);
            
            return [
                'success' => true,
                'write' => 'SUCCESS',
                'read' => 'SUCCESS',
                'value' => $test_value
            ];
            
        } catch (\Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }
}
