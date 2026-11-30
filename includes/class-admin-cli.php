<?php
namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) { exit; }

/**
 * WP-CLI commands: status, flush, purge, warm, drop-ins, settings, autoload and block cache.
 */
class Admin_CLI {
    public static function register() {
        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('aceredis autoload-top', [__CLASS__, 'cmd_top']);
            \WP_CLI::add_command('aceredis trim-autoload', [__CLASS__, 'cmd_trim']);
            \WP_CLI::add_command('aceredis block-cache', [__CLASS__, 'cmd_block_cache']);
            \WP_CLI::add_command('aceredis status', [__CLASS__, 'cmd_status']);
            \WP_CLI::add_command('aceredis flush', [__CLASS__, 'cmd_flush']);
            \WP_CLI::add_command('aceredis purge', [__CLASS__, 'cmd_purge']);
            \WP_CLI::add_command('aceredis warm', [__CLASS__, 'cmd_warm']);
            \WP_CLI::add_command('aceredis dropin', [__CLASS__, 'cmd_dropin']);
            \WP_CLI::add_command('aceredis enable', [__CLASS__, 'cmd_enable']);
            \WP_CLI::add_command('aceredis disable', [__CLASS__, 'cmd_disable']);
            \WP_CLI::add_command('aceredis settings', [__CLASS__, 'cmd_settings']);
            \WP_CLI::add_command('aceredis navigation', [NavigationPredictions::class, 'cli']);
            \WP_CLI::add_command('aceredis varnish', [VarnishBridge::class, 'cli']);
            \WP_CLI::add_command('aceredis opcache', [OpcacheHelper::class, 'cli']);
        }
    }

    private static function yes_no($value) {
        return $value ? 'yes' : 'no';
    }

    /** The running plugin, or stop with a clear message. */
    private static function plugin() {
        $plugin = function_exists('aceredis_cache') ? aceredis_cache() : null;
        if (!$plugin) {
            \WP_CLI::error('Ace Redis Cache is not loaded.');
        }
        return $plugin;
    }

    /**
     * Show whether the cache is on, whether Redis answers and the state of the drop-ins.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : table or json.
     * ---
     * default: table
     * options:
     *   - table
     *   - json
     * ---
     *
     * ## EXAMPLES
     *
     *     wp aceredis status
     *     wp aceredis status --format=json
     */
    public static function cmd_status($args, $assoc) {
        $s = Status::summary();
        if (($assoc['format'] ?? 'table') === 'json') {
            \WP_CLI::line(wp_json_encode($s));
        } else {
            $rows = [
                ['item' => 'Plugin version', 'value' => $s['version']],
                ['item' => 'PHP', 'value' => $s['php']],
                ['item' => 'PHP Redis extension', 'value' => $s['extension'] !== '' ? $s['extension'] : 'not installed'],
                ['item' => 'Off switch (ACEREDIS_DISABLED)', 'value' => self::yes_no($s['off_switch'])],
                ['item' => 'Cache enabled', 'value' => self::yes_no($s['enabled'])],
                ['item' => 'Page cache', 'value' => self::yes_no($s['page_cache'])],
                ['item' => 'Object cache', 'value' => self::yes_no($s['object_cache'])],
                ['item' => 'Transient cache', 'value' => self::yes_no($s['transient_cache'])],
                ['item' => 'Block cache', 'value' => self::yes_no($s['block_cache'])],
                ['item' => 'WP_CACHE', 'value' => self::yes_no($s['wp_cache'])],
                ['item' => 'Early serve', 'value' => self::yes_no($s['early_serve'])],
                ['item' => 'Back end', 'value' => $s['backend'] === 'apcu' ? 'APCu (this server only)' : 'Redis'],
                $s['backend'] === 'apcu'
                    ? ['item' => 'APCu', 'value' => $s['redis']['ok'] ? 'ready: ' . $s['redis']['message'] : ('not ready: ' . ($s['redis']['message'] !== '' ? $s['redis']['message'] : $s['redis']['reason']))]
                    : ['item' => 'Redis', 'value' => $s['redis']['ok'] ? sprintf('answering at %s:%d (%s ms)', $s['host'], $s['port'], $s['redis']['ms']) : ('not connected: ' . ($s['redis']['message'] !== '' ? $s['redis']['message'] : $s['redis']['reason']))],
            ];
            if (!empty($s['apcu'])) {
                $state = $s['apcu']['state'];
                $rows[] = ['item' => 'APCu memory', 'value' => Backend::describe($s['apcu'])];
                $writers = [];
                foreach ((array) $state['writable_by'] as $kind => $can) {
                    $writers[] = sprintf('%s user %s: %s', $kind === 'cli' ? 'WP-CLI' : 'web', $state['users'][$kind] ?? '?', $can === null ? 'unknown' : ($can ? 'can write' : 'CANNOT write'));
                }
                $rows[] = ['item' => 'APCu state file', 'value' => sprintf('%s (%s, mode %s, %d changes waiting)%s', $state['path'], $state['exists'] ? 'present' : 'not yet written', $state['mode'] !== '' ? $state['mode'] : '-', $state['queued'], $writers ? '; ' . implode('; ', $writers) : '')];
            }
            $tier = $s['local_tier'];
            $rows[] = ['item' => 'Local memory tier', 'value' => !$tier['enabled'] ? 'off' : ($tier['ignored'] ? 'on, but ignored on the APCu back end' : sprintf('on, %d second lifetime%s%s', $tier['ttl'], $tier['constant'] ? ' (ACEREDIS_LOCAL_TIER)' : '', $tier['apcu_here'] ? '' : '; APCu is not loaded in WP-CLI, so this only shows the setting'))];
            if (!empty($s['sentinel'])) {
                $sentinel = $s['sentinel'];
                $line = $sentinel['primary'] !== ''
                    ? sprintf('service %s, primary %s', $sentinel['service'], $sentinel['primary'])
                    : sprintf('service %s: no sentinel named a primary', $sentinel['service']);
                if ($sentinel['previous'] !== '' && $sentinel['since'] > 0) {
                    $line .= sprintf(' (changed from %s at %s UTC)', $sentinel['previous'], gmdate('Y-m-d H:i:s', $sentinel['since']));
                }
                $rows[] = ['item' => 'Sentinel', 'value' => $line];
            }
            if (!empty($s['cluster'])) {
                $rows[] = ['item' => 'Redis Cluster', 'value' => ClusterAdapter::describe($s['cluster'])];
            }
            foreach ($s['dropins'] as $d) {
                $state = !$d['installed'] ? 'not installed' : (!$d['ours'] ? 'belongs to something else' : ($d['current'] ? 'installed, current' : 'installed, out of date'));
                $rows[] = ['item' => $d['file'], 'value' => $state . ($d['active'] ? ', active' : '') . ($d['wanted'] && !$d['installed'] ? ' (settings ask for it)' : '')];
            }
            $rows[] = ['item' => 'Missed invalidations waiting', 'value' => $s['outage_markers'] ? implode(', ', $s['outage_markers']) : 'none'];
            if ($s['opcache']) {
                $rows[] = ['item' => 'OPcache', 'value' => sprintf('%s%% free, %s%% wasted, %d scripts, hit rate %s%%', $s['opcache']['memory_free_percent'], $s['opcache']['memory_wasted_percent'], $s['opcache']['cached_scripts'], $s['opcache']['hit_rate'])];
            }
            $rows[] = ['item' => 'Cache warmer', 'value' => self::warmer_line($s['warmer'])];
            \WP_CLI\Utils\format_items('table', $rows, ['item', 'value']);
        }
        // A cache that is switched on but has nothing behind it is a failure for scripts.
        if ($s['enabled'] && !$s['off_switch'] && !$s['redis']['ok']) {
            \WP_CLI::halt(1);
        }
    }

    /**
     * Flush this site's cached data. With no option, everything.
     *
     * ## OPTIONS
     *
     * [--pages]
     * : Cached pages.
     *
     * [--objects]
     * : The object cache (and transients kept in it).
     *
     * [--blocks]
     * : The block HTML cache.
     *
     * ## EXAMPLES
     *
     *     wp aceredis flush
     *     wp aceredis flush --pages
     */
    public static function cmd_flush($args, $assoc) {
        $plugin = self::plugin();
        $all = empty($assoc['pages']) && empty($assoc['objects']) && empty($assoc['blocks']);
        $manager = $plugin->get_cache_manager();
        $failed = [];
        $done = [];
        if ($all || !empty($assoc['pages'])) {
            if ($manager && $manager->flush_site_pages_after_outage()) {
                do_action('aceredis_cache_cleared', 'pages');
                $done[] = 'pages';
            } else {
                $failed[] = 'pages';
            }
        } elseif (!empty($assoc['blocks'])) {
            $blocks = BlockCache::instance();
            if ($blocks && $blocks->flush(true)) {
                $blocks->on_shutdown();
                $done[] = 'blocks';
            } else {
                $failed[] = 'blocks';
            }
        }
        if ($all || !empty($assoc['objects'])) {
            global $wp_object_cache;
            if (is_object($wp_object_cache) && method_exists($wp_object_cache, 'flush_site')) {
                $wp_object_cache->flush_site() ? $done[] = 'objects' : $failed[] = 'objects';
            } elseif ($all) {
                \WP_CLI::log('Object cache: the drop-in is not installed, nothing to flush.');
            } else {
                $failed[] = 'objects';
            }
        }
        if ($done) {
            \WP_CLI::log('Flushed: ' . implode(', ', $done) . '.');
        }
        if ($failed) {
            \WP_CLI::error('Could not flush: ' . implode(', ', $failed) . '. Is the cache enabled and Redis reachable?');
        }
        \WP_CLI::success('Done.');
    }

    /**
     * Delete the stored copies of one or more pages.
     *
     * ## OPTIONS
     *
     * <url>...
     * : Full URLs or paths on this site.
     *
     * ## EXAMPLES
     *
     *     wp aceredis purge https://example.com/news/ /about/
     */
    public static function cmd_purge($args, $assoc) {
        $plugin = self::plugin();
        if (!$plugin->get_cache_manager()) {
            \WP_CLI::error('The cache is not running (switched off, or Redis is unreachable).');
        }
        $total = 0;
        foreach ($args as $url) {
            $deleted = (int) $plugin->purge_url($url);
            $total += $deleted;
            \WP_CLI::log(sprintf('%s: %d keys removed', $url, $deleted));
        }
        \WP_CLI::success(sprintf('%d keys removed for %d URLs.', $total, count($args)));
    }

    /**
     * Refresh pages in place: each stored copy is kept until its replacement is ready.
     *
     * ## OPTIONS
     *
     * Also drives the cache warmer: `status` shows it, `run` checks its next batch now and
     * queues the pages that are not stored (even while it is switched off in the settings).
     *
     * ## OPTIONS
     *
     * [<url>...]
     * : Full URLs on this site, or `status`, or `run`. With none, the home page.
     *
     * [--mark-only]
     * : Only mark the pages stale; they refresh when next visited.
     *
     * [--limit=<n>]
     * : With run: URLs to check (default: the warm_batch setting).
     *
     * [--now]
     * : With run: fetch the queued pages straight away instead of waiting for the refresher.
     *
     * [--format=<format>]
     * : With status: table or json.
     * ---
     * default: table
     * ---
     *
     * ## EXAMPLES
     *
     *     wp aceredis warm
     *     wp aceredis warm https://example.com/news/ https://example.com/sport/
     *     wp aceredis warm status
     *     wp aceredis warm run --limit=100 --now
     */
    public static function cmd_warm($args, $assoc) {
        $plugin = self::plugin();
        if (isset($args[0]) && in_array($args[0], ['status', 'run'], true)) {
            self::warmer($plugin, $args[0], $assoc);
            return;
        }
        $urls = $args ? array_values($args) : [home_url('/')];
        $queued = $plugin->refresh_urls($urls, empty($assoc['mark-only']));
        if ($queued === false) {
            \WP_CLI::error('The page cache is not running here.');
        }
        \WP_CLI::success(sprintf('%d refreshes queued for %d URLs.', (int) $queued, count($urls)));
    }

    /** `wp aceredis warm status|run`. */
    private static function warmer($plugin, $action, array $assoc) {
        $settings = (array) SettingsStore::get_settings([]) + SettingsExtras::defaults();
        if ($action === 'status') {
            $w = CacheWarmer::status($settings);
            if (($assoc['format'] ?? 'table') === 'json') {
                \WP_CLI::line(wp_json_encode($w));
                return;
            }
            $last = $w['last'];
            $rows = [
                ['item' => 'Warmer', 'value' => self::warmer_line($w)],
                ['item' => 'Batch', 'value' => (string) $w['batch']],
                ['item' => 'Interval (minutes)', 'value' => (string) $w['interval']],
                ['item' => 'Load limit', 'value' => $w['max_load'] > 0 ? (string) $w['max_load'] : 'none'],
                ['item' => 'URL cap', 'value' => (string) $w['max_urls']],
                ['item' => 'Next run', 'value' => $w['next_run'] ? gmdate('Y-m-d H:i:s', $w['next_run']) . ' UTC' : 'not scheduled'],
                ['item' => 'Cursor', 'value' => (string) $w['cursor']],
                ['item' => 'Last run', 'value' => $last ? sprintf('%s UTC: %s, %d checked, %d missing, %d queued of %d', gmdate('Y-m-d H:i:s', (int) $last['time']), $last['status'], $last['checked'], $last['missing'], $last['queued'], $last['total']) : 'never'],
            ];
            \WP_CLI\Utils\format_items('table', $rows, ['item', 'value']);
            return;
        }
        $limit = isset($assoc['limit']) ? max(1, (int) $assoc['limit']) : null;
        $r = CacheWarmer::run($plugin, $settings, $limit);
        if ($r['status'] !== 'ok') {
            \WP_CLI::warning($r['status']);
            return;
        }
        \WP_CLI::success(sprintf('%d checked, %d not stored, %d queued; next run starts at %d of %d.', $r['checked'], $r['missing'], $r['queued'], $r['cursor'], $r['total']));
        if (!empty($assoc['now']) && $r['queued'] > 0) {
            $plugin->run_sitemap_prime_batch();
            // The refresher stands down when the box is busy, leaving the pages queued.
            $left = $plugin->missing_page_urls($r['missing_urls']);
            if (is_array($left) && $left) {
                \WP_CLI::warning(sprintf('%d of them are still not stored; they stay queued for the refresher.', count($left)));
            } else {
                \WP_CLI::log('All of them are stored now.');
            }
        }
    }

    /** One line for the warmer's state. */
    private static function warmer_line(array $w) {
        if ($w['enabled']) {
            return sprintf('on, %d URLs every %d minutes', $w['batch'], $w['interval']);
        }
        return $w['setting'] ? 'switched on, but the page cache is off' : 'off';
    }

    /**
     * Manage the plugin's own drop-ins. Never touches one that belongs to something else.
     *
     * ## OPTIONS
     *
     * <action>
     * : status, install or remove.
     *
     * [<which>]
     * : object, advanced or all.
     * ---
     * default: all
     * ---
     *
     * [--format=<format>]
     * : For status: table or json.
     * ---
     * default: table
     * ---
     *
     * ## EXAMPLES
     *
     *     wp aceredis dropin status
     *     wp aceredis dropin install object
     *     wp aceredis dropin remove all
     */
    public static function cmd_dropin($args, $assoc) {
        $action = $args[0] ?? 'status';
        $which = $args[1] ?? 'all';
        $settings = (array) SettingsStore::get_settings([]);
        $defs = Status::dropin_definitions($settings);
        if ($which !== 'all' && !isset($defs[$which])) {
            \WP_CLI::error('Say which drop-in: object, advanced or all.');
        }
        if ($action === 'status') {
            $rows = [];
            foreach (Status::dropins($settings) as $type => $d) {
                $rows[] = ['dropin' => $type, 'file' => $d['file'], 'installed' => self::yes_no($d['installed']), 'ours' => self::yes_no($d['ours']), 'current' => self::yes_no($d['current']), 'active' => self::yes_no($d['active']), 'wanted' => self::yes_no($d['wanted'])];
            }
            \WP_CLI\Utils\format_items(($assoc['format'] ?? 'table') === 'json' ? 'json' : 'table', $rows, ['dropin', 'file', 'installed', 'ours', 'current', 'active', 'wanted']);
            return;
        }
        if ($action !== 'install' && $action !== 'remove') {
            \WP_CLI::error('Action must be status, install or remove.');
        }
        $failed = false;
        foreach ($defs as $type => $def) {
            if ($which !== 'all' && $which !== $type) {
                continue;
            }
            $ok = DropinManager::manage(ACEREDIS_CACHE_PLUGIN_PATH . 'assets/dropins/' . $def['file'], WP_CONTENT_DIR . '/' . $def['file'], $def['signature'], $action === 'install');
            if ($ok) {
                \WP_CLI::log(sprintf('%s: %s.', $def['file'], $action === 'install' ? 'installed' : 'removed'));
            } else {
                $failed = true;
                \WP_CLI::warning(sprintf('%s: left alone. It belongs to something else, is a symlink, or wp-content is not writable.', $def['file']));
            }
        }
        if ($failed) {
            \WP_CLI::halt(1);
        }
        \WP_CLI::success('Done.');
    }

    /**
     * Switch the cache on. Redis has to answer first.
     *
     * ## OPTIONS
     *
     * [--skip-test]
     * : Do not test the connection (for hosts where the command line cannot reach Redis).
     */
    public static function cmd_enable($args, $assoc) {
        $settings = (array) SettingsStore::get_settings([]);
        if (!empty($settings['enabled'])) {
            \WP_CLI::success('The cache is already on.');
            return;
        }
        $new = $settings;
        $new['enabled'] = 1;
        if (empty($assoc['skip-test'])) {
            $blocked = RedisConnection::save_blocked_by($settings, $new);
            if ($blocked !== null) {
                \WP_CLI::error($blocked['message'] . ' Nothing was changed.');
            }
        }
        SettingsStore::update_settings($new);
        \WP_CLI::success('The cache is on.');
    }

    /**
     * Switch the cache off. Settings and drop-ins are kept.
     */
    public static function cmd_disable($args, $assoc) {
        $settings = (array) SettingsStore::get_settings([]);
        if (empty($settings['enabled'])) {
            \WP_CLI::success('The cache is already off.');
            return;
        }
        $settings['enabled'] = 0;
        SettingsStore::update_settings($settings);
        \WP_CLI::success('The cache is off.');
    }

    /**
     * Export the settings to a JSON file, or import one.
     *
     * ## OPTIONS
     *
     * <action>
     * : export or import.
     *
     * [<file>]
     * : File to write or read. Export prints to the screen without one.
     *
     * [--with-password]
     * : Include the Redis password in an export.
     *
     * [--dry-run]
     * : For import: say what would change and stop.
     *
     * ## EXAMPLES
     *
     *     wp aceredis settings export arc-settings.json
     *     wp aceredis settings import arc-settings.json --dry-run
     */
    public static function cmd_settings($args, $assoc) {
        $action = $args[0] ?? '';
        $file = $args[1] ?? '';
        if ($action === 'export') {
            $json = wp_json_encode(SettingsPorter::export(!empty($assoc['with-password'])), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            if ($file === '') {
                \WP_CLI::line($json);
                return;
            }
            if (file_put_contents($file, $json . "\n") === false) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A file the person running the command named, on the command line.
                \WP_CLI::error('Could not write ' . $file);
            }
            \WP_CLI::success('Settings written to ' . $file . (empty($assoc['with-password']) ? ' (without the password).' : '.'));
            return;
        }
        if ($action !== 'import' || $file === '') {
            \WP_CLI::error('Usage: wp aceredis settings export [<file>] or wp aceredis settings import <file>');
        }
        if (!is_readable($file)) {
            \WP_CLI::error('Cannot read ' . $file);
        }
        $data = SettingsPorter::decode((string) file_get_contents($file)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file named on the command line.
        if (is_wp_error($data)) {
            \WP_CLI::error($data->get_error_message());
        }
        $result = !empty($assoc['dry-run']) ? SettingsPorter::prepare($data) : SettingsPorter::import($data);
        if (is_wp_error($result)) {
            \WP_CLI::error($result->get_error_message());
        }
        if ($result['ignored']) {
            \WP_CLI::warning('Not recognised, ignored: ' . implode(', ', $result['ignored']));
        }
        \WP_CLI::log($result['changed'] ? 'Changed: ' . implode(', ', $result['changed']) : 'Nothing to change.');
        \WP_CLI::success(!empty($assoc['dry-run']) ? 'Dry run, nothing stored.' : 'Settings imported.');
    }

    /**
     * Show top 20 autoloaded options by size.
     */
    public static function cmd_top() {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off WP-CLI diagnostic read; no values interpolated, table name from $wpdb.
        global $wpdb; $rows = $wpdb->get_results("SELECT option_name, LENGTH(option_value) sz FROM {$wpdb->options} WHERE autoload='yes' ORDER BY sz DESC LIMIT 20", ARRAY_A);
        if (!$rows) { \WP_CLI::log('No autoload rows found.'); return; }
        $table = [];
        foreach ($rows as $r) { $table[] = [ 'option' => $r['option_name'], 'bytes' => (int)$r['sz'] ]; }
        \WP_CLI\Utils\format_items('table', $table, ['option','bytes']);
    }

    /**
     * Trim specified autoload options: --names=opt1,opt2
     */
    public static function cmd_trim($args, $assoc) {
        if (empty($assoc['names'])) { \WP_CLI::error('Provide --names=comma,separated,list'); }
        $names = array_filter(array_map('trim', explode(',', $assoc['names'])));
        if (!$names) { \WP_CLI::error('No valid names provided'); }
        $protected = [ 'siteurl','home','rewrite_rules','cron','blog_public','category_base','permalink_structure','stylesheet','template','active_plugins' ];
        global $wpdb; $changed=0; $skipped=[]; $updated=[];
        foreach ($names as $name) {
            if (in_array($name, $protected, true)) { $skipped[] = $name; continue; }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WP-CLI maintenance write to the autoload flag, which core offers no API to change without rewriting the value.
            $res = $wpdb->update($wpdb->options, ['autoload' => 'no'], ['option_name' => $name, 'autoload' => 'yes']);
            if ($res === false) { $skipped[] = $name; continue; }
            if ($res > 0) { $changed++; $updated[] = $name; }
        }
        \WP_CLI::log('Updated autoload=no for: ' . implode(', ', $updated));
        if ($skipped) { \WP_CLI::warning('Skipped: ' . implode(', ', $skipped)); }
        \WP_CLI::success('Done. Rows changed: ' . $changed);
    }

    /**
     * Block cache: `wp aceredis block-cache stats [--days=7] [--format=table|json]` or `wp aceredis block-cache flush`.
     */
    public static function cmd_block_cache($args, $assoc) {
        $bc = BlockCache::instance();
        if (!$bc) {
            \WP_CLI::error(BlockCache::legacy_module_active() ? 'The legacy ace-block-html-cache mu-plugin is active; the plugin module is standing aside.' : 'Block cache is not running (Redis unavailable).');
        }
        $sub = $args[0] ?? 'stats';
        if ($sub === 'flush') {
            $ok = $bc->flush(true);
            $bc->on_shutdown();
            $ok ? \WP_CLI::success('Block cache flushed.') : \WP_CLI::error('Flush failed.');
            return;
        }
        $settings = SettingsStore::get_settings([]);
        $stats = $bc->get_stats(max(1, min(8, (int) ($assoc['days'] ?? 7))));
        if (($assoc['format'] ?? 'table') === 'json') {
            \WP_CLI::log(wp_json_encode(['enabled' => BlockCache::is_enabled(is_array($settings) ? $settings : []), 'stats' => $stats]));
            return;
        }
        \WP_CLI::log('Enabled: ' . (BlockCache::is_enabled(is_array($settings) ? $settings : []) ? 'yes' : 'no'));
        $rows = [];
        foreach ($stats['blocks'] as $block => $t) {
            $rows[] = ['block' => $block] + $t;
        }
        $rows ? \WP_CLI\Utils\format_items('table', $rows, ['block', 'hits', 'misses', 'avg_ms', 'saved_ms', 'saved_queries']) : \WP_CLI::log('No block cache activity recorded.');
        $t = $stats['totals'];
        \WP_CLI::log(sprintf('Total: %d hits, %d misses, %.1f s render time saved, %d queries saved.', $t['hits'], $t['misses'], $t['saved_ms'] / 1000, $t['saved_queries']));
    }
}
