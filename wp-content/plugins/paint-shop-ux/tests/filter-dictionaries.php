<?php
/** Offline SQL + cache regression. Run with PHP CLI and pdo_sqlite, without loading a store. */
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) exit(1);
define('ABSPATH', __DIR__);
function check_filter(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function add_filter(...$args) {}
function add_action($name, $callable, ...$args) { $GLOBALS['hooks'][$name][] = $callable; }
function get_current_blog_id() { return 1; }
function get_locale() { return 'uk'; }
function is_search() { return $GLOBALS['search']; }
function get_option($key) { return $GLOBALS['hide_stock']; }
function wc_get_product_visibility_term_ids() {
    return ['exclude-from-catalog' => 80, 'exclude-from-search' => 81, 'outofstock' => 82];
}
function wp_cache_get_last_changed($group) { return $GLOBALS['generation']; }
function wp_cache_set_last_changed($group) { return ++$GLOBALS['generation']; }
function wp_cache_get($key, $group) { return $GLOBALS['cache'][$group][$key] ?? false; }
function wp_cache_set($key, $data, $group, $ttl) {
    check_filter($group === 'psu_catalog_filters' && $ttl === 300, 'bounded private cache group');
    $GLOBALS['cache'][$group][$key] = $data;
}
class WP_Term {
    public $taxonomy = 'product_cat';
    public function __construct(public int $term_id, public string $slug = '') {}
}
class WP_Tax_Query {
    public function __construct(private array $scope) {}
    public function get_sql($posts, $id) {
        $where = '';
        foreach ($this->scope as $term) {
            $op = $term['operator'] ?? 'IN';
            $where .= " AND $posts.$id $op (SELECT object_id FROM rel WHERE term_taxonomy_id IN ("
                . implode(',', $term['terms']) . '))';
        }
        return ['join' => '', 'where' => $where];
    }
}
$search = false;
$hide_stock = 'no';
$generation = 1;
$wpdb = new class {
    public $postmeta = 'meta', $posts = 'posts', $term_relationships = 'rel';
    public $term_taxonomy = 'tax', $terms = 'terms', $last_error = '', $queries = 0, $fail = false;
    private PDO $db;
    public function __construct() { $this->db = new PDO('sqlite::memory:'); }
    public function exec($sql) { $this->db->exec($sql); }
    public function prepare($sql, $value) { return str_replace('%s', $this->db->quote($value), $sql); }
    public function get_col($sql) {
        ++$this->queries;
        $this->last_error = $this->fail ? 'fixture failure' : '';
        if ($this->fail) return [];
        return $this->db->query(str_replace('BINARY TRIM(', 'TRIM(', $sql))->fetchAll(PDO::FETCH_COLUMN);
    }
};
$wpdb->exec("
    CREATE TABLE posts(ID, post_type, post_status);
    INSERT INTO posts VALUES (1,'product','publish'),(2,'product','publish'),(3,'product','publish'),
      (4,'product','publish'),(5,'product','publish'),(6,'product','draft'),(7,'page','publish');
    CREATE TABLE meta(post_id, meta_key, meta_value);
    INSERT INTO meta VALUES (1,'_edin_izmer',' 50мл '),(1,'_edin_izmer','50мл'),(2,'_edin_izmer','  '),
      (3,'_edin_izmer','search'),(4,'_edin_izmer','catalog'),(5,'_edin_izmer','empty-stock'),
      (6,'_edin_izmer','draft'),(7,'_edin_izmer','page');
    CREATE TABLE rel(object_id,term_taxonomy_id);
    INSERT INTO rel VALUES (1,10),(2,11),(3,80),(4,81),(5,82),(1,20),(2,20),(1,21),(3,21),(1,30),(2,31);
    CREATE TABLE tax(term_taxonomy_id,term_id,taxonomy);
    INSERT INTO tax VALUES (10,10,'pa_edin_izmer'),(11,11,'pa_edin_izmer'),
      (30,30,'location'),(31,31,'product_brand');
    CREATE TABLE terms(term_id,name);
    INSERT INTO terms VALUES (10,'overridden'),(11,'25 мл');
");
require dirname(__DIR__, 3) . '/mu-plugins/psu-search-filters.php';

$all = psu_catalog_unit_values();
check_filter($all === ['25 мл', '50мл', 'catalog', 'empty-stock'], 'meta precedence and exclusions');
check_filter(psu_catalog_unit_values() === $all && $wpdb->queries === 1, 'warm catalog');
$search = true;
check_filter(psu_catalog_unit_values() === ['25 мл', '50мл', 'empty-stock', 'search'], 'search scope');
$search = false;
$hide_stock = 'yes';
check_filter(psu_catalog_unit_values() === ['25 мл', '50мл', 'catalog'], 'out-of-stock option');
$branch = new WP_Term(20);
check_filter(psu_catalog_unit_values($branch) === ['25 мл', '50мл'], 'branch');
check_filter(psu_catalog_unit_values(new WP_Term(21)) === ['50мл'], 'other branch');
$terms = [new WP_Term(30, 'a'), new WP_Term(31, 'b')];
check_filter(psu_catalog_scoped_terms($terms, 'location', $branch, ['b']) === $terms, 'clearable selection');
check_filter(psu_catalog_scoped_terms($terms, 'location', $branch) === [$terms[0]], 'selection isolated');
check_filter(psu_catalog_scoped_terms($terms, 'product_brand', $branch) === [$terms[1]], 'brand scope');
check_filter($wpdb->queries === 7, 'selection excluded from cache key');
$wpdb->fail = true;
psu_catalog_unit_values(new WP_Term(99));
$wpdb->fail = false;
psu_catalog_unit_values(new WP_Term(99));
psu_catalog_unit_values(new WP_Term(99));
check_filter($wpdb->queries === 9, 'retry errors and cache valid empty sets');

$hooks['updated_post_meta'][0](1, 1, '_price');
$hooks['added_term_relationship'][0](1, 1, 'post_tag');
check_filter($generation === 1, 'unrelated changes');
$wpdb->exec("UPDATE meta SET meta_value='70мл' WHERE post_id=1");
$hooks['updated_post_meta'][0](1, 1, '_edin_izmer');
check_filter(psu_catalog_unit_values($branch) === ['25 мл', '70мл'], 'unit changed');
$wpdb->exec("INSERT INTO rel VALUES (1,80)");
$hooks['added_term_relationship'][0](1, 80, 'product_visibility');
check_filter(psu_catalog_unit_values($branch) === ['25 мл'], 'same-batch visibility');
check_filter($generation === 2, 'one immediate invalidation per batch');
$hooks['shutdown'][0]();
check_filter($generation === 3, 'evict concurrent refills');
echo "Catalog SQL and dictionary cache OK\n";
