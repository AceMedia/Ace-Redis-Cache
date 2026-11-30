<?php
/**
 * REST API Handler for Ace Redis Cache
 *
 * Provides REST API endpoints for plugin operations
 * as an alternative to admin-ajax.php
 *
 * @package AceMedia\RedisCache
 * @since 0.5.0
 *
 * NOTE: This is the canonical API handler implementation. A legacy file
 *       named class-api-handler.php (with a hyphen) previously existed and
 *       defined a simplified version of this class with a different
 *       constructor signature. That duplicate has been removed to prevent
 *       ambiguous autoload resolution and stale logic being executed. The
 *       autoloader maps API_Handler -> class-api_handler.php, so keeping
 *       this filename (underscore) preserves backward compatibility.
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

/**
 * REST API Handler Class
 */
class API_Handler {
    
    private $namespace = 'ace-redis-cache/v1';
    private $cache_manager;
    private $redis_connection;
    private $settings;
    private $saving_settings = false; // in-flight save guard
    private $last_saved_settings = null; // holds intended new settings during request
    private $after_update_option = false; // only begin overriding reads after update_option has executed
    private $stats_cache_key = 'aceredis_cache_stats_snapshot_v1';
    private $stats_cache_ttl = 15;
    
    /**
     * Constructor
     *
     * @param CacheManager $cache_manager Cache manager instance
     * @param RedisConnection $redis_connection Redis connection instance
     * @param array $settings Plugin settings
     */
    public function __construct($cache_manager, $redis_connection = null, $settings = null) {
        $this->cache_manager = $cache_manager;
        $this->redis_connection = $redis_connection;
        $this->settings = $settings;
        $this->init();
    }
    
    /**
     * Safely format uptime seconds as a human-readable string.
     * Examples: "45 seconds", "12 minutes", "3 hours", "2 days, 4 hours"
     *
     * @param mixed $seconds Uptime in seconds (may be numeric or null/'N/A')
     * @return string
     */
    private function format_uptime_safe($seconds) {
        if (!is_numeric($seconds)) {
            return '--';
        }
        $s = (int) $seconds;
        if ($s < 60) {
            return $s . 's';
        }
        if ($s < 3600) {
            $m = (int) floor($s / 60);
            return $m . 'm';
        }
        if ($s < 86400) {
            $h = (int) floor($s / 3600);
            $m = (int) floor(($s % 3600) / 60);
            return $h . 'h' . ($m > 0 ? ' ' . $m . 'm' : '');
        }
        $d = (int) floor($s / 86400);
        $h = (int) floor(($s % 86400) / 3600);
        return $d . 'd' . ($h > 0 ? ' ' . $h . 'h' : '');
    }

    /**
     * Initialize REST API endpoints
     */
    private function init() {
        add_action('rest_api_init', [$this, 'register_routes']);
        // Early option filters to provide freshly saved settings during the same request.
        add_filter('option_' . ACEREDIS_SETTINGS_OPTION, [$this, 'override_option_during_save'], 1, 1);
        add_filter('site_option_' . ACEREDIS_SETTINGS_OPTION, [$this, 'override_option_during_save'], 1, 1);
    }
    
    /**
     * Register REST API routes
     */
    public function register_routes() {
        register_rest_route($this->namespace, '/settings', [
            'methods' => 'GET',
            'callback' => [$this, 'get_settings'],
            'permission_callback' => [$this, 'check_permissions'],
        ]);

        // Save settings endpoint
        register_rest_route($this->namespace, '/settings', [
            'methods' => 'POST',
            'callback' => [$this, 'save_settings'],
            'permission_callback' => [$this, 'check_permissions'],
            'args' => [
                'settings' => [
                    'required' => true,
                    'type' => 'object',
                    'description' => 'Plugin settings to save'
                ],
                'nonce' => [
                    'required' => true,
                    'type' => 'string',
                    'description' => 'Security token'
                ]
            ]
        ]);
        
        // Test connection endpoint
        // Panels that live in their own classes register their own routes.
        RedisHealth::register_routes($this->namespace, [$this, 'check_permissions'], function () {
            return $this->cache_manager ? $this->cache_manager->get_raw_client() : null;
        });
        VarnishBridge::register_routes($this->namespace, [$this, 'check_permissions']);
        CloudflarePurge::register_routes($this->namespace, [$this, 'check_permissions']);
        OpcacheHelper::register_routes($this->namespace, [$this, 'check_permissions']);

        register_rest_route($this->namespace, '/settings/export', [
            'methods' => 'GET',
            'callback' => [$this, 'export_settings_route'],
            'permission_callback' => [$this, 'check_permissions'],
        ]);
        register_rest_route($this->namespace, '/settings/import', [
            'methods' => 'POST',
            'callback' => [$this, 'import_settings_route'],
            'permission_callback' => [$this, 'check_permissions'],
        ]);

        register_rest_route($this->namespace, '/test-connection', [
            'methods' => 'POST',
            'callback' => [$this, 'test_connection'],
            'permission_callback' => [$this, 'check_permissions'],
            'args' => [
                'nonce' => [
                    'required' => true,
                    'type' => 'string',
                    'description' => 'Security token'
                ]
            ]
        ]);
        
        // Test write/read endpoint
        register_rest_route($this->namespace, '/test-write-read', [
            'methods' => 'POST',
            'callback' => [$this, 'test_write_read'],
            'permission_callback' => [$this, 'check_permissions'],
            'args' => [
                'nonce' => [
                    'required' => true,
                    'type' => 'string',
                    'description' => 'Security token'
                ]
            ]
        ]);
        
        // Flush cache endpoint
        register_rest_route($this->namespace, '/flush-cache', [
            'methods' => 'POST',
            'callback' => [$this, 'flush_cache'],
            'permission_callback' => [$this, 'check_permissions'],
            'args' => [
                'type' => [
                    'required' => false,
                    'type' => 'string',
                    'default' => 'all',
                    'enum' => ['all', 'blocks'],
                    'description' => 'Type of cache to flush'
                ],
                'nonce' => [
                    'required' => true,
                    'type' => 'string',
                    'description' => 'Security token'
                ]
            ]
        ]);

        register_rest_route($this->namespace, '/block-cache/stats', [
            'methods' => 'GET',
            'callback' => [$this, 'get_block_cache_stats'],
            'permission_callback' => [$this, 'check_permissions'],
        ]);
        register_rest_route($this->namespace, '/block-cache/flush', [
            'methods' => 'POST',
            'callback' => [$this, 'flush_block_cache'],
            'permission_callback' => [$this, 'check_permissions'],
        ]);

        register_rest_route($this->namespace, '/flush-cache/status', [
            'methods' => 'GET',
            'callback' => [$this, 'get_flush_cache_status'],
            'permission_callback' => [$this, 'check_permissions'],
        ]);
        
        // Get cache stats endpoint
        register_rest_route($this->namespace, '/stats', [
            'methods' => 'GET',
            'callback' => [$this, 'get_cache_stats'],
            'permission_callback' => [$this, 'check_permissions']
        ]);
        
        // Run diagnostics endpoint
        register_rest_route($this->namespace, '/diagnostics', [
            'methods' => 'POST',
            'callback' => [$this, 'run_diagnostics'],
            'permission_callback' => [$this, 'check_permissions'],
            'args' => [
                'nonce' => [
                    'required' => true,
                    'type' => 'string',
                    'description' => 'Security token'
                ]
            ]
        ]);
        
        // Simple flush route (as requested in requirements)
        register_rest_route($this->namespace, '/flush', [
            'methods' => 'POST',
            'callback' => [$this, 'simple_flush_cache'],
            'permission_callback' => [$this, 'check_simple_permissions']
        ]);
        
        // Simple status route (as requested in requirements)
        register_rest_route($this->namespace, '/status', [
            'methods' => 'GET',
            'callback' => [$this, 'get_simple_status'],
            'permission_callback' => [$this, 'check_simple_permissions']
        ]);
        
        // Simple metrics route for admin dashboard
        register_rest_route($this->namespace, '/metrics', [
            'methods' => 'GET',
            'callback' => [$this, 'get_simple_metrics'],
            'permission_callback' => [$this, 'check_simple_permissions']
        ]);

        // Plugin memory (on-demand heavy metric)
        register_rest_route($this->namespace, '/plugin-memory', [
            'methods' => 'GET',
            'callback' => [$this, 'get_plugin_memory_metrics'],
            'permission_callback' => [$this, 'check_simple_permissions']
        ]);

        // OPcache reset
        register_rest_route($this->namespace, '/opcache-reset', [
            'methods' => 'POST',
            'callback' => [$this, 'opcache_reset_route'],
            'permission_callback' => [$this, 'check_permissions'],
            'args' => [ 'nonce' => [ 'required' => true, 'type' => 'string' ] ]
        ]);
        // OPcache prime
        register_rest_route($this->namespace, '/opcache-prime', [
            'methods' => 'POST',
            'callback' => [$this, 'opcache_prime_route'],
            'permission_callback' => [$this, 'check_permissions'],
            'args' => [ 'nonce' => [ 'required' => true, 'type' => 'string' ] ]
        ]);
        // OPcache status (read-only)
        register_rest_route($this->namespace, '/opcache-status', [
            'methods' => 'GET',
            'callback' => [$this, 'opcache_status_route'],
            'permission_callback' => [$this, 'check_permissions']
        ]);

        // Cache health metrics (formerly separate tab) for transient tips UI
        register_rest_route($this->namespace, '/health', [
            'methods' => 'GET',
            'callback' => [$this, 'health_route'],
            'permission_callback' => [$this, 'check_permissions']
        ]);

        register_rest_route($this->namespace, '/dropins-status', [
            'methods' => 'GET',
            'callback' => [$this, 'dropins_status_route'],
            'permission_callback' => [$this, 'check_permissions'],
        ]);

        register_rest_route($this->namespace, '/dropins-update', [
            'methods' => 'POST',
            'callback' => [$this, 'dropins_update_route'],
            'permission_callback' => [$this, 'check_permissions'],
            'args' => [
                'nonce' => [
                    'required' => true,
                    'type' => 'string',
                    'description' => 'Security token'
                ],
                'type' => [
                    'required' => false,
                    'type' => 'string',
                    'default' => 'all',
                    'enum' => ['all', 'object', 'advanced'],
                    'description' => 'Drop-in type to update'
                ]
            ]
        ]);
    }

