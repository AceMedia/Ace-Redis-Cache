<?php
/**
 * Cache Manager Class
 * 
 * Handles cache operations, exclusion logic, and performance monitoring
 * for both full-page and object caching modes.
 *
 * @package AceMedia\RedisCache
 * @since 0.5.0
 */

namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) exit;

class CacheManager {
    
    private $redis_connection;
    private $settings;
    // Stop page-cache I/O after a failed read for the rest of this request.
    private $page_cache_read_failed = false;
    private $cache_prefix = 'page_cache:';
    private $minified_cache_prefix = 'page_cache_min:';
    private $compression_marker_prefixes = ['br:' => 'brotli', 'gz:' => 'gzip', 'raw:' => 'raw'];
    private $clear_job_option = 'aceredis_cache_clear_job';
    private $clear_job_hook = 'aceredis_cache_process_clear_job';

    /**
     * Compression level filters usage examples
     *
     * Example override in theme or mu-plugin:
     *
     * add_filter('aceredis_brotli_level_page', function() { return 11; });
     * add_filter('aceredis_brotli_level_object', function() { return 6; });
     * add_filter('aceredis_gzip_level_page', function() { return 7; });
     * add_filter('aceredis_min_compress_size', function($size) { return 1024; });
     */
    
    /**
     * Get prefixes that represent keys managed by this plugin for reporting/cleanup.
     * Allows customization via the 'aceredis_cache_reporting_prefixes' filter.
     *
     * @return array Associative array label => prefix (without wildcard)
     */
    /**
     * This site's normalized host (as embedded in every page-cache key). Mirrors
     * AceRedisCache::normalize_cache_host(): lowercase, port stripped.
     */
    private function site_page_host() {
        $host = strtolower(trim((string) (wp_parse_url(home_url('/'), PHP_URL_HOST) ?: '')));
        return $host === '' ? '' : (preg_replace('/:\d+$/', '', $host) ?: '');
    }

    /**
     * Scope a page-key prefix to THIS site. Page keys embed the host
     * (prefix + path:scheme:device:HOST:vN), but broad purges/stats used bare
     * "prefix*" patterns — on a shared Redis DB that reads AND DELETES every
     * site's pages. Callers append '*', so return "prefix*:host:v".
     */
    private function scoped_page_prefix($prefix) {
        $host = $this->site_page_host();
        return $host === '' ? $prefix : $prefix . '*:' . $host . ':v';
    }

    private function get_reporting_prefixes() {
        $prefixes = [
            'page' => $this->scoped_page_prefix($this->cache_prefix),
            'minified' => $this->scoped_page_prefix($this->minified_cache_prefix),
            'meta' => $this->scoped_page_prefix('page_cache_meta:' . $this->cache_prefix),
            'blocks' => 'block_cache:',
        ];
        
        // Include transients only if this feature is enabled
        if (!empty($this->settings['enable_transient_cache'])) {
            // Group both single-site and network site transients under one label
            $prefixes['transients'] = ['transient:', 'site_transient:'];
        }
        
        /**
         * Filter the list of prefixes used by the plugin for metrics and cleanup.
         *
         * @param array $prefixes  Associative array of label => prefix
         * @param array $settings  Plugin settings array
         */
        return apply_filters('aceredis_cache_reporting_prefixes', $prefixes, $this->settings);
    }
    
    /**
     * Constructor
     *
     * @param RedisConnection $redis_connection Redis connection instance
     * @param array $settings Cache settings
     */
    public function __construct($redis_connection, $settings) {
        $this->redis_connection = $redis_connection;
        $this->settings = $settings;
        add_action($this->clear_job_hook, [$this, 'process_clear_cache_job']);
        // After an outage in which an invalidation was missed, clear this site's pages once.
        if ($redis_connection instanceof RedisConnection) {
            RedisConnection::set_page_recovery([$this, 'flush_site_pages_after_outage']);
        }
    }

    /**
     * A delete, flush or replacement write did not reach Redis: if that is because Redis is
     * unreachable, remember it so the stale entry is flushed when Redis returns.
     *
     * @param bool $always False for stores, which only matter on requests that change content.
     */
    public function note_missed_write($always = true) {
        if (!$this->redis_connection || !method_exists($this->redis_connection, 'is_unavailable')
            || !$this->redis_connection->is_unavailable() || !class_exists('\\Redis', false)) {
            return;
        }
        if ($always || OutageMarker::write_matters()) {
            OutageMarker::note();
        }
    }

    /**
     * This site's cached pages and block fragments, cleared once after Redis comes back from
     * an outage during which an invalidation was missed. Never another site's keys.
     *
     * @return bool False when Redis could not be reached, so the marker is kept.
     */
    public function flush_site_pages_after_outage() {
        if (!$this->redis_connection->get_connection()) {
            // A Redis Cluster with a primary down counts as down: the pages on the other
            // primaries could not be cleared either, so clear them once every primary is back.
            if (ClusterAdapter::seeds((array) $this->settings)) {
                OutageMarker::note();
            }
            return false;
        }
        // The marker is one file for the whole install, so on a network every site's pages go,
        // each by its own host. Still nothing that belongs to another install.
        $hosts = [$this->site_page_host()];
        if (is_multisite() && function_exists('get_sites')) {
            foreach ((array) get_sites(['number' => 500]) as $site) {
                $hosts[] = strtolower((string) preg_replace('/:\d+$/', '', (string) $site->domain));
            }
        }
        foreach (array_unique(array_filter($hosts)) as $host) {
            foreach ([$this->cache_prefix, $this->minified_cache_prefix, 'page_cache_meta:' . $this->cache_prefix, 'ace:1:fresh:' . $this->cache_prefix] as $prefix) {
                $this->delete_keys_non_blocking($this->scan_keys($prefix . '*:' . $host . ':v*'));
            }
        }
        if (class_exists(__NAMESPACE__ . '\\BlockCache') && ($blocks = BlockCache::instance()) && method_exists($blocks, 'flush')) {
            try { $blocks->flush(false); } catch (\Throwable $t) {}
        }
        do_action('aceredis_outage_recovered');
        return true;
    }
    
    /**
     * Get cache exclusions from settings
     *
     * @return array Array of exclusion patterns
     */
    public function get_cache_exclusions() {
        $exclusions = [];
        
        // Get custom exclusions from settings
        $custom_exclusions = $this->settings['custom_cache_exclusions'] ?? '';
        if (!empty($custom_exclusions)) {
            $lines = explode("\n", $custom_exclusions);
            foreach ($lines as $line) {
                $line = trim($line);
                if (!empty($line) && !StringHelper::starts_with($line, '#')) {
                    $exclusions[] = $line;
                }
            }
        }
        
        return $exclusions;
    }
    
