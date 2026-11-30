<?php
/**
 * The APCu back end and the local memory tier, wired in: settings, precedence over Cluster,
 * Sentinel and the single host, the drop-in blocks, and no unguarded \Redis use.
 *
 * @package AceMedia\RedisCache
 */

use PHPUnit\Framework\TestCase;
use AceMedia\RedisCache\Backend;
use AceMedia\RedisCache\ApcuStore;
use AceMedia\RedisCache\LocalTier;

class BackendTest extends TestCase {

    private static function src($file) {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);
    }

    public function testDefaultsAreRedisAndTierOff() {
        $this->assertSame(['backend' => 'redis', 'local_tier_enabled' => false, 'local_tier_ttl' => 5], Backend::defaults());
    }

    public function testSanitiseKeepsOnlyKnownValues() {
        $this->assertSame(['backend' => 'apcu'], Backend::sanitize(['backend' => 'apcu']));
        $this->assertSame(['backend' => 'redis'], Backend::sanitize(['backend' => 'memcached']));
        $this->assertSame(['backend' => 'apcu'], Backend::sanitize([], ['backend' => 'apcu']), 'A field not on the form keeps its stored value.');
        $this->assertSame(['local_tier_enabled' => false, 'local_tier_ttl' => 30], Backend::sanitize(['local_tier_enabled' => '0', 'local_tier_ttl' => '600']));
        $this->assertSame(['local_tier_enabled' => true, 'local_tier_ttl' => 1], Backend::sanitize(['local_tier_enabled' => '1', 'local_tier_ttl' => '-4']));
    }

    public function testBackendFromSettings() {
        $this->assertSame('redis', ApcuStore::backend([]));
        $this->assertSame('apcu', ApcuStore::backend(['backend' => 'apcu']));
        $this->assertSame('redis', ApcuStore::backend(['backend' => 'APCU!']));
    }

    public function testSettingsExtrasCarriesBackendAndTier() {
        $src = self::src('includes/class-settings-extras.php');
        $this->assertStringContainsString('Backend::defaults()', $src);
        $this->assertStringContainsString('Backend::sanitize($input, $existing)', $src);
    }

    public function testApcuComesBeforeClusterSentinelAndHostInThePlugin() {
        $src = self::src('includes/class-redis-connection.php');
        $get = substr($src, strpos($src, 'public function get_connection('));
        $this->assertLessThan(strpos($get, "class_exists('\\\\Redis', false)"), strpos($get, 'apcu_chosen('), 'APCu is chosen before the phpredis check.');
        $this->assertLessThan(strpos($get, 'ClusterAdapter::seeds('), strpos($get, 'apcu_chosen('));
        $probe = substr($src, strpos($src, 'public static function probe('));
        $this->assertLessThan(strpos($probe, "'extension_missing'"), strpos($probe, 'apcu_chosen('));
        $this->assertStringContainsString("'backend' => 'redis'", $src, 'Changing the back end runs the save-time test.');
    }

    public function testDropInsConnectToApcuFirstAndNeverAsAFallback() {
        $oc = self::src('assets/dropins/object-cache.php');
        $this->assertSame(1, preg_match('#// aceredis-apcu-connect:start\n(.*?)// aceredis-apcu-connect:end#s', $oc, $m));
        $this->assertLessThan(strpos($oc, '// aceredis-cluster-connect:start'), strpos($oc, '// aceredis-apcu-connect:start'));
        $this->assertStringContainsString("if (\$this->backend() === 'apcu')", $m[1]);
        $this->assertStringNotContainsString('connect_error', substr($oc, strpos($oc, '// aceredis-cluster-connect:start'), 200), 'No switch to APCu after a Redis failure.');
        $this->assertStringContainsString('$this->store_extension() && !$is_admin_system_request', $oc);
        $this->assertStringContainsString("\$this->redis instanceof AceRedisApcuStore && \$this->redis->is_relay()) { return 0; }", $oc, 'No stale-generation purge from WP-CLI on APCu.');

        $ac = self::src('assets/dropins/advanced-cache.php');
        $closure = strpos($ac, '(static function () {');
        $this->assertLessThan($closure, strpos($ac, 'class AceRedisApcuStore {'), 'The class sits beside the Sentinel helpers, outside the closure.');
        $this->assertGreaterThan($closure, strpos($ac, '// aceredis-apcu-connect:start'), 'The connect block is inside the closure.');
        $this->assertLessThan(strpos($ac, '// aceredis-cluster-connect:start'), strpos($ac, '// aceredis-apcu-connect:start'));
        $this->assertStringContainsString("if (!\$apcu_backend && !class_exists('Redis')) {", $ac);
    }

    public function testNoUnguardedRedisConstantsOutsideRedisOnlyPaths() {
        $this->assertSame(0, preg_match('/multi\(\\\\Redis::PIPELINE\)/', self::src('includes/class-block-cache.php')));
        $this->assertSame(0, preg_match('/multi\(Redis::PIPELINE\)/', self::src('assets/dropins/advanced-cache.php')));
        $this->assertSame(ApcuStore::PIPELINE, 2);
        $this->assertSame(ApcuStore::OPT_SERIALIZER, 1);
        if (class_exists('Redis', false)) {
            $this->assertSame(\Redis::PIPELINE, ApcuStore::PIPELINE);
            $this->assertSame(\Redis::OPT_SERIALIZER, ApcuStore::OPT_SERIALIZER);
            $this->assertSame(\Redis::SERIALIZER_PHP, 1);
        }
    }

    public function testPathIndexUsesTheApcuEquivalent() {
        $src = self::src('includes/class-page-path-index.php');
        $this->assertLessThan(strpos($src, "rawCommand('EVAL'"), strpos($src, "method_exists(\$redis, 'aceredis_path_register')"));
    }

    public function testLocalTierWiredIntoTheObjectCacheOnly() {
        $oc = self::src('assets/dropins/object-cache.php');
        $this->assertStringContainsString("'enabled' => \$tier['enabled'] && \$this->backend() !== 'apcu'", $oc);
        $this->assertStringContainsString("'runtime_only' => \$this->runtime_only_mode", $oc);
        foreach (['setex($k', "set(\$k, \$payload, ['nx'", 'del($k);', 'incrBy($k', 'decrBy($k'] as $write) {
            $at = strpos($oc, $write, strpos($oc, 'class WP_Object_Cache'));
            $this->assertNotFalse($at, $write);
            $this->assertStringContainsString('local_tier_forget(', substr($oc, $at, 260), 'A write forgets the local copy: ' . $write);
        }
        $this->assertStringNotContainsString('AceRedisLocalTier', self::src('assets/dropins/advanced-cache.php'));
        $this->assertSame(LocalTier::DEFAULT_TTL, Backend::defaults()['local_tier_ttl']);
    }

    public function testCleanUpRemovesTheStateFolderOnDeactivation() {
        $this->assertStringContainsString('Backend::cleanup()', self::src('ace-redis-cache.php'));
        $this->assertStringContainsString('@rmdir($dir);', self::src('includes/class-backend.php'));
    }

    public function testUserFacingWordingKeepsRedisRecommended() {
        $src = self::src('includes/class-backend.php');
        $this->assertStringContainsString("'Redis (recommended)'", $src);
        $this->assertStringNotContainsStringIgnoringCase('nonce', preg_replace('/wp_nonce_url|check_admin_referer/', '', $src));
    }
}
