<?php
// WP_ROOT=/path/to/wordpress php tests/search-relevance.php
// Real WP hooks, WP_Query and Relevanssi search/OR retry, isolated SQLite index.
// No wp-load.php, live database, HTTP requests or customer records.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', rtrim(getenv('WP_ROOT') ?: dirname(__DIR__, 4), '/') . '/');
if (!is_file(ABSPATH . 'wp-content/plugins/relevanssi/lib/search.php') || !is_file(ABSPATH . 'wp-includes/plugin.php')) {
    fwrite(STDERR, "Set WP_ROOT to a local WordPress installation with Relevanssi.\n");
    exit(1);
}
require ABSPATH . 'wp-includes/plugin.php';
require ABSPATH . 'wp-includes/class-wp-query.php';
require ABSPATH . 'wp-content/plugins/relevanssi/lib/search.php';
$wp_plugin_paths = [];
define('WP_PLUGIN_DIR', ABSPATH . 'wp-content/plugins');
define('WPMU_PLUGIN_DIR', ABSPATH . 'wp-content/mu-plugins');
$relevanssi_variables = ['file'=>WP_PLUGIN_DIR . '/relevanssi/relevanssi.php'];
require ABSPATH . 'wp-includes/version.php';
require WP_PLUGIN_DIR . '/relevanssi/lib/init.php';
require dirname(__DIR__) . '/inc/search-relevance.php';
require dirname(__DIR__) . '/inc/search-intent.php';

function relevanssi_get_post_type($id) { return 'product'; }
function is_wp_error($thing) { return false; }
function relevanssi_replace_synonyms_in_terms($terms) { return $terms; }
function relevanssi_replace_stems_in_terms($terms) { return $terms; }
function wp_normalize_path($path) { return $path; }
function relevanssi_default_post_ok() { return true; }
function is_admin() { return $GLOBALS['admin'] ?? false; }
function is_multisite() { return false; }
function get_option($key, $default = false) {
    return [
        'relevanssi_implicit_operator' => $GLOBALS['default_operator'] ?? 'AND',
        'relevanssi_disable_or_fallback' => 'off',
        'relevanssi_doc_count' => 3, 'relevanssi_title_boost' => 1,
        'relevanssi_link_boost' => 1, 'relevanssi_comment_boost' => 1,
        'relevanssi_min_word_length' => 2, 'relevanssi_post_type_weights' => [],
        'relevanssi_fuzzy' => 'never', 'relevanssi_throttle' => 'off',
    ][$key] ?? $default;
}
function esc_sql($s) { return str_replace("'", "''", $s); }
function relevanssi_process_query_args($args) {
    return [
        'query_restrictions' => '', 'query_join' => '', 'query_query' => $args['q'],
        'query_no_synonyms' => $args['q_no_synonyms'], 'phrase_queries' => [],
    ];
}
function relevanssi_add_synonyms($s) { return $s . ' барва'; }
function relevanssi_add_phrase_restrictions($x) { return $x; }
function relevanssi_tokenize($q) { return array_count_values(explode(' ', $q)); }
function relevanssi_populate_array($matches) {}
function relevanssi_is_debug() { return false; }
function relevanssi_strlen($s) { return mb_strlen($s); }
function relevanssi_strtolower($s) { return mb_strtolower($s); }
function relevanssi_increase_value(&$v, $plus) { $v = ($v ?? 0) + $plus; }
$relevanssi_variables = ['relevanssi_table'=>'docs', 'post_type_weight_defaults'=>['post_tag'=>1, 'category'=>1]];
$wpdb = new class {
    private $db;
    public function __construct() {
        $this->db = new PDO('sqlite::memory:');
        $this->db->exec("CREATE TABLE docs(doc INTEGER,term TEXT,title INT DEFAULT 1, content INT DEFAULT 0,
            comment INT DEFAULT 0, tag INT DEFAULT 0, link INT DEFAULT 0, author INT DEFAULT 0, category INT DEFAULT 0,
            excerpt INT DEFAULT 0, taxonomy INT DEFAULT 0, customfield INT DEFAULT 0, mysqlcolumn INT DEFAULT 0,
            type TEXT DEFAULT 'post', item INT DEFAULT 0);
            INSERT INTO docs(doc,term) VALUES (10,'фарба'),(10,'склу'),(20,'фарба'),(30,'склу')");
    }
    public function get_results($sql) { return $this->db->query($sql)->fetchAll(PDO::FETCH_OBJ); }
    public function get_var($sql) { return $this->db->query($sql)->fetchColumn(); }
};

