<?php
/**
 * 0.10.3 and 0.10.4: no fatal without phpredis, connection test before the cache is switched on, the off
 * switch, the outage marker, drop-in removal, 304 validators, bypass reasons and the default
 * theme's home page.
 *
 * @package AceMedia\RedisCache
 */

use PHPUnit\Framework\TestCase;
use AceMedia\RedisCache\AceRedisCache;
use AceMedia\RedisCache\DropinManager;
use AceMedia\RedisCache\Logger;
use AceMedia\RedisCache\OutageMarker;
use AceMedia\RedisCache\RedisConnection;

if (!defined('WP_CONTENT_DIR')) {
    define('WP_CONTENT_DIR', sys_get_temp_dir() . '/arc-test-content-' . getmypid());
}
if (!function_exists('wp_delete_file')) {
    function wp_delete_file($file) { if (is_file($file)) { unlink($file); } }
}

class Release0104Test extends TestCase {

    private static $root;

    public static function setUpBeforeClass(): void {
        self::$root = dirname(__DIR__, 2);
        if (!is_dir(WP_CONTENT_DIR)) {
            mkdir(WP_CONTENT_DIR, 0777, true);
        }
    }

    protected function tearDown(): void {
        foreach ((array) glob(WP_CONTENT_DIR . '/{.aceredis-outage-*,*.php}', GLOB_BRACE) as $file) {
            @unlink($file);
        }
    }

    /** A separate PHP process without the Redis extension, as on a host that lacks it. */
    private function run_without_phpredis($code) {
        $cmd = escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($code) . ' 2>&1';
        return (string) shell_exec($cmd);
    }

    // --- the fatal ---------------------------------------------------------------------------

    public function testNoConnectionAndNoFatalWithoutTheRedisExtension() {
        $code = 'define("ABSPATH", "/tmp/"); require ' . var_export(self::$root . '/includes/class-redis-connection.php', true) . ';'
            . '$c = new AceMedia\RedisCache\RedisConnection(["host" => "127.0.0.1", "port" => 6379, "password" => ""]);'
            . 'echo class_exists("Redis", false) ? "has-redis" : "no-redis", "|", var_export($c->get_connection(), true), "|", var_export($c->is_unavailable(), true), "|";'
            . '$p = AceMedia\RedisCache\RedisConnection::probe(["host" => "127.0.0.1", "port" => 6379]); echo $p["reason"];';
        $this->assertSame('no-redis|NULL|true|extension_missing', $this->run_without_phpredis($code));
    }

    public function testNoUnguardedRedisClassInThePlugin() {
        foreach (['includes/class-redis-connection.php', 'includes/class-api_handler.php'] as $file) {
            $source = file_get_contents(self::$root . '/' . $file);
            $this->assertGreaterThan(0, preg_match_all('/new \\\\Redis\(\)/', $source, $uses, PREG_OFFSET_CAPTURE), $file);
            foreach ($uses[0] as $use) {
                $before = substr($source, 0, $use[1]);
                $this->assertNotFalse(strpos($before, "class_exists('\\\\Redis', false)"), $file . ' creates a Redis client with no class_exists guard before it');
            }
        }
    }

    // --- #49 connection test -----------------------------------------------------------------

    public function testSaveIsNotTestedWhenTheCacheStaysOffOrNothingChanged() {
        $on = ['enabled' => 1, 'host' => '127.0.0.1', 'port' => 1, 'password' => '', 'enable_tls' => 0];
        $this->assertNull(RedisConnection::save_blocked_by([], ['enabled' => 0, 'host' => '127.0.0.1', 'port' => 1]));
        $this->assertNull(RedisConnection::save_blocked_by($on, $on + ['ttl_page' => 60]));
    }

