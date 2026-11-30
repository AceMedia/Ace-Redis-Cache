<?php
/** Isolated checks for the opt-in setting, multisite scope and companion veto. */
namespace {
    if (PHP_SAPI !== 'cli') exit;
    define('ABSPATH', __DIR__ . '/');
    $network = false; $main = false; $subdomains = false; $provider = false;
    function wp_html_excerpt($text,$limit,$suffix) { return substr($text,0,$limit); }
    function sanitize_text_field($text) { return trim(strip_tags($text)); }
    function wp_parse_id_list($text) { return array_unique(array_map('absint',preg_split('/[\s,]+/',$text,-1,PREG_SPLIT_NO_EMPTY))); }
    function absint($n) { return abs((int)$n); }
    function is_multisite() { return $GLOBALS['network']; }
    function is_subdomain_install() { return $GLOBALS['subdomains']; }
    function is_main_site() { return $GLOBALS['main']; }
    function get_current_blog_id() { return 7; }
    function apply_filters($hook,$value) { return $GLOBALS['provider'] || $value; }
    require dirname(__DIR__) . '/includes/class-offline-page.php';
    use AceMedia\RedisCache\OfflinePage;
    function check($ok,$case) { if(!$ok) throw new RuntimeException($case); }
    $availability = new ReflectionMethod(OfflinePage::class,'available');
    if (PHP_VERSION_ID < 80100) $availability->setAccessible(true);
    $allow = static function ($settings) use ($availability) {return $availability->invoke(null,$settings);};
    $settings = ['enabled'=>true,'enable_service_worker'=>true];
    check(!OfflinePage::defaults()['enable_service_worker'],'off by default');
    check(OfflinePage::sanitize(['offline_blog_ids'=>'7,0,2,7', 'offline_message'=>'<b>Offline</b>']) === ['offline_message'=>'Offline','offline_blog_ids'=>'7,2'],'safe public configuration');
    check(!$allow(['enable_service_worker'=>true]),'ARC disabled');
    check($allow($settings),'enabled on single site');
    $network=true;
    check(!$allow($settings),'unlisted subsite');
    $settings['offline_blog_ids']='7';check($allow($settings),'named subsite');
    $main=true;check(!$allow($settings),'root cannot claim sibling subdirectories');
    $subdomains=true;check($allow($settings),'separate hostname can opt in');
    $provider=true;check(!$allow($settings),'existing provider veto');
    echo "PASS offline settings, site selection, scope and companion checks\n";
}
