<?php
/**
 * Admin AJAX Class
 * 
 * Handles AJAX requests from the admin interface for status checks,
 * cache operations, and diagnostics.
 *
 * @package AceMedia\RedisCache
 * @since 0.5.0
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

class AdminAjax {
    private function get_manage_capability() {
        return SettingsStore::is_network_mode() ? 'manage_network_options' : 'manage_options';
    }

    
    private $redis_connection;
    private $cache_manager;
    private $diagnostics;
    private $settings;
    
    /**
     * Constructor
     *
     * @param RedisConnection $redis_connection Redis connection instance
     * @param CacheManager $cache_manager Cache manager instance
     * @param Diagnostics $diagnostics Diagnostics instance
     * @param array $settings Plugin settings
     */
    public function __construct($redis_connection, $cache_manager, $diagnostics, $settings) {
        $this->redis_connection = $redis_connection;
        $this->cache_manager = $cache_manager;
        $this->diagnostics = $diagnostics;
        $this->settings = $settings;
    }
    
    /**
     * Setup AJAX hooks
     */
    public function setup_hooks() {
        add_action('wp_ajax_aceredis_cache_status', [$this, 'handle_status_request']);
        add_action('wp_ajax_aceredis_cache_flush', [$this, 'handle_flush_request']);
        add_action('wp_ajax_aceredis_cache_flush_blocks', [$this, 'handle_flush_blocks_request']);
        add_action('wp_ajax_aceredis_cache_test_write', [$this, 'handle_test_write_request']);
        add_action('wp_ajax_aceredis_cache_diagnostics', [$this, 'handle_diagnostics_request']);
        add_action('wp_ajax_aceredis_cache_metrics', [$this, 'handle_metrics_request']);
        add_action('wp_ajax_aceredis_cache_save_settings', [$this, 'handle_save_settings']);
        add_action('wp_ajax_aceredis_dismiss_notice', [$this, 'handle_dismiss_notice']);
        add_action('wp_ajax_aceredis_toggle_autosave', [$this, 'handle_toggle_autosave']);
    }
    
    /**
     * Send JSON response with error handling
     *
     * @param mixed $data Response data
     * @param bool $success Success status
     */
    private function send_response($data, $success = true) {
        if ($success) {
            wp_send_json_success($data);
        } else {
            wp_send_json_error($data);
        }
    }
    
    /**
     * Handle Redis status request
     */
    public function handle_status_request() {
        if (!wp_verify_nonce((isset($_POST['nonce']) && is_string($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : ''), 'aceredis_admin_nonce') || !current_user_can($this->get_manage_capability())) {
            $this->send_response('Unauthorized', false);
            return;
        }
        
        // Check if cache is enabled before attempting connection
        if (empty($this->settings['enabled']) || !$this->redis_connection || !$this->cache_manager) {
            $this->send_response([
                'status' => 'Cache is disabled',
                'connected' => false,
                'size' => 0,
                'size_kb' => 0,
                'debug_info' => null
            ]);
            return;
        }
        
        try {
            $status = $this->redis_connection->get_status();
            $cache_stats = $this->cache_manager->get_cache_stats();
            
            $response = [
                'status' => $status['connected'] ? 'Connected successfully' : $status['error'],
                'connected' => $status['connected'],
                'size' => $cache_stats['total_keys'],
                'size_kb' => round($cache_stats['memory_usage'] / 1024, 2),
                'debug_info' => $status['connected'] ? 
                    sprintf('Redis v%s, %s clients, %s uptime', 
                        $status['version'] ?? 'Unknown',
                        $status['connected_clients'] ?? 'N/A',
                        $this->format_uptime($status['uptime'] ?? 0)
                    ) : null
            ];
            
            $this->send_response($response);
            
        } catch (\Exception $e) {
            $this->send_response([
                'status' => 'Connection error: ' . $e->getMessage(),
                'connected' => false,
                'size' => 0,
                'size_kb' => 0
            ], false);
        }
    }
    
    /**
     * Handle cache flush request
     */
    public function handle_flush_request() {
        if (!wp_verify_nonce((isset($_POST['nonce']) && is_string($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : ''), 'aceredis_admin_nonce') || !current_user_can($this->get_manage_capability())) {
            $this->send_response('Unauthorized', false);
            return;
        }
        
        // Check if cache is enabled before attempting flush
        if (empty($this->settings['enabled']) || !$this->cache_manager) {
            $this->send_response([
                'message' => 'Cache is disabled, nothing to flush',
                'cleared' => 0
            ]);
            return;
        }
        
        try {
            $result = $this->cache_manager->clear_all_cache();
            $this->send_response($result);
            
        } catch (\Exception $e) {
            $this->send_response([
                'message' => 'Failed to clear cache: ' . $e->getMessage(),
                'cleared' => 0
            ], false);
        }
    }
    
    /**
     * Handle block cache flush request
     */
    public function handle_flush_blocks_request() {
        if (!wp_verify_nonce((isset($_POST['nonce']) && is_string($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : ''), 'aceredis_admin_nonce') || !current_user_can($this->get_manage_capability())) {
            $this->send_response('Unauthorized', false);
            return;
        }
        
        // Check if cache is enabled before attempting flush
        if (empty($this->settings['enabled']) || !$this->cache_manager) {
            $this->send_response([
                'message' => 'Cache is disabled, nothing to flush',
                'cleared' => 0
            ]);
            return;
        }
        
        try {
            $result = $this->cache_manager->clear_block_cache();
            $this->send_response($result);
            
        } catch (\Exception $e) {
            $this->send_response([
                'message' => 'Failed to clear block cache: ' . $e->getMessage(),
                'cleared' => 0
            ], false);
        }
    }
    
    /**
     * Handle Redis write test request
     */
    public function handle_test_write_request() {
        if (!wp_verify_nonce((isset($_POST['nonce']) && is_string($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : ''), 'aceredis_admin_nonce') || !current_user_can($this->get_manage_capability())) {
            $this->send_response('Unauthorized', false);
            return;
        }
        
        // Check if cache is enabled before attempting test
        if (empty($this->settings['enabled']) || !$this->redis_connection) {
            $this->send_response([
                'success' => false,
                'message' => 'Cache is disabled, cannot test Redis operations'
            ], false);
            return;
        }
        
        try {
            $result = $this->redis_connection->test_operations();
            
            if ($result['success']) {
                $this->send_response($result);
            } else {
                $this->send_response($result['error'], false);
            }
            
        } catch (\Exception $e) {
            $this->send_response('Test failed: ' . $e->getMessage(), false);
        }
    }
    
    /**
     * Handle diagnostics request
     */
    public function handle_diagnostics_request() {
        if (!wp_verify_nonce((isset($_POST['nonce']) && is_string($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : ''), 'aceredis_admin_nonce') || !current_user_can($this->get_manage_capability())) {
            $this->send_response('Unauthorized', false);
            return;
        }
        
        try {
            $diagnostics = $this->diagnostics->get_full_diagnostics();
            $this->send_response($diagnostics);
            
        } catch (\Exception $e) {
            $this->send_response('Diagnostics failed: ' . $e->getMessage(), false);
        }
    }
    
    /**
     * Handle save settings request
     */
    public function handle_save_settings() {
        if (!wp_verify_nonce((isset($_POST['nonce']) && is_string($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : ''), 'aceredis_admin_nonce') || !current_user_can($this->get_manage_capability())) {
            $this->send_response('Unauthorized', false);
            return;
        }

        try {
            // Get current settings for comparison
            $old_settings = SettingsStore::get_settings([]);
            
            // Parse form data
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Serialised settings form; every field is validated and sanitised in validate_settings() just below.
            parse_str(isset($_POST['form_data']) && is_string($_POST['form_data']) ? wp_unslash($_POST['form_data']) : '', $form_data);
            $new_settings = $form_data['aceredis_cache_settings'] ?? [];
            
            // Validate and sanitize settings
            $validated_settings = $this->validate_settings($new_settings);
            
            if ($validated_settings === false) {
                $this->send_response('Invalid settings provided', false);
                return;
            }

            // Switching the cache on, or changing where Redis is: make sure it answers first.
            $blocked = RedisConnection::save_blocked_by($old_settings, $validated_settings);
            if ($blocked !== null) {
                $this->send_response($blocked['message'] . ' Your settings were left as they were.', false);
                return;
            }
            
            // Save the settings
            $saved = SettingsStore::update_settings($validated_settings);
            if (SettingsStore::file_write_error() !== null) {
                $this->send_response(SettingsStore::file_write_error(), false);
                return;
            }
            
            if (!$saved && $old_settings === $validated_settings) {
                // Settings are the same, still success
                $this->send_response([
                    'message' => 'Settings saved successfully!',
                    'settings_changed' => false
                ]);
                return;
            }
            
            // Clear cache if settings changed significantly and cache is enabled
            $cache_cleared = false;
            if ($this->should_clear_cache($old_settings, $validated_settings) && !empty($validated_settings['enabled'])) {
                $redis_connection = new RedisConnection($validated_settings);
                $cache_manager = new \AceMedia\RedisCache\CacheManager($redis_connection, $validated_settings);
                $cache_manager->clear_all_cache();
                $cache_cleared = true;
            }
            
            $message = $cache_cleared ? 
                'Settings saved and cache cleared successfully!' : 
                'Settings saved successfully!';
                
            $this->send_response([
                'message' => $message,
                'settings_changed' => true,
                'cache_cleared' => $cache_cleared
            ]);
            
        } catch (Exception $e) {
            $this->send_response('Failed to save settings: ' . $e->getMessage(), false);
        }
    }
    
    /**
     * Validate and sanitize settings
     *
     * @param array $settings Raw settings from form
     * @return array|false Validated settings or false on error
     */
    private function validate_settings($settings) {
        if (!is_array($settings)) return false;
        foreach ($settings as $value) {
            if (!is_scalar($value) && $value !== null) return false;
        }
        $validated = SettingsStore::get_settings([]);
        if (!is_array($validated)) {
            $validated = [];
        }
        
        // Redis connection settings
        $validated['host'] = sanitize_text_field($settings['host'] ?? '127.0.0.1');
        $validated['port'] = absint($settings['port'] ?? 6379);
        $validated['password'] = sanitize_text_field($settings['password'] ?? '');
        $validated['ttl'] = absint($settings['ttl'] ?? 3600);
        
        // Boolean settings - match form field names
        $validated['enabled'] = !empty($settings['enabled']) ? 1 : 0;
        $validated['enable_page_cache'] = !empty($settings['enable_page_cache']) ? 1 : 0;
        $validated['enable_object_cache'] = !empty($settings['enable_object_cache']) ? 1 : 0;
        $validated['enable_transient_cache'] = !empty($settings['enable_transient_cache']) ? 1 : 0;
        $validated['enable_compression'] = !empty($settings['enable_compression']) ? 1 : 0;
        $validated['enable_minification'] = !empty($settings['enable_minification']) ? 1 : 0;
        $validated['enable_tls'] = !empty($settings['enable_tls']) ? 1 : 0;
        $validated['enable_block_caching'] = !empty($settings['enable_block_caching']) ? 1 : 0;
        $validated['enable_browser_cache_headers'] = !empty($settings['enable_browser_cache_headers']) ? 1 : 0;
        $validated['send_cache_meta_headers'] = !empty($settings['send_cache_meta_headers']) ? 1 : 0;
        $validated['enable_static_asset_cache'] = !empty($settings['enable_static_asset_cache']) ? 1 : 0;
        $validated['enable_asset_proxy_cache'] = !empty($settings['enable_asset_proxy_cache']) ? 1 : 0;
        $validated['manage_static_cache_via_htaccess'] = !empty($settings['manage_static_cache_via_htaccess']) ? 1 : 0;
        $validated['prefer_existing_static_cache_headers'] = !empty($settings['prefer_existing_static_cache_headers']) ? 1 : 0;
        $validated['enable_dynamic_microcache'] = !empty($settings['enable_dynamic_microcache']) ? 1 : 0;
        // Signed-in front-end page cache and the wp-admin query cache.
        $validated['page_cache_logged_in'] = !empty($settings['page_cache_logged_in']) ? 1 : 0;
        $validated['page_cache_li_admins'] = !empty($settings['page_cache_li_admins']) ? 1 : 0;
        $validated['page_cache_li_editors'] = !empty($settings['page_cache_li_editors']) ? 1 : 0;
        $validated['page_cache_li_readers'] = !empty($settings['page_cache_li_readers']) ? 1 : 0;
        $validated['wc_page_cache_customers'] = !empty($settings['wc_page_cache_customers']) ? 1 : 0;
        $validated['admin_query_cache'] = !empty($settings['admin_query_cache']) ? 1 : 0;
        $validated['member_object_cache_read'] = !empty($settings['member_object_cache_read']) ? 1 : 0;
        $validated['admin_object_cache_read'] = !empty($settings['admin_object_cache_read']) ? 1 : 0;
        $validated['wc_object_cache_read'] = !empty($settings['wc_object_cache_read']) ? 1 : 0;
        $validated['admin_query_cache_ttl'] = max(30, min(3600, (int) ($settings['admin_query_cache_ttl'] ?? 300)));
        $validated['enable_opcache_helpers'] = !empty($settings['enable_opcache_helpers']) ? 1 : 0;
        $validated['dynamic_excluded_blocks'] = !empty($settings['dynamic_excluded_blocks']) ? 1 : 0;
        $validated['exclude_sitemaps'] = !empty($settings['exclude_sitemaps']) ? 1 : 0;
        $validated['debug_mode'] = !empty($settings['debug_mode']) ? 1 : 0;
        $validated['exclude_basic_blocks'] = !empty($settings['exclude_basic_blocks']) ? 1 : 0;
        $validated = array_merge($validated, BlockCache::sanitize_settings($settings));
        $validated = array_merge($validated, SettingsExtras::sanitize((array) $settings, (array) SettingsStore::get_settings([])));

        $method = sanitize_text_field($settings['compression_method'] ?? 'brotli');
        $validated['compression_method'] = in_array($method, ['brotli','gzip'], true) ? $method : 'brotli';

        $validated['ttl_page'] = max(60, absint($settings['ttl_page'] ?? ($validated['ttl_page'] ?? 3600)));
        $validated['ttl_object'] = max(60, absint($settings['ttl_object'] ?? ($validated['ttl_object'] ?? 3600)));
        foreach (['object_cache_max_ttl' => 86400, 'page_cache_max_ttl' => 0] as $cap_key => $cap_default) {
            $cap = (int) ($settings[$cap_key] ?? ($validated[$cap_key] ?? $cap_default));
            $validated[$cap_key] = $cap <= 0 ? 0 : max(60, min(2592000, $cap));
        }
        $validated['browser_cache_max_age'] = max(60, absint($settings['browser_cache_max_age'] ?? ($validated['browser_cache_max_age'] ?? 3600)));

        $static_ttl = absint($settings['static_asset_cache_ttl'] ?? ($validated['static_asset_cache_ttl'] ?? 604800));
        if ($static_ttl < 86400) { $static_ttl = 86400; }
        if ($static_ttl > 31536000) { $static_ttl = 31536000; }
        $validated['static_asset_cache_ttl'] = $static_ttl;

        $proxy_ttl = absint($settings['asset_proxy_cache_ttl'] ?? ($validated['asset_proxy_cache_ttl'] ?? 604800));
        if ($proxy_ttl < 86400) { $proxy_ttl = 86400; }
        if ($proxy_ttl > 31536000) { $proxy_ttl = 31536000; }
        $validated['asset_proxy_cache_ttl'] = $proxy_ttl;

        $validated['dynamic_microcache_ttl'] = max(1, min(3600, absint($settings['dynamic_microcache_ttl'] ?? ($validated['dynamic_microcache_ttl'] ?? 10))));
        
        // Cache mode - match form field name
        $cache_mode = sanitize_text_field($settings['mode'] ?? 'full');
        $validated['mode'] = in_array($cache_mode, ['full', 'object']) ? $cache_mode : 'full';
        
        // Exclusions
        $validated['exclude_pages'] = sanitize_textarea_field($settings['exclude_pages'] ?? ($validated['exclude_pages'] ?? ''));
        $validated['exclude_posts'] = sanitize_textarea_field($settings['exclude_posts'] ?? ($validated['exclude_posts'] ?? ''));
        $validated['exclude_urls'] = sanitize_textarea_field($settings['exclude_urls'] ?? ($validated['exclude_urls'] ?? ''));
        $validated['exclude_user_agents'] = sanitize_textarea_field($settings['exclude_user_agents'] ?? ($validated['exclude_user_agents'] ?? ''));
        $validated['excluded_blocks'] = sanitize_textarea_field($settings['excluded_blocks'] ?? ($validated['excluded_blocks'] ?? ''));
        $validated['custom_cache_exclusions'] = sanitize_textarea_field($settings['custom_cache_exclusions'] ?? ($validated['custom_cache_exclusions'] ?? ''));
        $validated['custom_transient_exclusions'] = sanitize_textarea_field($settings['custom_transient_exclusions'] ?? ($validated['custom_transient_exclusions'] ?? ''));
        $validated['custom_content_exclusions'] = sanitize_textarea_field($settings['custom_content_exclusions'] ?? ($validated['custom_content_exclusions'] ?? ''));
        
        // Optional compression level overrides and size threshold (ignored unless provided)
        // We store them to settings for reference but runtime levels are filter-driven.
        if (isset($settings['brotli_level_object'])) $validated['brotli_level_object'] = absint($settings['brotli_level_object']);
        if (isset($settings['brotli_level_page'])) $validated['brotli_level_page'] = absint($settings['brotli_level_page']);
        if (isset($settings['gzip_level_object'])) $validated['gzip_level_object'] = absint($settings['gzip_level_object']);
        if (isset($settings['gzip_level_page'])) $validated['gzip_level_page'] = absint($settings['gzip_level_page']);
        if (isset($settings['min_compress_size'])) $validated['min_compress_size'] = max(0, absint($settings['min_compress_size']));

        return $validated;
    }
    
    /**
     * Check if cache should be cleared based on setting changes
     *
     * @param array $old_settings Old settings
     * @param array $new_settings New settings  
     * @return bool True if cache should be cleared
     */
    private function should_clear_cache($old_settings, $new_settings) {
        $cache_affecting_keys = [
            'host', 'port', 'password', 'enabled', 'enable_compression', 'compression_method',
            'mode', 'enable_block_caching', 'exclude_pages', 'exclude_posts',
            'exclude_urls', 'exclude_user_agents', 'enable_page_cache', 'enable_object_cache',
            'ttl_page', 'ttl_object', 'page_cache_max_ttl', 'enable_minification', 'enable_static_asset_cache',
            'static_asset_cache_ttl', 'browser_cache_max_age', 'enable_browser_cache_headers',
            'manage_static_cache_via_htaccess', 'prefer_existing_static_cache_headers'
        ];
        
        foreach ($cache_affecting_keys as $key) {
            if (($old_settings[$key] ?? '') !== ($new_settings[$key] ?? '')) {
                return true;
            }
        }
        
        return false;
    }
    
    /**
     * Handle metrics request
     */
    public function handle_metrics_request() {
        if (!wp_verify_nonce((isset($_POST['nonce']) && is_string($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : ''), 'aceredis_admin_nonce') || !current_user_can($this->get_manage_capability())) {
            $this->send_response('Unauthorized', false);
            return;
        }

        // Check if cache is enabled before attempting connection
        if (empty($this->settings['enabled'])) {
            $this->send_response([
                'cache_hit_rate' => '--',
                'memory_usage' => '--',
                'total_keys' => '--',
                'connection_time' => '--',
                'message' => 'Cache is disabled'
            ]);
            return;
        }

        try {
            $redis_connection = new RedisConnection($this->settings);
            // Bypass circuit breaker for admin operations
            $redis = $redis_connection->get_connection(false, true);

            if (!$redis) {
                $this->send_response([
                    'cache_hit_rate' => '--',
                    'memory_usage' => '--',
                    'total_keys' => '--',
                    'connection_time' => '--'
                ]);
                return;
            }

            // Measure info call response time
            $start_time = microtime(true);
            $info = $redis->info();
            $connection_time = round((microtime(true) - $start_time) * 1000, 2);

            // Calculate hit rate from stats
            $hits = isset($info['keyspace_hits']) ? (int)$info['keyspace_hits'] : 0;
            $misses = isset($info['keyspace_misses']) ? (int)$info['keyspace_misses'] : 0;
            $total_requests = $hits + $misses;
            $hit_rate = $total_requests > 0 ? round(($hits / $total_requests) * 100, 1) : 0;

            // Use plugin-scoped stats only
            $cache_manager = new \AceMedia\RedisCache\CacheManager($redis_connection, $this->settings);
            $cache_stats = $cache_manager->get_cache_stats();
            $memory_breakdown = $cache_manager->get_memory_usage_breakdown();

            $this->send_response([
                'cache_hit_rate' => $hit_rate . '%',
                'memory_usage' => $memory_breakdown['total_human'] ?? $cache_stats['memory_usage_human'],
                'total_keys' => number_format($cache_stats['total_keys']),
                'connection_time' => $connection_time . 'ms',
                'plugin_memory_breakdown' => $memory_breakdown
            ]);

        } catch (Exception $e) {
            $this->send_response([
                'cache_hit_rate' => '--',
                'memory_usage' => '--', 
                'total_keys' => '--',
                'connection_time' => '--',
                'error' => $e->getMessage()
            ]);
        }
    }
    
    /**
     * Handle notice dismissal
     */
    public function handle_dismiss_notice() {
        if (!wp_verify_nonce((isset($_POST['nonce']) && is_string($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : ''), 'aceredis_dismiss') || !current_user_can($this->get_manage_capability())) {
            $this->send_response('Unauthorized', false);
            return;
        }
        
        $version = sanitize_text_field(isset($_POST['version']) && is_string($_POST['version']) ? wp_unslash($_POST['version']) : '');
        if ($version) {
            SettingsStore::update('aceredis_cache_dismissed_version', $version);
            $this->send_response(['dismissed' => true]);
        } else {
            $this->send_response('Invalid version', false);
        }
    }

    /**
     * Persist user auto-save preference
     */
    public function handle_toggle_autosave() {
        if (!wp_verify_nonce((isset($_POST['nonce']) && is_string($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : ''), 'aceredis_admin_nonce') || !current_user_can($this->get_manage_capability())) {
            $this->send_response('Unauthorized', false);
            return;
        }
        $enabled = isset($_POST['enabled']) ? (int) (bool) $_POST['enabled'] : 1;
        update_user_meta(get_current_user_id(), 'aceredis_auto_save_enabled', $enabled);
        $this->send_response(['enabled' => $enabled]);
    }
    
    /**
     * Format uptime in human-readable format
     *
     * @param int $seconds Uptime in seconds
     * @return string Formatted uptime
     */
    private function format_uptime($seconds) {
        // Guard against non-numeric values such as 'N/A'
        if (!is_numeric($seconds)) {
            return 'N/A';
        }
        $seconds = (int) $seconds;
        if ($seconds < 60) {
            return $seconds . 's';
        } elseif ($seconds < 3600) {
            return round($seconds / 60) . 'm';
        } elseif ($seconds < 86400) {
            return round($seconds / 3600) . 'h';
        } else {
            return round($seconds / 86400) . 'd';
        }
    }
}
