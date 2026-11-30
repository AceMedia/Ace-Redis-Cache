<?php
/**
 * Admin Settings Page Template
 *
 * @package AceMedia\RedisCache
 * @since 0.5.0
 */

if (!defined('ABSPATH')) exit;

// Variables are passed from AdminInterface::render_settings_page()
// Available: $settings, $cache_manager
if (!function_exists('aceredis_scope_traffic_light')) {
    function aceredis_scope_traffic_light($guest_state, $logged_state, $note = '') {
        $map = [
            'green' => ['label' => 'Active', 'class' => 'is-green', 'icon' => 'dashicons-yes-alt'],
            'amber' => ['label' => 'Limited', 'class' => 'is-amber', 'icon' => 'dashicons-warning'],
            'red'   => ['label' => 'Bypassed', 'class' => 'is-red', 'icon' => 'dashicons-no-alt'],
        ];

        $guest = $map[$guest_state] ?? $map['amber'];
        $logged = $map[$logged_state] ?? $map['amber'];
        $tooltip = sprintf(
            'Guest: %s. Logged-in/Admin: %s.%s',
            $guest['label'],
            $logged['label'],
            $note !== '' ? ' ' . $note : ''
        );

        ob_start();
        ?>
        <div class="ace-rc-scope-legend" tabindex="0" aria-label="<?php echo esc_attr($tooltip); ?>">
            <span class="ace-rc-scope-pill <?php echo esc_attr($guest['class']); ?>" aria-hidden="true">
                <span class="dashicons dashicons-admin-home ace-rc-scope-user-icon"></span>
                <span class="dashicons <?php echo esc_attr($guest['icon']); ?> ace-rc-scope-state-icon"></span>
            </span>
            <span class="ace-rc-scope-pill <?php echo esc_attr($logged['class']); ?>" aria-hidden="true">
                <span class="dashicons dashicons-admin-users ace-rc-scope-user-icon"></span>
                <span class="dashicons <?php echo esc_attr($logged['icon']); ?> ace-rc-scope-state-icon"></span>
            </span>
            <span class="ace-rc-scope-tooltip">
                <strong>Scope</strong>
                <span>Guest: <?php echo esc_html($guest['label']); ?></span>
                <span>Logged-in/Admin: <?php echo esc_html($logged['label']); ?></span>
                <?php if ($note !== '') : ?>
                    <span><?php echo esc_html($note); ?></span>
                <?php endif; ?>
            </span>
        </div>
        <?php
        return ob_get_clean();
    }
}

if (!function_exists('aceredis_dropin_status_bootstrap')) {
    function aceredis_dropin_status_bootstrap($type, $settings = []) {
        $plugin_root = dirname(dirname(__DIR__));
        $defs = [
            'object' => [
                'label' => 'Object Cache Drop-in',
                'source' => trailingslashit($plugin_root) . 'assets/dropins/object-cache.php',
                'target' => trailingslashit(WP_CONTENT_DIR) . 'object-cache.php',
                'signature' => 'Ace Redis Cache Drop-In',
            ],
            'advanced' => [
                'label' => 'Advanced Cache Drop-in',
                'source' => trailingslashit($plugin_root) . 'assets/dropins/advanced-cache.php',
                'target' => trailingslashit(WP_CONTENT_DIR) . 'advanced-cache.php',
                'signature' => 'Ace Redis Cache advanced-cache drop-in',
            ],
        ];

        if (!isset($defs[$type])) {
            return ['text' => 'Status unavailable', 'meta' => 'Unknown drop-in type.', 'button' => false, 'button_label' => ''];
        }

        $def = $defs[$type];
        $source_exists = file_exists($def['source']);
        $target_exists = file_exists($def['target']);
        $target_contents = $target_exists ? @file_get_contents($def['target']) : false;
        $managed = is_string($target_contents) && strpos($target_contents, $def['signature']) !== false;
        $source_hash = $source_exists ? @md5_file($def['source']) : null;
        $target_hash = is_string($target_contents) ? md5($target_contents) : null;
        $outdated = (bool) ($source_exists && $target_exists && $managed && $source_hash && $target_hash && $source_hash !== $target_hash);
        $enabled_setting = $type === 'object'
            ? (!empty($settings['enable_transient_cache']) || !empty($settings['enable_object_cache_dropin']))
            : !empty($settings['enable_page_cache']);
        $active = $type === 'object'
            ? (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache())
            : (defined('WP_CACHE') && WP_CACHE && $target_exists);
        $target_dir = dirname($def['target']);
        $target_writable = $target_exists ? wp_is_writable($def['target']) : (is_dir($target_dir) && wp_is_writable($target_dir));
        $needs_install = $enabled_setting && !$target_exists;
        $can_update = $source_exists && $target_writable && ($needs_install || ($target_exists && $managed && $outdated));

        if (!$target_exists) {
            return [
                'text' => 'Not installed in wp-content.',
                'meta' => $enabled_setting ? 'Settings say this should be deployed. Use the button to install the latest copy.' : 'Feature currently disabled in settings.',
                'button' => $can_update,
                'button_label' => 'Install Latest Drop-in',
            ];
        }

        if (!$managed) {
            return [
                'text' => 'Foreign drop-in detected.',
                'meta' => 'This plugin will not overwrite non-Ace drop-ins.',
                'button' => false,
                'button_label' => '',
            ];
        }

        if ($outdated && $active) {
            return [
                'text' => 'Active and outdated.',
                'meta' => 'The live drop-in is behind the plugin copy. Update recommended now.',
                'button' => $can_update,
                'button_label' => 'Update Drop-in',
            ];
        }

        if ($outdated) {
            return [
                'text' => 'Outdated (inactive).',
                'meta' => 'It is behind the plugin copy. You can update it without toggling settings.',
                'button' => $can_update,
                'button_label' => 'Update Drop-in',
            ];
        }

        return [
            'text' => $active ? 'Active and up to date.' : 'Installed and up to date (inactive).',
            'meta' => '',
            'button' => false,
            'button_label' => '',
        ];
    }
}

$aceredis_advanced_dropin_bootstrap = aceredis_dropin_status_bootstrap('advanced', $settings);
$aceredis_object_dropin_bootstrap = aceredis_dropin_status_bootstrap('object', $settings);
?>

