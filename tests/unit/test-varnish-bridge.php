<?php
/**
 * Varnish bridge ban regex tests
 *
 * @package AceMedia\RedisCache
 */

use PHPUnit\Framework\TestCase;
use AceMedia\RedisCache\VarnishBridge;

if (!function_exists('apply_filters')) {
    function apply_filters($hook_name, $value) {
        return $value;
    }
}
if (!function_exists('add_action')) {
    function add_action() {
    }
}
if (!function_exists('__')) {
    function __($text, $domain = 'default') {
        return $text;
    }
}

class VarnishBridgeTest extends TestCase {

    private function pathMatches($path, $url) {
        return (bool) preg_match('#' . str_replace('#', '\#', VarnishBridge::path_regex($path)) . '#', $url);
    }

    public function testPathRegexMatchesPageWithAndWithoutSlashOrQuery() {
        foreach (['/events/foo/', '/events/foo', '/events/foo/?utm=1', '/events/foo?x=y'] as $url) {
            $this->assertTrue($this->pathMatches('/events/foo/', $url), $url);
        }
    }

    public function testPathRegexDoesNotMatchOtherPages() {
        foreach (['/events/foo-bar/', '/events/foo/child/', '/x/events/foo/'] as $url) {
            $this->assertFalse($this->pathMatches('/events/foo/', $url), $url);
        }
    }

    public function testHomeOnlyMatchesHome() {
        $this->assertTrue($this->pathMatches('/', '/'));
        $this->assertTrue($this->pathMatches('/', '/?s=x'));
        $this->assertFalse($this->pathMatches('/', '/about/'));
    }

    public function testRegexCharactersInPathAreEscaped() {
        $this->assertTrue($this->pathMatches('/a.b+c/', '/a.b+c/'));
        $this->assertFalse($this->pathMatches('/a.b+c/', '/axbbc/'));
    }

    public function testARefreshedRequestUriBansThatPageAndItsQueryVariants() {
        // refreshed() bans by the path of the request it was given.
        foreach (['/whats-on/?v=1', '/whats-on'] as $uri) {
            $this->assertSame(VarnishBridge::path_regex('/whats-on/'), VarnishBridge::path_regex($uri), $uri);
        }
        $this->assertTrue($this->pathMatches('/whats-on/?v=1', '/whats-on/'));
        $this->assertFalse($this->pathMatches('/whats-on/?v=1', '/whats-on/tonight/'));
    }

    public function testARefreshWithNoUsablePathBansNothing() {
        $this->assertFalse(VarnishBridge::refreshed(''));
        $this->assertFalse(VarnishBridge::refreshed("/a\r\nX: y"));
    }

    public function testUnsafePathsAreRejected() {
        $this->assertNull(VarnishBridge::path_regex("/a b/"));
        $this->assertNull(VarnishBridge::path_regex("/a\r\nX: y"));
        $this->assertNull(VarnishBridge::path_regex(''));
    }

    /* ----- Settings, servers, sending, status and the test button ----- */

    /** @var array<int,array{0:string,1:?string}> Every call the fake transport received. */
    private $calls = [];

    private function setStatic($name, $value) {
        $property = new ReflectionProperty(VarnishBridge::class, $name);
        $property->setAccessible(true);
        $property->setValue(null, $value);
    }

    private function getStatic($name) {
        $property = new ReflectionProperty(VarnishBridge::class, $name);
        $property->setAccessible(true);
        return $property->getValue();
    }

    /**
     * Fresh bridge with an in-memory store, no constants and a fake transport.
     *
     * @param array $answers server => ['error' => ..., 'status_line' => ...]; others answer 200.
     */
    private function arrange(array $settings = [], array $constants = [], array $answers = []) {
        $this->calls = [];
        foreach (['pending' => [], 'failed' => [], 'round' => [], 'persisted' => false, 'persist_hooked' => false, 'available' => null, 'memory' => [], 'constants' => $constants] as $name => $value) {
            $this->setStatic($name, $value);
        }
        $this->setStatic('transport', function ($server, $payload) use ($answers) {
            $this->calls[] = [$server['key'], $payload];
            return isset($answers[$server['key']]) ? $answers[$server['key']] : ['status_line' => "HTTP/1.1 200 Banned\r\n"];
        });
        VarnishBridge::configure($settings);
    }

    protected function tearDown(): void {
        foreach (['transport' => null, 'memory' => null, 'constants' => null, 'available' => null, 'pending' => [], 'failed' => [], 'round' => [], 'persisted' => false] as $name => $value) {
            $this->setStatic($name, $value);
        }
        VarnishBridge::configure([]);
    }

    private function serversCalled() {
        return array_values(array_unique(array_map(function ($call) {
            return $call[0];
        }, array_filter($this->calls, function ($call) {
            return $call[1] !== null;
        }))));
    }

