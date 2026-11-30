<?php
/**
 * The cache operations as WordPress abilities.
 *
 * @package AceMedia\RedisCache
 */

use PHPUnit\Framework\TestCase;
use AceMedia\RedisCache\Abilities;

if (!class_exists('WP_Error')) {
    class WP_Error {
        private $code; private $message;
        public function __construct($code = '', $message = '', $data = '') { $this->code = $code; $this->message = $message; }
        public function get_error_code() { return $this->code; }
        public function get_error_message() { return $this->message; }
    }
}
if (!function_exists('__')) {
    function __($text, $domain = 'default') { return $text; }
}
if (!function_exists('apply_filters')) {
    function apply_filters($tag, $value, ...$rest) { return $value; }
}
if (!function_exists('do_action')) {
    function do_action($tag, ...$rest) {}
}
if (!function_exists('aceredis_cache')) {
    function aceredis_cache() { return $GLOBALS['arc_test_plugin'] ?? null; }
}

class AbilitiesTest extends TestCase {

    const NAMES = [
        'ace-redis-cache/status',
        'ace-redis-cache/set-object-cache',
        'ace-redis-cache/flush',
        'ace-redis-cache/purge-url',
        'ace-redis-cache/refresh-urls',
    ];

    protected function setUp(): void {
        $GLOBALS['arc_test_home'] = 'https://example.com';
        unset($GLOBALS['arc_test_plugin']);
    }

    protected function tearDown(): void {
        unset($GLOBALS['arc_test_home'], $GLOBALS['arc_test_plugin']);
    }

