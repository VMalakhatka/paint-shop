<?php
/** Standalone CLI regression suite, no WP installation, database or production requests. */
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) exit(1);
define('ABSPATH', __DIR__);
define('OBJECT', 'OBJECT');

class WP_Error {
    public function __construct(public string $code, public string $message) {}
    public function get_error_message() { return $this->message; }
}
class WP_Term {
    public function __construct(public int $term_id, public string $taxonomy, public string $name) {}
}
class TestResponse extends Exception {}
$settings = [];
$staff = false;
$partner = false;
$customer = (object) ['ID' => 0, 'roles' => []];
$pages = [
    11 => (object) ['ID' => 11, 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => '', 'url' => 'https://store.test/dlia-maistriv/'],
    12 => (object) ['ID' => 12, 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => '', 'url' => 'https://store.test/schools/'],
];
$categories = [1, 2, 3, 4, 5, 6];
$terms = [
    1 => new WP_Term(1, 'product_cat', 'Glass'),
    5 => new WP_Term(5, 'product_cat', 'Paint'),
    6 => new WP_Term(6, 'product_cat', 'Red'),
];
$queries = [];
$brandQueries = 0;
$checks = 0;
function check($ok, string $test) {
    if (!$ok) throw new RuntimeException($test);
    ++$GLOBALS['checks'];
}
function __($s, $domain) { return $s; }
function esc_html__($s, $domain) { return $s; }
function esc_html($s) { return htmlspecialchars($s); }
function wp_unslash($s) { return $s; }
function is_wp_error($s) { return $s instanceof WP_Error; }
function sanitize_text_field($s) { return trim(strip_tags($s)); }
function get_option($name, $default) { return $GLOBALS['settings']; }
function update_option($name, $value, $autoload) {
    check($name === 'psu_cooperation' && !$autoload, 'Only non-autoloaded settings may change');
    $GLOBALS['settings'] = $value;
}
function current_user_can($cap) { return $cap === 'manage_woocommerce' && $GLOBALS['staff']; }
function check_admin_referer($key) { check($key === 'psu_cooperation_save_schools', 'Nonce bound to offer'); }
function check_ajax_referer($key, $field) { check($key === 'psu_cooperation_terms' && $field === 'security', 'Search nonce'); }
function wp_die($message, $title = '', $args = []) { throw new TestResponse($message, $args['response'] ?? 500); }
function wp_send_json_success($data) { throw new TestResponse(json_encode($data), 200); }
function wp_send_json_error($data, $code) { throw new TestResponse('', $code); }
function admin_url($path) { return 'https://store.test/wp-admin/' . $path; }
function add_query_arg(...$args) { return end($args); }
function wp_safe_redirect($url) { throw new TestResponse($url, 302); }
function wp_get_current_user() { return $GLOBALS['customer']; }
function get_current_user_id() { return wp_get_current_user()->ID; }
function get_user_meta($id, $key, $single) { return $key === '_pcoe_maker_partner' && $GLOBALS['partner'] ? 'yes' : ''; }
function pc_wholesale_customer_roles() { return ['opt', 'opt_osn', 'partner', 'schule', 'custom_tier']; }
function get_page_by_path($path, $output, $type) { return $path === 'dlia-maistriv' ? get_post(11) : null; }
function get_post($id) { return $GLOBALS['pages'][$id] ?? null; }
function get_permalink($p) { return $p->url; }
function home_url($path) { return 'https://store.test/'; }
function wp_parse_url($url) { return parse_url($url); }
function get_ancestors($id, $taxonomy, $type) { return [6 => [5, 1], 5 => [1]][$id] ?? []; }
function get_term($id, $taxonomy) { return $GLOBALS['terms'][$id] ?? null; }
function get_terms($args) {
    $GLOBALS['queries'][] = $args;
    check(!$args['hierarchical'] && !$args['hide_empty'], 'No whole-tree query');
    if (isset($args['slug'])) {
        check($args['slug'] === ['f-bi-p-sklu-met-keram-b-vipalu', 'farbi-d-porcelani-ta-in-vipal',
            'tekstil-ni-farbi-ta-aksesuari', 'cernit-2'], 'Four landing branches');
        return [1, 2, 3, 4];
    }
    if (isset($args['search'])) {
        check($args['number'] === 25 && $args['taxonomy'] === 'product_cat', 'Bounded category picker');
        return [$GLOBALS['terms'][6]];
    }
    return array_intersect($args['include'], $args['taxonomy'] === 'product_brand' ? [80] : $GLOBALS['categories']);
}
function get_the_terms($id, $taxonomy) {
    ++$GLOBALS['brandQueries'];
    return $id === 41 && $taxonomy === 'product_brand' ? [(object) ['term_id' => 80]] : false;
}
function wp_list_pluck($rows, $name) { return array_column($rows, $name); }

require dirname(__DIR__) . '/inc/cooperation.php';
require dirname(__DIR__) . '/inc/cooperation-admin.php';

