<?php
namespace AceMedia\RedisCache;
if (!defined('ABSPATH')) exit;

/**
 * OPcache support: health figures with plain advice, invalidation of changed files after
 * updates, a background warm of the active code, and signed requests so the command line
 * can act on the web server's OPcache (the command line keeps a separate one).
 *
 * Nothing here changes behaviour unless the `enable_opcache_helpers` setting is on.
 */
class OpcacheHelper {

    const REST_NAMESPACE = 'ace-redis-cache/v1';
    const WARM_HOOK = 'aceredis_opcache_warm';
    const WARM_STATE = 'aceredis_opcache_warm_state';
    const SIGNATURE_TTL = 60;
    const MAX_WARM_FILE_BYTES = 1048576;

    public static function invalidate_private_scripts() {
        if (!defined('WP_CONTENT_DIR') || !function_exists('opcache_get_status') || !function_exists('opcache_invalidate')) return false;
        $root = realpath(WP_CONTENT_DIR);
        if (!$root) return false;
        $status = opcache_get_status(true);
        if (!is_array($status)) return false;
        $ok = true;
        foreach (array_keys($status['scripts'] ?? []) as $file) {
            $path = realpath($file);
            // Resolved paths exclude symlinked shared plugins and WordPress core.
            if ($path && strpos($path, $root . DIRECTORY_SEPARATOR) === 0) {
                $ok = opcache_invalidate($path, true) && $ok;
            }
        }
        return $ok;
    }

    /* ---------------------------------------------------------------------
     * Seams. Each wraps one outside dependency so the logic can be tested
     * without WordPress and without touching the real OPcache.
     * ------------------------------------------------------------------- */

    /** @return array<string,mixed> The plugin settings. */
    protected static function settings() {
        $settings = SettingsStore::get_settings([]);
        return is_array($settings) ? $settings : [];
    }

    /** @return bool Whether the OPcache helpers setting is on. */
    public static function helpers_enabled() {
        $settings = static::settings();
        return !empty($settings['enable_opcache_helpers']);
    }

    /** @return int Current Unix time. */
    protected static function now() {
        return time();
    }

    /** @return string The secret used to sign requests from the command line. */
    protected static function secret() {
        return function_exists('wp_salt') ? (string) wp_salt('auth') : '';
    }

    /** @return bool Whether this process is the command line, which has its own OPcache. */
    protected static function is_cli() {
        return (defined('WP_CLI') && WP_CLI) || PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';
    }

    /** @return string[] Real paths this site owns: the content directory and the WordPress root. */
    protected static function site_roots() {
        $roots = [];
        foreach ([defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : '', defined('ABSPATH') ? ABSPATH : ''] as $dir) {
            $real = $dir !== '' ? realpath($dir) : false;
            if ($real) {
                $roots[] = rtrim($real, '/\\');
            }
        }
        return array_values(array_unique($roots));
    }

    /** @return string[] Paths of every script OPcache holds. */
    protected static function cached_script_paths() {
        if (!function_exists('opcache_get_status')) {
            return [];
        }
        $status = @opcache_get_status(true);
        return is_array($status) && !empty($status['scripts']) && is_array($status['scripts']) ? array_keys($status['scripts']) : [];
    }

    /** @return bool Whether one script was invalidated. */
    protected static function invalidate_script($path) {
        return function_exists('opcache_invalidate') ? (bool) @opcache_invalidate($path, true) : false;
    }

    /** @return bool Whether a script is already compiled and cached. */
    protected static function is_cached($file) {
        return function_exists('opcache_is_script_cached') ? (bool) @opcache_is_script_cached($file) : false;
    }

