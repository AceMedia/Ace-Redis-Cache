<?php
/**
 * Edge cache headers: CDN-Cache-Control, cache tags and the stored form the drop-in replays.
 *
 * @package AceMedia\RedisCache
 */

use PHPUnit\Framework\TestCase;
use AceMedia\RedisCache\EdgeHeaders;

if (!function_exists('apply_filters')) {
    function apply_filters($hook_name, $value) {
        return $value;
    }
}
if (!function_exists('do_action')) {
    function do_action($hook_name, ...$args) {
        $GLOBALS['ace_test_actions'][] = array_merge([$hook_name], $args);
    }
}
if (!function_exists('is_multisite')) {
    function is_multisite() {
        return !empty($GLOBALS['ace_test_is_multisite']);
    }
}
if (!function_exists('get_current_blog_id')) {
    function get_current_blog_id() {
        return isset($GLOBALS['ace_test_blog_id']) ? (int) $GLOBALS['ace_test_blog_id'] : 1;
    }
}
if (!function_exists('get_object_taxonomies')) {
    function get_object_taxonomies($type, $output = 'names') {
        $all = isset($GLOBALS['ace_test_taxonomies'][$type]) ? $GLOBALS['ace_test_taxonomies'][$type] : [];
        $out = [];
        foreach ($all as $name => $public) {
            $out[$name] = (object) ['name' => $name, 'public' => $public];
        }
        return $output === 'objects' ? $out : array_keys($out);
    }
}
if (!function_exists('wp_get_object_terms')) {
    function wp_get_object_terms($post_id, $taxonomies, $args = []) {
        $ids = [];
        foreach ((array) $taxonomies as $taxonomy) {
            if (isset($GLOBALS['ace_test_terms'][$post_id][$taxonomy])) {
                $ids = array_merge($ids, $GLOBALS['ace_test_terms'][$post_id][$taxonomy]);
            }
        }
        return $ids;
    }
}
if (!function_exists('get_post')) {
    function get_post($id = null) {
        return isset($GLOBALS['ace_test_posts'][$id]) ? $GLOBALS['ace_test_posts'][$id] : null;
    }
}
foreach (['__', 'esc_html', 'esc_attr'] as $ace_edge_fn) {
    if (!function_exists($ace_edge_fn)) {
        eval('function ' . $ace_edge_fn . '($text) { return ' . ($ace_edge_fn === '__' ? '$text' : 'htmlspecialchars((string) $text, ENT_QUOTES)') . '; }');
    }
}

/** Stands in for the main query: flags answer the conditionals. */
class AceEdgeFakeQuery {
    public $posts = [];
    private $flags;
    private $object;
    private $vars;

    public function __construct(array $flags, $object = null, array $posts = [], array $vars = []) {
        $this->flags = $flags;
        $this->object = $object;
        $this->posts = $posts;
        $this->vars = $vars;
    }
    private function flag($name) { return in_array($name, $this->flags, true); }
    public function is_404() { return $this->flag('404'); }
    public function is_singular() { return $this->flag('singular'); }
    public function is_front_page() { return $this->flag('front_page'); }
    public function is_home() { return $this->flag('home'); }
    public function is_search() { return $this->flag('search'); }
    public function is_post_type_archive() { return $this->flag('post_type_archive'); }
    public function is_category() { return $this->flag('category'); }
    public function is_tag() { return $this->flag('tag'); }
    public function is_tax() { return $this->flag('tax'); }
    public function is_author() { return $this->flag('author'); }
    public function is_date() { return $this->flag('date'); }
    public function is_feed() { return $this->flag('feed'); }
    public function get_queried_object() { return $this->object; }
    public function get_queried_object_id() {
        if (is_object($this->object)) {
            foreach (['ID', 'term_id'] as $field) {
                if (isset($this->object->$field)) { return (int) $this->object->$field; }
            }
        }
        return 0;
    }
    public function get($key, $default = '') { return isset($this->vars[$key]) ? $this->vars[$key] : $default; }
}

class EdgeHeadersTest extends TestCase {

    private $p = '';
    private $on = ['edge_cache_tags' => 1, 'edge_cdn_cache_control' => 1];

