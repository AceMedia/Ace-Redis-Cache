<?php
/* Router for the disposable PHP development server. Both arms use the same WordPress site. */
if ('cli-server' !== PHP_SAPI || !in_array($_SERVER['REMOTE_ADDR'], ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit;
}
$root = realpath($_SERVER['DOCUMENT_ROOT']);
$path = realpath($root . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if ($path && strpos($path, $root . DIRECTORY_SEPARATOR) === 0 && is_file($path)) { return false; }
// Preinitialised WordPress filters execute during plugin bootstrap. Keep the stock rule in both arms.
$GLOBALS['wp_filter']['option_aceredis_cache_settings'][99][] = [
    'function' => static function ($settings) {
        $settings['enable_ml_preloading'] = ($_SERVER['HTTP_X_ARC_BENCH_ARM'] ?? '') === 'treatment';
        return $settings;
    },
    'accepted_args' => 1,
];
require $root . '/index.php';
