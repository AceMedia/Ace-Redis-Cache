<?php
/**
 * Redis Sentinel support: address parsing, settings, primary lookup and the copies of the
 * lookup carried by the two drop-ins.
 *
 * @package AceMedia\RedisCache
 */

use PHPUnit\Framework\TestCase;
use AceMedia\RedisCache\Sentinel;
use AceMedia\RedisCache\RedisConnection;

class SentinelTest extends TestCase {

    private static $root;

    public static function setUpBeforeClass(): void {
        self::$root = dirname(__DIR__, 2);
    }

    /** Run a snippet in a clean PHP process with a stand-in Redis class. */
    private function run_with_fake_redis($body) {
        $fake = 'class Redis { public static $up = []; public static $answers = []; public static $asked = []; private $at;'
            . ' public function connect($h, $p, $t = 0, $pid = null, $ri = 0, $rt = 0) { $this->at = $h . ":" . $p; self::$asked[] = $this->at; return in_array($this->at, self::$up, true); }'
            . ' public function auth($a) { return true; }'
            . ' public function rawCommand(...$a) { return self::$answers[$this->at] ?? false; }'
            . ' public function close() { return true; } }';
        $code = 'define("ABSPATH", "/tmp/"); ' . $fake . ' require ' . var_export(self::$root . '/includes/class-sentinel.php', true) . '; ' . $body;
        return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($code) . ' 2>&1');
    }

    public function testAddressesAreParsedAndCleaned() {
        $this->assertSame(['10.0.0.1:26379', '10.0.0.2:26380'], Sentinel::parse("10.0.0.1\n10.0.0.2:26380"));
        $this->assertSame(['sentinel-a.internal:26379', 'sentinel-b.internal:26379'], Sentinel::parse('Sentinel-A.internal, sentinel-b.internal:26379 ; sentinel-a.internal'));
        $this->assertSame(['[::1]:26379'], Sentinel::parse('[::1]'));
        $this->assertSame([], Sentinel::parse("not!a!host\nhost:99999\nhost:0\nhttp://host:1"));
        $this->assertSame([], Sentinel::parse(null));
        $this->assertCount(10, Sentinel::parse(implode("\n", array_map(function ($n) { return 'h' . $n; }, range(1, 15)))));
    }

    public function testSettingsAreSanitisedAndMissingFieldsKeepTheirValue() {
        $clean = Sentinel::sanitize(['sentinel_hosts' => "10.0.0.1\n\nbad!host", 'sentinel_service' => 'my master!']);
        $this->assertSame(['sentinel_hosts' => '10.0.0.1:26379', 'sentinel_service' => 'mymaster'], $clean);
        // A field a constant has taken over is not submitted: the stored value stays.
        $kept = Sentinel::sanitize([], ['sentinel_hosts' => '10.0.0.9:26379', 'sentinel_service' => 'cache']);
        $this->assertSame(['sentinel_hosts' => '10.0.0.9:26379', 'sentinel_service' => 'cache'], $kept);
        $this->assertSame(['sentinel_hosts' => '', 'sentinel_service' => ''], Sentinel::defaults());
    }

    public function testSentinelNeedsBothAnAddressAndAServiceName() {
        $this->assertNull(Sentinel::config([]));
        $this->assertNull(Sentinel::config(['sentinel_hosts' => '10.0.0.1']));
        $this->assertNull(Sentinel::config(['sentinel_service' => 'cache']));
        $config = Sentinel::config(['sentinel_hosts' => '10.0.0.1, 10.0.0.2', 'sentinel_service' => 'cache']);
        $this->assertSame(['10.0.0.1:26379', '10.0.0.2:26379'], $config['sentinels']);
        $this->assertSame('cache', $config['service']);
        $this->assertNull(Sentinel::endpoint([]), 'Not configured means null, so callers use the host and port.');
    }

    public function testConstantsWinOverSettings() {
        $out = $this->run_with_fake_redis('define("ACEREDIS_SENTINELS", "10.1.1.1:26379,10.1.1.2"); define("ACEREDIS_SENTINEL_SERVICE", "fromconfig"); define("ACEREDIS_SENTINEL_PASSWORD", "s3cret");'
            . '$c = AceMedia\RedisCache\Sentinel::config(["sentinel_hosts" => "10.9.9.9", "sentinel_service" => "fromsettings"]);'
            . 'echo implode(",", $c["sentinels"]), "|", $c["service"], "|", $c["password"], "|", AceMedia\RedisCache\Sentinel::overridden_by("sentinel_hosts"), "|", implode(" ", AceMedia\RedisCache\Sentinel::dropin_constants_hint([]));');
        $this->assertSame('10.1.1.1:26379,10.1.1.2:26379|fromconfig|s3cret|ACEREDIS_SENTINELS|', $out);
    }

    public function testTheFirstSentinelThatAnswersNamesThePrimary() {
        $out = $this->run_with_fake_redis('Redis::$up = ["10.0.0.2:26379", "10.0.0.3:26379"]; Redis::$answers = ["10.0.0.2:26379" => ["10.0.5.5", "6380"], "10.0.0.3:26379" => ["10.0.5.6", "6381"]];'
            . '$p = AceMedia\RedisCache\Sentinel::primary(["10.0.0.1:26379", "10.0.0.2:26379", "10.0.0.3:26379"], "cache");'
            . 'echo json_encode($p), "|", implode(",", Redis::$asked);');
        $this->assertSame('["10.0.5.5",6380]|10.0.0.1:26379,10.0.0.2:26379', $out);
    }

    public function testASentinelThatDoesNotKnowTheServiceIsSkipped() {
        $out = $this->run_with_fake_redis('Redis::$up = ["10.0.0.1:26379", "10.0.0.2:26379"]; Redis::$answers = ["10.0.0.1:26379" => null, "10.0.0.2:26379" => ["10.0.5.6", "6381"]];'
            . 'echo json_encode(AceMedia\RedisCache\Sentinel::primary(["10.0.0.1:26379", "10.0.0.2:26379"], "cache"));');
        $this->assertSame('["10.0.5.6",6381]', $out);
    }

    public function testNoPrimaryMeansNoConnectionNotTheConfiguredHost() {
        $out = $this->run_with_fake_redis('$s = ["sentinel_hosts" => "10.0.0.1", "sentinel_service" => "cache", "host" => "127.0.0.1", "port" => 6379];'
            . 'echo var_export(AceMedia\RedisCache\Sentinel::endpoint($s), true), "|";'
            . 'Redis::$up = ["10.0.0.1:26379"]; Redis::$answers = ["10.0.0.1:26379" => ["10.0.5.5", "6380"]];'
            . 'echo var_export(AceMedia\RedisCache\Sentinel::endpoint($s), true), "|", json_encode(AceMedia\RedisCache\Sentinel::endpoint($s, true));');
        // The first answer is remembered for the request; a refresh asks again.
        $this->assertSame('false|false|{"host":"10.0.5.5","port":6380}', $out);
    }

    public function testTheDropinsCarryTheSameLookupCode() {
        $extract = function ($file, $marker) {
            $source = file_get_contents(self::$root . '/' . $file);
            $this->assertSame(1, preg_match('#// aceredis-sentinel-' . $marker . ':start\n(.*?)// aceredis-sentinel-' . $marker . ':end#s', $source, $m), $file . ' has no ' . $marker . ' block');
            return preg_replace('/^\s+/m', '', $m[1]);
        };
        foreach (['parse', 'primary'] as $marker) {
            $plugin = $extract('includes/class-sentinel.php', $marker);
            $this->assertSame($plugin, $extract('assets/dropins/object-cache.php', $marker), 'object-cache.php ' . $marker . ' differs from the plugin');
            $this->assertSame($plugin, $extract('assets/dropins/advanced-cache.php', $marker), 'advanced-cache.php ' . $marker . ' differs from the plugin');
        }
    }

    public function testDropinFunctionsWorkWithoutThePlugin() {
        foreach (['object-cache.php', 'advanced-cache.php'] as $dropin) {
            $source = file_get_contents(self::$root . '/assets/dropins/' . $dropin);
            $this->assertSame(1, preg_match('#if \(!function_exists\(\'aceredis_sentinel_list\'\)\) \{.*?\n\}\n\nif \(!function_exists\(\'aceredis_sentinel_primary\'\)\) \{.*?\n\}\n#s', $source, $m), $dropin);
            $code = 'class Redis { public function connect(...$a) { return $a[1] === 26380; } public function auth($a) { return true; } public function rawCommand(...$a) { return ["10.0.5.7", "6390"]; } public function close() {} } '
                . $m[0] . ' echo json_encode(aceredis_sentinel_list("a:26379, b:26380")), "|", json_encode(aceredis_sentinel_primary(aceredis_sentinel_list("a:26379, b:26380"), "cache"));';
            $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($code) . ' 2>&1');
            $this->assertSame('["a:26379","b:26380"]|["10.0.5.7",6390]', $out, $dropin);
        }
    }

    public function testChangingTheSentinelsIsTestedBeforeItIsSaved() {
        if (!class_exists('Redis', false)) {
            $this->markTestSkipped('Needs the Redis extension to reach the connection attempt.');
        }
        $old = ['enabled' => 1, 'host' => '127.0.0.1', 'port' => 6379];
        // Port 1 on loopback: nothing listens there, and no real server is contacted.
        $new = $old + ['sentinel_hosts' => '127.0.0.1:1', 'sentinel_service' => 'cache'];
        $blocked = RedisConnection::save_blocked_by($old, $new);
        $this->assertIsArray($blocked);
        $this->assertSame('sentinel', $blocked['reason']);
        $this->assertStringContainsString('cache', $blocked['message']);
    }
}
