<?php
/** CLI-only. Real cart, allocation and metadata callbacks with in-memory Woo adapters. */
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) exit(1);
define('ABSPATH', __DIR__);
define('WP_PLUGIN_DIR', dirname(__DIR__,2).'/wp-content/plugins');
function add_action() {}
function remove_action() {}
function add_shortcode() {}
function add_filter($name,$callback) { $GLOBALS['filters'][$name]=$callback; }
function remove_filter($name,$callback) { unset($GLOBALS['filters'][$name]); }
function has_filter($name) { return isset($GLOBALS['filters'][$name]); }
function apply_filters($name,$value,...$args) {
    return has_filter($name) ? $GLOBALS['filters'][$name]($value,...$args) : $value;
}
function pc_wholesale_customer_can_access() { return $GLOBALS['role']==='opt'; }
function is_cart() { return apply_filters('woocommerce_is_cart', false); }
function is_checkout() { return false; }
function __($s) { return $s; }
function esc_html($s) { return htmlspecialchars((string)$s); }
function esc_attr($s) { return esc_html($s); }
function get_term($id) { return (object)['name'=>[11=>'Kyiv',22=>'Odesa',33=>'OPT'][$id]]; }
function get_term_meta($id) { return [11=>2,22=>3,33=>1][$id]; }
function is_wp_error($item) { return false; }
function wp_get_object_terms() { return [11,22,33]; }
function get_post_meta($id,$key) {
    $stock = [11=>3,22=>5,33=>$id%4===0 ? 0 : 2];
    return $key==='_stock' ? array_sum($stock) : $stock[(int)substr($key,10)];
}
function wc_stock_amount($q) { return (int)$q; }
function wc_get_formatted_cart_item_data($item) {
    $rows=apply_filters('woocommerce_get_item_data',[],$item);
    return $rows ? '<dl class="variation"><dt>Allocation</dt><dd>'.$rows[0]['display'].'</dd></dl>' : '';
}
function check_ajax_referer() {}
function wp_unslash($s) { return $s; }
function sanitize_text_field($s) { return trim($s); }
function wc_add_notice($text) { $GLOBALS['notice']=$text; }
function wc_print_notices() { echo $GLOBALS['notice']??''; unset($GLOBALS['notice']); }
function wp_send_json_success($data) { throw new CartReply($data); }
function wp_send_json_error($data,$status) { throw new RuntimeException("Update error $status"); }
function WC() { return $GLOBALS['wc']; }
function woocommerce_cart_totals() {
    $sum=WC()->cart->get_cart_contents_count()*10;
    echo '<div class="cart_totals"><output>'.$sum.'</output><div class="wc-proceed-to-checkout"><a href="#checkout" class="checkout-button">Checkout</a></div></div>';
}
final class CartReply extends RuntimeException { public function __construct(public array $data) { parent::__construct(); } }
class WC_Product {
    public function __construct(private int $id) {}
    function get_id() { return $this->id; }
    function get_name() { return 'Paint '.$this->id; }
    function is_purchasable() { return true; }
    function is_type($name) { return $name==='simple'; }
    function get_max_purchase_quantity() { return -1; }
    function get_min_purchase_quantity() { return 1; }
}
class WholesaleSession {
    public array $pref=['mode'=>'auto','term_id'=>0];
    function get($key,$default) { return $key==='pc_alloc_pref' ? $this->pref : $default; }
}
class WholesaleCart {
    public array $cart_contents=[];
    function get_cart() { return $this->cart_contents; }
    function get_cart_item($key) { return $this->cart_contents[$key]??[]; }
    function get_cart_contents_count() { return array_sum(array_column($this->cart_contents,'quantity')); }
    function is_empty() { return !$this->cart_contents; }
    function get_cart_hash() { return 'fixture'; }
    function get_product_subtotal($p,$q) { return (string)($q*10); }
    function set_session() {}
    function set_quantity($key,$q) {
        $this->cart_contents[$key]['quantity']=$q;
        pc_recalc_alloc_plan_for_cart_item($key);
    }
    function calculate_totals() { pc_cartguard_enforce_limits(); }
    function remove_cart_item($key) { unset($this->cart_contents[$key]); }
}
require dirname(__DIR__,2).'/wp-content/mu-plugins/stock-locations-ui.php';
require dirname(__DIR__,2).'/wp-content/mu-plugins/pc-cart-guard.php';
function verify_cart($ok,$label) { if (!$ok) throw new LogicException($label); }
$role='opt';
$cart=new WholesaleCart();
$wc=(object)['cart'=>$cart,'session'=>new WholesaleSession()];
for ($id=1;$id<=120;$id++) {
    $cart->cart_contents['p'.$id]=['product_id'=>$id,'data'=>new WC_Product($id),'quantity'=>6];
}
verify_cart(pc_alloc_allows_multiple_locations(),'Wholesale mode');
foreach (['manual','auto'] as $mode) {
    $wc->session->pref=['mode'=>$mode,'term_id'=>22];
    pc_recalc_alloc_plans_for_cart();
    $cart->calculate_totals();
    foreach ($cart->get_cart() as $key=>$item) {
        $stocked=$item['product_id']%4!==0;
        $expected=$mode==='manual' ? [22=>5,33=>1] : [33=>2,11=>3,22=>1];
        if (!$stocked) $expected=$mode==='manual' ? [22=>5,11=>1] : [11=>3,22=>3];
        verify_cart($item['pc_alloc_plan']===$expected,"$mode allocation $key");
        verify_cart(pc_cartguard_get_allowed_qty_for_cart($item['data'],6,$item,$key)===($stocked?10:8),"cap $key");
    }
    verify_cart(count($cart->get_cart())===120 && $cart->get_cart_contents_count()===720,'Initial count');
}
$rows='';
foreach ($cart->get_cart() as $key=>$item) {
    $rows.='<tr class="cart_item"><td class="product-name">'.$item['data']->get_name().pc_cartguard_item_data_html($item).'</td>'
        .'<td class="product-quantity">'.apply_filters('woocommerce_cart_item_quantity','',$key,$item).'</td>'
        .'<td class="product-subtotal">60</td></tr>';
}
ob_start(); woocommerce_cart_totals(); $totals=ob_get_clean();
$updates=[];
foreach (['p1'=>9,'p60'=>8,'p119'=>1,'p120'=>7] as $key=>$qty) {
    $_POST=['cart_item_key'=>$key,'quantity'=>$qty];
    try { pc_cartguard_update_item(); throw new LogicException('Missing reply'); }
    catch (CartReply $r) {
        $d=$r->data;
        verify_cart($d['quantity']===$qty && !$d['cart_empty'] && !$d['notices_html'],"update $key");
        verify_cart(array_sum($cart->cart_contents[$key]['pc_alloc_plan'])===$qty,"saved allocation $key");
        $updates[]=$d;
    }
}
verify_cart($cart->get_cart_contents_count()===721 && count($cart->get_cart())===120,'No lost rows or quantities');
verify_cart(!is_cart(),'AJAX context restored');
// A cap mismatch must be diagnosed before changing the enforcement policy.
// No totals calculation or removal under single-warehouse mode in this probe.
if (in_array('--check-single',$argv,true)) {
    $wc->session->pref=['mode'=>'single','term_id'=>33];
    $mismatch=0;
    foreach ($cart->get_cart() as $key=>$line) {
        $limit=pc_cartguard_get_allowed_qty_for_cart($line['data'],$line['quantity'],$line,$key);
        $available=array_sum(pc_cart_item_alloc_plan($line,999999));
        if ($limit!==$available) ++$mismatch;
    }
    echo "Single warehouse: $mismatch caps disagree with the allocation plan out of 120.\n";
    exit($mismatch ? 1 : 0);
}
if (in_array('--json',$argv,true)) echo json_encode(compact('rows','totals','updates'),JSON_THROW_ON_ERROR);
else echo "Wholesale cart: 120 rows, 3 locations, auto/manual, 4 edits, 721 units OK\n";
