<?php
/** Standalone companion discovery and invalidation regression. */
require __DIR__ . '/bootstrap-isolated.php';

use AceMedia\RedisCache\ImageCompanion;

function check($ok, $message) { if (!$ok) { throw new RuntimeException($message); } }
function wp_load_alloptions() { return $GLOBALS['options'][get_current_blog_id()] ?? []; }
function remove_filter($hook, $cb) {}
function get_option($name, $default = false) { return $GLOBALS['options'][get_current_blog_id()][$name] ?? $default; }
function update_option($name, $value, $autoload) { $GLOBALS['options'][get_current_blog_id()][$name] = $value; return true; }
function wp_generate_uuid4() { return bin2hex(random_bytes(16)); }
function get_post_meta($id, $key, $single) { return ['file'=>'photo.jpg', 'image_meta'=>['camera'=>'old']]; }
function add_filter($hook, $cb) { add_action($hook, $cb); }
function get_plugins() { return $GLOBALS['plugins']; }
function is_plugin_active($file) { return in_array($file, $GLOBALS['active'], true); }
function get_current_blog_id() { return $GLOBALS['blog']; }
function switch_to_blog($blog) { $GLOBALS['previous'][] = $GLOBALS['blog']; $GLOBALS['blog'] = $blog; }
function restore_current_blog() { $GLOBALS['blog'] = array_pop($GLOBALS['previous']); }
function wp_attachment_is_image($id) { return $id !== 99; }
function is_multisite() { return true; }
function wp_next_scheduled($hook) { return in_array($hook, $GLOBALS['scheduled'] ?? [], true); }
function wp_schedule_single_event($time, $hook) { $GLOBALS['scheduled'][] = $hook; }
function get_sites($args) { return [(object) ['path' => '/'], (object) ['path' => '/shop/']]; }
function trailingslashit($path) { return rtrim($path, '/') . '/'; }
function add_action($hook, $callback) { $GLOBALS['hooks'][$hook][] = $callback; }
function do_action($hook, ...$args) { foreach ($GLOBALS['hooks'][$hook] ?? [] as $cb) { $cb(...$args); } }
$GLOBALS['blog'] = 1;
$GLOBALS['active'] = $GLOBALS['plugins'] = [];
check(ImageCompanion::installed() === ['absent', ''], 'Absent state');
$file = 'release-dir-1.4/Ace-Image-Enhancer.php';
$GLOBALS['plugins']['lookalike/plugin.php'] = ['Name' => 'Image Enhancer'];
$GLOBALS['plugins'][$file] = ['Name' => 'Ace Image Enhancer'];
check(ImageCompanion::installed() === ['inactive', $file], 'Actual inactive basename');
$GLOBALS['plugins']['active-directory/loader.php'] = ['Name' => 'Ace Image Enhancer'];
$GLOBALS['active'] = ['active-directory/loader.php'];
check(ImageCompanion::installed() === ['active', $GLOBALS['active'][0]], 'Active copy takes precedence');
$manager = new class {
    public $clears = [];
    public $backend = [];
    public $available = true;
    public $missed = 0;
    public function get_redis_connection() { return $this; }
    public function get_connection() { return $this->available ? $this : null; }
    public function note_missed_write() { $this->missed++; }
    public $deleted = [];
    public function scan_keys($pattern) { return $this->stored; }
    public $stored = [];
    public function delete_keys_chunked($keys) { $this->deleted = $keys; return count($keys); }
    public function rawCommand($cmd, $key, ...$args) {
        if ($cmd === 'DEL') { unset($this->backend[$key]); return 1; }
        if (isset($args[1]) && isset($this->backend[$key])) { return false; }
        $this->backend[$key] = $args[0];
        if (!isset($args[1])) { $this->clears[] = get_current_blog_id(); }
        return true;
    }
};
ImageCompanion::remember_options([]);
check(ImageCompanion::page_key_parts([]) === [], 'No key or read for sites without Lens');
ImageCompanion::boot($manager);
do_action('update_option_ace_image_enhancer_options', [], ['image_format'=>'avif']);
do_action('shutdown');
check(!$manager->clears, 'Inactive companion cannot clear pages');
do_action('activated_plugin', 'lookalike/plugin.php', false);
check(!$manager->clears, 'Unrelated plugin lifecycle leaves page markup alone');
do_action('activated_plugin', $file, false);
do_action('deactivated_plugin', $file, false);
check(count($manager->clears) === 2 && ImageCompanion::page_key_parts([]) !== [], 'Lifecycle rotates keys even when Lens is no longer loaded');
$manager->clears = [];
if (!class_exists('Ace_Image_Enhancer')) { class Ace_Image_Enhancer {} }
$GLOBALS['active'] = [];
check(ImageCompanion::installed() === ['active', ''], 'Must-use loader');
do_action('update_option_ace_image_enhancer_options', ['image_quality'=>55], ['image_quality'=>80]);
do_action('add_attachment', 78);
do_action('added_post_meta', 1, 78, '_wp_attachment_metadata');
do_action('added_post_meta', 5, 79, '_wp_attached_file');
do_action('added_post_meta', 6, 79, '_wp_attachment_metadata');
do_action('add_attachment', 79);
do_action('update_post_meta', 1, 20, '_wp_attachment_metadata', ['file'=>'photo.jpg', 'image_meta'=>['camera'=>'new']]);
do_action('updated_post_meta', 1, 20, '_wp_attachment_metadata');
do_action('updated_post_meta', 1, 99, '_wp_attachment_metadata');
do_action('updated_post_meta', 1, 20, '_edit_lock');
do_action('shutdown');
check(!$manager->clears, 'No clear for unrelated options, initial upload, video or other metadata');
do_action('updated_post_meta', 1, 20, '_wp_attachment_metadata');
do_action('updated_post_meta', 2, 21, '_wp_attached_file');
do_action('added_post_meta', 3, 22, '_wp_attachment_metadata');
do_action('deleted_post_meta', [4], 23, '_wp_attached_file');
switch_to_blog(2);
do_action('update_option_ace_image_enhancer_options', ['image_format'=>'webp'], ['image_format'=>'avif']);
restore_current_blog();
do_action('shutdown');
check($manager->clears === [1, 2] && get_current_blog_id() === 1, 'One clear per changed blog and restore context');

