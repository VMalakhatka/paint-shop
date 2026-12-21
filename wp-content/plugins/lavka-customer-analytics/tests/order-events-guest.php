<?php
/** Classic checkout, real guest association hook with all external actions stubbed. */
if (PHP_SAPI !== 'cli') exit;
ob_start();
require __DIR__ . '/model.php';
ob_end_clean();
function wp_salt($name) { return 'fixture-' . $name; }
function sanitize_email($input) { return $input; }
function is_email($input) { return true; }
function email_exists($value) { return $GLOBALS['existing'] ? 71 : 0; }
function pc_guest_customer_create_from_order($order) { return 73; }
function pc_guest_customer_assign_default_folio_client($id) {}
function pc_guest_customer_sync_user_meta_from_order($id, $order) {}
function pc_guest_customer_send_new_account_email($id) { return false; }
require dirname(__DIR__, 3) . '/mu-plugins/pc-guest-customer-register.php';
class GuestSession extends Session {
    public string $guest = 'private-guest';
    function get_customer_id() { return $this->guest; }
}
class GuestOrder extends WC_Order {
    public string $key = 'private-key';
    function get_order_key() { return $this->key; }
    function get_billing_email() { return 'fixture@example.invalid'; }
    function set_customer_id($id) { $this->customer = $id; }
    function add_order_note($value) {}
    function save() {}
}
function guest_checkout(bool $attach=true, string $sessionId='t_private-guest'): GuestOrder {
    global $wc, $orders, $fixture_user, $caps;
    $caps = [];
    $fixture_user = 0;
    $wc->session = new GuestSession;
    $wc->session->guest = $sessionId;
    $wc->cart->row = ['data'=>new WC_Product(),'quantity'=>2];
    $_COOKIE['lca_consent'] = 'granted_v2';
    $_REQUEST = ['wc-ajax'=>'checkout'];
    $_POST = [];
    $order = $orders[10] = new GuestOrder(10);
    $order->status = 'pending';
    $order->method = 'wayforpay';
    Lavka_Customer_Analytics::snapshot($order);
    Lavka_Order_Events::capture(10, [], $order);
    if ($attach) pc_guest_customer_attach_order(10);
    return $order;
}
function guest_success() {
    return Lavka_Order_Events::success(['result'=>'success','order_id'=>10,'redirect'=>'https://bank.invalid/'], 10);
}
function guest_read($name, $retry=false) {
    $_POST = ['batch'=>str_repeat($name, 32),'retry'=>$retry ? '1' : '0'];
    return Lavka_Event_Delivery::read();
}
function approved($order) {
    $order->paid = true;
    $order->status = 'processing';
    $order->transaction = 'private-bank';
    $order->meta['_pc_wfp_verified'] = ['reference'=>'private-bank','currency'=>'UAH','amount_cents'=>5000];
}
function event_names($result) { return array_column($result['events'], 'name'); }

$ajax = true;
$admin = false;
$fixture_roles = [];
$pending = Lavka_Order_Events::PENDING;
$n = 0;
foreach ([true, false] as $existing) {
    $order = guest_checkout();
    check($order->customer === ($existing ? 71 : 73) && get_current_user_id() === 0, 'Association does not sign in');
    $result = guest_success();
    check(($result['lca_purchase']['transaction_id'] ?? '') === 'woo-10', 'Original purchase available before bank');
    $_GET['key'] = $order->key;
    check(!Lavka_Customer_Analytics::receipt_events(), 'No inline account data for the linked guest');
    $first = guest_read('a');
    check(event_names($first) === ['purchase'] && $first['waiting'], 'Recovery limited to the original guest session');
    $waiting = guest_read('b');
    check(!event_names($waiting) && $waiting['waiting'], 'Another read before the signed callback');
    approved($order);
    check(event_names(guest_read('a', true)) === ['purchase'], 'Retry never consumes a newly confirmed payment');
    $paid = guest_read('c');
    check(event_names($paid) === ['payment_confirmed'] && !$paid['waiting'] && $paid['events'][0]['params']['value'] == 50,
        'Same root, signed amount rather than cart value');
    check(!event_names(guest_read('d')), 'No second purchase or payment');
    check(!preg_match('/guest_proof|private-|example.invalid|customer_id|order_key/', json_encode([$result,$first,$waiting,$paid])), 'Safe browser data');
    check(!preg_match('/private-|example.invalid|SKU/', json_encode($wc->session->data)), 'No raw order key, session identity or lines in recovery');
}

