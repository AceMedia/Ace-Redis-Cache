<?php
/**
 * Ace Redis Cache Drop-In (object-cache.php)
 *
 * Lean + safe: forwards to Redis via phpredis, excludes options,
 * and fully flushes our namespace on post save/status change.
 *
 * Signature: Ace Redis Cache Drop-In
 */

if (!defined('ABSPATH')) { exit; }

// Emergency off switch: define('ACEREDIS_DISABLED', true) in wp-config.php. Returning before
// anything is declared makes WordPress load its own in-memory object cache, as with no drop-in.
if (defined('ACEREDIS_DISABLED') && ACEREDIS_DISABLED) { return; }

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

if (!class_exists('AceRedisLocalTier', false)) {
    /**
     * Optional local memory tier in front of Redis: the same code as LocalTier in the plugin
     * (includes/class-local-tier.php), between the markers. Change every copy together.
     */
    class AceRedisLocalTier {
        // aceredis-local-tier:start
        const DEFAULT_TTL       = 5;
        const MAX_TTL           = 30;
        const DEFAULT_MAX_VALUE = 1048576;  // 1 MB per value (alloptions is often a few hundred KB).
        const DEFAULT_MAX_TOTAL = 8388608;  // 8 MB per site per lifetime window.
        const PREFIX            = 'aceredis_lt:';

        /** @var bool */
        protected $active = false;
        /** @var int */
        protected $ttl = self::DEFAULT_TTL;
        /** @var int */
        protected $max_value = self::DEFAULT_MAX_VALUE;
        /** @var int */
        protected $max_total = self::DEFAULT_MAX_TOTAL;
        /** @var string APCu prefix for this site (hash of the Redis namespace). */
        protected $scope = '';
        /** @var array<string,bool> group => true, every key in it. */
        protected $groups = [];
        /** @var array<string,bool> "group:key" => true. */
        protected $keys = [];
        /** @var int|null Host-wide epoch, read once per request. */
        protected $epoch = null;
        /** @var array<string,int> */
        protected $stats = [
            'hits'          => 0,
            'misses'        => 0,
            'stale'         => 0,
            'stores'        => 0,
            'forgets'       => 0,
            'clears'        => 0,
            'skipped_large' => 0,
            'skipped_full'  => 0,
        ];

        /**
         * True when APCu can be used in this process (extension loaded and enabled; in the
         * CLI that also needs apc.enable_cli, which apcu_enabled() reports).
         *
         * @return bool
         */
        public static function apcu_ready() {
            return function_exists('apcu_fetch') && function_exists('apcu_enabled') && apcu_enabled();
        }

        /**
         * Resolve settings. Constant ACEREDIS_LOCAL_TIER (bool) wins over the setting
         * local_tier_enabled; ACEREDIS_LOCAL_TIER_TTL wins over local_tier_ttl.
         *
         * @param array $settings Plugin settings row (may be empty).
         * @return array{enabled:bool,ttl:int}
         */
        public static function settings_from(array $settings) {
            $enabled = defined('ACEREDIS_LOCAL_TIER') ? (bool) constant('ACEREDIS_LOCAL_TIER') : !empty($settings['local_tier_enabled']);
            $ttl     = defined('ACEREDIS_LOCAL_TIER_TTL') ? constant('ACEREDIS_LOCAL_TIER_TTL') : ($settings['local_tier_ttl'] ?? self::DEFAULT_TTL);
            return ['enabled' => $enabled, 'ttl' => self::clamp_ttl($ttl)];
        }

        /**
         * @param mixed $ttl
         * @return int Whole seconds between 1 and MAX_TTL.
         */
        public static function clamp_ttl($ttl) {
            $ttl = is_numeric($ttl) ? (int) $ttl : self::DEFAULT_TTL;
            return max(1, min(self::MAX_TTL, $ttl));
        }

        /**
         * @param string $namespace The site's Redis namespace (without generation).
         * @param array  $config    enabled, ttl, groups, keys ("group:key"), max_value, max_total,
         *                          and the request flags cli, cron, runtime_only.
         */
        public function __construct($namespace, array $config = []) {
            $this->scope     = self::PREFIX . substr(md5((string) $namespace), 0, 12) . ':';
            $this->ttl       = self::clamp_ttl($config['ttl'] ?? self::DEFAULT_TTL);
            $this->max_value = max(1024, (int) ($config['max_value'] ?? self::DEFAULT_MAX_VALUE));
            $this->max_total = max($this->max_value, (int) ($config['max_total'] ?? self::DEFAULT_MAX_TOTAL));
            foreach ((array) ($config['groups'] ?? []) as $g) {
                if (is_string($g) && $g !== '') { $this->groups[$g] = true; }
            }
            foreach ((array) ($config['keys'] ?? ['options:alloptions']) as $gk) {
                if (is_string($gk) && strpos($gk, ':') !== false) { $this->keys[$gk] = true; }
            }
            // Never shared: per-request bookkeeping and anything the drop-in keeps out of Redis.
            unset($this->keys['options:notoptions']);
            $this->active = !empty($config['enabled'])
                && empty($config['cli'])
                && empty($config['cron'])
                && empty($config['runtime_only'])
                && self::apcu_ready();
        }

        /** Whether reads and stores are used in this request. */
        public function is_active() {
            return $this->active;
        }

        /**
         * @param string $group
         * @param string $key
         * @return bool
         */
        public function wants($group, $key) {
            return isset($this->groups[$group]) || isset($this->keys[$group . ':' . $key]);
        }

        /**
         * The raw payload for a Redis key, or null.
         *
         * @param string    $group
         * @param string    $key
         * @param string    $redis_key  Full Redis key (namespace, generation, scope, group, key).
         * @param int|false $generation The site's current generation (false when unknown).
         * @return string|null
         */
        public function fetch($group, $key, $redis_key, $generation) {
            if (!$this->active || $generation === false || !$this->wants($group, $key)) { return null; }
            // One string, "generation:epoch:expires|payload": APCu hands a string back with one
            // copy, where an array goes through its serialiser (measured slower for small values).
            $entry = apcu_fetch($this->scope . $redis_key, $ok);
            $bar = ($ok && is_string($entry)) ? strpos($entry, '|') : false;
            if ($bar === false || $bar > 64) {
                $this->stats['misses']++;
                return null;
            }
            $head = explode(':', substr($entry, 0, $bar));
            if (count($head) !== 3 || (int) $head[0] !== (int) $generation || (int) $head[1] !== $this->epoch() || microtime(true) >= (float) $head[2]) {
                $this->stats['stale']++;
                apcu_delete($this->scope . $redis_key);
                return null;
            }
            $payload = (string) substr($entry, $bar + 1);
            $this->stats['hits']++;
            return $payload;
        }

        /**
         * Keep the raw payload Redis just returned.
         *
         * @param string    $group
         * @param string    $key
         * @param string    $redis_key
         * @param int|false $generation
         * @param mixed     $payload String as read from Redis; anything else is ignored.
         * @return bool
         */
        public function store($group, $key, $redis_key, $generation, $payload) {
            if (!$this->active || $generation === false || !is_string($payload) || !$this->wants($group, $key)) { return false; }
            $len = strlen($payload);
            if ($len > $this->max_value) {
                $this->stats['skipped_large']++;
                return false;
            }
            // Bytes stored by this site in the current lifetime window, across workers. Entries
            // expire within the window, so this bounds what the tier can hold at any moment.
            $budget_key = $this->scope . 'bytes';
            apcu_add($budget_key, 0, $this->ttl);
            $used = apcu_inc($budget_key, $len);
            if ($used === false || $used > $this->max_total) {
                $this->stats['skipped_full']++;
                return false;
            }
            $entry = sprintf('%d:%d:%.3F|', (int) $generation, $this->epoch(), microtime(true) + $this->ttl) . $payload;
            if (apcu_store($this->scope . $redis_key, $entry, $this->ttl)) {
                $this->stats['stores']++;
                return true;
            }
            return false;
        }

        /**
         * Drop one key's copy. Call on every write or delete of an allow-listed key, in every
         * kind of request (including those where reads are off), whenever APCu is usable.
         *
         * @param string $group
         * @param string $key
         * @param string $redis_key
         * @return void
         */
        public function forget($group, $key, $redis_key) {
            if (!self::apcu_ready() || !$this->wants($group, $key)) { return; }
            apcu_delete($this->scope . $redis_key);
            $this->stats['forgets']++;
        }

        /**
         * Invalidate every copy for this site on this host at once (flush, group flush).
         *
         * @return void
         */
        public function clear() {
            if (!self::apcu_ready()) { return; }
            apcu_add($this->scope . 'epoch', 0);
            $next = apcu_inc($this->scope . 'epoch');
            $this->epoch = ($next === false) ? null : (int) $next;
            $this->stats['clears']++;
        }

        /** @return int */
        protected function epoch() {
            if ($this->epoch === null) {
                $val = apcu_fetch($this->scope . 'epoch', $ok);
                $this->epoch = $ok ? (int) $val : 0;
            }
            return $this->epoch;
        }

        /** @return array<string,int|bool> Counters for this request, plus active and ttl. */
        public function stats() {
            return $this->stats + ['active' => $this->active, 'ttl' => $this->ttl];
        }
        // aceredis-local-tier:end
    }
}

// aceredis-source-only:start
// Sites set these in wp-config.php under the names used before 0.10.0.
foreach (array('ACE_FORCE_TRANSIENT_FLUSH', 'ACE_OC_ADMIN_CACHE_SUSPENDED', 'ACE_OC_ADMIN_READ', 'ACE_OC_BYPASS', 'ACE_OC_FLUSHDB_ON_SAVE', 'ACE_OC_FLUSH_ON_POST_CHANGE', 'ACE_OC_MAX_TTL', 'ACE_OC_MEMBER_READ', 'ACE_OC_NO_PUBLIC_AJAX', 'ACE_OC_PROF', 'ACE_OC_RUNTIME_ONLY', 'ACE_OC_SHARED_TRANSIENTS', 'ACE_OC_SLOW_LOG', 'ACE_OC_SLOW_LOG_MS', 'ACE_OC_WC_READ', 'ACE_RC_BLOCK_CACHE', 'ACE_RC_EXIT_ON_HIT', 'ACE_RC_VARNISH', 'ACE_RC_VARNISH_HOST', 'ACE_REDIS_DB', 'ACE_REDIS_EARLY_REFRESH_ADDR', 'ACE_REDIS_EARLY_SERVE', 'ACE_REDIS_EARLY_STALE', 'ACE_REDIS_EARLY_STALE_BLOCKS', 'ACE_REDIS_HOST', 'ACE_REDIS_MAX_RETRIES', 'ACE_REDIS_OP_TIMEOUT', 'ACE_REDIS_PAGE_DB', 'ACE_REDIS_PAGE_HOST', 'ACE_REDIS_PAGE_PASSWORD', 'ACE_REDIS_PAGE_PORT', 'ACE_REDIS_PASSWORD', 'ACE_REDIS_PORT', 'ACE_REDIS_READ_TIMEOUT', 'ACE_REDIS_SOCKET', 'ACE_REDIS_TIMEOUT', 'ACE_REDIS_USE_TLS', 'ACE_REDIS_VERIFY_TLS') as $aceredis_old) {
    $aceredis_new = 'ACEREDIS_' . substr($aceredis_old, 0 === strpos($aceredis_old, 'ACE_REDIS_') ? 10 : (0 === strpos($aceredis_old, 'ACE_OC_') ? 4 : (0 === strpos($aceredis_old, 'ACE_RC_') ? 7 : 4)));
    if (defined($aceredis_old) && !defined($aceredis_new)) { define($aceredis_new, constant($aceredis_old)); }
}
unset($aceredis_old, $aceredis_new);
// aceredis-source-only:end

if (!function_exists('aceredis_oc_is_public_ajax')) {
    /**
     * True for anonymous, non-mutating requests to admin-ajax.php / admin-post.php — the two
     * wp-admin endpoints that serve PUBLIC (wp_ajax_nopriv / admin_post_nopriv) traffic.
     *
     * Such requests are cacheable exactly like an anonymous front-end GET, but their /wp-admin/
     * URL otherwise makes every layer of this drop-in treat them as editorial and skip Redis, so
     * any wp_cache write in a nopriv handler (e.g. Ace-Community-Events' event feed + venue/event
     * detail) silently never persisted. This ONE predicate is the authoritative classifier shared
     * by the top-of-file bypass and the constructor's request classification so they can't drift.
     * It uses only super-globals (available before WP boots).
     *
     * Escape hatch: define ACEREDIS_OC_NO_PUBLIC_AJAX truthy in wp-config to force the old behaviour.
     */
    function aceredis_oc_is_public_ajax() {
        if (defined('ACEREDIS_OC_NO_PUBLIC_AJAX') && ACEREDIS_OC_NO_PUBLIC_AJAX) { return false; }

        // phpcs:disable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared or pattern matched to classify the request, never stored or output; wp_unslash() and the sanitising functions are not loaded yet.
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if ($method !== 'GET' && $method !== 'HEAD') { return false; } // POST ajax = mutation

        $uri    = $_SERVER['REQUEST_URI'] ?? '';
        $script = $_SERVER['SCRIPT_NAME'] ?? '';
        // phpcs:enable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $is_ep  = (strpos($uri, 'admin-ajax.php') !== false || strpos($script, 'admin-ajax.php') !== false
                || strpos($uri, 'admin-post.php') !== false || strpos($script, 'admin-post.php') !== false);
        if (!$is_ep) { return false; }

        // Anonymous only: no WP auth cookie, no WooCommerce customer session (cart-bearing guests
        // render dynamic markup). Cookie-name prefixes are stable across WP/Woo versions.
        $dynamic_prefixes = [
            'wordpress_logged_in_', 'wordpress_sec_', 'wordpressuser_', 'wp-postpass_',
            'wp_woocommerce_session_', 'woocommerce_items_in_cart', 'woocommerce_cart_hash',
        ];
        foreach (array_keys($_COOKIE) as $ck) {
            foreach ($dynamic_prefixes as $p) {
                if (strpos((string) $ck, $p) === 0) { return false; }
            }
        }
        return true;
    }
}

if (!function_exists('aceredis_oc_is_member_front_ajax')) {
    /**
     * A signed-in visitor's front-end admin-ajax GET (map layers, live panels, polling).
     *
     * admin-ajax.php sits under /wp-admin/, so these were treated as editorial and ran with no
     * Redis at all: every option, post and term the guests already cached was re-read from the
     * database on every poll (1-3 s each on a busy production site). They are reads of shared data, so
     * they get member read mode like a signed-in page view: read Redis, never persist. A call
     * made from a wp-admin screen (Referer under /wp-admin/) keeps the strict behaviour.
     */
    function aceredis_oc_is_member_front_ajax() {
        if (defined('ACEREDIS_OC_MEMBER_READ') && !ACEREDIS_OC_MEMBER_READ) { return false; }
        // phpcs:disable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared or pattern matched to classify the request, never stored or output; wp_unslash() and the sanitising functions are not loaded yet.
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if ($method !== 'GET' && $method !== 'HEAD') { return false; }
        $uri    = $_SERVER['REQUEST_URI'] ?? '';
        $script = $_SERVER['SCRIPT_NAME'] ?? '';
        if (strpos($uri, 'admin-ajax.php') === false && strpos($script, 'admin-ajax.php') === false) { return false; }
        if (strpos((string) ($_SERVER['HTTP_REFERER'] ?? ''), '/wp-admin/') !== false) { return false; }
        // phpcs:enable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        foreach (array_keys($_COOKIE) as $ck) {
            if (strpos((string) $ck, 'wordpress_logged_in_') === 0) { return true; }
        }
        return false;
    }
}

// phpcs:disable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared or pattern matched to classify the request, never stored or output; wp_unslash() and the sanitising functions are not loaded yet.
$aceredis_uri    = $_SERVER['REQUEST_URI']  ?? '';
$aceredis_script = $_SERVER['SCRIPT_NAME']  ?? '';
$aceredis_php    = $_SERVER['PHP_SELF']     ?? '';
// phpcs:enable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

$aceredis_is_admin_req = (
    strpos($aceredis_uri, '/wp-admin/') !== false ||
    strpos($aceredis_script, '/wp-admin/') !== false ||
    strpos($aceredis_php, '/wp-admin/') !== false ||
    strpos($aceredis_uri, '/wp-login.php') !== false
);

// If you truly want to stop the entire request for admin pages (not recommended), uncomment:
// if ($aceredis_is_admin_req) { exit; }

// Safer: just force cache bypass for admin/login requests — EXCEPT anonymous public AJAX, which is
// real guest traffic served through admin-ajax.php and must stay cache-eligible (see helper above).
if ($aceredis_is_admin_req && !aceredis_oc_is_public_ajax() && !aceredis_oc_is_member_front_ajax() && !defined('ACEREDIS_OC_BYPASS')) {
    define('ACEREDIS_OC_BYPASS', true);
}
unset($aceredis_uri, $aceredis_script, $aceredis_php, $aceredis_is_admin_req);

if (!function_exists('aceredis_object_cache_is_woocommerce')) {
    function aceredis_object_cache_is_woocommerce() {
        if (defined('WC_ABSPATH')) {
            return true;
        }

        static $result = null;
        if ($result !== null) {
            return $result;
        }

        // The object-cache drop-in loads in wp-settings.php BEFORE WP_PLUGIN_DIR is
        // defined; referencing it directly is a fatal on PHP 8. Fall back to the
        // conventional plugin path derived from WP_CONTENT_DIR (or ABSPATH).
        if (defined('WP_PLUGIN_DIR')) {
            $plugin_dir = WP_PLUGIN_DIR;
        } elseif (defined('WP_CONTENT_DIR')) {
            $plugin_dir = WP_CONTENT_DIR . '/plugins';
        } else {
            $plugin_dir = ABSPATH . 'wp-content/plugins';
        }

        $result = file_exists($plugin_dir . '/woocommerce/woocommerce.php');

        return $result;
    }
}

