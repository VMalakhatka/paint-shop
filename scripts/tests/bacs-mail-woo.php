<?php
/**
 * WP_ROOT=/path/to/local/wordpress php scripts/tests/bacs-mail-woo.php
 * Loads WordPress hooks, Woo's BACS process_payment(), transactional dispatch,
 * deferred queue and real customer email triggers. Synthetic storage, cart,
 * scheduler and mail transport only. No wp-load, network, wp_mail or database.
 */
namespace Automattic\WooCommerce\Utilities {
    class FeaturesUtil {
        public static function feature_is_enabled($name) {
            return $name === 'deferred_transactional_emails' && $GLOBALS['defer'];
        }
    }
}
namespace {
if (PHP_SAPI !== 'cli') exit;
$root = rtrim(getenv('WP_ROOT') ?: dirname(__DIR__, 2), '/');
$woo = $root . '/wp-content/plugins/woocommerce';
if (!is_file($root . '/wp-includes/plugin.php') || !is_file($woo . '/includes/class-wc-emails.php')) {
    if (getenv('WP_ROOT')) throw new RuntimeException('Invalid WP_ROOT');
    echo "SKIP Set WP_ROOT to the local WordPress directory with WooCommerce.\n";
    return;
}
define('ABSPATH', __DIR__ . '/');
define('DB_NAME', 'fixture');
define('MINUTE_IN_SECONDS', 60);
require $root . '/wp-includes/plugin.php';
require $woo . '/includes/class-wc-emails.php';
require $woo . '/src/Internal/Email/DeferredEmailQueue.php';
require $woo . '/src/Enums/OrderStatus.php';
class WC_Payment_Gateway {
    function get_return_url($order) { return 'https://example.invalid'; }
}
require $woo . '/includes/gateways/bacs/class-wc-gateway-bacs.php';

class WC_Email {
    public $id, $recipient, $placeholders, $title, $email_group, $customer_email, $template_html,
        $template_plain, $description, $object, $email_improvements_enabled = false, $block_email_editor_enabled = false;
    function __construct() {}
    function setup_locale() {}
    function restore_locale() {}
    // Replace the transport and render only the order-table extension point.
    function send_notification() {
        if (!apply_filters('woocommerce_email_enabled_' . $this->id, true, $this->object, $this)) return;
        $rendered = [];
        foreach ([false, true] as $plain) {
            ob_start();
            do_action('woocommerce_email_before_order_table', $this->object, false, $plain, $this);
            $rendered[] = ob_get_clean();
        }
        $GLOBALS['captured'][] = [$this->object->id, $this->id, $rendered];
    }
}
function wc_format_datetime(...$args) { return 'date'; }
function __($s, $domain = '') { return $GLOBALS['locale_map'][$s] ?? $s; }
function wp_strip_all_tags($s) { return strip_tags($s); }
function esc_html($s) { return htmlspecialchars($s); }
function esc_url($s) { return $s; }
function esc_url_raw($s) { return $s; }
function wp_json_encode($v) { return json_encode($v); }
function wp_salt($k) { return 'synthetic'; }
function get_option($k, $d = false) { return $GLOBALS['options'][$k] ?? $d; }
function add_shortcode(...$args) {}
function get_theme_mod(...$args) { return 0; }
function absint($v) { return abs((int) $v); }
class WP_Error { function __construct(...$args) {} }
function is_wp_error($v) { return $v instanceof WP_Error; }
function wc_get_order($id) { return $GLOBALS['orders'][$id] ?? null; }
class WC_Order {
    public $parent = 0, $via = 'checkout', $total = '100.00', $status = 'pending', $meta = [];
    function __construct(public int $id) {}
    function get_id() { return $this->id; }
    function get_parent_id() { return $this->parent; }
    public $owner = 5, $refund = 0, $paid, $transaction = '', $shipping = '0', $method = 'bacs';
    function get_customer_id() { return $this->owner; }
    function get_shipping_total() { return $this->shipping; }
    function get_total_tax() { return '0'; }
    function get_total_fees() { return 0; }
    function get_payment_method() { return $this->method; }
    function get_currency() { return 'UAH'; }
    function get_status() { return $this->status; }
    function get_created_via() { return $this->via; }
    function get_total() { return $this->total; }
    function get_transaction_id() { return $this->transaction; }
    function get_order_number() { return 'E' . $this->id; }
    function get_date_paid() { return $this->status === 'processing' ? 1 : $this->paid; }
    function get_date_created() { return 1; }
    function get_total_refunded() { return $this->refund; }
    function is_paid() { return $this->status === 'processing'; }
    function get_billing_email() { return 'test@example.invalid'; }
    function get_meta($k, ...$rest) { return $this->meta[$k] ?? ''; }
    function update_meta_data($k, $v) { $this->meta[$k] = $v; }
    function delete_meta_data($k) { unset($this->meta[$k]); }
    function save_meta_data() {}
    function read_meta_data($force) {}
    function save() {}
    function add_order_note(...$args) {}
    function get_data_store() { return new class { function read($order) {} }; }
    function get_formatted_order_total() { return $this->total . ' UAH'; }
    function get_view_order_url() { return 'https://example.invalid/my-account/view-order/' . $this->id; }
    function has_status($s) { return in_array($this->status, (array) $s, true); }
    function update_status($s, ...$args) {
        $prev = $this->status;
        $this->status = $s;
        do_action('woocommerce_order_status_' . $s, $this->id, $this);
        do_action('woocommerce_order_status_' . $prev . '_to_' . $s, $this->id, $this);
    }
}
$wpdb = new class {
    public $prefix = 'test_';
    function prepare($sql, ...$args) { return $sql; }
    function get_var($sql) { return '1'; }
};
$wc = new class {
    public $cart, $jobs = [], $queue;
    function mailer() { return WC_Emails::instance(); }
    function payment_gateways() { return $this->cart; }
    function shipping() {}
    function queue() { return $this; }
    function add($hook, $args, $group) { $this->jobs[] = [$hook, $args]; }
    function get($key) { return $this->queue; }
    function call_function($name, $arg) { return $name($arg); }
};
$wc->cart = new class { function empty_cart() {} function payment_gateways() { return []; } };
$wc->queue = new \Automattic\WooCommerce\Internal\Email\DeferredEmailQueue();
$wc->queue->init();
function WC() { return $GLOBALS['wc']; }
function wc_get_container() { return WC(); }
class FixtureWCEmails extends WC_Emails {
    public static function init_fixture() {
        self::$instance = (new ReflectionClass(WC_Emails::class))->newInstanceWithoutConstructor();
    }
}
FixtureWCEmails::init_fixture();
$wc->mailer()->emails['WC_Email_Customer_On_Hold_Order'] = include $woo . '/includes/emails/class-wc-email-customer-on-hold-order.php';
$wc->mailer()->emails['WC_Email_Customer_Processing_Order'] = include $woo . '/includes/emails/class-wc-email-customer-processing-order.php';
$gateway = (new ReflectionClass(WC_Gateway_BACS::class))->newInstanceWithoutConstructor();
$mu = dirname(__DIR__, 2) . '/wp-content/mu-plugins';
require $mu . '/pc-folio-order-link.php';
require $mu . '/pc-folio-customer-balance/inc/customer-invoice.php';
// Generate a synthetic all-zero account valid only for the offline renderer.
$body = str_repeat('0', 25);
$rem = 0;
foreach (str_split($body . '301000') as $digit) $rem = ($rem * 10 + (int) $digit) % 97;
$iban = 'UA' . str_pad((string) (98 - $rem), 2, '0', STR_PAD_LEFT) . $body;
$account = ['account_name' => 'Fixture', 'tax_id' => '0000000000', 'iban' => $iban, 'bank_name' => 'Fixture bank'];
$account['pc_folio_confirmed_hash'] = pc_folio_bacs_confirmation_hash($account);
$options = ['woocommerce_bacs_accounts' => [$account]];
$checks = 0;
function check($ok, $label) {
    if (!$ok) throw new RuntimeException($label);
    ++$GLOBALS['checks'];
}

// Replace only the Folio transport and warehouse writes with a fixed result.
remove_action('woocommerce_checkout_order_processed', 'pc_folio_auto_process_checkout_order', 90);
remove_action('woocommerce_order_status_processing', 'pc_folio_auto_process_checkout_order', 90);
add_action('woocommerce_checkout_order_processed', static function ($id) {
    $order = wc_get_order($id);
    $order->meta['_folio_auto_status'] = 'running';
    $docs = [['document_id' => 11, 'document_type' => 'account']];
    if ($id === 2) {
        $docs[] = ['document_id' => 12, 'document_type' => 'account'];
        foreach ([11, 12] as $cid) {
            $child = $GLOBALS['orders'][$cid] = new WC_Order($cid);
            $child->parent = $id;
            $child->via = 'pc-folio-split';
            $child->total = '50.00';
            $child->meta = ['_folio_split_from_order_id' => $id, '_folio_document_id' => $cid, '_folio_split_document_kind' => 'account'];
            $child->update_status('processing');
        }
        $order->meta['_folio_split_status'] = 'split_created';
        $order->meta['_folio_child_order_ids'] = [11, 12];
        $order->update_status('pc-draft');
    }
    $order->meta['_folio_documents_result'] = ['ok' => true, 'documents' => $docs];
    if ($id === 1) {
        $order->meta['_folio_split_status'] = 'ready';
        $result = pc_folio_apply_saved_response_to_order($order);
        check($result['ok'] && $order->status === 'pending', 'Single BACS must wait for the real gateway before changing status');
    }
    $order->meta['_folio_auto_status'] = 'success';
}, 90);

foreach ([false, true] as $defer) {
    $captured = $orders = [];
    WC_Emails::init_transactional_emails();
    $handler = [WC_Emails::class, $defer ? 'queue_transactional_email' : 'send_transactional_email'];
    check(has_action('pc_folio_bacs_split_checkout', $handler) === 10, 'Woo registered the transaction event');
    foreach ([1, 2] as $id) {
        $order = $orders[$id] = new WC_Order($id);
        do_action('woocommerce_checkout_create_order', $order);
        do_action('woocommerce_checkout_order_processed', $id, [], $order);
        $gateway->process_payment($id);
        check(pc_folio_bacs_stage($order) === 'pay', 'BACS details are safe after a matching reservation');
    }
    if ($defer) {
        check(!$captured, 'Deferred queue has not delivered prematurely');
        $wc->queue->dispatch();
        foreach ($wc->jobs as [$hook, $args]) do_action($hook, ...$args);
    }
    check(array_column($captured, 0) === [1, 2], 'One receipt per purchase, none per warehouse');
    foreach ($captured as [$id, $type, $messages]) {
        check($type === 'customer_on_hold_order', 'Native on-hold template for each parent');
        foreach ($messages as $message) {
            check(substr_count($message, $iban) === 1, 'Exactly one recipient block');
            check(substr_count($message, 'view-order/' . $id) === 1, 'One direct order link');
            check(substr_count($message, 'One transfer') === ($id === 2 ? 1 : 0), 'Combined amount only on split orders');
        }
    }
    foreach (['woocommerce_order_status_pending_to_processing', 'woocommerce_order_status_pending_to_on-hold', 'pc_folio_bacs_split_checkout'] as $hook) {
        remove_action($hook, $handler);
    }
}
echo "PASS $checks Woo BACS dispatch and payment instruction checks\n";
}
