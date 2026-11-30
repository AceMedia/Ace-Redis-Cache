<?php
/**
 * Main Plugin Class
 * 
 * Core plugin orchestrator that initializes all components and manages
 * WordPress hooks and plugin lifecycle.
 *
 * @package AceMedia\RedisCache
 * @since 0.5.0
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

class AceRedisCache {
    
    private $settings;
    private $redis_connection;
    private $cache_manager;
    private $minification;
    private $admin_interface;
    private $admin_ajax;
    private $api_handler;
    /** Set once start_full_page_cache() has run for this request (it can be reached twice). */
    private $page_cache_started = false;
    private $diagnostics;
    
    private $plugin_url;
    private $plugin_path; // define to avoid dynamic property deprecation
    private $plugin_version = '0.9.1';
    // Debug tracking for transient flag mutation during save
    private $debug_pre_update_transient_early = null;
    
    /**
     * Collected block data for placeholder substitution on page cache storage.
     * @var array
     */
    private $placeholder_blocks = [];
    /**
     * Feature flag for experimental dynamic block placeholders inside page cache.
     * Disabled for now due to incomplete context on early cache hits causing missing content.
     * @var bool
     */
    private $enable_dynamic_block_placeholders = false;
    // Dynamic runtime blocks derived from excluded blocks (if enabled)
    private $dynamic_placeholders_enabled = false; // evaluated per request
    private $dynamic_placeholder_patterns = []; // patterns from excluded_blocks
    private $dynamic_placeholder_regexes = []; // precompiled regexes for fast block-name matching
    private $dynamic_placeholder_hashes = [];
    private $dynamic_placeholder_limit = 50; // allow more since patterns may match multiple block types
    private $dynamic_placeholder_stats = [ 'count' => 0, 'skipped_over_limit' => false, 'render_miss' => 0 ];
    private $dynamic_render_every_hit = true; // unified mode always re-renders
    // Microcache (short-lived) for dynamic block HTML to avoid re-render bursts
    private $dynamic_microcache_enabled = false;
    private $dynamic_microcache_ttl = 10; // seconds
    private $dynamic_microcache_hits = 0;

    // Precise stored_at meta for page cache Age header (side key)
    private $page_cache_meta_prefix = 'page_cache_meta:'; // stores JSON {stored_at:int}
    // Pages stored before this time count as stale (soft purge): still served, refreshed in the background.
    private $page_epoch_key = 'ace_rc:page_epoch';
    private $page_epoch = null;

    // OPcache optimization toggle
    private $opcache_runtime_enabled = false;
    // Request-local memoized site version for cache key generation.
    private $site_cache_version = null;
    // Signed-in page cache: the group this request is cached under (see LoggedInPageCache).
    private $li_group = null;
    private $li_group_resolved = false;
    /** @var LoggedInPageCache|null Collects nonce actions and marks the toolbar on a signed-in miss. */
    private $li_render = null;
    /** @var bool ACEREDIS_DISABLED is set: settings screen only, no Redis, no caching hooks. */
    private $switched_off = false;
    /** @var array|null The saved settings, kept for the settings screen while switched off. */
    private $saved_settings = null;
    /** @var string Why this request is not page cached ('' when it is, or when that is not a page). */
    private $bypass_reason = '';
    /** @var string Which WooCommerce rule kept this request out of the cache. */
    private $wc_bypass_reason = '';

    /** @return bool Whether wp-config.php has the emergency off switch set. */
    public static function is_switched_off() {
        return defined('ACEREDIS_DISABLED') && ACEREDIS_DISABLED;
    }
    
    /**
     * Constructor
     */
    public function __construct() {
        if (defined('ACEREDIS_CACHE_VERSION')) {
            $this->plugin_version = ACEREDIS_CACHE_VERSION;
        }
        $this->plugin_path = dirname(__DIR__);
        // Use the proper root plugin URL. The previous implementation used
        // plugin_dir_url(dirname(__FILE__)) which yielded a URL ending in
        // '/includes/' (because __FILE__ is this class file). That caused
        // admin asset URLs to become '<plugin>/includes/assets/dist/...'
        // which do not exist, so the main admin JS/CSS never loaded.
        // This manifested as only core WP scripts (jquery-core, etc.)
        // appearing in the Network panel and the settings page JS (tabs,
        // save bar, clear cache button) being inert.
        //
        // By switching to the constant defined in the plugin bootstrap we
        // ensure the URL always targets the plugin root.
        if (defined('ACEREDIS_CACHE_PLUGIN_URL')) {
            $this->plugin_url = ACEREDIS_CACHE_PLUGIN_URL;
        } else {
            // Fallback: compute from the main plugin file path.
            $this->plugin_url = plugin_dir_url(dirname(__DIR__) . '/ace-redis-cache.php');
        }
        
        // Load settings
        $this->load_settings();
        
        // Initialize components
        $this->init_components();
        
        // Setup hooks
        $this->setup_hooks();
    }
    
    /**
     * Load plugin settings
     */
    private function load_settings() {
        SettingsStore::maybe_migrate_legacy_settings_to_network();

        $loaded = SettingsStore::get_settings([
            'host' => '127.0.0.1',
            'port' => 6379,
            'password' => '',
            // Back-compat defaults
            'ttl' => 3600,
            'mode' => 'full',
            'enabled' => 0,
            'enable_tls' => 0, // Changed default to 0 (disabled)
            'enable_transient_cache' => 0,
            'enable_admin_optimization' => 1,  // Skip expensive operations in admin
            'enable_lightweight_cleanup' => 1, // Use lightweight cleanup in admin contexts
            'enable_minification' => 0,
            'enable_compression' => 0,
            'compression_method' => 'brotli', // brotli | gzip
            // Compression level defaults (stored but not exposed in UI by default)
            // These act as documentation and optional overrides; runtime uses filters first.
            'brotli_level_object' => 5,
            'brotli_level_page'   => 9,
            'gzip_level_object'   => 6,
            'gzip_level_page'     => 6,
            // Minimum payload size to consider compression (bytes)
            'min_compress_size'   => 512,
            'custom_cache_exclusions' => '',
            'custom_transient_exclusions' => '',
            'custom_content_exclusions' => '',
            'exclude_sitemaps' => 0,
            // New dual-cache settings
            'enable_page_cache' => 1,
            'enable_object_cache' => 0,
            'ttl_page' => 3600,
            'ttl_object' => 3600,
            // Smart WooCommerce caching (auto-active only when WooCommerce is present).
            'wc_smart_cache' => 1,      // master toggle for warm-on-flush + stale-while-revalidate
            'wc_warm_count' => 20,      // how many best-selling products to background-warm
            'page_cache_grace' => 3600, // stale-while-revalidate grace window (seconds past ttl_page)
            'page_cache_ttl_jitter' => 0, // percent of the fresh TTL cut at random per page (0 = off)
            'page_cache_max_ttl' => 0,  // cap on page TTL plus grace in Redis (0 = off)
            'object_cache_max_ttl' => 86400, // cap on every object-cache key's TTL (0 = off)
            'optimize_lazy_images' => 1, // add loading="lazy" to <img> at page-cache store time
            'enable_browser_cache_headers' => 0,
            'browser_cache_max_age' => 3600,
            'send_cache_meta_headers' => 0,
            'enable_dynamic_microcache' => 0,
            'dynamic_microcache_ttl' => 10,
            // Signed-in front-end page cache (off by default) and its groups.
            'page_cache_logged_in' => 0,
            'page_cache_li_admins' => 1,
            'page_cache_li_editors' => 1,
            'page_cache_li_readers' => 1,
            'wc_page_cache_customers' => 0,
            // Which signed-in requests read the shared object cache (read only, never write).
            'member_object_cache_read' => 1,
            'admin_object_cache_read' => 0,
            'wc_object_cache_read' => 0,
            // wp-admin query cache (off by default).
            'admin_query_cache' => 0,
            'admin_query_cache_ttl' => 300,
            'block_cache_enabled' => 0, 'block_cache_ttl' => 43200, 'block_cache_woo' => 1, 'block_cache_query' => 1, 'block_cache_latest_posts' => 1, 'block_cache_custom' => 1, 'block_cache_logged_in' => 0,
            'enable_opcache_helpers' => 0,
            'enable_static_asset_cache' => 0,
            'static_asset_cache_ttl' => 604800,
            'enable_asset_proxy_cache' => 0,
            'asset_proxy_cache_ttl' => 604800,
            'manage_static_cache_via_htaccess' => 0,
            'prefer_existing_static_cache_headers' => 1,
            // WooCommerce performance module
            'wc_skip_cart_cookies' => 1,
            'wc_disable_persistent_cart' => 1,
            'wc_variation_threshold' => 15,
            'wc_action_scheduler_time_limit' => 15,
            'wc_action_scheduler_batch_size' => 10,
            'wc_skip_children_on_archives' => 1,
            'wc_skip_composite_sync_on_archives' => 1,
            'wc_cache_url_exclusions' => 1,
            'wc_gla_disable_notification_pill' => 1,
            'wc_disable_blocks_animation_translate' => 1,
        ]);
        // If settings were stored as a JSON string (e.g., via wp-cli), decode safely
        if (is_string($loaded)) {
            $decoded = json_decode($loaded, true);
            if (is_array($decoded)) {
                $loaded = $decoded;
            }
        }
        // Ensure we have an array; if not, fallback to defaults
        if (!is_array($loaded)) {
            $loaded = [];
        }
        // Merge with defaults to ensure all keys exist
        $defaults = [
            'host' => '127.0.0.1',
            'port' => 6379,
            'password' => '',
            // Back-compat defaults
            'ttl' => 3600,
            'mode' => 'full',
            'enabled' => 0,
            'enable_tls' => 0,
            'enable_transient_cache' => 0,
            'enable_admin_optimization' => 1,  // Skip expensive operations in admin
            'enable_lightweight_cleanup' => 1, // Use lightweight cleanup in admin contexts
            'enable_minification' => 0,
            'enable_compression' => 0,
            'compression_method' => 'brotli',
            'brotli_level_object' => 5,
            'brotli_level_page'   => 9,
            'gzip_level_object'   => 6,
            'gzip_level_page'     => 6,
            'min_compress_size'   => 512,
            'custom_cache_exclusions' => '',
            'custom_transient_exclusions' => '',
            'custom_content_exclusions' => '',
            'exclude_sitemaps' => 0,
            'excluded_blocks' => '',
            'exclude_basic_blocks' => 0,
            'include_rendered_block_hash' => 0,
            // New dual-cache settings
            'enable_page_cache' => 1,
            'enable_object_cache' => 0,
            'ttl_page' => 3600,
            'ttl_object' => 3600,
            // Smart WooCommerce caching (auto-active only when WooCommerce is present).
            'wc_smart_cache' => 1,      // master toggle for warm-on-flush + stale-while-revalidate
            'wc_warm_count' => 20,      // how many best-selling products to background-warm
            'page_cache_grace' => 3600, // stale-while-revalidate grace window (seconds past ttl_page)
            'page_cache_ttl_jitter' => 0, // percent of the fresh TTL cut at random per page (0 = off)
            'page_cache_max_ttl' => 0,
            'object_cache_max_ttl' => 86400,
            'optimize_lazy_images' => 1, // add loading="lazy" to <img> at page-cache store time
            'dynamic_excluded_blocks' => 1,
            'enable_browser_cache_headers' => 0,
            'browser_cache_max_age' => 3600,
            'send_cache_meta_headers' => 0,
            'enable_dynamic_microcache' => 0,
            'dynamic_microcache_ttl' => 10,
            // Signed-in front-end page cache (off by default) and its groups.
            'page_cache_logged_in' => 0,
            'page_cache_li_admins' => 1,
            'page_cache_li_editors' => 1,
            'page_cache_li_readers' => 1,
            'wc_page_cache_customers' => 0,
            // Which signed-in requests read the shared object cache (read only, never write).
            'member_object_cache_read' => 1,
            'admin_object_cache_read' => 0,
            'wc_object_cache_read' => 0,
            // wp-admin query cache (off by default).
            'admin_query_cache' => 0,
            'admin_query_cache_ttl' => 300,
            'block_cache_enabled' => 0, 'block_cache_ttl' => 43200, 'block_cache_woo' => 1, 'block_cache_query' => 1, 'block_cache_latest_posts' => 1, 'block_cache_custom' => 1, 'block_cache_logged_in' => 0,
            'enable_opcache_helpers' => 0,
            'enable_static_asset_cache' => 0,
            'static_asset_cache_ttl' => 604800,
            'enable_asset_proxy_cache' => 0,
            'asset_proxy_cache_ttl' => 604800,
            'manage_static_cache_via_htaccess' => 0,
            'prefer_existing_static_cache_headers' => 1,
            // WooCommerce performance module
            'wc_skip_cart_cookies' => 1,
            'wc_disable_persistent_cart' => 1,
            'wc_variation_threshold' => 15,
            'wc_action_scheduler_time_limit' => 15,
            'wc_action_scheduler_batch_size' => 10,
            'wc_skip_children_on_archives' => 1,
            'wc_skip_composite_sync_on_archives' => 1,
            'wc_cache_url_exclusions' => 1,
            'wc_gla_disable_notification_pill' => 1,
            'wc_disable_blocks_animation_translate' => 1,
        ];
        $this->settings = array_merge($defaults, $loaded);

        // Normalize microcache settings
        $this->dynamic_microcache_enabled = !empty($this->settings['enable_dynamic_microcache']);
        $ttl = (int)($this->settings['dynamic_microcache_ttl'] ?? 10);
        $this->dynamic_microcache_ttl = max(1, min(3600, $ttl));
        $this->opcache_runtime_enabled = !empty($this->settings['enable_opcache_helpers']);

        // Back-compat migration: map old 'mode' and 'ttl' to new toggles/ttls if not set explicitly
        if (!isset($loaded['enable_page_cache']) && !isset($loaded['enable_object_cache'])) {
            $mode = $this->settings['mode'] ?? 'full';
            $this->settings['enable_page_cache'] = ($mode === 'full') ? 1 : 0;
            $this->settings['enable_object_cache'] = ($mode === 'object') ? 1 : 0;
        }
        if (!isset($loaded['ttl_page']) && isset($this->settings['ttl'])) {
            $this->settings['ttl_page'] = (int) $this->settings['ttl'];
        }
        if (!isset($loaded['ttl_object']) && isset($this->settings['ttl'])) {
            $this->settings['ttl_object'] = (int) $this->settings['ttl'];
        }

        // Settings that live in their own classes (connection options, edge headers, Varnish,
        // Cloudflare): fill in any that this site has never saved.
        $this->settings = (array) $this->settings + SettingsExtras::defaults();

        // Emergency off switch (#50): run as if the cache were switched off, without touching
        // the saved settings, which the settings screen still shows.
        if (self::is_switched_off()) {
            $this->switched_off = true;
            $this->saved_settings = $this->settings;
            $this->settings['enabled'] = 0;
        }
    }
    
    /**
     * Initialize all plugin components
     */
    private function init_components() {
        // Skip Redis initialization during plugin activation to prevent timeouts
        if (defined('WP_ADMIN') && (
            (isset($_GET['action']) && $_GET['action'] === 'activate') || // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check for the plugin activation request, whose nonce WordPress core verifies itself; nothing is changed here.
            (isset($_POST['action']) && $_POST['action'] === 'activate-selected') || // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only check for the plugin activation request, whose nonce WordPress core verifies itself; nothing is changed here.
            (function_exists('is_plugin_activation') && is_plugin_activation())
        )) {
            return;
        }
        
        // Check if cache is enabled before initializing Redis components
        if (empty($this->settings['enabled'])) {
            $shown_settings = $this->switched_off && is_array($this->saved_settings) ? $this->saved_settings : $this->settings;
            // Still initialize API handler for admin interface (without Redis components)
            $this->api_handler = new \AceMedia\RedisCache\API_Handler(null, null, $shown_settings);
            
            // Admin interface (only for admin)
            if (is_admin()) {
                $this->admin_interface = new AdminInterface(
                    null, // No cache manager when disabled
                    $shown_settings,
                    $this->plugin_url,
                    $this->plugin_version
                );
            }
            return;
        }
        
        // Add timeout protection for Redis connection
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Caps the time spent setting up the Redis connection so a slow server cannot hold up the request.
        set_time_limit(10); // Limit initialization to 10 seconds
        
        try {
            // Redis connection management
            $this->redis_connection = new RedisConnection($this->settings);
            
            // Cache management
            $this->cache_manager = new CacheManager($this->redis_connection, $this->settings);
            
            // Minification
            $this->minification = new Minification($this->settings);
            
        } catch (Exception $e) {
            // Continue without Redis - plugin will show admin warnings
        }
        
        // Reset time limit
        set_time_limit(0); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- The cap above only covers setting up the Redis connection; this lifts it again so the request's own work is not cut short.
        
        // REST API handlers (always available for API endpoints, even if Redis fails)
        $this->api_handler = new \AceMedia\RedisCache\API_Handler($this->cache_manager, $this->redis_connection, $this->settings);
        
        // Admin interface (only for admin)
        if (is_admin() && $this->cache_manager) {
            $this->admin_interface = new AdminInterface(
                $this->cache_manager,
                $this->settings,
                $this->plugin_url,
                $this->plugin_version
            );
            
            // Diagnostics
            if ($this->redis_connection) {
                $this->diagnostics = new \AceMedia\RedisCache\Diagnostics(
                    $this->redis_connection,
                    $this->cache_manager,
                    $this->settings
                );
                
                // AJAX handlers
                $this->admin_ajax = new \AceMedia\RedisCache\AdminAjax(
                    $this->redis_connection,
                    $this->cache_manager,
                    $this->diagnostics,
                    $this->settings
                );
            }
        }

        // Register transient filters for all users when enabled and cache manager exists
        $this->register_transient_filters();

        // Load WooCommerce performance module only when WooCommerce is active.
        add_action('plugins_loaded', function () {
            if (class_exists('WooCommerce')) {
                new \AceMedia\RedisCache\WooCommercePerformance($this->settings);
            }
        }, 20);
    }
    
    /**
     * Setup WordPress hooks
     */
    private function setup_hooks() {
        SiteHealth::boot();
        Backend::boot();
        // Cache operations as WordPress abilities (6.9 and later; does nothing before that).
        Abilities::boot();
        if ($this->switched_off) {
            // Off switch: the settings screen and its notices, nothing else.
            add_action('admin_notices', [$this, 'show_switched_off_notice']);
            add_action('network_admin_notices', [$this, 'show_switched_off_notice']);
            add_action('admin_notices', [$this, 'show_dropin_error_notice']);
            // No warming while switched off.
            CacheWarmer::unschedule();
            if (is_admin() && $this->admin_interface) {
                $this->admin_interface->setup_hooks();
            }
            return;
        }
        // Keep a Varnish in front of the site in step with page-cache purges (no-op without one).
        VarnishBridge::configure((array) $this->settings);
        VarnishBridge::boot();
        // Optional Cloudflare purge: does nothing unless switched on with a token and a zone.
        CloudflarePurge::configure((array) $this->settings);
        CloudflarePurge::boot();
        // Optional cache warmer (#5): off unless warm_enabled is set; keeps its cron in step.
        CacheWarmer::boot((array) $this->settings);
        // OPcache: drop changed files after an update, and the background warm. Both check the
        // OPcache helpers setting themselves.
        add_action('upgrader_process_complete', [OpcacheHelper::class, 'on_upgrader_complete'], 10, 2);
        add_action('aceredis_opcache_warm', [OpcacheHelper::class, 'run_warm_cron']);
        // A full clear or a soft purge of the whole site: pass the site's cache tag on.
        $edge_site = function () { EdgeHeaders::on_site_invalidated((array) $this->settings); };
        add_action('aceredis_cache_cleared', $edge_site, 20, 0);
        add_action('aceredis_page_epoch_bumped', $edge_site, 20, 0);
        // Block HTML cache (off unless enabled in settings or by ACEREDIS_BLOCK_CACHE).
        BlockCache::boot($this, $this->cache_manager, (array) $this->settings);

        // Settings update hooks (single-site + network mode).
        add_action('update_option_' . ACEREDIS_SETTINGS_OPTION, [$this, 'on_settings_updated'], 10, 2);
        add_action('update_site_option_' . ACEREDIS_SETTINGS_OPTION, [$this, 'on_site_settings_updated'], 10, 4);
        add_action('aceredis_reconcile_static_cache_rules', [$this, 'reconcile_static_cache_rules']);

        // Pre-update filter (fires before DB write) to trace and preserve transient flag if it mysteriously drops.
        add_filter('pre_update_option_' . ACEREDIS_SETTINGS_OPTION, [$this, 'pre_update_settings_trace'], 10, 2);
        add_filter('pre_update_option_' . ACEREDIS_SETTINGS_OPTION, [$this, 'pre_update_settings_trace_late'], 9999, 2);
        add_filter('pre_update_site_option_' . ACEREDIS_SETTINGS_OPTION, [$this, 'pre_update_site_settings_trace'], 10, 3);

        // Trace reads to detect external mutation (low priority to run after other filters).
        // Only when asked for: define('ACEREDIS_DEBUG_TRACE', true).
        if (Logger::tracing()) {
            add_filter('option_' . ACEREDIS_SETTINGS_OPTION, [$this, 'trace_option_read'], 9999, 1);
            add_filter('site_option_' . ACEREDIS_SETTINGS_OPTION, [$this, 'trace_option_read'], 9999, 1);
        }

        // wp-admin query cache: invalidation hooks run everywhere, the cached reads only in wp-admin.
        AdminQueryCache::configure($this->settings);
        AdminQueryCache::register_core_hooks();

        add_action('post_updated', [$this, 'on_post_updated'], 10, 3);
        // Recache on edit (#21). Registered for every request, not in setup_caching_hooks():
        // editors save from wp-admin and the REST API as signed-in users, which that skips.
        if (!empty($this->settings['enabled']) && !empty($this->settings['enable_page_cache']) && $this->cache_manager) {
            add_action('save_post', [$this, 'queue_recache_on_save'], 99, 2);
            add_action('before_delete_post', [$this, 'recache_on_delete'], 10, 2);
            add_action('wp_update_nav_menu', [$this, 'queue_sitewide_recache']);
            $this->register_woo_catalogue_recache_hooks();
        }
        add_action('ace_te_taxonomy_changed', [$this, 'handle_taxonomy_changed'], 10, 2);
        
        // Prime critical options after permalink or rewrite changes
        add_action('update_option_permalink_structure', [$this, 'prime_critical_options_after_permalink_change']);
        add_action('flush_rewrite_rules', [$this, 'prime_critical_options_after_rewrite_flush']);
        
        // Guard against canonical redirects to draft URLs
        add_filter('redirect_canonical', [$this, 'guard_canonical_redirect'], 10, 2);

        // Surface a persistent admin notice if a drop-in deploy/remove failed (e.g. wp-content
        // not writable). Without this the object cache silently never activates.
        add_action('admin_notices', [$this, 'show_dropin_error_notice']);
        add_action('admin_init', [$this, 'upgrade_managed_dropins']);
        add_action('init', [$this, 'upgrade_dropins_after_update'], 1);

        // Setup component hooks (only if components are initialized)
        if (is_admin()) {
            if ($this->admin_interface) {
                $this->admin_interface->setup_hooks();
            }
            if ($this->admin_ajax) {
                $this->admin_ajax->setup_hooks();
            }
        }
        // Deferred invalidation runner
        add_action('aceredis_run_deferred_invalidation', [$this, 'run_deferred_invalidation']);
        add_action('aceredis_run_sitemap_prime_batch', [$this, 'run_sitemap_prime_batch']);
        // Smart WooCommerce caching: warm key commerce URLs after any full cache clear.
        add_action('aceredis_cache_cleared', [$this, 'schedule_woocommerce_warm'], 10, 1);
        add_action('aceredis_warm_woocommerce', [$this, 'run_woocommerce_warm'], 10, 1);
        add_action('init', [$this, 'maybe_serve_asset_proxy_request'], 0);
        add_action('init', [$this, 'drain_early_refresh_queue'], 20);
        // The trailing purge a coalesced soft purge asked for (see soft_purge_page_cache()).
        add_action('aceredis_deferred_soft_purge', function () { $this->soft_purge_page_cache(true); });
        // Static asset headers (apply for all requests including admin media loads)
        if (!empty($this->settings['enable_static_asset_cache'])) {
            add_filter('wp_headers', [$this, 'set_static_cache_headers']);
            add_filter('wp_get_attachment_url', [$this, 'version_attachment_url'], 20, 2);
            add_filter('wp_get_attachment_image_src', [$this, 'version_attachment_image_src'], 20, 4);
            add_filter('wp_get_attachment_image_attributes', [$this, 'version_attachment_image_attributes'], 20, 3);
            add_filter('post_thumbnail_url', [$this, 'version_post_thumbnail_url'], 20, 3);
            add_filter('wp_calculate_image_srcset', [$this, 'version_image_srcset_sources'], 20, 5);
            add_filter('get_avatar_url', [$this, 'version_avatar_url'], 20, 3);
            add_filter('style_loader_src', [$this, 'version_enqueued_asset_url'], 20, 2);
            add_filter('script_loader_src', [$this, 'version_enqueued_asset_url'], 20, 2);
        }
        
        // Frontend caching hooks (only if enabled, not admin, and cache manager exists)
        if (!is_admin() && $this->settings['enabled'] && $this->cache_manager) {
            $this->setup_caching_hooks();
            // Say why a page is not being cached (#54), once WordPress knows this is a page.
            add_action('send_headers', [$this, 'send_bypass_reason_header'], 0);
            if (!empty($this->settings['enable_page_cache'])) {
                add_action('shutdown', [$this, 'flush_health_counters'], 5);
            }
        }
    }

    /** Settings screen notice while the off switch is set. */
    public function show_switched_off_notice() {
        if (!current_user_can('manage_options')) {
            return;
        }
        // On this plugin's settings screen and the Plugins screen, not across all of wp-admin.
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $screen_id = $screen ? (string) $screen->id : '';
        if (strpos($screen_id, 'ace-redis-cache') === false && strpos($screen_id, 'plugins') !== 0) {
            return;
        }
        echo '<div class="notice notice-warning"><p><strong>Ace Redis Cache:</strong> '
            . esc_html__('The off switch is set (ACEREDIS_DISABLED in wp-config.php). Nothing is being cached and no Redis connection is opened. Remove that line to switch the cache back on.', 'ace-redis-cache')
            . '</p></div>';
    }

    /**
     * The X-AceRedisCache value: a status, and the reason when there is one to give.
     *
     * @param string $status HIT, MISS or BYPASS.
     * @param string $reason Short machine readable reason, or ''.
     * @param bool   $expose False leaves the reason out.
     * @return string
     */
    public static function cache_status_value($status, $reason = '', $expose = true) {
        $reason = trim(strtolower((string) preg_replace('/[^A-Za-z0-9_]+/', '_', (string) $reason)), '_');
        return ($reason !== '' && $expose) ? $status . '; reason=' . $reason : (string) $status;
    }

    /** Send the cache status header for this response (the last one sent wins). */
    private function send_cache_status($status, $reason = '') {
        if (headers_sent()) {
            return;
        }
        /**
         * Whether to say in the X-AceRedisCache header why a page was not cached.
         *
         * @param bool   $expose Default true.
         * @param string $reason The reason about to be sent.
         * @param string $status HIT, MISS or BYPASS.
         */
        $expose = (bool) apply_filters('aceredis_expose_bypass_reason', true, $reason, $status);
        header('X-AceRedisCache: ' . self::cache_status_value($status, $reason, $expose));
    }

    /**
     * On send_headers: a front-end page this request decided not to cache says why. Also drops
     * the reason advanced-cache.php sent (it runs before filters exist) when a site has
     * switched reasons off.
     */
    public function send_bypass_reason_header() {
        if (headers_sent()) {
            return;
        }
        if ($this->bypass_reason !== '') {
            $this->send_cache_status('BYPASS', $this->bypass_reason);
            return;
        }
        foreach (headers_list() as $line) {
            if (stripos($line, 'X-AceRedisCache:') === 0 && strpos($line, '; reason=') !== false
                && !apply_filters('aceredis_expose_bypass_reason', true, '', 'BYPASS')) {
                header('X-AceRedisCache: ' . trim(substr($line, 16, strpos($line, '; reason=') - 16)));
            }
        }
    }

    /**
     * The validator for a stored page: when it was stored and an ETag naming that copy.
     * advanced-cache.php builds the same ETag from the same freshness marker.
     *
     * @return array{stored_at:int,etag:string}|null
     */
    private function page_validator($cache_key) {
        try {
            $redis = $this->cache_manager ? $this->cache_manager->get_raw_client() : null;
            $marker = $redis ? $redis->rawCommand('GET', 'ace:1:fresh:' . $cache_key) : false;
        } catch (\Throwable $t) {
            return null;
        }
        if (!is_string($marker) || (int) $marker <= 0) {
            return null;
        }
        $stored_at = (int) $marker;
        return ['stored_at' => $stored_at, 'etag' => self::page_etag($cache_key, $stored_at)];
    }

    /**
     * Keep a page's edge cache headers beside it, so every later hit (from WordPress or from
     * the drop-in, which has no query to work the tags out from) sends the same ones. With
     * nothing to store the key is removed, so switching the headers off stops them at once.
     */
    private function store_edge_headers($cache_key, array $lines) {
        try {
            $redis = $this->cache_manager ? $this->cache_manager->get_raw_client() : null;
            if (!$redis) {
                return;
            }
            if ($lines) {
                $redis->rawCommand('SET', EdgeHeaders::store_key($cache_key), EdgeHeaders::encode($lines), 'EX', (string) $this->page_cache_physical_ttl());
            } else {
                $redis->rawCommand('DEL', EdgeHeaders::store_key($cache_key));
            }
        } catch (\Throwable $t) {
        }
    }

    /** On a hit: send the edge cache headers stored with the page, when the site uses them. */
    private function send_stored_edge_headers($cache_key) {
        if (!EdgeHeaders::is_active((array) $this->settings)) {
            return;
        }
        try {
            $redis = $this->cache_manager ? $this->cache_manager->get_raw_client() : null;
            $raw = $redis ? $redis->rawCommand('GET', EdgeHeaders::store_key($cache_key)) : false;
        } catch (\Throwable $t) {
            return;
        }
        if (is_string($raw) && $raw !== '') {
            EdgeHeaders::send(EdgeHeaders::decode($raw));
        }
    }

    /** At shutdown: write this request's page cache hit or miss for the Redis health panel. */
    public function flush_health_counters() {
        // Never open a Redis connection just to find there is nothing to count: most requests
        // (wp-admin, REST, WP-CLI, cron) record no page result.
        if (!$this->cache_manager || !RedisHealth::has_pending() || !apply_filters('aceredis_health_count_pages', true)) {
            return;
        }
        try {
            RedisHealth::flush_counters($this->cache_manager->get_raw_client(), RedisHealth::site_host());
        } catch (\Throwable $t) {
        }
    }

    /** Weak, so the compressed and plain copies of one stored page share it. */
    public static function page_etag($cache_key, $stored_at) {
        return 'W/"arc-' . (int) $stored_at . '-' . substr(md5((string) $cache_key), 0, 12) . '"';
    }

    /**
     * Does the browser or crawler already hold this stored copy? If-None-Match decides when
     * present (RFC 9110); otherwise If-Modified-Since against the time the page was stored.
     *
     * @param string $etag
     * @param int    $stored_at
     * @param string $if_none_match     Request header, or ''.
     * @param string $if_modified_since Request header, or ''.
     * @return bool
     */
    public static function conditional_request_matches($etag, $stored_at, $if_none_match, $if_modified_since) {
        $if_none_match = trim((string) $if_none_match);
        if ($if_none_match !== '') {
            if ($if_none_match === '*') {
                return true;
            }
            $opaque = preg_replace('#^W/#', '', (string) $etag);
            foreach (explode(',', $if_none_match) as $candidate) {
                if (preg_replace('#^W/#', '', trim($candidate)) === $opaque) {
                    return true;
                }
            }
            return false;
        }
        $if_modified_since = trim((string) $if_modified_since);
        if ($if_modified_since === '' || (int) $stored_at <= 0) {
            return false;
        }
        $since = strtotime($if_modified_since);
        return $since !== false && $since >= (int) $stored_at;
    }

    /**
     * On a page cache hit: send the validator, and answer 304 Not Modified with no body when
     * the request already has this copy (#53). Not for signed-in copies or pages with live
     * blocks, whose body differs between requests. Returns true when the 304 was sent.
     */
    private function maybe_send_not_modified($cache_key) {
        if (headers_sent() || $this->enable_dynamic_block_placeholders || $this->dynamic_placeholders_enabled) {
            return false;
        }
        if ((defined('ACEREDIS_CONDITIONAL') && !ACEREDIS_CONDITIONAL) || !apply_filters('aceredis_conditional_requests', true, $cache_key)) {
            return false;
        }
        $validator = $this->page_validator($cache_key);
        if ($validator === null) {
            return false;
        }
        header('ETag: ' . $validator['etag']);
        // Last-Modified only beside explicit cache headers: on its own it lets a browser guess
        // a freshness lifetime and reuse a page without asking.
        if (!empty($this->settings['enable_browser_cache_headers'])) {
            header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $validator['stored_at']) . ' GMT');
        }
        $if_none_match = isset($_SERVER['HTTP_IF_NONE_MATCH']) && is_string($_SERVER['HTTP_IF_NONE_MATCH']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_IF_NONE_MATCH'])) : '';
        $if_modified_since = isset($_SERVER['HTTP_IF_MODIFIED_SINCE']) && is_string($_SERVER['HTTP_IF_MODIFIED_SINCE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_IF_MODIFIED_SINCE'])) : '';
        if (!self::conditional_request_matches($validator['etag'], $validator['stored_at'], $if_none_match, $if_modified_since)) {
            return false;
        }
        status_header(304);
        foreach (['Content-Length', 'Content-Encoding', 'Content-Type'] as $name) {
            header_remove($name);
        }
        return true;
    }

    /**
     * Queue a site-scoped page-cache purge after Ace Teams & Events term changes.
     *
     * @param string $taxonomy Changed taxonomy, when supplied.
     * @param int    $term_id  Changed term ID, when supplied.
     */
    public function handle_taxonomy_changed($taxonomy = '', $term_id = 0) {
        if (empty($this->settings['enable_page_cache']) || !$this->cache_manager) {
            return;
        }

        $status = $this->cache_manager->get_clear_cache_job_status();
        if (in_array(($status['status'] ?? ''), ['queued', 'running'], true)) {
            return;
        }

        $this->cache_manager->start_async_cache_clear('all');
    }
    
    /**
     * Setup caching hooks based on mode
     */
    private function setup_caching_hooks() {
        $request_dev_mode = $this->is_request_cache_dev_mode();
        // A signed-in front-end request may still use the page cache (its own variant, see
        // LoggedInPageCache); objects and transients stay as they are for signed-in users.
        $page_mode = !$request_dev_mode || $this->logged_in_page_cache_group() !== null;

        // Full page cache (if enabled)
        if ($page_mode && !empty($this->settings['enable_page_cache'])) {
            $this->setup_full_page_cache();
        } elseif (!empty($this->settings['enable_page_cache']) && !is_admin() && !wp_doing_ajax() && !$this->is_rest_request()) {
            $this->bypass_reason = is_user_logged_in() ? 'logged_in' : ($this->wc_bypass_reason ?: 'excluded_path');
        }

        // Object-level caching (transients) if enabled
        if (!$request_dev_mode && !empty($this->settings['enable_object_cache'])) {
            $this->setup_object_cache();
        }

        // Setup minification if enabled (the Minification class will avoid double-processing when page cache is active)
        if (!empty($this->settings['enable_minification']) && $this->minification) {
            $this->minification->setup_hooks();
        }

        // Setup exclusion filters for transients and cache operations
        if (!$request_dev_mode) {
            $this->setup_exclusion_filters();
        }

        // Initialize dynamic placeholders runtime (after settings loaded) only if page cache enabled
        if ($page_mode && !empty($this->settings['enable_page_cache'])) {
            $this->init_dynamic_placeholder_runtime();
            // Register per-post page cache invalidation hooks
            add_action('save_post', [$this, 'maybe_invalidate_post_page_cache'], 50, 3);
            add_action('aceredis_cache_purge_url', [$this, 'purge_url']);
            add_action('deleted_post', [$this, 'maybe_invalidate_post_page_cache_deleted'], 50, 1);
            add_action('transition_post_status', [$this, 'maybe_invalidate_post_page_cache_status'], 50, 3);
            
            // Broad page purge on post updates, for block caching compatibility: page and block
            // caches go (soft where the site has a grace window). The object cache is not flushed;
            // WordPress invalidates the post's own keys and query stamps, and the drop-in does too.
            add_filter('aceredis_broad_page_cache_purge_on_post_update', '__return_true');
            
            // Priming cron handler
            add_action('aceredis_prime_post_cache', [$this, 'prime_post_cache'], 10, 1);

            // WooCommerce changes stock (orders, refunds, imports) and scheduled prices without a
            // save_post, so a product page could keep showing the old stock or price until it
            // expired. Purge just that product's page (and a variation's parent). Deliberately not
            // the archive/broad purge: that would flush the whole cache on every order.
            $purge_product = function ($product) {
                $id = is_object($product) && method_exists($product, 'get_id') ? (int) $product->get_id() : (int) $product;
                if (!$id) return;
                $post = get_post($id);
                if ($post && $post->post_type === 'product_variation' && $post->post_parent) {
                    $id = (int) $post->post_parent;
                }
                $this->invalidate_post_page_cache($id, true);
            };
            add_action('woocommerce_product_set_stock', $purge_product, 50, 1);
            add_action('woocommerce_variation_set_stock', $purge_product, 50, 1);
            add_action('woocommerce_product_set_stock_status', function ($id) use ($purge_product) { $purge_product($id); }, 50, 1);
            add_action('woocommerce_variation_set_stock_status', function ($id) use ($purge_product) { $purge_product($id); }, 50, 1);
            add_action('woocommerce_update_product', $purge_product, 50, 1);
        }
    }
    
    /**
     * Setup full page caching
     */
    private function setup_full_page_cache() {
        if ($this->should_cache_request()) {
            // Start page cache later (template_include) to ensure all enqueue and style aggregation has occurred.
            add_filter('template_include', function($template){
                $this->start_full_page_cache();
                return $template;
            }, 99);
            // Routes a plugin renders itself and exits from (in template_redirect, say) never
            // reach template_include, so they were never page cached. Such a plugin fires this
            // action just before it starts output to opt the response in; nothing changes for
            // sites that never fire it. Starting twice is harmless.
            add_action('aceredis_start_page_cache', [$this, 'start_full_page_cache']);
            
            // Post-save hooks for priming coherent option state & setting no-cache warm window.
            add_action('save_post', [$this, 'post_save_prime_schedule'], 10, 3);
        }
    }
    
    /**
     * Setup object caching
     */
    private function setup_object_cache() {
        // Register transient filters (when enabled) for all users
        $this->register_transient_filters();

        // Query caching removed (too many edge-cases with Query Loop and dynamics)
    }
    
    /**
     * Setup exclusion filters
     */
    private function setup_exclusion_filters() {
        // Transient exclusion logic is handled inside the filter callbacks via
        // CacheManager::should_exclude_transient(). Ensure filters are registered.
        $this->register_transient_filters();

        // Optional canonical redirect debug – only active when WP_DEBUG true and filter returns true.
        if (defined('WP_DEBUG') && WP_DEBUG && apply_filters('aceredis_enable_canonical_debug', false)) {
            add_filter('redirect_canonical', function($redirect_url, $requested_url){
                // Log only when redirecting to a bare ?p= form (numeric) to catch stale permalink situations.
                if ($redirect_url && preg_match('#[?&]p=\d+#', $redirect_url) && strpos($requested_url, '?p=') === false) {
                    Logger::trace('AceRedisCache CanonicalDebug: requested=' . $requested_url . ' redirect=' . $redirect_url);
                }
                return $redirect_url;
            }, 999, 2);
        }
    }

    /**
     * Register transient filters (site + single) when enabled.
     * Applies to all users and modes. Guarded to avoid duplicate registration.
     */
    private function register_transient_filters() {
        // Require cache manager and setting enabled
        if (!$this->cache_manager || empty($this->settings['enable_transient_cache'])) {
            return;
        }

        if ($this->is_request_cache_dev_mode()) {
            return;
        }

        // Only intercept transients for guest frontend traffic
        // Avoid affecting wp-admin, logged-in sessions, AJAX, and REST requests
        if (\is_admin() || \is_user_logged_in() || \wp_doing_ajax() || $this->is_rest_request()) {
            return;
        }

        // If a persistent object cache drop-in is present, WP core will handle
        // transients through wp_cache_* for all users. We still register filters
        // to enable transient invalidation tracking when posts are updated.
        $external_object_cache = wp_using_ext_object_cache();
        if ($external_object_cache) {
            // For external object cache, we only hook into wp_cache_set/delete for tracking
            add_action('wp_cache_set', [$this, 'track_transient_set_for_invalidation'], 10, 5);
            add_action('wp_cache_delete', [$this, 'track_transient_delete_for_invalidation'], 10, 2);
            return;
        }

        // Generic transient hooks
        if (!has_filter('pre_set_transient', [$this, 'filter_set_transient'])) {
            add_filter('pre_set_transient', [$this, 'filter_set_transient'], 10, 3);
        }
        if (!has_filter('pre_transient', [$this, 'filter_get_transient'])) {
            add_filter('pre_transient', [$this, 'filter_get_transient'], 10, 2);
        }
        if (!has_filter('pre_delete_transient', [$this, 'filter_delete_transient'])) {
            add_filter('pre_delete_transient', [$this, 'filter_delete_transient'], 10, 2);
        }

        // Site transient hooks (single + multisite friendly)
        if (!has_filter('pre_set_site_transient', [$this, 'filter_set_site_transient'])) {
            add_filter('pre_set_site_transient', [$this, 'filter_set_site_transient'], 10, 3);
        }
        if (!has_filter('pre_site_transient', [$this, 'filter_get_site_transient'])) {
            add_filter('pre_site_transient', [$this, 'filter_get_site_transient'], 10, 2);
        }
        if (!has_filter('pre_delete_site_transient', [$this, 'filter_delete_site_transient'])) {
            add_filter('pre_delete_site_transient', [$this, 'filter_delete_site_transient'], 10, 2);
        }
    }
    
    /**
     * Check if current request should be cached
     *
     * @return bool True if request should be cached
     */
    /**
     * The signed-in group this front-end request may be page cached under, or null: the setting
     * is off, nobody is signed in, the request is admin/AJAX/REST/cron or a WooCommerce session
     * page, or the user's group is not cached (authors and contributors never are).
     */
    private function logged_in_page_cache_group() {
        if ($this->li_group_resolved) {
            return $this->li_group;
        }
        if (empty($this->settings['page_cache_logged_in']) || !function_exists('wp_get_current_user')) {
            return null; // pluggable functions not loaded yet: ask again later
        }
        $this->li_group_resolved = true;
        if (!\is_user_logged_in() || \is_admin() || \wp_doing_ajax() || $this->is_rest_request() || (defined('DOING_CRON') && DOING_CRON) || (defined('WP_CLI') && WP_CLI)) {
            return null;
        }
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? ''); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: only tested to decide whether this page view may be cached, and the drop-in makes the same test on the raw request before WordPress loads; never stored or output.
        if ($this->is_woocommerce_uncacheable_request($uri, (string) wp_parse_url($uri, PHP_URL_PATH))) {
            return null;
        }
        $user = \wp_get_current_user();
        $is_customer = class_exists('WooCommerce') && in_array('customer', (array) $user->roles, true);
        $group = LoggedInPageCache::group($this->settings, 'current_user_can', $is_customer);
        // A site can narrow this (null = never cache this user); only the known groups are purged.
        $group = apply_filters('aceredis_logged_in_cache_group', $group, $user, $this->settings);
        $this->li_group = in_array($group, LoggedInPageCache::GROUPS, true) ? $group : null;
        return $this->li_group;
    }

    private function is_logged_in_variant() {
        return \is_user_logged_in() && $this->logged_in_page_cache_group() !== null;
    }

    private function logged_in_variant() {
        return LoggedInPageCache::variant((string) $this->logged_in_page_cache_group(), \is_admin_bar_showing());
    }

    /**
     * Response headers for the "is this shared-cacheable?" checks. WordPress itself sends no-cache
     * headers to every signed-in visitor (WP::send_headers()), which would otherwise rule out every
     * signed-in page; only those exact headers are set aside, so a plugin's own private/no-store
     * or a Set-Cookie still stops the store.
     */
    private function headers_for_store_check() {
        $headers = headers_list();
        if (!$this->is_logged_in_variant() || !function_exists('wp_get_nocache_headers')) {
            return $headers;
        }
        $nocache = [];
        foreach (wp_get_nocache_headers() as $name => $value) {
            if ($value !== false && $value !== '') $nocache[] = strtolower($name . ': ' . $value);
        }
        return array_values(array_filter($headers, function ($h) use ($nocache) {
            return !in_array(strtolower(trim($h)), $nocache, true);
        }));
    }

    /**
     * Fresh enough to serve a signed-in visitor: stored within the fresh TTL, after the last soft
     * purge, and not marked stale by an edit. No stored time counts as stale.
     */
    private function logged_in_copy_is_fresh($cache_key) {
        try {
            $meta_key = $this->page_cache_meta_prefix . $cache_key;
            list($values, $marker) = $this->cache_manager->get_many_with_raw([$meta_key, $this->site_page_epoch_key()], 'ace:1:fresh:' . $cache_key);
        } catch (\Throwable $t) {
            return false;
        }
        $meta = $values[$meta_key] ?? null;
        $stored_at = is_array($meta) ? (int) ($meta['stored_at'] ?? 0) : 0;
        if ($stored_at <= 0) {
            return false;
        }
        if (is_string($marker) && strpos($marker, ':') !== false && (int) explode(':', $marker, 2)[1] < time()) {
            return false;
        }
        if (time() - $stored_at >= $this->page_cache_fresh_ttl()) {
            return false;
        }
        return $stored_at >= (int) ($values[$this->site_page_epoch_key()] ?? 0);
    }

    /** The stored signed-in copy with this visitor's nonces and toolbar put back. */
    private function restore_logged_in_copy($html) {
        $bar = '';
        if (\is_admin_bar_showing() && function_exists('wp_admin_bar_render')) {
            ob_start();
            \wp_admin_bar_render();
            $bar = (string) ob_get_clean();
        }
        return LoggedInPageCache::from_stored($html, 'wp_create_nonce', $bar);
    }

    /**
     * The crawler bypass rule: a user-agent pattern and the path prefixes it applies to, both from
     * the 'aceredis_crawler_bypass' filter (['agents' => regex body, 'paths' => ['/civic/', ...]]).
     * Empty by default, so nothing changes for a site that never filters it.
     */
    public function crawler_bypass_rule() {
        $rule = apply_filters('aceredis_crawler_bypass', ['agents' => '', 'paths' => []]);
        $agents = is_array($rule) ? trim((string) ($rule['agents'] ?? '')) : '';
        $paths = [];
        foreach (is_array($rule) ? (array) ($rule['paths'] ?? []) : [] as $p) {
            $p = '/' . trim((string) $p, '/');
            if ($p !== '/') { $paths[] = $p; } // never the whole site
        }
        return ['agents' => $agents, 'paths' => array_values(array_unique($paths))];
    }

    private function is_crawler_bypass_request($path) {
        $rule = $this->crawler_bypass_rule();
        if ($rule['agents'] === '' || !$rule['paths']) { return false; }
        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: only tested to decide whether this page view may be cached, and the drop-in makes the same test on the raw request before WordPress loads; never stored or output.
        if ($ua === '' || @preg_match('~' . str_replace('~', '\\~', $rule['agents']) . '~i', $ua) !== 1) { return false; }
        $req = '/' . trim((string) $path, '/');
        foreach ($rule['paths'] as $bp) {
            if ($req === $bp || strpos($req . '/', rtrim($bp, '/') . '/') === 0) { return true; }
        }
        return false;
    }

    private function should_cache_request() {
        $request_uri = $_SERVER['REQUEST_URI'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: only tested to decide whether this page view may be cached, and the drop-in makes the same test on the raw request before WordPress loads; never stored or output.
        $path = (string) wp_parse_url($request_uri, PHP_URL_PATH);

        // Never cache core auth/admin/system endpoints.
        if ($request_uri !== '' && preg_match('#/(wp-login\.php|wp-admin(?:/|$)|xmlrpc\.php|wp-cron\.php)#i', $request_uri)) {
            return false;
        }

        // Never cache WooCommerce cart/session sensitive requests.
        if ($this->is_woocommerce_uncacheable_request($request_uri, $path)) {
            $this->bypass_reason = $this->wc_bypass_reason ?: 'excluded_path';
            return false;
        }

        // Don't cache admin pages
        if (is_admin()) {
            return false;
        }
        
        // Don't cache AJAX requests
        if (wp_doing_ajax()) {
            return false;
        }
        
        // Don't cache REST API requests
        if ($this->is_rest_request()) {
            return false;
        }

        // A search crawler on a route that renders differently for it (a plugin's inline-everything
        // page for bots) is served live: neither a stored copy nor stored itself, so the reader's copy is
        // never a crawler rendering and the crawler never gets the reader's placeholders. The drop-in
        // honours the same rule from the tokens published in maybe_publish_page_key_inputs().
        if ($this->is_crawler_bypass_request($path)) {
            $this->bypass_reason = 'crawler';
            return false;
        }
        
        // Signed-in visitors only when the signed-in page cache covers their group.
        if (is_user_logged_in() && $this->logged_in_page_cache_group() === null) {
            $this->bypass_reason = 'logged_in';
            return false;
        }
        
        // Don't cache POST requests. Guard the superglobal: under CLI (the flock'd wp-cron.php) there is no
        // REQUEST_METHOD, and the unguarded access threw a PHP Warning every run — enough to bloat error_log.
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: only tested to decide whether this page view may be cached, and the drop-in makes the same test on the raw request before WordPress loads; never stored or output.
            $this->bypass_reason = 'method';
            return false;
        }

        if (!empty($this->settings['exclude_sitemaps']) && $this->is_sitemap_request()) {
            $this->bypass_reason = 'excluded_path';
            return false;
        }

        // Allow operators to provide additional URL/query exclusions (e.g. WooCommerce endpoints).
        $exclusions = apply_filters('aceredis_cache_excluded_urls', []);
        if (is_array($exclusions) && !empty($exclusions)) {
            foreach ($exclusions as $pattern) {
                $pattern = trim((string) $pattern);
                if ($pattern === '') {
                    continue;
                }
                if (stripos($request_uri, $pattern) !== false) {
                    $this->bypass_reason = 'excluded_path';
                    return false;
                }
            }
        }
        
        return true;
    }

    /**
     * Runtime request mode for logged-in/admin/session traffic.
     * In this mode the plugin should not add page/object/transient cache behavior.
     */
    private function is_request_cache_dev_mode() {
        $request_uri = $_SERVER['REQUEST_URI'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: only tested to decide whether this page view may be cached, and the drop-in makes the same test on the raw request before WordPress loads; never stored or output.
        $path = (string) wp_parse_url($request_uri, PHP_URL_PATH);

        if (is_admin() || wp_doing_ajax() || $this->is_rest_request()) {
            return true;
        }

        if (is_user_logged_in()) {
            return true;
        }

        return $this->is_woocommerce_uncacheable_request($request_uri, $path);
    }

    /**
     * Detect WooCommerce request patterns that must never be page-cached.
     */
    private function is_woocommerce_uncacheable_request($request_uri, $path) {
        $rest_route = isset($_GET['rest_route']) && is_string($_GET['rest_route']) ? sanitize_text_field(wp_unslash($_GET['rest_route'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Anonymous front-end page view: the query flag is only tested to decide whether the page may be cached, nothing is changed, so a nonce does not apply.

        $session_cookies = [
            'woocommerce_cart_hash',
            'woocommerce_items_in_cart',
            'wp_woocommerce_session_',
        ];

        foreach ($_COOKIE as $cookie_name => $cookie_value) {
            foreach ($session_cookies as $prefix) {
                if (strpos((string) $cookie_name, $prefix) === 0 && (string) $cookie_value !== '') {
                    $this->wc_bypass_reason = 'cookie';
                    return true;
                }
            }
        }

        if ($path !== '' && preg_match('#(^|/)(basket|cart|checkout|my-account|register|lost-password|customer-logout|order-pay|order-received|view-order|edit-account|add-payment-method|payment-methods|set-default-payment-method|delete-payment-method)(/|$)#i', $path)) {
            $this->wc_bypass_reason = 'excluded_path';
            return true;
        }

        if (
            ($path !== '' && preg_match('#/(?:wp-json/)?wc/store/v1/(cart|checkout)(?:/|$)#i', $path)) ||
            ($rest_route !== '' && preg_match('#^/wc/store/v1/(cart|checkout)(?:/|$)#i', $rest_route)) ||
            ($request_uri !== '' && preg_match('#[?&]rest_route=(?:%2F|/)?wc(?:%2F|/)store(?:%2F|/)v1(?:%2F|/)(cart|checkout)(?:%2F|/|[&\#]|$)#i', $request_uri))
        ) {
            $this->wc_bypass_reason = 'excluded_path';
            return true;
        }

        if (isset($_GET['wc-ajax']) || isset($_GET['add-to-cart']) || isset($_GET['remove_item']) || isset($_GET['undo_item'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Anonymous front-end page view: the query flag is only tested to decide whether the page may be cached, nothing is changed, so a nonce does not apply.
            $this->wc_bypass_reason = 'query_string';
            return true;
        }

        if (
            (isset($_GET['action']) && is_string($_GET['action']) && in_array(sanitize_key(wp_unslash($_GET['action'])), ['register', 'lostpassword', 'resetpass', 'logout'], true)) || // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Anonymous front-end page view: the query flag is only tested to decide whether the page may be cached, nothing is changed, so a nonce does not apply.
            isset($_GET['password-reset']) || // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Anonymous front-end page view: the query flag is only tested to decide whether the page may be cached, nothing is changed, so a nonce does not apply.
            isset($_GET['key']) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Anonymous front-end page view: the query flag is only tested to decide whether the page may be cached, nothing is changed, so a nonce does not apply.
        ) {
            $this->wc_bypass_reason = 'query_string';
            return true;
        }

        if ($request_uri !== '' && preg_match('#[?&](wc-ajax|add-to-cart|remove_item|undo_item|password-reset|key)=#i', $request_uri)) {
            $this->wc_bypass_reason = 'query_string';
            return true;
        }

        return false;
    }

    /**
     * Ace Crawl Enhancer's custom sitemap routes, or null when it is not active. Crawl 1.0.98 renamed the
     * function; both names are accepted because the two plugins deploy separately on each site.
     */
    private function crawl_sitemap_routes() {
        if (function_exists('acecrawl_sitemap_custom_routes')) {
            return (array) acecrawl_sitemap_custom_routes();
        }
        if (function_exists('ace_sitemap_powertools_custom_routes')) {
            return (array) ace_sitemap_powertools_custom_routes();
        }
        return null;
    }

    private function is_sitemap_request() {
        if (isset($_GET['sitemap']) || isset($_GET['sitemap-stylesheet'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Anonymous front-end page view: the query flag is only tested to decide whether the page may be cached, nothing is changed, so a nonce does not apply.
            return true;
        }

        $request_uri = $_SERVER['REQUEST_URI'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: only tested to decide whether this page view may be cached, and the drop-in makes the same test on the raw request before WordPress loads; never stored or output.
        if ($request_uri === '') {
            return false;
        }

        if (strpos($request_uri, 'wp-sitemap') !== false || strpos($request_uri, 'sitemap') !== false) {
            return true;
        }

        $crawl_routes = $this->crawl_sitemap_routes();
        if ($crawl_routes !== null) {
            $path = wp_parse_url($request_uri, PHP_URL_PATH);
            $path = trim((string) $path, '/');
            if ($path === 'sitemap.xml' || $path === 'sitemap.xsl' || $path === 'sitemap-index.xsl') {
                return true;
            }
            if ($path !== '') {
                $routes = $crawl_routes;
                foreach (array_keys($routes) as $slug) {
                    $slug = trim((string) $slug, '/');
                    if ($slug === '') {
                        continue;
                    }
                    if ($path === $slug . '.xml') {
                        return true;
                    }
                    if (preg_match('~^' . preg_quote($slug, '~') . '-\\d+\\.xml$~i', $path)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * True when request is an admin/auth/system endpoint where plugin cache URL/header mutation must not run.
     */
    private function is_admin_auth_or_system_request() {
        if (is_admin() || wp_doing_ajax() || $this->is_rest_request()) {
            return true;
        }

        $request_uri = $_SERVER['REQUEST_URI'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: only tested to decide whether this page view may be cached, and the drop-in makes the same test on the raw request before WordPress loads; never stored or output.
        if ($request_uri === '') {
            return false;
        }

        return (bool) preg_match('#/(wp-login\.php|wp-admin(?:/|$)|xmlrpc\.php|wp-cron\.php)#i', $request_uri);
    }

    /**
     * Detect local/dev-only URLs in rendered HTML that should never be persisted in shared page cache.
     */
    private function contains_local_dev_asset_references($html) {
        if (!is_string($html) || $html === '') {
            return false;
        }

        // Local filesystem URLs and local dev-server assets can leak broken references to other visitors.
        return (bool) preg_match(
            '#(?:file://|ws://(?:localhost|127\.0\.0\.1)|wss://(?:localhost|127\.0\.0\.1)|(?:localhost|127\.0\.0\.1):\d{2,5}/|/refresh\.js(?:\?|["\'\s>]))#i',
            $html
        );
    }
    
    /**
     * Attempt to serve compressed cache directly without decompression if no dynamic placeholders exist.
     *
     * @param string $cache_key Cache key
     * @return string|null Compressed bytes ready for output, or null to use the standard path
     */
    private function try_serve_compressed_directly($cache_key) {
        if ($this->is_admin_auth_or_system_request()) {
            return null;
        }
        if (empty($this->settings['enable_compression'])) return null;
        if (!$this->dynamic_placeholders_enabled && !$this->enable_dynamic_block_placeholders) {
            $redis = null;
            if ($this->cache_manager && method_exists($this->cache_manager, 'get_raw_client')) {
                $redis = $this->cache_manager->get_raw_client();
            }
            if (!$redis) return null;

            if (!empty($this->settings['enable_minification'])) {
                $minified_key = 'page_cache_min:' . $cache_key;
                $compressed = $redis->get($minified_key);
                $compressed = $this->normalize_cached_payload_for_marker_parse($compressed);
                if ($compressed !== false && is_string($compressed) && preg_match('/^(br\\d{0,2}|gz\\d{0,2}|br|gz):/', $compressed, $m) === 1) {
                    $prefix_len = strlen($m[0]);
                    $compressed_bytes = substr($compressed, $prefix_len);
                    if (preg_match('/^br/', $m[1]) && $this->client_accepts_encoding('br')) {
                        if (!headers_sent()) {
                            header('Content-Encoding: br');
                            header('Vary: Accept-Encoding');
                            if (function_exists('header_remove')) { header_remove('Content-Length'); }
                            header('Content-Length: ' . strlen($compressed_bytes));
                        }
                        return $compressed_bytes;
                    }
                    // Serve direct gzip bytes only if payload is true gzip stream (not zlib deflate wrapper).
                    if (preg_match('/^gz/', $m[1]) && $this->client_accepts_encoding('gzip') && $this->is_gzip_stream($compressed_bytes)) {
                        if (!headers_sent()) {
                            header('Content-Encoding: gzip');
                            header('Vary: Accept-Encoding');
                            if (function_exists('header_remove')) { header_remove('Content-Length'); }
                            header('Content-Length: ' . strlen($compressed_bytes));
                        }
                        return $compressed_bytes;
                    }
                }
            }

            $regular_key = 'page_cache:' . $cache_key;
            $compressed = $redis->get($regular_key);
            $compressed = $this->normalize_cached_payload_for_marker_parse($compressed);
            if ($compressed !== false && is_string($compressed) && preg_match('/^(br\\d{0,2}|gz\\d{0,2}|br|gz):/', $compressed, $m) === 1) {
                $prefix_len = strlen($m[0]);
                $compressed_bytes = substr($compressed, $prefix_len);
                if (preg_match('/^br/', $m[1]) && $this->client_accepts_encoding('br')) {
                    if (!headers_sent()) {
                        header('Content-Encoding: br');
                        header('Vary: Accept-Encoding');
                        if (function_exists('header_remove')) { header_remove('Content-Length'); }
                        header('Content-Length: ' . strlen($compressed_bytes));
                    }
                    return $compressed_bytes;
                }
                if (preg_match('/^gz/', $m[1]) && $this->client_accepts_encoding('gzip') && $this->is_gzip_stream($compressed_bytes)) {
                    if (!headers_sent()) {
                        header('Content-Encoding: gzip');
                        header('Vary: Accept-Encoding');
                        if (function_exists('header_remove')) { header_remove('Content-Length'); }
                        header('Content-Length: ' . strlen($compressed_bytes));
                    }
                    return $compressed_bytes;
                }
            }
        }

        return null;
    }

    /**
     * Normalize cached payload values so marker parsing works even if a serializer wrapped strings.
     *
     * @param mixed $payload
     * @return mixed
     */
    private function normalize_cached_payload_for_marker_parse($payload) {
        if (!is_string($payload)) {
            return $payload;
        }

        if (preg_match('/^(?:br\\d{0,2}|gz\\d{0,2}|br|gz|raw):/', $payload) === 1) {
            return $payload;
        }

        // A serialised string declares its own length, and unserialize() trusts
        // that number enough to allocate for it. Check it against the bytes we
        // actually hold first: a corrupt s:4294967296:"... header is an
        // allocation request, not a cache value.
        if (preg_match('/^s:(\d{1,10}):"/', $payload, $len_m) !== 1
            || (int) $len_m[1] > strlen($payload)) {
            return $payload;
        }

        $decoded = null;
        if (function_exists('maybe_unserialize')) {
            $decoded = maybe_unserialize($payload);
        } else {
            $decoded = @unserialize($payload);
        }

        if (is_string($decoded)) {
            return $decoded;
        }

        return $payload;
    }

    /**
     * Case-insensitive Accept-Encoding check.
     */
    private function client_accepts_encoding($encoding) {
        $accept = $_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: only searched for fixed encoding names, exactly as the drop-in does before WordPress loads; never stored or output.
        return stripos((string) $accept, (string) $encoding) !== false;
    }

    /**
     * True when byte sequence looks like gzip stream.
     */
    private function is_gzip_stream($bytes) {
        return is_string($bytes) && strlen($bytes) >= 2 && substr($bytes, 0, 2) === "\x1f\x8b";
    }

    /**
     * Start full page cache output buffering
     */
    public function start_full_page_cache() {
        // WordPress owns the complete response buffer from 6.9 onward.
        if (!function_exists('wp_start_template_enhancement_output_buffer')) return;
        if ($this->page_cache_started) {
            return;
        }
        $this->page_cache_started = true;
        $li = $this->is_logged_in_variant();
        if ($this->singular_response_is_private() || self::headers_disallow_shared_cache($this->headers_for_store_check())) {
            $this->send_cache_status('BYPASS', 'private_response');
            return;
        }
        if ($this->is_admin_auth_or_system_request()) {
            return;
        }
        // "Never cache this response" (WooCommerce basket/checkout/account, Jetpack subscribers,
        // live pricing pages): neither serve a stored copy nor store this one, and drop any copy stored
        // before the page said so (once an hour per path). WooCommerce defines it on 'wp', before this.
        if (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) {
            $this->send_cache_status('BYPASS', 'donotcachepage');
            $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/'); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: names the stored page to drop or refresh, so it must be the same request URI the page was cached under.
            $host = (string) ($_SERVER['HTTP_HOST'] ?? ''); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: only hashed or normalised into a Redis key that must match the one built from the raw request when the page was stored.
            try {
                if ($this->cache_manager && method_exists($this->cache_manager, 'add')
                    && $this->cache_manager->add('ace_rc:dnc:' . md5($host . $uri), 1, HOUR_IN_SECONDS)) {
                    $this->purge_url($uri);
                }
            } catch (\Throwable $t) {}
            return;
        }
        // Respect no-cache warm window transient
        if (get_transient('aceredis_no_cache_window')) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Logger::trace('AceRedisCache: skip start_full_page_cache due to no_cache_window');
            }
            $this->send_cache_status('BYPASS', 'warming');
            return;
        }
        // Allow explicit bypass for benchmarking: ?aceredis_nocache=1
        if (isset($_GET['aceredis_nocache']) && $_GET['aceredis_nocache'] == '1') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Anonymous front-end page view: the query flag is only tested to decide whether the page may be cached, nothing is changed, so a nonce does not apply.
            $this->send_cache_status('BYPASS', 'query_string');
            return; // don't start buffering or touch cache
        }
        // Previews and the Customizer show unsaved changes: never serve or store them.
        if (\is_preview() || \is_customize_preview() || isset($_GET['preview']) || isset($_GET['customize_changeset_uuid'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Anonymous front-end page view: the query flag is only tested to decide whether the page may be cached, nothing is changed, so a nonce does not apply.
            $this->send_cache_status('BYPASS', 'preview');
            return;
        }
        $cache_key = $this->generate_page_cache_key();
        if ($li && !headers_sent()) {
            header('X-AceRedisCache-Variant: ' . $this->logged_in_variant());
        }

        // Cache primers / stale-while-revalidate refreshers must REGENERATE and re-store, not be
        // served the existing (possibly stale) copy. When the request carries a primer header we
        // skip the serve and fall through to the store path, overwriting the entry in place while
        // other visitors keep being served the old copy until it is replaced.
        $is_prime_refresh = !empty($_SERVER['HTTP_X_ACEREDIS_PRIME'])
            || !empty($_SERVER['HTTP_X_ACEREDIS_SITEMAP_PRIME'])
            || !empty($_SERVER['HTTP_X_ACEREDIS_REFRESH']);

        $direct_compressed = null;
        // A signed-in copy always goes through the standard path: its nonces and toolbar are put back.
        if (!$is_prime_refresh && !$li && empty($this->settings['enable_static_asset_cache'])) {
            $direct_compressed = $this->try_serve_compressed_directly($cache_key);
        }
        if ($direct_compressed !== null) {
            $not_modified = false;
            if (!headers_sent()) {
                header('X-AceRedisCache: HIT-COMPRESSED');
                $this->emit_browser_cache_headers('hit', $cache_key);
                $this->send_stored_edge_headers($cache_key);
                RedisHealth::record_page_result('hit');
                $not_modified = $this->maybe_send_not_modified($cache_key);
            }
            $this->maybe_trigger_swr_refresh($cache_key);
            if ($not_modified) { exit; }
            echo $direct_compressed; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Replay the complete site-generated response; escaping corrupts HTML and compressed bytes.
            if (defined('ACEREDIS_EXIT_ON_HIT') ? ACEREDIS_EXIT_ON_HIT : true) { exit; }
            return;
        }

        // Standard path: fetch raw (decompressed) so we can safely perform placeholder expansion when needed
        $cached_content = $is_prime_refresh ? null : $this->cache_manager->get_with_minification($cache_key, false);
        if ($cached_content !== null) {
            // Prevent serving cached page for now non-published singular content
            if (is_singular()) {
                $post_obj = get_post();
                if ($post_obj && $post_obj->post_status !== 'publish') {
                    if (defined('WP_DEBUG') && WP_DEBUG) { $cached_content .= "\n<!-- AceRedisCache: discard HIT non-publish status={$post_obj->post_status} id={$post_obj->ID} -->"; }
                    $cached_content = null; // force MISS path
                }
            }
        }
        // A signed-in copy is served only while fresh. Its refresher would be a guest request, so
        // a stale one is re-rendered for this visitor instead of served and refreshed behind them.
        if ($cached_content !== null && $li && !$this->logged_in_copy_is_fresh($cache_key)) {
            $cached_content = null;
        }
        if ($cached_content !== null) {
            if ($this->enable_dynamic_block_placeholders) {
                $cached_content = $this->expand_dynamic_block_placeholders($cached_content);
            }
            if ($this->dynamic_placeholders_enabled) {
                $cached_content = $this->expand_allowlisted_dynamic_placeholders($cached_content);
                if (defined('WP_DEBUG') && WP_DEBUG && strpos($cached_content, 'AceRedisCache:') === false) {
                    $cached_content .= "\n<!-- AceRedisCache: page_cache=HIT dynamic=on -->";
                }
            }
            $cached_content = $this->rewrite_image_urls_for_cache_busting($cached_content);
            if ($li) {
                $cached_content = $this->restore_logged_in_copy($cached_content);
            }
            $not_modified = false;
            if (!headers_sent()) {
                header('X-AceRedisCache: HIT');
                // WordPress already sent no-cache headers for a signed-in visitor; keep them.
                if (!$li) $this->emit_browser_cache_headers('hit', $cache_key);
                if (!$li) { $this->send_stored_edge_headers($cache_key); }
                RedisHealth::record_page_result('hit');
                if ($this->dynamic_microcache_enabled) {
                    header('X-AceRedisCache-Dynamic-MicroHits: ' . $this->dynamic_microcache_hits);
                }
                if (!$li) $not_modified = $this->maybe_send_not_modified($cache_key);
            }
            if ($not_modified) {
                $this->maybe_trigger_swr_refresh($cache_key);
                exit;
            }
            // Re-apply compression for delivery if enabled and client accepts it
            $cached_content = $this->maybe_recompress_for_output($cached_content);
            if (!$li) $this->maybe_trigger_swr_refresh($cache_key);
            echo $cached_content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Replay the complete site-generated response; escaping corrupts HTML and compressed bytes.
            if (defined('ACEREDIS_EXIT_ON_HIT') ? ACEREDIS_EXIT_ON_HIT : true) { exit; }
            return;
        }
        
        // Cache miss: optionally enable dynamic placeholder capture
        if ($this->enable_dynamic_block_placeholders) {
            $this->placeholder_blocks = [];
            add_filter('render_block', [$this, 'filter_render_block_for_placeholders'], 5, 2);
        }
        if ($this->dynamic_placeholders_enabled) {
            add_filter('render_block', [$this, 'filter_render_block_allowlist_dynamic'], 9, 2);
        }
        if ($li) {
            $this->li_render = new LoggedInPageCache();
            add_filter('nonce_life', [$this->li_render, 'record_nonce_action'], PHP_INT_MAX, 2);
            add_action('wp_before_admin_bar_render', [$this->li_render, 'bar_start'], PHP_INT_MIN);
            add_action('wp_after_admin_bar_render', [$this->li_render, 'bar_end'], PHP_INT_MAX);
        }
        
        // Start output buffering
        add_filter('wp_template_enhancement_output_buffer', function($content) use ($cache_key, $li) {
            // Canonical host enforcement & poison prevention
            $home_host = wp_parse_url(home_url(), PHP_URL_HOST);
            $req_host = isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])) : '';
            $host_mismatch = !self::request_matches_home_authority(home_url(), $req_host);
            // An IP configured as the site's own address is valid (local/test installs).
            $is_ip = $host_mismatch && filter_var($req_host, FILTER_VALIDATE_IP) !== false;
            $skip_cache_reason = null;
            if ($is_ip) { $skip_cache_reason = 'ip_host'; }
            // The standard "never cache this response" signal: WooCommerce sets it on the basket,
            // checkout and account pages, Jetpack for subscribers, plugins on live pricing or blocked
            // responses. It was not honoured here, so a guest's (empty) basket was stored and served.
            $do_not_cache = defined('DONOTCACHEPAGE') && DONOTCACHEPAGE;
            if ($do_not_cache) { $skip_cache_reason = 'donotcachepage'; }
            // Optional: allow override via filter
            $skip_cache = apply_filters('aceredis_skip_page_cache_store', ($is_ip || $host_mismatch || $do_not_cache), [
                'home_host' => $home_host,
                'request_host' => $req_host,
                'is_ip' => $is_ip,
                'host_mismatch' => $host_mismatch,
            ]);
            // Store on first view. Until 0.10.6 a page was only stored on its second view when the
            // transient cache was off, from the days before WordPress's own response buffer, when
            // a first render could be captured with late styles missing. The first and second
            // renders are now byte for byte the same (checked on block and classic themes), so
            // the wait only cost every page an extra uncached view. A site that still wants it
            // returns true from this filter.
            $warm_gate_enabled = apply_filters('aceredis_enable_first_pass_skip', false, $cache_key, $this->settings);
            $is_first_pass = false;
            if ($warm_gate_enabled) {
                $path = $_SERVER['REQUEST_URI'] ?? '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: only hashed or normalised into a Redis key that must match the one built from the raw request when the page was stored.
                // Mark warmed (so subsequent request can store) but skip storing this pass.
                $is_first_pass = $this->mark_path_requires_first_pass($path);
            }
            // If this request is for a single post that has a pending first-pass marker (post just updated), treat like first pass.
            if (!$is_first_pass && is_singular() && ($post_obj = get_post()) && $this->has_post_first_pass_flag($post_obj->ID)) {
                if ($this->consume_post_first_pass_flag($post_obj->ID)) {
                    $is_first_pass = true;
                    if (defined('WP_DEBUG') && WP_DEBUG) { $content .= "\n<!-- AceRedisCache: post_first_pass_skip id={$post_obj->ID} -->"; }
                }
            }
            // Global warm window skip: during short window after any post update avoid storing if style assets incomplete.
            if (!$is_first_pass) {
                $global_until = $this->get_global_asset_warm_until();
                if ($global_until && time() < $global_until) {
                    if (!$this->is_style_asset_complete($content)) {
                        $is_first_pass = true;
                        if (defined('WP_DEBUG') && WP_DEBUG) { $content .= "\n<!-- AceRedisCache: global_asset_warm_skip until={$global_until} -->"; }
                    } else {
                        // Assets look complete; end warm window early
                        $this->clear_global_asset_warm_until();
                    }
                }
            }
            if ($host_mismatch && !$is_ip) {
                // If mismatch but not IP, we can attempt canonical rewrite before caching
                // Replace absolute URLs using the request host with the home host
                if ($home_host && $req_host) {
                    $content = str_replace('//' . $req_host . '/', '//' . $home_host . '/', $content);
                }
            }
            $content = $this->rewrite_image_urls_for_cache_busting($content);
            $content = $this->inject_lazy_loading($content);
            // Build cache version separate from user output if we have placeholders
            $cache_version = $content;
            if ($this->enable_dynamic_block_placeholders && !empty($this->placeholder_blocks)) {
                foreach ($this->placeholder_blocks as $id => $blockData) {
                    $pattern = '/<!--ACE_BLOCK_START:' . preg_quote($id, '/') . '-->.*?<!--ACE_BLOCK_END:' . preg_quote($id, '/') . '-->/s';
                    $encoded = base64_encode(wp_json_encode($blockData['block']));
                    if ($encoded === false) { $encoded = ''; }
                    $placeholder = '<!--ACE_BLOCK_DYNAMIC:' . $encoded . '-->';
                    $cache_version = preg_replace($pattern, $placeholder, $cache_version);
                }
            }
            if ($this->dynamic_placeholders_enabled && !empty($this->dynamic_placeholder_hashes)) {
                foreach (array_keys($this->dynamic_placeholder_hashes) as $hash) {
                    $pattern = '/<!--ACE_DYNAMIC_START:' . preg_quote($hash, '/') . '-->.*?<!--ACE_DYNAMIC_END:' . preg_quote($hash, '/') . '-->/s';
                    $placeholder = '<!--ACE_DYNAMIC blk:' . $hash . ':v1-->';
                    $cache_version = preg_replace($pattern, $placeholder, $cache_version);
                }
            }
            $li_block_reason = null;
            if ($li && $this->li_render) {
                remove_filter('nonce_life', [$this->li_render, 'record_nonce_action'], PHP_INT_MAX);
                $cache_version = LoggedInPageCache::to_stored($cache_version, $this->li_render->actions(), 'wp_create_nonce');
                $content = LoggedInPageCache::strip_markers($content);
                $li_block_reason = LoggedInPageCache::identity_block_reason($cache_version, \wp_get_current_user());
                $li_block_reason = apply_filters('aceredis_logged_in_store_block', $li_block_reason, $cache_version, \wp_get_current_user());
            }
            $has_local_dev_refs = $this->contains_local_dev_asset_references($cache_version);
            // Only ever store a real, complete page. See page_cache_store_block_reason()
            // for what each guard is protecting against - a 404 or a blank-main 200 that
            // reaches Redis re-serves itself for the whole TTL.
            $store_block_reason = $this->page_cache_store_block_reason($content);
            if ($store_block_reason === null && is_string($li_block_reason) && $li_block_reason !== '') {
                $store_block_reason = $li_block_reason;
            }

            // Edge cache headers (CDN-Cache-Control and cache tags), only for a guest page that
            // will be stored. Empty unless the site has switched them on.
            $edge_lines = (!$li && !$skip_cache && !$is_first_pass && $store_block_reason === null)
                ? EdgeHeaders::lines_for_query($GLOBALS['wp_query'] ?? null, (array) $this->settings, EdgeHeaders::shared_max_age((array) $this->settings))
                : [];

            // Cache the content with intelligent minification handling
            if (!$skip_cache && !$is_first_pass && !$has_local_dev_refs && $store_block_reason === null && !empty($content) && $this->register_page_cache_path() && $this->register_singular_cache_path()) {
                $this->cache_manager->set_with_minification($cache_key, $cache_version, $this->minification, $this->page_cache_physical_ttl());
                // Store precise stored_at meta side key (sparse small JSON)
                try {
                    if ($this->cache_manager && method_exists($this->cache_manager, 'set')) {
                        $meta_key = $this->page_cache_meta_prefix . $cache_key;
                        $this->cache_manager->set($meta_key, [ 'stored_at' => time() ], $this->page_cache_physical_ttl());
                    }
                } catch (\Throwable $t) {}
                $this->publish_page_freshness($cache_key);
                if (!$li) { $this->store_edge_headers($cache_key, $edge_lines); }
                // A background refresh replaced the stored copy: clear the same page in a Varnish
                // in front, which otherwise keeps serving the copy it already had.
                if (!$li && (!empty($_SERVER['HTTP_X_ACEREDIS_PRIME']) || !empty($_SERVER['HTTP_X_ACEREDIS_SITEMAP_PRIME']) || !empty($_SERVER['HTTP_X_ACEREDIS_REFRESH']))) {
                    VarnishBridge::refreshed((string) ($_SERVER['REQUEST_URI'] ?? '')); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: names the stored page to drop or refresh, so it must be the same request URI the page was cached under.
                }
            } elseif ($skip_cache && defined('WP_DEBUG') && WP_DEBUG) {
                $content .= "\n<!-- AceRedisCache: page_cache=SKIP host={$req_host} reason=" . ($skip_cache_reason ?: 'mismatch') . " -->";
            } elseif ($is_first_pass && defined('WP_DEBUG') && WP_DEBUG) {
                $content .= "\n<!-- AceRedisCache: first_pass_skip -->";
            } elseif ($has_local_dev_refs && defined('WP_DEBUG') && WP_DEBUG) {
                $content .= "\n<!-- AceRedisCache: page_cache=SKIP reason=local_dev_asset_reference -->";
            } elseif ($store_block_reason !== null && defined('WP_DEBUG') && WP_DEBUG) {
                $content .= "\n<!-- AceRedisCache: page_cache=SKIP reason={$store_block_reason} -->";
            }
            // A copy stored before this page said "do not cache" would otherwise keep being served
            // (and, once stale, queue refreshes that never store). Drop it, once an hour per path.
            if ($do_not_cache && $this->cache_manager && method_exists($this->cache_manager, 'add')) {
                $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/'); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: only hashed or normalised into a Redis key that must match the one built from the raw request when the page was stored.
                try {
                    if ($this->cache_manager->add('ace_rc:dnc:' . md5($req_host . $uri), 1, HOUR_IN_SECONDS)) {
                        $this->purge_url($uri);
                    }
                } catch (\Throwable $t) {}
            }
            // For the live response, strip only the wrapper markers (leave real dynamic content rendered)
            if ($this->enable_dynamic_block_placeholders && !empty($this->placeholder_blocks)) {
                foreach ($this->placeholder_blocks as $id => $blockData) {
                    $content = str_replace(["<!--ACE_BLOCK_START:$id-->", "<!--ACE_BLOCK_END:$id-->"] , '', $content);
                }
                remove_filter('render_block', [$this, 'filter_render_block_for_placeholders'], 5);
            }
            if ($this->dynamic_placeholders_enabled && !empty($this->dynamic_placeholder_hashes)) {
                foreach (array_keys($this->dynamic_placeholder_hashes) as $hash) {
                    $content = str_replace(["<!--ACE_DYNAMIC_START:$hash-->", "<!--ACE_DYNAMIC_END:$hash-->"] , '', $content);
                }
                remove_filter('render_block', [$this, 'filter_render_block_allowlist_dynamic'], 9);
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    $content .= "\n<!-- AceRedisCache: page_cache=MISS dynamic_used=" . $this->dynamic_placeholder_stats['count']
                        . '/limit=' . $this->dynamic_placeholder_limit
                        . ($this->dynamic_placeholder_stats['skipped_over_limit'] ? ' capped=1' : '') . ' -->';
                }
            }
            if (!headers_sent()) {
                // Why this response was not stored, if it was not (#54).
                $miss_reason = '';
                if ($skip_cache) {
                    $miss_reason = $skip_cache_reason ?: 'host_mismatch';
                } elseif ($is_first_pass) {
                    $miss_reason = 'first_view';
                } elseif ($has_local_dev_refs) {
                    $miss_reason = 'local_dev_asset_reference';
                } elseif ($store_block_reason !== null) {
                    $miss_reason = $store_block_reason;
                }
                $redis_down = $this->redis_connection && $this->redis_connection->is_unavailable();
                $this->send_cache_status($redis_down ? 'BYPASS' : 'MISS', $redis_down ? 'redis_unavailable' : $miss_reason);
                // The fresh render carries its tags but not the shared lifetime (it is sent no-cache).
                EdgeHeaders::send(EdgeHeaders::without_lifetime($edge_lines));
                if (!$redis_down) { RedisHealth::record_page_result('miss'); }
                if ($li && $store_block_reason !== null) header('X-AceRedisCache-Skip: ' . $store_block_reason);
                if (!$li && $store_block_reason !== 'private_response' && $store_block_reason !== 'protected_post') $this->emit_browser_cache_headers('miss', $cache_key);
            }
            // Compress final output if enabled before sending to client
            return $content;
        }, PHP_INT_MAX);
    }

    /**
     * Re-compress dynamic-expanded HTML for output honoring settings & client Accept-Encoding.
     * We do NOT overwrite the stored cache (already stored compressed or raw earlier); this is a response-layer concern.
     */
    private function maybe_recompress_for_output($html) {
        if ($this->is_admin_auth_or_system_request()) {
            return $html;
        }
        if (empty($this->settings['enable_compression']) || !is_string($html) || $html === '') {
            return $html;
        }
        $accept = $_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: only searched for fixed encoding names, exactly as the drop-in does before WordPress loads; never stored or output.
        $method = $this->settings['compression_method'] ?? 'brotli';
        // Prefer brotli if configured & accepted
        if ($method === 'brotli' && strpos($accept, 'br') !== false && function_exists('brotli_compress')) {
            $level = (int) apply_filters('aceredis_brotli_level_page', $this->settings['brotli_level_page'] ?? 9);
            $compressed = @brotli_compress($html, max(0,min(11,$level)));
            if ($compressed !== false) {
                if (!headers_sent()) {
                    header('Content-Encoding: br');
                    header('Vary: Accept-Encoding');
                    if (function_exists('header_remove')) { header_remove('Content-Length'); }
                    header('Content-Length: ' . strlen($compressed));
                }
                return $compressed;
            }
        }
        // Fallback to gzip if accepted
        if (strpos($accept, 'gzip') !== false && (function_exists('gzencode') || function_exists('gzcompress'))) {
            $level = (int) apply_filters('aceredis_gzip_level_page', $this->settings['gzip_level_page'] ?? 6);
            $level = max(0,min(9,$level));
            $compressed = false;
            if (function_exists('gzencode')) { $compressed = @gzencode($html, $level); }
            elseif (function_exists('gzcompress')) { $compressed = @gzcompress($html, $level); }
            if ($compressed !== false) {
                if (!headers_sent()) {
                    header('Content-Encoding: gzip');
                    header('Vary: Accept-Encoding');
                    if (function_exists('header_remove')) { header_remove('Content-Length'); }
                    header('Content-Length: ' . strlen($compressed));
                }
                return $compressed;
            }
        }
        return $html;
    }

    /**
     * Is this a REST API request? REST_REQUEST is only defined once the REST server
     * dispatches, which is after the page cache has decided whether to serve or
     * store, so a /wp-json/ response used to be cached as a page and stamped with
     * the page TTL. The path and the rest_route query var are checked as well.
     */
    public static function request_matches_home_authority($home, $request_host) {
        if (!is_string($request_host) || $request_host === '' || preg_match('~[\s/@?#\\\\]~', $request_host)) return false;
        $home_parts = wp_parse_url($home);
        $request_parts = wp_parse_url('http://' . $request_host);
        if (!is_array($home_parts) || !is_array($request_parts) || empty($home_parts['host']) || empty($request_parts['host'])) return false;
        $default_port = ($home_parts['scheme'] ?? 'http') === 'https' ? 443 : 80;
        return strtolower($home_parts['host']) === strtolower($request_parts['host'])
            && (int) ($home_parts['port'] ?? $default_port) === (int) ($request_parts['port'] ?? $default_port);
    }

    private function is_rest_request() {
        if (defined('REST_REQUEST') && REST_REQUEST) return true;
        $path = (string) wp_parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: only tested to decide whether this page view may be cached, and the drop-in makes the same test on the raw request before WordPress loads; never stored or output.
        $prefix = function_exists('rest_get_url_prefix') ? rest_get_url_prefix() : 'wp-json';
        if ($path !== '' && preg_match('#^/' . preg_quote($prefix, '#') . '(/|$)#', $path)) return true;
        return isset($_GET['rest_route']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Anonymous front-end page view: the query flag is only tested to decide whether the page may be cached, nothing is changed, so a nonce does not apply.
    }

    /**
     * The main query, only when it is safe to interrogate. Called from the page cache
     * plumbing, which can run before the query exists, so never reach for the
     * conditional tags directly - is_404() et al. emit a _doing_it_wrong() notice when
     * the query is not set up yet.
     *
     * @return \WP_Query|null
     */
    private function main_query_or_null() {
        $query = $GLOBALS['wp_query'] ?? null;
        return ($query instanceof \WP_Query) ? $query : null;
    }

    /**
     * The status code this response will actually carry.
     *
     * http_response_code() alone is not trustworthy here for two reasons, both of which
     * let the old ">= 300" guard sail straight past a 404:
     *  - off a web SAPI (wp-cli primers, CLI cron warmers) it returns bool false, and in
     *    PHP 8 `false >= 300` is false, so the guard silently picks the "public" branch;
     *  - it only knows what PHP has been told so far. WordPress decides the 404 in
     *    WP::handle_404(), and anything that calls status_header(404) later - a hub route
     *    that 404s while the template renders - lands after we have already emitted
     *    headers, because a cache HIT emits and exits at template_include.
     * WordPress's own view of the request (is_404()) is settled before either of those,
     * so ask it as well and let it win. $code is injectable for the tests.
     *
     * @param int|null $code Override for the PHP-level status code.
     * @return int
     */
    private function current_response_code($code = null) {
        if ($code === null) {
            $code = function_exists('http_response_code') ? http_response_code() : 200;
        }
        if (!is_int($code) || $code <= 0) {
            $code = 200; // false/0 means "nobody set one", which means 200 on the wire.
        }
        $query = $this->main_query_or_null();
        if ($query && $query->is_404()) {
            $code = 404;
        }
        return $code;
    }

    /**
     * Why this render must not enter the page cache, or null when it may.
     *
     * Every one of these guards is here because the store path will otherwise happily
     * pin a response that is not a real page, and a pinned non-page survives for the
     * full TTL in Redis AND in every shared cache in front of us. Do not remove them
     * without a replacement:
     *  - a 404 body cached under its own URL is a poisoned entry that re-serves itself
     *    (MISS, HIT, HIT) and, worse, is exactly what a temporarily broken route emits;
     *  - any non-200 status (redirects, 5xx from a half-deployed tree) is a transient
     *    condition being frozen for a week;
     *  - search results are per-query and unbounded, and feeds are not HTML pages at all;
     *  - a structurally valid 200 whose main panel is empty is the blank-page failure
     *    that got pinned for a week after a deploy raced the opcache clear. The HTML
     *    parses, the status is 200, and nothing else here would have caught it.
     *
     * @param string   $content Rendered response body.
     * @param int|null $code    Override for the PHP-level status code (tests).
     * @return string|null Reason slug, or null to allow the store.
     */
    private function register_page_cache_path() {
        try {
            return PagePathIndex::register($this->cache_manager->get_raw_client(), home_url(), self::normalize_request_uri($_SERVER['REQUEST_URI'] ?? '/'), $this->page_cache_physical_ttl()); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: the page cache key must match the one the drop-in builds before WordPress loads.
        } catch (\Throwable $error) { return false; }
    }

    private function singular_path_index_key($post_id) {
        return $this->site_scoped_key('ace_rc:post_page_paths_v3') . ':' . (int) $post_id;
    }

    private function register_singular_cache_path() {
        $query = $this->main_query_or_null();
        if (!$query || !$query->is_singular()) return true;
        $post = $query->get_queried_object();
        if (!self::post_allows_shared_cache($post)) return false;
        try {
            $redis = $this->cache_manager->get_raw_client();
            if (!$redis || !method_exists($redis, 'rawCommand')) return false;
            $key = $this->singular_path_index_key($post->ID);
            $path = self::normalize_request_uri($_SERVER['REQUEST_URI'] ?? '/'); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: the page cache key must match the one the drop-in builds before WordPress loads.
            return PagePathIndex::register($redis, home_url(), $path, $this->page_cache_physical_ttl(), $key);
        } catch (\Throwable $error) { return false; }
    }

    private function purge_recorded_post_paths($post_id) {
        try {
            $redis = $this->cache_manager->get_raw_client();
            if (!$redis || !method_exists($redis, 'rawCommand')) return;
            $key = $this->singular_path_index_key($post_id);
            $paths = $redis->rawCommand('ZRANGE', $key, '0', (string) (PagePathIndex::LIMIT - 1));
            if (is_array($paths) && $paths) $this->invalidate_paths($paths);
            // Keep the bounded index until its TTL so a subsequent retry can purge again.
        } catch (\Throwable $error) {
            if (defined('WP_DEBUG') && WP_DEBUG) Logger::problem('Ace Redis Cache: protected post invalidation could not reach Redis.');
        }
    }

    public static function headers_disallow_shared_cache(array $headers) {
        foreach ($headers as $header) {
            if (stripos($header, 'Set-Cookie:') === 0) return true;
            if (stripos($header, 'Cache-Control:') === 0 && preg_match('/(?:^|[,\s:])(?:private|no-store|no-cache)(?:[=,\s]|$)/i', $header)) return true;
        }
        return false;
    }

    public static function post_allows_shared_cache($post) {
        return is_object($post) && ($post->post_status ?? '') === 'publish' && empty($post->post_password);
    }

    private function singular_response_is_private() {
        $query = $this->main_query_or_null();
        return $query && $query->is_singular() && !self::post_allows_shared_cache($query->get_queried_object());
    }

    private function page_cache_store_block_reason($content, $code = null) {
        if ($this->singular_response_is_private()) return 'protected_post';
        if (self::headers_disallow_shared_cache($this->headers_for_store_check())) return 'private_response';
        if (!is_string($content) || trim($content) === '') {
            return 'empty_body';
        }
        $query = $this->main_query_or_null();
        // 404 first, so the debug reason names the actual fault rather than the status
        // code it implies.
        if ($query && $query->is_404()) {
            return 'is_404';
        }
        if ($this->current_response_code($code) !== 200) {
            return 'status_not_200';
        }
        if ($query) {
            if ($query->is_search()) {
                return 'is_search';
            }
            if ($query->is_feed()) {
                return 'is_feed';
            }
        }
        if (!$this->rendered_main_is_substantive($content)) {
            return 'empty_main';
        }
        // A site can insist on more before a page is kept, for instance that a single event
        // page carries its headline and its Event schema, so a half-rendered page never re-serves itself.
        $reason = apply_filters('aceredis_page_store_block_reason', null, $content, $query);
        return is_string($reason) && $reason !== '' ? $reason : null;
    }

    /**
     * Does the rendered page actually carry a populated main panel?
     *
     * Cheap and deliberately defensive: a string search for the shell's main element,
     * a depth-counted scan to its close so nested <main> cannot truncate the slice,
     * then script/style/comment removal before measuring the visible text. If the
     * element cannot be found at all we return false - an unrecognisable document is
     * precisely the shape a fatal-error or half-booted render takes, and storing it is
     * the failure we are here to prevent.
     *
     * @param string $html Rendered response body.
     * @return bool
     */
    private function rendered_main_is_substantive($html) {
        $min_bytes = (int) apply_filters('aceredis_min_main_text_bytes', 400, $html);
        $marker = (string) apply_filters('aceredis_main_content_marker', 'ace-shell__main', $html);
        $floor = (int) apply_filters('aceredis_min_structured_text_bytes', 40, $html);
        return self::main_is_substantive($html, $min_bytes, $marker, $floor);
    }

    /**
     * The check behind rendered_main_is_substantive(), without the filters.
     *
     * @param string $html      Rendered response body.
     * @param int    $min_bytes Visible text a main needs to count as populated on its own.
     * @param string $marker    Class on the site's own main element, or ''.
     * @param int    $floor     Visible text needed when the main also holds rendered content.
     * @return bool
     */
    public static function main_is_substantive($html, $min_bytes = 400, $marker = 'ace-shell__main', $floor = 40) {
        $html = (string) $html;

        // Locate the opening <main ...> tag that carries the marker class.
        $marked = false;
        $open = false;
        $offset = 0;
        while (($candidate = stripos($html, '<main', $offset)) !== false) {
            $end = strpos($html, '>', $candidate);
            if ($end === false) {
                break;
            }
            if ($marker === '' || stripos(substr($html, $candidate, $end - $candidate), $marker) !== false) {
                $open = $end + 1;
                $marked = $marker !== '';
                break;
            }
            $offset = $end + 1;
        }
        // Not every site renders a marked-up shell: a block theme's front end is a
        // <div class="wp-site-blocks"> with no <main> at all, and the first release of
        // this guard silently stopped such a site storing any page whatsoever. Fall back
        // to the first <main> without the marker, then to <body>; only a document with
        // neither is the unrecognisable shape a fatal or half-booted render takes.
        $element = 'main';
        if ($open === false && $marker !== '' && ($candidate = stripos($html, '<main')) !== false && ($end = strpos($html, '>', $candidate)) !== false) {
            $open = $end + 1;
        }
        if ($open === false && ($candidate = stripos($html, '<body')) !== false && ($end = strpos($html, '>', $candidate)) !== false) {
            $open = $end + 1;
            $element = 'body';
        }
        if ($open === false) {
            return false;
        }

        // Walk to the matching close so a nested element cannot cut the slice short.
        $depth = 1;
        $cursor = $open;
        $close = false;
        $open_tag = '<' . $element;
        $close_tag = '</' . $element;
        while ($depth > 0) {
            $next_open = stripos($html, $open_tag, $cursor);
            $next_close = stripos($html, $close_tag, $cursor);
            if ($next_close === false) {
                break; // Unclosed element - treat as unrecognisable below.
            }
            if ($next_open !== false && $next_open < $next_close) {
                $depth++;
                $cursor = $next_open + strlen($open_tag);
                continue;
            }
            $depth--;
            $cursor = $next_close + strlen($close_tag);
            if ($depth === 0) {
                $close = $next_close;
            }
        }
        if ($close === false) {
            return false;
        }

        $inner = substr($html, $open, $close - $open);
        // Scripts, styles, SVG paths and comments are not reading matter - a shell that
        // shipped only its loading spinner and a JSON blob must still count as empty.
        $inner = preg_replace('#<(script|style|svg|template|noscript)\b[^>]*>.*?</\1>#is', ' ', $inner);
        $inner = preg_replace('#<!--.*?-->#s', ' ', (string) $inner);
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $inner), ENT_QUOTES, 'UTF-8'))); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Scripts and styles were removed with their contents above; this only measures text length.

        if (strlen($text) >= $min_bytes) {
            return true;
        }
        // A site whose shell carries the marker is held to the full figure: it knows what a
        // populated main looks like there.
        if ($marked) {
            return false;
        }
        // Any other theme: a short page is still a real page when its main holds rendered
        // content. A new site's home page on the default theme is one post title and a line
        // of excerpt (about 120 bytes), and was refused every time (#55). What this guard
        // exists to stop, a main that failed to render, has no heading, paragraph, list item
        // or image in it: only wrappers, a spinner or nothing.
        return strlen($text) >= $floor
            && preg_match('#<(h[1-6]|article|p|li|figure|img|table|form)\b#i', (string) $inner) === 1;
    }

    /**
     * The browser/shared cache headers for this response, as name => value.
     *
     * Split deliberately, and returned rather than sent so the tests can assert on the
     * exact strings:
     *  - s-maxage keeps the long life for Varnish and Cloudflare, which we can purge
     *    when a render turns out to be wrong;
     *  - max-age is short for the visitor's own browser, which we cannot purge. A bad
     *    render used to sit in a real person's browser for a week with no way to clear
     *    it, and Expires (the HTTP/1.0 spelling of the same thing) is pinned to the
     *    browser figure for the same reason;
     *  - Vary: Cookie because these pages are advertised public. Logged-in requests
     *    bypass Redis, but nothing downstream knew the response varies by session, so a
     *    shared cache was free to hand a guest copy to a member and back again.
     *
     * @param string   $state 'hit' or 'miss'.
     * @param int|null $now   Timestamp for Expires (tests).
     * @param int|null $code  Override for the PHP-level status code (tests).
     * @return array
     */
    private function browser_cache_header_values($state, $now = null, $code = null) {
        $now = ($now === null) ? time() : (int) $now;
        $shared_max_age = intval($this->settings['browser_cache_max_age'] ?? ($this->settings['ttl_page'] ?? 3600));
        $shared_max_age = max(60, min(604800, $shared_max_age));
        $browser_max_age = (int) apply_filters('aceredis_browser_max_age', 300, $shared_max_age, $state);
        $browser_max_age = max(0, min($shared_max_age, $browser_max_age));

        $headers = ['Vary' => 'Cookie'];

        // Never let a browser pin a non-page: a 301 cached client-side for a week keeps
        // sending visitors to a stale destination long after the site moves a URL, and a
        // 404 cached the same way outlives the fix (and no server-side purge can reach
        // either). current_response_code() is used rather than http_response_code() so
        // that WordPress's own 404 verdict counts - see the note on that method.
        if ($this->current_response_code($code) !== 200) {
            $headers['Cache-Control'] = 'no-cache, max-age=0';
            return $headers;
        }
        if ($state !== 'hit') {
            // miss -> conservative so intermediaries wait for the populated version
            $headers['Cache-Control'] = 'no-cache, max-age=0';
            return $headers;
        }
        $headers['Cache-Control'] = 'public, max-age=' . $browser_max_age . ', s-maxage=' . $shared_max_age;
        $headers['Expires'] = gmdate('D, d M Y H:i:s', $now + $browser_max_age) . ' GMT';
        return $headers;
    }

    /**
     * Emit browser cache + diagnostic meta headers.
     */
    private function emit_browser_cache_headers($state, $cache_key) {
        $send_meta = !empty($this->settings['send_cache_meta_headers']);
        $browser_cache = !empty($this->settings['enable_browser_cache_headers']);
        $now = time();
        // Browser cache headers only on HITs (MISS sends no-cache to avoid double-store) unless explicitly allowed
        if ($browser_cache) {
            foreach ($this->browser_cache_header_values($state, $now) as $name => $value) {
                // Vary is appended rather than replaced: other layers already declare
                // Accept-Encoding and Accept, and clobbering their field list would make
                // a shared cache serve the wrong encoding.
                header($name . ': ' . $value, ($name !== 'Vary'));
            }
        }
        if ($send_meta) {
            // Compute age prefer exact stored_at side key; fallback to TTL math
            $age = 0; $ttl_remaining = null; $orig_ttl = intval($this->settings['ttl_page'] ?? 3600); $stored_at = null;
            try {
                if ($this->cache_manager && method_exists($this->cache_manager, 'get_redis_connection')) {
                    $conn = $this->cache_manager->get_redis_connection();
                    if ($conn && method_exists($conn, 'get_connection')) {
                        $r = $conn->get_connection();
                        if ($r) {
                            $prefixed = 'page_cache:' . $cache_key;
                            $ttl_remaining = $r->ttl($prefixed);
                            if (is_int($ttl_remaining) && $ttl_remaining > 0) {
                                $age_calc = $orig_ttl - $ttl_remaining; if ($age_calc >= 0) { $age = $age_calc; }
                            }
                            // Side meta key precise timestamp
                            $meta_key = 'page_cache_meta:' . $cache_key; // raw redis key because set() adds no prefix for custom keys
                            try {
                                $meta_raw = $r->get($meta_key);
                                if ($meta_raw !== false) {
                                    $meta_dec = @maybe_unserialize($meta_raw);
                                    if (is_array($meta_dec) && isset($meta_dec['stored_at'])) {
                                        $stored_at = (int)$meta_dec['stored_at'];
                                    } else {
                                        // JSON attempt
                                        $try_json = json_decode($meta_raw, true);
                                        if (is_array($try_json) && isset($try_json['stored_at'])) { $stored_at = (int)$try_json['stored_at']; }
                                    }
                                }
                            } catch (\Throwable $t2) {}
                        }
                    }
                }
            } catch (\Throwable $t) {}
            if ($stored_at) { $age = max(0, time() - $stored_at); }
            header('X-AceRedisCache-Age: ' . $age);
            // Standard Age header (RFC 9111) for broader CDN/tooling compatibility (only meaningful on HIT)
            if ($state === 'hit') {
                header('Age: ' . $age);
            }
            if (is_int($ttl_remaining) && $ttl_remaining >= 0) { header('X-AceRedisCache-TTL-Remaining: ' . $ttl_remaining); }
            header('X-AceRedisCache-Orig-TTL: ' . $orig_ttl);
            $comp = (!empty($this->settings['enable_compression'])) ? ($this->settings['compression_method'] ?? 'brotli') : 'off';
            header('X-AceRedisCache-Compression: ' . $comp);
            if ($this->dynamic_placeholders_enabled) {
                header('X-AceRedisCache-Dynamic: on');
                header('X-AceRedisCache-Dynamic-Count: ' . $this->dynamic_placeholder_stats['count']);
                header('X-AceRedisCache-Dynamic-Miss: ' . $this->dynamic_placeholder_stats['render_miss']);
                if ($this->dynamic_placeholder_stats['skipped_over_limit']) {
                    header('X-AceRedisCache-Dynamic-Capped: 1');
                }
                if ($this->dynamic_microcache_enabled && $this->dynamic_microcache_hits > 0) {
                    header('X-AceRedisCache-Dynamic-MicroHits: ' . $this->dynamic_microcache_hits);
                }
            }
        }
    }

    /**
     * Initialize runtime state for second-iteration dynamic placeholders.
     */
    private function init_dynamic_placeholder_runtime() {
        // Setting + filter gate
        $enabled_setting = !empty($this->settings['dynamic_excluded_blocks']);
        $enabled = apply_filters('aceredis_enable_partial_dynamic', $enabled_setting, $this->settings);
        if (!$enabled) { return; }
        // Guest frontend, or a signed-in request the signed-in page cache covers
        if (is_admin() || (is_user_logged_in() && $this->logged_in_page_cache_group() === null) || wp_doing_ajax() || $this->is_rest_request()) { return; }
        // Use excluded_blocks as dynamic patterns
        $raw = $this->settings['excluded_blocks'] ?? '';
        $patterns = [];
        if (!empty($raw)) {
            $lines = preg_split('/\n+/', $raw);
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '' || StringHelper::starts_with($line, '#')) continue;
                $patterns[] = $line;
            }
        }
        // The filter runs even when the setting names no block, so a site can keep a block live
        // from code alone.
        $patterns = (array) apply_filters('aceredis_dynamic_block_patterns', array_unique($patterns), $this->settings);
        if (empty($patterns)) return;
        $this->dynamic_placeholder_patterns = $patterns;
        $this->dynamic_placeholder_regexes = $this->compile_dynamic_placeholder_regexes($patterns);
        $this->dynamic_placeholder_limit = (int) apply_filters('aceredis_dynamic_placeholder_limit', $this->dynamic_placeholder_limit, $this->settings);
        $this->dynamic_placeholders_enabled = true; // always render mode
    }

    private function compile_dynamic_placeholder_regexes($patterns) {
        $regexes = [];
        foreach ((array) $patterns as $pattern) {
            $pattern = trim((string) $pattern);
            if ($pattern === '') {
                continue;
            }
            $quoted = preg_quote($pattern, '/');
            $quoted = str_replace('\\*', '.*', $quoted);
            $quoted = str_replace('\\?', '.', $quoted);
            $regexes[] = '/^' . $quoted . '$/';
        }
        return $regexes;
    }

    private function is_dynamic_placeholder_block_name($name) {
        if ($name === '' || empty($this->dynamic_placeholder_regexes)) {
            return false;
        }
        foreach ($this->dynamic_placeholder_regexes as $regex) {
            if (preg_match($regex, $name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Wrap allowlisted block output with deterministic markers and micro-cache its HTML.
     */
    public function filter_render_block_allowlist_dynamic($block_content, $block) {
        if (!$this->dynamic_placeholders_enabled) { return $block_content; }
        if ($this->dynamic_placeholder_stats['skipped_over_limit']) { return $block_content; }
        $name = $block['blockName'] ?? '';
        if (!$name) { return $block_content; }
        if (!$this->is_dynamic_placeholder_block_name($name)) { return $block_content; }
        if (empty($block_content)) { return $block_content; }
        $post_id = (int) (get_the_ID() ?: 0);
        // Include a light fingerprint of innerBlocks (names only) so structural changes bust hash
        $inner_fingerprint = '';
        if (!empty($block['innerBlocks'])) {
            $names = [];
            foreach ($block['innerBlocks'] as $ib) {
                if (!empty($ib['blockName'])) { $names[] = $ib['blockName']; }
            }
            if ($names) { $inner_fingerprint = '|' . md5(implode(',', $names)); }
        }
        $hash_basis = $name . '|' . wp_json_encode($block['attrs'] ?? []) . '|' . $post_id . $inner_fingerprint;
        $hash = md5($hash_basis);
        $redis_key = 'dyn_block:' . $hash;
        // Always (re)store descriptor so inner block changes propagate (descriptor-only or full structure for containers)
        $payload = [
            'html' => $block_content, // store original HTML as fallback if re-render fails or lacks context
            'name' => $name,
            'attrs' => $block['attrs'] ?? [],
            'post_id' => $post_id,
            'stored_at' => time(),
            'always_render' => 1,
        ];
        // If this block has innerBlocks, store full structure so we can re-render nested content
        if (!empty($block['innerBlocks'])) {
            // Remove potentially large computed keys we don't need
            $full = $block;
            // Strip raw innerHTML if present to encourage fresh render callbacks for inner blocks
            unset($full['innerHTML']);
            $payload['full'] = $full;
        }
        $ttl = isset($this->settings['ttl_object']) ? (int)$this->settings['ttl_object'] : 3600;
        // The descriptor must outlive the page containing its placeholder, including
        // the stale-while-revalidate window, or a cache HIT renders an empty block.
        $ttl = max(300, $ttl, $this->page_cache_physical_ttl() + MINUTE_IN_SECONDS);
        $this->cache_manager->set($redis_key, $payload, $ttl);
        $this->dynamic_placeholder_hashes[$hash] = true;
        $this->dynamic_placeholder_stats['count']++;
        if ($this->dynamic_placeholder_stats['count'] > $this->dynamic_placeholder_limit) {
            $this->dynamic_placeholder_stats['skipped_over_limit'] = true;
            return $block_content; // stop wrapping further blocks
        }
        return "<!--ACE_DYNAMIC_START:$hash-->$block_content<!--ACE_DYNAMIC_END:$hash-->";
    }

    /**
     * Replace deterministic placeholders with cached block HTML (or attempt re-render) on cache HIT.
     */
    private function expand_allowlisted_dynamic_placeholders($content) {
        if (strpos($content, 'ACE_DYNAMIC blk:') === false) { return $content; }
        return preg_replace_callback('/<!--ACE_DYNAMIC blk:([a-f0-9]{32}):v1-->/', function($m) {
            $hash = $m[1];
            $redis_key = 'dyn_block:' . $hash;
            $payload = $this->cache_manager->get($redis_key);
            // Always dynamic mode (descriptor only)
            if (is_array($payload) && isset($payload['name'])) {
                // Microcache fetch (raw HTML) if enabled
                if ($this->dynamic_microcache_enabled) {
                    $mc_key = 'dyn_block_mc:' . $hash;
                    $mc_html = $this->cache_manager->get($mc_key);
                    if (is_string($mc_html) && $mc_html !== '') {
                        $this->dynamic_microcache_hits++;
                        return $mc_html;
                    }
                }
                try {
                    global $post;
                    $original_post = $post;
                    if (!empty($payload['post_id'])) {
                        $post_obj = get_post($payload['post_id']);
                        if ($post_obj) { $post = $post_obj; setup_postdata($post); }
                    }
                    if (!empty($payload['full']) && is_array($payload['full'])) {
                        $struct = $payload['full'];
                    } else {
                        $struct = [
                            'blockName' => $payload['name'],
                            'attrs' => $payload['attrs'] ?? [],
                            'innerBlocks' => [],
                            'innerHTML' => $payload['html'] ?? '',
                            'innerContent' => [$payload['html'] ?? ''],
                        ];
                    }
                    $rendered = function_exists('render_block') ? render_block($struct) : '';
                    if (trim($rendered) === '') {
                        // Fallback to original captured HTML if fresh render is empty (context-dependent inner block)
                        $rendered = $payload['html'] ?? '';
                        if (defined('WP_DEBUG') && WP_DEBUG) {
                            $rendered .= "<!-- AceRedisCache dynamic fallback used -->";
                        }
                    }
                    if ($original_post) { $post = $original_post; setup_postdata($post); }
                    // Store in microcache
                    if ($this->dynamic_microcache_enabled && !empty($rendered)) {
                        try {
                            $this->cache_manager->set('dyn_block_mc:' . $hash, $rendered, $this->dynamic_microcache_ttl);
                            // An older copy for advanced-cache.php: once the microcache copy has expired it
                            // serves this one and has the block rendered again in the background, so a
                            // visitor to a quiet page does not wait for WordPress to boot.
                            $stale_ttl = (int) apply_filters('aceredis_dynamic_stale_ttl', max(300, min(3600, $this->dynamic_microcache_ttl * 20)), $payload['name']);
                            if ($stale_ttl > $this->dynamic_microcache_ttl) {
                                $this->cache_manager->set('dyn_block_st:' . $hash, $rendered, $stale_ttl);
                            }
                        } catch (\Throwable $t) {}
                    }
                    return $rendered;
                } catch (\Throwable $t) {
                    if (defined('WP_DEBUG') && WP_DEBUG) {
                        Logger::problem('AceRedisCache dynamic always-render failed: ' . $t->getMessage());
                    }
                    return '';
                }
            }
            $this->dynamic_placeholder_stats['render_miss']++;
            return '';
        }, $content);
    }

    /**
     * Intercept block rendering to mark excluded/dynamic blocks as placeholders for page cache.
     * We wrap the real content so the live request sees it, but we can swap it out in the cached version.
     *
     * @param string $block_content The rendered block HTML
     * @param array  $block         Parsed block array
     * @return string Possibly wrapped content
     */
    public function filter_render_block_for_placeholders($block_content, $block) {
        // Only apply when page cache is enabled and request qualifies for caching (guest frontend)
        if (empty($this->settings['enable_page_cache']) || (is_user_logged_in() && $this->logged_in_page_cache_group() === null) || is_admin() || wp_doing_ajax() || $this->is_rest_request()) {
            return $block_content;
        }
        $block_name = $block['blockName'] ?? '';
        if (empty($block_name)) {
            return $block_content;
        }
        if (!$this->is_block_excluded_for_page_cache($block_name)) {
            return $block_content;
        }
        // Generate stable id for this block instance based on attributes + name + index
        $id = 'b' . substr(md5($block_name . wp_json_encode($block['attrs'] ?? []) . microtime(true) . wp_rand()), 0, 12);
        $this->placeholder_blocks[$id] = [
            'block' => $block,
        ];
        return "<!--ACE_BLOCK_START:$id-->" . $block_content . "<!--ACE_BLOCK_END:$id-->";
    }

    /**
     * Determine if a block should be treated as dynamic placeholder in page cache (excluded list or inherently dynamic).
     * Mirrors (not duplicates exactly) logic from BlockCaching exclusions while keeping scope local.
     *
     * @param string $block_name
     * @return bool
     */
    private function is_block_excluded_for_page_cache($block_name) {
        if (empty($block_name)) return false;
        // Always treat inherently dynamic core blocks as placeholders
        $dynamic_blocks = [
            'core/query','core/post-template','core/query-loop','core/post-content','core/post-excerpt','core/post-date',
            'core/post-title','core/post-author','core/post-featured-image','core/comments','core/comment-template',
            'core/latest-posts','core/latest-comments','core/calendar','core/archives','core/categories','core/tag-cloud',
            'core/search','core/loginout',
            'ace-popular-posts/popular-posts'
        ];
        if (in_array($block_name, $dynamic_blocks, true)) {
            return true;
        }
        // User excluded patterns from settings
        $patterns = [];
        if (!empty($this->settings['excluded_blocks'])) {
            $lines = explode("\n", $this->settings['excluded_blocks']);
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line !== '' && !StringHelper::starts_with($line, '#')) { $patterns[] = $line; }
            }
        }
        foreach ($patterns as $pattern) {
            if (fnmatch($pattern, $block_name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Expand dynamic block placeholders in cached page content back into freshly rendered blocks.
     *
     * @param string $content Cached content possibly containing placeholders
     * @return string
     */
    private function expand_dynamic_block_placeholders($content) {
        if (strpos($content, 'ACE_BLOCK_DYNAMIC:') === false) {
            return $content; // fast path
        }
        return preg_replace_callback('/<!--ACE_BLOCK_DYNAMIC:([A-Za-z0-9+\/=]+)-->/','[$this, "render_placeholder_block"]',$content);
    }

    /**
     * Callback to render a single placeholder block.
     * @param array $matches
     * @return string
     */
    private function render_placeholder_block($matches) {
        $encoded = $matches[1] ?? '';
        if ($encoded === '') return '';
        $json = base64_decode($encoded, true);
        if ($json === false) return '';
        $block = json_decode($json, true);
        if (!is_array($block)) return '';
        // Render with core function; suppress errors from malformed data
        try {
            if (function_exists('render_block')) {
                return render_block($block);
            }
        } catch (\Throwable $t) {
            // Fail quietly
        }
        return '';
    }
    
    /**
     * Generate cache key for current page
     *
     * @return string Cache key
     */
    /**
     * The request URI as the page cache keys it. Tracking parameters are dropped and what is left
     * is sorted, so the same page reached by ten campaign links is one entry rather than ten.
     * advanced-cache.php carries a copy of this so the pre-boot lookup lands on the same key.
     */
    public static function normalize_request_uri($uri) {
        $uri = (string) $uri;
        $q = strpos($uri, '?');
        if ($q === false) return $uri;
        $path = substr($uri, 0, $q);
        parse_str(substr($uri, $q + 1), $params);
        foreach (array_keys($params) as $k) {
            if (preg_match('/^(utm_|fbclid$|gclid$|gclsrc$|gbraid$|wbraid$|gad_source$|gad_campaignid$|dclid$|srsltid$|msclkid$|mc_cid$|mc_eid$|_ga$|_gl$|ref$|via$|tfn_s$|igshid$|twclid$|ttclid$|li_fat_id$|epik$|yclid$|hsa_|_hsenc$|_hsmi$|_kx$|v$)/i', (string) $k)) unset($params[$k]);
        }
        if (!$params) return $path;
        ksort($params);
        return $path . '?' . http_build_query($params);
    }

    private function generate_page_cache_key() {
        $version = $this->get_site_cache_version();
        $host = $this->normalize_cache_host($_SERVER['HTTP_HOST'] ?? ''); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: the page cache key must match the one the drop-in builds before WordPress loads.
        $request_path = self::normalize_request_uri($_SERVER['REQUEST_URI'] ?? '/'); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: the page cache key must match the one the drop-in builds before WordPress loads.
        $key_parts = [
            'page_cache',
            $request_path,
            \is_ssl() ? 'https' : 'http',
            \wp_is_mobile() ? 'mobile' : 'desktop',
            $host,
            'v' . $version,
            'p3', // Indexed page policy; old unindexed responses are never reused.
        ];

        $base_count = count($key_parts);
        $key_parts = apply_filters('aceredis_cache_page_cache_key_parts', $key_parts, [
            'request_uri' => $request_path,
            'scheme' => \is_ssl() ? 'https' : 'http',
            'device' => \wp_is_mobile() ? 'mobile' : 'desktop',
            'host' => $host,
            'version' => (int) $version,
        ]);
        $key_parts = array_map('strval', (array) $key_parts);

        // Publish the inputs advanced-cache.php needs to reconstruct this key BEFORE WordPress boots:
        // the site_version and the global key suffix (the filter-appended ace-te-*/ace-pc-hl-* parts,
        // which are version-based and identical for every URL at a given moment). advanced-cache runs
        // pre-plugins so it can't run the filter itself. (#4 early-serve groundwork.)
        $this->maybe_publish_page_key_inputs((int) $version, $host, array_slice($key_parts, $base_count));

        // A signed-in copy has its own trailing part, so a guest key never matches one.
        if ($this->is_logged_in_variant()) {
            $key_parts[] = $this->logged_in_variant();
        }

        return implode(':', $key_parts);
    }

    /**
     * Publish the page-cache key inputs (site_version + global suffix) to fixed Redis keys for
     * advanced-cache.php. Written via rawCommand so they bypass the connection's serializer and land as
     * plain strings (advanced-cache reads with no serializer, pre-WP). Once per request — the suffix is
     * global, so storing it on the request that (re)builds a key keeps it current across version bumps.
     */
    /**
     * Tell advanced-cache.php when this page was stored and until when it counts as fresh, as a
     * plain "stored_at:fresh_until" string beside it. Without this the pre-boot drop-in served any
     * stored page until its Redis key expired - past its fresh TTL and past a soft purge - so
     * stale-while-revalidate never ran for the pages it served. Now it hands those to WordPress,
     * which serves the stored copy and queues one background refresh.
     */
    private function publish_page_freshness($cache_key) {
        try {
            $redis = $this->cache_manager->get_redis_connection()->get_connection();
            if ($redis) {
                $now = time();
                $redis->rawCommand('SET', 'ace:1:fresh:' . $cache_key, $now . ':' . ($now + self::jittered_ttl($this->page_cache_fresh_ttl(), $this->page_cache_ttl_jitter())), 'EX', (string) $this->page_cache_physical_ttl());
            }
        } catch (\Throwable $t) {}
    }

    private function maybe_publish_page_key_inputs($version, $host, array $suffix_parts) {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            // Publish on the PAGE-CACHE connection — the same endpoint AND the same logical database
            // (ACEREDIS_DB) that the cached pages themselves live in, which is exactly where
            // advanced-cache.php looks. The object cache's shared connection is NOT usable here: it
            // stays on its own database (db0 on every site we run), so on any site with ACEREDIS_DB
            // set the tokens were written to db0 while the drop-in read them from the page DB and
            // every early-serve attempt died at 'MISS no-tokens'. rawCommand bypasses the
            // connection's serializer so the values land as plain strings.
            $redis = $this->cache_manager->get_redis_connection()->get_connection();
            if (!$redis) {
                return;
            }
            // Namespace the published tokens per host. Sites that share a logical database (any
            // site without its own ACEREDIS_DB sits on db0 with the rest), so an un-namespaced key
            // let the last site to (re)build a page clobber every other site's suffix — silently
            // breaking their early-serve the moment any site appended a non-empty filter suffix.
            // The host segment (same normalisation as the drop-in reader) keeps each site's inputs
            // independent. Legacy un-namespaced keys are left to expire naturally.
            $ns = 'ace:1:pagekey:' . ($host !== '' ? $host . ':' : '');
            $redis->rawCommand('SET', $ns . 'site_version', (string) $version);
            $redis->rawCommand('SET', $ns . 'suffix', implode(':', $suffix_parts));
            // Paths advanced-cache.php must never serve from cache, published because it runs before
            // WordPress and cannot ask: WooCommerce's basket, checkout and account pages under
            // whatever slugs this site gives them (it only knows the default /cart/ etc.), so a copy
            // stored before those pages were marked do-not-cache is never handed out pre-boot.
            $bypass = [];
            if (function_exists('wc_get_page_permalink')) {
                foreach (['cart', 'checkout', 'myaccount'] as $wc_page) {
                    $bypass[] = (string) wp_parse_url((string) wc_get_page_permalink($wc_page), PHP_URL_PATH);
                }
            }
            $bypass = array_values(array_unique(array_filter(array_map(function ($p) {
                $p = '/' . trim((string) $p, '/');
                return $p === '/' ? '' : $p; // never the whole site
            }, (array) apply_filters('aceredis_early_bypass_paths', $bypass, $host)))));
            if ($bypass) {
                $redis->rawCommand('SET', $ns . 'bypass_paths', implode("\n", $bypass), 'EX', (string) DAY_IN_SECONDS);
            } else {
                $redis->rawCommand('DEL', $ns . 'bypass_paths');
            }
            // The crawler rule (see crawler_bypass_rule()), so the drop-in can send a bot on a
            // bypassed route through to WordPress rather than handing it the reader's copy.
            // The browser cache headers a WordPress hit sends, so a page served before WordPress
            // boots is cached by browsers and Cloudflare the same way. Only the two lifetimes are
            // published; the drop-in builds the same header values from them.
            if (!empty($this->settings['enable_browser_cache_headers'])) {
                $headers = $this->browser_cache_header_values('hit', null, 200);
                if (preg_match('/max-age=(\d+), s-maxage=(\d+)/', (string) ($headers['Cache-Control'] ?? ''), $ages) === 1) {
                    $redis->rawCommand('SET', $ns . 'browser_cache', $ages[1] . ':' . $ages[2], 'EX', (string) DAY_IN_SECONDS);
                }
            } else {
                $redis->rawCommand('DEL', $ns . 'browser_cache');
            }
            $crawler = $this->crawler_bypass_rule();
            if ($crawler['agents'] !== '' && $crawler['paths']) {
                $redis->rawCommand('SET', $ns . 'crawler_agents', $crawler['agents'], 'EX', (string) DAY_IN_SECONDS);
                $redis->rawCommand('SET', $ns . 'crawler_paths', implode("\n", $crawler['paths']), 'EX', (string) DAY_IN_SECONDS);
            } else {
                $redis->rawCommand('DEL', $ns . 'crawler_agents');
                $redis->rawCommand('DEL', $ns . 'crawler_paths');
            }
        } catch (\Throwable $t) {
            // Non-fatal: advanced-cache just stays in dark-launch MISS until the keys exist.
        }
    }

    private function get_site_cache_version() {
        if ($this->site_cache_version !== null) {
            return (int) $this->site_cache_version;
        }
        // NOTE: the 'version' group is NOT in the object-cache drop-in's persistent-group
        // whitelist, so site_version is request-local and effectively pinned at 0. That is
        // deliberate here: every page key embeds ':v<version>', so a live-incrementing version
        // would invalidate the WHOLE page cache by orphaning (old-version keys linger until TTL) —
        // identical cache-cold effect to the host-scoped broad purge we already run on save, but
        // trading active deletion for lingering memory on a shared, memory-bound Redis. Full
        // invalidation is handled by clear_all_cache()/maybe_invalidate_related_archive_page_cache,
        // NOT by this counter. Do not make 'version' persistent without also making only aggregate
        // (listing/archive) keys version-scoped — otherwise it becomes a memory leak.
        $version = 0;
        try { $version = (int) wp_cache_get('site_version', 'version'); } catch (\Throwable $t) { $version = 0; }
        $this->site_cache_version = $version;
        return $version;
    }

    /**
     * Normalize host for cache key composition.
     */
    private function normalize_cache_host($host) {
        $host = strtolower(trim((string) $host));
        if ($host === '') {
            return '';
        }

        $host = preg_replace('/:\\d+$/', '', $host);
        return $host ?: '';
    }

    /**
     * Build a page cache core key (without redis prefix) for an arbitrary relative path.
     * Mirrors generate_page_cache_key logic but parameterized.
     * @param string $path Relative URI path beginning with '/'
     * @param string $scheme 'http'|'https'
     * @param string $device 'desktop'|'mobile'
     * @return string
     */
    private function build_page_cache_core_key($path, $scheme, $device, $version = null, $host = null, $variant = '') {
        if ($version === null) { $version = $this->get_site_cache_version(); }
        if ($host === null) { $host = wp_parse_url(home_url(), PHP_URL_HOST) ?: ''; }
        $host = $this->normalize_cache_host($host);

        $key_parts = [
            'page_cache',
            $path ?: '/',
            $scheme,
            $device,
            $host,
            'v' . (int) $version,
            'p3',
        ];

        $key_parts = apply_filters('aceredis_cache_page_cache_key_parts', $key_parts, [
            'request_uri' => $path ?: '/',
            'scheme' => $scheme,
            'device' => $device,
            'host' => $host,
            'version' => (int) $version,
        ]);
        if ($variant !== '') {
            $key_parts = array_merge((array) $key_parts, [$variant]);
        }

        return implode(':', array_map('strval', (array) $key_parts));
    }

    /**
     * Invalidate page cache entries for a specific post ID (its permalink variants).
     * Deletes both original and minified variants. Optionally primes fresh cache.
     * @param int $post_id
     * @param bool $schedule_prime Whether to schedule a prime request after invalidation
     */
    /**
     * Purge the page cache for one URL (every scheme/device/version variant).
     * Public entry point behind the `aceredis_cache_purge_url` action so other
     * plugins (Ace Taxonomy Tools retired archives, Ace Ads Manager) can purge a
     * URL without knowing how keys are built.
     */
    private function local_purge_path($url) {
        if (!is_string($url) || $url === '') return null;
        $parts = wp_parse_url($url);
        $home = wp_parse_url(home_url());
        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) return null;
        if (isset($parts['host']) && (strtolower($parts['host']) !== strtolower($home['host'] ?? '') || ($parts['port'] ?? null) !== ($home['port'] ?? null))) return null;
        if (isset($parts['scheme']) && !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) return null;
        $path = $parts['path'] ?? '/';
        if ($path === '') $path = '/';
        if ($path[0] !== '/') $path = '/' . $path;
        $base = rtrim($home['path'] ?? '', '/');
        if ($base !== '' && $path !== $base && strpos($path, $base . '/') !== 0) return null;
        $query = $parts['query'] ?? '';
        return self::normalize_request_uri($path . ($query !== '' ? '?' . $query : ''));
    }

    public function purge_url($url) {
        $uri = $this->local_purge_path($url);
        if ($uri === null) return 0;
        list($path, $query) = array_pad(explode('?', $uri, 2), 2, '');
        $suffix = $query !== '' ? '?' . $query : '';
        $paths = [$uri];
        if ($path !== '/') {
            $alternate = substr($path, -1) === '/' ? rtrim($path, '/') : $path . '/';
            $paths[] = $alternate . $suffix;
        }
        return $this->invalidate_paths(array_unique($paths));
    }

    /**
     * Delete the page-cache keys for a set of request paths. Returns keys deleted.
     */
    private function invalidate_paths(array $paths) {
        $redis = null;
        if ($this->cache_manager && method_exists($this->cache_manager, 'get_raw_client')) {
            $redis = $this->cache_manager->get_raw_client();
        }
        if (!$redis && $this->cache_manager) {
            $this->cache_manager->note_missed_write();
        }
        $paths = PagePathIndex::expand($redis, home_url(), $paths);
        $deleted = $this->delete_page_keys(array_merge($this->page_invalidation_keys($paths), $this->logged_in_invalidation_keys($paths)), $redis, 'path invalidation');
        $deleted += $this->invalidate_early_serve_paths($paths, $redis);
        do_action('aceredis_paths_invalidated', $paths, $deleted);
        return $deleted;
    }

    /**
     * Every page-cache key stored for these paths: each scheme and device, the current and
     * previous site_version, the raw and minified copies, and the legacy unversioned keys.
     * The legacy keys are the same for both versions, so they are listed once.
     */
    private function page_invalidation_keys(array $paths) {
        $versions = [];
        try { $cv = (int) wp_cache_get('site_version', 'version'); if ($cv >= 0) { $versions[] = $cv; if ($cv > 0) { $versions[] = $cv-1; } } } catch (\Throwable $t) { $versions[] = 0; }
        $cores = [];
        foreach ($paths as $p) {
            foreach (['http', 'https'] as $scheme) {
                foreach (['desktop', 'mobile'] as $device) {
                    foreach ($versions as $ver) {
                        $cores[] = [$this->build_page_cache_core_key($p, $scheme, $device, $ver), $ver];
                    }
                }
            }
        }
        return self::page_keys_for_cores($cores);
    }

    /**
     * Every signed-in copy stored for these paths (each group, with and without the toolbar), or
     * none when the signed-in page cache is off. A copy left behind after it is switched off is
     * never served, since no request builds its key.
     */
    private function logged_in_invalidation_keys(array $paths) {
        if (empty($this->settings['page_cache_logged_in'])) {
            return [];
        }
        $versions = [];
        try { $cv = (int) wp_cache_get('site_version', 'version'); $versions[] = $cv; if ($cv > 0) { $versions[] = $cv - 1; } } catch (\Throwable $t) { $versions[] = 0; }
        $cores = [];
        foreach ($paths as $p) {
            foreach (['http', 'https'] as $scheme) {
                foreach (['desktop', 'mobile'] as $device) {
                    foreach ($versions as $ver) {
                        foreach (LoggedInPageCache::all_variants() as $variant) {
                            $core = $this->build_page_cache_core_key($p, $scheme, $device, $ver, null, $variant);
                            $cores[] = [$core, $ver];
                        }
                    }
                }
            }
        }
        $keys = self::page_keys_for_cores($cores);
        foreach ($cores as $pair) {
            $keys[] = $this->page_cache_meta_prefix . $pair[0];
        }
        return $keys;
    }

    /**
     * Keys to delete for a list of [core key, version] pairs, de-duplicated in a stable order.
     */
    public static function page_keys_for_cores(array $cores) {
        $keys = [];
        foreach ($cores as $pair) {
            list($core, $ver) = $pair;
            $legacy_core = str_replace(':v' . (int) $ver, '', $core);
            foreach (['page_cache:' . $core, 'page_cache_min:' . $core, $legacy_core, 'page_cache:' . $legacy_core, 'page_cache_min:' . $legacy_core, $core, 'ace:1:fresh:' . $core, 'ace:1:fresh:' . $legacy_core] as $k) {
                $keys[$k] = true;
            }
        }
        return array_keys($keys);
    }

    /**
     * Delete page keys in one pipelined round trip (see RedisBatch), or one by one through the
     * cache manager when no raw client is available. Returns keys deleted.
     */
    private function delete_page_keys(array $keys, $redis, $context) {
        try {
            if ($redis && (method_exists($redis, 'del') || method_exists($redis, 'unlink'))) {
                return RedisBatch::delete_keys($redis, $keys);
            }
            if ($this->cache_manager) {
                foreach ($keys as $k) { $this->cache_manager->delete($k); }
            }
        } catch (\Throwable $t) {
            if (defined('WP_DEBUG') && WP_DEBUG) { Logger::problem('AceRedisCache ' . $context . ' error: ' . $t->getMessage()); }
        }
        return 0;
    }

    /**
     * advanced-cache.php serves pages before WordPress boots, under keys built from the
     * site_version and suffix the plugin publishes (ace:1:pagekey:<host>:*). The filter-built keys
     * above can miss those (a request-local site_version, or key parts that differ outside a page
     * request), which left purge_url() deleting nothing the drop-in reads: the next visitor still
     * got an early HIT. Delete the published-input keys too, and their freshness markers.
     */
    private function invalidate_early_serve_paths(array $paths, $redis) {
        if (!$redis || !method_exists($redis, 'rawCommand')) {
            return 0;
        }
        $host = $this->normalize_cache_host(wp_parse_url(home_url(), PHP_URL_HOST) ?: '');
        try {
            $ns = 'ace:1:pagekey:' . ($host !== '' ? $host . ':' : '');
            $version = $redis->rawCommand('GET', $ns . 'site_version');
            $suffix = $redis->rawCommand('GET', $ns . 'suffix');
        } catch (\Throwable $t) {
            return 0;
        }
        if ($version === false || $version === null || $suffix === false || $suffix === null) {
            return 0; // Nothing published: the drop-in cannot serve early for this host.
        }
        $keys = self::early_serve_keys($paths, $host, (int) $version, (string) $suffix);
        // One key per DEL: a multi-key DEL fails with CROSSSLOT on a cluster (e.g. ElastiCache
        // Serverless Valkey), which would silently purge nothing.
        $deleted = 0;
        foreach ($keys as $key) {
            try {
                $deleted += (int) $redis->rawCommand('DEL', $key);
            } catch (\Throwable $t) {
            }
        }
        return $deleted;
    }

    /**
     * Every key advanced-cache.php may read for these paths (each scheme and device, the three
     * candidate prefixes and the freshness marker), built exactly as the drop-in builds them.
     */
    public static function early_serve_keys(array $paths, $host, $version, $suffix) {
        $keys = [];
        foreach ($paths as $path) {
            $uri = self::normalize_request_uri((string) $path);
            foreach (['http', 'https'] as $scheme) {
                foreach (['desktop', 'mobile'] as $device) {
                    $core = 'page_cache:' . $uri . ':' . $scheme . ':' . $device . ':' . $host . ':v' . (int) $version . ':p3';
                    if ((string) $suffix !== '') {
                        $core .= ':' . $suffix;
                    }
                    array_push($keys, 'page_cache_min:' . $core, 'page_cache:' . $core, $core, 'ace:1:fresh:' . $core);
                }
            }
        }
        return array_values(array_unique($keys));
    }

    private function invalidate_post_page_cache($post_id, $schedule_prime = true) {
        $post_id = (int)$post_id;
        if (!$post_id) return;
        static $processed = [];
        if (isset($processed[$post_id])) {
            return; // already handled this post in current request (prevents double from status + save_post)
        }
        // Cache tags for this post, for anything that purges an edge cache by tag.
        EdgeHeaders::on_post_invalidated($post_id, (array) $this->settings);
        $this->purge_recorded_post_paths($post_id);
        $permalink = get_permalink($post_id);
        if (!$permalink) return;
        $path = self::normalize_request_uri((wp_parse_url($permalink, PHP_URL_PATH) ?: '/') . (($query = wp_parse_url($permalink, PHP_URL_QUERY)) ? '?' . $query : ''));
        if ($path === '') { $path = '/'; }
        if ($path[0] !== '/') { $path = '/' . $path; }
        $paths = [$path];
        // Query permalinks are exact targets; adding a slash after their query changes identity.
        if ($path !== '/' && strpos($path, '?') === false) {
            if (substr($path, -1) === '/') {
                $paths[] = rtrim($path, '/');
            } else {
                $paths[] = $path . '/';
            }
        }
        // Allow 3rd parties to add related URIs (archives, feeds, etc.)
        $paths = apply_filters('aceredis_post_invalidation_paths', array_unique($paths), $post_id, $permalink, $this->settings);
        $redis = null;
        if ($this->cache_manager && method_exists($this->cache_manager, 'get_raw_client')) {
            $redis = $this->cache_manager->get_raw_client();
        }
        $deleted = $this->invalidate_paths($paths);
        if (defined('WP_DEBUG') && WP_DEBUG) {
            Logger::trace("AceRedisCache invalidated page cache for post $post_id (deleted_keys=$deleted paths=" . count($paths) . ")");
        }
        if ($schedule_prime) {
            $prime_enabled = apply_filters('aceredis_enable_cache_priming', true, $post_id, $this->settings);
            if ($prime_enabled) {
                if (!wp_next_scheduled('aceredis_prime_post_cache', [$post_id])) {
                    wp_schedule_single_event(time() + 5, 'aceredis_prime_post_cache', [$post_id]);
                }
            }
        }
        $processed[$post_id] = true;
    }

    /**
     * Cron handler to prime a single post page cache after invalidation.
     * @param int $post_id
     */
    public function prime_post_cache($post_id) {
        $post_id = (int)$post_id;
        if (!$post_id) return;
        $permalink = get_permalink($post_id);
        if (!$permalink) return;
        $args = [
            'timeout' => 8,
            'redirection' => 2,
            'user-agent' => 'AceRedisCache-Primer/1.0',
            'headers' => [ 'X-AceRedis-Prime' => '1' ],
            'cookies' => [],
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter for requests a site makes to itself.
            'sslverify' => apply_filters('https_local_ssl_verify', false),
        ];
        try {
            $resp = wp_remote_get($permalink, $args);
            if (is_wp_error($resp) && defined('WP_DEBUG') && WP_DEBUG) {
                Logger::problem('AceRedisCache prime fetch failed: ' . $resp->get_error_message());
            }
        } catch (\Throwable $t) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Logger::problem('AceRedisCache prime exception: ' . $t->getMessage());
            }
        }
    }

    /* ============================= OPcache Helpers ============================= */
    /** Optionally reset OPcache (if enabled in settings) after settings change or manual call */
    public function maybe_opcache_reset() {
        if (!$this->opcache_runtime_enabled) return false;
        return OpcacheHelper::invalidate_private_scripts();
    }

    /** Optionally precompile a small list of hot files (index, theme functions) */
    public function maybe_opcache_prime() {
        if (!$this->opcache_runtime_enabled) return;
        if (!function_exists('opcache_compile_file')) return;
        $candidates = apply_filters('aceredis_opcache_prime_files', [
            ABSPATH . 'index.php',
            get_stylesheet_directory() . '/functions.php',
            get_template_directory() . '/functions.php',
        ]);
        foreach ($candidates as $file) {
            if (is_string($file) && file_exists($file)) {
                try { @opcache_compile_file($file); } catch (\Throwable $t) {}
            }
        }
    }

    /**
     * Hook: save_post (and similar) – decide whether to invalidate page cache.
     * ALWAYS defer transient flushes to background/shutdown to prevent editorial blocking.
     */
    public function maybe_invalidate_post_page_cache($post_id, $post, $update) {
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) return;
        if (!$post) return;
        if (!is_post_type_viewable($post->post_type)) return;
        // Bump site_version for every legitimate save to segregate cached listings immediately
        try { $cv = wp_cache_get('site_version', 'version'); if ($cv) { wp_cache_incr('site_version', 1, 'version'); } else { wp_cache_set('site_version', 1, 'version'); } } catch (\Throwable $t) {}
        if ($this->should_defer_post_invalidation()) {
            $this->enqueue_deferred_post($post_id, ['page'=>true,'archives'=>true,'transients'=>true,'blocks_full'=>true]);
            return;
        }
        $this->invalidate_post_page_cache($post_id, true);
        $this->enqueue_deferred_post($post_id, ['transients'=>true]);
        $this->maybe_invalidate_related_archive_page_cache($post_id, $post);
    }

    /**
     * Hook: deleted_post
     */
    public function maybe_invalidate_post_page_cache_deleted($post_id) {
        if (wp_is_post_revision($post_id)) return;
        $post = get_post($post_id);
        if ($post && is_post_type_viewable($post->post_type)) {
            if ($this->should_defer_post_invalidation()) {
                $this->enqueue_deferred_post($post_id, ['page'=>true,'archives'=>true,'transients'=>true,'blocks_full'=>true]);
                return;
            }
            $this->invalidate_post_page_cache($post_id, false); // no priming for deleted
            $this->enqueue_deferred_post($post_id, ['transients'=>true]);
            $this->maybe_invalidate_related_archive_page_cache($post_id, $post, false);
        }
    }

    /**
     * Hook: transition_post_status – catch status changes to/from publish.
     */
    public function maybe_invalidate_post_page_cache_status($new_status, $old_status, $post) {
        if (!$post || wp_is_post_revision($post->ID)) return;
        if (!is_post_type_viewable($post->post_type)) return;
        if ($new_status === 'publish' || $old_status === 'publish') {
            // Let save_post handle the publish case to avoid double runs.
            if ($new_status !== 'publish') { // leaving publish -> something else
                // Bump site_version so any cached aggregate/listing pages receive a new key namespace
                try { $current_v = wp_cache_get('site_version', 'version'); if ($current_v) { wp_cache_incr('site_version', 1, 'version'); } else { wp_cache_set('site_version', 1, 'version'); } } catch (\Throwable $t) {}
                if ($this->should_defer_post_invalidation()) {
                    $this->enqueue_deferred_post($post->ID, ['page'=>true,'archives'=>true,'transients'=>true,'blocks_full'=>true]);
                    return;
                }
                $this->invalidate_post_page_cache($post->ID, true);
                $this->enqueue_deferred_post($post->ID, ['transients'=>true]);
                $this->maybe_invalidate_related_archive_page_cache($post->ID, $post);
            }
        }
    }

    /**
     * Invalidate page cache entries for archives / home / listings that could include this post.
     * Builds a set of paths (URIs) and deletes their cached variants. Optionally primes only the single post; archives not primed by default.
     */
    private function maybe_invalidate_related_archive_page_cache($post_id, $post, $include_archives = true) {
        if (empty($this->settings['enable_page_cache']) || !$this->cache_manager) return;
        $post_id = (int)$post_id; if (!$post_id) return;
        if (!$post || !is_post_type_viewable($post->post_type)) return;
        // Allow broad purge override
        $broad = apply_filters('aceredis_broad_page_cache_purge_on_post_update', false, $post_id, $post, $this->settings);
        // Opt-in: instead of wiping everything on every save (which turns an import into a
        // site-wide cold start), mark all pages stale and let the background refresher re-render
        // them while visitors keep the stored copies. The saved post's own page is purged by the
        // caller; block caches still go. Sites whose object-cache data relies on the flush must
        // not opt in. Needs a grace window (see soft_purge_page_cache()); otherwise falls through.
        if ($broad && apply_filters('aceredis_soft_broad_purge', false, $post_id, $post, $this->settings)) {
            static $soft_done = false;
            if ($soft_done || $this->soft_purge_page_cache()) {
                if (!$soft_done && method_exists($this->cache_manager, 'clear_block_cache')) {
                    $this->cache_manager->clear_block_cache();
                }
                $soft_done = true; // once per request, however many posts the batch holds
                return;
            }
        }
        if ($broad) {
            // Broad = wipe THIS SITE's page and block caches only. (This used to flushDB / scan
            // bare page_cache:*/ace:* prefixes, which nuked every site sharing the Redis DB, and
            // later flushed the whole object cache on every save, which an importer turned into
            // dozens of flushes a minute. Object keys for the post are invalidated by WordPress.)
            if ($this->cache_manager && method_exists($this->cache_manager, 'clear_all_cache')) {
                $this->cache_manager->clear_all_cache(); // host-scoped page patterns
            }
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Logger::trace('AceRedisCache: broad (site-scoped) cache purge after post update ID=' . $post_id);
            }
            return;
        }
        $paths = [];
        // Home/front
        $home_url = home_url('/');
        $home_path = wp_parse_url($home_url, PHP_URL_PATH) ?: '/';
        $paths[] = $home_path;
        // If front page is static and different from posts page
        $page_for_posts = (int) get_option('page_for_posts');
        if ($page_for_posts) {
            $blog_link = get_permalink($page_for_posts);
            if ($blog_link) {
                $blog_path = wp_parse_url($blog_link, PHP_URL_PATH) ?: '/';
                $paths[] = $blog_path;
            }
        }
        // Post type archive (if any)
        if (post_type_exists($post->post_type)) {
            $ptype_obj = get_post_type_object($post->post_type);
            if ($ptype_obj && !empty($ptype_obj->has_archive)) {
                $archive_link = get_post_type_archive_link($post->post_type);
                if ($archive_link) {
                    $archive_path = wp_parse_url($archive_link, PHP_URL_PATH) ?: '/';
                    $paths[] = $archive_path;
                }
            }
        }
        // Taxonomy term archives (categories, tags, custom)
        $taxes = get_object_taxonomies($post->post_type, 'objects');
        if (!empty($taxes)) {
            foreach ($taxes as $tax) {
                if (!$tax->public || !$tax->show_ui) continue;
                $terms = wp_get_post_terms($post_id, $tax->name, [ 'fields' => 'all' ]);
                if (is_wp_error($terms) || empty($terms)) continue;
                foreach ($terms as $term) {
                    $tlink = get_term_link($term);
                    if (!is_wp_error($tlink) && $tlink) {
                        $tpath = wp_parse_url($tlink, PHP_URL_PATH) ?: '/';
                        $paths[] = $tpath;
                    }
                }
            }
        }
        // Author archive
        $author_link = get_author_posts_url($post->post_author);
        if ($author_link) {
            $apath = wp_parse_url($author_link, PHP_URL_PATH) ?: '/';
            $paths[] = $apath;
        }
        // Date archives (year/month) - only if published
        if ($post->post_date_gmt && $post->post_status === 'publish') {
            $ts = strtotime($post->post_date_gmt . ' GMT');
            if ($ts) {
                $y = gmdate('Y', $ts);
                $m = gmdate('m', $ts);
                $paths[] = '/' . $y . '/';
                $paths[] = '/' . $y . '/' . $m . '/';
            }
        }
        $paths = array_unique(array_filter($paths));
        // Normalize variants (with/without trailing slash)
        $norm = [];
        foreach ($paths as $p) {
            if ($p === '') $p = '/';
            if ($p[0] !== '/') $p = '/' . $p;
            $norm[] = $p;
            if ($p !== '/') {
                if (substr($p, -1) === '/') {
                    $norm[] = rtrim($p, '/');
                } else {
                    $norm[] = $p . '/';
                }
            }
        }
        $paths = array_unique($norm);
        // Add feed variants (/feed/) for each base path
        $feed_paths = [];
        foreach ($paths as $base) {
            if ($base === '') continue;
            $canonical = rtrim($base, '/');
            if ($canonical === '') { $canonical = '/'; }
            $feed_paths[] = ($canonical === '/' ? '/feed/' : $canonical . '/feed/');
        }
        $paths = array_unique(array_merge($paths, $feed_paths));
        // Allow external filters to adjust
        $paths = apply_filters('aceredis_post_archive_invalidation_paths', $paths, $post_id, $post, $this->settings);
        if (empty($paths)) return;
        $this->invalidate_paths($paths);
    }

    /**
     * Hook: post_updated – detect title or slug changes; if targeted transient flush finds nothing, optionally flush all transients.
     */
    public function on_post_updated($post_ID, $post_after, $post_before) {
        if (wp_is_post_revision($post_ID)) return;
        if (!$post_after || !$post_before) return; // need both snapshots
        $privacy_changed = ($post_before->post_password ?? '') !== ($post_after->post_password ?? '')
            || $post_before->post_status !== $post_after->post_status;
        if ($privacy_changed && $this->cache_manager) {
            $this->purge_recorded_post_paths($post_ID);
            foreach (array_unique(array_filter([get_permalink($post_before), get_permalink($post_after), add_query_arg('p', (int) $post_ID, home_url('/')), add_query_arg('page_id', (int) $post_ID, home_url('/'))])) as $privacy_url) {
                $this->purge_url($privacy_url);
            }
        }
        $was_published = ($post_before->post_status === 'publish');
        $is_published  = ($post_after->post_status === 'publish');
        if (!$was_published && !$is_published) return; // neither side published
        if (!is_post_type_viewable($post_after->post_type)) return;
        // A page that stopped being published, or moved, is not recached (its new render is a 404
        // or lives elsewhere); its old address is purged now. get_permalink() of the before
        // snapshot is the address it was cached under (trashing renames the slug).
        if ($was_published && (!$is_published || $post_before->post_name !== $post_after->post_name)
            && $this->recache_on_edit_enabled()) {
            $old_link = get_permalink($post_before);
            if ($old_link) {
                $this->purge_url($old_link);
            }
            if (!$is_published) {
                // The pages that listed it are recached (queue_recache_on_save() skips unpublished posts).
                $this->queue_recache_post($post_ID);
            }
        }
        // Critical change detection: a transition into publish OR a slug change while published must invalidate immediately.
        // Deferring these allows stale transients (old slug / draft permalink) to survive long enough to cause
        // redirect_canonical() to send guests to a non-public draft URL (404). Force immediate purge to prevent that.
        $critical_publish_transition = (!$was_published && $is_published);
        $slug_changed = ($post_before->post_name !== $post_after->post_name);
        $force_immediate = apply_filters('aceredis_force_immediate_invalidation_on_critical_change', ($critical_publish_transition || $slug_changed || $privacy_changed), $post_ID, $post_after, $post_before, $this->settings);
        if ($this->should_defer_post_invalidation() && !$force_immediate) {
            $this->enqueue_deferred_post($post_ID, ['page'=>true,'archives'=>true,'transients'=>true,'blocks_full'=>true]);
            $this->enqueue_sitemap_prime_for_post($post_ID, $post_after);
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Logger::trace('Ace-Redis-Cache: deferred post update invalidation queued post_id=' . $post_ID . ' was_published=' . ($was_published?'1':'0') . ' is_published=' . ($is_published?'1':'0') . ' slug_changed=' . ($slug_changed?'1':'0'));
            }
            return;
        }
        if (defined('WP_DEBUG') && WP_DEBUG) {
            Logger::trace(sprintf('Ace-Redis-Cache: on_post_updated post_id=%d was_published=%s is_published=%s slug_changed=%s immediate=%s', $post_ID, $was_published?'yes':'no', $is_published?'yes':'no', $slug_changed?'yes':'no', $force_immediate?'yes':'no'));
        }
        $deleted = $this->maybe_flush_post_transients($post_ID, $post_after->post_type);
        if ($deleted === 0 && !empty($this->settings['enable_transient_cache'])) {
            $allow_global = apply_filters('aceredis_transient_global_flush_on_post_change', true, $post_ID, $post_after, $post_before);
            if ($allow_global) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    Logger::trace('Ace-Redis-Cache: fallback global transient flush (no targeted matches) post_id=' . $post_ID);
                }
                $this->flush_all_transients('fallback_post_update_any_change');
            }
        }
        // Mark this post so the next anonymous render skips page & block cache storage (style-safe warm pass)
        $this->mark_post_requires_first_pass($post_ID);
        // Set global warm window so other pages also avoid premature capture if shared aggregated styles regenerate.
        $warm_window = (int) apply_filters('aceredis_global_asset_warm_window', 30, $post_ID, $post_after, $post_before, $this->settings);
        if ($warm_window > 0) {
            $this->set_global_asset_warm_until($warm_window);
            if (defined('WP_DEBUG') && WP_DEBUG) { Logger::trace('Ace-Redis-Cache: global asset warm window +' . $warm_window . 's'); }
        }
        $this->enqueue_sitemap_prime_for_post($post_ID, $post_after);
    }

    /**
     * Flush transients that plausibly cache data for a specific post (title, permalink, meta) to prevent stale draft URLs / titles.
     * Strategy: pattern match common transient naming schemes and custom plugin prefixes, plus allow filters for site-specific patterns.
     * Uses SCAN for safety. Only runs if transient caching feature is on.
     */
    private function maybe_flush_post_transients($post_id, $post_type) {
        if (empty($this->settings['enable_transient_cache']) || !$this->cache_manager) return 0;
        
        // Performance optimization: Skip expensive SCAN operations in admin contexts
        // This prevents admin slowdown when transient cache is enabled
        if (!empty($this->settings['enable_admin_optimization']) && $this->is_admin_context() && !$this->should_force_transient_flush()) {
            // Optionally run lightweight cleanup instead of full scan
            if (!empty($this->settings['enable_lightweight_cleanup'])) {
                return $this->lightweight_transient_cleanup($post_id, $post_type);
            }
            
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Logger::trace(sprintf('Ace-Redis-Cache: skipped transient scan for post_id=%d (admin optimization)', $post_id));
            }
            return 0;
        }
        
        $post_id = (int)$post_id; if ($post_id <= 0) return 0;
        $compiled_patterns = $this->compile_batched_transient_patterns($post_id);
        if (empty($compiled_patterns)) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Logger::trace(sprintf('Ace-Redis-Cache: no transient patterns for post_id=%d', $post_id));
            }
            return 0;
        }
        $redis = $this->cache_manager ? $this->cache_manager : null;
        if (!$redis) return 0;
        $to_delete = [];
        $use_object_cache = wp_using_ext_object_cache();
        $scan_count = 0;
        foreach ($compiled_patterns as $pattern) {
            $keys = $this->cache_manager->scan_keys($pattern);
            if (!empty($keys)) {
                $to_delete = array_merge($to_delete, $keys);
                $scan_count++;
            }
        }
        if ($use_object_cache) {
            $obj_patterns = [
                'ace:*:transient:%d:*',
                'ace:*:transient:post_%d_*',
                'ace:*:transient:post-%d-*',
                'ace:g:site-transient:post_%d_*',
            ];
            foreach ($obj_patterns as $pattern) {
                $keys = $this->cache_manager->scan_keys(sprintf($pattern, $post_id));
                if (!empty($keys)) {
                    $to_delete = array_merge($to_delete, $keys);
                    $scan_count++;
                }
            }
        }
        if (defined('WP_DEBUG') && WP_DEBUG) {
            Logger::trace(sprintf('Ace-Redis-Cache: transient-batch-scan post_id=%d scans=%d keys_found=%d', $post_id, $scan_count, count($to_delete)));
        }
        $to_delete = array_unique($to_delete);
        if (!empty($to_delete)) {
            $this->cache_manager->delete_keys_chunked($to_delete, 500);
            do_action('aceredis_post_transients_flushed', $post_id, $post_type, count($to_delete), $to_delete);
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Logger::trace(sprintf('Ace-Redis-Cache: deleted %d transient keys for post_id=%d', count($to_delete), $post_id));
            }
            return count($to_delete);
        }
        if (defined('WP_DEBUG') && WP_DEBUG) {
            Logger::trace(sprintf('Ace-Redis-Cache: no targeted transient keys matched for post_id=%d', $post_id));
        }
        return 0;
    }

    /**
     * Flush all transients (single + site) managed by plugin. Heavy operation, used only as fallback.
     */
    private function flush_all_transients($reason = 'manual') {
        if (empty($this->settings['enable_transient_cache']) || !$this->cache_manager) return 0;
        
        // Performance check: avoid expensive operations in admin contexts unless forced
        if (!empty($this->settings['enable_admin_optimization']) && $this->is_admin_context() && !$this->should_force_transient_flush() && $reason !== 'manual') {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Logger::trace('Ace-Redis-Cache: skipped full transient flush (admin optimization, reason=' . $reason . ')');
            }
            return 0;
        }
        
        $prefix_sets = [ 'transient:', 'site_transient:' ];
        // When an external object cache is active, include its group-based key namespaces.
        if (wp_using_ext_object_cache()) {
            $prefix_sets[] = 'ace:*:transient:';       // blog-scoped transient group (wildcard blog id)
            $prefix_sets[] = 'ace:g:site-transient:';  // global site transients
        }
        $all = [];
        foreach ($prefix_sets as $pfx) {
            $keys = $this->cache_manager->scan_keys($pfx . '*');
            if (!empty($keys)) $all = array_merge($all, $keys);
        }
        $all = array_unique($all);
        if (!empty($all)) {
            $this->cache_manager->delete_keys_chunked($all, 1000);
            do_action('aceredis_all_transients_flushed', $reason, count($all));
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Logger::trace('Ace-Redis-Cache: global transient flush reason=' . $reason . ' deleted=' . count($all));
            }
            return count($all);
        }
        return 0;
    }

    /* ============================= Post First-Pass Warm Markers ============================= */
    private $path_first_pass_marker_prefix = 'ace_rc:warm:path:';
    private $first_pass_marker_prefix = 'ace_rc:warm:post:';
    private $global_asset_warm_key = 'ace_rc:warm:global_assets';

    private function mark_post_requires_first_pass($post_id) {
        $post_id = (int)$post_id; if ($post_id <= 0 || !$this->cache_manager) return;
        $ttl = max(60, (int) apply_filters('aceredis_post_first_pass_marker_ttl', 600, $post_id, $this->settings));
        $this->cache_manager->set($this->get_post_first_pass_marker_key($post_id), (string) time(), $ttl);
        if (defined('WP_DEBUG') && WP_DEBUG) {
            Logger::trace('Ace-Redis-Cache: mark post first-pass skip id=' . $post_id);
        }
    }

    private function consume_post_first_pass_flag($post_id) {
        $post_id = (int)$post_id; if ($post_id <= 0 || !$this->cache_manager) return false;
        $key = $this->get_post_first_pass_marker_key($post_id);
        if (!$this->cache_manager->exists($key)) return false;
        $this->cache_manager->delete($key);
        return true;
    }

    private function has_post_first_pass_flag($post_id) {
        $post_id = (int)$post_id; if ($post_id <= 0 || !$this->cache_manager) return false;
        return $this->cache_manager->exists($this->get_post_first_pass_marker_key($post_id));
    }

    private function mark_path_requires_first_pass($path) {
        if (!$this->cache_manager) return false;
        $ttl = $this->get_path_first_pass_marker_ttl();
        return $this->cache_manager->add($this->get_path_first_pass_marker_key($path), (string) time(), $ttl);
    }

    private function get_path_first_pass_marker_ttl() {
        $default_ttl = (int) ($this->settings['ttl_page'] ?? ($this->settings['ttl'] ?? 3600));
        return max(60, (int) apply_filters('aceredis_path_first_pass_marker_ttl', $default_ttl, $this->settings));
    }

    private function get_path_first_pass_marker_key($path) {
        $normalized_path = wp_parse_url((string) $path, PHP_URL_PATH) ?: '/';
        return $this->path_first_pass_marker_prefix . md5($normalized_path);
    }

    private function get_post_first_pass_marker_key($post_id) {
        return $this->first_pass_marker_prefix . (int) $post_id;
    }

    private function get_global_asset_warm_until() {
        if (!$this->cache_manager) return 0;
        $until = $this->cache_manager->get($this->global_asset_warm_key);
        return is_numeric($until) ? (int) $until : 0;
    }

    private function set_global_asset_warm_until($ttl) {
        $ttl = (int) $ttl;
        if ($ttl <= 0 || !$this->cache_manager) return;
        $this->cache_manager->set($this->global_asset_warm_key, (string) (time() + $ttl), $ttl);
    }

    private function clear_global_asset_warm_until() {
        if (!$this->cache_manager) return;
        $this->cache_manager->delete($this->global_asset_warm_key);
    }

    /**
     * Heuristic: decide whether inline and enqueued style assets look "complete".
     * We avoid caching during warm window if critical markers absent.
     * - Look for common inline style blocks (global styles, theme JSON output) and key plugin handles.
     * - Filter allows site-specific extension.
     */
    private function is_style_asset_complete($html) {
        if (!is_string($html) || $html === '') return false;
        $markers = [
            'id="global-styles-inline-css"', // core global styles
            'wp-block-library-theme-inline-css',
            'wp-block-library-inline-css',
            'rel="stylesheet" href', // at least one stylesheet
        ];
        $found = 0; $need = 2; // require at least two markers
        foreach ($markers as $m) { if (strpos($html, $m) !== false) { $found++; if ($found >= $need) break; } }
        $result = ($found >= $need);
        return apply_filters('aceredis_style_asset_complete', $result, $found, $markers, $html);
    }

    private function compile_batched_transient_patterns($post_id) {
        $post_id = (int)$post_id;
        if ($post_id <= 0) return [];

        $default_patterns = [
            'transient:_transient_timeout_%d_*',
            'transient:%d:*',
            'transient:post_%d_*',
            'transient:post-%d-*',
            'transient:wp_rest_cache_*_%d*',
            'transient:acf_field_group_location_*_%d*',
            'transient:related_posts_%d*',
            'transient:seo_meta_%d*',
            'transient:query_%d_*',
            'transient:loop_%d_*',
            'transient:wpseo_permalink_slug_%d',
            'transient:wpseo_sitemap_*_%d*',
            'transient:wpseo_meta_%d*',
            'transient:rank_math_permalink_%d',
            'transient:rank_math_seo_%d*',
            'transient:jetpack_related_posts_%d*',
            'transient:jetpack_stats_%d*',
            'transient:jetpack_sharing_%d*',
            'transient:post_link_%d*',
            'transient:get_permalink_%d*',
            'transient:acf_post_%d*',
            'transient:acf_fields_%d*',
            'transient:elementor_post_%d*',
            'transient:wp_rocket_post_%d*',
            'transient:litespeed_post_%d*',
        ];

        $patterns = apply_filters('aceredis_post_transient_patterns', $default_patterns, $post_id, '', $this->settings);
        $compiled = [];
        foreach ($patterns as $pattern) {
            if (!is_string($pattern) || strpos($pattern, '%d') === false) continue;
            $compiled[] = sprintf($pattern, $post_id);
        }

        return array_unique($compiled);
    }

    /* ============================= Post-Save Option Priming ============================= */
    public function post_save_prime_schedule($post_id, $post, $update) {
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) return;
        if (!is_admin()) return; // only run from admin-originating saves
        // Set short no-cache window (60s) to avoid storing incomplete styles
        set_transient('aceredis_no_cache_window', 1, 60);
        // Sitemaps are intentionally deferred to cron to keep editor requests light.
        $this->enqueue_sitemap_prime_for_post($post_id, $post);
    }

    public function prime_critical_options_once() {
        static $ran = false; if ($ran) return; $ran = true;
        $this->prime_critical_options_now();
        if (defined('WP_DEBUG') && WP_DEBUG) {
            Logger::trace('AceRedisCache: primed critical options');
        }
    }

    /* ============================= Deferred Invalidation ============================= */
    private $deferred_queue_option = 'aceredis_deferred_invalidation_queue';
    private $deferred_processing = false;
    private $deferred_shutdown_hooked = false;
    private $sitemap_prime_queue_option = 'aceredis_sitemap_prime_queue';
    private $deferred_queue_ttl = 3600;
    private $sitemap_prime_queue_ttl = 21600;

    private function should_defer_post_invalidation() {
        return apply_filters('aceredis_defer_post_invalidation', true, $this->settings) && !$this->deferred_processing;
    }

    /**
     * This site's copy of a plugin-wide Redis key. The plugin's connection has no key prefix, so a
     * bare key is shared by every site in a multisite network and by every install on the same
     * Redis database. For the work queues that meant one site's cron runner took another site's
     * queued post IDs, looked them up in the wrong blog (a different post, or none) and then
     * deleted the lot, so the site that queued them never purged anything.
     */
    private function site_scoped_key($key) {
        $home = (string) home_url();
        $host = $this->normalize_cache_host((string) wp_parse_url($home, PHP_URL_HOST));
        $path = rtrim((string) wp_parse_url($home, PHP_URL_PATH), '/');
        return $key . ':' . $host . $path;
    }

    private function site_page_epoch_key() {
        return $this->site_scoped_key($this->page_epoch_key);
    }

    /**
     * Runtime queues (pages to prime, deferred invalidations) live in the cache store, except on
     * the APCu back end: WP-CLI and system cron cannot reach the web server's APCu, so there
     * they use options, which every process shares.
     */
    private function runtime_queue_in_cache() {
        return $this->cache_manager && !Backend::is_apcu((array) $this->settings);
    }

    private function get_runtime_queue($key, $fallback_option) {
        if ($this->runtime_queue_in_cache()) {
            $queue = $this->cache_manager->get($this->site_scoped_key($key));
            return is_array($queue) ? $queue : [];
        }

        $queue = get_option($fallback_option, []);
        return is_array($queue) ? $queue : [];
    }

    private function set_runtime_queue($key, $fallback_option, array $queue, $ttl) {
        if ($this->runtime_queue_in_cache()) {
            $this->cache_manager->set($this->site_scoped_key($key), $queue, max(60, (int) $ttl));
            return;
        }

        update_option($fallback_option, $queue, false);
    }

    private function delete_runtime_queue($key, $fallback_option) {
        if ($this->runtime_queue_in_cache()) {
            $this->cache_manager->delete($this->site_scoped_key($key));
            return;
        }

        delete_option($fallback_option);
    }

    private function enqueue_deferred_post($post_id, array $ops) {
        $post_id = (int)$post_id; if (!$post_id) return;
        $queue = $this->get_runtime_queue($this->deferred_queue_option, $this->deferred_queue_option);
        if (empty($queue[$post_id])) { $queue[$post_id] = $ops; }
        else { $queue[$post_id] = array_merge($queue[$post_id], $ops); }
        $this->set_runtime_queue($this->deferred_queue_option, $this->deferred_queue_option, $queue, $this->deferred_queue_ttl);
        $this->schedule_deferred_runner();
        $this->maybe_hook_shutdown_fallback();
    }

    private function schedule_deferred_runner() {
        if (!wp_next_scheduled('aceredis_run_deferred_invalidation')) {
            @wp_schedule_single_event(time() + 3, 'aceredis_run_deferred_invalidation');
        }
    }

    /**
     * If WP-Cron is disabled or unlikely to run (local dev), register a shutdown fallback to process queue immediately.
     */
    private function maybe_hook_shutdown_fallback() {
        if ($this->deferred_shutdown_hooked) return;
        $is_cli = (defined('WP_CLI') && WP_CLI);
        // Keep editor requests light. Only CLI gets an inline fallback.
        if ($is_cli) {
            add_action('shutdown', function() {
                // Only run if queue still present and not already processing (avoid recursion)
                if ($this->deferred_processing) return;
                $queue = $this->get_runtime_queue($this->deferred_queue_option, $this->deferred_queue_option);
                if (!empty($queue)) {
                    $this->deferred_processing = true;
                    $this->run_deferred_invalidation();
                }
            }, 9999);
            $this->deferred_shutdown_hooked = true;
        }
    }

    private function enqueue_sitemap_prime_for_post($post_id, $post = null) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) return;

        $urls = $this->get_sitemap_prime_urls_for_post($post_id, $post);
        if (empty($urls)) return;

        $queue = $this->get_runtime_queue($this->sitemap_prime_queue_option, $this->sitemap_prime_queue_option);

        $now = time();
        foreach ($urls as $url) {
            $queue[$url] = $now;
        }

        $this->set_runtime_queue($this->sitemap_prime_queue_option, $this->sitemap_prime_queue_option, $queue, $this->sitemap_prime_queue_ttl);
        $this->schedule_sitemap_prime_runner();
    }

    private function get_sitemap_prime_urls_for_post($post_id, $post = null) {
        $post_id = (int) $post_id;
        if ($post && (!is_object($post) || empty($post->post_type))) {
            $post = null;
        }

        $urls = [
            home_url('/wp-sitemap.xml'),
        ];

        if ($this->crawl_sitemap_routes() !== null) {
            $urls[] = home_url('/sitemap.xml');
        }

        if ($post && !empty($post->post_type)) {
            $urls[] = home_url('/wp-sitemap-posts-' . $post->post_type . '-1.xml');
        }

        $urls = apply_filters('aceredis_sitemap_prime_urls', $urls, $post_id, $post, $this->settings);

        $urls = array_values(array_unique(array_filter(array_map(function($url) {
            return is_string($url) ? trim($url) : '';
        }, (array) $urls))));

        return $urls;
    }

    /** Logical CPUs on this host, for pacing background work against the load average. */
    private function cpu_count() {
        static $n = null;
        if ($n === null) {
            $n = 0;
            $info = @file_get_contents('/proc/cpuinfo');
            if (is_string($info)) {
                $n = preg_match_all('/^processor\s*:/m', $info);
            }
            $n = max(1, (int) apply_filters('aceredis_cpu_count', $n ?: 2));
        }
        return $n;
    }

    private function get_sitemap_prime_delay() {
        return max(60, (int) apply_filters('aceredis_sitemap_prime_delay', 300, $this->settings));
    }

    private function get_sitemap_prime_batch_size() {
        return max(1, (int) apply_filters('aceredis_sitemap_prime_batch_size', 10, $this->settings));
    }

    private function schedule_sitemap_prime_runner($delay = null) {
        $delay = $delay === null ? $this->get_sitemap_prime_delay() : max(1, (int) $delay);
        $next = wp_next_scheduled('aceredis_run_sitemap_prime_batch');
        // Bring a run that is further off than this caller needs forward (an edit's recache must not
        // wait behind the five-minute sitemap delay); never push one back.
        if ($next && $next > time() + $delay + 30) {
            wp_unschedule_event($next, 'aceredis_run_sitemap_prime_batch');
            $next = false;
        }
        if (!$next) {
            @wp_schedule_single_event(time() + $delay, 'aceredis_run_sitemap_prime_batch');
        }
    }

    /**
     * Re-render queued URLs one at a time. Only one runner works at once (a Redis lock), each run
     * stops at its URL count or time budget, and leftovers continue shortly after — so refresh
     * load is one sequential render however many pages went stale.
     */
    /**
     * An optional lock file shared by every site on a server, so background page warming on
     * one site waits its turn behind the others. Nothing happens unless the file exists.
     * Set it with define('ACEREDIS_BACKGROUND_LOCK', '/path/to/file') in wp-config.php ('' for
     * none) or the aceredis_background_lock_file filter.
     *
     * @return string Path, or '' for no shared lock.
     */
    public static function background_lock_file() {
        $file = '';
        // aceredis-source-only:start
        // Source builds keep the path the first host used, so nothing changes there.
        $file = '/run/lock/acehost-background.lock';
        // aceredis-source-only:end
        if (defined('ACEREDIS_BACKGROUND_LOCK')) {
            $file = (string) ACEREDIS_BACKGROUND_LOCK;
        }
        return (string) apply_filters('aceredis_background_lock_file', $file);
    }

    public function run_sitemap_prime_batch() {
        $queue = $this->get_runtime_queue($this->sitemap_prime_queue_option, $this->sitemap_prime_queue_option);
        if (empty($queue)) return;

        // Share a host-wide warming budget when the operator has installed the
        // lock file. No waiting in PHP: visitors and live feeds get first use.
        $host_lock = null;
        $host_lock_file = self::background_lock_file();
        // A wrapper that already holds the lock says so in the environment.
        $lock_held = (bool) getenv('ACEREDIS_BACKGROUND_LEASE');
        // aceredis-source-only:start
        $lock_held = $lock_held || getenv('ACEHOST_BACKGROUND_LEASE');
        // aceredis-source-only:end
        if ($host_lock_file !== '' && is_readable($host_lock_file) && !$lock_held) {
            $host_lock = fopen($host_lock_file, 'r'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- flock needs a local file handle for the optional operator-installed host budget lock.
            if (!$host_lock || !flock($host_lock, LOCK_EX | LOCK_NB)) {
                $this->schedule_sitemap_prime_runner(120);
                return;
            }
        }

        $lock_key = 'ace_rc:prime_runner';
        if ($this->cache_manager && method_exists($this->cache_manager, 'add') && !$this->cache_manager->add($lock_key, 1, 120)) {
            $this->schedule_sitemap_prime_runner(60);
            return;
        }

        $batch_size = $this->get_sitemap_prime_batch_size();
        // System cron (WP-CLI) has minutes to spare; a web-triggered WP-Cron request does not.
        $is_cli = defined('WP_CLI') && WP_CLI;
        $budget = (float) apply_filters('aceredis_prime_time_budget', $is_cli ? 120 : 20, $this->settings);
        // Keep elapsed work independent of wall-clock corrections; stored timestamps stay real dates.
        $started = hrtime(true) / 1e9;
        $urls = array_keys($queue);
        $batch = $is_cli ? $urls : array_slice($urls, 0, $batch_size);
        $done = [];

        $args = [
            // A cold render can take several seconds; giving up early only abandons a render that
            // carries on server-side, so wait for it (requests run one at a time).
            'timeout' => (int) apply_filters('aceredis_prime_timeout', 25, $this->settings),
            'redirection' => 2,
            'user-agent' => 'AceRedisCache-SitemapPrimer/1.0',
            'headers' => [ 'X-AceRedis-Sitemap-Prime' => '1' ],
            'cookies' => [],
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter for requests a site makes to itself.
            'sslverify' => apply_filters('https_local_ssl_verify', false),
        ];

        // Pace to the box: a few renders at once when it is quiet (so a purge's backlog clears in
        // minutes), one at a time with a breather and a shorter budget when it is busy.
        $cpus = $this->cpu_count();
        $load = function_exists('sys_getloadavg') ? (float) (sys_getloadavg()[0] ?? 0) : 0.0;
        $busy = $load >= $cpus;
        if ($busy) {
            $this->schedule_sitemap_prime_runner(120);
            if ($this->cache_manager) $this->cache_manager->delete($lock_key);
            return;
        }
        $parallel = ($is_cli && $load < $cpus / 2 && class_exists('WpOrg\\Requests\\Requests'))
            ? max(1, (int) apply_filters('aceredis_prime_parallel', 3, $this->settings)) : 1;

        foreach (array_chunk($batch, $parallel) as $chunk) {
            if ($done && (hrtime(true) / 1e9 - $started) > $budget) {
                break;
            }
            // Each page's freshness marker before the render, to tell afterwards whether the
            // render replaced the stored copy.
            $before = [];
            foreach ($chunk as $url) {
                $before[$url] = $this->page_fresh_marker_for_url($url);
            }
            $fetch_start = time();
            $this->prime_fetch($chunk, $args);
            // Only a stored render replaces the copy visitors are getting. The first render of a
            // path whose warm marker has lapsed, or one inside the post-edit warm window, is
            // deliberately not stored, so the old copy stayed until some later visitor's refresh.
            // One more render stores it. Only pages that had a copy are checked, so a URL that is
            // never stored (a sitemap) is not rendered twice.
            $retry = [];
            foreach ($chunk as $url) {
                if ($before[$url] === null) {
                    continue;
                }
                $after = $this->page_fresh_marker_for_url($url);
                if ($after === null || $after === $before[$url] || $this->fresh_marker_stored_at($after) < $fetch_start) {
                    $retry[] = $url;
                }
            }
            if ($retry && (hrtime(true) / 1e9 - $started) <= $budget) {
                $this->prime_fetch($retry, $args);
            }
            foreach ($chunk as $url) {
                $done[] = $url;
            }
        }

        // Re-read before writing back, so URLs queued while this run was working are kept.
        $queue = $this->get_runtime_queue($this->sitemap_prime_queue_option, $this->sitemap_prime_queue_option);
        foreach ($done as $url) {
            unset($queue[$url]);
        }

        if (!empty($queue)) {
            $this->set_runtime_queue($this->sitemap_prime_queue_option, $this->sitemap_prime_queue_option, $queue, $this->sitemap_prime_queue_ttl);
            $this->schedule_sitemap_prime_runner((int) apply_filters('aceredis_prime_continue_delay', 30, $this->settings));
        } else {
            $this->delete_runtime_queue($this->sitemap_prime_queue_option, $this->sitemap_prime_queue_option);
        }

        if ($this->cache_manager) {
            $this->cache_manager->delete($lock_key);
        }
    }

    /**
     * Fetch queued URLs as the refresher: a primer header (so both cache layers re-render and
     * re-store rather than serve), several at once when asked. A URL queued with #mobile is the
     * mobile copy of that page and is fetched with a mobile user agent, because the page key
     * carries the device: a desktop-only refresh never replaced what phones were being served.
     */
    private function prime_fetch(array $urls, array $args) {
        $mobile_ua = 'Mozilla/5.0 (Linux; Android 14; Mobile) ' . $args['user-agent'];
        if (count($urls) > 1 && class_exists('WpOrg\\Requests\\Requests')) {
            $requests = [];
            foreach ($urls as $url) {
                list($fetch_url, $device) = $this->split_prime_url($url);
                $requests[$url] = [
                    'url' => $fetch_url,
                    'headers' => $args['headers'],
                    'type' => 'GET',
                    'options' => [
                        'timeout' => $args['timeout'],
                        'useragent' => $device === 'mobile' ? $mobile_ua : $args['user-agent'],
                        'redirects' => $args['redirection'],
                        'verify' => (bool) $args['sslverify'],
                    ],
                ];
            }
            // Requests' multi path never applies 'verify' => false to its sub-handles (only the
            // single-request path does), so apply the same setting through its own hook.
            $multi_options = [];
            if (empty($args['sslverify'])) {
                $hooks = new \WpOrg\Requests\Hooks();
                $hooks->register('curl.before_multi_add', function (&$handle) {
                    curl_setopt($handle, CURLOPT_SSL_VERIFYPEER, 0); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Configure the existing WordPress Requests transport hook for administrator-selected primer settings.
                    curl_setopt($handle, CURLOPT_SSL_VERIFYHOST, 0); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Configure the existing WordPress Requests transport hook for administrator-selected primer settings.
                });
                $multi_options['hooks'] = $hooks;
            }
            try {
                \WpOrg\Requests\Requests::request_multiple($requests, $multi_options);
            } catch (\Throwable $t) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    Logger::problem('AceRedisCache sitemap prime exception (batch): ' . $t->getMessage());
                }
            }
            return;
        }
        foreach ($urls as $url) {
            list($fetch_url, $device) = $this->split_prime_url($url);
            $request_args = $args;
            if ($device === 'mobile') {
                $request_args['user-agent'] = $mobile_ua;
            }
            try {
                $resp = wp_remote_get($fetch_url, $request_args);
                if (is_wp_error($resp) && defined('WP_DEBUG') && WP_DEBUG) {
                    Logger::problem('AceRedisCache sitemap prime failed: ' . $url . ' error=' . $resp->get_error_message());
                }
            } catch (\Throwable $t) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    Logger::problem('AceRedisCache sitemap prime exception: ' . $url . ' error=' . $t->getMessage());
                }
            }
        }
    }

    /** [url to fetch, device] for a queued refresh URL (see prime_fetch()). */
    private function split_prime_url($url) {
        $url = (string) $url;
        if (substr($url, -7) === '#mobile') {
            return [substr($url, 0, -7), 'mobile'];
        }
        $hash = strpos($url, '#');
        return [$hash === false ? $url : substr($url, 0, $hash), 'desktop'];
    }

    /**
     * The page-cache key (without the page_cache:/page_cache_min: prefix) that a request for this
     * queued URL is stored under. Built from the key inputs the plugin publishes for
     * advanced-cache.php (site_version + suffix per host), the same way the drop-in builds it, so
     * it matches what visitors are served; falls back to building it here when none are published.
     */
    private function page_core_key_for_url($url) {
        list($fetch_url, $device) = $this->split_prime_url($url);
        $parts = wp_parse_url($fetch_url);
        if (!is_array($parts) || empty($parts['host'])) {
            return '';
        }
        $host = $this->normalize_cache_host($parts['host']);
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $uri = (string) ($parts['path'] ?? '/');
        if ($uri === '') {
            $uri = '/';
        }
        if (isset($parts['query']) && $parts['query'] !== '') {
            $uri .= '?' . $parts['query'];
        }
        $uri = self::normalize_request_uri($uri);

        static $tokens = [];
        if (!array_key_exists($host, $tokens)) {
            $tokens[$host] = null;
            try {
                $redis = $this->cache_manager ? $this->cache_manager->get_redis_connection()->get_connection() : null;
                if ($redis) {
                    $ns = 'ace:1:pagekey:' . $host . ':';
                    $version = $redis->rawCommand('GET', $ns . 'site_version');
                    $suffix = $redis->rawCommand('GET', $ns . 'suffix');
                    if ($version !== false && $version !== null && $suffix !== false && $suffix !== null) {
                        $tokens[$host] = [(int) $version, (string) $suffix];
                    }
                }
            } catch (\Throwable $t) {}
        }
        if ($tokens[$host] === null) {
            return $this->build_page_cache_core_key($uri, $scheme, $device, null, $host);
        }
        list($version, $suffix) = $tokens[$host];
        return 'page_cache:' . $uri . ':' . $scheme . ':' . $device . ':' . $host . ':v' . $version . ':p3' . ($suffix !== '' ? ':' . $suffix : '');
    }

    /** The raw "stored_at:fresh_until" marker beside a queued URL's page, or null. */
    private function page_fresh_marker_for_url($url) {
        $core = $this->page_core_key_for_url($url);
        if ($core === '' || !$this->cache_manager) {
            return null;
        }
        try {
            $redis = $this->cache_manager->get_redis_connection()->get_connection();
            $raw = $redis ? $redis->rawCommand('GET', 'ace:1:fresh:' . $core) : false;
        } catch (\Throwable $t) {
            return null;
        }
        return is_string($raw) && $raw !== '' ? $raw : null;
    }

    private function fresh_marker_stored_at($marker) {
        return (int) explode(':', (string) $marker, 2)[0];
    }

    /* ============================= Recache on edit (#21) ============================= */

    /**
     * Post types whose content is on every page (templates, template parts, navigation, global
     * styles, classic menu items): an edit makes the whole site stale.
     */
    private function sitewide_recache_post_types() {
        return (array) apply_filters('aceredis_sitewide_recache_post_types', [
            'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles', 'nav_menu_item',
        ], $this->settings);
    }

    private function recache_on_edit_enabled() {
        return !empty($this->settings['enable_page_cache']) && $this->cache_manager
            && apply_filters('aceredis_recache_on_edit', true, $this->settings);
    }

    /**
     * Whether an edit's pages are re-rendered straight away or only marked stale (refreshed when
     * next visited). Asked when the post is saved, not when cron gets to it, because sites turn
     * priming off for bulk imports and cron/CLI saves through aceredis_enable_cache_priming
     * (one site: an import queued 919 primes and put the box under load 17).
     */
    private function recache_priming_allowed($post_id) {
        return (bool) apply_filters('aceredis_enable_cache_priming', true, (int) $post_id, $this->settings);
    }

    /**
     * Hook: save_post, in every request context. Editors save from wp-admin or the REST API as a
     * signed-in user, and the page-cache purge hooks are only registered for front-end guest
     * requests, so an edit made in the block editor never purged anything itself; synced
     * patterns, template parts and navigation (not "viewable" post types) were skipped
     * everywhere. This only queues the post: the work runs from cron (run_deferred_invalidation).
     * A revision stands for its post, so restoring or saving one recaches the post it belongs to.
     */
    public function queue_recache_on_save($post_id, $post = null) {
        if (!$this->recache_on_edit_enabled() || wp_is_post_autosave($post_id)) {
            return;
        }
        $parent = wp_is_post_revision($post_id);
        if ($parent) {
            $post_id = (int) $parent;
            $post = get_post($post_id);
        }
        if (!$post instanceof \WP_Post || $post->post_status !== 'publish') {
            return; // leaving publish is handled by on_post_updated(), which knows the old URL
        }
        static $queued = [];
        if (in_array($post->post_type, $this->sitewide_recache_post_types(), true)) {
            if (!isset($queued['__sitewide'])) {
                $queued['__sitewide'] = true;
                $this->queue_sitewide_recache(); // once, however many menu items a save touches
            }
            return;
        }
        if ($post->post_type !== 'wp_block' && !is_post_type_viewable($post->post_type)) {
            return;
        }
        if (isset($queued[$post_id])) {
            return;
        }
        $queued[$post_id] = true;
        $this->queue_recache_post($post_id);
    }

    /**
     * Queue one post for the cron runner. A Redis set rather than the deferred queue's array,
     * which is read and rewritten whole on every save: an import that inserts thousands of posts
     * would move that growing array in and out of Redis once per post. Each member is
     * "post_id:prime" (see recache_priming_allowed()).
     */
    private function queue_recache_post($post_id) {
        try {
            $redis = $this->cache_manager->get_redis_connection()->get_connection();
            if (!$redis) {
                return;
            }
            $key = $this->site_scoped_key('aceredis_recache_posts');
            $redis->rawCommand('SADD', $key, (int) $post_id . ':' . ($this->recache_priming_allowed($post_id) ? 1 : 0));
            $redis->rawCommand('EXPIRE', $key, (string) $this->deferred_queue_ttl);
        } catch (\Throwable $t) {
            return;
        }
        $this->schedule_deferred_runner();
    }

    /** Take up to $limit queued posts: [post_id => ['recache' => true, 'prime' => bool]]. */
    private function take_recache_posts($limit = 500) {
        $taken = [];
        try {
            $redis = $this->cache_manager ? $this->cache_manager->get_redis_connection()->get_connection() : null;
            $members = $redis ? $redis->rawCommand('SPOP', $this->site_scoped_key('aceredis_recache_posts'), (string) (int) $limit) : [];
        } catch (\Throwable $t) {
            $members = [];
        }
        foreach ((array) $members as $member) {
            list($id, $prime) = array_pad(explode(':', (string) $member, 2), 2, '1');
            $id = (int) $id;
            if ($id > 0) {
                $taken[$id] = ['recache' => true, 'prime' => !empty($taken[$id]['prime']) || $prime === '1'];
            }
        }
        return $taken;
    }

    private function has_queued_recache_posts() {
        try {
            $redis = $this->cache_manager ? $this->cache_manager->get_redis_connection()->get_connection() : null;
            return $redis && (int) $redis->rawCommand('SCARD', $this->site_scoped_key('aceredis_recache_posts')) > 0;
        } catch (\Throwable $t) {
            return false;
        }
    }

    /** Hook: wp_update_nav_menu. A classic menu is on every page. */
    public function queue_sitewide_recache() {
        if (!$this->recache_on_edit_enabled()) {
            return;
        }
        $queue = $this->get_runtime_queue($this->deferred_queue_option, $this->deferred_queue_option);
        $queue['__sitewide'] = ['recache' => true];
        $this->set_runtime_queue($this->deferred_queue_option, $this->deferred_queue_option, $queue, $this->deferred_queue_ttl);
        $this->schedule_deferred_runner();
    }

    /* ===================== WooCommerce catalogue changes (0.9.7) ===================== */

    /**
     * What a shop edit changes beyond the product's own page, in every request context:
     * - an attribute added, renamed (label or slug) or deleted, or one of its terms changed,
     *   shows on every product, filter and comparison, so the whole site is recached;
     * - a product (or one of its variations) that a Composite Products component offers is shown
     *   inside those composites' pages, so each composite is recached with it.
     */
    private function register_woo_catalogue_recache_hooks() {
        if (!class_exists('WooCommerce') && !function_exists('WC')) {
            return;
        }
        foreach (['woocommerce_attribute_added', 'woocommerce_attribute_updated', 'woocommerce_attribute_deleted'] as $hook) {
            add_action($hook, [$this, 'recache_after_woo_attribute_change'], 20, 0);
        }
        foreach (['created_term', 'edited_term', 'delete_term'] as $hook) {
            add_action($hook, [$this, 'recache_after_woo_term_change'], 20, 3);
        }
        foreach ([
            'woocommerce_update_product', 'woocommerce_update_product_variation',
            'woocommerce_product_set_stock', 'woocommerce_variation_set_stock',
            'woocommerce_product_set_stock_status', 'woocommerce_variation_set_stock_status',
        ] as $hook) {
            add_action($hook, [$this, 'recache_composites_using_product'], 60, 1);
        }
        add_action('save_post_product_variation', [$this, 'recache_composites_using_product'], 60, 1);
        add_action('save_post_product', [$this, 'recache_composites_using_product'], 60, 1);
    }

    public function recache_after_woo_attribute_change() {
        static $done = false;
        if ($done || !$this->recache_on_edit_enabled()) {
            return;
        }
        $done = true;
        $this->recache_broad_purge(0, null);
        $this->queue_sitewide_recache();
    }

    public function recache_after_woo_term_change($term_id = 0, $tt_id = 0, $taxonomy = '') {
        if (is_string($taxonomy) && strpos($taxonomy, 'pa_') === 0) {
            $this->recache_after_woo_attribute_change();
        }
    }

    /**
     * Composite products whose components offer this product. Pure so it can be tested: $rows are
     * [post_id => _bto_data (array)], $category_ids the product's categories with their ancestors.
     *
     * @return int[]
     */
    public static function composites_offering($rows, $product_id, array $category_ids = []) {
        $product_id = (int) $product_id;
        $found = [];
        foreach ((array) $rows as $composite_id => $data) {
            foreach ((array) $data as $component) {
                if (!is_array($component)) {
                    continue;
                }
                $type = (string) ($component['query_type'] ?? 'product_ids');
                if ($type === 'category_ids') {
                    if ($category_ids && array_intersect(array_map('intval', (array) ($component['assigned_category_ids'] ?? [])), $category_ids)) {
                        $found[] = (int) $composite_id;
                        break;
                    }
                    continue;
                }
                if (in_array($product_id, array_map('intval', (array) ($component['assigned_ids'] ?? [])), true)
                    || (int) ($component['default_id'] ?? 0) === $product_id) {
                    $found[] = (int) $composite_id;
                    break;
                }
            }
        }
        return $found;
    }

    public function recache_composites_using_product($product) {
        global $wpdb;
        if (!class_exists('WC_Composite_Products') && !class_exists('WC_Product_Composite')) {
            return;
        }
        $id = is_object($product) && method_exists($product, 'get_id') ? (int) $product->get_id() : (int) $product;
        if (!$id) {
            return;
        }
        $post = get_post($id);
        if ($post && $post->post_type === 'product_variation' && $post->post_parent) {
            $id = (int) $post->post_parent;
        }
        static $seen = [];
        if (isset($seen[$id])) {
            return;
        }
        $seen[$id] = true;
        // _bto_data is indexed by meta_key, so this reads only the composites' rows.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A prepared lookup run once when a component product is saved, to find the composite products that offer it; the answer is used at once, not kept.
        $found = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_bto_data' AND (meta_value LIKE %s OR meta_value LIKE %s)",
            '%i:' . $id . ';%',
            '%category_ids%'
        ));
        if (!$found) {
            return;
        }
        $rows = [];
        foreach ($found as $row) {
            $data = maybe_unserialize($row->meta_value);
            if (is_array($data)) {
                $rows[(int) $row->post_id] = $data;
            }
        }
        $cats = [];
        foreach ((array) wp_get_post_terms($id, 'product_cat', ['fields' => 'ids']) as $cat) {
            $cats[] = (int) $cat;
            foreach (get_ancestors((int) $cat, 'product_cat', 'taxonomy') as $ancestor) {
                $cats[] = (int) $ancestor;
            }
        }
        foreach (self::composites_offering($rows, $id, array_values(array_unique($cats))) as $composite_id) {
            if ($composite_id === $id || get_post_status($composite_id) !== 'publish') {
                continue;
            }
            if ($this->recache_on_edit_enabled()) {
                $this->queue_recache_post($composite_id);
            } else {
                $this->invalidate_post_page_cache($composite_id, true);
            }
        }
    }

    /**
     * Hook: before_delete_post. The post is gone by the time cron would look at it, so its own
     * page is purged and the pages that listed it are recached now. Deleting a published post
     * outright is rare (the admin deletes from the bin, by which time it is unpublished).
     */
    public function recache_on_delete($post_id, $post = null) {
        if (!$this->recache_on_edit_enabled()) {
            return;
        }
        $post = $post instanceof \WP_Post ? $post : get_post($post_id);
        if (!$post || $post->post_status !== 'publish' || !is_post_type_viewable($post->post_type)) {
            return;
        }
        $this->purge_recorded_post_paths($post_id);
        $permalink = get_permalink($post);
        if ($permalink) {
            $this->purge_url($permalink);
        }
        $urls = $this->related_listing_urls($post);
        $this->recache_urls($urls, [], $this->recache_priming_allowed($post_id) ? [] : $urls);
    }

    /**
     * The URLs whose cached copy shows this post somewhere other than its own page: the home
     * page, the posts page, its post type archive and its term archives (the author archive
     * only for posts). Filter: aceredis_recache_related_urls.
     */
    private function related_listing_urls(\WP_Post $post) {
        $urls = [home_url('/')];
        $page_for_posts = (int) get_option('page_for_posts');
        if ($page_for_posts && $post->post_type === 'post') {
            $urls[] = get_permalink($page_for_posts);
        }
        $archive = get_post_type_archive_link($post->post_type);
        if ($archive) {
            $urls[] = $archive;
        }
        foreach (get_object_taxonomies($post->post_type, 'objects') as $tax) {
            if (empty($tax->public) || empty($tax->publicly_queryable)) {
                continue;
            }
            $terms = get_the_terms($post, $tax->name);
            if (!is_array($terms)) {
                continue;
            }
            foreach ($terms as $term) {
                $link = get_term_link($term);
                if (is_string($link)) {
                    $urls[] = $link;
                }
            }
        }
        if ($post->post_type === 'post') {
            $urls[] = get_author_posts_url((int) $post->post_author);
        }
        return (array) apply_filters('aceredis_recache_related_urls', array_values(array_unique(array_filter($urls))), $post, $this->settings);
    }

    /**
     * What an edited post changes: the URLs to recache, and whether the whole site is affected.
     * A synced pattern (wp_block) is traced to the published posts that include it (and to
     * patterns that include those, three levels deep); one used by a template or template part,
     * in the database or in the active theme's files, is on every page.
     *
     * @return array{0: string[], 1: bool} [urls, sitewide]
     */
    private function recache_targets(\WP_Post $post, $depth = 0, array &$seen = []) {
        if (isset($seen[$post->ID]) || $depth > 3) {
            return [[], false];
        }
        $seen[$post->ID] = true;
        if (in_array($post->post_type, $this->sitewide_recache_post_types(), true)) {
            return [[], true];
        }
        if ($post->post_type === 'wp_block') {
            return $this->synced_pattern_targets($post, $depth, $seen);
        }
        if (!is_post_type_viewable($post->post_type)) {
            return [[], false];
        }
        $urls = $post->post_status === 'publish' ? [get_permalink($post)] : [];
        $urls = array_merge($urls, $this->related_listing_urls($post));
        return [(array) apply_filters('aceredis_recache_urls', array_values(array_unique(array_filter($urls))), $post, $this->settings), false];
    }

    private function synced_pattern_targets(\WP_Post $pattern, $depth, array &$seen) {
        global $wpdb;
        $id = (int) $pattern->ID;
        $ref = '<!-- wp:block {"ref":' . $id;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A prepared lookup run once when a synced pattern is saved, to find the posts that use it; the answer is used at once, not kept.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type <> 'revision'"
            . " AND (post_content LIKE %s OR post_content LIKE %s) LIMIT 200",
            '%' . $wpdb->esc_like($ref . '}') . '%',
            '%' . $wpdb->esc_like($ref . ',') . '%'
        ));
        $urls = [];
        $sitewide = false;
        foreach ((array) $rows as $row) {
            $using = get_post((int) $row->ID);
            if (!$using) {
                continue;
            }
            list($more, $wide) = $this->recache_targets($using, $depth + 1, $seen);
            $urls = array_merge($urls, $more);
            $sitewide = $sitewide || $wide;
        }
        // Theme template files can include a synced pattern by its ID too.
        if (!$sitewide && function_exists('wp_is_block_theme') && wp_is_block_theme()) {
            $needle = '"ref":' . $id;
            foreach (array_unique([get_stylesheet_directory(), get_template_directory()]) as $dir) {
                foreach (array_merge((array) glob($dir . '/templates/*.html'), (array) glob($dir . '/parts/*.html')) as $file) {
                    $html = is_string($file) ? @file_get_contents($file) : false;
                    if (is_string($html) && preg_match('/wp:block \{' . preg_quote($needle, '/') . '[,}]/', $html)) {
                        $sitewide = true;
                        break 2;
                    }
                }
            }
        }
        return [array_values(array_unique($urls)), $sitewide];
    }

    /**
     * The broad purge an edit asks for (aceredis_broad_page_cache_purge_on_post_update), done the
     * recache way: when the site has a grace window every page is marked stale (soft purge) and
     * refreshed in the background as it is visited, so nobody meets a cold page. A site without
     * one cannot serve stale, so it keeps the old wipe. Returns true when it wiped. The caller
     * has already asked aceredis_broad_page_cache_purge_on_post_update.
     */
    private function recache_broad_purge($post_id, $post) {
        if (apply_filters('aceredis_soft_broad_purge', true, $post_id, $post, $this->settings) && $this->soft_purge_page_cache()) {
            if (method_exists($this->cache_manager, 'clear_block_cache')) {
                $this->cache_manager->clear_block_cache();
            }
            return false;
        }
        $this->cache_manager->clear_all_cache(); // page and block keys; object keys are WordPress's
        return true;
    }

    /**
     * Recache these pages in place for another plugin (an import, a feed refresh): the public
     * way in to recache_urls(). Each stored copy, desktop and mobile, is marked stale and kept,
     * and its refresh goes to the front of the refresher's queue, so visitors get the old page
     * until the new one is ready. Pages with no stored copy are left alone. Use it instead of a
     * soft purge whenever the change is to known pages rather than the whole site.
     *
     * @param string[] $urls  Absolute URLs on this site; others are ignored.
     * @param bool     $prime False marks the pages stale without queueing a render: they are
     *                        refreshed when next visited.
     * @return int|false Refreshes queued, or false when the page cache is not running here.
     */
    public function refresh_urls(array $urls, $prime = true) {
        if (empty($this->settings['enable_page_cache']) || !$this->cache_manager) {
            return false;
        }
        $urls = array_values(array_unique(array_filter(array_map('strval', $urls))));
        if (!$urls) {
            return 0;
        }
        return $this->recache_urls($urls, [], $prime ? [] : $urls);
    }

    /**
     * Which of these URLs have no stored desktop page in Redis (the cache warmer's check, #5).
     * The key is rebuilt the way advanced-cache.php builds it, and each candidate key is asked
     * about on its own (one key per command).
     *
     * @param string[] $urls Absolute URLs on this site.
     * @return string[]|null The missing URLs, in order; null when the page cache or Redis is unavailable.
     */
    public function missing_page_urls(array $urls) {
        if (empty($this->settings['enable_page_cache']) || !$this->cache_manager) {
            return null;
        }
        try {
            $redis = $this->cache_manager->get_redis_connection()->get_connection();
        } catch (\Throwable $t) {
            $redis = null;
        }
        if (!$redis) {
            return null;
        }
        $missing = [];
        foreach (array_values(array_unique(array_filter(array_map('strval', $urls)))) as $url) {
            if ($this->local_purge_path($url) === null) {
                continue;
            }
            $core = $this->page_core_key_for_url($url);
            if ($core === '') {
                continue;
            }
            $stored = false;
            foreach (['page_cache_min:' . $core, 'page_cache:' . $core, $core] as $key) {
                try {
                    if ((int) $redis->rawCommand('EXISTS', $key) > 0) {
                        $stored = true;
                        break;
                    }
                } catch (\Throwable $t) {
                    return null;
                }
            }
            if (!$stored) {
                $missing[] = $url;
            }
        }
        return $missing;
    }

    /**
     * Queue URLs for the refresher behind any urgent work, at its usual pace (the cache
     * warmer's fetch path, #5).
     *
     * @return int URLs queued.
     */
    public function queue_warm_urls(array $urls) {
        $urls = array_values(array_unique(array_filter(array_map('strval', $urls), static function ($url) {
            return (bool) preg_match('#^https?://#i', $url);
        })));
        if (!$urls || empty($this->settings['enable_page_cache'])) {
            return 0;
        }
        $this->enqueue_prime_urls($urls, false);
        return count($urls);
    }

    /**
     * Recache pages in place: each cached copy (desktop and mobile) is marked stale, so both
     * cache layers keep serving it and queue a refresh if it is still stale on the next visit,
     * and a refresh is queued now at the front of the refresher's queue. The refresh re-renders
     * with a primer header and overwrites the stored copy only once the new render is complete,
     * so visitors get the old page until the new one is ready and never a cold render.
     * Only copies that exist are refreshed (nobody asked for the others), except where
     * $always_desktop lists URLs to warm regardless (after a wipe, the edited page and home).
     * $stale_only lists URLs to mark stale without queueing a render (priming turned off).
     *
     * @return int Refreshes queued.
     */
    private function recache_urls(array $urls, array $always_desktop = [], array $stale_only = []) {
        if (!$this->cache_manager) {
            return 0;
        }
        try {
            $redis = $this->cache_manager->get_redis_connection()->get_connection();
        } catch (\Throwable $t) {
            $redis = null;
        }
        if (!$redis) {
            return 0;
        }
        $urls = array_values(array_filter($urls, function ($url) { return $this->local_purge_path($url) !== null; }));
        // The refresher renders as a guest, so it cannot refresh a signed-in copy in place: delete
        // those, and the next signed-in visitor renders a fresh one.
        $li_paths = [];
        foreach ($urls as $url) {
            $path = $this->local_purge_path($url);
            if ($path !== null) {
                $li_paths[] = $path;
                $li_paths[] = substr($path, -1) === '/' && $path !== '/' ? rtrim($path, '/') : $path;
            }
        }
        if ($li_paths) {
            $this->delete_page_keys($this->logged_in_invalidation_keys(array_values(array_unique($li_paths))), $redis, 'signed-in recache');
        }
        foreach ($urls as $url) {
            $path = $this->local_purge_path($url);
            if ($path === null || strpos($path, '?') !== false) continue;
            $variants = PagePathIndex::expand($redis, home_url(), [$path]);
            $variants = array_values(array_filter($variants, static function ($variant) { return strpos($variant, '?') !== false; }));
            if ($variants) $this->invalidate_paths($variants);
        }
        $max = max(1, (int) apply_filters('aceredis_recache_max_urls', 100, $this->settings));
        $queue = [];
        $entries = [];
        foreach (array_values(array_unique(array_filter(array_map('strval', $urls)))) as $url) {
            if (!preg_match('#^https?://#i', $url)) {
                continue;
            }
            foreach (['desktop' => $url, 'mobile' => $url . '#mobile'] as $device => $queued) {
                $core = $this->page_core_key_for_url($queued);
                if ($core !== '') {
                    $entries[] = [$url, $device, $queued, $core];
                }
            }
        }
        // Probe every candidate key's TTL in one pipelined round trip.
        $probe = [];
        foreach ($entries as $entry) {
            array_push($probe, 'page_cache_min:' . $entry[3], 'page_cache:' . $entry[3], $entry[3]);
        }
        $ttls = $this->pipelined_ttls($redis, $probe);
        if ($redis instanceof ApcuStore && $redis->is_relay()) {
            // WP-CLI or system cron on the APCu back end cannot see which copies the web server
            // holds, nor mark them stale there, and its site version may be one ahead of the web
            // server's (WP-CLI keeps the object cache in its own memory). Drop every stored copy
            // of each path, whatever its version or device: one pattern per path, applied by the
            // web workers on their next request. Then queue the refresh as if each copy existed.
            foreach ($urls as $url) {
                $path = $this->local_purge_path($url);
                if ($path !== null) {
                    $redis->del(ApcuStore::PATTERN_KEY . '*page_cache:' . addcslashes($path, '*?[]\\') . ':*');
                }
            }
            $ttls = array_fill(0, count($probe), 1);
        }
        foreach ($entries as $i => $entry) {
            list($url, $device, $queued, $core) = $entry;
            if ($ttls === null) {
                continue;
            }
            $ttl = -2;
            foreach ([0, 1, 2] as $j) {
                $ttl = (int) ($ttls[$i * 3 + $j] ?? -2);
                if ($ttl !== -2) {
                    break;
                }
            }
            try {
                if ($ttl !== -2) {
                    // "0:0": stale for advanced-cache.php and maybe_trigger_swr_refresh().
                    $args = ['SET', 'ace:1:fresh:' . $core, '0:0'];
                    if ($ttl > 0) {
                        array_push($args, 'EX', (string) $ttl);
                    }
                    $redis->rawCommand(...$args);
                }
            } catch (\Throwable $t) {
                continue;
            }
            if (in_array($url, $stale_only, true)) {
                continue;
            }
            if ($ttl !== -2 || ($device === 'desktop' && in_array($url, $always_desktop, true))) {
                if (count($queue) < $max) {
                    $queue[] = $queued;
                }
            }
        }
        if ($queue) {
            $this->enqueue_prime_urls($queue, true);
        }
        return count($queue);
    }

    /**
     * TTL of each key, in order, from one pipeline (one by one when the client cannot pipeline).
     * Returns null when Redis fails, so the caller skips the batch as it skipped single failures.
     */
    private function pipelined_ttls($redis, array $keys) {
        if (!$keys) {
            return [];
        }
        try {
            if (method_exists($redis, 'pipeline')) {
                $pipe = $redis->pipeline();
                foreach ($keys as $k) {
                    $pipe->ttl($k);
                }
                $replies = $pipe->exec();
                if (is_array($replies) && count($replies) === count($keys)) {
                    return array_values($replies);
                }
                return null;
            }
            $out = [];
            foreach ($keys as $k) {
                $out[] = $redis->ttl($k);
            }
            return $out;
        } catch (\Throwable $t) {
            return null;
        }
    }

    /* ============================= Smart WooCommerce warming ============================= */

    /**
     * Queue arbitrary URLs for background priming, reusing the sitemap prime batch runner.
     *
     * @param array $urls Absolute URLs to warm.
     */
    /**
     * Pull the refreshes advanced-cache.php queued while serving stale pages pre-boot (a Redis set
     * per host, ace:1:pagekey:{host}:refresh) into the refresher's queue. One SPOP per WordPress
     * request, so it costs nothing measurable, and system cron boots WordPress every minute.
     * They are due soon (a visitor already saw the stale copy), so the runner is asked for in a
     * minute rather than the usual sitemap-prime delay.
     */
    public function drain_early_refresh_queue() {
        if (!$this->cache_manager || empty($this->settings['enable_page_cache'])) {
            return;
        }
        try {
            $redis = $this->cache_manager->get_redis_connection()->get_connection();
        } catch (\Throwable $t) {
            return;
        }
        if (!$redis) {
            return;
        }
        $hosts = array_unique(array_filter([
            $this->normalize_cache_host((string) wp_parse_url(home_url(), PHP_URL_HOST)),
            $this->normalize_cache_host((string) ($_SERVER['HTTP_HOST'] ?? '')), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: only hashed or normalised into a Redis key that must match the one built from the raw request when the page was stored.
        ]));
        $urls = [];
        foreach ($hosts as $host) {
            try {
                $got = $redis->rawCommand('SPOP', 'ace:1:pagekey:' . $host . ':refresh', '100');
            } catch (\Throwable $t) {
                continue;
            }
            foreach ((array) $got as $url) {
                $url = (string) $url;
                $url_host = $this->normalize_cache_host((string) wp_parse_url($url, PHP_URL_HOST));
                if ($url_host === $host && preg_match('#^https?://#', $url)) {
                    $urls[] = $url;
                }
            }
        }
        if ($urls) {
            // A visitor is waiting for these pages to become fresh. Put them before bulk
            // sitemap/import work, including when they already exist later in that queue.
            $this->enqueue_prime_urls($urls, true);
        }
    }

    /**
     * @param bool $urgent Put these at the front of the queue and ask for a run within seconds
     *                     (an edit being recached), rather than behind the sitemap delay.
     */
    private function enqueue_prime_urls(array $urls, $urgent = false) {
        $urls = array_values(array_unique(array_filter(array_map('strval', $urls))));
        if (empty($urls)) {
            return;
        }
        $queue = $this->get_runtime_queue($this->sitemap_prime_queue_option, $this->sitemap_prime_queue_option);
        $now = time();
        if ($urgent) {
            $queue = array_fill_keys($urls, $now) + $queue;
        } else {
            foreach ($urls as $url) {
                $queue[$url] = $now;
            }
        }
        $this->set_runtime_queue($this->sitemap_prime_queue_option, $this->sitemap_prime_queue_option, $queue, $this->sitemap_prime_queue_ttl);
        $this->schedule_sitemap_prime_runner($urgent ? 5 : null);
    }

    /**
     * After a full cache clear, schedule a background warm of the key WooCommerce URLs so the
     * storefront never faces a cold-cache stampede (e.g. right after a deploy). Auto-active when
     * WooCommerce is present; disable via the wc_smart_cache setting. Fired by aceredis_cache_cleared.
     *
     * @param string $context Origin label for diagnostics.
     */
    public function schedule_woocommerce_warm($context = '') {
        if (!class_exists('WooCommerce') || empty($this->settings['wc_smart_cache'])) {
            return;
        }
        // Debounce: only one warm scheduled per short window even if several clears fire together.
        if ($this->cache_manager && method_exists($this->cache_manager, 'add') && !$this->cache_manager->add('ace_rc:wc_warm_lock', 1, 60)) {
            return;
        }
        if (!wp_next_scheduled('aceredis_warm_woocommerce', [(string) $context])) {
            wp_schedule_single_event(time() + 5, 'aceredis_warm_woocommerce', [(string) $context]);
        }
    }

    /**
     * Background handler: enqueue the WooCommerce warm URLs into the prime queue.
     *
     * @param string $context Origin label for diagnostics.
     */
    public function run_woocommerce_warm($context = '') {
        if (!class_exists('WooCommerce') || empty($this->settings['wc_smart_cache'])) {
            return;
        }
        $urls = apply_filters('aceredis_woocommerce_warm_urls', $this->get_woocommerce_warm_urls(), $context, $this->settings);
        $this->enqueue_prime_urls((array) $urls);
        if (defined('WP_DEBUG') && WP_DEBUG) {
            Logger::trace('Ace-Redis-Cache: WooCommerce warm queued ' . count((array) $urls) . ' urls (context=' . $context . ')');
        }
    }

    /**
     * Build the list of high-value WooCommerce URLs to keep warm: home, shop, the busiest
     * product categories, and the best-selling products (WooCommerce popularity = total_sales).
     *
     * @return array Absolute URLs.
     */
    private function get_woocommerce_warm_urls() {
        $urls = [ home_url('/') ];

        if (function_exists('wc_get_page_permalink')) {
            $shop = wc_get_page_permalink('shop');
            if ($shop) {
                $urls[] = $shop;
            }
        }

        $count = max(1, (int) ($this->settings['wc_warm_count'] ?? 20));

        $terms = get_terms([
            'taxonomy'   => 'product_cat',
            'orderby'    => 'count',
            'order'      => 'DESC',
            'number'     => min(10, $count),
            'hide_empty' => true,
        ]);
        if (is_array($terms)) {
            foreach ($terms as $term) {
                $link = get_term_link($term);
                if (!is_wp_error($link)) {
                    $urls[] = $link;
                }
            }
        }

        if (function_exists('wc_get_products')) {
            $product_ids = wc_get_products([
                'status'  => 'publish',
                'limit'   => $count,
                'orderby' => 'popularity',
                'order'   => 'DESC',
                'return'  => 'ids',
            ]);
            foreach ((array) $product_ids as $pid) {
                $link = get_permalink($pid);
                if ($link) {
                    $urls[] = $link;
                }
            }
        }

        return array_values(array_unique(array_filter($urls)));
    }

    /**
     * Physical Redis TTL for a page-cache entry: ttl_page plus the SWR grace window (when smart
     * WooCommerce caching is active), so a soft-expired page survives long enough to be served
     * stale while it refreshes in the background. Freshness is judged separately via stored_at.
     */
    private function page_cache_physical_ttl() {
        $ttl = $this->page_cache_fresh_ttl();
        $ttl += $this->page_cache_grace();
        $cap = self::page_cache_max_ttl($this->settings);
        if ($cap > 0 && $ttl > $cap) { $ttl = $cap; }
        return max(1, $ttl);
    }

    /**
     * Upper bound (seconds) on a page entry's Redis TTL, fresh time plus SWR grace together.
     * `page_cache_max_ttl` setting, 0 (the default) leaves it off: page TTLs are already short,
     * so this only matters on a site that sets a long ttl_page or grace on a shared Redis.
     */
    public static function page_cache_max_ttl($settings) {
        return max(0, (int) ($settings['page_cache_max_ttl'] ?? 0));
    }

    /**
     * How long this response counts as fresh. Sites set it per request through `aceredis_page_ttl`
     * (a listing that changes hourly, a single event that changes when it is edited). The URI
     * the filters see is the normalised one the entry is keyed by, so an ad click's tracking
     * parameters never give the clean page a query-string lifetime.
     */
    private function page_cache_fresh_ttl() {
        $ttl = (int) ($this->settings['ttl_page'] ?? 3600);
        $ttl = (int) apply_filters('aceredis_page_ttl', $ttl, self::normalize_request_uri($_SERVER['REQUEST_URI'] ?? '/'), $this->settings); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: the page cache key must match the one the drop-in builds before WordPress loads.
        $cap = self::page_cache_max_ttl($this->settings);
        if ($cap > 0 && $ttl > $cap) { $ttl = $cap; }
        return max(60, $ttl);
    }

    /**
     * Percentage (0 to 50) by which a page's fresh lifetime may be cut at random when it is
     * stored, so pages warmed together do not all soft-expire in the same minute and refill the
     * prime queue in one burst. Off (0) unless the `page_cache_ttl_jitter` setting or the
     * `aceredis_page_ttl_jitter` filter turns it on.
     */
    private function page_cache_ttl_jitter() {
        $pct = (int) ($this->settings['page_cache_ttl_jitter'] ?? 0);
        return max(0, min(50, (int) apply_filters('aceredis_page_ttl_jitter', $pct, $this->settings)));
    }

    /**
     * A fresh TTL shortened by a uniform random amount of up to $pct percent. Only ever shorter,
     * so the physical TTL (fresh plus grace) still covers it.
     */
    public static function jittered_ttl($ttl, $pct) {
        $ttl = (int) $ttl;
        $span = (int) floor($ttl * max(0, min(50, (int) $pct)) / 100);
        return $span > 0 ? $ttl - wp_rand(0, $span) : $ttl;
    }

    /**
     * The window after freshness in which a stale copy is still served while one background
     * refresh runs. It used to need WooCommerce's smart cache; any site with `page_cache_grace`
     * set, or the `aceredis_page_grace` filter, gets it.
     */
    private function page_cache_grace() {
        $grace = (int) ($this->settings['page_cache_grace'] ?? 0);
        return max(0, (int) apply_filters('aceredis_page_grace', $grace, self::normalize_request_uri($_SERVER['REQUEST_URI'] ?? '/'), $this->settings)); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: the page cache key must match the one the drop-in builds before WordPress loads.
    }

    /**
     * Soft purge: every page stored before now counts as stale. Visitors and crawlers keep getting
     * the stored copy while the background refresher re-renders pages one at a time, instead of a
     * hard purge sending every request to a cold render at once (a deploy under crawler load).
     * Pages without a grace window are not affected and simply age out on their own TTL.
     *
     * Coalesced: every soft purge marks the whole site stale, and imports, feeds and publishing
     * can call this many times an hour, which kept the refresher re-rendering the site all day.
     * Within aceredis_soft_purge_min_interval (default 300s) of the last one, a call schedules a
     * single trailing purge at the end of the window and reports success, so nothing waits
     * longer than the window. $force (deploys: a new release renders differently) skips it.
     *
     * @param bool $force Purge now even inside the coalescing window.
     * @return bool False when there is no cache connection (callers should fall back to a purge).
     */
    public function soft_purge_page_cache($force = false) {
        if (!$this->cache_manager || $this->page_cache_grace_default() <= 0 && !has_filter('aceredis_page_grace')) {
            return false;
        }
        $min = (int) apply_filters('aceredis_soft_purge_min_interval', 300, $this->settings);
        if (!$force && $min > 0) {
            $last = 0;
            try { $last = (int) $this->cache_manager->get($this->site_page_epoch_key()); } catch (\Throwable $t) {}
            if ($last > 0 && time() - $last < $min) {
                if (function_exists('wp_next_scheduled') && !wp_next_scheduled('aceredis_deferred_soft_purge')) {
                    wp_schedule_single_event($last + $min + 5, 'aceredis_deferred_soft_purge');
                }
                return true;
            }
        }
        try {
            $this->cache_manager->set($this->site_page_epoch_key(), time(), 30 * DAY_IN_SECONDS);
        } catch (\Throwable $t) {
            return false;
        }
        // Also for advanced-cache.php (plain string, same per-host namespace as its key inputs),
        // so the pre-boot path stops serving pages stored before this moment as if fresh.
        try {
            $redis = $this->cache_manager->get_redis_connection()->get_connection();
            $host  = $this->normalize_cache_host((string) wp_parse_url(home_url(), PHP_URL_HOST));
            if ($redis) {
                $redis->rawCommand('SET', 'ace:1:pagekey:' . ($host !== '' ? $host . ':' : '') . 'epoch', (string) time(), 'EX', (string) (30 * DAY_IN_SECONDS));
            }
        } catch (\Throwable $t) {}
        $this->page_epoch = time();
        do_action('aceredis_page_epoch_bumped');
        return true;
    }

    private function page_cache_grace_default() {
        return (int) ($this->settings['page_cache_grace'] ?? 0);
    }

    private function get_page_epoch() {
        if ($this->page_epoch === null) {
            $this->page_epoch = 0;
            try {
                $this->page_epoch = (int) $this->cache_manager->get($this->site_page_epoch_key());
            } catch (\Throwable $t) {}
        }
        return $this->page_epoch;
    }

    /**
     * Reconstruct the absolute URL of the current request (for background re-warming).
     */
    private function current_request_url() {
        $host = $_SERVER['HTTP_HOST'] ?? wp_parse_url(home_url(), PHP_URL_HOST); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: rebuilds the address this page was cached under so the background refresh renews the same cache key.
        if (!$host) {
            return '';
        }
        // Only ever refresh this site's own address. A request that arrived under another host
        // name (a forged Host header, a bare IP) must not put that name in the refresh queue,
        // where the server would later fetch it.
        if (!self::request_matches_home_authority(home_url(), (string) $host)) {
            $home = wp_parse_url(home_url());
            $host = is_array($home) && !empty($home['host']) ? $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '') : '';
            if ($host === '') {
                return '';
            }
        }
        $uri = $_SERVER['REQUEST_URI'] ?? '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read raw on purpose: rebuilds the address this page was cached under so the background refresh renews the same cache key.
        return (is_ssl() ? 'https' : 'http') . '://' . $host . $uri;
    }

    /**
     * Stale-while-revalidate: on a page-cache HIT, if the entry is older than ttl_page (soft-expired)
     * but still within the grace window, trigger a single background refresh of this URL so the next
     * visitor gets a fresh copy — while the current visitor is still served the stale hit instantly.
     * A short SETNX lock on the cache key prevents a refresh stampede. WooCommerce-gated, and a no-op
     * unless smart caching + a grace window are configured.
     *
     * @param string $cache_key The page cache key being served.
     */
    private function maybe_trigger_swr_refresh($cache_key) {
        if (!$this->cache_manager) {
            return;
        }
        $grace = $this->page_cache_grace();
        if ($grace <= 0) {
            return;
        }

        // The stored time, the freshness marker and the soft-purge epoch in one MGET.
        $stored_at = 0;
        $marker = false;
        try {
            if (method_exists($this->cache_manager, 'get_many_with_raw')) {
                // The soft-purge epoch rides along unless this request already read it.
                $meta_key = $this->page_cache_meta_prefix . $cache_key;
                $read = $this->page_epoch === null ? [$meta_key, $this->site_page_epoch_key()] : [$meta_key];
                list($values, $marker) = $this->cache_manager->get_many_with_raw($read, 'ace:1:fresh:' . $cache_key);
                $meta = $values[$meta_key] ?? null;
                if ($this->page_epoch === null) {
                    $this->page_epoch = (int) ($values[$this->site_page_epoch_key()] ?? 0);
                }
            } else {
                $meta = $this->cache_manager->get($this->page_cache_meta_prefix . $cache_key);
            }
            if (is_array($meta) && isset($meta['stored_at'])) {
                $stored_at = (int) $meta['stored_at'];
            }
        } catch (\Throwable $t) {}
        if ($stored_at <= 0) {
            return; // no freshness info — leave the hit untouched
        }

        $age = time() - $stored_at;
        // Pages stored before advanced-cache.php understood freshness carry no marker, so it hands
        // every request for them to WordPress. Add the marker from the stored time (NX: never
        // overwrite a real one) so fresh pages go back to the pre-boot path.
        // The marker also carries "stale now" from recache_urls() (an edit to this page or to
        // something it shows), which the stored time alone cannot tell.
        $marked_stale = false;
        try {
            if (is_string($marker) && strpos($marker, ':') !== false) {
                $marked_stale = (int) explode(':', $marker, 2)[1] < time();
            } else {
                $left = $this->page_cache_physical_ttl() - $age;
                $redis = $left > 60 ? $this->cache_manager->get_redis_connection()->get_connection() : null;
                if ($redis && $left > 60) {
                    $redis->rawCommand('SET', 'ace:1:fresh:' . $cache_key, $stored_at . ':' . ($stored_at + $this->page_cache_fresh_ttl()), 'EX', (string) $left, 'NX');
                }
            }
        } catch (\Throwable $t) {}
        if (!$marked_stale && $age < $this->page_cache_fresh_ttl() && $stored_at >= $this->get_page_epoch()) {
            return; // still fresh, and stored after the last soft purge
        }

        // Soft-expired within grace: first requester to win the lock enqueues a background refresh.
        if (!method_exists($this->cache_manager, 'add') || !$this->cache_manager->add('ace_rc:swr:' . $cache_key, 1, 45)) {
            return;
        }
        $url = $this->current_request_url();
        if ($url) {
            // The mobile copy is a different key; queue that one (see prime_fetch()).
            if (\wp_is_mobile()) {
                $url .= '#mobile';
            }
            $this->enqueue_prime_urls([$url]);
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Logger::trace('Ace-Redis-Cache: SWR background refresh queued age=' . $age . 's url=' . $url);
            }
        }
    }

    /**
     * Opportunistically process deferred queue early on any request if it lingers (e.g., cron did not fire yet).
     */
    private function maybe_process_lingering_deferred_queue() {
        if ($this->deferred_processing) return;
        $queue = $this->get_runtime_queue($this->deferred_queue_option, $this->deferred_queue_option);
        if (empty($queue)) return;
        // Check age by storing timestamp inside queue pseudo-key __ts
        $ts = isset($queue['__ts']) ? (int)$queue['__ts'] : 0;
        if (!$ts) {
            $queue['__ts'] = time();
            $this->set_runtime_queue($this->deferred_queue_option, $this->deferred_queue_option, $queue, $this->deferred_queue_ttl);
            return;
        }
        if (time() - $ts > 10) { // more than 10s waiting -> process now
            $this->run_deferred_invalidation();
        }
    }

    public function run_deferred_invalidation() {
        $queue = $this->get_runtime_queue($this->deferred_queue_option, $this->deferred_queue_option);
        // Remove timestamp marker if present
        if (isset($queue['__ts'])) { unset($queue['__ts']); }
        $taken = $this->recache_on_edit_enabled() ? $this->take_recache_posts() : [];
        if (empty($queue) && empty($taken)) return;
        $handled = array_keys($queue);
        foreach ($taken as $pid => $ops) {
            $queue[$pid] = isset($queue[$pid]) ? array_merge($queue[$pid], $ops, ['prime' => $ops['prime'] || !empty($queue[$pid]['prime'])]) : $ops;
        }
        $this->deferred_processing = true;
        // Recache on edit (#21): the edited page and every page that shows it are re-rendered in
        // the background and replace their cached copies once ready, instead of being deleted.
        $recache = $this->recache_on_edit_enabled();
        $recache_urls = [];
        $edited_urls = [];
        $prime_urls = [];
        $sitewide = !empty($queue['__sitewide']);
        $broad_done = false;
        $wiped = false;
        foreach ($queue as $pid => $ops) {
            $pid = (int)$pid; if (!$pid) continue;
            $post = get_post($pid);
            if (!$post) continue;
            if ($recache && (!empty($ops['recache']) || !empty($ops['page']) || !empty($ops['archives']))) {
                $this->purge_recorded_post_paths($pid);
                list($urls, $wide) = $this->recache_targets($post);
                if ($post->post_status === 'publish' && is_post_type_viewable($post->post_type)) {
                    $urls[] = get_permalink($post);
                    $edited_urls[] = get_permalink($post);
                }
                $recache_urls = array_merge($recache_urls, $urls);
                $sitewide = $sitewide || $wide;
                $prime = array_key_exists('prime', $ops) ? !empty($ops['prime']) : $this->recache_priming_allowed($pid);
                if ($prime) {
                    $prime_urls = array_merge($prime_urls, $urls);
                }
                // One broad purge per run, however many posts it holds (a second soft purge inside
                // the coalescing window would only schedule another one).
                if (!$broad_done && is_post_type_viewable($post->post_type)
                    && apply_filters('aceredis_broad_page_cache_purge_on_post_update', false, $pid, $post, $this->settings)) {
                    $broad_done = true;
                    $wiped = $this->recache_broad_purge($pid, $post);
                }
            } else {
                if (!empty($ops['page'])) { $this->invalidate_post_page_cache($pid, true); }
                if (!empty($ops['archives'])) { $this->maybe_invalidate_related_archive_page_cache($pid, $post); }
            }
            if (!empty($ops['transients'])) { $this->maybe_flush_post_transients($pid, $post->post_type); }
        }
        if ($recache && $sitewide) {
            // A template, part, menu or synced pattern used by one: every page is stale.
            if (!$broad_done && !$this->soft_purge_page_cache()) {
                $this->cache_manager->clear_all_cache();
                $wiped = true;
            }
            $recache_urls[] = home_url('/');
            $prime_urls[] = home_url('/');
        }
        $queued = 0;
        if ($recache && $recache_urls) {
            $recache_urls = array_values(array_unique(array_filter($recache_urls)));
            $prime_urls = array_values(array_unique(array_filter($prime_urls)));
            // After a wipe nothing is left to find, so warm the edited pages and home regardless.
            $always = $wiped ? array_intersect(array_merge($edited_urls, [home_url('/')]), $prime_urls) : [];
            // The edited pages first: they head the refresher's queue.
            $ordered = array_values(array_unique(array_merge(array_intersect($edited_urls, $recache_urls), $recache_urls)));
            $queued = $this->recache_urls($ordered, $always, array_values(array_diff($recache_urls, $prime_urls)));
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Logger::trace('Ace-Redis-Cache: recache on edit queued=' . $queued . ' sitewide=' . ($sitewide ? 1 : 0) . ' wiped=' . ($wiped ? 1 : 0));
            }
        }
        $needs_block_full = false;
        foreach ($queue as $ops) { if (!empty($ops['blocks_full'])) { $needs_block_full = true; break; } }
        if ($needs_block_full && $this->cache_manager) {
            $keys = $this->cache_manager->scan_keys('block_cache:*');
            if (!empty($keys)) {
                $this->cache_manager->delete_keys_chunked($keys, 1000);
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    Logger::trace('Ace-Redis-Cache: deferred FULL block cache purge deleted=' . count($keys));
                }
            }
        }
        // Remove only what this run handled: a save that queued a post while it worked stays.
        $left = $this->get_runtime_queue($this->deferred_queue_option, $this->deferred_queue_option);
        foreach ($handled as $k) { unset($left[$k]); }
        unset($left['__ts']);
        if ($left) {
            $this->set_runtime_queue($this->deferred_queue_option, $this->deferred_queue_option, $left, $this->deferred_queue_ttl);
        } else {
            $this->delete_runtime_queue($this->deferred_queue_option, $this->deferred_queue_option);
        }
        if ($left || $this->has_queued_recache_posts()) {
            $this->schedule_deferred_runner();
        }
        $this->deferred_processing = false;
        // Already inside this site's cron run: refresh now rather than waiting for the next tick.
        // The refresher takes its own lock, budget and load pacing.
        if ($queued && wp_doing_cron()) {
            $this->run_sitemap_prime_batch();
        }
    }
    
    /**
     * Handle transient get operations
     */
    public function get_transient($value, $transient) {
        if ($this->cache_manager->should_exclude_transient($transient)) {
            return $value; // Let WordPress handle it
        }
        
        $cache_key = 'transient:' . $transient;
        return $this->cache_manager->get($cache_key);
    }
    
    /**
     * Handle transient set operations
     */
    public function set_transient($value, $transient, $expiration) {
        if ($this->cache_manager->should_exclude_transient($transient)) {
            return $value; // Let WordPress handle it
        }
        
        $cache_key = 'transient:' . $transient;
        $this->cache_manager->set($cache_key, $value, $expiration);
        
        return $value;
    }
    
    /**
     * Handle transient delete operations
     */
    public function delete_transient($value, $transient) {
        if ($this->cache_manager->should_exclude_transient($transient)) {
            return $value; // Let WordPress handle it
        }
        
        $cache_key = 'transient:' . $transient;
        $this->cache_manager->delete($cache_key);
        
        return $value;
    }
    
    /**
     * Filter set transient operations
     */
    public function filter_set_transient($value, $transient, $expiration) {
        if ($this->cache_manager->should_exclude_transient($transient)) {
            return null; // Continue with WordPress default
        }
        
        return $this->set_transient($value, $transient, $expiration);
    }
    
    /**
     * Filter get transient operations
     */
    public function filter_get_transient($value, $transient) {
        if ($this->cache_manager->should_exclude_transient($transient)) {
            return false; // Continue with WordPress default
        }
        
        $cached = $this->get_transient($value, $transient);
        // Only short-circuit when we actually have a cached value; otherwise allow WP to proceed
        return ($cached !== null) ? $cached : false;
    }
    
    /**
     * Filter delete transient operations
     */
    public function filter_delete_transient($value, $transient) {
        if ($this->cache_manager->should_exclude_transient($transient)) {
            return null; // Continue with WordPress default
        }
        return $this->delete_transient($value, $transient);
    }

    /**
     * Site transient handlers (network-aware)
     */
    public function get_site_transient($value, $transient) {
        if ($this->cache_manager->should_exclude_transient($transient)) {
            return $value;
        }
        $cache_key = 'site_transient:' . $transient;
        return $this->cache_manager->get($cache_key);
    }

    public function set_site_transient($value, $transient, $expiration) {
        if ($this->cache_manager->should_exclude_transient($transient)) {
            return $value;
        }
        $cache_key = 'site_transient:' . $transient;
        $this->cache_manager->set($cache_key, $value, $expiration);
        return $value;
    }

    public function delete_site_transient($value, $transient) {
        if ($this->cache_manager->should_exclude_transient($transient)) {
            return $value;
        }
        $cache_key = 'site_transient:' . $transient;
        $this->cache_manager->delete($cache_key);
        return $value;
    }

    public function filter_set_site_transient($value, $transient, $expiration) {
        if ($this->cache_manager->should_exclude_transient($transient)) {
            return null;
        }
        return $this->set_site_transient($value, $transient, $expiration);
    }

    public function filter_get_site_transient($value, $transient) {
        if ($this->cache_manager->should_exclude_transient($transient)) {
            return false;
        }
        $cached = $this->get_site_transient($value, $transient);
        return ($cached !== null) ? $cached : false;
    }

    public function filter_delete_site_transient($value, $transient) {
        if ($this->cache_manager->should_exclude_transient($transient)) {
            return null;
        }
        return $this->delete_site_transient($value, $transient);
    }

    /**
     * Decide if a WP_Query should be cached (guests only), with safe exclusions
     */
    
    /**
     * Handle plugin activation
     */
    public function on_activation($network_wide = false) {
        // Ensure option exists in the active scope.
        $use_network_scope = is_multisite() && (bool) $network_wide;
        $existing = $use_network_scope ? get_site_option(ACEREDIS_SETTINGS_OPTION, null) : SettingsStore::get_settings(null);
        if ($existing === null) {
            // Build defaults (mirrors load_settings defaults)
            $defaults = [
                'host' => '127.0.0.1',
                'port' => 6379,
                'password' => '',
                'ttl' => 3600,
                'mode' => 'full',
                'enabled' => 0,
                'enable_tls' => 0,
                'enable_transient_cache' => 0,
                'enable_minification' => 0,
                'enable_compression' => 0,
                'compression_method' => 'brotli',
                'brotli_level_object' => 5,
                'brotli_level_page' => 9,
                'gzip_level_object' => 6,
                'gzip_level_page' => 6,
                'min_compress_size' => 512,
                'custom_cache_exclusions' => '',
                'custom_transient_exclusions' => '',
                'custom_content_exclusions' => '',
                'exclude_sitemaps' => 0,
                'enable_page_cache' => 1,
                'enable_object_cache' => 0,
                'ttl_page' => 3600,
                'ttl_object' => 3600,
                'enable_browser_cache_headers' => 0,
                'browser_cache_max_age' => 3600,
                'send_cache_meta_headers' => 0,
                'enable_dynamic_microcache' => 0,
                'dynamic_microcache_ttl' => 10,
            'block_cache_enabled' => 0, 'block_cache_ttl' => 43200, 'block_cache_woo' => 1, 'block_cache_query' => 1, 'block_cache_latest_posts' => 1, 'block_cache_custom' => 1, 'block_cache_logged_in' => 0,
                'enable_opcache_helpers' => 0,
                'enable_static_asset_cache' => 0,
                'static_asset_cache_ttl' => 604800,
                'enable_asset_proxy_cache' => 0,
                'asset_proxy_cache_ttl' => 604800,
                'manage_static_cache_via_htaccess' => 0,
                'prefer_existing_static_cache_headers' => 1,
            ];
            if ($use_network_scope) {
                add_site_option(ACEREDIS_SETTINGS_OPTION, $defaults);
            } else {
                SettingsStore::ensure_settings_exists($defaults);
            }
            if (!SettingsStore::is_network_mode() && function_exists('wp_cache_delete')) {
                @wp_cache_delete('notoptions', 'options');
                @wp_cache_delete(ACEREDIS_SETTINGS_OPTION, 'options');
                @wp_cache_delete('alloptions', 'options');
            }
        }
        
        // Configuration and connection checks belong to the settings screen. Activation
        // must succeed without a running Redis server and makes no new connection.

        // Reactivation: deactivating removed our drop-ins (#52), so put them back as the saved
        // settings ask. What Redis holds from before may be out of date by now, so the first
        // connection flushes this site's keys once (see OutageMarker).
        if ($existing !== null && !empty($this->settings['enabled'])) {
            try {
                $this->maybe_manage_dropin();
                $this->maybe_manage_advanced_dropin();
                OutageMarker::note();
            } catch (\Throwable $e) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    Logger::problem('Ace-Redis-Cache drop-in management error: ' . $e->getMessage());
                }
            }
        }
    }
    
    /**
     * Handle plugin deactivation
     */
    public function on_deactivation() {
        CacheWarmer::unschedule();
        try {
            // Clear all cache on deactivation (only if cache manager exists)
            if ($this->cache_manager) {
                $this->cache_manager->clear_all_cache();
            }
            
            // Close Redis connection (only if connection exists)
            if ($this->redis_connection) {
                $this->redis_connection->close_connection();
            }
        } catch (\Throwable $e) {
            // Deactivation must not fail because Redis could not be reached.
        }
    }
    
    /**
     * Handle settings updates.
     */
    public function on_settings_updated($old_value, $new_value) {
        // Reload settings.
        if (is_string($new_value)) {
            $decoded = json_decode($new_value, true);
            $this->settings = is_array($decoded) ? $decoded : [];
        } else {
            $this->settings = is_array($new_value) ? $new_value : [];
        }

        if (defined('WP_DEBUG') && WP_DEBUG) {
            $old_flag = is_array($old_value) ? ($old_value['enable_transient_cache'] ?? 'MISS') : 'NA';
            $new_flag = is_array($new_value) ? ($new_value['enable_transient_cache'] ?? 'MISS') : 'NA';
            Logger::trace('Ace-Redis-Cache: on_settings_updated old_transient=' . $old_flag . ' new_transient=' . $new_flag);
        }

        // Proactively clear any cached copy (defensive; our drop-in now bypasses but keep for other caches).
        if (!SettingsStore::is_network_mode() && function_exists('wp_cache_delete')) {
            @wp_cache_delete(ACEREDIS_SETTINGS_OPTION, 'options');
        }

        // Reinitialize components with new settings.
        $this->init_components();
        // Schedule or remove the warmer's cron to match the saved settings.
        CacheWarmer::sync((array) $this->settings);

        // Clear the cache when settings that shape cached output change. A save that only
        // touches block_cache_* settings leaves the page cache alone (a full clear on a busy
        // site is a cold-cache stampede); BlockCache retires its own entries for those.
        if ($this->cache_manager && BlockCache::settings_change_scope($old_value, $new_value) === 'full') {
            $this->cache_manager->clear_all_cache();
        }

        // Manage object-cache.php drop-in based on setting.
        try {
            $this->maybe_manage_dropin();
        } catch (\Exception $e) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Logger::problem('Ace-Redis-Cache drop-in management error: ' . $e->getMessage());
            }
        }

        try {
            $this->maybe_manage_advanced_dropin();
        } catch (\Exception $e) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Logger::problem('Ace-Redis-Cache advanced drop-in management error: ' . $e->getMessage());
            }
        }

        $this->reconcile_static_cache_rules();
    }

    /** Report a failed file update separately from the already-saved database settings. */
    public function reconcile_static_cache_rules() {
        SettingsStore::clear_file_write_error();
        try {
            if ($this->maybe_manage_static_cache_htaccess()) { return true; }
        } catch (\Throwable $e) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Logger::problem('Ace-Redis-Cache .htaccess management error: ' . $e->getMessage());
            }
        }
        $message = 'Settings were saved, but the Apache cache rules could not be updated. Your existing rules were left in place. Check file ownership and directory permissions, then save again.';
        SettingsStore::report_file_write_error($message);
        if (function_exists('add_settings_error')) {
            add_settings_error(ACEREDIS_SETTINGS_OPTION, 'aceredis_htaccess_write_failed', $message, 'error');
        }
        return false;
    }

    /**
     * Wrapper for update_site_option_aceredis_cache_settings action.
     */
    public function on_site_settings_updated($option, $value, $old_value, $network_id = null) {
        $this->on_settings_updated($old_value, $value);
    }

    private function maybe_manage_static_cache_htaccess() {
        $static_enabled = !empty($this->settings['enable_static_asset_cache']);
        $manage_htaccess = !empty($this->settings['manage_static_cache_via_htaccess']);
        $prefer_existing = !empty($this->settings['prefer_existing_static_cache_headers']);

        $htaccess_path = $this->get_site_root_htaccess_path();
        if (!$htaccess_path) {
            return true;
        }

        $ttl = isset($this->settings['static_asset_cache_ttl']) ? (int) $this->settings['static_asset_cache_ttl'] : 604800;
        if ($ttl < 86400) { $ttl = 86400; }
        if ($ttl > 31536000) { $ttl = 31536000; }

        if (!$static_enabled || !$manage_htaccess) {
            return $this->remove_managed_static_cache_block($htaccess_path);
        }

        if ($prefer_existing && $this->detect_existing_static_cache_headers($ttl)) {
            return $this->remove_managed_static_cache_block($htaccess_path);
        }

        return $this->upsert_managed_static_cache_block($htaccess_path, $ttl);
    }

    private function get_site_root_htaccess_path() {
        $site_root = rtrim(dirname(ABSPATH), '/');
        if ($site_root === '') {
            return null;
        }
        return $site_root . '/.htaccess';
    }

    private function get_managed_static_cache_block($ttl) {
        $ttl = (int) $ttl;
        return "# BEGIN Ace Redis Cache Static Assets\n"
            . "<IfModule mod_headers.c>\n"
            . "  <FilesMatch \"\\.(?:png|jpe?g|gif|webp|avif|svg|ico|css|js|mjs|woff2?|ttf|eot|otf|json|map)$\">\n"
            . "    Header set Cache-Control \"public, max-age={$ttl}, immutable\"\n"
            . "  </FilesMatch>\n"
            . "</IfModule>\n"
            . "<IfModule mod_expires.c>\n"
            . "  ExpiresActive On\n"
            . "  ExpiresByType text/css \"access plus {$ttl} seconds\"\n"
            . "  ExpiresByType text/javascript \"access plus {$ttl} seconds\"\n"
            . "  ExpiresByType application/javascript \"access plus {$ttl} seconds\"\n"
            . "  ExpiresByType application/x-javascript \"access plus {$ttl} seconds\"\n"
            . "  ExpiresByType application/json \"access plus {$ttl} seconds\"\n"
            . "  ExpiresByType application/font-woff \"access plus {$ttl} seconds\"\n"
            . "  ExpiresByType application/font-woff2 \"access plus {$ttl} seconds\"\n"
            . "  ExpiresByType font/woff \"access plus {$ttl} seconds\"\n"
            . "  ExpiresByType font/woff2 \"access plus {$ttl} seconds\"\n"
            . "  ExpiresByType image/svg+xml \"access plus {$ttl} seconds\"\n"
            . "  ExpiresByType image/png \"access plus {$ttl} seconds\"\n"
            . "  ExpiresByType image/jpeg \"access plus {$ttl} seconds\"\n"
            . "  ExpiresByType image/gif \"access plus {$ttl} seconds\"\n"
            . "  ExpiresByType image/webp \"access plus {$ttl} seconds\"\n"
            . "  ExpiresByType image/avif \"access plus {$ttl} seconds\"\n"
            . "  ExpiresByType image/x-icon \"access plus {$ttl} seconds\"\n"
            . "  ExpiresByType application/vnd.ms-fontobject \"access plus {$ttl} seconds\"\n"
            . "  ExpiresByType font/ttf \"access plus {$ttl} seconds\"\n"
            . "  ExpiresByType font/otf \"access plus {$ttl} seconds\"\n"
            . "</IfModule>\n"
            . "# END Ace Redis Cache Static Assets";
    }

    private function remove_managed_static_cache_block($htaccess_path) {
        if (!file_exists($htaccess_path) && !is_link($htaccess_path)) { return true; }
        if (!is_readable($htaccess_path) || !wp_is_writable($htaccess_path)) { return false; }
        return ManagedCacheRules::update($htaccess_path, null);
    }

    private function upsert_managed_static_cache_block($htaccess_path, $ttl) {
        if (file_exists($htaccess_path) || is_link($htaccess_path)) {
            if (!is_readable($htaccess_path) || !wp_is_writable($htaccess_path)) { return false; }
        } elseif (!is_dir(dirname($htaccess_path)) || !wp_is_writable(dirname($htaccess_path))) {
            return false;
        }
        return ManagedCacheRules::update($htaccess_path, $this->get_managed_static_cache_block($ttl));
    }

    private function detect_existing_static_cache_headers($ttl) {
        if (!function_exists('wp_remote_head')) {
            return false;
        }

        $probe_candidates = array_filter(array_unique([
            get_stylesheet_uri(),
            trailingslashit(get_template_directory_uri()) . 'style.css',
            includes_url('css/dashicons.min.css'),
        ]));

        foreach ($probe_candidates as $probe_url) {
            $response = wp_remote_head(add_query_arg('aceredis_probe', (string) time(), $probe_url), [
                'timeout' => 4,
                'redirection' => 2,
                'sslverify' => true,
            ]);

            if (is_wp_error($response)) {
                continue;
            }

            $cache_control = wp_remote_retrieve_header($response, 'cache-control');
            if (!is_string($cache_control) || $cache_control === '') {
                continue;
            }

            if (strpos(strtolower($cache_control), 'immutable') !== false) {
                return true;
            }

            if (preg_match('/max-age=(\d+)/i', $cache_control, $m)) {
                return ((int) $m[1]) >= (int) $ttl;
            }
        }

        return false;
    }

    /**
     * Deploy or remove object-cache.php drop-in in WP_CONTENT_DIR based on settings
     */
    public function upgrade_managed_dropins() {
        if (!current_user_can(SettingsStore::is_network_mode() ? 'manage_network_options' : 'manage_options')) return;
        if (SettingsStore::get('aceredis_dropin_version') === ACEREDIS_CACHE_VERSION) return;
        $ok = DropinManager::refresh_existing($this->plugin_path, WP_CONTENT_DIR);
        // A version-only update preserves installed state even if old saved flags drifted.
        // Failed writes are retried on the next administrator request.
        if ($ok) SettingsStore::update('aceredis_dropin_version', ACEREDIS_CACHE_VERSION);
    }

    /**
     * The plugin's files changed version (an update, or a deploy that replaced them) but the
     * drop-ins in wp-content are still the previous version's. Refresh the ones that are ours
     * on the first request of any kind, WP-CLI included: a site updated by a deploy may not
     * see an administrator in wp-admin for days, and until 0.10.6 that was the only trigger.
     * Never installs a missing drop-in and never touches one that belongs to something else.
     * A failed write waits ten minutes before the next attempt.
     */
    public function upgrade_dropins_after_update() {
        if (!defined('ACEREDIS_CACHE_VERSION') || SettingsStore::get('aceredis_dropin_version') === ACEREDIS_CACHE_VERSION) {
            return;
        }
        if (get_transient('aceredis_dropin_upgrade_wait')) {
            return;
        }
        // One request does the work; the others carry on with the drop-ins they have.
        set_transient('aceredis_dropin_upgrade_wait', 1, MINUTE_IN_SECONDS);
        if (DropinManager::refresh_existing($this->plugin_path, WP_CONTENT_DIR)) {
            SettingsStore::update('aceredis_dropin_version', ACEREDIS_CACHE_VERSION);
            delete_transient('aceredis_dropin_upgrade_wait');
        } else {
            set_transient('aceredis_dropin_upgrade_wait', 1, 10 * MINUTE_IN_SECONDS);
        }
    }

    private function maybe_manage_dropin() {
        $enabled = (bool)($this->settings['enable_object_cache_dropin'] ?? 0);
        $ok = DropinManager::manage($this->plugin_path . '/assets/dropins/object-cache.php', WP_CONTENT_DIR . '/object-cache.php', 'Ace Redis Cache Drop-In', $enabled);
        if ($ok) delete_transient('aceredis_dropin_error');
        else set_transient('aceredis_dropin_error', 'The object-cache.php file could not be updated. Check directory permissions and remove another cache plugin through its own settings first. Symlinks and foreign drop-ins are preserved.', DAY_IN_SECONDS);
        return $ok;
    }

    /**
     * Show an admin notice when object-cache.php deployment failed, so a non-writable
     * wp-content (the object cache silently never activating) is visible to admins.
     */
    public function show_dropin_error_notice() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $msg = get_transient('aceredis_dropin_error');
        if (!$msg) {
            return;
        }
        echo '<div class="notice notice-error"><p><strong>Ace Redis Cache:</strong> '
            . esc_html($msg)
            . ' Until this is resolved the persistent object cache is inactive and caches fall back to the database.</p></div>';
    }

    /**
     * Deploy or remove advanced-cache.php in WP_CONTENT_DIR based on page-cache setting.
     */
    private function maybe_manage_advanced_dropin() {
        $enabled = !empty($this->settings['enable_page_cache']);
        return DropinManager::manage($this->plugin_path . '/assets/dropins/advanced-cache.php', WP_CONTENT_DIR . '/advanced-cache.php', 'Ace Redis Cache advanced-cache drop-in', $enabled);
    }

    /**
     * pre_update_option filter to log and preserve transient flag if being unintentionally cleared.
     * @param mixed $new_value Proposed new option value
     * @param mixed $old_value Existing value
     * @return mixed Filtered value
     */
    public function pre_update_settings_trace($new_value, $old_value) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            $old_flag = is_array($old_value) ? ($old_value['enable_transient_cache'] ?? 'MISS') : 'NA';
            $incoming_flag = is_array($new_value) ? ($new_value['enable_transient_cache'] ?? 'MISS') : 'NA';
            Logger::trace('Ace-Redis-Cache: pre_update_settings incoming_transient=' . $incoming_flag . ' old_transient=' . $old_flag);
        }
        if (is_array($new_value)) {
            $this->debug_pre_update_transient_early = $new_value['enable_transient_cache'] ?? null;
        } else {
            $this->debug_pre_update_transient_early = null;
        }
        // If old had transient=1 and new array omits the key entirely, preserve it (defensive)
        if (is_array($old_value) && is_array($new_value)) {
            if (!array_key_exists('enable_transient_cache', $new_value) && !empty($old_value['enable_transient_cache'])) {
                $new_value['enable_transient_cache'] = 1;
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    Logger::trace('Ace-Redis-Cache: pre_update_settings preserved missing transient=1');
                }
            }
        }
        return $new_value;
    }

    /**
     * Wrapper for pre_update_site_option_aceredis_cache_settings filter.
     */
    public function pre_update_site_settings_trace($new_value, $old_value, $option = null) {
        return $this->pre_update_settings_trace($new_value, $old_value);
    }

    /**
     * Late pre_update hook to see if another filter changed transient flag after our early trace.
     */
    public function pre_update_settings_trace_late($new_value, $old_value) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            $late_flag = is_array($new_value) ? ($new_value['enable_transient_cache'] ?? 'MISS') : 'NA';
            $old_flag = is_array($old_value) ? ($old_value['enable_transient_cache'] ?? 'MISS') : 'NA';
            Logger::trace('Ace-Redis-Cache: pre_update_settings_late transient=' . $late_flag . ' old=' . $old_flag . ' early=' . var_export($this->debug_pre_update_transient_early, true)); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Diagnostic trace that only runs when WP_DEBUG is on.
        }
        // If early wanted 1 but late now 0, force it back to 1 and log backtrace
        if ($this->debug_pre_update_transient_early === 1 && is_array($new_value)) {
            $late_flag = $new_value['enable_transient_cache'] ?? 0;
            if ((int)$late_flag === 0) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 15); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Diagnostic trace that only runs when WP_DEBUG is on.
                    // sanitize backtrace to function/class only
                    $simple = [];
                    foreach ($bt as $frame) {
                        $f = ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '');
                        if ($f) { $simple[] = $f; }
                    }
                    Logger::problem('Ace-Redis-Cache: transient flag overridden to 0 by another filter - restoring to 1. Backtrace: ' . implode(' <= ', $simple));
                }
                $new_value['enable_transient_cache'] = 1;
            }
        }
        return $new_value;
    }

    /**
     * Trace reads of the option to detect if value flips after save due to external actor.
     * @param mixed $value
     * @return mixed
     */
    public function trace_option_read($value) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            if (is_array($value)) {
                $flag = $value['enable_transient_cache'] ?? 'MISS';
            } else {
                $flag = 'NA';
            }
            if ((int)$flag === 0) {
                $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Diagnostic trace that only runs when WP_DEBUG is on.
                $simple = [];
                foreach ($bt as $frame) {
                    $f = ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '');
                    if ($f && stripos($f, 'trace_option_read') === false) { $simple[] = $f; }
                }
                Logger::trace('Ace-Redis-Cache: option read transient=0 (trace_option_read) stack=' . implode(' <= ', $simple));
            } else {
                Logger::trace('Ace-Redis-Cache: option read transient=' . $flag . ' (trace_option_read)');
            }
        }
        return $value;
    }
    
    /**
     * Get plugin version
     *
     * @return string Plugin version
     */
    public function get_version() {
        return $this->plugin_version;
    }
    
    /**
     * Get plugin URL
     *
     * @return string Plugin URL
     */
    public function get_plugin_url() {
        return $this->plugin_url;
    }
    
    /**
     * Get plugin path
     *
     * @return string Plugin path
     */
    public function get_plugin_path() {
        return $this->plugin_path;
    }
    
    /**
     * Get settings
     *
     * @return array Plugin settings
     */
    public function get_settings() {
        return $this->settings;
    }
    
    /**
     * Get cache manager instance
     *
     * @return CacheManager Cache manager instance
     */
    public function get_cache_manager() {
        return $this->cache_manager;
    }
    
    /**
     * Get Redis connection instance
     *
     * @return RedisConnection Redis connection instance
     */
    public function get_redis_connection() {
        return $this->redis_connection;
    }

    public function maybe_serve_asset_proxy_request() {
        $asset = isset($_GET['aceredis_asset']) && is_string($_GET['aceredis_asset']) ? sanitize_text_field(wp_unslash($_GET['aceredis_asset'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only asset redirect to a same-origin address; nothing is changed, so a nonce does not apply.
        if ($asset === '') {
            return;
        }

        $redirect_target = $this->normalize_same_origin_asset_url($asset);
        if (!$redirect_target) {
            status_header(404);
            exit;
        }

        wp_safe_redirect($redirect_target, 302);
        exit;
    }

    /**
     * Add loading="lazy" + decoding="async" to <img> tags that declare neither, skipping
     * the first few images (likely above the fold — a lazy hero hurts LCP). Runs once at
     * page-cache STORE time, so the cached copy carries the attributes at zero per-request
     * cost. Images that already set loading= (e.g. eager heroes) are left untouched.
     * Toggle: optimize_lazy_images (default on).
     */
    private function inject_lazy_loading($content) {
        if (empty($this->settings['optimize_lazy_images']) || !is_string($content) || $content === '') {
            return $content;
        }
        $skip = (int) apply_filters('aceredis_lazy_skip_first', 3);
        // Never lazy a product's primary visuals: WooCommerce single/gallery images and
        // cover backgrounds sit above the fold, and lazying them bypasses the browser's
        // preload scanner — they visibly pop in late (worst on high-latency connections).
        $exclude = (string) apply_filters(
            'aceredis_lazy_exclude_pattern',
            'woocommerce_single|woocommerce-product-gallery|wp-post-image|wp-block-cover__image|custom-logo|attachment-shop_single'
        );
        $seen = 0;
        return (string) preg_replace_callback('/<img\b[^>]*>/i', function ($m) use (&$seen, $skip, $exclude) {
            $tag = $m[0];
            $seen++;
            if ($seen <= $skip || false !== stripos($tag, 'loading=')) {
                return $tag;
            }
            if ('' !== $exclude && preg_match('/class="[^"]*(?:' . $exclude . ')/i', $tag)) {
                return $tag;
            }
            $add = ' loading="lazy"' . (false === stripos($tag, 'decoding=') ? ' decoding="async"' : '');
            return preg_replace('/<img\b/i', '<img' . $add, $tag, 1);
        }, $content);
    }

    private function rewrite_image_urls_for_cache_busting($content) {
        if (empty($this->settings['enable_static_asset_cache']) || !is_string($content) || $content === '') {
            return $content;
        }

        if (!preg_match('/\.(?:png|jpe?g|gif|webp|avif|svg|ico)(?:\?(?:[^"\'\s>]+))?/i', $content)) {
            return $content;
        }

        $content = preg_replace_callback('/\b(src|href)=(["\'])([^"\']+)\2/i', function ($matches) {
            $versioned = $this->build_image_cache_busted_url($matches[3]);
            if ($versioned === null) {
                return $matches[0];
            }
            return $matches[1] . '=' . $matches[2] . esc_url($versioned) . $matches[2];
        }, $content);

        $content = preg_replace_callback('/\bsrcset=(["\'])([^"\']+)\1/i', function ($matches) {
            $entries = array_map('trim', explode(',', $matches[2]));
            $rewritten = [];
            foreach ($entries as $entry) {
                if ($entry === '') {
                    continue;
                }
                $parts = preg_split('/\s+/', $entry, 2);
                $url = $parts[0] ?? '';
                $descriptor = $parts[1] ?? '';
                $versioned = $this->build_image_cache_busted_url($url);
                $rewritten[] = ($versioned ?: $url) . ($descriptor !== '' ? ' ' . $descriptor : '');
            }
            return 'srcset=' . $matches[1] . implode(', ', $rewritten) . $matches[1];
        }, $content);

        return $content;
    }

    private function build_image_cache_busted_url($url) {
        if (!is_string($url) || $url === '' || StringHelper::starts_with($url, 'data:')) {
            return null;
        }

        $resolved = $this->resolve_asset_proxy_file($url);
        if (!$resolved) {
            return null;
        }

        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        if ($path === '' || !preg_match('/\.(?:png|jpe?g|gif|webp|avif|svg|ico)$/i', $path)) {
            return null;
        }

        $versioned = $this->append_static_asset_version($url);
        return is_string($versioned) && $versioned !== '' ? $versioned : null;
    }

    private function normalize_same_origin_asset_url($asset) {
        $asset = trim(rawurldecode($asset));
        if ($asset === '') {
            return null;
        }

        static $home_host_cache = null;
        if ($home_host_cache === null) {
            $home_host_cache = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
        }
        $home_host = $home_host_cache;
        $path = (string) wp_parse_url($asset, PHP_URL_PATH);
        if ($path === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $asset)) {
            $asset_host = (string) wp_parse_url($asset, PHP_URL_HOST);
            if ($asset_host === '' || strcasecmp($asset_host, $home_host) !== 0) {
                return null;
            }
            return $asset;
        }

        if (!StringHelper::starts_with($asset, '/')) {
            return null;
        }

        return home_url($asset);
    }

    private function resolve_asset_proxy_file($asset) {
        $asset = rawurldecode(trim($asset));
        $path = (string) wp_parse_url($asset, PHP_URL_PATH);
        if ($path === '') {
            return null;
        }

        // Per-request cache: realpath/is_file/filemtime are expensive; same URL is often queried multiple times.
        static $resolve_cache = [];
        if (array_key_exists($asset, $resolve_cache)) {
            return $resolve_cache[$asset];
        }

        static $home_host_cache = null;
        if ($home_host_cache === null) {
            $home_host_cache = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
        }
        $home_host = $home_host_cache;

        if (preg_match('#^https?://#i', $asset)) {
            $asset_host = (string) wp_parse_url($asset, PHP_URL_HOST);
            if ($asset_host === '' || strcasecmp($asset_host, $home_host) !== 0) {
                return $resolve_cache[$asset] = null;
            }
        }

        if (!preg_match('/\.(?:png|jpe?g|gif|webp|avif|svg|woff2?|ttf|eot|otf|ico)$/i', $path)) {
            return $resolve_cache[$asset] = null;
        }

        static $root_cache = null, $core_cache = null;
        if ($root_cache === null) {
            $root_cache = rtrim(dirname(ABSPATH), '/');
            $core_cache = rtrim(ABSPATH, '/');
        }
        $root = $root_cache;
        $core = $core_cache;
        $candidates = [];

        if (StringHelper::starts_with($path, '/assets/') || StringHelper::starts_with($path, '/core/')) {
            $candidates[] = $root . $path;
        }
        if (StringHelper::starts_with($path, '/wp-includes/') || StringHelper::starts_with($path, '/wp-admin/') || StringHelper::starts_with($path, '/wp-content/')) {
            $candidates[] = $core . $path;
        }
        $candidates[] = $root . $path;

        foreach (array_unique($candidates) as $candidate) {
            $real = realpath($candidate);
            if ($real && is_file($real) && (StringHelper::starts_with($real, $root . '/') || $real === $root)) {
                $mime = $this->get_asset_proxy_mime_type($real);
                return $resolve_cache[$asset] = [
                    'file' => $real,
                    'mime' => $mime,
                ];
            }
        }

        return $resolve_cache[$asset] = null;
    }

    private function get_asset_proxy_mime_type($file) {
        $ext = strtolower((string) pathinfo($file, PATHINFO_EXTENSION));
        $map = [
            'css' => 'text/css',
            'js' => 'application/javascript',
            'mjs' => 'application/javascript',
            'json' => 'application/json',
            'map' => 'application/json',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'avif' => 'image/avif',
            'svg' => 'image/svg+xml',
            'ico' => 'image/x-icon',
            'woff' => 'font/woff',
            'woff2' => 'font/woff2',
            'ttf' => 'font/ttf',
            'otf' => 'font/otf',
            'eot' => 'application/vnd.ms-fontobject',
        ];

        if (isset($map[$ext])) {
            return $map[$ext];
        }

        $ft = wp_check_filetype($file);
        if (!empty($ft['type'])) {
            return $ft['type'];
        }

        return 'application/octet-stream';
    }

    /**
     * Add long-lived Cache-Control headers to static assets when enabled.
     * @param array $headers
     * @return array
     */
    public function set_static_cache_headers($headers) {
        if (empty($this->settings['enable_static_asset_cache'])) { return $headers; }
        // Avoid altering login, admin ajax endpoints, REST
        if ($this->is_admin_auth_or_system_request()) { return $headers; }
        $uri = $_SERVER['REQUEST_URI'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only matched against fixed patterns to decide which response headers apply; never stored or output.
        if ($uri === '') { return $headers; }
        if (preg_match('#/(wp-admin/load-(?:styles|scripts)\.php|wp-login\.php)#i', $uri)) {
            return $headers;
        }
        $path = wp_parse_url($uri, PHP_URL_PATH);
        if (!$path) { return $headers; }
        // Match common static file extensions (allow .gz/.br suffixes)
        if (!preg_match('/\.(?:png|jpe?g|gif|webp|avif|svg|css|js|mjs|woff2?|ttf|eot|otf|ico|json|map)(?:\.(?:gz|br))?$/i', $path)) {
            return $headers;
        }
        $ttl = isset($this->settings['static_asset_cache_ttl']) ? (int)$this->settings['static_asset_cache_ttl'] : 604800;
        if ($ttl < 86400) { $ttl = 86400; }
        if ($ttl > 31536000) { $ttl = 31536000; }
        $headers['Cache-Control'] = 'public, max-age=' . $ttl . ', immutable';
        $headers['Expires'] = gmdate('D, d M Y H:i:s', time() + $ttl) . ' GMT';
        return $headers;
    }

    public function version_attachment_url($url, $attachment_id) {
        if (empty($this->settings['enable_static_asset_cache']) || $this->is_admin_auth_or_system_request()) {
            return $url;
        }
        return $this->append_static_asset_version($url);
    }

    public function version_attachment_image_attributes($attr, $attachment, $size) {
        if (empty($this->settings['enable_static_asset_cache']) || !is_array($attr) || $this->is_admin_auth_or_system_request()) {
            return $attr;
        }

        if (!empty($attr['src'])) {
            $attr['src'] = $this->append_static_asset_version($attr['src']);
        }

        if (!empty($attr['srcset']) && is_string($attr['srcset'])) {
            $entries = array_map('trim', explode(',', $attr['srcset']));
            $rebuilt = [];
            foreach ($entries as $entry) {
                if ($entry === '') {
                    continue;
                }
                $parts = preg_split('/\s+/', $entry, 2);
                $candidate_url = $parts[0] ?? '';
                $descriptor = $parts[1] ?? '';
                $candidate_url = $this->append_static_asset_version($candidate_url);
                $rebuilt[] = $candidate_url . ($descriptor !== '' ? ' ' . $descriptor : '');
            }

            if (!empty($rebuilt)) {
                $attr['srcset'] = implode(', ', $rebuilt);
            }
        }

        return $attr;
    }

    public function version_attachment_image_src($image, $attachment_id, $size, $icon) {
        if (empty($this->settings['enable_static_asset_cache']) || !is_array($image) || empty($image[0]) || $this->is_admin_auth_or_system_request()) {
            return $image;
        }

        $image[0] = $this->append_static_asset_version($image[0]);
        return $image;
    }

    public function version_post_thumbnail_url($url, $post, $size) {
        if (empty($this->settings['enable_static_asset_cache']) || $this->is_admin_auth_or_system_request()) {
            return $url;
        }
        return $this->append_static_asset_version($url);
    }

    public function version_image_srcset_sources($sources, $size_array, $image_src, $image_meta, $attachment_id) {
        if (empty($this->settings['enable_static_asset_cache']) || !is_array($sources) || $this->is_admin_auth_or_system_request()) {
            return $sources;
        }

        foreach ($sources as $width => $source) {
            if (empty($source['url']) || !is_string($source['url'])) {
                continue;
            }
            $sources[$width]['url'] = $this->append_static_asset_version($source['url']);
        }

        return $sources;
    }

    public function version_avatar_url($url, $id_or_email, $args) {
        if (empty($this->settings['enable_static_asset_cache']) || $this->is_admin_auth_or_system_request()) {
            return $url;
        }
        return $this->append_static_asset_version($url);
    }

    public function version_enqueued_asset_url($src, $handle) {
        if (empty($this->settings['enable_static_asset_cache']) || !is_string($src) || $src === '') {
            return $src;
        }

        // Never rewrite admin/auth/system asset URLs.
        if ($this->is_admin_auth_or_system_request()) {
            return $src;
        }

        return $this->append_static_asset_version($src);
    }

    private function append_static_asset_version($url) {
        if (!is_string($url) || $url === '' || StringHelper::starts_with($url, 'data:')) {
            return $url;
        }

        // Per-request cache: the same asset URL is versioned many times per page (src, srcset, thumbnails, etc.)
        static $version_cache = [];
        if (isset($version_cache[$url])) {
            return $version_cache[$url];
        }

        $resolved = $this->resolve_asset_proxy_file($url);
        if (!$resolved || empty($resolved['file']) || !is_file($resolved['file'])) {
            return $version_cache[$url] = $url;
        }

        $mtime = @filemtime($resolved['file']);
        if (!$mtime) {
            return $version_cache[$url] = $url;
        }

        $base = remove_query_arg('acev', $url);
        return $version_cache[$url] = add_query_arg('acev', (string) $mtime, $base);
    }

    /**
     * Prime critical options immediately after permalink structure changes
     */
    public function prime_critical_options_after_permalink_change() {
        $this->prime_critical_options_now();
    }

    /**
     * Prime critical options immediately after rewrite rules are flushed
     */
    public function prime_critical_options_after_rewrite_flush() {
        $this->prime_critical_options_now();
    }

    /**
     * Prime critical options immediately to Redis cache
     */
    private function prime_critical_options_now() {
        global $wp_object_cache;
        if ($wp_object_cache && method_exists($wp_object_cache, 'prime_set')) {
            $wp_object_cache->prime_set('rewrite_rules', get_option('rewrite_rules'), 'options');
            $wp_object_cache->prime_set('permalink_structure', get_option('permalink_structure'), 'options');
            $wp_object_cache->prime_set('alloptions', wp_load_alloptions(), 'options');
            
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Logger::trace('Ace-Redis-Cache: Primed critical options after permalink/rewrite change');
            }
        }
    }

    /**
     * Guard canonical redirects to prevent users being sent to draft URLs
     * 
     * @param string $redirect_url The redirect URL
     * @param string $requested_url The requested URL 
     * @return string|false Modified redirect URL or false to prevent redirect
     */
    public function guard_canonical_redirect($redirect_url, $requested_url) {
        // If no redirect is happening, do nothing
        if (!$redirect_url || $redirect_url === $requested_url) {
            return $redirect_url;
        }

        // Check if redirect destination is a numeric ?p=ID URL (could be draft)
        $parsed_redirect = wp_parse_url($redirect_url);
        if (isset($parsed_redirect['query'])) {
            parse_str($parsed_redirect['query'], $query_params);
            if (isset($query_params['p']) && is_numeric($query_params['p'])) {
                $post_id = intval($query_params['p']);
                $post = get_post($post_id);
                
                // If post exists but is not published, prevent redirect
                if ($post && $post->post_status !== 'publish') {
                    if (defined('WP_DEBUG') && WP_DEBUG) {
                        Logger::problem("Ace-Redis-Cache: Blocked canonical redirect to draft/private post ID {$post_id}");
                    }
                    return false;
                }
            }
        }

        // Check if redirect is from an old slug to current slug
        // If the requested URL contains a different slug than current, it might be outdated
        $current_url_parts = wp_parse_url($requested_url);
        $redirect_url_parts = wp_parse_url($redirect_url);
        
        if (isset($current_url_parts['path']) && isset($redirect_url_parts['path'])) {
            $current_path = trim($current_url_parts['path'], '/');
            $redirect_path = trim($redirect_url_parts['path'], '/');
            
            // If paths are different, this might be an old slug redirect
            if ($current_path !== $redirect_path) {
                // Try to find post by the requested path to check its status
                $post_id = url_to_postid($requested_url);
                if ($post_id > 0) {
                    $post = get_post($post_id);
                    if ($post && $post->post_status !== 'publish') {
                        if (defined('WP_DEBUG') && WP_DEBUG) {
                            Logger::problem("Ace-Redis-Cache: Blocked canonical redirect from old slug to non-published post ID {$post_id}");
                        }
                        return false;
                    }
                }
            }
        }

        return $redirect_url;
    }

    /**
     * Track transient set operations when external object cache is active
     * This helps maintain invalidation tracking even when we're not intercepting transients directly
     * 
     * @param mixed $data The cached data
     * @param string $key Cache key
     * @param string $group Cache group
     * @param int $expire Expiration time
     * @param object $cache The cache object
     */
    public function track_transient_set_for_invalidation($data, $key, $group, $expire, $cache) {
        // Only track transient groups
        if (!in_array($group, ['transient', 'site-transient'])) {
            return;
        }

        // Store reference for potential future invalidation
        // This could be used to maintain a mapping of transients for targeted deletion
        if (defined('WP_DEBUG') && WP_DEBUG) {
            Logger::trace("Ace-Redis-Cache: Tracked transient set - key: {$key}, group: {$group}");
        }
        
        // Potential enhancement: maintain a registry of active transients
        // $registry = get_option('aceredis_cache_transient_registry', []);
        // $registry["{$group}:{$key}"] = time();
        // update_option('aceredis_cache_transient_registry', $registry, false);
    }

    /**
     * Track transient delete operations when external object cache is active
     * 
     * @param string $key Cache key
     * @param string $group Cache group
     */
    public function track_transient_delete_for_invalidation($key, $group) {
        // Only track transient groups
        if (!in_array($group, ['transient', 'site-transient'])) {
            return;
        }

        if (defined('WP_DEBUG') && WP_DEBUG) {
            Logger::trace("Ace-Redis-Cache: Tracked transient delete - key: {$key}, group: {$group}");
        }
        
        // Potential enhancement: remove from registry
        // $registry = get_option('aceredis_cache_transient_registry', []);
        // unset($registry["{$group}:{$key}"]);
        // update_option('aceredis_cache_transient_registry', $registry, false);
    }

    /**
     * Check if current request is in an admin context that should skip expensive operations
     * 
     * @return bool True if in admin context that should skip expensive operations
     */
    private function is_admin_context() {
        // Always skip for admin pages, AJAX requests, REST API, and CLI
        if (is_admin() || wp_doing_ajax() || $this->is_rest_request() || (defined('WP_CLI') && WP_CLI)) {
            return true;
        }
        
        // Skip for logged-in users performing admin-like actions
        if (is_user_logged_in()) {
            // Skip for users with edit capabilities during content operations
            if (current_user_can('edit_posts') || current_user_can('edit_pages')) {
                return true;
            }
        }
        
        // Skip for specific admin-related query variables
        if (isset($_REQUEST['action']) || isset($_REQUEST['preview']) || isset($_REQUEST['customize_changeset_uuid'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check of which kind of request this is; the action itself is verified by whoever handles it, nothing is changed here.
            return true;
        }
        
        return false;
    }
    
    /**
     * Check if transient flush should be forced even in admin contexts
     * 
     * @return bool True if flush should be forced
     */
    private function should_force_transient_flush() {
        // Force flush when explicitly requested
        if (defined('ACEREDIS_FORCE_TRANSIENT_FLUSH') && ACEREDIS_FORCE_TRANSIENT_FLUSH) {
            return true;
        }
        
        // Force flush for specific high-impact scenarios
        $force_scenarios = [
            'publish',    // Publishing posts
            'future',     // Scheduling posts
            'trash',      // Trashing posts
            'delete'      // Deleting posts
        ];
        
        $current_action = $_REQUEST['action'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only: only compared with a fixed list of action names, never stored or output; the action itself is verified by whoever handles it.
        if (in_array($current_action, $force_scenarios)) {
            return true;
        }
        
        // Allow filtering for custom scenarios
        return apply_filters('aceredis_force_transient_flush', false, $_REQUEST); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check of which kind of request this is; the action itself is verified by whoever handles it, nothing is changed here.
    }

    /**
     * Lightweight alternative for transient cleanup in admin contexts
     * Targets only the most critical transient patterns without expensive SCAN operations
     * 
     * @param int $post_id Post ID
     * @param string $post_type Post type
     * @return int Number of keys deleted
     */
    private function lightweight_transient_cleanup($post_id, $post_type) {
        if (empty($this->settings['enable_transient_cache']) || !$this->cache_manager) return 0;
        
        $post_id = (int)$post_id;
        if ($post_id <= 0) return 0;
        
        // Only target the most critical, high-impact transient keys
        $critical_patterns = [
            'transient:post_link_' . $post_id,
            'transient:get_permalink_' . $post_id,
            'transient:wpseo_permalink_slug_' . $post_id,
            'transient:rank_math_permalink_' . $post_id,
        ];
        
        $critical_patterns = apply_filters('aceredis_critical_transient_patterns', $critical_patterns, $post_id, $post_type);
        
        $deleted = 0;
        foreach ($critical_patterns as $key) {
            if ($this->cache_manager->delete_key($key)) {
                $deleted++;
            }
        }
        
        if ($deleted > 0 && defined('WP_DEBUG') && WP_DEBUG) {
            Logger::trace(sprintf('Ace-Redis-Cache: lightweight cleanup deleted %d critical transients for post_id=%d', $deleted, $post_id));
        }
        
        return $deleted;
    }
}
