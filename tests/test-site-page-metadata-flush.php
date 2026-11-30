<?php
/** Run with a disposable Redis on port 16379 in an isolated network namespace. */
require __DIR__ . '/bootstrap-isolated.php';
use AceMedia\RedisCache\CacheManager;

function add_action() {}
function do_action() {}
function is_multisite() { return false; }

$redis = new Redis();
$redis->connect('127.0.0.1', 16379, 1);
$connection = new class($redis) {
    private $redis;
    public function __construct($redis) { $this->redis = $redis; }
    public function get_connection() { return $this->redis; }
    public function retry_operation($callback) { return $callback($this->redis); }
};
$host = 'arc-' . bin2hex(random_bytes(8)) . '.test';
$GLOBALS['arc_test_home'] = 'https://' . $host;
$own = 'page_cache_meta:page_cache:/news/:https:desktop:' . $host . ':v2:p3';
$other = str_replace(':' . $host . ':', ':other.' . $host . ':', $own);
try {
    foreach ([$own, $other] as $key) { $redis->setex($key, 300, '{"stored_at":1}'); }
    $manager = new CacheManager($connection, []);
    if (!$manager->flush_site_pages_after_outage() || $redis->exists($own) || !$redis->exists($other)) {
        throw new RuntimeException('Site metadata flush failed to respect the site boundary');
    }
    echo "PASS: site page flush clears its metadata and preserves another site's timestamps\n";
} finally {
    foreach ([$own, $other] as $key) { $redis->del($key); }
}
