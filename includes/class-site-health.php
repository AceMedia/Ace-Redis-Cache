<?php
/**
 * Reports into WordPress's Site Health screen.
 *
 * @package AceMedia\RedisCache
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

class SiteHealth {

    private static $booted = false;

    public static function boot() {
        if (self::$booted) {
            return;
        }
        self::$booted = true;
        add_filter('site_status_tests', [__CLASS__, 'register_tests']);
        add_filter('debug_information', [__CLASS__, 'debug_information']);
    }

    public static function register_tests($tests) {
        foreach (['redis' => 'Redis connection', 'dropins' => 'Cache drop-ins', 'opcache' => 'OPcache', 'outage' => 'Missed cache invalidations'] as $id => $label) {
            $tests['direct']['aceredis_' . $id] = [
                'label' => 'Ace Redis Cache: ' . $label,
                'test' => [__CLASS__, 'test_' . $id],
            ];
        }
        return $tests;
    }

    /** One Site Health result in the shape WordPress expects. */
    private static function result($test, $status, $label, $description) {
        return [
            'label' => $label,
            'status' => $status, // good, recommended or critical
            'badge' => ['label' => __('Performance', 'ace-redis-cache'), 'color' => $status === 'critical' ? 'red' : ($status === 'recommended' ? 'orange' : 'blue')],
            'description' => '<p>' . esc_html($description) . '</p>',
            'actions' => '',
            'test' => 'aceredis_' . $test,
        ];
    }

    public static function test_redis() {
        $settings = (array) SettingsStore::get_settings([]);
        if (AceRedisCache::is_switched_off()) {
            return self::result('redis', 'recommended', __('Ace Redis Cache is switched off in wp-config.php', 'ace-redis-cache'), __('The ACEREDIS_DISABLED constant is set, so nothing is being cached and no Redis connection is opened. Remove that line from wp-config.php to switch the cache back on.', 'ace-redis-cache'));
        }
        if (empty($settings['enabled'])) {
            return self::result('redis', 'recommended', __('Ace Redis Cache is installed but not switched on', 'ace-redis-cache'), __('Enter your Redis details on the settings screen and tick Enable Cache. Nothing is cached until you do.', 'ace-redis-cache'));
        }
        $probe = Status::redis($settings);
        if (!$probe['ok']) {
            return self::result('redis', 'critical', __('Redis is not answering', 'ace-redis-cache'), $probe['message'] . ' ' . __('Until it does, every page is built without the cache.', 'ace-redis-cache'));
        }
        /* translators: 1: host and port, 2: milliseconds */
        return self::result('redis', 'good', __('Redis is answering', 'ace-redis-cache'), sprintf(__('Connected to %1$s in %2$s ms.', 'ace-redis-cache'), ($settings['host'] ?? '') . ':' . (int) ($settings['port'] ?? 0), $probe['ms']));
    }

    public static function test_dropins() {
        $settings = (array) SettingsStore::get_settings([]);
        $problems = [];
        $status = 'good';
        $enabled = !empty($settings['enabled']) && !AceRedisCache::is_switched_off();
        foreach (Status::dropins($settings) as $d) {
            if ($d['installed'] && !$d['ours']) {
                if ($enabled && $d['wanted']) {
                    $status = 'recommended';
                    /* translators: %s: file name */
                    $problems[] = sprintf(__('%s in wp-content belongs to another plugin or your host, so this plugin has left it alone. Remove it through whatever installed it if you want this plugin to manage that cache.', 'ace-redis-cache'), $d['file']);
                }
                continue;
            }
            if ($enabled && $d['wanted'] && !$d['installed']) {
                $status = 'recommended';
                /* translators: %s: file name */
                $problems[] = sprintf(__('%s is not installed although the settings ask for it. Save the settings again, or check that wp-content is writable.', 'ace-redis-cache'), $d['file']);
            } elseif ($d['ours'] && !$d['current']) {
                $status = 'recommended';
                /* translators: %s: file name */
                $problems[] = sprintf(__('%s is from an older version of the plugin. Open the settings screen to update it.', 'ace-redis-cache'), $d['file']);
            } elseif ($d['ours'] && $d['file'] === 'advanced-cache.php' && !(defined('WP_CACHE') && WP_CACHE)) {
                $status = 'recommended';
                $problems[] = __("advanced-cache.php is installed but WordPress will not load it until wp-config.php has define('WP_CACHE', true);", 'ace-redis-cache');
            }
        }
        // The page cache drop-in runs before WordPress and only knows wp-config constants.
        $hint = ($enabled && !empty($settings['enable_page_cache'])) ? array_merge(Sentinel::dropin_constants_hint($settings), ConnectionSettings::dropin_constants_hint($settings)) : [];
        if ($hint) {
            $status = 'recommended';
            $problems[] = __('The page cache drop-in cannot read the connection settings. For it to connect the same way as the plugin, add these lines to wp-config.php:', 'ace-redis-cache') . ' ' . implode(' ', $hint);
        }
        if (!$problems) {
            return self::result('dropins', 'good', __('Cache drop-ins are in order', 'ace-redis-cache'), __('Each drop-in the settings ask for is installed and matches this version of the plugin.', 'ace-redis-cache'));
        }
        return self::result('dropins', $status, __('A cache drop-in needs attention', 'ace-redis-cache'), implode(' ', $problems));
    }

    public static function test_opcache() {
        $opcache = Status::opcache();
        if ($opcache === null) {
            return self::result('opcache', 'recommended', __('OPcache is off or cannot be read', 'ace-redis-cache'), __('PHP is compiling every file on every request. Ask your host to enable OPcache: it is the cheapest speed-up there is, and it works alongside the Redis cache.', 'ace-redis-cache'));
        }
        if ($opcache['full'] || $opcache['oom_restarts'] > 0 || $opcache['memory_free_percent'] < 5) {
            /* translators: 1: percent free, 2: percent wasted */
            return self::result('opcache', 'recommended', __('OPcache is full', 'ace-redis-cache'), sprintf(__('OPcache has %1$s%% of its memory free and %2$s%% wasted. When it fills up PHP goes back to compiling files on each request. Raise opcache.memory_consumption.', 'ace-redis-cache'), $opcache['memory_free_percent'], $opcache['memory_wasted_percent']));
        }
        if ($opcache['max_cached_keys'] > 0 && $opcache['cached_keys'] >= $opcache['max_cached_keys'] * 0.95) {
            return self::result('opcache', 'recommended', __('OPcache has reached its file limit', 'ace-redis-cache'), __('OPcache cannot keep any more files. Raise opcache.max_accelerated_files.', 'ace-redis-cache'));
        }
        /* translators: 1: number of scripts, 2: percent free */
        return self::result('opcache', 'good', __('OPcache is working', 'ace-redis-cache'), sprintf(__('%1$d scripts cached, %2$s%% of memory free.', 'ace-redis-cache'), $opcache['cached_scripts'], $opcache['memory_free_percent']));
    }

    public static function test_outage() {
        $pending = array_values(array_filter(OutageMarker::LAYERS, [OutageMarker::class, 'pending']));
        if (!$pending) {
            return self::result('outage', 'good', __('No cache invalidations are waiting', 'ace-redis-cache'), __('Every delete and flush has reached Redis.', 'ace-redis-cache'));
        }
        return self::result('outage', 'recommended', __('A cache invalidation is waiting for Redis', 'ace-redis-cache'), __('A delete or flush could not reach Redis. This site\'s cached data will be flushed once, automatically, the next time Redis answers. If this stays here, check the Redis connection.', 'ace-redis-cache'));
    }

    /** The plugin's settings on the Site Health info tab, without the password. */
    public static function debug_information($info) {
        $s = Status::summary();
        $settings = (array) SettingsStore::get_settings([]);
        unset($settings['password']);
        $fields = [
            'version' => ['label' => 'Version', 'value' => $s['version']],
            'extension' => ['label' => 'PHP Redis extension', 'value' => $s['extension'] !== '' ? $s['extension'] : 'not installed'],
            'off_switch' => ['label' => 'Off switch', 'value' => $s['off_switch'] ? 'set' : 'not set'],
            'redis' => ['label' => 'Redis', 'value' => $s['redis']['ok'] ? 'answering' : ('not connected (' . $s['redis']['reason'] . ')')],
        ];
        foreach ($s['dropins'] as $d) {
            $fields['dropin_' . $d['file']] = ['label' => $d['file'], 'value' => !$d['installed'] ? 'not installed' : (!$d['ours'] ? 'not ours' : ($d['current'] ? 'current' : 'out of date')) . ($d['active'] ? ', active' : '')];
        }
        ksort($settings);
        foreach ($settings as $key => $value) {
            if (is_scalar($value)) {
                $fields['setting_' . $key] = ['label' => $key, 'value' => is_string($value) && strlen($value) > 120 ? substr($value, 0, 120) . '...' : (string) $value, 'private' => in_array($key, ['host'], true)];
            }
        }
        $info['ace-redis-cache'] = [
            'label' => 'Ace Redis Cache',
            'fields' => $fields,
        ];
        return $info;
    }
}
