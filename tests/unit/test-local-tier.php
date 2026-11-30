<?php
/**
 * Local memory tier (#8): APCu in front of Redis for a few hot keys.
 *
 * Runs through tests/fixtures/local-tier-harness.php in a separate PHP process with a fake
 * APCu and a fake clock, so no real APCu is needed and the stubs meet no other test.
 *
 * @package AceMedia\RedisCache
 */

use PHPUnit\Framework\TestCase;

class LocalTierTest extends TestCase {

    private function harness($scenario) {
        $file = dirname(__DIR__) . '/fixtures/local-tier-harness.php';
        $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n ' . escapeshellarg($file) . ' ' . escapeshellarg($scenario) . ' 2>&1');
        $data = json_decode($out, true);
        $this->assertIsArray($data, $out);
        return $data;
    }

    public function testDoesNothingWithoutApcu() {
        $d = $this->harness('no-apcu');
        $this->assertFalse($d['active']);
        $this->assertFalse($d['store']);
        $this->assertNull($d['fetch']);
        $this->assertTrue($d['ok'], 'forget() and clear() must not fatal when APCu is missing.');
        $d = $this->harness('apc-disabled');
        $this->assertFalse($d['active']);
        $this->assertSame(0, $d['size']);
    }

    public function testOffByDefaultAndNeverInCliCronOrRuntimeOnly() {
        $d = $this->harness('gates');
        $this->assertSame(['off' => false, 'cli' => false, 'cron' => false, 'runtime_only' => false, 'on' => true], $d);
        $s = $this->harness('settings');
        $this->assertSame(['enabled' => false, 'ttl' => 5], $s['default']);
    }

    public function testOnlyAllowListedKeysAndNeverNotoptions() {
        $d = $this->harness('allow-list');
        $this->assertTrue($d['alloptions']);
        $this->assertFalse($d['notoptions']);
        $this->assertFalse($d['other_option']);
        $this->assertTrue($d['group'], 'A filtered group is held whole.');
        $this->assertFalse($d['posts']);
        $this->assertFalse($d['store_other']);
        $this->assertFalse($d['notoptions_forced'], 'notoptions stays out even when listed.');
    }

    public function testAnotherWorkerSeesTheStoredCopy() {
        $d = $this->harness('round-trip');
        $this->assertNull($d['miss']);
        $this->assertTrue($d['stored']);
        $this->assertSame('PAYLOAD', $d['other_worker']);
        $this->assertFalse($d['non_string'], 'Only the raw Redis payload string is kept.');
        $this->assertNull($d['unknown_gen'], 'No generation, no local read.');
        $this->assertSame(1, $d['stats']['hits']);
    }

    public function testCopyExpiresAfterItsLifetime() {
        $d = $this->harness('expiry');
        $this->assertSame('OLD', $d['before']);
        $this->assertNull($d['after']);
    }

    public function testGenerationChangeMissesAtOnce() {
        $d = $this->harness('generation');
        $this->assertNull($d['other_gen']);
        $this->assertTrue($d['deleted']);
        $this->assertNull($d['new_key']);
    }

    public function testWriteOrDeleteAnywhereOnTheHostDropsTheCopy() {
        $d = $this->harness('forget');
        $this->assertNull($d['after_forget']);
        $this->assertNull($d['after_inactive_forget'], 'A request that does not read the tier still forgets.');
    }

    public function testClearInvalidatesThisSiteOnly() {
        $d = $this->harness('clear');
        $this->assertSame('V', $d['same_request_old_epoch'], 'A request already running keeps its epoch until it ends.');
        $this->assertNull($d['next_request']);
        $this->assertTrue($d['store_after']);
        $this->assertSame('W', $d['fetch_after']);
        $this->assertSame('O', $d['other_site_kept']);
    }

    public function testValueAndTierCaps() {
        $d = $this->harness('caps');
        $this->assertFalse($d['too_large']);
        $this->assertTrue($d['first']);
        $this->assertTrue($d['second']);
        $this->assertFalse($d['third_over_budget']);
        $this->assertTrue($d['after_window']);
        $this->assertSame(1, $d['skipped_large']);
        $this->assertSame(1, $d['skipped_full']);
    }

    public function testSettingsAndConstants() {
        $d = $this->harness('settings');
        $this->assertSame(['enabled' => true, 'ttl' => 30], $d['on'], 'Lifetime is capped at 30 seconds.');
        $this->assertSame(1, $d['zero']['ttl']);
        $this->assertSame(5, $d['junk']['ttl']);
        $this->assertSame(['enabled' => false, 'ttl' => 2], $d['constants'], 'Constants win over settings.');
    }

    public function testDropInCopyMatchesWhenPresent() {
        $root = dirname(__DIR__, 2);
        $body = function ($file) {
            $src = (string) file_get_contents($file);
            if (!preg_match('#// aceredis-local-tier:start\n(.*?)// aceredis-local-tier:end#s', $src, $m)) { return null; }
            return $m[1];
        };
        $plugin = $body($root . '/includes/class-local-tier.php');
        $this->assertNotNull($plugin);
        $this->assertStringNotContainsString('error_log', $plugin);
        $dropin = $body($root . '/assets/dropins/object-cache.php');
        if ($dropin === null) {
            $this->markTestSkipped('The object cache drop-in does not carry the local tier yet.');
        }
        $this->assertSame($plugin, $dropin, 'Change both copies of the local tier together.');
    }
}