    public function testServerLinesAreValidatedAndNormalised() {
        $parsed = VarnishBridge::parse_servers("10.0.0.1:6081\n  Cache.Internal:80 \nvarnish\n[::1]:6082\nhttp://bad:80\n10.0.0.1:0\n10.0.0.1:70000\n999.1.1.1:80\nbad host:80x\n-bad-.example:80\n10.0.0.1:6081");
        $this->assertSame(['10.0.0.1:6081', 'cache.internal:80', 'varnish:6081', '[::1]:6082'], $parsed);
    }

    public function testServerListIsCappedAtTen() {
        $lines = [];
        for ($i = 1; $i <= 14; $i++) {
            $lines[] = '10.0.0.' . $i . ':6081';
        }
        $this->assertCount(10, VarnishBridge::parse_servers(implode("\n", $lines)));
    }

    public function testSanitiseReturnsOnlyTheKeysItWasGiven() {
        $this->arrange();
        $this->assertSame(
            ['varnish_mode' => 'on', 'varnish_servers' => "10.0.0.1:6081\n10.0.0.2:6081"],
            VarnishBridge::sanitize_settings(['varnish_mode' => 'ON', 'varnish_servers' => "10.0.0.1:6081\r\njunk!\r\n10.0.0.2", 'host' => 'x'])
        );
        $this->assertSame(['varnish_mode' => 'auto'], VarnishBridge::sanitize_settings(['varnish_mode' => 'sideways']));
        $this->assertSame([], VarnishBridge::sanitize_settings(['host' => 'x']));
        $this->assertSame(['varnish_mode' => 'auto', 'varnish_servers' => ''], VarnishBridge::default_settings());
    }

    public function testSavingSettingsForgetsTheRememberedDetection() {
        $this->arrange();
        $this->setStatic('memory', ['aceredis_varnish_present' => 'no']);
        VarnishBridge::sanitize_settings(['varnish_servers' => '10.0.0.1:6081']);
        $this->assertSame([], $this->getStatic('memory'));
    }

    public function testNoSettingsMeansAutomaticOnTheDefaultAddress() {
        $this->arrange();
        $status = VarnishBridge::status();
        $this->assertSame('auto', $status['mode']);
        $this->assertSame(['127.0.0.1:6081'], $status['servers']);
        $this->assertFalse($status['constants']['any']);
        $this->assertNull($status['detected']);
    }

    public function testConstantsWinOverSettings() {
        $this->arrange(
            ['varnish_mode' => 'off', 'varnish_servers' => '10.0.0.1:6081'],
            ['ACEREDIS_VARNISH' => true, 'ACEREDIS_VARNISH_HOST' => '10.9.9.1:6081, 10.9.9.2:8080']
        );
        $status = VarnishBridge::status();
        $this->assertSame('on', $status['mode']);
        $this->assertSame('off', $status['mode_setting']);
        $this->assertSame(['10.9.9.1:6081', '10.9.9.2:8080'], $status['servers']);
        $this->assertSame(['any' => true, 'mode' => true, 'servers' => true], $status['constants']);

        $this->assertTrue(VarnishBridge::refreshed('/news/'));
        $this->assertSame(['10.9.9.1:6081', '10.9.9.2:8080'], $this->serversCalled());
    }

    public function testConstantCanSwitchOffWhatTheSettingsSwitchOn() {
        $this->arrange(['varnish_mode' => 'on'], ['ACEREDIS_VARNISH' => false]);
        $this->assertFalse(VarnishBridge::refreshed('/news/'));
        $this->assertFalse(VarnishBridge::flush());
        $this->assertSame([], $this->calls);
    }

    public function testAHostConstantWithoutAPortKeepsTheDefaultPort() {
        $this->arrange([], ['ACEREDIS_VARNISH_HOST' => '10.9.9.1']);
        $this->assertSame(['10.9.9.1:6081'], VarnishBridge::server_list());
    }

    public function testEveryServerReceivesEveryPurgeAsARawTarget() {
        $this->arrange(['varnish_mode' => 'on', 'varnish_servers' => "10.0.0.1:6081\n10.0.0.2:6081\n10.0.0.3:6081"]);
        VarnishBridge::on_paths_invalidated(['/a/', '/b/']);
        VarnishBridge::send_pending();

        $this->assertSame(['10.0.0.1:6081', '10.0.0.2:6081', '10.0.0.3:6081'], $this->serversCalled());
        // Three servers, two host names (bare and www), two paths.
        $this->assertCount(12, $this->calls);
        $this->assertStringStartsWith('PURGE ^/a/?(\?.*)?$ HTTP/1.1' . "\r\nHost: example.com\r\n", $this->calls[0][1]);
    }