    protected function setUp(): void {
        $GLOBALS['ace_test_is_multisite'] = false;
        $GLOBALS['ace_test_blog_id'] = 1;
        $GLOBALS['ace_test_actions'] = [];
        $GLOBALS['ace_test_taxonomies'] = ['post' => ['category' => true, 'post_tag' => true, 'internal_flag' => false]];
        $GLOBALS['ace_test_terms'] = [
            42 => ['category' => [7, 3], 'post_tag' => [11], 'internal_flag' => [99]],
        ];
        $GLOBALS['ace_test_terms'][43] = ['category' => [7]];
        $GLOBALS['ace_test_posts'] = [42 => $this->post(42)];
        $GLOBALS['arc_test_home'] = 'https://Example.com:8443/blog';
        $this->p = 's' . substr(md5('example.com/blog'), 0, 6) . '-';
    }

    /** Prefix each expected tag with the site hash. */
    private function tags(array $tags) {
        $p = $this->p;
        return array_map(function ($tag) use ($p) { return $p . $tag; }, $tags);
    }

    protected function tearDown(): void {
        $GLOBALS['ace_test_is_multisite'] = false;
        unset($GLOBALS['arc_test_home']);
    }

    private function post($id, $type = 'post', $author = 5) {
        return (object) ['ID' => $id, 'post_type' => $type, 'post_author' => $author];
    }

    public function testSettingsDefaultOffAndSanitiseOnlyOwnKeys() {
        $this->assertSame(['edge_cdn_cache_control' => 0, 'edge_cache_tags' => 0], EdgeHeaders::default_settings());
        $this->assertSame(
            ['edge_cdn_cache_control' => 1, 'edge_cache_tags' => 0],
            EdgeHeaders::sanitize_settings(['edge_cdn_cache_control' => 'yes', 'edge_cache_tags' => '0', 'ttl_page' => 99])
        );
        $this->assertSame([], EdgeHeaders::lines_for_query(new AceEdgeFakeQuery(['home']), [], 3600));
    }

    public function testSettingsRowsRenderBothCheckboxes() {
        ob_start();
        EdgeHeaders::render_settings_rows(['edge_cache_tags' => 1]);
        $html = ob_get_clean();
        $this->assertSame(2, substr_count($html, '<tr>'));
        foreach (['edge_cdn_cache_control', 'edge_cache_tags'] as $key) {
            $name = 'name="aceredis_cache_settings[' . $key . ']"';
            $this->assertSame(2, substr_count($html, $name), $key);
            $this->assertLessThan(strpos($html, 'type="checkbox" ' . $name), strpos($html, 'type="hidden" ' . $name), $key);
        }
        $this->assertSame(1, substr_count($html, 'checked="checked"'));
    }

    public function testTagsForASinglePost() {
        $post = $this->post(42);
        $tags = EdgeHeaders::tags_for_query(new AceEdgeFakeQuery(['singular'], $post, [$post]));
        $this->assertSame($this->tags(['site', 'post-42', 'type-post', 'author-5', 'term-3', 'term-7', 'term-11']), $tags);
        $this->assertNotContains($this->p . 'term-99', $tags, 'a private taxonomy must not leak into the tags');
    }

    public function testStaticFrontPageAlsoCarriesHome() {
        $page = $this->post(2, 'page', 1);
        $tags = EdgeHeaders::tags_for_query(new AceEdgeFakeQuery(['singular', 'front_page'], $page, [$page]));
        $this->assertSame($this->tags(['site', 'post-2', 'type-page', 'author-1', 'home']), $tags);
    }

    public function testTagsForArchives() {
        $loop = [$this->post(42), $this->post(43), 44];
        $term = (object) ['term_id' => 7, 'taxonomy' => 'category'];
        $this->assertSame(
            $this->tags(['site', 'archive-term-7', 'post-42', 'post-43', 'post-44']),
            EdgeHeaders::tags_for_query(new AceEdgeFakeQuery(['category'], $term, $loop))
        );
        $type = (object) ['name' => 'event'];
        $this->assertSame(
            $this->tags(['site', 'archive-event', 'post-42', 'post-43', 'post-44']),
            EdgeHeaders::tags_for_query(new AceEdgeFakeQuery(['post_type_archive'], $type, $loop, ['post_type' => 'event']))
        );
        $this->assertSame(
            $this->tags(['site', 'archive-author-5', 'feed', 'post-42']),
            EdgeHeaders::tags_for_query(new AceEdgeFakeQuery(['author', 'feed'], (object) ['ID' => 5], [$this->post(42)]))
        );
        $this->assertSame($this->tags(['site', 'archive-post', 'post-42']), EdgeHeaders::tags_for_query(new AceEdgeFakeQuery(['date'], null, [$this->post(42)])));
        $this->assertSame($this->tags(['site', 'search']), EdgeHeaders::tags_for_query(new AceEdgeFakeQuery(['search'])));
        $this->assertSame($this->tags(['site', '404']), EdgeHeaders::tags_for_query(new AceEdgeFakeQuery(['404'])));
    }

