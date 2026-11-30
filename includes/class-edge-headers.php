<?php
/**
 * Optional headers for an edge cache or reverse proxy in front of the site.
 *
 * Two independent settings, both off by default and neither needing an outside service:
 *
 * - CDN-Cache-Control, so the edge lifetime can be stated apart from the browser lifetime.
 * - Cache tags on every page (Cache-Tag and Surrogate-Key), and the same tags handed to an
 *   action when a post's pages are invalidated, so a purge integration can purge by tag.
 *
 * Everything here is static and free of side effects until send() or one of the
 * invalidation methods is called, so the page cache wires it in with one-line calls.
 *
 * @package AceMedia\RedisCache
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) {
    exit;
}

class EdgeHeaders {

    /** The tag every page carries, so the whole site can be purged with one tag. */
    const SITE_TAG = 'site';

    /** Default ceiling for one tag header's value, in bytes. */
    const MAX_LENGTH = 4000;

    /** Raw Redis key prefix for the stored header lines of a page: this plus the page's cache key. */
    const STORE_PREFIX = 'ace:1:edge:';

    /** Header that carries the edge lifetime. */
    const LIFETIME_HEADER = 'CDN-Cache-Control';

    // ---------------------------------------------------------------------
    // Settings
    // ---------------------------------------------------------------------

    /** @return array */
    public static function default_settings() {
        return [
            'edge_cdn_cache_control' => 0,
            'edge_cache_tags'        => 0,
        ];
    }

    /**
     * Sanitise only the keys this class owns.
     *
     * @param array $input Raw settings.
     * @return array
     */
    public static function sanitize_settings(array $input): array {
        $out = [];
        foreach (self::default_settings() as $key => $default) {
            $out[$key] = !empty($input[$key]) ? 1 : 0;
        }
        return $out;
    }

    /** @return bool */
    public static function tags_enabled(array $settings) {
        return !empty($settings['edge_cache_tags']);
    }

    /** @return bool */
    public static function lifetime_enabled(array $settings) {
        return !empty($settings['edge_cdn_cache_control']);
    }

    /** True when either setting is on: the cheap test before doing any work. */
    public static function is_active(array $settings) {
        return self::tags_enabled($settings) || self::lifetime_enabled($settings);
    }

    /**
     * Echo the two settings rows.
     *
     * @param array  $settings Current settings.
     * @param string $markup   'table' for <tr><th><td> rows, 'div' for the settings page's own row markup.
     */
    public static function render_settings_rows(array $settings, $markup = 'table') {
        $rows = [
            'edge_cdn_cache_control' => [
                __('CDN-Cache-Control header', 'ace-redis-cache'),
                __('Send a CDN-Cache-Control header on cached pages so an edge cache or proxy can keep a page for the shared lifetime whatever the browser is told.', 'ace-redis-cache'),
            ],
            'edge_cache_tags' => [
                __('Cache tag headers', 'ace-redis-cache'),
                __('Send Cache-Tag and Surrogate-Key headers naming the post, type, terms and archives behind each page, and pass the same tags to the aceredis_cache_tags_invalidated action when a post changes.', 'ace-redis-cache'),
            ],
        ];
        $div = ($markup === 'div');
        foreach ($rows as $key => $text) {
            $name = 'aceredis_cache_settings[' . $key . ']';
            echo $div ? '<div class="setting-row"><div class="setting-label">' : '<tr><th scope="row">';
            echo '<label for="' . esc_attr($key) . '">' . esc_html($text[0]) . '</label>';
            echo $div ? '</div><div class="setting-field">' : '</th><td>';
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="0" />';
            echo '<input type="checkbox" name="' . esc_attr($name) . '" id="' . esc_attr($key) . '" value="1"' . (!empty($settings[$key]) ? ' checked="checked"' : '') . ' />';
            echo '<p class="description">' . esc_html($text[1]) . '</p>';
            echo $div ? '</div></div>' : '</td></tr>';
        }
    }

    // ---------------------------------------------------------------------
    // Tags
    // ---------------------------------------------------------------------

    /**
     * Site prefix, so two sites behind one edge never share a tag.
     *
     * "s<site hash>-" on every install, because one edge zone or proxy can hold several
     * unrelated sites. Each blog of a multisite has its own home URL, so the hash alone
     * tells them apart. Return an empty string from the filter for unprefixed tags.
     *
     * @return string
     */
    public static function tag_prefix() {
        $prefix = 's' . self::site_hash() . '-';
        $prefix = apply_filters('aceredis_cache_tag_prefix', $prefix);
        return is_string($prefix) ? self::clean_tag($prefix) : '';
    }

    /**
     * Six hex characters naming this site: from its home host (lower case, no port) and
     * home path (no trailing slash).
     *
     * @return string
     */
    public static function site_hash() {
        $home = function_exists('home_url') ? (string) home_url('/') : '';
        $host = wp_parse_url($home, PHP_URL_HOST);
        $path = wp_parse_url($home, PHP_URL_PATH);
        $host = is_string($host) ? strtolower($host) : '';
        $path = is_string($path) ? rtrim($path, '/') : '';
        return substr(md5($host . $path), 0, 6);
    }

    /** The prefixed site-wide tag. */
    public static function site_tag() {
        return self::tag_prefix() . self::SITE_TAG;
    }

    /**
     * Tags for the page being rendered.
     *
     * The list is ordered by importance: the site tag first, the page's own primary tag
     * second, then everything else. The length cap relies on that order.
     *
     * @param object $wp_query The main query, or anything with the same conditional methods.
     * @return array Prefixed tags.
     */
    public static function tags_for_query($wp_query) {
        $tags = [];
        if (is_object($wp_query)) {
            $posts = (isset($wp_query->posts) && is_array($wp_query->posts)) ? $wp_query->posts : [];
            $object = self::ask($wp_query, 'get_queried_object', null);

            if (self::ask($wp_query, 'is_404')) {
                $tags[] = '404';
            } elseif (self::ask($wp_query, 'is_singular')) {
                $post = is_object($object) ? $object : (isset($posts[0]) ? $posts[0] : null);
                $tags = self::post_tags($post);
                if (self::ask($wp_query, 'is_front_page')) {
                    $tags[] = 'home';
                }
            } else {
                if (self::ask($wp_query, 'is_search')) {
                    $tags[] = 'search';
                }
                if (self::ask($wp_query, 'is_home') || self::ask($wp_query, 'is_front_page')) {
                    $tags[] = 'home';
                    $tags[] = 'archive-post';
                    // A static page set as the posts page is the queried object here.
                    if (is_object($object) && isset($object->ID, $object->post_type)) {
                        $tags[] = 'post-' . (int) $object->ID;
                    }
                } elseif (self::ask($wp_query, 'is_post_type_archive')) {
                    $types = self::ask($wp_query, 'get', '', ['post_type']);
                    if (is_object($object) && isset($object->name) && !isset($object->term_id)) {
                        $types = $object->name;
                    }
                    foreach ((array) $types as $type) {
                        if (is_string($type) && $type !== '') {
                            $tags[] = 'archive-' . $type;
                        }
                    }
                } elseif (self::ask($wp_query, 'is_category') || self::ask($wp_query, 'is_tag') || self::ask($wp_query, 'is_tax')) {
                    if (is_object($object) && isset($object->term_id)) {
                        $tags[] = 'archive-term-' . (int) $object->term_id;
                    }
                } elseif (self::ask($wp_query, 'is_author')) {
                    $author = (int) self::ask($wp_query, 'get_queried_object_id', 0);
                    if ($author > 0) {
                        $tags[] = 'archive-author-' . $author;
                    }
                } elseif (self::ask($wp_query, 'is_date')) {
                    $tags[] = 'archive-post';
                }
                if (self::ask($wp_query, 'is_feed')) {
                    $tags[] = 'feed';
                }
                // Every post in the listing, so editing one of them can purge the listing.
                foreach ($posts as $post) {
                    $id = is_object($post) ? (isset($post->ID) ? (int) $post->ID : 0) : (int) $post;
                    if ($id > 0) {
                        $tags[] = 'post-' . $id;
                    }
                }
            }
        }
        return self::finish($tags, ['type' => 'query', 'query' => $wp_query], true);
    }

    /**
     * Tags to purge when a post changes: the post itself and every listing it can appear in.
     *
     * Listings have names of their own (archive-...), which single posts never carry, so
     * purging these tags reaches no other single post. The site tag is left out for the
     * same reason: it would clear everything.
     *
     * @param object|int $post Post object or ID.
     * @return array Prefixed tags.
     */
    public static function tags_for_post($post) {
        $id = is_object($post) ? (isset($post->ID) ? (int) $post->ID : 0) : (int) $post;
        if (!is_object($post) && $id > 0 && function_exists('get_post')) {
            $found = get_post($id);
            $post = is_object($found) ? $found : null;
        }
        $tags = $id > 0 ? ['post-' . $id] : [];
        if (is_object($post) && isset($post->ID)) {
            $type = isset($post->post_type) ? (string) $post->post_type : '';
            if ($type !== '') {
                $tags[] = 'archive-' . $type;
            }
            foreach (self::term_ids($id, $type) as $term_id) {
                $tags[] = 'archive-term-' . $term_id;
            }
            $author = isset($post->post_author) ? (int) $post->post_author : 0;
            if ($author > 0) {
                $tags[] = 'archive-author-' . $author;
            }
        } else {
            // The post is already gone: its own tag is all that can still be known.
            $post = null;
        }
        $tags[] = 'home';
        $tags[] = 'feed';
        return self::finish($tags, ['type' => 'post', 'post_id' => $id, 'post' => $post], false);
    }

    /**
     * Unprefixed tags describing one post: itself first, then type, author and terms.
     *
     * @param object|null $post Post object.
     * @return array
     */
    private static function post_tags($post) {
        if (!is_object($post) || !isset($post->ID)) {
            return [];
        }
        $id = (int) $post->ID;
        $type = isset($post->post_type) ? (string) $post->post_type : '';
        $tags = ['post-' . $id];
        if ($type !== '') {
            $tags[] = 'type-' . $type;
        }
        $author = isset($post->post_author) ? (int) $post->post_author : 0;
        if ($author > 0) {
            $tags[] = 'author-' . $author;
        }
        foreach (self::term_ids($id, $type) as $term_id) {
            $tags[] = 'term-' . $term_id;
        }
        return $tags;
    }

    /**
     * Term IDs of a post across its public taxonomies.
     *
     * @return int[]
     */
    private static function term_ids($post_id, $type) {
        if ($type === '' || !function_exists('get_object_taxonomies')) {
            return [];
        }
        $taxonomies = [];
        foreach ((array) get_object_taxonomies($type, 'objects') as $key => $taxonomy) {
            if (is_object($taxonomy)) {
                if (!empty($taxonomy->public) && isset($taxonomy->name)) {
                    $taxonomies[] = (string) $taxonomy->name;
                }
            } elseif (is_string($taxonomy) && $taxonomy !== '') {
                $taxonomies[] = $taxonomy;
            }
        }
        if (!$taxonomies) {
            return [];
        }
        $ids = [];
        if (function_exists('get_the_terms')) {
            // Reads the term cache the loop has already primed.
            foreach ($taxonomies as $taxonomy) {
                $terms = get_the_terms($post_id, $taxonomy);
                if (is_array($terms)) {
                    foreach ($terms as $term) {
                        if (is_object($term) && isset($term->term_id)) {
                            $ids[] = (int) $term->term_id;
                        }
                    }
                }
            }
        } elseif (function_exists('wp_get_object_terms')) {
            $found = wp_get_object_terms($post_id, $taxonomies, ['fields' => 'ids']);
            if (is_array($found)) {
                $ids = array_map('intval', $found);
            }
        }
        $ids = array_values(array_unique(array_filter($ids)));
        sort($ids);
        return $ids;
    }

    /** Call a conditional on a duck-typed query object; absent methods answer with the default. */
    private static function ask($query, $method, $default = false, array $args = []) {
        if (!is_object($query) || !method_exists($query, $method)) {
            return $default;
        }
        return call_user_func_array([$query, $method], $args);
    }

    /** Put the site tag first when wanted, apply the filter, then clean, prefix and de-duplicate. */
    private static function finish(array $tags, array $context, $with_site) {
        if ($with_site) {
            array_unshift($tags, self::SITE_TAG);
        }
        $filtered = apply_filters('aceredis_cache_tags', $tags, $context);
        if (is_array($filtered)) {
            $tags = $filtered;
        }
        $prefix = self::tag_prefix();
        $out = [];
        foreach ($tags as $tag) {
            if (!is_scalar($tag)) {
                continue;
            }
            $tag = self::clean_tag((string) $tag);
            if ($tag !== '') {
                $out[$prefix . $tag] = true;
            }
        }
        // array_keys turns a numeric tag such as 404 into an integer.
        return array_map('strval', array_keys($out));
    }

    /** A tag may only hold letters, digits, dot, underscore and hyphen. */
    private static function clean_tag($tag) {
        $clean = preg_replace('/[^A-Za-z0-9_.\-]+/', '-', (string) $tag);
        return is_string($clean) ? substr($clean, 0, 120) : '';
    }

    // ---------------------------------------------------------------------
    // Headers
    // ---------------------------------------------------------------------

    /**
     * The shared lifetime the page cache advertises as s-maxage, from the same settings.
     *
     * @return int Seconds.
     */
    public static function shared_max_age(array $settings) {
        $age = (int) (isset($settings['browser_cache_max_age']) ? $settings['browser_cache_max_age'] : (isset($settings['ttl_page']) ? $settings['ttl_page'] : 3600));
        return max(60, min(604800, $age));
    }

    /** Header names that carry the tags. */
    public static function tag_header_names() {
        $names = apply_filters('aceredis_cache_tag_headers', ['Cache-Tag', 'Surrogate-Key']);
        $out = [];
        foreach ((array) $names as $name) {
            if (is_string($name) && preg_match('/^[A-Za-z][A-Za-z0-9\-]{0,63}$/D', $name) && strcasecmp($name, self::LIFETIME_HEADER) !== 0) {
                $out[] = $name;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Build the header lines for a page.
     *
     * @param array $tags     Tags in order of importance (site tag, primary tag, the rest).
     * @param array $settings Plugin settings.
     * @param int   $s_maxage Edge lifetime in seconds; zero or less leaves CDN-Cache-Control out.
     * @return array Header name => value.
     */
    public static function header_lines(array $tags, array $settings, $s_maxage) {
        $lines = [];
        if (self::lifetime_enabled($settings)) {
            $age = (int) apply_filters('aceredis_cdn_cache_control_max_age', (int) $s_maxage, $settings);
            if ($age > 0) {
                $lines[self::LIFETIME_HEADER] = 'public, max-age=' . $age;
            }
        }
        if (self::tags_enabled($settings)) {
            $clean = [];
            foreach ($tags as $tag) {
                $tag = is_scalar($tag) ? self::clean_tag((string) $tag) : '';
                if ($tag !== '') {
                    $clean[$tag] = true;
                }
            }
            $clean = array_map('strval', array_keys($clean));
            if ($clean) {
                $max = (int) apply_filters('aceredis_cache_tag_max_length', self::MAX_LENGTH);
                foreach (self::tag_header_names() as $name) {
                    $separator = (strcasecmp($name, 'Surrogate-Key') === 0) ? ' ' : ',';
                    $separator = apply_filters('aceredis_cache_tag_separator', $separator, $name);
                    $separator = ($separator === ' ') ? ' ' : ',';
                    $lines[$name] = implode($separator, self::fit_tags($clean, $max, 1));
                }
            }
        }
        return $lines;
    }

    /**
     * Drop whole tags from the end until the joined value fits.
     *
     * The first two tags (the site tag and the page's primary tag) are always kept.
     *
     * @param array $tags             Clean tags.
     * @param int   $max              Byte ceiling for the joined value.
     * @param int   $separator_length Bytes between two tags.
     * @return array
     */
    public static function fit_tags(array $tags, $max, $separator_length = 1) {
        $tags = array_values($tags);
        $max = (int) $max;
        if ($max <= 0) {
            return $tags;
        }
        $kept = [];
        $length = 0;
        foreach ($tags as $index => $tag) {
            $cost = strlen($tag) + ($kept ? (int) $separator_length : 0);
            if ($index >= 2 && $length + $cost > $max) {
                break;
            }
            $kept[] = $tag;
            $length += $cost;
        }
        return $kept;
    }

    /**
     * Everything in one call: the header lines for the page a query describes.
     *
     * @param object $wp_query The main query.
     * @param array  $settings Plugin settings.
     * @param int    $s_maxage Edge lifetime, or zero when this response must not be kept.
     * @return array Header name => value; empty when both settings are off.
     */
    public static function lines_for_query($wp_query, array $settings, $s_maxage) {
        if (!self::is_active($settings)) {
            return [];
        }
        $tags = self::tags_enabled($settings) ? self::tags_for_query($wp_query) : [];
        return self::header_lines($tags, $settings, $s_maxage);
    }

    /** The same lines with the edge lifetime taken out: what a miss sends while the stored copy keeps it. */
    public static function without_lifetime(array $lines) {
        unset($lines[self::LIFETIME_HEADER]);
        return $lines;
    }

    /**
     * Send header lines if the response headers have not gone yet.
     *
     * @param array $lines Header name => value.
     * @return bool Whether anything was sent.
     */
    public static function send(array $lines) {
        if (!$lines || headers_sent()) {
            return false;
        }
        $sent = false;
        foreach ($lines as $name => $value) {
            if (!self::valid_line((string) $name, $value, null)) {
                continue;
            }
            header($name . ': ' . $value, true);
            $sent = true;
        }
        return $sent;
    }

    // ---------------------------------------------------------------------
    // Stored form, read by the drop-in before WordPress loads
    // ---------------------------------------------------------------------

    /** Raw Redis key holding a page's stored header lines. */
    public static function store_key($cache_key) {
        return self::STORE_PREFIX . $cache_key;
    }

    /**
     * Pack header lines as one "Name: value" per line.
     *
     * @param array $lines Header name => value.
     * @return string Empty when there is nothing safe to store.
     */
    public static function encode(array $lines) {
        $out = [];
        foreach ($lines as $name => $value) {
            if (self::valid_line((string) $name, $value, null)) {
                $out[] = $name . ': ' . $value;
            }
        }
        return implode("\n", $out);
    }

    /**
     * Unpack stored header lines.
     *
     * Anything that is not a plain line with an allowed name is dropped, so a corrupted
     * or tampered value can never add a header of its own.
     *
     * @param mixed      $string  Stored value.
     * @param array|null $allowed Allowed header names; default is CDN-Cache-Control plus the tag headers.
     * @return array Header name => value.
     */
    public static function decode($string, $allowed = null) {
        if (!is_string($string) || $string === '' || strlen($string) > 65536) {
            return [];
        }
        if (!is_array($allowed)) {
            $allowed = array_merge([self::LIFETIME_HEADER], self::tag_header_names());
        }
        $lines = [];
        foreach (explode("\n", $string) as $line) {
            $at = strpos($line, ': ');
            if ($at === false) {
                continue;
            }
            $name = substr($line, 0, $at);
            $value = substr($line, $at + 2);
            if (self::valid_line($name, $value, $allowed)) {
                foreach ($allowed as $canonical) {
                    if (strcasecmp($canonical, $name) === 0) {
                        $lines[$canonical] = $value;
                        break;
                    }
                }
            }
        }
        return $lines;
    }

    /**
     * A header this class is willing to send or store.
     *
     * @param string     $name    Header name.
     * @param mixed      $value   Header value.
     * @param array|null $allowed Allowed names, or null for the current defaults.
     * @return bool
     */
    private static function valid_line($name, $value, $allowed) {
        if (!is_string($value) || $value === '') {
            return false;
        }
        if (!is_array($allowed)) {
            $allowed = array_merge([self::LIFETIME_HEADER], self::tag_header_names());
        }
        $known = false;
        foreach ($allowed as $candidate) {
            if (is_string($candidate) && strcasecmp($candidate, $name) === 0) {
                $known = true;
                break;
            }
        }
        // Letters, digits and the few marks tags and "public, max-age=N" need: no control
        // characters, colons, semicolons or quotes, so nothing can break out of the line.
        return $known && preg_match('/^[A-Za-z0-9_.,=\- ]{1,16384}$/D', $value) === 1;
    }

    // ---------------------------------------------------------------------
    // Invalidation
    // ---------------------------------------------------------------------

    /**
     * Tell purge integrations which tags a changed post touches.
     *
     * @param int        $post_id  Post whose pages were invalidated.
     * @param array|null $settings Plugin settings; read from the store when omitted.
     * @return array The tags passed to the action; empty when cache tags are off.
     */
    public static function on_post_invalidated($post_id, $settings = null) {
        $post_id = (int) $post_id;
        if ($post_id <= 0 || !self::tags_enabled(self::settings($settings))) {
            return [];
        }
        $tags = self::tags_for_post($post_id);
        if ($tags) {
            do_action('aceredis_cache_tags_invalidated', $tags, $post_id);
        }
        return $tags;
    }

    /**
     * Tell purge integrations the whole site was invalidated.
     *
     * @param array|null $settings Plugin settings; read from the store when omitted.
     * @return array The single site tag; empty when cache tags are off.
     */
    public static function on_site_invalidated($settings = null) {
        if (!self::tags_enabled(self::settings($settings))) {
            return [];
        }
        $tags = [self::site_tag()];
        do_action('aceredis_cache_tags_invalidated', $tags, 0);
        return $tags;
    }

    /** @return array */
    private static function settings($settings) {
        if (is_array($settings)) {
            return $settings;
        }
        $stored = SettingsStore::get_settings([]);
        return is_array($stored) ? $stored : [];
    }
}