    private function get_dropin_definitions() {
        $plugin_root = dirname(__DIR__);
        return [
            'object' => [
                'label' => 'Object Cache Drop-in',
                'source' => trailingslashit($plugin_root) . 'assets/dropins/object-cache.php',
                'target' => trailingslashit(WP_CONTENT_DIR) . 'object-cache.php',
                'signature' => 'Ace Redis Cache Drop-In',
            ],
            'advanced' => [
                'label' => 'Advanced Cache Drop-in',
                'source' => trailingslashit($plugin_root) . 'assets/dropins/advanced-cache.php',
                'target' => trailingslashit(WP_CONTENT_DIR) . 'advanced-cache.php',
                'signature' => 'Ace Redis Cache advanced-cache drop-in',
            ],
        ];
    }

    private function get_dropin_status($type) {
        $defs = $this->get_dropin_definitions();
        if (!isset($defs[$type])) {
            return null;
        }

        $def = $defs[$type];
        $source_exists = file_exists($def['source']);
        $target_exists = file_exists($def['target']) || is_link($def['target']);
        $target_contents = $target_exists ? @file_get_contents($def['target']) : false;
        $managed = !is_link($def['target']) && is_string($target_contents) && strpos($target_contents, $def['signature']) !== false;
        $target_dir = dirname($def['target']);
        $target_writable = $target_exists ? wp_is_writable($def['target']) : is_dir($target_dir) && wp_is_writable($target_dir);

        $source_hash = $source_exists ? @md5_file($def['source']) : null;
        $target_hash = is_string($target_contents) ? md5($target_contents) : null;
        $outdated = (bool) ($source_exists && $target_exists && $managed && $source_hash && $target_hash && $source_hash !== $target_hash);

        $active = false;
        if ($type === 'object') {
            $active = function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache();
        } elseif ($type === 'advanced') {
            $active = defined('WP_CACHE') && WP_CACHE && $target_exists;
        }

        $enabled_setting = false;
        $settings_now = get_option(ACEREDIS_SETTINGS_OPTION, []);
        if ($type === 'object') {
            $enabled_setting = !empty($settings_now['enable_transient_cache']) || !empty($settings_now['enable_object_cache_dropin']);
        } elseif ($type === 'advanced') {
            $enabled_setting = !empty($settings_now['enable_page_cache']);
        }

        $needs_install = (bool) ($enabled_setting && !$target_exists);
        $can_update = (bool) (
            $source_exists &&
            $target_writable &&
            (
                $needs_install ||
                ($target_exists && $managed && $outdated)
            )
        );
        $action = $needs_install ? 'install' : (($target_exists && $managed && $outdated) ? 'update' : '');

        return [
            'type' => $type,
            'label' => $def['label'],
            'source_exists' => (bool) $source_exists,
            'target_exists' => (bool) $target_exists,
            'managed' => (bool) $managed,
            'outdated' => (bool) $outdated,
            'active' => (bool) $active,
            'enabled_setting' => (bool) $enabled_setting,
            'can_update' => (bool) $can_update,
            'needs_install' => (bool) $needs_install,
            'action' => $action,
            'target' => $def['target'],
            'target_writable' => (bool) $target_writable,
        ];
    }

    private function get_all_dropin_statuses() {
        return [
            'object' => $this->get_dropin_status('object'),
            'advanced' => $this->get_dropin_status('advanced'),
        ];
    }

    public function dropins_status_route($request) {
        $object = $this->get_dropin_status('object');
        $advanced = $this->get_dropin_status('advanced');

        return new \WP_REST_Response([
            'success' => true,
            'data' => [
                'object' => $object,
                'advanced' => $advanced,
            ]
        ], 200);
    }

    public function dropins_update_route($request) {
        $requested = sanitize_text_field((string) ($request->get_param('type') ?? 'all'));
        $types = ($requested === 'all') ? ['object', 'advanced'] : [$requested];
        $defs = $this->get_dropin_definitions();

        $updated = [];
        $skipped = [];
        $errors = [];

        foreach ($types as $type) {
            if (!isset($defs[$type])) {
                $errors[] = sprintf('Unknown drop-in type: %s', $type);
                continue;
            }

            $status = $this->get_dropin_status($type);
            if (!$status) {
                $errors[] = sprintf('Unable to inspect %s drop-in.', $type);
                continue;
            }

            if (!empty($status['target_exists']) && empty($status['managed'])) {
                $skipped[] = sprintf('%s is not managed by this plugin (foreign drop-in).', $status['label']);
                continue;
            }

            if (empty($status['can_update'])) {
                $skipped[] = sprintf('%s is already up to date.', $status['label']);
                continue;
            }

            $target = $defs[$type]['target'];
            $source = $defs[$type]['source'];
            if (!file_exists($source)) {
                $errors[] = sprintf('%s source file is missing.', $status['label']);
                continue;
            }

            if (file_exists($target) && !wp_is_writable($target)) {
                $errors[] = sprintf('%s is not writable: %s', $status['label'], $target);
                continue;
            }
            if (!file_exists($target) && !wp_is_writable(dirname($target))) {
                $errors[] = sprintf('%s target directory is not writable: %s', $status['label'], dirname($target));
                continue;
            }

            $signature = $type === 'object' ? 'Ace Redis Cache Drop-In' : 'Ace Redis Cache advanced-cache drop-in';
            if (!DropinManager::manage($source, $target, $signature, true)) {
                $errors[] = sprintf('Unable to safely update %s; check ownership and directory permissions.', $status['label']);
                continue;
            }

            $updated[] = sprintf('%s %s successfully.', $status['label'], !empty($status['needs_install']) ? 'installed' : 'updated');
        }

        if (!empty($updated) && function_exists('wp_cache_flush')) {
            @wp_cache_flush();
        }

        // Surface failures: previously this always returned success=true, so a copy/permission failure
        // (the common case — the web user can't write the active drop-in path) showed as a silent no-op.
        // Report success only when nothing errored, and fold the errors/skips into the message so the UI
        // shows WHY (e.g. "... is not writable: /path"). The perms themselves are a server-side fix
        // (make WP_CONTENT_DIR's drop-in targets writable by the web user, or deploy them out of band).
        $message_parts = [];
        if (!empty($updated)) { $message_parts[] = implode(' ', $updated); }
        if (!empty($skipped)) { $message_parts[] = implode(' ', $skipped); }
        if (!empty($errors))  { $message_parts[] = implode(' ', $errors); }
        $message = !empty($message_parts) ? implode(' ', $message_parts) : 'No drop-ins were updated.';

        return new \WP_REST_Response([
            'success' => empty($errors),
            'data' => [
                'message' => $message,
                'updated' => $updated,
                'skipped' => $skipped,
                'errors' => $errors,
            ]
        ], empty($errors) ? 200 : 500);
    }

    public function get_settings($request) {
        $settings = SettingsStore::get_settings([]);
        return new \WP_REST_Response([
            'success' => true,
            'data' => [
                'settings' => $this->sanitize_settings_for_response($settings),
            ],
        ], 200);
    }

    public function opcache_reset_route($request) {
        // Always fetch latest settings to avoid stale constructor snapshot
        $current = SettingsStore::get_settings([]);
        if (empty($current['enable_opcache_helpers'])) {
            return new \WP_REST_Response(['success' => false, 'message' => 'OPcache helpers disabled'], 400);
        }
        $ok = OpcacheHelper::invalidate_private_scripts();
        return new \WP_REST_Response([
            'success' => (bool)$ok,
            'action' => 'reset',
            'message' => $ok ? 'Site OPcache invalidation completed' : 'Site OPcache invalidation unavailable'
        ], $ok ? 200 : 500);
    }

    public function opcache_prime_route($request) {
        $current = SettingsStore::get_settings([]);
        if (empty($current['enable_opcache_helpers'])) {
            return new \WP_REST_Response(['success' => false, 'message' => 'OPcache helpers disabled'], 400);
        }
        if (!function_exists('opcache_compile_file')) {
            return new \WP_REST_Response(['success' => false, 'message' => 'opcache_compile_file unavailable'], 500);
        }
        $files = apply_filters('aceredis_opcache_prime_files', [ ABSPATH . 'index.php', get_stylesheet_directory() . '/functions.php', get_template_directory() . '/functions.php' ]);
        $compiled = [];
        foreach ($files as $f) {
            if (is_string($f) && file_exists($f)) {
                try { @opcache_compile_file($f); $compiled[] = basename($f); } catch (\Throwable $t) {}
            }
        }
        return new \WP_REST_Response([
            'success' => true,
            'action' => 'prime',
            'message' => 'OPcache prime attempted',
            'files' => $compiled
        ], 200);
    }

    public function opcache_status_route($request) {
        $data = [
            'enabled' => false,
            'can_reset' => function_exists('opcache_invalidate'),
            'can_compile' => function_exists('opcache_compile_file'),
            'memory_used' => null,
            'memory_free' => null,
            'memory_wasted' => null,
            'scripts' => null,
            'cached_scripts' => null,
            'hit_rate' => null,
        ];
        if (function_exists('opcache_get_status')) {
            $status = @opcache_get_status(false);
            if (is_array($status)) {
                $data['enabled'] = !empty($status['opcache_enabled']);
                if (isset($status['memory_usage'])) {
                    $mu = $status['memory_usage'];
                    $data['memory_used'] = $mu['used_memory'] ?? null;
                    $data['memory_free'] = $mu['free_memory'] ?? null;
                    $data['memory_wasted'] = $mu['wasted_memory'] ?? null;
                }
                if (isset($status['scripts']) && is_array($status['scripts'])) {
                    $data['scripts'] = array_keys($status['scripts']);
                    $data['cached_scripts'] = count($status['scripts']);
                }
                if (isset($status['opcache_statistics']['opcache_hit_rate'])) {
                    $data['hit_rate'] = $status['opcache_statistics']['opcache_hit_rate'];
                }
            }
        }
        return new \WP_REST_Response(['success' => true, 'data' => $data], 200);
    }

