<?php
/**
 * Bounded browser hints for assets the active theme actually declares.
 *
 * @package AceMedia\RedisCache
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

class ResourceHints {
    public static function defaults() {
        return ['enable_critical_css' => false, 'enable_resource_hints' => false, 'enable_ml_preloading' => false, 'resource_hint_hosts' => ''];
    }

    public static function sanitize(array $input) {
        $out = [];
        if (array_key_exists('enable_ml_preloading', $input)) {
            $out['enable_ml_preloading'] = filter_var($input['enable_ml_preloading'], FILTER_VALIDATE_BOOLEAN);
        }
        if (array_key_exists('enable_critical_css', $input)) {
            $out['enable_critical_css'] = filter_var($input['enable_critical_css'], FILTER_VALIDATE_BOOLEAN);
        }
        if (array_key_exists('enable_resource_hints', $input)) {
            $out['enable_resource_hints'] = filter_var($input['enable_resource_hints'], FILTER_VALIDATE_BOOLEAN);
        }
        if (isset($input['resource_hint_hosts']) && is_string($input['resource_hint_hosts'])) {
            $hosts = [];
            foreach (preg_split('/[\s,]+/', strtolower($input['resource_hint_hosts']), -1, PREG_SPLIT_NO_EMPTY) as $host) {
                if (strpos($host, '.') !== false && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
                    $hosts[$host] = true;
                }
            }
            $out['resource_hint_hosts'] = implode("\n", array_slice(array_keys($hosts), 0, 10));
        }
        return $out;
    }

    public static function boot(array $settings) {
        if (!empty($settings['enabled']) && !empty($settings['enable_ml_preloading'])) {
            add_action('wp_load_speculation_rules', [NavigationPredictions::class, 'add_rule'], PHP_INT_MAX);
        }
        if (empty($settings['enable_resource_hints']) || empty($settings['enabled'])) {
            return;
        }
        // Only public front-end document heads; login and wp-admin have separate loading policies.
        add_action('wp', static function () use ($settings) {
            if (is_feed() || is_preview() || is_customize_preview()) {
                return;
            }
            add_filter('wp_preload_resources', [self::class, 'font']);
            add_filter('wp_resource_hints', static function ($urls, $relation) use ($settings) {
                if ('preconnect' !== $relation || empty($settings['resource_hint_hosts'])) {
                    return $urls;
                }
                $queued = self::queued_https_hosts();
                $approved = explode("\n", $settings['resource_hint_hosts']);
                // Core already supplies DNS prefetch for enqueued hosts. Promote at most two approved hosts.
                foreach (array_slice(array_intersect($approved, $queued), 0, 2) as $host) {
                    $urls[] = 'https://' . $host;
                }
                return $urls;
            }, 10, 2);
        });
    }

    /** Core prints preconnect URLs without a port. Match only queued assets on the standard HTTPS origin. */
    private static function queued_https_hosts() {
        global $wp_styles, $wp_scripts;
        $hosts = [];
        $site = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        foreach ([$wp_styles, $wp_scripts] as $dependencies) {
            foreach ((array) ($dependencies->queue ?? []) as $handle) {
                $src = $dependencies->registered[$handle]->src ?? '';
                if (!is_string($src) || $src === '') {
                    continue;
                }
                if (strpos($src, '//') === 0 && is_ssl()) {
                    $src = 'https:' . $src;
                }
                $url = wp_parse_url($src);
                $host = strtolower($url['host'] ?? '');
                if (($url['scheme'] ?? '') === 'https' && ($url['port'] ?? 443) === 443 && $host !== '' && $site !== $host) {
                    $hosts[] = $host;
                }
            }
        }
        return $hosts;
    }

    /** Preload at most one same-origin WOFF2 used by the theme's default body font. */
    public static function font($resources) {
        if (!function_exists('wp_get_global_styles') || !function_exists('wp_get_global_settings')) {
            return $resources;
        }
        foreach ($resources as $resource) {
            if (is_array($resource) && ($resource['as'] ?? '') === 'font') {
                return $resources;
            }
        }
        $body = wp_get_global_styles(['typography', 'fontFamily']);
        if (!is_string($body) || !preg_match('/^(?:var\(--wp--preset--font-family--([a-z0-9-]+)\)|var:preset\|font-family\|([a-z0-9-]+))$/i', trim($body), $match)) {
            return $resources;
        }
        $slug = $match[1] !== '' ? $match[1] : $match[2];
        $body_style = wp_get_global_styles(['typography', 'fontStyle']);
        $body_style = is_string($body_style) ? $body_style : 'normal';
        $body_weight = wp_get_global_styles(['typography', 'fontWeight']);
        $body_weight = 'bold' === $body_weight ? 700 : (is_numeric($body_weight) ? (int) $body_weight : 400);
        $groups = wp_get_global_settings(['typography', 'fontFamilies']);
        // A user-defined preset can override one with the same slug in the theme.
        foreach (['custom', 'theme', 'default'] as $origin) {
            foreach ((array) ($groups[$origin] ?? []) as $family) {
                if (($family['slug'] ?? '') !== $slug) {
                    continue;
                }
                foreach ((array) ($family['fontFace'] ?? []) as $face) {
                    if (($face['fontStyle'] ?? 'normal') !== $body_style || !empty($face['unicodeRange']) || !empty($face['unicode-range'])) {
                        continue;
                    }
                    $weight = (string) ($face['fontWeight'] ?? '400');
                    $weight = ['normal' => '400', 'bold' => '700'][$weight] ?? $weight;
                    if ($weight !== (string) $body_weight && !(preg_match('/^(\d+)\s+(\d+)$/', $weight, $range) && $range[1] <= $body_weight && $range[2] >= $body_weight)) {
                        continue;
                    }
                    foreach ((array) ($face['src'] ?? []) as $src) {
                        if (!is_string($src)) { continue; }
                        if (strpos($src, 'file:./') === 0) {
                            $src = get_theme_file_uri(substr($src, 7));
                        }
                        $parts = wp_parse_url($src);
                        $home = wp_parse_url(home_url('/'));
                        if (!$parts || !preg_match('/\.woff2$/i', $parts['path'] ?? '') || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
                            || ($parts['scheme'] ?? '') !== ($home['scheme'] ?? '') || strtolower($parts['host'] ?? '') !== strtolower($home['host'] ?? '')
                            || ($parts['port'] ?? null) !== ($home['port'] ?? null) || isset($parts['user']) || isset($parts['pass'])) {
                            continue;
                        }
                        $resources[] = ['href' => $src, 'as' => 'font', 'type' => 'font/woff2', 'crossorigin' => 'anonymous'];
                        return $resources;
                    }
                }
                return $resources;
            }
        }
        return $resources;
    }
}
