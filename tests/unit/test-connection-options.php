<?php
/**
 * Connection options: ACL username, Unix socket path, database number and key prefix.
 *
 * Nothing here reaches a Redis server. Connection code runs in a separate `php -n` process
 * (no extensions) against a stand-in Redis class that records what it was asked to do.
 *
 * @package AceMedia\RedisCache
 */

use PHPUnit\Framework\TestCase;
use AceMedia\RedisCache\ConnectionSettings;

class ConnectionOptionsTest extends TestCase {

    private static $root;

    public static function setUpBeforeClass(): void {
        self::$root = dirname(__DIR__, 2);
    }

    /** A stand-in client: $GLOBALS['stub'] says what succeeds, $GLOBALS['calls'] records the calls. */
    private static function stub() {
        return <<<'PHP'
$GLOBALS['stub'] = ['connect' => true, 'auth' => true, 'select' => true, 'error' => ''];
$GLOBALS['calls'] = [];
class Redis {
    const OPT_READ_TIMEOUT = 3; const OPT_TIMEOUT = 2; const OPT_SERIALIZER = 1; const SERIALIZER_PHP = 1; const SERIALIZER_NONE = 0;
    private $open = false;
    public function connect(...$a) { $GLOBALS['calls'][] = 'connect ' . $a[0] . ' ' . $a[1]; $ok = $GLOBALS['stub']['connect']; if (is_array($ok)) { $ok = in_array($a[0], $ok, true); } $this->open = (bool) $ok; return $this->open; }
    public function isConnected() { return $this->open; }
    public function auth($c) { $GLOBALS['calls'][] = 'auth ' . json_encode($c); return $GLOBALS['stub']['auth']; }
    public function select($d) { $GLOBALS['calls'][] = 'select ' . $d; return $GLOBALS['stub']['select']; }
    public function getLastError() { return $GLOBALS['stub']['error']; }
    public function ping() { return true; }
    public function setOption($o, $v) { return true; }
    public function client(...$a) { return true; }
    public function close() { $this->open = false; return true; }
    public function __call($n, $a) { return false; }
}
PHP;
    }

