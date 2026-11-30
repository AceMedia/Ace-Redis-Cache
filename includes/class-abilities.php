<?php
/**
 * The cache operations as WordPress abilities (WordPress 6.9 and later), so they can be run
 * from the command palette and, where the site owner allows it, by AI agents through an MCP
 * adapter. On older WordPress this class does nothing.
 *
 * @package AceMedia\RedisCache
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

class Abilities {

    const CATEGORY = 'ace-redis-cache';
    const MAX_URLS = 50;
    const LAYERS = ['pages', 'objects', 'blocks'];

    /** Hook the two registration actions. Nothing at all happens without the Abilities API. */
    public static function boot() {
        if (!function_exists('wp_register_ability') || !function_exists('wp_register_ability_category')) {
            return;
        }
        add_action('wp_abilities_api_categories_init', [__CLASS__, 'register_category']);
        add_action('wp_abilities_api_init', [__CLASS__, 'register_abilities']);
    }

    public static function register_category() {
        if (!function_exists('wp_register_ability_category')) {
            return;
        }
        wp_register_ability_category(self::CATEGORY, [
            'label' => __('Ace Redis Cache', 'ace-redis-cache'),
            'description' => __('Check the cache, clear it, and refresh stored pages.', 'ace-redis-cache'),
        ]);
    }

    public static function register_abilities() {
        if (!function_exists('wp_register_ability')) {
            return;
        }
        foreach (self::definitions() as $name => $args) {
            wp_register_ability($name, $args);
        }
    }

    /**
     * Every ability, keyed by name, in the form wp_register_ability() takes.
     *
     * @param bool|null $expose_to_agents Null asks the `aceredis_abilities_expose_to_agents` filter.
     * @return array<string,array<string,mixed>>
     */
    public static function definitions($expose_to_agents = null) {
        if ($expose_to_agents === null) {
            /**
             * Whether MCP adapters may offer these abilities to AI agents. Off unless the site
             * owner turns it on. The permission check still applies to every call.
             *
             * @param bool $expose Default false.
             */
            $expose_to_agents = (bool) apply_filters('aceredis_abilities_expose_to_agents', false);
        }
        /**
         * Whether the abilities can be run over the REST API by a signed-in user who passes the
         * permission check. The command palette needs this.
         *
         * @param bool $show Default true.
         */
        $show_in_rest = (bool) apply_filters('aceredis_abilities_show_in_rest', true);

        $meta = function ($readonly, $destructive, $idempotent) use ($expose_to_agents, $show_in_rest) {
            return [
                'annotations' => [
                    'readonly' => $readonly,
                    'destructive' => $destructive,
                    'idempotent' => $idempotent,
                ],
                'show_in_rest' => $show_in_rest,
                'mcp' => [
                    'public' => (bool) $expose_to_agents,
                    'type' => 'tool',
                ],
            ];
        };
        $permission = [__CLASS__, 'can_manage'];
        $urls_schema = [
            'type' => 'object',
            'properties' => [
                'urls' => [
                    'type' => 'array',
                    'description' => __('Pages on this site: full URLs on the site\'s own host, or paths starting with a slash.', 'ace-redis-cache'),
                    'items' => ['type' => 'string', 'minLength' => 1],
                    'minItems' => 1,
                    'maxItems' => self::MAX_URLS,
                ],
            ],
            'required' => ['urls'],
            'additionalProperties' => false,
        ];
        $flag = ['type' => 'boolean'];

        return [
            'ace-redis-cache/status' => [
                'label' => __('Cache status', 'ace-redis-cache'),
                'description' => __('Reports whether the cache is on, whether Redis answers, the state of each drop-in, any invalidations waiting after an outage, and OPcache figures. Changes nothing.', 'ace-redis-cache'),
                'category' => self::CATEGORY,
                'output_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'version' => ['type' => 'string', 'description' => __('Plugin version.', 'ace-redis-cache')],
                        'php' => ['type' => 'string'],
                        'extension' => ['type' => 'string', 'description' => __('Version of the PHP Redis extension, empty when it is not loaded.', 'ace-redis-cache')],
                        'off_switch' => ['type' => 'boolean', 'description' => __('True when the cache is switched off in wp-config.php.', 'ace-redis-cache')],
                        'enabled' => $flag,
                        'page_cache' => $flag,
                        'object_cache' => $flag,
                        'transient_cache' => $flag,
                        'block_cache' => $flag,
                        'wp_cache' => $flag,
                        'early_serve' => $flag,
                        'redis' => [
                            'type' => 'object',
                            'properties' => [
                                'ok' => ['type' => 'boolean', 'description' => __('True when Redis answered.', 'ace-redis-cache')],
                                'reason' => ['type' => 'string'],
                                'message' => ['type' => 'string'],
                                'ms' => ['type' => 'number', 'description' => __('Time the check took, in milliseconds.', 'ace-redis-cache')],
                            ],
                        ],
                        'circuit_breaker_open' => $flag,
                        'redis_server' => [
                            'type' => 'object',
                            'description' => __('Counters across applications using the connected Redis server or responding cluster primaries. Unavailable figures are null.', 'ace-redis-cache'),
                            'properties' => [
                                'keyspace_hits' => ['type' => ['integer', 'null']],
                                'keyspace_misses' => ['type' => ['integer', 'null']],
                                'hit_ratio_percent' => ['type' => ['number', 'null']],
                                'used_memory_bytes' => ['type' => ['integer', 'null']],
                                'keys' => ['type' => ['integer', 'null']],
                            ],
                        ],
                        'dropins' => [
                            'type' => 'object',
                            'additionalProperties' => [
                                'type' => 'object',
                                'properties' => [
                                    'file' => ['type' => 'string'],
                                    'wanted' => $flag,
                                    'installed' => $flag,
                                    'ours' => $flag,
                                    'current' => $flag,
                                    'active' => $flag,
                                ],
                            ],
                        ],
                        'outage_markers' => [
                            'type' => 'array',
                            'description' => __('Cache layers with an invalidation still waiting.', 'ace-redis-cache'),
                            'items' => ['type' => 'string'],
                        ],
                        'opcache' => [
                            'type' => ['object', 'null'],
                            'description' => __('OPcache figures, or null when OPcache is off.', 'ace-redis-cache'),
                        ],
                    ],
                ],
                'execute_callback' => [__CLASS__, 'run_status'],
                'permission_callback' => $permission,
                'meta' => $meta(true, false, true),
            ],
            'ace-redis-cache/set-object-cache' => [
                'label' => __('Set object caching', 'ace-redis-cache'),
                'description' => __('Set the Enable Object Cache preference for subsequent requests. Persistent object-cache drop-in management is a separate setting.', 'ace-redis-cache'),
                'category' => self::CATEGORY,
                'input_schema' => [
                    'type' => 'object',
                    'properties' => ['enabled' => $flag],
                    'required' => ['enabled'],
                    'additionalProperties' => false,
                ],
                'output_schema' => [
                    'type' => 'object',
                    'properties' => ['enabled' => $flag],
                    'required' => ['enabled'],
                ],
                'execute_callback' => [__CLASS__, 'set_object_cache'],
                'permission_callback' => $permission,
                'meta' => $meta(false, false, true),
            ],
            'ace-redis-cache/flush' => [
                'label' => __('Flush the cache', 'ace-redis-cache'),
                'description' => __('Clears this site\'s cached pages, objects or block HTML. With no input, all three. Clearing pages also clears block HTML.', 'ace-redis-cache'),
                'category' => self::CATEGORY,
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'what' => [
                            'type' => 'array',
                            'description' => __('Which layers to clear. Leave out to clear all of them.', 'ace-redis-cache'),
                            'items' => ['type' => 'string', 'enum' => self::LAYERS],
                            'uniqueItems' => true,
                            'default' => self::LAYERS,
                        ],
                    ],
                    'additionalProperties' => false,
                    'default' => [],
                ],
                'output_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'flushed' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => self::LAYERS]],
                        'failed' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => self::LAYERS]],
                        'skipped' => [
                            'type' => 'array',
                            'description' => __('Layers that are not in use here, so there was nothing to clear.', 'ace-redis-cache'),
                            'items' => ['type' => 'string', 'enum' => self::LAYERS],
                        ],
                    ],
                    'required' => ['flushed', 'failed', 'skipped'],
                ],
                'execute_callback' => [__CLASS__, 'run_flush'],
                'permission_callback' => $permission,
                'meta' => $meta(false, true, true),
            ],
            'ace-redis-cache/purge-url' => [
                'label' => __('Purge pages from the cache', 'ace-redis-cache'),
                'description' => __('Deletes the stored copies of up to 50 pages on this site. Each page is rebuilt the next time it is visited.', 'ace-redis-cache'),
                'category' => self::CATEGORY,
                'input_schema' => $urls_schema,
                'output_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'removed' => [
                            'type' => 'object',
                            'description' => __('Keys removed, by URL.', 'ace-redis-cache'),
                            'additionalProperties' => ['type' => 'integer'],
                        ],
                        'total' => ['type' => 'integer'],
                    ],
                    'required' => ['removed', 'total'],
                ],
                'execute_callback' => [__CLASS__, 'run_purge_url'],
                'permission_callback' => $permission,
                'meta' => $meta(false, true, true),
            ],
            'ace-redis-cache/refresh-urls' => [
                'label' => __('Refresh cached pages', 'ace-redis-cache'),
                'description' => __('Refreshes up to 50 stored pages in place: visitors keep getting the old copy until the new one is ready. Pages with no stored copy are left alone.', 'ace-redis-cache'),
                'category' => self::CATEGORY,
                'input_schema' => $urls_schema,
                'output_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'queued' => ['type' => 'integer', 'description' => __('Refreshes queued.', 'ace-redis-cache')],
                        'urls' => ['type' => 'integer', 'description' => __('URLs asked for.', 'ace-redis-cache')],
                    ],
                    'required' => ['queued', 'urls'],
                ],
                'execute_callback' => [__CLASS__, 'run_refresh_urls'],
                'permission_callback' => $permission,
                'meta' => $meta(false, false, false),
            ],
        ];
    }

    /** The capability the settings screen asks for. */
    public static function capability() {
        return SettingsStore::is_network_mode() ? 'manage_network_options' : 'manage_options';
    }

    /** Permission callback for every ability. */
    public static function can_manage($input = null) {
        return function_exists('current_user_can') && current_user_can(self::capability());
    }

    /** @return array<string,mixed> Status::summary() without the connection details. */
    public static function run_status() {
        $summary = Status::summary();
        $host = (string) ($summary['host'] ?? '');
        $port = (string) ($summary['port'] ?? '');
        unset($summary['host'], $summary['port']);
        // The APCu state file's path and the system user names say nothing an agent needs.
        if (!empty($summary['apcu']['state'])) {
            unset($summary['apcu']['state']['path'], $summary['apcu']['state']['users']);
        }
        if ($host !== '' && isset($summary['redis']['message']) && is_string($summary['redis']['message'])) {
            // The failure message names the server; an agent has no need of it.
            $summary['redis']['message'] = str_replace([$host . ':' . $port, $host], __('the Redis server', 'ace-redis-cache'), $summary['redis']['message']);
        }
        return $summary;
    }

    /** Set the same object-layer preference as the settings screen, including legacy mode settings. */
    public static function set_object_cache($input) {
        if (!is_array($input) || !isset($input['enabled']) || !is_bool($input['enabled'])) {
            return new \WP_Error('aceredis_invalid_object_cache', __('Choose enabled or disabled.', 'ace-redis-cache'));
        }
        if (AceRedisCache::is_switched_off()) {
            return new \WP_Error('aceredis_switched_off', __('The cache is switched off in wp-config.php.', 'ace-redis-cache'));
        }
        $settings = (array) SettingsStore::get_settings([]);
        if (!isset($settings['enable_page_cache']) && !isset($settings['enable_object_cache'])) {
            $settings['enable_page_cache'] = ($settings['mode'] ?? 'full') === 'full' ? 1 : 0;
        }
        $wanted = $input['enabled'] ? 1 : 0;
        if (!isset($settings['enable_object_cache']) || (int) $settings['enable_object_cache'] !== $wanted) {
            $settings['enable_object_cache'] = $wanted;
            if (!SettingsStore::update_settings($settings) && SettingsStore::get_settings(null) !== $settings) {
                return new \WP_Error('aceredis_save_failed', __('Could not save the object cache preference.', 'ace-redis-cache'));
            }
        }
        return ['enabled' => $input['enabled']];
    }

    /**
     * @param array|null $input `what`: any of pages, objects, blocks. Empty means all.
     * @return array{flushed:string[],failed:string[],skipped:string[]}|\WP_Error
     */
    public static function run_flush($input = []) {
        $plugin = self::plugin();
        if ($plugin instanceof \WP_Error) {
            return $plugin;
        }
        $what = (is_array($input) && isset($input['what']) && is_array($input['what'])) ? $input['what'] : [];
        $what = array_values(array_intersect(self::LAYERS, array_map('strval', $what)));
        if (!$what) {
            $what = self::LAYERS;
        }
        $flushed = [];
        $failed = [];
        $skipped = [];

        $pages_done = false;
        if (in_array('pages', $what, true)) {
            $manager = $plugin->get_cache_manager();
            if ($manager && $manager->flush_site_pages_after_outage()) {
                do_action('aceredis_cache_cleared', 'pages');
                $flushed[] = 'pages';
                $pages_done = true;
            } else {
                $failed[] = 'pages';
            }
        }
        if (in_array('objects', $what, true)) {
            $cache = $GLOBALS['wp_object_cache'] ?? null;
            if (is_object($cache) && method_exists($cache, 'flush_site')) {
                if ($cache->flush_site()) {
                    $flushed[] = 'objects';
                } else {
                    $failed[] = 'objects';
                }
            } else {
                // The object cache drop-in is not installed: nothing of ours to clear.
                $skipped[] = 'objects';
            }
        }
        if (in_array('blocks', $what, true)) {
            if ($pages_done) {
                // The page flush takes the block HTML with it.
                $flushed[] = 'blocks';
            } else {
                $blocks = BlockCache::instance();
                if (!$blocks) {
                    $skipped[] = 'blocks';
                } elseif ($blocks->flush(true)) {
                    $flushed[] = 'blocks';
                } else {
                    $failed[] = 'blocks';
                }
            }
        }
        if (!$flushed && $failed) {
            return new \WP_Error(
                'aceredis_flush_failed',
                sprintf(
                    /* translators: %s: list of cache layers. */
                    __('Could not flush: %s. Is the cache enabled and Redis reachable?', 'ace-redis-cache'),
                    implode(', ', $failed)
                )
            );
        }
        return ['flushed' => $flushed, 'failed' => $failed, 'skipped' => $skipped];
    }

    /**
     * @param array|null $input `urls`: 1 to 50 URLs or paths on this site.
     * @return array{removed:array<string,int>,total:int}|\WP_Error
     */
    public static function run_purge_url($input = []) {
        $plugin = self::plugin();
        if ($plugin instanceof \WP_Error) {
            return $plugin;
        }
        $urls = self::clean_urls($input);
        if ($urls instanceof \WP_Error) {
            return $urls;
        }
        if (!$plugin->get_cache_manager()) {
            return self::not_running();
        }
        $removed = [];
        $total = 0;
        foreach ($urls as $given => $url) {
            $deleted = (int) $plugin->purge_url($url);
            $removed[$given] = $deleted;
            $total += $deleted;
        }
        return ['removed' => $removed, 'total' => $total];
    }

    /**
     * @param array|null $input `urls`: 1 to 50 URLs or paths on this site.
     * @return array{queued:int,urls:int}|\WP_Error
     */
    public static function run_refresh_urls($input = []) {
        $plugin = self::plugin();
        if ($plugin instanceof \WP_Error) {
            return $plugin;
        }
        $urls = self::clean_urls($input);
        if ($urls instanceof \WP_Error) {
            return $urls;
        }
        $queued = $plugin->refresh_urls(array_values($urls), true);
        if ($queued === false) {
            return new \WP_Error('aceredis_page_cache_off', __('The page cache is not running here.', 'ace-redis-cache'));
        }
        return ['queued' => (int) $queued, 'urls' => count($urls)];
    }

    /**
     * A URL or path on this site as a full URL, or null when it belongs somewhere else.
     * Accepts http and https URLs on the host (and port) of home_url(), and paths that start
     * with a single slash.
     *
     * @param mixed $url
     * @return string|null
     */
    public static function local_url($url) {
        if (!is_string($url)) {
            return null;
        }
        $url = trim($url);
        if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return null;
        }
        $home = wp_parse_url(home_url());
        if (!is_array($home) || empty($home['host'])) {
            return null;
        }
        $origin = strtolower($home['scheme'] ?? 'https') . '://' . strtolower($home['host']) . (isset($home['port']) ? ':' . (int) $home['port'] : '');
        if ($url[0] === '/') {
            // Two slashes would be read as another host.
            return (isset($url[1]) && $url[1] === '/') ? null : $origin . $url;
        }
        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }
        if (strtolower($parts['host']) !== strtolower($home['host']) || ($parts['port'] ?? null) !== ($home['port'] ?? null)) {
            return null;
        }
        return $url;
    }

    /**
     * The `urls` input, checked: what was given => the full URL.
     *
     * @param mixed $input
     * @return array<string,string>|\WP_Error
     */
    public static function clean_urls($input) {
        $urls = (is_array($input) && isset($input['urls']) && is_array($input['urls'])) ? array_values($input['urls']) : [];
        if (!$urls) {
            return new \WP_Error('aceredis_no_urls', __('Give at least one URL.', 'ace-redis-cache'));
        }
        if (count($urls) > self::MAX_URLS) {
            return new \WP_Error(
                'aceredis_too_many_urls',
                /* translators: %d: the most URLs allowed in one call. */
                sprintf(__('No more than %d URLs at a time.', 'ace-redis-cache'), self::MAX_URLS)
            );
        }
        $clean = [];
        foreach ($urls as $url) {
            $local = self::local_url($url);
            if ($local === null) {
                return new \WP_Error(
                    'aceredis_url_not_local',
                    sprintf(
                        /* translators: %s: the URL that was refused. */
                        __('This URL is not on this site: %s', 'ace-redis-cache'),
                        is_scalar($url) ? substr((string) $url, 0, 200) : gettype($url)
                    )
                );
            }
            $clean[trim($url)] = $local;
        }
        return $clean;
    }

    /** @return AceRedisCache|\WP_Error The running plugin, or why the cache cannot be used. */
    private static function plugin() {
        if (AceRedisCache::is_switched_off()) {
            return new \WP_Error('aceredis_switched_off', __('The cache is switched off in wp-config.php.', 'ace-redis-cache'));
        }
        $plugin = function_exists('aceredis_cache') ? aceredis_cache() : null;
        if (!is_object($plugin)) {
            return new \WP_Error('aceredis_not_loaded', __('The cache plugin is not running.', 'ace-redis-cache'));
        }
        return $plugin;
    }

    private static function not_running() {
        return new \WP_Error('aceredis_not_running', __('The cache is not running: it is disabled, or Redis is not reachable.', 'ace-redis-cache'));
    }
}