    public function testASiteBanReplacesQueuedPaths() {
        $this->arrange(['varnish_mode' => 'on']);
        VarnishBridge::on_paths_invalidated(['/a/']);
        VarnishBridge::ban_site();
        VarnishBridge::send_pending();
        $this->assertCount(2, $this->calls);
        $this->assertStringStartsWith('PURGE . HTTP/1.1', $this->calls[0][1]);
        $this->assertSame('site', VarnishBridge::status()['last']['127.0.0.1:6081']['kind']);
    }

    public function testADeadServerIsTriedOnceAndDoesNotStopTheOthers() {
        $this->arrange(
            ['varnish_mode' => 'on', 'varnish_servers' => "10.0.0.1:6081\n10.0.0.2:6081"],
            [],
            ['10.0.0.1:6081' => ['error' => 'timeout']]
        );
        VarnishBridge::on_paths_invalidated(['/a/', '/b/', '/c/']);
        VarnishBridge::send_pending();

        $perServer = array_count_values(array_column($this->calls, 0));
        $this->assertSame(1, $perServer['10.0.0.1:6081']);
        $this->assertSame(6, $perServer['10.0.0.2:6081']);

        $last = VarnishBridge::status()['last'];
        $this->assertFalse($last['10.0.0.1:6081']['ok']);
        $this->assertSame('timeout', $last['10.0.0.1:6081']['reason']);
        $this->assertSame(5, $last['10.0.0.1:6081']['skipped']);
        $this->assertTrue($last['10.0.0.2:6081']['ok']);
        $this->assertSame(6, $last['10.0.0.2:6081']['accepted']);
    }

    public function testAutomaticModeSendsOnlyWhenAServerIsListening() {
        $this->arrange([], [], ['127.0.0.1:6081' => ['error' => 'no_listener']]);
        $this->assertFalse(VarnishBridge::refreshed('/news/'));
        $this->assertSame([['127.0.0.1:6081', null]], $this->calls, 'Only the connection check, no purge');
        $this->assertSame('no', $this->getStatic('memory')['aceredis_varnish_present']);

        $this->arrange();
        $this->assertTrue(VarnishBridge::refreshed('/news/'));
        $this->assertSame('yes', $this->getStatic('memory')['aceredis_varnish_present']);
        $this->assertSame(['127.0.0.1:6081'], $this->serversCalled());
    }

    public function testStatusIsStoredOncePerRequestWithWhatWasSent() {
        $this->arrange(['varnish_mode' => 'on', 'varnish_servers' => "10.0.0.1:6081\n10.0.0.2:6081"], [], [
            '10.0.0.2:6081' => ['status_line' => "HTTP/1.1 405 Method Not Allowed\r\n"],
        ]);
        VarnishBridge::refreshed('/news/');
        $stored = $this->getStatic('memory')['aceredis_varnish_status']['servers'];

        $this->assertSame('path', $stored['10.0.0.1:6081']['kind']);
        $this->assertTrue($stored['10.0.0.1:6081']['ok']);
        $this->assertSame('HTTP/1.1 200 Banned', $stored['10.0.0.1:6081']['status_line']);
        $this->assertEqualsWithDelta(time(), $stored['10.0.0.1:6081']['time'], 2);
        $this->assertFalse($stored['10.0.0.2:6081']['ok']);
        $this->assertSame('refused', $stored['10.0.0.2:6081']['reason']);
        $this->assertSame('HTTP/1.1 405 Method Not Allowed', $stored['10.0.0.2:6081']['status_line']);

        // A second send in the same request does not write again.
        $memory = $this->getStatic('memory');
        $memory['aceredis_varnish_status'] = 'untouched';
        $this->setStatic('memory', $memory);
        VarnishBridge::refreshed('/other/');
        $this->assertSame('untouched', $this->getStatic('memory')['aceredis_varnish_status']);
    }

    public function testStatusReportsStoredResultsFromAnEarlierRequest() {
        $this->arrange(['varnish_mode' => 'on']);
        $this->setStatic('memory', ['aceredis_varnish_status' => ['servers' => [
            '127.0.0.1:6081' => ['time' => 1700000000, 'kind' => 'site', 'ok' => false, 'reason' => 'no_listener', 'status_line' => ''],
            '10.1.1.1:6081' => ['time' => 1700000000, 'kind' => 'site', 'ok' => true, 'reason' => 'ok', 'status_line' => ''],
        ]]]);
        $status = VarnishBridge::status();
        $this->assertSame(['127.0.0.1:6081'], array_keys($status['last']), 'Only servers still configured');
        $this->assertSame('no_listener', $status['last']['127.0.0.1:6081']['reason']);
        $this->assertSame('Nothing is listening at this address.', $status['last']['127.0.0.1:6081']['message']);
        $this->assertNotEmpty(VarnishBridge::describe($status));
    }

