<?php
/**
 * Cloudflare purge: nothing leaves the site unless it is switched on, and the token never
 * shows up anywhere it could be read back.
 *
 * Each scenario runs in its own PHP process with its own WordPress stubs, so filters,
 * constants and the class's static state cannot leak between tests or into other suites.
 * No scenario can reach the network: the transport is replaced, and the stubbed
 * wp_remote_request() only records that it was (wrongly) called.
 *
 * @package AceMedia\RedisCache
 */

use PHPUnit\Framework\TestCase;

class CloudflarePurgeTest extends TestCase {

    const TOKEN = 'tok_SECRETsecretSECRETsecretSECRET_9xYz';
    const ZONE = '0123456789abcdef0123456789abcdef';

    private static $root;

    private $log;

    public static function setUpBeforeClass(): void {
        self::$root = dirname(__DIR__, 2);
    }

    protected function setUp(): void {
        $this->log = tempnam(sys_get_temp_dir(), 'arc-cf-log-');
    }

    protected function tearDown(): void {
        if ($this->log && is_file($this->log)) {
            unlink($this->log);
        }
    }

    private function prelude() {
        return <<<'PHP'
define('ABSPATH', '/tmp/');
define('ACEREDIS_CACHE_VERSION', '0.10.5');
define('WP_DEBUG', true);
ini_set('log_errors', '1');
ini_set('error_log', getenv('ARC_CF_LOG'));
$GLOBALS['filters'] = []; $GLOBALS['actions'] = []; $GLOBALS['options'] = []; $GLOBALS['autoload'] = [];
$GLOBALS['calls'] = []; $GLOBALS['responses'] = []; $GLOBALS['real_http'] = 0; $GLOBALS['home'] = 'https://example.com';
function add_action($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['actions'][$hook][] = $callback; }
function add_filter($hook, $callback) { $GLOBALS['filters'][$hook] = $callback; }
function apply_filters($hook, $value, ...$rest) { return isset($GLOBALS['filters'][$hook]) ? $GLOBALS['filters'][$hook]($value, ...$rest) : $value; }
function do_action($hook, ...$args) { foreach ($GLOBALS['actions'][$hook] ?? [] as $callback) { $callback(...$args); } }
function get_option($name, $default = false) { return array_key_exists($name, $GLOBALS['options']) ? $GLOBALS['options'][$name] : $default; }
function update_option($name, $value, $autoload = null) { $GLOBALS['options'][$name] = $value; $GLOBALS['autoload'][$name] = $autoload; return true; }
function is_multisite() { return false; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function home_url($path = '') { return $GLOBALS['home'] . $path; }
function wp_json_encode($data) { return json_encode($data); }
function wp_remote_request($url, $args) { $GLOBALS['real_http']++; return null; }
function __($text, $domain = 'default') { return $text; }
function _n($single, $plural, $number, $domain = 'default') { return $number === 1 ? $single : $plural; }
function esc_html__($text, $domain = 'default') { return htmlspecialchars($text, ENT_QUOTES); }
function esc_html_e($text, $domain = 'default') { echo htmlspecialchars($text, ENT_QUOTES); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_url($url) { return $url; }
function checked($value, $current = true) { if ($value == $current) { echo 'checked="checked"'; } }
function disabled($value, $current = true) { if ($value == $current) { echo 'disabled="disabled"'; } }
function reply($code, $body) { return ['response' => ['code' => $code], 'body' => json_encode($body)]; }
function accepted() { return reply(200, ['success' => true, 'errors' => [], 'result' => ['id' => 'x']]); }
function refused($code, $message, $api_code = 1000) { return reply($code, ['success' => false, 'errors' => [['code' => $api_code, 'message' => $message]], 'result' => null]); }
function bodies() { return array_map(function ($call) { return isset($call[1]['body']) ? json_decode($call[1]['body'], true) : null; }, $GLOBALS['calls']); }
function settings($overrides = []) { return $overrides + ['cloudflare_enabled' => 1, 'cloudflare_zone_id' => getenv('ARC_CF_ZONE'), 'cloudflare_api_token' => getenv('ARC_CF_TOKEN'), 'password' => 'redis-pass']; }
function start($overrides = []) { \AceMedia\RedisCache\CloudflarePurge::configure(settings($overrides)); \AceMedia\RedisCache\CloudflarePurge::boot(); }
function finish() { do_action('shutdown'); }
require getenv('ARC_CF_ROOT') . '/includes/class-logger.php';
require getenv('ARC_CF_ROOT') . '/includes/class-cloudflare-purge.php';
$transport = new ReflectionProperty('AceMedia\RedisCache\CloudflarePurge', 'transport');
$transport->setAccessible(true);
$transport->setValue(null, function ($url, $args) {
    $GLOBALS['calls'][] = [$url, $args];
    return $GLOBALS['responses'] ? array_shift($GLOBALS['responses']) : accepted();
});
use AceMedia\RedisCache\CloudflarePurge as CF;
PHP;
    }

    /**
     * Run a scenario and return what it put in $out, plus what the harness saw.
     *
     * @param string $scenario PHP that fills $out.
     * @param string $before   PHP to run before the class loads (constants).
     */
    private function scenario($scenario, $before = '') {
        $code = $before . "\n" . $this->prelude() . "\n\$out = [];\n" . $scenario
            . "\necho json_encode(['out' => \$out, 'calls' => count(\$GLOBALS['calls']), 'real_http' => \$GLOBALS['real_http']]);";
        $file = tempnam(sys_get_temp_dir(), 'arc-cf-run-');
        file_put_contents($file, "<?php\n" . $code);
        $env = 'ARC_CF_LOG=' . escapeshellarg($this->log) . ' ARC_CF_ROOT=' . escapeshellarg(self::$root)
            . ' ARC_CF_TOKEN=' . escapeshellarg(self::TOKEN) . ' ARC_CF_ZONE=' . escapeshellarg(self::ZONE);
        $raw = (string) shell_exec($env . ' ' . escapeshellarg(PHP_BINARY) . ' -n ' . escapeshellarg($file) . ' 2>&1');
        unlink($file);
        $data = json_decode($raw, true);
        $this->assertIsArray($data, 'Scenario did not finish: ' . $raw);
        $this->assertSame(0, $data['real_http'], 'A request went to the real HTTP API');
        return $data;
    }

    private function logged() {
        return (string) file_get_contents($this->log);
    }

    public function testNothingIsSentWhenSwitchedOffOrIncomplete() {
        foreach ([
            "['cloudflare_enabled' => 0]",
            "['cloudflare_api_token' => '']",
            "['cloudflare_zone_id' => '']",
            "['cloudflare_zone_id' => 'not-a-zone']",
            "['cloudflare_api_token' => \"bad token\\r\\nX-Evil: 1\"]",
        ] as $overrides) {
            $data = $this->scenario(
                'start(' . $overrides . ');'
                . '$out["hooked"] = array_keys($GLOBALS["actions"]);'
                // Even called directly, with no hooks, nothing may leave.
                . 'CF::on_paths_invalidated(["/news/"]); CF::on_site_invalidated(); CF::on_tags_invalidated(["post-1"]); CF::flush(); finish();'
                . '$out["test"] = CF::test();'
                . '$out["status_saved"] = isset($GLOBALS["options"]["aceredis_cloudflare_status"]);'
            );
            $this->assertSame([], $data['out']['hooked'], $overrides);
            $this->assertSame(0, $data['calls'], $overrides);
            $this->assertFalse($data['out']['test']['ok'], $overrides);
            $this->assertFalse($data['out']['status_saved'], $overrides);
        }
    }

    public function testDefaultsAreOff() {
        $data = $this->scenario('$out = CF::default_settings();');
        $this->assertSame(['cloudflare_enabled' => 0, 'cloudflare_zone_id' => '', 'cloudflare_api_token' => ''], $data['out']);
    }

    public function testPathsBecomeUrlsSentInBatchesAtShutdown() {
        $data = $this->scenario(
            'start();'
            . '$paths = []; for ($i = 1; $i <= 125; $i++) { $paths[] = "/p" . $i; $paths[] = "/p" . $i . "/"; }'
            . 'do_action("aceredis_paths_invalidated", $paths, 250);'
            . 'do_action("aceredis_paths_invalidated", ["/p1/", "/p2", "relative", "//other.example/x", "/bad path", ""], 2);'
            . '$out["before_shutdown"] = count($GLOBALS["calls"]);'
            . 'finish();'
            . '$out["bodies"] = bodies();'
            . '$out["url"] = $GLOBALS["calls"][0][0]; $out["args"] = $GLOBALS["calls"][0][1];'
            . '$out["status"] = CF::status();'
            . '$out["autoload"] = $GLOBALS["autoload"]["aceredis_cloudflare_status"];'
        );
        $out = $data['out'];
        $this->assertSame(0, $out['before_shutdown']);
        $this->assertSame(3, $data['calls']);
        $this->assertSame([100, 100, 50], array_map(function ($body) { return count($body['files']); }, $out['bodies']));
        $this->assertSame(['files'], array_keys($out['bodies'][0]));
        $this->assertSame('https://example.com/p1', $out['bodies'][0]['files'][0]);
        $this->assertSame('https://example.com/p1/', $out['bodies'][0]['files'][1]);
        $all = array_merge($out['bodies'][0]['files'], $out['bodies'][1]['files'], $out['bodies'][2]['files']);
        $this->assertCount(250, array_unique($all));
        $this->assertSame('https://api.cloudflare.com/client/v4/zones/' . self::ZONE . '/purge_cache', $out['url']);
        $this->assertSame('POST', $out['args']['method']);
        $this->assertSame(5, $out['args']['timeout']);
        $this->assertSame('Bearer ' . self::TOKEN, $out['args']['headers']['Authorization']);
        $this->assertStringNotContainsString('example.com', $out['args']['user-agent']);
        $this->assertTrue($out['status']['last_purge']['ok']);
        $this->assertSame(250, $out['status']['last_purge']['urls']);
        $this->assertSame('Purged 250 URLs.', $out['status']['last_purge']['summary']);
        $this->assertFalse($out['autoload']);
    }

    public function testBothSchemesOnlyWhenAsked() {
        $data = $this->scenario(
            '$GLOBALS["home"] = "http://Example.com:8080/blog";'
            . 'start(); $out["one"] = CF::build_urls(["/a/"]);'
            . 'add_filter("aceredis_cloudflare_schemes", function () { return ["https", "http", "ftp"]; });'
            . '$out["two"] = CF::build_urls(["/a/", "/a/"]);'
        );
        $this->assertSame(['http://example.com:8080/a/'], $data['out']['one']);
        $this->assertSame(['https://example.com:8080/a/', 'http://example.com:8080/a/'], $data['out']['two']);
    }

    public function testTooManyUrlsFallBackToAHostPurge() {
        $data = $this->scenario(
            'start(); add_filter("aceredis_cloudflare_max_urls", function () { return 10; });'
            . '$paths = []; for ($i = 1; $i <= 11; $i++) { $paths[] = "/p" . $i . "/"; }'
            . 'do_action("aceredis_paths_invalidated", $paths, 11); finish();'
            . '$out["bodies"] = bodies(); $out["purge"] = CF::status()["last_purge"];'
        );
        $this->assertSame([['hosts' => ['example.com']]], $data['out']['bodies']);
        $this->assertSame(['example.com'], $data['out']['purge']['hosts']);
        $this->assertSame(0, $data['out']['purge']['urls']);
    }

    public function testSiteWideActionsPurgeTheHostOnce() {
        foreach (['aceredis_cache_cleared', 'aceredis_page_epoch_bumped'] as $action) {
            $data = $this->scenario(
                'start(); do_action("aceredis_paths_invalidated", ["/news/"], 1); do_action("aceredis_cache_tags_invalidated", ["post-1"], 1);'
                . 'do_action("' . $action . '", "anything"); do_action("' . $action . '"); finish(); finish();'
                . '$out["bodies"] = bodies(); $out["summary"] = CF::status()["last_purge"]["summary"];'
            );
            $this->assertSame([['hosts' => ['example.com']]], $data['out']['bodies'], $action);
            $this->assertSame('Purged everything for example.com.', $data['out']['summary'], $action);
        }
    }

    public function testPurgeEverythingIsNeverSentWithoutTheFilter() {
        $refused = '$GLOBALS["responses"] = [refused(403, "Hostname purge is not available")];';
        $run = 'start(); do_action("aceredis_cache_cleared"); finish(); $out["bodies"] = bodies(); $out["purge"] = CF::status()["last_purge"];';

        $data = $this->scenario($refused . $run);
        $this->assertSame([['hosts' => ['example.com']]], $data['out']['bodies']);
        $this->assertFalse($data['out']['purge']['ok']);
        $this->assertFalse($data['out']['purge']['everything']);
        $this->assertStringContainsString('Hostname purge is not available', $data['out']['purge']['error']);

        // A truthy value that is not exactly true does not count.
        $data = $this->scenario($refused . 'add_filter("aceredis_cloudflare_allow_purge_everything", function () { return 1; });' . $run);
        $this->assertCount(1, $data['out']['bodies']);

        $allow = 'add_filter("aceredis_cloudflare_allow_purge_everything", function () { return true; });';
        $data = $this->scenario($refused . $allow . $run);
        $this->assertSame([['hosts' => ['example.com']], ['purge_everything' => true]], $data['out']['bodies']);
        $this->assertTrue($data['out']['purge']['ok']);
        $this->assertTrue($data['out']['purge']['everything']);

        // Allowed, but the host purge worked: the zone is left alone.
        $data = $this->scenario($allow . $run);
        $this->assertSame([['hosts' => ['example.com']]], $data['out']['bodies']);

        // Allowed, but the API could not be reached or asked us to slow down: not a refusal.
        $data = $this->scenario('$GLOBALS["responses"] = [null];' . $allow . $run);
        $this->assertCount(1, $data['out']['bodies']);
        $data = $this->scenario('$GLOBALS["responses"] = [refused(429, "Rate limited", 1134)];' . $allow . $run);
        $this->assertCount(1, $data['out']['bodies']);

        $everything = 0;
        foreach (file(self::$root . '/includes/class-cloudflare-purge.php') as $line) {
            $everything += (int) (strpos($line, "'purge_everything'") !== false);
        }
        $this->assertSame(1, $everything, 'purge_everything is built in exactly one place');
    }

    public function testTagsArePurgedInsteadOfUrls() {
        $data = $this->scenario(
            'start(); do_action("aceredis_paths_invalidated", ["/news/", "/news"], 2);'
            . 'do_action("aceredis_cache_tags_invalidated", ["post-123", "Site", "post-123", "has space", "a,b", ""], 123); finish();'
            . '$out["bodies"] = bodies(); $out["purge"] = CF::status()["last_purge"];'
        );
        $this->assertSame([['tags' => ['post-123', 'site']]], $data['out']['bodies']);
        $this->assertSame(2, $data['out']['purge']['tags']);
        $this->assertSame(0, $data['out']['purge']['urls']);

        $data = $this->scenario(
            'start(); $tags = []; for ($i = 1; $i <= 150; $i++) { $tags[] = "post-" . $i; }'
            . 'do_action("aceredis_cache_tags_invalidated", $tags, 0); finish(); $out["bodies"] = bodies();'
        );
        $this->assertSame([100, 50], array_map(function ($body) { return count($body['tags']); }, $data['out']['bodies']));

        $data = $this->scenario(
            'add_filter("aceredis_cloudflare_purge_by_tag", function () { return false; });'
            . 'start(); do_action("aceredis_paths_invalidated", ["/news/"], 1); do_action("aceredis_cache_tags_invalidated", ["post-123"], 123); finish();'
            . '$out["bodies"] = bodies();'
        );
        $this->assertSame([['files' => ['https://example.com/news/']]], $data['out']['bodies']);

        $data = $this->scenario(
            'add_filter("aceredis_cloudflare_purge_urls_with_tags", function () { return true; });'
            . 'start(); do_action("aceredis_paths_invalidated", ["/news/"], 1); do_action("aceredis_cache_tags_invalidated", ["post-123"], 123); finish();'
            . '$out["bodies"] = bodies();'
        );
        $this->assertSame([['tags' => ['post-123']], ['files' => ['https://example.com/news/']]], $data['out']['bodies']);
    }

    public function testATooManyRequestsAnswerStopsTheRequest() {
        $data = $this->scenario(
            '$GLOBALS["responses"] = [accepted(), refused(429, "Rate limited", 1134)];'
            . 'start(); $paths = []; for ($i = 1; $i <= 250; $i++) { $paths[] = "/p" . $i . "/"; }'
            . 'do_action("aceredis_paths_invalidated", $paths, 250); finish();'
            . '$out["first"] = CF::status()["last_purge"]; $out["calls_first"] = count($GLOBALS["calls"]);'
            // More work arriving later in the same request is not sent either.
            . 'CF::on_site_invalidated(); CF::flush();'
            . '$out["second"] = CF::status()["last_purge"]; $out["test"] = CF::test();'
        );
        $this->assertSame(2, $data['out']['calls_first']);
        $this->assertSame(2, $data['calls'] - 1, 'only the test call followed');
        $this->assertFalse($data['out']['first']['ok']);
        $this->assertTrue($data['out']['first']['rate_limited']);
        $this->assertSame(429, $data['out']['first']['http_code']);
        $this->assertSame(100, $data['out']['first']['urls']);
        $this->assertStringContainsString('429', $data['out']['first']['error']);
        $this->assertTrue($data['out']['second']['rate_limited']);
        $this->assertSame(0, $data['out']['second']['requests']);
    }

    public function testAFailureNeverRaisesAnError() {
        $data = $this->scenario(
            '$GLOBALS["responses"] = [null, ["response" => ["code" => 502], "body" => "<html>Bad gateway</html>"]];'
            . 'start(); do_action("aceredis_paths_invalidated", ["/a/"], 1); finish(); $out["first"] = CF::status()["last_purge"];'
            . 'do_action("aceredis_paths_invalidated", ["/b/"], 1); finish(); $out["second"] = CF::status()["last_purge"];'
            . '$t = new ReflectionProperty("AceMedia\\\\RedisCache\\\\CloudflarePurge", "transport"); $t->setAccessible(true);'
            . '$t->setValue(null, function () { $GLOBALS["calls"][] = ["threw", []]; throw new RuntimeException("boom " . getenv("ARC_CF_TOKEN")); });'
            . 'do_action("aceredis_paths_invalidated", ["/c/"], 1); finish(); $out["third"] = CF::status()["last_purge"];'
        );
        $this->assertFalse($data['out']['first']['ok']);
        $this->assertSame('No response.', $data['out']['first']['error']);
        $this->assertSame('HTTP 502', $data['out']['second']['error']);
        $this->assertSame('boom [token]', $data['out']['third']['error']);
        $this->assertSame(3, $data['calls'], 'no retries');
        $this->assertStringNotContainsString(self::TOKEN, $this->logged());
    }

    public function testTheTokenNeverAppearsInStatusRedactionStorageOrLogs() {
        $data = $this->scenario(
            // An API that echoes the token back in its error must not get it into the record.
            '$GLOBALS["responses"] = [refused(400, "Bad header: Bearer " . getenv("ARC_CF_TOKEN")), refused(403, "nope " . getenv("ARC_CF_TOKEN")), accepted()];'
            . 'start(); do_action("aceredis_paths_invalidated", ["/a/"], 1); finish();'
            . '$out["test"] = CF::test();'
            . '$out["status"] = CF::status();'
            . '$out["redacted"] = CF::redact(settings());'
            . '$out["redacted_short"] = CF::redact(["cloudflare_api_token" => "short"]);'
            . '$out["redacted_empty"] = CF::redact(["cloudflare_api_token" => ""]);'
            . '$out["stored"] = $GLOBALS["options"];'
            . 'ob_start(); CF::render_settings_section(settings()); $out["html"] = ob_get_clean();'
        );
        $encoded = json_encode($data['out']);
        $this->assertStringNotContainsString(self::TOKEN, $encoded);
        $this->assertStringNotContainsString(substr(self::TOKEN, 0, 12), $encoded);
        $this->assertSame('************9xYz', $data['out']['status']['token']);
        $this->assertSame('************9xYz', $data['out']['redacted']['cloudflare_api_token']);
        $this->assertSame('redis-pass', $data['out']['redacted']['password'], 'other keys are left alone');
        $this->assertSame('************', $data['out']['redacted_short']['cloudflare_api_token']);
        $this->assertSame('', $data['out']['redacted_empty']['cloudflare_api_token']);
        $this->assertStringContainsString('[token]', $data['out']['status']['last_purge']['error']);
        $log = $this->logged();
        $this->assertNotSame('', $log, 'failures are logged under WP_DEBUG');
        $this->assertStringNotContainsString(self::TOKEN, $log);
        $this->assertStringNotContainsString('9xYz', $log);
    }

    public function testSettingsSectionNeverPrintsTheToken() {
        $data = $this->scenario('ob_start(); CF::render_settings_section(settings()); $out["html"] = ob_get_clean();');
        $html = $data['out']['html'];
        $this->assertStringNotContainsString(self::TOKEN, $html);
        $this->assertMatchesRegularExpression('/<input type="hidden" name="aceredis_cache_settings\[cloudflare_enabled\]" value="0" \/>\s*<label[^>]*>\s*<input type="checkbox" name="aceredis_cache_settings\[cloudflare_enabled\]"[^>]*value="1" checked/', $html);
        $this->assertMatchesRegularExpression('/<input type="password" name="aceredis_cache_settings\[cloudflare_api_token\]"[^>]*value=""[^>]*placeholder="\*{12}9xYz"/', $html);
        $this->assertStringContainsString('name="aceredis_cache_settings[cloudflare_zone_id]"', $html);
        $this->assertStringContainsString('value="' . self::ZONE . '"', $html);
        $this->assertStringContainsString('https://www.cloudflare.com/terms/', $html);
        $this->assertStringContainsString('https://www.cloudflare.com/privacypolicy/', $html);
        $this->assertStringContainsString('aria-live="polite"', $html);
        $this->assertStringContainsString('id="ace-redis-cloudflare-test"', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('ACEREDIS_CLOUDFLARE_TOKEN', $html);
        $this->assertSame(0, $data['calls']);
    }

    public function testSanitiserKeepsTheSavedTokenAndChecksTheZone() {
        $data = $this->scenario(
            '$saved = settings();'
            . '$out["empty"] = CF::sanitize_settings(["cloudflare_enabled" => "1", "cloudflare_zone_id" => getenv("ARC_CF_ZONE"), "cloudflare_api_token" => ""], $saved);'
            . '$out["placeholder"] = CF::sanitize_settings(["cloudflare_api_token" => CF::redact($saved)["cloudflare_api_token"]], $saved);'
            . '$out["absent"] = CF::sanitize_settings(["host" => "127.0.0.1"], $saved);'
            . '$out["new"] = CF::sanitize_settings(["cloudflare_api_token" => "  a-brand-new-token_123  "], $saved);'
            . '$out["unsafe"] = CF::sanitize_settings(["cloudflare_api_token" => "evil\r\nX-Header: 1"], $saved);'
            . '$out["array"] = CF::sanitize_settings(["cloudflare_api_token" => ["x"], "cloudflare_zone_id" => ["y"]], $saved);'
            . '$out["clear"] = CF::sanitize_settings(["cloudflare_api_token" => "", "cloudflare_clear_token" => "1"], $saved);'
            . '$out["off"] = CF::sanitize_settings(["cloudflare_enabled" => "0"], $saved);'
            . '$out["zone_upper"] = CF::sanitize_settings(["cloudflare_zone_id" => " 0123456789ABCDEF0123456789ABCDEF "], []);'
            . '$out["zone_bad"] = CF::sanitize_settings(["cloudflare_zone_id" => "<script>alert(1)</script>"], $saved);'
            . '$out["zone_short"] = CF::sanitize_settings(["cloudflare_zone_id" => "abc123"], []);'
            . '$out["zone_empty"] = CF::sanitize_settings(["cloudflare_zone_id" => ""], $saved);'
            . '$out["fresh"] = CF::sanitize_settings([], []);'
        );
        $out = $data['out'];
        $keys = ['cloudflare_enabled', 'cloudflare_zone_id', 'cloudflare_api_token'];
        foreach ($out as $name => $result) {
            $this->assertSame($keys, array_keys($result), $name . ' returns only the Cloudflare keys');
        }
        foreach (['empty', 'placeholder', 'absent', 'unsafe', 'array', 'off'] as $name) {
            $this->assertSame(self::TOKEN, $out[$name]['cloudflare_api_token'], $name);
        }
        $this->assertSame('a-brand-new-token_123', $out['new']['cloudflare_api_token']);
        $this->assertSame('', $out['clear']['cloudflare_api_token']);
        $this->assertSame(1, $out['absent']['cloudflare_enabled']);
        $this->assertSame(0, $out['off']['cloudflare_enabled']);
        $this->assertSame(self::ZONE, $out['zone_upper']['cloudflare_zone_id']);
        $this->assertSame(self::ZONE, $out['zone_bad']['cloudflare_zone_id'], 'an invalid zone keeps the saved one');
        $this->assertSame(self::ZONE, $out['array']['cloudflare_zone_id']);
        $this->assertSame('', $out['zone_short']['cloudflare_zone_id']);
        $this->assertSame('', $out['zone_empty']['cloudflare_zone_id']);
        $this->assertSame(['cloudflare_enabled' => 0, 'cloudflare_zone_id' => '', 'cloudflare_api_token' => ''], $out['fresh']);
    }

    public function testConstantsWinOverSettings() {
        $before = 'define("ACEREDIS_CLOUDFLARE_TOKEN", "constant-token-ABCDEFGH-wxyz"); define("ACEREDIS_CLOUDFLARE_ZONE", "ffffffffffffffffffffffffffffffff");';
        $run = 'do_action("aceredis_paths_invalidated", ["/a/"], 1); finish();'
            . '$out["url"] = $GLOBALS["calls"][0][0] ?? ""; $out["auth"] = $GLOBALS["calls"][0][1]["headers"]["Authorization"] ?? "";'
            . '$out["status"] = CF::status();'
            . 'ob_start(); CF::render_settings_section(settings()); $out["html"] = ob_get_clean();';

        $data = $this->scenario('start();' . $run, $before);
        $this->assertSame('https://api.cloudflare.com/client/v4/zones/ffffffffffffffffffffffffffffffff/purge_cache', $data['out']['url']);
        $this->assertSame('Bearer constant-token-ABCDEFGH-wxyz', $data['out']['auth']);
        $this->assertSame('constant', $data['out']['status']['token_source']);
        $this->assertSame('constant', $data['out']['status']['zone_source']);
        $this->assertSame('************wxyz', $data['out']['status']['token']);
        $this->assertStringContainsString('ACEREDIS_CLOUDFLARE_TOKEN', $data['out']['html']);
        $this->assertStringContainsString('ACEREDIS_CLOUDFLARE_ZONE', $data['out']['html']);
        $this->assertStringContainsString('value="ffffffffffffffffffffffffffffffff"', $data['out']['html']);
        $this->assertStringNotContainsString('constant-token', $data['out']['html']);
        $this->assertSame(2, substr_count($data['out']['html'], 'disabled="disabled"'));

        // Constants supply the credentials, but the switch still has to be on.
        $data = $this->scenario('start(["cloudflare_enabled" => 0, "cloudflare_api_token" => "", "cloudflare_zone_id" => ""]);' . $run, $before);
        $this->assertSame(0, $data['calls']);
        $data = $this->scenario('start(["cloudflare_api_token" => "", "cloudflare_zone_id" => ""]);' . $run, $before);
        $this->assertSame(1, $data['calls']);
    }

    public function testTestReportsEachOutcomeInAPlainSentence() {
        $zone_ok = 'reply(200, ["success" => true, "errors" => [], "result" => ["id" => "x", "name" => "example.com"]])';
        $cases = [
            'ok' => ['[' . $zone_ok . ']', 1, true, 'It works'],
            'token_rejected' => ['[refused(403, "Authentication error", 10000), refused(401, "Invalid API Token", 1000)]', 2, false, 'rejected the token'],
            'zone_denied' => ['[refused(403, "Authentication error", 10000), reply(200, ["success" => true, "result" => ["status" => "active"]])]', 2, false, 'zone was not found or this token is not allowed'],
            'unreachable' => ['[null]', 1, false, 'Could not reach'],
            'rate_limited' => ['[refused(429, "Rate limited", 1134)]', 1, false, 'slow down'],
        ];
        foreach ($cases as $code => $case) {
            $data = $this->scenario('$GLOBALS["responses"] = ' . $case[0] . '; start(); $out["test"] = CF::test(); $out["calls"] = $GLOBALS["calls"]; $out["last"] = CF::status()["last_test"];');
            $this->assertSame($case[1], $data['calls'], $code);
            $this->assertSame($case[2], $data['out']['test']['ok'], $code);
            $this->assertSame($code, $data['out']['test']['code'], $code);
            $this->assertStringContainsString($case[3], $data['out']['test']['message'], $code);
            $this->assertSame($code, $data['out']['last']['code'], $code);
            foreach ($data['out']['calls'] as $call) {
                $this->assertSame('GET', $call[1]['method'], $code . ': the test only reads');
                $this->assertArrayNotHasKey('body', $call[1], $code);
            }
            $this->assertSame('https://api.cloudflare.com/client/v4/zones/' . self::ZONE, $data['out']['calls'][0][0], $code);
        }

        $data = $this->scenario('$GLOBALS["home"] = "https://another.test"; $GLOBALS["responses"] = [' . $zone_ok . ']; start(); $out["test"] = CF::test();');
        $this->assertTrue($data['out']['test']['ok']);
        $this->assertStringContainsString('check the zone ID', $data['out']['test']['message']);

        $data = $this->scenario('$GLOBALS["home"] = "https://www.example.com"; $GLOBALS["responses"] = [' . $zone_ok . ']; start(); $out["test"] = CF::test();');
        $this->assertStringNotContainsString('check the zone ID', $data['out']['test']['message']);
    }

    public function testRoutesAreRegisteredWithTheGivenPermissionCallback() {
        $data = $this->scenario(
            'function register_rest_route($ns, $route, $args) { $GLOBALS["routes"][] = [$ns, $route, $args["methods"], $args["permission_callback"]]; }'
            . 'CF::register_routes("ace-redis-cache/v1", "is_string"); $out = $GLOBALS["routes"];'
        );
        $this->assertSame([
            ['ace-redis-cache/v1', '/cloudflare/status', 'GET', 'is_string'],
            ['ace-redis-cache/v1', '/cloudflare/test', 'POST', 'is_string'],
        ], $data['out']);
    }

    public function testSourceFollowsTheHouseRules() {
        $source = file_get_contents(self::$root . '/includes/class-cloudflare-purge.php');
        $this->assertStringNotContainsString('error_log', $source);
        $this->assertStringNotContainsString('curl_', $source);
        $this->assertSame(1, substr_count($source, 'wp_remote_request('), 'one place sends requests');
        $this->assertGreaterThan(0, preg_match_all('/^(.*)#\[\\\\SensitiveParameter\](.*)$/m', $source, $m, PREG_SET_ORDER));
        foreach ($m as $line) {
            $this->assertSame('', trim($line[1]));
            $this->assertSame('', trim($line[2]));
        }
        $script = file_get_contents(self::$root . '/assets/src/js/components/cloudflare-panel.js');
        $this->assertStringContainsString('export function initCloudflarePanel($)', $script);
        $this->assertStringNotContainsString('.html(', $script);
        $this->assertStringNotContainsString('innerHTML', $script);
    }
}
