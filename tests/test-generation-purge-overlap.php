<?php
/** A web flush and refill can land between two SCAN pages during cron. */
define('ABSPATH', dirname(__DIR__) . '/');
require ABSPATH . 'assets/dropins/object-cache.php';

class ArcOverlappingScan {
    public $generation = 20;

    public function rawCommand($command, ...$args) {
        return $command === 'GET' ? $this->generation : true;
    }

    public function scan(&$cursor, $pattern, $count) {
        if ($cursor === null) {
            $cursor = 1;
            return ['ace:test:v19:1:posts:1', 'ace:test:v20:1:posts:2'];
        }
        ++$this->generation;
        $cursor = 0;
        return ['ace:test:v21:1:posts:3', 'ace:test:1:posts:legacy', 'ace:test:g:users:legacy', 'ace:test:other:v17:1:posts:4'];
    }
}

$cache = new class extends WP_Object_Cache {
    public $removed = [];

    public function __construct() {
        $this->namespace = 'ace:test:';
        $this->redis = new ArcOverlappingScan();
    }

    protected function unlink_batch(array $keys) {
        $this->removed = array_merge($this->removed, $keys);
    }
};

$cache->purge_stale_generations();
if ($cache->removed !== ['ace:test:v19:1:posts:1', 'ace:test:1:posts:legacy', 'ace:test:g:users:legacy']) {
    throw new RuntimeException('Unexpected keys selected for removal: ' . implode(', ', $cache->removed));
}
echo "Overlapping generation purge passed.\n";
