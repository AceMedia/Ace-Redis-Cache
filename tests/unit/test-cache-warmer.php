<?php
/**
 * Cache warmer (#5): settings, URL list, cursor, standing down, schedule.
 *
 * The run-time checks go through tests/fixtures/cache-warmer-harness.php in a separate PHP
 * process, so its WordPress stubs never clash with the ones other tests declare.
 *
 * @package AceMedia\RedisCache
 */

use PHPUnit\Framework\TestCase;
use AceMedia\RedisCache\CacheWarmer;

class CacheWarmerTest extends TestCase {

    private function harness($scenario) {
        $file = dirname(__DIR__) . '/fixtures/cache-warmer-harness.php';
        $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n ' . escapeshellarg($file) . ' ' . escapeshellarg($scenario) . ' 2>&1');
        $data = json_decode($out, true);
        $this->assertIsArray($data, $out);
        return $data;
    }

    public function testPopularityKeepsTheBatchBoundedAndVisitsAllEligiblePages() {
        $run = $this->harness('popularity');
        $this->assertEqualsCanonicalizing($run['eligible'], $run['covered']);
        $this->assertSame(0, $run['tiny']);
        $this->assertSame(0, $run['disabled']);
    }

    public function testOffByDefault() {
        $d = CacheWarmer::default_settings();
        $this->assertFalse($d['warm_enabled']);
        $this->assertSame(40, $d['warm_batch']);
        $this->assertSame(10, $d['warm_interval']);
        $this->assertFalse(CacheWarmer::is_enabled(['enabled' => 1, 'enable_page_cache' => 1]));
        $this->assertTrue(CacheWarmer::is_enabled(['enabled' => 1, 'enable_page_cache' => 1, 'warm_enabled' => 1]));
        $this->assertFalse(CacheWarmer::is_enabled(['enabled' => 0, 'enable_page_cache' => 1, 'warm_enabled' => 1]));
    }

    public function testSanitiseClampsAndOnlyReturnsGivenKeys() {
        $this->assertSame([], CacheWarmer::sanitize_settings(['host' => 'x']));
        $s = CacheWarmer::sanitize_settings([
            'warm_enabled' => '0',
            'warm_batch' => '9999',
            'warm_interval' => '1',
            'warm_max_load' => '-3',
            'warm_max_urls' => 'lots',
        ]);
        $this->assertSame(['warm_enabled' => false, 'warm_batch' => 200, 'warm_interval' => 5, 'warm_max_load' => 0.0], $s);
        $this->assertTrue(CacheWarmer::sanitize_settings(['warm_enabled' => 'on'])['warm_enabled']);
    }

    public function testSettingsExtrasCarriesTheWarmerSettings() {
        $this->assertArrayHasKey('warm_enabled', CacheWarmer::default_settings());
        $source = file_get_contents(dirname(__DIR__, 2) . '/includes/class-settings-extras.php');
        $this->assertStringContainsString('CacheWarmer::default_settings()', $source);
        $this->assertStringContainsString('CacheWarmer::sanitize_settings($input)', $source);
    }

    public function testUrlListOrderCapAndFilter() {
        $d = $this->harness('urls');
        $this->assertSame([
            'https://example.com/',
            'https://example.com/events/',
            'https://example.com/category/news/',
            'https://example.com/category/sport/',
            'https://example.com/?p=30',
            'https://example.com/?p=20',
        ], $d['urls']);
        $this->assertNotContains('attachment', $d['types']);
        $this->assertCount(7, $d['all'], 'duplicates removed');
        $this->assertSame(['https://example.com/extra/', 'https://example.com/'], $d['filtered']);
    }

    public function testCursorWalksTheWholeListAndOnlyMissingPagesAreQueued() {
        $d = $this->harness('cursor');
        $this->assertSame([
            ['https://example.com/a', 'https://example.com/b'],
            ['https://example.com/c', 'https://example.com/d'],
            ['https://example.com/e', 'https://example.com/a'],
        ], $d['checked']);
        $this->assertSame([['https://example.com/a'], ['https://example.com/c', 'https://example.com/d'], ['https://example.com/e', 'https://example.com/a']], $d['queued']);
        $this->assertSame([2, 4, 1], array_column($d['runs'], 'cursor'));
        $this->assertSame('ok', $d['last']['status']);
        $this->assertSame(2, $d['last']['queued']);
    }

    public function testStandsDownOnLoadPauseAndMissingRedis() {
        $d = $this->harness('standdown');
        $this->assertSame('stood down: load 9', $d['load']);
        $this->assertSame('ok', $d['no_limit']);
        $this->assertSame('stood down: paused', $d['paused']);
        $this->assertSame('stood down: page cache unavailable', $d['redis']);
        $this->assertCount(1, $d['queued'], 'only the run with no load limit queued anything');
    }

    public function testSettingsPanelSavesTheFiveFieldsAndShowsTheLastRun() {
        $d = $this->harness('panel');
        foreach (['warm_enabled', 'warm_batch', 'warm_interval', 'warm_max_load', 'warm_max_urls'] as $key) {
            $this->assertStringContainsString('name="aceredis_cache_settings[' . $key . ']"', $d['never'], $key);
        }
        $this->assertStringContainsString('type="hidden" name="aceredis_cache_settings[warm_enabled]" value="0"', $d['never']);
        $this->assertStringNotContainsString('checked="checked"', $d['never']);
        $this->assertStringContainsString('value="25"', $d['never']);
        $this->assertStringContainsString('Last run: never.', $d['never']);
        $this->assertStringContainsString('checked="checked"', $d['ran']);
        $this->assertStringContainsString('Last run 1970-01-01 00:00 UTC: ok, 25 checked, 3 not stored, 3 queued, of 90 pages.', $d['ran']);
        $view = file_get_contents(dirname(__DIR__, 2) . '/admin/views/settings-page.php');
        $this->assertStringContainsString('CacheWarmer::render_settings_section(', $view);
    }

    public function testCronFollowsTheSettings() {
        $d = $this->harness('schedule');
        $this->assertFalse($d['off'], 'not scheduled while the cache is off');
        $this->assertSame(CacheWarmer::SCHEDULE, $d['on']['schedule']);
        $this->assertSame(600, $d['on']['interval']);
        $this->assertSame(1800, $d['changed']['interval']);
        $this->assertFalse($d['page_cache_off']);
        $this->assertFalse($d['unscheduled']);
    }

    public function testMainClassWiring() {
        $root = dirname(__DIR__, 2);
        $main = file_get_contents($root . '/includes/class-ace-redis-cache.php');
        $this->assertStringContainsString('CacheWarmer::boot(', $main);
        $this->assertStringContainsString('CacheWarmer::sync(', $main);
        $this->assertMatchesRegularExpression('/function on_deactivation\(\) \{\s+CacheWarmer::unschedule\(\);/', $main);
        // One key per command when checking for stored pages.
        $this->assertStringContainsString("rawCommand('EXISTS', \$key)", $main);
        $this->assertStringContainsString("wp_clear_scheduled_hook('aceredis_cache_warm')", file_get_contents($root . '/ace-redis-cache.php'));
    }
}
