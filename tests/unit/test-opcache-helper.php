<?php
/**
 * OPcache helper: path scoping, update parsing, signed requests, warm list and health advice.
 * Nothing here touches the real OPcache; every outside call goes through a seam.
 *
 * @package AceMedia\RedisCache
 */

use PHPUnit\Framework\TestCase;
use AceMedia\RedisCache\OpcacheHelper;

if (!function_exists('__')) {
    function __($text, $domain = 'default') { return $text; }
}

class AceRcOpcacheProbe extends OpcacheHelper {
    public static $settings = ['enable_opcache_helpers' => 1];
    public static $now = 1700000000;
    public static $secret = 'unit-test-secret';
    public static $roots = [];
    public static $scripts = [];
    public static $invalidated = [];
    public static $cached = [];
    public static $compiled = [];
    public static $warm_roots = [];
    public static $max_files = 5000;
    public static $plugin_root = '';
    public static $theme_root = '';
    public static $core_root = '';
    public static $cli = false;
    public static $remote = [];
    public static $scheduled = 0;

    protected static function settings() { return self::$settings; }
    protected static function now() { return self::$now; }
    protected static function secret() { return self::$secret; }
    protected static function is_cli() { return self::$cli; }
    protected static function site_roots() { return self::$roots; }
    protected static function cached_script_paths() { return self::$scripts; }
    protected static function invalidate_script($path) { self::$invalidated[] = $path; return true; }
    protected static function is_cached($file) { return in_array($file, self::$cached, true); }
    protected static function compile($file) { self::$compiled[] = $file; return true; }
    protected static function can_warm() { return true; }
    protected static function warm_roots() { return self::$warm_roots; }
    protected static function warm_max_files() { return self::$max_files; }
    protected static function plugin_root() { return self::$plugin_root; }
    protected static function theme_root($slug) { return self::$theme_root; }
    protected static function core_root() { return self::$core_root; }
    protected static function language_root() { return ''; }
    protected static function remote($action, array $payload = []) { self::$remote[] = [$action, $payload]; return ['ok' => true, 'message' => '', 'data' => ['invalidated' => 7]]; }
    public static function schedule_warm($restart = false) { self::$scheduled++; return true; }
}

class OpcacheHelperTest extends TestCase {

    private $dir;

    protected function setUp(): void {
        $this->dir = realpath(sys_get_temp_dir()) . '/arc-opcache-unit-' . bin2hex(random_bytes(6));
        foreach (['', '/site', '/site/wp-content', '/site/wp-content/plugins', '/site/wp-content/plugins/alpha', '/site/wp-content/plugins/alpha/tests',
            '/site/wp-content/plugins/alpha/node_modules', '/site/wp-content/plugins/alpha/vendor', '/site/wp-content/plugins/alpha/vendor/lib',
            '/site/wp-content/plugins/alpha/vendor/lib/Tests', '/site/wp-content/plugins/beta', '/site/wp-content/themes', '/site/wp-content/themes/child',
            '/site/wp-admin', '/site/wp-includes', '/shared', '/shared/gamma', '/shared/wp-includes'] as $sub) {
            mkdir($this->dir . $sub);
        }
        foreach (['/site/index.php', '/site/wp-load.php', '/site/wp-admin/admin.php', '/site/wp-includes/load.php',
            '/site/wp-content/plugins/alpha/alpha.php', '/site/wp-content/plugins/alpha/inc.php', '/site/wp-content/plugins/alpha/tests/test-a.php',
            '/site/wp-content/plugins/alpha/node_modules/x.php', '/site/wp-content/plugins/alpha/vendor/lib/lib.php',
            '/site/wp-content/plugins/alpha/vendor/lib/Tests/t.php', '/site/wp-content/plugins/beta/beta.php', '/site/wp-content/plugins/single.php',
            '/site/wp-content/themes/child/functions.php', '/shared/gamma/gamma.php', '/shared/wp-includes/load.php'] as $file) {
            file_put_contents($this->dir . $file, "<?php\n");
        }
        file_put_contents($this->dir . '/site/wp-content/plugins/alpha/readme.txt', 'text');
        file_put_contents($this->dir . '/site/wp-content/plugins/alpha/empty.php', '');
        file_put_contents($this->dir . '/site/wp-content/plugins/alpha/huge.php', "<?php\n//" . str_repeat('x', 1048600));
        symlink($this->dir . '/shared/gamma', $this->dir . '/site/wp-content/plugins/gamma');

        $site = $this->dir . '/site';
        AceRcOpcacheProbe::$settings = ['enable_opcache_helpers' => 1];
        AceRcOpcacheProbe::$now = 1700000000;
        AceRcOpcacheProbe::$secret = 'unit-test-secret';
        AceRcOpcacheProbe::$roots = [$site . '/wp-content', $site];
        AceRcOpcacheProbe::$scripts = [
            $site . '/wp-content/plugins/alpha/alpha.php',
            $site . '/wp-content/plugins/alpha/inc.php',
            $site . '/wp-content/plugins/alpha-two/gone.php',
            $site . '/wp-content/plugins/beta/beta.php',
            $site . '/wp-content/plugins/single.php',
            $site . '/wp-content/themes/child/functions.php',
            $site . '/wp-admin/admin.php',
            $site . '/wp-includes/load.php',
            $site . '/wp-load.php',
            $this->dir . '/shared/gamma/gamma.php',
            $this->dir . '/shared/wp-includes/load.php',
        ];
        AceRcOpcacheProbe::$invalidated = [];
        AceRcOpcacheProbe::$cached = [];
        AceRcOpcacheProbe::$compiled = [];
        AceRcOpcacheProbe::$warm_roots = [];
        AceRcOpcacheProbe::$max_files = 5000;
        AceRcOpcacheProbe::$plugin_root = $site . '/wp-content/plugins';
        AceRcOpcacheProbe::$theme_root = $site . '/wp-content/themes';
        AceRcOpcacheProbe::$core_root = $site;
        AceRcOpcacheProbe::$cli = false;
        AceRcOpcacheProbe::$remote = [];
        AceRcOpcacheProbe::$scheduled = 0;
    }

