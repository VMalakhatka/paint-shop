<?php
/** Synthetic file cache, no network, WordPress or production data. */
namespace RankMath {
    class Helper {
        static function get_settings($k) { return 2; }
        static function is_module_active($k) { return true; }
    }
}
namespace RankMath\Sitemap {
    class Sitemap { static function is_cache_enabled() { return true; } }
    class Cache {
        public static $registry = [], $invalidated = [];
        static function get_cache_directory() { return $GLOBALS['dir']; }
        static function cached_files($files=null) {
            if ($files !== null) self::$registry = $files;
            return self::$registry;
        }
        static function invalidate_storage($type) { self::$invalidated[] = $type; }
    }
}
namespace {
    use RankMath\Sitemap\Cache;
    define('ABSPATH', __DIR__);
    define('HOUR_IN_SECONDS', 3600);
    $dir = sys_get_temp_dir() . '/psu-maps-' . bin2hex(random_bytes(6)) . '/';
    mkdir($dir, 0700);
    $wpdb = new class {
        public $last_error = '', $posts = 'wp_posts', $postmeta = 'wp_postmeta';
        function get_col($sql) {
            check(str_contains($sql, 'p.post_modified DESC, p.ID DESC') && str_contains($sql, 'rank_math_robots'), 'Stable catalog');
            return ['a', 'b', 'c'];
        }
    };
    class PSU_Archive_Sitemap {
        static function products($where, $type) { return 'psu_archive psu_catalog'; }
    }
    function check($ok, $text) { if (!$ok) throw new RuntimeException($text); }
    function home_url($path='') { return 'https://test.invalid' . $path; }
    function is_wp_error($value) { return false; }
    function get_option($key, $default) { return $GLOBALS['report'] ?? $default; }
    function wp_json_encode($v) { return json_encode($v); }
    function add_filter($hook, $callback, ...$args) { $GLOBALS['hooks'][$hook] = $callback; }
    function add_action(...$args) { add_filter(...$args); }
    function do_action($hook) { ($GLOBALS['hooks'][$hook])(); }
    function apply_filters($hook, $value) { return $value; }
    function update_option($key, $data, $autoload) { $GLOBALS['report'] = $data; }
    function wp_schedule_single_event($time, $hook) { $GLOBALS['scheduled'][] = $hook; }
    function wp_next_scheduled($hook) { return in_array($hook, $GLOBALS['scheduled'] ?? [], true); }
    function lavka_ecosystem_lock_get() { return $GLOBALS['busy'] ?? false; }
    function lavka_ecosystem_lock_release($t) { return $t === 'owned'; }
    function xml($tag, $urls) {
        $root = $tag === 'sitemap' ? 'sitemapindex' : 'urlset';
        $s = '<' . $root . ' xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">';
        foreach ($urls as $url) $s .= "<$tag><loc>https://test.invalid/$url</loc><image:loc>ignored</image:loc></$tag>";
        return $s . "</$root>";
    }
    require dirname(__DIR__) . '/inc/product-sitemaps.php';
    require dirname(__DIR__,2) . '/lavka-total-sync/inc/helpers.php';
    $ps = PSU_Product_Sitemaps::class;
    try {
        $keys = [$ps::key(0),$ps::key(1),$ps::key(2)];
        $index = xml('sitemap', ['product-sitemap1.xml', 'post-sitemap.xml', 'product-sitemap2.xml']);
        foreach ([$index, xml('url',['p/a/','p/a/']),xml('url',['p/old/'])] as $i=>$body) {
            file_put_contents($dir . $keys[$i],$body);
        }
        Cache::$registry = [$keys[1]=>'product', 'other.xml'=>'post'];
        $pages = $ps::catalog();
        $r = $ps::inspect($pages);
        check([$r['duplicates'],$r['missing'],$r['extra'],$r['wrong'],$r['unregistered']] === [1,2,1,[1,2],[0,2]],'Stale map totals');
        $ps::register_files(false,'product');
        $ps::register_files(true,'product_cat');
        check(count(Cache::$registry) === 2, 'Respect veto and unrelated maps');
        $ps::register_files(true,'product');
        check(isset(Cache::$registry[$keys[2]]) && !isset(Cache::$registry[$keys[0]]) && Cache::$registry['other.xml']==='post','Targeted registry');
        $ps::register_files(true,'1');
        check(Cache::$registry[$keys[0]] === '1', 'Index restored');
        foreach (['product_brand','product_cat'] as $tax) {
            $file = 'rank_math_' . md5($tax . '_1_' . home_url()) . '.xml';
            file_put_contents($dir . $file, 'old');
            $ps::register_files(true, $tax);
            check(Cache::$registry[$file] === $tax, 'Restore missing taxonomy entry before invalidation');
        }
        lts_ecosystem_lock_release('other');
        check(empty($scheduled),'No audit on rejected release');
        lts_ecosystem_lock_release('owned');
        do_action('save_post_product');
        check($scheduled === [$ps::EVENT], 'One deferred audit');
        $busy = true;
        do_action($ps::EVENT);
        check(!isset($report) && !Cache::$invalidated,'No invalidation during import');
        $busy = false;
        do_action($ps::EVENT);
        check($report['state']==='refresh_requested' && Cache::$invalidated===['product','1'],'Invalidate only affected generation and index');
        Cache::$invalidated = [];
        do_action($ps::EVENT);
        check($report['state']==='review' && !Cache::$invalidated, 'Persistent mismatch cannot loop cache purges');
        file_put_contents($dir.$keys[1],xml('url',['p/b/','p/a/']));
        unlink($dir.$keys[2]);
        do_action($ps::EVENT);
        check($report['state']==='partial' && $report['cold']===[2] && !Cache::$invalidated,'Missing file is not proof of missing products');
        file_put_contents($dir.$keys[2],xml('url',['p/c/']));
        do_action($ps::EVENT);
        check($report['state']==='ok' && $report['entries']===3 && $report['unique']===3 && !$report['extra'] && !$report['missing'],'Healthy');
        check($ps::inspect($pages,[0=>xml('sitemap',['product-sitemap1.xml','product-sitemap1.xml'])])['wrong']===[0],'Index mismatch');
        check($ps::inspect($pages,[1=>xml('url',['p/a/','p/c/']),2=>xml('url',['p/b/'])])['wrong']===[1,2],'Boundaries shifted');
        foreach (['<!DOCTYPE x><x/>','<broken',str_replace('test.invalid','other.invalid',xml('url',['p/c/']))] as $xml) {
            check($ps::inspect($pages,[2=>$xml])['wrong']===[2],'Invalid XML rejected');
        }
        echo "PASS: sitemap registry, audit, sync release, cold cache and boundaries\n";
    } finally {
        foreach (glob($dir.'*') as $file) unlink($file);
        rmdir($dir);
    }
}
