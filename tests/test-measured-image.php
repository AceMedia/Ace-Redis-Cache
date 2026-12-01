<?php
/** Run with wp --skip-plugins --skip-themes eval-file on a disposable WordPress site. */
require_once dirname(__DIR__) . '/includes/class-measured-image.php';
use AceMedia\RedisCache\MeasuredImage;

$url = 'https://test.invalid/events/';
$attrs = ['/fallback.jpg', '', '', 'hero', ''];
$image = '<img id="hero" src="/fallback.jpg" loading="lazy" width="1200" height="600">';
$picture = '<picture><source type="image/webp" media="(max-width: 600px)" srcset="/small.webp"><source srcset="/large.webp">' . $image . '</picture>';
$time = time();
$profile = ['format' => 1, 'url' => $url, 'image' => hash('sha256', implode("\0", $attrs)), 'measured' => $time];
$apply = static function ($html, $entry = null) use ($url, $profile, $time) {
    return MeasuredImage::apply_profile($html, $url, $entry ?? $profile, $time);
};
$require = static function ($condition, $case) {
    if (!$condition) { throw new RuntimeException($case); }
};
$result = $apply($picture);
$require(strpos($result, 'fetchpriority="high"') !== false && strpos($result, 'loading="eager"') !== false, 'Promote the matching image');
$require(substr($picture, 0, strpos($picture, '<img')) === substr($result, 0, strpos($result, '<img')), 'Preserve Lens picture source markup');
foreach ([
    $picture . $image,
    str_replace('fallback.jpg', 'replacement.jpg', $picture),
    $picture . '<img fetchpriority="high" src="/other.jpg">',
    '<link rel="preload" as="image" href="/other.jpg">' . $picture,
    str_replace('id="hero"', 'id="hero" data-src="/late.jpg"', $picture),
] as $html) { $require($apply($html) === $html, 'Ambiguous, conflicting or replaced image should be unchanged'); }
foreach (['url' => $url . 'other', 'measured' => $time - 604801, 'image' => 'bad'] as $name => $value) {
    $require($apply($picture, [$name => $value] + $profile) === $picture, 'Ignore invalid or expired profiles');
}
$auto = str_replace('loading="lazy"', 'sizes="auto, 100vw" loading="lazy"', $image);
$attrs[2] = 'auto, 100vw';
$require($apply($auto, ['image' => hash('sha256', implode("\0", $attrs))] + $profile) === $auto, 'Preserve native automatic image sizing');
echo "PASS: responsive picture, priority, lazy loading, conflicts, stale profiles, replacement images and auto sizes\n";

$directory = sys_get_temp_dir() . '/aceredis-lcp-' . wp_generate_uuid4();
$profiles = $directory . '/arc-lcp-images';
$file = $profiles . '/' . hash('sha256', $url) . '.json';
$original_server = $_SERVER;
$theme = static function () use ($directory) { return $directory; };
$home = static function () { return 'https://test.invalid/'; };
try {
    wp_mkdir_p($profiles);
    file_put_contents($file, wp_json_encode($profile));
    add_filter('stylesheet_directory', $theme);
    add_filter('home_url', $home);
    $_SERVER['HTTPS'] = 'on';
    $_SERVER['HTTP_HOST'] = 'test.invalid';
    $_SERVER['REQUEST_URI'] = '/events/';
    $require(MeasuredImage::apply($picture) === $result, 'Read the matching theme profile');
    $_SERVER['REQUEST_URI'] = '/events/?preview=true';
    $require(MeasuredImage::apply($picture) === $picture, 'Do not use a query variant');
    $_SERVER['REQUEST_URI'] = '/events/';
    $_SERVER['HTTP_HOST'] = 'other.invalid';
    $require(MeasuredImage::apply($picture) === $picture, 'Do not use another site profile');
    $_SERVER['HTTP_HOST'] = 'test.invalid';
    file_put_contents($file, 'broken');
    $require(MeasuredImage::apply($picture) === $picture, 'Ignore a corrupt build');
} finally {
    $_SERVER = $original_server;
    remove_filter('home_url', $home);
    remove_filter('stylesheet_directory', $theme);
    if (file_exists($file)) { unlink($file); }
    if (is_dir($profiles)) { rmdir($profiles); }
    if (is_dir($directory)) { rmdir($directory); }
}
echo "PASS: theme profile discovery, exact guest URL, alternate host and corrupt build\n";
