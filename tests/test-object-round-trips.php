<?php
/**
 * The shared notoptions list, reading ahead and local add() answers. Run with php -n.
 * Several WP_Object_Cache instances over one store stand for separate requests.
 */
if (PHP_SAPI !== 'cli') { exit; }
define('ABSPATH', __DIR__ . '/');
$wp_version = '7.2';
function apply_filters($name, $value) { return $name === 'aceredis_skip_post_object_cache' ? false : $value; }
function is_multisite() { return true; }
class Redis {
    public $items = [], $calls = [], $clustered = false, $no_pipeline = false;
    private $queue = null;
    private function did($what) { $this->calls[] = $what; }
    public function get($key) {
        if ($this->queue !== null) { $this->queue[] = $key; return $this; }
        $this->did('get'); return $this->items[$key] ?? false;
    }
    public function mGet($keys) {
        $this->did('mget');
        return $this->clustered ? false : array_map(function ($k) { return $this->items[$k] ?? false; }, $keys);
    }
    public function pipeline() { if ($this->no_pipeline) { throw new Exception('no'); } $this->queue = []; return $this; }
    public function discard() { $this->queue = null; }
    public function exec() {
        $this->did('pipeline'); $q = $this->queue; $this->queue = null;
        return array_map(function ($k) { return $this->items[$k] ?? false; }, $q);
    }
    public function set($key, $value, $o = []) {
        $this->did('set');
        if (in_array('nx', $o, true) && isset($this->items[$key])) { return false; }
        $this->items[$key] = $value; return true;
    }
    public function setex($key, $ttl, $value) { $this->did('setex'); $this->items[$key] = $value; return true; }
    public function del($key) { $this->did('del'); $had = isset($this->items[$key]); unset($this->items[$key]); return (int) $had; }
}
require dirname(__DIR__) . '/assets/dropins/object-cache.php';
class Request extends WP_Object_Cache {
    public $trips, $got;
    public function __construct($redis, $mode = 'guest', $context = []) {
        $this->redis = $redis; $this->namespace = 't:'; $this->generation = 1; $this->connected = true; $this->blog_prefix = '1:';
        $this->runtime_only_mode = $mode !== 'guest';
        $this->bypass = $mode !== 'guest';
        $this->member_read_mode = $mode === 'member';
        $this->request_context = $context;
    }
    public function at($key, $group) { return $this->k($key, $group); }
    protected function store_extension() { return true; }
}
$checks = 0;
function ok($ok, $message) { global $checks; ++$checks; if (!$ok) { throw new RuntimeException($message); } }
/** What core's get_option() does for a name that is not in the database. */
function miss($r, $name) {
    $list = $r->get('notoptions', 'options');
    if (!is_array($list)) { $list = []; $r->set('notoptions', $list, 'options'); }
    if (isset($list[$name])) { return 'cached'; }
    $list[$name] = true;
    $r->set('notoptions', $list, 'options');
    return 'queried';
}
/** What core's add_option() does once the row is in. */
function added($r, $name) {
    $list = $r->get('notoptions', 'options');
    if (is_array($list) && isset($list[$name])) { unset($list[$name]); $r->set('notoptions', $list, 'options'); }
    $r->forget_notoptions(); // the added_option action
}
function known($redis, $mode = 'guest') { $l = (new Request($redis, $mode))->get('notoptions', 'options'); return is_array($l) ? array_keys($l) : []; }

// --- notoptions
$redis = new Redis();
$a = new Request($redis);
ok(miss($a, 'x') === 'queried' && miss($a, 'y') === 'queried' && miss($a, 'x') === 'cached', 'A request remembers its own misses');
ok(!in_array('setex', $redis->calls, true), 'Nothing is written until shutdown');
$a->save_notoptions();
ok(known($redis) === ['x', 'y'] && known($redis, 'member') === ['x', 'y'], 'Guests and members read the shared list');
ok(known($redis, 'admin') === [], 'Strict runtime-only requests do not');
$b = new Request($redis); miss($b, 'x'); $redis->calls = []; $b->save_notoptions();
ok($redis->calls === [], 'Nothing new, nothing written');

foreach (['guest', 'member', 'admin'] as $mode) {
    $late = new Request($redis); miss($late, 'late');        // reads the list, meets an unknown option
    added(new Request($redis, $mode), 'x');                    // another process creates one
    ok(known($redis) === [], "An option added by a $mode request hides the list");
    $late->save_notoptions();                                  // the first saves its old copy last
    ok(known($redis) === [], "A list read before the add is never believed ($mode)");
    $n = new Request($redis); miss($n, 'x'); miss($n, 'y'); $n->save_notoptions();
    ok(known($redis) === ['x', 'y'], 'A later request starts it again');
}
$own = new Request($redis); miss($own, 'z'); added($own, 'x'); miss($own, 'w'); $own->save_notoptions();
ok(known($redis) === [] && miss($own, 'w') === 'cached', 'The adding request keeps its list to itself');

$redis = new Redis();
$early = new Request($redis); miss($early, 'x');               // no token yet
added(new Request($redis), 'x');
$early->save_notoptions();
ok(known($redis) === [], 'A first list that raced with an add is not saved');

