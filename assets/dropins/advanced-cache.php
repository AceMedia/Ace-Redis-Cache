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

// A configured Varnish fetch needs WordPress's final representation transform. ARC can
// still use its normal cached page. Direct visitors retain the pre-boot fast path.
if (defined('ACEREDIS_PUBLIC_ESI_TOKEN') && is_string(ACEREDIS_PUBLIC_ESI_TOKEN)
    && strlen(ACEREDIS_PUBLIC_ESI_TOKEN) >= 32
    && (!empty($_SERVER['HTTP_COOKIE']) || !empty($_SERVER['HTTP_AUTHORIZATION']) || !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])
        || isset($_SERVER['PHP_AUTH_USER']) || isset($_SERVER['PHP_AUTH_PW'])
        || (isset($_SERVER['HTTP_X_ACEREDIS_ESI']) && hash_equals(ACEREDIS_PUBLIC_ESI_TOKEN, (string) $_SERVER['HTTP_X_ACEREDIS_ESI'])))) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Runs before WordPress adds slashes; hash_equals must compare the original header bytes.
    return;
}

// Older WordPress versions use live page rendering; never replay an old stored page.
if (empty($GLOBALS['wp_version']) || version_compare($GLOBALS['wp_version'], '6.9', '<')) return;

if (php_sapi_name() === 'cli') {
    return;
}

