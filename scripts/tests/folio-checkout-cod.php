<?php
/** Offline checkout regression. Set WP_ROOT to a local WordPress directory for the native Woo test.
 * Only loads Woo PHP classes. No wp-load, real DB, sessions, traffic, payments or mail.
 */
namespace Automattic\WooCommerce\StoreApi\Utilities {
    // Woo 11.3 refreshes its lock on the same connection. No real DB in this suite.
    class OrderController {
        static function lock_order($id,$timeout){ return $id===$GLOBALS['id'] && $timeout===0; }
    }
}
namespace Paint\NovaPoshta\Domain {
    class CartShipmentBuilder {
        public function build($package) { return ['shipments'=>$GLOBALS['reserved'] ? [] : $GLOBALS['quote']['shipments']]; }
    }
    class PolicyCalculator {
        public function calculate(...$args) { return ['cod_allowed'=>true,'profile'=>'retail']; }
    }
}
namespace {
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__); define('DB_NAME','fixture'); define('MINUTE_IN_SECONDS',60);
function check($ok, $case) { if (!$ok) throw new RuntimeException($case); }
function add_filter($hook,$fn,$priority=10,$args=1) { $GLOBALS['filters'][$hook][$priority][] = $fn; }
function add_action(...$args) { add_filter(...$args); }
function apply_filters($hook,$v,...$args) {
    $filters=$GLOBALS['filters'][$hook]??[]; ksort($filters);
    foreach ($filters as $group) foreach ($group as $fn) $v=$fn($v,...$args);
    return $v;
}
function do_action($hook,...$args) {
    if ($hook==='pc_folio_cod_outcome') $GLOBALS['events'][]=$args[0];
}
function current_filter() { return $GLOBALS['stage']; }
function doing_action($name) { return current_filter()===$name; }
function current_time($format) { return 'fixture'; }
function __($s,$d=null) { return $s; }
function esc_html($s) { return htmlspecialchars($s); }
function esc_html__($s,$d=null) { return esc_html($s); }
function get_current_user_id() { return $GLOBALS['owner']; }
function is_user_logged_in() { return get_current_user_id()>0; }
function get_query_var($name) { return $GLOBALS['id']; }
function wc_clean($v) { return $v; }
function wp_unslash($v) { return $v; }
function absint($i) { return abs((int)$i); }
function is_admin() { return false; }
function wp_doing_ajax() { return true; }
function is_wc_endpoint_url($name) { return false; }
function get_option($key,$default=[]) { return $default; }
function wc_get_account_endpoint_url($endpoint) { return '/account/'.$endpoint; }
function add_query_arg($args,$url) { return $url.'?'.http_build_query($args); }
function wc_add_notice($message,$type) { $GLOBALS['notice']=$message; }
function wc_print_notices($return) { return $GLOBALS['notice']; }
function wc_log_order_step(...$args) {}
function wc_get_string_before_colon($rate) { return explode(':',$rate)[0]; }
function WC() { return $GLOBALS['wc']; }
function wc_get_order($id) { return isset($GLOBALS['orders'][$id]) ? clone $GLOBALS['orders'][$id] : false; }
class WP_Error { public $errors=[]; function add($key,$text){ $this->errors[$key]=$text; } }
function get_woocommerce_currency() { return 'UAH'; }
class WC_Product { function needs_shipping(){return true;} }
class WC_Shipping_Rate {
    function get_method_id() { return 'pnpm_nova_poshta'; }
    function get_instance_id() { return 7; }
}
class WC_Order {
    public $meta=[], $status='pending', $method='cod', $paid=null;
    function __construct(public int $id) {}
    function get_id() { return $this->id; }
    function get_order_number() { return (string)$this->id; }
    function get_parent_id() { return 0; }
    function get_user_id() { return 10; }
    function get_customer_id() { return 10; }
    function has_cart_hash($hash){ return $hash==='fixture-cart'; }
    function get_order_key() { return 'fixture-'.$this->id; }
    function get_checkout_order_received_url() {
        return apply_filters('woocommerce_get_checkout_order_received_url','/received/'.$this->id,$this);
    }
    function has_downloadable_item() { return false; }
    public $total=100,$transaction='';
    function get_transaction_id() { return $this->transaction; }
    function get_total() { return $this->total; }
    function get_currency() { return 'UAH'; }
    function get_shipping_total() { return 0; }
    function get_shipping_tax() { return 0; }
    function get_fees() { return []; }
    function get_created_via() { return 'checkout'; }
    function get_shipping_methods() { return [new WC_Shipping_Rate()]; }
    function get_date_paid() { return $this->paid; }
    function get_payment_method() { return $this->method; }
    function is_paid() { return false; }
    function get_status() { return $this->status; }
    function has_status($statuses) { return in_array($this->status,(array)$statuses,true); }
    function update_status($status,...$args) {
        check($status===$this->status,'COD must not reopen a split parent or move a reserved order again');
        $GLOBALS['native_calls']++;
        return true;
    }
    function get_meta($key,...$args) { return $this->meta[$key]??''; }
    function update_meta_data($key,$value) { $this->meta[$key]=$value; }
    function delete_meta_data($key) { unset($this->meta[$key]); }
    function add_order_note(...$args) {}
    function save() { $GLOBALS['orders'][$this->id]=clone $this; }
    function read_meta_data(...$args) {}
    function get_data_store() { return new class {
        function read($o) { foreach (wc_get_order($o->id) as $k=>$v) $o->$k=$v; }
    }; }
}
function pc_folio_auto_checkout_enabled() { return true; }
function pc_folio_order_has_saved_documents($o) { return (bool)$o->get_meta('saved'); }
function pc_folio_build_order_preview_payload($o) { return ['order'=>$o->get_id()]; }
function pc_folio_validate_order_payload_for_create($payload) { return []; }
function pc_folio_order_link_java_post(...$args) { $GLOBALS['requests']++; return ['ok'=>true,'documents'=>[['id'=>1]]]; }
function is_wp_error($r) { return false; }
function wp_remote_retrieve_response_code($r) { return 200; }
function wp_remote_retrieve_body($r) { return json_encode($r); }
function pc_folio_save_order_java_response($o,...$args) { $o->meta['saved']=true; $o->save(); }
function pc_folio_apply_saved_response_to_order($o) {
    $GLOBALS['reserved']=true;
    $o->status=$GLOBALS['status'];
    if ($o->status==='pc-draft') $o->meta['_folio_child_order_ids']=[9001,9002];
    $o->save();
    return ['ok'=>true,'status'=>'linked'];
}
$wpdb=new class {
    public $prefix='fixture_';
    function prepare($sql,...$args){return $sql;}
    function get_var($sql){return '1';}
};
$wc=new class {
    public $session,$cart,$payment_gateways;
    function shipping() { return $this; }
    function get_packages(){
        return [[
            'rates'=>['np:7'=>new WC_Shipping_Rate()], 'destination'=>['country'=>'UA'],
            'contents'=>['product'=>['data'=>new WC_Product(),'quantity'=>2,'pc_alloc_plan'=>[1=>1,2=>1]]],
        ]];
    }
};
$wc->session=new class {
    public $data=[];
    function get($k,$d=null){return $this->data[$k]??$d;}
    function set($k,$v){$this->data[$k]=$v;}
    function save_data(){}
};
$wc->cart=new class {
    public $lines=0,$cleared=0;
    function needs_shipping(){return $this->lines>0;}
    function get_total($context){return 100;}
    function get_cart_contents_total(){return 100;}
    function get_cart_contents_tax(){return 0;}
    function get_shipping_total(){return 0;}
    function get_shipping_tax(){return 0;}
    function get_fees(){return [];}
    function get_cart_hash(){return 'fixture-cart';}
    function is_empty(){return !$this->lines;}
    function empty_cart($persistent=true){$this->cleared++;$this->lines=0;}
    function get_shipping_methods(){return [new WC_Shipping_Rate()];}
};
$base=dirname(__DIR__,2).'/wp-content/';
require $base.'mu-plugins/pc-folio-order-link.php';
require_once $base.'plugins/paint-nova-poshta-multishipping/src/Domain/ParcelCollection.php';
require_once $base.'plugins/paint-nova-poshta-multishipping/src/Shipping/CheckoutRates.php';
require $base.'plugins/paint-shop-ux/inc/checkout-cod.php';
$woo=(getenv('WP_ROOT') ?: dirname(__DIR__,2)).'/wp-content/plugins/woocommerce';
$native=is_file($woo.'/includes/class-wc-checkout.php');
if (getenv('WP_ROOT')) check($native,'WP_ROOT must contain WooCommerce');
if ($native) {
    class Response extends RuntimeException { function __construct(public array $body) { parent::__construct(); } }
    function wp_send_json($v) { throw new Response($v); }
    class WC_Payment_Gateway {
        public $enabled='yes';
        function is_available() { return $this->enabled==='yes'; }
        function get_return_url($o) { return $o->get_checkout_order_received_url(); }
    }
    require $woo.'/src/Enums/OrderStatus.php';
    require $woo.'/src/Internal/CostOfGoodsSold/CogsAwareTrait.php';
    require $woo.'/includes/class-wc-checkout.php';
    $trait=$woo.'/src/Gateways/ShippingMethodRestrictionsTrait.php';
    if (is_file($trait)) require $trait;
    require $woo.'/includes/gateways/cod/class-wc-gateway-cod.php';
    class LocalCOD extends WC_Gateway_COD {
        function __construct() { $this->enable_for_virtual=false; $this->enable_for_methods=['pnpm_nova_poshta']; }
    }
    class LocalCheckout extends WC_Checkout {
        function __construct() {}
        function finish($id) {
            try {
                $this->process_order_payment($id,'cod');
                $this->send_ajax_failure_response();
            } catch (Response $r) { return $r->body; }
        }
    }
    $wc->payment_gateways=new class {
        function get_available_payment_gateways() {
            $cod=new LocalCOD();
            return apply_filters('woocommerce_available_payment_gateways',$cod->is_available() ? ['cod'=>$cod] : []);
        }
    };
}
if ($native) {
    // Reproduce the old ordering with a previously valid cart emptied before process_order_payment.
    $id=99; $notice=''; $stage='woocommerce_cart_needs_payment'; $owner=0;
    $wc->cart->lines=3;
    pc_folio_clear_current_checkout_cart();
    $failure=(new LocalCheckout())->finish($id);
    check($failure['result']==='failure' && $failure['messages']==='' && !isset($failure['redirect']),
        'Premature clear reproduces the empty failure');
    echo "OK premature clear produces blank failure (".strlen(json_encode($failure))." bytes)\n";
}
$line=['cart_item_key'=>'product','line_amount_cents'=>10000,'line_units'=>2,'quantity'=>1];
$splitQuote=['recipient'=>['delivery_type'=>'branch','city_ref'=>'city','point_ref'=>'point'],
    'payment_collection'=>'carrier','policy'=>['shipment_count'=>2,'profile'=>'retail','cod_allowed'=>true],
    'shipments'=>[['location_id'=>1,'quantity'=>1,'items'=>[$line]],['location_id'=>2,'quantity'=>1,'items'=>[$line]]]];