    public function testFlushBansTheWholeSiteOnEveryServerAndRecordsIt() {
        $this->arrange(['varnish_servers' => "10.0.0.1:6081\n10.0.0.2:6081"]);
        VarnishBridge::on_paths_invalidated(['/a/']);
        $this->assertTrue(VarnishBridge::flush());

        $this->assertSame(['10.0.0.1:6081', '10.0.0.2:6081'], $this->serversCalled());
        foreach ($this->calls as $call) {
            $this->assertStringStartsWith('PURGE . HTTP/1.1', $call[1]);
        }
        $stored = $this->getStatic('memory')['aceredis_varnish_status']['servers'];
        $this->assertSame('site', $stored['10.0.0.2:6081']['kind']);
        $this->assertTrue($stored['10.0.0.2:6081']['ok']);
        $this->assertSame([], $this->getStatic('pending'));
    }

    public function testFlushFailsWhenAnyServerDoesNotAccept() {
        $this->arrange(['varnish_mode' => 'on', 'varnish_servers' => "10.0.0.1:6081\n10.0.0.2:6081"], [], [
            '10.0.0.2:6081' => ['error' => 'no_listener'],
        ]);
        $this->assertFalse(VarnishBridge::flush());
        $this->assertSame('no_listener', VarnishBridge::status()['last']['10.0.0.2:6081']['reason']);
        $this->assertTrue(VarnishBridge::status()['last']['10.0.0.1:6081']['ok']);
    }

    public function testTheTestButtonClassifiesEachAnswer() {
        $this->arrange(['varnish_servers' => "10.0.0.1:1\n10.0.0.2:2\n10.0.0.3:3\n10.0.0.4:4\n10.0.0.5:5\n10.0.0.6:6\n10.0.0.7:7"], [], [
            '10.0.0.1:1' => ['status_line' => "HTTP/1.1 200 Banned\r\n"],
            '10.0.0.2:2' => ['status_line' => "HTTP/1.1 405 Not allowed.\r\n"],
            '10.0.0.3:3' => ['error' => 'no_listener'],
            '10.0.0.4:4' => ['error' => 'timeout'],
            '10.0.0.5:5' => ['status_line' => "HTTP/1.1 404 Not Found\r\n"],
            '10.0.0.6:6' => ['status_line' => ''],
            '10.0.0.7:7' => ['error' => 'unreachable', 'detail' => 'name lookup failed'],
        ]);
        $results = VarnishBridge::test();
        $this->assertSame(
            ['ok', 'refused', 'no_listener', 'timeout', 'unexpected', 'no_response', 'unreachable'],
            array_column($results, 'reason')
        );
        $this->assertSame([true, true, false, false, true, false, false], array_column($results, 'reachable'));
        $this->assertSame([true, false, false, false, false, false, false], array_column($results, 'ok'));
        $this->assertSame('HTTP/1.1 405 Not allowed.', $results[1]['status_line']);
        $this->assertStringContainsString('access list', $results[1]['message']);
        $this->assertStringContainsString('accepted', $results[0]['message']);
        $this->assertStringContainsString('Nothing is listening', $results[2]['message']);
        $this->assertStringContainsString('in time', $results[3]['message']);
    }

    public function testTheTestRequestCannotMatchARealPageAndIsNotRecordedAsAPurge() {
        $this->arrange(['varnish_mode' => 'off']);
        VarnishBridge::test();
        $this->assertCount(1, $this->calls);
        $this->assertMatchesRegularExpression('#^PURGE \^/__aceredis-varnish-test-[A-Za-z0-9]+\$ HTTP/1\.1\r\nHost: example\.com\r\n#', $this->calls[0][1]);
        $this->assertArrayNotHasKey('aceredis_varnish_status', $this->getStatic('memory'));
        $this->assertNull(VarnishBridge::status()['last']['127.0.0.1:6081']);
    }

    public function testTheRealSocketReportsAClosedPortAndFindsAnOpenOne() {
        // A throwaway listener on a random local port, opened and closed here.
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (!$listener) {
            $this->markTestSkipped('Could not open a local listener: ' . $errstr);
        }
        $address = stream_socket_get_name($listener, false);
        $this->arrange(['varnish_servers' => $address]);
        $this->setStatic('transport', null);

        $status = VarnishBridge::status(true);
        $this->assertTrue($status['detected']);
        $this->assertSame([$address], $status['listening']);
        $this->assertSame('probe', $status['detected_how']);

        fclose($listener);
        $this->arrange(['varnish_servers' => $address]);
        $this->setStatic('transport', null);
        $results = VarnishBridge::test();
        $this->assertFalse($results[0]['reachable']);
        $this->assertSame('no_listener', $results[0]['reason']);
        $this->assertFalse(VarnishBridge::status(true)['detected']);
    }
}
