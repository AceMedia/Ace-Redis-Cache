<?php
/**
 * Run with wp eval-file on a disposable, loopback WordPress site.
 * The three draft-free fixture posts and their model belong to this test installation.
 */
use AceMedia\RedisCache\NavigationPredictions;
use AceMedia\RedisCache\SettingsStore;

$warm = ($args[0] ?? '') === 'warm';
$expected = $warm ? 'http://127.0.0.1' : 'http://127.0.0.1:19319';
if (wp_get_environment_type() !== 'local' || home_url() !== $expected) {
    WP_CLI::error('Use a disposable local site at ' . $expected . '.');
}
if (is_multisite() || !class_exists(NavigationPredictions::class)) {
    WP_CLI::error('Activate ARC on the single-site fixture first.');
}
global $wp_rewrite;
$wp_rewrite->set_permalink_structure('/%postname%/');
flush_rewrite_rules(false);
$groups = $warm ? ['small-control', 'small-treatment', 'large-control', 'large-treatment'] : [''];
$modelCounts = [];
$heldOut = [];
foreach ($groups as $group) {
    $prefix = 'arc-bench-' . ($group === '' ? '' : $group . '-');
    $ids = [];
    foreach (['source', 'predicted', 'alternative'] as $name) {
        $slug = $prefix . $name;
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
    wp_update_post([
        'ID' => $ids['source'],
        'post_content' => '<p><a id="arc-predicted" href="' . esc_url(get_permalink($ids['predicted'])) . '">Predicted post</a></p>'
            . '<p><a id="arc-alternative" href="' . esc_url(get_permalink($ids['alternative'])) . '">Alternative post</a></p>',
    ]);
    if ($warm) {
        $bytes = strpos($group, 'large-') === 0 ? 98304 : 4096;
        $body = substr(str_repeat('Warm navigation benchmark payload. ', (int) ceil($bytes / strlen('Warm navigation benchmark payload. '))), 0, $bytes);
        foreach (['predicted', 'alternative'] as $name) {
            wp_update_post(['ID' => $ids[$name], 'post_content' => '<p>' . $body . '</p>']);
        }
    }
    $modelCounts[$ids['source']] = [$ids['predicted'] => 75, $ids['alternative'] => 25];
    $heldOut[$ids['source']] = [$ids['predicted'] => 15, $ids['alternative'] => 5];
}
$settings = (array) SettingsStore::get_settings([]);
$settings['enabled'] = 1;
$settings['enable_page_cache'] = $warm ? 1 : 0;
if ($warm) {
    $settings['enable_compression'] = 0;
    $settings['ttl_page'] = 3600;
    $settings['backend'] = 'redis';
}
$settings['enable_ml_preloading'] = true;
SettingsStore::update_settings($settings);
$model = NavigationPredictions::train($modelCounts);
update_option(NavigationPredictions::OPTION, $model, false);
if ($warm) {
    // Include a supported public source without a prediction to exercise coverage separately.
    $heldOut[$ids['alternative']] = [$ids['source'] => 20];
    list($correct, $attempts, $total) = NavigationPredictions::evaluate($model, $heldOut);
    WP_CLI::log(sprintf('Synthetic held-out counts: %d/%d correct among attempts; %d/%d coverage.', $correct, $attempts, $attempts, $total));
}
WP_CLI::success('Prepared the synthetic aggregate prediction fixture.');