    /** @return bool Whether the file was compiled into the cache. */
    protected static function compile($file) {
        if (!function_exists('opcache_compile_file')) {
            return false;
        }
        try {
            return (bool) @opcache_compile_file($file);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Prime the configured hot files once each and return the names compiled by this call. */
    public static function prime_hot_files() {
        if (!function_exists('opcache_compile_file')) {
            return [];
        }
        $files = apply_filters('aceredis_opcache_prime_files', [
            ABSPATH . 'index.php',
            get_stylesheet_directory() . '/functions.php',
            get_template_directory() . '/functions.php',
        ]);
        $seen = array_fill_keys(get_included_files(), true);
        $compiled = [];
        foreach ($files as $candidate) {
            $file = is_string($candidate) && $candidate !== '' ? realpath($candidate) : false;
            if (!$file || isset($seen[$file]) || !is_file($file)) {
                continue;
            }
            $seen[$file] = true;
            if (!static::is_cached($file) && static::compile($file)) {
                $compiled[] = basename($file);
            }
        }
        return $compiled;
    }

    /** @return bool Whether this process can compile files into a cache worth filling. */
    protected static function can_warm() {
        if (!function_exists('opcache_compile_file') || !function_exists('opcache_get_status')) {
            return false;
        }
        $status = @opcache_get_status(false);
        return is_array($status) && !empty($status['opcache_enabled']) && empty($status['cache_full']);
    }

    /** @return string The plugins directory. */
    protected static function plugin_root() {
        return defined('WP_PLUGIN_DIR') ? rtrim(WP_PLUGIN_DIR, '/\\') : '';
    }

    /** @return string The directory that holds the named theme. */
    protected static function theme_root($slug) {
        return function_exists('get_theme_root') ? rtrim((string) get_theme_root($slug), '/\\') : '';
    }

    /** @return string The WordPress root, without a trailing slash. */
    protected static function core_root() {
        return defined('ABSPATH') ? rtrim(ABSPATH, '/\\') : '';
    }

    /** @return string The languages directory. */
    protected static function language_root() {
        return defined('WP_LANG_DIR') ? rtrim(WP_LANG_DIR, '/\\') : '';
    }

    /**
     * Directories and single files that hold the code this site is running: the active
     * theme, its parent, and every active plugin including network-active ones.
     *
     * @return string[]
     */
    protected static function warm_roots() {
        $roots = [];
        if (function_exists('get_stylesheet_directory')) {
            $roots[] = (string) get_stylesheet_directory();
        }
        if (function_exists('get_template_directory')) {
            $roots[] = (string) get_template_directory();
        }
        $plugins = function_exists('get_option') ? (array) get_option('active_plugins', []) : [];
        if (function_exists('is_multisite') && is_multisite() && function_exists('get_site_option')) {
            $plugins = array_merge($plugins, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }
        foreach (array_unique($plugins) as $plugin) {
            $path = static::plugin_path($plugin);
            if ($path !== '') {
                $roots[] = $path;
            }
        }
        return array_values(array_unique(array_filter($roots)));
    }

    /** @return int Most files a warm will look at. */
    protected static function warm_max_files() {
        $max = function_exists('apply_filters') ? (int) apply_filters('aceredis_opcache_warm_max_files', 5000) : 5000;
        return $max > 0 ? $max : 5000;
    }

    /* ---------------------------------------------------------------------
     * Health
     * ------------------------------------------------------------------- */

    /**
     * OPcache figures and plain advice.
     *
     * @param array|false|null $status Result of opcache_get_status(false); null reads it live.
     * @param array|null       $ini    Ini directives keyed by name; null reads them live.
     * @return array<string,mixed>
     */
    public static function health($status = null, $ini = null) {
        $live = $status === null;
        $available = $live ? function_exists('opcache_get_status') : true;
        if ($live && $available) {
            $status = @opcache_get_status(false);
        }
        if (!is_array($ini)) {
            $ini = [];
            foreach (['enable', 'restrict_api', 'validate_timestamps', 'revalidate_freq', 'memory_consumption', 'max_accelerated_files', 'interned_strings_buffer', 'max_wasted_percentage'] as $name) {
                $ini['opcache.' . $name] = ini_get('opcache.' . $name);
            }
        }
        $restrict = isset($ini['opcache.restrict_api']) ? (string) $ini['opcache.restrict_api'] : '';
        $validate = !isset($ini['opcache.validate_timestamps']) || $ini['opcache.validate_timestamps'] === false || self::ini_on($ini['opcache.validate_timestamps']);

        $out = [
            'available' => (bool) $available,
            'enabled' => false,
            'restricted' => false,
            'cache_full' => false,
            'memory' => ['used' => 0, 'free' => 0, 'wasted' => 0, 'total' => 0, 'used_percent' => 0.0, 'free_percent' => 0.0, 'wasted_percent' => 0.0],
            'scripts' => ['cached' => 0, 'keys' => 0, 'max' => 0, 'percent' => 0.0],
            'interned' => ['used' => 0, 'free' => 0, 'total' => 0, 'percent' => 0.0, 'strings' => 0],
            'hit_rate' => 0.0,
            'hits' => 0,
            'misses' => 0,
            'restarts' => ['oom' => 0, 'hash' => 0, 'manual' => 0],
            'validate_timestamps' => (bool) $validate,
            'revalidate_freq' => (int) ($ini['opcache.revalidate_freq'] ?? 0),
            'needs_flush_after_changes' => !$validate,
            'jit' => ['enabled' => false, 'buffer_size' => 0],
            'advice' => [],
        ];

        if (!$available) {
            $out['advice'][] = self::advise('recommended', __('OPcache is not installed, so PHP compiles every file on every request. Ask your host to enable the OPcache extension.', 'ace-redis-cache'));
            return $out;
        }
        if (!is_array($status)) {
            if ($restrict !== '') {
                $out['restricted'] = true;
                $out['advice'][] = self::advise('recommended', __('OPcache figures are hidden from this site because opcache.restrict_api is set. Flush and warm cannot work until this site\'s path is allowed by that setting.', 'ace-redis-cache'));
            } else {
                $out['advice'][] = self::advise('recommended', __('OPcache is installed but switched off, so PHP compiles every file on every request. Set opcache.enable to 1 in php.ini.', 'ace-redis-cache'));
            }
            return $out;
        }
        if (empty($status['opcache_enabled'])) {
            $out['advice'][] = self::advise('recommended', __('OPcache is installed but switched off, so PHP compiles every file on every request. Set opcache.enable to 1 in php.ini.', 'ace-redis-cache'));
            return $out;
        }

        $out['enabled'] = true;
        $out['cache_full'] = !empty($status['cache_full']);

        $memory = (array) ($status['memory_usage'] ?? []);
        $used = (int) ($memory['used_memory'] ?? 0);
        $free = (int) ($memory['free_memory'] ?? 0);
        $wasted = (int) ($memory['wasted_memory'] ?? 0);
        $total = $used + $free + $wasted;
        $out['memory'] = [
            'used' => $used,
            'free' => $free,
            'wasted' => $wasted,
            'total' => $total,
            'used_percent' => self::percent($used, $total),
            'free_percent' => self::percent($free, $total),
            'wasted_percent' => self::percent($wasted, $total),
        ];

        $stats = (array) ($status['opcache_statistics'] ?? []);
        $cached = (int) ($stats['num_cached_scripts'] ?? 0);
        $keys = (int) ($stats['num_cached_keys'] ?? 0);
        $max = (int) ($stats['max_cached_keys'] ?? 0);
        $out['scripts'] = ['cached' => $cached, 'keys' => $keys, 'max' => $max, 'percent' => self::percent(max($cached, $keys), $max)];

        $strings = (array) ($status['interned_strings_usage'] ?? []);
        $s_used = (int) ($strings['used_memory'] ?? 0);
        $s_free = (int) ($strings['free_memory'] ?? 0);
        $s_total = (int) ($strings['buffer_size'] ?? ($s_used + $s_free));
        $out['interned'] = ['used' => $s_used, 'free' => $s_free, 'total' => $s_total, 'percent' => self::percent($s_used, $s_total), 'strings' => (int) ($strings['number_of_strings'] ?? 0)];

        $out['hits'] = (int) ($stats['hits'] ?? 0);
        $out['misses'] = (int) ($stats['misses'] ?? 0);
        $out['hit_rate'] = round((float) ($stats['opcache_hit_rate'] ?? 0), 2);
        $out['restarts'] = [
            'oom' => (int) ($stats['oom_restarts'] ?? 0),
            'hash' => (int) ($stats['hash_restarts'] ?? 0),
            'manual' => (int) ($stats['manual_restarts'] ?? 0),
        ];

        $jit = (array) ($status['jit'] ?? []);
        $out['jit'] = ['enabled' => !empty($jit['enabled']) && !empty($jit['on']), 'buffer_size' => (int) ($jit['buffer_size'] ?? 0)];

        $out['advice'] = self::advice_for($out, $ini);
        return $out;
    }

    /**
     * Turn the figures into advice. Each item names the ini setting to change.
     *
     * @param array $h   Figures from health().
     * @param array $ini Ini directives.
     * @return array<int,array{level:string,message:string}>
     */
    private static function advice_for(array $h, array $ini) {
        $advice = [];
        $megabytes = (int) ($ini['opcache.memory_consumption'] ?? 0);
        if ($megabytes > 4096) {
            $megabytes = (int) round($megabytes / 1048576); // Some builds report bytes.
        }
        if ($megabytes <= 0 && $h['memory']['total'] > 0) {
            $megabytes = (int) round($h['memory']['total'] / 1048576);
        }

        if ($h['cache_full'] && $h['scripts']['max'] > 0 && $h['scripts']['percent'] >= 100) {
            $memory_full = false;
        } else {
            $memory_full = $h['cache_full'];
        }
        if ($memory_full || $h['restarts']['oom'] > 0 || ($h['memory']['total'] > 0 && $h['memory']['free_percent'] < 5)) {
            /* translators: 1: current size in megabytes, 2: suggested size in megabytes */
            $advice[] = self::advise('critical', sprintf(__('OPcache memory is full or has run out, so PHP is recompiling files that do not fit. Raise opcache.memory_consumption from %1$d to at least %2$d and restart PHP.', 'ace-redis-cache'), $megabytes, max(128, $megabytes * 2)));
        } elseif ($h['memory']['total'] > 0 && $h['memory']['free_percent'] < 15) {
            /* translators: 1: free memory percentage, 2: current size in megabytes */
            $advice[] = self::advise('recommended', sprintf(__('Only %1$s%% of OPcache memory is free. Raise opcache.memory_consumption (now %2$d) before it fills up.', 'ace-redis-cache'), $h['memory']['free_percent'], $megabytes));
        }

        if ($h['scripts']['max'] > 0 && ($h['scripts']['percent'] >= 100 || $h['restarts']['hash'] > 0)) {
            /* translators: %d: current key limit */
            $advice[] = self::advise('critical', sprintf(__('The file limit has been reached (%d keys), so some files are never cached. Raise opcache.max_accelerated_files and restart PHP.', 'ace-redis-cache'), $h['scripts']['max']));
        } elseif ($h['scripts']['max'] > 0 && $h['scripts']['percent'] >= 85) {
            /* translators: 1: percentage of the limit in use, 2: current key limit */
            $advice[] = self::advise('recommended', sprintf(__('%1$s%% of the file limit is in use (%2$d keys). Raise opcache.max_accelerated_files before it is reached.', 'ace-redis-cache'), $h['scripts']['percent'], $h['scripts']['max']));
        }

        if ($h['memory']['total'] > 0 && $h['memory']['wasted_percent'] >= 10) {
            /* translators: %s: wasted memory percentage */
            $advice[] = self::advise('recommended', sprintf(__('%s%% of OPcache memory is wasted on old copies of changed files. Restart PHP to reclaim it, or lower opcache.max_wasted_percentage so it restarts itself sooner.', 'ace-redis-cache'), $h['memory']['wasted_percent']));
        }

        if ($h['interned']['total'] > 0 && $h['interned']['percent'] >= 90) {
            /* translators: %s: percentage of the buffer in use */
            $advice[] = self::advise('recommended', sprintf(__('The interned strings buffer is %s%% full, which makes every cached file take more memory. Raise opcache.interned_strings_buffer (16 or 32 suits most sites).', 'ace-redis-cache'), $h['interned']['percent']));
        }

        if (($h['hits'] + $h['misses']) >= 1000 && $h['hit_rate'] < 90) {
            /* translators: %s: hit rate percentage */
            $advice[] = self::advise('recommended', sprintf(__('The hit rate is %s%%, which is low. Files are being compiled more often than they are reused; check the memory and file limit above, and opcache.revalidate_freq.', 'ace-redis-cache'), $h['hit_rate']));
        }

        if (!$advice) {
            $advice[] = self::advise('good', __('OPcache has room for memory, files and strings. No change needed.', 'ace-redis-cache'));
        }
        if (!$h['validate_timestamps']) {
            $advice[] = self::advise('good', __('opcache.validate_timestamps is off, which is the fastest setting. Code changes only take effect after a flush, so flush after every deploy or update.', 'ace-redis-cache'));
        }
        return $advice;
    }

    private static function advise($level, $message) {
        return ['level' => $level, 'message' => $message];
    }

    private static function percent($part, $whole) {
        return $whole > 0 ? round($part / $whole * 100, 1) : 0.0;
    }

    private static function ini_on($value) {
        if (is_bool($value)) {
            return $value;
        }
        return in_array(strtolower(trim((string) $value)), ['1', 'on', 'yes', 'true'], true);
    }

    /* ---------------------------------------------------------------------
     * Invalidation
     * ------------------------------------------------------------------- */

    /**
     * Resolve a path, including one whose last parts no longer exist (an update removes
     * files before this runs), by resolving the deepest part that does exist.
     *
     * @param string $path
     * @return string Resolved path without a trailing slash, or '' when it cannot be resolved.
     */
    private static function resolve($path) {
        $path = rtrim(str_replace('\\', '/', (string) $path), '/');
        if ($path === '' || strpos($path, "\0") !== false) {
            return '';
        }
        $tail = [];
        $probe = $path;
        while ($probe !== '' && $probe !== '.' && $probe !== '/') {
            $real = realpath($probe);
            if ($real !== false) {
                foreach (array_reverse($tail) as $part) {
                    if ($part === '..' || $part === '.' || $part === '') {
                        return '';
                    }
                    $real .= DIRECTORY_SEPARATOR . $part;
                }
                return rtrim($real, '/\\');
            }
            $tail[] = basename($probe);
            $parent = dirname($probe);
            if ($parent === $probe) {
                break;
            }
            $probe = $parent;
        }
        return '';
    }

    /** @return bool Whether a resolved path is one of the roots or sits inside one. */
    private static function inside($path, array $roots) {
        foreach ($roots as $root) {
            if ($path === $root || strpos($path, $root . DIRECTORY_SEPARATOR) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Invalidate every cached script under the given directories or files. A path only
     * counts when its real location is inside this site, so a symlink to shared code or to
     * another site is never followed out.
     *
     * @param string[] $paths Directories or files.
     * @return int Number of scripts invalidated.
     */
    public static function invalidate_paths(array $paths) {
        $roots = static::site_roots();
        if (!$roots) {
            return 0;
        }
        $targets = [];
        foreach ($paths as $path) {
            if (!is_string($path) || $path === '') {
                continue;
            }
            $real = self::resolve($path);
            if ($real !== '' && self::inside($real, $roots)) {
                $targets[$real] = true;
            }
        }
        if (!$targets) {
            return 0;
        }
        $targets = array_keys($targets);
        $count = 0;
        foreach (static::cached_script_paths() as $script) {
            $real = realpath($script);
            $real = $real !== false ? $real : (string) $script;
            if (!self::inside($real, $roots) || !self::inside($real, $targets)) {
                continue;
            }
            if (static::invalidate_script($real)) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Where an active or updated plugin lives: its directory, or the file for a single-file plugin.
     *
     * @param string $plugin Plugin basename such as "folder/file.php".
     * @return string
     */
    protected static function plugin_path($plugin) {
        $root = static::plugin_root();
        $plugin = trim(str_replace('\\', '/', (string) $plugin), '/');
        if ($root === '' || $plugin === '' || strpos($plugin, '..') !== false) {
            return '';
        }
        $slash = strpos($plugin, '/');
        return $root . '/' . ($slash === false ? $plugin : substr($plugin, 0, $slash));
    }

    /**
     * Work out which paths an update touched.
     *
     * @param array $hook_extra Second argument of the upgrader_process_complete action.
     * @return string[] Directories and files to invalidate.
     */
    public static function paths_from_hook_extra($hook_extra) {
        if (!is_array($hook_extra)) {
            return [];
        }
        $type = isset($hook_extra['type']) ? (string) $hook_extra['type'] : '';
        $paths = [];
        if ($type === 'plugin') {
            $plugins = isset($hook_extra['plugins']) && is_array($hook_extra['plugins']) ? $hook_extra['plugins'] : [];
            if (!empty($hook_extra['plugin']) && is_string($hook_extra['plugin'])) {
                $plugins[] = $hook_extra['plugin'];
            }
            foreach ($plugins as $plugin) {
                $path = is_string($plugin) ? static::plugin_path($plugin) : '';
                if ($path !== '') {
                    $paths[] = $path;
                }
            }
        } elseif ($type === 'theme') {
            $themes = isset($hook_extra['themes']) && is_array($hook_extra['themes']) ? $hook_extra['themes'] : [];
            if (!empty($hook_extra['theme']) && is_string($hook_extra['theme'])) {
                $themes[] = $hook_extra['theme'];
            }
            foreach ($themes as $theme) {
                if (!is_string($theme) || $theme === '' || strpos($theme, '..') !== false) {
                    continue;
                }
                $theme = trim(str_replace('\\', '/', $theme), '/');
                $root = static::theme_root($theme);
                if ($root !== '' && $theme !== '') {
                    $paths[] = $root . '/' . $theme;
                }
            }
        } elseif ($type === 'core') {
            $root = static::core_root();
            if ($root !== '' && !is_link($root)) {
                $real_root = realpath($root);
                foreach (['wp-admin', 'wp-includes'] as $dir) {
                    $path = $root . '/' . $dir;
                    $real = realpath($path);
                    // A shared copy of WordPress is linked in; only a real directory here is this site's own.
                    if ($real_root && $real && is_dir($path) && !is_link($path) && strpos($real, $real_root . DIRECTORY_SEPARATOR) === 0) {
                        $paths[] = $path;
                    }
                }
                if ($paths) {
                    foreach ((array) glob($root . '/*.php') as $file) {
                        if (is_string($file) && !is_link($file)) {
                            $paths[] = $file;
                        }
                    }
                }
            }
        } elseif ($type === 'translation') {
            // Translations are stored as PHP files too.
            $root = static::language_root();
            if ($root !== '') {
                $paths[] = $root;
            }
        }
        return array_values(array_unique($paths));
    }

    /**
     * After a plugin, theme, core or translation update: invalidate the files that changed.
     * Hook: add_action('upgrader_process_complete', [OpcacheHelper::class, 'on_upgrader_complete'], 10, 2).
     *
     * @param mixed $upgrader   The upgrader (unused).
     * @param mixed $hook_extra What was updated.
     * @return int Number of scripts invalidated in this process.
     */
    public static function on_upgrader_complete($upgrader, $hook_extra) {
        if (!static::helpers_enabled()) {
            return 0;
        }
        $paths = static::paths_from_hook_extra($hook_extra);
        if (!$paths) {
            return 0;
        }
        $count = 0;
        if (static::is_cli()) {
            // An update run from the command line cannot reach the web server's cache from here.
            $reply = static::remote('invalidate', ['paths' => $paths]);
            if (empty($reply['ok'])) {
                Logger::trace('OPcache: could not ask the web server to invalidate updated files: ' . ($reply['message'] ?? ''));
            } else {
                $count = (int) ($reply['data']['invalidated'] ?? 0);
            }
        } else {
            $count = static::invalidate_paths($paths);
        }
        Logger::trace('OPcache: invalidated ' . $count . ' scripts after an update');
        if (function_exists('apply_filters') && apply_filters('aceredis_opcache_warm_after_update', true, $hook_extra)) {
            static::schedule_warm(true);
        }
        return $count;
    }

    /* ---------------------------------------------------------------------
     * Warm
     * ------------------------------------------------------------------- */

    /**
     * PHP files of the active theme, parent theme and active plugins, without tests,
     * node_modules or very large files.
     *
     * @return string[]
     */
    public static function warm_file_list() {
        $max = static::warm_max_files();
        $files = [];
        foreach (static::warm_roots() as $root) {
            if (count($files) >= $max) {
                break;
            }
            $root = rtrim((string) $root, '/\\');
            if ($root === '') {
                continue;
            }
            if (is_file($root)) {
                if (self::warmable($root)) {
                    $files[$root] = true;
                }
                continue;
            }
            if (!is_dir($root) || !is_readable($root)) {
                continue;
            }
            try {
                $filter = new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                    function ($current) {
                        if ($current->isDir()) {
                            $name = strtolower($current->getFilename());
                            return !in_array($name, ['tests', 'test', 'node_modules', '.git', 'phpunit', 'test-suite'], true) && !$current->isLink();
                        }
                        return true;
                    }
                );
                $found = [];
                foreach (new \RecursiveIteratorIterator($filter, \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD) as $file) {
                    $path = $file->getPathname();
                    if (self::warmable($path)) {
                        $found[] = $path;
                    }
                }
            } catch (\Throwable $e) {
                continue;
            }
            sort($found, SORT_STRING);
            foreach ($found as $path) {
                if (count($files) >= $max) {
                    break;
                }
                $files[$path] = true;
            }
        }
        return array_keys($files);
    }

    private static function warmable($path) {
        if (strtolower(substr($path, -4)) !== '.php' || !is_file($path) || !is_readable($path)) {
            return false;
        }
        $size = @filesize($path);
        return $size !== false && $size > 0 && $size <= self::MAX_WARM_FILE_BYTES;
    }

    /**
     * Compile a slice of the warm list. Files already cached are skipped.
     *
     * @param int $offset    Where in the list to start.
     * @param int $limit     Most files to look at.
     * @param int $budget_ms Stop once this much time has passed.
     * @return array{compiled:int,skipped:int,failed:int,next_offset:int,total:int,done:bool}
     */
    public static function warm_batch($offset, $limit = 100, $budget_ms = 400) {
        $files = static::warm_file_list();
        $total = count($files);
        $offset = max(0, (int) $offset);
        $limit = max(1, (int) $limit);
        $out = ['compiled' => 0, 'skipped' => 0, 'failed' => 0, 'next_offset' => $offset, 'total' => $total, 'done' => false];
        if ($offset >= $total || !static::can_warm()) {
            $out['next_offset'] = $offset >= $total ? $total : $offset;
            $out['done'] = true;
            return $out;
        }
        $included = array_flip(get_included_files());
        $start = microtime(true);
        $end = min($total, $offset + $limit);
        for ($i = $offset; $i < $end; $i++) {
            if ($i > $offset && (microtime(true) - $start) * 1000 >= $budget_ms) {
                break;
            }
            $file = $files[$i];
            // A file this request has already loaded is cached; compiling it again could redeclare its functions.
            if (isset($included[$file]) || static::is_cached($file)) {
                $out['skipped']++;
            } elseif (static::compile($file)) {
                $out['compiled']++;
            } else {
                $out['failed']++;
            }
            $out['next_offset'] = $i + 1;
        }
        $out['done'] = $out['next_offset'] >= $total;
        return $out;
    }

    /** @return array<string,mixed> Progress of the current or last warm. */
    public static function warm_state() {
        $state = function_exists('get_transient') ? get_transient(self::WARM_STATE) : false;
        return is_array($state) ? $state : [];
    }

    private static function save_warm_state(array $state) {
        if (function_exists('set_transient')) {
            set_transient(self::WARM_STATE, $state, 3600);
        }
    }

    /**
     * Queue a background warm. A warm already under way carries on unless $restart is true.
     *
     * @param bool $restart Start again from the first file.
     * @return bool Whether a warm is queued.
     */
    public static function schedule_warm($restart = false) {
        if (!static::helpers_enabled() || !function_exists('wp_schedule_single_event')) {
            return false;
        }
        $state = static::warm_state();
        if ($restart || !$state || !empty($state['done'])) {
            $now = static::now();
            self::save_warm_state(['offset' => 0, 'compiled' => 0, 'skipped' => 0, 'failed' => 0, 'total' => 0, 'started' => $now, 'updated' => $now, 'done' => false]);
        }
        if (!wp_next_scheduled(self::WARM_HOOK)) {
            wp_schedule_single_event(static::now() + 5, self::WARM_HOOK);
        }
        return true;
    }

    /**
     * Run one batch of the warm in this process and record the progress.
     *
     * @param int $budget_ms Time allowed.
     * @return array<string,mixed> The warm state afterwards.
     */
    public static function advance_warm($budget_ms = 400) {
        $state = static::warm_state();
        if (!$state || !empty($state['done'])) {
            $now = static::now();
            $state = ['offset' => 0, 'compiled' => 0, 'skipped' => 0, 'failed' => 0, 'total' => 0, 'started' => $now, 'updated' => $now, 'done' => false];
        }
        $batch = static::warm_batch((int) ($state['offset'] ?? 0), 100, $budget_ms);
        $state['offset'] = $batch['next_offset'];
        $state['compiled'] = (int) ($state['compiled'] ?? 0) + $batch['compiled'];
        $state['skipped'] = (int) ($state['skipped'] ?? 0) + $batch['skipped'];
        $state['failed'] = (int) ($state['failed'] ?? 0) + $batch['failed'];
        $state['total'] = $batch['total'];
        $state['updated'] = static::now();
        $state['done'] = $batch['done'];
        self::save_warm_state($state);
        return $state;
    }

    /**
     * Cron callback: run batches, then queue the next run until the list is finished.
     * Hook: add_action('aceredis_opcache_warm', [OpcacheHelper::class, 'run_warm_cron']).
     */
    public static function run_warm_cron() {
        if (!static::helpers_enabled()) {
            if (function_exists('delete_transient')) {
                delete_transient(self::WARM_STATE);
            }
            return;
        }
        $state = static::warm_state();
        if ($state && !empty($state['done'])) {
            return;
        }
        if (static::is_cli()) {
            // Cron run from the command line would fill the wrong cache, so ask the web server for a batch.
            $reply = static::remote('warm', ['background' => 0]);
            if (empty($reply['ok'])) {
                Logger::trace('OPcache: warm could not reach the web server: ' . ($reply['message'] ?? ''));
                return;
            }
            $done = !empty($reply['data']['done']);
        } else {
            $budget = function_exists('apply_filters') ? (int) apply_filters('aceredis_opcache_warm_cron_budget_ms', 2000) : 2000;
            $start = microtime(true);
            do {
                $state = static::advance_warm(400);
                $done = !empty($state['done']);
            } while (!$done && (microtime(true) - $start) * 1000 < $budget);
        }
        if (!$done && function_exists('wp_schedule_single_event') && !wp_next_scheduled(self::WARM_HOOK)) {
            wp_schedule_single_event(static::now() + 10, self::WARM_HOOK);
        }
    }

    /* ---------------------------------------------------------------------
     * Signed requests from the command line to the web server
     * ------------------------------------------------------------------- */

    /**
     * Sign an action. The signature covers the action, its expiry and the payload.
     *
     * @param string $action  status, flush, warm or invalidate.
     * @param int    $expires Unix time after which the signature is refused.
     * @param string $payload Raw payload string sent with the request.
     * @return string Hex signature, or '' when no secret is available.
     */
    public static function sign_request($action, $expires, $payload = '') {
        $secret = static::secret();
        if ($secret === '') {
            return '';
        }
        return hash_hmac('sha256', 'aceredis-opcache|' . (string) $action . '|' . (int) $expires . '|' . hash('sha256', (string) $payload), $secret);
    }

    /**
     * Check a signature. It must match, must not have expired, and must not claim a life
     * longer than 60 seconds.
     *
     * @return bool
     */
    public static function verify_request($action, $expires, $signature, $payload = '') {
        if (!is_string($signature) || $signature === '' || !is_scalar($action) || !is_numeric($expires)) {
            return false;
        }
        $expires = (int) $expires;
        $now = static::now();
        if ($expires < $now || $expires > $now + self::SIGNATURE_TTL) {
            return false;
        }
        $expected = static::sign_request((string) $action, $expires, (string) $payload);
        return $expected !== '' && hash_equals($expected, $signature);
    }

    /**
     * Register the REST routes.
     *
     * @param string        $namespace  REST namespace, for example "ace-redis-cache/v1".
     * @param callable|null $permission Permission callback for the admin routes.
     */
    public static function register_routes($namespace = self::REST_NAMESPACE, $permission = null) {
        if (!is_callable($permission)) {
            $permission = function () {
                return current_user_can(is_multisite() && is_plugin_active_for_network(plugin_basename(ACEREDIS_CACHE_PLUGIN_FILE)) ? 'manage_network_options' : 'manage_options');
            };
        }
        // No capability check here on purpose: the caller is the command line on this server,
        // which has no logged-in user. The HMAC signature made with this site's secret salt is
        // the authentication, and handle_remote() refuses anything that does not verify.
        register_rest_route($namespace, '/opcache/remote', [
            'methods' => 'POST',
            'callback' => [__CLASS__, 'handle_remote'],
            'permission_callback' => '__return_true',
            'args' => [
                'action' => ['required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_key'],
                'expires' => ['required' => true, 'type' => 'integer', 'sanitize_callback' => 'absint'],
                'signature' => ['required' => true, 'type' => 'string'],
                'payload' => ['required' => false, 'type' => 'string'],
            ],
        ]);
        register_rest_route($namespace, '/opcache/health', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'rest_health'],
            'permission_callback' => $permission,
        ]);
        register_rest_route($namespace, '/opcache/warm', [
            'methods' => 'POST',
            'callback' => [__CLASS__, 'rest_warm'],
            'permission_callback' => $permission,
        ]);
    }

    /** GET /opcache/health for administrators. */
    public static function rest_health($request) {
        if (!static::helpers_enabled()) {
            return new \WP_REST_Response(['success' => false, 'message' => __('OPcache helpers are switched off.', 'ace-redis-cache')], 400);
        }
        return new \WP_REST_Response(['success' => true, 'data' => static::health(), 'warm' => static::warm_state()], 200);
    }

    /** POST /opcache/warm for administrators: queue the warm and run one batch now. */
    public static function rest_warm($request) {
        if (!static::helpers_enabled()) {
            return new \WP_REST_Response(['success' => false, 'message' => __('OPcache helpers are switched off.', 'ace-redis-cache')], 400);
        }
        static::schedule_warm(false);
        return new \WP_REST_Response(['success' => true, 'warm' => static::advance_warm(400)], 200);
    }

    /**
     * POST /opcache/remote: status, flush, warm or invalidate, asked for by the command line.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public static function handle_remote($request) {
        $action = (string) $request->get_param('action');
        $expires = $request->get_param('expires');
        $signature = (string) $request->get_param('signature');
        $payload = $request->get_param('payload');
        $payload = is_string($payload) ? $payload : '';

        if (!in_array($action, ['status', 'flush', 'warm', 'invalidate'], true) || !static::verify_request($action, $expires, $signature, $payload)) {
            return new \WP_REST_Response(['success' => false, 'message' => 'Signature refused.'], 403);
        }
        // Each signature works once, so a copied request cannot be sent again.
        $seen = 'aceredis_opcache_sig_' . md5($signature);
        if (get_transient($seen)) {
            return new \WP_REST_Response(['success' => false, 'message' => 'Signature refused.'], 403);
        }
        set_transient($seen, 1, self::SIGNATURE_TTL * 2);

        if (!static::helpers_enabled()) {
            return new \WP_REST_Response(['success' => false, 'message' => 'OPcache helpers are switched off.'], 400);
        }
        $data = json_decode($payload, true);
        $data = is_array($data) ? $data : [];

        if ($action === 'status') {
            return new \WP_REST_Response(['success' => true, 'action' => $action, 'data' => ['health' => static::health(), 'warm' => static::warm_state()]], 200);
        }
        if ($action === 'flush') {
            $ok = (bool) static::invalidate_private_scripts();
            return new \WP_REST_Response(['success' => $ok, 'action' => $action, 'message' => $ok ? 'Site scripts invalidated.' : 'OPcache is not available to the web server.'], $ok ? 200 : 500);
        }
        if ($action === 'invalidate') {
            $paths = isset($data['paths']) && is_array($data['paths']) ? array_filter($data['paths'], 'is_string') : [];
            return new \WP_REST_Response(['success' => true, 'action' => $action, 'data' => ['invalidated' => static::invalidate_paths($paths)]], 200);
        }
        // warm
        if (!isset($data['background']) || !empty($data['background'])) {
            static::schedule_warm(!empty($data['restart']));
        }
        return new \WP_REST_Response(['success' => true, 'action' => $action, 'data' => static::advance_warm(1000)], 200);
    }

    /**
     * Send a signed action to this site's own web server.
     *
     * @param string $action
     * @param array  $payload
     * @return array{ok:bool,message:string,data:array}
     */
    protected static function remote($action, array $payload = []) {
        $payload['nonce'] = bin2hex(random_bytes(8)); // Makes every signature different.
        $body = function_exists('wp_json_encode') ? wp_json_encode($payload) : json_encode($payload);
        $expires = static::now() + self::SIGNATURE_TTL;
        $signature = static::sign_request($action, $expires, $body);
        if ($signature === '') {
            return ['ok' => false, 'message' => 'No secret salt is available to sign the request.', 'data' => []];
        }
        $url = apply_filters('aceredis_opcache_remote_url', rest_url(self::REST_NAMESPACE . '/opcache/remote'));
        $response = wp_remote_post($url, [
            'timeout' => 15,
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter for requests a site makes to itself.
            'sslverify' => apply_filters('https_local_ssl_verify', false),
            'body' => ['action' => $action, 'expires' => $expires, 'signature' => $signature, 'payload' => $body],
        ]);
        if (is_wp_error($response)) {
            return ['ok' => false, 'message' => $response->get_error_message(), 'data' => []];
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $json = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($json)) {
            return ['ok' => false, 'message' => 'The web server answered with HTTP ' . $code . ' and no readable reply.', 'data' => []];
        }
        $message = isset($json['message']) ? (string) $json['message'] : '';
        if ($code !== 200 || empty($json['success'])) {
            return ['ok' => false, 'message' => $message !== '' ? $message : 'The web server answered with HTTP ' . $code . '.', 'data' => []];
        }
        return ['ok' => true, 'message' => $message, 'data' => isset($json['data']) && is_array($json['data']) ? $json['data'] : []];
    }

    /* ---------------------------------------------------------------------
     * WP-CLI
     * ------------------------------------------------------------------- */

    /**
     * Inspect, flush or warm the web server's OPcache.
     *
     * The command line keeps its own OPcache, separate from the one that serves the site,
     * so each action is sent to this site's web server as a signed request.
     *
     * ## OPTIONS
     *
     * <action>
     * : What to do.
     * ---
     * options:
     *   - status
     *   - flush
     *   - warm
     * ---
     *
     * [--wait]
     * : With warm, keep going until every file is compiled instead of leaving the rest to the background.
     *
     * [--restart]
     * : With warm, start again from the first file.
     *
     * [--format=<format>]
     * : With status, table or json.
     * ---
     * default: table
     * options:
     *   - table
     *   - json
     * ---
     *
     * ## EXAMPLES
     *
     *     wp aceredis opcache status
     *     wp aceredis opcache flush
     *     wp aceredis opcache warm --wait
     *
     * @param array $args
     * @param array $assoc
     */
    public static function cli($args, $assoc) {
        $action = isset($args[0]) ? (string) $args[0] : 'status';
        if (!in_array($action, ['status', 'flush', 'warm'], true)) {
            \WP_CLI::error('Unknown action. Use status, flush or warm.');
            return;
        }
        if (!static::helpers_enabled()) {
            \WP_CLI::error('OPcache helpers are switched off. Turn on "OPcache Helpers" in the plugin settings first.');
            return;
        }

        if ($action === 'status') {
            $reply = static::remote('status');
            if (empty($reply['ok'])) {
                \WP_CLI::error('The web server did not report its OPcache: ' . $reply['message']);
                return;
            }
            $health = isset($reply['data']['health']) && is_array($reply['data']['health']) ? $reply['data']['health'] : [];
            if (isset($assoc['format']) && $assoc['format'] === 'json') {
                \WP_CLI::line((string) wp_json_encode($reply['data']));
                return;
            }
            if (empty($health['enabled'])) {
                \WP_CLI::line('OPcache (web server): ' . (!empty($health['restricted']) ? 'restricted' : 'off'));
            } else {
                $mb = function ($bytes) { return round(((int) $bytes) / 1048576, 1) . ' MB'; };
                \WP_CLI::line('OPcache (web server): on');
                \WP_CLI::line(sprintf('Memory: %s used (%s%%), %s free (%s%%), %s wasted (%s%%)', $mb($health['memory']['used']), $health['memory']['used_percent'], $mb($health['memory']['free']), $health['memory']['free_percent'], $mb($health['memory']['wasted']), $health['memory']['wasted_percent']));
                \WP_CLI::line(sprintf('Files: %d scripts, %d of %d keys (%s%%)', $health['scripts']['cached'], $health['scripts']['keys'], $health['scripts']['max'], $health['scripts']['percent']));
                \WP_CLI::line(sprintf('Interned strings: %s of %s (%s%%)', $mb($health['interned']['used']), $mb($health['interned']['total']), $health['interned']['percent']));
                \WP_CLI::line(sprintf('Hit rate: %s%%', $health['hit_rate']));
                \WP_CLI::line(sprintf('Restarts: %d out of memory, %d file limit, %d manual', $health['restarts']['oom'], $health['restarts']['hash'], $health['restarts']['manual']));
                \WP_CLI::line('Timestamps checked: ' . (!empty($health['validate_timestamps']) ? 'yes' : 'no (flush after code changes)'));
                \WP_CLI::line('JIT: ' . (!empty($health['jit']['enabled']) ? 'on' : 'off'));
            }
            foreach ((array) ($health['advice'] ?? []) as $item) {
                \WP_CLI::line('[' . ($item['level'] ?? '') . '] ' . ($item['message'] ?? ''));
            }
            return;
        }

        if ($action === 'flush') {
            $reply = static::remote('flush');
            if (empty($reply['ok'])) {
                \WP_CLI::error('The web server did not flush its OPcache: ' . $reply['message']);
                return;
            }
            \WP_CLI::success('The web server invalidated this site\'s cached scripts.');
            return;
        }

        $payload = !empty($assoc['restart']) ? ['restart' => 1] : [];
        $wait = !empty($assoc['wait']);
        $rounds = 0;
        do {
            $reply = static::remote('warm', $payload);
            if (empty($reply['ok'])) {
                \WP_CLI::error('The web server did not warm its OPcache: ' . $reply['message']);
                return;
            }
            $state = $reply['data'];
            \WP_CLI::line(sprintf('%d of %d files looked at: %d compiled, %d already cached, %d failed', (int) ($state['offset'] ?? 0), (int) ($state['total'] ?? 0), (int) ($state['compiled'] ?? 0), (int) ($state['skipped'] ?? 0), (int) ($state['failed'] ?? 0)));
            $payload = [];
            $rounds++;
        } while ($wait && empty($state['done']) && $rounds < 500);
        if (!empty($state['done'])) {
            \WP_CLI::success('Warm finished on the web server.');
        } else {
            \WP_CLI::success('Warm started on the web server. The rest runs in the background.');
        }
    }

    /* ---------------------------------------------------------------------
     * Admin panel
     * ------------------------------------------------------------------- */

    /**
     * Echo the OPcache panel for the Diagnostics tab. Behaviour is in
     * assets/src/js/components/opcache-panel.js.
     *
     * @param array $settings Plugin settings.
     */
    public static function render_panel(array $settings) {
        $on = !empty($settings['enable_opcache_helpers']);
        ?>
        <div id="ace-redis-opcache-panel" class="ace-redis-opcache-panel" data-enabled="<?php echo esc_attr($on ? '1' : '0'); ?>">
            <h3><?php esc_html_e('OPcache', 'ace-redis-cache'); ?></h3>
            <?php if (!$on) : ?>
                <p class="description"><?php esc_html_e('Turn on OPcache Helpers in the settings to see how PHP\'s code cache is doing, flush it and warm it.', 'ace-redis-cache'); ?></p>
            <?php else : ?>
                <p class="description"><?php esc_html_e('OPcache keeps compiled PHP in memory. These figures come from the web server, and the advice says which php.ini setting to raise when it runs short.', 'ace-redis-cache'); ?></p>
                <p class="ace-redis-opcache-actions">
                    <button type="button" id="ace-redis-opcache-refresh" class="button"><?php esc_html_e('Refresh', 'ace-redis-cache'); ?></button>
                    <button type="button" id="ace-redis-opcache-flush" class="button"><?php esc_html_e('Flush site code', 'ace-redis-cache'); ?></button>
                    <button type="button" id="ace-redis-opcache-warm" class="button"><?php esc_html_e('Warm active code', 'ace-redis-cache'); ?></button>
                </p>
                <p id="ace-redis-opcache-message" class="ace-redis-opcache-message" role="status" aria-live="polite"></p>
                <div id="ace-redis-opcache-results" class="ace-redis-opcache-results" aria-live="polite" aria-busy="false">
                    <p><?php esc_html_e('Loading OPcache figures.', 'ace-redis-cache'); ?></p>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }
}