    public function testSwitchingOnWithNothingAnsweringIsRefusedWithAPlainReason() {
        if (!class_exists('Redis', false)) {
            $this->markTestSkipped('Needs the Redis extension to reach the connection attempt.');
        }
        // Port 1 on loopback: nothing listens there, and no real Redis is contacted.
        $new = ['enabled' => 1, 'host' => '127.0.0.1', 'port' => 1, 'password' => '', 'enable_tls' => 0];
        $blocked = RedisConnection::save_blocked_by(['enabled' => 0] + $new, $new);
        $this->assertIsArray($blocked);
        $this->assertFalse($blocked['ok']);
        $this->assertContains($blocked['reason'], ['connection_refused', 'timeout']);
        $this->assertStringContainsString('127.0.0.1:1', $blocked['message']);
        // A change of address while the cache is on is tested too.
        $moved = RedisConnection::save_blocked_by(['enabled' => 1, 'host' => '10.0.0.1', 'port' => 6379], $new);
        $this->assertIsArray($moved);
    }

    public function testProbeNamesAMissingExtension() {
        $code = 'define("ABSPATH", "/tmp/"); require ' . var_export(self::$root . '/includes/class-redis-connection.php', true) . ';'
            . '$b = AceMedia\RedisCache\RedisConnection::save_blocked_by([], ["enabled" => 1, "host" => "127.0.0.1", "port" => 6379]); echo $b["reason"], "|", $b["message"];';
        $out = $this->run_without_phpredis($code);
        $this->assertStringStartsWith('extension_missing|', $out);
        $this->assertStringContainsString('PHP Redis extension', $out);
    }

    // --- #50 off switch ----------------------------------------------------------------------

    public function testDropinsStandAsideWhenSwitchedOff() {
        foreach (['object-cache.php', 'advanced-cache.php'] as $dropin) {
            $code = 'define("ABSPATH", "/tmp/"); define("ACEREDIS_DISABLED", true); $GLOBALS["wp_version"] = "7.1";'
                . '$_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["REQUEST_URI"] = "/";'
                . 'require ' . var_export(self::$root . '/assets/dropins/' . $dropin, true) . ';'
                . 'echo function_exists("wp_cache_init") || class_exists("WP_Object_Cache", false) || isset($aceredis_bypass) ? "ran" : "aside";';
            $this->assertSame('aside', $this->run_without_phpredis($code), $dropin);
        }
    }

    public function testObjectCacheDropinDeclaresItsCacheWhenNotSwitchedOff() {
        $code = 'define("ABSPATH", "/tmp/"); require ' . var_export(self::$root . '/assets/dropins/object-cache.php', true) . ';'
            . 'echo function_exists("wp_cache_init") ? "declared" : "missing";';
        $this->assertSame('declared', $this->run_without_phpredis($code));
    }

    // --- #51 outage marker -------------------------------------------------------------------

    public function testMissedWriteLeavesMarkersAndRecoveryFlushesOnce() {
        $this->assertFalse(OutageMarker::pending('page'));
        $noted = new ReflectionProperty(OutageMarker::class, 'noted');
        $noted->setAccessible(true);
        $noted->setValue(null, false);
        OutageMarker::note();
        $this->assertTrue(OutageMarker::pending('page'));
        $this->assertTrue(OutageMarker::pending('object'));

        // A flush that fails keeps the marker for the next request.
        $this->assertFalse(OutageMarker::recover('page', function () { return false; }));
        $this->assertTrue(OutageMarker::pending('page'));

        $flushes = 0;
        $flush = function () use (&$flushes) { $flushes++; return true; };
        $this->assertTrue(OutageMarker::recover('page', $flush));
        $this->assertFalse(OutageMarker::recover('page', $flush));
        $this->assertSame(1, $flushes);
        $this->assertFalse(OutageMarker::pending('page'));

        OutageMarker::clear();
        $this->assertFalse(OutageMarker::pending('object'));
        $this->assertSame([], (array) glob(WP_CONTENT_DIR . '/.aceredis-outage-*'));
    }

    public function testDropinsUseTheSameMarkerFiles() {
        $object = file_get_contents(self::$root . '/assets/dropins/object-cache.php');
        $advanced = file_get_contents(self::$root . '/assets/dropins/advanced-cache.php');
        $this->assertStringContainsString("'/.aceredis-outage-' . \$layer", $object);
        $this->assertStringContainsString("'/.aceredis-outage-page'", $advanced);
        $this->assertSame(WP_CONTENT_DIR . '/.aceredis-outage-page', OutageMarker::path('page'));
    }

