<?php
/**
 * A stand-in for \RedisCluster with three primaries, for the ClusterAdapter tests. It keeps
 * the real client's habits that matter: rawCommand() takes the routing key (or a node) first
 * and answers false, silently, when given a verb there; scan/info/dbSize/flushDb/config/client
 * need a node; a stopped node throws.
 *
 * @package AceMedia\RedisCache
 */

class FakeRedisCluster {

    /** @var array host:port => [key => value]. */
    public $data = [];

    /** @var array host:port => true for a stopped node. */
    public $down = [];

    /** @var array Every call, as [method, first argument]. */
    public $calls = [];

    public $options = [];

    public function __construct() {
        foreach ([7000, 7001, 7002] as $port) {
            $this->data['127.0.0.1:' . $port] = [];
        }
    }

    public function _masters() {
        return array_map(function ($at) { return explode(':', $at); }, array_keys($this->data));
    }

    /** The node a key lives on: a fixed spread so tests can find keys on every node. */
    public function node_for($key) {
        $nodes = array_keys($this->data);
        return $nodes[crc32((string) $key) % count($nodes)];
    }

    private function at($node_or_key, $is_node = false) {
        $at = is_array($node_or_key) ? $node_or_key[0] . ':' . $node_or_key[1] : $this->node_for($node_or_key);
        if (isset($this->down[$at])) {
            throw new \RuntimeException('Timed out attempting to find data in the correct node!');
        }
        return $at;
    }

    private function &slot($key) {
        $at = $this->at($key);
        return $this->data[$at];
    }

    public function get($key) { $this->calls[] = ['get', $key]; $d = &$this->slot($key); return array_key_exists($key, $d) ? $d[$key] : false; }
    public function set($key, $value, $o = null) { $this->calls[] = ['set', $key]; $d = &$this->slot($key); $d[$key] = $value; return true; }
    public function setex($key, $ttl, $value) { return $this->set($key, $value); }
    public function expire($key, $ttl) { $d = &$this->slot($key); return array_key_exists($key, $d); }
    public function ttl($key) { $d = &$this->slot($key); return array_key_exists($key, $d) ? 100 : -2; }
    public function incr($key) { return $this->incrBy($key, 1); }
    public function incrBy($key, $by) { $d = &$this->slot($key); $d[$key] = (int) ($d[$key] ?? 0) + $by; return $d[$key]; }
    public function decrBy($key, $by) { return $this->incrBy($key, -$by); }
    public function strlen($key) { $d = &$this->slot($key); return strlen((string) ($d[$key] ?? '')); }
    public function sAdd($key, ...$m) { $d = &$this->slot($key); $before = count($d[$key] ?? []); $d[$key] = array_values(array_unique(array_merge($d[$key] ?? [], $m))); return count($d[$key]) - $before; }
    public function sMembers($key) { $d = &$this->slot($key); return $d[$key] ?? []; }
    public function hGetAll($key) { $d = &$this->slot($key); return $d[$key] ?? []; }
    public function hIncrBy($key, $f, $by) { $d = &$this->slot($key); $d[$key][$f] = (int) ($d[$key][$f] ?? 0) + $by; return $d[$key][$f]; }
    public function del($key) { $this->calls[] = ['del', $key]; $d = &$this->slot($key); $had = array_key_exists($key, $d); unset($d[$key]); return $had ? 1 : 0; }
    public function unlink($key) { return $this->del($key); }
    public function exists($key) { $d = &$this->slot($key); return array_key_exists($key, $d) ? 1 : 0; }

    public function rawCommand($key_or_node, $verb, ...$args) {
        $this->calls[] = ['rawCommand', $key_or_node, $verb];
        if (!is_array($key_or_node) && in_array(strtoupper((string) $key_or_node), ['GET', 'SET', 'DEL', 'EVAL'], true)) {
            return false; // The real client's silent false for the plain order.
        }
        $at = $this->at($key_or_node);
        switch (strtoupper($verb)) {
            case 'GET': return array_key_exists($args[0], $this->data[$at]) ? $this->data[$at][$args[0]] : null; // nil is null here
            case 'SET': $this->data[$at][$args[0]] = $args[1]; return true;
            case 'DEL': $had = array_key_exists($args[0], $this->data[$at]); unset($this->data[$at][$args[0]]); return $had ? 1 : 0;
            case 'EVAL': return 1;
            case 'CLIENT': return strtoupper($args[0]) === 'LIST' ? 'id=1 addr=' . $at . "\n" : true;
            case 'MEMORY': return strtoupper($args[0]) === 'USAGE' ? 64 : ['peak.allocated' => 1];
        }
        return 'raw:' . $verb;
    }

    public function ping($node) { $this->at($node, true); return true; }

    public function scan(&$it, $node, $pattern = null, $count = 0) {
        $at = $this->at($node, true);
        $keys = array_keys($this->data[$at]);
        if ($pattern !== null) {
            $keys = array_values(array_filter($keys, function ($k) use ($pattern) { return fnmatch($pattern, $k); }));
        }
        $from = (int) $it;
        $batch = array_slice($keys, $from, 2);
        $it = $from + 2 >= count($keys) ? 0 : $from + 2;
        return $batch;
    }

    public function dbSize($node) { return count($this->data[$this->at($node, true)]); }
    public function flushDb($node, $async = false) { $this->data[$this->at($node, true)] = []; return true; }

    public function info($node, $section = null) {
        $at = $this->at($node, true);
        $n = count($this->data[$at]);
        return ['redis_version' => '7.0.15', 'redis_mode' => 'cluster', 'used_memory' => 1024, 'used_memory_human' => '1.00K',
            'keyspace_hits' => 5, 'connected_clients' => 1, 'uptime_in_seconds' => 10]
            + ($n ? ['db0' => 'keys=' . $n . ',expires=' . $n . ',avg_ttl=100'] : []);
    }

    public function config($node, $op, $name = null, $value = null) {
        $this->at($node, true);
        return strtoupper($op) === 'GET' ? [$name, 'allkeys-lru'] : true; // flat pairs, as the real client gives
    }

    public function client($node, $sub, ...$args) {
        $at = $this->at($node, true);
        return strtoupper($sub) === 'LIST' ? [['id' => 1, 'addr' => $at]] : true; // parsed rows, as the real client gives
    }

    public function setOption($o, $v) { $this->options[$o] = $v; return true; }
    public function getOption($o) { return $this->options[$o] ?? null; }
    public function getLastError() { return null; }
    public function clearLastError() { return true; }
    public function close() { return true; }

    /** Keys whose node is each of the three primaries, in node order. */
    public function key_per_node($prefix = 'k') {
        $found = [];
        for ($i = 0; count($found) < 3 && $i < 1000; $i++) {
            $found += [$this->node_for($prefix . $i) => $prefix . $i];
        }
        ksort($found);
        return array_values($found);
    }
}