use PSU_Cooperation as Rules;
use PSU_Cooperation_Admin as Admin;

check(Rules::guest_enabled(), 'Guest form on by default');
check(!$queries, 'Guest form does not load category data');
foreach ([1, 2, 3, 4, 5, 6] as $cat) {
    $offer = Rules::for_terms([$cat], 'category');
    check($offer && $offer['key'] === 'makers' && $offer['url'] === $pages[11]->url, 'Parent and all descendants');
}
check(Rules::for_terms([99, 6], 'product', 41)['label'] === 'Terms for makers', 'Any matching direct category');
check(!Rules::for_terms([99], 'product') && !Rules::for_terms([1], 'archive') && !Rules::for_terms([], 'category'), 'Out of scope');
check(!$brandQueries && !$settings, 'No brand query or writes on default path');
$customer->ID = 10;
$customer->roles = ['customer'];
check(Rules::for_terms([1], 'product') !== null, 'Retail default');
$partner = true;
check(!Rules::for_terms([1], 'product'), 'Existing maker');
$partner = false;
foreach (['opt', 'opt_osn', 'partner', 'schule', 'custom_tier'] as $role) {
    $customer->roles = ['customer', $role];
    check(Rules::customer_audience($customer) === 'wholesale' && !Rules::for_terms([1], 'product'), 'Wholesale takes precedence');
}
foreach ([['administrator'], ['customer', 'shop_manager'], ['subscriber'], []] as $roles) {
    $customer->roles = $roles;
    check(Rules::customer_audience($customer) === '' && !Rules::for_terms([1], 'category'), 'No staff or unknown roles');
}
$customer->roles = ['customer'];
foreach (['post_type' => 'product', 'post_status' => 'draft', 'post_password' => 'protected', 'url' => 'https://outside.test/'] as $field => $value) {
    $old = $pages[11]->$field;
    $pages[11]->$field = $value;
    check(!Rules::for_terms([1], 'category') && !Rules::guest_enabled(), 'Only public on-site pages');
    $pages[11]->$field = $old;
}
$settings['makers'] = Rules::settings('makers');
$post = ['offer' => 'schools', 'enabled' => '1', 'category' => '1', 'product' => '1', 'retail' => '1',
    'guest' => '1', 'wholesale' => '1', 'page_id' => '12', 'categories' => ['5', '5'], 'label' => '<b>Schools</b>',
    'intro' => 'Custom intro', 'complete' => '1'];
foreach (['page_id' => '99', 'categories' => ['80'], 'brands' => ['5'], 'categories_bad' => [[1]], 'label' => str_repeat('ü', 61),
          'intro' => [], 'complete' => '0', 'category' => 'wrong'] as $name => $value) {
    check(is_wp_error(Admin::validate('schools', array_replace($post, [$name === 'categories_bad' ? 'categories' : $name => $value]))), 'Reject malformed ' . $name);
}
check(is_wp_error(Admin::validate('unknown', $post)), 'Fixed analytics keys');
foreach ([['product', 'category'], ['retail', 'guest', 'wholesale'], ['categories']] as $fields) {
    check(is_wp_error(Admin::validate('schools', array_diff_key($post, array_flip($fields)))), 'Active rules need scope');
}
$_POST = $post;
$_GET = ['field' => 'categories', 'q' => 'red'];
foreach (['save', 'search'] as $action) {
    try { Admin::$action(); throw new RuntimeException('Unexpected success'); }
    catch (TestResponse $r) { check($r->getCode() === 403, 'Manager capability required'); }
}
$staff = true;
try { Admin::search(); }
catch (TestResponse $r) { check(json_decode($r->getMessage(), true)[0]['name'] === 'Glass › Paint › Red (#6)', 'Term path disambiguation'); }
try { Admin::save(); }
catch (TestResponse $r) { check($r->getCode() === 302, 'Redirect after save'); }
check($settings['schools']['categories'] === [5] && $settings['schools']['label'] === 'Schools', 'Deduplicate and sanitize inputs');
check(Rules::for_terms([6], 'category')['key'] === 'makers', 'First slot wins without discarding other settings');
$settings['makers']['enabled'] = false;
check(Rules::guest_enabled(), 'Guest messages independent of catalog link');
$settings['makers']['guest_form'] = false;
check(!Rules::guest_enabled(), 'Independent opt out');
$customer->roles = ['opt'];
check(Rules::for_terms([6], 'category')['intro'] === 'Custom intro', 'Wholesale opt-in');
$settings['schools'] = Admin::validate('schools', $post + ['brands' => ['80']]);
check(!Rules::for_terms([6], 'category') && !$brandQueries, 'Brand-specific rule skips categories');
check(!Rules::for_terms([6], 'product', 42) && !Rules::for_terms([99], 'product', 41), 'Both category and brand required');
check(Rules::for_terms([6], 'product', 41)['key'] === 'schools' && $brandQueries === 2, 'Read brand only on relevant products');
echo "Passed $checks cooperation rules and admin checks\n";