$parts = ImageCompanion::page_key_parts(['existing']);
list(, $scope, $revision) = explode('-', $parts[1]);
$raw_key = 'page_cache_meta:page_cache:arcimg-' . $scope . ':example.com:v1:gen';
check($parts[0] === 'existing' && $manager->backend[$raw_key] === $revision, 'Early and runtime share site revision');
check(in_array('aceredis_image_companion_sweep', $GLOBALS['scheduled'], true), 'A revision change schedules the sweep');
$tail = ':https:d:example.com:v0:p3:arcimg-' . $scope . '-';
$manager->stored = ['page_cache_min:page_cache:/a/' . $tail . $revision, 'page_cache_min:page_cache:/a/' . $tail . '0',
    'ace:1:fresh:page_cache:/b/' . $tail . str_repeat('a', 32), 'page_cache_min:page_cache:/c/:https:d:example.com:v0:p3:arcimg-' . str_repeat('b', 32) . '-0'];
do_action('aceredis_image_companion_sweep');
check($manager->deleted === [$manager->stored[1], $manager->stored[2]], 'Sweep removes only this site\'s superseded revisions');
ImageCompanion::publish($manager, ['arcimg-' . $scope . '-0']);
check($manager->backend[$raw_key] === $revision, 'Older page builds cannot revert a changed revision');
switch_to_blog(2);
check(ImageCompanion::page_key_parts([])[0] !== $parts[1], 'Site isolation on a shared host');
restore_current_blog();
$manager->available = false;
do_action('delete_option_ace_image_enhancer_options');
do_action('shutdown');
check($manager->missed === 1 && ImageCompanion::page_key_parts(['existing']) !== $parts, 'Failed connection leaves the new persistent revision and invokes outage handling');
echo "PASS image companion detection, metadata diffs, coalesced revisions, overlapping writes and outage handling\n";