    protected function tearDown(): void {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $item) {
            if ($item->isLink() || $item->isFile()) { unlink($item->getPathname()); } else { rmdir($item->getPathname()); }
        }
        rmdir($this->dir);
    }

    private function site($path = '') { return $this->dir . '/site' . $path; }

    /* Path scoping */

    public function testInvalidatesOnlyScriptsUnderTheGivenDirectory() {
        $count = AceRcOpcacheProbe::invalidate_paths([$this->site('/wp-content/plugins/alpha')]);
        $this->assertSame(2, $count);
        $this->assertSame([$this->site('/wp-content/plugins/alpha/alpha.php'), $this->site('/wp-content/plugins/alpha/inc.php')], AceRcOpcacheProbe::$invalidated);
    }

    public function testASingleFileAndARemovedFolderCanBeInvalidated() {
        $count = AceRcOpcacheProbe::invalidate_paths([$this->site('/wp-content/plugins/single.php'), $this->site('/wp-content/plugins/alpha-two')]);
        $this->assertSame(2, $count);
        $this->assertContains($this->site('/wp-content/plugins/alpha-two/gone.php'), AceRcOpcacheProbe::$invalidated);
    }

    public function testPathsOutsideTheSiteAreIgnored() {
        $this->assertSame(0, AceRcOpcacheProbe::invalidate_paths([$this->dir . '/shared/gamma', $this->dir . '/shared', '/', '', $this->site('/wp-content/plugins/../../../shared')]));
        $this->assertSame([], AceRcOpcacheProbe::$invalidated);
    }

    public function testASymlinkOutOfTheSiteIsNotFollowed() {
        $this->assertSame(0, AceRcOpcacheProbe::invalidate_paths([$this->site('/wp-content/plugins/gamma')]));
        // Even when the cache lists the script by its linked path.
        AceRcOpcacheProbe::$scripts[] = $this->site('/wp-content/plugins/gamma/gamma.php');
        // alpha (2), alpha-two (1), beta (1) and single.php (1); the linked plugin is left out.
        $this->assertSame(5, AceRcOpcacheProbe::invalidate_paths([$this->site('/wp-content/plugins/gamma'), $this->site('/wp-content/plugins')]));
        $this->assertNotContains($this->dir . '/shared/gamma/gamma.php', AceRcOpcacheProbe::$invalidated);
        $this->assertNotContains($this->site('/wp-content/plugins/gamma/gamma.php'), AceRcOpcacheProbe::$invalidated);
    }

    public function testNothingIsInvalidatedWithoutSiteRoots() {
        AceRcOpcacheProbe::$roots = [];
        $this->assertSame(0, AceRcOpcacheProbe::invalidate_paths([$this->site('/wp-content/plugins/alpha')]));
    }

    /* Update parsing */

    public function testSinglePluginUpdate() {
        $this->assertSame([$this->site('/wp-content/plugins/alpha')], AceRcOpcacheProbe::paths_from_hook_extra(['type' => 'plugin', 'action' => 'update', 'plugin' => 'alpha/alpha.php']));
        $this->assertSame([$this->site('/wp-content/plugins/single.php')], AceRcOpcacheProbe::paths_from_hook_extra(['type' => 'plugin', 'plugin' => 'single.php']));
    }

    public function testBulkPluginUpdate() {
        $paths = AceRcOpcacheProbe::paths_from_hook_extra(['type' => 'plugin', 'action' => 'update', 'bulk' => true, 'plugins' => ['alpha/alpha.php', 'beta/beta.php', '../evil/x.php', 42]]);
        $this->assertSame([$this->site('/wp-content/plugins/alpha'), $this->site('/wp-content/plugins/beta')], $paths);
    }

    public function testThemeUpdates() {
        $this->assertSame([$this->site('/wp-content/themes/child')], AceRcOpcacheProbe::paths_from_hook_extra(['type' => 'theme', 'theme' => 'child']));
        $this->assertSame([$this->site('/wp-content/themes/child'), $this->site('/wp-content/themes/parent')], AceRcOpcacheProbe::paths_from_hook_extra(['type' => 'theme', 'themes' => ['child', 'parent', '../up']]));
    }

    public function testCoreUpdateCoversRealCoreDirectoriesOnly() {
        $paths = AceRcOpcacheProbe::paths_from_hook_extra(['type' => 'core', 'action' => 'update']);
        $this->assertContains($this->site('/wp-admin'), $paths);
        $this->assertContains($this->site('/wp-includes'), $paths);
        $this->assertContains($this->site('/wp-load.php'), $paths);
        $this->assertNotContains($this->site('/wp-content'), $paths);

        // A linked-in shared copy of WordPress is left alone.
        unlink($this->site('/wp-includes/load.php'));
        rmdir($this->site('/wp-includes'));
        symlink($this->dir . '/shared/wp-includes', $this->site('/wp-includes'));
        $paths = AceRcOpcacheProbe::paths_from_hook_extra(['type' => 'core']);
        $this->assertNotContains($this->site('/wp-includes'), $paths);
        $this->assertContains($this->site('/wp-admin'), $paths);
    }

    public function testUnknownOrMalformedUpdatesGiveNoPaths() {
        $this->assertSame([], AceRcOpcacheProbe::paths_from_hook_extra(null));
        $this->assertSame([], AceRcOpcacheProbe::paths_from_hook_extra([]));
        $this->assertSame([], AceRcOpcacheProbe::paths_from_hook_extra(['type' => 'something']));
        $this->assertSame([], AceRcOpcacheProbe::paths_from_hook_extra(['type' => 'plugin', 'plugins' => 'alpha/alpha.php']));
    }

    public function testUpgraderHookInvalidatesOnlyWhatWasUpdated() {
        $count = AceRcOpcacheProbe::on_upgrader_complete(null, ['type' => 'plugin', 'plugins' => ['beta/beta.php']]);
        $this->assertSame(1, $count);
        $this->assertSame([$this->site('/wp-content/plugins/beta/beta.php')], AceRcOpcacheProbe::$invalidated);
        $this->assertSame(1, AceRcOpcacheProbe::$scheduled);
    }

    public function testUpgraderHookDoesNothingWhenTheSettingIsOff() {
        AceRcOpcacheProbe::$settings = ['enable_opcache_helpers' => 0];
        $this->assertSame(0, AceRcOpcacheProbe::on_upgrader_complete(null, ['type' => 'plugin', 'plugins' => ['beta/beta.php']]));
        $this->assertSame([], AceRcOpcacheProbe::$invalidated);
        $this->assertSame([], AceRcOpcacheProbe::$remote);
        $this->assertSame(0, AceRcOpcacheProbe::$scheduled);
    }

    public function testUpgraderHookOnTheCommandLineAsksTheWebServer() {
        AceRcOpcacheProbe::$cli = true;
        $this->assertSame(7, AceRcOpcacheProbe::on_upgrader_complete(null, ['type' => 'theme', 'theme' => 'child']));
        $this->assertSame([], AceRcOpcacheProbe::$invalidated);
        $this->assertSame('invalidate', AceRcOpcacheProbe::$remote[0][0]);
        $this->assertSame([$this->site('/wp-content/themes/child')], AceRcOpcacheProbe::$remote[0][1]['paths']);
    }

    /* Signed requests */

    public function testSignatureIsAcceptedWithinItsLife() {
        $expires = AceRcOpcacheProbe::$now + 60;
        $signature = AceRcOpcacheProbe::sign_request('flush', $expires);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $signature);
        $this->assertTrue(AceRcOpcacheProbe::verify_request('flush', $expires, $signature));
        $this->assertTrue(AceRcOpcacheProbe::verify_request('flush', (string) $expires, $signature));
    }

    public function testSignatureIsBoundToActionExpiryPayloadAndSecret() {
        $expires = AceRcOpcacheProbe::$now + 30;
        $signature = AceRcOpcacheProbe::sign_request('status', $expires, '{"a":1}');
        $this->assertTrue(AceRcOpcacheProbe::verify_request('status', $expires, $signature, '{"a":1}'));
        $this->assertFalse(AceRcOpcacheProbe::verify_request('flush', $expires, $signature, '{"a":1}'));
        $this->assertFalse(AceRcOpcacheProbe::verify_request('status', $expires + 1, $signature, '{"a":1}'));
        $this->assertFalse(AceRcOpcacheProbe::verify_request('status', $expires, $signature, '{"a":2}'));
        $this->assertFalse(AceRcOpcacheProbe::verify_request('status', $expires, '', '{"a":1}'));
        $this->assertFalse(AceRcOpcacheProbe::verify_request('status', $expires, null, '{"a":1}'));
        $this->assertFalse(AceRcOpcacheProbe::verify_request('status', $expires, str_repeat('0', 64), '{"a":1}'));
        AceRcOpcacheProbe::$secret = 'another-secret';
        $this->assertFalse(AceRcOpcacheProbe::verify_request('status', $expires, $signature, '{"a":1}'));
    }

    public function testExpiredAndOverlongSignaturesAreRefused() {
        $expires = AceRcOpcacheProbe::$now + 60;
        $signature = AceRcOpcacheProbe::sign_request('warm', $expires);
        AceRcOpcacheProbe::$now += 61;
        $this->assertFalse(AceRcOpcacheProbe::verify_request('warm', $expires, $signature));

        AceRcOpcacheProbe::$now = 1700000000;
        $far = AceRcOpcacheProbe::$now + 3600;
        $this->assertFalse(AceRcOpcacheProbe::verify_request('warm', $far, AceRcOpcacheProbe::sign_request('warm', $far)));
    }

    public function testNoSecretMeansNoSignature() {
        AceRcOpcacheProbe::$secret = '';
        $this->assertSame('', AceRcOpcacheProbe::sign_request('flush', AceRcOpcacheProbe::$now + 60));
        $this->assertFalse(AceRcOpcacheProbe::verify_request('flush', AceRcOpcacheProbe::$now + 60, hash_hmac('sha256', 'x', '')));
    }

    /* Warm */

    public function testWarmListSkipsTestsModulesBigAndNonPhpFiles() {
        AceRcOpcacheProbe::$warm_roots = [$this->site('/wp-content/themes/child'), $this->site('/wp-content/plugins/alpha'), $this->site('/wp-content/plugins/single.php'), $this->site('/wp-content/plugins/missing')];
        $this->assertSame([
            $this->site('/wp-content/themes/child/functions.php'),
            $this->site('/wp-content/plugins/alpha/alpha.php'),
            $this->site('/wp-content/plugins/alpha/inc.php'),
            $this->site('/wp-content/plugins/alpha/vendor/lib/lib.php'),
            $this->site('/wp-content/plugins/single.php'),
        ], AceRcOpcacheProbe::warm_file_list());
    }

    public function testWarmListIsCapped() {
        AceRcOpcacheProbe::$warm_roots = [$this->site('/wp-content/plugins/alpha'), $this->site('/wp-content/plugins/beta')];
        AceRcOpcacheProbe::$max_files = 2;
        $this->assertCount(2, AceRcOpcacheProbe::warm_file_list());
    }

    public function testWarmBatchCompilesOnlyWhatIsNotCached() {
        AceRcOpcacheProbe::$warm_roots = [$this->site('/wp-content/plugins/alpha'), $this->site('/wp-content/plugins/beta')];
        AceRcOpcacheProbe::$cached = [$this->site('/wp-content/plugins/alpha/inc.php')];
        $first = AceRcOpcacheProbe::warm_batch(0, 2, 10000);
        $this->assertSame(['compiled' => 1, 'skipped' => 1, 'failed' => 0, 'next_offset' => 2, 'total' => 4, 'done' => false], $first);
        $second = AceRcOpcacheProbe::warm_batch($first['next_offset'], 100, 10000);
        $this->assertSame(2, $second['compiled']);
        $this->assertSame(4, $second['next_offset']);
        $this->assertTrue($second['done']);
        $this->assertNotContains($this->site('/wp-content/plugins/alpha/inc.php'), AceRcOpcacheProbe::$compiled);
        $this->assertCount(3, AceRcOpcacheProbe::$compiled);

        $past = AceRcOpcacheProbe::warm_batch(99);
        $this->assertTrue($past['done']);
        $this->assertSame(0, $past['compiled']);
    }

    public function testWarmBatchStopsAtTheTimeBudget() {
        AceRcOpcacheProbe::$warm_roots = [$this->site('/wp-content/plugins/alpha'), $this->site('/wp-content/plugins/beta')];
        $batch = AceRcOpcacheProbe::warm_batch(0, 100, 0);
        $this->assertSame(1, $batch['next_offset']);
        $this->assertFalse($batch['done']);
    }

    /* Health */

    private function status(array $over = []) {
        return array_replace_recursive([
            'opcache_enabled' => true,
            'cache_full' => false,
            'memory_usage' => ['used_memory' => 64 * 1048576, 'free_memory' => 60 * 1048576, 'wasted_memory' => 4 * 1048576],
            'interned_strings_usage' => ['buffer_size' => 8 * 1048576, 'used_memory' => 4 * 1048576, 'free_memory' => 4 * 1048576, 'number_of_strings' => 50000],
            'opcache_statistics' => ['num_cached_scripts' => 2000, 'num_cached_keys' => 3000, 'max_cached_keys' => 16229, 'hits' => 990000, 'misses' => 10000,
                'opcache_hit_rate' => 99.0, 'oom_restarts' => 0, 'hash_restarts' => 0, 'manual_restarts' => 0],
            'jit' => ['enabled' => false, 'on' => false, 'buffer_size' => 0],
        ], $over);
    }

    private function ini(array $over = []) {
        return array_merge(['opcache.enable' => '1', 'opcache.restrict_api' => '', 'opcache.validate_timestamps' => '1', 'opcache.revalidate_freq' => '2',
            'opcache.memory_consumption' => '128', 'opcache.max_accelerated_files' => '10000', 'opcache.interned_strings_buffer' => '8'], $over);
    }

    private function levels(array $health) { return array_column($health['advice'], 'level'); }

    private function messages(array $health) { return implode("\n", array_column($health['advice'], 'message')); }

    public function testHealthyCacheGetsGoodAdvice() {
        $health = OpcacheHelper::health($this->status(), $this->ini());
        $this->assertTrue($health['enabled']);
        $this->assertSame(50.0, $health['memory']['used_percent']);
        $this->assertSame(3.1, $health['memory']['wasted_percent']);
        $this->assertSame(16229, $health['scripts']['max']);
        $this->assertSame(2000, $health['scripts']['cached']);
        $this->assertSame(50.0, $health['interned']['percent']);
        $this->assertSame(99.0, $health['hit_rate']);
        $this->assertTrue($health['validate_timestamps']);
        $this->assertFalse($health['jit']['enabled']);
        $this->assertSame(['good'], $this->levels($health));
    }

    public function testFullMemoryIsCritical() {
        $health = OpcacheHelper::health($this->status(['cache_full' => true, 'memory_usage' => ['used_memory' => 127 * 1048576, 'free_memory' => 1048576, 'wasted_memory' => 0], 'opcache_statistics' => ['oom_restarts' => 3]]), $this->ini());
        $this->assertContains('critical', $this->levels($health));
        $this->assertStringContainsString('opcache.memory_consumption', $this->messages($health));
        $this->assertStringContainsString('256', $this->messages($health));
        $this->assertSame(3, $health['restarts']['oom']);
    }

    public function testLowFreeMemoryIsRecommended() {
        $health = OpcacheHelper::health($this->status(['memory_usage' => ['used_memory' => 115 * 1048576, 'free_memory' => 13 * 1048576, 'wasted_memory' => 0]]), $this->ini());
        $this->assertSame(['recommended'], $this->levels($health));
        $this->assertStringContainsString('opcache.memory_consumption', $this->messages($health));
    }

    public function testFileLimitReachedIsCritical() {
        $health = OpcacheHelper::health($this->status(['cache_full' => true, 'opcache_statistics' => ['num_cached_keys' => 16229]]), $this->ini());
        $this->assertSame(['critical'], $this->levels($health));
        $this->assertStringContainsString('opcache.max_accelerated_files', $this->messages($health));
        $this->assertStringNotContainsString('opcache.memory_consumption', $this->messages($health));

        $near = OpcacheHelper::health($this->status(['opcache_statistics' => ['num_cached_keys' => 15000]]), $this->ini());
        $this->assertSame(['recommended'], $this->levels($near));
        $this->assertStringContainsString('opcache.max_accelerated_files', $this->messages($near));
    }

    public function testWastedMemoryStringsAndHitRateAdvice() {
        $health = OpcacheHelper::health($this->status([
            'memory_usage' => ['used_memory' => 60 * 1048576, 'free_memory' => 40 * 1048576, 'wasted_memory' => 28 * 1048576],
            'interned_strings_usage' => ['used_memory' => 8 * 1048576 - 1000, 'free_memory' => 1000],
            'opcache_statistics' => ['opcache_hit_rate' => 71.234],
        ]), $this->ini());
        $this->assertSame(['recommended', 'recommended', 'recommended'], $this->levels($health));
        $messages = $this->messages($health);
        $this->assertStringContainsString('opcache.max_wasted_percentage', $messages);
        $this->assertStringContainsString('opcache.interned_strings_buffer', $messages);
        $this->assertStringContainsString('71.23', $messages);
    }

    public function testTimestampsOffNotesThatChangesNeedAFlush() {
        $health = OpcacheHelper::health($this->status(['jit' => ['enabled' => true, 'on' => true, 'buffer_size' => 1024]]), $this->ini(['opcache.validate_timestamps' => '0']));
        $this->assertFalse($health['validate_timestamps']);
        $this->assertTrue($health['needs_flush_after_changes']);
        $this->assertTrue($health['jit']['enabled']);
        $this->assertSame(['good', 'good'], $this->levels($health));
        $this->assertStringContainsString('flush', $this->messages($health));
    }

    public function testDisabledAndRestrictedCachesStillGiveAStructure() {
        $off = OpcacheHelper::health(['opcache_enabled' => false], $this->ini(['opcache.enable' => '0']));
        $this->assertFalse($off['enabled']);
        $this->assertFalse($off['restricted']);
        $this->assertSame(0, $off['memory']['total']);
        $this->assertSame(['recommended'], $this->levels($off));
        $this->assertStringContainsString('opcache.enable', $this->messages($off));

        $restricted = OpcacheHelper::health(false, $this->ini(['opcache.restrict_api' => '/srv/other']));
        $this->assertFalse($restricted['enabled']);
        $this->assertTrue($restricted['restricted']);
        $this->assertStringContainsString('opcache.restrict_api', $this->messages($restricted));

        $unreadable = OpcacheHelper::health(false, $this->ini());
        $this->assertFalse($unreadable['enabled']);
        $this->assertFalse($unreadable['restricted']);
        foreach (['memory', 'scripts', 'interned', 'restarts', 'jit', 'advice'] as $key) {
            $this->assertIsArray($unreadable[$key]);
        }
    }

    public function testLiveHealthNeverThrows() {
        $health = OpcacheHelper::health();
        $this->assertIsArray($health['advice']);
        $this->assertNotEmpty($health['advice']);
    }

    public function testSourceKeepsToTheRules() {
        $source = file_get_contents(dirname(__DIR__, 2) . '/includes/class-opcache-helper.php');
        $this->assertStringNotContainsString('opcache_reset', $source);
        $this->assertStringNotContainsString('error_log', $source);
        $this->assertStringContainsString("'permission_callback' => '__return_true'", $source);
        $this->assertStringContainsString('hash_equals', $source);
    }
}
