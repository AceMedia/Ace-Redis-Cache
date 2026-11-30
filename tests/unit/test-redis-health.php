<?php
/**
 * Redis health panel: ratios, advice, refused commands, the stepped key count and the counters.
 *
 * @package AceMedia\RedisCache
 */

use PHPUnit\Framework\TestCase;
use AceMedia\RedisCache\RedisHealth;

if (!function_exists('get_transient')) {
    function get_transient($name) {
        return isset($GLOBALS['aceredis_test_transients'][$name]) ? $GLOBALS['aceredis_test_transients'][$name] : false;
    }
}
if (!function_exists('set_transient')) {
    function set_transient($name, $value, $expiration = 0) {
        $GLOBALS['aceredis_test_transients'][$name] = $value;
        $GLOBALS['aceredis_test_transient_ttls'][$name] = $expiration;
        return true;
    }
}
if (!function_exists('delete_transient')) {
    function delete_transient($name) {
        unset($GLOBALS['aceredis_test_transients'][$name]);
        return true;
    }
}
if (!function_exists('__')) {
    function __($text, $domain = 'default') { return $text; }
}

/** Implements only what RedisHealth calls, and records every command. */
class RedisHealthFakeRedis {
    public $info = [];
    public $config = [];
    public $refuse = [];
    public $keys = [];
    public $batch = 2;
    public $scan_sleep_us = 0;
    public $values = [];
    public $log = [];

    public function info($section = null) {
        $this->log[] = ['INFO', $section];
        if (in_array('info', $this->refuse, true)) {
            throw new \RuntimeException("ERR unknown command 'INFO'");
        }
        return isset($this->info[$section]) ? $this->info[$section] : [];
    }

    public function config($operation, $name) {
        $this->log[] = ['CONFIG', $operation, $name];
        if (in_array('config', $this->refuse, true)) {
            throw new \RuntimeException("ERR unknown command 'CONFIG'");
        }
        return isset($this->config[$name]) ? [$name => $this->config[$name]] : [];
    }

    public function scan(&$cursor, $pattern = null, $count = 0) {
        $this->log[] = ['SCAN', $cursor, $pattern, $count];
        if (in_array('scan', $this->refuse, true)) {
            throw new \RuntimeException("ERR unknown command 'SCAN'");
        }
        if ($cursor === 0) {
            return false;
        }
        if ($this->scan_sleep_us) {
            usleep($this->scan_sleep_us);
        }
        $start = (int) $cursor;
        $slice = array_slice($this->keys, $start, $this->batch);
        $next = $start + $this->batch;
        $cursor = $next >= count($this->keys) ? 0 : $next;
        return array_values(array_filter($slice, function ($key) use ($pattern) {
            return fnmatch($pattern, $key);
        }));
    }

    public function incrBy($key, $amount) {
        $this->log[] = ['INCRBY', $key, $amount];
        $this->values[$key] = (isset($this->values[$key]) ? (int) $this->values[$key] : 0) + $amount;
        return $this->values[$key];
    }

    public function expire($key, $seconds) {
        $this->log[] = ['EXPIRE', $key, $seconds];
        return true;
    }

    public function get($key) {
        $this->log[] = ['GET', $key];
        return isset($this->values[$key]) ? (string) $this->values[$key] : false;
    }

    public function commands($name) {
        return array_values(array_filter($this->log, function ($entry) use ($name) {
            return $entry[0] === $name;
        }));
    }
}

class RedisHealthTest extends TestCase {

    protected function setUp(): void {
        delete_transient(RedisHealth::SAMPLE_TRANSIENT);
        delete_transient(RedisHealth::KEYCOUNT_TRANSIENT);
        RedisHealth::flush_counters(null, '');
    }

    public function testServerCountersReadOnlyThreeInfoSections() {
        $redis = $this->redis();
        $this->assertSame([
            'keyspace_hits' => 900, 'keyspace_misses' => 100, 'hit_ratio_percent' => 90.0,
            'used_memory_bytes' => 52428800, 'keys' => 150,
        ], RedisHealth::server_counters($redis));
        $this->assertSame([['INFO', 'stats'], ['INFO', 'memory'], ['INFO', 'keyspace']], $redis->log);
        $redis->info['keyspace'] = [];
        $this->assertSame(0, RedisHealth::server_counters($redis)['keys']);
        $redis->refuse = ['info'];
        $this->assertSame(RedisHealth::server_counters(null), RedisHealth::server_counters($redis));
    }

