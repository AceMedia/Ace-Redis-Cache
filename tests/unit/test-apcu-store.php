<?php
/**
 * APCu store: the \Redis surface the plugin and drop-ins use, on a fake APCu, including the
 * state file that carries WP-CLI and system cron changes to the web workers.
 *
 * Each scenario runs in a separate `php -n` process (tests/fixtures/apcu-store-harness.php),
 * so the fake apcu_* functions never meet a real APCu or another test's stubs.
 *
 * @package AceMedia\RedisCache
 */

use PHPUnit\Framework\TestCase;

class ApcuStoreTest extends TestCase {

    /** @var string */
    private $dir;

    protected function setUp(): void {
        $this->dir = sys_get_temp_dir() . '/aceredis-apcu-test-' . getmypid() . '-' . mt_rand();
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void {
        foreach ((array) glob($this->dir . '/*') as $f) { @unlink($f); }
        @rmdir($this->dir);
    }

    private function scenario($name, $expected_checks) {
        $file = dirname(__DIR__) . '/fixtures/apcu-store-harness.php';
        $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n ' . escapeshellarg($file) . ' ' . escapeshellarg($name) . ' ' . escapeshellarg($this->dir) . ' 2>&1');
        $data = json_decode($out, true);
        $this->assertIsArray($data, $out);
        $this->assertCount($expected_checks, $data, 'Checks run in scenario ' . $name);
        foreach ($data as $check => $ok) {
            $this->assertTrue($ok, $name . ': ' . $check);
        }
    }

    public function testStringsWithLifetimesAcrossWorkers() { $this->scenario('strings', 18); }

    public function testSetsHashesAndThePathIndex() { $this->scenario('collections', 11); }

    public function testPipelineQueuesAndExecs() { $this->scenario('pipeline', 3); }

    public function testScanInfoAndFlushStayInsideTheSite() { $this->scenario('keyspace', 9); }

    public function testUnsupportedCallsFailLoudly() { $this->scenario('unsupported', 11); }

    public function testSizeCapsAndReserve() { $this->scenario('caps', 4); }

    public function testCliAndCronChangesReachTheWebWorkers() { $this->scenario('relay', 18); }

    public function testRestartedApcuTakesTheStateFileAsRead() { $this->scenario('restart', 1); }

    public function testBodyIsSelfContainedAndMatchesDropInsWhenPresent() {
        $root = dirname(__DIR__, 2);
        $body = function ($file) {
            $src = (string) @file_get_contents($file);
            return preg_match('#// aceredis-apcu-store:start\n(.*?)// aceredis-apcu-store:end#s', $src, $m) ? $m[1] : null;
        };
        $plugin = $body($root . '/includes/class-apcu-store.php');
        $this->assertNotNull($plugin);
        foreach (['error_log', 'get_option', 'wp_', 'Logger::', 'nonce'] as $banned) {
            $this->assertStringNotContainsString($banned, $plugin, $banned . ' must not appear in the carried body.');
        }
        $carried = 0;
        foreach (['object-cache.php', 'advanced-cache.php'] as $dropin) {
            $copy = $body($root . '/assets/dropins/' . $dropin);
            if ($copy === null) { continue; }
            $carried++;
            $this->assertSame($plugin, $copy, 'Change every copy of the APCu store together (' . $dropin . ').');
        }
        if ($carried === 0) {
            $this->markTestSkipped('The drop-ins do not carry the APCu store yet.');
        }
    }
}