    public function health_route($request) {
        global $wp_object_cache, $wpdb;
        $using_dropin = function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache();
        $dropin_connected = false; // current-request physical connection
        $dropin_active = false;    // current-request active flag from drop-in
        $conn_details = null; $via = null; $error = null; $runtime_stats = []; $bypass = false; $runtime_bypass = false; $profiling = (defined('ACEREDIS_OC_PROF') && ACEREDIS_OC_PROF);
        if ($using_dropin && isset($wp_object_cache) && is_object($wp_object_cache)) {
            if (method_exists($wp_object_cache,'is_connected')) { $dropin_connected = (bool)$wp_object_cache->is_connected(); }
            if (method_exists($wp_object_cache,'connection_details')) {
                $conn_details = $wp_object_cache->connection_details();
                $via = $conn_details['via'] ?? null;
                $error = $conn_details['error'] ?? null;
                $dropin_active = isset($conn_details['active']) ? (bool)$conn_details['active'] : false;
                if (isset($conn_details['stats']) && is_array($conn_details['stats'])) {
                    $runtime_stats = $conn_details['stats'];
                }
            }
            if (method_exists($wp_object_cache,'is_bypassed')) { $runtime_bypass = $wp_object_cache->is_bypassed(); }
        }
        if (empty($runtime_stats) && function_exists('aceredis_oc_get_runtime_stats')) {
            $tmp_stats = aceredis_oc_get_runtime_stats();
            if (is_array($tmp_stats)) {
                $runtime_stats = $tmp_stats;
            }
        }
        $const_bypass = defined('ACEREDIS_OC_BYPASS') && ACEREDIS_OC_BYPASS; $bypass = $const_bypass || $runtime_bypass;
        $probe_guest_context = is_admin()
            || is_user_logged_in()
            || wp_doing_ajax()
            || (defined('REST_REQUEST') && REST_REQUEST);
        $guest_probe_connected = null;
        $guest_probe_error = null;
        if ($using_dropin && $probe_guest_context && $this->cache_manager && method_exists($this->cache_manager, 'get_redis_connection')) {
            try {
                $probe_status = $this->cache_manager->get_redis_connection()->get_status();
                if (is_array($probe_status)) {
                    $guest_probe_connected = !empty($probe_status['connected']);
                    $guest_probe_error = $probe_status['error'] ?? null;
                }
            } catch (\Throwable $t) {
                $guest_probe_connected = false;
                $guest_probe_error = $t->getMessage();
            }
        }
        // Determine bypass reason (admin/editor vs fail-open)
        $bypass_reason = null;
        if ($bypass) {
            if ($const_bypass) { $bypass_reason = 'constant'; }
            elseif ($probe_guest_context) { $bypass_reason = 'editor_admin'; }
            elseif ($runtime_bypass && !$dropin_connected) { $bypass_reason = 'fail_open'; }
            else { $bypass_reason = 'editor_admin'; }
        }
        $request_mode = 'active';
        if (!$using_dropin) {
            $request_mode = 'missing_dropin';
        } elseif ($const_bypass) {
            $request_mode = 'forced_bypass';
        } elseif ($bypass && $bypass_reason === 'fail_open' && !$probe_guest_context) {
            $request_mode = 'fail_open';
        } elseif (!$probe_guest_context && !$dropin_connected) {
            $request_mode = 'disconnected';
        }
        $guest_effective_mode = 'active';
        if (!$using_dropin) {
            $guest_effective_mode = 'missing_dropin';
        } elseif ($const_bypass) {
            $guest_effective_mode = 'forced_bypass';
        } elseif ($probe_guest_context && $guest_probe_connected === false) {
            $guest_effective_mode = 'disconnected';
        } elseif ($bypass && $bypass_reason === 'fail_open' && !$probe_guest_context) {
            $guest_effective_mode = 'fail_open';
        } elseif (!$probe_guest_context && !$dropin_connected) {
            $guest_effective_mode = 'disconnected';
        }
        $display_dropin_connected = $dropin_connected || ($using_dropin && $guest_effective_mode === 'active');
        $display_active = $dropin_active || ($using_dropin && $guest_effective_mode === 'active');
        $display_bypass = !$probe_guest_context && $bypass && $bypass_reason !== 'editor_admin';
        $display_bypass_reason = $display_bypass ? $bypass_reason : null;
        $slow_ops = get_transient('aceredis_slow_op_count'); $slow_ops = $slow_ops!==false ? (int)$slow_ops : 0;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off diagnostic read of the autoload size for the status panel; no values interpolated, table name from $wpdb.
        $autoload_size = 0; if (isset($wpdb)) { $row = $wpdb->get_row("SELECT SUM(LENGTH(option_value)) AS sz FROM {$wpdb->options} WHERE autoload='yes'"); if ($row && isset($row->sz)) { $autoload_size = (int)$row->sz; } }
        $tips = [];
        if (!$using_dropin) {
            $tips[] = 'Object cache drop-in missing. Enable Transient Cache to deploy or manually copy assets/plugins/Ace-Redis-Cache/assets/dropins/object-cache.php to wp-content/object-cache.php';
        } elseif ($guest_effective_mode === 'disconnected') {
            $tips[] = $probe_guest_context
                ? 'Guest/frontend Redis connection check failed. Check Redis host/port/TLS and credentials.'
                : 'Drop-in present but not physically connected. Check Redis host/port/TLS and credentials.';
        } elseif ($bypass && $bypass_reason === 'fail_open') {
            $tips[] = 'Runtime fail-open bypass: a Redis operation failed and caching is suspended this request.';
        } elseif ($bypass && $bypass_reason === 'constant') {
            $tips[] = 'ACEREDIS_OC_BYPASS constant forces bypass.';
        }
        if ($profiling && $slow_ops>0) { $tips[] = 'Detected ' . $slow_ops . ' slow ops (>=100ms). Consider inspecting heavy queries or raising threshold.'; }
        if ($autoload_size > 50*1024*1024) { $tips[] = 'Autoloaded options exceed 50MB (' . size_format($autoload_size) . '). This can hurt performance.'; }
        if (!empty($runtime_stats) && is_array($runtime_stats)) {
            $local_hits = isset($runtime_stats['local_hits']) ? (int)$runtime_stats['local_hits'] : 0;
            $redis_hits = isset($runtime_stats['redis_hits']) ? (int)$runtime_stats['redis_hits'] : 0;
            $redis_misses = isset($runtime_stats['redis_misses']) ? (int)$runtime_stats['redis_misses'] : 0;
            $writes = isset($runtime_stats['persist_writes']) ? (int)$runtime_stats['persist_writes'] : 0;
            $deletes = isset($runtime_stats['persist_deletes']) ? (int)$runtime_stats['persist_deletes'] : 0;
            $tips[] = sprintf(
                'Runtime counters: local hits %d, redis hits %d, misses %d, writes %d, deletes %d.',
                $local_hits,
                $redis_hits,
                $redis_misses,
                $writes,
                $deletes
            );
        }
        // Provide WP_CACHE guidance
        if ((!defined('WP_CACHE') || !WP_CACHE) && $guest_effective_mode !== 'missing_dropin') { $tips[] = 'WP_CACHE is not enabled. Add define(\'WP_CACHE\', true); to wp-config.php for full object cache effectiveness.'; }
        // Unique tips only
        $tips = array_values(array_unique($tips));
        return new \WP_REST_Response([
            'success' => true,
            'data' => [
                'using_dropin' => $using_dropin,
                'dropin_connected' => $display_dropin_connected,
                'request_mode' => $request_mode,
                'guest_effective_mode' => $guest_effective_mode,
                'bypass' => $display_bypass,
                'bypass_reason' => $display_bypass_reason,
                'runtime_bypass' => $runtime_bypass,
                'active' => $display_active,
                'via' => $via,
                'error' => $probe_guest_context && $guest_probe_error ? $guest_probe_error : $error,
                'runtime_stats' => $runtime_stats,
                'slow_ops' => $slow_ops,
                'profiling' => $profiling,
                'autoload_size' => $autoload_size,
                'tips' => $tips
            ]
        ], 200);
    }
    
    /**
     * Resolve capability required for admin actions.
     */
    private function get_manage_capability() {
        return SettingsStore::is_network_mode() ? 'manage_network_options' : 'manage_options';
    }

    /**
     * Check user permissions for API access
     *
     * @param \WP_REST_Request $request
     * @return bool
     */
    public function check_permissions($request) {
        // Check if user can manage options
        if (!current_user_can($this->get_manage_capability())) {
            return false;
        }
        
        // For POST requests, verify nonce
        if ($request->get_method() === 'POST') {
            $nonce = $request->get_param('nonce');
            if (!is_string($nonce) || !wp_verify_nonce(sanitize_text_field($nonce), 'aceredis_admin_nonce')) {
                return false;
            }
        }
        
        return true;
    }
    
    /**
     * Simple permission check without nonce requirement
     *
     * @param \WP_REST_Request $request
     * @return bool
     */
    public function check_simple_permissions($request) {
        // Only check if user can manage options (no nonce required)
        return current_user_can($this->get_manage_capability());
    }
    
