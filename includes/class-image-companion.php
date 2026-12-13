<?php
/** Optional Ace Image Enhancer integration. */
namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

final class ImageCompanion {
    /** Locate the actual basename, including versioned ZIP directories and network activation. */
    public static function installed() {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $inactive = '';
        foreach (get_plugins() as $file => $headers) {
            if (($headers['Name'] ?? '') !== 'Ace Image Enhancer') {
                continue;
            }
            if (is_plugin_active($file)) {
                return ['active', $file];
            }
            if (!$inactive) {
                $inactive = $file;
            }
        }
        // A must-use loader can provide the class without a normal plugins-list entry.
        if (class_exists('Ace_Image_Enhancer', false)) {
            return ['active', ''];
        }
        return [$inactive ? 'inactive' : 'absent', $inactive];
    }

    public static function render() {
        list($state, $file) = self::installed();
        ?>
        <div id="aceredis-image-optimisation" class="cache-type-group">
            <strong><?php esc_html_e('Image optimisation', 'ace-redis-cache'); ?></strong>
            <?php if ($state === 'active') : ?>
                <p class="description"><?php esc_html_e('Ace Image Enhancer is active. Choose the image format under Media. ARC clears cached page markup when the output format or existing image metadata changes.', 'ace-redis-cache'); ?></p>
                <?php if (current_user_can('manage_options')) : ?>
                    <a href="<?php echo esc_url(admin_url('upload.php?page=ace-image-enhancer')); ?>"><?php esc_html_e('Image Enhancer settings', 'ace-redis-cache'); ?></a>
                <?php endif; ?>
            <?php elseif ($state === 'inactive') : ?>
                <p class="description"><?php esc_html_e('Ace Image Enhancer is installed and inactive.', 'ace-redis-cache'); ?></p>
                <?php if (current_user_can('activate_plugin', $file) && (!is_network_admin() || current_user_can('manage_network_plugins'))) : ?>
                    <a href="<?php echo esc_url(wp_nonce_url(add_query_arg(['action' => 'activate', 'plugin' => $file], self_admin_url('plugins.php')), 'activate-plugin_' . $file)); ?>"><?php echo is_network_admin() ? esc_html__('Network activate Image Enhancer', 'ace-redis-cache') : esc_html__('Activate Image Enhancer', 'ace-redis-cache'); ?></a>
                <?php endif; ?>
            <?php else : ?>
                <p class="description"><?php esc_html_e('Ace Image Enhancer can generate WebP and AVIF images for your cached pages.', 'ace-redis-cache'); ?></p>
                <a href="https://lens.acemedia.ninja/"><?php esc_html_e('Get Ace Image Enhancer', 'ace-redis-cache'); ?></a>
                <?php if (current_user_can('upload_plugins')) : ?>
                    &middot; <a href="<?php echo esc_url(network_admin_url('plugin-install.php?tab=upload')); ?>"><?php esc_html_e('Upload plugin ZIP', 'ace-redis-cache'); ?></a>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    }

    private const REVISION_OPTION = 'aceredis_image_markup_revision';

    private static $revisions = [];

    /** Observe the next existing core option read, then detach until a new blog is selected. */
    public static function watch_options() {
        if (!array_key_exists(get_current_blog_id(), self::$revisions)) {
            add_filter('alloptions', [__CLASS__, 'remember_options']);
        }
    }

    public static function remember_options($options) {
        self::$revisions[get_current_blog_id()] = $options[self::REVISION_OPTION] ?? '';
        remove_filter('alloptions', [__CLASS__, 'remember_options']);
        return $options;
    }

    /** Persist a revision only when markup changes. The blog option is shared with system cron. */
    private static function scope() {
        return md5(home_url('/') . '|' . get_current_blog_id());
    }

    /** Matches the existing host-scoped page metadata purge on recovery. The :gen ending
     * uses APCu's CLI/web shared generation store as well. */
    private static function backend_key($scope) {
        $host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        return 'page_cache_meta:page_cache:arcimg-' . $scope . ':' . $host . ':v1:gen';
    }

