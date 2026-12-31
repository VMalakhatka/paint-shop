<?php
namespace RankMath {
    class Helper {
        static function get_settings($k) { return $GLOBALS['settings'][$k] ?? false; }
        static function is_module_active($k) { return true; }
    }
}
namespace RankMath\Sitemap {
    class Sitemap { static function is_cache_enabled() { return true; } }
    class Cache {
        static function invalidate_storage($type) { $GLOBALS['invalidated'][]=$type; }
    }
}
namespace {
    define('ABSPATH', __DIR__);
    define('HOUR_IN_SECONDS', 3600);
    function wp_strip_all_tags($s) { return strip_tags($s); }
    function add_action($name,$callback,...$a) { $GLOBALS['actions'][$name]=$callback; }
    function check($ok,$msg) { if (!$ok) throw new RuntimeException($msg); }
    function wp_parse_id_list($s) { return array_map('intval',explode(',', $s)); }
    function get_option($key,$default) { return $GLOBALS['options'][$key] ?? $default; }
    function update_option($key,$value,$autoload) {
        check(!$autoload,'No autoload on regular storefront');
        $GLOBALS['options'][$key]=$value;
    }
    function lavka_ecosystem_lock_get() { return $GLOBALS['lock']; }
    function rank_math() { return $GLOBALS['rm']; }
    function lts_get_options() {
        return ['cat_desc_prefix_html'=>'<p class="import">','cat_desc_suffix_html'=>'</p>'];
    }
    function get_post_type($id) { return $id === 4 ? 'product' : 'post'; }
    class PSU_Product_Sitemaps {
        const EVENT='test_verify';
        static function eligible_sql() { return 'eligible_products'; }
        static function schedule() { $GLOBALS['scheduled']=true; }
    }
    require dirname(__DIR__).'/inc/catalog-sitemap.php';
    function row($id,$tt,$parent=0,$description='',$tax='product_cat',$count=1) {
        return (object)['term_id'=>$id,'term_taxonomy_id'=>$tt,'parent'=>$parent,
            'description'=>$description,'name'=>'Test','taxonomy'=>$tax,'count'=>$count];
    }
    $wpdb = new class {
        public $posts='p',$term_taxonomy='tt',$terms='t',$term_relationships='r',$last_error='';
        public $rows, $reads=0, $midImport=false, $relationships=[11,71,99];
        function get_results($sql) { ++$this->reads; return $this->rows; }
        function get_col($sql) {
            check(str_contains($sql,'eligible_products'),'Shared visibility');
            if ($this->midImport) $GLOBALS['lock']=true;
            return $this->relationships;
        }
    };
    $wpdb->rows = [row(1,11,2),row(2,22,3),row(3,33),row(4,44),row(5,55,0,'<p>&nbsp;</p>'),
        row(6,66,0,'<p style="color:red">0</p>'),row(7,71,0,'','product_brand'),row(8,81,0,'','product_brand'),
        row(9,99,10),row(10,100,9),row(11,110,0,'1'),row(12,120,0,'<b>Test</b>'),
        row(13,130,0,'Детальний опис'),row(14,140,0,'<img src="/photo.jpg">'),row(15,150,0,'','product_cat',0),
        row(16,160,0,'<p class="import">!БЕЗ ЗНИЖОК ЗНЯТІ З ВИР-ВА.Набір наконечників</p>'),
        row(17,170,0,'<p class="import">ЗНЯТІ З ВИР-ВА. Набір</p><p>Як підібрати заміну</p>'),
        row(18,180,0,'<p>3</p>'),row(19,190,0,'<p class="import">'.str_repeat('о',101).'</p>'),
        row(20,200,0,'<p class="import"><a href="/blog/">Огляд</a></p>'),row(21,210,0,'<p>Огляд</p>')];
    $lock = $scheduled = false;
    $invalidated = [];
    $rm = (object) ['settings'=>new class {
        function set($module,$key,$s) { $GLOBALS['settings'][$module.'.'.$key]=$s; }
    }];
    $q = new class {
        public $map='product';
        function is_main_query(){return true;}
        function get($name){return $this->map;}
    };
    $settings = ['sitemap.exclude_terms'=>'3,200'];
    $prepare = $actions['parse_query'];
    $refresh = $actions[PSU_Product_Sitemaps::EVENT];
    $prepare($q);
    check(!$wpdb->reads,'Ordinary and product requests do not compute term memberships');
    $q->map='1';
    $prepare($q);
    $excluded = wp_parse_id_list($settings['sitemap.exclude_terms']);
    check($excluded===[3,200,4,5,6,8,11,12,16,18], 'Parents, cycles, content, empty flags, explicit and archive exclusions');
    check($invalidated===['product_cat','product_brand','1'],'No purge of product XML');
    $invalidated=[];
    $q->map='product_brand';
    $prepare($q);
    check($wpdb->reads===1 && !$scheduled,'Warm XML uses one generation');
    $refresh();
    check(!$invalidated,'Stable membership does not purge');
    $lock=true;
    $wpdb->relationships[] = 81;
    $previous=$refresh();
    check($scheduled && !$invalidated && in_array(8,$previous['exclude'],true),'Import defers changes');
    $scheduled=$lock=false;
    $wpdb->midImport=true;
    check($refresh()===$previous && !$invalidated && $scheduled,'Lock acquired during read');
    $lock=$wpdb->midImport=false;
    $next=$refresh();
    check(!in_array(8,$next['exclude'],true) && count($invalidated)===3,'Reinstate brand with first product');
    $wpdb->relationships=[71];
    $settings['sitemap.tax_product_cat_include_empty']=true;
    $next=$refresh();
    check(!array_diff([1,2,3,8,15],$next['exclude']),'Last visible assignment removed, including ancestors');
    $invalidated=[];
    $wpdb->last_error='failed';
    $scheduled=false;
    check($refresh()===$next && $scheduled && !$invalidated,'Keep last generation on failed query');
    $scheduled=false;
    $actions['added_term_relationship'](1,2,'other');
    $actions['updated_post_meta'](0,4,'_price');
    check(!$scheduled,'Ignore unrelated changes');
    $actions['updated_post_meta'](0,4,'rank_math_robots');
    check($scheduled,'Recheck robots changes');
    $scheduled=false;
    $actions['deleted_term_relationships'](1,[2],'product_cat');
    check($scheduled,'Recheck membership-only changes');
    echo "Catalog sitemap, cron, cache and visibility: OK\n";
}