    /**
     * Get transient exclusions from settings
     *
     * @return array Array of transient exclusion patterns
     */
    public function get_transient_exclusions() {
        $exclusions = [];
        
        // Get custom transient exclusions from settings
        $custom_exclusions = $this->settings['custom_transient_exclusions'] ?? '';
        if (!empty($custom_exclusions)) {
            $lines = explode("\n", $custom_exclusions);
            foreach ($lines as $line) {
                $line = trim($line);
                if (!empty($line) && !StringHelper::starts_with($line, '#')) {
                    $exclusions[] = $line;
                }
            }
        }

        /**
         * Filter transient exclusion patterns before they are applied.
         *
         * @param array $exclusions Current transient exclusion patterns.
         * @param array $settings   Plugin settings.
         */
        $exclusions = apply_filters('aceredis_cache_transient_exclusions', $exclusions, $this->settings);

        return array_values(array_unique(array_filter((array) $exclusions)));
    }
    
    /**
     * Get content exclusions from settings
     *
     * @return array Array of content exclusion patterns
     */
    public function get_content_exclusions() {
        $exclusions = [];
        
        // Get custom content exclusions from settings
        $custom_exclusions = $this->settings['custom_content_exclusions'] ?? '';
        if (!empty($custom_exclusions)) {
            $lines = explode("\n", $custom_exclusions);
            foreach ($lines as $line) {
                $line = trim($line);
                if (!empty($line) && !StringHelper::starts_with($line, '#')) {
                    $exclusions[] = $line;
                }
            }
        }
        
        return $exclusions;
    }
    
    /**
     * Check if a cache key should be excluded
     *
     * @param string $key Cache key to check
     * @return bool True if key should be excluded
     */
    public function should_exclude_cache_key($key) {
        $exclusions = $this->get_cache_exclusions();
        
        foreach ($exclusions as $pattern) {
            if (fnmatch($pattern, $key)) {
                return true;
            }
        }
        
        return false;
    }
    
    /**
     * Check if a transient should be excluded
     *
     * @param string $transient Transient name to check
     * @return bool True if transient should be excluded
     */
    public function should_exclude_transient($transient) {
        $exclusions = $this->get_transient_exclusions();
        
        foreach ($exclusions as $pattern) {
            if (fnmatch($pattern, $transient)) {
                return true;
            }
        }
        
        return false;
    }
    