    public static function page_key_parts($parts) {
        $blog = get_current_blog_id();
        if (!array_key_exists($blog, self::$revisions)) {
            // An early caller can precede the next ordinary core option read.
            self::remember_options(wp_load_alloptions());
        }
        $revision = self::$revisions[$blog];
        if ($revision !== '' || class_exists('Ace_Image_Enhancer', false)) {
            $parts[] = 'arcimg-' . self::scope() . '-' . ($revision !== '' ? $revision : '0');
        }
        return $parts;
    }

    /** Seed the early reader on first use or after eviction. Never overwrite a newer revision. */
    public static function publish($redis, $parts) {
        foreach ($parts as $part) {
            if (preg_match('/^arcimg-([0-9a-f]{32})-(0|[0-9a-f]{32})$/D', (string) $part, $match)) {
                $redis->rawCommand('SET', self::backend_key($match[1]), $match[2], 'NX');
                break;
            }
        }
    }

    private static function invalidate($manager) {
        $next = str_replace('-', '', wp_generate_uuid4());
        if (!update_option(self::REVISION_OPTION, $next, true)) {
            return;
        }
        self::$revisions[get_current_blog_id()] = $next;
        $host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        try {
            $redis = $manager->get_redis_connection()->get_connection();
            if ($redis && $host !== '') {
                // Old drop-ins and pages predating this integration also miss until WP republishes.
                $redis->rawCommand('DEL', 'ace:1:pagekey:' . $host . ':suffix');
                if (!$redis->rawCommand('SET', self::backend_key(self::scope()), $next)) {
                    OutageMarker::note();
                }
            } else {
                $manager->note_missed_write();
            }
        } catch (\Throwable $error) {
            OutageMarker::note();
        }
        do_action('aceredis_cache_cleared', 'image_markup');
        // Pages keyed to the previous revision can never be served again: drop them soon
        // after, rather than leaving them in Redis until their own lifetime runs out.
        if (!wp_next_scheduled(self::SWEEP_HOOK)) {
            wp_schedule_single_event(time() + 60, self::SWEEP_HOOK);
        }
    }

    private const SWEEP_HOOK = 'aceredis_image_companion_sweep';

    /** Delete this site's page entries whose image revision is no longer the current one. */
    public static function sweep($manager) {
        $host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        $current = (string) get_option(self::REVISION_OPTION, '');
        if ($host === '' || $current === '') {
            return 0;
        }
        $marker = 'arcimg-' . self::scope() . '-';
        $dead = [];
        foreach ($manager->scan_keys('*:' . $host . ':*' . $marker . '*') as $key) {
            if (preg_match('/' . $marker . '(0|[0-9a-f]{32})(?:$|:)/', (string) $key, $match) && $match[1] !== $current) {
                $dead[] = $key;
            }
        }
        return $dead ? (int) $manager->delete_keys_chunked($dead) : 0;
    }

    /** Metadata fields used to build URLs, srcsets and image dimensions. */
    private static function image_metadata($meta) {
        $meta = (array) $meta;
        $output = array_intersect_key($meta, array_flip(['file', 'width', 'height', 'original_image']));
        foreach ((array) ($meta['sizes'] ?? []) as $size => $data) {
            $output['sizes'][$size] = array_intersect_key((array) $data, array_flip(['file', 'width', 'height', 'mime-type']));
        }
        return $output;
    }