$order = guest_checkout(false);
guest_success();
approved($order);
check(event_names(guest_read('a')) === ['purchase','payment_confirmed'], 'Ordinary unlinked guest, approval before return');
$order = guest_checkout();
guest_success();
$wc->session->guest = 'clone';
check(!event_names(guest_read('a')), 'Copied session does not inherit the linked order');
$order = guest_checkout();
guest_success();
guest_read('a');
$wc->session->guest = 'other';
check(!event_names(guest_read('a', true)), 'Copied batch cannot replay a linked purchase');

foreach (['owner','association','marker','key','session','order','proof','account','expiry','denied','staff','cancelled'] as $fault) {
    $order = guest_checkout();
    guest_success();
    approved($order);
    switch ($fault) {
        case 'owner': $order->customer = $order->meta['_pc_guest_customer_user_id'] = 999; break;
        case 'association': $order->meta['_pc_guest_customer_user_id'] = 998; break;
        case 'marker': unset($order->meta['_pc_guest_customer_register_status']); break;
        case 'key': $order->key = 'changed'; break;
        case 'session': $wc->session->guest = ''; break;
        case 'order': $orders[10] = clone $order; $orders[10]->id = 65; break;
        case 'proof': unset($wc->session->data[$pending][10]['guest_proof']); break;
        case 'account': $fixture_user = $order->customer; break;
        case 'expiry': $wc->session->data[$pending][10]['time'] = time() - 1801; break;
        case 'denied': $_COOKIE['lca_consent'] = 'denied'; break;
        case 'staff': $caps['manage_woocommerce'] = true; break;
        case 'cancelled': $order->status = 'cancelled'; break;
    }
    $blocked = Lavka_Order_Events::collect();
    check(!$blocked['events'] && !$blocked['waiting'] && !$wc->session->get($pending), 'Block ' . $fault);
}
$order = guest_checkout();
$wc->session->guest = 'changed-before-success';
guest_success();
check(!$wc->session->get($pending), 'Changed session between capture and payment redirect');
foreach (['', '0', '71'] as $invalidSession) {
    guest_checkout(true, $invalidSession);
    guest_success();
    check(!$wc->session->get($pending), 'No shared or logged-in identifier as a guest proof');
}
$order = guest_checkout();
$_COOKIE['lca_consent'] = 'denied';
check(!isset(guest_success()['lca_purchase']) && !$wc->session->get($pending), 'Withdrawal before acceptance');
$order = guest_checkout();
$fixture_user = 83;
check(!isset(guest_success()['lca_purchase']) && !$wc->session->get($pending), 'Changed account during checkout');

foreach ([false,true] as $valid) {
    $order = guest_checkout();
    guest_success();
    guest_read('a');
    approved($order);
    $order->status = 'pc-draft';
    $order->meta['_folio_child_order_ids'] = [11];
    $orders[11] = $child = new WC_Order(11);
    $child->customer = $valid ? $order->customer : 999;
    $child->meta['_folio_parent_order_id'] = 10;
    check(event_names(guest_read('b')) === ($valid ? ['payment_confirmed'] : []), 'Late confirmation revalidates the split');
}
if (in_array('--json', $argv, true)) {
    echo json_encode(compact('first','waiting','paid'), JSON_THROW_ON_ERROR);
} else echo "PASS: $n guest association, session recovery and late payment assertions\n";
