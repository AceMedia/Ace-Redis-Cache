<?php
/** Use prebuilt first-screen CSS only for the exact guest document that was measured. */
namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) { exit; }

final class CriticalCss {
    const MAX_DOCUMENT = 524288;
    const MAX_MANIFEST = 32768;
    const MAX_STYLESHEET = 262144;
    const MAX_INLINE = 8192;

    // Emit only this fixed, readable script. Theme build artefacts never supply JavaScript.
    private const LOADER = <<<'JS'
(() => {
    const template = document.currentScript.previousElementSibling;
    const name = 'aceredis-critical-link';
    const size = window.innerWidth + 'x' + window.innerHeight;
    if (!window.customElements || customElements.get(name) || !template.content ||
        !template.dataset.sizes.split(' ').includes(size)) return;
    const style = template.content.firstElementChild.cloneNode(true);
    template.after(style);
    if (getComputedStyle(document.documentElement).getPropertyValue(template.dataset.probe).trim() !== 'ready') {
        style.remove();
        return;
    }
    try {
        customElements.define(name, class extends HTMLLinkElement {
            connectedCallback() {
                const finish = () => {
                    this.media = 'all';
                    style.remove();
                };
                this.addEventListener('load', finish, {once:true});
                this.addEventListener('error', finish, {once:true});
                this.media = 'print';
            }
        }, {extends:'link'});
    } catch (unsupported) {
        style.remove();
    }
})();
JS;

    public static function apply($html) {
        if (strlen($html) > self::MAX_DOCUMENT || headers_sent()) {
            return $html;
        }
        foreach (headers_list() as $line) {
            if (stripos($line, 'Content-Security-Policy') === 0) {
                return $html;
            }
        }
        $theme = get_stylesheet_directory();
        $uri = get_stylesheet_directory_uri();
        // A filtered theme URL may point to a CDN. The first version only supports same-origin CSS.
        $site = wp_parse_url(home_url('/'));
        $asset = wp_parse_url($uri);
        if (!$site || !$asset || ($site['scheme'] ?? '') !== ($asset['scheme'] ?? '')
            || ($site['host'] ?? '') !== ($asset['host'] ?? '') || ($site['port'] ?? null) !== ($asset['port'] ?? null)) {
            return $html;
        }
        return self::apply_manifest($html, $theme, $uri);
    }

    public static function apply_manifest($html, $theme, $uri) {
        if (!$html || strlen($html) > self::MAX_DOCUMENT) {
            return $html;
        }
        $id = hash('sha256', $html);
        $path = $theme . '/arc-critical-css/' . $id . '.json';
        if (!is_file($path) || !is_readable($path)) {
            return $html;
        }
        // Only a bounded, local build artefact in the active theme. Never fetch on a page request.
        $raw = file_get_contents($path, false, null, 0, self::MAX_MANIFEST + 1); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Fixed local theme path, bounded read.
        if (!is_string($raw) || strlen($raw) > self::MAX_MANIFEST) {
            return $html;
        }
        $entry = json_decode($raw, true);
        if (!is_array($entry) || ($entry['format'] ?? 0) !== 1 || ($entry['document'] ?? '') !== $id) {
            return $html;
        }
        $css = $entry['critical'] ?? null;
        $link = $entry['link'] ?? null;
        $href = $entry['href'] ?? null;
        $hash = $entry['stylesheet'] ?? null;
        $views = $entry['viewports'] ?? null;
        if (!is_string($css) || !$css || strlen($css) > self::MAX_INLINE || strpos($css, '<') !== false
            || !is_string($link) || !preg_match('/^<link\s[^<>]+>$/iD', $link) || substr_count($html, $link) !== 1
            || !is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash) || !is_string($href)
            || !is_array($views) || count($views) < 2 || count($views) > 6) {
            return $html;
        }
        // A malformed manifest must not move a different link into the measured stylesheet slot.
        if (!preg_match('~\shref\s*=\s*(["\'])([^"\'<>]+)\1~i', $link, $found)
            || $found[2] !== $href || !preg_match('~\srel\s*=\s*(["\'])stylesheet\1~i', $link)) {
            return $html;
        }
        foreach ($views as $view) {
            if (!is_array($view) || array_keys($view) !== [0, 1] || !is_int($view[0]) || !is_int($view[1])
                || min($view) < 240 || max($view) > 4096) {
                return $html;
            }
        }
        $prefix = rtrim($uri, '/') . '/';
        if (strpos($href, $prefix) !== 0) {
            return $html;
        }
        $relative = substr($href, strlen($prefix));
        if (!preg_match('~^(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.' . $hash . '\.css$~D', $relative)) {
            return $html;
        }
        $file = realpath($theme . '/' . $relative);
        $base = realpath($theme);
        if (!$file || !$base || strpos($file, $base . DIRECTORY_SEPARATOR) !== 0
            || !is_file($file) || !is_readable($file) || filesize($file) > self::MAX_STYLESHEET
            || hash_file('sha256', $file) !== $hash) {
            return $html;
        }
        // The native stylesheet link remains active when scripting, inline CSS or customised
        // built-ins are unavailable. Only a measured viewport may make the link non-blocking.
        $marker = '--aceredis-critical-' . substr($id, 0, 16);
        $sizes = [];
        foreach ($views as $view) {
            $sizes[] = $view[0] . 'x' . $view[1];
        }
        $insertion = '<template data-sizes="' . implode(' ', $sizes) . '" data-probe="' . $marker . '"><style>'
            . $css . ':root{' . $marker . ':ready}</style></template><script>' . self::LOADER . '</script>'
            . '<link is="aceredis-critical-link"' . substr($link, 5);
        return str_replace($link, $insertion, $html);
    }
}
