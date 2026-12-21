<?php
/** Disposable WooCommerce HPOS site only. Classic checkout hooks and real order CRUD, with HTTP and mail intercepted. */
use Automattic\WooCommerce\Utilities\OrderUtil;
use Paint\NovaPoshta\Shipping\NovaPoshtaShippingMethod;

if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local'
    || !str_ends_with((string) wp_parse_url(home_url(), PHP_URL_HOST), '.invalid')
    || !defined('PNPM_NOVA_POSHTA_API_KEY') || PNPM_NOVA_POSHTA_API_KEY !== 'synthetic-test-key'
    || !OrderUtil::custom_orders_table_usage_is_enabled()) {
    throw new RuntimeException('Run on a disposable .invalid local HPOS site with the synthetic test key only.');
}

$ref = static fn(int $i): string => sprintf('00000000-0000-4000-8000-%012d', $i);
$point = ['CityRef'=>$ref(1), 'Ref'=>$ref(2), 'Description'=>'Fixture point', 'CategoryOfWarehouse'=>'Branch',
    'WarehouseStatus'=>'Working', 'DenyToSelect'=>'0'];
$form = ['pnpm_city_ref'=>$ref(1), 'pnpm_city_label'=>'Fixture city', 'pnpm_delivery_type'=>'branch',
    'pnpm_point_ref'=>$ref(2), 'pnpm_point_label'=>'Fixture point'];
$data = ['shipping_method'=>['pnpm_nova_poshta:1'], 'billing_phone'=>'0000000000', 'payment_method'=>''];
$checks = $lookups = $rates = 0;
$check = static function ($ok, $why) use (&$checks) {
    if (!$ok) throw new RuntimeException($why);
    $checks++;
};
add_filter('pre_wp_mail', '__return_true', PHP_INT_MAX);
add_filter('pre_option_pnpm_location_mappings', static fn()=>[1=>['enabled'=>'yes','city_ref'=>$ref(3)]]);
add_filter('pre_option_woocommerce_weight_unit', static fn()=>'g');
add_filter('pre_http_request', static function ($pre, $args) use (&$row, &$mode, &$rates, &$lookups, $point) {
    $request = json_decode($args['body'] ?? '', true);
    $op = ($request['modelName'] ?? '').'.'.($request['calledMethod'] ?? '');
    if ($op === 'InternetDocument.getDocumentPrice') {
        $rates++;
        if (str_starts_with($mode, 'price')) return new WP_Error('timeout', 'Simulation');
        $reply = ['success'=>true,'data'=>[['Cost'=>70]]];
    } elseif ($op === 'Address.getWarehouses') {
        $lookups++;
        $params = $request['methodProperties'];
        if ($params !== ['Ref'=>$point['Ref'],'CityRef'=>$point['CityRef'],'Limit'=>1]) throw new RuntimeException('Expected exact lookup');
        if ($mode === 'timeout') return new WP_Error('timeout', 'Simulation');
        $reply = ['success'=>$mode !== 'rejected','data'=>$mode === 'empty' ? [] : [$row]];
    } else {
        throw new RuntimeException('Unexpected HTTP operation');
    }
    return ['response'=>['code'=>200], 'body'=>wp_json_encode($reply)];
}, PHP_INT_MAX, 2);

