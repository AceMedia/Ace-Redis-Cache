<?php
/**
 * Runs CacheWarmer with WordPress stubbed, in its own PHP process so the stubs never meet the
 * ones other unit tests declare. Usage: php -n cache-warmer-harness.php <scenario>
 * Prints JSON.
 *
 * @package AceMedia\RedisCache
 */

define('ABSPATH', '/tmp/');
define('MINUTE_IN_SECONDS', 60);

$GLOBALS['options'] = [];
$GLOBALS['filters'] = [];
$GLOBALS['cron'] = [];
$GLOBALS['load'] = 0.5;

function __($text, $domain = 'default') { return $text; }
function add_action($hook, $cb) { $GLOBALS['actions'][$hook] = $cb; }
function add_filter($hook, $cb) { $GLOBALS['filters'][$hook] = $cb; }
function apply_filters($hook, $value, ...$rest) { return isset($GLOBALS['filters'][$hook]) ? $GLOBALS['filters'][$hook]($value, ...$rest) : $value; }
function get_option($name, $default = false) { return array_key_exists($name, $GLOBALS['options']) ? $GLOBALS['options'][$name] : $default; }
function update_option($name, $value, $autoload = null) { $GLOBALS['options'][$name] = $value; return true; }
function home_url($path = '') { return 'https://example.com' . $path; }
function wp_next_scheduled($hook) { return isset($GLOBALS['cron'][$hook]) ? $GLOBALS['cron'][$hook]['timestamp'] : false; }
function wp_get_scheduled_event($hook) { return isset($GLOBALS['cron'][$hook]) ? (object) $GLOBALS['cron'][$hook] : false; }
function wp_schedule_event($ts, $schedule, $hook) {
    $schedules = apply_filters('cron_schedules', []);
    $GLOBALS['cron'][$hook] = ['timestamp' => $ts, 'schedule' => $schedule, 'interval' => $schedules[$schedule]['interval'] ?? 0];
    return true;
}
function wp_clear_scheduled_hook($hook) { unset($GLOBALS['cron'][$hook]); return 1; }
function get_post_types($args, $output) { return ['post' => 'post', 'page' => 'page', 'event' => 'event', 'attachment' => 'attachment']; }
function get_post_type_archive_link($type) { return $type === 'event' ? 'https://example.com/events/' : false; }
function get_taxonomies($args, $output) { return ['category' => 'category']; }
function get_terms($args) { return array_slice(['news', 'sport', 'news'], 0, $args['number']); }
function get_term_link($term) { return 'https://example.com/category/' . $term . '/'; }
function get_posts($args) { $GLOBALS['posts_args'] = $args; return array_slice([30, 20, 10], 0, $args['posts_per_page']); }
function get_permalink($id) { return 'https://example.com/?p=' . $id; }
require __DIR__ . '/cache-warmer-load-stub.php';
function esc_html_e($t, $d = 'default') { echo htmlspecialchars($t); }
function esc_html($t) { return htmlspecialchars($t); }
function esc_attr($t) { return htmlspecialchars($t, ENT_QUOTES); }
function checked($on) { echo $on ? ' checked="checked"' : ''; }

require dirname(__DIR__, 2) . '/includes/class-cache-warmer.php';

use AceMedia\RedisCache\CacheWarmer;

class FakePlugin {
    public $stored = [];
    public $checked = [];
    public $queued = [];
    public $redis = true;
    public function missing_page_urls(array $urls) {
        if (!$this->redis) return null;
        $this->checked[] = $urls;
        return array_values(array_diff($urls, $this->stored));
    }
    public function queue_warm_urls(array $urls) { $this->queued[] = $urls; return count($urls); }
}

