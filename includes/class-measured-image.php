<?php
/** Prioritise an existing responsive image measured on a public page. */
namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) { exit; }

final class MeasuredImage {
    /** The browser and PHP hash the decoded image attributes in the same order. */
    const ATTRIBUTES = ['src', 'srcset', 'sizes', 'id', 'class'];
    const MAX_AGE = 604800;

    public static function apply($html) {
        if (!class_exists('WP_HTML_Tag_Processor') || strlen($html) > 1048576) {
            return $html;
        }
        // Only the SHA-256 digest becomes part of a filename. Ignore queries and alternate hosts.
        $path = $_SERVER['REQUEST_URI'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Raw path must match the measured URL.
        $host = $_SERVER['HTTP_HOST'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared to the configured site authority.
        $site = wp_parse_url(home_url('/'));
        $authority = ($site['host'] ?? '') . (isset($site['port']) ? ':' . $site['port'] : '');
        if (!is_string($path) || !preg_match('~^/(?!/)[^?#\x00-\x20]{0,2047}$~D', $path) || !is_ssl()
            || !is_string($host) || strcasecmp($host, $authority) !== 0) {
            return $html;
        }
        $url = 'https://' . strtolower($authority) . $path;
        $file = get_stylesheet_directory() . '/arc-lcp-images/' . hash('sha256', $url) . '.json';
        if (!is_readable($file) || !is_file($file)) { return $html; }
        $raw = file_get_contents($file, false, null, 0, 4097); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bounded local theme build artefact.
        if (!is_string($raw) || strlen($raw) > 4096) { return $html; }
        return self::apply_profile($html, $url, json_decode($raw, true), time());
    }

    public static function apply_profile($html, $url, $profile, $now) {
        if (!is_array($profile) || ($profile['format'] ?? null) !== 1 || ($profile['url'] ?? null) !== $url
            || !is_int($profile['measured'] ?? null) || $profile['measured'] > $now || $profile['measured'] < $now - self::MAX_AGE
            || !is_string($profile['image'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $profile['image'])) {
            return $html;
        }
        $tags = new \WP_HTML_Tag_Processor($html);
        $matched = false;
        while ($tags->next_tag()) {
            if ($tags->get_tag() === 'LINK' && strtolower((string) $tags->get_attribute('as')) === 'image'
                && preg_match('/(?:^|\s)preload(?:\s|$)/i', (string) $tags->get_attribute('rel'))) {
                return $html;
            }
            if ($tags->get_tag() === 'SOURCE' && preg_match('/^\s*auto(?:\s*,|\s*$)/i', (string) $tags->get_attribute('sizes'))) {
                return $html;
            }
            if ($tags->get_tag() !== 'IMG') { continue; }
            $attributes = [];
            foreach (self::ATTRIBUTES as $name) {
                $value = $tags->get_attribute($name);
                $attributes[] = is_string($value) ? $value : '';
            }
            $priority = strtolower((string) $tags->get_attribute('fetchpriority'));
            if (hash('sha256', implode("\0", $attributes)) !== $profile['image']) {
                if ($priority === 'high') { return $html; }
                continue;
            }
            if ($matched || $attributes[0] === '' || preg_match('/^\s*auto(?:\s*,|\s*$)/i', $attributes[2]) || $tags->get_attribute('data-src') !== null || $tags->get_attribute('data-srcset') !== null) {
                return $html;
            }
            $matched = true;
            $tags->set_attribute('fetchpriority', 'high');
            if (strtolower((string) $tags->get_attribute('loading')) === 'lazy') { $tags->set_attribute('loading', 'eager'); }
        }
        return $matched ? $tags->get_updated_html() : $html;
    }
}