    /** Run boot() in a clean PHP process, with or without a fake Abilities API. */
    private function boot_in_a_clean_process($with_api) {
        $root = dirname(__DIR__, 2);
        $code = 'define("ABSPATH", "/tmp/"); $GLOBALS["hooks"] = []; $GLOBALS["abilities"] = []; $GLOBALS["categories"] = [];'
            . 'function add_action($hook, $callback) { $GLOBALS["hooks"][$hook] = $callback; }'
            . 'function apply_filters($hook, $value) { return $value; }'
            . 'function __($text) { return $text; }'
            . ($with_api
                ? 'function wp_register_ability($name, $args) { $GLOBALS["abilities"][$name] = $args; }'
                    . 'function wp_register_ability_category($slug, $args) { $GLOBALS["categories"][$slug] = $args; }'
                : '')
            . 'require ' . var_export($root . '/includes/class-abilities.php', true) . ';'
            . 'AceMedia\RedisCache\Abilities::boot();'
            . 'foreach ($GLOBALS["hooks"] as $callback) { call_user_func($callback); }'
            . '$out = ["hooks" => array_keys($GLOBALS["hooks"]), "categories" => $GLOBALS["categories"], "abilities" => []];'
            . 'foreach ($GLOBALS["abilities"] as $name => $args) { $out["abilities"][$name] = ['
            . '"category" => $args["category"], "label" => $args["label"] !== "", "description" => $args["description"] !== "",'
            . '"input" => isset($args["input_schema"]["type"]), "output" => isset($args["output_schema"]["type"]),'
            . '"execute" => is_callable($args["execute_callback"]), "permission" => is_callable($args["permission_callback"]),'
            . '"meta" => $args["meta"]]; }'
            . 'echo json_encode($out);';
        $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($code) . ' 2>&1');
        $data = json_decode($out, true);
        $this->assertIsArray($data, $out);
        return $data;
    }

    public function testBootDoesNothingWithoutTheAbilitiesApi() {
        $data = $this->boot_in_a_clean_process(false);
        $this->assertSame([], $data['hooks']);
        $this->assertSame([], $data['abilities']);
        $this->assertSame([], $data['categories']);
    }

    public function testBootRegistersEveryAbilityOnTheRightHooks() {
        $data = $this->boot_in_a_clean_process(true);
        $this->assertSame(['wp_abilities_api_categories_init', 'wp_abilities_api_init'], $data['hooks']);
        $this->assertSame(['ace-redis-cache'], array_keys($data['categories']));
        $this->assertNotSame('', $data['categories']['ace-redis-cache']['label']);
        $this->assertNotSame('', $data['categories']['ace-redis-cache']['description']);
        $this->assertSame(self::NAMES, array_keys($data['abilities']));
        foreach ($data['abilities'] as $name => $ability) {
            $this->assertSame('ace-redis-cache', $ability['category'], $name);
            $this->assertTrue($ability['label'], $name);
            $this->assertTrue($ability['description'], $name);
            $this->assertTrue($ability['output'], $name);
            $this->assertTrue($ability['execute'], $name);
            $this->assertTrue($ability['permission'], $name);
            // The status ability takes no input; the others all describe theirs.
            $this->assertSame($name !== 'ace-redis-cache/status', $ability['input'], $name);
            $this->assertFalse($ability['meta']['mcp']['public'], $name . ' is offered to agents by default');
            $this->assertArrayNotHasKey('public', $ability['meta'], $name);
        }
    }

    public function testSetObjectCachePreservesLegacyPageModeAndOtherSettings() {
        $store = \AceMedia\RedisCache\SettingsStore::class;
        $GLOBALS['ace_test_options'] = [];
        $original = ['mode' => 'full', 'enabled' => 0, 'enable_transient_cache' => 0];
        $store::update_settings($original);
        $this->assertInstanceOf(WP_Error::class, Abilities::set_object_cache(['enabled' => 'no']));
        $this->assertSame($original, $store::get_settings());
        foreach ([true, true, false] as $enabled) {
            $this->assertSame(['enabled' => $enabled], Abilities::set_object_cache(['enabled' => $enabled]));
            $this->assertSame($original + ['enable_page_cache' => 1, 'enable_object_cache' => (int) $enabled], $store::get_settings());
        }
        unset($GLOBALS['ace_test_options']);
    }

    public function testNamesAndSchemasFitTheApiRules() {
        $definitions = Abilities::definitions();
        $this->assertSame(self::NAMES, array_keys($definitions));
        $this->assertMatchesRegularExpression('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Abilities::CATEGORY);
        foreach ($definitions as $name => $args) {
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+\/[a-z0-9-]+$/', $name);
            $this->assertSame('object', $args['output_schema']['type'], $name);
            $this->assertIsBool($args['meta']['show_in_rest'], $name);
            $this->assertSame(['readonly', 'destructive', 'idempotent'], array_keys($args['meta']['annotations']), $name);
        }
        $this->assertTrue($definitions['ace-redis-cache/status']['meta']['annotations']['readonly']);
        $this->assertFalse($definitions['ace-redis-cache/status']['meta']['annotations']['destructive']);
        $this->assertArrayNotHasKey('host', $definitions['ace-redis-cache/status']['output_schema']['properties']);
        $this->assertArrayNotHasKey('port', $definitions['ace-redis-cache/status']['output_schema']['properties']);
        foreach (['ace-redis-cache/flush', 'ace-redis-cache/purge-url'] as $name) {
            $this->assertTrue($definitions[$name]['meta']['annotations']['destructive'], $name);
            $this->assertFalse($definitions[$name]['meta']['annotations']['readonly'], $name);
        }
        $this->assertSame(['pages', 'objects', 'blocks'], $definitions['ace-redis-cache/flush']['input_schema']['properties']['what']['items']['enum']);
        foreach (['ace-redis-cache/purge-url', 'ace-redis-cache/refresh-urls'] as $name) {
            $urls = $definitions[$name]['input_schema']['properties']['urls'];
            $this->assertSame(1, $urls['minItems'], $name);
            $this->assertSame(50, $urls['maxItems'], $name);
            $this->assertSame(['urls'], $definitions[$name]['input_schema']['required'], $name);
        }
    }

    public function testAgentsSeeNothingUntilTheOwnerOptsIn() {
        foreach (Abilities::definitions(false) as $name => $args) {
            $this->assertFalse($args['meta']['mcp']['public'], $name);
        }
        foreach (Abilities::definitions(true) as $name => $args) {
            $this->assertTrue($args['meta']['mcp']['public'], $name);
            $this->assertSame('tool', $args['meta']['mcp']['type'], $name);
        }
    }

    public function testPathsAndSameHostUrlsAreAccepted() {
        $this->assertSame('https://example.com/news/', Abilities::local_url('/news/'));
        $this->assertSame('https://example.com/', Abilities::local_url('/'));
        $this->assertSame('https://example.com/?s=tea', Abilities::local_url('/?s=tea'));
        $this->assertSame('https://example.com/about/', Abilities::local_url('https://example.com/about/'));
        $this->assertSame('http://EXAMPLE.com/about/', Abilities::local_url('http://EXAMPLE.com/about/'));
        $this->assertSame('https://example.com', Abilities::local_url(' https://example.com '));
    }

    public function testOtherHostsAreRefused() {
        $refused = [
            'https://example.org/news/',
            'https://sub.example.com/',
            'https://example.com.evil.test/',
            'https://example.com:8443/',
            'https://user:secret@example.com/',
            '//example.org/news/',
            '/\\example.org/',
            'ftp://example.com/file',
            'javascript:alert(1)',
            'news/',
            'example.com/news/',
            '',
            "/news/\nHost: other",
            null,
            ['/news/'],
        ];
        foreach ($refused as $url) {
            $this->assertNull(Abilities::local_url($url), var_export($url, true));
        }
    }

    public function testThePortMustMatchWhenTheSiteHasOne() {
        $GLOBALS['arc_test_home'] = 'http://localhost:8080';
        $this->assertSame('http://localhost:8080/a/', Abilities::local_url('/a/'));
        $this->assertSame('http://localhost:8080/a/', Abilities::local_url('http://localhost:8080/a/'));
        $this->assertNull(Abilities::local_url('http://localhost/a/'));
        $this->assertNull(Abilities::local_url('http://localhost:9090/a/'));
    }

    public function testUrlListsAreChecked() {
        $this->assertSame(
            ['/a/' => 'https://example.com/a/', 'https://example.com/b/' => 'https://example.com/b/'],
            Abilities::clean_urls(['urls' => ['/a/', 'https://example.com/b/']])
        );
        $none = Abilities::clean_urls([]);
        $this->assertInstanceOf(WP_Error::class, $none);
        $this->assertSame('aceredis_no_urls', $none->get_error_code());
        $many = Abilities::clean_urls(['urls' => array_fill(0, 51, '/a/')]);
        $this->assertInstanceOf(WP_Error::class, $many);
        $this->assertSame('aceredis_too_many_urls', $many->get_error_code());
        $this->assertIsArray(Abilities::clean_urls(['urls' => array_map(function ($n) { return '/p' . $n . '/'; }, range(1, 50))]));
        $other = Abilities::clean_urls(['urls' => ['/a/', 'https://example.org/']]);
        $this->assertInstanceOf(WP_Error::class, $other);
        $this->assertSame('aceredis_url_not_local', $other->get_error_code());
        $this->assertStringContainsString('https://example.org/', $other->get_error_message());
    }

    public function testRunMethodsFailPlainlyWhenThePluginIsNotLoaded() {
        $results = [
            Abilities::run_flush([]),
            Abilities::run_flush(['what' => ['pages']]),
            Abilities::run_purge_url(['urls' => ['/a/']]),
            Abilities::run_refresh_urls(['urls' => ['/a/']]),
        ];
        foreach ($results as $result) {
            $this->assertInstanceOf(WP_Error::class, $result);
            $this->assertSame('aceredis_not_loaded', $result->get_error_code());
            $this->assertNotSame('', $result->get_error_message());
        }
    }

    public function testRunMethodsUseThePluginAndReportWhatHappened() {
        $GLOBALS['arc_test_plugin'] = new class {
            public $refreshed = [];
            public function get_cache_manager() {
                return new class {
                    public function flush_site_pages_after_outage() { return true; }
                };
            }
            public function purge_url($url) { return $url === 'https://example.com/a/' ? 4 : 0; }
            public function refresh_urls(array $urls, $prime = true) { $this->refreshed = $urls; return count($urls); }
        };
        $saved = $GLOBALS['wp_object_cache'] ?? null;
        $GLOBALS['wp_object_cache'] = null;

        $this->assertSame(
            ['removed' => ['/a/' => 4, '/b/' => 0], 'total' => 4],
            Abilities::run_purge_url(['urls' => ['/a/', '/b/']])
        );
        $this->assertSame(['queued' => 2, 'urls' => 2], Abilities::run_refresh_urls(['urls' => ['/a/', 'https://example.com/b/']]));
        $this->assertSame(['https://example.com/a/', 'https://example.com/b/'], $GLOBALS['arc_test_plugin']->refreshed);
        $this->assertInstanceOf(WP_Error::class, Abilities::run_purge_url(['urls' => ['https://example.org/']]));
        // No input means everything; with no object cache drop-in there is nothing of ours to clear.
        $this->assertSame(
            ['flushed' => ['pages', 'blocks'], 'failed' => [], 'skipped' => ['objects']],
            Abilities::run_flush(null)
        );
        $this->assertSame(
            ['flushed' => ['pages'], 'failed' => [], 'skipped' => []],
            Abilities::run_flush(['what' => ['pages', 'nonsense']])
        );

        $GLOBALS['wp_object_cache'] = $saved;
    }

    public function testAFlushThatReachesNothingIsAnError() {
        $GLOBALS['arc_test_plugin'] = new class {
            public function get_cache_manager() { return null; }
            public function refresh_urls(array $urls, $prime = true) { return false; }
        };
        $flush = Abilities::run_flush(['what' => ['pages']]);
        $this->assertInstanceOf(WP_Error::class, $flush);
        $this->assertSame('aceredis_flush_failed', $flush->get_error_code());
        $purge = Abilities::run_purge_url(['urls' => ['/a/']]);
        $this->assertInstanceOf(WP_Error::class, $purge);
        $this->assertSame('aceredis_not_running', $purge->get_error_code());
        $refresh = Abilities::run_refresh_urls(['urls' => ['/a/']]);
        $this->assertInstanceOf(WP_Error::class, $refresh);
        $this->assertSame('aceredis_page_cache_off', $refresh->get_error_code());
    }

    public function testTheSourceKeepsToPhp74() {
        $source = file_get_contents(dirname(__DIR__, 2) . '/includes/class-abilities.php');
        $this->assertSame(0, preg_match('/\b(str_contains|str_starts_with|str_ends_with|error_log)\s*\(|\?->|\bmatch\s*\(|\benum\s+\w+|\breadonly\s+(public|private|protected)/', $source));
    }
}
