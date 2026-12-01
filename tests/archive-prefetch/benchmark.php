<?php
/**
 * Isolated cost model for recurring public term reads on a single archive.
 * Run with php8.4 tests/archive-prefetch/benchmark.php (requires phpredis and redis-server).
 * No WordPress bootstrap, customer data or existing Redis service is used.
 */
declare(strict_types=1);

const MAX_IDS = 32;
const SAMPLE_COUNT = 240;

/** One guest archive render. The numeric identifiers represent public terms in one site. */
function render_archive(Redis $redis, array $waves, bool $prefetch, string $prefix): array {
    $start = hrtime(true);
    $manifest = $prefix . 'archive:category:3:page:1:terms';
    $objects = [];
    $wanted = [];
    $calls = 0;
    $read = static function (array $ids) use ($redis, $prefix, &$objects, &$calls): void {
        if (!$ids) {
            return;
        }
        $keys = array_map(static function ($id) use ($prefix) { return $prefix . 'terms:' . $id; }, $ids);
        $values = $redis->mGet($keys);
        ++$calls;
        foreach ($ids as $i => $id) {
            if ($values[$i] === false) {
                throw new RuntimeException('Unseeded term ' . $id);
            }
            $objects[$id] = $values[$i];
        }
    };

    $predicted = [];
    if ($prefetch) {
        $stored = $redis->get($manifest);
        ++$calls;
        if ($stored !== false) {
            $predicted = json_decode($stored, true, 8, JSON_THROW_ON_ERROR);
            $read($predicted);
        }
    }

    foreach ($waves as $ids) {
        $missing = [];
        foreach ($ids as $id) {
            $wanted[$id] = true;
            if (!isset($objects[$id])) {
                $missing[] = $id;
            }
        }
        $read($missing);
    }

    $eligible = array_slice(array_keys($wanted), 0, MAX_IDS);
    if ($prefetch && $eligible !== $predicted) {
        $redis->setex($manifest, 300, json_encode($eligible, JSON_THROW_ON_ERROR));
        ++$calls;
    }
    $us = (hrtime(true) - $start) / 1000;
    $unused = 0;
    foreach ($predicted as $id) {
        if (!isset($wanted[$id])) {
            $unused += strlen($objects[$id]);
        }
    }
    return [$us, $calls, $unused, array_intersect_key($objects, $wanted)];
}

function run_benchmark(Redis $redis): void {
    $even = range(1, 24);
    $odd = range(25, 48);
    foreach (range(1, 48) as $id) {
        $payload = json_encode(['term_id' => $id, 'taxonomy' => 'category', 'description' => str_repeat('x', 450)], JSON_THROW_ON_ERROR);
        $redis->set('site:1:terms:' . $id, $payload);
    }
    $cases = [
        // First-time numeric term reads observed in a warm Twenty Twenty-Five category archive.
        'WordPress category trace' => [[[1], [6, 2, 3, 4, 5]], [[1], [6, 2, 3, 4, 5]]],
        'single existing bulk read' => [[$even], [$even]],
        'four recurring bulk reads' => [array_chunk($even, 6), array_chunk($even, 6)],
        'four changing bulk reads' => [array_chunk($even, 6), array_chunk($odd, 6)],
    ];
    $summary = [];
    foreach ($cases as $name => $layouts) {
        $redis->del('site:1:archive:category:3:page:1:terms');
        $samples = [[], []];
        for ($i = 0; $i < SAMPLE_COUNT + 20; ++$i) {
            $wave = $layouts[$i % 2];
            $rendered = [];
            // Alternate which arm runs first, independently of the archive contents.
            foreach (intdiv($i, 2) % 2 ? [1, 0] : [0, 1] as $arm) {
                [$us, $calls, $unused, $data] = render_archive($redis, $wave, (bool) $arm, 'site:1:');
                ksort($data);
                $rendered[] = $data;
                if ($i >= 20) {
                    $samples[$arm][] = [$us, $calls, $unused];
                }
            }
            if ($rendered[0] !== $rendered[1]) {
                throw new RuntimeException('Object results differ between arms');
            }
        }
        foreach ($samples as $arm => $rows) {
            $times = array_column($rows, 0);
            sort($times);
            $summary[$name][$arm ? 'prefetch' : 'bulk'] = [
                'median_us' => round($times[(int) ceil(count($times) / 2) - 1], 1),
                'p95_us' => round($times[(int) ceil(count($times) * .95) - 1], 1),
                'calls_per_render' => array_sum(array_column($rows, 1)) / count($rows),
                'unused_value_bytes_per_render' => array_sum(array_column($rows, 2)) / count($rows),
            ];
        }
    }
    echo json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
}

$dir = sys_get_temp_dir() . '/arc-prefetch-' . bin2hex(random_bytes(8));
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Could not create private Redis directory');
}
$sock = $dir . '/bench.sock';
$server = proc_open(['redis-server', '--port', '0', '--unixsocket', $sock, '--unixsocketperm', '700',
    '--save', '', '--appendonly', 'no', '--dir', $dir], [0 => ['file', '/dev/null', 'r'],
    1 => ['file', $dir . '/redis.log', 'a'], 2 => ['file', $dir . '/redis.log', 'a']], $pipes);
try {
    $redis = new Redis();
    for ($try = 0; $try < 100 && !file_exists($sock) && proc_get_status($server)['running']; ++$try) {
        usleep(10000);
    }
    if (!file_exists($sock)) {
        throw new RuntimeException('Redis could not create its private Unix socket: ' . file_get_contents($dir . '/redis.log'));
    }
    $redis->connect($sock);
    run_benchmark($redis);
} finally {
    proc_terminate($server);
    proc_close($server);
    if (file_exists($sock)) {
        unlink($sock);
    }
    unlink($dir . '/redis.log');
    rmdir($dir);
}