    // --- #52 drop-in removal -----------------------------------------------------------------

    public function testOnlyOurOwnDropinsAreRemoved() {
        $source = self::$root . '/assets/dropins/object-cache.php';
        $ours = WP_CONTENT_DIR . '/object-cache.php';
        copy($source, $ours);
        $this->assertTrue(DropinManager::manage($source, $ours, 'Ace Redis Cache Drop-In', false));
        $this->assertFileDoesNotExist($ours);

        file_put_contents($ours, "<?php // another plugin's object cache\n");
        $this->assertFalse(DropinManager::manage($source, $ours, 'Ace Redis Cache Drop-In', false));
        $this->assertFileExists($ours);
    }

    // --- #53 conditional requests ------------------------------------------------------------

    public function testValidatorMatchesTheDropinRecipe() {
        $key = 'page_cache:/:http:desktop:example.com:v0:p3';
        $etag = AceRedisCache::page_etag($key, 1764460800);
        $this->assertSame('W/"arc-1764460800-' . substr(md5($key), 0, 12) . '"', $etag);
        $dropin = file_get_contents(self::$root . '/assets/dropins/advanced-cache.php');
        $this->assertStringContainsString("'W/\"arc-' . \$stored_at . '-' . substr(md5(\$core_key), 0, 12) . '\"'", $dropin);
    }

    public function testConditionalRequests() {
        $etag = AceRedisCache::page_etag('k', 1000);
        $this->assertTrue(AceRedisCache::conditional_request_matches($etag, 1000, $etag, ''));
        $this->assertTrue(AceRedisCache::conditional_request_matches($etag, 1000, '"other", ' . substr($etag, 2), ''));
        $this->assertTrue(AceRedisCache::conditional_request_matches($etag, 1000, '*', ''));
        $this->assertFalse(AceRedisCache::conditional_request_matches($etag, 1000, AceRedisCache::page_etag('k', 999), ''));
        // If-None-Match decides when both are sent.
        $this->assertFalse(AceRedisCache::conditional_request_matches($etag, 1000, '"other"', gmdate('D, d M Y H:i:s', 2000) . ' GMT'));
        $this->assertTrue(AceRedisCache::conditional_request_matches($etag, 1000, '', gmdate('D, d M Y H:i:s', 1000) . ' GMT'));
        $this->assertFalse(AceRedisCache::conditional_request_matches($etag, 1000, '', gmdate('D, d M Y H:i:s', 999) . ' GMT'));
        $this->assertFalse(AceRedisCache::conditional_request_matches($etag, 1000, '', 'not a date'));
        $this->assertFalse(AceRedisCache::conditional_request_matches($etag, 1000, '', ''));
    }

    // --- #54 bypass reason -------------------------------------------------------------------

    public function testCacheStatusValue() {
        $this->assertSame('BYPASS; reason=logged_in', AceRedisCache::cache_status_value('BYPASS', 'logged_in'));
        $this->assertSame('MISS; reason=empty_main', AceRedisCache::cache_status_value('MISS', 'empty_main'));
        $this->assertSame('MISS', AceRedisCache::cache_status_value('MISS', ''));
        $this->assertSame('BYPASS', AceRedisCache::cache_status_value('BYPASS', 'logged_in', false));
        $this->assertSame('BYPASS; reason=my_site_rule', AceRedisCache::cache_status_value('BYPASS', 'My site: rule'));
    }

