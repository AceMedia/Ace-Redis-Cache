<?php
/** Standalone checks, using a synthetic theme directory made by the build test. */
define('ABSPATH', __DIR__);
require __DIR__ . '/../includes/class-critical-css.php';
function wp_json_encode($value) { return json_encode($value); }
use AceMedia\RedisCache\CriticalCss;
function verify($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
}

$dir = $argv[1];
$html = file_get_contents($dir . '/page.html');
$theme = $dir . '/theme';
$uri = 'https://fixture.invalid/wp-content/themes/test';
$apply = static function ($input) use ($theme, $uri) {return CriticalCss::apply_manifest($input, $theme, $uri);};
$built = $apply($html);
verify($html !== $built && strpos($built, '<link is="aceredis-critical-link"') !== false, 'Matched document did not receive the build.');
file_put_contents($dir . '/built.html', $built);
verify($apply($html . ' ') === $html . ' ', 'Changed HTML used stale CSS.');
verify(CriticalCss::apply_manifest($html, $theme, $uri . '/changed') === $html, 'Wrong stylesheet directory used the build.');
$manifest = $theme . '/arc-critical-css/' . hash('sha256', $html) . '.json';
$raw = file_get_contents($manifest);
$entry = json_decode($raw, true);
foreach (['format' => 2, 'critical' => '</style>', 'href' => 'https://elsewhere.invalid/style.css', 'viewports' => [[390, 844], ['not a number',844]], 'document' => 'old'] as $key => $bad) {
    file_put_contents($manifest, json_encode(array_merge($entry, [$key => $bad])));
    verify($apply($html) === $html, 'Did not fall back for ' . $key);
}
file_put_contents($manifest, str_repeat('x', 32769));
verify($apply($html) === $html, 'Oversized manifest accepted.');
unlink($manifest);
verify($apply($html) === $html, 'Missing manifest accepted.');
file_put_contents($manifest, $raw);
$asset = $theme . '/' . basename($entry['href']);
$style = file_get_contents($asset);
file_put_contents($asset, $style . ' ');
verify($apply($html) === $html, 'Changed CSS reused stale artefact.');
file_put_contents($asset, $style);
verify($apply($html) === $built, 'Restored inputs did not reproduce the build.');
$newStyle = $style . "\nfooter {color: black}";
$newHash = hash('sha256', $newStyle);
$newAsset = str_replace($entry['stylesheet'], $newHash, $asset);
file_put_contents($newAsset, $newStyle);
$newHtml = str_replace($entry['stylesheet'], $newHash, $html);
verify($apply($newHtml) === $newHtml, 'A newly released stylesheet borrowed an old build.');
verify($apply($html) === $built, 'A retained immutable file stopped working after a new release.');
unlink($asset);
verify($apply($html) === $html, 'A removed stylesheet was newly optimised.');
file_put_contents($asset, $style);
echo "Matched build, stale inputs and invalid manifest checks passed.\n";
