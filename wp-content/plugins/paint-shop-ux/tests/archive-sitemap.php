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
        public static function invalidate_storage($type) { self::$cleared[] = $type; }
    }
}
namespace {
    use RankMath\Sitemap\Cache;
    define('ABSPATH', __DIR__);
    $wpdb = (object) ['term_relationships' => 'prefix_term_relationships'];
    $site = 1;
    $settings = ['sitemap.exclude_terms' => '30,31'];
    $hooks = $options = [];
    function get_current_blog_id() { return $GLOBALS['site']; }
    function add_filter($hook, $callback, $priority, $args) { $GLOBALS['hooks'][$hook] = [$callback, $priority, $args]; }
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

    require dirname(__DIR__) . '/inc/archive-sitemap.php';
    $prepare = $hooks['parse_query'][0];
    $where = $hooks['rank_math/sitemap/post_count/where'][0];
    expect($hooks['parse_query'][1] === 0, 'Before Rank Math XML cache');
    expect($hooks['rank_math/sitemap/get_posts/where'] === [$where, 20, 2], 'Same rule for pagination');
    $sql = $where(' AND original', 'product');
    expect(str_starts_with($sql, ' AND original AND NOT EXISTS') && str_contains($sql, 'prefix_term_relationships')
        && str_contains($sql, 'object_id = p.ID') && str_contains($sql, 'IN (80,85)'), 'Uses relationship IDs');
    expect($where('old', 'page') === 'old', 'Pages unchanged');
    $query = new Request();
    $query->main = false;
    $prepare($query);
    $query->main = true;
    $query->type = 'page';
    $prepare($query);
    expect(!Cache::$cleared && $settings['sitemap.exclude_terms'] === '30,31', 'Unrelated queries untouched');
    foreach (['1', 'product', 'product_cat'] as $query->type) $prepare($query);
    expect($settings['sitemap.exclude_terms'] === '30,31,7,8', 'Term IDs merged with manual exclusions');
    expect(Cache::$cleared === ['product', 'product_cat', '1'], 'Old XML invalidated only once');
    $hooks['added_term_relationship'][0](12, 85, 'product_brand');
    $hooks['deleted_term_relationships'][0](12, [99], 'product_cat');
    expect(!empty($options), 'Unrelated changes keep cache');
    $hooks['added_term_relationship'][0](12, 85, 'product_cat');
    expect(!$options, 'Rebuild on membership change');
    $prepare($query);
    $hooks['deleted_term_relationships'][0](12, [80], 'product_cat');
    $hooks['shutdown'][0]();
    expect(!$options, 'Invalidate concurrent rebuild at end of batch');
    foreach ([2, 3] as $site) expect($where('old', 'product') === 'old', 'Missing or unrelated root');
    $site = 4;
    expect(str_contains($where('', 'product'), 'IN (80)'), 'Root with no children');
    echo "Archive sitemap filters OK\n";
}
