<?php
/**
 * Run with php -n for deterministic transport checks, or pass a disposable Redis
 * Unix socket to a PHP with phpredis for the warm-object benchmark.
 */
if (PHP_SAPI !== 'cli') { exit; }
define('ABSPATH', __DIR__ . '/');
$wp_version = '6.7';
function apply_filters($name, $value) { return $value; }
function is_multisite() { return true; }
if (!class_exists('Redis', false)) {
    class Redis {
        public $items = [];
        public $batches = [];
        public $fail = false;
        public function get($key) { return $this->items[$key] ?? false; }
        public function mGet($keys) {
            $this->batches[] = $keys;
            return $this->fail ? false : array_map([$this, 'get'], $keys);
        }
        public function setex($key, $ttl, $value) { $this->items[$key] = $value; return true; }
    }
}
require dirname(__DIR__) . '/assets/dropins/object-cache.php';
class BulkReadFixture extends WP_Object_Cache {
    public function __construct($redis, $namespace) {
        $this->redis = $redis;
        $this->namespace = $namespace;
        $this->generation = 12;
        $this->connected = true;
        $this->blog_prefix = '1:';
    }
    public function populate($key, $group, $value) {
        $this->redis->setex($this->k($key, $group), 120, $this->encode_for_store($value));
    }
    public function raw($key, $group, $value) {
        $this->redis->setex($this->k($key, $group), 120, $value);
    }
    public function local($key, $group, $value) { $this->runtime_set($group, $key, $value); }
    public function runtime_only() { $this->runtime_only_mode = true; }
    public function bypass() { $this->bypass = true; }
    public function clear_request() { $this->runtime = []; }
}
function check_bulk($ok, $message) {
    if (!$ok) { throw new RuntimeException($message); }
}
$redis = new Redis();
$real = extension_loaded('redis');
if ($real) {
    if (empty($argv[1]) || filetype($argv[1]) !== 'socket') {
        throw new RuntimeException('Pass a disposable Redis Unix socket or run php -n for synthetic checks.');
    }
    $redis->connect($argv[1]);
    $redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP);
}
$namespace = 'arc-bulk-test:' . bin2hex(random_bytes(8)) . ':';
$cache = new BulkReadFixture($redis, $namespace);
$GLOBALS['wp_object_cache'] = $cache;
$group = 'post_meta';
foreach (['wire' => 'shared', 'off' => false, 'nil' => null, 'empty' => [], 'private' => (object)['post_status' => 'draft']] as $key => $value) {
    $cache->populate($key, $group, $value);
}
$cache->local('wire', $group, 'in request');
$cache->raw('foreign', $group, 'obsolete');
$keys = ['wire', 'off', 'nil', 'empty', 'absent', 'private', 'foreign', 'off'];
$expected = ['wire' => 'in request', 'off' => false, 'nil' => null, 'empty' => [], 'absent' => false, 'private' => false, 'foreign' => false];
check_bulk(wp_cache_get_multiple($keys, $group) === $expected, 'Mixed runtime hits, falsey values, rejected values, misses and order');
if (!$real) {
    check_bulk(count($redis->batches) === 1 && count($redis->batches[0]) === 6, 'Only outstanding distinct keys cross the wire');
}
check_bulk(wp_cache_get_multiple(['wire', 'nil'], $group, true) === ['wire' => 'shared', 'nil' => null], 'Forced reads');
check_bulk($cache->get('off', $group, false, $found) === false && $found, 'Stored false is a hit');
$cache->switch_to_blog(2);
check_bulk(wp_cache_get_multiple(['off', 'wire'], $group) === ['off' => false, 'wire' => false], 'Site isolation');
$cache->switch_to_blog(1);
$cache->local('notoptions', 'options', ['missing' => true]);
$cache->populate('missing', 'options', 'stale');
$cache->populate('aceredis_cache_settings', 'options', 'protected');
check_bulk(wp_cache_get_multiple(['missing','aceredis_cache_settings'], 'options', true) === ['missing' => false,'aceredis_cache_settings' => false], 'Old core notoptions shim and plugin settings exclusion');
$cache->populate('post', 'posts', (object)['ID' => 12, 'post_type' => 'post', 'post_status' => 'publish']);
check_bulk(wp_cache_get_multiple(['post', 'absent'], 'posts') === ['post' => false, 'absent' => false], 'Post object exclusion');
$cache->bypass();
check_bulk(wp_cache_get_multiple(['wire','empty'], $group, true) === ['wire' => false,'empty' => false], 'Bypass');
$cache->runtime_only();
$cache->local('wire', $group, 'local only');
check_bulk(wp_cache_get_multiple(['wire', 'absent'], $group, true) === ['wire' => 'local only', 'absent' => false], 'Runtime-only force semantics');
$cache = new BulkReadFixture($redis, $namespace);
if (!$real) {
    $redis->fail = true;
    check_bulk($cache->get_multiple(['wire', 'nil'], $group) === ['wire' => 'shared', 'nil' => null], 'Rejected MGET falls back to GET');
    $redis->fail = false;
    $redis->batches = [];
    $cache->get_multiple(range(1, 133), $group);
    check_bulk(array_map('count', $redis->batches) === [64, 64, 5], 'Bounded replies');
    require __DIR__ . '/fixtures/fake-redis-cluster.php';
    require __DIR__ . '/fixtures/fake-apcu.php';
    $cluster_client = new FakeRedisCluster();
    $cluster = new AceRedisClusterAdapter($cluster_client);
    $apcu_store = new AceRedisApcuStore($namespace, sys_get_temp_dir(), ['relay' => false]);
    $apcu_store->setOption(AceRedisApcuStore::OPT_SERIALIZER, 1);
    foreach ([$cluster, $apcu_store] as $store) {
        $cache = new BulkReadFixture($store, $namespace);
        $cache->populate('wire', $group, ['shared']);
        $cache->populate('nil', $group, null);
        $cache->local('wire', $group, 'runtime');
        $wanted = ['wire' => ['shared'], 'missing' => false, 'nil' => null];
        check_bulk($cache->get_multiple(array_keys($wanted), $group, true) === $wanted, get_class($store) . ' scalar fallback');
    }
    check_bulk(count(array_filter($cluster_client->calls, static function ($call) { return $call[0] === 'get'; })) === 3, 'Cluster routes each key individually');
    echo "Bulk object cache transport and policy checks passed\n";
    exit;
}

$keys = range(1, 50);
foreach ($keys as $key) {
    $cache->populate($key, $group, ['fixture' => str_repeat('x', 512), 'id' => $key]);
}
$times = ['single' => [], 'bulk' => []];
foreach (range(1, 101) as $run) {
    foreach (($run % 2 ? ['single', 'bulk'] : ['bulk', 'single']) as $mode) {
        $cache->clear_request();
        $started = hrtime(true);
        if ($mode === 'bulk') {
            $values = $cache->get_multiple($keys, $group);
        } else {
            $values = [];
            foreach ($keys as $key) { $values[$key] = $cache->get($key, $group); }
        }
        $times[$mode][] = (hrtime(true) - $started) / 1e6;
        foreach ($keys as $key) { check_bulk($values[$key]['id'] === $key, 'Warm Redis benchmark parity'); }
    }
}
foreach ($times as $mode => $samples) {
    sort($samples);
    printf("%s, 50 objects, 101 runs: median %.3f ms, p95 %.3f ms\n", $mode, $samples[50], $samples[95]);
}
