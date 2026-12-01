<?php
/** Registered non-persistent groups must work locally without contacting a persistent store. */
define('ABSPATH', dirname(__DIR__) . '/');
$GLOBALS['wp_version'] = '7.0';
function apply_filters($tag, $value) { return $value; }
require ABSPATH . 'assets/dropins/object-cache.php';

foreach ([false, true] as $runtime_only) {
    $store = new class {
        public $calls = [];
        public function __call($method, $args) { $this->calls[] = $method; return false; }
        public function scan(&$cursor, $pattern, $count) { $this->calls[] = 'scan'; $cursor = 0; return []; }
    };
    $wp_object_cache = new class($store, $runtime_only) extends WP_Object_Cache {
        public function __construct($store, $runtime_only) {
            $this->redis = $store;
            $this->connected = true;
            $this->bypass = false;
            $this->runtime_only_mode = $runtime_only;
        }
    };
    wp_cache_add_non_persistent_groups(['post_meta', 'transient']);
    foreach (['post_meta', 'transient'] as $group) {
        if (!wp_cache_add('quantity', 2, $group) || wp_cache_add('quantity', 3, $group)
            || wp_cache_incr('quantity', 1, $group) !== 3 || wp_cache_decr('quantity', 2, $group) !== 1
            || !wp_cache_set('flag', false, $group) || wp_cache_get('flag', $group, true, $found) !== false || !$found
            || wp_cache_get_multiple(['quantity', 'missing'], $group, true) !== ['quantity' => 1, 'missing' => false]
            || wp_cache_decr('quantity', 5, $group) !== 0
            || !wp_cache_set('quantity', 'uncounted', $group) || wp_cache_incr('quantity', 2, $group) !== 2
            || !wp_cache_delete('quantity', $group) || wp_cache_delete('quantity', $group)
            || !wp_cache_flush_group($group)
            || wp_cache_get('flag', $group, true, $found) !== false || $found || $store->calls) {
            throw new RuntimeException('Runtime-only group contract failed: ' . $group . ' ' . implode(', ', $store->calls));
        }
    }
}
echo "Non-persistent group operations passed.\n";
