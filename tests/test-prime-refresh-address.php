<?php
/**
 * Background page renders go to ACEREDIS_EARLY_REFRESH_ADDR when it is set, one at a time and in
 * parallel, and to no other host. Needs a web server on 127.0.0.1:80. Run inside WordPress:
 *   ARC_PIN=1 wp eval-file tests/test-prime-refresh-address.php --skip-plugins --skip-themes
 * Without ARC_PIN the constant is unset and the same requests must fail to connect.
 */
$arc_file = getenv('ARC_FILE') ?: dirname(__DIR__) . '/includes/class-ace-redis-cache.php';
$arc_pin = (bool) getenv('ARC_PIN');
if ($arc_pin) { defined('ACEREDIS_EARLY_REFRESH_ADDR') || define('ACEREDIS_EARLY_REFRESH_ADDR', '127.0.0.1'); }
if (is_readable(dirname($arc_file) . '/class-logger.php')) { require_once dirname($arc_file) . '/class-logger.php'; }
require_once $arc_file;
add_filter('home_url', function () { return 'http://arc-own.invalid'; });
$arc_seen = [];
add_action('http_api_debug', function ($r, $c, $t, $a, $url) use (&$arc_seen) { $arc_seen[$url] = is_wp_error($r) ? 0 : (int) wp_remote_retrieve_response_code($r); }, 10, 5);
$arc_ref = new ReflectionClass(\AceMedia\RedisCache\AceRedisCache::class);
$arc_obj = $arc_ref->newInstanceWithoutConstructor();
$arc_m = $arc_ref->getMethod('prime_fetch'); $arc_m->setAccessible(true);
$arc_args = ['timeout' => 10, 'redirection' => 0, 'user-agent' => 'arc-test-' . getmypid(), 'headers' => [], 'cookies' => [], 'sslverify' => false];
$arc_m->invoke($arc_obj, ['http://arc-own.invalid/one'], $arc_args);
$arc_m->invoke($arc_obj, ['http://arc-other.invalid/one'], $arc_args);
$ok = (($arc_seen['http://arc-own.invalid/one'] > 0) === $arc_pin) && $arc_seen['http://arc-other.invalid/one'] === 0 && !has_action('http_api_curl');
$arc_m->invoke($arc_obj, ['http://arc-own.invalid/multi-a', 'http://arc-own.invalid/multi-b#mobile'], $arc_args);
echo $ok ? 'PASS' : 'FAIL', ' pin=', (int) $arc_pin, ' ', json_encode($arc_seen), ' ua=', $arc_args['user-agent'], "\n";
if (!$ok) { exit(1); }