if (!WC()->session) WC()->initialize_session();
if (!WC()->cart) WC()->initialize_cart();
WC()->session->set('chosen_shipping_methods', $data['shipping_method']);
$product = new WC_Product_Simple();
$product->set_name('Synthetic checkout product');
$product->set_weight('200');
$package = ['destination'=>['country'=>'UA'], 'contents_cost'=>90, 'contents'=>[
    ['data'=>$product,'product_id'=>0,'quantity'=>1,'line_total'=>90,'pc_alloc_plan'=>[1=>1]],
]];
$original = $_POST;
$invalid = 'pnpm_point_unavailable';
$outage = 'pnpm_directory_unavailable';
// Same city and cached tariff across cases. No directory result is reusable, including after a timeout.
$cases = [
    'branch'=>[[], [], ''],
    'closed'=>[['WarehouseStatus'=>'Closed'], [], $invalid],
    'denied'=>[['DenyToSelect'=>'1'], [], $invalid],
    'wrong city'=>[['CityRef'=>$ref(4)], [], $invalid],
    'wrong ref'=>[['Ref'=>$ref(5)], [], $invalid],
    'other label'=>[['Description'=>'Other point'], [], $invalid],
    'locker as branch'=>[['CategoryOfWarehouse'=>'Postomat'], [], $invalid],
    'branch as locker'=>[[], ['pnpm_delivery_type'=>'parcel_locker'], $invalid],
    'locker'=>[['CategoryOfWarehouse'=>'Postomat'], ['pnpm_delivery_type'=>'parcel_locker'], ''],
    'empty'=>[[], [], $invalid],
    'rejected'=>[[], [], $outage],
    'timeout'=>[[], [], $outage],
    'retry'=>[[], [], ''],
    'price'=>[[], [], ''],
    'price and closed'=>[['WarehouseStatus'=>'Closed'], [], $invalid],
    'invalid type'=>[[], ['pnpm_delivery_type'=>'unknown'], 'pnpm_point_invalid'],
    'changed'=>[[], [], 'pnpm_quote_missing'],
    'missing'=>[[], ['pnpm_point_ref'=>''], 'pnpm_point_required'],
    'drift'=>[[], [], ''],
];
try {
    foreach ($cases as $mode=>[$changes,$fields,$expected]) {
        $row = $changes + $point;
        $_POST = $fields + $form;
        $before = $lookups;
        $beforeRate = $rates;
        // A distinct weight forces an actual price request for the outage scenario, including on reruns.
        $noRate = str_starts_with($mode, 'price');
        $product->set_weight($noRate ? '430' : '200');
        if ($mode !== 'retry') {
            do_action('woocommerce_checkout_update_order_review', http_build_query($_POST));
            (new NovaPoshtaShippingMethod(1))->calculate_shipping($package);
        }
        $quote = WC()->session->get('pnpm_quote');
        $check(!empty($quote['policy']) && $lookups === $before, "$mode: no point lookup on rate refresh");
        $check((bool)$quote['estimate_available'] === !$noRate, "$mode: price availability");
        if ($noRate) $check($rates > $beforeRate, 'Simulate a real price cache miss');
        if ($mode === 'changed') $_POST['pnpm_point_ref'] = $ref(6);
        $errors = new WP_Error();
        do_action('woocommerce_after_checkout_validation', $data, $errors);
        $check($errors->get_error_codes() === ($expected ? [$expected] : []), "$mode: validation");
        $check($lookups - $before === (in_array($mode, ['changed','missing','invalid type'], true) ? 0 : 1), "$mode: exact lookup count");
        if ($expected === $outage) $check(WC()->session->get('pnpm_recipient') === $quote['recipient'], "$mode: keep selection");
        if ($errors->has_errors()) continue;
        $order = new WC_Order();
        $order->set_created_via('checkout');
        if ($mode === 'drift') {
            WC()->session->set('pnpm_recipient', ['point_ref'=>$ref(9)] + $quote['recipient']);
            $blocked = false;
            try { do_action('woocommerce_checkout_create_order', $order, $data); }
            catch (RuntimeException $error) { $blocked = true; }
            $check($blocked && !$order->get_meta('_pnpm_recipient'), 'Session changed before saving');
            continue;
        }
        try {
            do_action('woocommerce_checkout_create_order', $order, $data);
            $check($lookups === $before + 1, "$mode: no duplicate request on save");
            $fresh = wc_get_order($order->save());
            $check($fresh->get_meta('_pnpm_recipient') === $quote['recipient'], "$mode: HPOS recipient");
            $check($fresh->get_meta('_pnpm_checkout_quote')['recipient'] === $quote['recipient'], "$mode: HPOS quote");
        } finally {
            if ($order->get_id()) $order->delete(true);
        }
    }
} finally {
    $_POST = $original;
}
echo "Classic checkout points: $checks checks, $lookups exact lookups, synthetic HPOS orders removed.\n";
