<?php
/**
 * Redis Cluster adapter: seed parsing, settings, and every call the plugin and drop-ins make,
 * against a stand-in cluster client with three primaries.
 *
 * @package AceMedia\RedisCache
 */

use PHPUnit\Framework\TestCase;
use AceMedia\RedisCache\ClusterAdapter;

require_once dirname(__DIR__) . '/fixtures/fake-redis-cluster.php';

class ClusterAdapterTest extends TestCase {

    /** @var FakeRedisCluster */
    private $fake;

    /** @var ClusterAdapter */
    private $redis;

    protected function setUp(): void {
        $this->fake = new FakeRedisCluster();
        $this->redis = new ClusterAdapter($this->fake);
    }

    public function testSeedsAreParsedAndCleaned() {
        $this->assertSame(['10.0.0.1:7000', '10.0.0.2:6379'], ClusterAdapter::parse("10.0.0.1:7000\n10.0.0.2"));
        $this->assertSame(['node-a:7000', 'node-b:7001'], ClusterAdapter::parse('Node-A:7000, node-b:7001 ; node-a:7000'));
        $this->assertSame(['[::1]:7000'], ClusterAdapter::parse('[::1]:7000'));
        $this->assertSame([], ClusterAdapter::parse("bad!host\nh:0\nh:70000\ntls://h:1"));
        $this->assertSame([], ClusterAdapter::parse(null));
        $this->assertCount(16, ClusterAdapter::parse(implode(',', array_map(function ($n) { return 'h' . $n; }, range(1, 30)))));
        $this->assertSame(['cluster_nodes' => "a:1\nb:6379"], ClusterAdapter::sanitize(['cluster_nodes' => 'a:1, b']));
        $this->assertSame(['cluster_nodes' => 'kept:1'], ClusterAdapter::sanitize([], ['cluster_nodes' => 'kept:1']));
        $this->assertSame(['x:7000'], ClusterAdapter::seeds(['cluster_nodes' => 'x:7000']));
        $this->assertSame(['ACEREDIS_CLUSTER_NODES'], array_values(ClusterAdapter::CONSTANTS));
    }

    public function testOpenWithoutTheExtensionGivesNull() {
        if (class_exists('RedisCluster')) {
            $this->markTestSkipped('phpredis is loaded here; the rig covers open().');
        }
        $this->assertNull(ClusterAdapter::open(['127.0.0.1:7000']));
    }

