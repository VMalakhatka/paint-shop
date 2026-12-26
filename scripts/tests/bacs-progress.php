<?php
/** WP_ROOT=/path/to/local/wordpress php scripts/tests/bacs-progress.php. Uses the mail suite's offline orders. */
namespace PaintCore\PCOE {
    class CustomerApproval {
        public static function has_payment_review($order) { return !empty($order->meta['review']); }
        public static function pending_order_url($order) { return $order->get_meta('review') === 'pending' ? '/confirm/' : ''; }
    }
}
namespace {
if (PHP_SAPI !== 'cli') exit;
ob_start();
require __DIR__ . '/bacs-mail-woo.php';
$boot = ob_get_clean();
if (!isset($orders[2])) { echo $boot; return; }
$checks = 0;
define('WPMU_PLUGIN_URL', 'https://example.invalid');
function esc_html__($s, $d) { return esc_html(__($s, $d)); }
function esc_attr__($s, $d) { return esc_html__($s, $d); }
function esc_attr($s) { return esc_html($s); }
function wp_kses_post($s) { return $s; }
function wp_enqueue_style(...$args) {}
function wp_enqueue_script(...$args) {}
function get_current_user_id() { return $GLOBALS['viewer']; }
function is_wc_endpoint_url($slug) { return $slug === $GLOBALS['endpoint']; }
function is_account_page() { return true; }
function current_user_can($permission) { return false; }
function is_admin() { return false; }
function pc_wholesale_customer_can_access() { return !empty($GLOBALS['wholesale']); }
function capture($fn) { ob_start(); $fn(); return ob_get_clean(); }
function actions($order) { return apply_filters('woocommerce_my_account_my_orders_actions', ['view' => ['url'=>'/view/']], $order); }
function fixture($id, $total, $parts) {
    $parent = wc_get_order($id);
    unset($parent->meta['_pc_bacs_basis']);
    $parent->total = $total;
    pc_folio_bacs_capture($parent);
    foreach ($parts as $index => $amount) {
        $parent->meta['_folio_documents_result']['documents'][$index]['items'] = [['amount' => $amount]];
        if ($id === 2) wc_get_order($index + 11)->total = $amount;
    }
    return $parent;
}
$single = fixture(1, '120.25', ['120.25']);
$main = fixture(2, '2937.00', ['1961.00','976.00']);
$part = $orders[11];
$viewer = 5;
$endpoint = 'orders';

if (($argv[1] ?? '') === '--render') {
    $locale_map = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $mode = $argv[2];
    $target = $mode === 'part' ? $part : $main;
    if ($mode === 'approval') $target->meta['review'] = 'pending';
    if ($mode === 'legacy') unset($target->meta['_pc_bacs_basis']);
    if ($mode === 'processing') $target->status = 'processing';
    if ($mode === 'refund') $target->refund = 1;
    $endpoint = $mode === 'orders' ? 'orders' : 'view-order';
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><style>';
    echo 'body{font:16px/1.48 Arial,sans-serif;color:#302720;padding:12px;margin:0 auto;max-width:780px}.button{display:inline-block;padding:12px 14px;background:#763625;color:white;border-radius:6px;text-decoration:none}.bacs_details{list-style:none}';
    readfile($mu . '/pc-folio-customer-balance/assets/bacs-qr.css');
    echo '</style>';
    do_action('wp_head');
    echo '<main class="woocommerce">';
    if ($endpoint === 'orders') {
        $_GET['folio_checkout_order'] = 2;
        do_action('woocommerce_before_account_orders');
    } else {
        do_action('woocommerce_view_order', $target->id);
    }
    echo '</main><script>';
    readfile($mu . '/pc-folio-customer-balance/assets/third-party/qrcodegen.js');
    echo '</script><script>';
    readfile($mu . '/pc-folio-customer-balance/assets/bacs-qr.js');
    echo '</script>';
    exit;
}

foreach ([$single, $main] as $order) {
    check(pc_folio_bacs_stage($order) === 'pay', 'Ready for one transfer');
    check(!str_contains($order->meta['_pc_bacs_basis'], $iban), 'No stored bank details');
    check(actions($order)['pc-order-next']['url'] === $order->get_view_order_url().'#pc-bank-transfer', 'Account action opens details');
    check(str_contains(pc_folio_bacs_qr_order($order)['purpose'], $order->get_order_number()), 'Use main number');
    foreach (['refund'=>0.01, 'paid'=>10, 'transaction'=>'existing', 'total'=>'21.00'] as $field=>$value) {
        $copy=clone $order; $copy->$field=$value;
        check(!isset(actions($copy)['pc-order-next']) && !pc_folio_bacs_qr_order($copy), 'No second transfer for '.$field);
    }
    foreach (['cancelled','failed','refunded','pc-draft','completed','processing'] as $status) {
        $copy=clone $order; $copy->status=$status;
        check(!isset(actions($copy)['pc-order-next']) && !pc_folio_bacs_qr_order($copy), 'Terminal or ambiguous '.$status);
    }
    foreach (['running','waiting_payment','error'] as $state) {
        $copy=clone $order; $copy->meta['_folio_auto_status']=$state;
        check(pc_folio_bacs_stage($copy)==='review', 'Uncertain document state '.$state);
    }
    $copy=clone $order; unset($copy->meta['_pc_bacs_basis']);
    check(pc_folio_bacs_stage($copy)==='review', 'No historical unsolicited payment');
    $html=capture(static fn()=>pc_folio_bacs_email_instructions($copy,false));
    check(!str_contains($html,$iban) && str_contains($html,'manager'), 'Review notice only in email');
    $copy=clone $order; $copy->meta['_folio_documents_result']['documents'][0]['items'][0]['amount']='0.01';
    check(pc_folio_bacs_stage($copy)==='review', 'Saved lines must agree');
    $copy=clone $order; $copy->meta['review']='pending';
    check(actions($copy)['pc-order-next']['url']==='/confirm/' && !pc_folio_bacs_qr_order($copy), 'Confirmation precedes transfer');
    $copy->meta['review']='confirmed';
    check(!isset(actions($copy)['pc-order-next']), 'Confirmed custom terms do not authorize a transfer');
}
check($part->get_date_paid() && pc_folio_bacs_stage($part)==='part' && actions($part)['pc-main-order']['url']===$main->get_view_order_url(), 'Warehouse link only');
foreach (['owner'=>99,'parent'=>41,'refund'=>1,'total'=>'1960.99','status'=>'cancelled','method'=>'cod'] as $k=>$v) {
    $before=$part->$k; $part->$k=$v;
    check(pc_folio_bacs_stage($main)==='review', 'Block mismatched child '.$k);
    $part->$k=$before;
}
foreach (['_folio_split_document_kind'=>'missing_stock','_folio_document_id'=>12,'review'=>'pending'] as $key=>$v) {
    $before=$part->meta; $part->meta[$key]=$v;
    check(pc_folio_bacs_stage($main)==='review', 'Child needs review '.$key);
    $part->meta=$before;
}
$wholesale = true;
$part->meta['review']='pending';
check(actions($main)['pc-order-next']['url']==='/confirm/' && !pc_folio_bacs_qr_order($main), 'Warehouse review instead of main transfer');
unset($part->meta['review']);
$wholesale = false;
$single->shipping = '0.25';
$single->meta['_folio_documents_result']['documents'][0]['items'][0]['amount'] = '120.00';
check(pc_folio_bacs_stage($single) === 'pay', 'Shipping is charged once and is not part of the Folio product lines');
$copy=clone $main; $copy->meta['_folio_documents_result']['documents'][1]['document_id']=11;
check(pc_folio_bacs_stage($copy)==='review', 'Duplicate documents blocked');
foreach ([0,27] as $viewer) {
    check(!isset(actions($main)['pc-order-next']) && !pc_folio_bacs_parent($part), 'No other account can resume');
    check(capture(static fn()=>do_action('woocommerce_view_order',2))==='', 'No foreign order details');
}
$viewer=5;
$replacement=$account; $replacement['account_name']='New bank fixture';
$replacement['pc_folio_confirmed_hash']=pc_folio_bacs_confirmation_hash($replacement);
$options['woocommerce_bacs_accounts']=[$replacement];
check(pc_folio_bacs_stage($main)==='review', 'Even a newly verified different recipient is blocked');
$options['woocommerce_bacs_accounts']=[$account];
$endpoint='view-order';
check(!isset(actions($main)['pc-order-next']), 'No redundant action inside the detail table');
$html=capture(static fn()=>do_action('woocommerce_view_order',2));
check(substr_count($html,'aria-current="step"')===1 && substr_count($html,$iban)===1 && substr_count($html,'data-payment-qr=')===1, 'One protected panel');
check(strpos($html,'2937.00')<strpos($html,$iban) && !str_contains($html,'1961.00'), 'Total above bank details');
$draft=clone $main; $draft->status='pc-draft';
pc_folio_bacs_dispatch($draft);
check(apply_filters('woocommerce_order_needs_payment',false,$draft), 'A just-split order cannot be treated as free');
check(!apply_filters('woocommerce_order_needs_payment',false,$main), 'No dispatch override after on-hold');
check(!apply_filters('woocommerce_order_needs_payment',false,$part), 'No override for warehouse children');
echo "PASS $checks BACS progress checks\n";
}
