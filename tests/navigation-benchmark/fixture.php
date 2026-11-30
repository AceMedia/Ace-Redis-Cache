<?php
/**
 * Run with wp eval-file on a disposable, loopback WordPress site.
 * The three draft-free fixture posts and their model belong to this test installation.
 */
use AceMedia\RedisCache\NavigationPredictions;
use AceMedia\RedisCache\SettingsStore;

if (wp_get_environment_type() !== 'local' || home_url() !== 'http://127.0.0.1:19319') {
    WP_CLI::error('Use a disposable local site at http://127.0.0.1:19319.');
}
if (is_multisite() || !class_exists(NavigationPredictions::class)) {
    WP_CLI::error('Activate ARC on the single-site fixture first.');
}
$ids = [];
foreach (['source', 'predicted', 'alternative'] as $name) {
    $slug = 'arc-bench-' . $name;
    $post = get_page_by_path($slug, OBJECT, 'post');
    if ($post && get_post_meta($post->ID, '_arc_benchmark', true) !== '1') {
        WP_CLI::error('An existing post uses a fixture slug.');
    }
    $id = $post ? $post->ID : wp_insert_post([
        'post_title' => 'Benchmark ' . $name,
        'post_name' => $slug,
        'post_content' => '<p>Navigation benchmark destination.</p>',
        'post_status' => 'publish',
        'post_type' => 'post',
        'meta_input' => ['_arc_benchmark' => 1],
    ], true);
    if (is_wp_error($id)) { WP_CLI::error($id->get_error_message()); }
    $ids[$name] = $id;
}
global $wp_rewrite;
$wp_rewrite->set_permalink_structure('/%postname%/');
flush_rewrite_rules(false);
wp_update_post([
    'ID' => $ids['source'],
    'post_content' => '<p><a id="arc-predicted" href="' . esc_url(get_permalink($ids['predicted'])) . '">Predicted post</a></p>'
        . '<p><a id="arc-alternative" href="' . esc_url(get_permalink($ids['alternative'])) . '">Alternative post</a></p>',
]);
$settings = (array) SettingsStore::get_settings([]);
$settings['enabled'] = 1;
$settings['enable_page_cache'] = 0;
$settings['enable_ml_preloading'] = true;
SettingsStore::update_settings($settings);
update_option(NavigationPredictions::OPTION, NavigationPredictions::train([
    $ids['source'] => [$ids['predicted'] => 75, $ids['alternative'] => 25],
]), false);
WP_CLI::success('Created source, predicted and alternative posts with a 75/25 aggregate training fixture.');
