<?php
/** wp eval-file scripts/tests/folio-parcel-cod.php --use-include on an isolated local HPOS installation. */
use Automattic\WooCommerce\Utilities\OrderUtil;
use Paint\NovaPoshta\Domain\CashOnDelivery;
use Paint\NovaPoshta\Domain\DeliveryPolicy;
use Paint\NovaPoshta\Domain\ParcelCollection;
use Paint\NovaPoshta\Infrastructure\ApiClient;
use Paint\NovaPoshta\Infrastructure\ApiRequestThrottle;
use Paint\NovaPoshta\Infrastructure\ManagerPreparation;
use Paint\NovaPoshta\Infrastructure\ShipmentLifecycle;
use Paint\NovaPoshta\Infrastructure\ShipmentRepository;
use Paint\NovaPoshta\Domain\SplitShipmentPlan;

if (PHP_SAPI !== 'cli') exit;
if (!defined('WP_CLI') || !WP_CLI) {
    echo "SKIP Folio parcel COD requires local WP-CLI and HPOS.\n";
    return;
}
if (wp_get_environment_type() !== 'local' || !OrderUtil::custom_orders_table_usage_is_enabled()) {
    throw new RuntimeException('Local WooCommerce HPOS only');
}
$locations = get_terms(['taxonomy'=>'location', 'hide_empty'=>false, 'fields'=>'ids', 'orderby'=>'term_id']);
if (is_wp_error($locations) || count($locations) < 2) throw new RuntimeException('Two fixture locations required');
[$kyiv, $odesa] = array_map('intval', $locations);
$mapping = static function ($value, $id, $key) use ($kyiv, $odesa) {
    if ($key !== 'lavka_folio_warehouses') return $value;
    if ((int)$id === $kyiv) return [[['id'=>'1'], ['id'=>'7']]];
    if ((int)$id === $odesa) return [[['id'=>'5']]];
    return [[]];
};
$refs = array_map(static fn($n)=>sprintf('00000000-0000-0000-0000-%012d', $n), range(1,5));
[$city, $sender, $contact, $origin, $destination] = $refs;
$senders = static fn()=>array_fill_keys([$kyiv,$odesa], ['enabled'=>'yes', 'sender_type'=>'warehouse',
    'city_ref'=>$city, 'counterparty_ref'=>$sender, 'contact_ref'=>$contact, 'phone'=>'380000000000',
    'handover_warehouse_ref'=>$origin, 'handover_warehouse_label'=>'Fixture origin']);
$policy = DeliveryPolicy::defaults();
$policy['profiles']['retail']['cod']['multi_shipment'] = 'yes';
$delivery = static fn()=>$policy;
$settings = static fn()=>['writes_enabled'=>'no'];
add_filter('pre_option_pnpm_location_mappings', $senders);
add_filter('pre_option_pnpm_delivery_policy_v1', $delivery);
add_filter('pre_option_pnpm_settings', $settings);
if (!defined('PNPM_NOVA_POSHTA_API_KEY')) define('PNPM_NOVA_POSHTA_API_KEY', 'fixture-'.wp_generate_uuid4());
$offline = static function ($pre, $args, $url) use ($city,$sender,$contact,$origin) {
    if ($url !== 'https://api.novaposhta.ua/v2.0/json/') throw new RuntimeException('Unexpected HTTP');
    $body = json_decode($args['body'], true);
    $ref = $body['methodProperties']['Ref'] ?? '';
    $data = match ($body['calledMethod']) {
        'getCounterparties'=>[['Ref'=>$sender,'Description'=>'Fixture sender']],
        'getCounterpartyAddresses'=>[['Ref'=>$origin,'CityRef'=>$city]],
        'getCounterpartyContactPersons'=>[['Ref'=>$contact,'Phones'=>'380000000000']],
        'getWarehouses'=>[['Ref'=>$ref,'CityRef'=>$city,'Description'=>'Fixture branch','Number'=>'1',
            'CategoryOfWarehouse'=>'Branch','WarehouseStatus'=>'Working','PlaceMaxWeightAllowed'=>20,
            'TotalMaxWeightAllowed'=>20,'MaxDeclaredCost'=>29000]],
        'getDocumentPrice'=>[['Cost'=>'80.00']],
        default=>throw new RuntimeException('Carrier write or unexpected method'),
    };
    return ['response'=>['code'=>200],'body'=>wp_json_encode(['success'=>true,'data'=>$data])];
};
add_filter('pre_http_request', $offline, PHP_INT_MAX, 3);
add_filter('pre_wp_mail', '__return_true', PHP_INT_MAX);
add_filter('woocommerce_webhook_should_deliver', '__return_false', PHP_INT_MAX);
add_filter('pc_folio_auto_checkout_enabled', '__return_false', PHP_INT_MAX);
add_filter('get_term_metadata', $mapping, 10, 3);

