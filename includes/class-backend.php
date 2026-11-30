<?php
/**
 * Which store the cache uses: Redis (the default and the recommendation) or APCu, the PHP
 * server's own memory, for a site with no Redis. The choice is always deliberate: a setting,
 * the ACEREDIS_BACKEND constant, or the offer shown when no Redis answers at set-up. The plugin
 * never switches on its own during a Redis outage, since two stores would disagree.
 *
 * Also the settings, Status and Site Health parts of the APCu store and the local memory tier.
 *
 * @package AceMedia\RedisCache
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

class Backend {

    const MARKER = 'backend-apcu';
    const OFFER_TRANSIENT = 'aceredis_backend_offer';
    const USERS_OPTION = 'aceredis_apcu_users';
    const SWITCH_ACTION = 'aceredis_use_apcu';

    private static $booted = false;

    public static function defaults() {
        return ['backend' => 'redis', 'local_tier_enabled' => false, 'local_tier_ttl' => LocalTier::DEFAULT_TTL];
    }

    /**
     * @param array $input    Submitted values.
     * @param array $existing Stored settings: a field missing from the form keeps its value.
     * @return array
     */
    public static function sanitize(array $input, array $existing = []) {
        $out = [];
        if (array_key_exists('backend', $input)) {
            $out['backend'] = ($input['backend'] === 'apcu') ? 'apcu' : 'redis';
        } elseif (isset($existing['backend'])) {
            $out['backend'] = $existing['backend'] === 'apcu' ? 'apcu' : 'redis';
        }
        if (array_key_exists('local_tier_enabled', $input)) {
            $out['local_tier_enabled'] = !empty($input['local_tier_enabled']) && $input['local_tier_enabled'] !== '0';
        }
        if (array_key_exists('local_tier_ttl', $input)) {
            $out['local_tier_ttl'] = LocalTier::clamp_ttl($input['local_tier_ttl']);
        }
        return $out;
    }

    /** "redis" or "apcu" for these settings (the constant wins). */
    public static function current($settings = null) {
        if ($settings === null) {
            $settings = (array) SettingsStore::get_settings([]);
        }
        return ApcuStore::backend((array) $settings);
    }

    public static function is_apcu($settings = null) {
        return self::current($settings) === 'apcu';
    }

    public static function boot() {
        if (self::$booted) {
            return;
        }
        self::$booted = true;
        foreach (['update_option_', 'add_option_', 'update_site_option_', 'add_site_option_'] as $hook) {
            add_action($hook . ACEREDIS_SETTINGS_OPTION, [__CLASS__, 'sync_marker'], 10, 0);
        }
        add_action('admin_notices', [__CLASS__, 'offer_notice']);
        add_action('network_admin_notices', [__CLASS__, 'offer_notice']);
        add_action('admin_post_' . self::SWITCH_ACTION, [__CLASS__, 'handle_switch']);
    }

    /**
     * The page cache drop-in runs before WordPress and cannot read settings, so the plugin keeps
     * a marker file beside the APCu state file while APCu is chosen on the settings screen.
     */
    public static function sync_marker() {
        $dir = ApcuStore::state_dir();
        $file = $dir . '/' . self::MARKER;
        $settings = (array) SettingsStore::get_settings([]);
        $apcu = (($settings['backend'] ?? 'redis') === 'apcu');
        if ($apcu) {
            if (!is_dir($dir)) {
                wp_mkdir_p($dir);
            }
            if (!is_file($file)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A one-line marker the page drop-in checks with is_file(); WP_Filesystem may need credentials here.
                @file_put_contents($file, "apcu\n");
            }
        } elseif (is_file($file)) {
            wp_delete_file($file);
        }
        self::note_user();
    }

    /** Remember which system user web requests and WP-CLI run as, to say whether both can write the state file. */
    public static function note_user() {
        if (!function_exists('posix_geteuid') || !function_exists('posix_getpwuid')) {
            return;
        }
        $who = posix_getpwuid(posix_geteuid());
        $name = is_array($who) ? (string) $who['name'] : '';
        if ($name === '') {
            return;
        }
        $kind = (PHP_SAPI === 'cli') ? 'cli' : 'web';
        $users = (array) get_option(self::USERS_OPTION, []);
        if (($users[$kind] ?? '') !== $name) {
            $users[$kind] = $name;
            update_option(self::USERS_OPTION, $users, false);
        }
    }

    /**
     * The save-time test for APCu. From a web request: APCu answers a write, read and delete,
     * and the state folder can be written. From WP-CLI (whose APCu is not the web server's):
     * only the folder, and the message says so.
     *
     * @return array{ok:bool,reason:string,message:string}
     */
    public static function probe() {
        $dir = ApcuStore::state_dir();
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        if (!is_dir($dir) || !wp_is_writable($dir)) {
            /* translators: %s: folder path */
            return ['ok' => false, 'reason' => 'apcu_state', 'message' => sprintf(__('The folder %s cannot be written. The APCu store keeps a small file there so that WP-CLI and system cron can tell the web server about changes. Make it writable by the web server and by the WP-CLI user.', 'ace-redis-cache'), $dir)];
        }
        self::note_user();
        if (PHP_SAPI === 'cli') {
            return ['ok' => true, 'reason' => '', 'message' => __('Checked from WP-CLI: the state folder is writable. APCu itself lives in the web server and can only be tested from the settings screen.', 'ace-redis-cache')];
        }
        if (!ApcuStore::apcu_ready()) {
            return ['ok' => false, 'reason' => 'apcu_missing', 'message' => __('APCu is not available to this web server (the apcu extension is missing or apc.enabled is off). Ask your host to enable APCu, or use Redis, which is the recommended choice.', 'ace-redis-cache')];
        }
        try {
            $store = ApcuStore::for_install();
            $key = 'aceredis:probe:' . wp_generate_password(8, false);
            $ok = $store->setex($key, 30, 'ok') && $store->get($key) === 'ok';
            $store->del($key);
        } catch (\Throwable $e) {
            $ok = false;
        }
        if (!$ok) {
            return ['ok' => false, 'reason' => 'apcu_write', 'message' => __('APCu did not keep a test value. It may be full or too small (apc.shm_size).', 'ace-redis-cache') . ' ' . (isset($store) ? (string) $store->getLastError() : '')];
        }
        return ['ok' => true, 'reason' => '', 'message' => __('APCu answered. Your cache lives in this server\'s memory.', 'ace-redis-cache')];
    }

    /**
     * The state file and who can write it.
     *
     * @return array<string,mixed>
     */
    public static function state_file_status() {
        $dir = ApcuStore::state_dir();
        $files = glob($dir . '/apcu-*.json') ?: [];
        $file = $files ? $files[0] : $dir . '/apcu-' . substr(md5(ApcuStore::site_prefix(ApcuStore::install_salt())), 0, 12) . '.json';
        $target = is_file($file) ? $file : $dir;
        $stat = @stat($target);
        $state = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        $users = (array) get_option(self::USERS_OPTION, []);
        $writable = [];
        foreach ($users as $kind => $user) {
            $writable[$kind] = $stat ? self::user_can_write((string) $user, $stat) : false;
        }
        return [
            'path' => $file,
            'exists' => is_file($file),
            'dir_exists' => is_dir($dir),
            'writable_here' => is_dir($dir) && wp_is_writable($target),
            'mode' => $stat ? substr(sprintf('%o', $stat['mode']), -4) : '',
            'users' => $users,
            'writable_by' => $writable,
            'seq' => is_array($state) ? (int) ($state['seq'] ?? 0) : 0,
            'queued' => is_array($state) ? count((array) ($state['ops'] ?? [])) : 0,
        ];
    }

    /** Whether a named system user may write a file or folder with this stat(). */
    private static function user_can_write($user, array $stat) {
        if ($user === '' || !function_exists('posix_getpwnam')) {
            return null;
        }
        $pw = posix_getpwnam($user);
        if (!is_array($pw)) {
            return null;
        }
        if ((int) $pw['uid'] === 0 || (int) $pw['uid'] === (int) $stat['uid']) {
            return (bool) ($stat['mode'] & 0200) || (int) $pw['uid'] === 0;
        }
        $in_group = (int) $pw['gid'] === (int) $stat['gid'];
        if (!$in_group && function_exists('posix_getgrgid')) {
            $group = posix_getgrgid((int) $stat['gid']);
            $in_group = is_array($group) && in_array($user, (array) $group['members'], true);
        }
        return $in_group ? (bool) ($stat['mode'] & 0020) : (bool) ($stat['mode'] & 0002);
    }

    /**
     * Status of the APCu store for Status, WP-CLI and Site Health. From WP-CLI the web server's
     * APCu cannot be seen, so its figures are null there.
     *
     * @return array<string,mixed>
     */
    public static function apcu_status() {
        $out = [
            'installed_here' => ApcuStore::apcu_installed(),
            'cli' => PHP_SAPI === 'cli',
            'state' => self::state_file_status(),
            'info' => null,
            'refused' => null,
        ];
        if (!$out['cli'] && ApcuStore::apcu_ready()) {
            $store = ApcuStore::for_install();
            $out['info'] = $store->info();
            $out['refused'] = $store->refused_writes();
        }
        return $out;
    }

    /** One line for WP-CLI and Site Health. */
    public static function describe(array $a) {
        if ($a['cli']) {
            return __('APCu lives in the web server\'s memory; WP-CLI cannot see it. Changes made here are passed on through the state file.', 'ace-redis-cache');
        }
        if (!$a['info']) {
            return __('APCu is not available to the web server.', 'ace-redis-cache');
        }
        $i = $a['info'];
        /* translators: 1: this site's memory, 2: APCu total, 3: free bytes, 4: expunges, 5: refused writes */
        return sprintf(__('This site uses %1$s of %2$s APCu (%3$s free); APCu has emptied itself %4$d times since PHP started; %5$d writes refused because APCu was nearly full.', 'ace-redis-cache'), size_format((int) $i['used_memory']), size_format((int) $i['maxmemory']), size_format((int) $i['apcu_available']), (int) $i['apcu_expunges'], (int) $a['refused']);
    }

    /** The local memory tier, as WP-CLI and Site Health show it. */
    public static function local_tier_status(array $settings) {
        $resolved = LocalTier::settings_from($settings);
        return [
            'enabled' => $resolved['enabled'],
            'ttl' => $resolved['ttl'],
            'constant' => defined('ACEREDIS_LOCAL_TIER'),
            'ignored' => $resolved['enabled'] && self::is_apcu($settings),
            'apcu_here' => ApcuStore::apcu_installed(),
        ];
    }

    // ------------------------------------------------------------------ set-up offer

    /**
     * When no Redis answers at set-up and the server has APCu, offer APCu once on the plugins
     * and settings screens. Redis stays the recommendation; nothing changes until a click.
     */
    public static function offer_notice() {
        if (!current_user_can('manage_options') || self::is_apcu()) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $id = $screen ? (string) $screen->id : '';
        if (strpos($id, 'plugins') === false && strpos($id, 'ace-redis-cache') === false) {
            return;
        }
        if (!ApcuStore::apcu_installed()) {
            return;
        }
        $offer = get_transient(self::OFFER_TRANSIENT);
        if ($offer === false) {
            $settings = (array) SettingsStore::get_settings([]);
            $probe = RedisConnection::probe($settings);
            $offer = $probe['ok'] ? 'no' : 'yes';
            set_transient(self::OFFER_TRANSIENT, $offer, 10 * MINUTE_IN_SECONDS);
        }
        if ($offer !== 'yes') {
            return;
        }
        $url = wp_nonce_url(admin_url('admin-post.php?action=' . self::SWITCH_ACTION), self::SWITCH_ACTION);
        echo '<div class="notice notice-info"><p><strong>' . esc_html__('Ace Redis Cache', 'ace-redis-cache') . ':</strong> ';
        echo esc_html(class_exists('\\Redis', false)
            ? __('No Redis server is answering. Redis is the recommended store. This server also has APCu, which can cache on this server only (one server, emptied when PHP restarts).', 'ace-redis-cache')
            : __('Redis (recommended) needs the phpredis extension, which this server does not have. This server has APCu, which can cache on this server only (one server, emptied when PHP restarts).', 'ace-redis-cache'));
        echo ' <a class="button" href="' . esc_url($url) . '">' . esc_html__('Use APCu on this server', 'ace-redis-cache') . '</a></p></div>';
    }

    /** The offer's button: choose APCu, then open the settings screen to switch the cache on. */
    public static function handle_switch() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to change these settings.', 'ace-redis-cache'));
        }
        check_admin_referer(self::SWITCH_ACTION);
        $settings = (array) SettingsStore::get_settings([]);
        $settings['backend'] = 'apcu';
        SettingsStore::update_settings($settings);
        self::sync_marker();
        delete_transient(self::OFFER_TRANSIENT);
        wp_safe_redirect(admin_url('options-general.php?page=ace-redis-cache&aceredis_backend=apcu'));
        exit;
    }

    // ------------------------------------------------------------------ settings screen

    public static function render_backend_field(array $settings) {
        $constant = defined('ACEREDIS_BACKEND');
        $value = self::current($settings);
        ?>
        <div class="setting-row">
            <div class="setting-label">
                <label for="aceredis_backend"><?php esc_html_e('Back end', 'ace-redis-cache'); ?></label>
            </div>
            <div class="setting-field">
                <select name="aceredis_cache_settings[backend]" id="aceredis_backend"<?php disabled($constant); ?>>
                    <option value="redis"<?php selected($value, 'redis'); ?>><?php esc_html_e('Redis (recommended)', 'ace-redis-cache'); ?></option>
                    <option value="apcu"<?php selected($value, 'apcu'); ?>><?php esc_html_e('APCu: this server\'s memory, one server only, emptied on PHP restart', 'ace-redis-cache'); ?></option>
                </select>
                <p class="description"><?php esc_html_e('Redis is the recommended store. APCu is for a site with no Redis: it works on a single server only, starts empty whenever PHP restarts, and changes made from WP-CLI or system cron show on the next page load. The Redis connection details below are not used while APCu is chosen.', 'ace-redis-cache'); ?></p>
                <?php if ($constant) : ?>
                    <p class="description"><?php esc_html_e('Set by the ACEREDIS_BACKEND constant in wp-config.php.', 'ace-redis-cache'); ?></p>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    public static function render_local_tier_fields(array $settings) {
        $resolved = LocalTier::settings_from($settings);
        $on_constant = defined('ACEREDIS_LOCAL_TIER');
        $ttl_constant = defined('ACEREDIS_LOCAL_TIER_TTL');
        ?>
        <div class="setting-row">
            <div class="setting-label">
                <label for="aceredis_local_tier_enabled"><?php esc_html_e('Local memory tier', 'ace-redis-cache'); ?></label>
            </div>
            <div class="setting-field">
                <input type="hidden" name="aceredis_cache_settings[local_tier_enabled]" value="0" />
                <label class="ace-switch">
                    <input type="checkbox" name="aceredis_cache_settings[local_tier_enabled]" id="aceredis_local_tier_enabled" value="1" <?php checked($resolved['enabled']); ?><?php disabled($on_constant); ?> />
                    <span class="ace-slider"></span>
                </label>
                <p class="description"><?php esc_html_e('Keeps the autoloaded options in this server\'s APCu for a few seconds, saving a Redis round trip on each request. It only pays when Redis is on another server or the autoloaded options are large; with Redis on this server it can be slightly slower. A change made on another web server or from WP-CLI can take up to the lifetime below to show. Ignored on the APCu back end, and does nothing without APCu.', 'ace-redis-cache'); ?></p>
            </div>
        </div>
        <div class="setting-row">
            <div class="setting-label">
                <label for="aceredis_local_tier_ttl"><?php esc_html_e('Local tier lifetime (seconds)', 'ace-redis-cache'); ?></label>
            </div>
            <div class="setting-field">
                <input type="number" name="aceredis_cache_settings[local_tier_ttl]" id="aceredis_local_tier_ttl" value="<?php echo esc_attr((string) $resolved['ttl']); ?>" min="1" max="<?php echo esc_attr((string) LocalTier::MAX_TTL); ?>" class="small-text"<?php disabled($ttl_constant); ?> />
                <p class="description"><?php esc_html_e('How long a copy may be used before Redis is asked again: 1 to 30 seconds, 5 by default.', 'ace-redis-cache'); ?></p>
            </div>
        </div>
        <?php
    }

    // ------------------------------------------------------------------ clean-up

    /**
     * Remove the APCu state folder (marker, state file, lock) and empty this site's APCu
     * entries where this process can reach them. Called on deactivation and uninstall.
     */
    public static function cleanup() {
        if (ApcuStore::apcu_ready()) {
            try { ApcuStore::for_install()->flushDb(); } catch (\Throwable $e) {} // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Best effort: APCu may already be gone.
        }
        $dir = ApcuStore::state_dir();
        if (is_dir($dir)) {
            foreach (array_merge([$dir . '/' . self::MARKER], glob($dir . '/apcu-*') ?: []) as $file) {
                if (is_file($file)) {
                    wp_delete_file($file);
                }
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Only removes the folder when it is empty, so nothing else is touched.
            @rmdir($dir);
            $parent = dirname($dir);
            if (basename($parent) === 'cache' && is_dir($parent) && count((array) scandir($parent)) === 2) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- wp-content/cache was created for this folder and is empty.
                @rmdir($parent);
            }
        }
        delete_option(self::USERS_OPTION);
        delete_transient(self::OFFER_TRANSIENT);
    }
}
