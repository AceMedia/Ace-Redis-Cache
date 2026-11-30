<?php
/**
 * Cache warmer: keeps the pages people and crawlers land on most already stored, so the first
 * visit after a purge or an expiry is not the slow one.
 *
 * Off by default. When switched on, a cron run every few minutes takes the next batch of URLs
 * from a list (home, post type archives, public taxonomy terms, then published posts newest
 * first), asks Redis which of them have no stored page, and hands only those to the plugin's
 * refresher queue, which fetches them at its own gentle pace. A cursor carries on from where the
 * last run stopped, so successive runs walk the whole list. It stands down while paused through
 * the `aceredis_warm_paused` filter or while the load average is above the configured limit.
 *
 * @package AceMedia\RedisCache
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

class CacheWarmer {

    /** Cron hook that runs one batch. */
    const HOOK = 'aceredis_cache_warm';

    /** Name of the cron schedule the warmer adds. */
    const SCHEDULE = 'aceredis_warm_interval';

    /** Option holding the position in the URL list for the next run. */
    const CURSOR_OPTION = 'aceredis_warm_cursor';

    /** Option holding a short record of the last run, for `wp aceredis warm status`. */
    const LAST_OPTION = 'aceredis_warm_last';

    /** @var array Settings handed over by boot(). */
    private static $settings = [];

    /** @return array Default values for the warmer's settings. */
    public static function default_settings() {
        return [
            'warm_enabled' => false,
            'warm_popular_posts' => false,
            'warm_batch' => 40,
            'warm_interval' => 10,
            'warm_max_load' => 4.0,
            'warm_max_urls' => 500,
        ];
    }

    /**
     * Clean the warmer's settings. Only keys present in the input come back, so a form that does
     * not show these fields leaves the stored values alone.
     *
     * @param array $input Raw settings.
     * @return array Any of the warm_* keys.
     */
    public static function sanitize_settings(array $input) {
        $out = [];
        if (array_key_exists('warm_enabled', $input)) {
            $value = $input['warm_enabled'];
            $out['warm_enabled'] = is_string($value)
                ? in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true)
                : !empty($value);
        }
        if (array_key_exists('warm_popular_posts', $input)) {
            $out['warm_popular_posts'] = filter_var($input['warm_popular_posts'], FILTER_VALIDATE_BOOLEAN);
        }
        $ints = [
            'warm_batch' => [1, 200],
            'warm_interval' => [5, 1440],
            'warm_max_urls' => [1, 5000],
        ];
        foreach ($ints as $key => $range) {
            if (array_key_exists($key, $input) && is_numeric($input[$key])) {
                $out[$key] = max($range[0], min($range[1], (int) $input[$key]));
            }
        }
        if (array_key_exists('warm_max_load', $input) && is_numeric($input['warm_max_load'])) {
            // 0 turns the load check off.
            $out['warm_max_load'] = round(max(0.0, min(256.0, (float) $input['warm_max_load'])), 2);
        }
        return $out;
    }

    /** The warmer's settings from the plugin's, defaults filled in and cleaned. */
    public static function settings(array $settings) {
        return array_merge(self::default_settings(), self::sanitize_settings($settings));
    }

    /** Is the warmer switched on in these plugin settings (and the page cache with it)? */
    public static function is_enabled(array $settings) {
        return !empty($settings['enabled'])
            && !empty($settings['enable_page_cache'])
            && self::settings($settings)['warm_enabled'];
    }

    /**
     * Hook the cron handler and the schedule, and keep the cron event in step with the settings.
     *
     * @param array $settings The plugin settings.
     */
    public static function boot(array $settings) {
        self::$settings = $settings;
        add_filter('cron_schedules', [__CLASS__, 'add_schedule']);
        add_action(self::HOOK, [__CLASS__, 'run_cron']);
        self::sync($settings);
    }

    /** Add the warmer's interval to WP-Cron's schedules. */
    public static function add_schedule($schedules) {
        $minutes = (int) self::settings(self::$settings)['warm_interval'];
        $schedules = is_array($schedules) ? $schedules : [];
        $schedules[self::SCHEDULE] = [
            'interval' => $minutes * 60,
            /* translators: %d: number of minutes */
            'display' => sprintf(__('Every %d minutes (Ace Redis Cache warmer)', 'ace-redis-cache'), $minutes),
        ];
        return $schedules;
    }

    /**
     * Schedule the cron event when the warmer is on, remove it when it is off. A changed interval
     * reschedules it.
     *
     * @param array $settings The plugin settings.
     */
    public static function sync(array $settings) {
        self::$settings = $settings;
        if (!self::is_enabled($settings)) {
            self::unschedule();
            return;
        }
        $event = function_exists('wp_get_scheduled_event') ? wp_get_scheduled_event(self::HOOK) : null;
        $wanted = (int) self::settings($settings)['warm_interval'] * 60;
        if ($event && (int) ($event->interval ?? 0) === $wanted) {
            return;
        }
        if ($event) {
            self::unschedule();
        }
        wp_schedule_event(time() + 60, self::SCHEDULE, self::HOOK);
    }

    /** Remove every scheduled warm run. */
    public static function unschedule() {
        if (function_exists('wp_clear_scheduled_hook') && wp_next_scheduled(self::HOOK)) {
            wp_clear_scheduled_hook(self::HOOK);
        }
    }

    /** Cron handler. */
    public static function run_cron() {
        $plugin = function_exists('aceredis_cache') ? aceredis_cache() : null;
        if (!$plugin || !self::is_enabled(self::$settings)) {
            return;
        }
        self::run($plugin, self::$settings);
    }

    /**
     * Why the warmer should not run now, or '' when it may.
     *
     * @param array      $settings The plugin settings.
     * @param float|null $load     One-minute load average; read from the system when null.
     */
    public static function busy_reason(array $settings, $load = null) {
        if (apply_filters('aceredis_warm_paused', false, $settings)) {
            return 'paused';
        }
        $max = (float) self::settings($settings)['warm_max_load'];
        if ($max <= 0) {
            return '';
        }
        if ($load === null && function_exists('sys_getloadavg')) {
            $avg = sys_getloadavg();
            $load = is_array($avg) ? (float) $avg[0] : null;
        }
        if ($load !== null && $load > $max) {
            return 'load ' . round((float) $load, 2);
        }
        return '';
    }

    /**
     * The pages worth keeping warm, most important first: home, post type archives, public
     * taxonomy terms, then published posts newest first. Capped at warm_max_urls.
     *
     * @param array $settings The plugin settings.
     * @return string[]
     */
    public static function urls(array $settings) {
        $max = (int) self::settings($settings)['warm_max_urls'];
        $urls = [home_url('/')];

        $types = array_values(array_diff(
            (array) get_post_types(['public' => true], 'names'),
            ['attachment']
        ));
        foreach ($types as $type) {
            $link = get_post_type_archive_link($type);
            if (is_string($link) && $link !== '') {
                $urls[] = $link;
            }
        }

        $taxonomies = (array) get_taxonomies(['public' => true, 'publicly_queryable' => true], 'names');
        foreach ($taxonomies as $taxonomy) {
            if (count($urls) >= $max) {
                break;
            }
            $terms = get_terms([
                'taxonomy' => $taxonomy,
                'hide_empty' => true,
                'number' => max(1, $max - count($urls)),
                'orderby' => 'count',
                'order' => 'DESC',
            ]);
            if (!is_array($terms)) {
                continue;
            }
            foreach ($terms as $term) {
                $link = get_term_link($term);
                if (is_string($link) && $link !== '') {
                    $urls[] = $link;
                }
            }
        }

        $room = $max - count(array_unique($urls));
        if ($room > 0 && $types) {
            $ids = get_posts([
                'post_type' => $types,
                'post_status' => 'publish',
                'posts_per_page' => $room,
                'orderby' => 'date',
                'order' => 'DESC',
                'fields' => 'ids',
                'no_found_rows' => true,
                'has_password' => false,
                'suppress_filters' => false,
            ]);
            foreach ((array) $ids as $id) {
                $link = get_permalink($id);
                if (is_string($link) && $link !== '') {
                    $urls[] = $link;
                }
            }
        }

        $urls = apply_filters('aceredis_warm_urls', $urls, $settings);
        $urls = array_values(array_unique(array_filter(array_map('strval', (array) $urls), static function ($url) {
            return (bool) preg_match('#^https?://#i', $url);
        })));
        return array_slice($urls, 0, max(1, $max));
    }

    /** Reserve up to a quarter of a batch for eligible pages with existing aggregate views. */
    private static function popular_pages(array $urls, $limit) {
        $slots = min(10, intdiv($limit, 4));
        if (!$slots || !function_exists('ace_get_popular_posts')) {
            return [];
        }
        $eligible = array_fill_keys($urls, true);
        $popular = [];
        foreach ((array) ace_get_popular_posts(20, 7) as $row) {
            if (empty($row->post_id) || (int) ($row->views ?? 0) <= 0) {
                continue;
            }
            $url = get_permalink($row->post_id);
            if ($url && isset($eligible[$url])) {
                $popular[$url] = true;
                if (count($popular) === $slots) {
                    break;
                }
            }
        }
        return $popular;
    }

    /**
     * Run one batch: check the next warm_batch URLs from the cursor, queue the missing ones.
     *
     * @param object   $plugin   The running plugin (missing_page_urls() and queue_warm_urls()).
     * @param array    $settings The plugin settings.
     * @param int|null $limit    URLs to check; warm_batch when null.
     * @param array|null $urls   The list to walk; urls() when null.
     * @return array{status:string,checked:int,missing:int,queued:int,cursor:int,total:int,time:int}
     */
    public static function run($plugin, array $settings, $limit = null, $urls = null) {
        $result = ['status' => 'ok', 'checked' => 0, 'missing' => 0, 'queued' => 0, 'cursor' => 0, 'total' => 0, 'time' => time()];

        $why = self::busy_reason($settings);
        if ($why !== '') {
            $result['status'] = 'stood down: ' . $why;
            return self::remember($result);
        }

        $urls = $urls === null ? self::urls($settings) : array_values((array) $urls);
        $total = count($urls);
        $result['total'] = $total;
        if ($total === 0) {
            $result['status'] = 'no URLs';
            return self::remember($result);
        }

        $limit = $limit === null ? (int) self::settings($settings)['warm_batch'] : (int) $limit;
        $limit = max(1, min($total, $limit));
        $cursor = ((int) get_option(self::CURSOR_OPTION, 0)) % $total;
        $batch = !empty(self::settings($settings)['warm_popular_posts']) ? self::popular_pages($urls, $limit) : [];
        $result['popular_checked'] = count($batch);
        // Always advance the ordinary cursor. Ranking can change between runs.
        $visited = 0;
        while (count($batch) < $limit && $visited < $total) {
            $batch[$urls[($cursor + $visited) % $total]] = true;
            ++$visited;
        }
        $batch = array_keys($batch);

        $missing = $plugin->missing_page_urls($batch);
        if (!is_array($missing)) {
            // No Redis or no page cache: leave the cursor where it is and try next time.
            $result['status'] = 'stood down: page cache unavailable';
            $result['cursor'] = $cursor;
            return self::remember($result);
        }

        $result['checked'] = count($batch);
        $result['missing'] = count($missing);
        $result['queued'] = $missing ? (int) $plugin->queue_warm_urls($missing) : 0;
        $result['cursor'] = ($cursor + $visited) % $total;
        update_option(self::CURSOR_OPTION, $result['cursor'], false);
        // The URLs themselves are for the caller (`warm run --now` checks them again), not the record.
        return self::remember($result) + ['missing_urls' => $missing];
    }

    /** Store the last run's figures and return them. */
    private static function remember(array $result) {
        update_option(self::LAST_OPTION, $result, false);
        return $result;
    }

    /**
     * What `wp aceredis warm status` and `wp aceredis status` show.
     *
     * @param array $settings The plugin settings.
     */
    public static function status(array $settings) {
        $clean = self::settings($settings);
        $last = get_option(self::LAST_OPTION, []);
        return [
            'enabled' => self::is_enabled($settings),
            'setting' => (bool) $clean['warm_enabled'],
            'batch' => (int) $clean['warm_batch'],
            'interval' => (int) $clean['warm_interval'],
            'max_load' => (float) $clean['warm_max_load'],
            'max_urls' => (int) $clean['warm_max_urls'],
            'next_run' => (int) wp_next_scheduled(self::HOOK),
            'cursor' => (int) get_option(self::CURSOR_OPTION, 0),
            'last' => is_array($last) ? $last : [],
        ];
    }

    /**
     * The "Cache warming" panel on the settings screen. The admin script sends every
     * aceredis_cache_settings[...] field, and SettingsExtras saves these.
     *
     * @param array $settings The plugin settings.
     */
    public static function render_settings_section(array $settings) {
        $w = self::status($settings);
        $last = $w['last'];
        $name = 'aceredis_cache_settings';
        ?>
        <div class="ace-redis-warmer" id="ace-redis-warmer">
            <h2><?php esc_html_e('Cache warming', 'ace-redis-cache'); ?></h2>
            <p class="description"><?php esc_html_e('Optional, and off by default. Every few minutes the warmer checks the next batch of pages (home, archives, terms, then the newest posts), and queues the ones with no stored copy for the background refresher. It stands down while the server load is above the limit.', 'ace-redis-cache'); ?></p>

            <div class="setting-field">
                <input type="hidden" name="<?php echo esc_attr($name); ?>[warm_enabled]" value="0" />
                <label for="aceredis_warm_enabled">
                    <input type="checkbox" name="<?php echo esc_attr($name); ?>[warm_enabled]" id="aceredis_warm_enabled" value="1" <?php checked($w['setting']); ?> />
                    <?php esc_html_e('Keep pages warm', 'ace-redis-cache'); ?>
                </label>
            </div>
            <div class="setting-field">
                <input type="hidden" name="aceredis_cache_settings[warm_popular_posts]" value="0" />
                <label for="aceredis_warm_popular_posts">
                    <input type="checkbox" id="aceredis_warm_popular_posts" name="aceredis_cache_settings[warm_popular_posts]" value="1" <?php checked(!empty($settings['warm_popular_posts'])); ?> />
                    <?php esc_html_e('Prioritise popular posts when Ace Popular Posts is active', 'ace-redis-cache'); ?>
                </label>
                <?php if (!function_exists('ace_get_popular_posts')) : ?>
                    <p class="description"><?php esc_html_e('Ace Popular Posts is unavailable on this site. The warmer will use its normal page order.', 'ace-redis-cache'); ?></p>
                <?php endif; ?>
                <p class="description"><?php esc_html_e('Use existing aggregate view counts for up to a quarter of each batch, capped at ten pages. The remaining slots continue through the normal list. ARC collects no visitor data.', 'ace-redis-cache'); ?></p>
            </div>
            <?php
            $fields = [
                'warm_batch' => [__('Pages checked per run', 'ace-redis-cache'), $w['batch'], 1, 200, 1],
                'warm_interval' => [__('Minutes between runs', 'ace-redis-cache'), $w['interval'], 5, 1440, 1],
                'warm_max_load' => [__('Stand down above this load average (0 for no limit)', 'ace-redis-cache'), $w['max_load'], 0, 256, 0.1],
                'warm_max_urls' => [__('Most pages in the list', 'ace-redis-cache'), $w['max_urls'], 1, 5000, 1],
            ];
            foreach ($fields as $key => $f) :
                ?>
                <div class="setting-field">
                    <label for="aceredis_<?php echo esc_attr($key); ?>" style="width:320px; display:inline-block;"><?php echo esc_html($f[0]); ?></label>
                    <input type="number" name="<?php echo esc_attr($name . '[' . $key . ']'); ?>" id="aceredis_<?php echo esc_attr($key); ?>" value="<?php echo esc_attr((string) $f[1]); ?>" min="<?php echo esc_attr((string) $f[2]); ?>" max="<?php echo esc_attr((string) $f[3]); ?>" step="<?php echo esc_attr((string) $f[4]); ?>" class="small-text" />
                </div>
            <?php endforeach; ?>
            <p class="description" id="ace-redis-warmer-last">
                <?php
                if ($last) {
                    echo esc_html(sprintf(
                        /* translators: 1: date and time, 2: outcome, 3: pages checked, 4: pages not stored, 5: pages queued, 6: pages in the list */
                        __('Last run %1$s UTC: %2$s, %3$d checked, %4$d not stored, %5$d queued, of %6$d pages.', 'ace-redis-cache'),
                        gmdate('Y-m-d H:i', (int) ($last['time'] ?? 0)),
                        (string) ($last['status'] ?? ''),
                        (int) ($last['checked'] ?? 0),
                        (int) ($last['missing'] ?? 0),
                        (int) ($last['queued'] ?? 0),
                        (int) ($last['total'] ?? 0)
                    ));
                } else {
                    esc_html_e('Last run: never.', 'ace-redis-cache');
                }
                ?>
            </p>
        </div>
        <?php
    }
}