function run_search($text, $flags, $main = false) {
    global $wp_query, $wp_the_query;
    $q = new WP_Query();
    $q->query_vars = $flags + ['s'=>$text, 'fields'=>'ids', 'post_type'=>'product', 'posts_per_page'=>6, 'orderby'=>'relevance'];
    if ($main) $wp_query = $wp_the_query = $q;
    $ids = relevanssi_do_query($q);
    sort($ids);
    return [$ids, $q->found_posts, $q->get('operator')];
}

function expect_result($actual, $expected, $label) {
    if ($actual !== $expected) {
        throw new RuntimeException($label . ' failed. Got ' . var_export($actual, true));
    }
}

$catalog = ['_psu_catalog_query'=>true, 'post_type'=>['product']];
$suggest = ['_psu_suggest'=>true];
$term = PSU_Search_Intent::normalize('краски по стеклу');
$miss = PSU_Search_Intent::normalize('краски по стеклу zzqxm2209815');
$hit = [[10], 1, 'AND'];
$empty = [[], 0, 'AND'];
$broadened = [[10, 20, 30], 3, 'AND'];
$operators = [];
add_filter('relevanssi_search_filters', static function ($args) use (&$operators) {
    $operators[] = $args['operator'];
    return $args;
});
expect_result(run_search($term, $catalog, true), $hit, 'Catalog all terms');
expect_result(run_search($miss, $catalog, true), $empty, 'Catalog unknown term');
expect_result(run_search($miss, $suggest), $empty, 'Public suggestions');
$admin = true;
expect_result(run_search($miss, $suggest), $empty, 'Admin AJAX suggestions');
expect_result(run_search($term, $suggest), $hit, 'Admin AJAX exact terms');
expect_result($operators, array_fill(0, 5, 'AND'), 'Strict searches execute once');
expect_result(run_search($miss, $catalog, true), $broadened, 'Admin main query');
$admin = false;

$nested = false;
add_filter('relevanssi_fallback', static function ($params) use ($catalog, $miss, $broadened, &$nested) {
    if (!$nested && !empty($params['args']['_psu_require_all'])) {
        $nested = true;
        expect_result(run_search($miss, $catalog), $broadened, 'Nested WP_Query with inherited catalog flag');
    }
    return $params;
}, 9);
add_filter('relevanssi_fallback', static function ($params) {
    if (!empty($params['args']['_psu_require_all'])) {
        expect_result($params['args']['operator'], 'AND', 'Original operator for later hooks');
    }
    return $params;
}, 12);
expect_result(run_search($miss, $catalog, true), $empty, 'Catalog enclosing nested search');
expect_result($nested, true, 'Nested test ran');
expect_result(run_search($miss, [], true), $broadened, 'Unmarked product search after strict miss');
expect_result(has_filter('relevanssi_fallback', 'relevanssi_or_fallback'), 10, 'Native callback still registered');

$default_operator = 'OR';
expect_result(run_search($term, $catalog, true), $hit, 'Catalog ignores site OR synonyms');
expect_result(run_search($miss, $suggest), $empty, 'Suggestion ignores site OR');
expect_result(run_search($term, [], true), [[10,20,30], 3, 'OR'], 'Unmarked query keeps site OR');
$wp_query->set('_psu_catalog_query', true);
$args = ['q'=>'', 'operator'=>'OR', 'post_query'=>[10]];
expect_result(apply_filters('relevanssi_search_params', $args, $wp_query), $args, 'Catalog with no text or SKU-only restriction');
echo "Relevanssi catalog, suggestions, nested queries and native fallback OK\n";
