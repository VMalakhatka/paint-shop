<?php
/** Standalone regression test: php tests/catalog-recovery.php */
define('ABSPATH', __DIR__);
define('OBJECT', 'OBJECT');

class PSU_Category_Menu {
    public static $tree = ['visible' => [42 => true], 'blocked' => []];
    public static function index() { return self::$tree; }
}
function add_action($name, $fn, $priority) { $GLOBALS['hook'] = [$name, $fn, $priority]; }
function wp_parse_url($url, $part = -1) { return parse_url($url, $part); }
function home_url($path) { return 'https://example.org/store' . $path; }
function trailingslashit($path) { return rtrim($path, '/') . '/'; }
function wc_get_product_visibility_term_ids() { return ['exclude-from-catalog' => 8, 'outofstock' => 9]; }
function wc_get_page_id($key) { return $key === 'shop' ? 1 : 2; }
function get_post($id) { return (object) ['post_type'=>'page', 'post_status'=>'publish', 'post_password'=>'', 'slug'=>$id === 1 ? '' : 'my-account']; }
function get_page_by_path($slug, $output, $types) { return (object) ['slug'=>$slug, 'post_status'=>$GLOBALS['published'], 'post_password'=>'']; }
function get_permalink($p) { return home_url($p->slug ? '/' . $p->slug . '/' : '/'); }
function get_term_by($field, $slug, $tax) {
    $expected = $GLOBALS['canonical'];
    if ($slug !== substr($expected, strrpos($expected, '/') + 1)) return false;
    if (($tax === 'product_brand') !== str_starts_with($expected, 'brand/')) return false;
    return (object) ['term_id' => 42];
}
function is_wp_error($term) { return false; }
function get_term_link($term) { return $GLOBALS['override'] ?? home_url('/' . implode('/', array_map('rawurlencode', explode('/', $GLOBALS['canonical']))) . '/'); }
function get_option($key) { return 'yes'; }
function is_user_logged_in() { return $GLOBALS['logged']; }
function psu_catalog_supplier_terms($visible) { return $visible && $GLOBALS['public'] ? [(object) ['term_id'=>42]] : []; }
function wp_list_pluck($rows, $key) { return array_column($rows, $key); }
function get_posts($args) {
    if ($args['post_type'] !== 'product' || $args['post_status'] !== 'publish' || $args['has_password']
        || $args['tax_query'][1]['terms'] !== [8, 9] || $args['tax_query'][2]['terms'] !== ['a-neisp']) {
        throw new RuntimeException('Guard for brand products missing');
    }
    return $GLOBALS['items'];
}
function expect_route($path, $want = null, $status = 301) {
    $expected = $want === null ? [] : [home_url($want), $status];
    if (psu_catalog_recovery_target('/store/' . $path) !== $expected) throw new RuntimeException($path);
}
function is_404() { return $GLOBALS['missing']; }
function is_admin() { return false; }
function wp_doing_ajax() { return false; }
function is_feed() { return false; }
function is_embed() { return false; }
function is_preview() { return false; }
function wp_unslash($value) { return $value; }
function wp_safe_redirect($url, $status, $owner) { $GLOBALS['calls'][] = [$url, $status, $owner]; return false; }
require dirname(__DIR__) . '/inc/catalog-recovery.php';
if ($hook !== ['template_redirect', 'psu_recover_catalog_404', 5]) throw new RuntimeException('Missing early redirect');

$aliases = require dirname(__DIR__) . '/inc/catalog-aliases.php';
foreach ($aliases as $from => $canonical) {
    if (isset($aliases[$canonical]) || !str_starts_with($canonical, 'category/')
        || !preg_match('~^(?:product-)?category/~', $from)) throw new RuntimeException('Chain or unsafe route');
    $encoded = implode('/', array_map('rawurlencode', explode('/', $from)));
    expect_route($encoded . '/', '/' . implode('/', array_map('rawurlencode', explode('/', $canonical))) . '/');
}
$canonical = 'category/papir-ta-karton/metaliki-17';
$old = 'product-category/папір-та-картон/металіки';
expect_route($old, '/' . $canonical . '/');
expect_route($canonical);
expect_route($canonical . '/page/2/?pp=12', '/' . $canonical . '/?pp=12', 302);
expect_route($canonical . '/page/3', '/' . $canonical . '/', 302);
foreach (['?add-to-cart=21', '?pp=12&add-to-cart=21', '?pp=0', '?per_page=201', '?s=paint', '?filter_color=red'] as $suffix) {
    expect_route($old . $suffix);
    expect_route($canonical . '/page/3/' . $suffix);
}
foreach (['category/wrong/metaliki-17/page/3/', 'category/a-neisp/page/4', 'category/papir-ta-karton/metaliki-18',
    'p/old/', 'checkout/', 'my-account/', 'category/../brand/x/page/5/', $canonical . '/lazy', $canonical . '/222',
    'category//papir-ta-karton/metaliki-17/page/5/', 'category/papir-ta-karton%2fmetaliki-17/page/5/', 'contact%00'] as $path) expect_route($path);
$override = 'https://other.invalid/store/' . $canonical . '/';
expect_route($old);
$override = home_url('/category/changed/metaliki-17/');
expect_route($old);
unset($override);
PSU_Category_Menu::$tree['blocked'][42] = true;
expect_route($old);
PSU_Category_Menu::$tree = ['visible'=>[]];
expect_route($old);
PSU_Category_Menu::$tree = false;
expect_route($old);
$canonical = 'brand/pebeo-франция';
$public = true;
$items = [5];
expect_route($canonical . '/page/55/', '/brand/' . rawurlencode('pebeo-франция') . '/', 302);
$public = false;
expect_route($canonical . '/page/55/');
$public = true;
$items = [];
expect_route($canonical . '/page/55/');
$logged = false;
expect_route('category/', '/', 302);
expect_route('register', '/my-account/', 302);
$logged = true;
expect_route('register');
$published = 'draft';
expect_route('contact-us/');
$published = 'publish';
expect_route('contact-us/', '/kontakty-ta-rekvizyty/');
$_SERVER['REQUEST_URI'] = '/store/contact/';
$calls = [];
foreach ([[false, 'GET'], [true, 'POST'], [true, 'HEAD'], [true, 'GET']] as [$missing, $method]) {
    $_SERVER['REQUEST_METHOD'] = $method;
    psu_recover_catalog_404();
}
if (count($calls) !== 2 || $calls[0] !== [home_url('/kontakty-ta-rekvizyty/'), 301, 'Paint Shop UX']) throw new RuntimeException('Request boundary');
echo 'OK: ' . count($aliases) . " aliases, pagination, visibility, URL and method guards\n";
