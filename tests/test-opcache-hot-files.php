<?php
/** Run with php -d opcache.enable_cli=1 -d opcache.file_update_protection=0. */
define('ABSPATH', sys_get_temp_dir() . '/arc-hot-files-' . bin2hex(random_bytes(8)) . '/');
mkdir(ABSPATH);
function get_stylesheet_directory() { return ABSPATH; }
function get_template_directory() { return ABSPATH; }
function apply_filters($hook, $files) {
    return array_merge($files, [ABSPATH . 'alias.php', ABSPATH . 'cached.php', ABSPATH . 'missing.php']);
}
require dirname(__DIR__) . '/includes/class-opcache-helper.php';
try {
    file_put_contents(ABSPATH . 'functions.php', '<?php function arc_hot_file_fixture() {}');
    file_put_contents(ABSPATH . 'index.php', '<?php return 1;');
    file_put_contents(ABSPATH . 'cached.php', '<?php return 2;');
    symlink(ABSPATH . 'functions.php', ABSPATH . 'alias.php');
    require ABSPATH . 'alias.php';
    if (!opcache_compile_file(ABSPATH . 'cached.php')) {
        throw new RuntimeException('Enable CLI OPcache for this isolated test');
    }
    $compiled = \AceMedia\RedisCache\OpcacheHelper::prime_hot_files();
    if ($compiled !== ['index.php'] || \AceMedia\RedisCache\OpcacheHelper::prime_hot_files() !== []) {
        throw new RuntimeException('Incorrect list of newly compiled hot files');
    }
    echo "PASS: hot-file priming with a loaded theme, symlink, cached file, missing file and repeated call\n";
} finally {
    foreach (glob(ABSPATH . '*') as $file) { unlink($file); }
    rmdir(ABSPATH);
}
