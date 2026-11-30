<?php
/**
 * APCu store with the same surface as the \Redis calls the plugin and both drop-ins make, for a
 * site that has no Redis. Redis stays the recommended back end; this one is a deliberate choice.
 *
 * The class body between the aceredis-apcu-store markers uses nothing from WordPress or the
 * plugin, so both drop-ins carry the same body in a class of their own name.
 *
 * What differs from Redis, and cannot be helped:
 * - APCu is memory inside one PHP-FPM (or mod_php) master. It is not shared between web
 *   servers, it is empty after PHP-FPM restarts, and WP-CLI or system cron (separate processes)
 *   cannot read or change it.
 * - So that a flush, purge or write from WP-CLI or system cron still reaches the web workers,
 *   those processes run as a relay: reads miss, and every change is written to a small state
 *   file (one per site, under wp-content/cache/aceredis/) that web requests check with one stat
 *   and apply. The keys that number generations live in that file for both kinds of process,
 *   so both build the same key names.
 * - When APCu is full it first drops expired entries, then empties the whole cache, every site
 *   in the pool at once. The store refuses writes before that point (reserve) and says so in
 *   getLastError() and the counters.
 *
 * @package AceMedia\RedisCache
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

if (!class_exists('AceMedia\\RedisCache\\ApcuStore', false)) {
    /**
     * phpredis-shaped store on APCu. Unsupported calls throw \RuntimeException.
     */
    class ApcuStore {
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
