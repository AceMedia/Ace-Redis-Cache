<?php
/**
 * Remembers that an invalidation could not reach Redis, so nothing stale comes back.
 *
 * If Redis is unreachable while content changes, the delete or flush for that change never
 * arrives; when Redis returns, the old entries are still there. A small marker file in
 * wp-content records the missed write (a file, not an option: the options table is itself
 * read through the object cache). The first request that reconnects flushes this site's keys
 * once and removes the marker. There is one marker per cache layer: the object cache drop-in
 * clears its own (see WP_Object_Cache::recover_after_outage()), this class clears the page
 * cache, and advanced-cache.php serves nothing early while the page marker exists.
 *
 * @package AceMedia\RedisCache
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

class OutageMarker {

    const LAYERS = ['object', 'page'];

    private static $noted = false;

    /** @return string Marker file for a layer ('object' or 'page'). */
    public static function path($layer) {
        return (defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : ABSPATH . 'wp-content') . '/.aceredis-outage-' . $layer;
    }

    /** A delete, flush or replacement write could not reach Redis. */
    public static function note() {
        if (self::$noted) {
            return;
        }
        self::$noted = true;
        foreach (self::LAYERS as $layer) {
            $flag = self::path($layer);
            if (!@file_exists($flag)) {
                @touch($flag); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- An empty marker file, written when the cache (and so the options table) cannot be trusted.
            }
        }
    }

    /** @return bool Whether a layer still has a missed write to make up for. */
    public static function pending($layer) {
        return @file_exists(self::path($layer));
    }

    /**
     * Whether a failed store on this request leaves something stale behind. A guest page view
     * that could not be stored loses nothing (the next view renders again), so only requests
     * that change content, or that were sent to replace a stored copy, count.
     */
    public static function write_matters() {
        if ((defined('WP_CLI') && WP_CLI) || (function_exists('is_admin') && is_admin()) || (function_exists('wp_doing_cron') && wp_doing_cron())) {
            return true;
        }
        $method = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD']))) : 'GET';
        if ($method !== 'GET' && $method !== 'HEAD') {
            return true;
        }
        return !empty($_SERVER['HTTP_X_ACEREDIS_PRIME']) || !empty($_SERVER['HTTP_X_ACEREDIS_SITEMAP_PRIME']) || !empty($_SERVER['HTTP_X_ACEREDIS_REFRESH']);
    }

    /**
     * Redis is reachable again: run $flush once for a layer and remove its marker. The rename
     * lets a single request claim the work; a flush that fails puts the marker back.
     *
     * @param string   $layer
     * @param callable $flush Returns false when the flush could not be done.
     * @return bool True when this request flushed.
     */
    public static function recover($layer, callable $flush) {
        $flag = self::path($layer);
        if (!@file_exists($flag)) {
            return false;
        }
        $claim = $flag . '.' . getmypid();
        if (!@rename($flag, $claim)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic claim of our own marker file.
            return false;
        }
        $ok = false;
        try {
            $ok = $flush() !== false;
        } catch (\Throwable $e) {
            $ok = false;
        }
        if ($ok) {
            wp_delete_file($claim);
            return true;
        }
        @rename($claim, $flag); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Put our marker back for the next request.
        return false;
    }

    /** Remove every marker (deactivation and uninstall). */
    public static function clear() {
        foreach (self::LAYERS as $layer) {
            foreach ((array) glob(self::path($layer) . '*') as $file) {
                if (is_string($file) && is_file($file)) {
                    wp_delete_file($file);
                }
            }
        }
    }
}
