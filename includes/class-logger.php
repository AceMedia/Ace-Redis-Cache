<?php
/**
 * The one place this plugin writes to the PHP error log.
 *
 * @package AceMedia\RedisCache
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

class Logger {

    /**
     * A real problem: a connection that failed, a write that could not be stored, a payload
     * that could not be read. Callers decide when to report (most only do under WP_DEBUG).
     *
     * @param string $message
     */
    public static function problem($message) {
        self::write($message);
    }

    /**
     * Internal trace lines (option reads, pre-update diffs, invalidation counts). Off unless
     * wp-config.php has define('ACEREDIS_DEBUG_TRACE', true), so they never bury a site's own
     * debug.log.
     *
     * @param string $message
     */
    public static function trace($message) {
        if (self::tracing()) {
            self::write($message);
        }
    }

    /** @return bool Whether trace lines were asked for. */
    public static function tracing() {
        return defined('ACEREDIS_DEBUG_TRACE') && ACEREDIS_DEBUG_TRACE;
    }

    private static function write($message) {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The plugin's single logging call; see problem() and trace().
        error_log((string) $message);
    }
}
