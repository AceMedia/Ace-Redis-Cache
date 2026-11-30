<?php
/**
 * Redis connection options: ACL username, Unix socket path, database number and key prefix.
 *
 * One place that knows how these four settings are cleaned, which wp-config.php constant
 * overrides each of them, and how the settings screen shows them. The drop-ins run before the
 * plugin loads and cannot use this class, so they repeat the same rules in a few lines each.
 *
 * @package AceMedia\RedisCache
 * @since 0.10.6
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

class ConnectionSettings {

    /** Longest key prefix that is stored. */
    const PREFIX_MAX = 32;

    /** Highest database number that is accepted (the server may allow fewer). */
    const DATABASE_MAX = 255;

    /** Setting key => the constant that overrides it. */
    const CONSTANTS = [
        'username'   => 'ACEREDIS_USERNAME',
        'socket'     => 'ACEREDIS_SOCKET',
        'database'   => 'ACEREDIS_DB',
        'key_prefix' => 'ACEREDIS_PREFIX',
    ];

    /**
     * @return array The four settings with their default values.
     */
    public static function defaults() {
        return [
            'username'   => '',
            'socket'     => '',
            'database'   => 0,
            'key_prefix' => '',
        ];
    }

    /**
     * Clean the four connection options. A key missing from the input (a field that was
     * disabled because a constant overrides it is not submitted) keeps its stored value.
     *
     * @param array $input    Submitted values.
     * @param array $existing Settings as stored, used for keys the input does not carry.
     * @return array Only username, socket, database and key_prefix.
     */
    public static function sanitize(array $input, array $existing = []) {
        $clean = [];
        foreach (self::defaults() as $key => $default) {
            if (array_key_exists($key, $input)) {
                $value = $input[$key];
            } elseif (array_key_exists($key, $existing)) {
                $value = $existing[$key];
            } else {
                $value = $default;
            }
            $clean[$key] = self::clean($key, $value);
        }
        return $clean;
    }

    /**
     * Clean one value.
     *
     * @param string $key   username, socket, database or key_prefix.
     * @param mixed  $value Raw value.
     * @return string|int
     */
    public static function clean($key, $value) {
        if ($key === 'database') {
            if (!is_scalar($value) || !is_numeric($value)) {
                return 0;
            }
            return max(0, min(self::DATABASE_MAX, (int) $value));
        }
        $value = is_scalar($value) ? (string) $value : '';
        if ($key === 'username') {
            // An ACL username has no spaces or control characters.
            $value = preg_replace('/[\x00-\x20\x7f]+/', '', $value);
            return substr((string) $value, 0, 128);
        }
        if ($key === 'socket') {
            $value = trim((string) preg_replace('/[\x00-\x1f\x7f]+/', '', $value));
            if (stripos($value, 'unix://') === 0) {
                $value = substr($value, 7);
            }
            // Only an absolute path can be a socket.
            if ($value === '' || $value[0] !== '/') {
                return '';
            }
            return substr($value, 0, 255);
        }
        if ($key === 'key_prefix') {
            $value = trim((string) preg_replace('/[^A-Za-z0-9_:-]+/', '', $value), ':');
            return trim(substr($value, 0, self::PREFIX_MAX), ':');
        }
        return '';
    }

    /**
     * The constant overriding a setting, when it is defined.
     *
     * @param string $key Setting key.
     * @return string Constant name, or '' when the setting is in charge.
     */
    public static function overridden_by($key) {
        $constant = self::CONSTANTS[$key] ?? '';
        return ($constant !== '' && defined($constant)) ? $constant : '';
    }

    /**
     * The connection details in use: the settings, with the constants for username, socket,
     * database and key prefix winning when they are defined. Host, port, password and TLS come
     * from the settings, as the plugin's own connection has always read them.
     *
     * @param array $settings Plugin settings.
     * @return array host, port, password, username, socket, database, key_prefix, tls.
     */
    public static function effective(
        #[\SensitiveParameter]
        array $settings
    ) {
        $own = self::sanitize($settings);
        foreach (self::CONSTANTS as $key => $constant) {
            if (defined($constant)) {
                $own[$key] = self::clean($key, constant($constant));
            }
        }
        return [
            'host'       => (string) ($settings['host'] ?? '127.0.0.1'),
            'port'       => (int) ($settings['port'] ?? 6379),
            'password'   => (string) ($settings['password'] ?? ''),
            'username'   => $own['username'],
            'socket'     => $own['socket'],
            'database'   => $own['database'],
            'key_prefix' => $own['key_prefix'],
            'tls'        => !empty($settings['enable_tls']),
        ];
    }

    /**
     * The socket the plugin's own connection (the page store) should use, or ''. When
     * ACEREDIS_PAGE_HOST points the page cache at a separate server, the socket belongs to the
     * object cache only and the page store stays on the host and port.
     *
     * @param array $settings Plugin settings.
     * @return string
     */
    public static function page_store_socket(
        #[\SensitiveParameter]
        array $settings
    ) {
        if (defined('ACEREDIS_PAGE_HOST') && ACEREDIS_PAGE_HOST !== '') {
            return '';
        }
        $effective = self::effective($settings);
        return $effective['socket'];
    }

    /**
     * Send AUTH on a connection: username and password when a username is set, the password
     * alone otherwise, nothing when both are empty.
     *
     * @param object $redis    Connected client.
     * @param string $username ACL username, or ''.
     * @param string $password Password, or ''.
     * @return bool False when the server refused. Exceptions from the client pass through.
     */
    public static function authenticate(
        $redis,
        $username,
        #[\SensitiveParameter]
        $password
    ) {
        $username = (string) $username;
        $password = (string) $password;
        if ($username !== '') {
            return (bool) $redis->auth([$username, $password]);
        }
        if ($password !== '') {
            return (bool) $redis->auth($password);
        }
        return true;
    }

    /**
     * The page cache drop-in runs before WordPress and cannot read the settings, so it only
     * knows constants. List the define() lines wp-config.php needs for it to connect the way
     * the settings do. The password is never printed: its line carries a placeholder.
     *
     * @param array $settings Plugin settings.
     * @return string[] Lines to add (or correct) in wp-config.php; empty when none are needed.
     */
    public static function dropin_constants_hint(
        #[\SensitiveParameter]
        array $settings
    ) {
        $want = self::effective($settings);
        $paged = defined('ACEREDIS_PAGE_HOST') && ACEREDIS_PAGE_HOST !== '';
        $name = function ($suffix) use ($paged) {
            // With ACEREDIS_PAGE_HOST set, the drop-in reads the ACEREDIS_PAGE_* set first.
            if ($paged && in_array($suffix, ['HOST', 'PORT', 'PASSWORD', 'USERNAME', 'DB'], true)) {
                return 'ACEREDIS_PAGE_' . $suffix;
            }
            return 'ACEREDIS_' . $suffix;
        };
        // What the drop-in reads today for one value: the page constant, then the general one.
        $seen = function ($suffix, $default) use ($paged) {
            if ($paged && defined('ACEREDIS_PAGE_' . $suffix)) {
                return constant('ACEREDIS_PAGE_' . $suffix);
            }
            return defined('ACEREDIS_' . $suffix) ? constant('ACEREDIS_' . $suffix) : $default;
        };
        $line = function ($constant, $value) {
            return sprintf("define('%s', %s);", $constant, is_int($value) ? (string) $value : "'" . addcslashes((string) $value, "'\\") . "'");
        };

        $lines = [];
        $socket = $paged ? '' : $want['socket'];
        if ($socket !== '') {
            // On a socket the host and port do not matter.
            if (!defined('ACEREDIS_SOCKET') || (string) ACEREDIS_SOCKET !== $socket) {
                $lines[] = $line('ACEREDIS_SOCKET', $socket);
            }
        } else {
            $host = $want['host'];
            if ($want['tls'] && $host !== '' && strpos($host, '://') === false) {
                $host = 'tls://' . $host;
            }
            if ($host !== '' && (string) $seen('HOST', '127.0.0.1') !== $host) {
                $lines[] = $line($name('HOST'), $host);
            }
            if ($want['port'] > 0 && (int) $seen('PORT', 6379) !== $want['port']) {
                $lines[] = $line($name('PORT'), $want['port']);
            }
        }
        if ((string) $seen('USERNAME', '') !== $want['username']) {
            $lines[] = $line($name('USERNAME'), $want['username']);
        }
        if ((string) $seen('PASSWORD', '') !== $want['password']) {
            $lines[] = $want['password'] === ''
                ? $line($name('PASSWORD'), '')
                : sprintf("define('%s', 'your Redis password');", $name('PASSWORD'));
        }
        if ((int) $seen('DB', 0) !== $want['database']) {
            $lines[] = $line($name('DB'), $want['database']);
        }
        return $lines;
    }

    /**
     * Echo the four fields for the settings screen.
     *
     * @param array  $settings Plugin settings.
     * @param string $layout   'table' for <tr><th><td> rows, 'rows' for the screen's own
     *                         <div class="setting-row"> markup.
     */
    public static function render_fields(
        #[\SensitiveParameter]
        array $settings,
        $layout = 'table'
    ) {
        $stored = self::sanitize($settings);
        $fields = [
            'username' => [
                'label'       => __('Username', 'ace-redis-cache'),
                'description' => __('ACL username, for Redis 6 or later and managed services that need one. Leave empty to sign in with the password alone.', 'ace-redis-cache'),
                'type'        => 'text',
                'class'       => 'regular-text',
                'extra'       => ' autocomplete="off" spellcheck="false" maxlength="128"',
            ],
            'socket' => [
                'label'       => __('Unix socket path', 'ace-redis-cache'),
                'description' => __('Full path to the Redis socket, for example /var/run/redis/redis.sock. When set, it is used in place of the host and port. Leave empty to connect by host and port.', 'ace-redis-cache'),
                'type'        => 'text',
                'class'       => 'regular-text code',
                'extra'       => ' spellcheck="false" maxlength="255" placeholder="/var/run/redis/redis.sock"',
            ],
            'database' => [
                'label'       => __('Database number', 'ace-redis-cache'),
                'description' => __('The Redis logical database to use, 0 by default. Changing it starts with an empty cache.', 'ace-redis-cache'),
                'type'        => 'number',
                'class'       => 'small-text',
                'extra'       => ' min="0" max="' . self::DATABASE_MAX . '" step="1"',
            ],
            'key_prefix' => [
                'label'       => __('Key prefix', 'ace-redis-cache'),
                'description' => __('Tells this site\'s object cache keys apart from another install on the same Redis database. Letters, numbers, underscore, hyphen and colon, up to 32 characters. Leave empty to keep the prefix worked out for this site. Changing it starts with an empty object cache. Cached pages are already kept apart by host name and are not affected.', 'ace-redis-cache'),
                'type'        => 'text',
                'class'       => 'regular-text code',
                'extra'       => ' spellcheck="false" maxlength="' . self::PREFIX_MAX . '" pattern="[A-Za-z0-9_:\-]*"',
            ],
        ];
        $effective = self::effective($settings);
        $table = ($layout !== 'rows');
        foreach ($fields as $key => $field) {
            $constant = self::overridden_by($key);
            $value = $constant !== '' ? $effective[$key] : $stored[$key];
            $id = 'aceredis_' . $key;
            echo $table ? '<tr><th scope="row">' : '<div class="setting-row"><div class="setting-label">';
            echo '<label for="' . esc_attr($id) . '">' . esc_html($field['label']) . '</label>';
            echo $table ? '</th><td>' : '</div><div class="setting-field">';
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 'extra' is a fixed attribute string built above.
            echo '<input type="' . esc_attr($field['type']) . '" id="' . esc_attr($id) . '" name="' . esc_attr('aceredis_cache_settings[' . $key . ']') . '" value="' . esc_attr((string) $value) . '" class="' . esc_attr($field['class']) . '"' . $field['extra'] . ($constant !== '' ? ' disabled="disabled"' : '') . ' />';
            echo '<p class="description">' . esc_html($field['description']) . '</p>';
            if ($constant !== '') {
                echo '<p class="description"><strong>' . esc_html(sprintf(
                    /* translators: %s: name of a wp-config.php constant. */
                    __('Set by the %s constant in wp-config.php, which wins over this setting.', 'ace-redis-cache'),
                    $constant
                )) . '</strong></p>';
            }
            echo $table ? '</td></tr>' : '</div></div>';
        }
    }
}