    /** Run plugin code in a clean process: the test bootstrap, the stand-in client, then $code. */
    private function run_plugin($code, $defines = '') {
        $script = $defines . 'require ' . var_export(self::$root . '/tests/bootstrap-isolated.php', true) . ';'
            . 'function is_admin() { return true; } function get_transient($k) { return false; } function set_transient($k, $v, $t = 0) { return true; }'
            . 'function __($t, $d = "") { return $t; } function esc_html($t) { return htmlspecialchars((string) $t, ENT_QUOTES); } function esc_attr($t) { return htmlspecialchars((string) $t, ENT_QUOTES); }'
            . self::stub() . $code;
        return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($script) . ' 2>&1');
    }

    /** Load the object cache drop-in in a clean process, with a settings row the fake database returns. */
    private function run_dropin(array $settings, $code, $defines = '') {
        $script = 'define("ABSPATH", "/tmp/"); ' . $defines
            . 'function add_action() {} function add_filter() {} function apply_filters($h, $v) { return $v; } function is_multisite() { return false; }'
            . '$_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["REQUEST_URI"] = "/"; $table_prefix = "wp_";'
            . 'class FakeDb { public $options = "wp_options"; public $prefix = "wp_"; public $row; function prepare($q, ...$a) { return $q; } function get_var($q) { return $this->row; } }'
            . '$wpdb = new FakeDb(); $wpdb->row = ' . var_export(json_encode($settings), true) . ';'
            . self::stub()
            . 'require ' . var_export(self::$root . '/assets/dropins/object-cache.php', true) . ';'
            . 'wp_cache_init(); $ns = new ReflectionProperty($wp_object_cache, "namespace"); $ns->setAccessible(true);'
            . $code;
        return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($script) . ' 2>&1');
    }

    public function testDefaultsLeaveEverythingAsItWas() {
        $this->assertSame(['username' => '', 'socket' => '', 'database' => 0, 'key_prefix' => ''], ConnectionSettings::defaults());
        $this->assertSame(ConnectionSettings::defaults(), ConnectionSettings::sanitize([]));
    }

    public function testSanitisingReturnsOnlyTheFourKeysCleaned() {
        $clean = ConnectionSettings::sanitize([
            'host'       => 'ignored',
            'username'   => " cache user\n",
            'socket'     => 'unix:///run/redis/redis.sock ',
            'database'   => '7',
            'key_prefix' => ':shop one/*:',
        ]);
        $this->assertSame(['username', 'socket', 'database', 'key_prefix'], array_keys($clean));
        $this->assertSame('cacheuser', $clean['username']);
        $this->assertSame('/run/redis/redis.sock', $clean['socket']);
        $this->assertSame(7, $clean['database']);
        $this->assertSame('shopone', $clean['key_prefix']);
    }

    public function testSanitisingRefusesOddValues() {
        $this->assertSame('', ConnectionSettings::clean('socket', 'redis.sock'), 'a relative path is not a socket');
        $this->assertSame('', ConnectionSettings::clean('socket', ['/a']));
        $this->assertSame(0, ConnectionSettings::clean('database', -3));
        $this->assertSame(0, ConnectionSettings::clean('database', 'two'));
        $this->assertSame(255, ConnectionSettings::clean('database', 4000));
        $this->assertSame(32, strlen(ConnectionSettings::clean('key_prefix', str_repeat('a', 80))));
        $this->assertSame('a:b_c-d', ConnectionSettings::clean('key_prefix', 'a:b_c-d'));
        $this->assertSame('', ConnectionSettings::clean('key_prefix', '***'));
        $this->assertSame('', ConnectionSettings::clean('username', null));
    }

    /** A field disabled by its constant is not submitted: the stored value must survive the save. */
    public function testAMissingKeyKeepsTheStoredValue() {
        $clean = ConnectionSettings::sanitize(['username' => 'new'], ['username' => 'old', 'database' => 3, 'key_prefix' => 'shop']);
        $this->assertSame('new', $clean['username']);
        $this->assertSame(3, $clean['database']);
        $this->assertSame('shop', $clean['key_prefix']);
    }

    public function testSettingsAreUsedWhenNoConstantIsDefined() {
        $out = $this->run_plugin('echo json_encode(AceMedia\RedisCache\ConnectionSettings::effective(["host" => "cache.internal", "port" => 6380, "password" => "pw", "enable_tls" => 1, "username" => "app", "socket" => "/run/a.sock", "database" => 4, "key_prefix" => "shop"]));');
        $this->assertSame(
            ['host' => 'cache.internal', 'port' => 6380, 'password' => 'pw', 'username' => 'app', 'socket' => '/run/a.sock', 'database' => 4, 'key_prefix' => 'shop', 'tls' => true],
            json_decode($out, true),
            $out
        );
    }

    public function testConstantsWinOverSettings() {
        $defines = 'define("ACEREDIS_USERNAME", "from-constant"); define("ACEREDIS_SOCKET", "/run/constant.sock"); define("ACEREDIS_DB", 9); define("ACEREDIS_PREFIX", "fixed");';
        $out = $this->run_plugin(
            '$c = "AceMedia\\\\RedisCache\\\\ConnectionSettings"; $e = $c::effective(["username" => "app", "socket" => "/run/a.sock", "database" => 4, "key_prefix" => "shop"]);'
            . 'echo json_encode([$e["username"], $e["socket"], $e["database"], $e["key_prefix"], $c::overridden_by("database"), $c::overridden_by("key_prefix")]);',
            $defines
        );
        $this->assertSame(['from-constant', '/run/constant.sock', 9, 'fixed', 'ACEREDIS_DB', 'ACEREDIS_PREFIX'], json_decode($out, true), $out);
        $this->assertSame('', ConnectionSettings::overridden_by('host'));
    }

    public function testFieldsAreRenderedEscapedAndDisabledUnderAConstant() {
        $code = 'AceMedia\RedisCache\ConnectionSettings::render_fields(["username" => "a\"b", "socket" => "/run/a.sock", "database" => 2, "key_prefix" => "shop"]);';
        $out = $this->run_plugin($code);
        foreach (['username', 'socket', 'database', 'key_prefix'] as $key) {
            $this->assertStringContainsString('name="aceredis_cache_settings[' . $key . ']"', $out);
        }
        $this->assertSame(4, substr_count($out, '<tr><th scope="row">'), $out);
        $this->assertStringContainsString('value="a&quot;b"', $out, 'the quote is escaped');
        $this->assertStringContainsString('value="/run/a.sock"', $out);
        $this->assertStringNotContainsString('disabled', $out);

        $out = $this->run_plugin($code, 'define("ACEREDIS_DB", 5);');
        $this->assertSame(1, substr_count($out, 'disabled="disabled"'), $out);
        $this->assertStringContainsString('value="5"', $out);
        $this->assertStringContainsString('Set by the ACEREDIS_DB constant', $out);

        $out = $this->run_plugin('AceMedia\RedisCache\ConnectionSettings::render_fields([], "rows");');
        $this->assertSame(4, substr_count($out, '<div class="setting-row">'), $out);
        $this->assertStringNotContainsString('<tr>', $out);
    }

    public function testSaveIsTestedWhenEachNewFieldChanges() {
        $code = '$GLOBALS["stub"]["connect"] = false; $c = "AceMedia\\\\RedisCache\\\\RedisConnection";'
            . '$old = ["enabled" => 1, "host" => "127.0.0.1", "port" => 1, "password" => "", "enable_tls" => 0, "username" => "", "socket" => "", "database" => 0, "key_prefix" => ""];'
            . '$out = ["same" => $c::save_blocked_by($old, $old) === null ? "let through" : "tested"];'
            . 'foreach (["username" => "app", "socket" => "/nonexistent/aceredis-test.sock", "database" => 3, "key_prefix" => "shop"] as $k => $v) {'
            . '  $new = $old; $new[$k] = $v; $r = $c::save_blocked_by($old, $new); $out[$k] = $r === null ? "let through" : $r["reason"]; }'
            . 'echo json_encode($out);';
        $out = json_decode($this->run_plugin($code), true);
        $this->assertSame('let through', $out['same']);
        $this->assertSame('connection_refused', $out['username']);
        $this->assertSame('socket', $out['socket']);
        $this->assertSame('connection_refused', $out['database']);
        // The key prefix is not a connection detail: nothing to test.
        $this->assertSame('let through', $out['key_prefix']);
    }

    public function testProbeNamesAMissingSocketAndARefusedOne() {
        $socket = tempnam(sys_get_temp_dir(), 'aceredis');
        $code = '$c = "AceMedia\\\\RedisCache\\\\RedisConnection"; $GLOBALS["stub"]["connect"] = false;'
            . '$a = $c::probe(["socket" => "/nonexistent/aceredis-test.sock"]); $b = $c::probe(["socket" => ' . var_export($socket, true) . ']);'
            . 'echo json_encode([$a["reason"], $a["message"], $b["reason"], $b["message"], $GLOBALS["calls"]]);';
        $out = json_decode($this->run_plugin($code), true);
        @unlink($socket);
        $this->assertSame('socket', $out[0]);
        $this->assertStringContainsString('/nonexistent/aceredis-test.sock', $out[1]);
        $this->assertSame('socket', $out[2]);
        $this->assertStringContainsString('Nothing answered on the socket', $out[3]);
        // Only the socket that exists was dialled, on port 0, and the host was never tried.
        $this->assertSame(['connect ' . $socket . ' 0'], $out[4]);
    }

    public function testProbeSignsInWithTheUsernameAndSaysWhenItIsRefused() {
        $code = '$c = "AceMedia\\\\RedisCache\\\\RedisConnection";'
            . '$ok = $c::probe(["host" => "10.255.255.1", "port" => 6379, "username" => "app", "password" => "pw", "database" => 2]);'
            . '$plain = $c::probe(["host" => "10.255.255.1", "port" => 6379, "password" => "pw"]);'
            . '$calls = $GLOBALS["calls"]; $GLOBALS["stub"]["auth"] = false; $GLOBALS["stub"]["error"] = "WRONGPASS invalid username-password pair or user is disabled.";'
            . '$bad = $c::probe(["host" => "10.255.255.1", "port" => 6379, "username" => "app", "password" => "wrong"]);'
            . '$GLOBALS["stub"]["error"] = "ERR wrong number of arguments for \'auth\' command";'
            . '$old = $c::probe(["host" => "10.255.255.1", "port" => 6379, "username" => "app", "password" => "older"]);'
            . '$GLOBALS["stub"]["auth"] = true; $GLOBALS["stub"]["select"] = false; $GLOBALS["stub"]["error"] = "ERR DB index is out of range";'
            . '$db = $c::probe(["host" => "10.255.255.1", "port" => 6379, "database" => 99]);'
            . 'echo json_encode([$ok, $calls, $bad, $old, $db, $plain]);';
        $out = json_decode($this->run_plugin($code), true);
        $this->assertTrue($out[0]['ok'], json_encode($out));
        $this->assertContains('auth ["app","pw"]', $out[1]);
        $this->assertContains('select 2', $out[1]);
        $this->assertContains('auth "pw"', $out[1], 'no username: the password alone');
        $this->assertTrue($out[5]['ok']);
        $this->assertSame('authentication', $out[2]['reason']);
        $this->assertStringContainsString('username "app"', $out[2]['message']);
        $this->assertStringNotContainsString('wrong', $out[2]['message'], 'the password is never repeated');
        $this->assertSame('authentication', $out[3]['reason']);
        $this->assertStringContainsString('Redis 6 or later', $out[3]['message']);
        $this->assertSame('database', $out[4]['reason']);
        $this->assertStringContainsString('database 99', $out[4]['message']);
    }

    /** Port 1 on loopback refuses at once: the real extension, when loaded, must say so plainly. */
    public function testProbeReportsARefusedPort() {
        if (defined('ACEREDIS_SOCKET') || defined('ACEREDIS_PAGE_HOST')) {
            $this->markTestSkipped('Connection constants are defined in this process.');
        }
        $result = AceMedia\RedisCache\RedisConnection::probe(['host' => '127.0.0.1', 'port' => 1, 'username' => 'app', 'password' => 'pw']);
        $this->assertFalse($result['ok']);
        $this->assertSame(class_exists('Redis', false) ? 'connection_refused' : 'extension_missing', $result['reason']);
        if (class_exists('Redis', false)) {
            $this->assertStringContainsString('127.0.0.1:1', $result['message']);
        }
    }

    public function testPluginConnectionUsesSocketUsernameAndDatabase() {
        $socket = tempnam(sys_get_temp_dir(), 'aceredis');
        $code = '$s = ["host" => "10.255.255.1", "port" => 6379, "password" => "pw", "username" => "app", "socket" => ' . var_export($socket, true) . ', "database" => 3];'
            . '$r = (new AceMedia\RedisCache\RedisConnection($s))->get_connection(true, true);'
            . 'echo json_encode([$r instanceof Redis, $GLOBALS["calls"]]);';
        $out = json_decode($this->run_plugin($code), true);
        $this->assertTrue($out[0], json_encode($out));
        $this->assertSame(['connect ' . $socket . ' 0', 'auth ["app","pw"]', 'select 3'], $out[1]);

        // The constant wins over the setting, for the database as for the others.
        $out = json_decode($this->run_plugin($code, 'define("ACEREDIS_DB", 6); define("ACEREDIS_USERNAME", "fixed");'), true);
        $this->assertSame(['connect ' . $socket . ' 0', 'auth ["fixed","pw"]', 'select 6'], $out[1]);

        // A socket that does not answer falls back to the host and port, as the drop-ins do.
        $out = json_decode($this->run_plugin('$GLOBALS["stub"]["connect"] = ["10.255.255.1"];' . $code), true);
        $this->assertSame(['connect ' . $socket . ' 0', 'connect 10.255.255.1 6379', 'auth ["app","pw"]', 'select 3'], $out[1]);
        @unlink($socket);

        // No username: the password alone, exactly as before.
        $out = json_decode($this->run_plugin('$r = (new AceMedia\RedisCache\RedisConnection(["host" => "10.255.255.1", "port" => 6379, "password" => "pw"]))->get_connection(true, true); echo json_encode([$r instanceof Redis, $GLOBALS["calls"]]);'), true);
        $this->assertSame(['connect 10.255.255.1 6379', 'auth "pw"'], $out[1]);
    }

    public function testObjectCacheNamespaceIsUnchangedUntilAPrefixIsSet() {
        $derived = 'ace:' . substr(md5('||wp_'), 0, 10) . ':';
        $this->assertSame($derived, $this->run_dropin(['host' => '127.0.0.1'], 'echo $ns->getValue($wp_object_cache);'));
        $this->assertSame($derived, $this->run_dropin(['key_prefix' => ''], 'echo $ns->getValue($wp_object_cache);'));
        $this->assertSame('ace:shop:', $this->run_dropin(['key_prefix' => 'shop'], 'echo $ns->getValue($wp_object_cache);'));
        $this->assertSame('ace:fixed:', $this->run_dropin(['key_prefix' => 'shop'], 'echo $ns->getValue($wp_object_cache);', 'define("ACEREDIS_PREFIX", "fixed");'));
        // An empty constant pins the derived namespace whatever the setting says.
        $this->assertSame($derived, $this->run_dropin(['key_prefix' => 'shop'], 'echo $ns->getValue($wp_object_cache);', 'define("ACEREDIS_PREFIX", "");'));
        $this->assertSame('ace:ab:', $this->run_dropin(['key_prefix' => 'a b*'], 'echo $ns->getValue($wp_object_cache);'));
    }

    public function testObjectCacheDropinConnectsWithTheSameOptions() {
        $socket = tempnam(sys_get_temp_dir(), 'aceredis');
        $code = '$m = new ReflectionMethod($wp_object_cache, "init_redis"); $m->setAccessible(true); $GLOBALS["calls"] = []; $GLOBALS["aceredis_shared_connection"] = null; $m->invoke($wp_object_cache); echo json_encode($GLOBALS["calls"]);';
        $settings = ['host' => '10.255.255.1', 'port' => 6379, 'password' => 'pw', 'username' => 'app', 'socket' => $socket, 'database' => 3];
        $this->assertSame(['connect ' . $socket . ' 0', 'auth ["app","pw"]', 'select 3'], json_decode($this->run_dropin($settings, $code), true));
        $this->assertSame(
            ['connect ' . $socket . ' 0', 'auth ["fixed","pw"]', 'select 6'],
            json_decode($this->run_dropin($settings, $code, 'define("ACEREDIS_DB", 6); define("ACEREDIS_USERNAME", "fixed");'), true)
        );
        @unlink($socket);
        // Nothing configured: the default socket only when readable, the password alone, no SELECT.
        $calls = json_decode($this->run_dropin(['host' => '10.255.255.1', 'port' => 6379, 'password' => 'pw'], $code, 'define("ACEREDIS_SOCKET", "/nonexistent/aceredis-test.sock");'), true);
        $this->assertSame(['connect 10.255.255.1 6379', 'auth "pw"'], $calls);
    }

    public function testPageDropinHintListsWhatWpConfigNeeds() {
        $this->assertSame([], ConnectionSettings::dropin_constants_hint([]));
        $this->assertSame([], ConnectionSettings::dropin_constants_hint(['host' => '127.0.0.1', 'port' => 6379, 'password' => '']));
        $lines = ConnectionSettings::dropin_constants_hint(['host' => 'cache.internal', 'port' => 6380, 'enable_tls' => 1, 'password' => 'secret-value', 'username' => 'app', 'database' => 2]);
        $this->assertSame([
            "define('ACEREDIS_HOST', 'tls://cache.internal');",
            "define('ACEREDIS_PORT', 6380);",
            "define('ACEREDIS_USERNAME', 'app');",
            "define('ACEREDIS_PASSWORD', 'your Redis password');",
            "define('ACEREDIS_DB', 2);",
        ], $lines);
        $this->assertStringNotContainsString('secret-value', implode("\n", $lines));
        $this->assertSame(["define('ACEREDIS_SOCKET', '/run/a.sock');"], ConnectionSettings::dropin_constants_hint(['host' => 'ignored.internal', 'socket' => '/run/a.sock']));

        // Constants that already match need no line.
        $out = $this->run_plugin(
            'echo json_encode(AceMedia\RedisCache\ConnectionSettings::dropin_constants_hint(["host" => "cache.internal", "port" => 6379, "password" => "pw", "username" => "app"]));',
            'define("ACEREDIS_HOST", "cache.internal"); define("ACEREDIS_PASSWORD", "pw"); define("ACEREDIS_USERNAME", "app");'
        );
        $this->assertSame([], json_decode($out, true), $out);
    }

    public function testPageDropinSignsInWithAUsername() {
        $source = file_get_contents(self::$root . '/assets/dropins/advanced-cache.php');
        $this->assertStringContainsString("defined('ACEREDIS_USERNAME')", $source);
        $this->assertStringContainsString("defined('ACEREDIS_PAGE_USERNAME')", $source);
        $this->assertStringContainsString('auth([$redis_user, (string) $redis_pass])', $source);
    }

    /** The attribute sits on its own line so PHP 7.4 reads it as a comment. */
    public function testSensitiveParameterAttributesStayOnTheirOwnLine() {
        $source = file_get_contents(self::$root . '/includes/class-connection-settings.php');
        $this->assertGreaterThan(0, preg_match_all('/^(.*)#\[\\\\SensitiveParameter\](.*)$/m', $source, $m, PREG_SET_ORDER));
        foreach ($m as $line) {
            $this->assertSame('', trim($line[1]));
            $this->assertSame('', trim($line[2]));
        }
    }
}