    public function testTagsForTheHomePage() {
        $tags = EdgeHeaders::tags_for_query(new AceEdgeFakeQuery(['home', 'front_page'], null, [$this->post(42), $this->post(43)]));
        $this->assertSame($this->tags(['site', 'home', 'archive-post', 'post-42', 'post-43']), $tags);
    }

    public function testTagsForPostCoverEveryListingItCanAppearIn() {
        $expected = $this->tags(['post-42', 'archive-post', 'archive-term-3', 'archive-term-7', 'archive-term-11', 'archive-author-5', 'home', 'feed']);
        $this->assertSame($expected, EdgeHeaders::tags_for_post($this->post(42)));
        $this->assertSame($expected, EdgeHeaders::tags_for_post(42), 'an ID is looked up');
        $this->assertSame($this->tags(['post-900', 'home', 'feed']), EdgeHeaders::tags_for_post(900), 'a deleted post still purges its own tag');
        foreach ($expected as $tag) {
            $this->assertDoesNotMatchRegularExpression('/^' . preg_quote($this->p, '/') . '(site$|type-|term-|author-)/', $tag);
        }
    }

    /** Purging one post reaches itself and its listings, never another single post. */
    public function testPurgingAPostNeverReachesAnotherSinglePost() {
        $other = $this->post(43);
        $single = EdgeHeaders::tags_for_query(new AceEdgeFakeQuery(['singular'], $other, [$other]));
        $this->assertContains($this->p . 'term-7', $single, 'same term');
        $this->assertContains($this->p . 'type-post', $single, 'same type');
        $this->assertContains($this->p . 'author-5', $single, 'same author');
        $purge = EdgeHeaders::tags_for_post($this->post(42));
        $this->assertSame([], array_values(array_intersect($purge, $single)));

        // Its own page and each listing that may show it are reached.
        $post = $this->post(42);
        $reached = function (array $page) use ($purge) { return (bool) array_intersect($purge, $page); };
        $this->assertTrue($reached(EdgeHeaders::tags_for_query(new AceEdgeFakeQuery(['singular'], $post, [$post]))));
        $this->assertTrue($reached(EdgeHeaders::tags_for_query(new AceEdgeFakeQuery(['category'], (object) ['term_id' => 7], [$other]))));
        $this->assertTrue($reached(EdgeHeaders::tags_for_query(new AceEdgeFakeQuery(['author'], (object) ['ID' => 5], [$other]))));
        $this->assertTrue($reached(EdgeHeaders::tags_for_query(new AceEdgeFakeQuery(['home'], null, [$other]))));
        $this->assertTrue($reached(EdgeHeaders::tags_for_query(new AceEdgeFakeQuery(['date'], null, [$other]))));
        $this->assertFalse($reached(EdgeHeaders::tags_for_query(new AceEdgeFakeQuery(['category'], (object) ['term_id' => 8], [$other]))));
    }

    public function testBothHeaderFormatsAndTheEdgeLifetime() {
        $lines = EdgeHeaders::header_lines(['site', 'post-42', 'term-7'], $this->on, 3600);
        $this->assertSame('public, max-age=3600', $lines['CDN-Cache-Control']);
        $this->assertSame('site,post-42,term-7', $lines['Cache-Tag']);
        $this->assertSame('site post-42 term-7', $lines['Surrogate-Key']);

        $this->assertArrayNotHasKey('CDN-Cache-Control', EdgeHeaders::header_lines(['site'], $this->on, 0));
        $this->assertSame(['CDN-Cache-Control' => 'public, max-age=60'], EdgeHeaders::header_lines(['site'], ['edge_cdn_cache_control' => 1], 60));
        $this->assertSame(['Cache-Tag' => 'site', 'Surrogate-Key' => 'site'], EdgeHeaders::header_lines(['site'], ['edge_cache_tags' => 1], 3600));
        $this->assertSame(['Cache-Tag' => 'site,post-42'], EdgeHeaders::without_lifetime(['CDN-Cache-Control' => 'public, max-age=60', 'Cache-Tag' => 'site,post-42']));
    }