if (!function_exists('aceredis_encoding_quality')) {
    /** Match the late WordPress negotiation without loading the plugin on early hits. */
    function aceredis_encoding_quality($header, $coding) {
        $wildcard = 0.0;
        $explicit = null;
        foreach (explode(',', strtolower((string) $header)) as $item) {
            $parts = explode(';', trim($item), 2);
            $token = trim($parts[0]);
            if ($token !== $coding && $token !== '*') {
                continue;
            }
            $quality = 1.0;
            if (isset($parts[1])) {
                $quality = preg_match('/^q\s*=\s*(0(?:\.\d{0,3})?|1(?:\.0{0,3})?)$/D', trim($parts[1]), $match) ? (float) $match[1] : 0.0;
            }
            if ($token === $coding) {
                // A refusal takes precedence if a proxy repeats the token.
                $explicit = $explicit === null ? $quality : min($explicit, $quality);
            } else {
                $wildcard = $quality;
            }
        }
        return $explicit ?? $wildcard;
    }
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

if (!class_exists('AceRedisClusterAdapter', false)) {
    /**
     * Redis Cluster adapter: the same class body as ClusterAdapter in the plugin, which cannot be
     * loaded this early. A unit test keeps the copies in step.
     */
    class AceRedisClusterAdapter {
        // aceredis-cluster:start
        /** A cluster node listens here unless told otherwise. */
        const DEFAULT_PORT = 6379;

        /** Most seed nodes that are stored or tried. */
        const MAX_NODES = 16;

        /** Setting key => the constant that overrides it. */
        const CONSTANTS = [
            'cluster_nodes' => 'ACEREDIS_CLUSTER_NODES',
        ];

        /** Verbs whose keys may all be given in one call: split into one command per key. */
        const SPLIT_SUM = ['DEL', 'UNLINK', 'EXISTS', 'TOUCH'];

        /** Verbs whose key follows a subcommand (MEMORY USAGE key, OBJECT ENCODING key). */
        const KEY_SECOND = ['MEMORY', 'OBJECT'];

        /** INFO fields that are summed across primaries; every other field is the first node's. */
        const INFO_SUM = '/^(connected_clients|blocked_clients|used_memory|used_memory_rss|used_memory_peak|maxmemory|total_[a-z_]+|keyspace_hits|keyspace_misses|expired_keys|evicted_keys|rejected_connections|instantaneous_[a-z_]+|sync_[a-z_]+)$/';

        /** @var object The cluster client (\RedisCluster, or a stand-in in tests). */
        private $client;

        /** @var array|null Commands queued by multi()/pipeline(), or null when none is open. */
        private $queue = null;

        /** Room for the node index inside a SCAN position: (node cursor * SCAN_NODES) + index + 1. */
        const SCAN_NODES = 1024;

        /** @var string|null Last error this class raised itself. */
        private $error = null;

        /** @var string Why the last open() gave null. */
        public static $open_error = '';

        /** @var bool False once close() has run. */
        private $open = true;

        /** @param object $client A connected \RedisCluster (or a stand-in with the same calls). */
        public function __construct($client) {
            $this->client = $client;
        }

        /** @return array The setting with its default value. */
        public static function defaults() {
            return ['cluster_nodes' => ''];
        }

        /**
         * Clean the setting. A key missing from the input (a field disabled because a constant
         * overrides it is not submitted) keeps its stored value.
         */
        public static function sanitize(array $input, array $existing = []) {
            $value = array_key_exists('cluster_nodes', $input) ? $input['cluster_nodes'] : ($existing['cluster_nodes'] ?? '');
            return ['cluster_nodes' => implode("\n", self::parse($value))];
        }

        /**
         * Seed nodes from the constant, else the given settings.
         *
         * @param array $settings Plugin settings.
         * @return string[] host:port entries; empty means Cluster is not in use.
         */
        public static function seeds(array $settings = []) {
            if (defined('ACEREDIS_CLUSTER_NODES')) {
                return self::parse(constant('ACEREDIS_CLUSTER_NODES'));
            }
            return self::parse($settings['cluster_nodes'] ?? '');
        }

        /**
         * Parse seed nodes: host or host:port, one per line or separated by commas, semicolons or
         * spaces. Hosts are lower-cased, duplicates dropped, at most MAX_NODES kept.
         *
         * @param mixed $raw String or list.
         * @return string[]
         */
        public static function parse($raw) {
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
                $port = isset($m[2]) ? (int) $m[2] : self::DEFAULT_PORT;
                if ($port < 1 || $port > 65535) {
                    continue;
                }
                $out[$host . ':' . $port] = true;
                if (count($out) >= self::MAX_NODES) {
                    break;
                }
            }
            return array_keys($out);
        }

        /**
         * Connect to a cluster through its seed nodes.
         *
         * @param string[] $seeds   host:port entries (see parse()).
         * @param array    $options timeout, read_timeout (seconds), persistent (bool),
         *                          password, username, tls (bool), tls_context (stream context array).
         * @return self|null Null when the extension has no cluster client or no seed answers.
         */
        public static function open(array $seeds, array $options = []) {
            self::$open_error = '';
            if (!$seeds || !class_exists('RedisCluster')) {
                self::$open_error = $seeds ? 'This PHP has no Redis Cluster client (phpredis).' : 'No cluster nodes are set.';
                return null;
            }
            $auth = null;
            if (isset($options['password']) && (string) $options['password'] !== '') {
                $auth = isset($options['username']) && (string) $options['username'] !== ''
                    ? [(string) $options['username'], (string) $options['password']]
                    : (string) $options['password'];
            }
            if (!empty($options['tls'])) {
                $seeds = array_map(function ($seed) { return 'tls://' . $seed; }, $seeds);
            }
            $args = [
                null,
                array_values($seeds),
                (float) ($options['timeout'] ?? 1.5),
                (float) ($options['read_timeout'] ?? 1.5),
                !empty($options['persistent']),
                $auth,
            ];
            if (!empty($options['tls'])) {
                $args[] = isset($options['tls_context']) && is_array($options['tls_context']) ? $options['tls_context'] : [];
            }
            try {
                $class = 'RedisCluster';
                $client = new $class(...$args);
            } catch (\Throwable $error) {
                self::$open_error = $error->getMessage();
                // The drop-ins load this before the plugin's Logger exists.
                if (class_exists(__NAMESPACE__ . '\\Logger')) {
                    Logger::problem('Redis Cluster: no seed node answered (' . $error->getMessage() . ')');
                }
                return null;
            }
            return new self($client);
        }

        /** @return object The wrapped cluster client. */
        public function cluster() {
            return $this->client;
        }

        /** CLIENT subcommands, as the ordinary client's client('SETNAME', ...) and client('LIST'). */
        public function client(...$args) {
            return $this->client_command(false, ...$args);
        }

        // ---------------------------------------------------------------- nodes

        /** @return array Primaries as [host, port] pairs, from the client's slot map. */
        public function primaries() {
            $nodes = [];
            foreach ((array) $this->client->_masters() as $node) {
                if (is_array($node) && isset($node[0], $node[1])) {
                    $nodes[] = [(string) $node[0], (int) $node[1]];
                } elseif (is_string($node) && strpos($node, ':') !== false) {
                    $at = strrpos($node, ':');
                    $nodes[] = [substr($node, 0, $at), (int) substr($node, $at + 1)];
                }
            }
            usort($nodes, function ($a, $b) {
                return strcmp($a[0] . ':' . $a[1], $b[0] . ':' . $b[1]);
            });
            return $nodes;
        }

        /** @return array host:port => true when the primary answered PING, false when not. */
        public function node_status() {
            $status = [];
            foreach ($this->primaries() as $node) {
                try {
                    $up = (bool) $this->client->ping($node);
                } catch (\Throwable $error) {
                    $up = false;
                }
                $status[$node[0] . ':' . $node[1]] = $up;
            }
            return $status;
        }

        // ---------------------------------------------------------------- connection

        /** Credentials are given to open(); a later auth() has nothing to change. */
        public function auth($credentials) {
            return $this->open;
        }

        /** A cluster is reached through open(); connect() on an adapter never reconnects. */
        public function connect() {
            $this->error = 'A Redis Cluster is opened from its seed nodes, not with connect().';
            return false;
        }

        public function isConnected() {
            return $this->open;
        }

        public function close() {
            $this->open = false;
            try {
                return (bool) $this->client->close();
            } catch (\Throwable $error) {
                return false;
            }
        }

        public function setOption($option, $value) {
            return $this->client->setOption($option, $value);
        }

        public function getOption($option) {
            return $this->client->getOption($option);
        }

        public function getLastError() {
            if ($this->error !== null) {
                return $this->error;
            }
            return $this->client->getLastError();
        }

        public function clearLastError() {
            $this->error = null;
            return $this->client->clearLastError();
        }

        /** Database 0 is the only one a cluster has. */
        public function select($db) {
            if ((int) $db === 0) {
                return true;
            }
            $this->error = 'A Redis Cluster only has database 0.';
            return false;
        }

        /** True only when every primary answers; getLastError() names the ones that did not. */
        public function ping() {
            if ($this->queue !== null) {
                return $this->enqueue('ping', []);
            }
            $down = array_keys(array_filter($this->node_status(), function ($up) { return !$up; }));
            if ($down) {
                $this->error = 'Redis Cluster nodes not answering: ' . implode(', ', $down);
                return false;
            }
            return true;
        }

        // ---------------------------------------------------------------- one-key commands

        public function get($key) { return $this->call('get', func_get_args()); }
        public function set($key, $value, $options = null) { return $this->call('set', func_get_args()); }
        public function setex($key, $ttl, $value) { return $this->call('setex', func_get_args()); }
        public function expire($key, $ttl) { return $this->call('expire', func_get_args()); }
        public function ttl($key) { return $this->call('ttl', func_get_args()); }
        public function incr($key) { return $this->call('incr', func_get_args()); }
        public function incrBy($key, $by) { return $this->call('incrBy', func_get_args()); }
        public function decrBy($key, $by) { return $this->call('decrBy', func_get_args()); }
        public function strlen($key) { return $this->call('strlen', func_get_args()); }
        public function sAdd($key, ...$members) { return $this->call('sAdd', func_get_args()); }
        public function sMembers($key) { return $this->call('sMembers', func_get_args()); }
        public function hGetAll($key) { return $this->call('hGetAll', func_get_args()); }
        public function hIncrBy($key, $field, $by) { return $this->call('hIncrBy', func_get_args()); }

        /** del/unlink/exists take one key, a list, or several arguments: one command per key, summed. */
        public function del(...$keys) { return $this->sum_per_key('del', $keys); }
        public function unlink(...$keys) { return $this->sum_per_key('unlink', $keys); }
        public function exists(...$keys) { return $this->sum_per_key('exists', $keys); }

        /** One GET per key, so keys in different slots never meet. Values in the order asked. */
        public function mget(array $keys) {
            if ($this->queue !== null) {
                return $this->enqueue('mget', [$keys]);
            }
            $out = [];
            try {
                foreach (array_values($keys) as $key) {
                    $out[] = self::nil($this->client->get((string) $key));
                }
            } catch (\Throwable $error) {
                throw self::failure($error); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An exception message is never output; callers log it or show it escaped.
            }
            return $out;
        }

        // ---------------------------------------------------------------- raw commands

        /**
         * rawCommand('VERB', key, ...) in the ordinary client's order. The routing key is put
         * first for the cluster client. A verb with no key to route by is answered across the
         * primaries where that makes sense, and otherwise refused with an exception, never a
         * silent false.
         */
        public function rawCommand($verb, ...$args) {
            if ($this->queue !== null) {
                return $this->enqueue('rawCommand', func_get_args());
            }
            try {
                return $this->raw_command($verb, $args);
            } catch (\Throwable $error) {
                throw self::failure($error); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An exception message is never output; callers log it or show it escaped.
            }
        }

        /** rawCommand() without the exception mapping. */
        private function raw_command($verb, array $args) {
            $upper = strtoupper((string) $verb);
            switch ($upper) {
                case 'PING':
                    return $this->ping() ? 'PONG' : false;
                case 'SELECT':
                    return $this->select($args[0] ?? 0);
                case 'DBSIZE':
                    return $this->dbSize();
                case 'FLUSHDB':
                    return $this->flushDb();
                case 'INFO':
                    return $this->info_text(isset($args[0]) ? (string) $args[0] : null);
                case 'CONFIG':
                    return $this->config(...$args);
                case 'CLIENT':
                    return $this->client_command(true, ...$args);
                case 'MGET':
                    return $this->mget($args);
                case 'EVAL':
                case 'EVALSHA':
                    if ((int) ($args[1] ?? 0) < 1 || !isset($args[2])) {
                        throw self::failure('Redis Cluster: ' . $upper . ' needs at least one key to route by.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An exception message is never output; callers log it or show it escaped.
                    }
                    return self::nil($this->client->rawCommand((string) $args[2], $upper, ...$args));
            }
            if (in_array($upper, self::SPLIT_SUM, true)) {
                return $this->sum_per_key(strtolower($upper), $args);
            }
            if (in_array($upper, self::KEY_SECOND, true)) {
                $sub = strtoupper((string) ($args[0] ?? ''));
                if ($upper === 'MEMORY' && $sub !== 'USAGE') {
                    return $this->first_node_raw($upper, $args);
                }
                if (!isset($args[1])) {
                    throw self::failure('Redis Cluster: ' . $upper . ' ' . $sub . ' needs a key to route by.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An exception message is never output; callers log it or show it escaped.
                }
                return self::nil($this->client->rawCommand((string) $args[1], $upper, ...$args));
            }
            if (in_array($upper, ['SCAN', 'KEYS', 'SENTINEL', 'MULTI', 'EXEC', 'FLUSHALL'], true) || !isset($args[0])) {
                throw self::failure('Redis Cluster: raw ' . $upper . ' has no key to route by.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An exception message is never output; callers log it or show it escaped.
            }
            return self::nil($this->client->rawCommand((string) $args[0], $upper, ...$args));
        }

        // ---------------------------------------------------------------- pipelines

        /** Start queueing. The adapter itself is the pipe: exec() runs one command per key. */
        public function pipeline() {
            $this->queue = [];
            return $this;
        }

        /** Same as pipeline(): a MULTI cannot span nodes, so this is never atomic. */
        public function multi($mode = null) {
            $this->queue = [];
            return $this;
        }

        /**
         * Run the queued commands one at a time. Results come back in order; a command that
         * fails gives false in its place and the rest still run.
         *
         * @return array|false False when nothing was queued.
         */
        public function exec() {
            if ($this->queue === null) {
                return false;
            }
            $queue = $this->queue;
            $this->queue = null;
            $out = [];
            foreach ($queue as $entry) {
                try {
                    $out[] = $this->{$entry[0]}(...$entry[1]);
                } catch (\Throwable $error) {
                    $this->error = $error->getMessage();
                    $out[] = false;
                }
            }
            return $out;
        }

        public function discard() {
            $this->queue = null;
            return true;
        }

        // ---------------------------------------------------------------- whole-cluster commands

        /**
         * SCAN every primary in turn behind one iterator. Start with $it = null; $it becomes a
         * positive token between batches and 0 when the last node is done; a call with $it === 0
         * returns false, as the ordinary client does. A node that cannot be reached throws, so a
         * walk is never reported complete when it was not.
         */
        public function scan(&$it, $pattern = null, $count = 0) {
            if ($it === 0 || $it === '0') {
                return false;
            }
            // The position is a plain integer, so it survives being stored between requests
            // (the background clear job keeps it in an option).
            $index = 0;
            $cursor = null;
            if ($it !== null) {
                $position = (int) $it - 1;
                if ($position < 0) {
                    $it = 0;
                    return false;
                }
                $index = $position % self::SCAN_NODES;
                $cursor = intdiv($position, self::SCAN_NODES);
                $cursor = $cursor > 0 ? $cursor : null;
            }
            $nodes = $this->primaries();
            if (!isset($nodes[$index])) {
                $it = 0;
                return [];
            }
            try {
                if ($cursor === null) {
                    // A stopped node answers SCAN with an empty, finished walk and no error: ask it first.
                    $this->require_node($nodes[$index]);
                }
                $keys = $this->client->scan($cursor, $nodes[$index], $pattern, (int) $count);
            } catch (\Throwable $error) {
                throw self::failure($error); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An exception message is never output; callers log it or show it escaped.
            }
            if (!$cursor) {
                $index++;
                $cursor = 0;
            }
            if ($index >= count($nodes)) {
                $it = 0;
            } elseif ((int) $cursor > intdiv(PHP_INT_MAX, self::SCAN_NODES) - 1) {
                throw self::failure('Redis Cluster scan position is too large to carry.');
            } else {
                $it = (int) $cursor * self::SCAN_NODES + $index + 1;
            }
            return is_array($keys) ? $keys : [];
        }

        /** Keys in every primary, summed. Throws when a primary cannot be reached. */
        public function dbSize() {
            $total = 0;
            try {
                foreach ($this->primaries() as $node) {
                    $total += (int) $this->client->dbSize($node);
                }
            } catch (\Throwable $error) {
                throw self::failure($error); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An exception message is never output; callers log it or show it escaped.
            }
            return $total;
        }

        /** Empty every primary. True only when every one of them was emptied. */
        public function flushDb($async = null) {
            $all = true;
            foreach ($this->primaries() as $node) {
                try {
                    $done = $async === null ? $this->client->flushDb($node) : $this->client->flushDb($node, (bool) $async);
                } catch (\Throwable $error) {
                    $this->error = 'Redis Cluster node ' . $node[0] . ':' . $node[1] . ' was not emptied: ' . $error->getMessage();
                    $done = false;
                }
                $all = $all && (bool) $done;
            }
            return $all;
        }

        /**
         * INFO merged across primaries: counters and memory summed, keyspace lines added up, every
         * other field from the first node that answered. Adds cluster_nodes, cluster_nodes_down.
         * Unreachable primaries are counted, not fatal, so status screens still show something.
         */
        public function info($section = null) {
            $merged = [];
            $down = 0;
            $answered = 0;
            $nodes = $this->primaries();
            foreach ($nodes as $node) {
                try {
                    $info = $section === null ? $this->client->info($node) : $this->client->info($node, $section);
                } catch (\Throwable $error) {
                    $info = false;
                }
                if (!is_array($info)) {
                    $down++;
                    continue;
                }
                $answered++;
                foreach ($info as $field => $value) {
                    if (!array_key_exists($field, $merged)) {
                        $merged[$field] = $value;
                    } elseif (preg_match('/^db\d+$/', (string) $field)) {
                        $merged[$field] = self::add_keyspace((string) $merged[$field], (string) $value);
                    } elseif (preg_match(self::INFO_SUM, (string) $field) && is_numeric($value) && is_numeric($merged[$field])) {
                        $merged[$field] = $merged[$field] + $value;
                    }
                }
            }
            if (!$answered) {
                return false;
            }
            foreach (['used_memory', 'used_memory_rss', 'used_memory_peak', 'maxmemory'] as $field) {
                if (isset($merged[$field], $merged[$field . '_human'])) {
                    $merged[$field . '_human'] = self::human((float) $merged[$field]);
                }
            }
            $merged['cluster_nodes'] = count($nodes);
            $merged['cluster_nodes_down'] = $down;
            return $merged;
        }

        /** CONFIG GET answered by the first primary that answers; CONFIG SET sent to each. */
        public function config($operation, $name = null, $value = null) {
            $operation = strtoupper((string) $operation);
            $nodes = $this->primaries();
            $all = (bool) $nodes;
            foreach ($nodes as $node) {
                try {
                    $reply = $operation === 'SET' ? $this->client->config($node, 'SET', $name, $value) : $this->client->config($node, $operation, $name);
                } catch (\Throwable $error) {
                    $reply = false;
                }
                if ($operation !== 'SET' && $reply !== false) {
                    return self::pairs($reply);
                }
                $all = $all && $reply !== false;
            }
            return $operation === 'SET' ? $all : false;
        }

        // ---------------------------------------------------------------- helpers

        /**
         * CLIENT SETNAME on every primary; CLIENT LIST joined across them (text for the raw
         * command, a list of parsed rows for client('LIST'), as the ordinary client gives); other
         * subcommands answered by the first primary.
         */
        private function client_command($raw, ...$args) {
            $sub = strtoupper((string) ($args[0] ?? ''));
            $joined = $raw ? '' : [];
            $named = false;
            foreach ($this->primaries() as $node) {
                try {
                    $reply = $raw ? $this->client->rawCommand($node, 'CLIENT', ...$args) : $this->client->client($node, ...$args);
                } catch (\Throwable $error) {
                    continue;
                }
                if ($sub === 'LIST') {
                    if ($raw) {
                        $joined .= is_string($reply) ? rtrim($reply, "\n") . "\n" : '';
                    } elseif (is_array($reply)) {
                        $joined = array_merge($joined, $reply);
                    }
                } elseif ($sub === 'SETNAME') {
                    $named = $named || (bool) $reply;
                } else {
                    return $reply;
                }
            }
            return $sub === 'LIST' ? $joined : $named;
        }

        /**
         * The exception to throw: a \RedisException where the extension is loaded, so callers
         * that catch the ordinary client's exception (retry loops) catch the cluster's too.
         *
         * @param \Throwable|string $cause
         * @return \RuntimeException
         */
        private static function failure($cause) {
            if ($cause instanceof \Throwable && class_exists('RedisException', false) && $cause instanceof \RedisException) {
                return $cause;
            }
            $message = $cause instanceof \Throwable ? $cause->getMessage() : (string) $cause;
            if (strpos($message, 'Redis Cluster') === false) {
                $message = 'Redis Cluster: ' . $message;
            }
            return class_exists('RedisException', false) ? new \RedisException($message) : new \RuntimeException($message);
        }

        /** Throw when a primary does not answer PING. */
        private function require_node(array $node) {
            try {
                $up = (bool) $this->client->ping($node);
            } catch (\Throwable $error) {
                $up = false;
            }
            if (!$up) {
                throw self::failure('Redis Cluster node ' . $node[0] . ':' . $node[1] . ' is not answering.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An exception message is never output; callers log it or show it escaped.
            }
        }

        /** The cluster client gives null for a missing value where the ordinary one gives false. */
        private static function nil($reply) {
            return $reply === null ? false : $reply;
        }

        /** CONFIG GET comes back as [name, value, ...] from the cluster client; make it name => value. */
        private static function pairs($reply) {
            if (!is_array($reply) || !$reply || !array_key_exists(0, $reply)) {
                return $reply;
            }
            $out = [];
            for ($i = 0; $i + 1 < count($reply); $i += 2) {
                $out[(string) $reply[$i]] = $reply[$i + 1];
            }
            return $out;
        }

        /** A keyless raw command answered by the first primary that answers. */
        private function first_node_raw($verb, array $args) {
            foreach ($this->primaries() as $node) {
                try {
                    return $this->client->rawCommand($node, $verb, ...$args);
                } catch (\Throwable $error) {
                    continue;
                }
            }
            return false;
        }

        /** INFO as the text the raw command would give. */
        private function info_text($section) {
            $info = $this->info($section);
            if (!is_array($info)) {
                return false;
            }
            $lines = [];
            foreach ($info as $field => $value) {
                $lines[] = $field . ':' . (is_scalar($value) ? (string) $value : '');
            }
            return implode("\r\n", $lines) . "\r\n";
        }

        private function call($method, array $args) {
            if ($this->queue !== null) {
                return $this->enqueue($method, $args);
            }
            try {
                return $this->client->$method(...$args);
            } catch (\Throwable $error) {
                throw self::failure($error); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An exception message is never output; callers log it or show it escaped.
            }
        }

        private function enqueue($method, array $args) {
            $this->queue[] = [$method, $args];
            return $this;
        }

        private function sum_per_key($method, array $keys) {
            if ($this->queue !== null) {
                return $this->enqueue($method, $keys);
            }
            if (count($keys) === 1 && is_array($keys[0])) {
                $keys = $keys[0];
            }
            $total = 0;
            try {
                foreach ($keys as $key) {
                    $total += (int) $this->client->$method((string) $key);
                }
            } catch (\Throwable $error) {
                throw self::failure($error); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An exception message is never output; callers log it or show it escaped.
            }
            return $total;
        }

        private static function add_keyspace($a, $b) {
            parse_str(str_replace(',', '&', $a), $x);
            parse_str(str_replace(',', '&', $b), $y);
            $keys = (int) ($x['keys'] ?? 0) + (int) ($y['keys'] ?? 0);
            $avg = $keys > 0 ? (int) round(((int) ($x['avg_ttl'] ?? 0) * (int) ($x['keys'] ?? 0) + (int) ($y['avg_ttl'] ?? 0) * (int) ($y['keys'] ?? 0)) / $keys) : 0;
            return 'keys=' . $keys . ',expires=' . ((int) ($x['expires'] ?? 0) + (int) ($y['expires'] ?? 0)) . ',avg_ttl=' . $avg;
        }

        private static function human($bytes) {
            $units = ['B', 'K', 'M', 'G', 'T'];
            $i = 0;
            while ($bytes >= 1024 && $i < count($units) - 1) {
                $bytes /= 1024;
                $i++;
            }
            return $i === 0 ? (string) (int) $bytes . 'B' : sprintf('%.2f%s', $bytes, $units[$i]);
        }
        // aceredis-cluster:end
    }
}

if (!class_exists('AceRedisApcuStore', false)) {
    /**
     * APCu store for a site with no Redis: the same code as ApcuStore in the plugin
     * (includes/class-apcu-store.php), between the markers. Change every copy together.
     */
    class AceRedisApcuStore {
        // aceredis-apcu-store:start
        const VERSION_LABEL     = 'APCu';
        const DEFAULT_MAX_VALUE = 2097152;   // 2 MB per value.
        const DEFAULT_MAX_TOTAL = 134217728; // 128 MB per site.
        const DEFAULT_RESERVE   = 0.10;      // Refuse writes when less than 10% of APCu is free.
        const STATE_MAX_OPS     = 1000;      // Past this many queued changes, the file says "flush".
        const SHARED_KEYS       = '/(?:^|:)(?:gen|site_version)$/';
        const OPT_SERIALIZER    = 1;         // Same number as \Redis::OPT_SERIALIZER.
        const PIPELINE          = 2;         // Same number as \Redis::PIPELINE.
        const PATTERN_KEY       = "\0pattern:"; // Stand-in key a relay scan returns (see scan()).

        /** @var string */
        protected $prefix;
        /** @var string */
        protected $state_file;
        /** @var bool True in WP-CLI, phpdbg or wherever APCu is not usable: changes go to the file. */
        protected $relay;
        /** @var int */
        protected $max_value;
        /** @var int */
        protected $max_total;
        /** @var float */
        protected $reserve;
        /** @var string */
        protected $shared_keys;
        /** @var array<int,mixed> */
        protected $options = [];
        /** @var string|null */
        protected $last_error = null;
        /** @var array<int,array>|null Queued calls between multi()/pipeline() and exec(). */
        protected $queue = null;
        /** @var array<string,array> scan() snapshots by cursor. */
        protected $scans = [];
        /** @var int */
        protected $scan_seq = 0;
        /** @var bool|null Memoised "APCu has room", checked again after $slice bytes written. */
        protected $room = null;
        /** @var int Bytes written since room was last checked. */
        protected $written = 0;
        /** @var int A quarter of the reserve, so a busy request cannot write through it unseen. */
        protected $slice = 65536;
        /** @var array|null Shared state, read once per request (and after each write to it). */
        protected $state = null;
        /** @var array<string,array> Relay changes not yet written to the state file. */
        protected $pending = [];
        /** @var float */
        protected $pending_since = 0.0;
        /** @var bool */
        protected $shutdown_hooked = false;
        /** @var array<string,int> */
        protected $stats = ['hits' => 0, 'misses' => 0, 'writes' => 0, 'refused_full' => 0, 'refused_large' => 0, 'relayed' => 0, 'applied' => 0];

        /**
         * Per-site prefix from the same salt source the drop-ins use for the Redis namespace
         * (WP_CACHE_KEY_SALT, DB_NAME, table prefix), so two sites in one pool never meet.
         *
         * @param string $salt_source
         * @return string
         */
        public static function site_prefix($salt_source) {
            return 'aceredis_as:' . substr(md5((string) $salt_source), 0, 12) . ':';
        }

        /** The salt the drop-ins use for this site's Redis namespace, so the prefix matches everywhere. */
        public static function install_salt() {
            return (defined('WP_CACHE_KEY_SALT') ? (string) constant('WP_CACHE_KEY_SALT') : '')
                . '|' . (defined('DB_NAME') ? (string) constant('DB_NAME') : '')
                . '|' . (isset($GLOBALS['table_prefix']) ? (string) $GLOBALS['table_prefix'] : '');
        }

        /** Folder for the state file and the back-end marker: wp-content/cache/aceredis. */
        public static function state_dir() {
            return (defined('WP_CONTENT_DIR') ? (string) constant('WP_CONTENT_DIR') : (defined('ABSPATH') ? constant('ABSPATH') . 'wp-content' : '.')) . '/cache/aceredis';
        }

        /** The store for this WordPress install. */
        public static function for_install(array $config = []) {
            return new self(self::site_prefix(self::install_salt()), self::state_dir(), $config);
        }

        /**
         * The chosen back end: ACEREDIS_BACKEND, then the plugin setting, then (for the page
         * drop-in, which cannot read settings) the marker file the plugin keeps beside the state
         * file. Anything but "apcu" means Redis. Never decided by what happens to be reachable.
         *
         * @param array|null $settings Plugin settings, or null when they cannot be read.
         * @return string "redis" or "apcu".
         */
        public static function backend($settings = null) {
            if (defined('ACEREDIS_BACKEND')) {
                return strtolower((string) constant('ACEREDIS_BACKEND')) === 'apcu' ? 'apcu' : 'redis';
            }
            if (is_array($settings)) {
                return (($settings['backend'] ?? 'redis') === 'apcu') ? 'apcu' : 'redis';
            }
            return @is_file(self::state_dir() . '/backend-apcu') ? 'apcu' : 'redis';
        }

        /** True when this PHP process can use APCu for the web store. */
        public static function apcu_ready() {
            return function_exists('apcu_fetch') && function_exists('apcu_enabled') && apcu_enabled()
                && PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg';
        }

        /** True when APCu is installed and on for web requests (what Status and Site Health ask). */
        public static function apcu_installed() {
            return extension_loaded('apcu') && filter_var(ini_get('apc.enabled'), FILTER_VALIDATE_BOOLEAN);
        }

        /**
         * @param string $prefix     From site_prefix().
         * @param string $state_dir  Writable folder for the shared state file (wp-content/cache/aceredis).
         * @param array  $config     max_value, max_total, reserve (0 to 0.5), shared_keys (regex), relay (bool, tests).
         */
        public function __construct($prefix, $state_dir, array $config = []) {
            $this->prefix      = (string) $prefix;
            $this->state_file  = rtrim((string) $state_dir, '/') . '/apcu-' . substr(md5($this->prefix), 0, 12) . '.json';
            $this->max_value   = max(1024, (int) ($config['max_value'] ?? self::DEFAULT_MAX_VALUE));
            $this->max_total   = max($this->max_value, (int) ($config['max_total'] ?? self::DEFAULT_MAX_TOTAL));
            $this->reserve     = max(0.0, min(0.5, (float) ($config['reserve'] ?? self::DEFAULT_RESERVE)));
            $this->shared_keys = (string) ($config['shared_keys'] ?? self::SHARED_KEYS);
            $this->relay       = array_key_exists('relay', $config) ? (bool) $config['relay'] : !self::apcu_ready();
            if (!$this->relay) {
                $this->apply_state();
            }
        }

        /** Whether this process writes changes to the state file instead of APCu. */
        public function is_relay() {
            return $this->relay;
        }

        // ------------------------------------------------------------ connection-shaped calls

        public function connect(...$args) { return $this->isConnected(); }
        public function pconnect(...$args) { return $this->isConnected(); }
        public function auth($credentials) { return true; }
        public function close() { return true; }

        public function isConnected() {
            if ($this->relay) { return is_dir(dirname($this->state_file)) || @mkdir(dirname($this->state_file), 0775, true); } // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Runs inside the object cache before WordPress loads, so WP_Filesystem is not available; the folder for the cross-process state file.
            return function_exists('apcu_enabled') && apcu_enabled();
        }

        public function ping($message = null) {
            if (!$this->isConnected()) { throw $this->fail('APCu is not available in this PHP process.'); }
            return $message === null ? true : $message;
        }

        public function select($db) {
            if ((int) $db !== 0) { throw $this->fail('APCu store: only database 0 exists.'); }
            return true;
        }

        public function setOption($option, $value) { $this->options[(int) $option] = $value; return true; }
        public function getOption($option) { return $this->options[(int) $option] ?? 0; }
        public function getLastError() { return $this->last_error; }
        public function clearLastError() { $this->last_error = null; return true; }

        public function client(...$args) { throw $this->fail('APCu store: CLIENT is a Redis server command.'); }

        // ------------------------------------------------------------ strings

        public function get($key) {
            if ($this->queue !== null) { return $this->enqueue(__FUNCTION__, func_get_args()); }
            if ($this->is_shared($key)) { return $this->shared_get($key); }
            $e = $this->entry($key);
            if ($e === null || $e[1] !== 's') { return false; }
            return $e[2];
        }

        /**
         * @param string     $key
         * @param mixed      $value
         * @param mixed      $options Seconds, or ['nx'|'xx', 'ex' => s, 'px' => ms].
         * @return bool
         */
        public function set($key, $value, $options = null) {
            if ($this->queue !== null) { return $this->enqueue(__FUNCTION__, func_get_args()); }
            $ttl = 0;
            $nx = $xx = false;
            if (is_numeric($options)) {
                $ttl = (int) $options;
            } elseif (is_array($options)) {
                foreach ($options as $k => $v) {
                    $flag = strtolower(is_int($k) ? (string) $v : (string) $k);
                    if ($flag === 'nx') { $nx = true; }
                    if ($flag === 'xx') { $xx = true; }
                    if ($flag === 'ex') { $ttl = (int) $v; }
                    if ($flag === 'px') { $ttl = (int) ceil(((int) $v) / 1000); }
                }
            }
            if ($this->is_shared($key)) { return $this->shared_set($key, $this->scalar($value), $nx); }
            if ($this->relay) {
                // A conditional write cannot be judged here; the web copy is dropped either way.
                $this->relay_op(['del', (string) $key]);
                return !$xx;
            }
            return $this->locked($key, function () use ($key, $value, $ttl, $nx, $xx) {
                $exists = $this->entry($key) !== null;
                if (($nx && $exists) || ($xx && !$exists)) { return false; }
                return $this->put($key, 's', $this->scalar($value), $ttl);
            });
        }

        public function setex($key, $ttl, $value) {
            if ($this->queue !== null) { return $this->enqueue(__FUNCTION__, func_get_args()); }
            return $this->set($key, $value, ['ex' => max(1, (int) $ttl)]);
        }

        public function expire($key, $ttl) {
            if ($this->queue !== null) { return $this->enqueue(__FUNCTION__, func_get_args()); }
            if ($this->relay) { $this->relay_op(['del', (string) $key]); return true; }
            return $this->locked($key, function () use ($key, $ttl) {
                $e = $this->entry($key);
                if ($e === null) { return false; }
                if ((int) $ttl <= 0) { $this->remove([$key]); return true; }
                return $this->put($key, $e[1], $e[2], (int) $ttl);
            });
        }

        public function ttl($key) {
            if ($this->queue !== null) { return $this->enqueue(__FUNCTION__, func_get_args()); }
            $e = $this->entry($key, false);
            if ($e === null) { return -2; }
            return $e[0] === 0 ? -1 : max(0, $e[0] - time());
        }

        public function del(...$keys) {
            if ($this->queue !== null) { return $this->enqueue(__FUNCTION__, func_get_args()); }
            return $this->remove(self::flat($keys));
        }

        public function unlink(...$keys) {
            if ($this->queue !== null) { return $this->enqueue(__FUNCTION__, func_get_args()); }
            return $this->remove(self::flat($keys));
        }

        public function exists(...$keys) {
            if ($this->queue !== null) { return $this->enqueue(__FUNCTION__, func_get_args()); }
            $n = 0;
            foreach (self::flat($keys) as $k) {
                $n += $this->is_shared($k) ? ($this->shared_get($k) !== false ? 1 : 0) : ($this->entry($k, false) !== null ? 1 : 0);
            }
            return $n;
        }

        public function incr($key) { return $this->incrBy($key, 1); }
        public function decr($key) { return $this->incrBy($key, -1); }
        public function decrBy($key, $by) { return $this->incrBy($key, -(int) $by); }

        public function incrBy($key, $by) {
            if ($this->queue !== null) { return $this->enqueue('incrBy', [$key, $by]); }
            if ($this->is_shared($key)) { return $this->shared_incr($key, (int) $by); }
            if ($this->relay) {
                $this->relay_op(['del', (string) $key]);
                throw $this->fail('APCu store: WP-CLI and system cron cannot read the web server\'s counters; ' . $key . ' was dropped there instead.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An exception message is never output; callers log it or show it escaped.
            }
            return $this->locked($key, function () use ($key, $by) {
                $e = $this->entry($key);
                $cur = $e === null ? '0' : $e[2];
                if ($e !== null && ($e[1] !== 's' || !preg_match('/^-?\d+$/', (string) $cur))) {
                    throw $this->fail('ERR value is not an integer or out of range');
                }
                $next = (int) $cur + (int) $by;
                $this->put($key, 's', (string) $next, $e === null || $e[0] === 0 ? 0 : max(1, $e[0] - time()));
                return $next;
            });
        }

        public function strlen($key) {
            if ($this->queue !== null) { return $this->enqueue(__FUNCTION__, func_get_args()); }
            $v = $this->get($key);
            return is_string($v) ? strlen($v) : 0;
        }

        public function mget(array $keys) {
            if ($this->queue !== null) { return $this->enqueue(__FUNCTION__, func_get_args()); }
            $out = [];
            foreach (array_values($keys) as $k) { $out[] = $this->get($k); }
            return $out;
        }

        // ------------------------------------------------------------ sets, sorted sets, hashes

        public function sAdd($key, ...$members) {
            if ($this->queue !== null) { return $this->enqueue(__FUNCTION__, func_get_args()); }
            $members = self::flat($members);
            if ($this->relay) { $this->relay_op(['del', (string) $key]); return count($members); }
            return $this->collection($key, 'set', function (array $set) use ($members) {
                $added = 0;
                foreach ($members as $m) {
                    if (!isset($set[(string) $m])) { $set[(string) $m] = true; $added++; }
                }
                return [$set, $added];
            });
        }

        public function sMembers($key) {
            if ($this->queue !== null) { return $this->enqueue(__FUNCTION__, func_get_args()); }
            $e = $this->entry($key);
            return ($e !== null && $e[1] === 'set') ? array_map('strval', array_keys($e[2])) : [];
        }

        public function sCard($key) {
            $e = $this->entry($key);
            return ($e !== null && $e[1] === 'set') ? count($e[2]) : 0;
        }

        public function sPop($key, $count = null) {
            if ($this->relay) { return $count === null ? false : []; }
            return $this->collection($key, 'set', function (array $set) use ($count) {
                $n = $count === null ? 1 : max(0, (int) $count);
                $taken = array_slice(array_map('strval', array_keys($set)), 0, $n);
                foreach ($taken as $m) { unset($set[$m]); }
                return [$set, $count === null ? ($taken[0] ?? false) : $taken];
            });
        }

        public function hGetAll($key) {
            if ($this->queue !== null) { return $this->enqueue(__FUNCTION__, func_get_args()); }
            $e = $this->entry($key);
            return ($e !== null && $e[1] === 'hash') ? array_map('strval', $e[2]) : [];
        }

        public function hIncrBy($key, $field, $by) {
            if ($this->queue !== null) { return $this->enqueue(__FUNCTION__, func_get_args()); }
            if ($this->relay) { $this->relay_op(['del', (string) $key]); return (int) $by; }
            return $this->collection($key, 'hash', function (array $hash) use ($field, $by) {
                $hash[(string) $field] = (int) ($hash[(string) $field] ?? 0) + (int) $by;
                return [$hash, $hash[(string) $field]];
            });
        }

        public function zRange($key, $start, $stop) {
            $e = $this->entry($key);
            if ($e === null || $e[1] !== 'zset') { return []; }
            $z = $e[2];
            asort($z, SORT_NUMERIC);
            $members = array_map('strval', array_keys($z));
            $n = count($members);
            $start = (int) $start < 0 ? max(0, $n + (int) $start) : (int) $start;
            $stop = (int) $stop < 0 ? $n + (int) $stop : min($n - 1, (int) $stop);
            return $stop < $start ? [] : array_slice($members, $start, $stop - $start + 1);
        }

        /**
         * The page path index script (includes/class-page-path-index.php) without Lua: drop
         * members whose expiry has passed, refuse a new member when the set is full, keep the
         * later expiry, and make the key live as long as its longest member.
         *
         * @return int 1 when registered, 0 when the set is full.
         */
        public function aceredis_path_register($key, $member, $ttl, $limit) {
            if ($this->relay) { $this->relay_op(['del', (string) $key]); return 1; }
            return $this->locked($key, function () use ($key, $member, $ttl, $limit) {
                $now = time();
                $e = $this->entry($key);
                $z = ($e !== null && $e[1] === 'zset') ? $e[2] : [];
                foreach ($z as $m => $score) { if ($score <= $now) { unset($z[$m]); } }
                $previous = $z[(string) $member] ?? null;
                if ($previous === null && count($z) >= (int) $limit) { return 0; }
                $expires = max((int) $previous, $now + (int) $ttl);
                $z[(string) $member] = $expires;
                $key_ttl = max($e !== null && $e[0] > 0 ? $e[0] - $now : 0, $expires - $now);
                return $this->put($key, 'zset', $z, $key_ttl) ? 1 : 0;
            });
        }

        // ------------------------------------------------------------ raw commands

        public function rawCommand($verb, ...$args) {
            if ($this->queue !== null) { return $this->enqueue(__FUNCTION__, func_get_args()); }
            $upper = strtoupper((string) $verb);
            switch ($upper) {
                case 'GET':    return $this->get($args[0] ?? '');
                case 'SET':    return $this->raw_set($args);
                case 'SETEX':  return $this->setex($args[0], $args[1], $args[2]);
                case 'DEL':    return $this->del(...$args);
                case 'UNLINK': return $this->unlink(...$args);
                case 'EXISTS': return $this->exists(...$args);
                case 'EXPIRE': return $this->expire($args[0], $args[1]) ? 1 : 0;
                case 'TTL':    return $this->ttl($args[0]);
                case 'INCR':   return $this->incrBy($args[0], 1);
                case 'INCRBY': return $this->incrBy($args[0], $args[1]);
                case 'DECRBY': return $this->incrBy($args[0], -(int) $args[1]);
                case 'MGET':   return $this->mget($args);
                case 'SADD':   return $this->sAdd(...$args);
                case 'SMEMBERS': return $this->sMembers($args[0]);
                case 'SCARD':  return $this->sCard($args[0]);
                case 'SPOP':   return $this->sPop($args[0], $args[1] ?? null);
                case 'ZRANGE': return $this->zRange($args[0], $args[1], $args[2]);
                case 'PING':   return $this->ping() ? 'PONG' : false;
                case 'SELECT': return $this->select($args[0] ?? 0);
                case 'DBSIZE': return $this->dbSize();
                case 'FLUSHDB': return $this->flushDb();
                case 'INFO':   return $this->info();
                case 'MEMORY':
                    $sub = strtoupper((string) ($args[0] ?? ''));
                    if ($sub === 'USAGE') {
                        $e = $this->entry($args[1] ?? '', false);
                        return $e === null ? false : strlen(serialize($e[2])) + 64;
                    }
                    if ($sub === 'STATS') { return $this->info(); }
                    break;
            }
            throw $this->fail('APCu store: ' . $upper . ' is not available without Redis.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An exception message is never output; callers log it or show it escaped.
        }

        /** rawCommand('SET', key, value, ['NX'|'XX'], ['EX', s]) */
        protected function raw_set(array $args) {
            $opts = [];
            for ($i = 2, $n = count($args); $i < $n; $i++) {
                $flag = strtolower((string) $args[$i]);
                if ($flag === 'ex' || $flag === 'px') { $opts[$flag] = $args[++$i] ?? 0; } else { $opts[] = $flag; }
            }
            return $this->set($args[0], $args[1], $opts) ? true : false;
        }

        // ------------------------------------------------------------ pipelines

        public function pipeline() { $this->queue = []; return $this; }
        public function multi($mode = null) { $this->queue = []; return $this; }
        public function discard() { $this->queue = null; return true; }

        public function exec() {
            $queue = (array) $this->queue;
            $this->queue = null;
            $out = [];
            foreach ($queue as $call) {
                try {
                    $out[] = $this->{$call[0]}(...$call[1]);
                } catch (\RuntimeException $e) {
                    $out[] = false;
                }
            }
            return $out;
        }

        // ------------------------------------------------------------ keyspace

        /**
         * SCAN over this site's keys only. Same contract as phpredis: $it null to start, keys
         * per call, $it 0 after the last batch, false once finished.
         */
        public function scan(&$it, $pattern = null, $count = 0) {
            if ($it === 0) { return false; }
            if ($this->relay) {
                // Nothing to list here, and most scans only count. One stand-in key carries the
                // pattern: deleting it (scan, then delete, as every purge does) queues the
                // pattern for the web workers; a scan that only counts deletes nothing.
                $it = 0;
                return $pattern === null ? [] : [self::PATTERN_KEY . $pattern];
            }
            if ($it === null) {
                $this->scans[++$this->scan_seq] = $this->site_keys($pattern);
                $it = $this->scan_seq;
                $this->scans[$it . ':pos'] = [0];
            }
            $keys = $this->scans[$it] ?? [];
            $pos = $this->scans[$it . ':pos'][0] ?? 0;
            $batch = array_slice($keys, $pos, max(10, (int) $count ?: 10));
            $pos += count($batch);
            if ($pos >= count($keys)) {
                unset($this->scans[$it], $this->scans[$it . ':pos']);
                $it = 0;
            } else {
                $this->scans[$it . ':pos'] = [$pos];
            }
            return $batch;
        }

        public function dbSize() {
            return $this->relay ? 0 : count($this->site_keys(null));
        }

        public function flushDb($async = null) {
            if ($this->relay) { $this->relay_op(['flush']); return true; }
            $this->delete_matching('/^' . preg_quote($this->prefix, '/') . '/');
            $this->room = null;
            return true;
        }

        /** Shaped like phpredis info() for the fields Status and the health panel read. */
        public function info($section = null) {
            $version = phpversion('apcu') ?: '';
            $base = [
                'redis_version'      => self::VERSION_LABEL . ' ' . $version,
                'redis_mode'         => 'apcu',
                'server_type'        => 'apcu',
                'connected_clients'  => 'N/A',
                'aof_enabled'        => 0,
                'rdb_last_save_time' => 0,
            ];
            if ($this->relay) {
                return $base + ['apcu_relay' => 1, 'used_memory' => 0, 'used_memory_human' => '0B', 'maxmemory' => 0, 'keyspace_hits' => 0, 'keyspace_misses' => 0, 'uptime_in_seconds' => 0, 'db0' => 'keys=0,expires=0'];
            }
            $cache = apcu_cache_info(true);
            $sma = apcu_sma_info(true);
            $total = (int) ($sma['num_seg'] ?? 1) * (int) ($sma['seg_size'] ?? 0);
            $site_bytes = 0;
            $keys = 0;
            $expires = 0;
            foreach (new \APCUIterator('/^' . preg_quote($this->prefix, '/') . '/', APC_ITER_MEM_SIZE | APC_ITER_TTL) as $item) {
                if (strpos((string) ($item['key'] ?? ''), $this->prefix . '__') === 0) { continue; }
                $site_bytes += (int) ($item['mem_size'] ?? 0);
                $keys++;
                if (!empty($item['ttl'])) { $expires++; }
            }
            return $base + [
                'used_memory'          => $site_bytes,
                'used_memory_human'    => self::human($site_bytes),
                'used_memory_rss'      => $total - (int) ($sma['avail_mem'] ?? 0),
                'used_memory_dataset'  => $site_bytes,
                'maxmemory'            => $total,
                'maxmemory_human'      => self::human($total),
                'apcu_available'       => (int) ($sma['avail_mem'] ?? 0),
                'apcu_entries'         => (int) ($cache['num_entries'] ?? 0),
                'apcu_expunges'        => (int) ($cache['expunges'] ?? 0),
                'keyspace_hits'        => (int) ($cache['num_hits'] ?? 0),
                'keyspace_misses'      => (int) ($cache['num_misses'] ?? 0),
                'uptime_in_seconds'    => max(0, time() - (int) ($cache['start_time'] ?? time())),
                'instantaneous_ops_per_sec' => 0,
                'db0'                  => 'keys=' . $keys . ',expires=' . $expires,
            ];
        }

        /** CONFIG GET for the two names the health check reads; everything else is empty. */
        public function config($operation, $name = null, $value = null) {
            if (strtoupper((string) $operation) !== 'GET') { throw $this->fail('APCu store: CONFIG ' . $operation . ' is not available; APCu is set in php.ini.'); } // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An exception message is never output; callers log it or show it escaped.
            $info = $this->info();
            $map = ['maxmemory' => (string) ($info['maxmemory'] ?? 0), 'maxmemory-policy' => 'apcu-expunge'];
            return isset($map[$name]) ? [$name => $map[$name]] : [];
        }

        /** Writes refused for want of room since APCu last started (all requests). */
        public function refused_writes() {
            if ($this->relay) { return 0; }
            $n = apcu_fetch($this->prefix . '__refused', $ok);
            return $ok ? (int) $n : 0;
        }

        /** @return array<string,int> Counters for this request. */
        public function stats() {
            return $this->stats + ['relay' => $this->relay ? 1 : 0];
        }

        // ------------------------------------------------------------ internals

        /** [expires (0 = never), type, value] or null; drops an entry found expired. */
        protected function entry($key, $count = true) {
            if ($this->relay) { if ($count) { $this->stats['misses']++; } return null; }
            $e = apcu_fetch($this->prefix . $key, $ok);
            if (!$ok || !is_array($e) || count($e) !== 3) {
                if ($count) { $this->stats['misses']++; }
                return null;
            }
            if ($e[0] !== 0 && $e[0] <= time()) {
                apcu_delete($this->prefix . $key);
                if ($count) { $this->stats['misses']++; }
                return null;
            }
            if ($count) { $this->stats['hits']++; }
            return $e;
        }

        protected function put($key, $type, $value, $ttl) {
            $bytes = is_string($value) ? strlen($value) : strlen(serialize($value));
            if ($bytes > $this->max_value) {
                $this->stats['refused_large']++;
                $this->last_error = 'APCu store: value of ' . $bytes . ' bytes is over the ' . $this->max_value . ' byte limit.';
                return false;
            }
            if ($this->written > $this->slice) {
                $this->room = null;
                $this->written = 0;
            }
            if (!$this->has_room()) {
                $this->stats['refused_full']++;
                if (apcu_inc($this->prefix . '__refused') === false) { apcu_add($this->prefix . '__refused', 1); }
                $this->last_error = 'APCu store: APCu is nearly full, so the write was refused.';
                return false;
            }
            $ttl = max(0, (int) $ttl);
            $ok = apcu_store($this->prefix . $key, [$ttl ? time() + $ttl : 0, $type, $value], $ttl);
            if ($ok) {
                $this->stats['writes']++;
                $this->written += $bytes;
                // Site total, counted as writes happen and measured afresh every 30 seconds.
                if (apcu_inc($this->prefix . '__bytes', $bytes) === false) { $this->room = null; }
            } else { $this->last_error = 'APCu store: APCu refused the write (out of memory).'; }
            return $ok;
        }

        /** Free memory above the reserve, and this site under its own total. Once per request. */
        protected function has_room() {
            if ($this->room !== null) { return $this->room; }
            $sma = apcu_sma_info(true);
            $total = (int) ($sma['num_seg'] ?? 1) * (int) ($sma['seg_size'] ?? 0);
            $free = (int) ($sma['avail_mem'] ?? 0);
            $room = $total > 0 && $free > $total * $this->reserve;
            $this->slice = max(65536, min(1048576, (int) ($total * $this->reserve / 4), intdiv($this->max_total, 16)));
            if ($room) {
                $used = apcu_fetch($this->prefix . '__bytes', $ok);
                if (!$ok) {
                    $used = 0;
                    foreach (new \APCUIterator('/^' . preg_quote($this->prefix, '/') . '/', APC_ITER_MEM_SIZE) as $item) { $used += (int) $item['mem_size']; }
                    apcu_store($this->prefix . '__bytes', $used, 30);
                }
                $room = (int) $used < $this->max_total;
            }
            return $this->room = $room;
        }

        protected function remove(array $keys) {
            $n = 0;
            foreach ($keys as $k) {
                if ($this->is_shared($k)) { $n += $this->shared_set($k, null, false) ? 1 : 0; continue; }
                if ($this->relay) {
                    $k = (string) $k;
                    $this->relay_op(strpos($k, self::PATTERN_KEY) === 0 ? ['delp', substr($k, strlen(self::PATTERN_KEY))] : ['del', $k]);
                    $n++;
                    continue;
                }
                $n += apcu_delete($this->prefix . $k) ? 1 : 0;
            }
            return $n;
        }

        /** Read-modify-write of a set or hash under the key's lock. */
        protected function collection($key, $type, callable $change) {
            return $this->locked($key, function () use ($key, $type, $change) {
                $e = $this->entry($key);
                if ($e !== null && $e[1] !== $type) { throw $this->fail('WRONGTYPE Operation against a key holding the wrong kind of value'); }
                list($value, $result) = $change($e === null ? [] : $e[2]);
                $ttl = ($e === null || $e[0] === 0) ? 0 : max(1, $e[0] - time());
                if (empty($value)) { apcu_delete($this->prefix . $key); } else { $this->put($key, $type, $value, $ttl); }
                return $result;
            });
        }

        /** A short per-key lock across workers (apcu_add is atomic). */
        protected function locked($key, callable $fn) {
            $lock = $this->prefix . '__lock:' . $key;
            for ($i = 0; $i < 400 && !apcu_add($lock, 1, 2); $i++) { usleep(50); }
            try {
                return $fn();
            } finally {
                apcu_delete($lock);
            }
        }

        /** Keys of this site (without the prefix) matching a Redis glob pattern. */
        protected function site_keys($pattern) {
            $out = [];
            $len = strlen($this->prefix);
            foreach (new \APCUIterator('/^' . preg_quote($this->prefix, '/') . '/', APC_ITER_KEY) as $item) {
                $k = substr((string) $item['key'], $len);
                if (strpos($k, '__') === 0) { continue; }
                if ($pattern === null || fnmatch((string) $pattern, $k)) { $out[] = $k; }
            }
            return $out;
        }

        protected function delete_matching($regex) {
            apcu_delete(new \APCUIterator($regex, APC_ITER_KEY));
        }

        protected function scalar($value) {
            if (!empty($this->options[self::OPT_SERIALIZER])) { return $value; }
            if (is_bool($value)) { return $value ? '1' : ''; }
            return is_scalar($value) || $value === null ? (string) $value : (is_array($value) ? 'Array' : 'Object');
        }

        protected function enqueue($method, array $args) {
            $this->queue[] = [$method, $args];
            return $this;
        }

        protected function fail($message) {
            $this->last_error = $message;
            return new \RuntimeException($message);
        }

        protected static function flat(array $keys) {
            $out = [];
            foreach ($keys as $k) {
                foreach ((array) $k as $one) { $out[] = (string) $one; }
            }
            return $out;
        }

        protected static function human($bytes) {
            $units = ['B', 'K', 'M', 'G'];
            $i = 0;
            $bytes = (float) $bytes;
            while ($bytes >= 1024 && $i < 3) { $bytes /= 1024; $i++; }
            return round($bytes, 2) . $units[$i];
        }

        // ------------------------------------------------------------ shared state file

        protected function is_shared($key) {
            return $this->shared_keys !== '' && preg_match($this->shared_keys, (string) $key) === 1;
        }

        /**
         * The state file: {"seq":n, "flush":n, "ops":[[seq,"del",key]|[seq,"delp",pattern]], "vals":{key:value}}.
         * Read at most once per request unless this process changed it.
         */
        protected function state() {
            if ($this->state !== null) { return $this->state; }
            $raw = is_readable($this->state_file) ? file_get_contents($this->state_file) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Runs inside the object cache before WordPress loads; a small local file.
            $data = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($data)) { $data = []; }
            return $this->state = $data + ['seq' => 0, 'flush' => 0, 'ops' => [], 'vals' => []];
        }

        /** Change the state file under an exclusive lock, then rename into place. */
        protected function change_state(callable $change) {
            $dir = dirname($this->state_file);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- See isConnected(): no WP_Filesystem inside a drop-in.
                throw $this->fail('APCu store: cannot create ' . $dir . ' for cross-process changes.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An exception message is never output; callers log it or show it escaped.
            }
            $lock = @fopen($this->state_file . '.lock', 'c'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A lock file beside the state file; WP_Filesystem is not loaded in a drop-in.
            if (!$lock || !flock($lock, LOCK_EX)) {
                throw $this->fail('APCu store: cannot lock ' . $this->state_file . '.lock.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An exception message is never output; callers log it or show it escaped.
            }
            try {
                $this->state = null;
                $state = $change($this->state());
                $tmp = $this->state_file . '.' . getmypid() . '.tmp';
                if (@file_put_contents($tmp, json_encode($state)) === false || !@rename($tmp, $this->state_file)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.rename_rename -- No WP_Filesystem inside a drop-in; write then rename so readers never see half a file.
                    @unlink($tmp); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up the temporary file.
                    throw $this->fail('APCu store: cannot write ' . $this->state_file . '; check that the web server and WP-CLI users can both write there.');
                }
                @chmod($this->state_file, 0664); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Group-writable so web and CLI users in one group can both update it.
                return $this->state = $state;
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
            }
        }

        /**
         * Queue a change for the web workers (relay processes only). Changes are buffered and
         * written in one go every 200 changes, every second, and when the process ends, so a
         * long WP-CLI import does not rewrite the file for every key.
         */
        protected function relay_op(array $op) {
            $this->stats['relayed']++;
            if ($op[0] === 'flush') {
                $this->pending = [['flush']];
            } else {
                $this->pending[implode("\0", $op)] = $op;
            }
            if ($this->pending_since === 0.0) {
                $this->pending_since = microtime(true);
                if (!$this->shutdown_hooked) {
                    $this->shutdown_hooked = true;
                    register_shutdown_function(function () {
                        try { $this->flush_relay(); } catch (\Throwable $e) { $this->last_error = $e->getMessage(); }
                    });
                }
            }
            // A flush is written at once, so a command that flushes learns straight away if it failed.
            if ($op[0] === 'flush' || count($this->pending) >= 200 || microtime(true) - $this->pending_since >= 1.0) {
                $this->flush_relay();
            }
        }

        /** Write buffered relay changes to the state file. */
        public function flush_relay() {
            if (!$this->pending) { return; }
            $ops = array_values($this->pending);
            $this->pending = [];
            $this->pending_since = 0.0;
            $this->change_state(function (array $s) use ($ops) {
                foreach ($ops as $op) {
                    $s['seq']++;
                    if ($op[0] === 'flush' || count($s['ops']) >= self::STATE_MAX_OPS) {
                        $s['flush'] = $s['seq'];
                        $s['ops'] = [];
                    } else {
                        $s['ops'][] = array_merge([$s['seq']], $op);
                    }
                }
                return $s;
            });
        }

        public function __destruct() {
            try { $this->flush_relay(); } catch (\Throwable $e) { $this->last_error = $e->getMessage(); }
        }

        /**
         * Web side: apply what relay processes queued since this pool last looked. One stat()
         * per request when nothing changed (APCu remembers the file's inode, size and mtime).
         */
        protected function apply_state() {
            clearstatcache(true, $this->state_file);
            $st = @stat($this->state_file);
            $sig = $st ? $st['ino'] . ':' . $st['size'] . ':' . $st['mtime'] : 'none';
            $seen_sig = apcu_fetch($this->prefix . '__sig', $ok);
            if ($ok && $seen_sig === $sig) {
                // Nothing new: the shared values come from APCu, not the file.
                $vals = apcu_fetch($this->prefix . '__vals', $have);
                if ($have && is_array($vals)) {
                    $this->state = ['seq' => 0, 'flush' => 0, 'ops' => [], 'vals' => $vals];
                    return;
                }
            }
            $s = $this->state();
            $seen = apcu_fetch($this->prefix . '__seen', $known);
            if (!$known) {
                // Empty APCu (restart, first use): nothing older than the file can be held.
                apcu_store($this->prefix . '__seen', (int) $s['seq']);
                apcu_store($this->prefix . '__vals', $s['vals']);
                apcu_store($this->prefix . '__sig', $sig);
                return;
            }
            if (!apcu_add($this->prefix . '__applying', 1, 5)) { return; }
            try {
                // A state file older than what this pool has seen was removed and started again
                // (plugin deactivated, folder cleared): nothing held here can be trusted.
                if ((int) $s['flush'] > (int) $seen || (int) $s['seq'] < (int) $seen) {
                    $this->delete_matching('/^' . preg_quote($this->prefix, '/') . '(?!__)/');
                    $this->stats['applied']++;
                } else {
                    foreach ($s['ops'] as $op) {
                        if ((int) $op[0] <= (int) $seen) { continue; }
                        if ($op[1] === 'del') { apcu_delete($this->prefix . $op[2]); }
                        if ($op[1] === 'delp') { foreach ($this->site_keys($op[2]) as $k) { apcu_delete($this->prefix . $k); } }
                        $this->stats['applied']++;
                    }
                }
                apcu_store($this->prefix . '__seen', (int) $s['seq']);
                apcu_store($this->prefix . '__vals', $s['vals']);
                apcu_store($this->prefix . '__sig', $sig);
            } finally {
                apcu_delete($this->prefix . '__applying');
            }
        }

        protected function shared_get($key) {
            $vals = $this->state()['vals'];
            return array_key_exists((string) $key, $vals) ? (string) $vals[(string) $key] : false;
        }

        protected function shared_set($key, $value, $nx) {
            // Republishing the same value (the page key inputs, on every page build) changes nothing.
            $vals = $this->state()['vals'];
            if ($value !== null && array_key_exists((string) $key, $vals)) {
                if ($nx) { return false; }
                if ((string) $vals[(string) $key] === (string) $value) { return true; }
            }
            $done = false;
            $this->change_state(function (array $s) use ($key, $value, $nx, &$done) {
                if ($nx && array_key_exists((string) $key, $s['vals'])) { return $s; }
                if ($value === null) { unset($s['vals'][(string) $key]); } else { $s['vals'][(string) $key] = (string) $value; }
                $done = true;
                return $s;
            });
            if (!$this->relay) { apcu_store($this->prefix . '__vals', $this->state['vals']); }
            return $done;
        }

        protected function shared_incr($key, $by) {
            $next = 0;
            $this->change_state(function (array $s) use ($key, $by, &$next) {
                $cur = $s['vals'][(string) $key] ?? '0';
                if (!preg_match('/^-?\d+$/', (string) $cur)) { throw $this->fail('ERR value is not an integer or out of range'); }
                $next = (int) $cur + $by;
                $s['vals'][(string) $key] = (string) $next;
                return $s;
            });
            if (!$this->relay) { apcu_store($this->prefix . '__vals', $this->state['vals']); }
            return $next;
        }
        // aceredis-apcu-store:end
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

    // Unsaved previews and editor renders must reach WordPress even when query parameters are ignored in cache keys.
    if (isset($_GET['preview']) || isset($_GET['customize_changeset_uuid']) || (isset($_GET['context']) && 'edit' === $_GET['context'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only classification before WordPress loads; only presence and a fixed literal are compared.
        $aceredis_bypass('preview');
        return;
    }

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
    $accepts_br = aceredis_encoding_quality($accept_encoding, 'br') > 0;
    $accepts_gzip = aceredis_encoding_quality($accept_encoding, 'gzip') > 0;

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

    // APCu as the back end: ACEREDIS_BACKEND, else the marker file the plugin keeps while APCu
    // is chosen on the settings screen (this file cannot read settings). Needs no phpredis.
    $apcu_backend = AceRedisApcuStore::backend() === 'apcu';
    if (!$apcu_backend && !class_exists('Redis')) {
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
    // Redis Cluster takes precedence over Sentinel (see the aceredis-cluster-connect block).
    // aceredis-apcu-connect:start
    // APCu takes precedence over Cluster, Sentinel and the single host. Chosen, never a fallback.
    $apcu_redis = null;
    if ($apcu_backend) {
        $apcu_redis = AceRedisApcuStore::for_install();
        if (!$apcu_redis->isConnected()) {
            $emit('MISS no-connection');
            $aceredis_bypass('redis_unavailable');
            return;
        }
    }
    // aceredis-apcu-connect:end

    if (!$apcu_redis && defined('ACEREDIS_SENTINELS') && defined('ACEREDIS_SENTINEL_SERVICE') && !(defined('ACEREDIS_PAGE_HOST') && ACEREDIS_PAGE_HOST !== '') && !(defined('ACEREDIS_CLUSTER_NODES') && AceRedisClusterAdapter::parse(ACEREDIS_CLUSTER_NODES))) {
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

    // aceredis-cluster-connect:start
    // Redis Cluster: seed nodes from ACEREDIS_CLUSTER_NODES (constants only, as above). They take
    // precedence over Sentinel and the single host, but not over ACEREDIS_PAGE_HOST. A cluster
    // with a primary that does not answer counts as down.
    $cluster_redis = null;
    $cluster_seeds = (!$apcu_redis && defined('ACEREDIS_CLUSTER_NODES') && !(defined('ACEREDIS_PAGE_HOST') && ACEREDIS_PAGE_HOST !== '')) ? AceRedisClusterAdapter::parse(ACEREDIS_CLUSTER_NODES) : [];
    if ($cluster_seeds) {
        try {
            $cluster_redis = AceRedisClusterAdapter::open($cluster_seeds, ['timeout' => $redis_timeout, 'read_timeout' => $redis_timeout, 'password' => (string) $redis_pass, 'username' => $redis_user, 'tls' => defined('ACEREDIS_USE_TLS') && ACEREDIS_USE_TLS]);
            if ($cluster_redis && !$cluster_redis->ping()) {
                $cluster_redis = null;
            }
        } catch (Throwable $e) {
            $cluster_redis = null;
        }
        if (!$cluster_redis) {
            $emit('MISS no-connection');
            $aceredis_bypass('redis_unavailable');
            return;
        }
    }
    // aceredis-cluster-connect:end

    try {
        $redis = $cluster_redis ? $cluster_redis : ($apcu_redis ? $apcu_redis : new Redis());
        // Mirror the object cache's connect order: unix socket first, then TCP. A TCP-only connect can land
        // on a different/empty endpoint than where the plugin writes (the object cache prefers the socket),
        // which is why every reconstructed key missed. ($redis_socket defaults to /var/run/redis/redis.sock.)
        $connected = (bool) ($cluster_redis || $apcu_redis);
        if (!$connected && $redis_socket !== '' && @is_readable($redis_socket)) {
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
        if ($redis_db > 0 && !$apcu_redis) {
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

        // Only Lens pages carry a media revision. An older in-flight writer can republish its
        // suffix after a batch edit; compare it with the independent current revision before use.
        if (strpos((string) $suffix, 'arcimg-') !== false
            && preg_match('/(?:^|:)arcimg-([0-9a-f]{32})-(0|[0-9a-f]{32})(?:$|:)/', $suffix, $image_revision)
            && (string) $redis->get('page_cache_meta:page_cache:arcimg-' . $image_revision[1] . ':' . $host . ':v1:gen') !== $image_revision[2]) {
            $emit('MISS image-revision');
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
                    $pipe = $redis->multi(class_exists('Redis', false) ? Redis::PIPELINE : AceRedisApcuStore::PIPELINE);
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
            header('Vary: Accept-Encoding', false);
            if ($encoding !== '' && !$not_modified) {
                header('Content-Encoding: ' . $encoding);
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