    private function redis(array $stats = [], array $memory = []) {
        $redis = new RedisHealthFakeRedis();
        $redis->info['stats'] = $stats + ['keyspace_hits' => '900', 'keyspace_misses' => '100', 'evicted_keys' => '0', 'expired_keys' => '7'];
        $redis->info['memory'] = $memory + ['used_memory' => '52428800', 'maxmemory' => '104857600', 'maxmemory_policy' => 'allkeys-lru'];
        $redis->info['keyspace'] = ['db0' => 'keys=120,expires=100,avg_ttl=0', 'db3' => 'keys=30,expires=1,avg_ttl=0'];
        return $redis;
    }

    private function levels(array $report) {
        return array_map(function ($item) { return $item['level']; }, $report['advice']);
    }

    private function adviceMentions(array $report, $needle) {
        foreach ($report['advice'] as $item) {
            if (stripos($item['message'], $needle) !== false) {
                return $item['level'];
            }
        }
        return null;
    }

    public function testRatiosAndPercentages() {
        $report = RedisHealth::collect($this->redis(), ['enable_page_cache' => 1]);
        $this->assertTrue($report['available']);
        $this->assertSame('server', $report['hit_ratio']['scope']);
        $this->assertSame(90.0, $report['hit_ratio']['ratio']);
        $this->assertSame(900, $report['hit_ratio']['hits']);
        $this->assertSame(52428800, $report['memory']['used']);
        $this->assertSame(104857600, $report['memory']['max']);
        $this->assertSame(50.0, $report['memory']['percent']);
        $this->assertSame(0, $report['evictions']['evicted_keys']);
        $this->assertSame(7, $report['evictions']['expired_keys']);
        $this->assertSame('allkeys-lru', $report['policy']['name']);
        $this->assertSame(150, $report['keyspace']['keys']);
        $this->assertTrue($report['page_cache_enabled']);
        $this->assertSame(['good'], $this->levels($report));
        $this->assertNull(RedisHealth::ratio(0, 0));
        $this->assertSame(33.3, RedisHealth::ratio(1, 2));
    }

    public function testReportNeverCarriesThePasswordOrTheRawInfo() {
        $redis = $this->redis();
        $redis->info['memory']['requirepass'] = 'hunter2-secret';
        $report = RedisHealth::report($redis, ['password' => 'hunter2-secret'], 'example.com');
        $this->assertStringNotContainsString('hunter2-secret', json_encode($report));
        $this->assertArrayHasKey('page_hit_ratio', $report);
        $this->assertArrayHasKey('site_keys', $report);
        $this->assertSame(['site_keys'], array_keys(RedisHealth::report($redis, [], 'example.com', false, 'keys')));
    }

    public function testNoevictionWithALimitIsCritical() {
        $report = RedisHealth::collect($this->redis([], ['maxmemory_policy' => 'noeviction']), []);
        $this->assertSame('critical', $this->adviceMentions($report, 'noeviction'));
    }

    public function testRandomPoliciesAreRecommendedAgainst() {
        foreach (['allkeys-random', 'volatile-random'] as $policy) {
            $report = RedisHealth::collect($this->redis([], ['maxmemory_policy' => $policy]), []);
            $this->assertSame('recommended', $this->adviceMentions($report, 'at random'), $policy);
        }
    }

    public function testMemoryAboveNinetyPerCentIsFlagged() {
        $report = RedisHealth::collect($this->redis([], ['used_memory' => '99614720']), []);
        $this->assertSame(95.0, $report['memory']['percent']);
        $this->assertSame('recommended', $this->adviceMentions($report, '90 per cent'));
        $calm = RedisHealth::collect($this->redis([], ['used_memory' => '94371840']), []);
        $this->assertNull($this->adviceMentions($calm, '90 per cent'));
    }

    public function testNoLimitIsInformationalAndNoevictionIsThenNotCritical() {
        $report = RedisHealth::collect($this->redis([], ['maxmemory' => '0', 'maxmemory_policy' => 'noeviction']), []);
        $this->assertFalse($report['memory']['limited']);
        $this->assertNull($report['memory']['percent']);
        $this->assertSame(['info'], $this->levels($report));
        $this->assertSame('info', $this->adviceMentions($report, 'No memory limit'));
    }

    public function testRisingEvictionsAreNoticedBetweenTwoSamples() {
        $first = RedisHealth::collect($this->redis(['evicted_keys' => '10']), []);
        $this->assertFalse($first['evictions']['rising']);
        $steady = RedisHealth::collect($this->redis(['evicted_keys' => '10']), []);
        $this->assertFalse($steady['evictions']['rising']);
        $second = RedisHealth::collect($this->redis(['evicted_keys' => '25']), []);
        $this->assertTrue($second['evictions']['rising']);
        $this->assertSame(15, $second['evictions']['delta']);
        $this->assertSame('recommended', $this->adviceMentions($second, 'Evicted keys rose'));
        // A restarted server counts from zero again: that is not a rise.
        $restarted = RedisHealth::collect($this->redis(['evicted_keys' => '3']), []);
        $this->assertFalse($restarted['evictions']['rising']);
        $sample = get_transient(RedisHealth::SAMPLE_TRANSIENT);
        $this->assertSame(3, $sample['evicted']);
    }