    /** Coalesce changed images per blog until the end of the editing request. */
    public static function boot($manager, array $settings = []) {
        // ARC skips Redis initialisation during plugin activation. Open it only when the
        // plugin WordPress has actually activated is Lens and its page revision must change.
        $get_manager = static function () use (&$manager, $settings) {
            if (!$manager) {
                $manager = new CacheManager(new RedisConnection($settings), $settings);
            }
            return $manager;
        };
        self::watch_options();
        add_action('switch_blog', [__CLASS__, 'watch_options'], 10, 0);
        $network_hook = 'aceredis_image_companion_network_batch';
        $network_batch = static function ($offset) use ($get_manager, $network_hook) {
            $blogs = get_sites(['network_id' => get_current_network_id(), 'fields' => 'ids', 'number' => 25, 'offset' => $offset, 'orderby' => 'id', 'order' => 'ASC']);
            foreach ($blogs as $blog) {
                switch_to_blog($blog);
                try {
                    self::invalidate($get_manager());
                } finally {
                    restore_current_blog();
                }
            }
            if (count($blogs) === 25 && !wp_next_scheduled($network_hook, [$offset + 25])) {
                wp_schedule_single_event(time() + 1, $network_hook, [$offset + 25]);
            }
        };
        add_action($network_hook, $network_batch);
        $lifecycle = static function ($file, $network) use ($get_manager, $network_batch) {
            $plugins = get_plugins();
            if (($plugins[$file]['Name'] ?? '') !== 'Ace Image Enhancer') {
                return;
            }
            if ($network && is_multisite()) {
                $network_batch(0);
            } else {
                self::invalidate($get_manager());
            }
        };
        add_action('activated_plugin', $lifecycle, 10, 2);
        add_action('deactivated_plugin', $lifecycle, 10, 2);
        add_filter('aceredis_cache_page_cache_key_parts', [__CLASS__, 'page_key_parts']);
        $pending = [];
        $new_attachments = [];
        $queue = static function () use (&$pending) {
            if (class_exists('Ace_Image_Enhancer', false)) {
                $pending[get_current_blog_id()] = true;
            }
        };
        $format_changed = static function ($old, $new) use ($queue) {
            if (($old['image_format'] ?? 'webp') !== ($new['image_format'] ?? 'webp')) {
                $queue();
            }
        };
        add_action('update_option_ace_image_enhancer_options', $format_changed, 10, 2);
        add_action('add_option_ace_image_enhancer_options', static function ($name, $value) use ($format_changed) {
            $format_changed([], $value);
        }, 10, 2);
        add_action('delete_option_ace_image_enhancer_options', $queue, 10, 0);
        add_action('add_attachment', static function ($id) use (&$new_attachments) {
            if (class_exists('Ace_Image_Enhancer', false)) {
                $new_attachments[get_current_blog_id()][$id] = true;
            }
        });
        $changing = [];
        add_action('update_post_meta', static function ($meta_id, $id, $key, $value) use (&$changing) {
            if ($key === '_wp_attachment_metadata' && class_exists('Ace_Image_Enhancer', false)) {
                $changing[get_current_blog_id()][$id] = self::image_metadata(get_post_meta($id, $key, true)) !== self::image_metadata($value);
            }
        }, 10, 4);
        $modified = static function ($meta_id, $id, $key) use ($queue, &$new_attachments) {
            if (in_array($key, ['_wp_attached_file', '_wp_attachment_metadata'], true)
                && class_exists('Ace_Image_Enhancer', false) && empty($new_attachments[get_current_blog_id()][$id])
                && wp_attachment_is_image($id)) {
                $queue();
            }
        };
        add_action('added_post_meta', static function ($meta_id, $id, $key) use ($modified, &$new_attachments) {
            // WordPress stores a new upload's file path before it fires add_attachment. A first
            // file path means no cached page can show this image yet, so treat it as a new upload.
            if ($key === '_wp_attached_file') {
                if (class_exists('Ace_Image_Enhancer', false)) {
                    $new_attachments[get_current_blog_id()][$id] = true;
                }
                return;
            }
            $modified($meta_id, $id, $key);
        }, 10, 3);
        add_action(self::SWEEP_HOOK, static function () use ($get_manager) {
            self::sweep($get_manager());
        });
        add_action('deleted_post_meta', $modified, 10, 3);
        add_action('updated_post_meta', static function ($meta_id, $id, $key) use ($modified, &$changing) {
            if ($key !== '_wp_attachment_metadata' || !empty($changing[get_current_blog_id()][$id])) {
                $modified($meta_id, $id, $key);
            }
            unset($changing[get_current_blog_id()][$id]);
        }, 10, 3);
        add_action('shutdown', static function () use (&$pending, $get_manager) {
            foreach (array_keys($pending) as $blog_id) {
                $switched = get_current_blog_id() !== $blog_id;
                if ($switched) {
                    switch_to_blog($blog_id);
                }
                try {
                    self::invalidate($get_manager());
                } finally {
                    if ($switched) {
                        restore_current_blog();
                    }
                }
            }
            $pending = [];
        }, 15);
    }
}
