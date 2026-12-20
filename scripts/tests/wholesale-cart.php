<?php
/** CLI-only. Real cart, allocation and metadata callbacks with in-memory Woo adapters. */
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) exit(1);
define('ABSPATH', __DIR__);
define('WP_PLUGIN_DIR', dirname(__DIR__,2).'/wp-content/plugins');
function add_action() {}
function remove_action($hook,$name) {
    if ($hook==='woocommerce_proceed_to_checkout') $GLOBALS['hidden'][$name]=true;
}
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
function __($s,$domain='') { return $GLOBALS['translations'][$domain][$s]??$s; }
function current_filter() { return 'woocommerce_before_calculate_totals'; }
function wc_get_product($id) { return new WC_Product($id); }
function wc_has_notice($text,$type) { return ($GLOBALS['notice']??'')===$text && ($GLOBALS['type']??'')===$type; }
function esc_html($s) { return htmlspecialchars((string)$s); }
function esc_attr($s) { return esc_html($s); }
function esc_url($s) { return esc_attr($s); }
function pc_wholesale_help_url($anchor) { return '/help/#'.$anchor; }
function get_terms() { return [(object)['term_id'=>11],(object)['term_id'=>22],(object)['term_id'=>33]]; }
function get_term($id) { return (object)['name'=>[11=>'Kyiv',22=>'Odesa',33=>'OPT'][$id]]; }
function get_term_meta($id) { return [11=>2,22=>3,33=>1][$id]; }
function is_wp_error($item) { return false; }
function wp_get_object_terms() { return [11,22,33]; }
function get_post_meta($id,$key='') {
    $stock = [11=>3,22=>5,33=>$id%4===0 ? 0 : 2];
    $values = ['_stock'=>array_sum($stock), '_sku'=>'TEST-'.$id];
    foreach ($stock as $term=>$quantity) $values['_stock_at_'.$term]=$quantity;
    return $key==='' ? array_map(static fn($v)=>[$v],$values) : ($values[$key]??'');
}
function wc_stock_amount($q) { return (int)$q; }
function wc_get_formatted_cart_item_data($item) {
    $rows=apply_filters('woocommerce_get_item_data',[],$item);
    return $rows ? '<dl class="variation"><dt>Списання</dt><dd>'.$rows[0]['display'].'</dd></dl>' : '';
}
function check_ajax_referer() {}
function wp_unslash($s) { return $s; }
function sanitize_text_field($s) { return trim($s); }
function wc_add_notice($text,$type='success') {
    $GLOBALS['notice']=$text;
    $GLOBALS['type']=$type;
    if ($type==='error') $GLOBALS['errors'][]=$text;
}
function wc_print_notices() { echo $GLOBALS['notice']??''; unset($GLOBALS['notice']); }
function wp_send_json_success($data) { throw new CartReply($data); }
function wp_send_json_error($data,$status) { throw new RuntimeException("Update error $status"); }
function WC() { return $GLOBALS['wc']; }
function woocommerce_cart_totals() {
    $sum=WC()->cart->get_cart_contents_count()*10;
    $GLOBALS['hidden']=[];
    echo '<div class="cart_totals"><output>'.$sum.'</output><div class="wc-proceed-to-checkout">';
    pc_cartguard_stock_summary();
    if (empty($GLOBALS['hidden']['woocommerce_button_proceed_to_checkout'])) echo '<a href="#checkout" class="checkout-button">Checkout</a>';
    echo '</div></div>';
}
final class CartReply extends RuntimeException { public function __construct(public array $data) { parent::__construct(); } }
class WC_Product {
    public function __construct(private int $id) {}
    function get_id() { return $this->id; }
    function get_name() { return 'Paint '.$this->id; }
    function is_purchasable() { return true; }
    function is_type($name) { return in_array('simple',(array)$name,true); }
    function get_stock_quantity($context='view') { return get_post_meta($this->id,'_stock'); }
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
require dirname(__DIR__,2).'/wp-content/mu-plugins/pc-stock-availability.php';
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
// No borrowing, silent deletion or checkout when a wholesale warehouse has no stock.
function single_update($key,$qty) {
    $_POST=['cart_item_key'=>$key,'quantity'=>$qty];
    try { pc_cartguard_update_item(); throw new LogicException('Missing reply'); }
    catch (CartReply $r) { return $r->data; }
}
function single_page() {
    $html='';
    foreach (WC()->cart->get_cart() as $key=>$line) {
        ob_start(); pc_cartguard_stock_notice($line,$key); $notice=ob_get_clean();
        $html.='<tr class="cart_item"><td class="product-remove"><a href="#remove">×</a></td>'
            .'<td class="product-name">Фарба №'.$line['product_id'].$notice.pc_cartguard_item_data_html($line).'</td>'
            .'<td class="product-quantity">'.apply_filters('woocommerce_cart_item_quantity','',$key,$line).'</td>'
            .'<td class="product-subtotal">'.($line['quantity']*10).' ₴</td></tr>';
    }
    ob_start(); woocommerce_cart_totals(); $totals=ob_get_clean();
    return ['rows'=>$html,'totals'=>$totals];
}
$wc->session->pref=['mode'=>'single','term_id'=>33];
$before=array_column($cart->get_cart(),'quantity','product_id');
$cart->calculate_totals();
pc_recalc_alloc_plans_for_cart();
$cart->calculate_totals();
verify_cart(count($cart->get_cart())===120,'No automatic removal on repeated recalculation');
$blocked=pc_cartguard_blocked_keys();
verify_cart(count($blocked)===30,'Exactly 30 stock warnings');
foreach ($cart->get_cart() as $key=>$line) {
    $limit=pc_cartguard_get_allowed_qty_for_cart($line['data'],$line['quantity'],$line,$key);
    $available=array_sum(pc_cart_item_alloc_plan($line,999999));
    $zero=$line['product_id']%4===0;
    verify_cart($limit===$available && $limit===($zero?0:2),"Single cap $key");
    verify_cart(in_array($key,$blocked,true)===$zero,"Blocked key $key");
    $old=$before[$line['product_id']];
    verify_cart($line['quantity']===($zero?$old:min(2,$old)),"Saved quantity $key");
    verify_cart($line['pc_alloc_plan']===($zero?[]:[33=>$line['quantity']]),"Single allocation $key");
}
unset($GLOBALS['notice']);
$full=single_page();
verify_cart(substr_count($full['rows'],'disabled data-pc-unavailable')===30,'30 locked inputs');
verify_cart(substr_count($full['rows'],'class="pc-cart-stock-warning"')===30,'30 marked lines');
verify_cart(!str_contains($full['totals'],'checkout-button') && str_contains($full['totals'],'#pc-stock-p4'),'Summary replaces checkout');
verify_cart(!empty($GLOBALS['hidden']['wc_get_pay_buttons']),'No payment shortcuts');
pc_cartguard_check_warehouse();
pc_cartguard_check_warehouse();
verify_cart(count($GLOBALS['errors']??[])===1,'Direct checkout blocked once');
unset($GLOBALS['notice'],$GLOBALS['errors']);
$line=$cart->get_cart_item('p4');
verify_cart(!apply_filters('woocommerce_update_cart_validation',true,'p4',$line,2),'Reject native edit');
verify_cart(apply_filters('woocommerce_update_cart_validation',true,'p4',$line,0),'Allow native removal');
foreach (['',-1,'bad'] as $invalid) {
    try { single_update('p4',$invalid); throw new LogicException('Invalid edit accepted'); }
    catch (RuntimeException $e) { verify_cart($e->getMessage()==='Update error 404','Invalid edit rejected'); }
}
foreach ([-7,-1,1] as $delta) {
    $_POST=['product_id'=>4,'qty'=>$delta];
    try { pc_cart_adjust_qty(); throw new LogicException('Delta should fail'); }
    catch (RuntimeException $e) { verify_cart($e->getMessage()==='Update error 409','Blocked stock delta'); }
}
verify_cart(single_update('p4',3)['quantity']===6,'Stale edit keeps last confirmed quantity');
verify_cart(single_update('p1',1)['quantity']===1,'Other rows editable');
verify_cart(count($cart->get_cart())===120 && count(pc_cartguard_blocked_keys())===30,'Unrelated edits preserve blocked rows');
$wc->session->pref['term_id']=0;
$cart->calculate_totals();
verify_cart(count(pc_cartguard_blocked_keys())===120 && count($cart->get_cart())===120,'Missing location fails closed');
$wc->session->pref['term_id']=33;
$firstRemoved=single_update('p4',0);
verify_cart(count($cart->get_cart())===119 && str_contains($firstRemoved['totals_html'],'#pc-stock-p8'),'Next warning after explicit removal');

// Small cart for the browser: a warehouse change preserves all requested units when available.
if (in_array('--json',$argv,true)) {
    $po=file_get_contents(dirname(__DIR__,2).'/wp-content/mu-plugins/languages/pc-cart-guard-uk.po');
    preg_match_all('/^msgid "(.+)"\nmsgstr "(.+)"/m',$po,$matches,PREG_SET_ORDER);
    foreach ($matches as $pair) $translations['pc-cart-guard'][$pair[1]]=$pair[2];
}
$cart->cart_contents=['p8'=>$cart->get_cart_item('p8'),'p1'=>$cart->get_cart_item('p1')];
$cart->cart_contents['p8']['quantity']=4;
$single=single_page();
$single['message']=pc_cartguard_stock_message();
$single['stale']=single_update('p8',3);
verify_cart($single['stale']['warehouse_unavailable'] && $single['stale']['quantity']===4 && $single['stale']['item_data_html']==='','No phantom allocation');
$wc->session->pref['term_id']=22;
$cart->calculate_totals();
pc_recalc_alloc_plans_for_cart();
pc_cartguard_check_warehouse();
$switched=single_page();
verify_cart(!$cart->is_empty() && $cart->get_cart_item('p8')['pc_alloc_plan']===[22=>4] && empty($GLOBALS['errors']),'Switch restores allocation and checkout');
verify_cart(!str_contains($switched['rows'],'disabled') && str_contains($switched['totals'],'checkout-button'),'Controls restored');
$wc->session->pref['term_id']=33;
$cart->calculate_totals();
$single['removed']=single_update('p8',0);
pc_cartguard_check_warehouse();
verify_cart(count($cart->get_cart())===1 && empty($GLOBALS['errors']) && str_contains($single['removed']['totals_html'],'checkout-button'),'Explicit last removal unblocks checkout');
$role='retail';
$line['pc_retail_location_id']=22;
$cart->cart_contents=['p4'=>$line];
verify_cart(pc_cartguard_get_allowed_qty_for_cart($line['data'],6,$line,'p4')===5 && !pc_cartguard_blocked_keys(),'Retail stays pinned to its original store');
if (in_array('--json',$argv,true)) echo json_encode(compact('rows','totals','updates','single','switched','full'),JSON_THROW_ON_ERROR);
else echo "Wholesale cart: 120 rows, 3 locations, auto/manual 721 units. Single: 0 cap mismatches, 30 preserved, checkout blocked, switch/removal OK\n";
