<?php
/**
 * Redis health: hit ratios, memory against the limit, evictions, the eviction policy and how
 * many page keys belong to this site.
 *
 * Everything here is defensive. A managed Redis service may refuse INFO or CONFIG, so each
 * part reports "not available" with a plain message and never throws. Keys are counted with
 * SCAN in short steps, never with KEYS, and every command names one key at most.
 *
 * @package AceMedia\RedisCache
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) {
    exit;
}

class RedisHealth {

    /** Transient holding the previous evictions sample. */
    const SAMPLE_TRANSIENT = 'aceredis_health_sample';

    /** Transient holding the key count cursor, running totals and the finished total. */
    const KEYCOUNT_TRANSIENT = 'aceredis_health_keycount';

    /** How long a finished key count is trusted, in seconds. */
    const KEYCOUNT_TTL = 600;

    /** A scan that has not moved for this long is abandoned and started again. */
    const KEYCOUNT_STALE = 300;

    /** The evictions baseline is replaced once it is older than this, in seconds. */
    const SAMPLE_MIN_AGE = 60;

    /** How long the evictions baseline is kept, in seconds. */
    const SAMPLE_TTL = 86400;

    /** Keys asked for per SCAN call. */
    const SCAN_COUNT = 1000;

    /** Day counters expire after three days. */
    const COUNTER_TTL = 259200;

    /** Memory use above this share of the limit earns a recommendation. */
    const MEMORY_WARN_PERCENT = 90;

    /** @var array Page results buffered for this request: hit and miss. */
    private static $buffer = ['hit' => 0, 'miss' => 0];

    // ---------------------------------------------------------------------------------
    // Server figures
    // ---------------------------------------------------------------------------------

    /**
     * Collect the server figures and the advice that follows from them.
     *
     * @param object|null $redis    A phpredis-like client.
     * @param array       $settings Plugin settings.
     * @return array
     */
    public static function collect($redis, array $settings = []) {
        $out = [
            'available'          => false,
            'message'            => '',
            'page_cache_enabled' => !empty($settings['enable_page_cache']),
            'hit_ratio'          => ['available' => false, 'scope' => 'server', 'hits' => 0, 'misses' => 0, 'ratio' => null, 'message' => ''],
            'memory'             => ['available' => false, 'used' => 0, 'max' => 0, 'percent' => null, 'limited' => false, 'message' => ''],
            'evictions'          => ['available' => false, 'evicted_keys' => 0, 'expired_keys' => 0, 'rising' => false, 'delta' => 0, 'seconds' => 0, 'message' => ''],
            'policy'             => ['available' => false, 'name' => '', 'message' => ''],
            'keyspace'           => ['available' => false, 'keys' => 0],
            'advice'             => [],
            'collected_at'       => time(),
        ];

        if (!is_object($redis)) {
            $out['message'] = __('Redis is not connected, so there are no health figures to show.', 'ace-redis-cache');
            $out['advice'][] = self::advice('critical', $out['message']);
            return $out;
        }

        $refused = __('The Redis server does not allow the INFO command, so this figure is not available. This is common on managed services and does not affect caching.', 'ace-redis-cache');

        // Hit ratio and evictions: INFO stats.
        $stats = self::info_section($redis, 'stats');
        if ($stats !== null && isset($stats['keyspace_hits'], $stats['keyspace_misses'])) {
            $hits = (int) $stats['keyspace_hits'];
            $misses = (int) $stats['keyspace_misses'];
            $out['hit_ratio'] = [
                'available' => true,
                'scope'     => 'server',
                'hits'      => $hits,
                'misses'    => $misses,
                'ratio'     => self::ratio($hits, $misses),
                'message'   => __('Server-wide: this counts every site and application using the same Redis server.', 'ace-redis-cache'),
            ];
        } else {
            $out['hit_ratio']['message'] = $refused;
        }
        if ($stats !== null && isset($stats['evicted_keys'])) {
            $evicted = (int) $stats['evicted_keys'];
            $trend = self::eviction_trend($evicted);
            $out['evictions'] = [
                'available'    => true,
                'evicted_keys' => $evicted,
                'expired_keys' => isset($stats['expired_keys']) ? (int) $stats['expired_keys'] : 0,
                'rising'       => $trend['rising'],
                'delta'        => $trend['delta'],
                'seconds'      => $trend['seconds'],
                'message'      => '',
            ];
        } else {
            $out['evictions']['message'] = $refused;
        }

        // Memory and policy: INFO memory, with CONFIG GET only as a fallback.
        $memory = self::info_section($redis, 'memory');
        $policy = ($memory !== null && isset($memory['maxmemory_policy'])) ? (string) $memory['maxmemory_policy'] : null;
        $max = ($memory !== null && isset($memory['maxmemory'])) ? (int) $memory['maxmemory'] : null;
        if ($policy === null) {
            $policy = self::config_value($redis, 'maxmemory-policy');
        }
        if ($max === null && $memory !== null) {
            $configured = self::config_value($redis, 'maxmemory');
            $max = $configured === null ? null : (int) $configured;
        }

        if ($memory !== null && isset($memory['used_memory'])) {
            $used = (int) $memory['used_memory'];
            $out['memory'] = [
                'available' => true,
                'used'      => $used,
                'max'       => $max === null ? 0 : $max,
                'percent'   => ($max !== null && $max > 0) ? round(($used / $max) * 100, 1) : null,
                'limited'   => ($max !== null && $max > 0),
                'message'   => $max === null ? __('The server did not report its memory limit.', 'ace-redis-cache') : '',
            ];
        } else {
            $out['memory']['message'] = $refused;
        }

        if ($policy !== null && $policy !== '') {
            $out['policy'] = ['available' => true, 'name' => strtolower($policy), 'message' => ''];
        } else {
            $out['policy']['message'] = __('The Redis server does not allow the INFO or CONFIG commands, so the eviction policy cannot be read. Check it in your hosting control panel.', 'ace-redis-cache');
        }

        // Keyspace: total keys across the databases, for context only.
        $keys = self::key_count(self::info_section($redis, 'keyspace', true));
        if ($keys !== null) {
            $out['keyspace'] = ['available' => true, 'keys' => $keys];
        }

        $out['available'] = $out['hit_ratio']['available'] || $out['memory']['available']
            || $out['evictions']['available'] || $out['policy']['available'];
        if (!$out['available']) {
            $out['message'] = __('This Redis server does not allow the INFO or CONFIG commands, so its health figures cannot be read. Caching still works. Your hosting control panel will show memory use and evictions.', 'ace-redis-cache');
        }
        $out['advice'] = self::build_advice($out);

        return $out;
    }

    /**
     * Turn the collected figures into plain advice.
     *
     * @param array $data The array collect() is building.
     * @return array List of ['level' => good|info|recommended|critical, 'message' => string].
     */
    public static function build_advice(array $data) {
        $advice = [];
        $policy = !empty($data['policy']['available']) ? (string) $data['policy']['name'] : '';
        $memory_known = !empty($data['memory']['available']);
        $limited = $memory_known && !empty($data['memory']['limited']);
        // A policy read through CONFIG alone still tells us enough when memory is hidden.
        $limit_possible = $limited || !$memory_known;

        if ($policy === 'noeviction' && $limited) {
            $advice[] = self::advice('critical', __('The eviction policy is noeviction and the server has a memory limit. When memory is full Redis refuses every write, so nothing new can be cached. Use allkeys-lru or allkeys-lfu on a server kept for caching.', 'ace-redis-cache'));
        } elseif ($policy === 'noeviction' && $limit_possible) {
            $advice[] = self::advice('recommended', __('The eviction policy is noeviction. If the server has a memory limit, Redis will refuse writes once it is full. Use allkeys-lru or allkeys-lfu on a server kept for caching.', 'ace-redis-cache'));
        } elseif ($policy === 'allkeys-random' || $policy === 'volatile-random') {
            $advice[] = self::advice('recommended', __('The eviction policy removes keys at random when memory is full, so popular pages are as likely to go as stale ones. allkeys-lru or allkeys-lfu keeps what is used most.', 'ace-redis-cache'));
        }

        if ($limited && $data['memory']['percent'] !== null && $data['memory']['percent'] > self::MEMORY_WARN_PERCENT) {
            $advice[] = self::advice('recommended', __('Memory use is above 90 per cent of the limit. Redis will soon start removing keys, or refusing writes, depending on the policy. Raise the limit or shorten cache lifetimes.', 'ace-redis-cache'));
        }

        if (!empty($data['evictions']['available']) && !empty($data['evictions']['rising'])) {
            $advice[] = self::advice('recommended', __('Evicted keys rose between the last two readings, so Redis is removing cached items to make room. A higher memory limit would keep more of the cache.', 'ace-redis-cache'));
        }

        if ($memory_known && !$limited && $data['memory']['message'] === '') {
            $advice[] = self::advice('info', __('No memory limit is set, so Redis never evicts and can grow until the machine runs out of memory. This is fine on a server with room to spare.', 'ace-redis-cache'));
        }

        if (empty($data['policy']['available']) && $data['policy']['message'] !== '' && !empty($data['available'])) {
            $advice[] = self::advice('info', $data['policy']['message']);
        }

        if (!$advice && !empty($data['available'])) {
            $advice[] = self::advice('good', __('Nothing needs attention: the eviction policy suits a cache and memory is within its limit.', 'ace-redis-cache'));
        }

        return $advice;
    }

    // ---------------------------------------------------------------------------------
    // Site key count
    // ---------------------------------------------------------------------------------

    /**
     * Advance the count of this site's page keys by one short SCAN step.
     *
     * The cursor and running totals live in a transient, so no request is held while the whole
     * keyspace is walked. When the cursor returns to 0 the total is final and kept for ten
     * minutes.
     *
     * @param object|null $redis     A phpredis-like client.
     * @param string      $host      This site's host, as embedded in page keys.
     * @param int         $budget_ms Most time to spend in this call.
     * @return array running, pages, minified, other, updated_at, available, message.
     */
    public static function count_site_keys_step($redis, $host, $budget_ms = 150) {
        $host = strtolower(trim((string) $host));
        $idle = ['running' => false, 'pages' => 0, 'minified' => 0, 'other' => 0, 'updated_at' => 0, 'available' => false, 'message' => ''];

        if (!is_object($redis) || $host === '') {
            $idle['message'] = __('The key count needs a Redis connection and a site address.', 'ace-redis-cache');
            return $idle;
        }

        $now = time();
        $state = get_transient(self::KEYCOUNT_TRANSIENT);
        $usable = is_array($state) && isset($state['host'], $state['updated_at']) && $state['host'] === $host;
        if ($usable && empty($state['running'])) {
            return self::keycount_public($state);
        }
        if (!$usable || ($now - (int) $state['updated_at']) > self::KEYCOUNT_STALE || !isset($state['cursor'])) {
            $state = ['host' => $host, 'running' => true, 'cursor' => null, 'pages' => 0, 'minified' => 0, 'other' => 0, 'updated_at' => $now];
        }

        $pattern = 'page_cache*:' . self::glob_escape($host) . ':v*';
        $cursor = $state['cursor'];
        $deadline = microtime(true) + (max(1, (int) $budget_ms) / 1000);
        $finished = false;

        try {
            do {
                $keys = $redis->scan($cursor, $pattern, self::SCAN_COUNT);
                if (is_array($keys)) {
                    foreach ($keys as $key) {
                        $key = (string) $key;
                        if (strpos($key, 'page_cache:') === 0) {
                            $state['pages']++;
                        } elseif (strpos($key, 'page_cache_min:') === 0) {
                            $state['minified']++;
                        } else {
                            $state['other']++;
                        }
                    }
                }
                // phpredis sets the cursor to 0 when the walk is complete.
                if ($cursor === 0 || $cursor === '0') {
                    $finished = true;
                    break;
                }
                if (!is_array($keys)) {
                    throw new \RuntimeException('SCAN returned no result');
                }
            } while (microtime(true) < $deadline);
        } catch (\Throwable $t) {
            Logger::trace('Ace Redis Cache: site key count stopped: ' . $t->getMessage());
            delete_transient(self::KEYCOUNT_TRANSIENT);
            $idle['message'] = $redis instanceof ClusterAdapter
                ? __('A Redis Cluster primary is not answering, so this site\'s key count is unknown until it is back.', 'ace-redis-cache')
                : __('The Redis server does not allow the SCAN command, so this site\'s keys cannot be counted.', 'ace-redis-cache');
            return $idle;
        }

        $state['updated_at'] = time();
        if ($finished) {
            $state['running'] = false;
            unset($state['cursor']);
        } else {
            $state['cursor'] = $cursor;
        }
        set_transient(self::KEYCOUNT_TRANSIENT, $state, self::KEYCOUNT_TTL);

        return self::keycount_public($state);
    }

    /** Forget the stored count so the next step starts a fresh scan. */
    public static function reset_site_key_count() {
        delete_transient(self::KEYCOUNT_TRANSIENT);
    }

    private static function keycount_public(array $state) {
        return [
            'running'    => !empty($state['running']),
            'pages'      => (int) $state['pages'],
            'minified'   => (int) $state['minified'],
            'other'      => (int) $state['other'],
            'updated_at' => (int) $state['updated_at'],
            'available'  => true,
            'message'    => '',
        ];
    }

    // ---------------------------------------------------------------------------------
    // Page cache hit ratio for this site
    // ---------------------------------------------------------------------------------

    /**
     * Note a page cache result for this request. Only touches a static: no Redis, no options.
     *
     * @param string $result 'hit' or 'miss'.
     */
    public static function record_page_result($result) {
        if ($result === 'hit' || $result === 'miss') {
            self::$buffer[$result]++;
        }
    }

    /**
     * Write the buffered results: at most one INCRBY per counter, one key per command.
     * Does nothing at all when nothing was buffered.
     *
     * @param object|null $redis A phpredis-like client.
     * @param string      $host  This site's host.
     * @return int Commands sent.
     */
    /** @return bool Whether this request has a page result waiting to be written. */
    public static function has_pending() {
        return self::$buffer['hit'] > 0 || self::$buffer['miss'] > 0;
    }

    public static function flush_counters($redis, $host) {
        if (self::$buffer['hit'] === 0 && self::$buffer['miss'] === 0) {
            return 0;
        }
        $buffer = self::$buffer;
        self::$buffer = ['hit' => 0, 'miss' => 0];
        $host = strtolower(trim((string) $host));
        if (!is_object($redis) || $host === '') {
            return 0;
        }

        $sent = 0;
        $day = gmdate('Ymd');
        try {
            foreach ($buffer as $name => $count) {
                if ($count < 1) {
                    continue;
                }
                $key = self::counter_key($host, $day, $name);
                $total = $redis->incrBy($key, $count);
                $sent++;
                // Give the key its expiry when it is new, and now and then afterwards in case
                // the first writer never got that far. Saves a second command on most requests.
                if (is_int($total) && ($total === $count || ($total % 500) < $count)) {
                    $redis->expire($key, self::COUNTER_TTL);
                    $sent++;
                }
            }
        } catch (\Throwable $t) {
            Logger::trace('Ace Redis Cache: page result counters not written: ' . $t->getMessage());
        }

        return $sent;
    }

    /**
     * Page cache hit ratio for this site over today and yesterday (UTC days).
     *
     * @param object|null $redis A phpredis-like client.
     * @param string      $host  This site's host.
     * @return array available, hits, misses, ratio (null when nothing was counted), days, message.
     */
    public static function page_hit_ratio($redis, $host) {
        $out = ['available' => false, 'scope' => 'site', 'hits' => 0, 'misses' => 0, 'ratio' => null, 'days' => 2, 'message' => ''];
        $host = strtolower(trim((string) $host));
        if (!is_object($redis) || $host === '') {
            $out['message'] = __('Redis is not connected.', 'ace-redis-cache');
            return $out;
        }

        $now = time();
        try {
            foreach ([gmdate('Ymd', $now), gmdate('Ymd', $now - 86400)] as $day) {
                $out['hits'] += (int) $redis->get(self::counter_key($host, $day, 'hit'));
                $out['misses'] += (int) $redis->get(self::counter_key($host, $day, 'miss'));
            }
        } catch (\Throwable $t) {
            Logger::trace('Ace Redis Cache: page result counters not read: ' . $t->getMessage());
            $out['hits'] = 0;
            $out['misses'] = 0;
            $out['message'] = __('The page cache counters could not be read from Redis.', 'ace-redis-cache');
            return $out;
        }

        $out['available'] = true;
        $out['ratio'] = self::ratio($out['hits'], $out['misses']);
        if ($out['ratio'] === null) {
            $out['message'] = __('No page requests have been counted for this site yet.', 'ace-redis-cache');
        }

        return $out;
    }

    /**
     * Counter key for one day and one result.
     *
     * @param string $host
     * @param string $day  Ymd.
     * @param string $name hit or miss.
     * @return string
     */
    public static function counter_key($host, $day, $name) {
        return 'ace:1:health:' . $host . ':' . $day . ':' . $name;
    }

    /**
     * Object cache figures for the current request, when the object cache drop-in is in use.
     *
     * @return array available, scope, hits, misses, ratio.
     */
    public static function object_cache_request_stats() {
        $out = ['available' => false, 'scope' => 'request', 'hits' => 0, 'misses' => 0, 'ratio' => null, 'message' => ''];
        if (!function_exists('aceredis_oc_get_runtime_stats')) {
            $out['message'] = __('The object cache drop-in is not in use, so there are no object cache figures.', 'ace-redis-cache');
            return $out;
        }
        try {
            $stats = aceredis_oc_get_runtime_stats();
        } catch (\Throwable $t) {
            $stats = [];
        }
        if (!is_array($stats) || !isset($stats['redis_hits'], $stats['redis_misses'])) {
            $out['message'] = __('The object cache drop-in is not in use, so there are no object cache figures.', 'ace-redis-cache');
            return $out;
        }
        $out['available'] = true;
        $out['hits'] = (int) $stats['redis_hits'] + (isset($stats['local_hits']) ? (int) $stats['local_hits'] : 0);
        $out['misses'] = (int) $stats['redis_misses'];
        $out['ratio'] = self::ratio($out['hits'], $out['misses']);
        $out['message'] = __('Measured over this one admin request, so treat it as a spot check.', 'ace-redis-cache');

        return $out;
    }

    // ---------------------------------------------------------------------------------
    // REST route and panel
    // ---------------------------------------------------------------------------------

    /**
     * Register GET /redis-health.
     *
     * @param string   $namespace       REST namespace, for example ace-redis-cache/v1.
     * @param callable $permission      Permission callback.
     * @param callable $client_provider Returns the phpredis client, or null when not connected.
     */
    public static function register_routes($namespace, callable $permission, callable $client_provider) {
        register_rest_route($namespace, '/redis-health', [
            'methods'             => 'GET',
            'permission_callback' => $permission,
            'args'                => [
                'recount' => ['type' => 'boolean', 'default' => false],
                'part'    => ['type' => 'string', 'default' => 'all', 'enum' => ['all', 'keys']],
            ],
            'callback'            => function ($request) use ($client_provider) {
                $redis = null;
                try {
                    $redis = call_user_func($client_provider);
                } catch (\Throwable $t) {
                    Logger::trace('Ace Redis Cache: no client for the health panel: ' . $t->getMessage());
                }
                $recount = is_object($request) && method_exists($request, 'get_param') && $request->get_param('recount');
                $part = is_object($request) && method_exists($request, 'get_param') ? (string) $request->get_param('part') : 'all';

                return rest_ensure_response(self::report($redis, self::settings(), self::site_host(), (bool) $recount, $part));
            },
        ]);
    }

    /**
     * Everything the panel shows. Holds no password and no raw INFO output.
     *
     * @param object|null $redis
     * @param array       $settings
     * @param string      $host
     * @param bool        $recount Start the key count again.
     * @param string      $part    'keys' returns the key count step alone, for polling.
     * @return array
     */
    public static function report($redis, array $settings, $host, $recount = false, $part = 'all') {
        if ($recount) {
            self::reset_site_key_count();
        }
        $keys = self::count_site_keys_step($redis, $host);
        if ($part === 'keys') {
            return ['site_keys' => $keys];
        }
        $report = self::collect($redis, $settings);
        $report['page_hit_ratio'] = self::page_hit_ratio($redis, $host);
        $report['object_cache'] = self::object_cache_request_stats();
        $report['site_keys'] = $keys;

        return $report;
    }

    /** Echo the panel markup for the Diagnostics tab. The script fills the results in. */
    public static function render_panel() {
        ?>
        <h3><?php esc_html_e('Redis Health', 'ace-redis-cache'); ?></h3>
        <div class="diagnostics-panel" id="ace-redis-health-panel">
            <p class="description"><?php esc_html_e('Hit ratios, memory against the server\'s limit, evicted keys, the eviction policy and how many page keys belong to this site.', 'ace-redis-cache'); ?></p>
            <p>
                <button type="button" id="ace-redis-health-refresh" class="button"><?php esc_html_e('Refresh', 'ace-redis-cache'); ?></button>
            </p>
            <div id="ace-redis-health-results" class="diagnostics-output" role="status" aria-live="polite">
                <p><?php esc_html_e('Loading Redis health figures.', 'ace-redis-cache'); ?></p>
            </div>
        </div>
        <?php
    }

    /**
     * This site's host as page keys embed it: lower case, no port.
     *
     * @return string
     */
    public static function site_host() {
        if (!function_exists('home_url')) {
            return '';
        }
        $host = strtolower(trim((string) (wp_parse_url(home_url('/'), PHP_URL_HOST) ?: '')));

        return $host === '' ? '' : (string) preg_replace('/:\d+$/', '', $host);
    }

    // ---------------------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------------------

    /**
     * hits / (hits + misses) as a percentage with one decimal, or null when both are zero.
     *
     * @param int $hits
     * @param int $misses
     * @return float|null
     */
    public static function ratio($hits, $misses) {
        $total = (int) $hits + (int) $misses;

        return $total > 0 ? round(((int) $hits / $total) * 100, 1) : null;
    }

    /** Read counters from the active Redis connection without scanning keys or recording a sample. */
    public static function server_counters($redis) {
        $stats = $redis ? self::info_section($redis, 'stats') : null;
        $memory = $redis ? self::info_section($redis, 'memory') : null;
        $keyspace = $redis ? self::info_section($redis, 'keyspace', true) : null;
        $hits = isset($stats['keyspace_hits']) ? (int) $stats['keyspace_hits'] : null;
        $misses = isset($stats['keyspace_misses']) ? (int) $stats['keyspace_misses'] : null;
        return [
            'keyspace_hits' => $hits,
            'keyspace_misses' => $misses,
            'hit_ratio_percent' => $hits !== null && $misses !== null ? self::ratio($hits, $misses) : null,
            'used_memory_bytes' => isset($memory['used_memory']) ? (int) $memory['used_memory'] : null,
            'keys' => self::key_count($keyspace),
        ];
    }

    private static function key_count($keyspace) {
        if ($keyspace === null) {
            return null;
        }
        $total = 0;
        foreach ($keyspace as $name => $line) {
            if (preg_match('/^db[0-9]+$/', (string) $name) && preg_match('/(?:^|,)keys=([0-9]+)/', (string) $line, $matches)) {
                $total += (int) $matches[1];
            }
        }
        return $total;
    }

    /**
     * One INFO section as an array, or null when the server refuses or returns nothing useful.
     *
     * @param object $redis
     * @param string $section
     * @return array|null
     */
    private static function info_section($redis, $section, $allow_empty = false) {
        try {
            $info = $redis->info($section);
        } catch (\Throwable $t) {
            Logger::trace('Ace Redis Cache: INFO ' . $section . ' refused: ' . $t->getMessage());
            return null;
        }
        if (!is_array($info) || (!$info && !$allow_empty)) {
            return null;
        }
        // Some clients nest the section under its name.
        foreach ([$section, ucfirst($section)] as $name) {
            if (isset($info[$name]) && is_array($info[$name])) {
                return $info[$name];
            }
        }

        return $info;
    }

    /**
     * One CONFIG GET value, or null when the server refuses.
     *
     * @param object $redis
     * @param string $name
     * @return string|null
     */
    private static function config_value($redis, $name) {
        try {
            $value = $redis->config('GET', $name);
        } catch (\Throwable $t) {
            Logger::trace('Ace Redis Cache: CONFIG GET ' . $name . ' refused: ' . $t->getMessage());
            return null;
        }
        if (is_array($value) && isset($value[$name]) && is_scalar($value[$name])) {
            return (string) $value[$name];
        }

        return null;
    }

    /**
     * Compare evicted keys with the stored baseline and keep the baseline fresh.
     *
     * @param int $evicted
     * @return array rising, delta, seconds.
     */
    private static function eviction_trend($evicted) {
        $now = time();
        $sample = get_transient(self::SAMPLE_TRANSIENT);
        $trend = ['rising' => false, 'delta' => 0, 'seconds' => 0];
        $valid = is_array($sample) && isset($sample['evicted'], $sample['at']);

        if ($valid && $evicted >= (int) $sample['evicted']) {
            $trend['delta'] = $evicted - (int) $sample['evicted'];
            $trend['seconds'] = max(0, $now - (int) $sample['at']);
            $trend['rising'] = $trend['delta'] > 0;
        }
        // Replace the baseline when there is none, when the server restarted (the counter went
        // down), or when it is old enough that two quick refreshes still have something to
        // compare against.
        if (!$valid || $evicted < (int) $sample['evicted'] || ($now - (int) $sample['at']) >= self::SAMPLE_MIN_AGE) {
            set_transient(self::SAMPLE_TRANSIENT, ['evicted' => (int) $evicted, 'at' => $now], self::SAMPLE_TTL);
        }

        return $trend;
    }

    private static function advice($level, $message) {
        return ['level' => $level, 'message' => $message];
    }

    /** Escape the glob characters SCAN's MATCH understands. */
    private static function glob_escape($value) {
        return addcslashes((string) $value, '*?[]\\');
    }

    private static function settings() {
        try {
            $settings = SettingsStore::get_settings([]);
        } catch (\Throwable $t) {
            $settings = [];
        }

        return is_array($settings) ? $settings : [];
    }
}