if (!class_exists('WP_Object_Cache')) {
    class WP_Object_Cache {
        private const MAX_VALUE_BYTES_DEFAULT = 65536;
        private const MAX_VALUE_BYTES_WC = 32768;

        // Per-group ceilings that override the general guard. The general 64KB cap
        // exists to catch accidental bloat (full WP_Post dumps, runaway transients),
        // but some first-party groups legitimately store one large computed payload:
        // Ace-Community-Events caches its ENTIRE feed window (~1k events, several MB
        // serialised) under one versioned key so paged AJAX requests slice it instead
        // of re-running the query per page. Local Redis handles values this size in
        // single-digit ms; without the override the write is silently skipped and
        // every feed request repays the full multi-second compute.
        private const MAX_VALUE_BYTES_BY_GROUP = [
            'ace_events' => 8388608, // 8MB
            'ace_te'     => 1048576, // 1MB
            // 'alloptions' is the only options-group key that persists (see is_excluded_key)
            // and on any real site it is well over 64KB (one production site: 351 autoloaded rows,
            // ~150KB), so the general cap silently dropped it on every request and every
            // request re-read the whole options table from MySQL. Found 11 Sept 2026.
            'options'    => 1048576, // 1MB
        ];

        // On-wire format version. Every value we persist is wrapped as
        // ['__aceoc'=>WIRE_VERSION,'d'=>data] so reads can reject anything we did
        // not write (foreign serializer/compression, stale-format keys from a prior
        // deploy, corruption) as a cache MISS instead of returning a corrupt type.
        // The plugin's own settings row, which is never served from a signed-in read copy.
        private const SETTINGS_KEYS = [
            'aceredis_cache_settings' => true,
            // aceredis-source-only:start
            'ace_redis_cache_settings' => true,
            // aceredis-source-only:end
        ];
        private const WIRE_VERSION = 2;

        // Backstop TTL (seconds) for writes that pass no explicit expiry. WP's object
        // cache normally stores with no TTL, so keys live forever in Redis/ElastiCache
        // and accumulate across deploys (the stale-key build-up behind the foreign-format
        // corruption above). Invalidation is still event-driven (namespace flush on save);
        // this only bounds how long an untouched key can linger. Persistent-group values
        // are all DB-derived, so expiry just forces a cheap regeneration on the next miss.
        private const DEFAULT_TTL = 86400; // 1 day

        // How long the shared list of options that do not exist may live (load_notoptions()).
        // Short, because an option inserted with plain SQL, or by a PHP without phpredis, cannot
        // change its token. ACEREDIS_OC_NOTOPTIONS_TTL overrides; 0 keeps the list per request.
        private const NOTOPTIONS_TTL = 600;
        private const NOTOPTIONS_MAX = 2000;

        // Preloading (preload_take()). ACEREDIS_OC_PRELOAD=false turns it off.
        private const PRELOAD_MAX_KEYS = 1500;
        private const PRELOAD_BATCH = 200;
        private const PRELOAD_MAX_SCORE = 3;
        private const PRELOAD_MIN_SCORE = 2;
        // Transients hold locks and, like the two event groups, values of several MiB.
        private const PRELOAD_SKIP_GROUPS = ['transient', 'site-transient', 'ace_events', 'ace_te'];

        // Maximum TTL (seconds) for any object-cache write, explicit expiries included.
        // Plugins ask for week-long transients, so on the shared Redis instance keys averaged
        // six day TTLs and cold entries crowded out the working set. Every write path clamps
        // its expiry to min(requested or DEFAULT_TTL, max TTL). Configure per site with the
        // `object_cache_max_ttl` setting (0 turns the cap off) or ACEREDIS_OC_MAX_TTL in wp-config,
        // which wins over the setting. Exempt: the generation counter `<namespace>gen`, which
        // is written with no TTL on purpose (it must outlive every key it versions).
        private const MAX_TTL = 86400; // 1 day
        protected $max_ttl = null;              // resolved cap for this instance (0 = off)
        protected static $max_ttl_setting = null; // from aceredis_cache_settings, per process

        // Generation counter (#27). Every object-cache key carries the site's current
        // generation (`<namespace>v<gen>:...`), held in Redis at `<namespace>gen` and
        // memoised per process. flush() is then one INCR: keys of the old generation
        // become unreachable at once and expire by their TTL (every write carries one,
        // DEFAULT_TTL at most when the caller gave none). A purge UNLINKs stale generations
        // a couple of minutes after each flush (and daily as a backstop): left to the TTL, a
        // site that flushes a few times an hour keeps a day of dead generations in Redis,
        // which on one shared Redis instance was over 90% of its memory. If the generation key cannot be read, the drop-in uses the
        // legacy key format and the SCAN-and-UNLINK flush, as before.
        protected $use_generations = true;
        protected $generation = null;      // int once loaded, false when unavailable
        protected static $generation_memo = []; // namespace => int (per process)
        protected $stale_purge_wanted = false;  // this process bumped; schedule a purge at shutdown
        private const STALE_PURGE_DELAY = 120;  // seconds, so requests already running can finish
        private const FLUSH_BURST_LOG_AT = 50;  // flushes since the last purge before one log line names the caller
        protected $post_flush_at = 0;           // when this process last flushed for a post change
        protected $post_flush_pending = false;  // a post change inside the window still owes a flush
        private const POST_FLUSH_WINDOW = 60;   // seconds between post-change flushes per process

        private const BYPASS_GROUPS_DEFAULT = [
            'woocommerce_sessions',
            'wc_session_id',
            'woocommerce_notices',
            'counts',
            'plugins',
            'woocommerce_transients',
        ];

        private const PERSISTENT_GROUPS_DEFAULT = [
            'post_meta',
            'posts',
            'terms',
            'term_meta',
            'term-queries',
            'term_taxonomy',
            'product_type_relationships',
            'product_visibility_relationships',
            'product_shipping_class_relationships',
            'options',
            'woocommerce',
            'wc_cache',
            'transient',
            'site-transient',
            // First-party context caches. These MUST live in the default const, not the
            // aceredis_oc_persistent_groups filter: that filter is applied in __construct()
            // (wp_start_object_cache, before plugins load), so a plugin add_filter() is too late.
            'ace_te', // ace-teams-events per-post event context (build_post_event_context)
            'ace_events', // Ace-Community-Events feed + venue/event detail cache (versioned, self::cache_get)
        ];

        protected $redis;
        protected $global_groups = [
            'users','userlogins','useremail','usermeta','site-transient',
            'blog-details','blog-id-cache','rss','comment','counts'
        ];
        protected $non_persistent_groups = [];
        protected $blog_prefix = '';
        protected $namespace  = 'ace:';  // top-level namespace
        protected $runtime    = [];      // in-request store
        protected $bypass     = false;   // request-scoped fail-open
        protected $slow_threshold_ms = 50; // Reduced from 100ms to 50ms

        // Write-through groups even when bypassing (for guest freshness)
        protected $write_through_groups = [
            'post_meta','terms','term_relationships','term_taxonomy',
            'comments','comment_meta','version','term_meta','categories',
            'category','tags','post_tag','nav_menu_item','wpseo_meta'
        ];

        // Never persist these groups (avoid theme/plugin UI issues)
        protected $excluded_cache_groups = ['options'];

        protected $igbinary = false;
        protected $serializer_active = false;
        protected $connected = false;
        protected $connect_via = null;
        protected $connect_error = null;
        protected $suspend_persistent_writes = false;
        protected $request_context = [];
        protected $runtime_only_mode = false;
        protected $local_tier = null;   // AceRedisLocalTier, or null when not built (see the constructor).
        protected $backend_memo = null; // "redis" or "apcu", once known.
        protected $invalidate_connect_failed = false; // see invalidate_persistent()
        protected $outage_noted = false; // see note_missed_write()
        protected $wc_read_mode = false; // cart/checkout: read shared groups from Redis, never persist
        protected $member_read_mode = false; // signed-in front end: read shared groups from Redis, never persist
        protected $admin_read_mode = false;  // wp-admin screens: the same read-only mode, when the setting is on
        protected $plugin_settings_loaded = false;
        protected $plugin_settings_row = null;
        protected $notoptions_token = null;  // see load_notoptions(): string, null (none in Redis) or false (do not save)
        protected $notoptions_loaded = false;
        protected $notoptions_dirty = false;
        protected $preloaded = null;         // storage key => raw reply, null until the first read; see preload_take()
        protected $preload_names = [];       // the saved list this request started with: group => key => score
        protected $preload_used = [];        // group => key => true, shared entries this request read or filled
        protected $preload_learn = true;     // false once the request has touched another site
        protected $mget_refused = false;     // see read_batch()
        protected $redis_loaded = []; // group => key => md5 of what Redis handed us this request
        protected $signed_in = false;
        protected $max_value_bytes = self::MAX_VALUE_BYTES_DEFAULT;
        protected $bypass_groups = self::BYPASS_GROUPS_DEFAULT;
        protected $persistent_groups = self::PERSISTENT_GROUPS_DEFAULT;
        protected $stats = [
            'local_hits' => 0,
            'redis_hits' => 0,
            'redis_misses' => 0,
            'bypass_group_hits' => 0,
            'oversize_skips' => 0,
            'persist_writes' => 0,
            'persist_write_errors' => 0,
            'persist_deletes' => 0,
            'persist_delete_errors' => 0,
            'redis_errors' => 0,
            'bypass_short_circuit' => 0,
            'non_persistent_group_short_circuit' => 0,
        ];

        public function __construct() {
            // Emergency bypass
            $emergency_bypass = (defined('ACEREDIS_OC_BYPASS') && ACEREDIS_OC_BYPASS)
                || (isset($_GET['aceredis_oc_bypass']) && $_GET['aceredis_oc_bypass'] == '1'); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request classification: decides whether this request may use the cache and changes nothing; runs before nonces can be verified.
            if ($emergency_bypass) { $this->bypass = true; }

            // Auto-bypass for admin/editor/REST/logged-in - improved early detection
            $logged_in_cookie = defined('LOGGED_IN_COOKIE') ? LOGGED_IN_COOKIE : 'wordpress_logged_in_';
            $is_logged_in_cookie = false;
            foreach ($_COOKIE as $ck => $val) { if (strpos($ck, $logged_in_cookie) === 0) { $is_logged_in_cookie = true; break; } }
            
            // Early admin detection based on REQUEST_URI and script name
            // phpcs:disable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared or pattern matched to classify the request, never stored or output; wp_unslash() and the sanitising functions are not loaded yet.
            $request_uri = $_SERVER['REQUEST_URI'] ?? '';
            $script_name = $_SERVER['SCRIPT_NAME'] ?? '';
            $php_self = $_SERVER['PHP_SELF'] ?? '';
            // phpcs:enable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            
            $is_admin_by_url = (
                strpos($request_uri, '/wp-admin/') !== false ||
                strpos($script_name, '/wp-admin/') !== false ||
                strpos($php_self, '/wp-admin/') !== false ||
                strpos($request_uri, '/wp-login.php') !== false ||
                (isset($_SERVER['HTTP_REFERER']) && strpos($_SERVER['HTTP_REFERER'], '/wp-admin/') !== false) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared or pattern matched to classify the request, never stored or output; wp_unslash() and the sanitising functions are not loaded yet.
            );
            
            $is_ajax = (
                (defined('DOING_AJAX') && DOING_AJAX) ||
                strpos($request_uri, '/wp-admin/admin-ajax.php') !== false ||
                (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest')
            );
            $request_path = (string) parse_url($request_uri, PHP_URL_PATH); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Drop-in runs before wp_parse_url is available.
            $rest_route = isset($_GET['rest_route']) && is_string($_GET['rest_route']) ? urldecode($_GET['rest_route']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only pattern matched to classify the request and changes nothing; runs before nonces can be verified and before wp_unslash() is loaded.
            $has_wc_session_cookie = false;
            $wc_cookie_prefixes = ['woocommerce_cart_hash', 'woocommerce_items_in_cart', 'wp_woocommerce_session_'];
            foreach ($_COOKIE as $ck => $val) {
                foreach ($wc_cookie_prefixes as $prefix) {
                    if (strpos((string) $ck, $prefix) === 0 && (string) $val !== '') {
                        $has_wc_session_cookie = true;
                        break 2;
                    }
                }
            }

            $is_wc_cart_endpoint = ($request_path !== '' && preg_match('#(^|/)(basket|cart|checkout|my-account|register|lost-password|customer-logout|order-pay|order-received|view-order|edit-account|add-payment-method|payment-methods|set-default-payment-method|delete-payment-method)(/|$)#i', $request_path) === 1);
            $is_wc_store_api_request = (
                ($request_path !== '' && preg_match('#/(?:wp-json/)?wc/store/v1/(cart|checkout)(?:/|$)#i', $request_path) === 1) ||
                ($rest_route !== '' && preg_match('#^/wc/store/v1/(cart|checkout)(?:/|$)#i', $rest_route) === 1) ||
                preg_match('#[?&]rest_route=(?:%2F|/)?wc(?:%2F|/)store(?:%2F|/)v1(?:%2F|/)(cart|checkout)(?:%2F|/|[&\#]|$)#i', (string) $request_uri) === 1
            );
            // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only request classification: decides whether this request may use the cache and changes nothing; runs before nonces can be verified.
            $is_wc_cart_action = (
                isset($_GET['wc-ajax']) ||
                isset($_GET['add-to-cart']) ||
                isset($_GET['remove_item']) ||
                isset($_GET['undo_item']) ||
                (isset($_GET['action']) && is_string($_GET['action']) && in_array($_GET['action'], ['register', 'lostpassword', 'resetpass', 'logout'], true)) ||
                isset($_GET['password-reset']) ||
                isset($_GET['key']) ||
                preg_match('#[?&](wc-ajax|add-to-cart|remove_item|undo_item|password-reset|key)=#i', (string) $request_uri) === 1
            );
            // phpcs:enable WordPress.Security.NonceVerification.Recommended
            $is_wc_customer_session_request = ($has_wc_session_cookie || $is_wc_cart_endpoint || $is_wc_store_api_request || $is_wc_cart_action);
            $request_method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared or pattern matched to classify the request, never stored or output; wp_unslash() and the sanitising functions are not loaded yet.
            $is_cron = (defined('DOING_CRON') && DOING_CRON);
            $is_cli  = (defined('WP_CLI') && WP_CLI);
            $allow_methods = ['GET','HEAD'];
            
            // Traditional checks (may not work early, but keep as fallback)
            $is_admin_req    = function_exists('is_admin') && is_admin();
            $is_logged_in_fn = function_exists('is_user_logged_in') && is_user_logged_in();
            $is_rest         = defined('REST_REQUEST') && REST_REQUEST;
            
            // Bypass for WordPress update operations to prevent interference with plugin/theme updates.
            // WP-Cron is not one of them. It used to be, which made every cron run (wp-cron.php and
            // `wp cron event run`, both define DOING_CRON before WordPress loads) runtime-only: blind
            // to Redis, and each write it made deleted the key instead of storing it. Caches that cron
            // exists to build were thrown away as they were written and rebuilt by the next visitor.
            // Cron's own update checks only write site transients, which persist like anything else.
            $is_update_operation = (
                strpos($request_uri, 'wp-admin/update-core.php') !== false ||
                strpos($request_uri, 'wp-admin/update.php') !== false ||
                isset($_GET['action']) && in_array($_GET['action'], ['update-plugin', 'update-theme', 'upgrade-plugin', 'upgrade-theme']) || // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request classification: decides whether this request may use the cache and changes nothing; runs before nonces can be verified.
                (isset($_POST['action']) && is_string($_POST['action']) && strpos($_POST['action'], 'update') !== false) // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only pattern matched to classify the request and changes nothing; runs before nonces can be verified and before wp_unslash() is loaded.
            );
            
            $this->request_context = [
                'is_admin_url' => $is_admin_by_url,
                'is_admin'     => $is_admin_req,
                'is_ajax'      => $is_ajax,
                'is_cron'      => $is_cron,
                'is_cli'       => $is_cli,
                'is_rest'      => $is_rest,
                'is_wc_customer_session_request' => $is_wc_customer_session_request,
                'method'       => $request_method,
                'member_read'  => false, // set below once the bypass decision is known
            ];

            // Admin navigation previously exhausted Redis by caching whole WP_Post objects during read-only loads.
            // Suspend persistence for classic wp-admin GET/HEAD requests (except AJAX/cron) so Redis remains
            // an optimisation layer instead of a dependency on the editorial backend.
            $admin_read_suspension = (
                ($is_admin_by_url || $is_admin_req) &&
                !$is_ajax &&
                !$is_cron &&
                !$is_cli &&
                in_array($request_method, $allow_methods, true) &&
                !($is_rest && !in_array($request_method, $allow_methods, true))
            );
            if ($admin_read_suspension) {
                $this->suspend_persistent_writes = true;
                if (!defined('ACEREDIS_OC_ADMIN_CACHE_SUSPENDED')) {
                    define('ACEREDIS_OC_ADMIN_CACHE_SUSPENDED', true);
                }
            }

            $editor_bypass   = ($is_admin_by_url || $is_ajax || $is_admin_req || $is_logged_in_fn || $is_logged_in_cookie || $is_rest || $is_update_operation || $is_wc_customer_session_request);
            // Anonymous public AJAX (admin-ajax.php nopriv, GET, no auth/wc cookie) is guest traffic,
            // not editorial — keep it cache-eligible. Shared classifier so gate 1 (top-of-file),
            // this, and the init gate below never disagree. The filter still has final say.
            if (aceredis_oc_is_public_ajax()) { $editor_bypass = false; }
            $editor_bypass   = apply_filters('aceredis_object_cache_bypass', $editor_bypass, [
                'is_admin_url'  => $is_admin_by_url,
                'is_ajax'       => $is_ajax,
                'is_admin'      => $is_admin_req,
                'is_logged_in'  => $is_logged_in_fn || $is_logged_in_cookie,
                'is_rest'       => $is_rest,
                'is_wc_customer_session_request' => $is_wc_customer_session_request,
            ]);
            if ($editor_bypass || $this->suspend_persistent_writes) { $this->bypass = true; }

            // WC shared-read mode (opt-in via ACEREDIS_OC_WC_READ). Cart/checkout/Store-API requests are
            // session-bearing, so they bypass PERSISTENCE (bypass stays true — nothing cart-specific is
            // ever written to Redis, and sessions stay DB-backed via the woocommerce_sessions bypass
            // group). But without help they also skip Redis ENTIRELY and re-run ~150 queries per request
            // for shared data (products/options/terms/shipping/tax) that front-end traffic already
            // cached. Read-mode lets them CONNECT and READ those shared persistent groups from Redis
            // while still not persisting — collapsing the query storm to cache hits. Product/price
            // freshness equals the front end (same object-cache invalidation on save). Default OFF.
            // The plugin setting "Cart and checkout read the shared object cache" turns it on;
            // ACEREDIS_OC_WC_READ in wp-config overrides the setting either way.
            $wc_read_mode = $is_wc_customer_session_request
                && (defined('ACEREDIS_OC_WC_READ') ? (bool) ACEREDIS_OC_WC_READ : !empty(($this->plugin_settings() ?? [])['wc_object_cache_read']));
            $this->wc_read_mode = $wc_read_mode;

            if ($editor_bypass && !$wc_read_mode) {
                $this->runtime_only_mode = true;
                if (!defined('ACEREDIS_OC_RUNTIME_ONLY')) {
                    define('ACEREDIS_OC_RUNTIME_ONLY', true);
                }
            }

            // Member read mode (default on; define ACEREDIS_OC_MEMBER_READ false to turn it off). A
            // signed-in visitor reading the front end is runtime-only, and without help that means
            // no Redis at all: a page that costs a guest 20 queries costs a member 700, because
            // every post, term, option and transient the guests already cached is re-read from the
            // database. The data in the persistent groups is shared (posts, terms, options,
            // transients, first-party context caches) and identical for every visitor, so a member
            // page view may READ it. It still never persists: writes stay in this process and
            // invalidate as before, so nothing member-specific can ever reach the shared cache.
            // Admin, AJAX, REST, cron, update and cart requests keep the strict behaviour, except a
            // signed-in front-end admin-ajax GET (see aceredis_oc_is_member_front_ajax()).
            $is_member_front_ajax = aceredis_oc_is_member_front_ajax();
            $member_read_mode = $this->runtime_only_mode
                && ($is_logged_in_fn || $is_logged_in_cookie)
                && ($is_member_front_ajax || (!$is_admin_by_url && !$is_admin_req && !$is_ajax && !$is_rest))
                && !$is_cron
                && !$is_update_operation && !$is_wc_customer_session_request
                && in_array($request_method, $allow_methods, true)
                && (defined('ACEREDIS_OC_MEMBER_READ') ? (bool) ACEREDIS_OC_MEMBER_READ : !empty(($this->plugin_settings() ?? [])['member_object_cache_read'] ?? 1));

            // Admin read mode (plugin setting "wp-admin reads the shared object cache", off by
            // default; ACEREDIS_OC_ADMIN_READ overrides). A wp-admin screen otherwise runs with no Redis
            // at all and re-reads every option, term and meta row the front end already cached.
            // Same contract as member read: read shared persistent groups, never write, and a
            // write in this process still deletes the shared copy. Only plain screen loads (GET):
            // AJAX, REST, cron, updates, log-in and anything that posts stay strict.
            $admin_read_mode = !$member_read_mode && $this->runtime_only_mode
                && ($is_logged_in_fn || $is_logged_in_cookie)
                && ($is_admin_by_url || $is_admin_req)
                && strpos($request_uri, '/wp-login.php') === false
                && !$is_ajax && !$is_rest && !$is_cron && !$is_cli
                && !$is_update_operation && !$is_wc_customer_session_request
                && in_array($request_method, $allow_methods, true)
                && (defined('ACEREDIS_OC_ADMIN_READ') ? (bool) ACEREDIS_OC_ADMIN_READ : !empty(($this->plugin_settings() ?? [])['admin_object_cache_read']));
            $this->admin_read_mode = $admin_read_mode;
            $member_read_mode = $member_read_mode || $admin_read_mode;
            $this->member_read_mode = (bool) apply_filters('aceredis_oc_member_read_mode', $member_read_mode, $this->request_context);
            $this->request_context['member_read'] = $this->member_read_mode;
            $this->request_context['admin_read'] = $this->admin_read_mode && $this->member_read_mode;
            $this->signed_in = ($is_logged_in_fn || $is_logged_in_cookie);
            if (!$is_cli) { register_shutdown_function([$this, 'log_slow_request']); }

            // Anonymous public AJAX stays cache-eligible so init_redis() actually runs for it
            // (same shared classifier as the two bypass gates above).
            $is_admin_system_request = ($is_admin_by_url || $is_admin_req || $is_ajax || $is_rest) && !aceredis_oc_is_public_ajax() && !$wc_read_mode && !$this->member_read_mode;

            $blog_id           = function_exists('get_current_blog_id') ? get_current_blog_id() : 1;
            $this->blog_prefix = (is_multisite() ? $blog_id . ':' : '1:');

            // Per-site salt: multiple single-site installs can share one Redis DB,
            // so isolate this site's keys (and its `namespace.*` flush pattern) from
            // the others. Honour WP_CACHE_KEY_SALT, else derive from DB_NAME/prefix.
            if ($this->namespace === 'ace:') {
                $salt_src = (defined('WP_CACHE_KEY_SALT') ? WP_CACHE_KEY_SALT : '')
                    . '|' . (defined('DB_NAME') ? DB_NAME : '')
                    . '|' . (isset($GLOBALS['table_prefix']) ? $GLOBALS['table_prefix'] : '');
                if (trim($salt_src, '|') !== '') {
                    $this->namespace = 'ace:' . substr(md5($salt_src), 0, 10) . ':';
                }
                // A chosen key prefix replaces the derived part: the ACEREDIS_PREFIX constant, else
                // the plugin's key_prefix setting. Empty (the default) keeps the namespace above, so
                // nothing moves for a site that has not set one. The leading 'ace:' stays, so the
                // plugin's own scans for this cache's keys still match.
                if (defined('ACEREDIS_PREFIX')) {
                    $key_prefix = ACEREDIS_PREFIX;
                } else {
                    // Only once the database is there: an early look would be remembered as "no settings".
                    $prefix_settings = (isset($GLOBALS['wpdb']) && is_object($GLOBALS['wpdb'])) ? $this->plugin_settings() : null;
                    $key_prefix = is_array($prefix_settings) && isset($prefix_settings['key_prefix']) ? $prefix_settings['key_prefix'] : '';
                }
                $key_prefix = is_scalar($key_prefix) ? trim((string) preg_replace('/[^A-Za-z0-9_:-]+/', '', (string) $key_prefix), ':') : '';
                $key_prefix = trim(substr($key_prefix, 0, 32), ':');
                if ($key_prefix !== '') {
                    $this->namespace = 'ace:' . $key_prefix . ':';
                }
            }

            // Local memory tier (off by default): APCu in front of Redis for the autoloaded options
            // and any group named by the aceredis_local_tier_groups filter (only wp-config.php and
            // must-use plugins can add that filter this early). Never on the APCu back end, nor in
            // WP-CLI, cron or runtime-only requests.
            $tier_settings = (isset($GLOBALS['wpdb']) && is_object($GLOBALS['wpdb'])) ? $this->plugin_settings() : null;
            $tier = AceRedisLocalTier::settings_from(is_array($tier_settings) ? $tier_settings : []);
            $this->local_tier = new AceRedisLocalTier($this->namespace, [
                'enabled' => $tier['enabled'] && $this->backend() !== 'apcu',
                'ttl' => $tier['ttl'],
                'groups' => (array) apply_filters('aceredis_local_tier_groups', []),
                'cli' => $is_cli,
                'cron' => $is_cron,
                'runtime_only' => $this->runtime_only_mode,
            ]);

            if (function_exists('aceredis_object_cache_is_woocommerce') && aceredis_object_cache_is_woocommerce()) {
                $this->apply_woocommerce_profile();
            }

            // Only initialize Redis for cache-eligible requests.
            // Logged-in/admin/system/bypass requests should not pay Redis bootstrap cost.
            // WC read-mode connects despite bypass (to serve shared reads, no persistence).
            if ($this->store_extension() && !$is_admin_system_request && (!$this->bypass || $wc_read_mode || $this->member_read_mode)) {
                $this->init_redis();
            }

            // Big switches (theme/customizer/core updates)
            add_action('upgrader_process_complete', [$this, 'flush']);
            add_action('switch_theme',               [$this, 'flush']);
            add_action('customize_save_after',       [$this, 'flush']);

            // Post changes: flush on edits of public posts and on visibility flips (public <-> non-public)
            add_action('save_post',              [$this, 'maybe_flush_on_save'], 10, 3);
            add_action('transition_post_status', [$this, 'maybe_flush_on_visibility_change'], 10, 3);

            // Lazy clean-up of keys from superseded generations (#27).
            add_action('aceredis_purge_stale_generations', [$this, 'purge_stale_generations']);
            add_action('init', [$this, 'schedule_generation_purge']);
            add_action('init', [$this, 'queue_purge_if_due'], 20);
            add_action('added_option', [$this, 'forget_notoptions']);
            add_action('shutdown', [$this, 'save_notoptions'], 997);
            add_action('shutdown', [$this, 'save_preload_names'], 998);
            add_action('shutdown', [$this, 'flush_pending_post_changes'], 999);
            add_action('shutdown', [$this, 'schedule_stale_purge_soon'], 1000);
        }

        public function apply_woocommerce_profile() {
            $this->max_value_bytes = self::MAX_VALUE_BYTES_WC;
            $this->bypass_groups = apply_filters('aceredis_oc_bypass_groups', self::BYPASS_GROUPS_DEFAULT);
            $this->persistent_groups = apply_filters('aceredis_oc_persistent_groups', self::PERSISTENT_GROUPS_DEFAULT);
        }

        protected function is_bypass_group($group) {
            $g = $group ?: 'default';
            return in_array($g, (array) $this->bypass_groups, true);
        }

        protected function is_persistent_group($group) {
            $g = $group ?: 'default';
            return in_array($g, (array) $this->persistent_groups, true);
        }

        protected function exceeds_max_value_size($data, $group = null, $key = '') {
            if ($data === null) {
                return false;
            }

            if ($this->serializer_active) {
                // phpredis serializer runs inside extension; approximate by serialize size.
                $payload = @serialize($data);
            } else {
                $payload = is_scalar($data) ? (string) $data : @serialize($data);
            }

            if (!is_string($payload)) {
                return false;
            }

            // First-party large-payload groups get their own ceiling (see const docs).
            $limit = ($group !== null && isset(self::MAX_VALUE_BYTES_BY_GROUP[$group]))
                ? self::MAX_VALUE_BYTES_BY_GROUP[$group]
                : (int) $this->max_value_bytes;

            // Public map snapshots retain their existing transient keys so provider
            // invalidation keeps working. Do not raise limits for arbitrary WP objects.
            if ($group === 'transient' && preg_match('/^(?:ace_lm_(?:L_[a-z0-9_]+|(?:hot_)?[a-f0-9]{32})|tfn_ad_pool_(?:feed|sidebar))$/D', (string) $key)) {
                $limit = 2 * 1024 * 1024;
            }

            return strlen($payload) > $limit;
        }

        /**
         * One line per slow request (ACEREDIS_OC_SLOW_LOG_MS, default 1500; 0 turns it off) in
         * ace-requests.log beside the pool's PHP error log, or ACEREDIS_OC_SLOW_LOG. Tab-separated:
         * time, ms, method, member|guest, cache mode, queries, Redis hits/misses/member reads,
         * peak memory, status, path (query string dropped except an AJAX action). The FPM slow
         * log says where a request stalled; this says who paid and whether the cache helped.
         */
        public function log_slow_request() {
            $min = defined('ACEREDIS_OC_SLOW_LOG_MS') ? (int) ACEREDIS_OC_SLOW_LOG_MS : 1500;
            $ms  = (int) round((microtime(true) - (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) * 1000); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Set by PHP itself and cast to float.
            if ($min <= 0 || $ms < $min) { return; }
            $file = defined('ACEREDIS_OC_SLOW_LOG') ? (string) ACEREDIS_OC_SLOW_LOG : '';
            if ($file === '') {
                $err = (string) ini_get('error_log');
                if ($err === '' || !is_dir(dirname($err))) { return; }
                $file = dirname($err) . '/ace-requests.log';
            }
            $mode = $this->member_read_mode ? ($this->admin_read_mode ? 'admin-read' : 'member-read')
                : ($this->wc_read_mode ? 'wc-read'
                : ($this->runtime_only_mode || $this->bypass ? 'no-redis'
                : ($this->redis !== null && $this->connected ? 'redis' : 'no-conn')));
            $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Drop-in runs before wp_parse_url is available. Control characters are stripped on the next line.
            // Nothing from the request may add a line or a column to this tab-separated log.
            $path = (string) preg_replace('/[\x00-\x1F\x7F]/', '', $path);
            if (isset($_REQUEST['action']) && is_string($_REQUEST['action'])) { $path .= '?action=' . preg_replace('/[^A-Za-z0-9_.:\/\-]/', '', substr($_REQUEST['action'], 0, 60)); } // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Logged for diagnosis only, cut to 60 characters and limited to a fixed character set on this line; nothing is changed.
            global $wpdb;
            $line = sprintf("%s\t%d\t%s\t%s\t%s\tq=%d\thit=%d\tmiss=%d\tmr=%d\tmem=%dM\t%d\t%s\n",
                gmdate('Y-m-d\TH:i:s\Z'), $ms, preg_replace('/[^A-Z\-]/', '', strtoupper($_SERVER['REQUEST_METHOD'] ?? '-')), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Limited to capital letters on this line.
                $this->signed_in ? 'member' : 'guest', $mode,
                isset($wpdb->num_queries) ? (int) $wpdb->num_queries : -1,
                $this->stats['redis_hits'] ?? 0, $this->stats['redis_misses'] ?? 0, $this->stats['member_read_hits'] ?? 0,
                (int) round(memory_get_peak_usage(true) / 1048576), (int) http_response_code(), substr($path, 0, 200));
            @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
        }

        protected function stat_inc($key, $by = 1) {
            if (!isset($this->stats[$key])) {
                $this->stats[$key] = 0;
            }
            $this->stats[$key] += (int) $by;
        }

        public function get_runtime_stats() {
            return $this->local_tier ? $this->stats + ['local_tier' => $this->local_tier->stats()] : $this->stats;
        }

        public function reset_runtime_stats() {
            foreach ($this->stats as $k => $v) {
                $this->stats[$k] = 0;
            }
            return true;
        }

        /** Is this a publicly visible status? */
        protected function is_public_status($status) {
            return in_array($status, ['publish','future'], true);
        }

        /** Is this post type public (or publicly queryable)? */
        protected function is_public_type($post_type) {
            $pto = function_exists('get_post_type_object') ? get_post_type_object($post_type) : null;
            if (!$pto) { return false; }
            return !empty($pto->public) || !empty($pto->publicly_queryable);
        }

        /** Skip autosaves/revisions */
        protected function should_skip_post($post) {
            if (!$post) return true;
            if (function_exists('wp_is_post_autosave') && wp_is_post_autosave($post)) return true;
            if (function_exists('wp_is_post_revision') && wp_is_post_revision($post)) return true;
            return false;
        }

        /**
         * Object-cache invalidation for a public post change: that post's own keys and the
         * posts `last_changed` stamp, which every cached post query is keyed on. WordPress has
         * already run clean_post_cache() by now; repeating the deletes covers callers that
         * wrote the row directly and then fired save_post. Page and block caches are the
         * plugin's job (its own save_post handlers, per post path).
         *
         * This used to flush the whole object cache. Importers save posts in loops (one site's
         * feed ingest updates every story it touches), so that meant a dozen flushes a minute,
         * every transient and count cache thrown away each time, and a day of dead generations
         * filling the shared Redis. A site whose own caches really do depend on the flush can
         * have it back with ACEREDIS_OC_FLUSH_ON_POST_CHANGE or the `aceredis_oc_flush_on_post_change`
         * filter; it is then held to one flush a minute per process, with one more at shutdown
         * for anything that changed in between.
         */
        protected function flush_everything_for_post($post_id) {
            $post_id = (int) $post_id;
            if (!$this->flush_on_post_change($post_id)) {
                if ($post_id > 0) {
                    $this->delete($post_id, 'posts');
                    $this->delete($post_id, 'post_meta');
                }
                if (function_exists('wp_cache_set_posts_last_changed')) {
                    wp_cache_set_posts_last_changed();
                } else {
                    $this->set('last_changed', microtime(), 'posts');
                }
                return;
            }

            $this->reset_runtime();
            $now = time();
            if ($this->post_flush_at && $now - $this->post_flush_at < self::POST_FLUSH_WINDOW) {
                $this->post_flush_pending = true;
                return;
            }
            $this->post_flush_at = $now;
            $this->post_flush_pending = false;
            $this->flush(true);
        }

        /** Whether this site asked for the old whole-cache flush on post changes. */
        protected function flush_on_post_change($post_id) {
            if (defined('ACEREDIS_OC_FLUSH_ON_POST_CHANGE')) { return (bool) ACEREDIS_OC_FLUSH_ON_POST_CHANGE; }
            return function_exists('apply_filters') && (bool) apply_filters('aceredis_oc_flush_on_post_change', false, $post_id);
        }

        /** Shutdown: the one flush owed for post changes held back by the window above. */
        public function flush_pending_post_changes() {
            if (!$this->post_flush_pending) { return; }
            $this->post_flush_pending = false;
            $this->flush(true);
        }

        /**
         * Flush cache when posts are updated/saved, but ONLY for published posts.
         * This ensures:
         * - Editing/saving published posts → Cache flush happens
         * - Editing/saving drafts → No cache flush (performance optimization)
         */
        public function maybe_flush_on_save($post_id, $post, $update) {
            if (!$post || $this->should_skip_post($post)) return;
            if (!$this->is_public_type($post->post_type)) return;

            // Only flush for published/scheduled posts, not drafts
            if ($this->is_public_status($post->post_status)) {
                $this->flush_everything_for_post($post_id);
            }
        }

        /**
         * Flush when post visibility changes between public and non-public states.
         * This handles:
         * - Draft → Published (flush needed)
         * - Published → Draft/Trash (flush needed) 
         * - Draft → Draft (no flush, handled above)
         */
        public function maybe_flush_on_visibility_change($new_status, $old_status, $post) {
            if (!$post || $this->should_skip_post($post)) return;
            if (!$this->is_public_type($post->post_type)) return;

            $was_public = $this->is_public_status($old_status);
            $is_public  = $this->is_public_status($new_status);

            if ($was_public !== $is_public) {
                $this->flush_everything_for_post($post->ID);
            }
        }

        /**
         * If you have *specific* transient keys to purge, provide them via:
         *   add_filter('aceredis_known_query_transients', fn() => ['my_transient_key', ...]);
         * We use delete_transient()/delete_site_transient() (no DB scans).
         */
        protected function maybe_delete_known_transients() {
            $keys = (array) apply_filters('aceredis_known_query_transients', []);
            if (!$keys) { return; }
            foreach ($keys as $key) {
                if (function_exists('delete_transient')) { delete_transient($key); }
                if (function_exists('delete_site_transient')) { delete_site_transient($key); }
            }
        }

        /**
         * The plugin's settings row, read straight from the database (get_option() would recurse
         * into this cache), once per request. Null when it cannot be read.
         */
        protected function plugin_settings() {
            if ($this->plugin_settings_loaded) {
                return $this->plugin_settings_row;
            }
            $this->plugin_settings_loaded = true;
            // Get settings directly from database to avoid circular dependency with get_option().
            // During early bootstrap, table prefix info can be incomplete; skip DB lookup if table is ambiguous.
            $plugin_settings = null;
            if (isset($GLOBALS['wpdb']) && $GLOBALS['wpdb']) {
                global $wpdb;
                if ($wpdb && method_exists($wpdb, 'get_var')) {
                    $options_table = '';
                    if (!empty($wpdb->options) && is_string($wpdb->options) && $wpdb->options !== 'options') {
                        $options_table = $wpdb->options;
                    } elseif (!empty($wpdb->prefix) && is_string($wpdb->prefix)) {
                        $options_table = $wpdb->prefix . 'options';
                    }

                    $option_name = 'aceredis_cache_settings';
                    if ($options_table !== '') {
                        try {
                            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This is the object cache itself, so get_option() would recurse into it; the table name comes from $wpdb and the option name is a placeholder.
                            $option_value = $wpdb->get_var($wpdb->prepare(
                                "SELECT option_value FROM {$options_table} WHERE option_name = %s",
                                $option_name
                            ));
                            // aceredis-source-only:start
                            if (null === $option_value) {
                                $option_value = $wpdb->get_var($wpdb->prepare(
                                    "SELECT option_value FROM {$options_table} WHERE option_name = %s",
                                    'ace_redis_cache_settings'
                                ));
                            }
                            // aceredis-source-only:end
                            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
                            if ($option_value && is_string($option_value)) {
                                $plugin_settings = json_decode($option_value, true);
                                if (json_last_error() !== JSON_ERROR_NONE) {
                                    // Try unserialize for PHP serialized data
                                    $plugin_settings = @unserialize($option_value);
                                }
                            }
                        } catch (\Throwable $e) {
                            // Fallback to constants if database query fails
                            $plugin_settings = null;
                        }
                    }
                }
            }
            
            $this->plugin_settings_row = is_array($plugin_settings) ? $plugin_settings : null;
            return $this->plugin_settings_row;
        }

        /** "apcu" when APCu is the chosen back end (ACEREDIS_BACKEND, the setting, then the marker file). */
        protected function backend() {
            if ($this->backend_memo === null) {
                // Only once the database is there: an early look would be remembered as "no settings".
                $settings = (isset($GLOBALS['wpdb']) && is_object($GLOBALS['wpdb'])) ? $this->plugin_settings() : null;
                $this->backend_memo = AceRedisApcuStore::backend(is_array($settings) ? $settings : null);
            }
            return $this->backend_memo;
        }

        /** Whether the chosen store's PHP side is there: phpredis for Redis, nothing extra for APCu. */
        protected function store_extension() {
            return $this->backend() === 'apcu' || extension_loaded('redis');
        }

        /** Serialised value from the local tier, or null. */
        protected function local_tier_fetch($group, $key, $k) {
            if (!$this->local_tier || !$this->local_tier->is_active()) { return null; }
            $raw = $this->local_tier->fetch($group, $key, $k, $this->generation === null ? false : $this->generation);
            if ($raw === null) { return null; }
            $val = @unserialize($raw); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- The same value phpredis's PHP serializer would have unserialised from Redis; written by this drop-in only.
            return ($val === false && $raw !== 'b:0;') ? null : $val;
        }

        protected function local_tier_store($group, $key, $k, $val) {
            if ($this->local_tier && $this->local_tier->is_active() && $this->local_tier->wants($group, $key)) {
                $this->local_tier->store($group, $key, $k, $this->generation === null ? false : $this->generation, serialize($val)); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Kept in this server's APCu only, read back by local_tier_fetch().
            }
        }

        protected function local_tier_forget($group, $key, $k) {
            unset($this->preloaded[$k]); // Every write to a shared key comes through here.
            if ($this->local_tier) { $this->local_tier->forget($group ?: 'default', $key, $k); }
        }

        protected function init_redis() {
            global $aceredis_shared_connection;
            if ($aceredis_shared_connection instanceof \Redis || $aceredis_shared_connection instanceof AceRedisClusterAdapter || $aceredis_shared_connection instanceof AceRedisApcuStore) {
                $this->redis = $aceredis_shared_connection;
                $this->connected = true;
                $this->connect_via = 'shared';
                return;
            }

            $plugin_settings = $this->plugin_settings();

            // Use plugin settings if available, otherwise fall back to constants and defaults
            if (is_array($plugin_settings) && isset($plugin_settings['object_cache_max_ttl'])) {
                self::$max_ttl_setting = max(0, (int) $plugin_settings['object_cache_max_ttl']);
            }
            if (is_array($plugin_settings)) {
                $host = $plugin_settings['host'] ?? '127.0.0.1';
                $port = (int)($plugin_settings['port'] ?? 6379);
                $pass = $plugin_settings['password'] ?? '';
                $use_tls = !empty($plugin_settings['enable_tls']);
                $user = isset($plugin_settings['username']) && is_scalar($plugin_settings['username']) ? (string) $plugin_settings['username'] : '';
                $socket_setting = isset($plugin_settings['socket']) && is_scalar($plugin_settings['socket']) ? trim((string) $plugin_settings['socket']) : '';
                $db_setting = isset($plugin_settings['database']) ? (int) $plugin_settings['database'] : 0;
            } else {
                // Fallback to constants/defaults if plugin settings not available
                $host = defined('ACEREDIS_HOST') ? ACEREDIS_HOST : (defined('WP_REDIS_HOST') ? WP_REDIS_HOST : '127.0.0.1');
                $port = defined('ACEREDIS_PORT') ? (int)ACEREDIS_PORT : (defined('WP_REDIS_PORT') ? (int)WP_REDIS_PORT : 6379);
                $pass = defined('ACEREDIS_PASSWORD') ? ACEREDIS_PASSWORD : (defined('WP_REDIS_PASSWORD') ? WP_REDIS_PASSWORD : '');
                $use_tls = (defined('ACEREDIS_USE_TLS') && ACEREDIS_USE_TLS) || (defined('WP_REDIS_SCHEME') && WP_REDIS_SCHEME === 'tls') || (defined('WP_REDIS_USE_TLS') && WP_REDIS_USE_TLS);
                $user = '';
                $socket_setting = '';
                $db_setting = 0;
            }

            // Username, socket and database: the constant wins, then the plugin setting. With
            // neither, the socket keeps its long-standing default and is used only when readable.
            if (defined('ACEREDIS_USERNAME')) { $user = (string) ACEREDIS_USERNAME; }
            $socket = defined('ACEREDIS_SOCKET') ? ACEREDIS_SOCKET : ($socket_setting !== '' ? $socket_setting : '/var/run/redis/redis.sock');
            $timeout = 0.5; // Reduced from 1.0s to 0.5s for faster failover

            // aceredis-apcu-connect:start
            // APCu as the back end: chosen, never a fallback. It takes precedence over Cluster,
            // Sentinel and the single host. In WP-CLI and system cron the store is a relay: reads
            // miss and changes go to the state file for the web workers.
            if ($this->backend() === 'apcu') {
                $store = AceRedisApcuStore::for_install();
                if (!$store->isConnected()) {
                    $this->connect_error = 'APCu is not available in this PHP process';
                    $this->bypass = true;
                    $this->redis = null;
                    return;
                }
                $store->setOption(AceRedisApcuStore::OPT_SERIALIZER, 1);
                $this->serializer_active = true;
                $this->redis = $store;
                $this->connect_via = 'apcu';
                $this->connected = true;
                $aceredis_shared_connection = $this->redis;
                $this->recover_after_outage();
                return;
            }
            // aceredis-apcu-connect:end

            // aceredis-cluster-connect:start
            // Redis Cluster: seed nodes from the constant, then the plugin setting. They take
            // precedence over Sentinel and the single host. A cluster with a primary that does not
            // answer counts as down (Redis refuses every key once its node timeout passes).
            $cluster_seeds = AceRedisClusterAdapter::parse(defined('ACEREDIS_CLUSTER_NODES') ? ACEREDIS_CLUSTER_NODES : (is_array($plugin_settings) ? ($plugin_settings['cluster_nodes'] ?? '') : ''));
            if ($cluster_seeds) {
                $cluster = null;
                try {
                    $cluster = AceRedisClusterAdapter::open($cluster_seeds, ['timeout' => $timeout, 'read_timeout' => $timeout, 'password' => (string) $pass, 'username' => $user, 'tls' => $use_tls]);
                    if ($cluster && !$cluster->ping()) {
                        $this->connect_error = 'Redis Cluster: ' . $cluster->getLastError();
                        $cluster = null;
                    }
                } catch (\Throwable $t) {
                    $this->connect_error = 'Redis Cluster: ' . $t->getMessage();
                    $cluster = null;
                }
                if (!$cluster) {
                    // No cluster to use: carry on uncached, as with an unreachable server.
                    if ($this->connect_error === null || $this->connect_error === '') { $this->connect_error = 'Redis Cluster: ' . AceRedisClusterAdapter::$open_error; }
                    $this->bypass = true;
                    $this->redis = null;
                    return;
                }
                $cluster->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP);
                $this->serializer_active = true;
                try { $cluster->client('SETNAME', 'ace-object-cache'); } catch (\Throwable $t) {}
                $this->redis = $cluster;
                $this->connect_via = 'cluster';
                $this->connected = true;
                $aceredis_shared_connection = $this->redis;
                $this->recover_after_outage();
                return;
            }
            // aceredis-cluster-connect:end

            // Behind Sentinel the sentinels name the primary: the constants win, then the plugin
            // settings. No local socket is tried, since the primary may be on another machine.
            $sentinel_list = defined('ACEREDIS_SENTINELS') ? ACEREDIS_SENTINELS : (is_array($plugin_settings) ? ($plugin_settings['sentinel_hosts'] ?? '') : '');
            $sentinel_service = defined('ACEREDIS_SENTINEL_SERVICE') ? ACEREDIS_SENTINEL_SERVICE : (is_array($plugin_settings) ? ($plugin_settings['sentinel_service'] ?? '') : '');
            $sentinel_service = is_scalar($sentinel_service) ? (string) preg_replace('/[^A-Za-z0-9._-]+/', '', (string) $sentinel_service) : '';
            $sentinel_list = aceredis_sentinel_list($sentinel_list);
            if ($sentinel_list && $sentinel_service !== '') {
                $sentinel_primary = aceredis_sentinel_primary($sentinel_list, $sentinel_service, $timeout, defined('ACEREDIS_SENTINEL_PASSWORD') && is_scalar(ACEREDIS_SENTINEL_PASSWORD) ? (string) ACEREDIS_SENTINEL_PASSWORD : '');
                if (!$sentinel_primary) {
                    // No primary to connect to: carry on uncached, as with an unreachable server.
                    $this->connect_error = 'No sentinel named a primary for ' . $sentinel_service;
                    $this->bypass = true;
                    $this->redis = null;
                    return;
                }
                $host = $sentinel_primary[0];
                $port = (int) $sentinel_primary[1];
                $socket = '';
            }

            $attempted_socket = false;
            $use_tls_config = $use_tls;
            $persistent_id = 'ace-object-cache';

            try {
                $this->redis = new Redis();

                if (@is_readable($socket)) {
                    $attempted_socket = true;
                    @$this->redis->connect($socket, 0, $timeout);
                    if (method_exists($this->redis,'isConnected') && !$this->redis->isConnected()) { $this->redis->close(); }
                    else { $this->connect_via = 'socket'; }
                }

                if ($this->connect_via === null) {
                    $attempt_tls_first = $use_tls_config || (strpos($host, '.cache.amazonaws.com') !== false); // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Recognise the administrator-configured Redis endpoint for TLS; this does not select or contact a service.
                    $plain_host        = $host;
                    $tls_host          = (strpos($host, 'tls://') === 0) ? $host : ('tls://' . $host);
                    $connected         = false;

                    if ($attempt_tls_first) {
                        try {
                            $ctx = (defined('ACEREDIS_VERIFY_TLS') && ACEREDIS_VERIFY_TLS)
                                ? ['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]
                                : ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]];
                            @$this->redis->connect($tls_host, $port, $timeout, null, 0, 0, $ctx);
                            if (method_exists($this->redis,'isConnected') && $this->redis->isConnected()) { $this->connect_via = 'tls'; $connected = true; }
                        } catch (\Throwable $t) {}
                    }

                    if (!$connected) {
                        try {
                            @$this->redis->connect($plain_host, $port, $timeout);
                            if (method_exists($this->redis,'isConnected') && $this->redis->isConnected()) { $this->connect_via = 'tcp'; $connected = true; }
                        } catch (\Throwable $t) {}
                    }

                    if (!$connected && !$attempt_tls_first && $use_tls_config) {
                        try {
                            $ctx = (defined('ACEREDIS_VERIFY_TLS') && ACEREDIS_VERIFY_TLS)
                                ? ['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]
                                : ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]];
                            @$this->redis->connect($tls_host, $port, $timeout, null, 0, 0, $ctx);
                            if (method_exists($this->redis,'isConnected') && $this->redis->isConnected()) { $this->connect_via = 'tls'; }
                        } catch (\Throwable $t) {}
                    }
                }

                if ($this->connect_via === null) {
                    throw new \RuntimeException('Redis connection failed via ' . ($attempted_socket ? 'socket+tcp' : 'tcp'));
                }

                // Aggressive timeout settings for performance
                try { $this->redis->setOption(Redis::OPT_READ_TIMEOUT, 0.3); } catch (\Throwable $t) {}
                try { $this->redis->setOption(Redis::OPT_TIMEOUT, 0.3); } catch (\Throwable $t) {}

                // Pin to SERIALIZER_PHP unconditionally. Choosing igbinary-when-available split the
                // object cache by context: FPM (igbinary) vs any plain/8.2 WP-CLI entrypoint (PHP) wrote
                // formats the other couldn't read, so cross-context entries became foreign-format misses
                // → extra DB load. PHP serializer is available in every SAPI, so one format everywhere.
                // Cutover is safe without a perfectly-timed flush: existing igbinary entries simply read
                // as foreign-format misses and regenerate (a one-time ace:* flush off-peak just avoids the
                // gradual self-heal DB ramp). igbinary's compactness isn't worth the cross-context misses.
                $this->redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP);
                $this->serializer_active = true;

                // ACL username and password when a username is set, the password alone otherwise.
                if ($user !== '') { @ $this->redis->auth([$user, (string) $pass]); }
                elseif (!empty($pass)) { @ $this->redis->auth($pass); }
                try { $this->redis->client('SETNAME', 'ace-object-cache'); } catch (\Throwable $t) {}

                // Per-site logical DB. ACEREDIS_DB (wp-config constant) keeps this object-cache
                // connection, the page-cache connection, and advanced-cache in the SAME database for
                // this site. This IS the shared connection advanced-cache and the token-publish reuse,
                // so selecting here means the pre-boot early-serve reads hit the right DB too.
                $aceredis_db = defined('ACEREDIS_DB') ? (int) ACEREDIS_DB : max(0, min(255, $db_setting));
                if ($aceredis_db > 0) { try { $this->redis->select($aceredis_db); } catch (\Throwable $t) {} }

                $this->connected = true;
                $aceredis_shared_connection = $this->redis;
                $this->recover_after_outage();
            } catch (\Throwable $e) {
                $this->connect_error = $e->getMessage();
                $this->bypass = true; $this->redis = null;
            }
        }

        /** Marker files in wp-content: a delete or flush could not reach Redis (see note_missed_write()). */
        protected static function outage_flag($layer) {
            return (defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : ABSPATH . 'wp-content') . '/.aceredis-outage-' . $layer;
        }

        /**
         * A delete, flush or invalidation could not reach Redis, so the entry it was meant to
         * remove is still there and would be served again once Redis is back. Leave a marker
         * for each cache layer; the first request that reconnects flushes this site's keys once
         * (recover_after_outage() here, OutageMarker in the plugin for cached pages). A file,
         * not an option: the options table is itself read through this cache.
         */
        protected function note_missed_write() {
            if ($this->outage_noted) { return; }
            $this->outage_noted = true;
            foreach (['object', 'page'] as $layer) {
                $flag = self::outage_flag($layer);
                if (!@file_exists($flag)) { @touch($flag); } // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Runs before the filesystem API exists; an empty marker file.
            }
        }

        /**
         * First connection after a missed write: flush this site's object cache namespace once
         * (one INCR of its generation, never the whole server), then remove the marker. The
         * rename lets only one request do it; a failed flush puts the marker back.
         */
        protected function recover_after_outage() {
            $flag = self::outage_flag('object');
            if (!@file_exists($flag)) { return; }
            $claim = $flag . '.' . getmypid();
            if (!@rename($flag, $claim)) { return; } // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic claim of our own marker file.
            $ok = false;
            try {
                $ok = $this->bump_generation();
                if (!$ok) { $this->scan_and_unlink($this->namespace . '*'); $ok = true; }
            } catch (\Throwable $e) { $ok = false; }
            if ($ok) {
                @unlink($claim); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Our own marker file.
                $this->stat_inc('outage_recoveries');
            } else {
                @rename($claim, $flag); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Put our marker back for the next request.
            }
        }

        protected function is_global_group($group) {
            return in_array($group, $this->global_groups, true) || $group === 'site-transient';
        }

        protected function k($key, $group) {
            $g     = $group ?: 'default';
            $scope = $this->is_global_group($g) ? 'g:' : $this->blog_prefix;
            return $this->key_base() . $scope . $g . ':' . $key;
        }

        /** Namespace plus the current generation segment (legacy namespace when unavailable). */
        protected function key_base() {
            $gen = $this->current_generation();
            return $gen === false ? $this->namespace : $this->namespace . 'v' . $gen . ':';
        }

        protected function generation_key() {
            return $this->namespace . 'gen';
        }

        /**
         * The site's generation: one GET per process, memoised. Raw commands keep the
         * value a plain integer whatever serializer the connection uses. A missing key is seeded
         * with the current time (SET NX), so a counter lost to eviction never restarts at
         * a number an older generation already used. Returns false when it cannot be read.
         */
        protected function current_generation() {
            if ($this->generation !== null) { return $this->generation; }
            if (!$this->use_generations || !$this->redis) { return false; }
            if (isset(self::$generation_memo[$this->namespace])) {
                return $this->generation = self::$generation_memo[$this->namespace];
            }
            try {
                $raw = $this->redis->rawCommand('GET', $this->generation_key());
                if ($raw === false || $raw === null) {
                    $seed = time();
                    $this->redis->rawCommand('SET', $this->generation_key(), (string) $seed, 'NX');
                    $raw = $this->redis->rawCommand('GET', $this->generation_key());
                }
                if (!is_numeric($raw)) { return $this->generation = false; }
                $gen = (int) $raw;
            } catch (\Throwable $e) {
                return $this->generation = false;
            }
            self::$generation_memo[$this->namespace] = $gen;
            return $this->generation = $gen;
        }

        /** Move to a new generation with one INCR. Returns false if that was not possible. */
        protected function bump_generation() {
            if ($this->current_generation() === false) { return false; }
            // The options a site loads on every request are usually its biggest entries. Name them
            // under the generation being left, so they can go at once rather than wait for the purge.
            $leaving = [$this->k('alloptions', 'options'), $this->k('notoptions', 'options')];
            try {
                $gen = $this->redis->rawCommand('INCR', $this->generation_key());
            } catch (\Throwable $e) {
                $gen = false;
            }
            if (!is_int($gen) && !is_numeric($gen)) { return false; }
            $this->generation = (int) $gen;
            self::$generation_memo[$this->namespace] = (int) $gen;
            $this->stale_purge_wanted = true;
            try { $this->redis->rawCommand('UNLINK', ...$leaving); } catch (\Throwable $e) {}
            $this->note_purge_due();
            return true;
        }

        protected function purge_due_key() {
            return $this->namespace . 'purge_due';
        }

        /**
         * Count flushes since the last purge, in Redis rather than in this process. A flush from a
         * process that never reaches WordPress's shutdown (an early page-cache exit, say) cannot
         * queue its own purge; the next cron request sees the count and queues it instead. A
         * burst also leaves one log line naming what asked for the flush, so it can be found.
         */
        protected function note_purge_due() {
            try {
                $n = (int) $this->redis->rawCommand('INCR', $this->purge_due_key());
                if ($n === 1) { $this->redis->rawCommand('EXPIRE', $this->purge_due_key(), '172800'); }
            } catch (\Throwable $e) {
                return;
            }
            if ($n !== self::FLUSH_BURST_LOG_AT) { return; }
            $frames = [];
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 14) as $frame) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Logged once per burst so the source of repeated flushes can be found.
                $f = ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '');
                if (isset($frame['file'])) {
                    $f .= ' (' . basename(dirname($frame['file'])) . '/' . basename($frame['file']) . ':' . ($frame['line'] ?? 0) . ')';
                }
                $frames[] = $f;
            }
            $where = (defined('WP_CLI') && WP_CLI) ? 'wp-cli' : (string) ($_SERVER['REQUEST_METHOD'] ?? '') . ' ' . (string) ($_SERVER['REQUEST_URI'] ?? ''); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Written to the error log only, cut to 200 characters.
            error_log('Ace Redis Cache: ' . $n . ' object cache flushes since the last purge. Latest from ' . substr($where, 0, 200) . ' via ' . implode(' <= ', array_slice($frames, 1))); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- One line per burst of flushes, needed to find what causes it.
        }

        /** On cron requests, queue the purge if flushes are waiting for one (see note_purge_due). */
        public function queue_purge_if_due() {
            if (!(defined('DOING_CRON') && DOING_CRON) || !$this->use_generations || !function_exists('wp_schedule_single_event')) { return; }
            if (!$this->redis && (!method_exists($this, 'ensure_redis') || !$this->ensure_redis())) { return; }
            try {
                $due = $this->redis ? (int) $this->redis->rawCommand('GET', $this->purge_due_key()) : 0;
            } catch (\Throwable $e) {
                return;
            }
            if ($due < 1) { return; }
            // The daily purge does not count: it can be most of a day away.
            $next = wp_next_scheduled('aceredis_purge_stale_generations');
            if ($next === false || $next > time() + 600) {
                wp_schedule_single_event(time(), 'aceredis_purge_stale_generations');
            }
        }

        /**
         * Maintenance: UNLINK keys left behind by older generations (and legacy keys
         * without one). They would expire by TTL anyway; this just frees memory sooner.
         * Runs on the `aceredis_purge_stale_generations` cron (soon after a flush, and daily),
         * never on a request path.
         *
         * The generation is read fresh from Redis, not from this process's memo: a long cron
         * process that started before another process flushed would otherwise keep the old
         * generation and UNLINK the live one. A short lock keeps two purges from overlapping.
         */
        public function purge_stale_generations() {
            if (!$this->use_generations || !$this->redis) { return 0; }
            // WP-CLI or system cron on the APCu back end cannot see the web server's keys: its scan
            // stands for a pattern delete, which here would empty the live generation too.
            if ($this->redis instanceof AceRedisApcuStore && $this->redis->is_relay()) { return 0; }
            $lock = $this->namespace . 'purge_lock';
            try {
                if (!$this->redis->rawCommand('SET', $lock, '1', 'NX', 'EX', '300')) { return 0; }
                $raw = $this->redis->rawCommand('GET', $this->generation_key());
            } catch (\Throwable $e) {
                return 0;
            }
            if (!is_numeric($raw)) { return 0; }
            $gen = (int) $raw;
            $prefix_length = strlen($this->namespace);
            $it = null;
            $stale = [];
            $count = 0;
            try {
                do {
                    $keys = $this->redis->scan($it, $this->namespace . '*', 1000);
                    foreach ((array) $keys as $k) {
                        // A web request can flush and refill a newer generation during this scan.
                        // Only reclaim older object keys or the legacy blog/global object forms.
                        if (!is_string($k) || strpos($k, $this->namespace) !== 0) { continue; }
                        $suffix = substr($k, $prefix_length);
                        if (!preg_match('/^(?:v([0-9]+):)?(?:[0-9]+|g):[^:]+:/', $suffix, $match)
                            || (isset($match[1]) && $match[1] !== '' && (int) $match[1] >= $gen)) { continue; }
                        $stale[] = $k;
                        if (count($stale) >= self::UNLINK_BATCH) {
                            $this->unlink_batch($stale);
                            $count += count($stale);
                            $stale = [];
                        }
                    }
                } while ($it > 0);
                $this->unlink_batch($stale);
                $count += count($stale);
                // Only flushes up to this generation were covered; a flush during the scan keeps its count.
                $now = $this->redis->rawCommand('GET', $this->generation_key());
                if (is_numeric($now) && (int) $now === $gen) { $this->redis->rawCommand('DEL', $this->purge_due_key()); }
            } catch (\Throwable $e) {}
            try { $this->redis->rawCommand('DEL', $lock); } catch (\Throwable $e) {}
            return $count;
        }

        public function schedule_generation_purge() {
            if (function_exists('wp_next_scheduled') && !wp_next_scheduled('aceredis_purge_stale_generations')) {
                wp_schedule_event(time() + 3600, 'daily', 'aceredis_purge_stale_generations');
            }
        }

        /**
         * After a request that flushed, queue one purge a couple of minutes out. WP-Cron will
         * not add a second identical event within ten minutes of another, so a burst of
         * flushes across many requests still costs one purge per ten minutes at most.
         */
        public function schedule_stale_purge_soon() {
            if (!$this->stale_purge_wanted) { return; }
            $this->stale_purge_wanted = false;
            if (function_exists('wp_schedule_single_event')) {
                wp_schedule_single_event(time() + self::STALE_PURGE_DELAY, 'aceredis_purge_stale_generations');
            }
        }

        protected function prof_log($type, $key, $ms, $extra = '') {
            if (!defined('ACEREDIS_OC_PROF') || !ACEREDIS_OC_PROF) { return; }
            if ($ms < $this->slow_threshold_ms) { return; }
            error_log(sprintf('%s %s %.1fms%s', $type, $key, $ms, $extra)); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Opt-in profiler: only runs when ACEREDIS_OC_PROF is defined in wp-config.php.
        }

        protected function runtime_get($group, $key, &$found) {
            if (isset($this->runtime[$group]) && array_key_exists($key, $this->runtime[$group])) {
                $found = true; return $this->runtime[$group][$key];
            }
            $found = false; return false;
        }
        protected function runtime_set($group, $key, $val) {
            if (!isset($this->runtime[$group])) { $this->runtime[$group] = []; }
            $this->runtime[$group][$key] = $val;
        }

        /**
         * A write made in runtime-only mode (admin, AJAX, REST, signed-in, update operations) lands in this
         * process only, and the copy in Redis stays as it was until it expires. Once
         * alloptions persisted (0.7.17) that meant a system-cron run rescheduled every event
         * in the database while wp-cli and the front end kept reading a cron array in which
         * all 49 sat overdue for hours, and any option a cron job saved was stale on the site
         * for the rest of its TTL. So a runtime-only write deletes the persistent key (and
         * alloptions, which carries every autoloaded option) and lets the next normal-mode
         * request rebuild it from the database. One lazy connection per process, only when
         * something persistent is actually written.
         */
        /**
         * Transients are shared data with their own expiry, not per-request or per-user state, so
         * they are read from and written to Redis even when the rest of the request is held in
         * memory only (admin, logged-in, AJAX, REST, cron). With a persistent object cache
         * WordPress keeps transients nowhere else: before this, every transient set during an
         * admin request was forgotten when the request ended, so every admin page re-ran every
         * transient-cached remote call it touched. On one WooCommerce site that was Jetpack's brute-force and HTTPS
         * checks, a plugin SDK's five-day rollback lookup, the cookie banner's API calls and core's
         * own update checks, each a blocking HTTP request on every admin page, 3-10 s in all.
         * Excluded keys, oversize values and ACEREDIS_OC_SHARED_TRANSIENTS=false keep the old behaviour.
         */
        protected function is_shared_transient($group, $key) {
            if ($group !== 'transient' && $group !== 'site-transient') return false;
            if ($this->is_excluded_group($group)) return false;
            // Deliberately NOT gated on suspend_persistent_writes: that flag is set for every
            // wp-admin page load, which is exactly where the lost transients cost the most. It
            // exists so the editorial backend never depends on Redis, and this path does not
            // either: a 0.3 s connect timeout, one attempt per request, and a miss falls back to
            // whatever the caller does without a cache.
            if (!$this->store_extension()) return false;
            if (defined('ACEREDIS_OC_SHARED_TRANSIENTS') && !ACEREDIS_OC_SHARED_TRANSIENTS) return false;
            return !$this->is_excluded_key($group, $key);
        }

        protected function ensure_redis() {
            if ($this->redis !== null) return true;
            if ($this->invalidate_connect_failed) return false;
            try { $this->init_redis(); } catch (\Throwable $e) {}
            if ($this->redis === null) { $this->invalidate_connect_failed = true; return false; }
            return true;
        }

        protected function shared_transient_read($group, $key, &$found) {
            $found = false;
            try { $raw = $this->redis->get($this->k($key, $group)); } catch (\Throwable $e) { $this->stat_inc('redis_errors'); return false; }
            if ($raw === false || $raw === null) { $this->stat_inc('redis_misses'); return false; }
            $val = $this->decode_from_store($raw);
            if ($val === $this->decode_miss_token()) { $this->stat_inc('foreign_format_misses'); return false; }
            $this->runtime_set($group, $key, $val);
            $this->stat_inc('shared_transient_hits');
            $found = true;
            return $val;
        }

        protected function shared_transient_write($group, $key, $data, $expire, $only_if_absent = false) {
            $this->runtime_set($group, $key, $data);
            if ($this->exceeds_max_value_size($data, $group, $key)) {
                $this->invalidate_persistent($group, $key, $data, true);
                return true;
            }
            try {
                $k = $this->k($key, $group);
                $payload = $this->encode_for_store($data);
                $ttl = $this->effective_ttl($expire);
                $ok = $only_if_absent ? (bool) $this->redis->set($k, $payload, ['nx', 'ex' => $ttl]) : (bool) $this->redis->setex($k, $ttl, $payload);
                $this->local_tier_forget($group, $key, $k);
                if ($ok) $this->stat_inc('shared_transient_writes');
                return $only_if_absent ? $ok : true;
            } catch (\Throwable $e) {
                $this->stat_inc('persist_write_errors');
                return true;
            }
        }

        /** @var string|null Hash used for change detection: xxh128 where PHP has it (8.1+), else md5. */
        protected static $change_hash_algo = null;

        /**
         * Fingerprint a value to tell whether a write changes what Redis holds. Only ever compared
         * with another fingerprint from this process, so the algorithm can differ between hosts.
         */
        public static function change_hash($value) {
            if (self::$change_hash_algo === null) {
                self::$change_hash_algo = in_array('xxh128', hash_algos(), true) ? 'xxh128' : 'md5';
            }
            return hash(self::$change_hash_algo, serialize($value));
        }

        protected function invalidate_persistent($group, $key, $data = null, $is_write = false) {
            $group = $group ?: 'default';
            if (!$this->is_persistent_group($group) || $this->is_bypass_group($group) || $this->is_excluded_group($group)) return;
            // A cache fill that re-sets exactly what Redis handed this request is not a change:
            // deleting the key would only make the next guest rebuild it. Only a different value
            // (a real update) or a delete invalidates.
            if ($is_write && isset($this->redis_loaded[$group][$key]) && $this->redis_loaded[$group][$key] === self::change_hash($data)) {
                $this->stat_inc('runtime_only_fills_kept');
                return;
            }
            if (!$this->store_extension()) return;
            if ($this->invalidate_connect_failed) { $this->note_missed_write(); return; }
            if ($this->redis === null) {
                try { $this->init_redis(); } catch (\Throwable $e) {}
                if ($this->redis === null) { $this->invalidate_connect_failed = true; $this->note_missed_write(); return; }
            }
            try {
                $k = $this->k($key, $group);
                // A request that cannot read Redis (strict runtime-only) fills its cache from the
                // database with what is usually exactly the shared copy. Compare before deleting:
                // one GET instead of one DEL. An absent copy needs no DEL; a different, unreadable
                // or undecodable one is deleted as before, so a stale shared entry still heals.
                if ($is_write) {
                    try { $raw = $this->redis->get($k); } catch (\Throwable $e) { $raw = ''; } // unreadable: delete below
                    if ($raw === false || $raw === null) {
                        $this->local_tier_forget($group, $key, $k);
                        return;
                    }
                    $shared = $this->decode_from_store($raw);
                    if ($shared !== $this->decode_miss_token() && self::change_hash($shared) === self::change_hash($data)) {
                        $this->local_tier_forget($group, $key, $k);
                        $this->redis_loaded[$group][$key] = self::change_hash($data);
                        $this->stat_inc('runtime_only_fills_kept');
                        return;
                    }
                }
                $this->redis->del($k);
                $this->local_tier_forget($group, $key, $k);
                // alloptions carries every autoloaded option, so a change to one of those must drop
                // it too. WordPress rewrites alloptions itself on such an update (a set of the
                // 'alloptions' key, handled by the line above); this covers the option's own key
                // when it is one the loaded alloptions copy holds. A miss-then-fill of some other
                // option must not drop alloptions: that was hundreds of deletes per member page view.
                if ($group === 'options' && $key !== 'alloptions') {
                    $all = $this->runtime_get('options', 'alloptions', $all_found);
                    if (!$all_found || (is_array($all) && array_key_exists($key, $all))) {
                        $this->redis->del($this->k('alloptions', 'options'));
                        $this->local_tier_forget('options', 'alloptions', $this->k('alloptions', 'options'));
                    }
                }
                $this->stat_inc('runtime_only_invalidations');
            } catch (\Throwable $e) { $this->note_missed_write(); }
        }

        protected function use_runtime_only_mode() {
            return (bool) $this->runtime_only_mode;
        }

        /**
         * Member read mode: one Redis read of a shared, persistent, non-bypass group key for a
         * signed-in front-end request. Never writes. Remembers what came back so a later
         * cache fill of the identical value is not mistaken for a change (see invalidate_persistent).
         */
        protected function member_read($group, $key, &$found) {
            $found = false;
            if ($this->redis === null || !$this->connected) { return false; }
            if (!$this->is_persistent_group($group) || $this->is_bypass_group($group) || $this->is_excluded_group($group)) { return false; }
            if ($group === 'options' && isset(self::SETTINGS_KEYS[$key])) { return false; }
            try {
                $k = $this->k($key, $group);
                if (!$this->preload_take($group, $k, $raw)) { $raw = $this->redis->get($k); }
            } catch (\Throwable $e) {
                $this->stat_inc('redis_errors');
                return false;
            }
            if ($raw === false || $raw === null) { $this->stat_inc('redis_misses'); return false; }
            $val = $this->decode_from_store($raw);
            if ($val === $this->decode_miss_token()) { $this->stat_inc('foreign_format_misses'); return false; }
            if ($this->should_block_post_object_persistence($group, $val)) { return false; }
            $this->runtime_set($group, $key, $val);
            $this->redis_loaded[$group][$key] = self::change_hash($val);
            $this->stat_inc('member_read_hits');
            $found = true;
            return $val;
        }

        protected function should_write_through($group, $key = null) {
            if ($this->suspend_persistent_writes) return false;
            if (!$this->redis || !$this->connected) return false;
            $g = $group ?: 'default';
            $list = apply_filters('aceredis_object_cache_write_through_groups', $this->write_through_groups);
            return in_array($g, (array)$list, true);
        }

        protected function is_excluded_group($group) {
            return in_array($group ?: 'default', $this->non_persistent_groups, true);
        }

        protected function is_excluded_key($group, $key) {
            $g = $group ?: 'default';
            
            // For options group: be selective about what we cache
            if ($g === 'options') {
                // Always cache alloptions - critical for performance
                if ($key === 'alloptions') {
                    return false;
                }
                // Cache plugin settings when not bypassing
                if (isset(self::SETTINGS_KEYS[$key])) {
                    return $this->bypass; // Only exclude during bypass
                }
                // notoptions has its own shared copy, guarded by a token: see load_notoptions().
                if ($key === 'notoptions') {
                    return true;
                }
                // Every other option persists. Non-autoloaded options (600 of them on one
                // production site) were runtime-only "to prevent cache pollution", which meant
                // each one read on a page was a MySQL query on every uncached request. They are
                // plain DB rows like alloptions: update_option and delete_option keep the key
                // current, admin and cron writes invalidate it, and the backstop TTL bounds it.
                return false;
            }
            
            // Transients: persist by DEFAULT (denylist, not allowlist).
            //
            // The previous allowlist only kept feed/seo/term/paypal transients and dropped everything
            // else to runtime-only. That had two bad effects: (1) WP's 'doing_cron' lock was never
            // persisted, so wp-cron couldn't hold its mutex across runs (cron broke/stacked), and (2) the
            // vast majority of get_transient() calls became permanent misses that hammered the DB on every
            // page. Transients carry their own TTL, so persisting them is safe — exclude only specific
            // high-cardinality / per-request bloat.
            if ($g === 'transient') {
                // Infra locks/flags that MUST persist across requests (belt-and-braces; covered by the
                // default-persist below, but explicit so a future allowlist can't silently drop them).
                if ($key === 'doing_cron' || strpos($key, 'doing_cron') !== false) {
                    return false;
                }

                // Optional denylist of known per-request / high-cardinality bloat (extend after auditing).
                static $transient_excludes = array();
                foreach ($transient_excludes as $needle) {
                    if ($needle !== '' && strpos($key, $needle) !== false) {
                        return true; // runtime-only
                    }
                }

                return false; // persist
            }
            
            return false;
        }

        protected function should_block_post_object_persistence($group, $value) {
            if ($group !== 'posts') { return false; }
            if (!is_object($value)) { return false; }

            $looks_like_post = ($value instanceof \WP_Post) || (isset($value->ID) && isset($value->post_type));
            if (!$looks_like_post) { return false; }

            /**
             * Filter whether full WP_Post objects should be skipped when persisting to Redis.
             * Returning true avoids storing heavyweight objects and keeps Redis focused on frontend reuse.
             */
            $skip = apply_filters('aceredis_skip_post_object_cache', true, $value, $group);
            return (bool) $skip;
        }

        protected function can_persist_to_redis($group, $key = null, $allow_override = false) {
            if ($this->redis === null || !$this->connected) { return false; }
            if ($this->suspend_persistent_writes) { return false; }
            // WC read-mode is strictly read-only: a cart/checkout request may READ shared data from
            // Redis but must NEVER write (not even write-through groups), so no cart/order/session
            // state can ever leak into the shared cache. The cache is warmed only by front-end traffic.
            if ($this->wc_read_mode) { return false; }
            if ($this->is_bypass_group($group)) { return false; }
            if (!$this->is_persistent_group($group)) { return false; }
            if ($this->bypass && !$this->should_write_through($group, $key) && !$allow_override) {
                return false;
            }
            return true;
        }

        // ------- The list of options that do not exist -------

        private function is_notoptions($group, $key) {
            return $group === 'options' && $key === 'notoptions';
        }

        protected function notoptions_ttl() {
            return defined('ACEREDIS_OC_NOTOPTIONS_TTL') ? (int) ACEREDIS_OC_NOTOPTIONS_TTL : self::NOTOPTIONS_TTL;
        }

        /** Whether the list may live in the shared store at all. */
        protected function notoptions_shareable() {
            return $this->notoptions_ttl() > 0 && $this->is_persistent_group('options')
                && !$this->is_bypass_group('options') && !$this->is_excluded_group('options');
        }

        /**
         * WordPress's notoptions list: this request's copy, else the shared one.
         *
         * Sharing the bare list is unsafe. A request that read it, then saved it after another
         * process had added one of those options, would hide the new option from every visitor.
         * So the list carries the value `options:notoptions_token` had when its request first
         * looked, and adding any option changes that token (forget_notoptions()). A list whose
         * token is not the current one is ignored, however late it was written.
         */
        protected function load_notoptions(&$found) {
            $list = $this->runtime_get('options', 'notoptions', $found);
            if ($found || $this->notoptions_loaded) { return $list; }
            $may_read = $this->runtime_only_mode ? $this->member_read_mode : (!$this->bypass || $this->wc_read_mode);
            if (!$may_read || $this->redis === null || !$this->connected || !$this->notoptions_shareable()) { return false; }
            $this->notoptions_loaded = true;
            try {
                $raw = $this->redis->mget([$this->k('notoptions', 'options'), $this->k('notoptions_token', 'options')]);
                if (!is_array($raw)) { // A clustered endpoint refuses two keys in one command.
                    $raw = [$this->redis->get($this->k('notoptions', 'options')), $this->redis->get($this->k('notoptions_token', 'options'))];
                }
            } catch (\Throwable $e) {
                $this->stat_inc('redis_errors');
                $this->notoptions_token = false;
                return false;
            }
            $token = $this->decode_from_store($raw[1]);
            $this->notoptions_token = is_string($token) && $token !== '' ? $token : null;
            $saved = $this->decode_from_store($raw[0]);
            if ($this->notoptions_token === null || !is_array($saved) || ($saved['token'] ?? null) !== $this->notoptions_token || !is_array($saved['names'] ?? null)) {
                return false;
            }
            $list = array_fill_keys($saved['names'], true);
            $this->runtime_set('options', 'notoptions', $list);
            $found = true;
            return $list;
        }

        /** A name that leaves the list now exists, so the shared list goes; new names wait for shutdown. */
        protected function store_notoptions($list) {
            $before = $this->runtime_get('options', 'notoptions', $had);
            $this->runtime_set('options', 'notoptions', $list);
            if ($had && is_array($before) && (!is_array($list) || array_diff_key($before, $list))) {
                $this->forget_notoptions();
            } elseif (is_array($list) && $list && (!$had || !is_array($before) || count($list) !== count($before))) {
                $this->notoptions_dirty = true;
            }
            return true;
        }

        /**
         * An option was added (or someone cleared the list): change the token, from any kind of
         * request. This request stops sharing its own list, which may predate another process's add.
         */
        public function forget_notoptions() {
            $this->notoptions_token = false;
            $this->notoptions_loaded = true;
            if (!$this->notoptions_shareable() || !$this->store_extension()) { return; }
            if ($this->connect_error !== null || !$this->ensure_redis()) { $this->note_missed_write(); return; }
            try {
                $this->redis->setex($this->k('notoptions_token', 'options'), $this->effective_ttl(0), $this->encode_for_store($this->new_token()));
            } catch (\Throwable $e) { $this->note_missed_write(); }
        }

        private function new_token() {
            return bin2hex(random_bytes(8));
        }

        /** One write per request at most, however many unknown options it met. */
        public function save_notoptions() {
            if (!$this->notoptions_dirty || !$this->notoptions_loaded || $this->notoptions_token === false) { return; }
            $this->notoptions_dirty = false;
            if ($this->runtime_only_mode || !$this->notoptions_shareable() || !$this->can_persist_to_redis('options', 'notoptions')) { return; }
            $list = $this->runtime_get('options', 'notoptions', $found);
            if (!$found || !is_array($list) || count($list) > self::NOTOPTIONS_MAX) { return; }
            try {
                if ($this->notoptions_token === null) {
                    // No token when this request looked. If one exists now, an option was added since.
                    $token = $this->new_token();
                    if (!$this->redis->set($this->k('notoptions_token', 'options'), $this->encode_for_store($token), ['nx', 'ex' => $this->effective_ttl(0)])) { return; }
                    $this->notoptions_token = $token;
                }
                $this->redis->setex($this->k('notoptions', 'options'), $this->effective_ttl($this->notoptions_ttl()), $this->encode_for_store(['token' => $this->notoptions_token, 'names' => array_map('strval', array_keys($list))]));
            } catch (\Throwable $e) { $this->stat_inc('persist_write_errors'); }
        }

        // ------- Reading ahead -------

        /**
         * Several values in one round trip. Clustered endpoints behind a plain connection refuse
         * MGET across slots (false, no exception), so those get one pipelined GET per key.
         *
         * @return array|false Replies in key order.
         */
        protected function read_batch(array $keys) {
            if (!$this->mget_refused) {
                $values = $this->redis->mGet($keys);
                if (is_array($values) && count($values) === count($keys)) { return $values; }
            }
            $pipe = $this->redis->pipeline();
            try {
                foreach ($keys as $k) { $pipe->get($k); }
                $values = $pipe->exec();
            } catch (\Throwable $e) {
                try { $this->redis->discard(); } catch (\Throwable $e2) {}
                throw $e;
            }
            if (!is_array($values) || count($values) !== count($keys)) { return false; }
            $this->mget_refused = true; // Not a passing fault: GET works here and MGET does not.
            return $values;
        }

        protected function preload_group($group) {
            return !in_array($group, self::PRELOAD_SKIP_GROUPS, true) && $this->is_persistent_group($group)
                && !$this->is_bypass_group($group) && !$this->is_excluded_group($group);
        }

        /** Read or filled: a page built on an empty cache teaches the next one as well. */
        private function note_used($group, $key) {
            if ($this->preload_group($group)) { $this->preload_used[$group][$key] = true; }
        }

        /** Where this request's list of names lives, or null when it should not read ahead. */
        protected function preload_key() {
            $c = $this->request_context;
            if (!$c || !empty($c['is_cli']) || !empty($c['is_cron']) || !empty($c['is_ajax'])
                || !in_array($c['method'] ?? '', ['GET', 'HEAD'], true)
                || (defined('ACEREDIS_OC_PRELOAD') && !ACEREDIS_OC_PRELOAD)
                || !($this->redis instanceof \Redis)) { return null; }
            // One list for the front page and one per parent path, so /event/a and /event/b share
            // what they have in common and the number of lists does not grow with the content.
            // Outside the generation: it holds names only, which a flush does not make wrong.
            $path = trim((string) strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?'), '/'); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only hashed into a cache key, never stored or output.
            $section = $path === '' ? '/' : dirname('/' . $path) . '/*';
            return $this->namespace . 'preload:' . $this->blog_prefix . md5($section);
        }

        /**
         * A page reads a few hundred small entries one at a time, each a round trip. They are
         * mostly the same ones every time, so the first shared read fetches everything recent
         * requests for the same part of the site used. Replies wait here and pass through the same
         * checks as a normal read when asked for; a write drops its reply (local_tier_forget()).
         *
         * @return bool Whether $val was filled from the replies read ahead.
         */
        protected function preload_take($group, $k, &$val) {
            if (!$this->preload_group($group)) { return false; }
            if ($this->preloaded === null) {
                $this->preloaded = [];
                try { $this->preload(); } catch (\Throwable $e) { $this->preloaded = []; $this->stat_inc('redis_errors'); }
            }
            if (!array_key_exists($k, $this->preloaded)) { return false; }
            $val = $this->preloaded[$k];
            unset($this->preloaded[$k]);
            return true;
        }

        protected function preload() {
            $list_key = $this->preload_key();
            if ($list_key === null) { return; }
            $names = $this->decode_from_store($this->redis->get($list_key));
            if (!is_array($names)) { return; }
            $this->preload_names = $names;
            $keys = [];
            foreach ($names as $group => $scores) {
                if (!is_array($scores) || !$this->preload_group($group)) { continue; }
                foreach ($scores as $key => $score) {
                    if ($score >= self::PRELOAD_MIN_SCORE && !(isset($this->runtime[$group]) && array_key_exists($key, $this->runtime[$group]))) {
                        $keys[] = $this->k($key, $group);
                    }
                }
            }
            foreach (array_chunk($keys, self::PRELOAD_BATCH) as $chunk) {
                $values = $this->read_batch($chunk);
                if ($values === false) { return; }
                // An entry that has gone is left out: another request may fill it before it is needed.
                foreach ($values as $i => $value) {
                    if ($value !== false && $value !== null) { $this->preloaded[$chunk[$i]] = $value; }
                }
            }
            $this->stat_inc('preloaded', count($this->preloaded));
        }

        /**
         * Update the list from what this request used. Names gain a point when used and lose one
         * when not, so entries particular to one page drop out and the list settles; a settled
         * list is not written again. Only plain, successful guest pages teach it.
         */
        public function save_preload_names() {
            if (!$this->preload_used || !$this->preload_learn || $this->runtime_only_mode || !empty($_GET) || http_response_code() !== 200 // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only tests whether there is a query string.
                || !$this->can_persist_to_redis('options')) { return; }
            $list_key = $this->preload_key();
            if ($list_key === null) { return; }
            $first = !$this->preload_names;
            $ranked = [];
            foreach ($this->preload_used as $group => $keys) {
                foreach ($keys as $key => $_) {
                    $score = $this->preload_names[$group][$key] ?? ($first ? self::PRELOAD_MIN_SCORE - 1 : 0);
                    $ranked[min(self::PRELOAD_MAX_SCORE, $score + 1)][] = [$group, $key];
                }
            }
            foreach ($this->preload_names as $group => $scores) {
                foreach ((array) $scores as $key => $score) {
                    if ($score > 1 && !isset($this->preload_used[$group][$key])) { $ranked[$score - 1][] = [$group, $key]; }
                }
            }
            krsort($ranked);
            $names = [];
            $room = self::PRELOAD_MAX_KEYS;
            foreach ($ranked as $score => $entries) {
                foreach (array_slice($entries, 0, $room) as $entry) { $names[$entry[0]][$entry[1]] = $score; --$room; }
            }
            if ($names == $this->preload_names) { return; } // Order does not matter.
            try {
                $this->redis->setex($list_key, $this->effective_ttl(0), $this->encode_for_store($names));
            } catch (\Throwable $e) { $this->stat_inc('persist_write_errors'); }
        }

        // ------- Core cache API methods -------

        public function add($key, $data, $group = 'default', $expire = 0) {
            $group = $group ?: 'default';
            if ($this->is_notoptions($group, $key)) {
                $this->load_notoptions($exists);
                return $exists ? false : $this->store_notoptions($data);
            }

            if ($this->use_runtime_only_mode()) {
                if (isset($this->runtime[$group]) && array_key_exists($key, $this->runtime[$group])) {
                    return false;
                }
                if ($this->is_shared_transient($group, $key) && $this->ensure_redis()) {
                    return $this->shared_transient_write($group, $key, $data, $expire, true);
                }
                $this->runtime_set($group, $key, $data);
                $this->invalidate_persistent($group, $key, $data, true);
                return true;
            }

            // add() must preserve an existing runtime entry, including false or null.
            if ($this->is_excluded_group($group)) {
                if (isset($this->runtime[$group]) && array_key_exists($key, $this->runtime[$group])) return false;
                $this->runtime_set($group, $key, $data);
                return true;
            }

            if ($this->should_block_post_object_persistence($group, $data)) {
                if (!isset($this->runtime[$group][$key])) { $this->runtime_set($group, $key, $data); return true; }
                return false;
            }

            if ($this->exceeds_max_value_size($data, $group, $key)) {
                $this->stat_inc('oversize_skips');
                if (!isset($this->runtime[$group][$key])) { $this->runtime_set($group, $key, $data); return true; }
                return false;
            }

            if (!$this->can_persist_to_redis($group, $key)) {
                if (!isset($this->runtime[$group][$key])) { $this->runtime_set($group, $key, $data); return true; }
                return false;
            }
            // Already held by this request, so already there: WordPress re-adds every post of a
            // query it has just read. An add with an expiry may be a lock that has since run out,
            // which only Redis can tell.
            if ((int) $expire <= 0 && isset($this->runtime[$group]) && array_key_exists($key, $this->runtime[$group])) { return false; }
            $k = $this->k($key, $group);
            $payload = $this->encode_for_store($data);
            try {
                $ok = (bool)$this->redis->set($k, $payload, ['nx','ex'=>$this->effective_ttl($expire)]);
                $this->local_tier_forget($group, $key, $k);
                if ($ok) {
                    $this->runtime_set($group, $key, $data);
                    $this->note_used($group, $key);
                    $this->stat_inc('persist_writes');
                }
                return $ok;
            } catch (\Throwable $e) { $this->bypass = true; $this->runtime_set($group, $key, $data); $this->stat_inc('persist_write_errors'); return true; }
        }

        public function set($key, $data, $group = 'default', $expire = 0) {
            $group = $group ?: 'default';
            $start_time = microtime(true);

            if ($this->is_notoptions($group, $key)) { return $this->store_notoptions($data); }

            if ($this->use_runtime_only_mode()) {
                if ($this->is_shared_transient($group, $key) && $this->ensure_redis()) {
                    return $this->shared_transient_write($group, $key, $data, $expire);
                }
                $this->runtime_set($group, $key, $data);
                $this->invalidate_persistent($group, $key, $data, true);
                return true;
            }

            // Check both group and key-level exclusions
            if ($this->is_excluded_group($group) || $this->is_excluded_key($group, $key)) {
                $this->runtime_set($group, $key, $data);
                return true;
            }

            $this->runtime_set($group, $key, $data);
            if ($this->should_block_post_object_persistence($group, $data)) {
                return true;
            }

            $is_bypass_group = $this->is_bypass_group($group);
            $is_oversize = $this->exceeds_max_value_size($data, $group, $key);

            if ($is_bypass_group || $is_oversize) {
                if ($this->is_bypass_group($group)) {
                    $this->stat_inc('bypass_group_hits');
                }
                if ($is_oversize) {
                    $this->stat_inc('oversize_skips');
                }
                return true;
            }
            
            // Special handling for site-transients: allow them even during bypass (admin)
            // This ensures WordPress update transients work properly
            $allow_during_bypass = ($group === 'site-transient') && !$this->suspend_persistent_writes;
            
            if (!$this->can_persist_to_redis($group, $key, $allow_during_bypass)) { 
                return true; 
            }
            $k = $this->k($key, $group);
            $payload = $this->encode_for_store($data);
            try {
                $redis_start = microtime(true);
                $result = (bool)$this->redis->setex($k, $this->effective_ttl($expire), $payload);
                $this->local_tier_forget($group, $key, $k);
                $redis_time = (microtime(true) - $redis_start) * 1000;
                $total_time = (microtime(true) - $start_time) * 1000;
                if ($result) {
                    $this->note_used($group, $key);
                    $this->stat_inc('persist_writes');
                }
                
                $this->prof_log('REDIS_SET', $group . ':' . $key, $total_time, sprintf(' redis=%.1fms exp=%d', $redis_time, $expire));
                return $result;
            } catch (\Throwable $e) { 
                $this->bypass = true; 
                $this->stat_inc('persist_write_errors');
                $this->prof_log('REDIS_SET_ERROR', $group . ':' . $key, (microtime(true) - $start_time) * 1000, ' err=' . $e->getMessage());
                return true; 
            }
        }

        public function get($key, $group = 'default', $force = false, &$found = null) {
            return $this->read_key($key, $group, $force, $found);
        }

        /** Resolve local tiers and policies first. A bulk caller collects only outstanding Redis reads. */
        private function read_key($key, $group, $force, &$found, &$pending = null) {
            $group = $group ?: 'default';
            $start_time = microtime(true);

            if ($this->is_notoptions($group, $key)) {
                $list = $this->load_notoptions($found);
                if ($found) { $this->stat_inc('local_hits'); }
                return $list;
            }

            if ($this->use_runtime_only_mode()) {
                // $force means "skip the local copy and re-read the persistent layer". In runtime-only
                // mode there is no persistent layer, so the local copy is the only truth and must be
                // returned. Honouring $force here answered false to wp-cron's _get_cron_lock() (a forced
                // read of 'doing_cron' straight after set_transient()), so wp-cron.php concluded another
                // process held the lock and exited without running a single event. Cron runs were then
                // classified as update operations and landed in this mode, so every scheduled job on a
                // site with DISABLE_WP_CRON and a system cron stalled silently. (Cron now persists;
                // a cron run that is runtime-only for another reason still needs this.)
                $local = $this->runtime_get($group, $key, $local_found);
                if ($local_found) {
                    $found = true;
                    $this->stat_inc('local_hits');
                    return $local;
                }
                if ($this->is_shared_transient($group, $key) && $this->ensure_redis()) {
                    return $this->shared_transient_read($group, $key, $found);
                }
                // WordPress mints a fresh last_changed stamp on every miss and sets it, which
                // invalidated the shared stamp (and every salted query cache) on each strict
                // request. The stamp is tiny and never personal, so it may always be read.
                if ($this->member_read_mode || ($key === 'last_changed' && $this->ensure_redis() && $this->connected)) {
                    $val = $this->member_read($group, $key, $found);
                    if ($found) { return $val; }
                }
                $found = false;
                return false;
            }

            // W3TC-style notoptions shim for WP 6.4-6.7 compatibility
            static $wp_version;
            if (null === $wp_version) {
                global $wp_version;
                if (!$wp_version && defined('ABSPATH')) {
                    include_once ABSPATH . WPINC . '/version.php';
                }
            }
            
            // Apply notoptions short-circuit for affected WP versions (6.4.0–6.7.x)
            if (
                $wp_version &&
                version_compare($wp_version, '6.4', '>=') &&
                version_compare($wp_version, '6.8', '<') &&
                'options' === $group &&
                'notoptions' !== $key
            ) {
                // Mirror WP 6.8's early notoptions lookup to avoid repeated external cache checks
                $notoptions = $this->load_notoptions($noto_found);
                
                if (!$noto_found) {
                    $notoptions = [];
                    $this->runtime_set('options', 'notoptions', $notoptions);
                }
                
                if (!is_array($notoptions)) {
                    $notoptions = [];
                    $this->runtime_set('options', 'notoptions', $notoptions);
                }
                
                if (isset($notoptions[$key])) {
                    $found = false;
                    return false;
                }
            }

            // Excluded keys never touch Redis, but they must still answer from the in-request
            // store: returning a miss here meant every get_option() of a non-autoloaded option
            // hit MySQL again each time it was asked (one option 30 times in one request) and
            // WordPress's notoptions list never stuck, so 160 of a guest page's 260 queries
            // were the same handful of options over and over.
            if ($this->is_excluded_group($group) || $this->is_excluded_key($group, $key)) {
                $local = $this->runtime_get($group, $key, $local_found);
                if ($local_found) { $found = true; $this->stat_inc('local_hits'); return $local; }
                $found = false;
                return false;
            }

            if ($this->is_bypass_group($group)) {
                $this->stat_inc('bypass_group_hits');
                $local = $this->runtime_get($group, $key, $local_found);
                if ($local_found) {
                    $found = true;
                    $this->stat_inc('local_hits');
                    return $local;
                }
                $found = false;
                return false;
            }

            $local = $this->runtime_get($group, $key, $local_found);
            if ($local_found && !$force) { 
                $found = true; 
                $this->stat_inc('local_hits');
                $this->prof_log('RUNTIME_HIT', $group . ':' . $key, (microtime(true) - $start_time) * 1000);
                return $local; 
            }
            // wp-cron's lock is written by this process and read straight back with $force
            // (_get_cron_lock), and re-read after every hook. If the persistent layer cannot
            // answer (bypass, no connection, or a flush in between), the copy this process
            // wrote is still the truth; answering false tells wp-cron another process holds
            // the lock and it abandons the run.
            $cron_lock_fallback = ($local_found && $group === 'transient' && $key === 'doing_cron') ? $local : null;

            if (!$this->is_persistent_group($group)) {
                $this->stat_inc('non_persistent_group_short_circuit');
                $found = false;
                return false;
            }

            // Special handling for site-transients: allow them even during bypass (admin)
            $allow_during_bypass = ($group === 'site-transient') && !$this->suspend_persistent_writes;

            // WC read-mode: cart/checkout bypass PERSISTENCE but may still READ shared persistent
            // groups from Redis (products/options/terms/shipping). is_persistent_group() was already
            // asserted above, and session/cart groups are bypass groups (returned earlier), so this
            // only ever serves shared, front-end-cached data — never cart-specific state.
            $allow_read = $allow_during_bypass || $this->wc_read_mode;

            if (($this->bypass && !$allow_read) || $this->redis === null) {
                if ($cron_lock_fallback !== null) { $found = true; return $cron_lock_fallback; }
                $found = false;
                $this->stat_inc('bypass_short_circuit');
                $this->prof_log('BYPASS', $group . ':' . $key, (microtime(true) - $start_time) * 1000);
                return false;
            }
            if ($group === 'options' && isset(self::SETTINGS_KEYS[$key])) { $found = false; return false; }

            $k = $this->k($key, $group);
            try { 
                $redis_start = microtime(true);
                $val = $this->local_tier_fetch($group, $key, $k);
                $from_tier = ($val !== null);
                $ahead = !$from_tier && !$force && $this->preload_take($group, $k, $val);
                if (!$from_tier && !$ahead && $pending !== null) {
                    $pending[$key] = $k;
                    $found = false;
                    return false;
                }
                if (!$from_tier && !$ahead) { $val = $this->redis->get($k); }
                $redis_time = (microtime(true) - $redis_start) * 1000;

                return $this->finish_read($key, $group, $k, $val, $from_tier, $cron_lock_fallback, $start_time, $redis_time, $found);
            } catch (\Throwable $e) {
                $this->bypass = true;
                $found = false;
                $this->stat_inc('redis_errors');
                $this->prof_log('REDIS_ERROR', $group . ':' . $key, (microtime(true) - $start_time) * 1000, ' err=' . $e->getMessage());
                return false;
            }
        }

        /** Apply identical wire-format, visibility and local-tier rules to GET and MGET replies. */
        private function finish_read($key, $group, $k, $val, $from_tier, $cron_lock_fallback, $start_time, $redis_time, &$found) {
            if ($val === false || $val === null) {
                if ($cron_lock_fallback !== null) { $found = true; return $cron_lock_fallback; }
                $found = false;
                $this->stat_inc('redis_misses');
                $this->prof_log('REDIS_MISS', $group . ':' . $key, (microtime(true) - $start_time) * 1000, sprintf(' redis=%.1fms', $redis_time));
                return false;
            }

            $out = $this->decode_from_store($val);

            // Value was not written by this drop-in (foreign serializer/compression,
            // stale wire version, or corruption). Treat as a miss so WordPress
            // regenerates from the DB instead of receiving a corrupt type
            // (e.g. a string where a WP_Term/WP_Post object is expected).
            if ($out === $this->decode_miss_token()) {
                $found = false;
                $this->stat_inc('foreign_format_misses');
                $this->prof_log('FOREIGN_FORMAT_MISS', $group . ':' . $key, (microtime(true) - $start_time) * 1000, sprintf(' redis=%.1fms', $redis_time));
                return false;
            }

            if ($this->should_block_post_object_persistence($group, $out)) {
                $found = false;
                $this->prof_log('SKIP_POST_OBJECT', $group . ':' . $key, (microtime(true) - $start_time) * 1000);
                return false;
            }

            // Never serve non-published post objects to guests. Attachments are 'inherit' for life,
            // so refusing them only meant a query and a rewrite for every image on every page.
            if (!$this->bypass && is_object($out) && isset($out->post_status) && $out->post_status !== 'publish'
                && !($out->post_status === 'inherit' && ($out->post_type ?? '') === 'attachment')) {
                $found = false;
                $this->prof_log('UNPUBLISHED_POST', $group . ':' . $key, (microtime(true) - $start_time) * 1000);
                return false;
            }

            $this->runtime_set($group, $key, $out);
            if (!$from_tier) {
                $this->local_tier_store($group, $key, $k, $val);
                $this->note_used($group, $key);
            }
            $found = true;
            $this->stat_inc('redis_hits');
            $this->prof_log('REDIS_HIT', $group . ':' . $key, (microtime(true) - $start_time) * 1000, sprintf(' redis=%.1fms', $redis_time));
            return $out;
        }

        // Unique sentinel returned by decode_from_store() when a stored value is not
        // one we wrote (and therefore must be treated as a miss). Compared by identity.
        protected function decode_miss_token() {
            static $t = null;
            if ($t === null) { $t = new \stdClass(); }
            return $t;
        }

        // Wrap a value for storage so reads can positively identify our own format.
        protected function encode_for_store($data) {
            return ['__aceoc' => self::WIRE_VERSION, 'd' => $data];
        }

        // Normalise an expiry: callers passing 0 / no expiry get the bounded DEFAULT_TTL
        // backstop rather than an immortal key.
        /** The TTL cap in seconds, 0 when off: ACEREDIS_OC_MAX_TTL, then the setting, then MAX_TTL. */
        protected function max_ttl() {
            if ($this->max_ttl !== null) { return $this->max_ttl; }
            if (defined('ACEREDIS_OC_MAX_TTL')) {
                $cap = (int) ACEREDIS_OC_MAX_TTL;
            } elseif (self::$max_ttl_setting !== null) {
                $cap = self::$max_ttl_setting;
            } else {
                $cap = self::MAX_TTL;
            }
            return $this->max_ttl = max(0, $cap);
        }

        protected function effective_ttl($expire) {
            $expire = (int) $expire;
            $ttl = $expire > 0 ? $expire : self::DEFAULT_TTL;
            $cap = $this->max_ttl();
            return ($cap > 0 && $ttl > $cap) ? $cap : $ttl;
        }

        // Unwrap a stored value. Returns the original data for values we wrote,
        // or the miss sentinel for anything unrecognized (foreign format, stale
        // wire version, corruption) — phpredis hands back raw strings/false for
        // bytes it cannot unserialize, which we reject here rather than pass to WP.
        protected function decode_from_store($val) {
            if (is_array($val)
                && array_key_exists('__aceoc', $val)
                && $val['__aceoc'] === self::WIRE_VERSION
                && array_key_exists('d', $val)) {
                return $val['d'];
            }
            return $this->decode_miss_token();
        }

        protected function looks_serialized($value) {
            if ($value === 'b:0;' || $value === 'b:1;') { return true; }
            if (!is_string($value) || strlen($value) < 4) { return false; }
            switch ($value[0]) {
                case 's': case 'a': case 'O': case 'i': case 'b': case 'd': case 'N':
                    return (bool)preg_match('/^(?:s:\d+:"[^"\\\\]*";|a:\d+:\{|O:\d+:"[^"\\\\]+":\d+:\{|i:\d+;|b:[01];|d:\d+\\.?\\d*;|N;)/', $value);
                default: return false;
            }
        }
        protected function decode_value($val) {
            if (!is_string($val)) { return $val; }
            $attempts = 0;
            while ($attempts < 3 && is_string($val) && $this->looks_serialized($val)) {
                $un = @unserialize($val);
                if ($un === false && $val !== 'b:0;') { break; }
                $val = $un; $attempts++;
            }
            return $val;
        }

        public function delete($key, $group = 'default', $time = 0) {
            $group = $group ?: 'default';

            if ($this->is_excluded_group($group)) {
                $exists = isset($this->runtime[$group]) && array_key_exists($key, $this->runtime[$group]);
                unset($this->runtime[$group][$key]);
                return $exists;
            }

            if ($this->is_notoptions($group, $key)) {
                unset($this->runtime[$group][$key]);
                $this->forget_notoptions();
                return true;
            }

            if ($this->use_runtime_only_mode()) {
                unset($this->runtime[$group][$key]);
                $this->invalidate_persistent($group, $key);
                return true;
            }

            unset($this->runtime[$group][$key]);
            if ($this->is_bypass_group($group) || !$this->is_persistent_group($group)) {
                return true;
            }
            if (!$this->can_persist_to_redis($group, $key)) {
                if ($this->connect_error !== null) { $this->note_missed_write(); }
                return true;
            }
            $k = $this->k($key, $group);
            try {
                $deleted = (bool)$this->redis->del($k);
                $this->local_tier_forget($group, $key, $k);
                if ($deleted) {
                    $this->stat_inc('persist_deletes');
                }
                return $deleted;
            } catch (\Throwable $e) {
                $this->bypass = true;
                $this->stat_inc('persist_delete_errors');
                $this->note_missed_write();
                return true;
            }
        }

        /**
         * Flush only our namespace. The legacy ACEREDIS_OC_FLUSHDB_ON_SAVE constant is ignored.
         * 
         * @param bool $force Force flush even during bypass mode
         */
        /**
         * Empty the runtime store but keep wp-cron's lock: a flush fired by a hook mid-run
         * (Action Scheduler and friends do) must not make the run look like it lost its lock.
         */
        protected function reset_runtime() {
            $lock = $this->runtime['transient']['doing_cron'] ?? null;
            $this->runtime = [];
            $this->reset_read_ahead();
            if ($lock !== null) { $this->runtime['transient']['doing_cron'] = $lock; }
        }

        /** Forget what was read ahead and the notoptions token: the next reads go to Redis. */
        private function reset_read_ahead() {
            if ($this->preloaded !== null) { $this->preloaded = []; }
            $this->notoptions_token = null;
            $this->notoptions_loaded = false;
            $this->notoptions_dirty = false;
        }

        public function flush($force = false) {
            $this->reset_runtime();
            $respect_bypass = !$this->suspend_persistent_writes;
            if ($this->redis === null && $this->connect_error !== null) { $this->note_missed_write(); }
            if ((!$force && $this->bypass && $respect_bypass) || $this->redis === null) return true;

            if ($this->local_tier) { $this->local_tier->clear(); }
            // Generation flush (#27): one INCR; old keys expire by TTL or the daily purge.
            if ($this->bump_generation()) {
                return true;
            }

            // Fallback (generation unreadable): SCAN the namespace, UNLINK in pipelined batches.
            try {
                $this->scan_and_unlink($this->namespace . '*');
            } catch (\Throwable $e) { if (!$force) $this->bypass = true; $this->note_missed_write(); }
            return true;
        }

        /**
         * Flush this site's object cache from any kind of request. WP-CLI and wp-admin requests
         * do not connect to Redis on their own, so flush() does nothing there; this connects
         * first. One INCR of the site's generation, never another site's keys.
         *
         * @return bool False when Redis could not be reached.
         */
        public function flush_site() {
            $this->reset_runtime();
            if (!$this->store_extension()) { return false; }
            if (!$this->ensure_redis()) { $this->note_missed_write(); return false; }
            if ($this->local_tier) { $this->local_tier->clear(); }
            if ($this->bump_generation()) { return true; }
            try {
                $this->scan_and_unlink($this->namespace . '*');
                return true;
            } catch (\Throwable $e) {
                $this->note_missed_write();
                return false;
            }
        }

        /** @var bool|null Whether the server knows UNLINK (Redis 4+); probed once per process. */
        protected static $supports_unlink = null;

        /** Keys per pipelined UNLINK batch. */
        const UNLINK_BATCH = 500;

        protected function supports_unlink() {
            if (self::$supports_unlink === null) {
                try {
                    $reply = $this->redis->rawCommand('UNLINK', 'ace_rc:unlink_probe');
                    self::$supports_unlink = ($reply !== false && $reply !== null);
                } catch (\Throwable $e) {
                    self::$supports_unlink = false;
                }
            }
            return self::$supports_unlink;
        }

        /**
         * Delete keys as single-key UNLINKs (DEL before Redis 4) in one pipeline. Single-key
         * commands keep a cluster endpoint from rejecting the batch with CROSSSLOT.
         */
        protected function unlink_batch(array $keys) {
            if (!$keys) { return; }
            $cmd = $this->supports_unlink() ? 'unlink' : 'del';
            try {
                $pipe = $this->redis->pipeline();
                foreach ($keys as $k) { $pipe->$cmd($k); }
                $pipe->exec();
                return;
            } catch (\Throwable $e) {
                try { $this->redis->discard(); } catch (\Throwable $e2) {}
            }
            foreach ($keys as $k) { $this->redis->$cmd($k); }
        }

        /** SCAN a pattern and delete what it finds in batches of UNLINK_BATCH keys. */
        protected function scan_and_unlink($pattern) {
            $it = null;
            $buffer = [];
            do {
                $keys = $this->redis->scan($it, $pattern, 1000);
                if ($keys && is_array($keys)) {
                    foreach ($keys as $k) {
                        $buffer[$k] = true;
                        if (count($buffer) >= self::UNLINK_BATCH) {
                            $this->unlink_batch(array_keys($buffer));
                            $buffer = [];
                        }
                    }
                }
            } while ($it > 0);
            $this->unlink_batch(array_keys($buffer));
        }

        /**
         * Check if cache supports a particular feature
         * 
         * @param string $feature Feature name
         * @return bool
         */
        public function supports($feature) {
            return in_array($feature, ['flush_group', 'flush_runtime', 'get_multiple', 'set_multiple', 'delete_multiple'], true);
        }

        /**
         * Flush all cache items in runtime memory
         * 
         * @return bool
         */
        public function flush_runtime() {
            $this->reset_runtime();
            return true;
        }

        /**
         * Flush all cache items in a specific group
         * 
         * @param string $group Cache group
         * @return bool
         */
        public function flush_group($group) {
            $group = $group ?: 'default';
            
            // Clear from runtime (keeping wp-cron's lock, see reset_runtime)
            $lock = ($group === 'transient') ? ($this->runtime['transient']['doing_cron'] ?? null) : null;
            unset($this->runtime[$group]);
            $this->reset_read_ahead();
            if ($lock !== null) { $this->runtime['transient']['doing_cron'] = $lock; }
            if ($this->is_excluded_group($group)) return true;
            if ($this->local_tier && $this->local_tier->wants($group, '')) { $this->local_tier->clear(); }
            
            if ($this->redis === null && $this->connect_error !== null) { $this->note_missed_write(); }
            if (($this->bypass && !$this->suspend_persistent_writes) || $this->redis === null) return true;
            
            // Clear from Redis - scan for both global and blog-scoped keys
            $patterns = [];
            if ($this->is_global_group($group)) {
                $patterns[] = $this->key_base() . 'g:' . $group . ':*';
            } else {
                $patterns[] = $this->key_base() . $this->blog_prefix . $group . ':*';
            }
            
            try {
                foreach ($patterns as $pattern) {
                    $this->scan_and_unlink($pattern);
                }
            } catch (\Throwable $e) { $this->bypass = true; $this->note_missed_write(); }
            
            return true;
        }

        /**
         * Get multiple values from cache
         * 
         * @param array $keys Array of cache keys
         * @param string $group Cache group 
         * @param bool $force Force fresh lookup
         * @return array Array of values keyed by cache key
         */
        public function get_multiple($keys, $group = 'default', $force = false) {
            $group = $group ?: 'default';
            $keys = (array) $keys;
            $results = [];

            // Native phpredis (including Sentinel primaries) can read a batch in one trip.
            // Cluster keys can span slots, while APCu and runtime-only requests already read locally.
            // Some transient and event values can be several MiB each. Keep their scalar path,
            // including its special forced-read fallback for the cron lock.
            if (!($this->redis instanceof \Redis) || $this->use_runtime_only_mode() || count($keys) < 2
                || in_array($group, ['transient', 'ace_events', 'ace_te'], true)) {
                foreach ($keys as $key) {
                    $results[$key] = $this->get($key, $group, $force);
                }
                return $results;
            }

            // Bound temporary reply memory, especially for options which may each be up to 1 MiB.
            $batch_size = $group === 'options' ? 4 : 64;
            foreach (array_chunk($keys, $batch_size) as $chunk) {
                $pending = [];
                $was_bypassed = $this->bypass;
                foreach ($chunk as $key) {
                    $results[$key] = $this->read_key($key, $group, $force, $found, $pending);
                }
                if (!$pending) { continue; }

                $started = microtime(true);
                try {
                    // A preceding local-tier failure may have switched this request to bypass.
                    $values = $this->bypass === $was_bypassed ? $this->read_batch(array_values($pending)) : false;
                    if (!is_array($values) || count($values) !== count($pending)) {
                        throw new \UnexpectedValueException('Incomplete bulk cache response');
                    }
                } catch (\Throwable $error) {
                    // Some Redis ACLs permit GET but disable MGET. Keep the existing GET
                    // failure and bypass behaviour, and never trust a partially returned batch.
                    foreach ($pending as $key => $storage_key) {
                        $results[$key] = $this->get($key, $group, $force);
                    }
                    continue;
                }

                $redis_ms = (microtime(true) - $started) * 1000;
                $index = 0;
                foreach ($pending as $key => $storage_key) {
                    if ($this->bypass !== $was_bypassed) {
                        $results[$key] = $this->get($key, $group, $force);
                        continue;
                    }
                    try {
                        $results[$key] = $this->finish_read($key, $group, $storage_key, $values[$index], false, null, $started, $redis_ms, $found);
                    } catch (\Throwable $error) {
                        $this->bypass = true;
                        $this->stat_inc('redis_errors');
                        $results[$key] = false;
                    }
                    ++$index;
                }
                unset($values); // Release the old replies before fetching the next batch.
            }
            return $results;
        }

        /**
         * Set multiple values to cache
         * 
         * @param array $data Associative array of key => value pairs
         * @param string $group Cache group
         * @param int $expire Expiration time
         * @return array Array of success/failure results keyed by cache key
         */
        public function set_multiple($data, $group = 'default', $expire = 0) {
            $group = $group ?: 'default';
            $results = [];
            
            foreach ((array)$data as $key => $value) {
                $results[$key] = $this->set($key, $value, $group, $expire);
            }
            
            return $results;
        }

        /**
         * Delete multiple values from cache
         * 
         * @param array $keys Array of cache keys
         * @param string $group Cache group
         * @return array Array of success/failure results keyed by cache key
         */
        public function delete_multiple($keys, $group = 'default') {
            $group = $group ?: 'default';
            $results = [];
            
            foreach ((array)$keys as $key) {
                $results[$key] = $this->delete($key, $group);
            }
            
            return $results;
        }

        /**
         * Increment a numeric cache value
         * 
         * @param string $key Cache key
         * @param int $offset Amount to increment by
         * @param string $group Cache group
         * @return int|false New value on success, false on failure
         */
        public function incr($key, $offset = 1, $group = 'default') {
            $group = $group ?: 'default';
            
            if ($this->is_excluded_group($group)) {
                $current = $this->runtime_get($group, $key, $found);
                if (!$found) { return false; }
                $new_value = max(0, (is_numeric($current) ? $current : 0) + (int) $offset);
                $this->runtime_set($group, $key, $new_value);
                return $new_value;
            }

            if (!$this->can_persist_to_redis($group, $key)) {
                // Fallback to runtime increment
                $current = $this->runtime_get($group, $key, $found);
                if ($found && is_numeric($current)) {
                    $new_value = $current + $offset;
                    $this->runtime_set($group, $key, $new_value);
                    $this->invalidate_persistent($group, $key);
                    return $new_value;
                }
                return false;
            }
            
            $k = $this->k($key, $group);
            try {
                $result = $this->redis->incrBy($k, $offset);
                $this->local_tier_forget($group, $key, $k);
                // INCRBY/DECRBY create keys without a TTL; give them the backstop (#27).
                if ($result !== false) {
                    try {
                        $left = (int) $this->redis->ttl($k);
                        $cap = $this->effective_ttl(0);
                        if ($left < 0 || $left > $cap) { $this->redis->expire($k, $cap); }
                    } catch (\Throwable $e) {}
                }
                if ($result !== false) {
                    $this->runtime_set($group, $key, $result);
                }
                return $result;
            } catch (\Throwable $e) {
                $this->bypass = true;
                return false;
            }
        }

        /**
         * Decrement a numeric cache value
         * 
         * @param string $key Cache key
         * @param int $offset Amount to decrement by
         * @param string $group Cache group
         * @return int|false New value on success, false on failure
         */
        public function decr($key, $offset = 1, $group = 'default') {
            $group = $group ?: 'default';
            
            if ($this->is_excluded_group($group)) {
                $current = $this->runtime_get($group, $key, $found);
                if (!$found) { return false; }
                $new_value = max(0, (is_numeric($current) ? $current : 0) - (int) $offset);
                $this->runtime_set($group, $key, $new_value);
                return $new_value;
            }

            if (!$this->can_persist_to_redis($group, $key)) {
                // Fallback to runtime decrement
                $current = $this->runtime_get($group, $key, $found);
                if ($found && is_numeric($current)) {
                    $new_value = $current - $offset;
                    $this->runtime_set($group, $key, $new_value);
                    $this->invalidate_persistent($group, $key);
                    return $new_value;
                }
                return false;
            }
            
            $k = $this->k($key, $group);
            try {
                $result = $this->redis->decrBy($k, $offset);
                $this->local_tier_forget($group, $key, $k);
                // INCRBY/DECRBY create keys without a TTL; give them the backstop (#27).
                if ($result !== false) {
                    try {
                        $left = (int) $this->redis->ttl($k);
                        $cap = $this->effective_ttl(0);
                        if ($left < 0 || $left > $cap) { $this->redis->expire($k, $cap); }
                    } catch (\Throwable $e) {}
                }
                if ($result !== false) {
                    $this->runtime_set($group, $key, $result);
                }
                return $result;
            } catch (\Throwable $e) {
                $this->bypass = true;
                return false;
            }
        }

        public function add_global_groups($groups) {
            foreach ((array)$groups as $g) { if (!in_array($g, $this->global_groups, true)) { $this->global_groups[] = $g; } }
        }
        /**
         * Keep more groups in Redis. For site code that loads after the object cache starts
         * (a plugin or mu-plugin): the aceredis_oc_persistent_groups filter runs in the
         * constructor, before any plugin can add to it.
         *
         * @param string|string[] $groups
         */
        public function add_persistent_groups($groups) {
            foreach ((array) $groups as $g) {
                if (is_string($g) && $g !== '' && !in_array($g, (array) $this->persistent_groups, true)) { $this->persistent_groups[] = $g; }
            }
            return true;
        }

        /**
         * Groups whose writes still reach Redis on requests that otherwise bypass it (signed-in
         * and editing requests), so guests never read a copy an editor has since changed.
         *
         * @param string|string[] $groups
         */
        public function add_write_through_groups($groups) {
            foreach ((array) $groups as $g) {
                if (is_string($g) && $g !== '' && !in_array($g, $this->write_through_groups, true)) { $this->write_through_groups[] = $g; }
            }
            return true;
        }

        public function add_non_persistent_groups($groups) {
            foreach ((array)$groups as $g) { if (!in_array($g, $this->non_persistent_groups, true)) { $this->non_persistent_groups[] = $g; } }
        }
        public function switch_to_blog($blog_id) {
            $this->save_notoptions();
            $this->blog_prefix = (is_multisite()? $blog_id . ':' : '1:');
            $this->runtime = [];
            $this->reset_read_ahead();
            if ($this->preloaded !== null) { $this->preload_learn = false; } // The names would be mixed up between sites.
        }
        public function reset() {}
        public function close() { if ($this->redis) { try { $this->redis->close(); } catch (\Throwable $t) {} } }
        public function get_redis() { return $this->redis; }

        // Health helpers
        public function is_connected() { return (bool)$this->connected && ($this->redis instanceof \Redis || $this->redis instanceof AceRedisClusterAdapter || $this->redis instanceof AceRedisApcuStore); }
        public function is_active()    { return $this->is_connected() && !$this->bypass; }
        public function is_bypassed()  { return (bool)$this->bypass; }
        public function connection_details() {
            return [
                'connected' => $this->is_connected(),
                'active'    => $this->is_active(),
                'via'       => $this->connect_via,
                'bypassed'  => $this->is_bypassed(),
                'error'     => $this->connect_error,
                'stats'     => $this->get_runtime_stats(),
            ];
        }
    }
}