    public function testATagCanNeverCarryASeparatorOrALineBreak() {
        $lines = EdgeHeaders::header_lines(['site', "post-1,evil\r\nSet-Cookie: x=1", 'a b'], ['edge_cache_tags' => 1], 0);
        $this->assertSame('site,post-1-evil-Set-Cookie-x-1,a-b', $lines['Cache-Tag']);
        $this->assertSame('site post-1-evil-Set-Cookie-x-1 a-b', $lines['Surrogate-Key']);
    }

    public function testSharedLifetimeMatchesThePageCacheHeaders() {
        $this->assertSame(3600, EdgeHeaders::shared_max_age([]));
        $this->assertSame(900, EdgeHeaders::shared_max_age(['ttl_page' => 900]));
        $this->assertSame(120, EdgeHeaders::shared_max_age(['ttl_page' => 900, 'browser_cache_max_age' => 120]));
        $this->assertSame(60, EdgeHeaders::shared_max_age(['browser_cache_max_age' => 5]));
        $this->assertSame(604800, EdgeHeaders::shared_max_age(['browser_cache_max_age' => 99999999]));
    }

    public function testLengthCapDropsWholeTagsFromTheEnd() {
        $tags = ['site', 'post-42'];
        for ($i = 1000; $i < 3000; $i++) {
            $tags[] = 'post-' . $i;
        }
        $lines = EdgeHeaders::header_lines($tags, ['edge_cache_tags' => 1], 0);
        foreach (['Cache-Tag' => ',', 'Surrogate-Key' => ' '] as $name => $separator) {
            $this->assertLessThanOrEqual(EdgeHeaders::MAX_LENGTH, strlen($lines[$name]));
            $kept = explode($separator, $lines[$name]);
            $this->assertSame($kept, array_slice($tags, 0, count($kept)), 'only whole tags, in order, from the front');
            $this->assertGreaterThan(300, count($kept));
            $this->assertLessThan(count($tags), count($kept));
        }
    }

    public function testLengthCapAlwaysKeepsTheSiteAndPrimaryTags() {
        $this->assertSame(['site', 'post-42'], EdgeHeaders::fit_tags(['site', 'post-42', 'term-7', 'term-8'], 5));
        $this->assertSame(['site', 'post-42'], EdgeHeaders::fit_tags(['site', 'post-42', 'term-7', 'term-8'], 17));
        $this->assertSame(['site', 'post-42', 'term-7'], EdgeHeaders::fit_tags(['site', 'post-42', 'term-7', 'term-8'], 19));
        $this->assertSame(['site', 'post-42', 'term-7', 'term-8'], EdgeHeaders::fit_tags(['site', 'post-42', 'term-7', 'term-8'], 26));
    }

    public function testSitePrefixIsAHashOfTheHomeHostAndPath() {
        $hash = substr(md5('example.com/blog'), 0, 6);
        $this->assertSame($hash, EdgeHeaders::site_hash(), 'host lower-cased, port dropped, no trailing slash');
        $this->assertSame('s' . $hash . '-', EdgeHeaders::tag_prefix());
        $this->assertSame('s' . $hash . '-site', EdgeHeaders::site_tag());
        $GLOBALS['arc_test_home'] = 'https://example.com/blog/';
        $this->assertSame($hash, EdgeHeaders::site_hash());

        // Each blog of a multisite has its own home URL, so the hash alone separates them.
        $GLOBALS['ace_test_is_multisite'] = true;
        $GLOBALS['arc_test_home'] = 'https://example.com/shop';
        $other = EdgeHeaders::site_hash();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{6}$/', $other);
        $this->assertNotSame($hash, $other);
        $this->assertSame('s' . $other . '-post-42', EdgeHeaders::tags_for_post($this->post(42))[0]);
        $GLOBALS['arc_test_home'] = 'https://example.org';
        $this->assertSame(substr(md5('example.org'), 0, 6), EdgeHeaders::site_hash());
    }