<div class="wrap ace-redis-settings">
    <?php \AceMedia\RedisCache\AdminAssets::style_file('settings-scope'); ?>
    
    
    <!-- Yoast-style Two-Column Layout -->
    <div class="ace-redis-container">


        <!-- Left Sidebar Navigation -->
        <div class="ace-redis-sidebar">
            <div class="ace-redis-brand">
                <h1>
                    <svg class="ace-redis-lockup" viewBox="0 0 313 45" shape-rendering="crispEdges" aria-hidden="true" focusable="false"><path fill="currentColor" d="M177 0h2v1h-2zM281 0h2v1h-2zM176 1h4v1h-4zM185 1h2v1h-2zM279 1h5v1h-5zM19 2h2v1h-2zM176 2h4v1h-4zM184 2h4v1h-4zM277 2h7v1h-7zM19 3h2v1h-2zM176 3h4v1h-4zM184 3h4v1h-4zM276 3h2v1h-2zM279 3h4v1h-4zM11 4h18v1h-18zM139 4h2v1h-2zM176 4h4v1h-4zM185 4h2v1h-2zM234 4h2v1h-2zM279 4h4v1h-4zM10 5h20v1h-20zM136 5h6v1h-6zM176 5h4v1h-4zM231 5h6v1h-6zM278 5h4v1h-4zM19 6h2v1h-2zM131 6h12v1h-12zM176 6h4v1h-4zM226 6h12v1h-12zM278 6h4v1h-4zM19 7h2v1h-2zM129 7h7v1h-7zM138 7h6v1h-6zM176 7h4v1h-4zM224 7h7v1h-7zM233 7h6v1h-6zM278 7h4v1h-4zM19 8h2v1h-2zM129 8h7v1h-7zM139 8h6v1h-6zM158 8h2v1h-2zM175 8h5v1h-5zM185 8h2v1h-2zM202 8h2v1h-2zM224 8h7v1h-7zM234 8h6v1h-6zM250 8h2v1h-2zM269 8h2v1h-2zM278 8h4v1h-4zM286 8h2v1h-2zM305 8h2v1h-2zM19 9h2v1h-2zM128 9h5v1h-5zM140 9h6v1h-6zM155 9h6v1h-6zM172 9h8v1h-8zM184 9h4v1h-4zM199 9h5v1h-5zM223 9h5v1h-5zM235 9h6v1h-6zM247 9h6v1h-6zM266 9h6v1h-6zM278 9h4v1h-4zM283 9h6v1h-6zM302 9h6v1h-6zM19 10h2v1h-2zM128 10h5v1h-5zM139 10h7v1h-7zM153 10h9v1h-9zM170 10h10v1h-10zM183 10h6v1h-6zM197 10h7v1h-7zM223 10h5v1h-5zM236 10h5v1h-5zM245 10h9v1h-9zM264 10h9v1h-9zM278 10h12v1h-12zM300 10h9v1h-9zM19 11h2v1h-2zM128 11h5v1h-5zM138 11h7v1h-7zM152 11h3v1h-3zM157 11h5v1h-5zM168 11h4v1h-4zM174 11h6v1h-6zM184 11h4v1h-4zM195 11h4v1h-4zM201 11h3v1h-3zM223 11h5v1h-5zM237 11h3v1h-3zM243 11h4v1h-4zM249 11h6v1h-6zM262 11h4v1h-4zM268 11h6v1h-6zM278 11h5v1h-5zM285 11h6v1h-6zM299 11h3v1h-3zM304 11h5v1h-5zM8 12h24v1h-24zM128 12h5v1h-5zM138 12h6v1h-6zM151 12h4v1h-4zM157 12h6v1h-6zM168 12h4v1h-4zM175 12h5v1h-5zM184 12h4v1h-4zM195 12h4v1h-4zM202 12h2v1h-2zM223 12h5v1h-5zM230 12h2v1h-2zM238 12h1v1h-1zM243 12h4v1h-4zM250 12h5v1h-5zM262 12h4v1h-4zM269 12h6v1h-6zM278 12h5v1h-5zM286 12h5v1h-5zM298 12h4v1h-4zM304 12h6v1h-6zM7 13h26v1h-26zM128 13h5v1h-5zM137 13h2v1h-2zM140 13h4v1h-4zM150 13h4v1h-4zM158 13h6v1h-6zM167 13h4v1h-4zM176 13h4v1h-4zM184 13h4v1h-4zM194 13h4v1h-4zM202 13h2v1h-2zM223 13h5v1h-5zM230 13h2v1h-2zM242 13h4v1h-4zM251 13h4v1h-4zM261 13h4v1h-4zM270 13h6v1h-6zM278 13h4v1h-4zM287 13h4v1h-4zM297 13h4v1h-4zM305 13h6v1h-6zM19 14h2v1h-2zM128 14h5v1h-5zM137 14h2v1h-2zM140 14h4v1h-4zM150 14h4v1h-4zM159 14h5v1h-5zM167 14h4v1h-4zM176 14h4v1h-4zM184 14h4v1h-4zM194 14h4v1h-4zM203 14h1v1h-1zM223 14h5v1h-5zM230 14h2v1h-2zM242 14h3v1h-3zM251 14h4v1h-4zM261 14h4v1h-4zM271 14h5v1h-5zM278 14h4v1h-4zM287 14h4v1h-4zM297 14h4v1h-4zM306 14h5v1h-5zM19 15h2v1h-2zM128 15h5v1h-5zM136 15h2v1h-2zM140 15h4v1h-4zM150 15h4v1h-4zM159 15h6v1h-6zM167 15h4v1h-4zM176 15h4v1h-4zM184 15h4v1h-4zM194 15h4v1h-4zM223 15h5v1h-5zM230 15h2v1h-2zM242 15h2v1h-2zM251 15h4v1h-4zM261 15h4v1h-4zM272 15h3v1h-3zM278 15h4v1h-4zM287 15h4v1h-4zM297 15h4v1h-4zM306 15h6v1h-6zM19 16h2v1h-2zM128 16h5v1h-5zM135 16h2v1h-2zM140 16h4v1h-4zM150 16h4v1h-4zM160 16h6v1h-6zM167 16h4v1h-4zM176 16h4v1h-4zM184 16h4v1h-4zM194 16h4v1h-4zM223 16h5v1h-5zM230 16h2v1h-2zM251 16h4v1h-4zM261 16h4v1h-4zM273 16h1v1h-1zM278 16h4v1h-4zM287 16h4v1h-4zM297 16h4v1h-4zM307 16h6v1h-6zM19 17h2v1h-2zM128 17h5v1h-5zM135 17h2v1h-2zM140 17h4v1h-4zM150 17h4v1h-4zM161 17h5v1h-5zM167 17h4v1h-4zM176 17h4v1h-4zM184 17h4v1h-4zM194 17h4v1h-4zM223 17h5v1h-5zM230 17h2v1h-2zM251 17h4v1h-4zM261 17h4v1h-4zM278 17h4v1h-4zM287 17h4v1h-4zM297 17h4v1h-4zM308 17h5v1h-5zM19 18h2v1h-2zM39 18h2v1h-2zM128 18h5v1h-5zM134 18h2v1h-2zM140 18h4v1h-4zM150 18h4v1h-4zM161 18h3v1h-3zM167 18h4v1h-4zM176 18h4v1h-4zM184 18h4v1h-4zM194 18h4v1h-4zM223 18h5v1h-5zM230 18h2v1h-2zM243 18h3v1h-3zM251 18h4v1h-4zM261 18h4v1h-4zM278 18h4v1h-4zM287 18h4v1h-4zM297 18h4v1h-4zM308 18h3v1h-3zM19 19h2v1h-2zM37 19h3v1h-3zM128 19h7v1h-7zM141 19h3v1h-3zM150 19h4v1h-4zM161 19h2v1h-2zM167 19h4v1h-4zM176 19h4v1h-4zM184 19h4v1h-4zM194 19h5v1h-5zM223 19h5v1h-5zM230 19h2v1h-2zM242 19h6v1h-6zM251 19h4v1h-4zM261 19h4v1h-4zM278 19h4v1h-4zM287 19h4v1h-4zM297 19h4v1h-4zM308 19h2v1h-2zM8 20h2v1h-2zM19 20h2v1h-2zM30 20h2v1h-2zM34 20h5v1h-5zM128 20h7v1h-7zM140 20h3v1h-3zM150 20h4v1h-4zM160 20h2v1h-2zM167 20h4v1h-4zM176 20h4v1h-4zM184 20h4v1h-4zM195 20h5v1h-5zM223 20h5v1h-5zM230 20h2v1h-2zM242 20h8v1h-8zM251 20h4v1h-4zM261 20h4v1h-4zM278 20h4v1h-4zM287 20h4v1h-4zM297 20h4v1h-4zM307 20h2v1h-2zM3 21h8v1h-8zM19 21h2v1h-2zM30 21h7v1h-7zM128 21h6v1h-6zM139 21h3v1h-3zM150 21h4v1h-4zM159 21h2v1h-2zM167 21h4v1h-4zM176 21h4v1h-4zM184 21h4v1h-4zM196 21h5v1h-5zM223 21h5v1h-5zM230 21h2v1h-2zM242 21h13v1h-13zM261 21h4v1h-4zM278 21h4v1h-4zM287 21h4v1h-4zM297 21h4v1h-4zM306 21h2v1h-2zM2 22h10v1h-10zM19 22h2v1h-2zM29 22h9v1h-9zM128 22h6v1h-6zM138 22h3v1h-3zM150 22h4v1h-4zM158 22h2v1h-2zM167 22h4v1h-4zM176 22h4v1h-4zM184 22h4v1h-4zM197 22h5v1h-5zM223 22h5v1h-5zM230 22h2v1h-2zM242 22h4v1h-4zM248 22h7v1h-7zM261 22h4v1h-4zM278 22h4v1h-4zM287 22h4v1h-4zM297 22h4v1h-4zM305 22h2v1h-2zM3 23h36v1h-36zM128 23h12v1h-12zM150 23h4v1h-4zM157 23h2v1h-2zM167 23h4v1h-4zM176 23h4v1h-4zM184 23h4v1h-4zM198 23h5v1h-5zM223 23h5v1h-5zM230 23h2v1h-2zM242 23h4v1h-4zM251 23h4v1h-4zM261 23h4v1h-4zM278 23h4v1h-4zM287 23h4v1h-4zM297 23h4v1h-4zM304 23h2v1h-2zM3 24h35v1h-35zM128 24h12v1h-12zM150 24h4v1h-4zM156 24h2v1h-2zM167 24h4v1h-4zM176 24h4v1h-4zM184 24h4v1h-4zM199 24h5v1h-5zM223 24h5v1h-5zM230 24h2v1h-2zM242 24h4v1h-4zM251 24h4v1h-4zM261 24h4v1h-4zM278 24h4v1h-4zM287 24h4v1h-4zM297 24h4v1h-4zM303 24h2v1h-2zM4 25h4v1h-4zM10 25h4v1h-4zM16 25h4v1h-4zM22 25h4v1h-4zM28 25h4v1h-4zM34 25h3v1h-3zM128 25h5v1h-5zM136 25h4v1h-4zM150 25h7v1h-7zM167 25h4v1h-4zM176 25h4v1h-4zM184 25h4v1h-4zM199 25h4v1h-4zM223 25h5v1h-5zM230 25h2v1h-2zM242 25h4v1h-4zM251 25h4v1h-4zM261 25h4v1h-4zM278 25h4v1h-4zM287 25h4v1h-4zM297 25h7v1h-7zM6 26h29v1h-29zM128 26h5v1h-5zM137 26h4v1h-4zM150 26h6v1h-6zM167 26h4v1h-4zM176 26h4v1h-4zM184 26h4v1h-4zM199 26h4v1h-4zM223 26h5v1h-5zM230 26h2v1h-2zM242 26h4v1h-4zM251 26h4v1h-4zM261 26h4v1h-4zM278 26h4v1h-4zM287 26h4v1h-4zM297 26h6v1h-6zM8 27h25v1h-25zM128 27h5v1h-5zM137 27h4v1h-4zM150 27h5v1h-5zM167 27h4v1h-4zM176 27h4v1h-4zM184 27h4v1h-4zM199 27h4v1h-4zM223 27h5v1h-5zM230 27h2v1h-2zM242 27h4v1h-4zM251 27h4v1h-4zM261 27h4v1h-4zM278 27h4v1h-4zM287 27h4v1h-4zM297 27h5v1h-5zM11 28h19v1h-19zM128 28h5v1h-5zM138 28h4v1h-4zM150 28h4v1h-4zM167 28h4v1h-4zM176 28h4v1h-4zM184 28h4v1h-4zM199 28h4v1h-4zM223 28h5v1h-5zM230 28h2v1h-2zM242 28h4v1h-4zM251 28h4v1h-4zM261 28h4v1h-4zM278 28h4v1h-4zM287 28h4v1h-4zM297 28h4v1h-4zM127 29h6v1h-6zM138 29h4v1h-4zM150 29h4v1h-4zM167 29h4v1h-4zM176 29h4v1h-4zM184 29h4v1h-4zM199 29h4v1h-4zM223 29h5v1h-5zM230 29h2v1h-2zM242 29h4v1h-4zM251 29h4v1h-4zM261 29h4v1h-4zM278 29h4v1h-4zM287 29h4v1h-4zM297 29h4v1h-4zM127 30h6v1h-6zM139 30h4v1h-4zM149 30h5v1h-5zM166 30h5v1h-5zM176 30h4v1h-4zM183 30h5v1h-5zM199 30h4v1h-4zM223 30h5v1h-5zM241 30h5v1h-5zM251 30h4v1h-4zM260 30h5v1h-5zM277 30h5v1h-5zM287 30h4v1h-4zM296 30h5v1h-5zM126 31h7v1h-7zM139 31h4v1h-4zM148 31h6v1h-6zM165 31h6v1h-6zM176 31h4v1h-4zM182 31h6v1h-6zM199 31h4v1h-4zM223 31h5v1h-5zM240 31h6v1h-6zM251 31h4v1h-4zM259 31h6v1h-6zM276 31h6v1h-6zM287 31h4v1h-4zM295 31h6v1h-6zM125 32h2v1h-2zM128 32h5v1h-5zM140 32h4v1h-4zM147 32h2v1h-2zM150 32h4v1h-4zM164 32h2v1h-2zM167 32h4v1h-4zM176 32h4v1h-4zM181 32h2v1h-2zM184 32h4v1h-4zM199 32h4v1h-4zM223 32h5v1h-5zM239 32h2v1h-2zM242 32h4v1h-4zM249 32h6v1h-6zM258 32h2v1h-2zM261 32h4v1h-4zM275 32h2v1h-2zM278 32h4v1h-4zM287 32h4v1h-4zM294 32h2v1h-2zM297 32h4v1h-4zM125 33h2v1h-2zM128 33h6v1h-6zM140 33h5v1h-5zM146 33h2v1h-2zM150 33h5v1h-5zM163 33h2v1h-2zM167 33h5v1h-5zM176 33h6v1h-6zM184 33h5v1h-5zM190 33h2v1h-2zM199 33h4v1h-4zM223 33h7v1h-7zM238 33h2v1h-2zM242 33h5v1h-5zM248 33h2v1h-2zM251 33h5v1h-5zM257 33h2v1h-2zM261 33h5v1h-5zM274 33h2v1h-2zM278 33h5v1h-5zM287 33h5v1h-5zM293 33h2v1h-2zM297 33h5v1h-5zM310 33h2v1h-2zM13 34h15v1h-15zM124 34h2v1h-2zM128 34h8v1h-8zM140 34h7v1h-7zM150 34h6v1h-6zM162 34h2v1h-2zM167 34h6v1h-6zM176 34h5v1h-5zM184 34h11v1h-11zM198 34h5v1h-5zM224 34h7v1h-7zM237 34h2v1h-2zM242 34h7v1h-7zM251 34h7v1h-7zM261 34h6v1h-6zM273 34h2v1h-2zM278 34h7v1h-7zM287 34h7v1h-7zM297 34h6v1h-6zM309 34h2v1h-2zM9 35h23v1h-23zM123 35h2v1h-2zM130 35h6v1h-6zM141 35h6v1h-6zM150 35h7v1h-7zM160 35h3v1h-3zM167 35h8v1h-8zM176 35h4v1h-4zM185 35h6v1h-6zM193 35h10v1h-10zM225 35h8v1h-8zM236 35h2v1h-2zM243 35h6v1h-6zM252 35h6v1h-6zM261 35h8v1h-8zM272 35h2v1h-2zM279 35h6v1h-6zM288 35h6v1h-6zM297 35h7v1h-7zM307 35h3v1h-3zM7 36h27v1h-27zM123 36h2v1h-2zM131 36h5v1h-5zM142 36h5v1h-5zM151 36h7v1h-7zM159 36h2v1h-2zM169 36h10v1h-10zM186 36h5v1h-5zM194 36h8v1h-8zM227 36h10v1h-10zM244 36h5v1h-5zM253 36h5v1h-5zM263 36h10v1h-10zM280 36h5v1h-5zM289 36h5v1h-5zM298 36h7v1h-7zM306 36h2v1h-2zM5 37h31v1h-31zM122 37h2v1h-2zM132 37h3v1h-3zM143 37h3v1h-3zM152 37h8v1h-8zM170 37h8v1h-8zM187 37h3v1h-3zM195 37h6v1h-6zM228 37h8v1h-8zM245 37h3v1h-3zM254 37h3v1h-3zM264 37h8v1h-8zM281 37h3v1h-3zM290 37h3v1h-3zM299 37h8v1h-8zM3 38h35v1h-35zM122 38h2v1h-2zM133 38h2v1h-2zM144 38h2v1h-2zM153 38h6v1h-6zM171 38h6v1h-6zM188 38h2v1h-2zM196 38h4v1h-4zM229 38h6v1h-6zM246 38h2v1h-2zM255 38h2v1h-2zM265 38h6v1h-6zM282 38h2v1h-2zM291 38h2v1h-2zM300 38h6v1h-6zM2 39h37v1h-37zM121 39h3v1h-3zM133 39h1v1h-1zM144 39h1v1h-1zM154 39h3v1h-3zM172 39h4v1h-4zM188 39h1v1h-1zM197 39h1v1h-1zM230 39h4v1h-4zM246 39h1v1h-1zM255 39h1v1h-1zM266 39h4v1h-4zM282 39h1v1h-1zM291 39h1v1h-1zM301 39h3v1h-3zM1 40h39v1h-39zM155 40h1v1h-1zM174 40h1v1h-1zM232 40h1v1h-1zM268 40h1v1h-1zM290 40h2v1h-2zM302 40h1v1h-1zM289 41h2v1h-2zM288 42h2v1h-2zM287 43h2v1h-2zM286 44h2v1h-2z"/><path fill="#f39510" d="M33 0h1v1h-1zM21 1h4v1h-4zM21 2h6v1h-6zM21 3h4v1h-4zM36 3h1v1h-1zM4 4h1v1h-1zM35 4h3v1h-3zM74 4h5v1h-5zM3 5h3v1h-3zM34 5h5v1h-5zM70 5h8v1h-8zM2 6h5v1h-5zM12 6h7v1h-7zM21 6h7v1h-7zM35 6h3v1h-3zM67 6h10v1h-10zM3 7h3v1h-3zM11 7h5v1h-5zM17 7h2v1h-2zM21 7h2v1h-2zM24 7h5v1h-5zM36 7h1v1h-1zM64 7h12v1h-12zM4 8h1v1h-1zM11 8h5v1h-5zM17 8h2v1h-2zM21 8h2v1h-2zM24 8h5v1h-5zM62 8h13v1h-13zM88 8h2v1h-2zM105 8h2v1h-2zM12 9h4v1h-4zM17 9h2v1h-2zM21 9h2v1h-2zM24 9h4v1h-4zM61 9h14v1h-14zM85 9h6v1h-6zM102 9h6v1h-6zM13 10h6v1h-6zM21 10h6v1h-6zM59 10h16v1h-16zM83 10h9v1h-9zM100 10h9v1h-9zM58 11h17v1h-17zM81 11h4v1h-4zM87 11h6v1h-6zM99 11h3v1h-3zM104 11h5v1h-5zM38 12h1v1h-1zM57 12h8v1h-8zM69 12h5v1h-5zM81 12h4v1h-4zM88 12h6v1h-6zM98 12h4v1h-4zM104 12h6v1h-6zM37 13h3v1h-3zM56 13h7v1h-7zM65 13h9v1h-9zM80 13h4v1h-4zM89 13h6v1h-6zM97 13h4v1h-4zM105 13h6v1h-6zM2 14h1v1h-1zM9 14h10v1h-10zM21 14h10v1h-10zM38 14h1v1h-1zM55 14h7v1h-7zM63 14h6v1h-6zM70 14h4v1h-4zM80 14h4v1h-4zM90 14h5v1h-5zM97 14h4v1h-4zM106 14h5v1h-5zM1 15h3v1h-3zM8 15h5v1h-5zM14 15h5v1h-5zM21 15h5v1h-5zM27 15h5v1h-5zM55 15h6v1h-6zM62 15h1v1h-1zM66 15h2v1h-2zM70 15h4v1h-4zM80 15h4v1h-4zM91 15h3v1h-3zM97 15h4v1h-4zM106 15h6v1h-6zM2 16h1v1h-1zM8 16h5v1h-5zM14 16h5v1h-5zM21 16h5v1h-5zM27 16h5v1h-5zM54 16h6v1h-6zM66 16h1v1h-1zM70 16h4v1h-4zM80 16h4v1h-4zM92 16h1v1h-1zM97 16h4v1h-4zM107 16h6v1h-6zM8 17h5v1h-5zM14 17h5v1h-5zM21 17h5v1h-5zM27 17h5v1h-5zM54 17h5v1h-5zM65 17h2v1h-2zM70 17h4v1h-4zM80 17h4v1h-4zM97 17h4v1h-4zM108 17h5v1h-5zM9 18h4v1h-4zM14 18h5v1h-5zM21 18h5v1h-5zM27 18h4v1h-4zM53 18h6v1h-6zM64 18h2v1h-2zM70 18h4v1h-4zM80 18h4v1h-4zM97 18h4v1h-4zM108 18h3v1h-3zM10 19h9v1h-9zM21 19h9v1h-9zM53 19h6v1h-6zM63 19h2v1h-2zM70 19h4v1h-4zM80 19h4v1h-4zM97 19h4v1h-4zM108 19h2v1h-2zM53 20h5v1h-5zM63 20h1v1h-1zM70 20h4v1h-4zM80 20h4v1h-4zM97 20h4v1h-4zM107 20h2v1h-2zM53 21h5v1h-5zM62 21h2v1h-2zM70 21h4v1h-4zM80 21h4v1h-4zM97 21h4v1h-4zM106 21h2v1h-2zM53 22h5v1h-5zM61 22h2v1h-2zM70 22h4v1h-4zM80 22h4v1h-4zM97 22h4v1h-4zM105 22h2v1h-2zM0 23h2v1h-2zM53 23h6v1h-6zM60 23h2v1h-2zM70 23h4v1h-4zM80 23h4v1h-4zM97 23h4v1h-4zM104 23h2v1h-2zM0 24h3v1h-3zM54 24h5v1h-5zM60 24h1v1h-1zM70 24h4v1h-4zM80 24h4v1h-4zM97 24h4v1h-4zM103 24h2v1h-2zM0 25h3v1h-3zM8 25h2v1h-2zM14 25h2v1h-2zM20 25h2v1h-2zM26 25h2v1h-2zM32 25h2v1h-2zM54 25h7v1h-7zM70 25h4v1h-4zM80 25h4v1h-4zM97 25h7v1h-7zM1 26h3v1h-3zM54 26h6v1h-6zM70 26h4v1h-4zM80 26h4v1h-4zM97 26h6v1h-6zM55 27h6v1h-6zM70 27h4v1h-4zM80 27h4v1h-4zM97 27h5v1h-5zM55 28h6v1h-6zM70 28h4v1h-4zM80 28h4v1h-4zM97 28h4v1h-4zM56 29h7v1h-7zM70 29h5v1h-5zM80 29h4v1h-4zM97 29h4v1h-4zM55 30h10v1h-10zM70 30h5v1h-5zM80 30h4v1h-4zM96 30h5v1h-5zM54 31h2v1h-2zM58 31h16v1h-16zM80 31h4v1h-4zM95 31h6v1h-6zM54 32h2v1h-2zM59 32h15v1h-15zM80 32h4v1h-4zM94 32h2v1h-2zM97 32h4v1h-4zM53 33h2v1h-2zM61 33h13v1h-13zM80 33h5v1h-5zM93 33h2v1h-2zM97 33h5v1h-5zM110 33h2v1h-2zM52 34h2v1h-2zM70 34h5v1h-5zM80 34h6v1h-6zM92 34h2v1h-2zM97 34h6v1h-6zM109 34h2v1h-2zM51 35h2v1h-2zM70 35h5v1h-5zM78 35h10v1h-10zM91 35h2v1h-2zM97 35h7v1h-7zM107 35h3v1h-3zM51 36h2v1h-2zM70 36h6v1h-6zM77 36h2v1h-2zM82 36h10v1h-10zM98 36h7v1h-7zM106 36h2v1h-2zM50 37h2v1h-2zM71 37h7v1h-7zM83 37h8v1h-8zM99 37h8v1h-8zM49 38h2v1h-2zM72 38h5v1h-5zM84 38h6v1h-6zM100 38h6v1h-6zM49 39h3v1h-3zM73 39h2v1h-2zM85 39h4v1h-4zM101 39h3v1h-3zM87 40h1v1h-1zM102 40h1v1h-1z"/></svg>
                    <span class="screen-reader-text"><?php esc_html_e('Ace Redis Cache', 'ace-redis-cache'); ?></span>
                </h1>
                <p class="ace-redis-version"><span><?php esc_html_e('Version', 'ace-redis-cache'); ?></span><span><?php echo esc_html(ACEREDIS_CACHE_VERSION); ?></span></p>
            </div>
            <nav class="nav-tab-wrapper">
                <a href="#connection" class="nav-tab nav-tab-active"><span class="ace-rc-tab-icon"></span><span>Connection</span></a>
                <a href="#caching" class="nav-tab"><span class="ace-rc-tab-icon"></span><span>Caching</span></a>
                <a href="#exclusions" class="nav-tab"><span class="ace-rc-tab-icon"></span><span>Exclusions</span></a>
                <?php if (class_exists('WooCommerce')) : ?>
                <a href="#woocommerce" class="nav-tab"><span class="ace-rc-tab-icon"></span><span>WooCommerce</span></a>
                <?php endif; ?>
                <a href="#diagnostics" class="nav-tab"><span class="ace-rc-tab-icon"></span><span>Diagnostics</span></a>
            </nav>
            
            <!-- Cache Action Buttons -->
            <div class="cache-actions-panel">
                <h4><?php esc_html_e('Cache Actions', 'ace-redis-cache'); ?></h4>
                <div class="cache-action-buttons" style="<?php echo empty($settings['enabled']) ? 'display:none;' : ''; ?>">
                    <button type="button" id="ace-redis-cache-flush-btn" class="button button-secondary cache-action-btn is-danger">
                        <span class="dashicons dashicons-trash" aria-hidden="true"></span>
                        <?php esc_html_e('Clear All Cache', 'ace-redis-cache'); ?>
                    </button>
                    <?php if (\AceMedia\RedisCache\BlockCache::instance()) : ?>
                    <button type="button" class="button button-secondary cache-action-btn ace-rc-quick-action" data-tab="caching" data-target="ace-block-cache-flush-btn">
                        <span class="dashicons dashicons-screenoptions" aria-hidden="true"></span>
                        <?php esc_html_e('Clear Block Cache', 'ace-redis-cache'); ?>
                    </button>
                    <?php endif; ?>
                    <button type="button" class="button button-secondary cache-action-btn ace-rc-quick-action" data-tab="diagnostics" data-target="ace-redis-cache-test-btn">
                        <span class="dashicons dashicons-admin-plugins" aria-hidden="true"></span>
                        <?php esc_html_e('Test Connection', 'ace-redis-cache'); ?>
                    </button>
                    <?php if (!empty($settings['enable_opcache_helpers'])) : ?>
                    <button type="button" class="button button-secondary cache-action-btn ace-rc-quick-action" data-tab="diagnostics" data-target="ace-redis-opcache-reset">
                        <span class="dashicons dashicons-update" aria-hidden="true"></span>
                        <?php esc_html_e('Refresh OPcache', 'ace-redis-cache'); ?>
                    </button>
                    <?php endif; ?>
                    <div id="ace-redis-cache-purge-status" class="cache-purge-status" aria-live="polite"></div>
                </div>
            </div>
        </div>
        
        <!-- Main Content Area -->
        <div class="ace-redis-content">

    <?php settings_errors(); ?>
            <!-- Settings Success/Error Messages -->
            <div id="ace-redis-messages" style="display: none;"></div>
            
            <form id="ace-redis-settings-form" method="post" class="ace-redis-form">

                        
                <!-- Connection Tab -->
                <div id="connection" class="tab-content active">
                    <h2>Redis Connection Settings</h2>
                
                <div class="settings-form">
                    <?php \AceMedia\RedisCache\Backend::render_backend_field((array) $settings); ?>
                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="enable_cache">Enable Cache</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[enabled]" id="enable_cache" value="1" <?php checked($settings['enabled']); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <p class="description">Enable or disable Redis caching system</p>
                        </div>
                    </div>
                    
                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="redis_host">Redis Host</label>
                        </div>
                        <div class="setting-field">
                            <input type="text" name="aceredis_cache_settings[host]" id="redis_host" value="<?php echo esc_attr($settings['host']); ?>" class="regular-text" placeholder="127.0.0.1" />
                            <p class="description">Redis server hostname or IP address</p>
                        </div>
                    </div>
                    
                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="redis_port">Redis Port</label>
                        </div>
                        <div class="setting-field">
                            <input type="number" name="aceredis_cache_settings[port]" id="redis_port" value="<?php echo esc_attr($settings['port']); ?>" min="1" max="65535" class="small-text" />
                            <p class="description">Redis server port (default: 6379)</p>
                        </div>
                    </div>

            
                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="redis_password">Password</label>
                        </div>
                        <div class="setting-field">
                            <input type="password" name="aceredis_cache_settings[password]" id="redis_password" value="<?php echo esc_attr($settings['password']); ?>" class="regular-text" autocomplete="new-password" />
                            <p class="description">Redis AUTH password (leave empty if no authentication required)</p>
                        </div>
                    </div>
                    
                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="enable_tls">TLS Encryption</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[enable_tls]" id="enable_tls" value="1" <?php checked($settings['enable_tls'] ?? 1); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <p class="description">Enable TLS encryption (recommended for AWS Valkey/ElastiCache)</p>
                        </div>
                    </div>
                    <?php
                    // Username, socket, database and key prefix (each may be taken over by a wp-config constant).
                    \AceMedia\RedisCache\ConnectionSettings::render_fields((array) $settings, 'rows');
                    \AceMedia\RedisCache\Sentinel::render_fields((array) $settings);
                    \AceMedia\RedisCache\ClusterAdapter::render_fields((array) $settings);
                    \AceMedia\RedisCache\Backend::render_local_tier_fields((array) $settings);
                    $aceredis_dropin_hint = !empty($settings['enable_page_cache'])
                        ? array_merge(\AceMedia\RedisCache\ClusterAdapter::dropin_constants_hint((array) $settings), \AceMedia\RedisCache\Sentinel::dropin_constants_hint((array) $settings), \AceMedia\RedisCache\ConnectionSettings::dropin_constants_hint((array) $settings))
                        : [];
                    if ($aceredis_dropin_hint) :
                    ?>
                    <div class="setting-row">
                        <div class="setting-label"><?php esc_html_e('Page cache drop-in', 'ace-redis-cache'); ?></div>
                        <div class="setting-field">
                            <p class="description"><?php esc_html_e('The page cache drop-in runs before WordPress and cannot read these settings. For it to connect the same way, add these lines to wp-config.php:', 'ace-redis-cache'); ?></p>
                            <pre><?php echo esc_html(implode("\n", $aceredis_dropin_hint)); ?></pre>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php \AceMedia\RedisCache\AdminAssets::script_file('settings-toggle'); ?>
            
            <!-- Caching Tab -->
            <div id="caching" class="tab-content">
                <h2>Caching Options</h2>
                <div class="ace-rc-scope-panel" id="ace-rc-scope-panel">
                    <div class="ace-rc-scope-panel-toggle">
                        <h3>Traffic Scope Guide</h3>
                        <button type="button" class="button button-secondary" id="ace-rc-scope-panel-toggle-btn" aria-expanded="true">
                            <span class="dashicons dashicons-visibility"></span>
                            <span class="ace-rc-scope-panel-toggle-text">Hide guide</span>
                        </button>
                    </div>
                    <div class="ace-rc-scope-panel-body">
                        <p class="description">These icons show who each caching feature applies to. Guest traffic can use persistent page/object/transient cache. Logged-in, admin, AJAX, REST, and WooCommerce session requests use runtime-only behavior for those layers.</p>
                        <div class="ace-rc-scope-overview">
                            <span class="ace-rc-scope-overview-item">
                                <span class="dashicons dashicons-admin-home ace-rc-scope-inline-icon"></span>
                                <strong>Guest traffic</strong>
                            </span>
                            <span class="ace-rc-scope-overview-item">
                                <span class="dashicons dashicons-admin-users ace-rc-scope-inline-icon"></span>
                                <strong>Logged-in/Admin traffic</strong>
                            </span>
                            <span class="ace-rc-scope-overview-item">
                                <span class="dashicons dashicons-yes-alt ace-rc-scope-inline-icon" style="color:#2e7d32;"></span>
                                <span>Active</span>
                            </span>
                            <span class="ace-rc-scope-overview-item">
                                <span class="dashicons dashicons-warning ace-rc-scope-inline-icon" style="color:#d48a00;"></span>
                                <span>Limited / partial</span>
                            </span>
                            <span class="ace-rc-scope-overview-item">
                                <span class="dashicons dashicons-no-alt ace-rc-scope-inline-icon" style="color:#c62828;"></span>
                                <span>Bypassed</span>
                            </span>
                        </div>
                        <div class="ace-rc-scope-explainer">
                            <div class="ace-rc-scope-explainer-item">
                                <strong>Page, object, and transient cache</strong>
                                Guest requests can persist through Redis. Logged-in and admin-side requests are intentionally runtime-only.
                            </div>
                            <div class="ace-rc-scope-explainer-item">
                                <strong>Minification, static assets, and OPcache helpers</strong>
                                These are broader delivery/runtime features, so they can still apply beyond guest-only cache persistence.
                            </div>
                        </div>
                    </div>
                </div>
                
                <div class="settings-form">
                    <div class="setting-row">
                        <div class="setting-label">
                            <label>Cache Types</label>
                        </div>
                        <div class="setting-field">
                            <!-- Page Cache toggle + options -->
                            <div class="cache-type-group" style="margin-bottom:16px;">
                                <div class="cache-type-toggle">
                                    <label class="ace-switch" style="margin-right:16px;">
                                        <input type="checkbox" name="aceredis_cache_settings[enable_page_cache]" id="enable_page_cache" value="1" <?php checked($settings['enable_page_cache'] ?? (($settings['mode'] ?? 'full') === 'full')); ?> />
                                    <span class="ace-slider"></span>
                                    </label>
                                    <span><strong>Enable Full Page Cache</strong></span>
                                </div>
                                <div class="cache-type-options" style="margin-left:48px; margin-top:8px;">
                                    <?php echo wp_kses_post(aceredis_scope_traffic_light('green', 'red', 'Full page cache is guest/frontend only.')); ?>
                                    <label for="ttl_page" style="width:140px; display:inline-block;">Page Cache TTL</label>
                                    <input type="number" name="aceredis_cache_settings[ttl_page]" id="ttl_page" value="<?php echo esc_attr($settings['ttl_page'] ?? $settings['ttl']); ?>" min="60" max="604800" class="small-text" />
                                    <span>seconds</span>
                                    <br />
                                    <label for="page_cache_max_ttl" style="width:140px; display:inline-block; margin-top:6px;">Page Cache Max TTL</label>
                                    <input type="number" name="aceredis_cache_settings[page_cache_max_ttl]" id="page_cache_max_ttl" value="<?php echo esc_attr($settings['page_cache_max_ttl'] ?? 0); ?>" min="0" max="2592000" class="small-text" />
                                    <span>seconds</span>
                                    <p class="description" style="margin-top:4px;">Upper bound on how long a page stays in Redis, TTL plus stale-while-revalidate grace together. 0 turns it off (the default); otherwise 60 to 2592000.</p>
                                    <div id="ace-rc-advanced-dropin-box" style="margin-top:8px; font-size:12px; line-height:1.4;">
                                        <strong>Advanced Cache Drop-in:</strong>
                                        <span class="ace-rc-dropin-status"><?php echo esc_html($aceredis_advanced_dropin_bootstrap['text']); ?></span>
                                        <button type="button" class="button button-secondary ace-rc-dropin-update" data-dropin="advanced" style="<?php echo !empty($aceredis_advanced_dropin_bootstrap['button']) ? 'margin-left:8px;' : 'display:none; margin-left:8px;'; ?>"><?php echo esc_html($aceredis_advanced_dropin_bootstrap['button_label'] ?: 'Update Drop-in'); ?></button>
                                        <div class="ace-rc-dropin-meta" style="margin-top:4px; color:#666;"><?php echo esc_html($aceredis_advanced_dropin_bootstrap['meta']); ?></div>
                                    </div>
                                </div>
                            </div>

                            <?php \AceMedia\RedisCache\ImageCompanion::render(); ?>

                            <!-- Object Cache toggle + options -->
                            <div class="cache-type-group">
                                <div class="cache-type-toggle">
                                    <label class="ace-switch" style="margin-right:16px;">
                                        <input type="checkbox" name="aceredis_cache_settings[enable_object_cache]" id="enable_object_cache" value="1" <?php checked($settings['enable_object_cache'] ?? (($settings['mode'] ?? 'full') === 'object')); ?> />
                                    <span class="ace-slider"></span>
                                    </label>
                                    <span><strong>Enable Object Cache</strong> <span class="description">(transients, blocks)</span></span>
                                </div>
                                <div class="cache-type-options" style="margin-left:48px; margin-top:8px;">
                                    <?php echo wp_kses_post(aceredis_scope_traffic_light('green', 'amber', 'Logged-in/admin requests still use per-request runtime cache, but not Redis persistence.')); ?>
                                    <label for="ttl_object" style="width:140px; display:inline-block;">Object Cache TTL</label>
                                    <input type="number" name="aceredis_cache_settings[ttl_object]" id="ttl_object" value="<?php echo esc_attr($settings['ttl_object'] ?? $settings['ttl']); ?>" min="60" max="604800" class="small-text" />
                                    <span>seconds</span>
                                    <br />
                                    <label for="object_cache_max_ttl" style="width:140px; display:inline-block; margin-top:6px;">Object Cache Max TTL</label>
                                    <input type="number" name="aceredis_cache_settings[object_cache_max_ttl]" id="object_cache_max_ttl" value="<?php echo esc_attr($settings['object_cache_max_ttl'] ?? 86400); ?>" min="0" max="2592000" class="small-text" />
                                    <span>seconds</span>
                                    <p class="description" style="margin-top:4px;">Every object cache key, transients included, expires within this many seconds even when a plugin asks for longer (a week-long transient is stored for a day at the default 86400). 0 turns the cap off; otherwise 60 to 2592000. ACEREDIS_OC_MAX_TTL in wp-config overrides it.</p>
                                    <p class="description" style="margin-top:6px;">You can enable one or both cache types. Object cache controls transients and optional block caching.</p>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="setting-row" id="transient-cache-row" style="<?php echo (!empty($settings['enable_object_cache']) || ($settings['mode'] ?? '') === 'object') ? '' : 'display: none;'; ?>">
                        <div class="setting-label">
                            <label for="enable_transient_cache">Transient Cache <span id="ace-rc-transient-status" style="display:inline-block; margin-left:6px; font-size:11px; padding:2px 6px; border-radius:10px; background:#ddd; color:#333; vertical-align:middle;">&nbsp;</span></label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[enable_transient_cache]" id="enable_transient_cache" value="1" <?php checked(!empty($settings['enable_transient_cache'])); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <?php echo wp_kses_post(aceredis_scope_traffic_light('green', 'red', 'Transient persistence is only for guest/frontend traffic.')); ?>
                            <p class="description">Persist WordPress transients (including site transients) in Redis. Respects your transient exclusions. When enabled, we deploy an object-cache drop-in so WordPress routes transients to Redis. Ensure WP_CACHE is true.</p>
                            <div id="ace-rc-transient-tips" class="ace-rc-tips" style="margin-top:8px; font-size:12px; line-height:1.4;">
                                <!-- Dynamic health tips injected here -->
                            </div>
                            <div id="ace-rc-object-dropin-box" style="margin-top:10px; font-size:12px; line-height:1.4;">
                                <strong>Object Cache Drop-in:</strong>
                                <span class="ace-rc-dropin-status"><?php echo esc_html($aceredis_object_dropin_bootstrap['text']); ?></span>
                                <button type="button" class="button button-secondary ace-rc-dropin-update" data-dropin="object" style="<?php echo !empty($aceredis_object_dropin_bootstrap['button']) ? 'margin-left:8px;' : 'display:none; margin-left:8px;'; ?>"><?php echo esc_html($aceredis_object_dropin_bootstrap['button_label'] ?: 'Update Drop-in'); ?></button>
                                <div class="ace-rc-dropin-meta" style="margin-top:4px; color:#666;"><?php echo esc_html($aceredis_object_dropin_bootstrap['meta']); ?></div>
                            </div>
                        </div>
                    </div>

                    

                    
                    
                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="enable_minification">Minification</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[enable_minification]" id="enable_minification" value="1" <?php checked($settings['enable_minification'] ?? 0); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <?php echo wp_kses_post(aceredis_scope_traffic_light('green', 'green')); ?>
                            <p class="description">Enable HTML, CSS, and JavaScript minification where this plugin processes the response.</p>
                        </div>
                    </div>

                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="enable_compression">Compression</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[enable_compression]" id="enable_compression" value="1" <?php checked($settings['enable_compression'] ?? 0); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <?php echo wp_kses_post(aceredis_scope_traffic_light('green', 'amber', 'Compression mainly affects cached guest responses and any shared output processing.')); ?>
                            <p class="description">Compress cached content to reduce size and bandwidth.</p>
                            <?php
                                $aceredis_brotli_available = function_exists('brotli_compress');
                                $aceredis_gzip_available = function_exists('gzencode') || function_exists('gzcompress');
                                $aceredis_php_mm = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
                                $aceredis_method = $settings['compression_method'] ?? 'brotli';
                                $aceredis_available_methods = [];
                                if ($aceredis_brotli_available) { $aceredis_available_methods[] = 'brotli'; }
                                if ($aceredis_gzip_available) { $aceredis_available_methods[] = 'gzip'; }
                                if (count($aceredis_available_methods) === 1) {
                                    $aceredis_method = $aceredis_available_methods[0];
                                } elseif (!in_array($aceredis_method, ['brotli', 'gzip'], true)) {
                                    $aceredis_method = !empty($aceredis_available_methods) ? $aceredis_available_methods[0] : 'brotli';
                                } elseif (!empty($aceredis_available_methods) && !in_array($aceredis_method, $aceredis_available_methods, true)) {
                                    $aceredis_method = in_array('gzip', $aceredis_available_methods, true) ? 'gzip' : $aceredis_available_methods[0];
                                }
                            ?>
                            <div class="compression-methods" style="margin-top:8px;">
                                <label style="margin-right: 12px; opacity: <?php echo $aceredis_brotli_available ? '1' : '0.5'; ?>;">
                                    <input type="radio" name="aceredis_cache_settings[compression_method]" value="brotli" <?php checked($aceredis_method, 'brotli'); ?> <?php disabled(!$aceredis_brotli_available); ?> />
                                    Brotli <?php if (!$aceredis_brotli_available) echo '(not available)'; ?>
                                </label>
                                <label style="opacity: <?php echo $aceredis_gzip_available ? '1' : '0.5'; ?>;">
                                    <input type="radio" name="aceredis_cache_settings[compression_method]" value="gzip" <?php checked($aceredis_method, 'gzip'); ?> <?php disabled(!$aceredis_gzip_available); ?> />
                                    Gzip <?php if (!$aceredis_gzip_available) echo '(not available)'; ?>
                                </label>
                            </div>
                            <p class="description">If a method is unavailable in PHP, it will be greyed out. Runtime detected: PHP <?php echo esc_html($aceredis_php_mm); ?>.</p>
                            <?php if (!$aceredis_brotli_available || !$aceredis_gzip_available): ?>
                            <details style="margin-top:10px;">
                                <summary style="cursor:pointer;">Install commands for missing compression methods</summary>
                                <div style="margin-top:8px;">
                                    <?php if (!$aceredis_brotli_available): ?>
                                    <p style="margin:6px 0;"><strong>Brotli missing:</strong></p>
                                    <pre style="white-space:pre-wrap;">sudo apt update
