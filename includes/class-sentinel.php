<?php
/**
 * Redis Sentinel: ask the sentinels which server is the primary, then connect to that.
 *
 * Sentinel keeps a primary and its replicas under watch and promotes a replica when the
 * primary fails. A client must therefore not be given a fixed address: it asks a sentinel
 * for the current primary of a named service each time it connects. Everything after that
 * is an ordinary connection, so nothing else in the plugin changes.
 *
 * The two drop-ins run before the plugin's classes can be loaded and carry their own copy of
 * primary() as aceredis_sentinel_primary(). A unit test keeps the three in step.
 *
 * @package AceMedia\RedisCache
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

class Sentinel {

    /** A sentinel listens here unless told otherwise. */
    const DEFAULT_PORT = 26379;

    /** Most sentinels that are stored or asked. */
    const MAX_SENTINELS = 10;

    /** Setting key => the constant that overrides it. */
    const CONSTANTS = [
        'sentinel_hosts'   => 'ACEREDIS_SENTINELS',
        'sentinel_service' => 'ACEREDIS_SENTINEL_SERVICE',
    ];

    /** @var array Resolved primaries for this request, by configuration. */
    private static $resolved = [];

    /** @return array The two settings with their default values. */
    public static function defaults() {
        return [
            'sentinel_hosts'   => '',
            'sentinel_service' => '',
        ];
    }

    /**
     * Clean the two settings. A key missing from the input (a field disabled because a
     * constant overrides it is not submitted) keeps its stored value.
     *
     * @param array $input    Submitted values.
     * @param array $existing Settings as stored.
     * @return array Only sentinel_hosts and sentinel_service.
     */
    public static function sanitize(array $input, array $existing = []) {
        $clean = [];
        foreach (self::defaults() as $key => $default) {
            $value = array_key_exists($key, $input) ? $input[$key] : (array_key_exists($key, $existing) ? $existing[$key] : $default);
            $clean[$key] = $key === 'sentinel_hosts' ? implode("\n", self::parse($value)) : self::clean_service($value);
        }
        return $clean;
    }

    /** A service name as Sentinel accepts it: letters, digits and . _ - only. */
    public static function clean_service($value) {
        $value = is_scalar($value) ? (string) $value : '';
        return substr((string) preg_replace('/[^A-Za-z0-9._-]+/', '', $value), 0, 64);
    }

    /**
     * Turn a list of sentinel addresses (one per line, or separated by commas) into valid,
     * unique "host:port" strings. A missing port means 26379. Bad entries are dropped.
     *
     * @param mixed $raw
     * @return string[]
     */
    public static function parse($raw) {
        // aceredis-sentinel-parse:start
        if (is_array($raw)) {
            $raw = implode("\n", array_filter($raw, 'is_scalar'));
        }
        $out = [];
        foreach (preg_split('/[\s,;]+/', is_scalar($raw) ? (string) $raw : '') as $entry) {
            $entry = trim((string) $entry);
            if ($entry === '') {
                continue;
            }
            if (preg_match('/^\[([0-9A-Fa-f:]+)\](?::(\d{1,5}))?$/', $entry, $m)) {
                $host = '[' . strtolower($m[1]) . ']';
            } elseif (preg_match('/^([A-Za-z0-9._-]+)(?::(\d{1,5}))?$/', $entry, $m)) {
                $host = strtolower($m[1]);
            } else {
                continue;
            }
            // A sentinel listens on 26379 unless told otherwise.
            $port = isset($m[2]) ? (int) $m[2] : 26379;
            if ($port < 1 || $port > 65535) {
                continue;
            }
            $out[$host . ':' . $port] = true;
            // Ten sentinels are plenty; more only slows a request down when they are all unreachable.
            if (count($out) >= 10) {
                break;
            }
        }
        return array_keys($out);
        // aceredis-sentinel-parse:end
    }

    /**
     * The Sentinel set-up in use, with constants winning over settings, or null when Sentinel
     * is not configured (it needs at least one address and a service name).
     *
     * @param array $settings Plugin settings.
     * @return array{sentinels:string[],service:string,password:string}|null
     */
    public static function config(
        #[\SensitiveParameter]
        array $settings
    ) {
        $hosts = defined('ACEREDIS_SENTINELS') ? ACEREDIS_SENTINELS : ($settings['sentinel_hosts'] ?? '');
        $service = defined('ACEREDIS_SENTINEL_SERVICE') ? ACEREDIS_SENTINEL_SERVICE : ($settings['sentinel_service'] ?? '');
        $sentinels = self::parse($hosts);
        $service = self::clean_service($service);
        if (!$sentinels || $service === '') {
            return null;
        }
        return [
            'sentinels' => $sentinels,
            'service'   => $service,
            // The sentinels' own password, when they have one. A constant only.
            'password'  => defined('ACEREDIS_SENTINEL_PASSWORD') && is_scalar(ACEREDIS_SENTINEL_PASSWORD) ? (string) ACEREDIS_SENTINEL_PASSWORD : '',
        ];
    }

    /** @return string The constant overriding a setting, or '' when the setting is in charge. */
    public static function overridden_by($key) {
        $constant = self::CONSTANTS[$key] ?? '';
        return ($constant !== '' && defined($constant)) ? $constant : '';
    }

    /**
     * Ask the sentinels, in order, for the primary of a service. The first one that answers
     * wins; a sentinel that is down or does not know the service is skipped.
     *
     * @param string[] $sentinels "host:port" strings.
     * @param string   $service   Service name.
     * @param float    $timeout   Seconds allowed per sentinel.
     * @param string   $password  The sentinels' password, or ''.
     * @return array{0:string,1:int}|null Host and port of the primary, or null.
     */
    public static function primary(
        array $sentinels,
        $service,
        $timeout = 0.5,
        #[\SensitiveParameter]
        $password = ''
    ) {
        // aceredis-sentinel-primary:start
        if (!class_exists('Redis', false) || $service === '') {
            return null;
        }
        foreach ($sentinels as $sentinel) {
            $cut = strrpos((string) $sentinel, ':');
            if ($cut === false) {
                continue;
            }
            $sentinel_host = trim(substr((string) $sentinel, 0, $cut), '[]');
            $sentinel_port = (int) substr((string) $sentinel, $cut + 1);
            $client = null;
            try {
                $client = new \Redis();
                if (!@$client->connect($sentinel_host, $sentinel_port, (float) $timeout, null, 0, (float) $timeout)) {
                    continue;
                }
                if ((string) $password !== '') {
                    @$client->auth((string) $password);
                }
                $answer = $client->rawCommand('SENTINEL', 'get-master-addr-by-name', (string) $service);
                if (is_array($answer) && count($answer) >= 2 && is_string($answer[0]) && $answer[0] !== '' && (int) $answer[1] > 0) {
                    return [$answer[0], (int) $answer[1]];
                }
            } catch (\Throwable $e) {
                // This sentinel cannot help: ask the next one.
            } finally {
                if ($client) {
                    try { $client->close(); } catch (\Throwable $e) {}
                }
            }
        }
        return null;
        // aceredis-sentinel-primary:end
    }

    /**
     * Where to connect: the primary the sentinels name.
     *
     * @param array $settings Plugin settings.
     * @param bool  $refresh  Ask again even if this request already has an answer (after a
     *                        connection to the remembered primary failed).
     * @return array{host:string,port:int}|false|null Null when Sentinel is not configured,
     *                        false when it is but no sentinel named a primary.
     */
    public static function endpoint(
        #[\SensitiveParameter]
        array $settings,
        $refresh = false
    ) {
        $config = self::config($settings);
        if ($config === null) {
            return null;
        }
        $memo = md5(implode(',', $config['sentinels']) . '|' . $config['service']);
        if (!$refresh && array_key_exists($memo, self::$resolved)) {
            return self::$resolved[$memo];
        }
        $timeout = defined('ACEREDIS_TIMEOUT') ? (float) ACEREDIS_TIMEOUT : 0.5;
        $primary = self::primary($config['sentinels'], $config['service'], $timeout, $config['password']);
        return self::$resolved[$memo] = $primary ? ['host' => $primary[0], 'port' => $primary[1]] : false;
    }

    /**
     * For diagnostics: the primary now, and when it last changed. Remembered in a transient,
     * so a failover shows up the next time anyone looks.
     *
     * @param array $settings Plugin settings.
     * @return array|null Null when Sentinel is not configured.
     */
    public static function status(
        #[\SensitiveParameter]
        array $settings
    ) {
        $config = self::config($settings);
        if ($config === null) {
            return null;
        }
        $endpoint = self::endpoint($settings, true);
        $primary = $endpoint ? $endpoint['host'] . ':' . $endpoint['port'] : '';
        $seen = get_transient('aceredis_sentinel_primary');
        $seen = is_array($seen) ? $seen : [];
        if ($primary !== '' && ($seen['primary'] ?? '') !== $primary) {
            $seen = [
                'primary'  => $primary,
                'previous' => (string) ($seen['primary'] ?? ''),
                'since'    => time(),
            ];
            set_transient('aceredis_sentinel_primary', $seen, 30 * DAY_IN_SECONDS);
        }
        return [
            'service'   => $config['service'],
            'sentinels' => $config['sentinels'],
            'primary'   => $primary,
            'previous'  => $primary !== '' ? (string) ($seen['previous'] ?? '') : '',
            'since'     => $primary !== '' ? (int) ($seen['since'] ?? 0) : 0,
        ];
    }

    /**
     * The wp-config.php lines the page cache drop-in needs to use the same sentinels (it runs
     * before WordPress and cannot read the settings).
     *
     * @param array $settings Plugin settings.
     * @return string[] Empty when Sentinel is not in use or the constants already match.
     */
    public static function dropin_constants_hint(
        #[\SensitiveParameter]
        array $settings
    ) {
        $config = self::config($settings);
        if ($config === null) {
            return [];
        }
        $lines = [];
        $list = implode(',', $config['sentinels']);
        if (!defined('ACEREDIS_SENTINELS') || implode(',', self::parse(ACEREDIS_SENTINELS)) !== $list) {
            $lines[] = sprintf("define('ACEREDIS_SENTINELS', '%s');", $list);
        }
        if (!defined('ACEREDIS_SENTINEL_SERVICE') || self::clean_service(ACEREDIS_SENTINEL_SERVICE) !== $config['service']) {
            $lines[] = sprintf("define('ACEREDIS_SENTINEL_SERVICE', '%s');", $config['service']);
        }
        return $lines;
    }

    /**
     * Echo the two fields for the settings screen, in the screen's own row markup.
     *
     * @param array $settings Plugin settings.
     */
    public static function render_fields(
        #[\SensitiveParameter]
        array $settings
    ) {
        $hosts_constant = self::overridden_by('sentinel_hosts');
        $service_constant = self::overridden_by('sentinel_service');
        $hosts = $hosts_constant !== '' ? implode("\n", self::parse(constant($hosts_constant))) : (string) ($settings['sentinel_hosts'] ?? '');
        $service = $service_constant !== '' ? self::clean_service(constant($service_constant)) : (string) ($settings['sentinel_service'] ?? '');
        ?>
        <div class="setting-row">
            <div class="setting-label">
                <label for="aceredis_sentinel_hosts"><?php esc_html_e('Sentinel addresses', 'ace-redis-cache'); ?></label>
            </div>
            <div class="setting-field">
                <textarea name="aceredis_cache_settings[sentinel_hosts]" id="aceredis_sentinel_hosts" rows="3" class="large-text code" placeholder="10.0.0.1:26379"<?php disabled($hosts_constant !== ''); ?>><?php echo esc_textarea($hosts); ?></textarea>
                <p class="description"><?php esc_html_e('For Redis behind Sentinel: one sentinel per line, as host:port (26379 if no port is given). With these and a service name set, the plugin asks the sentinels for the current primary and connects to that, so the host and port above are not used. Leave empty to connect to the host and port above.', 'ace-redis-cache'); ?></p>
                <?php if ($hosts_constant !== '') : ?>
                    <p class="description"><?php
                    /* translators: %s: constant name */
                    echo esc_html(sprintf(__('Set by the %s constant in wp-config.php.', 'ace-redis-cache'), $hosts_constant));
                    ?></p>
                <?php endif; ?>
            </div>
        </div>
        <div class="setting-row">
            <div class="setting-label">
                <label for="aceredis_sentinel_service"><?php esc_html_e('Sentinel service name', 'ace-redis-cache'); ?></label>
            </div>
            <div class="setting-field">
                <input type="text" name="aceredis_cache_settings[sentinel_service]" id="aceredis_sentinel_service" value="<?php echo esc_attr($service); ?>" class="regular-text" placeholder="mymaster"<?php disabled($service_constant !== ''); ?> />
                <p class="description"><?php esc_html_e('The name the sentinels know the primary by. The password and username above are still the Redis server\'s own. If the sentinels have a password of their own, define ACEREDIS_SENTINEL_PASSWORD in wp-config.php.', 'ace-redis-cache'); ?></p>
                <?php if ($service_constant !== '') : ?>
                    <p class="description"><?php
                    /* translators: %s: constant name */
                    echo esc_html(sprintf(__('Set by the %s constant in wp-config.php.', 'ace-redis-cache'), $service_constant));
                    ?></p>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }
}