// Capture child IDs even if a status transition or a later part of the split fails.
$ids = [];
$record = static function ($id, $order) use (&$ids) {
    if (in_array($order->get_created_via(), ['parcel-cod-fixture', 'pc-folio-split'], true)) $ids[] = (int)$id;
};
add_action('woocommerce_new_order', $record, 1, 2);
$checks = 0;
$check = static function ($ok, $message) use (&$checks) {
    if (!$ok) throw new RuntimeException($message);
    ++$checks;
};
$fixture = static function (string $method, int $count, array $lines) use ($city,$destination): array {
    $parent = new WC_Order();
    $parent->set_created_via('parcel-cod-fixture');
    $parent->set_currency('UAH');
    $parent->set_billing_email('parcel-' . wp_generate_uuid4() . '@example.invalid');
    $parent->set_payment_method($method);
    $parent->set_shipping_first_name('Тест');
    $parent->set_shipping_last_name('Приклад');
    $parent->set_shipping_phone('380000000000');
    $parent->update_meta_data('_pnpm_recipient', ['city_ref'=>$city,'city_label'=>'Fixture city',
        'point_ref'=>$destination, 'point_label'=>'Fixture branch', 'delivery_type'=>'branch']);
    $parent->update_meta_data('_pnpm_shipment_count', $count);
    $items = [];
    foreach ($lines as $warehouse => $amount) {
        $item = new WC_Order_Item_Product();
        $item->set_name('Synthetic goods ' . $warehouse);
        $item->set_quantity(1);
        $item->set_subtotal($amount);
        $item->set_total($amount);
        $parent->add_item($item);
        $items[$warehouse] = $item;
    }
    $parent->calculate_totals(false);
    $parent->save();
    $documents = [];
    foreach ($lines as $warehouse => $amount) {
        $documents[] = [
            'document_type'=>'account', 'folio_warehouse_id'=>(string)$warehouse,
            'items'=>[['order_item_id'=>$items[$warehouse]->get_id(), 'folio_warehouse_id'=>(string)$warehouse,
                'quantity'=>1, 'amount'=>$amount, 'price'=>$amount]],
        ];
    }
    return [wc_get_order($parent->get_id()), $documents];
};

