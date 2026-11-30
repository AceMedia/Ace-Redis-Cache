<?php
/** An opt-in offline home screen. No visited page is stored. */
namespace AceMedia\RedisCache;
if (!defined('ABSPATH')) exit;

class OfflinePage {
    const PARAM = 'aceredis_offline';

    public static function defaults() {
        return ['enable_service_worker' => false, 'offline_message' => '', 'offline_blog_ids' => ''];
    }

    public static function sanitize(array $input) {
        $out = [];
        if (array_key_exists('enable_service_worker', $input)) {
            $out['enable_service_worker'] = filter_var($input['enable_service_worker'], FILTER_VALIDATE_BOOLEAN);
        }
        if (isset($input['offline_message']) && is_string($input['offline_message'])) {
            $out['offline_message'] = wp_html_excerpt(sanitize_text_field($input['offline_message']), 240, '');
        }
        if (isset($input['offline_blog_ids']) && is_string($input['offline_blog_ids'])) {
            $out['offline_blog_ids'] = implode(',', array_filter(wp_parse_id_list($input['offline_blog_ids'])));
        }
        return $out;
    }

    public static function boot(array $settings) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selects a public read-only asset, without changing WordPress settings.
        $requested = isset($_GET[self::PARAM]) && is_string($_GET[self::PARAM]) ? sanitize_key(wp_unslash($_GET[self::PARAM])) : '';
        if ($requested !== '') {
            add_action('parse_request', static function () use ($requested, $settings) {
                self::serve($requested, $settings);
            }, 0);
        }
        if (empty($settings['enabled']) || empty($settings['enable_service_worker'])) return;
        add_action('set_logged_in_cookie', [__CLASS__, 'mark_private'], 10, 2);
        add_action('clear_auth_cookie', [__CLASS__, 'clear_guest']);
        add_action('wp_enqueue_scripts', static function () use ($settings) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Query-bearing pages cannot register a worker.
            if (!self::available($settings) || is_user_logged_in() || !is_front_page() || is_preview() || is_customize_preview() || is_feed() || !empty($_GET)) return;
            $front = (int) get_option('page_on_front');
            if (get_option('show_on_front') === 'page' && (get_post_status($front) !== 'publish' || (string) get_post_field('post_password', $front) !== '')) return;
            $asset = plugins_url('assets/offline/register.js', ACEREDIS_CACHE_PLUGIN_PATH . 'ace-redis-cache.php');
            wp_enqueue_script('aceredis-offline', add_query_arg('arc_home', home_url('/'), $asset), [], ACEREDIS_CACHE_VERSION, true);
        }, 100);
    }

    private static function available(array $settings) {
        return !empty($settings['enabled']) && !empty($settings['enable_service_worker'])
            && (!is_multisite() || (in_array(get_current_blog_id(), wp_parse_id_list($settings['offline_blog_ids'] ?? ''), true)
                && (is_subdomain_install() || !is_main_site())))
            && !function_exists('wp_service_workers') && !defined('SUPERPWA_VERSION')
            && !apply_filters('aceredis_offline_provider_active', false);
    }

    private static function guest_cookie() {
        return 'aceredis_offline_' . substr(hash('sha256', home_url('/')), 0, 16);
    }

    private static function set_guest($enabled) {
        setcookie(self::guest_cookie(), $enabled ? '1' : '', [
            'expires' => $enabled ? time() + DAY_IN_SECONDS : time() - DAY_IN_SECONDS,
            'path' => wp_parse_url(home_url('/'), PHP_URL_PATH) ?: '/',
            'secure' => is_ssl(), 'httponly' => false, 'samesite' => 'Lax',
        ]);
    }

    private static function set_private($logged_in, $expiry = 0) {
        self::set_guest(false);
        // Login can occur on a different path to the subsite that issued the guest marker.
        setcookie('aceredis_offline_private', $logged_in ? '1' : '', [
            'expires' => $logged_in ? (int) $expiry : time() - DAY_IN_SECONDS, 'path' => '/',
            'domain' => defined('COOKIE_DOMAIN') ? (string) COOKIE_DOMAIN : '',
            'secure' => is_ssl(), 'httponly' => false, 'samesite' => 'Lax',
        ]);
    }

    public static function clear_guest() { self::set_private(false); }
    public static function mark_private($unused = '', $expiry = 0) { self::set_private(true, $expiry); }

    private static function screen(array $settings) {
        $title = get_bloginfo('name');
        $home = home_url('/');
        $message = ($settings['offline_message'] ?? '') ?: __('Check your connection and try again.', 'ace-redis-cache');
        $style = 'html{color-scheme:light dark;font:100%/1.5 system-ui,sans-serif}body{margin:0}main{max-inline-size:36rem;margin:12vh auto;padding:1.5rem}h1{font-size:clamp(2rem,6vw,3.5rem);line-height:1.08}a{display:inline-block;padding-block:.65rem;text-underline-offset:.2em}';
        return '<!doctype html><html dir="' . (is_rtl() ? 'rtl' : 'ltr') . '" lang="' . esc_attr(get_bloginfo('language')) . '"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light dark"><title>' . esc_html($title) . '</title><style>' . $style . '</style><main><p>' . esc_html($title) . '</p><h1>' . esc_html__('You are offline', 'ace-redis-cache') . '</h1><p>' . esc_html($message) . '</p><a href="' . esc_url($home) . '">' . esc_html__('Try again', 'ace-redis-cache') . '</a></main></html>';
    }

    private static function serve($route, array $settings) {
        if (!in_array($route, ['state', 'worker', 'manifest', 'screen', 'icon'], true)) return;
        if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
            status_header(405); header('Allow: GET, HEAD'); exit;
        }
        $home = home_url('/');
        $request = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Extra query parameters exclude this public endpoint.
        if (count($_GET) !== 1 || wp_parse_url($request, PHP_URL_PATH) !== (wp_parse_url($home, PHP_URL_PATH) ?: '/')) return;
        nocache_headers();
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex');
        $enabled = self::available($settings);
        $dir = dirname(__DIR__) . '/assets/offline/';
        if ($route === 'state') {
            $front = (int) get_option('page_on_front');
            $public = get_option('show_on_front') !== 'page' || (get_post_status($front) === 'publish' && (string) get_post_field('post_password', $front) === '');
            $private = is_user_logged_in() || (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE);
            foreach (array_keys($_COOKIE) as $name) {
                if (preg_match('/^(?:wordpress_logged_in_|wp-postpass_|wp_woocommerce_session_|woocommerce_(?:items_in_cart|cart_hash))/', $name)) $private = true;
            }
            $guest = $enabled && $public && !$private;
            self::set_guest($guest);
            header('X-Ace-Offline: ' . ($enabled ? ($guest ? 'guest' : 'private') : 'disabled'));
            status_header(204); exit;
        }
        if ($route === 'worker') {
            header('Content-Type: application/javascript; charset=UTF-8');
            header('Service-Worker-Allowed: ' . (wp_parse_url($home, PHP_URL_PATH) ?: '/'));
            $screen = self::screen($settings);
            $icon = file_get_contents($dir . 'icon.svg');
            $config = ['enabled' => $enabled, 'cookie' => self::guest_cookie(), 'home' => $home,
                'version' => substr(hash('sha256', ACEREDIS_CACHE_VERSION . $screen . $icon), 0, 16),
                'screen' => $screen, 'icon' => $icon];
            echo 'const ARC_OFFLINE = ' . wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP) . ";\n";
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Literal, bundled JavaScript served as JavaScript.
            echo file_get_contents($dir . 'worker.js');
            exit;
        }
        if (!$enabled) { status_header(404); exit; }
        if ($route === 'manifest') {
            header('Content-Type: application/manifest+json; charset=UTF-8');
            echo wp_json_encode(['name' => get_bloginfo('name'), 'id' => $home, 'start_url' => $home, 'scope' => $home,
                'display' => 'standalone', 'icons' => [['src' => add_query_arg(self::PARAM, 'icon', $home), 'sizes' => 'any', 'type' => 'image/svg+xml']]]);
        } elseif ($route === 'icon') {
            header('Content-Type: image/svg+xml');
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed, bundled SVG served as an image.
            echo file_get_contents($dir . 'icon.svg');
        } else {
            header('Content-Type: text/html; charset=UTF-8');
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The document template escapes its text, language and link at their individual output contexts.
            echo self::screen($settings);
        }
        exit;
    }
}
