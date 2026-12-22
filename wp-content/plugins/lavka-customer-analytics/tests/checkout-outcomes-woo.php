<?php
/** Optional: WP_ROOT=/path/to/local/wp php tests/checkout-outcomes-woo.php.
 * Execute real WC_Checkout control flow with in-memory dependencies. No wp-load, storage or network.
 */
namespace Automattic\WooCommerce\StoreApi\Utilities {
    // Woo 11.3 locks the order before handing off to the gateway.
    class OrderController {
        static function lock_order($id, $timeout) { return $id === 12 && $timeout === 0; }
    }
}
namespace {
if (PHP_SAPI !== 'cli') exit;
if (!getenv('WP_ROOT')) { echo "SKIP: optional native checkout requires local WP_ROOT\n"; exit; }
require __DIR__.'/checkout-outcomes.php';
$woo=getenv('WP_ROOT').'/wp-content/plugins/woocommerce';
require $woo.'/src/Internal/CostOfGoodsSold/CogsAwareTrait.php';
require $woo.'/includes/class-wc-checkout.php';
require $woo.'/includes/wc-notice-functions.php';

function __($s, $domain=null) { return $s; }
function esc_url($s) { return $s; }
function wc_get_page_permalink($a) { return '/cart/'; }
function wc_get_var(&$var, $default=null) { return $var ?? $default; }
function wp_verify_nonce($v, $a) { return $v==='test' && $a==='woocommerce-process_checkout'; }
function wc_maybe_define_constant(...$args) {}
function wc_set_time_limit(...$args) {}
function wc_log_order_step(...$args) {}
function did_action($a) { return true; }
function is_user_logged_in() { return false; }
function wc_get_template(...$args) {}
function is_wp_error($v) { return $v instanceof WP_Error; }
function wp_doing_ajax() { return $GLOBALS['ajax']; }
function wc_empty_cart() {}
function wp_kses_allowed_html($k) { return []; }
function wp_kses($v,$a) { return $v; }
class WC_Order {
    function needs_payment() { return $GLOBALS['scenario']!=='free'; }
    function get_total() { return $this->needs_payment() ? 100 : 0; }
    function payment_complete() {}
    function get_checkout_order_received_url() { return '/test/received'; }
}
function wc_get_order($v) { return new WC_Order; }
function WC() { return $GLOBALS['wc']; }
// Woo catches Exception. End its synthetic request without allowing a PHP exit.
class ResponseReached extends Error {
    function __construct(public $payload) {}
}
function wp_send_json($v) { throw new ResponseReached($v); }
function wp_redirect($v) { throw new ResponseReached($v); }
function wp_safe_redirect($v) { throw new ResponseReached($v); }
class TestCart {
    function is_empty() { return $GLOBALS['scenario']==='expired'; }
}
class TestSession {
    public $data=[];
    function get($k,$d=[]) { return $this->data[$k] ?? $d; }
    function set($k,$v) { $this->data[$k]=$v; }
    function save_data() {}
}
class TestGateways {
    function get_available_payment_gateways() { return $GLOBALS['scenario']==='missing' ? [] : ['test'=>$this]; }
    function process_payment($id) {
        if ($GLOBALS['scenario']==='exception') throw new RuntimeException('private');
        return ['result'=>'success','redirect'=>'/test/pay'];
    }
}
class TestCheckout extends WC_Checkout {
    public function is_registration_enabled() { return true; }
    public function get_posted_data() {
        return ['payment_method'=>'test','woocommerce_checkout_update_totals'=>isset($_POST['woocommerce_checkout_update_totals'])];
    }
    protected function update_session($data) {}
    protected function validate_checkout(&$data, &$errors) {
        if ($GLOBALS['scenario']==='validation') $errors->errors=['private'=>['private']];
        do_action('woocommerce_after_checkout_validation', $data, $errors);
    }
    protected function process_customer($data) {}
    public function create_order($data) { return 12; }
}
$checkpoints=$n;
foreach ([true,false] as $ajax) {
    foreach (['expired'=>$failure,'validation'=>$validation,'missing'=>$unknown,'exception'=>$failure,
              'free'=>$success,'gateway'=>$success,'recalc'=>[],'skip'=>[]] as $scenario=>$expected) {
        $_REQUEST=['woocommerce-process-checkout-nonce'=>$scenario==='skip' ? 'bad' : 'test'];
        $_POST=$scenario==='recalc' ? ['woocommerce_checkout_update_totals'=>'1'] : ($ajax ? [] : ['woocommerce_checkout_place_order'=>'1']);
        $wc=(object)['session'=>new TestSession,'cart'=>new TestCart,'payment_gateways'=>new TestGateways];
        $payload=null;
        try { (new TestCheckout)->process_checkout(); }
        catch (ResponseReached $r) { $payload=$r->payload; }
        if ($ajax) check(($payload['result'] ?? '') === ($expected===$success ? 'success' : 'failure'), 'Native JSON result unchanged');
        else check($payload===($expected===$success ? ($scenario==='free' ? '/test/received' : '/test/pay') : null), 'Native redirect unchanged');
        result($expected);
    }
}
echo 'PASS: '.($n-$checkpoints)." native checks, eight scenarios in WooCommerce AJAX and standard checkout\n";
}