    /**
     * Save plugin settings
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public function save_settings($request) {
        try {
            // Clear potential negative cache (poison map) before any reads this request
            if (function_exists('wp_cache_delete')) { @wp_cache_delete('notoptions', 'options'); }
            $settings = $request->get_param('settings');
            if (!is_array($settings)) return new \WP_Error('aceredis_invalid_settings', 'Settings must be an object.', ['status' => 400]);
            foreach ($settings as $key => $value) {
                if ($key !== '__managed_plugins' && !is_scalar($value) && $value !== null) {
                    return new \WP_Error('aceredis_invalid_settings', 'Settings values must be scalar.', ['status' => 400]);
                }
            }
            // Optional flags outside settings for auxiliary actions
            $reset_slow = $request->get_param('reset_slow_ops');
            if ($reset_slow) { delete_transient('aceredis_slow_op_count'); }
            // Managed plugins payload (comes in via __managed_plugins)
            if (isset($settings['__managed_plugins']) && is_array($settings['__managed_plugins'])) {
                $mp_store = ['plugins' => []];
                foreach ($settings['__managed_plugins'] as $file => $meta) {
                    $file = sanitize_text_field($file);
                    $mp_store['plugins'][$file] = [ 'enabled_on_init' => !empty($meta['enabled_on_init']) ? 1 : 0 ];
                }
                Plugin_Manager::update_store($mp_store);
                unset($settings['__managed_plugins']);
            }
            
            // Sanitize settings (use built-in sanitization logic)
            $sanitized_settings = $this->sanitize_settings($settings);
            $raw_transient_in = isset($settings['enable_transient_cache']);
            $raw_transient_val = !empty($settings['enable_transient_cache']);
            // If transient cache explicitly requested on, ensure we don't silently drop it
            if ($raw_transient_in && $raw_transient_val) {
                $sanitized_settings['enable_transient_cache'] = 1;
                // auto-enable object cache + dropin if not foreign
                if (empty($sanitized_settings['enable_object_cache'])) {
                    $sanitized_settings['enable_object_cache'] = 1;
                }
                if (empty($sanitized_settings['enable_object_cache_dropin'])) {
                    $sanitized_settings['enable_object_cache_dropin'] = 1; // will be validated by dropin manager later
                }
            }
            
            // Fetch current settings to detect no-op saves & diff
            // Mark in-flight save so any get_option during this request reflects new intent
            $old_settings = SettingsStore::get_settings([]);
            // Switching the cache on, or changing where Redis is: make sure it answers first (#49).
            $blocked = RedisConnection::save_blocked_by($old_settings, $sanitized_settings);
            if ($blocked !== null) {
                return new \WP_Error(
                    'aceredis_connection_test_failed',
                    $blocked['message'] . ' Your settings were left as they were.',
                    ['status' => 409, 'reason' => $blocked['reason'], 'settings_saved' => false]
                );
            }
            $this->saving_settings = true;
            if (defined('WP_DEBUG') && WP_DEBUG) {
                $old_flag_dbg = is_array($old_settings) ? ($old_settings['enable_transient_cache'] ?? 'MISS') : 'NA';
                $new_flag_dbg = $sanitized_settings['enable_transient_cache'] ?? 'MISS';
                $diff_keys = [];
                foreach ($sanitized_settings as $k => $v) {
                    $ov = $old_settings[$k] ?? null;
                    if ($ov !== $v) { $diff_keys[] = $k; }
                }
                Logger::trace('Ace-Redis-Cache: pre-update diff transient_old=' . $old_flag_dbg . ' transient_new=' . $new_flag_dbg . ' diff_keys=' . implode(',', $diff_keys));
            }

            // Primary update attempt
            // IMPORTANT: Do NOT set last_saved_settings before update_option runs, or our override filter
            // will cause core to think nothing changed (old == new) and skip the actual DB write.
            $result = SettingsStore::update_settings($sanitized_settings);
            if (SettingsStore::file_write_error() !== null) {
                $this->saving_settings = false;
                $this->last_saved_settings = null;
                $this->after_update_option = false;
                return new \WP_Error('aceredis_htaccess_write_failed', SettingsStore::file_write_error(), ['status' => 500, 'settings_saved' => true]);
            }
            // Purge related option caches after primary write (whether core performed a DB write or not)
            $this->purge_option_caches();
            // Now enable override for subsequent stale reads within this same request
            $this->last_saved_settings = $sanitized_settings;
            $this->after_update_option = true;

            // Immediately sync in-memory autoload snapshot to avoid stale read when enabling transient cache alone
            // NOTE: Do NOT repopulate $alloptions manually; let the next request rebuild it (per requirements)

            // In network mode we avoid legacy wp_options autoload remediation paths.
            if (SettingsStore::is_network_mode()) {
                $this->saving_settings = false;
                $this->last_saved_settings = null;
                $this->after_update_option = false;

                $final_stored = SettingsStore::get_settings([]);
                $changed = $old_settings != $final_stored;
                return new \WP_REST_Response([
                    'success' => true,
                    'data' => [
                        'message' => $changed ? 'Network settings saved.' : 'No changes to save (or unchanged after write).',
                        'settings_changed' => $changed,
                        'settings' => $this->sanitize_settings_for_response($final_stored),
                        'dropins' => $this->get_all_dropin_statuses(),
                        'update_result' => $result,
                    ],
                ], 200);
            }

            // Unconditional verification (even if $result is false)
            $stored = SettingsStore::get_settings([]);
            $raw_db = $this->raw_db_get_option(ACEREDIS_SETTINGS_OPTION);
            $stored_flag = is_array($stored) ? ($stored['enable_transient_cache'] ?? 'MISS') : 'NA';
            $raw_flag = is_array($raw_db) ? ($raw_db['enable_transient_cache'] ?? 'MISS') : 'NA';
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Logger::trace('Ace-Redis-Cache: post-update verify result=' . wp_json_encode($result) . ' wanted=' . ($sanitized_settings['enable_transient_cache'] ?? 'NA') . ' stored=' . $stored_flag . ' raw=' . $raw_flag);
            }

            // If wanted 1 but stored/raw inconsistent, drive multiple corrective strategies
            if (($sanitized_settings['enable_transient_cache'] ?? 0) == 1 && (int)$stored_flag !== 1) {
                // Step 1: direct SQL update (in-place)
                $forced_sql = $this->force_update_option_row(ACEREDIS_SETTINGS_OPTION, $sanitized_settings);
                $this->purge_option_caches(); // After direct SQL path
                $stored2 = SettingsStore::get_settings([]);
                $stored2_flag = is_array($stored2) ? ($stored2['enable_transient_cache'] ?? 'MISS') : 'NA';
                $raw2 = $this->raw_db_get_option(ACEREDIS_SETTINGS_OPTION);
                $raw2_flag = is_array($raw2) ? ($raw2['enable_transient_cache'] ?? 'MISS') : 'NA';
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    Logger::trace('Ace-Redis-Cache: forced-sql transient stored=' . $stored2_flag . ' raw=' . $raw2_flag . ' forced_result=' . wp_json_encode($forced_sql));
                }
                // Step 2: if raw=1 but stored still 0, forcibly delete option and re-add (WordPress core path) to rebuild caches

    // (override_option_during_save moved to end of class)
                if ((int)$raw2_flag === 1 && (int)$stored2_flag !== 1) {
                    if (defined('WP_DEBUG') && WP_DEBUG) Logger::trace('Ace-Redis-Cache: rewrite fallback delete+add because stored mismatch despite raw=1');
                    SettingsStore::delete(ACEREDIS_SETTINGS_OPTION);
                    SettingsStore::update_settings($raw2);
                    $this->purge_option_caches(); // After delete+add path
                    $stored3 = SettingsStore::get_settings([]);
                    $stored3_flag = is_array($stored3) ? ($stored3['enable_transient_cache'] ?? 'MISS') : 'NA';
                    if (defined('WP_DEBUG') && WP_DEBUG) Logger::trace('Ace-Redis-Cache: rewrite fallback post-add stored=' . $stored3_flag);
                    // Step 2a: if still stale in this request, force a fresh scoped read once more.
                    if ((int)$stored3_flag !== 1 && (int)$raw2_flag === 1) {
                        $stored3b = SettingsStore::get_settings([]);
                        $stored3b_flag = is_array($stored3b) ? ($stored3b['enable_transient_cache'] ?? 'MISS') : 'NA';
                        if (defined('WP_DEBUG') && WP_DEBUG) Logger::trace('Ace-Redis-Cache: post refresh stored=' . $stored3b_flag);
                    }
                }
                // Step 3: final attempt – if still not 1, override return payload but mark warning (so UI reflects true desired state even if get_option stale inside this request)
                $final_check = SettingsStore::get_settings([]);
                $final_flag_check = is_array($final_check) ? ($final_check['enable_transient_cache'] ?? 0) : 0;
                if ((int)$final_flag_check !== 1) {
                    if (defined('WP_DEBUG') && WP_DEBUG) Logger::trace('Ace-Redis-Cache: final mismatch after all corrections – reporting soft success with warning');
                    $response_data = [
                        'message' => 'Saved with warning: transient flag may appear off until next request.',
                        'settings_changed' => true,
                        'settings' => $this->sanitize_settings_for_response(array_merge($sanitized_settings, ['enable_transient_cache' => 1])),
                        'dropins' => $this->get_all_dropin_statuses(),
                        'stored_flag' => $final_flag_check,
                        'raw_flag' => $raw2_flag,
                        'warning' => 'TRANSIENT_FLAG_STALE_READ'
                    ];
                    return new \WP_REST_Response([
                        'success' => true,
                        'data' => $response_data,
                    ], 200);
                }
                $this->saving_settings = false;
                $this->last_saved_settings = null;
                $this->after_update_option = false;
            }

            // Determine final response message
            $this->saving_settings = false;
            $this->last_saved_settings = null;
            $this->after_update_option = false;
            // Force option to be non-autoloaded; cache purges handled inside when change occurs
            $this->ensure_settings_not_autoloaded();
            // Always purge key + meta caches after save to ensure fresh read next request
            $this->purge_option_caches();
            $final_stored = SettingsStore::get_settings([]);
            $final_flag = is_array($final_stored) ? ($final_stored['enable_transient_cache'] ?? 'MISS') : 'NA';
            $changed = $old_settings != $final_stored;
            $msg = $changed ? 'Settings saved.' : 'No changes to save (or unchanged after write).';
            $response_data = [
                'message' => $msg,
                'settings_changed' => $changed,
                'settings' => $this->sanitize_settings_for_response($final_stored),
                'dropins' => $this->get_all_dropin_statuses(),
                'transient_final' => $final_flag,
                'update_result' => $result,
            ];
            return new \WP_REST_Response([
                'success' => true,
                'data' => $response_data,
            ], 200);
            
        } catch (\Exception $e) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => 'Error saving settings: ' . $e->getMessage(),
                'error' => 'EXCEPTION'
            ], 500);
        }
    }

    /**
     * Ensure the settings option is not autoloaded (autoload = 'no') to avoid
     * stale alloptions snapshots causing single-flag toggles to appear reverted.
     */
    private function ensure_settings_not_autoloaded() {
        global $wpdb;
        if (!is_object($wpdb)) return;
        // Check current autoload status
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must read the stored row directly: the cached copy is the thing being checked.
        $row = $wpdb->get_row( $wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", ACEREDIS_SETTINGS_OPTION) );
        $before = $row ? $row->autoload : 'NA';
        if ($before !== 'no') {
            // Update autoload to no for any unexpected value (yes/on/true/empty)
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Flips the autoload flag on this plugin's own option row; the option caches are cleared just below.
            $wpdb->query( $wpdb->prepare("UPDATE {$wpdb->options} SET autoload='no' WHERE option_name=%s", ACEREDIS_SETTINGS_OPTION) );
            if (function_exists('wp_cache_delete')) {
                @wp_cache_delete('alloptions', 'options');
                @wp_cache_delete(ACEREDIS_SETTINGS_OPTION, 'options');
                @wp_cache_delete('notoptions', 'options');
            }
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Logger::trace('Ace-Redis-Cache: normalised autoload (was ' . $before . ') -> no for aceredis_cache_settings');
            }
        } elseif (defined('WP_DEBUG') && WP_DEBUG) {
            Logger::trace('Ace-Redis-Cache: autoload already no for aceredis_cache_settings');
        }
    }