    public function testInfoRefusedFallsBackToConfigForThePolicy() {
        $redis = $this->redis();
        $redis->refuse = ['info'];
        $redis->config = ['maxmemory-policy' => 'noeviction', 'maxmemory' => '1000'];
        $report = RedisHealth::collect($redis, []);
        $this->assertTrue($report['available']);
        $this->assertFalse($report['hit_ratio']['available']);
        $this->assertNotSame('', $report['hit_ratio']['message']);
        $this->assertFalse($report['memory']['available']);
        $this->assertFalse($report['evictions']['available']);
        $this->assertSame('noeviction', $report['policy']['name']);
        $this->assertSame('recommended', $this->adviceMentions($report, 'noeviction'));
    }

    public function testInfoAndConfigRefusedSaysSoWithoutThrowing() {
        $redis = $this->redis();
        $redis->refuse = ['info', 'config'];
        $report = RedisHealth::collect($redis, []);
        $this->assertFalse($report['available']);
        $this->assertStringContainsString('does not allow', $report['message']);
        $this->assertFalse($report['policy']['available']);
        $this->assertSame([], $report['advice']);
    }

    public function testConfigRefusedOnlyMattersWhenInfoLacksThePolicy() {
        $redis = $this->redis();
        $redis->refuse = ['config'];
        unset($redis->info['memory']['maxmemory_policy'], $redis->info['memory']['maxmemory']);
        $report = RedisHealth::collect($redis, []);
        $this->assertTrue($report['memory']['available']);
        $this->assertSame(0, $report['memory']['max']);
        $this->assertFalse($report['policy']['available']);
        $this->assertSame('info', $this->adviceMentions($report, 'eviction policy cannot be read'));
        $this->assertNull($this->adviceMentions($report, 'No memory limit'));

        $plain = $this->redis();
        $plain->refuse = ['config'];
        RedisHealth::collect($plain, []);
        $this->assertSame([], $plain->commands('CONFIG'), 'CONFIG is only a fallback');
    }

    public function testNoClientIsReportedPlainly() {
        $report = RedisHealth::collect(null, []);
        $this->assertFalse($report['available']);
        $this->assertSame(['critical'], $this->levels($report));
        $this->assertFalse(RedisHealth::count_site_keys_step(null, 'example.com')['available']);
        $this->assertFalse(RedisHealth::page_hit_ratio(null, 'example.com')['available']);
    }

    public function testScanStepResumesAcrossCallsAndFinishes() {
        $redis = new RedisHealthFakeRedis();
        $redis->keys = [
            'page_cache:/:https:desktop:example.com:v3:p3',
            'page_cache:/about/:https:mobile:example.com:v3:p3',
            'page_cache:/:https:desktop:other.test:v3:p3',
            'transient:something',
            'page_cache_min:/:https:desktop:example.com:v3:p3',
            'page_cache:/contact/:https:desktop:example.com:v4:p3',
            'page_cache_meta:page_cache:/:https:desktop:example.com:v3',
        ];
        $redis->batch = 2;
        $redis->scan_sleep_us = 3000; // Longer than the budget, so each call makes one SCAN.

        $steps = [];
        for ($i = 0; $i < 10; $i++) {
            $steps[] = RedisHealth::count_site_keys_step($redis, 'Example.com', 1);
            if (!end($steps)['running']) {
                break;
            }
        }
        $this->assertCount(4, $steps);
        $this->assertTrue($steps[0]['running']);
        $this->assertSame(2, $steps[0]['pages']);
        $this->assertTrue($steps[2]['running']);
        $final = end($steps);
        $this->assertFalse($final['running']);
        $this->assertSame(3, $final['pages']);
        $this->assertSame(1, $final['minified']);
        $this->assertSame(1, $final['other']);

        $scans = $redis->commands('SCAN');
        $this->assertCount(4, $scans);
        $this->assertNull($scans[0][1]);
        $this->assertSame([2, 4, 6], [$scans[1][1], $scans[2][1], $scans[3][1]]);
        $this->assertSame('page_cache*:example.com:v*', $scans[0][2]);
        $this->assertSame(1000, $scans[0][3]);

        // The finished total is served from the transient until it is reset.
        $again = RedisHealth::count_site_keys_step($redis, 'example.com', 1);
        $this->assertSame($final, $again);
        $this->assertCount(4, $redis->commands('SCAN'));
        RedisHealth::reset_site_key_count();
        $this->assertTrue(RedisHealth::count_site_keys_step($redis, 'example.com', 1)['running']);
    }

