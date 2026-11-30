<?php
/**
 * One place for the settings that live in their own classes (connection options, Sentinel,
 * Redis Cluster, edge headers, Varnish, Cloudflare, the cache warmer, the back end and the
 * local memory tier), so each of the
 * plugin's three save paths and the import adds a single line instead of four.
 *
 * @package AceMedia\RedisCache
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

class SettingsExtras {

    /** @return array Default values for every setting these classes own. */
    public static function defaults() {
        return ConnectionSettings::defaults()
            + Sentinel::defaults()
            + ClusterAdapter::defaults()
            + EdgeHeaders::default_settings()
            + VarnishBridge::default_settings()
            + CloudflarePurge::default_settings()
            + CacheWarmer::default_settings()
            + ResourceHints::defaults()
            + ['enable_esi' => null] // Unset on upgrades: keep the existing token opt-in.
            + OfflinePage::defaults()
            + Backend::defaults();
    }

    /**
     * Sanitise these classes' settings out of a submitted form.
     *
     * A field that a wp-config constant has taken over is shown disabled and is not submitted,
     * and a secret is never sent back to the browser, so anything missing from the form keeps
     * the value already stored. Checkboxes are the exception: the form sends a hidden 0 for
     * each, so a missing checkbox means the field was not on the form at all.
     *
     * @param array $input    Submitted values.
     * @param array $existing Settings as stored.
     * @return array Only the keys these classes own.
     */
    public static function sanitize(array $input, array $existing = []) {
        $defaults = self::defaults();
        $kept = array_intersect_key($existing, $defaults);

        $edge = array_intersect_key($input, EdgeHeaders::default_settings())
            ? EdgeHeaders::sanitize_settings($input)
            : [];

        return array_merge(
            $defaults,
            $kept,
            ConnectionSettings::sanitize($input, $existing),
            Sentinel::sanitize($input, $existing),
            ClusterAdapter::sanitize($input, $existing),
            $edge,
            VarnishBridge::sanitize_settings($input),
            CloudflarePurge::sanitize_settings($input, $existing),
            CacheWarmer::sanitize_settings($input),
            ResourceHints::sanitize($input),
            isset($input['enable_esi']) ? ['enable_esi' => filter_var($input['enable_esi'], FILTER_VALIDATE_BOOLEAN)] : [],
            OfflinePage::sanitize($input),
            Backend::sanitize($input, $existing)
        );
    }

    /** Settings with every secret replaced, for anything sent to a browser. */
    public static function redact(array $settings) {
        unset($settings['password']);
        return CloudflarePurge::redact($settings);
    }
}
