<?php
/** Offline receipt hook. Optionally supply the reviewed gateway 1.0 file to exercise its real signature and HTML. */
use Paint\WayForPayCheckbox\{Availability, Command, Protocol};
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__ . '/');
define('ARRAY_A', 'ARRAY_A');
define('PC_WFP_CHECKBOX_MODE', 'test');
define('PC_WFP_PRRO_DISABLED_CONFIRMED', true);
define('WOOCOMMERCE_VERSION', '11.3.2');
define('WP_PLUGIN_URL', '/plugins');
$_SERVER['SERVER_NAME'] = 'shop.invalid';
$settings = ['showlogo'=>'no', 'title'=>'fixture', 'description'=>'', 'returnUrl'=>0, 'returnUrl_m'=>'',
    'merchant_account'=>'fixture', 'secret_key'=>bin2hex(random_bytes(16))];
$checks = 0;
function check($ok, $name) {
    if (!$ok) throw new RuntimeException($name);
    ++$GLOBALS['checks'];
}
function add_action($name, $fn, $priority=10, ...$args) {
    $hook = $GLOBALS['wp_filter'][$name] ??= (object) ['callbacks'=>[]];
    $hook->callbacks[$priority][] = ['function'=>$fn];
}
function add_filter(...$args) { add_action(...$args); }
function remove_action($name, $fn, $priority=10) {
    $hook = $GLOBALS['wp_filter'][$name];
    foreach ($hook->callbacks[$priority] ?? [] as $i=>$entry) {
        if ($entry['function'] === $fn) unset($hook->callbacks[$priority][$i]);
    }
}
function get_option($key, $default=false) { return $key === 'woocommerce_wayforpay_settings' ? $GLOBALS['settings'] : $default; }
function get_transient($key) { return ['available'=>true, 'code'=>'1100']; }
function get_site_url() { return 'https://shop.invalid'; }
function get_permalink($id) { return get_site_url().'/page-'.$id.'/'; }
function get_bloginfo($key) { return 'uk-UA'; }
function add_query_arg($key,$value,$url=null) {
    return is_array($key) ? $value.'?'.http_build_query($key) : $url.'?'.http_build_query([$key=>$value]);
}
function plugin_basename($file) { return basename($file); }
function load_plugin_textdomain(...$args) {}
function get_pages(...$args) { return []; }
function __($s, ...$args) { return $s; }
function esc_html__($s, ...$args) { return htmlspecialchars($s); }
function wc_print_notice($s,$type) { echo $s; }
function wc_get_logger() { return new class { function warning($msg,$context) { $GLOBALS['warning']=$msg; } }; }
function WC() { return $GLOBALS['woo']; }
function wc_get_order($id) { return $GLOBALS['order']; }
$wpdb = new class {
    public $prefix='test_', $last_error='', $found=null;
    function prepare($sql,...$args) { return $sql; }
    function get_var($sql) { return $this->found; }
};
$woo = new class {
    public $cart;
    function __construct() { $this->cart=new class { public $emptied=0; function empty_cart(){ ++$this->emptied; } }; }
    function payment_gateways() { return new class { function payment_gateways(){ return ['wayforpay'=>$GLOBALS['gateway']]; } }; }
};
class Item {
    function __construct(public $total, public $qty=1, public $type='line_item', public $tax='0') {}
    function get_type(){ return $this->type; }
    function get_name(){ return $this->type === 'line_item' ? 'Brush & "paint"' : $this->type; }
    function get_quantity(){ return $this->qty; }
    function get_total(){ return $this->total; }
    function get_total_tax(){ return $this->tax; }
    function get_product(){ return false; }
}
class WC_Order {
    public $items=[], $total, $refund=0, $paid=false, $verified=[], $currency='UAH';
    function get_id(){ return 31; }
    function get_order_key(){ return 'fixture-key'; }
    function get_date_created(){ return new DateTimeImmutable('@1792000000'); }
    function get_payment_method(){ return 'wayforpay'; }
    function needs_payment(){ return !$this->paid; }
    function get_date_paid(){ return null; }
    function get_total_refunded(){ return $this->refund; }
    function get_meta($key,...$args){ return $this->verified; }
    function get_currency(){ return $this->currency; }
    function get_total(){ return $this->total; }
    function get_items($types){ return array_filter($this->items, fn($i)=>in_array($i->type,$types,true)); }
    function __call($method,$args){
        if (str_starts_with($method,'get_billing_')) return '';
        throw new RuntimeException($method);
    }
}
class WC_Payment_Gateway {
    public $settings,$form_fields,$id,$method_title,$method_description,$has_fields,$icon,$title,$description;
    function init_settings(){ $this->settings=$GLOBALS['settings']; }
}
if (isset($argv[1])) {
    if (hash_file('sha256',$argv[1]) !== '86e6acd3708e9380071201bdfef81f278491682a33fe177198d69039457dbc3f') {
        throw new RuntimeException('Expected reviewed WayForPay 1.0 source');
    }
    require $argv[1];
    woocommerce_wayforpay_init();
} else {
    class WC_wayforpay extends WC_Payment_Gateway {
        function __construct(){ $this->init_settings(); add_action('woocommerce_receipt_wayforpay',[$this,'receipt_page']); }
        function receipt_page($id){ throw new RuntimeException('Legacy form still attached'); }
        function fillPayForm($fields){ $GLOBALS['fields']=$fields; return '<form method="post"></form>'; }
    }
}
foreach (['Protocol','Store','Bridge','Availability','Purchase','OrderLines','Command'] as $name) require __DIR__.'/../src/'.$name.'.php';
foreach (['ValidationException','CommandValidator'] as $name) require __DIR__.'/../../pc-checkbox-fiscalization/src/Domain/'.$name.'.php';
(new Availability())->boot();
function render() {
    global $wp_filter, $gateway, $fields;
    $fields=null;
    $gateway=new WC_wayforpay();
    new WC_wayforpay(); // A second registered instance must not emit a second form.
    $hook=$wp_filter['woocommerce_receipt_wayforpay'];
    ob_start();
    foreach ([0,10] as $priority) foreach ($hook->callbacks[$priority] as $entry) ($entry['function'])(31);
    $html=ob_get_clean();
    if ($fields===null && str_contains($html,'<form')) {
        preg_match_all('~<input type="hidden" name="([^"]+)" value="([^"]*)"~',$html,$matches,PREG_SET_ORDER);
        foreach ($matches as [, $key, $raw]) {
            $value=htmlspecialchars_decode($raw,ENT_QUOTES);
            if (str_ends_with($key,'[]')) $fields[substr($key,0,-2)][]=$value;
            else $fields[$key]=$value;
        }
        check(hash_equals($gateway->getRequestSignature($fields),$fields['merchantSignature']), 'signature of final posted fields');
        check(substr_count($html,'.submit()')===1 && str_contains($html,'action="https://secure.wayforpay.com/pay"'), 'one vendor submit');
    }
    return $html;
}
$order=new WC_Order();
foreach ([
    ['100.01',[new Item('100.01',3)],['33.33','33.34'],[1,2]],
    ['100.00',[new Item('80',2),new Item('20',1,'shipping')],['40.00','20.00'],[2,1]],
    ['80.00',[new Item('80',2),new Item('0',1,'shipping')],['40.00'],[2]],
    ['3.10',[new Item('0.94',3),new Item('0.00'),new Item('1.80',1,'fee','0.36')],['0.31','0.32','2.16'],[2,1,1]],
] as [$order->total,$order->items,$prices,$counts]) {
    $before=$woo->cart->emptied;
    $html=render();
    check(substr_count($html,'<form ')===1 && $woo->cart->emptied===$before+1, 'one successful handoff');
    check($fields['amount']===$order->total && $fields['currency']==='UAH', 'original amount');
    check($fields['productPrice']===$prices && array_map('intval',$fields['productCount'])===$counts, 'exact allocation');
    check($fields['returnUrl']==='https://shop.invalid/?key=fixture-key&order=31'
        && $fields['serviceUrl']==='https://shop.invalid/?wc-api=WC_wayforpay', 'browser and server routes');
    check(preg_match('/^31_woo_w4p_[0-9]{10}$/D',$fields['orderReference']) && (int)$fields['orderDate']===1792000000, 'reference and date');
    $payment=['amount'=>Protocol::cents($fields['amount']),'merchant_hash'=>hash('sha256','fixture'),'reference'=>$fields['orderReference']];
    $command=Command::build($order,$payment,8,'12345678-4321-4321-8234-012345678901');
    $sum=0;
    foreach ($command['goods'] as $i=>$g) {
        $unit=Protocol::cents($fields['productPrice'][$i]);
        $qty=(int)$fields['productCount'][$i];
        check($fields['productName'][$i]===$g['name'] && $unit===$g['price_cents'] && $qty*1000===$g['quantity_thousandths'], 'same Checkbox line');
        $sum+=$unit*$qty;
    }
    check($sum===$payment['amount'] && count($fields['productName'])===count($command['goods']), 'lines match charge');
}
$settings['returnUrl']=12;
$settings['returnUrl_m']='https://return.invalid/landing/';
render();
check($fields['returnUrl']==='https://return.invalid/landing/?key=fixture-key&order=31'
    && $fields['serviceUrl']==='https://shop.invalid/page-12/?wc-api=WC_wayforpay', 'manual return does not change callback');
function blocked($reason) {
    $before=WC()->cart->emptied;
    $html=render();
    check(!str_contains($html,'<form') && !str_contains($html,'.submit(') && str_contains($html,'manager')
        && WC()->cart->emptied===$before, $reason);
}
$order->total='100.00';
foreach ([[new Item('80')],[new Item('100.01')],[],[new Item('100',1.5)],[new Item('101'),new Item('-1',1,'fee')],
    [new Item('0.01',2),new Item('99.99')],[new Item('100.001')]] as $order->items) {
    blocked('inconsistent/unsupported items fail closed');
}
$order->items=[new Item('100')];
foreach (['refund'=>'0.01','paid'=>true,'verified'=>['reference'=>'fixture'],'currency'=>'USD'] as $k=>$v) {
    $old=$order->$k; $order->$k=$v; blocked($k); $order->$k=$old;
}
$wpdb->found=31; blocked('refund-first journal row');
$wpdb->found=null; $wpdb->last_error='offline'; blocked('unreadable journal');
echo "PASS $checks purchase checks\n";
