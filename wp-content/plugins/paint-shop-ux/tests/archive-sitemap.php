<?php
/** Standalone regression test: php tests/archive-sitemap.php */
namespace RankMath {
    class Helper {
        public static function is_module_active($name) { return $name === 'sitemap'; }
        public static function get_settings($name) { return $GLOBALS['settings'][$name]; }
        public function set($group, $key, $val) { $GLOBALS['settings'][$group . '.' . $key] = $val; }
    }
}
namespace RankMath\Sitemap {
    class Sitemap {
        public static function is_cache_enabled() { return true; }
    }
    class Cache {
        public static $cleared = [];
        public static function cached_files() { return []; }
        public static function get_cache_directory() { return __DIR__ . '/'; }
        public static function invalidate_storage($type) { self::$cleared[] = $type; }
    }
}
namespace {
    use RankMath\Sitemap\Cache;
    define('ABSPATH', __DIR__);
    $wpdb = (object) ['term_relationships' => 'prefix_term_relationships', 'posts' => 'prefix_posts'];
    $site = 1;
    $settings = ['sitemap.exclude_terms' => '30,31'];
    $hooks = $options = [];
    function home_url() { return 'https://example.invalid'; }
    function taxonomy_exists($tax) { return $tax === 'product_visibility'; }
    function wc_get_product_visibility_term_ids() {
        return ['exclude-from-catalog' => 51, 'exclude-from-search' => 52, 'outofstock' => 53];
    }
    function get_current_blog_id() { return $GLOBALS['site']; }
    function add_filter($hook, $callback, $priority = 10, $args = 1) {
        $GLOBALS['hooks'][$hook][$priority] = [$callback, $args];
    }
    function remove_filter($hook, $callback, $priority) {
        if (($GLOBALS['hooks'][$hook][$priority][0] ?? null) === $callback) unset($GLOBALS['hooks'][$hook][$priority]);
    }
    function is_admin() { return $GLOBALS['admin'] ?? false; }
    function is_404() { return $GLOBALS['not_found'] ?? false; }
    function is_singular($type) { return $type === 'product' && $GLOBALS['context'] === 'product'; }
    function is_tax($type) { return $type === 'product_cat' && $GLOBALS['context'] === 'product_cat'; }
    function get_queried_object_id() { return $GLOBALS['object_id']; }
    function has_term($terms, $taxonomy, $id) {
        expect($taxonomy === 'product_cat' && $terms === [7, 8], 'Robots match term IDs, not relationship IDs');
        $assignments = [10 => [7], 11 => [8], 12 => [9, 8], 13 => [9]];
        return (bool) array_intersect($terms, $assignments[$id] ?? []);
    }
    function add_action($hook, $callback, $priority = 10, $args = 1) { add_filter($hook, $callback, $priority, $args); }
    function get_option($key) { return $GLOBALS['options'][$key] ?? false; }
    function update_option($key, $value, $autoload) { $GLOBALS['options'][$key] = $value; }
    function delete_option($key) { unset($GLOBALS['options'][$key]); }
    function wp_json_encode($value) { return json_encode($value); }
    function is_wp_error($item) { return $item instanceof \RuntimeException; }
    function rank_math() { return (object) ['settings' => new \RankMath\Helper()]; }
    function wp_parse_id_list($ids) { return array_map('intval', explode(',', $ids)); }
    function expect($ok, $label) { if (!$ok) throw new \RuntimeException($label); }
    function get_term_by($field, $slug, $taxonomy) {
        expect($field === 'slug' && $slug === 'a-neisp' && $taxonomy === 'product_cat', 'Exact lookup');
        if (get_current_blog_id() === 2) return false;
        return (object) ['term_id' => 7, 'term_taxonomy_id' => 80, 'parent' => 0,
            'name' => get_current_blog_id() === 3 ? 'Different category' : 'Я_НЕИСП'];
    }
    function get_term_children($id, $tax) { return get_current_blog_id() === 4 ? [] : [8]; }
    function get_terms($args) {
        expect(!$args['hide_empty'] && $args['include'] === [8], 'Includes empty descendants');
        return [(object) ['term_id' => 8, 'term_taxonomy_id' => 85]];
    }
    class Request {
        public $type = 'product_cat', $main = true;
        public function get($key) { return $key === 'sitemap' ? $this->type : ''; }
        public function is_main_query() { return $this->main; }
    }

