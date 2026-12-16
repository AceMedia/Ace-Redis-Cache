<?php
/**
 * Strict runtime-only requests (no Redis reads) must not delete shared entries they merely
 * refilled with the same value, and must read the shared last_changed stamp. Run with php -n.
 */
if (PHP_SAPI !== 'cli') { exit; }
define('ABSPATH', __DIR__ . '/');
$wp_version = '7.2';
function apply_filters($name, $value) { return $name === 'aceredis_skip_post_object_cache' ? false : $value; }
function is_multisite() { return false; }
class Redis {
    public $items = [], $calls = [];
    public function get($key) { $this->calls[] = 'get'; return $this->items[$key] ?? false; }
    public function set($key, $value, $o = []) { $this->calls[] = 'set'; $this->items[$key] = $value; return true; }
    public function setex($key, $ttl, $value) { $this->calls[] = 'setex'; $this->items[$key] = $value; return true; }
    public function del($key) { $this->calls[] = 'del'; $had = isset($this->items[$key]); unset($this->items[$key]); return (int) $had; }
}
require dirname(__DIR__) . '/assets/dropins/object-cache.php';
class Request extends WP_Object_Cache {
    public function __construct($redis) {
        $this->redis = $redis; $this->namespace = 't:'; $this->generation = 1; $this->connected = true; $this->blog_prefix = '1:';
        $this->runtime_only_mode = true; $this->bypass = true; $this->member_read_mode = false;
    }
    public function at($key, $group) { return $this->k($key, $group); }
    public function seed($key, $group, $value) { $this->redis->items[$this->k($key, $group)] = $this->encode_for_store($value); }
    protected function store_extension() { return true; }
}
$checks = 0;
function ok($ok, $message) { global $checks; ++$checks; if (!$ok) { throw new RuntimeException($message); } }
$post = (object) ['ID' => 7, 'post_title' => 'Hello'];

// (a) identical fill keeps the shared copy, with one GET and no DEL
$redis = new Redis(); $r = new Request($redis); $r->seed(7, 'posts', $post); $redis->calls = [];
ok($r->add(7, clone $post, 'posts') && isset($redis->items[$r->at(7, 'posts')]), 'identical add kept');
ok($redis->calls === ['get'], 'identical add costs one GET: ' . implode(',', $redis->calls));
ok((new Request($redis))->set(7, clone $post, 'posts') && isset($redis->items[$r->at(7, 'posts')]), 'identical set kept');

// (b) a different value deletes it, via add() and via set()
$r->seed(8, 'posts', $post);
ok((new Request($redis))->add(8, (object) ['ID' => 8, 'post_title' => 'Changed'], 'posts') && !isset($redis->items[$r->at(8, 'posts')]), 'different add deletes');
$r->seed(9, 'post_meta', ['a' => [1]]);
ok((new Request($redis))->set(9, ['a' => [2]], 'post_meta') && !isset($redis->items[$r->at(9, 'post_meta')]), 'different set deletes');
// an undecodable shared copy is deleted
$redis->items[$r->at(10, 'posts')] = 'garbage';
(new Request($redis))->add(10, $post, 'posts');
ok(!isset($redis->items[$r->at(10, 'posts')]), 'undecodable copy deleted');

// (c) no shared copy: no error, no DEL, nothing written
$redis = new Redis(); $r = new Request($redis);
ok($r->add(11, $post, 'posts') && $redis->items === [] && !in_array('del', $redis->calls, true), 'absent copy left absent');

// (d) delete() always deletes, even right after an identical fill was kept
$r->seed(12, 'posts', $post); $r2 = new Request($redis); $r2->add(12, clone $post, 'posts');
ok($r2->delete(12, 'posts') && !isset($redis->items[$r->at(12, 'posts')]), 'delete deletes');

// (e) the last_changed stamp is read from Redis and an identical set keeps it
$redis = new Redis(); $r = new Request($redis); $r->seed('last_changed', 'posts', '0.1 100');
ok($r->get('last_changed', 'posts', false, $found) === '0.1 100' && $found, 'stamp read in strict mode');
$redis->calls = [];
ok($r->set('last_changed', '0.1 100', 'posts') && isset($redis->items[$r->at('last_changed', 'posts')]) && $redis->calls === [], 'identical stamp kept without a trip');
// other keys stay unreadable in strict mode
$r->seed(13, 'posts', $post);
ok((new Request($redis))->get(13, 'posts') === false, 'ordinary keys not read in strict mode');

// (f) a new stamp deletes the shared one
ok($r->set('last_changed', '0.2 200', 'posts') && !isset($redis->items[$r->at('last_changed', 'posts')]), 'new stamp invalidates');

// (g) a non-persistent group never reaches Redis
$redis = new Redis(); $r = new Request($redis);
$r->add_non_persistent_groups(['scratch']);
$r->add('last_changed', 'x', 'scratch'); $r->get('last_changed', 'scratch'); $r->set(1, 'y', 'scratch'); $r->delete(1, 'scratch');
ok($redis->calls === [], 'non-persistent group untouched: ' . implode(',', $redis->calls));

echo "Strict fills keep shared entries: {$checks} checks passed.\n";
