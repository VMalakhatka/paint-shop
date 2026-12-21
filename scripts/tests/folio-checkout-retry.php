<?php
/** Offline classic checkout retry cases. No WordPress, network, order writes or real customer data. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
define('MINUTE_IN_SECONDS', 60);
function check($ok, $case) { if (!$ok) throw new RuntimeException($case); }
function add_action($name,$callback,$priority=10,$args=1) { $GLOBALS['hooks'][$name] = [$callback,$priority,$args]; }
function add_filter(...$args) { add_action(...$args); }
function do_action(...$args) { $GLOBALS['events'][] = $args; }
function remove_action($name,$callback,$priority) {
    check($name === 'shutdown' && $callback === [WC()->session,'save_data'] && $priority === 20, 'Only stop the losing session write');
    $GLOBALS['stopped'] = true;
}
function WC() { return $GLOBALS['wc']; }
function get_current_blog_id() { return 1; }
function get_current_user_id() { return $GLOBALS['uid']; }
function wp_get_session_token() { return $GLOBALS['browser']; }
function wp_hash($data,$scheme) { return hash_hmac('sha256',$data,wp_salt($scheme)); }
function wp_salt($scheme) { return 'test-' . $scheme; }
function wp_json_encode($value) { return json_encode($value); }
function wp_generate_uuid4() { return bin2hex(random_bytes(16)); }
function wp_verify_nonce($nonce,$action) { return $nonce === 'valid' && $action === 'woocommerce-process_checkout'; }
function wp_unslash($value) { return $value; }
function wc_clean($value) { return trim($value); }
function wp_doing_ajax() { return $GLOBALS['ajax']; }
function wp_safe_redirect($url,$status) {
    check($status === 303 && !wp_doing_ajax(), 'Classic form redirects using GET');
    throw new CheckoutResponse(['result'=>'success','redirect'=>$url]);
}
function wp_validate_redirect($url,$fallback) { return $url; }
function wp_parse_url($url,$component) { return parse_url($url,$component); }
function home_url() { return 'https://shop.invalid'; }
function esc_attr($value) { return htmlspecialchars($value); }
function esc_html($value) { return htmlspecialchars($value); }
function __($value,$domain) { check($domain === 'pc-folio-order-link','Translation domain'); return $value; }
function nocache_headers() {}
function get_transient($name) { return $GLOBALS['cache'][$name] ?? false; }
function set_transient($name,$value,$ttl) {
    check($ttl === 900 && !str_contains(json_encode($value),'secret'), 'Limited retention and no keys');
    $GLOBALS['cache'][$name] = $value;
}
function wc_get_order($id) { return $GLOBALS['orders'][$id] ?? false; }
class CheckoutResponse extends Exception {
    public function __construct(public array $result) { parent::__construct(); }
}
function wp_send_json($response) { throw new CheckoutResponse($response); }
class WC_Order {
    private array $meta = [];
    public string $method = 'cod', $status = 'processing', $url = 'https://shop.invalid/order-received/?key=secret';
    public function __construct(public int $id, public int $owner) {}
    public function get_payment_method() { return $this->method; }
    public function get_customer_id() { return $this->owner; }
    public function get_checkout_order_received_url() { return $this->url; }
    public function get_id() { return $this->id; }
    public function has_status($statuses) { return in_array($this->status,$statuses,true); }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function update_meta_data($key,$value) { $this->meta[$key] = $value; }
}
class FakeSession {
    public array $data = [];
    public function __construct(public string $id) {}
    public function get_customer_id() { return $this->id; }
    public function get($key,$default) { return $this->data[$key] ?? $default; }
    public function set($key,$value) { $this->data[$key] = $value; }
}
class FakeCart {
    public array $lines = ['row1'=>['quantity'=>2], 'row2'=>['quantity'=>1]];
    public function get_cart() { return $this->lines; }
}
class FakeDB {
    public $prefix='test_', $held=false, $queries=0;
    public function prepare($sql,$lock) { return sprintf($sql,$lock); }
    public function get_var($sql) {
        $this->queries++;
        if (str_contains($sql,'RELEASE_LOCK(')) {
            check($this->held, 'Never release without acquiring');
            $this->held=false; return '1';
        }
        check(str_contains($sql,'GET_LOCK(') && str_contains($sql,',0)'), 'Nonblocking session lock');
        if ($this->held) return '0';
        $this->held=true; return '1';
    }
}
function token() {
    ob_start(); PC_Folio_COD_Retry::field(); $html=ob_get_clean();
    check((bool)preg_match('/name="pc_cod_intent" value="([a-f0-9]{64})"/',$html,$matches),'Hidden checkout intent');
    return $matches[1];
}
function attempt($result, $hook='wc_ajax_checkout') {
    global $hooks, $stopped;
    $stopped=false;
    try {
        $hooks[$hook][0]();
        check($result==='next', 'Duplicate would have reached checkout');
        return [];
    } catch (CheckoutResponse $response) {
        $body=$response->result;
        check($stopped && $body['result']===$result, 'Expected '.$result.', got '.json_encode($body));
        if ($result==='failure') check(!isset($body['redirect']) && !str_contains(json_encode($body),'secret'), 'No leaked keys');
        PC_Folio_COD_Retry::unlock();
        return $body;
    }
}
require dirname(__DIR__,2).'/wp-content/mu-plugins/pc-folio-order-link/checkout-retry.php';
check($hooks['wp_loaded'][1] < 20 && $hooks['wc_ajax_checkout'][1] < 10, 'Guard runs before Woo empty-cart branches');
$wpdb=new FakeDB();
$_SERVER['REQUEST_METHOD']='POST';
$events=$orders=$cache=[];
$ajax=true;
foreach ([0, 27] as $uid) {
    $browser=$uid ? 'login-session' : '';
    $wc=(object)['cart'=>new FakeCart(),'session'=>new FakeSession($uid ? (string)$uid : 't_guest_a')];
    $first=token();
    $wc->cart->lines=array_reverse($wc->cart->lines,true);
    check($first===token(), 'Two checkout tabs share the same intent');
    $base=['woocommerce-process-checkout-nonce'=>'valid','payment_method'=>'cod','pc_cod_intent'=>$first];
    $before=$wpdb->queries;
    foreach (['bacs','wayforpay',''] as $method) {
        $_POST=['payment_method'=>$method]+$base; attempt('next');
    }
    $_POST=['woocommerce_checkout_update_totals'=>1]+$base; attempt('next');
    $_POST=['woocommerce-process-checkout-nonce'=>'bad']+$base; attempt('failure');
    check($wpdb->queries===$before, 'Other methods, update totals and bad nonce do not lock');
    $_POST=$base;
    $wc->cart->lines['row1']['quantity']=3; attempt('failure');
    $wc->cart->lines['row1']['quantity']=2;
    $wpdb->held=true; attempt('failure');
    check($wpdb->held && end($events)===['pc_folio_cod_outcome','busy'], 'Other tab lock is preserved');
    $wpdb->held=false;
    attempt('next'); PC_Folio_COD_Retry::unlock(); // WC validation failed, no order was created.
    attempt('next');
    $order=$orders[100+$uid]=new WC_Order(100+$uid,$uid);
    PC_Folio_COD_Retry::stamp($order); PC_Folio_COD_Retry::created($order);
    if (!$uid) $order->owner=49; // Guest linked to a new account during checkout, still using original WC cookie.
    $stale=clone $wc->session;
    $lines=$wc->cart->lines;
    $wc->cart->lines=[];
    $original=['result'=>'success','redirect'=>$order->url,'lca_purchase'=>['order'=>123],'order_id'=>$order->id];
    check(PC_Folio_COD_Retry::success($original,$order->id)===$original, 'Original success left intact');
    PC_Folio_COD_Retry::unlock();
    $response=attempt('success');
    check($response===['result'=>'success','redirect'=>$order->url] && end($events)===['pc_folio_cod_outcome','replay'], 'Only the redirect is repeated');
    $_POST['woocommerce_checkout_place_order']=1;
    $ajax=false; attempt('success','wp_loaded'); $ajax=true;
    $real=$wc->session;
    $wc->session=$stale; $wc->cart->lines=$lines; attempt('success');
    $wc->session=$real; $wc->cart->lines=[];
    $wc->session=new FakeSession('t_guest_b'); attempt('failure');
    $wc->session=$real;
    $browser.='other'; attempt('failure'); $browser=$uid?'login-session':'';
    $owner=$order->owner; $order->owner=51; attempt('failure'); $order->owner=$owner;
    $order->status='cancelled'; attempt('failure'); $order->status='pc-draft'; attempt('success');
    $order->url='https://outside.invalid/'; attempt('failure');
    $order->url='http://shop.invalid/'; attempt('failure');
    $wc->cart->lines=$lines;
    $second=token();
    check($first!==$second && token()===$second, 'Rebuilding the cart in either tab gets the same fresh token');
    attempt('failure'); // Old tab must not send a new cart to the previous thank-you page.
    $_POST['pc_cod_intent']=$second; attempt('next');
    $pending=$orders[200+$uid]=new WC_Order(200+$uid,$uid);
    PC_Folio_COD_Retry::stamp($pending); PC_Folio_COD_Retry::created($pending);
    $pending->update_meta_data('_folio_auto_status','error');
    PC_Folio_COD_Retry::success(['result'=>'failure','redirect'=>$pending->url],$pending->id);
    PC_Folio_COD_Retry::success($original,$pending->id); // Unrelated success must not consume this hand-off.
    PC_Folio_COD_Retry::unlock();
    $_POST['pc_cod_intent']=token();
    check($_POST['pc_cod_intent']===$second, 'Refresh with full cart after Folio error keeps the same intent');
    attempt('failure');
    check(end($events)===['pc_folio_cod_outcome','busy'], 'A created order without a successful redirect cannot be sent again');
}
echo "Classic COD checkout lock, retries, guest attachment and fresh purchases passed\n";