    require dirname(__DIR__) . '/inc/hidden-products.php';
    require dirname(__DIR__) . '/inc/archive-sitemap.php';
    $prepare = $hooks['parse_query'][0][0];
    $where = $hooks['rank_math/sitemap/post_count/where'][20][0];
    $pagination = $hooks['rank_math/sitemap/get_posts/where'];
    expect($pagination[20] === [$where, 2], 'Same exclusion for pagination and count');
    $mark = $pagination[30][0];
    $sql = $where(' AND original', 'product');
    expect(str_starts_with($sql, ' AND original AND NOT EXISTS') && str_contains($sql, 'prefix_term_relationships')
        && str_contains($sql, 'object_id = p.ID') && str_contains($sql, 'IN (80,85)'), 'Uses relationship IDs');
    expect(str_contains($sql, 'psu_catalog.term_taxonomy_id = 51')
        && str_contains($sql, 'psu_search.term_taxonomy_id = 52')
        && str_contains($sql, 'psu_search.object_id = psu_catalog.object_id')
        && !str_contains($sql, '53'), 'Both exclusions on same product, regardless of stock');
    $fallback = $hooks['wp_sitemaps_posts_query_args'][20][0];
    $base = ['tax_query' => [['taxonomy' => 'product_cat', 'terms' => [9]]]];
    $tax = $fallback($base, 'product')['tax_query'];
    expect($tax['relation'] === 'AND' && $tax[0] === $base['tax_query'] && $tax[1]['relation'] === 'OR'
        && $tax[1][0]['operator'] === 'NOT IN' && $tax[1][1]['operator'] === 'NOT IN'
        && $fallback($base, 'page') === $base, 'Core fallback preserves other filters and partial visibility');
    expect($where('old', 'page') === 'old', 'Pages unchanged');
    expect($mark('', 'page') === '' && empty($hooks['query']), 'Only product XML needs stable ordering');
    $start = "SELECT DISTINCT p.ID FROM prefix_posts as p WHERE p.post_type = 'product'";
    $end = ' ORDER BY p.post_modified DESC LIMIT 200 OFFSET 3000';
    $unmarked = $start . $sql . $end;
    $marked = $start . $mark($sql, 'product') . $end;
    $order = $hooks['query'][20][0];
    expect($order($unmarked) === $unmarked && isset($hooks['query'][20]), 'Ignore intervening queries');
    $ordered = $order($marked);
    expect($ordered === str_replace('DESC LIMIT', 'DESC, p.ID DESC LIMIT', $marked), 'Tie-break before LIMIT');
    expect(empty($hooks['query']) && $order($ordered) === $ordered, 'One-shot filter, no double order');
    foreach ([
        str_replace("'product'", "'page'", $marked),
        str_replace('prefix_posts', 'other_posts', $marked),
        str_replace('SELECT DISTINCT p.ID', 'SELECT COUNT(*)', $marked),
        str_replace('post_modified', 'post_title', $marked),
    ] as $other) expect($order($other) === $other, 'Unexpected SQL left alone');

    $rank = $hooks['rank_math/frontend/robots'][99][0];
    $core = $hooks['wp_robots'][99][0];
    $normal = ['index' => 'index', 'follow' => 'follow', 'max-image-preview' => 'large'];
    $core_normal = ['index' => true, 'follow' => true, 'max-image-preview' => 'large'];
    foreach ([['product_cat', 7], ['product_cat', 8], ['product', 10], ['product', 11], ['product', 12]]
        as [$context, $object_id]) {
        $result = $rank($normal);
        expect($result['index'] === 'noindex' && $result['follow'] === 'follow'
            && $result['max-image-preview'] === 'large' && !in_array('index', $result, true), 'Archive robots');
        expect($rank(['index', 'nofollow'])['follow'] === 'nofollow', 'Preserve Rank Math nofollow');
        $result = $core($core_normal);
        expect(!isset($result['index']) && $result['noindex'] && $result['follow']
            && $result['max-image-preview'] === 'large', 'Core robots fallback');
        expect($core(['none' => true]) === ['nofollow' => true, 'noindex' => true], 'Preserve restrictive core robots');
    }
    foreach ([['product', 13], ['product', 0], ['product_cat', 9], ['page', 10], ['product_brand', 7]]
        as [$context, $object_id]) {
        expect($rank($normal) === $normal && $core($core_normal) === $core_normal, 'Unrelated pages unchanged');
        expect($rank(['noindex']) === ['noindex'], 'Manual noindex preserved');
    }
    $context = 'product';
    $object_id = 10;
    $not_found = true;
    expect($rank($normal) === $normal, 'Skip 404');
    $not_found = false;
    $admin = true;
    expect($core($core_normal) === $core_normal, 'Skip admin');
    $admin = false;

    $query = new Request();
    $query->main = false;
    $prepare($query);
    $query->main = true;
    $query->type = 'page';
    $prepare($query);
    expect(!Cache::$cleared && $settings['sitemap.exclude_terms'] === '30,31', 'Unrelated queries untouched');
    $options['psu_archive_sitemap_version'] = '1-' . md5(wp_json_encode(['ids' => [7, 8], 'relations' => [80, 85]]));
    foreach (['1', 'product', 'product_cat'] as $query->type) $prepare($query);
    expect($settings['sitemap.exclude_terms'] === '30,31,7,8', 'Term IDs merged with manual exclusions');
    expect(Cache::$cleared === ['product', 'product_cat', '1'], 'Old XML invalidated only once');
    $site = 5;
    $prepare($query);
    $hooks['added_term_relationship'][10][0](12, 53, 'product_visibility');
    expect(!empty($options), 'Stock alone does not affect XML');
    $hooks['added_term_relationship'][10][0](12, 51, 'product_visibility');
    expect(!$options, 'Rebuild on visibility restriction');
    $site = 6;
    $prepare($query);
    $hooks['deleted_term_relationships'][10][0](12, [51, 52], 'product_visibility');
    expect(!$options, 'Rebuild on visibility restore');
    $site = 1;
    $prepare($query);
    $hooks['added_term_relationship'][10][0](12, 85, 'product_brand');
    $hooks['deleted_term_relationships'][10][0](12, [99], 'product_cat');
    expect(!empty($options), 'Unrelated changes keep cache');
    $hooks['added_term_relationship'][10][0](12, 85, 'product_cat');
    expect(!$options, 'Rebuild on membership change');
    $prepare($query);
    $hooks['deleted_term_relationships'][10][0](12, [80], 'product_cat');
    $hooks['shutdown'][10][0]();
    expect(!$options, 'Invalidate concurrent rebuild at end of batch');
    foreach ([2, 3] as $site) {
        $sql = $where('old', 'product');
        expect(!str_contains($sql, 'psu_archive') && str_contains($sql, 'psu_catalog'), 'Visibility independent of archive');
        expect($rank($normal) === $normal, 'Missing or unrelated root leaves robots alone');
    }
    $site = 4;
    expect(str_contains($where('', 'product'), 'IN (80)'), 'Root with no children');
    echo "Archive sitemap filters OK\n";
}
