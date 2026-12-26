<?php
/** Offline BACS mail orchestration. No DB, network, wp_mail or payment gateway. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__ . '/');
if (!function_exists('add_action')) {
    function add_action($name, $fn, $priority = 10, $n = 1) { $GLOBALS['hooks'][$name][] = $fn; }
    function add_filter(...$args) { add_action(...$args); }
    function apply_filters($name, $value, ...$args) {
        foreach ($GLOBALS['hooks'][$name] ?? [] as $fn) $value = $fn($value, ...$args);
        return $value;
    }
    function do_action($name, ...$args) {
        $GLOBALS['stack'][] = $name;
        try { foreach ($GLOBALS['hooks'][$name] ?? [] as $fn) $fn(...$args); }
        finally { array_pop($GLOBALS['stack']); }
    }
    function doing_action($name) { return in_array($name, $GLOBALS['stack'] ?? [], true); }
}
function __($s, $domain) { return $s; }
function esc_html($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function wp_strip_all_tags($s) { return strip_tags($s); }
function pc_folio_bacs_stage($order) { return $order->stage; }
function wc_get_order($id) { return isset($GLOBALS['orders'][$id]) ? clone $GLOBALS['orders'][$id] : null; }
function pc_folio_fresh_order($id) { return wc_get_order($id); }
function pc_folio_order_locked($id, $callback) { return empty($GLOBALS['busy']) ? $callback() : ['ok' => false]; }
function WC() { return $GLOBALS['mailer']; }

class WC_Order {
    public $via = 'checkout', $method = 'bacs', $status = 'on-hold', $customer = 8, $parent = 0;
    public $paid = false, $refunded = 0, $stage = 'pay', $number = 'TEST-1';
    public $meta = ['_folio_auto_status' => 'success', '_folio_split_status' => 'split_created', '_folio_child_order_ids' => [2,3]];
    public function __construct(public int $id) {}
    public function get_id() { return $this->id; }
    public function get_parent_id() { return $this->parent; }
    public function get_customer_id() { return $this->customer; }
    public function get_payment_method() { return $this->method; }
    public function get_created_via() { return $this->via; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function save_meta_data() { if (empty($GLOBALS['failed_save'])) $GLOBALS['orders'][$this->id]->meta = $this->meta; }
    public function read_meta_data($force) { $this->meta = $GLOBALS['orders'][$this->id]->meta; }
    public function get_order_number() { return $this->number; }
    public function get_formatted_order_total() { return '<b>125.50&nbsp;UAH</b>'; }
    public function has_status($status) { return $status === $this->status; }
    public function is_paid() { return $this->paid; }
    public function get_date_paid() { return null; }
    public function get_total_refunded() { return $this->refunded; }
    public function get_billing_email() { return 'recipient@example.invalid'; }
}
$mailer = new class {
    public $id = 'customer_on_hold_order', $sent = [];
    public function mailer() { return $this; }
    public function get_emails() { return ['WC_Email_Customer_On_Hold_Order' => $this]; }
    public function trigger($id, $order) {
        if (apply_filters('woocommerce_email_enabled_' . $this->id, true, $order)) $this->sent[] = $id;
    }
};
require dirname(__DIR__, 2) . '/wp-content/mu-plugins/pc-folio-order-link/bacs-mail.php';
$count = 0;
function check($ok, $label) {
    if (!$ok) throw new RuntimeException($label);
    ++$GLOBALS['count'];
}
function summary($order, $admin = false, $plain = false, $type = 'customer_on_hold_order') {
    ob_start();
    do_action('woocommerce_email_before_order_table', $order, $admin, $plain, (object) ['id' => $type]);
    return ob_get_clean();
}

$events = apply_filters('woocommerce_email_actions', ['keep_me']);
check($events === ['keep_me', 'pc_folio_bacs_split_checkout'], 'Register only the new transaction event');
$queue = [];
add_action($events[1], static function ($id) use (&$queue) { $queue[] = $id; });
$parent = $orders[1] = new WC_Order(1);
$child = new WC_Order(2);
$child->parent = 1;
$child->via = 'pc-folio-split';
$child->meta = ['_folio_split_from_order_id' => 1];

foreach (['processing' => 'customer_processing_order', 'on-hold' => 'customer_on_hold_order'] as $status => $type) {
    $event = "woocommerce_order_status_pending_to_{$status}_notification";
    $filter = "woocommerce_email_enabled_$type";
    add_action($event, static function ($order) use ($filter) {
        $GLOBALS['allow'] = apply_filters($filter, true, $order);
    });
    foreach (['running', 'success'] as $auto) {
        $parent->meta['_folio_auto_status'] = $auto;
        do_action($event, $child);
        check(!$allow, "$status initial child receipt suppressed in $auto");
    }
    check(apply_filters($filter, true, $child), 'Other notification contexts unchanged');
    check(!apply_filters($filter, false, $parent), 'Disabled Woo notification stays disabled');
    check(apply_filters('woocommerce_email_enabled_new_order', true, $child), 'Admin notification unchanged');
    foreach (['method' => 'cod', 'via' => 'admin', 'customer' => 99, 'parent' => 4] as $field => $value) {
        $other = clone $child; $other->$field = $value;
        do_action($event, $other);
        check($allow, "Unrelated $field order unaffected");
    }
    $parent->via = 'manager';
    do_action($event, $child);
    check($allow, 'Manager split does not follow checkout mail policy');
    $parent->via = 'checkout';
}
$transition = 'woocommerce_order_status_pc-draft_to_on-hold';
do_action($transition, 1, $parent);
check(!$queue, 'Changing an old draft outside checkout cannot send an email');
do_action('woocommerce_checkout_order_processed', 1);
do_action($transition, 1, $parent);
do_action($transition, 1, $parent);
check($queue === [1], 'Only one deferred event with the parent ID');
$notify = $events[1] . '_notification';
$busy = true;
do_action($notify, 1);
$busy = false;
$failed_save = true;
do_action($notify, 1);
$failed_save = false;
check(!$mailer->sent, 'No send without a lock or persistent claim');
do_action($notify, 1);
do_action($notify, 1);
check($mailer->sent === [1], 'Repeated delivery produces only one purchase notification');
check($parent->status === 'on-hold' && !$parent->paid, 'No payment or status change');
foreach ([true, false] as $plain) {
    $message = summary($parent, false, $plain);
    check(str_contains($message, '#TEST-1') && str_contains($message, '125.50') && str_contains($message, 'Do not pay them separately.'), 'One total and explicit duplicate-payment warning');
    check($plain === ($message === strip_tags($message)), 'Correct plain/HTML output');
}
check(summary($parent, true) === '' && summary($parent, false, false, 'customer_note') === '' && summary($child) === '', 'No transfer request for admin, another notice or child');
$parent->stage = 'review';
check(summary($parent) === '', 'No transfer request for a disputed order');

$store = $orders[4] = new WC_Order(4);
$store->via = 'store-api';
do_action('woocommerce_store_api_checkout_order_processed', $store);
do_action($transition, 4, $store);
check($queue === [1,4], 'Blocks checkout uses the same event');
foreach (['status' => 'cancelled', 'method' => 'wayforpay', 'paid' => true, 'refunded' => 1, 'meta' => []] as $field => $value) {
    $orders[4] = clone $store;
    $orders[4]->$field = $value;
    do_action($notify, 4);
    check($mailer->sent === [1], "Revalidate $field at delivery");
}
$orders[4] = $store;
do_action($notify, 4);
check($mailer->sent === [1,4], 'New purchase has its own receipt');
echo "PASS $count BACS checkout mail checks\n";