    public function testEncodeDecodeRoundTrip() {
        $lines = EdgeHeaders::header_lines(['site', 'post-42', 'term-7'], $this->on, 3600);
        $stored = EdgeHeaders::encode($lines);
        $this->assertSame("CDN-Cache-Control: public, max-age=3600\nCache-Tag: site,post-42,term-7\nSurrogate-Key: site post-42 term-7", $stored);
        $this->assertSame($lines, EdgeHeaders::decode($stored));
        $this->assertSame('ace:1:edge:abc', EdgeHeaders::store_key('abc'));
        $this->assertSame('', EdgeHeaders::encode([]));
        $this->assertSame([], EdgeHeaders::decode(''));
        $this->assertSame([], EdgeHeaders::decode(false));
    }

    public function testDecodeRejectsInjectedLines() {
        $this->assertSame([], EdgeHeaders::decode('Set-Cookie: x'));
        $this->assertSame([], EdgeHeaders::decode('Location: example'));
        $this->assertSame(
            ['Cache-Tag' => 'site,post-42'],
            EdgeHeaders::decode("Set-Cookie: x=1\nCache-Tag: site,post-42\nX-Other: 1\nnot a header")
        );
        // A carriage return or any other control character sinks the whole line.
        $this->assertSame([], EdgeHeaders::decode("Cache-Tag: site\r"));
        $this->assertSame(['Cache-Tag' => 'site'], EdgeHeaders::decode("Cache-Tag: site\r\nSet-Cookie: x=1\nCache-Tag: site"));
        $this->assertSame([], EdgeHeaders::decode("Cache-Tag: site\0Set-Cookie: x"));
        $this->assertSame([], EdgeHeaders::decode('Cache-Tag: a;b'));
        $this->assertSame([], EdgeHeaders::decode('Cache-Tag: a:b'));
        $this->assertSame([], EdgeHeaders::decode('Cache-Tag:site'));
        // encode() refuses the same things, so a bad value is never stored in the first place.
        $this->assertSame('', EdgeHeaders::encode(['Set-Cookie' => 'x', 'Cache-Tag' => "site\nSet-Cookie: x"]));
    }

    /** The plain PHP the drop-in uses must agree with decode() on what is safe. */
    public function testDropinPatternAgreesWithDecode() {
        $pattern = '/^(CDN-Cache-Control|Cache-Tag|Surrogate-Key): [A-Za-z0-9_.,=\- ]{1,16384}$/D';
        $cases = [
            'Cache-Tag: site,post-42', 'Surrogate-Key: site post-42', 'CDN-Cache-Control: public, max-age=3600',
            'Set-Cookie: x', "Cache-Tag: site\r", 'Cache-Tag: a;b', 'X-Other: 1', 'Cache-Tag:site', 'Cache-Tag: ',
        ];
        foreach ($cases as $line) {
            $this->assertSame(EdgeHeaders::decode($line) !== [], preg_match($pattern, $line) === 1, $line);
        }
    }

    public function testInvalidationReportsTheTags() {
        $this->assertSame([], EdgeHeaders::on_post_invalidated(42, []));
        $this->assertSame([], EdgeHeaders::on_site_invalidated(['edge_cdn_cache_control' => 1]));
        $this->assertSame([], EdgeHeaders::on_post_invalidated(0, $this->on));

        $GLOBALS['ace_test_actions'] = [];
        $tags = EdgeHeaders::on_post_invalidated(42, $this->on);
        $this->assertSame(EdgeHeaders::tags_for_post(42), $tags);
        $this->assertContains($this->p . 'post-42', $tags);
        $this->assertNotContains(EdgeHeaders::site_tag(), $tags, 'a post edit must never purge the whole site');
        $this->assertSame([$this->p . 'site'], EdgeHeaders::on_site_invalidated($this->on));

        // Another test file may have declared do_action first; only check the recording when it is ours.
        if (!empty($GLOBALS['ace_test_actions'])) {
            $this->assertSame(['aceredis_cache_tags_invalidated', $tags, 42], $GLOBALS['ace_test_actions'][0]);
            $this->assertSame(['aceredis_cache_tags_invalidated', [$this->p . 'site'], 0], $GLOBALS['ace_test_actions'][1]);
        }
    }
}