    /**
     * Delete a single cache key
     *
     * @param string $key Cache key to delete
     * @return bool True if key was deleted, false otherwise
     */
    public function delete_key($key) {
        $redis = $this->redis_connection->get_connection();
        if (!$redis) {
            $this->note_missed_write();
            return false;
        }
        
        try {
            return (bool) $redis->del($key);
        } catch (\Throwable $e) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Logger::problem('Ace Redis Cache: Failed to delete key ' . $key . ': ' . $e->getMessage());
            }
            return false;
        }
    }

    /**
     * Scan for cache keys matching a pattern
     *
     * @param string $pattern Redis key pattern
     * @return array Array of matching keys
     */
    public function scan_keys($pattern) {
        return $this->redis_connection->retry_operation(function($redis) use ($pattern) {
            $pages = [];
            $iterator = null;
            
            // Use SCAN for better performance with large datasets; merge the pages once at the end.
            try {
                while (($scan_keys = $redis->scan($iterator, $pattern, 1000)) !== false) {
                    if (!empty($scan_keys)) {
                        $pages[] = $scan_keys;
                    }

                    if ($iterator === 0) {
                        break;
                    }
                }
            } catch (\Throwable $t) {
                // A Redis Cluster walk that could not reach every primary: whatever this scan was
                // for (a flush, mostly) missed keys, so flush this site again once all are back.
                if ($redis instanceof ClusterAdapter) {
                    OutageMarker::note();
                }
                throw $t;
            }
            
            return $pages ? array_unique(array_merge(...$pages)) : [];
        }) ?: [];
    }
    
    /**
     * Delete keys in chunks to avoid blocking Redis
     *
     * @param array $keys Keys to delete
     * @param int $chunk_size Number of keys to delete per chunk
     * @return int Number of keys deleted
     */
    public function delete_keys_chunked($keys, $chunk_size = 1000) {
        if (empty($keys)) {
            return 0;
        }
        
        $total_deleted = 0;
        $key_chunks = array_chunk($keys, $chunk_size);
        
        foreach ($key_chunks as $chunk) {
            $deleted = $this->redis_connection->retry_operation(function($redis) use ($chunk) {
                try {
                    return $redis->del($chunk);
                } catch (\RedisException $e) {
                    // Cluster-mode Redis refuses multi-key DEL across slots.
                    if (stripos($e->getMessage(), 'CROSSSLOT') === false) {
                        throw $e;
                    }
                    $count = 0;
                    foreach ($chunk as $key) {
                        $count += (int) $redis->del($key);
                    }
                    return $count;
                }
            });
            
            if ($deleted !== null) {
                $total_deleted += $deleted;
            } else {
                $this->note_missed_write();
            }
        }
        
        return $total_deleted;
    }

    /**
     * Delete keys in bounded chunks, preferring Redis UNLINK when available.
     *
     * @param array $keys Keys to delete.
     * @param int   $chunk_size Number of keys to delete per Redis command.
     * @return int Number of keys deleted/unlinked.
     */
    private function delete_keys_non_blocking($keys, $chunk_size = 500) {
        if (empty($keys)) {
            return 0;
        }

        $total_deleted = 0;
        foreach (array_chunk(array_values($keys), $chunk_size) as $chunk) {
            $deleted = $this->redis_connection->retry_operation(function($redis) use ($chunk) {
                try {
                    return (int) $redis->rawCommand('UNLINK', ...$chunk);
                } catch (\Throwable $t) {
                    return $redis->del($chunk);
                }
            });

            if ($deleted !== null) {
                $total_deleted += (int) $deleted;
            } else {
                $this->note_missed_write();
            }
        }

        return $total_deleted;
    }

    /**
     * Return Redis SCAN patterns for a cache clear type.
     *
     * @param string $type Clear type: all or blocks.
     * @return array Redis match patterns.
     */
    private function get_clear_patterns($type = 'all') {
        if ($type === 'blocks') {
            return ['block_cache:*'];
        }

        $patterns = [];
        foreach ($this->get_reporting_prefixes() as $prefix) {
            if (is_array($prefix)) {
                foreach ($prefix as $pfx) {
                    $patterns[] = $pfx . '*';
                }
            } else {
                $patterns[] = $prefix . '*';
            }
        }

        return array_values(array_unique($patterns));
    }

    /**
     * Queue a bounded background cache clear so REST requests return quickly.
     *
     * @param string $type Clear type: all or blocks.
     * @return array Job summary.
     */
    public function start_async_cache_clear($type = 'all') {
        $type = $type === 'blocks' ? 'blocks' : 'all';
        $job = [
            'status' => 'queued',
            'type' => $type,
            'patterns' => $this->get_clear_patterns($type),
            'pattern_index' => 0,
            'cursor' => null,
            'deleted' => 0,
            'runs' => 0,
            'started_at' => time(),
            'updated_at' => time(),
        ];

        update_option($this->clear_job_option, $job, false);
        $this->schedule_clear_cache_job();

        return $job;
    }

    /**
     * Get the current background clear job status.
     *
     * @return array Job summary.
     */
    public function get_clear_cache_job_status() {
        $job = get_option($this->clear_job_option, []);
        if (!is_array($job) || empty($job['status'])) {
            return [
                'status' => 'idle',
                'type' => '',
                'deleted' => 0,
                'runs' => 0,
                'patterns' => 0,
                'pattern_index' => 0,
                'started_at' => 0,
                'updated_at' => 0,
            ];
        }

        $patterns = is_array($job['patterns'] ?? null) ? count($job['patterns']) : 0;
        $pattern_index = max(0, (int) ($job['pattern_index'] ?? 0));

        if (in_array(($job['status'] ?? ''), ['queued', 'running'], true)) {
            $this->schedule_clear_cache_job();
        }

        return [
            'status' => (string) ($job['status'] ?? 'idle'),
            'type' => (string) ($job['type'] ?? ''),
            'deleted' => (int) ($job['deleted'] ?? 0),
            'runs' => (int) ($job['runs'] ?? 0),
            'patterns' => $patterns,
            'pattern_index' => min($pattern_index, $patterns),
            'started_at' => (int) ($job['started_at'] ?? 0),
            'updated_at' => (int) ($job['updated_at'] ?? 0),
            'error' => (string) ($job['error'] ?? ''),
        ];
    }

    /**
     * Process one bounded cache clear batch. Intended for WP-Cron.
     *
     * @param int $max_seconds Time budget for this batch.
     * @return array Job summary.
     */
    public function process_clear_cache_job($max_seconds = 15) {
        $job = get_option($this->clear_job_option, []);
        if (!is_array($job) || empty($job['patterns']) || !is_array($job['patterns'])) {
            delete_option($this->clear_job_option);
            return ['status' => 'missing'];
        }

        // A delayed callback must not re-publish a terminal result. Explicit clears
        // create a fresh queued job through start_async_cache_clear().
        if (in_array(($job['status'] ?? ''), ['complete', 'failed'], true)) {
            return $job;
        }

        $redis = $this->redis_connection ? $this->redis_connection->get_connection() : null;
        if (!$redis) {
            $this->note_missed_write();
            $job['status'] = 'failed';
            $job['error'] = 'Redis connection unavailable';
            $job['updated_at'] = time();
            update_option($this->clear_job_option, $job, false);
            return $job;
        }

        // Elapsed work must not grow or disappear when the wall clock is corrected.
        $deadline = hrtime(true) / 1e9 + max(1, (int) $max_seconds);
        $patterns = array_values($job['patterns']);
        $pattern_index = max(0, (int) ($job['pattern_index'] ?? 0));
        $cursor = array_key_exists('cursor', $job) && $job['cursor'] !== null ? (int) $job['cursor'] : null;
        $deleted = (int) ($job['deleted'] ?? 0);

        try {
            while ($pattern_index < count($patterns) && hrtime(true) / 1e9 < $deadline) {
                $pattern = $patterns[$pattern_index];
                $scan_keys = $redis->scan($cursor, $pattern, 1000);

                if ($scan_keys && is_array($scan_keys)) {
                    $deleted += $this->delete_keys_non_blocking($scan_keys);
                }

                if ($cursor === 0 || $scan_keys === false) {
                    $pattern_index++;
                    $cursor = null;
                }
            }
        } catch (\Throwable $t) {
            if ($redis instanceof ClusterAdapter) {
                OutageMarker::note(); // A cluster primary did not answer: the clear is incomplete.
            }
            $job['status'] = 'failed';
            $job['error'] = $t->getMessage();
            $job['updated_at'] = time();
            update_option($this->clear_job_option, $job, false);
            return $job;
        }

        $job['pattern_index'] = $pattern_index;
        $job['cursor'] = $cursor;
        $job['deleted'] = $deleted;
        $job['runs'] = (int) ($job['runs'] ?? 0) + 1;
        $job['updated_at'] = time();

        if ($pattern_index >= count($patterns)) {
            $job['status'] = 'complete';
            update_option($this->clear_job_option, $job, false);
            do_action('aceredis_cache_cleared', 'async_' . ($job['type'] ?? 'all'), $deleted);
            return $job;
        }

        $job['status'] = 'running';
        update_option($this->clear_job_option, $job, false);
        $this->schedule_clear_cache_job();

        return $job;
    }

    /**
     * Schedule the next background clear batch.
     */
    private function schedule_clear_cache_job() {
        if (function_exists('wp_next_scheduled') && !wp_next_scheduled($this->clear_job_hook)) {
            wp_schedule_single_event(time() + 1, $this->clear_job_hook);
        }
    }
    
    /**
     * Get cache statistics
     *
     * @return array Cache statistics
     */
    public function get_cache_stats() {
        // Only report counts and memory for keys this plugin manages
        // using our known prefixes, instead of the entire Redis DB.
        return $this->redis_connection->retry_operation(function($redis) {
            $prefixes = $this->get_reporting_prefixes();
            
            // Count keys per prefix label
            $counts = [];
            $total_keys = 0;
            foreach ($prefixes as $label => $prefix) {
                $countForLabel = 0;
                if (is_array($prefix)) {
                    foreach ($prefix as $pfx) {
                        $keys = $this->scan_keys($pfx . '*');
                        $countForLabel += is_array($keys) ? count($keys) : 0;
                    }
                } else {
                    $keys = $this->scan_keys($prefix . '*');
                    $countForLabel += is_array($keys) ? count($keys) : 0;
                }
                $counts[$label] = $countForLabel;
                $total_keys += $counts[$label];
            }
            
            // Compute precise memory usage for our keys only
            $breakdown = $this->get_memory_usage_breakdown();
            $used_memory = $breakdown['total_bytes'] ?? 0;
            
            return [
                'total_keys' => $total_keys,
                'cache_keys' => $counts['page'] ?? 0,
                'minified_cache_keys' => $counts['minified'] ?? 0,
                'block_cache_keys' => $counts['blocks'] ?? 0,
                'transient_keys' => $counts['transients'] ?? 0,
                'memory_usage' => $used_memory,
                'memory_usage_human' => $this->format_bytes($used_memory)
            ];
        }) ?: [
            'total_keys' => 0,
            'cache_keys' => 0,
            'minified_cache_keys' => 0,
            'block_cache_keys' => 0,
            'transient_keys' => 0,
            'memory_usage' => 0,
            'memory_usage_human' => '0 B'
        ];
    }
    
    /**
     * Clear all cache keys
     *
     * @return array Result with count of cleared keys
     */
    public function clear_all_cache() {
        $existing_job = get_option($this->clear_job_option, []);
        if (
            !is_array($existing_job)
            || empty($existing_job['patterns'])
            || in_array(($existing_job['status'] ?? ''), ['complete', 'failed'], true)
        ) {
            $this->start_async_cache_clear('all');
        }

        $job = $this->process_clear_cache_job(20);
        $deleted_count = (int) ($job['deleted'] ?? 0);

        return [
            'success' => ($job['status'] ?? '') !== 'failed',
            'status' => $job['status'] ?? 'unknown',
            'cleared' => $deleted_count,
            'message' => sprintf('Processed cache clear batch; %d plugin cache keys cleared so far', $deleted_count)
        ];
    }
    
    /**
     * Clear block cache keys specifically
     *
     * @return array Result with count of cleared block keys
     */
    public function clear_block_cache() {
        $block_keys = $this->scan_keys('block_cache:*');
        $deleted_count = $this->delete_keys_chunked($block_keys);
        
        return [
            'success' => true,
            'cleared' => $deleted_count,
            'message' => sprintf('Cleared %d block cache keys', $deleted_count)
        ];
    }
    
    /**
     * Get performance diagnostics
     *
     * @return array Performance diagnostic information
     */
    public function get_performance_diagnostics() {
        $diagnostics = [];
        
        // Redis connection status
        $connection_status = $this->redis_connection->get_status();
        $diagnostics['redis_connected'] = $connection_status['connected'];
        $diagnostics['redis_status'] = $connection_status['status'];
        
        // Cache statistics with minification breakdown
        $cache_stats = $this->get_cache_stats();
        $diagnostics['total_keys'] = $cache_stats['total_keys'];
        $diagnostics['cache_keys'] = $cache_stats['cache_keys'];
        $diagnostics['minified_cache_keys'] = $cache_stats['minified_cache_keys'] ?? 0;
        $diagnostics['memory_usage'] = $cache_stats['memory_usage_human'];
        
        // System information
        $diagnostics['php_version'] = PHP_VERSION;
        $diagnostics['wordpress_version'] = get_bloginfo('version');
        $diagnostics['redis_extension'] = extension_loaded('redis') ? 'Available' : 'Not available';
        
    // Plugin settings
    $diagnostics['page_cache_enabled'] = !empty($this->settings['enable_page_cache']);
    $diagnostics['object_cache_enabled'] = !empty($this->settings['enable_object_cache']);
    $diagnostics['ttl_page'] = (int)($this->settings['ttl_page'] ?? ($this->settings['ttl'] ?? 3600));
    $diagnostics['ttl_object'] = (int)($this->settings['ttl_object'] ?? ($this->settings['ttl'] ?? 3600));
        $diagnostics['block_caching'] = !empty($this->settings['enable_block_caching']) ? 'Enabled' : 'Disabled';
        $diagnostics['minification'] = !empty($this->settings['enable_minification']) ? 'Enabled' : 'Disabled';
        
        // Exclusion counts
        $diagnostics['cache_exclusions'] = count($this->get_cache_exclusions());
        $diagnostics['transient_exclusions'] = count($this->get_transient_exclusions());
        $diagnostics['content_exclusions'] = count($this->get_content_exclusions());
        
        return $diagnostics;
    }
    
    /**
     * Format bytes to human readable format
     *
     * @param int $size Size in bytes
     * @param int $precision Number of decimal places
     * @return string Formatted size string
     */
    private function format_bytes($size, $precision = 2) {
        $base = log($size, 1024);
        $suffixes = ['B', 'KB', 'MB', 'GB', 'TB'];
        
        if ($size == 0) {
            return '0 B';
        }
        
        return round(pow(1024, $base - floor($base)), $precision) . ' ' . $suffixes[floor($base)];
    }

    /**
     * Get memory usage breakdown for plugin-managed keys
     * Sums Redis MEMORY USAGE for keys under our prefixes
     *
     * @return array Breakdown with bytes and human strings
     */
    public function get_memory_usage_breakdown() {
        $prefixes = [
            'page' => $this->scoped_page_prefix($this->cache_prefix),
            'minified' => $this->scoped_page_prefix($this->minified_cache_prefix),
            'meta' => $this->scoped_page_prefix('page_cache_meta:' . $this->cache_prefix),
            'blocks' => 'block_cache:',
        ];
        // Only consider transients if this feature is enabled in settings
        if (!empty($this->settings['enable_transient_cache'])) {
            $prefixes['transients'] = ['transient:', 'site_transient:'];
        }

        $result = [
            'page_bytes' => 0,
            'minified_bytes' => 0,
            'blocks_bytes' => 0,
            'transients_bytes' => 0,
            'total_bytes' => 0,
            'estimated' => false,
        ];

        $this->redis_connection->retry_operation(function($redis) use ($prefixes, &$result) {
            foreach ($prefixes as $key => $prefix) {
                $sum = 0;
                $keys = [];
                if (is_array($prefix)) {
                    foreach ($prefix as $pfx) {
                        $keys = array_merge($keys, $this->scan_keys($pfx . '*'));
                    }
                    $keys = array_unique($keys);
                } else {
                    $keys = $this->scan_keys($prefix . '*');
                }
                if (!empty($keys)) {
                    foreach ($keys as $k) {
                        try {
                            // Use rawCommand for broad compatibility
                            $bytes = $redis->rawCommand('MEMORY', 'USAGE', $k);
                            if (is_int($bytes)) {
                                $sum += $bytes;
                            }
                        } catch (\Exception $e) {
                            // Ignore per-key errors and continue
                        }
                    }
                    // Fallback: If provider restricts MEMORY USAGE, estimate with STRLEN on string values
                    if ($sum === 0) {
                        foreach ($keys as $k) {
                            try {
                                $len = $redis->strlen($k);
                                if (is_int($len)) {
                                    $sum += $len;
                                }
                            } catch (\Exception $e) {
                                // Ignore and continue
                            }
                        }
                        if ($sum > 0) {
                            $result['estimated'] = true;
                        }
                    }
                }
                $result[$key . '_bytes'] = $sum;
                $result['total_bytes'] += $sum;
            }
        });

        // Add human readable values
        $result['page_human'] = $this->format_bytes($result['page_bytes']);
        $result['minified_human'] = $this->format_bytes($result['minified_bytes']);
        $result['blocks_human'] = $this->format_bytes($result['blocks_bytes']);
    $result['transients_human'] = $this->format_bytes($result['transients_bytes']);
        $result['total_human'] = $this->format_bytes($result['total_bytes']);

        return $result;
    }
    
    /**
     * Set cache value with TTL and exclusion checking
     *
     * @param string $key Cache key
     * @param mixed $value Value to cache
     * @param int $ttl Time to live in seconds
     * @return bool Success status
     */
    public function set($key, $value, $ttl = null) {
        if ($this->should_exclude_cache_key($key)) {
            return false;
        }
        
        // Default to object TTL when not explicitly provided
        if ($ttl === null) {
            if (isset($this->settings['ttl_object'])) {
                $ttl = (int) $this->settings['ttl_object'];
            } else {
                $ttl = (int) ($this->settings['ttl'] ?? 3600);
            }
        }
        
        $stored = $this->redis_connection->retry_operation(function($redis) use ($key, $value, $ttl) {
            // For non-string values, serialize before compression decision
            $payload = is_string($value) ? $value : serialize($value);
            $store = $this->maybe_compress($payload, 'object');
            return $redis->setex($key, $ttl, $store);
        });
        if ($stored === null) {
            $this->note_missed_write(false);
        }
        return $stored ?: false;
    }

    /**
     * Atomically add a cache value only when the key does not already exist.
     *
     * Uses Redis SET with NX + EX semantics so hot request paths can mark work
     * without a separate existence check or any wp_options fallback.
     *
     * @param string $key Cache key
     * @param mixed $value Value to store
     * @param int $ttl Time to live in seconds
     * @return bool True when the key was created, false otherwise
     */
    public function add($key, $value, $ttl) {
        if ($this->should_exclude_cache_key($key)) {
            return false;
        }

        $ttl = max(1, (int) $ttl);

        return $this->redis_connection->retry_operation(function($redis) use ($key, $value, $ttl) {
            $payload = is_string($value) ? $value : serialize($value);
            $store = $this->maybe_compress($payload, 'object');

            return (bool) $redis->set($key, $store, ['nx', 'ex' => $ttl]);
        }) ?: false;
    }
    
    /**
     * Get cache value with exclusion checking
     *
     * @param string $key Cache key
     * @return mixed Cached value or null if not found/excluded
     */
    public function get($key) {
        if ($this->should_exclude_cache_key($key)) {
            return null;
        }
        
        $result = $this->redis_connection->retry_operation(function($redis) use ($key) {
            return $redis->get($key);
        });
        
        if ($result === null || $result === false) {
            return null;
        }
        
        return $this->decode_value($result);
    }

    /**
     * Turn what get() fetched back into the stored value.
     */
    private function decode_value($result) {
        $decoded = $this->maybe_decompress($result);
        if ($decoded === null) {
            return null;
        }
        // If we stored serialized data originally, attempt to unserialize - but
        // only once the header's declared size has been checked against what we
        // actually hold (see declared_size_is_plausible).
        if (!$this->declared_size_is_plausible($decoded)) {
            return $decoded;
        }
        $unser = @unserialize($decoded);
        if ($unser instanceof \__PHP_Incomplete_Class) {
            return null;
        }
        return ($unser !== false || $decoded === 'b:0;') ? $unser : $decoded;
    }

    /** @var bool Set once MGET has been refused (a cluster endpoint answering CROSSSLOT). */
    private static $mget_refused = false;

    /**
     * Read values stored through set() plus one plain string key written with rawCommand, in a
     * single MGET. Returns [[key => value or null, ...], raw string or false]. A cluster endpoint
     * refuses MGET over keys in different slots; after that this falls back to one read per key
     * for the rest of the process.
     */
    public function get_many_with_raw(array $keys, $raw_key) {
        $keys = array_values($keys);
        if (!self::$mget_refused) {
            $reply = $this->redis_connection->retry_operation(function($redis) use ($keys, $raw_key) {
                try {
                    $reply = $redis->rawCommand('MGET', ...array_merge($keys, [$raw_key]));
                } catch (\Throwable $t) {
                    return null;
                }
                if (!is_array($reply) || count($reply) !== count($keys) + 1) {
                    return null;
                }
                // MGET through rawCommand skips the client serializer that get() applies.
                foreach ($keys as $i => $key) {
                    $value = $reply[$i];
                    if (is_string($value) && method_exists($redis, '_unserialize')) {
                        $unwrapped = $redis->_unserialize($value);
                        if ($unwrapped !== false || $value === serialize(false)) {
                            $reply[$i] = $unwrapped;
                        }
                    }
                }
                return $reply;
            });
            if (is_array($reply)) {
                $values = [];
                foreach ($keys as $i => $key) {
                    $v = $reply[$i];
                    $values[$key] = ($v === null || $v === false || $this->should_exclude_cache_key($key)) ? null : $this->decode_value($v);
                }
                $raw = $reply[count($keys)];
                return [$values, is_string($raw) ? $raw : false];
            }
            self::$mget_refused = true;
        }
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $this->get($key);
        }
        $raw = $this->redis_connection->retry_operation(function($redis) use ($raw_key) {
            return $redis->rawCommand('GET', $raw_key);
        });
        return [$values, is_string($raw) ? $raw : false];
    }
    
    /**
     * Delete cache value
     *
     * @param string $key Cache key
     * @return bool Success status
     */
    public function delete($key) {
        $deleted = $this->redis_connection->retry_operation(function($redis) use ($key) {
            return $redis->del($key) > 0;
        });
        if ($deleted === null) {
            $this->note_missed_write();
        }
        return $deleted ?: false;
    }
    
    /**
     * Check if cache key exists
     *
     * @param string $key Cache key
     * @return bool True if key exists
     */
    public function exists($key) {
        if ($this->should_exclude_cache_key($key)) {
            return false;
        }
        
        return $this->redis_connection->retry_operation(function($redis) use ($key) {
            return $redis->exists($key) > 0;
        }) ?: false;
    }
    
    /**
     * Get Redis connection instance
     *
     * @return RedisConnection Redis connection instance
     */
    public function get_redis_connection() {
        return $this->redis_connection;
    }

    /**
     * Get the raw Redis client instance (Predis or PhpRedis) or null.
     * Convenience for low-level operations like targeted deletes.
     */
    public function get_raw_client() {
        try {
            if (method_exists($this->redis_connection, 'get_connection')) {
                return $this->redis_connection->get_connection();
            }
        } catch (\Throwable $t) {}
        return null;
    }
    
    /**
     * Check if current request should be excluded from minification
     *
     * @param string $content Optional content to check against content exclusions
     * @return bool True if should be excluded from minification
     */
    public function should_exclude_from_minification($content = '') {
        // Get default minification exclusions
        $default_exclusions = [
            '/wp-admin/',
            '/wp-login.php',
            '/wp-cron.php',
            '/xmlrpc.php',
        ];
        
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Raw request path, only compared with fixed and configured exclusion patterns; never stored or output.
        $request_uri = $_SERVER['REQUEST_URI'] ?? '';
        
        // Check default exclusions
        foreach ($default_exclusions as $exclusion) {
            if (strpos($request_uri, $exclusion) !== false) {
                return true;
            }
        }
        
        // Check custom cache exclusions (URL-based)
        $custom_exclusions = $this->get_cache_exclusions();
        foreach ($custom_exclusions as $pattern) {
            if (strpos($request_uri, $pattern) !== false) {
                return true;
            }
        }
        
        // Check content-based exclusions if content is provided
        if (!empty($content)) {
            $content_exclusions = $this->get_content_exclusions();
            foreach ($content_exclusions as $pattern) {
                if (strpos($content, $pattern) !== false) {
                    return true;
                }
            }
        }
        
        return false;
    }
    
    /**
     * Store content in cache with minification handling
     *
     * @param string $key Cache key
     * @param string $content Content to cache
     * @param object $minifier Optional minification instance
     * @return bool Success status
     */
    public function set_with_minification($key, $content, $minifier = null, $ttl = null) {
        if ($this->page_cache_read_failed) return false;
        $ttl = $ttl !== null ? max(1, (int) $ttl) : $this->get_cache_expiry();
        if (empty($content)) {
            return false;
        }
        
        $redis = $this->redis_connection->get_connection();
        if (!$redis) {
            $this->note_missed_write(false);
            return false;
        }
        
        $should_exclude = $this->should_exclude_from_minification($content);
        $minification_enabled = ($this->settings['enable_minification'] ?? 0) && $minifier;
        
        if (!$should_exclude && $minification_enabled) {
            // Store the minified copy only. Until 0.9.2 the original was written beside it "as a
            // fallback", but the read path only reaches the original when the minified key is
            // missing, and both carried the same TTL, so the second copy was never served: it
            // just doubled every minifying site's page cache (590 MB of a full 3 GB Redis on one
            // site, 10 Nov 2026). A page that fails to minify is still stored under the original key.
            try {
                $minified_content = $minifier->minify_output($content);
                $minified_key = $this->minified_cache_prefix . $key;
                $redis->setex($minified_key, $ttl, $this->maybe_compress($minified_content, 'page'));
                // An earlier original for this page would outlive the minified copy and be
                // served stale once that expires; drop it.
                RedisBatch::delete_keys($redis, [$this->cache_prefix . $key]);
                return true;
            } catch (\Exception $e) {
                // If minification fails, store original
                return $this->set($key, $content);
            }
        } else {
            // Store original version only
            // Store under the raw key (compat with get_with_minification fallback), using page context
            try {
                return $redis->setex($key, $ttl, $this->maybe_compress($content, 'page'));
            } catch (\Exception $e) {
                return false;
            }
        }
    }
    
    /**
     * Get content from cache with minification handling
     *
     * @param string $key Cache key
     * @return string|null Cached content or null if not found
     */
    public function get_with_minification($key, $serve_compressed = true, &$encoding = null) {
        $encoding = null;
        if ($this->page_cache_read_failed) return null;
        try {
            $redis = $this->redis_connection->get_connection();
            if (!$redis) {
                return null;
            }

            $should_exclude = $this->should_exclude_from_minification();
            $minification_enabled = ($this->settings['enable_minification'] ?? 0);

            if (!$should_exclude && $minification_enabled) {
                // Try to get minified version first
                $minified_key = $this->minified_cache_prefix . $key;
                $content = $redis->get($minified_key);

                if ($content !== false) {
                    // Force plain HTML when caller wants to manipulate (e.g. dynamic placeholders)
                    return $this->maybe_decompress($content, $serve_compressed, $encoding);
                }
            }

            // Fall back to original version stored under the page prefix
            $original_key = $this->cache_prefix . $key;
            $content = $redis->get($original_key);
            if ($content !== false) {
                return $this->maybe_decompress($content, $serve_compressed, $encoding);
            }
            // Back-compat: try legacy unprefixed key
            $legacy = $redis->get($key);
            if ($legacy !== false) {
                return $this->maybe_decompress($legacy, $serve_compressed, $encoding);
            }
            return null;
        } catch (\RedisException $e) {
            $this->page_cache_read_failed = true;
            Logger::problem('Ace Redis Cache: page-cache read unavailable; rendering uncached for this request.');
            return null;
        }
    }

    /**
     * Get cache expiry time in seconds
     *
     * @return int Expiry time in seconds
     */
    private function get_cache_expiry() {
        $ttl = $this->settings['ttl_page'] ?? ($this->settings['ttl'] ?? 3600);

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Public read-only request; only checks whether this is a sitemap URL to choose a shorter TTL.
        if (isset($_GET['sitemap']) || strpos($_SERVER['REQUEST_URI'] ?? '', 'sitemap') !== false) {
            $ttl = 300;
        }

        // Stale-while-revalidate: keep entries physically alive through the grace window so a
        // soft-expired page can still be served (stale) while it is refreshed in the background.
        // Freshness is judged separately from the stored_at meta against ttl_page.
        if (!empty($this->settings['wc_smart_cache']) && class_exists('WooCommerce')) {
            $grace = (int) ($this->settings['page_cache_grace'] ?? 0);
            if ($grace > 0) {
                $ttl += $grace;
            }
        }

        $ttl = (int) apply_filters('aceredis_cache_ttl', $ttl, $this->settings);
        $cap = max(0, (int) ($this->settings['page_cache_max_ttl'] ?? 0));
        return ($cap > 0 && $ttl > $cap) ? $cap : $ttl;
    }

    /**
     * Determine best available compression method based on settings and environment
     * @return string 'brotli'|'gzip'|'off'
     */
    private function get_active_compression_codec() {
        if (empty($this->settings['enable_compression'])) return 'off';
        $method = $this->settings['compression_method'] ?? 'brotli';
        if ($method === 'brotli' && function_exists('brotli_compress')) return 'brotli';
        if ($method === 'gzip' && (function_exists('gzencode') || function_exists('gzcompress'))) return 'gzip';
        // fallback: try any available
        if (function_exists('brotli_compress')) return 'brotli';
        if (function_exists('gzencode') || function_exists('gzcompress')) return 'gzip';
        return 'off';
    }

    /**
     * Get compression level by codec and context, allowing filters to override.
     * Context values: 'object' or 'page'
     *
     * Filters:
     * - aceredis_brotli_level_object (default 5)
     * - aceredis_brotli_level_page (default 9)
     * - aceredis_gzip_level_object (default 6)
     * - aceredis_gzip_level_page (default 6)
     *
     * @param string $codec 'brotli'|'gzip'|'off'
     * @param string $context 'object'|'page'
     * @return int Level 0-11 for brotli, 0-9 for gzip (we clamp to valid ranges)
     */
    private function get_level_for($codec, $context) {
        $context = ($context === 'page') ? 'page' : 'object';
        if ($codec === 'brotli') {
            $default = ($context === 'page') ? 9 : 5;
            $level = (int) apply_filters('aceredis_brotli_level_' . $context, $default);
            return max(0, min(11, $level));
        }
        if ($codec === 'gzip') {
            $default = 6;
            $level = (int) apply_filters('aceredis_gzip_level_' . $context, $default);
            return max(0, min(9, $level));
        }
        return 0;
    }

    /**
     * Compress payload, prefixing with marker including codec+level. Threshold is filterable.
     *
     * Marker formats (back-compat aware):
     * - brX: (e.g., br5:, br9:) then compressed bytes
     * - gzX: (e.g., gz6:) then compressed bytes
     * - br: / gz: legacy markers (still accepted on read)
     * - raw: then plain bytes
     *
     * @param string $payload
     * @param string $context 'object'|'page'
     * @return string stored value with marker
     */
    private function maybe_compress($payload, $context = 'object') {
        if (!is_string($payload)) $payload = (string)$payload;
        // Avoid double-compress if already marked with known markers
        if (preg_match('/^(?:br\d{0,2}|gz\d{0,2}|br|gz|raw):/', $payload) === 1) {
            return $payload;
        }
        $codec = $this->get_active_compression_codec();
        $threshold = (int) apply_filters('aceredis_min_compress_size', $this->settings['min_compress_size'] ?? 512);
        if ($codec === 'off' || strlen($payload) < $threshold) {
            return 'raw:' . $payload;
        }
        if ($codec === 'brotli') {
            $level = $this->get_level_for('brotli', $context);
            if (function_exists('brotli_compress')) {
                $out = @brotli_compress($payload, $level);
                if ($out !== false) return 'br' . $level . ':' . $out;
            }
        }
        if ($codec === 'gzip') {
            $level = $this->get_level_for('gzip', $context);
            if (function_exists('gzencode')) {
                $out = @gzencode($payload, $level);
                if ($out !== false) return 'gz' . $level . ':' . $out;
            } elseif (function_exists('gzcompress')) {
                $out = @gzcompress($payload, $level);
                if ($out !== false) return 'gz' . $level . ':' . $out;
            }
        }
        return 'raw:' . $payload;
    }


    /**
     * Is this payload's own declared size possible, given how many bytes we hold?
     *
     * A serialised string, array or object states its length or element count up
     * front, and unserialize() trusts that number enough to allocate for it. A
     * corrupt or truncated payload can therefore ask PHP for far more memory than
     * the data could ever contain - seen on a production site: a garbled cache
     * value producing "tried to allocate 4295229440 bytes", eighty seconds of
     * fatals, and no memory_limit short of 4GB that would have helped.
     *
     * The bound is simply that a declared size cannot exceed the bytes present:
     * exact for strings, generous but sufficient for arrays and objects, since
     * every element costs at least a byte. Scalars declare no size and pass.
     * Cheap enough to run on every read, and it has no false positives on a
     * payload we actually wrote.
     */
    private function declared_size_is_plausible($payload) {
        if (!is_string($payload) || $payload === '') {
            return false;
        }

        $bytes = strlen($payload);

        if (preg_match('/^s:(\d{1,10}):"/', $payload, $m) === 1) {
            return (int) $m[1] <= $bytes;
        }
        if (preg_match('/^a:(\d{1,10}):\{/', $payload, $m) === 1) {
            return (int) $m[1] <= $bytes;
        }
        if (preg_match('/^O:\d{1,10}:"[^"]*":(\d{1,10}):\{/', $payload, $m) === 1) {
            return (int) $m[1] <= $bytes;
        }

        // Declares a size but did not match the bounded forms above: either the
        // digits run past ten - no real payload declares a length that long -
        // or the header is malformed. Implausible either way; the alternative is
        // falling through to the scalar default and calling it fine.
        if (preg_match('/^[saO]:/', $payload) === 1) {
            return false;
        }

        // Scalars (i: b: d: N;) declare no size, so there is nothing to check.
        return true;
    }

    /**
     * Decompress based on marker; when for_html is true, also set headers for Content-Encoding if applicable
     */
    private function maybe_decompress($stored, $for_html = false, &$encoding = null) {
        if (!is_string($stored)) return $stored;
        static $logged_once = false;

        // Some Redis serializer configurations can wrap marker strings (e.g. s:123:"gz6:...").
        // Unwrap once so marker parsing below still works.
        if (preg_match('/^s:(\\d{1,10}):"/', $stored, $len_m) === 1
            && (int) $len_m[1] <= strlen($stored)) {
            $decoded = null;
            if (function_exists('maybe_unserialize')) {
                $decoded = maybe_unserialize($stored);
            } else {
                $decoded = @unserialize($stored);
            }
            if (is_string($decoded)) {
                $stored = $decoded;
            }
        }

        // Detect marker
        if (preg_match('/^br(\d{0,2}):/', $stored, $m) === 1) {
            $data = substr($stored, strlen($m[0]));
            // A runtime may read entries produced before an extension change or rollback.
            // Validate before setting response headers or returning encoded bytes.
            $out = function_exists('brotli_uncompress') ? @brotli_uncompress($data) : false;
            if (!is_string($out)) {
                if (!$logged_once && defined('WP_DEBUG') && WP_DEBUG) {
                    $logged_once = true;
                    Logger::problem('Ace-Redis-Cache: Brotli payload unavailable or invalid; treating as a cache miss.');
                }
                return null;
            }
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Header only parsed for content coding preferences to pick the Content-Encoding; never stored or output.
            if ($for_html && StringHelper::encoding_quality($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'br') > 0) {
                $encoding = 'br';
                if (!headers_sent()) {
                    header('Content-Encoding: br');
                    header('Vary: Accept-Encoding', false);
                    if (function_exists('header_remove')) { header_remove('Content-Length'); }
                    header('Content-Length: ' . strlen($data));
                }
                return $data;
            }
            return $out;
        }
        if (preg_match('/^gz(\d{0,2}):/', $stored, $m) === 1) {
            $data = substr($stored, strlen($m[0]));
            $out = function_exists('gzdecode') ? @gzdecode($data) : false;
            if (!is_string($out) && function_exists('gzuncompress')) {
                $out = @gzuncompress($data);
            }
            if (!is_string($out)) {
                if (!$logged_once && defined('WP_DEBUG') && WP_DEBUG) {
                    $logged_once = true;
                    Logger::problem('Ace-Redis-Cache: gzip payload invalid; treating as a cache miss.');
                }
                return null;
            }
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Header only parsed for content coding preferences to pick the Content-Encoding; never stored or output.
            if ($for_html && StringHelper::encoding_quality($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip') > 0 && substr($data, 0, 2) === "\x1f\x8b") {
                $encoding = 'gzip';
                if (!headers_sent()) {
                    header('Content-Encoding: gzip');
                    header('Vary: Accept-Encoding', false);
                    if (function_exists('header_remove')) { header_remove('Content-Length'); }
                    header('Content-Length: ' . strlen($data));
                }
                return $data;
            }
            return $out;
        }
        if (StringHelper::starts_with($stored, 'raw:')) {
            return substr($stored, 4);
        }
        // Foreign format: a value cache-manager wrote ALWAYS carries a br:/gz:/raw: marker (or the
        // s:N:"..." serializer wrapper unwrapped above). Anything else here was written by a different
        // serializer (e.g. a phpredis igbinary blob, header 00 00 00 02) and is NOT servable HTML.
        // Return null so the caller treats it as a miss and regenerates — exactly like the object
        // cache's foreign-format-miss guard — instead of leaking raw binary to the browser. This is what
        // previously broke production (a NONE read of igbinary entries served gz6:/binary blobs), and it
        // is what makes flipping the page connection to SERIALIZER_NONE safe: stale igbinary entries
        // self-heal as misses and get rewritten raw, no perfectly-timed flush required.
        if (!$logged_once && (defined('WP_DEBUG') && WP_DEBUG)) { $logged_once = true; Logger::problem('Ace-Redis-Cache: foreign page-cache value (no marker); treating as miss.'); }
        return null;
    }

    /**
     * Get a brief compression capabilities/levels summary for diagnostics.
     *
     * @return array
     */
    public function get_compression_info() {
        $codec = $this->get_active_compression_codec();
        $obj_br = (int) apply_filters('aceredis_brotli_level_object', 5);
        $pg_br = (int) apply_filters('aceredis_brotli_level_page', 9);
        $obj_gz = (int) apply_filters('aceredis_gzip_level_object', 6);
        $pg_gz = (int) apply_filters('aceredis_gzip_level_page', 6);
        $min = (int) apply_filters('aceredis_min_compress_size', $this->settings['min_compress_size'] ?? 512);
        return [
            'enabled' => !empty($this->settings['enable_compression']),
            'codec' => $codec,
            'functions' => [
                'brotli' => function_exists('brotli_compress') && function_exists('brotli_uncompress'),
                'gzip' => function_exists('gzencode') && function_exists('gzdecode'),
            ],
            'levels' => [
                'object' => [ 'brotli' => $obj_br, 'gzip' => $obj_gz ],
                'page'   => [ 'brotli' => $pg_br, 'gzip' => $pg_gz ],
            ],
            'min_size' => $min,
        ];
    }
    
    /**
     * Clear both regular and minified cache for a key
     *
     * @param string $key Cache key
     * @return bool Success status
     */
    public function delete_with_minification($key) {
        $redis = $this->redis_connection->get_connection();
        if (!$redis) {
            $this->note_missed_write();
            return false;
        }
        
        $success = true;
        
        // Delete regular cache
        $original_key = $this->cache_prefix . $key;
        if ($redis->exists($original_key)) {
            $success &= $redis->del($original_key);
        }
        
        // Delete minified cache
        $minified_key = $this->minified_cache_prefix . $key;
        if ($redis->exists($minified_key)) {
            $success &= $redis->del($minified_key);
        }
        
        return $success;
    }
    
    /**
     * Flush both regular and minified cache
     *
     * @return bool Success status
     */
    public function flush_all_cache() {
        $redis = $this->redis_connection->get_connection();
        if (!$redis) {
            $this->note_missed_write();
            return false;
        }
        
        // SCAN, never KEYS: KEYS walks the whole keyspace in one blocking call (60-900 ms on a shared
        // 170k-key Redis), stalling every other site on it while it runs.
        $regular_keys = $this->scan_keys($this->scoped_page_prefix($this->cache_prefix) . '*');
        $minified_keys = $this->scan_keys($this->scoped_page_prefix($this->minified_cache_prefix) . '*');
        
        $all_keys = array_merge($regular_keys ?: [], $minified_keys ?: []);
        
        if (empty($all_keys)) {
            return true;
        }
        
        return $this->delete_keys_chunked($all_keys);
    }
}
