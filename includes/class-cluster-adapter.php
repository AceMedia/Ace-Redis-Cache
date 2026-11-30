<?php
/**
 * Redis Cluster: a wrapper around the cluster client that answers the calls the plugin and its
 * drop-ins make on an ordinary Redis client, with the same return shapes.
 *
 * The cluster client differs from the ordinary one in ways that would otherwise reach every
 * caller (observed with phpredis 6.3 on a three node cluster):
 *  - rawCommand() wants the routing key first, and the plain order returns false with no error;
 *  - there is no pipeline(), and a multi() across nodes is not a pipeline;
 *  - scan(), info(), dbSize(), flushDb(), config() each answer for one node at a time;
 *  - there is no select(): a cluster only has database 0.
 * This class hides all of that. Every command still names one key, so nothing crosses a slot.
 *
 * Settings: `cluster_nodes`, overridden by the constant ACEREDIS_CLUSTER_NODES; both hold seed
 * nodes as host:port, one per line or comma separated. When set, Cluster takes precedence over
 * Sentinel and the single host.
 *
 * The file loads without the phpredis extension and on PHP 7.4: \RedisCluster is only touched
 * inside open().
 *
 * The two drop-ins run before the plugin's classes can be loaded and carry the same class body,
 * between the aceredis-cluster markers, as the global class AceRedisClusterAdapter. A unit test
 * keeps the three copies in step: change all three together.
 *
 * @package AceMedia\RedisCache
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

if (!class_exists(__NAMESPACE__ . '\\ClusterAdapter', false)) {
    class ClusterAdapter {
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

        // Plugin only (the drop-ins have no WordPress to render or remember with).

        /** @return string The constant overriding cluster_nodes, or '' when none is defined. */
        public static function overridden_by($key) {
            $constant = self::CONSTANTS[$key] ?? '';
            return ($constant !== '' && defined($constant)) ? $constant : '';
        }

        /**
         * For diagnostics: each primary and whether it answers, and the keys held across them.
         *
         * @param array $settings Plugin settings.
         * @return array|null Null when Cluster is not configured. keys is null when unknown.
         */
        public static function status(
            #[\SensitiveParameter]
            array $settings
        ) {
            $seeds = self::seeds($settings);
            if (!$seeds) {
                return null;
            }
            $out = ['seeds' => $seeds, 'primaries' => [], 'down' => [], 'keys' => null, 'error' => ''];
            $timeout = defined('ACEREDIS_TIMEOUT') ? max(1.0, (float) ACEREDIS_TIMEOUT) : 1.0;
            $redis = self::open($seeds, RedisConnection::cluster_options($settings, $timeout));
            if (!$redis) {
                $out['error'] = self::$open_error;
                return $out;
            }
            $out['primaries'] = $redis->node_status();
            $out['down'] = array_keys(array_filter($out['primaries'], function ($up) { return !$up; }));
            if (!$out['down']) {
                try {
                    $out['keys'] = (int) $redis->dbSize();
                } catch (\Throwable $error) {
                    $out['keys'] = null;
                }
            }
            $redis->close();
            return $out;
        }

        /**
         * One line for `wp aceredis status` and Site Health.
         *
         * @param array $status From status().
         * @return string
         */
        public static function describe(array $status) {
            if (!$status['primaries']) {
                return sprintf('no seed node answered (%s)', $status['error'] !== '' ? $status['error'] : implode(', ', $status['seeds']));
            }
            $line = sprintf('%d primaries', count($status['primaries']));
            if ($status['down']) {
                return $line . sprintf(', %d not answering: %s', count($status['down']), implode(', ', $status['down']));
            }
            return $line . ', all answering, ' . ($status['keys'] === null ? 'keys unknown' : sprintf('%d keys', $status['keys']));
        }

        /**
         * The wp-config.php line the page cache drop-in needs to use the same cluster.
         *
         * @param array $settings Plugin settings.
         * @return string[] Empty when Cluster is not in use or the constant already matches.
         */
        public static function dropin_constants_hint(array $settings) {
            $seeds = self::seeds($settings);
            if (!$seeds || (defined('ACEREDIS_CLUSTER_NODES') && self::parse(constant('ACEREDIS_CLUSTER_NODES')) === $seeds)) {
                return [];
            }
            return [sprintf("define('ACEREDIS_CLUSTER_NODES', '%s');", implode(',', $seeds))];
        }

        /**
         * Echo the seed nodes field for the settings screen, in the screen's own row markup.
         *
         * @param array $settings Plugin settings.
         */
        public static function render_fields(array $settings) {
            $constant = self::overridden_by('cluster_nodes');
            $nodes = $constant !== '' ? implode("\n", self::parse(constant($constant))) : (string) ($settings['cluster_nodes'] ?? '');
            ?>
            <div class="setting-row">
                <div class="setting-label">
                    <label for="aceredis_cluster_nodes"><?php esc_html_e('Redis Cluster nodes', 'ace-redis-cache'); ?></label>
                </div>
                <div class="setting-field">
                    <textarea name="aceredis_cache_settings[cluster_nodes]" id="aceredis_cluster_nodes" rows="3" class="large-text code" placeholder="10.0.0.1:7000"<?php disabled($constant !== ''); ?>><?php echo esc_textarea($nodes); ?></textarea>
                    <p class="description"><?php esc_html_e('For a self-managed Redis Cluster: one or more of its nodes, one per line, as host:port (6379 if no port is given). The plugin finds the rest. When set, the host and port above and the Sentinel settings are not used, and the database must be 0. A cluster with a primary that does not answer is treated as down. Leave empty for a single server, or for a managed cluster that gives you one address.', 'ace-redis-cache'); ?></p>
                    <?php if ($constant !== '') : ?>
                        <p class="description"><?php
                        /* translators: %s: constant name */
                        echo esc_html(sprintf(__('Set by the %s constant in wp-config.php.', 'ace-redis-cache'), $constant));
                        ?></p>
                    <?php endif; ?>
                </div>
            </div>
            <?php
        }
    }
}