sudo apt install -y php<?php echo esc_html($aceredis_php_mm); ?>-brotli || sudo apt install -y php-brotli
sudo phpenmod -v <?php echo esc_html($aceredis_php_mm); ?> -s fpm brotli || true
sudo systemctl restart php<?php echo esc_html($aceredis_php_mm); ?>-fpm
php -m | grep -i brotli</pre>
                                    <?php endif; ?>
                                    <?php if (!$aceredis_gzip_available): ?>
                                    <p style="margin:6px 0;"><strong>Gzip (zlib) missing:</strong></p>
                                    <pre style="white-space:pre-wrap;">sudo apt update
sudo apt install -y php<?php echo esc_html($aceredis_php_mm); ?>-common zlib1g
sudo systemctl restart php<?php echo esc_html($aceredis_php_mm); ?>-fpm
php -m | grep -i zlib</pre>
                                    <?php endif; ?>
                                </div>
                            </details>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="enable_browser_cache_headers">Browser Cache Headers</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[enable_browser_cache_headers]" id="enable_browser_cache_headers" value="1" <?php checked($settings['enable_browser_cache_headers'] ?? 0); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <?php echo wp_kses_post(aceredis_scope_traffic_light('green', 'red', 'This only applies on guest page-cache hits.')); ?>
                            <p class="description">Send public Cache-Control headers on page cache HITs to allow browser/proxy reuse.</p>
                            <div style="margin-top:8px;">
                                <label for="browser_cache_max_age" style="width:140px; display:inline-block;">Max-Age</label>
                                <input type="number" name="aceredis_cache_settings[browser_cache_max_age]" id="browser_cache_max_age" value="<?php echo esc_attr($settings['browser_cache_max_age'] ?? ($settings['ttl_page'] ?? 3600)); ?>" min="60" max="604800" class="small-text" /> seconds
                            </div>
                            <label style="margin-top:8px; display:block;">
                                <input type="checkbox" name="aceredis_cache_settings[send_cache_meta_headers]" value="1" <?php checked($settings['send_cache_meta_headers'] ?? 0); ?> />
                                Send diagnostic cache meta headers (X-AceRedisCache-*)
                            </label>
                            <p class="description">Includes age, expires, compression, dynamic stats to aid debugging. Disable in production for minimal overhead.</p>
                        </div>
                    </div>
                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="page_cache_logged_in">Serve cached pages to logged-in users</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[page_cache_logged_in]" id="page_cache_logged_in" value="1" <?php checked($settings['page_cache_logged_in'] ?? 0); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <?php echo wp_kses_post(aceredis_scope_traffic_light('green', 'amber', 'Front end only. Never wp-admin, AJAX, REST, previews, editor requests with ?context=edit, the Customizer, POST requests or ?aceredis_nocache=1.')); ?>
                            <p class="description">Signed-in visitors get their own cached copy of each front-end page, kept apart from the guest copy and shared only within a group. The toolbar is rendered fresh for each visitor and every security token on the page is swapped for theirs, so nothing from one user reaches another. A copy is only served while fresh and is dropped whenever the page is purged. Authors and contributors are never served one, as their edit links differ per person.</p>
                            <div style="margin-top:8px;">
                                <label style="display:block;"><input type="checkbox" name="aceredis_cache_settings[page_cache_li_admins]" value="1" <?php checked($settings['page_cache_li_admins'] ?? 1); ?> /> Administrators</label>
                                <label style="display:block;"><input type="checkbox" name="aceredis_cache_settings[page_cache_li_editors]" value="1" <?php checked($settings['page_cache_li_editors'] ?? 1); ?> /> Editors (can edit everyone's posts)</label>
                                <label style="display:block;"><input type="checkbox" name="aceredis_cache_settings[page_cache_li_readers]" value="1" <?php checked($settings['page_cache_li_readers'] ?? 1); ?> /> Subscribers and other members who cannot edit</label>
                            </div>
                            <p class="description">Responses carry <code>X-AceRedisCache-Variant</code> (for example <code>li-editor-ab</code>). A page that still names the user (their email address, a comment form's "Logged in as") is never stored; sites can add their own checks with the <code>aceredis_logged_in_store_block</code> filter.</p>
                        </div>
                    </div>
                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="member_object_cache_read">Signed-in object cache reads</label>
                        </div>
                        <div class="setting-field">
                            <label style="display:block;"><input type="checkbox" name="aceredis_cache_settings[member_object_cache_read]" id="member_object_cache_read" value="1" <?php checked($settings['member_object_cache_read'] ?? 1); ?> /> Signed-in front-end pages read the shared object cache</label>
                            <label style="display:block;"><input type="checkbox" name="aceredis_cache_settings[admin_object_cache_read]" id="admin_object_cache_read" value="1" <?php checked($settings['admin_object_cache_read'] ?? 0); ?> /> wp-admin screens read the shared object cache</label>
                            <p class="description">Signed-in requests never write to the object cache, and a change they make still clears the shared copy. Without these they skip Redis entirely and re-read every option, term and meta row from the database. The wp-admin read covers plain screen loads only; AJAX, REST, cron, updates and form posts stay uncached. Needs the object-cache drop-in. <code>ACEREDIS_OC_MEMBER_READ</code> and <code>ACEREDIS_OC_ADMIN_READ</code> in wp-config override these.</p>
                        </div>
                    </div>
                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="admin_query_cache">wp-admin query cache</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[admin_query_cache]" id="admin_query_cache" value="1" <?php checked($settings['admin_query_cache'] ?? 0); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <?php echo wp_kses_post(aceredis_scope_traffic_light('red', 'green', 'wp-admin only.')); ?>
                            <p class="description">Keeps the results of slow, repeated wp-admin reads for a short time and drops them the moment the data under them changes: the posts list month filter, the media library month filter, the custom fields key list and the media modal's audio/video checks. Plugins can cache their own admin reads with <code>aceredis_admin_cache_remember()</code> and clear them with <code>aceredis_admin_cache_bump()</code>.</p>
                            <div style="margin-top:8px;">
                                <label for="admin_query_cache_ttl" style="width:140px; display:inline-block;">Keep for up to</label>
                                <input type="number" name="aceredis_cache_settings[admin_query_cache_ttl]" id="admin_query_cache_ttl" value="<?php echo esc_attr($settings['admin_query_cache_ttl'] ?? 300); ?>" min="30" max="3600" class="small-text" /> seconds
                            </div>
                        </div>
                    </div>
                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="enable_static_asset_cache">Static Asset Cache</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[enable_static_asset_cache]" id="enable_static_asset_cache" value="1" <?php checked($settings['enable_static_asset_cache'] ?? 0); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <?php echo wp_kses_post(aceredis_scope_traffic_light('green', 'green')); ?>
                            <p class="description">Set long-lived Cache-Control headers (public, immutable) and apply cache-busting query params to same-origin asset URLs.</p>
                            <div style="margin-top:8px;">
                                <label for="static_asset_cache_ttl" style="width:140px; display:inline-block;">Static TTL</label>
                                <input type="number" name="aceredis_cache_settings[static_asset_cache_ttl]" id="static_asset_cache_ttl" value="<?php echo esc_attr($settings['static_asset_cache_ttl'] ?? 604800); ?>" min="86400" max="31536000" class="regular-text" style="max-width:160px;" /> seconds
                                <p class="description" style="margin-top:4px;">Recommended: 7 days (604800) – 1 year (31536000). Values outside 1d–1y are clamped.</p>
                            </div>
                            <?php $aceredis_server_headers_detected = !empty($static_header_probe['checked']) && !empty($static_header_probe['detected']); ?>
                            <label style="margin-top:8px; display:block; <?php echo $aceredis_server_headers_detected ? 'opacity:0.5;' : ''; ?>">
                                <input type="checkbox" name="aceredis_cache_settings[manage_static_cache_via_htaccess]" id="manage_static_cache_via_htaccess" value="1"
                                    <?php checked($settings['manage_static_cache_via_htaccess'] ?? 0); ?>
                                    <?php disabled($aceredis_server_headers_detected); ?> />
                                Manage static cache headers via site-root .htaccess (Apache only)
                            </label>
                            <?php if ($aceredis_server_headers_detected): ?>
                                <p class="description" style="margin-top:4px; color:#2e7d32;">&#10003; Server-level headers already detected — .htaccess management disabled to avoid conflicts.</p>
                            <?php else: ?>
                                <p class="description">Writes a small managed block to <code>.htaccess</code> for static file Cache-Control and Expires headers when the server is not already doing it.</p>
                            <?php endif; ?>

                            <label style="margin-top:8px; display:block;">
                                <input type="checkbox" name="aceredis_cache_settings[prefer_existing_static_cache_headers]" id="prefer_existing_static_cache_headers" value="1" <?php checked($settings['prefer_existing_static_cache_headers'] ?? 1); ?> />
                                Prefer existing server/CDN static headers
                            </label>
                            <p class="description">If long-lived cache headers are already detected, the plugin removes its managed .htaccess block to avoid duplicate logic.</p>

                            <?php if (!empty($static_header_probe['checked'])): ?>
                                <?php if ($aceredis_server_headers_detected): ?>
                                    <p class="description" style="margin-top:8px; color:#2e7d32;">&#10003; Server is already sending long-lived static cache headers<?php echo !empty($static_header_probe['cache_control']) ? ' (<code>' . esc_html($static_header_probe['cache_control']) . '</code>)' : '.'; ?></p>
                                <?php else: ?>
                                    <p class="description" style="margin-top:8px; color:#b26a00;">Probe did not detect long-lived static cache headers<?php echo !empty($static_header_probe['cache_control']) ? ': ' . esc_html($static_header_probe['cache_control']) : '.'; ?> Enable .htaccess management above, or apply the server configuration below.</p>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php
                            $aceredis_htaccess_ttl = (int)($settings['static_asset_cache_ttl'] ?? 604800);
                            if ($aceredis_htaccess_ttl < 86400) { $aceredis_htaccess_ttl = 86400; }
                            if ($aceredis_htaccess_ttl > 31536000) { $aceredis_htaccess_ttl = 31536000; }
                            $aceredis_htaccess_years  = $aceredis_htaccess_ttl >= 31536000 ? '1 year'   : ($aceredis_htaccess_ttl >= 2592000 ? '1 month' : '1 week');
                            $aceredis_abspath_str     = esc_js(ABSPATH);
                            $aceredis_site_root       = rtrim(ABSPATH, '/\\');
                            ?>
                            <details class="ace-server-config-details" <?php echo !empty($static_header_probe['checked']) && empty($static_header_probe['detected']) ? 'open' : ''; ?>>
                                <summary>
                                    Server Configuration Instructions
                                    <?php if ($aceredis_server_headers_detected): ?>
                                        <span class="ace-config-badge ace-config-badge--detected">&#10003; already applied</span>
                                    <?php else: ?>
                                        <span class="ace-config-badge ace-config-badge--missing">not yet detected</span>
                                    <?php endif; ?>
                                </summary>
                                <div class="ace-server-config-body">
                                    <p class="ace-snippet-intro">Apply one of these at the server level instead of using the .htaccess toggle above. Apache and Nginx options are provided.</p>

                                    <div class="ace-snippet-block">
                                        <p class="ace-snippet-label">Apache — add to <code><?php echo esc_html($aceredis_site_root); ?>/.htaccess</code></p>
                                        <div class="ace-snippet-wrap">
                                            <pre id="ace-htaccess-rules"><?php
echo esc_html(
'# BEGIN Ace Redis Cache - Static Asset Headers
<IfModule mod_expires.c>
    ExpiresActive On
    ExpiresDefault                              "access plus 1 month"
    ExpiresByType text/html                     "access plus 0 seconds"
    ExpiresByType text/css                      "access plus ' . $aceredis_htaccess_years . '"
    ExpiresByType application/javascript        "access plus ' . $aceredis_htaccess_years . '"
    ExpiresByType text/javascript               "access plus ' . $aceredis_htaccess_years . '"
    ExpiresByType application/x-javascript      "access plus ' . $aceredis_htaccess_years . '"
    ExpiresByType image/jpeg                    "access plus ' . $aceredis_htaccess_years . '"
    ExpiresByType image/png                     "access plus ' . $aceredis_htaccess_years . '"
    ExpiresByType image/gif                     "access plus ' . $aceredis_htaccess_years . '"
    ExpiresByType image/webp                    "access plus ' . $aceredis_htaccess_years . '"
    ExpiresByType image/avif                    "access plus ' . $aceredis_htaccess_years . '"
    ExpiresByType image/svg+xml                 "access plus ' . $aceredis_htaccess_years . '"
    ExpiresByType image/x-icon                  "access plus ' . $aceredis_htaccess_years . '"
    ExpiresByType font/woff                     "access plus ' . $aceredis_htaccess_years . '"
    ExpiresByType font/woff2                    "access plus ' . $aceredis_htaccess_years . '"
    ExpiresByType application/font-woff2        "access plus ' . $aceredis_htaccess_years . '"
    ExpiresByType application/x-font-woff       "access plus ' . $aceredis_htaccess_years . '"
    ExpiresByType application/x-font-ttf        "access plus ' . $aceredis_htaccess_years . '"
    ExpiresByType font/opentype                 "access plus ' . $aceredis_htaccess_years . '"
    ExpiresByType video/mp4                     "access plus ' . $aceredis_htaccess_years . '"
    ExpiresByType application/pdf               "access plus 1 month"
</IfModule>
<IfModule mod_headers.c>
    <FilesMatch "\.(css|js|png|jpg|jpeg|gif|webp|avif|svg|ico|woff|woff2|ttf|eot|otf|mp4|pdf)$">
        Header set Cache-Control "public, max-age=' . $aceredis_htaccess_ttl . ', immutable"
        Header unset ETag
    </FilesMatch>
    FileETag None
</IfModule>
# END Ace Redis Cache - Static Asset Headers'
);
                                            ?></pre>
                                            <button type="button" class="ace-copy-btn" data-target="ace-htaccess-rules">Copy</button>
                                        </div>
                                    </div>

                                    <div class="ace-snippet-block">
                                        <p class="ace-snippet-label">Nginx — add inside your <code>server {}</code> block</p>
                                        <div class="ace-snippet-wrap">
                                            <pre id="ace-nginx-rules"><?php
echo esc_html(
'# Ace Redis Cache - Static Asset Headers (Nginx)
location ~* \.(css|js|png|jpg|jpeg|gif|webp|avif|svg|ico|woff|woff2|ttf|eot|otf|mp4|pdf)$ {
    expires ' . $aceredis_htaccess_ttl . 's;
    add_header Cache-Control "public, max-age=' . $aceredis_htaccess_ttl . ', immutable";
    add_header X-Content-Type-Options "nosniff";
    etag off;
    access_log off;
}

# Reload after editing:
# sudo nginx -t && sudo systemctl reload nginx'
);
                                            ?></pre>
                                            <button type="button" class="ace-copy-btn" data-target="ace-nginx-rules">Copy</button>
                                        </div>
                                    </div>

                                    <p class="ace-snippet-footer">After applying, save settings here and the probe will re-run to confirm detection. The <em>Manage via .htaccess</em> option above will then be automatically disabled.</p>
                                </div>
                            </details>

                            <p class="description" style="margin-top:8px;">Legacy proxy mode remains disabled. The plugin now relies on long-lived headers plus filemtime-based asset URL versioning.</p>
                            <?php if (empty($settings['enable_minification'])): ?>
                                <p class="description" style="margin-top:8px; color:#d63638;">Tip: Enable Minification above for smaller CSS/JS when using long-lived asset caching.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php
                    $aceredis_bc_on_constant = defined('ACEREDIS_BLOCK_CACHE');
                    $aceredis_bc_legacy = \AceMedia\RedisCache\BlockCache::legacy_module_active();
                    $aceredis_bc_woo = class_exists('WooCommerce');
                    $aceredis_bc = \AceMedia\RedisCache\BlockCache::instance();
                    $aceredis_bc_stats = $aceredis_bc ? $aceredis_bc->get_stats(7) : null;
                    $aceredis_bc_today = $aceredis_bc_stats ? reset($aceredis_bc_stats['days']) : null;
                    ?>
                    <div class="setting-row" id="ace-block-cache-row">
                        <div class="setting-label">
                            <label for="block_cache_enabled">Block Cache</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[block_cache_enabled]" id="block_cache_enabled" value="1" <?php checked($settings['block_cache_enabled'] ?? 0); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <?php echo wp_kses_post(aceredis_scope_traffic_light('green', empty($settings['block_cache_logged_in']) ? 'red' : 'amber', 'Visitors with items in the cart always get a live render.')); ?>
                            <p class="description">Keeps the rendered HTML of expensive dynamic blocks in Redis and replays it, with the scripts, styles and Interactivity API state the block needs, so add to cart and other interactions keep working. Each block is refreshed when a product or post it shows changes, and the pages showing it are purged (including Varnish).</p>
                            <?php if ($aceredis_bc_on_constant): ?>
                                <p class="description" style="color:#d63638;">ACEREDIS_BLOCK_CACHE is set to <?php echo ACEREDIS_BLOCK_CACHE ? 'true' : 'false'; ?> in wp-config.php and overrides this toggle.</p>
                            <?php endif; ?>
                            <?php if ($aceredis_bc_legacy): ?>
                                <p class="description" style="color:#d63638;">The ace-block-html-cache mu-plugin is active, so this module stands aside. Remove the mu-plugin to use this instead.</p>
                            <?php endif; ?>
                            <div class="ace-block-cache-options" style="margin-top:8px;">
                                <?php if ($aceredis_bc_woo): ?>
                                <p><label><input type="checkbox" name="aceredis_cache_settings[block_cache_woo]" value="1" <?php checked($settings['block_cache_woo'] ?? 1); ?> /> WooCommerce product blocks (Product Collection, Handpicked, Newest, On Sale, Best Sellers, Top Rated, Products by Category)</label>
                                <?php if (!\AceMedia\RedisCache\BlockCache::woo_role_safe()): ?><br /><span class="description">Role, B2B or membership pricing (or tax by customer address) detected: signed-in users always get a live render of these.</span><?php endif; ?></p>
                                <?php endif; ?>
                                <p><label><input type="checkbox" name="aceredis_cache_settings[block_cache_query]" value="1" <?php checked($settings['block_cache_query'] ?? 1); ?> /> Query Loop blocks (not ones that inherit the page query)</label></p>
                                <p><label><input type="checkbox" name="aceredis_cache_settings[block_cache_latest_posts]" value="1" <?php checked($settings['block_cache_latest_posts'] ?? 1); ?> /> Latest Posts</label></p>
                                <p><label><input type="checkbox" name="aceredis_cache_settings[block_cache_custom]" value="1" <?php checked($settings['block_cache_custom'] ?? 1); ?> /> Custom blocks added with the <code>aceredis_block_cache_custom_blocks</code> filter</label></p>
                                <p><label><input type="checkbox" name="aceredis_cache_settings[block_cache_logged_in]" value="1" <?php checked($settings['block_cache_logged_in'] ?? 0); ?> /> Cache for logged-in users too (per role, role-safe blocks only)</label></p>
                                <p><label for="block_cache_ttl" style="width:140px; display:inline-block;">Block cache TTL</label>
                                <input type="number" name="aceredis_cache_settings[block_cache_ttl]" id="block_cache_ttl" value="<?php echo esc_attr($settings['block_cache_ttl'] ?? 43200); ?>" min="300" max="604800" class="small-text" style="width:90px;" /> seconds</p>
                            </div>
                            <div class="ace-block-cache-stats" style="margin-top:8px; font-size:12px; line-height:1.5;">
                                <?php if ($aceredis_bc_stats): $aceredis_bc_totals = $aceredis_bc_stats['totals']; ?>
                                    <p><strong>Today:</strong> <?php echo (int) ($aceredis_bc_today['hits'] ?? 0); ?> hits, <?php echo esc_html(number_format(($aceredis_bc_today['saved_ms'] ?? 0) / 1000, 1)); ?> s render time saved, <?php echo (int) ($aceredis_bc_today['saved_queries'] ?? 0); ?> queries saved.
                                    <br /><strong>Last 7 days:</strong> <?php echo (int) $aceredis_bc_totals['hits']; ?> hits, <?php echo (int) $aceredis_bc_totals['misses']; ?> misses, <?php echo esc_html(number_format($aceredis_bc_totals['saved_ms'] / 1000, 1)); ?> s saved, <?php echo (int) $aceredis_bc_totals['saved_queries']; ?> queries saved.</p>
                                    <?php if ($aceredis_bc_stats['blocks']): ?>
                                    <table class="widefat striped" style="max-width:640px;"><thead><tr><th>Profile / block</th><th>Hits</th><th>Misses</th><th>Avg render</th><th>Time saved</th><th>Queries saved</th></tr></thead><tbody>
                                    <?php foreach ($aceredis_bc_stats['blocks'] as $aceredis_bc_block => $aceredis_bc_row): ?>
                                        <tr><td><code><?php echo esc_html(str_replace('|', ' / ', $aceredis_bc_block)); ?></code></td><td><?php echo (int) $aceredis_bc_row['hits']; ?></td><td><?php echo (int) $aceredis_bc_row['misses']; ?></td><td><?php echo esc_html($aceredis_bc_row['avg_ms']); ?> ms</td><td><?php echo esc_html(number_format($aceredis_bc_row['saved_ms'] / 1000, 1)); ?> s</td><td><?php echo (int) $aceredis_bc_row['saved_queries']; ?></td></tr>
                                    <?php endforeach; ?>
                                    </tbody></table>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <?php if (get_transient('aceredis_varnish_present') === 'yes'): ?><p>Varnish detected: block refreshes also ban the affected pages there.</p><?php endif; ?>
                                <p><button type="button" class="button button-secondary" id="ace-block-cache-flush-btn" <?php disabled(!$aceredis_bc); ?>>Flush block cache</button> <span id="ace-block-cache-flush-status" aria-live="polite"></span></p>
                            </div>
                        </div>
                    </div>
                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="enable_dynamic_microcache">Dynamic Microcache</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[enable_dynamic_microcache]" id="enable_dynamic_microcache" value="1" <?php checked($settings['enable_dynamic_microcache'] ?? 0); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <?php echo wp_kses_post(aceredis_scope_traffic_light('green', 'red', 'Dynamic microcache only applies inside guest page-cache flows.')); ?>
                            <p class="description">Short-lived (1-60s) microcache for dynamic block HTML to reduce repeated renders under burst traffic.</p>
                            <div style="margin-top:8px;">
                                <label for="dynamic_microcache_ttl" style="width:140px; display:inline-block;">Microcache TTL</label>
                                <input type="number" name="aceredis_cache_settings[dynamic_microcache_ttl]" id="dynamic_microcache_ttl" value="<?php echo esc_attr($settings['dynamic_microcache_ttl'] ?? 10); ?>" min="1" max="60" class="small-text" /> seconds
                            </div>
                        </div>
                    </div>
                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="enable_opcache_helpers">OPcache Helpers</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[enable_opcache_helpers]" id="enable_opcache_helpers" value="1" <?php checked($settings['enable_opcache_helpers'] ?? 0); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <?php echo wp_kses_post(aceredis_scope_traffic_light('green', 'green', 'These helpers act on server-level PHP OPcache, not per-user page/object cache state.')); ?>
                            <p class="description">Refresh this site's private PHP files in OPcache and lightly prime hot files after deployment or settings changes. Shared code is preserved.</p>
                        </div>
                    </div>
                </div>

                <h2><?php esc_html_e('Edge and Proxy Caches', 'ace-redis-cache'); ?></h2>
                <p class="description"><?php esc_html_e('Optional support for caches in front of this site. Everything here is off unless you switch it on.', 'ace-redis-cache'); ?></p>
                <div class="settings-form">
                    <?php \AceMedia\RedisCache\EdgeHeaders::render_settings_rows((array) $settings, 'div'); ?>
                </div>
                <?php
                \AceMedia\RedisCache\VarnishBridge::render_settings_section((array) $settings);
                \AceMedia\RedisCache\CloudflarePurge::render_settings_section((array) $settings);
                \AceMedia\RedisCache\CacheWarmer::render_settings_section((array) $settings);
                ?>
                <h2><?php esc_html_e('Offline home page', 'ace-redis-cache'); ?></h2>
                <div class="setting-field">
                    <input type="hidden" name="aceredis_cache_settings[enable_service_worker]" value="0" />
                    <label><input type="checkbox" name="aceredis_cache_settings[enable_service_worker]" value="1" <?php checked(!empty($settings['enable_service_worker'])); ?> /> <?php esc_html_e('Offer a public offline message when a signed-out visitor opens the home page without a connection', 'ace-redis-cache'); ?></label>
                    <p class="description"><?php esc_html_e('ARC stores its own offline screen and icon. It leaves existing web apps in charge. On path-based multisite, individual subsites can use this feature, but the network root cannot claim their paths.', 'ace-redis-cache'); ?></p>
                    <label for="aceredis-offline-message"><?php esc_html_e('Public offline message', 'ace-redis-cache'); ?></label>
                    <input id="aceredis-offline-message" type="text" maxlength="240" name="aceredis_cache_settings[offline_message]" value="<?php echo esc_attr($settings['offline_message'] ?? ''); ?>" />
                </div>
                <?php if (is_multisite()) : ?>
                    <div class="setting-field">
                        <label for="aceredis-offline-sites"><?php esc_html_e('Site IDs allowed to use the offline home page', 'ace-redis-cache'); ?></label>
                        <input id="aceredis-offline-sites" type="text" name="aceredis_cache_settings[offline_blog_ids]" value="<?php echo esc_attr($settings['offline_blog_ids'] ?? ''); ?>" />
                        <p class="description"><?php esc_html_e('Separate site IDs with commas. An empty list enables no sites.', 'ace-redis-cache'); ?></p>
                    </div>
                <?php endif; ?>
                <h2><?php esc_html_e('Critical CSS', 'ace-redis-cache'); ?></h2>
                <div class="setting-field">
                    <input type="hidden" name="aceredis_cache_settings[enable_critical_css]" value="0" />
                    <label><input type="checkbox" name="aceredis_cache_settings[enable_critical_css]" value="1" <?php checked(!empty($settings['enable_critical_css'])); ?> /> <?php esc_html_e('Use verified critical CSS builds from the active theme', 'ace-redis-cache'); ?></label>
                    <p class="description"><?php esc_html_e('For public pages with a matching build and one content-hashed theme stylesheet. Other pages use their normal stylesheet.', 'ace-redis-cache'); ?></p>
                </div>
                <h2><?php esc_html_e('Browser resource hints', 'ace-redis-cache'); ?></h2>
                <div class="setting-field">
                    <input type="hidden" name="aceredis_cache_settings[enable_resource_hints]" value="0" />
                    <label><input type="checkbox" name="aceredis_cache_settings[enable_resource_hints]" value="1" <?php checked(!empty($settings['enable_resource_hints'])); ?> /> <?php esc_html_e('Preload the local WOFF2 font used for body text when the theme declares one', 'ace-redis-cache'); ?></label>
                </div>
                <div class="setting-field">
                    <input type="hidden" name="aceredis_cache_settings[enable_ml_preloading]" value="0" />
                    <label><input type="checkbox" name="aceredis_cache_settings[enable_ml_preloading]" value="1" <?php checked(!empty($settings['enable_ml_preloading'])); ?> /> <?php esc_html_e('Prefetch a likely next post using aggregate navigation counts', 'ace-redis-cache'); ?></label>
                    <p class="description"><?php esc_html_e('Train the site model with wp aceredis navigation train. Eligible public posts can prefetch one matching link using the WordPress speculation rules. ARC collects no visitor history.', 'ace-redis-cache'); ?></p>
                </div>
                <div class="setting-field">
                    <label for="aceredis-hint-hosts"><?php esc_html_e('Preconnect to these HTTPS asset hosts', 'ace-redis-cache'); ?></label>
                    <textarea id="aceredis-hint-hosts" name="aceredis_cache_settings[resource_hint_hosts]" rows="2"><?php echo esc_textarea($settings['resource_hint_hosts'] ?? ''); ?></textarea>
                    <p class="description"><?php esc_html_e('Optional. Enter one hostname per line, highest priority first. The browser can connect to up to two hosts when WordPress has queued their assets. Only list hosts that can receive a connection before visitor consent.', 'ace-redis-cache'); ?></p>
                </div>
                <?php
                ?>
            </div>
            
            <!-- Exclusions Tab -->
            <div id="exclusions" class="tab-content">
                <h2>Cache Exclusions</h2>
                <p class="description">Configure patterns to exclude specific content from caching. Use one pattern per line.</p>
                
                <div class="settings-form">
                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="exclude_sitemaps">Exclude Sitemaps</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[exclude_sitemaps]" id="exclude_sitemaps" value="1" <?php checked($settings['exclude_sitemaps'] ?? 0); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <p class="description">Exclude sitemap URLs from full page cache when they are already cached elsewhere or need fresher regeneration.</p>
                        </div>
                    </div>
                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="custom_cache_exclusions">Cache Key Exclusions</label>
                        </div>
                        <div class="setting-field">
                            <textarea name="aceredis_cache_settings[custom_cache_exclusions]" id="custom_cache_exclusions" rows="8" class="large-text code"><?php echo esc_textarea($settings['custom_cache_exclusions'] ?? ''); ?></textarea>
                            <p class="description">
                                Exclude cache keys matching these patterns (supports wildcards: *, ?).<br>
                                Example: <code>user_meta_*</code>, <code>temporary_*</code>
                            </p>
                        </div>
                    </div>
                    
                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="custom_transient_exclusions">Transient Exclusions</label>
                        </div>
                        <div class="setting-field">
                            <textarea name="aceredis_cache_settings[custom_transient_exclusions]" id="custom_transient_exclusions" rows="6" class="large-text code"><?php echo esc_textarea($settings['custom_transient_exclusions'] ?? ''); ?></textarea>
                            <p class="description">
                                Exclude WordPress transients from caching.<br>
                                Example: <code>wc_session_*</code>, <code>_transient_feed_*</code>
                            </p>
                        </div>
                    </div>
                    
                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="custom_content_exclusions">Content Exclusions</label>
                        </div>
                        <div class="setting-field">
                            <textarea name="aceredis_cache_settings[custom_content_exclusions]" id="custom_content_exclusions" rows="6" class="large-text code"><?php echo esc_textarea($settings['custom_content_exclusions'] ?? ''); ?></textarea>
                            <p class="description">
                                Exclude pages containing these text patterns from minification.<br>
                                Example: <code>&lt;script id="sensitive"&gt;</code>, <code>data-no-minify</code>
                            </p>
                        </div>
                    </div>
                    
                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="excluded_blocks">Block Exclusions</label>
                        </div>
                        <div class="setting-field">
                            <textarea name="aceredis_cache_settings[excluded_blocks]" id="excluded_blocks" rows="6" class="large-text code"><?php echo esc_textarea($settings['excluded_blocks'] ?? ''); ?></textarea>
                            <p class="description">
                                Exclude specific Gutenberg blocks from block-level caching.<br>
                                Example: <code>core/html</code>, <code>custom/dynamic-*</code>
                            </p>
                            <label style="margin-top:8px; display:block;">
                                <input type="checkbox" name="aceredis_cache_settings[exclude_basic_blocks]" value="1" <?php checked($settings['exclude_basic_blocks'] ?? 0); ?> />
                                Exclude common basic blocks (paragraph, heading, list, image, gallery)
                            </label>
                            <label style="margin-top:8px; display:block;">
                                <input type="checkbox" name="aceredis_cache_settings[dynamic_excluded_blocks]" value="1" <?php checked($settings['dynamic_excluded_blocks'] ?? 0); ?> />
                                Treat excluded blocks as dynamic (remove them from page cache and re-render each request)
                            </label>
                            <p class="description">When enabled, every block pattern listed above (and the basic set if selected) is stripped out of the cached HTML and rendered fresh at runtime while the rest of the page remains fully cached.</p>
                        </div>
                    </div>
                </div>
                
                <div class="exclusion-help">
                    <h4>📋 Exclusion Pattern Guidelines:</h4>
                    <ul>
                        <li><strong>Wildcards</strong>: Use <code>*</code> to match any characters, <code>?</code> for single character</li>
                        <li><strong>Comments</strong>: Add lines starting with <code>#</code> to document your exclusion patterns</li>
                        <li><strong>Clear All</strong>: Leave textareas empty to disable that exclusion type completely</li>
                    </ul>
                </div>
            </div>

            <?php if (class_exists('WooCommerce')) : ?>
            <div id="woocommerce" class="tab-content">
                <h2>WooCommerce Performance</h2>
                <p class="description">
                    These settings apply WooCommerce-specific performance patches. They only appear because WooCommerce is active on this site.
                    They complement the main caching toggles above; changes take effect immediately and do not require a deployment.
                </p>

                <div class="settings-form">
                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="wc_page_cache_customers">Cached pages for logged-in customers</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[wc_page_cache_customers]" id="wc_page_cache_customers" value="1" <?php checked($settings['wc_page_cache_customers'] ?? 0); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <?php echo wp_kses_post(aceredis_scope_traffic_light('red', 'amber', 'Needs "Serve cached pages to logged-in users" on the Caching tab.')); ?>
                            <p class="description">Lets signed-in customers share one cached copy of shop, product and content pages. Anyone with something in their basket, and every basket, checkout and account page, is always rendered live. Leave this off if prices, stock or content differ per customer (trade pricing, memberships, wholesale roles).</p>
                        </div>
                    </div>

                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="wc_object_cache_read">Basket and checkout object cache reads</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[wc_object_cache_read]" id="wc_object_cache_read" value="1" <?php checked($settings['wc_object_cache_read'] ?? 0); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <?php echo wp_kses_post(aceredis_scope_traffic_light('green', 'green', 'Read only: basket, session and order data are never written to the shared cache.')); ?>
                            <p class="description">Basket, checkout and Store API requests read shared product, option, term and shipping data from the object cache instead of the database. They never write to it. <code>ACEREDIS_OC_WC_READ</code> in wp-config overrides this.</p>
                        </div>
                    </div>

                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="wc_skip_cart_cookies">Cart Cookie on Product Pages</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[wc_skip_cart_cookies]" id="wc_skip_cart_cookies" value="1" <?php checked(1, $settings['wc_skip_cart_cookies'] ?? 1); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <?php echo wp_kses_post(aceredis_scope_traffic_light('green', 'red', 'This only affects guest/cacheable storefront requests.')); ?>
                            <p class="description">Suppress the WooCommerce cart cookie on product, shop, and category pages so full-page cache can treat guests as shared traffic.</p>
                        </div>
                    </div>

                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="wc_disable_persistent_cart">Persistent Cart</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[wc_disable_persistent_cart]" id="wc_disable_persistent_cart" value="1" <?php checked(1, $settings['wc_disable_persistent_cart'] ?? 1); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <?php echo wp_kses_post(aceredis_scope_traffic_light('red', 'green', 'This mainly affects logged-in customers with persistent carts.')); ?>
                            <p class="description">Disable WooCommerce persistent cart writes. Session carts still work; they just do not survive a browser restart.</p>
                        </div>
                    </div>

                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="wc_variation_threshold">Variation AJAX Threshold</label>
                        </div>
                        <div class="setting-field">
                            <input type="number" min="1" max="100" step="1" name="aceredis_cache_settings[wc_variation_threshold]" id="wc_variation_threshold" value="<?php echo esc_attr($settings['wc_variation_threshold'] ?? 15); ?>" class="small-text" />
                            <?php echo wp_kses_post(aceredis_scope_traffic_light('green', 'amber', 'This reduces large variation payloads on storefront product pages.')); ?>
                            <p class="description">WooCommerce defaults to 30. Lower values push large variation sets onto AJAX sooner and keep product pages lighter. Recommended: 15.</p>
                        </div>
                    </div>

                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="wc_action_scheduler_time_limit">Action Scheduler Limits</label>
                        </div>
                        <div class="setting-field">
                            <label for="wc_action_scheduler_time_limit" style="display:inline-block; min-width:150px;">Time limit (seconds)</label>
                            <input type="number" min="5" max="120" step="1" name="aceredis_cache_settings[wc_action_scheduler_time_limit]" id="wc_action_scheduler_time_limit" value="<?php echo esc_attr($settings['wc_action_scheduler_time_limit'] ?? 15); ?>" class="small-text" />
                            <label for="wc_action_scheduler_batch_size" style="display:inline-block; min-width:110px; margin-left:16px;">Batch size</label>
                            <input type="number" min="1" max="100" step="1" name="aceredis_cache_settings[wc_action_scheduler_batch_size]" id="wc_action_scheduler_batch_size" value="<?php echo esc_attr($settings['wc_action_scheduler_batch_size'] ?? 10); ?>" class="small-text" />
                            <p class="description">Caps Action Scheduler batches to reduce long-running cron requests and lock contention from WooCommerce background jobs.</p>
                        </div>
                    </div>

                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="wc_skip_children_on_archives">Skip Variation Children on Archives</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[wc_skip_children_on_archives]" id="wc_skip_children_on_archives" value="1" <?php checked(1, $settings['wc_skip_children_on_archives'] ?? 1); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <?php echo wp_kses_post(aceredis_scope_traffic_light('green', 'red', 'Archive and home pages benefit most from this.')); ?>
                            <p class="description">Return empty variation-child lists on non-product pages so WooCommerce blocks and templates do not expand every variation just to render a product grid.</p>
                        </div>
                    </div>

                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="wc_skip_composite_sync_on_archives">Skip Composite Sync on Archives</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[wc_skip_composite_sync_on_archives]" id="wc_skip_composite_sync_on_archives" value="1" <?php checked(1, $settings['wc_skip_composite_sync_on_archives'] ?? 1); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <?php echo wp_kses_post(aceredis_scope_traffic_light('green', 'red', 'Single product pages are left untouched.')); ?>
                            <p class="description">Marks composite products as pre-synced on archive/shop pages so the Composite Products plugin does not recalculate and write prices for every grid item.</p>
                        </div>
                    </div>

                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="wc_cache_url_exclusions">WooCommerce URL Exclusions</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[wc_cache_url_exclusions]" id="wc_cache_url_exclusions" value="1" <?php checked(1, $settings['wc_cache_url_exclusions'] ?? 1); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <?php echo wp_kses_post(aceredis_scope_traffic_light('green', 'red')); ?>
                            <p class="description">Automatically exclude standard WooCommerce endpoints from page caching: <code>/cart</code>, <code>/checkout</code>, <code>/my-account</code>, <code>?wc-ajax=</code>, and <code>?add-to-cart=</code>.</p>
                        </div>
                    </div>

                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="wc_gla_disable_notification_pill">Google Listings &amp; Ads Admin Pill</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[wc_gla_disable_notification_pill]" id="wc_gla_disable_notification_pill" value="1" <?php checked(1, $settings['wc_gla_disable_notification_pill'] ?? 1); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <?php echo wp_kses_post(aceredis_scope_traffic_light('red', 'green', 'This only affects wp-admin requests.')); ?>
                            <p class="description">Disable the Google for WooCommerce admin notification badge that triggers synchronous Google Ads lookups on routine admin page loads.</p>
                        </div>
                    </div>

                    <div class="setting-row">
                        <div class="setting-label">
                            <label for="wc_disable_blocks_animation_translate">Blocks Animation Translation Prompt</label>
                        </div>
                        <div class="setting-field">
                            <label class="ace-switch">
                                <input type="checkbox" name="aceredis_cache_settings[wc_disable_blocks_animation_translate]" id="wc_disable_blocks_animation_translate" value="1" <?php checked(1, $settings['wc_disable_blocks_animation_translate'] ?? 1); ?> />
                                <span class="ace-slider"></span>
                            </label>
                            <?php echo wp_kses_post(aceredis_scope_traffic_light('green', 'green', 'This removes a third-party translate.wordpress.org check on every page type.')); ?>
                            <p class="description">Disable the ThemeIsle SDK translation prompt in <code>blocks-animation</code> so it stops making synchronous translation API checks on page loads.</p>
                        </div>
                    </div>
                </div>
            </div>
            <?php endif; ?>
            
            <!-- Diagnostics Tab -->
            <div id="diagnostics" class="tab-content">
                <h2>System Diagnostics</h2>
                
                <h3>Connection Test</h3>
                <div class="connection-test-panel">
                    <div class="test-buttons">
                        <button type="button" id="ace-redis-cache-test-btn" class="button button-primary" <?php echo empty($settings['enabled']) ? 'disabled' : ''; ?>>Test Connection</button>
                        <button type="button" id="ace-redis-cache-test-write-btn" class="button button-secondary" <?php echo empty($settings['enabled']) ? 'disabled' : ''; ?>>Test Write/Read</button>
                    </div>
                    <div class="test-results">
                        <p><strong>Status:</strong> <span id="ace-redis-cache-connection" class="status-unknown">Unknown</span></p>
                        <p><strong>Cache Size:</strong> <span id="ace-redis-cache-size">Unknown</span></p>
                        <div id="redis-server-info" style="display: none; margin-top: 10px; padding: 10px; background: #f9f9f9; border-left: 4px solid #0073aa;">
                            <p><strong>Server Type:</strong> <span id="redis-server-type">Unknown</span></p>
                            <div id="redis-suggestions"></div>
                        </div>
                    </div>
                </div>
                
                <h3>System Diagnostics</h3>
                <div class="diagnostics-panel">
                    <button type="button" id="ace-redis-cache-diagnostics-btn" class="button button-primary">Run Diagnostics</button>
                    <span id="opcache-helper-buttons" style="margin-left:12px; <?php echo empty($settings['enable_opcache_helpers']) ? 'display:none;' : ''; ?>">
                        <button type="button" id="ace-redis-opcache-reset" class="button">Refresh site OPcache</button>
                        <button type="button" id="ace-redis-opcache-prime" class="button">OPcache Prime</button>
                    </span>
                    <div id="diagnostics-results" class="diagnostics-output">
                        <p>Click "Run Diagnostics" to generate a comprehensive system report.</p>
                    </div>
                </div>

                <?php
                \AceMedia\RedisCache\RedisHealth::render_panel();
                \AceMedia\RedisCache\OpcacheHelper::render_panel((array) $settings);
                ?>

                <h3><?php esc_html_e('Export and Import Settings', 'ace-redis-cache'); ?></h3>
                <div class="diagnostics-panel">
                    <p class="description"><?php esc_html_e('Copy a known good configuration to another site. The Redis password is left out of the file unless you tick the box. An import that would switch the cache on tests the connection first.', 'ace-redis-cache'); ?></p>
                    <p>
                        <button type="button" id="ace-redis-settings-export" class="button"><?php esc_html_e('Export settings', 'ace-redis-cache'); ?></button>
                        <label style="margin-left:8px;"><input type="checkbox" id="ace-redis-settings-export-password" /> <?php esc_html_e('Include the password', 'ace-redis-cache'); ?></label>
                    </p>
                    <p>
                        <input type="file" id="ace-redis-settings-import-file" accept="application/json,.json" />
                        <button type="button" id="ace-redis-settings-import" class="button"><?php esc_html_e('Import settings', 'ace-redis-cache'); ?></button>
                    </p>
                    <p id="ace-redis-settings-port-result" role="status" aria-live="polite"></p>
                </div>
                
                <h3>Performance Metrics 
                    <button type="button" id="refresh-metrics-btn" class="button button-small" title="Refresh metrics now">🔄</button>
                    <select id="auto-refresh-select" class="button-small" style="margin-left: 10px; height: 28px;">
                        <option value="0">No auto-refresh</option>
                        <option value="5">Auto-refresh 5s</option>
                        <option value="15">Auto-refresh 15s</option>
                        <option value="30" selected>Auto-refresh 30s</option>
                        <option value="60">Auto-refresh 1min</option>
                    </select>
                    <span id="refresh-timer" style="margin-left: 10px; color: #666; font-size: 12px;"></span>
                </h3>
                <div id="performance-metrics" class="metrics-grid">
                    <div class="metric-card">
                        <h4>Cache Hit Rate</h4>
                        <div class="metric-value">--</div>
                        <div class="metric-description">Percentage of cache requests that were hits</div>
                    </div>
                    <div class="metric-card">
                        <h4>Total Keys</h4>
                        <div class="metric-value">--</div>
                        <div class="metric-description">Number of keys stored in Redis</div>
                    </div>
                    <div class="metric-card" data-metric="memory_usage">
                        <h4>Memory Usage</h4>
                        <div class="metric-value">--</div>
                        <div class="metric-description">Redis memory consumption <span class="metric-note" style="display:none;"></span></div>
                    </div>
                    <div class="metric-card" data-metric="plugin_memory">
                            <h4>Plugin Memory 
                                <span title="Updated on manual refresh; cached ~2 min for performance" class="dashicons dashicons-info-outline"></span>
                                <button type="button" class="button button-small fetch-plugin-memory" aria-label="Fetch plugin memory" title="Fetch plugin memory">Fetch</button>
                                <span class="spinner is-active plugin-memory-spinner" style="float:none; visibility:hidden; margin-left:6px;"></span>
                            </h4>
                            <div class="metric-value" data-field="plugin_memory_total">--</div>
                            <div class="metric-breakdown small text-muted"></div>
                            <div class="metric-note text-muted small"></div>
                    </div>
                    <div class="metric-card">
                        <h4>Response Time</h4>
                        <div class="metric-value">--</div>
                        <div class="metric-description">Redis query response time</div>
                    </div>
                    <div class="metric-card" data-metric="uptime">
                        <h4>Uptime</h4>
                        <div class="metric-value">--</div>
                        <div class="metric-description">Redis server uptime <span class="metric-note" style="display:none;"></span></div>
                    </div>
                    <?php if (!\AceMedia\RedisCache\Backend::is_apcu((array) $settings)) : // Redis-only figures: APCu has no clients or operation counter. ?>
                    <div class="metric-card" data-metric="connected_clients">
                        <h4>Connected Clients</h4>
                        <div class="metric-value">--</div>
                        <div class="metric-description">Active connections to Redis <span class="metric-note" style="display:none;"></span></div>
                    </div>
                    <div class="metric-card">
                        <h4>Operations/sec</h4>
                        <div class="metric-value">--</div>
                        <div class="metric-description">Redis operations per second</div>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="metrics-last-updated">Last updated: Never <span id="metrics-scope-label" style="color:#666; font-size:12px;">(light)</span></div>
            </div>



                
                <?php wp_nonce_field('aceredis_admin_nonce', 'aceredis_nonce'); ?>
            </form>
        </div> <!-- .ace-redis-content -->
    </div> <!-- .ace-redis-container -->
</div>

<?php \AceMedia\RedisCache\AdminAssets::script_file('settings-fallback'); ?>

<?php \AceMedia\RedisCache\AdminAssets::script_file('settings-tools'); ?>

<?php \AceMedia\RedisCache\AdminAssets::script_file('settings-dropins'); ?>

<?php \AceMedia\RedisCache\AdminAssets::script_file('settings-auto-save'); ?>

<?php \AceMedia\RedisCache\AdminAssets::script_file('settings-transients'); ?>
