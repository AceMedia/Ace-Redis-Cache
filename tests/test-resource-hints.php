<?php
/** Run with wp --skip-plugins eval-file on a disposable Twenty Twenty-Five site. */
require_once dirname(__DIR__) . '/includes/class-resource-hints.php';
use AceMedia\RedisCache\ResourceHints;
function arc_hint_assert($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
}
$initial = has_action('wp');
ResourceHints::boot(['enabled' => 1]);
arc_hint_assert(has_action('wp') === $initial, 'Defaults must leave hooks unchanged');
$clean = ResourceHints::sanitize(['enable_resource_hints' => '1', 'resource_hint_hosts' => "one.test, TWO.test\ntwo.test, bad!host, wrong.test/path, three.test, plain.test"]);
arc_hint_assert($clean['resource_hint_hosts'] === "one.test\ntwo.test\nthree.test\nplain.test", 'Host list normalization');
ResourceHints::boot(['enabled' => 1] + $clean);
wp_enqueue_style('arc-one', 'https://one.test/main.css');
wp_enqueue_script('arc-two', 'https://two.test/app.js');
wp_enqueue_style('arc-three', 'https://three.test/later.css');
wp_enqueue_style('arc-four', 'http://plain.test/no-tls.css');
wp_enqueue_style('arc-five', 'https://unapproved.test/external.css');
do_action('wp');
$preconnect = apply_filters('wp_resource_hints', [], 'preconnect');
arc_hint_assert($preconnect === ['https://one.test', 'https://two.test'], 'Only two queued and approved HTTPS hosts, in priority order');
$resources = ResourceHints::font([]);
arc_hint_assert(count($resources) === 1 && $resources[0]['as'] === 'font' && $resources[0]['crossorigin'] === 'anonymous' && strpos($resources[0]['href'], 'manrope') !== false, 'Native body font preload');
arc_hint_assert(ResourceHints::font($resources) === $resources, 'Existing font preload must take precedence');
if (function_exists('wp_enqueue_script_module')) {
    wp_register_script_module('arc-hint-dependency', '/arc-dependency.mjs');
    wp_enqueue_script_module('arc-hint-entry', '/arc-entry.mjs', ['arc-hint-dependency']);
    ob_start();
    wp_script_modules()->print_script_module_preloads();
    $module_html = ob_get_clean();
    arc_hint_assert(substr_count($module_html, 'arc-dependency.mjs') === 1 && strpos($module_html, 'modulepreload') !== false, 'WordPress keeps its own module dependency preload');
}
echo "PASS: settings, native font selection, existing preload, module dependency and two approved preconnect origins\n";
