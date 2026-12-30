<?php
/** Offline Rank Math index contract. No database or live requests. */
namespace RankMath\Sitemap\Providers {
    class Taxonomy {
        public function get_index_links($args, $query, $tax='product_cat', $ids=null) {
            \PSU_Sitemap_Index::last_modified($query);
            $flat = \PSU_Sitemap_Index::taxonomy_pages($args, [$tax]);
            if ($ids !== null) \PSU_Sitemap_Index::remember_page_count($ids, [$tax], $flat+['taxonomy'=>[$tax]]);
            return $flat;
        }
    }
}
namespace {
    ob_start();
    require __DIR__ . '/category-sitemap.php';
    ob_end_clean();
    function remove_filter($hook, $callback, $priority) {
        if (($GLOBALS['hooks'][$hook][0] ?? null) === $callback) unset($GLOBALS['hooks'][$hook]);
    }
    function add_action($hook, $cb, $priority) { add_filter($hook, $cb, $priority, 1); }
    function remove_action($hook, $cb, $priority) { remove_filter($hook, $cb, $priority); }
    function get_current_blog_id() { return $GLOBALS['site']; }
    $site = 1;
    $wpdb = (object) ['last_error'=>''];
    $count = 2422;
    $queries = [];
    $class = PSU_Sitemap_Index::class;
    \RankMath\Helper::$settings = ['sitemap.items_per_page'=>200, 'sitemap.exclude_terms'=>'184,205'];
    expect($class::begin('product') === 'product' && !isset($hooks['get_terms_args']), 'Leave product maps alone');
    expect($class::begin('1') === '1' && isset($hooks['get_terms_args'], $hooks['pre_get_posts']), 'Root only');
    $args = [
        'fields'=>'ids', 'orderby'=>'name', 'hierarchical'=>true, 'hide_empty'=>true,
        'meta_query'=>['relation'=>'OR',
            ['key'=>'rank_math_robots', 'value'=>'noindex', 'compare'=>'NOT LIKE'],
            ['key'=>'rank_math_robots', 'compare'=>'NOT EXISTS']],
    ];
    $query = new class {
        public $main = false;
        public $vars = ['post_type'=>['product'],'posts_per_page'=>1,'orderby'=>'modified',
            'order'=>'DESC','tax_query'=>[['taxonomy'=>'product_cat','terms'=>[1,2]]]];
        public function get($key) { return $this->vars[$key] ?? null; }
        public function set($key,$value) { $this->vars[$key] = $value; }
        public function is_main_query() { return $this->main; }
    };
    $provider = new \RankMath\Sitemap\Providers\Taxonomy();
    $class::last_modified($query);
    expect(!$query->get('no_found_rows') && $class::taxonomy_pages($args,['product_cat']) === $args,
        'Same query from unrelated code must pass through');
    $flat = $provider->get_index_links($args, $query);
    expect($flat['orderby'] === 'term_order' && !$flat['hierarchical'] && $flat['hide_empty']
        && $flat['exclude'] === [184,205] && $flat['meta_query'] === $args['meta_query'], 'Flat term order and exclusions');
    expect($query->get('no_found_rows') && $query->get('order') === 'DESC', 'No unused totals');
    unset($query->vars['no_found_rows']);
    $query->main = true;
    foreach ([['fields'=>'all'],['number'=>1],['include'=>[4]],['exclude'=>[8]],['meta_query'=>[]]] as $change) {
        $other = $change + $args;
        expect($provider->get_index_links($other,$query) === $other, 'Preserve nonstandard request');
    }
    expect(!$query->get('no_found_rows'), 'Main query never touched');
    $query->main = false;
    $query->vars['posts_per_page'] = 2;
    $provider->get_index_links($args,$query);
    expect(!$query->get('no_found_rows'), 'Paginated query never touched');
    for ($i=1; $i<=17; $i++) {
        expect($filter(entry($i),'term','product_cat') === ($i<=13 ? entry($i) : false), 'Actual pages');
    }
    expect(count($queries)===1, 'One count for 17 entries');
    $site = 2;
    $count = 0;
    expect($filter(entry(),'term','product_cat') === false, 'Site isolation');
    $site = 1;
    \RankMath\Helper::$settings['sitemap.tax_product_cat_include_empty'] = true;
    expect(!$provider->get_index_links($args,$query)['hide_empty'], 'Include-empty setting');
    $wpdb->last_error = 'unavailable';
    expect($filter(entry(),'term','product_cat') === entry(), 'Preserve entry on DB errors');
    $wpdb->last_error = '';
    expect($filter(entry(),'term','product_cat') === false, 'Do not cache errors');
    expect($class::end('xml')==='xml' && !isset($hooks['get_terms_args']) && !isset($hooks['pre_get_posts']), 'Cleanup');
    $class::begin('1');
    $count = 1;
    expect($filter(entry(),'term','product_cat') === entry(), 'Rebuild count for next generation');
    $class::end('');
    $class::begin('1');
    $queries = [];
    \RankMath\Helper::$settings['sitemap.tax_product_cat_include_empty'] = false;
    \RankMath\Helper::$settings['sitemap.tax_product_brand_include_empty'] = true;
    $brand = $provider->get_index_links($args, $query, 'product_brand', [42]);
    expect(!$brand['hide_empty'] && $brand['exclude']===[184,205], 'Brand uses its own settings');
    $provider->get_index_links($args, $query, 'product_cat', range(1,201));
    expect($filter(entry(2),'term','product_cat')===entry(2) && !$queries, 'Use real provider count');
    expect($provider->get_index_links($args,$query,'post_tag')===$args, 'Do not change other taxonomies');
    $class::end('');
    expect(!isset($hooks['get_terms']), 'Provider count filter removed');
    echo "Sitemap index boundaries and queries: OK\n";
}