    public function testScanWithinTheBudgetFinishesInOneCall() {
        $redis = new RedisHealthFakeRedis();
        $redis->keys = ['page_cache:/:https:desktop:example.com:v1:p3', 'page_cache:/a/:https:desktop:example.com:v1:p3', 'page_cache:/b/:https:desktop:example.com:v1:p3'];
        $redis->batch = 1;
        $step = RedisHealth::count_site_keys_step($redis, 'example.com', 2000);
        $this->assertFalse($step['running']);
        $this->assertSame(3, $step['pages']);
        $this->assertGreaterThan(0, $step['updated_at']);
    }

    public function testScanRefusedAndEmptyKeyspace() {
        $redis = new RedisHealthFakeRedis();
        $redis->refuse = ['scan'];
        $step = RedisHealth::count_site_keys_step($redis, 'example.com');
        $this->assertFalse($step['available']);
        $this->assertFalse($step['running']);
        $this->assertNotSame('', $step['message']);

        $empty = RedisHealth::count_site_keys_step(new RedisHealthFakeRedis(), 'example.com');
        $this->assertTrue($empty['available']);
        $this->assertFalse($empty['running']);
        $this->assertSame(0, $empty['pages']);
    }

    public function testCountersAreWrittenWithOneCommandPerKey() {
        $redis = new RedisHealthFakeRedis();
        $this->assertSame(0, RedisHealth::flush_counters($redis, 'example.com'));
        $this->assertSame([], $redis->log, 'nothing buffered, nothing sent');

        RedisHealth::record_page_result('hit');
        RedisHealth::record_page_result('hit');
        RedisHealth::record_page_result('miss');
        RedisHealth::record_page_result('bypass');
        $this->assertSame([], $redis->log, 'recording only buffers');

        RedisHealth::flush_counters($redis, 'example.com');
        $day = gmdate('Ymd');
        $increments = $redis->commands('INCRBY');
        $this->assertSame([
            ['INCRBY', 'ace:1:health:example.com:' . $day . ':hit', 2],
            ['INCRBY', 'ace:1:health:example.com:' . $day . ':miss', 1],
        ], $increments);
        $expires = $redis->commands('EXPIRE');
        $this->assertCount(2, $expires, 'new keys get their expiry');
        $this->assertSame(259200, $expires[0][2]);
        foreach ($redis->log as $entry) {
            $this->assertIsString($entry[1]);
            $this->assertCount(3, $entry, 'one key per command');
        }

        // An existing counter costs a single INCRBY and no EXPIRE.
        $redis->values['ace:1:health:example.com:' . $day . ':hit'] = 41;
        $redis->log = [];
        RedisHealth::record_page_result('hit');
        $this->assertSame(1, RedisHealth::flush_counters($redis, 'example.com'));
        $this->assertSame([['INCRBY', 'ace:1:health:example.com:' . $day . ':hit', 1]], $redis->log);

        // The buffer is emptied by the flush.
        $redis->log = [];
        $this->assertSame(0, RedisHealth::flush_counters($redis, 'example.com'));
        $this->assertSame([], $redis->log);
    }

    public function testPageHitRatioReadsTodayAndYesterdayOneKeyAtATime() {
        $redis = new RedisHealthFakeRedis();
        $none = RedisHealth::page_hit_ratio($redis, 'example.com');
        $this->assertTrue($none['available']);
        $this->assertNull($none['ratio']);

        $today = gmdate('Ymd');
        $yesterday = gmdate('Ymd', time() - 86400);
        $redis->values = [
            'ace:1:health:example.com:' . $today . ':hit' => 30,
            'ace:1:health:example.com:' . $today . ':miss' => 10,
            'ace:1:health:example.com:' . $yesterday . ':hit' => 45,
            'ace:1:health:example.com:' . $yesterday . ':miss' => 15,
            'ace:1:health:other.test:' . $today . ':miss' => 999,
        ];
        $redis->log = [];
        $ratio = RedisHealth::page_hit_ratio($redis, 'example.com');
        $this->assertSame(75, $ratio['hits']);
        $this->assertSame(25, $ratio['misses']);
        $this->assertSame(75.0, $ratio['ratio']);
        $this->assertCount(4, $redis->commands('GET'));
        $this->assertCount(4, $redis->log);
    }

    public function testSourceKeepsToTheRules() {
        $source = file_get_contents(dirname(__DIR__, 2) . '/includes/class-redis-health.php');
        $this->assertSame(0, preg_match('/->keys\s*\(/i', $source), 'never the KEYS command');
        $this->assertStringNotContainsString('error_log', $source);
        $this->assertSame(0, preg_match('/->(mget|mset|del|unlink)\s*\(/i', $source));
    }
}