$on = ['enabled' => 1, 'enable_page_cache' => 1, 'warm_enabled' => '1'];
$out = [];
switch ($argv[1] ?? '') {
    case 'urls':
        $out['urls'] = CacheWarmer::urls(['warm_max_urls' => 6]);
        $out['types'] = $GLOBALS['posts_args']['post_type'];
        $out['all'] = CacheWarmer::urls([]);
        add_filter('aceredis_warm_urls', function ($urls) { return array_merge(['ftp://x/', 'https://example.com/extra/'], $urls); });
        $out['filtered'] = CacheWarmer::urls(['warm_max_urls' => 2]);
        break;
    case 'popularity':
        require __DIR__ . '/cache-warmer-popular-stub.php';
        $list = array_map('get_permalink', range(1, 14));
        $GLOBALS['rankings'] = array_map(static function ($row) {
            return (object) ['post_id' => $row[0], 'views' => $row[1]];
        }, [[99, 20], [5, 0], [14, 9], [14, 9], [13, 8]]);
        $settings = $on + ['warm_popular_posts' => true, 'warm_max_load' => 0];
        $plugin = new FakePlugin();
        for ($run = 0; $run < 6; ++$run) {
            if ($run === 2) {
                $GLOBALS['rankings'] = [(object) ['post_id' => 9, 'views' => 100]];
            }
            $result = CacheWarmer::run($plugin, $settings, 4, $list);
            $batch = end($plugin->checked);
            if ($result['popular_checked'] !== 1 || count(array_unique($batch)) !== 4 || $batch[0] !== get_permalink($run < 2 ? 14 : 9)) {
                throw new RuntimeException('Wrong ranking, duplicate or batch size');
            }
        }
        $out['covered'] = array_values(array_unique(array_merge(...$plugin->checked)));
        $out['eligible'] = $list;
        $out['tiny'] = CacheWarmer::run($plugin, $settings, 1, $list)['popular_checked'];
        $out['disabled'] = CacheWarmer::run($plugin, $on, 4, $list)['popular_checked'];
        break;
    case 'cursor':
        $list = ['https://example.com/a', 'https://example.com/b', 'https://example.com/c', 'https://example.com/d', 'https://example.com/e'];
        $p = new FakePlugin();
        $p->stored = ['https://example.com/b'];
        $out['runs'][] = CacheWarmer::run($p, $on + ['warm_batch' => 2], null, $list);
        $out['runs'][] = CacheWarmer::run($p, $on + ['warm_batch' => 2], null, $list);
        $out['runs'][] = CacheWarmer::run($p, $on + ['warm_batch' => 2], null, $list);
        $out['checked'] = $p->checked;
        $out['queued'] = $p->queued;
        $out['last'] = get_option(CacheWarmer::LAST_OPTION);
        break;
    case 'standdown':
        $list = ['https://example.com/a'];
        $p = new FakePlugin();
        $GLOBALS['load'] = 9.0;
        $out['load'] = CacheWarmer::run($p, $on, null, $list)['status'];
        $out['no_limit'] = CacheWarmer::run($p, $on + ['warm_max_load' => 0], null, $list)['status'];
        $GLOBALS['load'] = 0.1;
        add_filter('aceredis_warm_paused', function () { return true; });
        $out['paused'] = CacheWarmer::run($p, $on, null, $list)['status'];
        $GLOBALS['filters'] = [];
        $p->redis = false;
        $out['redis'] = CacheWarmer::run($p, $on, null, $list)['status'];
        $out['cursor'] = get_option(CacheWarmer::CURSOR_OPTION, 'unset');
        $out['queued'] = $p->queued;
        break;
    case 'panel':
        ob_start();
        CacheWarmer::render_settings_section(['warm_batch' => 25]);
        $out['never'] = ob_get_clean();
        update_option(CacheWarmer::LAST_OPTION, ['status' => 'ok', 'checked' => 25, 'missing' => 3, 'queued' => 3, 'total' => 90, 'time' => 0]);
        ob_start();
        CacheWarmer::render_settings_section(['warm_enabled' => 1]);
        $out['ran'] = ob_get_clean();
        break;
    case 'schedule':
        CacheWarmer::boot(['warm_enabled' => true]);
        $out['off'] = wp_next_scheduled(CacheWarmer::HOOK);
        CacheWarmer::sync($on);
        $out['on'] = $GLOBALS['cron'][CacheWarmer::HOOK] ?? null;
        CacheWarmer::sync($on + ['warm_interval' => 30]);
        $out['changed'] = $GLOBALS['cron'][CacheWarmer::HOOK] ?? null;
        CacheWarmer::sync(['enabled' => 1, 'enable_page_cache' => 0, 'warm_enabled' => 1]);
        $out['page_cache_off'] = wp_next_scheduled(CacheWarmer::HOOK);
        CacheWarmer::sync($on);
        CacheWarmer::unschedule();
        $out['unscheduled'] = wp_next_scheduled(CacheWarmer::HOOK);
        break;
}
echo json_encode($out);
