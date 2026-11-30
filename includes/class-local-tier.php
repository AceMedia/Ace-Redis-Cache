<?php
/**
 * Optional local memory tier (APCu) in front of Redis for a few hot object cache keys.
 *
 * Off by default. The class body between the aceredis-local-tier markers has no dependency
 * on WordPress or other plugin classes, so the object cache drop-in (global namespace) carries
 * the same body in a class of its own name, as it does the Sentinel lookup.
 *
 * What it holds: the raw payload string Redis returned for an allow-listed key, stored under
 * the full Redis key (which already carries the site's flush generation), behind a short
 * header with that generation, a host-wide epoch and its own expiry time. A read is served only when all
 * three still match, so:
 * - a flush anywhere (one INCR of the generation) is seen by the next request that reads
 *   the generation from Redis, which the drop-in does once per request anyway;
 * - a write or delete in any PHP worker on this host removes the copy at once;
 * - a write made on another host, or from WP-CLI or system cron (APCu in the CLI is a
 *   separate, usually disabled, store), is seen within the lifetime (default 5 seconds).
 *
 * @package AceMedia\RedisCache
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

if (!class_exists('AceMedia\\RedisCache\\LocalTier', false)) {
    /**
     * Thin APCu layer. Every method is safe to call when APCu is missing: it then does nothing.
     */
    class LocalTier {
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
