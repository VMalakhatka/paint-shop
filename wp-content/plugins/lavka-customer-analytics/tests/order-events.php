<?php
/** Offline checkout fixtures. No network, persistence, real orders, payment or refund calls. */
if (PHP_SAPI !== 'cli') exit;
ob_start();
require __DIR__ . '/model.php';
ob_end_clean();
$n = 0;
$ajax = true;
$admin = false;
$fixture_user = 5;
$fixture_roles = ['opt'];
$caps = [];
$_COOKIE['lca_consent'] = 'granted_v2';
$wc->session = new Session();
$wc->cart->row = ['data'=>new WC_Product()];
$wc->cart->row['data']->price = 5000; // A current catalogue price is not the price on this order.
$base = ['result'=>'success','order_id'=>50,'redirect'=>'https://store.invalid/my-account/orders/?folio_checkout_order=50'];
$order = $orders[50] = new WC_Order(50);
$order->customer = 5;
$order->status = 'pending';
$order->meta = ['_lca_consent'=>'granted', '_lca_segment'=>'wholesale'];
$pending = Lavka_Order_Events::PENDING;
function captureOrder($order) {
    Lavka_Order_Events::capture($order->get_id(), [], $order);
}
function submitOrder($order, $response) {
    captureOrder($order);
    return Lavka_Order_Events::success($response, $order->get_id());
}
check(Lavka_Order_Events::success($base, 50)===$base, 'No order from an unrelated gateway response');
foreach (['denied',''] as $choice) {
    $_COOKIE['lca_consent'] = $choice;
    check(submitOrder($order,$base)===$base, 'No checkout exposure without consent');
}
$_COOKIE['lca_consent'] = 'granted';
$caps['manage_woocommerce'] = true;
check(submitOrder($order,$base)===$base, 'Staff excluded');
$caps = [];
foreach (['via'=>'admin','customer'=>8,'status'=>'failed'] as $field=>$value) {
    $change = clone $order;
    $change->$field = $value;
    check(submitOrder($change,$base)===$base, 'Ineligible ' . $field);
}
foreach (['_folio_parent_order_id'=>11,'_folio_split_from_order_id'=>11,'_lca_consent'=>''] as $field=>$value) {
    $change = clone $order;
    $change->meta[$field] = $value;
    check(submitOrder($change,$base)===$base, 'Ineligible ' . $field);
}
$failed = ['result'=>'failure','messages'=>'private'];
check(submitOrder($order,$failed)===$failed && !$wc->session->get($pending), 'No event on gateway failure');
captureOrder($order);
check(Lavka_Order_Events::success($base,51)===$base, 'Result ID must match');
$_COOKIE['lca_consent'] = 'denied';
check(Lavka_Order_Events::success($base,50)===$base, 'Revocation before response');
$_COOKIE['lca_consent'] = 'granted_v2';
captureOrder($order);
$order->status = 'pc-draft'; // Folio changed the order after capture.
$order->meta['_folio_child_order_ids'] = [51];
$orders[51] = $part = new WC_Order(51);
$part->customer = 5;
$part->meta['_folio_parent_order_id'] = 50;
$result = Lavka_Order_Events::success($base,50);
check($result['redirect']===$base['redirect'] && $result['result']==='success', 'No change to the account redirect');
$purchase = $result['lca_purchase'];
check($purchase['transaction_id']==='woo-50' && $purchase['value']===40.0 && count($purchase['items'])===1, 'Original saved lines before split');
check($purchase['payment_state']==='unconfirmed' && $purchase['items'][0]['price']===20.0, 'Order is not payment');
check(!str_contains(json_encode($purchase),'private') && !str_contains(json_encode($purchase),'redirect'), 'Only ecommerce fields');
check(Lavka_Order_Events::success($base,50)===$base, 'One hand-off');
check(!str_contains(json_encode($wc->session->get($pending)),'SKU'), 'No items in the recovery reference');
$recover = Lavka_Order_Events::collect();
check(count($recover['events'])===1 && $recover['events'][0]['params']['transaction_id']==='woo-50' && !$recover['waiting'], 'Account redirect fallback');
check(Lavka_Order_Events::collect()['events']===[], 'Recovery consumed once');

$card = $orders[60] = new WC_Order(60);
$card->customer = 5;
$card->meta['_lca_consent'] = 'granted';
$card->method = 'wayforpay';
$card->status = 'pending';
$cardResult = submitOrder($card, ['result'=>'success','order_id'=>60,'redirect'=>'https://bank.invalid/?ref=private']);
$first = Lavka_Order_Events::collect();
check($first['waiting'] && array_column($first['events'],'name')===['purchase'], 'Waiting for signed approval');
$card->status = 'processing';
$card->paid = true;
$card->transaction = 'private-reference';
$card->meta['_lca_payment_confirmed_at'] = 'old';
check(!Lavka_Order_Events::collect()['events'], 'Processing, date and legacy hook do not confirm payment');
$card->meta['_pc_wfp_verified'] = ['reference'=>'private-reference','currency'=>'UAH','amount_cents'=>5000];
$late = Lavka_Order_Events::collect();
check(!$late['waiting'] && array_column($late['events'],'name')===['payment_confirmed'], 'Late payment alone');
check($late['events'][0]['params']['transaction_id']==='woo-60' && !str_contains(json_encode($late),'private'), 'Same root, no payment reference');
check(!Lavka_Order_Events::collect()['events'], 'Duplicate payment poll');
$early = Lavka_Order_Events::for_order($card);
check(array_column($early,'name')===['purchase','payment_confirmed'], 'Approval before return');
$card->method = 'cod';
check(Lavka_Order_Events::paid_cents($card)===0, 'COD is never an approved WayForPay operation');
$card->method = 'wayforpay';
captureOrder($card);
check(Lavka_Order_Events::free('/success/',$card)==='/success/', 'Free redirect is unchanged');
$fixture_user = 8;
check(!Lavka_Order_Events::collect()['events'], 'Different account cannot recover order');
$fixture_user = 5;
submitOrder($card,$cardResult);
$wc->session->data[$pending][60]['time'] = time() - 1801;
check(!Lavka_Order_Events::collect()['events'], 'Expired recovery');
submitOrder($card,$cardResult);
$_COOKIE['lca_consent'] = 'denied';
check(!Lavka_Order_Events::collect()['events'] && !$wc->session->get($pending), 'Revoked session dropped');
// The initial hand-off reuses the already-loaded products, even for long lists.
class BulkLine extends Line {
    function get_quantity() { return 300; }
    function get_total() { return 100; }
    function get_product() { throw new RuntimeException('Unexpected product load'); }
}
class BulkOrder extends WC_Order {
    function get_items() { return array_fill(0, 201, new BulkLine()); }
}
$_COOKIE['lca_consent'] = 'granted_v2';
$big = new BulkOrder(99);
$big->customer = 5;
$big->meta['_lca_consent']='granted';
$large = submitOrder($big,['result'=>'success','order_id'=>99]);
check(count($large['lca_purchase']['items'])===200 && $large['lca_purchase']['items_truncated'], 'Item limit and no per-line loads');
check($large['lca_purchase']['value']===20100.0, 'Saved line totals across all products without rounded unit price drift');
if (in_array('--json', $argv, true)) {
    echo json_encode(compact('result','recover','cardResult','first','late','early'),JSON_THROW_ON_ERROR);
} else {
    echo "PASS: $n checkout hand-off, consent, Folio, payment and recovery assertions\n";
}
