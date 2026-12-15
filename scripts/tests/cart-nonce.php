<?php
/** Offline checks for the renewal action. No WordPress boot or stored cart. */
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) exit(1);
define('ABSPATH', __DIR__);
function add_action($name, $handler) { $GLOBALS['hooks'][$name] = $handler; }
function add_filter() {}
function has_filter() { return false; }
function remove_action() {}
function pc_calc_plan_for() {}
function get_http_origin() { return $_SERVER['HTTP_ORIGIN'] ?? ''; }
function admin_url($path) { return 'https://cart.test/wp-admin/' . $path; }
function wp_unslash($value) { return stripslashes($value); }
function WC() { return $GLOBALS['woo']; }
function nocache_headers() { $GLOBALS['private'] = true; }
function wp_create_nonce($action) {
    if ($action !== 'pc_cart_update_item') throw new LogicException('Wrong scope');
    return 'renewed';
}
function wp_send_json_error($data, $status) { throw new RuntimeException('refused', $status); }
function wp_send_json_success($data) {
    if (!$GLOBALS['private'] || $data !== ['nonce'=>'renewed']) throw new LogicException('Unexpected response');
    throw new RuntimeException('ok', 200);
}
require dirname(__DIR__, 2) . '/wp-content/mu-plugins/pc-cart-guard.php';

$woo = (object) ['cart' => new class {
    public function get_cart_item($key) { return $key === 'item' ? ['quantity'=>3] : []; }
}];
function verify_refresh(int $expected, array $server = [], array $post = []): void {
    foreach (['wp_ajax_', 'wp_ajax_nopriv_'] as $prefix) {
        $GLOBALS['private'] = false;
        $_SERVER = $server + ['REQUEST_METHOD'=>'POST', 'HTTP_ORIGIN'=>'https://cart.test', 'HTTP_X_REQUESTED_WITH'=>'XMLHttpRequest'];
        $_POST = $post + ['cart_item_key'=>'item', 'confirmed_quantity'=>'3'];
        try {
            $GLOBALS['hooks'][$prefix . 'pc_cart_refresh_nonce']();
            throw new LogicException('Missing response');
        } catch (RuntimeException $e) {
            if ($e->getCode() !== $expected) throw $e;
        }
    }
}
verify_refresh(200);
verify_refresh(403, ['REQUEST_METHOD'=>'GET']);
verify_refresh(403, ['HTTP_ORIGIN'=>'']);
verify_refresh(403, ['HTTP_ORIGIN'=>'https://cart.test.example']);
verify_refresh(403, ['HTTP_X_REQUESTED_WITH'=>'']);
verify_refresh(409, [], ['cart_item_key'=>'missing']);
verify_refresh(409, [], ['confirmed_quantity'=>'2']);
verify_refresh(409, [], ['confirmed_quantity'=>['3']]);
$woo->cart = null;
verify_refresh(409);
echo "Cart nonce renewal: OK\n";
