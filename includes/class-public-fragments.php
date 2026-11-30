<?php
/** Optional Varnish includes for explicitly registered, guest-visible text. */
namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) { exit; }

final class PublicFragments {
    private const PATH = '/aceredis-public-fragment/';
    private static $registry;
    private static $blocks = [];
    private static $active = false;
    public static $private_request = false;

    public static function has_token() {
        return defined('ACEREDIS_PUBLIC_ESI_TOKEN') && is_string(ACEREDIS_PUBLIC_ESI_TOKEN) && strlen(ACEREDIS_PUBLIC_ESI_TOKEN) >= 32;
    }

    /** Token-configured sites retain their opt-in until an explicit setting is saved. */
    public static function enabled(array $settings) {
        return self::has_token() && (!isset($settings['enable_esi']) || filter_var($settings['enable_esi'], FILTER_VALIDATE_BOOLEAN));
    }

    public static function boot(array $settings = []) {
        self::$active = self::enabled($settings);
        if (!self::has_token()) {
            return;
        }
        if (self::credentials()) {
            self::$private_request = true;
            add_action('send_headers', 'nocache_headers', PHP_INT_MAX);
        }
        add_action('parse_request', [__CLASS__, 'endpoint'], 1);
        if (!self::$active) { return; }
        add_filter('render_block', [__CLASS__, 'mark_public_block'], 20, 2);
        if (isset($_SERVER['HTTP_X_ACEREDIS_ESI']) && hash_equals(ACEREDIS_PUBLIC_ESI_TOKEN, wp_unslash((string) $_SERVER['HTTP_X_ACEREDIS_ESI'])) && self::guest_request()) {
            // The page store holds ordinary inline HTML. Only the outgoing Varnish response
            // is transformed, after ARC has served a stored page or captured a fresh render.
            ob_start([__CLASS__, 'transform']);
        }
    }