$n = new Request($redis); miss($n, 'x'); $n->save_notoptions();
$n2 = new Request($redis); $n2->get('notoptions', 'options'); $n2->delete('notoptions', 'options');
ok(known($redis) === [], 'Deleting the list drops it for everyone');
$n = new Request($redis); miss($n, 'x'); $n->save_notoptions();
$m = new Request($redis, 'member'); miss($m, 'member-only'); $m->save_notoptions();
ok(known($redis) === ['x'], 'A member request neither writes nor drops the list');
$n = new Request($redis); miss($n, 'q'); $n->flush_runtime(); miss($n, 'r'); $n->save_notoptions();
ok(known($redis) === ['x', 'r'], 'A runtime flush reads the shared list again');
$s = new Request($redis); $s->switch_to_blog(2);
ok($s->get('notoptions', 'options') === false, 'Each site has its own list');
$redis->clustered = true;
ok(known($redis) === ['x', 'r'], 'Read without MGET on a clustered endpoint');

// --- add()
$redis = new Redis(); $r = new Request($redis);
ok($r->add(5, 'v', 'post_meta') === true && $r->add(5, 'w', 'post_meta') === false && count($redis->calls) === 1, 'A held key is answered without a round trip');
$r->add('lock', 1, 'options', 5); unset($redis->items[$r->at('lock', 'options')]);
ok($r->add('lock', 2, 'options', 5) === true, 'An add with an expiry still asks the store');

// --- attachments
foreach ([['attachment', 'inherit', true], ['revision', 'inherit', false], ['post', 'draft', false], ['post', 'publish', true]] as $i => [$type, $status, $hit]) {
    (new Request($redis))->set($i, (object) ['ID' => $i, 'post_type' => $type, 'post_status' => $status], 'posts');
    ok(is_object((new Request($redis))->get($i, 'posts')) === $hit, "$type/$status to a guest");
}

// --- reading ahead
http_response_code(200);
$web = ['method' => 'GET'];
$page = function ($redis, $uri, array $keys, $mode = 'guest', $context = null) use ($web) {
    $_SERVER['REQUEST_URI'] = $uri; parse_str((string) parse_url($uri, PHP_URL_QUERY), $_GET);
    $r = new Request($redis, $mode, $context ?? $web); $redis->calls = [];
    $got = [];
    foreach ($keys as $k) { $got[$k] = $r->get($k, 'post_meta'); }
    $r->trips = count($redis->calls); $r->got = $got;
    $r->save_preload_names();
    return $r;
};
$redis = new Redis(); $fill = new Request($redis); $want = [];
foreach (range(1, 60) as $i) { $fill->set($i, $want[$i] = ["m$i"], 'post_meta'); }
$keys = range(1, 60);
ok($page($redis, '/', $keys)->trips === 61, 'First view: one read each, plus the list');
$r = $page($redis, '/', $keys);
ok($r->trips === 2 && $r->got === $want, 'Second view: the list and one batch, same values');
$page($redis, '/', $keys);
$redis->calls = []; $page($redis, '/', $keys);
ok($redis->calls === ['get', 'mget'], 'A settled list is not written again');
ok($page($redis, '/?utm=1', $keys)->trips === 2, 'A query string uses the list');
ok(!in_array('setex', $redis->calls, true), 'but does not teach it');
ok($page($redis, '/', $keys, 'member')->trips === 2 && !in_array('setex', $redis->calls, true), 'Members use it, never write it');
ok($page($redis, '/', $keys, 'guest', ['method' => 'POST'])->trips === 60, 'A POST does not read ahead');
ok($page($redis, '/', $keys, 'guest', ['method' => 'GET', 'is_cron' => true])->trips === 60, 'Nor does cron');
$redis->clustered = true; $r = $page($redis, '/', $keys);
ok($r->got === $want && $redis->calls === ['get', 'mget', 'pipeline'], 'Clustered endpoint: a pipeline instead');
$redis->no_pipeline = true; $r = $page($redis, '/', $keys);
ok($r->got === $want, 'Neither: plain reads'); $redis->clustered = $redis->no_pipeline = false;

$_SERVER['REQUEST_URI'] = '/'; $_GET = [];
$r = new Request($redis, 'guest', $web); $r->get(1, 'post_meta');
$r->set(2, 'new', 'post_meta'); ok($r->get(2, 'post_meta') === 'new', 'Own write wins over the copy read ahead');
$r->delete(3, 'post_meta'); ok($r->get(3, 'post_meta') === false, 'Own delete wins too');
(new Request($redis))->set(4, 'other', 'post_meta');
ok($r->get(4, 'post_meta', true) === 'other', 'A forced read asks the store');
(new Request($redis))->set(5, 'other', 'post_meta'); $r->flush_runtime();
ok($r->get(5, 'post_meta') === 'other', 'A runtime flush drops what was read ahead');

$redis = new Redis(); $fill = new Request($redis);
foreach (range(1, 100) as $i) { $fill->set($i, $i, 'post_meta'); }
foreach (range(51, 56) as $own) { $last = $page($redis, "/event/e$own/", array_merge(range(1, 20), [$own])); }
ok($last->trips === 3, 'Pages of a section share the common entries; only the page\'s own is read alone');
$list = null; foreach ($redis->items as $k => $v) { if (strpos($k, 't:preload:') === 0) { $list = $v['d']['post_meta']; } }
ok(isset($list[1]) && !isset($list[51]) && !isset($list[54]), 'Entries of one page drop out');
http_response_code(404); $redis->items = []; $fill->set(1, 1, 'post_meta');
$page($redis, '/gone/', [1]); $page($redis, '/gone/', [1]);
ok(!preg_grep('/preload/', array_keys($redis->items)), 'A 404 teaches nothing');
echo "Round trip checks passed ($checks)\n";
