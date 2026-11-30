<?php
/** Isolated public fragment opt-in and legacy upgrade checks. */
define('ABSPATH', __DIR__);
require_once dirname(__DIR__) . '/includes/class-public-fragments.php';
use AceMedia\RedisCache\PublicFragments;

function add_action($name, $handler, ...$args) { $GLOBALS['arc_hooks'][$name] = $handler; }
function add_filter($name, $handler, ...$args) { add_action($name, $handler); }
function apply_filters($name, $value) { return ['hours' => ['ttl' => 60, 'text' => static function () { return 'Open & staffed'; }]]; }
function wp_unslash($value) { return $value; }
function esc_html($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value) { return esc_html($value); }
function assert_esi($ok, $message) { if (!$ok) { throw new RuntimeException($message); } }

$_SERVER['REQUEST_METHOD'] = 'GET';
$GLOBALS['arc_hooks'] = [];
PublicFragments::boot(['enable_esi' => true]);
assert_esi(!$GLOBALS['arc_hooks'] && !PublicFragments::enabled([]), 'Missing token must disable ESI');
assert_esi(PublicFragments::render('hours') === 'Open &amp; staffed', 'Off must render escaped inline text');

define('ACEREDIS_PUBLIC_ESI_TOKEN', str_repeat('x', 32));
foreach ([[], ['enable_esi' => null], ['enable_esi' => true]] as $settings) {
    $GLOBALS['arc_hooks'] = [];
    PublicFragments::boot($settings);
    assert_esi(isset($GLOBALS['arc_hooks']['render_block'], $GLOBALS['arc_hooks']['parse_request']), 'Legacy and explicit opt-in must activate');
    assert_esi(strpos(PublicFragments::render('hours'), 'data-aceredis-public-fragment') !== false, 'Active public marker');
}
foreach ([false, '0', 'false'] as $off) {
    $GLOBALS['arc_hooks'] = [];
    $_SERVER['HTTP_COOKIE'] = 'fixture=private';
    PublicFragments::boot(['enable_esi' => $off]);
    unset($_SERVER['HTTP_COOKIE']);
    assert_esi(!isset($GLOBALS['arc_hooks']['render_block']), 'Disabled switch must skip dynamic block registration');
    assert_esi(isset($GLOBALS['arc_hooks']['send_headers'], $GLOBALS['arc_hooks']['parse_request']), 'Keep the private bypass and disabled endpoint guard');
    assert_esi(PublicFragments::render('hours') === 'Open &amp; staffed', 'Disabled switch must skip markers');
}
echo "Public fragment settings passed.\n";
