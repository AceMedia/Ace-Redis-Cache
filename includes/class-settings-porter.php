<?php
/**
 * Export the settings as a portable array and import one back.
 *
 * @package AceMedia\RedisCache
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

class SettingsPorter {

    const FORMAT = 'ace-redis-cache-settings';

    /** Settings that hold more than one line. */
    const MULTILINE = ['custom_cache_exclusions', 'custom_transient_exclusions', 'custom_content_exclusions'];

    /**
     * @param bool $with_password Include the Redis password. Off unless asked for.
     * @return array
     */
    public static function export($with_password = false) {
        $settings = (array) SettingsStore::get_settings([]);
        if (!$with_password) {
            unset($settings['password'], $settings['cloudflare_api_token']);
        }
        ksort($settings);
        return [
            'format' => self::FORMAT,
            'plugin_version' => defined('ACEREDIS_CACHE_VERSION') ? ACEREDIS_CACHE_VERSION : '',
            'exported_at' => gmdate('c'),
            'includes_password' => (bool) $with_password,
            'settings' => $settings,
        ];
    }

    /**
     * Decode an export file's text.
     *
     * @return array|\WP_Error
     */
    public static function decode($json) {
        $json = (string) $json;
        // json_validate() (PHP 8.3) rejects a bad file without building it in memory first.
        if (function_exists('json_validate') && !json_validate($json)) {
            return new \WP_Error('aceredis_import_invalid', 'That file is not valid JSON.');
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return new \WP_Error('aceredis_import_invalid', 'That file is not valid JSON.');
        }
        return $data;
    }

    /**
     * Work out what an import would store, without storing it. Only settings this version
     * knows are taken, each cast to the type of the value it replaces; anything else in the
     * file is reported and ignored. A file without a password keeps the current one.
     *
     * @param array $data Decoded export.
     * @return array{settings:array,changed:string[],ignored:string[]}|\WP_Error
     */
    public static function prepare(array $data) {
        if (($data['format'] ?? '') !== self::FORMAT || !isset($data['settings']) || !is_array($data['settings'])) {
            return new \WP_Error('aceredis_import_invalid', 'That file is not an Ace Redis Cache settings export.');
        }
        $current = (array) SettingsStore::get_settings([]);
        $known = $current + ['password' => ''] + SettingsExtras::defaults();
        $new = $current;
        $changed = [];
        $ignored = [];
        foreach ($data['settings'] as $key => $value) {
            $key = (string) $key;
            if (!array_key_exists($key, $known) || (!is_scalar($value) && $value !== null)) {
                $ignored[] = $key;
                continue;
            }
            $was = $known[$key];
            if (is_int($was) || is_bool($was)) {
                $value = (int) $value;
            } elseif (is_float($was)) {
                $value = (float) $value;
            } elseif (in_array($key, self::MULTILINE, true)) {
                $value = sanitize_textarea_field((string) $value);
            } else {
                $value = sanitize_text_field((string) $value);
            }
            if (!array_key_exists($key, $current) || $current[$key] != $value) {
                $changed[] = $key;
            }
            $new[$key] = $value;
        }
        sort($changed);
        sort($ignored);
        return ['settings' => $new, 'changed' => $changed, 'ignored' => $ignored];
    }

    /**
     * Import an export. Switching the cache on, or moving it to another Redis, has to pass
     * the same connection test as a save from the settings screen.
     *
     * @param array $data Decoded export.
     * @return array{changed:string[],ignored:string[]}|\WP_Error
     */
    public static function import(array $data) {
        $prepared = self::prepare($data);
        if (is_wp_error($prepared)) {
            return $prepared;
        }
        $blocked = RedisConnection::save_blocked_by(SettingsStore::get_settings([]), $prepared['settings']);
        if ($blocked !== null) {
            return new \WP_Error('aceredis_connection_test_failed', $blocked['message'] . ' Your settings were left as they were.', ['reason' => $blocked['reason']]);
        }
        if ($prepared['changed']) {
            SettingsStore::update_settings($prepared['settings']);
        }
        return ['changed' => $prepared['changed'], 'ignored' => $prepared['ignored']];
    }
}