    /**
     * During a save request, override stale in-memory option reads with the just-sanitized value
     * to avoid false mismatch logic and two-step enable behavior.
     */
    public function override_option_during_save($value) {
        if ($this->saving_settings && $this->after_update_option && is_array($this->last_saved_settings)) {
            if (!empty($this->last_saved_settings['enable_transient_cache'])) {
                if (defined('WP_DEBUG') && WP_DEBUG && (!is_array($value) || empty($value['enable_transient_cache']))) {
                    Logger::trace('Ace-Redis-Cache: override_option_during_save supplying in-flight transient=1');
                }
                return $this->last_saved_settings;
            }
        }
        return $value;
    }

    /**
     * Raw DB fetch of an option (bypasses object cache) for debugging stale cache scenarios
     *
     * @param string $option
     * @return mixed|null
     */
    private function raw_db_get_option($option) {
        global $wpdb;
        if (!is_object($wpdb)) return null;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deliberately bypasses the object cache to compare the stored row with the cached value.
        $row = $wpdb->get_row( $wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $option) );
        if (!$row) return null;
        return maybe_unserialize($row->option_value);
    }

    /**
     * Direct SQL update of option row (bypasses update_option logic & object cache) for stubborn mismatch.
     */
    private function force_update_option_row($option, $value) {
        global $wpdb;
        if (!is_object($wpdb)) return false;
        $table = $wpdb->options;
        $serialized = maybe_serialize($value);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Corrective write to this plugin's own option row; the option cache entry is cleared just below.
        $result = $wpdb->update($table, ['option_value' => $serialized], ['option_name' => $option]);
        if (defined('WP_DEBUG') && WP_DEBUG) {
            Logger::trace('Ace-Redis-Cache: force_update_option_row update result=' . wp_json_encode($result));
        }
        // Bust object cache if present
        if (function_exists('wp_cache_delete')) { @wp_cache_delete($option, 'options'); }
        return $result !== false;
    }

    private function sanitize_settings_for_response($settings) {
        if (!is_array($settings)) {
            return [];
        }

        // No secret leaves the server: the Redis password goes, the Cloudflare token is masked.
        return SettingsExtras::redact($settings);
    }
    
    /**
     * Test Redis connection
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    /** The settings as a downloadable export. The password is left out unless asked for. */
    public function export_settings_route($request) {
        return new \WP_REST_Response([
            'success' => true,
            'data' => SettingsPorter::export((bool) $request->get_param('with_password')),
        ], 200);
    }

    /** Import an export file's contents (sent as the "export" parameter, a JSON string). */
    public function import_settings_route($request) {
        $raw = $request->get_param('export');
        if (!is_string($raw) || $raw === '' || strlen($raw) > 262144) {
            return new \WP_Error('aceredis_import_invalid', 'Choose a settings export file first.', ['status' => 400]);
        }
        $data = SettingsPorter::decode($raw);
        if (is_wp_error($data)) {
            $data->add_data(['status' => 400]);
            return $data;
        }
        $result = SettingsPorter::import($data);
        if (is_wp_error($result)) {
            $result->add_data(['status' => $result->get_error_code() === 'aceredis_connection_test_failed' ? 409 : 400]);
            return $result;
        }
        return new \WP_REST_Response([
            'success' => true,
            'data' => $result + ['message' => $result['changed'] ? sprintf('%d settings changed. Reload the page to see them.', count($result['changed'])) : 'Nothing to change.'],
        ], 200);
    }

    public function test_connection($request) {
        try {
            $start_time = microtime(true);
            $settings_now = SettingsStore::get_settings([]);
            if (empty($settings_now['enabled']) || !$this->cache_manager) {
                return new \WP_REST_Response([
                    'success' => false,
                    'message' => 'Cache is disabled',
                    'error' => 'CACHE_DISABLED',
                ], 400);
            }

            $connection = $this->cache_manager->get_redis_connection();
            $redis = $connection ? $connection->get_connection() : null;
            $response_time = round((microtime(true) - $start_time) * 1000, 2);

            if (!$redis) {
                return new \WP_REST_Response([
                    'success' => false,
                    'message' => 'Connection failed',
                    'error' => 'CONNECTION_FAILED',
                ], 500);
            }

            $ping = $redis->ping();
            $result = [
                'connected' => true,
                'status' => $ping ? 'Connected' : 'Ping failed',
                'size' => 0,
                'size_kb' => 0,
                'memory_usage' => 'N/A',
                'server_type' => 'Redis',
                'suggestions' => [],
                'debug_info' => 'Fast ping check; memory/key inventory skipped',
                'response_time' => $response_time . 'ms',
            ];
            
            return new \WP_REST_Response([
                'success' => true,
                'data' => $result
            ], 200);
            
        } catch (\Exception $e) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => 'Connection test failed: ' . $e->getMessage(),
                'error' => 'CONNECTION_FAILED'
            ], 500);
        }
    }
    
    /**
     * Test Redis write/read operations
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public function test_write_read($request) {
        try {
            // Always fetch fresh settings (avoid stale constructor snapshot)
            $settings_now = SettingsStore::get_settings([]);
            // Guard when cache is disabled or manager unavailable
            if (empty($settings_now['enabled']) || !$this->cache_manager) {
                return new \WP_REST_Response([
                    'success' => false,
                    'message' => 'Cache is disabled',
                    'error' => 'CACHE_DISABLED'
                ], 400);
            }
            $connection = $this->cache_manager->get_redis_connection();
            $result = $connection->test_operations();
            
            return new \WP_REST_Response([
                'success' => true,
                'data' => $result
            ], 200);
            
        } catch (\Exception $e) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => 'Write/read test failed: ' . $e->getMessage(),
                'error' => 'WRITE_READ_FAILED'
            ], 500);
        }
    }
    
    /**
     * Flush cache
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public function flush_cache($request) {
        try {
            $settings_now = SettingsStore::get_settings([]);
            // Guard when cache is disabled or manager unavailable
            if (empty($settings_now['enabled']) || !$this->cache_manager) {
                return new \WP_REST_Response([
                    'success' => false,
                    'message' => 'Cache is disabled, nothing to flush',
                    'error' => 'CACHE_DISABLED'
                ], 400);
            }
            $type = $request->get_param('type');
            $this->clear_stats_snapshot();

            if (method_exists($this->cache_manager, 'start_async_cache_clear')) {
                $job = $this->cache_manager->start_async_cache_clear($type === 'blocks' ? 'blocks' : 'all');
                $message = $type === 'blocks'
                    ? 'Block cache purge queued.'
                    : 'Cache purge queued.';

                return new \WP_REST_Response([
                    'success' => true,
                    'message' => $message,
                    'data' => [
                        'message' => $message,
                        'status' => $job['status'] ?? 'queued',
                        'type' => $job['type'] ?? ($type === 'blocks' ? 'blocks' : 'all'),
                        'deleted' => (int) ($job['deleted'] ?? 0),
                        'patterns' => count($job['patterns'] ?? []),
                    ],
                ], 202);
            }

            if ($type === 'blocks') {
                $result = $this->cache_manager->clear_block_cache();
                $message = 'Block cache flushed successfully.';
            } else {
                $result = $this->cache_manager->clear_all_cache();
                $message = 'All cache flushed successfully.';
            }
            
            if ($result) {
                return new \WP_REST_Response([
                    'success' => true,
                    'message' => $message,
                    'data' => [
                        'message' => $message,
                        'status' => $result['status'] ?? 'complete',
                        'deleted' => (int) ($result['cleared'] ?? 0),
                    ]
                ], 200);
            } else {
                return new \WP_REST_Response([
                    'success' => false,
                    'message' => 'Failed to flush cache.',
                    'error' => 'FLUSH_FAILED'
                ], 500);
            }
            
        } catch (\Exception $e) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => 'Cache flush failed: ' . $e->getMessage(),
                'error' => 'EXCEPTION'
            ], 500);
        }
    }

    /**
     * Get background cache purge status.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public function get_flush_cache_status($request) {
        try {
            if (!$this->cache_manager || !method_exists($this->cache_manager, 'get_clear_cache_job_status')) {
                return new \WP_REST_Response([
                    'success' => true,
                    'data' => [
                        'status' => 'idle',
                        'deleted' => 0,
                        'runs' => 0,
                        'patterns' => 0,
                        'pattern_index' => 0,
                    ],
                ], 200);
            }

            $status = $this->cache_manager->get_clear_cache_job_status();
            if (
                method_exists($this->cache_manager, 'process_clear_cache_job')
                && in_array(($status['status'] ?? ''), ['queued', 'running'], true)
            ) {
                $status = $this->cache_manager->process_clear_cache_job(2);
                if (method_exists($this->cache_manager, 'get_clear_cache_job_status')) {
                    $status = $this->cache_manager->get_clear_cache_job_status();
                }
            }

            return new \WP_REST_Response([
                'success' => true,
                'data' => $status,
            ], 200);
        } catch (\Exception $e) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => 'Cache purge status failed: ' . $e->getMessage(),
                'error' => 'FLUSH_STATUS_FAILED',
            ], 500);
        }
    }
    
    /**
     * Get cache statistics
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public function get_cache_stats($request) {
        try {
            $settings_now = SettingsStore::get_settings([]);
            // Guard when cache is disabled or manager unavailable
            if (empty($settings_now['enabled']) || !$this->cache_manager) {
                return new \WP_REST_Response([
                    'success' => true,
                    'data' => [
                        'total_keys' => 0,
                        'cache_keys' => 0,
                        'memory_usage' => 0,
                        'memory_usage_human' => '0 B',
                        'note' => 'Cache disabled'
                    ]
                ], 200);
            }
            $force_refresh = !empty($request->get_param('refresh'));
            if (!$force_refresh) {
                $cached_stats = get_transient($this->stats_cache_key);
                if (is_array($cached_stats)) {
                    return new \WP_REST_Response([
                        'success' => true,
                        'data' => $cached_stats
                    ], 200);
                }
            }

            $stats = $this->cache_manager->get_cache_stats();
            set_transient($this->stats_cache_key, $stats, $this->stats_cache_ttl);
            
            return new \WP_REST_Response([
                'success' => true,
                'data' => $stats
            ], 200);
            
        } catch (\Exception $e) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => 'Failed to get cache stats: ' . $e->getMessage(),
                'error' => 'STATS_FAILED'
            ], 500);
        }
    }
    
    /**
     * Run system diagnostics
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public function run_diagnostics($request) {
        try {
            $settings_now = SettingsStore::get_settings([]);
            $diagnostics = new Diagnostics($this->redis_connection, $this->cache_manager, $settings_now);
            $result = $diagnostics->get_full_diagnostics();
            $this->clear_stats_snapshot();
            
            return new \WP_REST_Response([
                'success' => true,
                'data' => $result
            ], 200);
            
        } catch (\Exception $e) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => 'Diagnostics failed: ' . $e->getMessage(),
                'error' => 'DIAGNOSTICS_FAILED'
            ], 500);
        }
    }

    private function clear_stats_snapshot() {
        delete_transient($this->stats_cache_key);
    }
    
    /**
     * Simple flush cache endpoint handler (as requested in requirements)
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public function simple_flush_cache($request) {
        try {
            // Check if cache is enabled first
            $settings = SettingsStore::get_settings([]);
            if (empty($settings['enabled'])) {
                return new \WP_REST_Response([
                    'success' => false,
                    'message' => 'Cache is disabled, nothing to flush',
                    'timestamp' => current_time('mysql')
                ], 400);
            }
            
            // Queue cache clear using the cache manager.
            $result = method_exists($this->cache_manager, 'start_async_cache_clear')
                ? $this->cache_manager->start_async_cache_clear('all')
                : $this->cache_manager->clear_all_cache();
            $this->clear_stats_snapshot();
            
            return new \WP_REST_Response([
                'success' => true,
                'message' => 'Cache purge queued',
                'data' => [
                    'message' => 'Cache purge queued',
                    'status' => $result['status'] ?? 'queued',
                    'deleted' => (int) ($result['deleted'] ?? ($result['cleared'] ?? 0)),
                ],
                'timestamp' => current_time('mysql')
            ], 202);
            
        } catch (\Exception $e) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => 'Failed to flush cache: ' . $e->getMessage(),
                'error' => 'CACHE_FLUSH_FAILED'
            ], 500);
        }
    }
    
    /**
     * Simple status endpoint handler (as requested in requirements)
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public function get_simple_status($request) {
        try {
            // Check if cache is enabled first
            $settings = SettingsStore::get_settings([]);
            if (empty($settings['enabled'])) {
                return new \WP_REST_Response([
                    'success' => true,
                    'redis_connected' => false,
                    'cache_entries' => 0,
                    'message' => 'Cache is disabled',
                    'timestamp' => current_time('mysql')
                ], 200);
            }
            
            // Get Redis connection status
            $redis_connection = $this->cache_manager->get_redis_connection();
            $connection_status = $redis_connection->get_status();
            
            // Get cache statistics
            $cache_stats = $this->cache_manager->get_cache_stats();
            
            return new \WP_REST_Response([
                'success' => true,
                'redis_connected' => $connection_status['connected'],
                'cache_entries' => $cache_stats['total_keys'] ?? 0,
                'timestamp' => current_time('mysql')
            ], 200);
            
        } catch (\Exception $e) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => 'Failed to get status: ' . $e->getMessage(),
                'error' => 'STATUS_CHECK_FAILED'
            ], 500);
        }
    }
    
    /**
     * Block cache counters for the last N days (default 7).
     */
    public function get_block_cache_stats($request) {
        $bc = BlockCache::instance();
        $days = max(1, min(8, (int) ($request->get_param('days') ?: 7)));
        return rest_ensure_response([
            'success' => true,
            'enabled' => $bc !== null && BlockCache::is_enabled(SettingsStore::get_settings([]) ?: []),
            'legacy_module' => BlockCache::legacy_module_active(),
            'stats' => $bc ? $bc->get_stats($days) : null,
        ]);
    }

    /**
     * Retire every cached block and purge the pages that showed them.
     */
    public function flush_block_cache($request) {
        $bc = BlockCache::instance();
        if (!$bc) {
            return new \WP_Error('block_cache_unavailable', 'Block cache is not running (Redis unavailable or the legacy mu-plugin is active).', ['status' => 409]);
        }
        $ok = $bc->flush(true);
        $bc->on_shutdown();
        return rest_ensure_response(['success' => (bool) $ok, 'message' => $ok ? 'Block cache flushed' : 'Block cache flush failed']);
    }

    /**
     * Simple metrics endpoint handler for admin dashboard
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public function get_simple_metrics($request) {
        try {
            // Get basic metrics without heavy operations
            $metrics = [
                'cache_hit_rate' => '--',
                'total_keys' => 0,
                'memory_usage' => '--',
                'uptime' => '--',
                'connected_clients' => '--',
                'ops_per_sec' => '--',
                'response_time' => '--',
                'cache_enabled' => true,
                // Plugin-specific counts (filled when CacheManager available)
                'plugin_total_keys' => 0,
                'plugin_page_keys' => 0,
                'plugin_block_keys' => 0
            ];
            
            // Optional lightweight mode to avoid heavy scans during auto-refresh
            $light = false;
            $scope = $request->get_param('scope');
            if ($scope && is_string($scope)) {
                $light = strtolower($scope) === 'basic' || strtolower($scope) === 'light';
            } else {
                $light = filter_var($request->get_param('light'), FILTER_VALIDATE_BOOLEAN);
            }
            
            // Check if cache is enabled before attempting any connections
            $settings = SettingsStore::get_settings([]);
            if (empty($settings['enabled'])) {
                $metrics['cache_enabled'] = false;
                return new \WP_REST_Response([
                    'success' => true,
                    'data' => $metrics,
                    'message' => 'Cache is disabled',
                    'timestamp' => current_time('mysql')
                ], 200);
            }
            
            // Try to get metrics if cache manager is available and cache is enabled
            if ($this->cache_manager) {
                try {
                    $connection = $this->cache_manager->get_redis_connection();
                    if ($connection) {
                        $redis_instance = $connection->get_connection();
                        if ($redis_instance) {
                            // Measure ping latency for response_time without heavy INFO calls
                            $start_time = microtime(true);
                            try { $redis_instance->ping(); } catch (\Exception $e) {}
                            $response_time = round((microtime(true) - $start_time) * 1000, 2);

                            // Use robust status helper that handles restricted providers
                            $status = $connection->get_status();

                            // Cache hit rate: attempt from INFO stats; if unavailable, leave '--'
                            $hits = 0; $misses = 0; $total_keys = 0; $ops = '--';
                            try {
                                $info_stats = $redis_instance->info('stats');
                                if (is_array($info_stats)) {
                                    $hits = (int)($info_stats['keyspace_hits'] ?? 0);
                                    $misses = (int)($info_stats['keyspace_misses'] ?? 0);
                                    $ops = $info_stats['instantaneous_ops_per_sec'] ?? '--';
                                }
                                $keyspace = $redis_instance->info('keyspace');
                                if (is_array($keyspace)) {
                                    foreach ($keyspace as $k => $v) {
                                        if (strpos((string)$k, 'db') === 0) {
                                            if (is_array($v) && isset($v['keys'])) { $total_keys += (int)$v['keys']; }
                                            elseif (is_string($v) && preg_match('/keys=(\d+)/', $v, $m)) { $total_keys += (int)$m[1]; }
                                        }
                                    }
                                }
                            } catch (\Exception $e) {}

                            $den = $hits + $misses;
                            $hit_rate = $den > 0 ? round(($hits / $den) * 100, 1) . '%' : '--';

                            $metrics['cache_hit_rate'] = $hit_rate;
                            $metrics['total_keys'] = $total_keys;
                            $metrics['memory_usage'] = $status['memory_usage'] ?? ($status['used_memory_human'] ?? '--');
                            // Convert uptime seconds to human-readable format
                            $metrics['uptime'] = $this->format_uptime_safe($status['uptime'] ?? null);
                            $metrics['connected_clients'] = $status['connected_clients'] ?? '--';
                            $metrics['ops_per_sec'] = $ops;
                            $metrics['response_time'] = $response_time . 'ms';

                            // Heavy plugin metrics only when not in lightweight mode
                            if (!$light) {
                                try {
                                    $page_keys = 0;
                                    $block_keys = 0;
                                    $page_keys += count($this->cache_manager->scan_keys('page_cache:*'));
                                    $page_keys += count($this->cache_manager->scan_keys('page_cache_min:*'));
                                    $block_keys = count($this->cache_manager->scan_keys('block_cache:*'));

                                    $plugin = [
                                        'plugin_page_keys' => $page_keys,
                                        'plugin_block_keys' => $block_keys,
                                        'plugin_total_keys' => $page_keys + $block_keys,
                                    ];

                                    $mem = $this->cache_manager->get_memory_usage_breakdown();
                                    $plugin['plugin_memory_total'] = $mem['total_human'];
                                    $plugin['plugin_memory_page'] = $mem['page_human'];
                                    $plugin['plugin_memory_minified'] = $mem['minified_human'];
                                    $plugin['plugin_memory_blocks'] = $mem['blocks_human'];
                                    $plugin['plugin_memory_transients'] = $mem['transients_human'];

                                    $metrics = array_merge($metrics, $plugin);
                                } catch (\Exception $e) {
                                    // Leave defaults if scan fails
                                }
                            }
                        }
                    }
                } catch (\Exception $e) {
                    // Log error but continue with default metrics
                }
            } else {
                // Try to create a temporary Redis connection directly only if cache is enabled
                if (!empty($settings['enabled'])) {
                    try {
                        if (class_exists('\\Redis', false) && !empty($settings['host']) && !empty($settings['port'])) {
                            $redis = new \Redis();
                            // Connect the way the plugin's own connection does: socket, username and database included.
                            $effective = ConnectionSettings::effective((array) $settings);
                            $socket = ConnectionSettings::page_store_socket((array) $settings);
                            $cluster = ClusterAdapter::seeds((array) $settings);
                            $primary = $cluster ? null : Sentinel::endpoint((array) $settings);
                            if ($cluster) {
                                // Redis Cluster: the adapter answers info() across every primary.
                                $redis = ClusterAdapter::open($cluster, RedisConnection::cluster_options((array) $settings, 2.0));
                                $connected = (bool) $redis;
                            } elseif (is_array($primary)) {
                                $connected = $redis->connect($primary['host'], (int) $primary['port'], 2);
                            } elseif ($primary === false) {
                                $connected = false; // Sentinel is configured but named no primary.
                            } else {
                                $connected = ($socket !== '' && @is_readable($socket))
                                    ? $redis->connect($socket, 0, 2)
                                    : $redis->connect($settings['host'], $settings['port'], 2); // 2 second timeout
                            }
                            
                            if ($connected && ((string) $effective['username'] !== '' || !empty($settings['password']))) {
                                $auth_result = ConnectionSettings::authenticate($redis, (string) $effective['username'], (string) ($settings['password'] ?? ''));
                            }
                            if ($connected && (int) $effective['database'] > 0) {
                                $redis->select((int) $effective['database']);
                            }
                            
                            if ($connected) {
                                $start_time = microtime(true);
                                $info = $redis->info();
                                $keyspace_info = $redis->info('keyspace');
                                $stats_info = $redis->info('stats');
                                $clients_info = $redis->info('clients');
                                $memory_info = $redis->info('memory');
                                $server_info = $redis->info('server');
                                $response_time = round((microtime(true) - $start_time) * 1000, 2);
                                
                                if ($info) {
                                    $stats = $info['Stats'] ?? $info['stats'] ?? $stats_info ?? [];
                                    $memory = $info['Memory'] ?? $info['memory'] ?? $memory_info ?? [];
                                    $clients = $info['Clients'] ?? $info['clients'] ?? $clients_info ?? [];
                                    $server = $info['Server'] ?? $info['server'] ?? $server_info ?? [];
                                    
                                    $hits = (int) ($stats['keyspace_hits'] ?? ($info['keyspace_hits'] ?? 0));
                                    $misses = (int) ($stats['keyspace_misses'] ?? ($info['keyspace_misses'] ?? 0));
                                    $den = $hits + $misses;
                                    $hit_rate = $den > 0 ? round(($hits / $den) * 100, 1) . '%' : '--';
                                    
                                    $total_keys = 0;
                                    if ($keyspace_info) {
                                        foreach ($keyspace_info as $key => $value) {
                                            if (strpos((string)$key, 'db') === 0) {
                                                if (is_array($value) && isset($value['keys'])) {
                                                    $total_keys += (int) $value['keys'];
                                                } elseif (is_string($value) && preg_match('/keys=(\d+)/', $value, $matches)) {
                                                    $total_keys += (int) $matches[1];
                                                }
                                            }
                                        }
                                    }
                                    
                                    $metrics = [
                                        'cache_hit_rate' => $hit_rate,
                                        'total_keys' => $total_keys,
                                        'memory_usage' => $memory['used_memory_human'] ?? ($info['used_memory_human'] ?? '--'),
                                        'uptime' => isset($server['uptime_in_seconds']) ? $this->format_uptime_safe($server['uptime_in_seconds']) : (isset($info['uptime_in_seconds']) ? $this->format_uptime_safe($info['uptime_in_seconds']) : '--'),
                                        'connected_clients' => $clients['connected_clients'] ?? ($info['connected_clients'] ?? '--'),
                                        'ops_per_sec' => $stats['instantaneous_ops_per_sec'] ?? ($info['instantaneous_ops_per_sec'] ?? '--'),
                                        'response_time' => $response_time . 'ms'
                                    ];

                                    // Without CacheManager we avoid heavy SCANs; leave plugin_* counts at defaults
                                }
                                $redis->close();
                            } else {
                                // Direct Redis connection failed
                            }
                        } else {
                            // Missing Redis host or port in settings
                        }
                    } catch (\Exception $e) {
                        // Log error but continue with default metrics
                    }
                } else {
                    // Cache is disabled, not attempting direct Redis connection
                }
            }
            
            return new \WP_REST_Response([
                'success' => true,
                'data' => $metrics,
                'timestamp' => current_time('mysql')
            ], 200);
            
        } catch (\Exception $e) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => 'Failed to get metrics: ' . $e->getMessage(),
                'error' => 'METRICS_FAILED',
                'data' => [
                    'cache_hit_rate' => '--',
                    'total_keys' => 0,
                    'memory_usage' => '--',
                    'uptime' => '--',
                    'connected_clients' => '--',
                    'ops_per_sec' => '--',
                    'response_time' => '--'
                ]
            ], 500);
        }
    }

    /**
     * Heavy plugin memory metrics computed on-demand via separate endpoint
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public function get_plugin_memory_metrics($request) {
        try {
            $settings_now = SettingsStore::get_settings([]);
            if (empty($settings_now['enabled']) || !$this->cache_manager) {
                return new \WP_REST_Response([
                    'success' => false,
                    'message' => 'Cache is disabled'
                ], 200);
            }

            // Compute key counts
            $page_keys = 0;
            $block_keys = 0;
            try {
                $page_keys += count($this->cache_manager->scan_keys('page_cache:*'));
                $page_keys += count($this->cache_manager->scan_keys('page_cache_min:*'));
                $block_keys = count($this->cache_manager->scan_keys('block_cache:*'));
            } catch (\Exception $e) {
                // continue; leave counts as 0
            }

            // Compute memory breakdown
            $plugin = [
                'plugin_page_keys' => $page_keys,
                'plugin_block_keys' => $block_keys,
                'plugin_total_keys' => $page_keys + $block_keys,
            ];
            try {
                $mem = $this->cache_manager->get_memory_usage_breakdown();
                $plugin['plugin_memory_total'] = $mem['total_human'] ?? '--';
                $plugin['plugin_memory_page'] = $mem['page_human'] ?? '';
                $plugin['plugin_memory_minified'] = $mem['minified_human'] ?? '';
                $plugin['plugin_memory_blocks'] = $mem['blocks_human'] ?? '';
                $plugin['plugin_memory_transients'] = $mem['transients_human'] ?? '';
            } catch (\Exception $e) {
                // leave defaults
            }

            return new \WP_REST_Response([
                'success' => true,
                'data' => $plugin,
                'timestamp' => current_time('mysql')
            ], 200);
        } catch (\Exception $e) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => 'Failed to compute plugin memory: ' . $e->getMessage(),
                'error' => 'PLUGIN_MEMORY_FAILED'
            ], 500);
        }
    }
    
    /**
     * Sanitize settings array
     *
     * @param array $input Raw input data
     * @return array Sanitized settings
     */
    /** A TTL cap in seconds: 0 (off) or 60 to 2592000 (30 days). */
    public static function sanitize_max_ttl($value) {
        $v = (int) $value;
        if ($v <= 0) { return 0; }
        return max(60, min(2592000, $v));
    }

    private function sanitize_settings($input) {
        $sanitized = [];
        
        $sanitized['enabled'] = !empty($input['enabled']) ? 1 : 0;
        $sanitized['mode'] = in_array($input['mode'] ?? 'full', ['full', 'object']) ? ($input['mode'] ?? 'full') : 'full';
        // Provide safe defaults for potentially missing fields
        $sanitized['host'] = sanitize_text_field($input['host'] ?? '127.0.0.1');
        $sanitized['port'] = intval($input['port'] ?? 6379);
        $sanitized['password'] = sanitize_text_field($input['password'] ?? '');
        // Back-compat base TTL; UI may only send ttl_page/ttl_object
        $base_ttl = isset($input['ttl']) ? intval($input['ttl']) : 3600;
        $sanitized['ttl'] = max(60, $base_ttl);
    // Dual-cache support
    $sanitized['enable_page_cache'] = !empty($input['enable_page_cache']) ? 1 : 0;
    $sanitized['enable_object_cache'] = !empty($input['enable_object_cache']) ? 1 : 0;
    $sanitized['ttl_page'] = max(60, intval($input['ttl_page'] ?? $sanitized['ttl']));
    $sanitized['ttl_object'] = max(60, intval($input['ttl_object'] ?? $sanitized['ttl']));
        $sanitized['enable_tls'] = !empty($input['enable_tls']) ? 1 : 0;
        $sanitized['enable_block_caching'] = !empty($input['enable_block_caching']) ? 1 : 0;
        $sanitized['enable_transient_cache'] = !empty($input['enable_transient_cache']) ? 1 : 0;
        // Conditional object-cache.php deployment: only if we control or no foreign drop-in exists
        $sanitized['enable_object_cache_dropin'] = 0;
        if ($sanitized['enable_transient_cache']) {
            $dropin_target = trailingslashit(WP_CONTENT_DIR) . 'object-cache.php';
            $ours = false; $foreign = false;
            if (file_exists($dropin_target)) {
                $contents = @file_get_contents($dropin_target);
                if ($contents !== false) {
                    if (strpos($contents, 'Ace Redis Cache Drop-In') !== false) {
                        $ours = true;
                    } else {
                        $foreign = true; // another cache (e.g., W3TC, Redis Object Cache, etc.)
                    }
                }
            }
            if ($ours || !$foreign) {
                $sanitized['enable_object_cache_dropin'] = 1;
            } else {
                // Leave disabled to avoid clobbering existing drop-in
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    Logger::trace('Ace-Redis-Cache: Detected foreign object-cache.php drop-in; not replacing.');
                }
            }
        }
        $sanitized['enable_minification'] = !empty($input['enable_minification']) ? 1 : 0;
        $sanitized['enable_compression'] = !empty($input['enable_compression']) ? 1 : 0;
        $method = sanitize_text_field($input['compression_method'] ?? 'brotli');
        $sanitized['compression_method'] = in_array($method, ['brotli','gzip'], true) ? $method : 'brotli';
        $available_methods = [];
        if (function_exists('brotli_compress')) { $available_methods[] = 'brotli'; }
        if (function_exists('gzencode') || function_exists('gzcompress')) { $available_methods[] = 'gzip'; }
        if (!empty($sanitized['enable_compression'])) {
            if (count($available_methods) === 1) {
                // Auto-select the only available compression method.
                $sanitized['compression_method'] = $available_methods[0];
            } elseif (!empty($available_methods) && !in_array($sanitized['compression_method'], $available_methods, true)) {
                // Selected method unavailable in this PHP runtime; fall back deterministically.
                $sanitized['compression_method'] = in_array('brotli', $available_methods, true) ? 'brotli' : $available_methods[0];
            } elseif (empty($available_methods)) {
                // No codec available at runtime; keep pages readable by disabling compression.
                $sanitized['enable_compression'] = 0;
            }
        }
        
        // Sanitize exclusion patterns
        $sanitized['custom_cache_exclusions'] = sanitize_textarea_field($input['custom_cache_exclusions'] ?? '');
        $sanitized['custom_transient_exclusions'] = sanitize_textarea_field($input['custom_transient_exclusions'] ?? '');
        $sanitized['custom_content_exclusions'] = sanitize_textarea_field($input['custom_content_exclusions'] ?? '');
        $sanitized['exclude_sitemaps'] = !empty($input['exclude_sitemaps']) ? 1 : 0;
        $sanitized['excluded_blocks'] = sanitize_textarea_field($input['excluded_blocks'] ?? '');
        // New: allow excluding common basic blocks via checkbox
        $sanitized['exclude_basic_blocks'] = !empty($input['exclude_basic_blocks']) ? 1 : 0;

    // Unified dynamic runtime mode: use excluded blocks as dynamic placeholders
    $sanitized['dynamic_excluded_blocks'] = !empty($input['dynamic_excluded_blocks']) ? 1 : 0;
    // Browser cache control (public max-age headers for page cache hits)
    $sanitized['enable_browser_cache_headers'] = !empty($input['enable_browser_cache_headers']) ? 1 : 0;
    $sanitized['browser_cache_max_age'] = max(60, intval($input['browser_cache_max_age'] ?? ($sanitized['ttl_page'] ?? 3600)));
    $sanitized['send_cache_meta_headers'] = !empty($input['send_cache_meta_headers']) ? 1 : 0; // X-Ace* diagnostic headers
    // Dynamic microcache and OPcache helpers
    $sanitized['enable_dynamic_microcache'] = !empty($input['enable_dynamic_microcache']) ? 1 : 0;
    $sanitized['dynamic_microcache_ttl'] = max(1, min(60, intval($input['dynamic_microcache_ttl'] ?? 10)));
    $sanitized['enable_opcache_helpers'] = !empty($input['enable_opcache_helpers']) ? 1 : 0;
    // Static asset cache (long-lived cache-control headers for images/css/js/fonts)
    $sanitized['enable_static_asset_cache'] = !empty($input['enable_static_asset_cache']) ? 1 : 0;
    $static_ttl_in = isset($input['static_asset_cache_ttl']) ? intval($input['static_asset_cache_ttl']) : 604800; // 7 days default
    // Clamp to 1 day .. 1 year
    if ($static_ttl_in < 86400) { $static_ttl_in = 86400; }
    if ($static_ttl_in > 31536000) { $static_ttl_in = 31536000; }
    $sanitized['static_asset_cache_ttl'] = $static_ttl_in;
    $sanitized['enable_asset_proxy_cache'] = 0;
    $sanitized['asset_proxy_cache_ttl'] = $static_ttl_in;
    $sanitized['manage_static_cache_via_htaccess'] = !empty($input['manage_static_cache_via_htaccess']) ? 1 : 0;
    $sanitized['prefer_existing_static_cache_headers'] = !empty($input['prefer_existing_static_cache_headers']) ? 1 : 0;
    // WooCommerce performance settings
    // Signed-in front-end page cache and the wp-admin query cache.
    $sanitized['page_cache_logged_in'] = !empty($input['page_cache_logged_in']) ? 1 : 0;
    $sanitized['page_cache_li_admins'] = !empty($input['page_cache_li_admins']) ? 1 : 0;
    $sanitized['page_cache_li_editors'] = !empty($input['page_cache_li_editors']) ? 1 : 0;
    $sanitized['page_cache_li_readers'] = !empty($input['page_cache_li_readers']) ? 1 : 0;
    $sanitized['wc_page_cache_customers'] = !empty($input['wc_page_cache_customers']) ? 1 : 0;
    $sanitized['admin_query_cache'] = !empty($input['admin_query_cache']) ? 1 : 0;
    $sanitized['member_object_cache_read'] = !empty($input['member_object_cache_read']) ? 1 : 0;
    $sanitized['admin_object_cache_read'] = !empty($input['admin_object_cache_read']) ? 1 : 0;
    $sanitized['wc_object_cache_read'] = !empty($input['wc_object_cache_read']) ? 1 : 0;
    $sanitized['admin_query_cache_ttl'] = max(30, min(3600, (int) ($input['admin_query_cache_ttl'] ?? 300)));
    $sanitized['wc_skip_cart_cookies'] = !empty($input['wc_skip_cart_cookies']) ? 1 : 0;
    $sanitized['wc_disable_persistent_cart'] = !empty($input['wc_disable_persistent_cart']) ? 1 : 0;
    $sanitized['wc_skip_children_on_archives'] = !empty($input['wc_skip_children_on_archives']) ? 1 : 0;
    $sanitized['wc_skip_composite_sync_on_archives'] = !empty($input['wc_skip_composite_sync_on_archives']) ? 1 : 0;
    $sanitized['wc_cache_url_exclusions'] = !empty($input['wc_cache_url_exclusions']) ? 1 : 0;
    $sanitized['wc_gla_disable_notification_pill'] = !empty($input['wc_gla_disable_notification_pill']) ? 1 : 0;
    $sanitized['wc_disable_blocks_animation_translate'] = !empty($input['wc_disable_blocks_animation_translate']) ? 1 : 0;
    $sanitized['wc_variation_threshold'] = max(1, min(100, (int) ($input['wc_variation_threshold'] ?? 15)));
    $sanitized['wc_action_scheduler_time_limit'] = max(5, min(120, (int) ($input['wc_action_scheduler_time_limit'] ?? 15)));
    $sanitized['wc_action_scheduler_batch_size'] = max(1, min(100, (int) ($input['wc_action_scheduler_batch_size'] ?? 10)));
    // Smart WooCommerce caching (warm-on-flush + stale-while-revalidate).
    $sanitized['wc_smart_cache'] = !empty($input['wc_smart_cache']) ? 1 : 0;
    $sanitized['wc_warm_count'] = max(0, min(100, (int) ($input['wc_warm_count'] ?? 20)));
    $sanitized['page_cache_grace'] = max(0, min(86400, (int) ($input['page_cache_grace'] ?? 3600)));
    $sanitized['page_cache_ttl_jitter'] = max(0, min(50, (int) ($input['page_cache_ttl_jitter'] ?? 0)));
    $sanitized['object_cache_max_ttl'] = self::sanitize_max_ttl($input['object_cache_max_ttl'] ?? 86400);
    $sanitized['page_cache_max_ttl'] = self::sanitize_max_ttl($input['page_cache_max_ttl'] ?? 0);
    $sanitized['optimize_lazy_images'] = !empty($input['optimize_lazy_images']) ? 1 : 0;
    $sanitized = array_merge($sanitized, BlockCache::sanitize_settings($input));
        // Connection options, edge headers, Varnish and Cloudflare each sanitise their own keys.
        $sanitized = array_merge($sanitized, SettingsExtras::sanitize((array) $input, (array) SettingsStore::get_settings([])));

        // Optional compression level overrides
        if (isset($input['brotli_level_object'])) $sanitized['brotli_level_object'] = intval($input['brotli_level_object']);
        if (isset($input['brotli_level_page'])) $sanitized['brotli_level_page'] = intval($input['brotli_level_page']);
        if (isset($input['gzip_level_object'])) $sanitized['gzip_level_object'] = intval($input['gzip_level_object']);
        if (isset($input['gzip_level_page'])) $sanitized['gzip_level_page'] = intval($input['gzip_level_page']);
        if (isset($input['min_compress_size'])) $sanitized['min_compress_size'] = max(0, intval($input['min_compress_size']));
        
        return $sanitized;
    }

    /**
     * Purge related option/object cache keys after a settings mutation.
     * Required keys: aceredis_cache_settings, alloptions, notoptions.
     */
    private function purge_option_caches() {
        if (!function_exists('wp_cache_delete')) { return; }
        @wp_cache_delete(ACEREDIS_SETTINGS_OPTION, 'options');
        @wp_cache_delete('alloptions', 'options');
        @wp_cache_delete('notoptions', 'options');
    }
}