$id=0;
foreach ([['processing',15,0,false],['pc-draft',9,0,false],['pc-draft',3,10,false],
    ['pc-draft',2,0,true],['pc-draft',2,10,true],['on-hold',120,10,false]] as [$status,$lines,$owner,$split]) {
    ++$id;
    $reserved=false; $events=[]; $notice=''; $requests=$native_calls=0;
    $wc->cart->lines=$lines; $wc->cart->cleared=0;
    $quote=$split ? $splitQuote : ['recipient'=>['type'=>'fixture'],'shipments'=>[['location_id'=>1]],'policy'=>['cod_allowed'=>true]];
    $wc->session->data=['pnpm_quote'=>$quote,'pnpm_recipient'=>$quote['recipient'],'chosen_shipping_methods'=>['np:7']];
    $data=['payment_method'=>'cod','shipping_method'=>['np:7']];
    $errors=new WP_Error();
    $stage='woocommerce_after_checkout_validation';
    psu_checkout_cod_validate($data,$errors);
    check(!$errors->errors && psu_checkout_cod_allowed(),'Initial COD eligibility');
    $order=new WC_Order($id); $order->meta['_pnpm_checkout_quote']=$quote; $order->save();
    $stage='woocommerce_checkout_order_processed';
    pc_folio_auto_process_checkout_order($id);
    $order=wc_get_order($id);
    check($order->get_meta('_folio_auto_status')==='success' && $requests===1,'One Folio request');
    check($wc->cart->lines===$lines && $events===['accepted'],'Retain cart until native dispatch');
    if ($owner) unset($wc->session->data['pnpm_quote'],$wc->session->data['pnpm_recipient']);
    check(!psu_checkout_cod_allowed(),'A fresh cart check after reservation would incorrectly fail');
    $stage='woocommerce_cart_needs_payment';
    check(apply_filters($stage,false,$wc->cart)===true,'Do not enter payment_complete for a cached positive COD order');
    check(!psu_checkout_cod_gateways([]),'An already removed gateway stays removed');
    if ($native) {
        $result=(new LocalCheckout())->finish($id);
        check(($result['result']??'')==='success' && $native_calls===1,'Real Woo payment dispatch');
        check($wc->cart->cleared===1 && !$wc->cart->lines,'Native gateway emptied once');
        check($result['redirect']===($owner?'/account/orders?folio_checkout_order='.$id:'/received/'.$id),'Original checkout redirect');
    } else {
        check(isset(apply_filters('woocommerce_available_payment_gateways',['cod'=>true])['cod']),'Validated gateway remains');
        check(apply_filters('woocommerce_cod_process_payment_order_status','processing',$order)===$status,'Preserve Folio status');
        apply_filters('woocommerce_payment_successful_result',['result'=>'success','redirect'=>'/received/'.$id],$id);
    }
    PC_Folio_COD_Checkout::incomplete();
    check($events===['accepted','success'] && !PC_Folio_COD_Checkout::dispatching(),'Exactly one final outcome');
    $expected='Order #'.$id.' has been received.';
    if (!$owner) {
        $_GET['key']='wrong';
        check(PC_Folio_COD_Checkout::thankyou('default',false)==='default','Wrong key hides the number');
        $_GET['key']=$order->get_order_key();
        check(str_contains(PC_Folio_COD_Checkout::thankyou('default',false),$expected),'Linked guest sees only the receipt');
        if ($native && is_file($woo.'/templates/checkout/order-received.php')) {
            $render=static function ($template) {
                $order=false; // Woo login required after automatic attachment.
                ob_start(); include $template; return ob_get_clean();
            };
            $html=$render($woo.'/templates/checkout/order-received.php');
            check(substr_count($html,$expected)===1 && !str_contains($html,$order->get_order_key()),'Native guest receipt template');
        }
        $wc->session->data=[];
        check(PC_Folio_COD_Checkout::thankyou('default',false)==='default','Valid key alone cannot reveal an attached order');
    } else {
        ob_start(); PC_Folio_COD_Checkout::account($order); $html=ob_get_clean();
        check(str_contains($html,$expected) && str_contains($html,'Pay on delivery'),'Account receipt');
    }
    $order->status='cancelled';
    check(PC_Folio_COD_Checkout::thankyou('default',$order)==='default','Cancelled order is not confirmed');
    echo "OK $lines lines, $status, ".($owner?'account':'guest').($split?', two COD parcels':'')."\n";
}
$order->status='processing'; $events=[];
PC_Folio_COD_Checkout::accepted($order);
check(!$events,'No carry-over from a previous validation');
$multi=clone $order; $multi->meta['_pnpm_checkout_quote']=$splitQuote;
foreach (['no split validation','amounts changed','total changed','removed parcel','changed delivery','transaction','paid'] as $reason) {
    $bad=clone $multi;
    if ($reason==='total changed') $bad->total=101;
    if ($reason==='removed parcel') $bad->meta['_pnpm_checkout_quote']=$quote;
    if ($reason==='paid') $bad->paid=true;
    if ($reason==='transaction') $bad->transaction='fixture';
    if ($reason==='changed delivery') $bad->meta['_pnpm_checkout_quote']['recipient']['delivery_type']='address';
    if ($reason==='no split validation') PC_Folio_COD_Checkout::validated();
    else PC_Folio_COD_Checkout::validatedParcels($reason==='amounts changed' ? [1=>6000,2=>4000] : [1=>5000,2=>5000]);
    PC_Folio_COD_Checkout::accepted($bad);
    PC_Folio_COD_Checkout::accepted($multi);
    check(!$events,'Reject multi COD hand-off and never reuse it: '.$reason);
}
foreach (['external','multi','disabled','paid','error'] as $case) {
    $bad=clone $order;
    if ($case==='external') $bad->meta['_pnpm_external_plan']=['ttn'=>true];
    if ($case==='multi') $bad->meta['_pnpm_checkout_quote']['shipments'][]=[];
    if ($case==='disabled') $bad->meta['_pnpm_checkout_quote']['policy']['cod_allowed']=false;
    if ($case==='paid') $bad->paid=true;
    if ($case==='error') $bad->meta['_folio_auto_status']='error';
    PC_Folio_COD_Checkout::validated(); PC_Folio_COD_Checkout::accepted($bad);
    check(!$events,"Reject $case");
}
PC_Folio_COD_Checkout::validated(); PC_Folio_COD_Checkout::accepted($order);
apply_filters('woocommerce_cart_needs_payment',true,$wc->cart);
check(!apply_filters('woocommerce_available_payment_gateways',[]) && $notice!=='','Warn instead of a blank error');
PC_Folio_COD_Checkout::success(['result'=>'success','redirect'=>'/wrong'],$id+1);
PC_Folio_COD_Checkout::incomplete(); PC_Folio_COD_Checkout::incomplete();
check($events===['accepted','incomplete'],'Missing redirect is counted exactly once');
foreach (['bacs','wayforpay','store-api'] as $case) {
    $stage=$case==='store-api'?'woocommerce_store_api_checkout_order_processed':'woocommerce_checkout_order_processed';
    $other=new WC_Order(++$id); $other->method=$case==='store-api'?'cod':$case; $other->save();
    $wc->cart->lines=1; $wc->cart->cleared=0; $requests=0;
    pc_folio_auto_process_checkout_order($id);
    // A positive bank transfer now also keeps the cart until the native BACS gateway runs.
    check($wc->cart->cleared===($case==='store-api'?1:0) && $requests===($case==='wayforpay'?0:1),"Preserve $case");
}
echo 'PASS COD dispatch, receipts, failure and control paths'.($native?' with native WooCommerce':' (standalone)')."\n";
}