    public function testEveryReasonTheCodeSendsIsListedInTheReadme() {
        $readme = file_get_contents(self::$root . '/readme.txt');
        $sources = file_get_contents(self::$root . '/includes/class-ace-redis-cache.php') . file_get_contents(self::$root . '/assets/dropins/advanced-cache.php');
        preg_match_all("/(?:bypass_reason = |send_cache_status\\('BYPASS', |aceredis_bypass\\(|miss_reason = |return )'([a-z0-9_]+)'/", $sources, $found);
        $reasons = array_unique(array_merge($found[1], ['empty_main', 'first_view', 'redis_unavailable']));
        $ignore = ['main', 'body', 'hit', 'miss', 'full', 'blocks', 'desktop', 'mobile'];
        foreach ($reasons as $reason) {
            if (in_array($reason, $ignore, true) || strpos($reason, '_') === false && !in_array($reason, ['cookie', 'method', 'crawler', 'preview', 'warming'], true)) {
                continue;
            }
            if (!preg_match('/^(logged_in|cookie|query_string|excluded_path|method|crawler|preview|private_response|donotcachepage|warming|redis_unavailable|outage_recovery|first_view|empty_main|empty_body|is_404|status_not_200|is_search|is_feed|protected_post|host_mismatch|ip_host|local_dev_asset_reference)$/', $reason)) {
                continue; // Not a cache reason (another function's return value).
            }
            $this->assertStringContainsString('`' . $reason . '`', $readme, $reason . ' is not listed in readme.txt');
        }
    }

    // --- #55 default theme -------------------------------------------------------------------

    public function testDefaultThemeHomePageIsARealPage() {
        $html = file_get_contents(dirname(__DIR__) . '/fixtures/default-theme-home.html');
        $this->assertStringContainsString('Hello world!', $html);
        $this->assertTrue(AceRedisCache::main_is_substantive($html));
    }

    public function testGuardStillRefusesAMainThatDidNotRender() {
        $shell = function ($inner, $class = 'ace-shell__main') {
            return '<!doctype html><html><body><header>Site name and navigation links</header><main class="' . $class . '">' . $inner . '</main></body></html>';
        };
        $spinner = '<div class="loading" aria-busy="true"></div><script type="application/json">{"pad":"' . str_repeat('x', 2000) . '"}</script>';
        $this->assertFalse(AceRedisCache::main_is_substantive($shell($spinner)));
        $this->assertFalse(AceRedisCache::main_is_substantive($shell($spinner, 'wp-block-group')));
        $this->assertFalse(AceRedisCache::main_is_substantive($shell('<div>Loading the page, please wait a moment or two.</div>', 'wp-block-group')));
        $this->assertFalse(AceRedisCache::main_is_substantive($shell('<h1></h1><p> </p>', 'wp-block-group')));
        $this->assertFalse(AceRedisCache::main_is_substantive('<!doctype html><html><body><div>Fatal error: Uncaught Error in a half-booted tree.</div></body></html>'));
        $this->assertFalse(AceRedisCache::main_is_substantive('no document at all'));
        // A site's own marked-up shell is still held to the full figure.
        $short = '<article><h1>Hello world!</h1><p>Welcome to WordPress. This is your first post.</p></article>';
        $this->assertFalse(AceRedisCache::main_is_substantive($shell($short)));
        $this->assertTrue(AceRedisCache::main_is_substantive($shell($short, 'wp-block-group')));
        $this->assertTrue(AceRedisCache::main_is_substantive($shell('<article><p>' . str_repeat('Plenty of reading matter here. ', 20) . '</p></article>')));
    }

    // --- #56 trace lines ---------------------------------------------------------------------

    public function testTraceLinesStayOutOfTheLogUnlessAskedFor() {
        $log = tempnam(sys_get_temp_dir(), 'arc-log-');
        $previous = ini_set('error_log', $log);
        $this->assertFalse(Logger::tracing());
        Logger::trace('Ace-Redis-Cache: option read transient=0 (trace_option_read)');
        Logger::problem('Ace Redis Cache: page-cache read unavailable');
        ini_set('error_log', (string) $previous);
        $written = (string) file_get_contents($log);
        unlink($log);
        $this->assertStringNotContainsString('trace_option_read', $written);
        $this->assertStringContainsString('page-cache read unavailable', $written);
    }

    public function testNoStrayErrorLogCalls() {
        $files = array_merge(glob(self::$root . '/includes/*.php'), glob(self::$root . '/admin/*.php'), [self::$root . '/ace-redis-cache.php']);
        foreach ($files as $file) {
            if (basename($file) === 'class-logger.php') {
                continue;
            }
            $this->assertSame(0, preg_match('/(?<![\w>:])error_log\(/', file_get_contents($file)), basename($file) . ' calls error_log() directly');
        }
    }
}
