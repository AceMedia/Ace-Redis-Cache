<?php
/**
 * The cache warmer calls sys_getloadavg() unqualified, so this namespaced stub stands in for
 * it in tests/fixtures/cache-warmer-harness.php.
 *
 * @package AceMedia\RedisCache
 */

namespace AceMedia\RedisCache;

function sys_getloadavg() {
    return [$GLOBALS['load'], 0, 0];
}
