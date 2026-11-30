<?php
/**
 * A fake APCu for unit tests: one array stands for the shared memory every web worker sees,
 * and $GLOBALS['now'] is the clock (AceMedia\RedisCache\time() is routed to it). Load only in
 * a separate `php -n` process.
 *
 * @package AceMedia\RedisCache
 */

$GLOBALS['apcu'] = [];
$GLOBALS['apcu_on'] = true;
$GLOBALS['apcu_mem'] = 64 * 1048576;
$GLOBALS['now'] = 1000000;

eval('namespace AceMedia\\RedisCache; function time() { return (int) $GLOBALS[\'now\']; }');

const APC_ITER_KEY = 2;
const APC_ITER_TTL = 64;
const APC_ITER_MEM_SIZE = 8192;

function fake_apcu_live($k) {
    $e = $GLOBALS['apcu'][$k] ?? null;
    if ($e === null) { return null; }
    if ($e[1] > 0 && $GLOBALS['now'] >= $e[1]) { unset($GLOBALS['apcu'][$k]); return null; }
    return $e;
}
function apcu_enabled() { return $GLOBALS['apcu_on']; }
function apcu_fetch($k, &$ok = null) { $e = fake_apcu_live($k); $ok = $e !== null; return $ok ? unserialize(serialize($e[0])) : false; }
function apcu_store($k, $v, $ttl = 0) {
    $used = 0;
    foreach ($GLOBALS['apcu'] as $e) { $used += strlen(serialize($e[0])); }
    if ($used + strlen(serialize($v)) > $GLOBALS['apcu_mem']) { return false; }
    $GLOBALS['apcu'][$k] = [$v, $ttl ? $GLOBALS['now'] + $ttl : 0, $ttl];
    return true;
}
function apcu_add($k, $v, $ttl = 0) { return fake_apcu_live($k) === null ? apcu_store($k, $v, $ttl) : false; }
function apcu_delete($k) {
    if ($k instanceof APCUIterator) { foreach ($k as $item) { unset($GLOBALS['apcu'][$item['key']]); } return true; }
    $had = fake_apcu_live($k) !== null;
    unset($GLOBALS['apcu'][$k]);
    return $had;
}
function apcu_inc($k, $step = 1) {
    $e = fake_apcu_live($k);
    if ($e === null || !is_int($e[0])) { return false; }
    $GLOBALS['apcu'][$k][0] += $step;
    return $GLOBALS['apcu'][$k][0];
}
function apcu_cache_info($limited = false) { return ['num_entries' => count($GLOBALS['apcu']), 'num_hits' => 7, 'num_misses' => 3, 'start_time' => $GLOBALS['now'] - 60, 'expunges' => 0]; }
function apcu_sma_info($limited = false) {
    $used = 0;
    foreach ($GLOBALS['apcu'] as $e) { $used += strlen(serialize($e[0])); }
    return ['num_seg' => 1, 'seg_size' => $GLOBALS['apcu_mem'], 'avail_mem' => $GLOBALS['apcu_mem'] - $used];
}
function phpversion_apcu() { return 'fake'; }

class APCUIterator implements IteratorAggregate {
    private $items = [];
    public function __construct($search = null, $format = 0, $chunk = 100) {
        foreach (array_keys($GLOBALS['apcu']) as $k) {
            $e = fake_apcu_live($k);
            if ($e === null || ($search !== null && !preg_match($search, $k))) { continue; }
            $this->items[] = ['key' => $k, 'mem_size' => strlen(serialize($e[0])), 'ttl' => $e[2]];
        }
    }
    #[\ReturnTypeWillChange]
    public function getIterator() { return new ArrayIterator($this->items); }
}