    public function testFileLoadsWithNoExtension() {
        $code = 'define("ABSPATH", "/tmp/"); require ' . var_export(dirname(__DIR__, 2) . '/includes/class-cluster-adapter.php', true)
            . '; echo json_encode([class_exists("RedisCluster"), AceMedia\RedisCache\ClusterAdapter::open(["a:1"])]);';
        $this->assertSame('[false,null]', trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($code) . ' 2>&1')));
    }

    public function testRawCommandPutsTheKeyFirst() {
        $keys = $this->fake->key_per_node();
        $this->assertCount(3, $keys, 'one key per node');
        foreach ($keys as $key) {
            $this->assertTrue($this->redis->rawCommand('SET', $key, 'v-' . $key));
            $this->assertSame('v-' . $key, $this->redis->rawCommand('get', $key));
        }
        $this->assertFalse($this->redis->rawCommand('GET', 'missing'), 'nil is false, as on the ordinary client');
        foreach ($this->fake->data as $node => $data) {
            $this->assertCount(1, $data, $node . ' holds one key');
        }
        $this->assertSame(64, $this->redis->rawCommand('MEMORY', 'USAGE', $keys[0]));
        $this->assertSame([$keys[0], 'MEMORY'], array_slice(end($this->fake->calls), 1));
        $this->assertSame(1, $this->redis->rawCommand('EVAL', 'return 1', '1', $keys[1], 'arg'));
        $this->assertSame($keys[1], $this->fake->calls[count($this->fake->calls) - 1][1]);
        $this->assertSame(['v-' . $keys[0], false, 'v-' . $keys[2]], $this->redis->rawCommand('MGET', $keys[0], 'missing', $keys[2]));
        $this->assertSame(2, $this->redis->rawCommand('DEL', $keys[0], $keys[1], 'missing'));
        $this->assertSame(1, $this->redis->rawCommand('EXISTS', $keys[2]));
        $this->assertSame("id=1 addr=127.0.0.1:7000\nid=1 addr=127.0.0.1:7001\nid=1 addr=127.0.0.1:7002\n", $this->redis->rawCommand('CLIENT', 'LIST'));
        $this->assertSame(['peak.allocated' => 1], $this->redis->rawCommand('MEMORY', 'STATS'));
        $this->assertSame('PONG', $this->redis->rawCommand('PING'));
    }

    public function testRawCommandWithNoKeyIsRefusedNotSilent() {
        foreach ([['EVAL', 'return 1', '0'], ['SCAN', '0'], ['SENTINEL', 'masters'], ['TIME'], ['MEMORY', 'USAGE']] as $args) {
            try {
                $this->redis->rawCommand(...$args);
                $this->fail('raw ' . $args[0] . ' should throw');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Redis Cluster', $e->getMessage());
            }
        }
    }

    public function testTypedCommandsAndMultiKeyCalls() {
        list($a, $b, $c) = $this->fake->key_per_node();
        $this->assertTrue($this->redis->set($a, '1'));
        $this->assertTrue($this->redis->setex($b, 60, 'xyz'));
        $this->assertSame('1', $this->redis->get($a));
        $this->assertSame(3, $this->redis->strlen($b));
        $this->assertSame(5, $this->redis->incrBy($c, 5));
        $this->assertSame(6, $this->redis->incr($c));
        $this->assertSame(4, $this->redis->decrBy($c, 2));
        $this->assertSame(100, $this->redis->ttl($a));
        $this->assertTrue($this->redis->expire($a, 10));
        $this->assertSame(2, $this->redis->sAdd('set1', 'x', 'y'));
        $this->assertSame(['x', 'y'], $this->redis->sMembers('set1'));
        $this->assertSame(3, $this->redis->hIncrBy('h1', 'f', 3));
        $this->assertSame(['f' => 3], $this->redis->hGetAll('h1'));
        $this->assertSame(['1', 'xyz', false], $this->redis->mget([$a, $b, 'nope']));
        $this->assertSame(2, $this->redis->exists($a, $b));
        $this->assertSame(2, $this->redis->unlink([$a, $b, 'nope']));
        $this->assertSame(1, $this->redis->del($c));
        $this->assertSame(0, $this->redis->exists($a));
    }

    public function testPipelineRunsOneCommandPerKeyInOrder() {
        list($a, $b, $c) = $this->fake->key_per_node();
        $this->redis->set($a, 'A');
        $this->redis->set($c, 'C');
        $this->assertTrue(method_exists($this->redis, 'pipeline') && method_exists($this->redis, 'discard') && method_exists($this->redis, 'isConnected'));
        $pipe = $this->redis->pipeline();
        $this->assertSame($pipe, $pipe->get($a));
        $pipe->get($b);
        $pipe->get($c);
        $pipe->setex($b, 30, 'B');
        $pipe->ttl($b);
        $pipe->unlink($a);
        $pipe->sAdd('idx', 'm');
        $pipe->hIncrBy('stats', 'hits', 1);
        $pipe->expire('stats', 60);
        $this->assertSame(['A', false, 'C', true, 100, 1, 1, 1, true], $pipe->exec());
        $this->assertFalse($this->redis->exec(), 'nothing queued after exec');

        $multi = $this->redis->multi(defined('Redis::PIPELINE') ? \Redis::PIPELINE : 2);
        $multi->get($c);
        $multi->rawCommand('GET', $b);
        $this->assertSame(['C', 'B'], $multi->exec());

        $this->redis->pipeline()->set('dropped', 1);
        $this->assertTrue($this->redis->discard());
        $this->assertFalse($this->redis->exec());
        $this->assertSame(false, $this->redis->get('dropped'));
    }

    public function testPipelineKeepsGoingWhenOneNodeIsDown() {
        list($a, $b, $c) = $this->fake->key_per_node();
        $this->redis->set($a, 'A');
        $this->redis->set($c, 'C');
        $this->fake->down['127.0.0.1:7001'] = true;
        $pipe = $this->redis->pipeline();
        foreach ([$a, $b, $c] as $k) { $pipe->get($k); }
        $this->assertSame(['A', false, 'C'], $pipe->exec());
        $this->assertStringContainsString('correct node', $this->redis->getLastError());
    }

    public function testScanWalksEveryPrimary() {
        $all = [];
        for ($i = 0; $i < 20; $i++) {
            $this->redis->set('ns:' . $i, 'x');
            $all[] = 'ns:' . $i;
        }
        $this->redis->set('other', 'x');
        foreach (array_keys($this->fake->data) as $node) {
            $this->assertNotEmpty($this->fake->data[$node], $node . ' has keys');
        }
        $seen = [];
        $it = null;
        $rounds = 0;
        while (($keys = $this->redis->scan($it, 'ns:*', 1000)) !== false) {
            $seen = array_merge($seen, $keys);
            if (++$rounds > 100) { break; }
        }
        sort($seen);
        sort($all);
        $this->assertSame($all, $seen);
        $this->assertSame(0, $it);

        $it = null;
        $count = 0;
        do {
            $count += count((array) $this->redis->scan($it, '*', 10));
        } while ($it > 0);
        $this->assertSame(21, $count, 'the do/while form sees every key too');

        $this->fake->down['127.0.0.1:7002'] = true;
        $this->expectException(\RuntimeException::class);
        $it = null;
        while (($keys = $this->redis->scan($it, '*', 10)) !== false) {}
    }

    public function testWholeClusterCommands() {
        list($a, $b, $c) = $this->fake->key_per_node();
        foreach ([$a, $b, $c, $a . 'x'] as $k) { $this->redis->set($k, 'v'); }
        $this->assertSame(4, $this->redis->dbSize());
        $info = $this->redis->info();
        $this->assertSame(3072, $info['used_memory']);
        $this->assertSame('3.00K', $info['used_memory_human']);
        $this->assertSame(15, $info['keyspace_hits']);
        $this->assertSame(3, $info['connected_clients']);
        $this->assertSame('7.0.15', $info['redis_version']);
        $this->assertSame(10, $info['uptime_in_seconds']);
        $this->assertSame('keys=4,expires=4,avg_ttl=100', $info['db0']);
        $this->assertSame(3, $info['cluster_nodes']);
        $this->assertSame(0, $info['cluster_nodes_down']);
        $this->assertStringContainsString("db0:keys=4", $this->redis->rawCommand('INFO', 'keyspace'));
        $this->assertSame(['maxmemory-policy' => 'allkeys-lru'], $this->redis->config('GET', 'maxmemory-policy'));
        $this->assertTrue($this->redis->config('SET', 'maxmemory-policy', 'allkeys-lru'));
        $this->assertTrue($this->redis->client('SETNAME', 'ace-redis-cache'));
        $this->assertCount(3, $this->redis->client('LIST'), 'one parsed row per node');
        $this->assertTrue($this->redis->ping());
        $this->assertTrue($this->redis->select(0));
        $this->assertFalse($this->redis->select(2));
        $this->assertStringContainsString('database 0', $this->redis->getLastError());
        $this->assertTrue($this->redis->flushDb());
        $this->assertSame(0, $this->redis->dbSize());
    }

    public function testOneNodeDown() {
        list($a, , $c) = $this->fake->key_per_node();
        $this->redis->set($a, 'A');
        $this->fake->down['127.0.0.1:7001'] = true;
        $this->assertFalse($this->redis->ping());
        $this->assertStringContainsString('127.0.0.1:7001', $this->redis->getLastError());
        $this->assertSame(['127.0.0.1:7000' => true, '127.0.0.1:7001' => false, '127.0.0.1:7002' => true], $this->redis->node_status());
        $this->assertSame('A', $this->redis->get($a), 'keys on live nodes still answer');
        $info = $this->redis->info();
        $this->assertSame(1, $info['cluster_nodes_down']);
        $this->assertSame(2048, $info['used_memory']);
        $this->assertFalse($this->redis->flushDb(), 'a flush that missed a node is not a success');
        $this->assertTrue($this->redis->config('GET', 'x') !== false);
        $this->assertFalse($this->redis->config('SET', 'x', 'y'));
        $this->expectException(\RuntimeException::class);
        $this->redis->dbSize();
    }

    public function testOptionsConnectionAndClose() {
        $this->assertTrue($this->redis->setOption(1, 2));
        $this->assertSame(2, $this->redis->getOption(1));
        $this->assertTrue($this->redis->auth('secret'));
        $this->assertFalse($this->redis->connect('h', 1));
        $this->assertTrue($this->redis->isConnected());
        $this->assertSame($this->fake, $this->redis->cluster());
        $this->assertTrue($this->redis->close());
        $this->assertFalse($this->redis->isConnected());
    }

    public function testDropinCopiesMatchThePlugin() {
        $root = dirname(__DIR__, 2);
        $extract = function ($file) use ($root) {
            $src = (string) file_get_contents($root . '/' . $file);
            $this->assertSame(1, preg_match_all('#// aceredis-cluster:start\n(.*?)// aceredis-cluster:end#s', $src, $m), $file . ' has one cluster block');
            return $m[1][0];
        };
        $plugin = $extract('includes/class-cluster-adapter.php');
        $this->assertStringContainsString('public function rawCommand(', $plugin);
        $this->assertSame($plugin, $extract('assets/dropins/object-cache.php'), 'object-cache.php differs from the plugin: change all three together');
        $this->assertSame($plugin, $extract('assets/dropins/advanced-cache.php'), 'advanced-cache.php differs from the plugin: change all three together');
    }

    public function testDropinCopyWorksWithoutThePlugin() {
        $root = dirname(__DIR__, 2);
        foreach (['object-cache.php', 'advanced-cache.php'] as $dropin) {
            $source = (string) file_get_contents($root . '/assets/dropins/' . $dropin);
            $this->assertSame(1, preg_match("#if \\(!class_exists\\('AceRedisClusterAdapter', false\\)\\) \\{.*?// aceredis-cluster:end\n    \\}\n\\}\n#s", $source, $m), $dropin);
            $code = 'require ' . var_export($root . '/tests/fixtures/fake-redis-cluster.php', true) . '; ' . $m[0]
                . ' $f = new FakeRedisCluster(); $r = new AceRedisClusterAdapter($f); $r->rawCommand("SET", "a", "1"); $p = $r->pipeline(); $p->get("a"); $p->get("b");'
                . ' $it = null; $n = 0; while (($k = $r->scan($it, "*", 10)) !== false) { $n += count($k); }'
                . ' echo json_encode([AceRedisClusterAdapter::parse("x:1,y"), $p->exec(), $n, $r->select(1), AceRedisClusterAdapter::open([])]);';
            $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($code) . ' 2>&1');
            $this->assertSame('[["x:1","y:6379"],["1",false],1,false,null]', $out, $dropin);
        }
    }

    public function testScanPositionSurvivesANewAdapter() {
        for ($i = 0; $i < 12; $i++) {
            $this->redis->set('pos:' . $i, 'x');
        }
        $seen = [];
        $it = null;
        $rounds = 0;
        do {
            // A fresh adapter each step, as a background job resumes in a new request.
            $adapter = new ClusterAdapter($this->fake);
            $seen = array_merge($seen, (array) $adapter->scan($it, 'pos:*', 2));
            $this->assertTrue($it === 0 || (is_int($it) && $it > 0));
        } while ($it > 0 && ++$rounds < 100);
        sort($seen);
        $this->assertCount(12, array_unique($seen));
    }

    public function testExceptionsAreRedisExceptionsWhenTheExtensionIsLoaded() {
        if (!class_exists('RedisException', false)) {
            $this->markTestSkipped('No phpredis here.');
        }
        $this->fake->down['127.0.0.1:7000'] = true;
        list($a) = $this->fake->key_per_node();
        try {
            $this->redis->get($a);
            $this->fail('a stopped node should throw');
        } catch (\RedisException $e) {
            $this->assertStringContainsString('Redis Cluster', $e->getMessage());
        }
    }

    public function testSettingsAndHints() {
        $this->assertArrayHasKey('cluster_nodes', \AceMedia\RedisCache\SettingsExtras::defaults());
        $this->assertSame("a:7000\nb:7001", \AceMedia\RedisCache\SettingsExtras::sanitize(['cluster_nodes' => 'a:7000, b:7001'])['cluster_nodes']);
        $this->assertSame(["define('ACEREDIS_CLUSTER_NODES', 'a:7000,b:7001');"], ClusterAdapter::dropin_constants_hint(['cluster_nodes' => "a:7000\nb:7001"]));
        $this->assertSame([], ClusterAdapter::dropin_constants_hint([]));
        $this->assertSame('3 primaries, 1 not answering: h:2', ClusterAdapter::describe(['seeds' => [], 'primaries' => ['h:1' => true, 'h:2' => false, 'h:3' => true], 'down' => ['h:2'], 'keys' => null, 'error' => '']));
        $this->assertSame('3 primaries, all answering, keys unknown', ClusterAdapter::describe(['seeds' => [], 'primaries' => ['h:1' => true, 'h:2' => true, 'h:3' => true], 'down' => [], 'keys' => null, 'error' => '']));
    }

    public function testChangingTheClusterNodesIsTestedBeforeItIsSaved() {
        if (!class_exists('Redis', false)) {
            $this->markTestSkipped('Needs the Redis extension to reach the connection attempt.');
        }
        $old = ['enabled' => 1, 'host' => '127.0.0.1', 'port' => 6379];
        // Port 1 on loopback: nothing listens there, and no real server is contacted.
        $blocked = \AceMedia\RedisCache\RedisConnection::save_blocked_by($old, $old + ['cluster_nodes' => '127.0.0.1:1']);
        $this->assertIsArray($blocked);
        $this->assertSame('cluster', $blocked['reason']);
        $this->assertStringContainsString('127.0.0.1:1', $blocked['message']);
        $db = \AceMedia\RedisCache\RedisConnection::save_blocked_by($old, $old + ['cluster_nodes' => '127.0.0.1:2', 'database' => 3]);
        $this->assertSame('cluster', $db['reason']);
        $this->assertStringContainsString('database 0', $db['message']);
    }
}