$oldUser = $GLOBALS['current_user'];
$manager = new WP_User();
$manager->ID = PHP_INT_MAX;
$manager->allcaps = ['manage_woocommerce'=>true,'manage_pnpm_shipments'=>true];
$GLOBALS['current_user'] = $manager;
$prep = new ManagerPreparation();
$savedOrderId = 0;
$previousDirectory = get_transient('pnpm_sender_directory_v1');
$directoryExpiry = (int)get_option('_transient_timeout_pnpm_sender_directory_v1');
try {
    // Split three real Woo line items into three Folio invoices, shipped from two physical origins.
    [$parent, $documents] = $fixture('cod', 2, [7=>'409.93', 1=>'290.07', 5=>'500.00']);
    $quote = ['policy'=>['cod_allowed'=>true], 'shipments'=>[]];
    foreach ([$kyiv=>70000, $odesa=>50000] as $location=>$cents) {
        $quote['shipments'][] = ['location_id'=>$location, 'items'=>[['cart_item_key'=>'fixture-'.$location,
            'quantity'=>1, 'line_units'=>1,'line_amount_cents'=>$cents]]];
    }
    $parent->update_meta_data('_pnpm_checkout_quote', $quote);
    $parent->update_meta_data('_folio_documents_result', ['documents'=>$documents]);
    $parent->update_meta_data('_folio_split_status', 'ready_to_split');
    $parent->save();
    $result = pc_folio_create_child_orders_from_saved_response($parent);
    $check($result['ok'] && count($result['child_order_ids']) === 3, 'Three invoices created');
    $children = $result['child_order_ids'];
    $parent = wc_get_order($parent->get_id());
    $check($parent->has_status('pc-draft') && !$parent->get_date_paid(), 'Split parent stays unpaid');
    foreach ($children as $id) {
        $child = wc_get_order($id);
        $check($child->get_payment_method() === 'cod' && $child->has_status('on-hold'), 'Multi-parcel COD invoice must wait');
        $check(!$child->get_date_paid() && !$child->is_paid(), 'Reservation must not stamp a payment');
    }
    $check(!pc_folio_create_child_orders_from_saved_response($parent)['ok'], 'No second split');
    $assertPlan = static function (int $a, int $b) use ($kyiv, $odesa, $check, $children, $parent, $prep) {
        $split = SplitShipmentPlan::forOrder($parent, []);
        $groups = array_column($split['shipments'], null, 'location_id');
        $check(count($groups) === 2 && $groups[$kyiv]['child_order_ids'] === array_slice($children, 0, 2)
            && $groups[$odesa]['child_order_ids'] === [$children[2]], 'Only physical warehouses define parcels');
        $expected = [$kyiv=>$a, $odesa=>$b];
        $check($split['collection'] === $expected, 'Only unpaid invoices in each parcel, exact kopecks');
        $check((int)round($split['unpaid'] * 100) === $a + $b, 'Unpaid balance reconciles');
        $check(ParcelCollection::forOrder($parent, $groups, $split) === $expected, 'Reviewed plan agrees with Folio amounts');
        $ctx = $prep->context($parent);
        $check($ctx['parcel_amounts'] === $expected, 'Manager gets exact unpaid amounts before issue');
        $check($ctx['cod_settings']['amount'] === number_format(($a+$b)/100, 2, '.', ''), 'Manager balance equals both shares');
    };
    $assertPlan(70000, 50000);
    $parent->delete_meta_data('_pnpm_checkout_quote');
    $check($prep->context($parent)['parcel_amounts'] === [], 'Recorded split checkout without original quote cannot collect');
    $parent->update_meta_data('_pnpm_checkout_quote', $quote);
    // Cancelling Odesa before issue cannot move its COD to the remaining Kyiv invoices.
    $odInvoice = wc_get_order($children[2]);
    $odInvoice->set_status('cancelled');
    $odInvoice->save();
    $remaining = $prep->context($parent);
    $check($remaining['parcel_amounts'] === [$kyiv=>70000] && $remaining['cod_settings']['amount'] === '700.00',
        'The one surviving parcel retains only its city share');
    $remaining['groups'][$kyiv]['cod_settings'] = CashOnDelivery::byLocation([
        'enabled'=>true,'amount'=>'700.00','service'=>'money_transfer','fee_payer'=>'Recipient',
    ], $remaining)[$kyiv];
    $check(CashOnDelivery::forShipment($remaining, $kyiv)['amount'] === '700.00', 'Only Kyiv is collectable');
    $reduced = $quote;
    $reduced['shipments'][0]['items'][0]['line_amount_cents']--;
    $reduced['shipments'][1]['items'][0]['line_amount_cents']++;
    $parent->update_meta_data('_pnpm_checkout_quote', $reduced);
    $mismatch = $prep->context($parent);
    $mismatch['groups'][$kyiv]['cod_settings'] = $remaining['groups'][$kyiv]['cod_settings'];
    $blocked = false;
    try { CashOnDelivery::forShipment($mismatch, $kyiv); }
    catch (RuntimeException $e) { $blocked = true; }
    $check($mismatch['parcel_amounts'] === [] && $blocked, 'A stale single-city COD must not exceed its checkout share');
    $parent->update_meta_data('_pnpm_checkout_quote', $quote);
    $odInvoice->set_status('on-hold');
    $odInvoice->save();
    // Simulate an existing payment marker only in this fixture. Do not call payment_complete or any gateway.
    foreach ([0, 1] as $index) {
        $paid = wc_get_order($children[$index]);
        $paid->set_date_paid(time());
        $paid->save();
        $assertPlan($index === 0 ? 29007 : 0, 50000);
    }
    $check(!wc_get_order($children[2])->get_date_paid(), 'No payment propagated to another parcel');

    $wrongQuote = $quote;
    $wrongQuote['shipments'][0]['items'][0]['line_amount_cents']++;
    $wrongQuote['shipments'][1]['items'][0]['line_amount_cents']--;
    $parent->update_meta_data('_pnpm_checkout_quote', $wrongQuote);
    $check($prep->context($parent)['parcel_amounts'] === [], 'Same total with a kopeck moved between stores is unsafe');

    foreach ([['cod', 1], ['bacs', 2]] as [$method, $count]) {
        [$source, $docs] = $fixture($method, $count, [1=>'100.00']);
        $child = pc_folio_create_child_order_from_document($source, $docs[0]);
        $check(wc_get_order($child->get_id())->has_status('processing'), 'Original single COD and bank transfer workflow');
    }
    // Separate case: the first TTN was issued before its two invoices were marked paid.
    global $wpdb;
    [$source, $docs] = $fixture('cod', 2, [7=>'409.93', 1=>'290.07', 5=>'500.00']);
    $source->update_meta_data('_pnpm_checkout_quote', $quote);
    $source->update_meta_data('_folio_documents_result', ['documents'=>$docs]);
    $source->update_meta_data('_folio_split_status', 'ready_to_split');
    $source->save();
    $linked = pc_folio_create_child_orders_from_saved_response($source)['child_order_ids'];
    $savedOrderId = $source->get_id();
    $source = wc_get_order($savedOrderId);
    $ctx = $prep->context($source);
    $boxes = ['payer'=>'Recipient', 'boxes'=>[['weight'=>1,'length'=>10,'width'=>10,'height'=>10]]];
    $prep->save($savedOrderId, ['revision'=>$ctx['revision'],'recipient'=>$ctx['recipient'],'agreed'=>'1',
        'groups'=>[$kyiv=>$boxes,$odesa=>$boxes],
        'cod_settings'=>['enabled'=>true,'amount'=>'1200.00','service'=>'money_transfer','fee_payer'=>'Recipient']]);
    $ctx = $prep->context(wc_get_order($savedOrderId), true);
    $rows = array_column((new ShipmentRepository())->findByOrder($savedOrderId), null, 'location_id');
    $draft = json_decode($rows[$kyiv]['request_snapshot'], true);
    $draft['plan_hash'] = $ctx['order_fingerprint'];
    $check($draft['cod_settings']['amount'] === '700.00', 'First TTN for Kyiv invoices only');
    $check(1 === $wpdb->update($wpdb->prefix.'pnpm_shipments', ['status'=>'np_created',
        'ttn_number'=>'SYNTHETIC-KYIV', 'request_snapshot'=>wp_json_encode($draft)],
        ['id'=>$rows[$kyiv]['id'],'order_id'=>$savedOrderId,'status'=>'manager_draft']), 'Simulate first issued parcel');
    foreach (array_slice($linked,0,2) as $id) {
        $paid = wc_get_order($id);
        $paid->set_date_paid(time());
        $paid->save();
    }
    $now = $prep->context(wc_get_order($savedOrderId), true);
    $check($now['parcel_amounts'] === [$kyiv=>70000,$odesa=>50000], 'Issued amount stays bound to its own TTN');
    $check($now['order_fingerprint'] === $draft['plan_hash'], 'Settling an issued parcel preserves sibling review');
    $throttle = new class extends ApiRequestThrottle {
        public function run(string $key, callable $request) { return $request(); }
    };
    $lifecycle = new ShipmentLifecycle(new ApiClient($throttle));
    $preview = $lifecycle->preview($savedOrderId, (int)$rows[$odesa]['id'],
        ['FirstName'=>'Тест','LastName'=>'Приклад','MiddleName'=>'']);
    $cache = get_transient('pnpm_create_'.$preview['token']);
    $check(!$preview['enabled'] && $preview['cod_settings']['amount'] === '500.00', 'Second TTN preview remains separate with writes disabled');
    $check($cache['payload']['BackwardDeliveryData'][0]['RedeliveryString'] === '500.00'
        && !isset($cache['payload']['AfterpaymentOnGoodsCost']), 'No duplicate collection in carrier payload');
} finally {
    if (isset($preview['token'])) delete_transient('pnpm_create_'.$preview['token']);
    if ($previousDirectory === false) delete_transient('pnpm_sender_directory_v1');
    else set_transient('pnpm_sender_directory_v1', $previousDirectory, max(1,$directoryExpiry-time()));
    if ($savedOrderId) {
        global $wpdb;
        foreach ((new ShipmentRepository())->findByOrder($savedOrderId) as $row) {
            foreach (['pnpm_shipment_events','pnpm_shipment_items'] as $table) {
                $wpdb->delete($wpdb->prefix.$table, ['shipment_id'=>$row['id']]);
            }
            $wpdb->delete($wpdb->prefix.'pnpm_shipments', ['id'=>$row['id'],'order_id'=>$savedOrderId]);
        }
    }
    $GLOBALS['current_user'] = $oldUser;
    foreach (array_reverse($ids) as $id) {
        $order = wc_get_order($id);
        if ($order) $order->delete(true);
    }
    remove_action('woocommerce_new_order', $record, 1);
    remove_filter('get_term_metadata', $mapping, 10);
    remove_filter('pc_folio_auto_checkout_enabled', '__return_false', PHP_INT_MAX);
    remove_filter('woocommerce_webhook_should_deliver', '__return_false', PHP_INT_MAX);
    remove_filter('pre_wp_mail', '__return_true', PHP_INT_MAX);
    remove_filter('pre_http_request', $offline, PHP_INT_MAX);
    remove_filter('pre_option_pnpm_location_mappings', $senders);
    remove_filter('pre_option_pnpm_delivery_policy_v1', $delivery);
    remove_filter('pre_option_pnpm_settings', $settings);
}
$check(count($ids) === 12, 'All fixture orders tracked for cleanup');
echo "Folio parcel COD: $checks checks passed on HPOS, synthetic orders removed.\n";