    private static function credentials() {
        return !empty($_SERVER['HTTP_COOKIE']) || !empty($_SERVER['HTTP_AUTHORIZATION'])
            || !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) || isset($_SERVER['PHP_AUTH_USER']) || isset($_SERVER['PHP_AUTH_PW']);
    }

    private static function guest_request() {
        return isset($_SERVER['REQUEST_METHOD']) && 'GET' === wp_unslash($_SERVER['REQUEST_METHOD']) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict allowlist comparison; normalising could turn a different method into GET.
            && empty($_SERVER['QUERY_STRING']) && !self::credentials();
    }

    private static function registry() {
        if (self::$registry === null) {
            self::$registry = [];
            foreach ((array) apply_filters('aceredis_public_fragments', []) as $name => $item) {
                if (is_string($name) && preg_match('/^[a-z][a-z0-9-]{0,47}$/D', $name) && is_array($item)
                    && isset($item['text'], $item['ttl']) && is_callable($item['text']) && (int) $item['ttl'] > 0) {
                    self::$registry[$name] = $item;
                    if (!empty($item['block']) && is_string($item['block'])) {
                        $block = $item['block'];
                        // Ambiguous mappings leave the original block alone.
                        self::$blocks[$block] = array_key_exists($block, self::$blocks) ? false : $name;
                    }
                }
            }
        }
        return self::$registry;
    }

    /** Theme integration. The callback supplies public text independent of the visitor. */
    public static function render($name) {
        $item = self::registry()[$name] ?? null;
        if (!$item) { return ''; }
        $text = esc_html((string) call_user_func($item['text']));
        if (!self::$active || !self::guest_request()) { return $text; }
        return '<span data-aceredis-public-fragment="' . esc_attr($name) . '">' . $text . '</span>';
    }

    /** Recognise only the registered dynamic block's own, context-independent public text. */
    public static function mark_public_block($html, $block) {
        if ($html === '' || !self::guest_request() || is_admin() || is_user_logged_in()
            || (defined('REST_REQUEST') && REST_REQUEST) || empty($block['blockName'])
            || !empty($block['attrs']) || !empty($block['innerBlocks'])) {
            return $html;
        }
        $registry = self::registry();
        $slug = self::$blocks[$block['blockName']] ?? false;
        if (!$slug || !class_exists('WP_Block_Type_Registry')) {
            return $html;
        }
        $type = \WP_Block_Type_Registry::get_instance()->get_registered($block['blockName']);
        if (!$type || !$type->is_dynamic() || !empty($type->uses_context)) {
            return $html;
        }
        $text = esc_html((string) call_user_func($registry[$slug]['text']));
        if ($text === '') {
            return $html;
        }
        $marker = '<span data-aceredis-public-fragment="' . esc_attr($slug) . '">' . $text . '</span>';
        if ($html === $text) {
            return $marker;
        }
        // Preserve the block's native single wrapper, including all attributes. A nested
        // element, contextual output or a different string cannot become a shared fragment.
        if (preg_match('~^(\s*<(p|span|div)(?:\s+[^<>]*)?>)([^<>]*)(</\2>\s*)$~iD', $html, $parts)
            && $parts[3] === $text) {
            return $parts[1] . $marker . $parts[4];
        }
        return $html;
    }

    private static function prefix() {
        return rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/') . self::PATH;
    }

    public static function endpoint() {
        $uri = isset($_SERVER['REQUEST_URI']) ? wp_unslash((string) $_SERVER['REQUEST_URI']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Match the exact route and registered slug; normalising could accept a different resource.
        $prefix = self::prefix();
        if (strpos($uri, $prefix) !== 0) { return; }
        $name = substr($uri, strlen($prefix));
        $item = self::$active ? (self::registry()[$name] ?? null) : null;
        if (!$item || !self::guest_request() || is_user_logged_in()) {
            status_header(404);
            nocache_headers();
            exit;
        }
        status_header(200);
        header('Content-Type: text/plain; charset=UTF-8');
        $text = esc_html((string) call_user_func($item['text']));
        foreach (headers_list() as $line) {
            if (stripos($line, 'Set-Cookie:') === 0 || preg_match('/^(?:Cache-Control|CDN-Cache-Control|Surrogate-Control):.*(?:private|no-store|no-cache)/i', $line)) {
                status_header(404); nocache_headers(); exit;
            }
        }
        header('Cache-Control: public, max-age=0, s-maxage=' . min(3600, (int) $item['ttl']));
        header('X-Content-Type-Options: nosniff');
        header('X-AceRedis-Public-Fragment: 1');
        echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped as text above, including for inclusion in HTML.
        exit;
    }

    /** Site code can invalidate a fragment through the existing Varnish purge integration. */
    public static function invalidate($name) {
        if (isset(self::registry()[$name])) {
            do_action('aceredis_paths_invalidated', [self::prefix() . $name]);
        }
    }

    public static function transform($html, $phase) {
        static $streamed = false;
        if (!(PHP_OUTPUT_HANDLER_FINAL & $phase)) { $streamed = true; return $html; }
        if ($streamed || ($phase & PHP_OUTPUT_HANDLER_CLEAN) || headers_sent() || http_response_code() !== 200 || is_user_logged_in()
            || strpos($html, 'data-aceredis-public-fragment=') === false || !self::guest_request()) { return $html; }
        $public = $document = false;
        foreach (headers_list() as $line) {
            if (preg_match('/^(?:Set-Cookie|Content-Encoding|Content-Range):/i', $line)
                || preg_match('/^(?:Cache-Control|CDN-Cache-Control|Surrogate-Control):.*(?:private|no-store|no-cache)/i', $line)) { return $html; }
            if (preg_match('/^Cache-Control:.*\bpublic\b/i', $line)) { $public = true; }
            if (stripos($line, 'Content-Type: text/html') === 0) { $document = true; }
        }
        // Varnish parses the whole document. Never opt in a response containing ESI
        // supplied by themes, content, or third-party plugins.
        if (!$public || !$document || preg_match('~<(?:/?esi:|!--\s*esi)~i', $html)) { return $html; }
        $count = 0;
        $result = preg_replace_callback('~<span data-aceredis-public-fragment="([a-z][a-z0-9-]{0,47})">([^<]*)</span>~', static function ($match) use (&$count) {
            if (!isset(self::registry()[$match[1]])) { return $match[0]; }
            ++$count;
            return '<esi:include src="' . esc_attr(self::prefix() . $match[1]) . '"/>';
        }, $html);
        if (!$count || !is_string($result)) { return $html; }
        header_remove('Content-Length');
        header_remove('ETag');
        header_remove('Last-Modified');
        header('X-AceRedis-Public-Shell: 1');
        return $result;
    }
}
