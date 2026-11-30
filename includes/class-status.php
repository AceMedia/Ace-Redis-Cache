<?php
/**
 * Plain facts about the cache, shared by WP-CLI and Site Health.
 *
 * @package AceMedia\RedisCache
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

class Status {

    /** @return array<string,array{file:string,signature:string,setting:bool}> */
    public static function dropin_definitions(array $settings) {
        return [
            'object' => [
                'file' => 'object-cache.php',
                'signature' => 'Ace Redis Cache Drop-In',
                'setting' => !empty($settings['enable_object_cache_dropin']) || !empty($settings['enable_transient_cache']),
            ],
            'advanced' => [
                'file' => 'advanced-cache.php',
                'signature' => 'Ace Redis Cache advanced-cache drop-in',
                'setting' => !empty($settings['enable_page_cache']),
            ],
        ];
    }

    /**
     * Each drop-in: is it there, is it ours, does it match this plugin version's copy.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function dropins(array $settings) {
        $out = [];
        foreach (self::dropin_definitions($settings) as $type => $def) {
            $target = WP_CONTENT_DIR . '/' . $def['file'];
            $source = ACEREDIS_CACHE_PLUGIN_PATH . 'assets/dropins/' . $def['file'];
            $installed = file_exists($target) || is_link($target);
            $contents = ($installed && !is_link($target) && is_file($target)) ? @file_get_contents($target) : false;
            $ours = is_string($contents) && strpos($contents, $def['signature']) !== false;
            $out[$type] = [
                'file' => $def['file'],
                'wanted' => $def['setting'],
                'installed' => $installed,
                'ours' => $ours,
                'current' => $ours && is_file($source) && hash_file('sha256', $source) === hash('sha256', $contents),
                'active' => $type === 'object'
                    ? ($ours && function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache())
                    : ($ours && defined('WP_CACHE') && WP_CACHE),
            ];
        }
        return $out;
    }

    /**
     * Does Redis answer with the saved connection details? Opens (and closes) its own
     * connection, so call it from a command or a Site Health test, never on a page view.
     *
     * @return array{ok:bool,reason:string,message:string,ms:float}
     */
    public static function redis(
        #[\SensitiveParameter]
        array $settings,
        $with_counters = false
    ) {
        $start = hrtime(true);
        $result = RedisConnection::probe($settings, $with_counters);
        $result['ms'] = round((hrtime(true) - $start) / 1e6, 1);
        return $result;
    }

    /** @return array<string,mixed>|null OPcache figures, or null when it is off or unreadable. */
    public static function opcache() {
        if (!function_exists('opcache_get_status')) {
            return null;
        }
        $status = @opcache_get_status(false);
        if (!is_array($status) || empty($status['opcache_enabled'])) {
            return null;
        }
        $memory = (array) ($status['memory_usage'] ?? []);
        $stats = (array) ($status['opcache_statistics'] ?? []);
        $used = (int) ($memory['used_memory'] ?? 0);
        $free = (int) ($memory['free_memory'] ?? 0);
        $wasted = (int) ($memory['wasted_memory'] ?? 0);
        $total = $used + $free + $wasted;
        return [
            'memory_total' => $total,
            'memory_free_percent' => $total > 0 ? round($free / $total * 100, 1) : 0.0,
            'memory_wasted_percent' => $total > 0 ? round($wasted / $total * 100, 1) : 0.0,
            'cached_scripts' => (int) ($stats['num_cached_scripts'] ?? 0),
            'max_cached_keys' => (int) ($stats['max_cached_keys'] ?? 0),
            'cached_keys' => (int) ($stats['num_cached_keys'] ?? 0),
            'hit_rate' => round((float) ($stats['opcache_hit_rate'] ?? 0), 2),
            'oom_restarts' => (int) ($stats['oom_restarts'] ?? 0),
            'full' => !empty($status['cache_full']),
        ];
    }

    /** Everything `wp aceredis status` prints. */
    public static function summary() {
        $settings = (array) SettingsStore::get_settings([]);
        $off = AceRedisCache::is_switched_off();
        $redis = (!$off && !empty($settings['enabled'])) ? self::redis($settings, true) : ['ok' => false, 'reason' => $off ? 'off_switch' : 'disabled', 'message' => '', 'ms' => 0.0];
        $counters = $redis['server_counters'] ?? RedisHealth::server_counters(null);
        unset($redis['server_counters']);
        return [
            'version' => defined('ACEREDIS_CACHE_VERSION') ? ACEREDIS_CACHE_VERSION : '',
            'php' => PHP_VERSION,
            'extension' => class_exists('\\Redis', false) ? (string) phpversion('redis') : '',
            'off_switch' => $off,
            'enabled' => !empty($settings['enabled']),
            'page_cache' => !empty($settings['enable_page_cache']),
            'object_cache' => !empty($settings['enable_object_cache']),
            'transient_cache' => !empty($settings['enable_transient_cache']),
            'block_cache' => BlockCache::is_enabled($settings),
            'wp_cache' => defined('WP_CACHE') && WP_CACHE,
            'early_serve' => defined('ACEREDIS_EARLY_SERVE') && ACEREDIS_EARLY_SERVE,
            'host' => (string) ($settings['host'] ?? ''),
            'port' => (int) ($settings['port'] ?? 0),
            'redis' => $redis,
            // Behind Sentinel: which server is the primary now, and when that last changed.
            'sentinel' => (!$off && !empty($settings['enabled'])) ? Sentinel::status($settings) : null,
            // Redis Cluster: each primary and whether it answers, and the keys across them.
            'cluster' => (!$off && !empty($settings['enabled'])) ? ClusterAdapter::status($settings) : null,
            'dropins' => self::dropins($settings),
            'outage_markers' => array_values(array_filter(OutageMarker::LAYERS, [OutageMarker::class, 'pending'])),
            'opcache' => self::opcache(),
            'warmer' => CacheWarmer::status($settings),
            'redis_server' => $counters,
            'circuit_breaker_open' => RedisConnection::is_circuit_breaker_open(),
            'backend' => Backend::current($settings),
            'apcu' => Backend::is_apcu($settings) ? Backend::apcu_status() : null,
            'local_tier' => Backend::local_tier_status($settings),
        ];
    }
}
