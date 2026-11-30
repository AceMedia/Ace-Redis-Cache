<?php
/** Run with php tests/test-navigation-predictions.php. */
define('ABSPATH', __DIR__);
require_once dirname(__DIR__) . '/includes/class-navigation-predictions.php';
use AceMedia\RedisCache\NavigationPredictions;
function check_prediction($ok, $message) {
    if (!$ok) { throw new RuntimeException($message); }
}
$file = tempnam(sys_get_temp_dir(), 'arc-nav-test-');
try {
    $header = "from_post_id,to_post_id,count\n";
    file_put_contents($file, $header . "1,2,14\n1,3,6\n2,3,11\n3,1,20\n3,2,20\n");
    $model = NavigationPredictions::train(NavigationPredictions::read_counts($file));
    check_prediction($model === [1 => 2], 'Support and dominance thresholds');
    $result = NavigationPredictions::evaluate($model, [1 => [2 => 16, 3 => 4], 2 => [3 => 8]]);
    check_prediction($result === [16, 20, 28], 'Independent prediction accuracy and coverage');
    foreach (['1,2,15,session-id', '1,1,13', '1,2,-1', "1,2,1\n1,2,2", '1,2,1000000000'] as $invalid) {
        file_put_contents($file, $header . $invalid . "\n");
        try { NavigationPredictions::read_counts($file); } catch (RuntimeException $expected) { continue; }
        throw new RuntimeException('Accepted invalid row');
    }
} finally { unlink($file); }
echo "Navigation prediction model tests passed.\n";
