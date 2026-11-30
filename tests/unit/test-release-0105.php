<?php
/**
 * 0.10.5: persistent group API, settings export and import, sensitive parameters.
 *
 * @package AceMedia\RedisCache
 */

use PHPUnit\Framework\TestCase;
use AceMedia\RedisCache\SettingsPorter;
use AceMedia\RedisCache\Status;

if (!class_exists('WP_Error')) {
    class WP_Error {
        private $code; private $message;
        public function __construct($code = '', $message = '', $data = '') { $this->code = $code; $this->message = $message; }
        public function get_error_code() { return $this->code; }
        public function get_error_message() { return $this->message; }
    }
}

class Release0105Test extends TestCase {

    private static $root;

    public static function setUpBeforeClass(): void {
        self::$root = dirname(__DIR__, 2);
    }

    public function testImportRefusesAFileThatIsNotAnExport() {
        $this->assertInstanceOf(WP_Error::class, SettingsPorter::decode('{"format": "ace-redis-cache-settings", '));
        $this->assertInstanceOf(WP_Error::class, SettingsPorter::decode('"just a string"'));
        $data = SettingsPorter::decode('{"format":"something-else","settings":{"enabled":1}}');
        $this->assertIsArray($data);
        $this->assertInstanceOf(WP_Error::class, SettingsPorter::prepare($data));
        $this->assertInstanceOf(WP_Error::class, SettingsPorter::prepare(['format' => SettingsPorter::FORMAT, 'settings' => 'no']));
    }

    public function testDropinDefinitionsFollowTheSettings() {
        $off = Status::dropin_definitions([]);
        $this->assertFalse($off['object']['setting']);
        $this->assertFalse($off['advanced']['setting']);
        $on = Status::dropin_definitions(['enable_transient_cache' => 1, 'enable_page_cache' => 1]);
        $this->assertTrue($on['object']['setting']);
        $this->assertTrue($on['advanced']['setting']);
        $this->assertSame('object-cache.php', $on['object']['file']);
    }

    /** The group functions must sit in the conditional block, or the off switch stops working. */
    public function testGroupFunctionsAreDeclaredWithTheRestOfTheCacheApi() {
        $source = file_get_contents(self::$root . '/assets/dropins/object-cache.php');
        $block = strpos($source, "if (!function_exists('wp_cache_init')) {");
        $this->assertNotFalse($block);
        foreach (['aceredis_add_persistent_groups', 'aceredis_add_write_through_groups'] as $function) {
            $at = strpos($source, 'function ' . $function . '(');
            $this->assertNotFalse($at, $function);
            $this->assertGreaterThan($block, $at, $function . ' is declared outside the conditional block');
        }
        $code = 'define("ABSPATH", "/tmp/"); define("ACEREDIS_DISABLED", true); require ' . var_export(self::$root . '/assets/dropins/object-cache.php', true) . ';'
            . 'echo function_exists("aceredis_add_persistent_groups") ? "declared" : "aside";';
        $this->assertSame('aside', (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($code) . ' 2>&1'));
    }

    public function testAddedGroupsArePersistent() {
        $code = 'define("ABSPATH", "/tmp/"); function add_action() {} function add_filter() {} function apply_filters($h, $v) { return $v; } function is_multisite() { return false; }'
            . '$_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["REQUEST_URI"] = "/"; $table_prefix = "wp_";'
            . 'require ' . var_export(self::$root . '/assets/dropins/object-cache.php', true) . ';'
            . 'wp_cache_init(); $m = new ReflectionMethod($wp_object_cache, "is_persistent_group"); $m->setAccessible(true);'
            . 'echo var_export($m->invoke($wp_object_cache, "my_group"), true), "|"; aceredis_add_persistent_groups(["my_group"]);'
            . 'echo var_export($m->invoke($wp_object_cache, "my_group"), true), "|"; aceredis_add_write_through_groups("my_group");'
            . '$p = new ReflectionProperty($wp_object_cache, "write_through_groups"); $p->setAccessible(true); echo in_array("my_group", $p->getValue($wp_object_cache), true) ? "wt" : "no";';
        $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($code) . ' 2>&1');
        $this->assertSame('false|true|wt', $out);
    }

    /** The attribute sits on its own line so PHP 7.4 reads it as a comment. */
    public function testSensitiveParameterAttributesStayOnTheirOwnLine() {
        foreach (['includes/class-redis-connection.php', 'includes/class-status.php'] as $file) {
            $source = file_get_contents(self::$root . '/' . $file);
            $this->assertGreaterThan(0, preg_match_all('/^(.*)#\[\\\\SensitiveParameter\](.*)$/m', $source, $m, PREG_SET_ORDER), $file);
            foreach ($m as $line) {
                $this->assertSame('', trim($line[1]), $file . ': code before the attribute on its line');
                $this->assertSame('', trim($line[2]), $file . ': code after the attribute on its line');
            }
        }
    }
}
