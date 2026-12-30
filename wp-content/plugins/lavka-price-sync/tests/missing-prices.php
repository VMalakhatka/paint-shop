<?php
// Offline regression for the shared manual and scheduled sync path.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
define('LPS_OPT_MAPPING', 'mapping');
define('LPS_CAP', 'test');
require __DIR__ . '/price-lookup-double.php';
function add_action($name, $cb) { $GLOBALS['hooks'][$name] = $cb; }
function current_user_can($permission) { return true; }
function check_ajax_referer($action) {}
function wp_unslash($value) { return $value; }
class TestReply extends Exception {
    function __construct(public bool $success, public array $data) { parent::__construct(); }
}
function wp_send_json_error($data) { throw new TestReply(false, $data); }
function wp_send_json_success($data) { throw new TestReply(true, $data); }
function get_option($key, $default) { return ['partner' => 'partner']; }
function sanitize_key($key) { return $key; }
function lps_get_options() { return ['path_prices' => '/prices']; }
function lps_java_post($path, $payload) { return $GLOBALS['reply']; }
function is_wp_error($reply) { return false; }
function wp_remote_retrieve_response_code($reply) { return 200; }
function wp_remote_retrieve_header($reply, $name) { return 'application/json'; }
function wp_remote_retrieve_body($reply) { return is_string($reply) ? $reply : json_encode(['items' => [$reply]]); }
function lps_find_product_id_by_sku($sku) { return $sku === 'CL-96018C' ? 42 : 0; }
function lps_role_meta_key($role) { return '_wpc_price_role_' . $role; }
function get_transient($key) { return false; }
function set_transient(...$args) {}
function delete_transient($key) {}
function get_post_meta($id, $key, $single) { return $GLOBALS['meta'][$key] ?? ''; }
function update_post_meta($id, $key, $value) {
    if (get_post_meta($id, $key, true) === $value) return false;
    $GLOBALS['meta'][$key] = $value;
    if ($key === '_price') $GLOBALS['wpdb']->prices[$id] = $value;
    return true;
}

require_once dirname(__DIR__) . '/inc/price-job.php';
require dirname(__DIR__) . '/inc/sync.php';
function check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}

$before = ['_price' => 2862.0, '_regular_price' => 2862.0, '_wpc_price_role_partner' => 1949.31];
foreach ([['price' => null, 'prices' => ['partner' => null]], [],
          ['price' => '', 'prices' => ['partner' => '']],
          ['price' => false, 'prices' => ['partner' => 'invalid']]] as $fields) {
    $meta = $before;
    $reply = ['sku' => 'CL-96018C'] + $fields;
    $items = lps_java_fetch_prices_multi(['CL-96018C'])['items'];
    $report = lps_apply_prices_multi($items);
    check($report['updated_retail'] === 0 && $report['updated_roles'] === 0, 'Missing price counted');
    check($meta === $before, 'Missing price overwrote Woo');
}
$wpdb->lookup[42] = 824.0;
lps_apply_prices_multi([['sku' => 'CL-96018C', 'retail' => null, 'roles' => ['partner' => 70]]]);
check($meta['_wpc_price_role_partner'] === 70.0 && $meta['_price'] === 2862.0, 'Role-only update');
$meta = $before;
$reply = ['sku' => 'CL-96018C', 'price' => 0, 'prices' => ['partner' => '0', 'opt' => 2025.16, 'school' => null]];
$items = lps_java_fetch_prices_multi(['CL-96018C'])['items'];
$dry = lps_apply_prices_multi($items, true);
check($meta === $before, 'Dry run changed prices');
check(!$wpdb->writes && !$wpdb->reads && $wpdb->lookup[42] === 824.0, 'Null, role-only or dry touched index');
$report = lps_apply_prices_multi($items);
check($dry === $report && $report['updated_retail'] === 1 && $report['updated_roles'] === 2, 'Wrong totals');
check($meta === ['_price' => 0.0, '_regular_price' => 0.0, '_wpc_price_role_partner' => 0.0,
                 '_wpc_price_role_opt' => 2025.16], 'Explicit price not applied');
check($wpdb->lookup[42] === 0.0 && $wpdb->reads === 1, 'Real zero price not indexed');
$wpdb->lookup[42] = 824.0;
lps_apply_prices_multi($items);
check($wpdb->lookup[42] === 0.0 && $wpdb->reads === 2, 'Unchanged price failed to repair stale index');
echo "OK: missing prices preserved, numeric prices including zero applied.\n";

$_POST = ['skus'=>['CL-96018C','0']];
foreach (['wp_ajax_lps_run_prices', 'wp_ajax_lps_run_prices_listed'] as $action) {
    foreach (['{', 'null', '{}', '{"items":[]}', '{"items":[{"sku":"CL-96018C","price":3}]}',
              '{"items":[{"sku":"CL-96018C","price":3},{"sku":"other"}]}'] as $reply) {
        $meta = $before;
        try {
            $hooks[$action]();
            throw new RuntimeException('Missing AJAX response');
        } catch (TestReply $result) {
            check(!$result->success && $result->data['error'] === 'INCOMPLETE_PAGE', 'Malformed response reported success');
            check($meta === $before, 'Partial page changed prices');
        }
    }
}
echo "OK: both manual AJAX paths reject invalid and incomplete pages before writes.\n";

$_POST = ['skus' => ['CL-96018C']];
$reply = ['sku' => 'CL-96018C', 'price' => 55, 'prices' => []];
$wpdb->missing = 42;
foreach (['wp_ajax_lps_run_prices', 'wp_ajax_lps_run_prices_listed'] as $action) {
    try {
        $hooks[$action]();
        throw new RuntimeException('Missing index should fail AJAX');
    } catch (TestReply $result) {
        check(!$result->success && $result->data['error'] === 'PRICE_LOOKUP_NOT_CONFIRMED',
            'Missing price index reported success');
    }
}
echo "OK: manual paths reject an unconfirmed price lookup.\n";