// Declared inside a block on purpose: functions at the top level of a file exist as soon as it
// is compiled, even when the file returns early. The off switch above must leave none of them
// behind, or WordPress would take this for a working object cache.
if (!function_exists('wp_cache_init')) {
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- These are the functions WordPress requires an object cache drop-in to define, under exactly these names.
function wp_cache_init() {
    global $wp_object_cache, $aceredis_shared_connection;
    $wp_object_cache = new WP_Object_Cache();
    $aceredis_shared_connection = method_exists($wp_object_cache, 'get_redis') ? $wp_object_cache->get_redis() : null;
}

function wp_cache_get($key, $group = '', $force = false, &$found = null) {
    global $wp_object_cache;
    
    // W3TC-style notoptions handling is built into the class get() method
    return $wp_object_cache->get($key, $group, $force, $found);
}

function wp_cache_set($key, $data, $group = '', $expire = 0) { global $wp_object_cache; return $wp_object_cache->set($key, $data, $group, $expire); }
function wp_cache_add($key, $data, $group = '', $expire = 0) { global $wp_object_cache; return $wp_object_cache->add($key, $data, $group, $expire); }
function wp_cache_delete($key, $group = '') { global $wp_object_cache; return $wp_object_cache->delete($key, $group); }
function wp_cache_flush() { global $wp_object_cache; return $wp_object_cache->flush(); }

// Batch operation functions
function wp_cache_get_multiple($keys, $group = 'default', $force = false) {
    global $wp_object_cache;
    return $wp_object_cache->get_multiple($keys, $group, $force);
}

function wp_cache_set_multiple($data, $group = 'default', $expire = 0) {
    global $wp_object_cache;
    return $wp_object_cache->set_multiple($data, $group, $expire);
}

function wp_cache_delete_multiple($keys, $group = 'default') {
    global $wp_object_cache;
    return $wp_object_cache->delete_multiple($keys, $group);
}

// Group and runtime flush functions
function wp_cache_supports($feature) {
    global $wp_object_cache;
    return $wp_object_cache->supports($feature);
}

function wp_cache_flush_group($group) {
    global $wp_object_cache;
    return $wp_object_cache->flush_group($group);
}

function wp_cache_flush_runtime() {
    global $wp_object_cache;
    return $wp_object_cache->flush_runtime();
}

// Standard WordPress cache functions
function wp_cache_incr($key, $offset = 1, $group = '') { global $wp_object_cache; return $wp_object_cache->incr($key, $offset, $group); }
function wp_cache_decr($key, $offset = 1, $group = '') { global $wp_object_cache; return $wp_object_cache->decr($key, $offset, $group); }
function wp_cache_add_global_groups($groups) { global $wp_object_cache; return $wp_object_cache->add_global_groups($groups); }
function wp_cache_add_non_persistent_groups($groups) { global $wp_object_cache; return $wp_object_cache->add_non_persistent_groups($groups); }
// Not part of WordPress's object cache API, so named for this plugin. Guard calls with
// function_exists(): they only exist while this drop-in is the object cache.
function aceredis_add_persistent_groups($groups) { global $wp_object_cache; return $wp_object_cache && method_exists($wp_object_cache, 'add_persistent_groups') ? $wp_object_cache->add_persistent_groups($groups) : false; }
function aceredis_add_write_through_groups($groups) { global $wp_object_cache; return $wp_object_cache && method_exists($wp_object_cache, 'add_write_through_groups') ? $wp_object_cache->add_write_through_groups($groups) : false; }
function wp_cache_switch_to_blog($blog_id) { global $wp_object_cache; return $wp_object_cache->switch_to_blog($blog_id); }
function wp_cache_close() { global $wp_object_cache; return $wp_object_cache && method_exists($wp_object_cache, 'close') ? $wp_object_cache->close() : false; }
function wp_cache_reset() { global $wp_object_cache; return $wp_object_cache && method_exists($wp_object_cache, 'reset') ? $wp_object_cache->reset() : false; }
// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound

function aceredis_oc_get_runtime_stats() {
    global $wp_object_cache;
    if ($wp_object_cache && method_exists($wp_object_cache, 'get_runtime_stats')) {
        return $wp_object_cache->get_runtime_stats();
    }

    return [];
}

function aceredis_oc_reset_runtime_stats() {
    global $wp_object_cache;
    if ($wp_object_cache && method_exists($wp_object_cache, 'reset_runtime_stats')) {
        return $wp_object_cache->reset_runtime_stats();
    }

    return false;
}
} // end if (!function_exists('wp_cache_init'))
