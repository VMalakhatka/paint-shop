<?php
/** Offline account navigation. All Woo, WordPress and Folio reads below are in-memory fixtures. */
use PaintCore\PCOE\CustomerApproval as Approval;
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
require dirname(__DIR__) . '/inc/ApprovalBundle.php';
require dirname(__DIR__) . '/inc/CustomerApproval.php';

function __($s, $domain) { return $s; }
function esc_html__($s, $domain) { return $s; }
function esc_url($s) { return $s; }
function absint($value) { return abs((int) $value); }
function wp_json_encode($value) { return json_encode($value); }
function get_current_user_id() { return $GLOBALS['user']; }
function get_userdata($id) { return (object) ['ID' => $id]; }
function pc_wholesale_customer_can_access($user = null) { return $GLOBALS['allowed']; }
function pc_folio_bacs_managed($order) { return $GLOBALS['managed']; }
function wc_get_page_permalink($page) { return '/account/'; }
function add_query_arg($key, $id, $url) { return "$url?$key=$id"; }
function get_posts($args) {
    $out = [];
    foreach ($args['post_name__in'] as $name) {
        $p = $GLOBALS['posts'][$name] ?? null;
        if ($p && $p->post_type === $args['post_type'] && $p->post_status === $args['post_status']) $out[] = $p;
    }
    return $out;
}
function wc_get_order($id) { return $id === 17 ? $GLOBALS['order'] : null; }
function pc_folio_get_order_documents_result($order) { return ['documents' => $order->docs]; }
function pc_folio_balance_user_context($id, $manager) { return ['short_name' => 'TEST']; }
function is_wp_error($result) { return false; }
function pc_folio_documents_information($doc) { return ''; }
function pc_folio_wholesale_default() { return ['name' => $GLOBALS['recipient']]; }
function pc_folio_invoice_validate_settings($recipient) { return true; }
function pc_folio_documents_fetch_detail($context, $type, $id, $with_products) {
    $GLOBALS['reads']++;
    return ['document' => ['documentType' => $type, 'documentId' => $id, 'accounted' => true,
        'totalAmount' => $GLOBALS['amount'], 'items' => [['price' => 5, 'quantity' => 2, 'amount' => 10]]]];
}
class WC_Order {
    public $owner = 4, $total = '10', $status = 'on-hold', $meta = [], $docs = [];
    public function get_id() { return 17; }
    public function get_order_number() { return 'TEST'; }
    public function get_customer_id() { return $this->owner; }
    public function has_status($statuses) { return in_array($this->status, $statuses, true); }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function get_items() { return [new class {
        public function get_product() { return null; }
        public function get_name() { return 'Sample'; }
        public function get_quantity() { return 2; }
        public function get_total() { return '10'; }
        public function get_total_tax() { return '0'; }
    }]; }
    public function get_total() { return $this->total; }
    public function get_currency() { return 'UAH'; }
    public function get_shipping_total() { return '0'; }
    public function get_total_fees() { return '0'; }
    public function get_address($type) { return []; }
    public function get_customer_note() { return ''; }
}
function fixture($source, $id = 21) {
    $snapshot = Approval::snapshot($source);
    $key = Approval::key($source);
    $data = ['source' => $source, 'snapshot' => $snapshot, 'revision' => Approval::revision($snapshot),
        'status' => 'pending', 'requested_by' => 8];
    $GLOBALS['posts'][$key] = (object) ['ID' => $id, 'post_name' => $key, 'post_type' => Approval::TYPE,
        'post_status' => 'private', 'post_author' => 4, 'post_content' => json_encode($data)];
    return $GLOBALS['posts'][$key];
}
function check($ok, $label) { if (!$ok) throw new RuntimeException($label); $GLOBALS['checks']++; }
$posts = [];
$order = new WC_Order();
$user = 4;
$allowed = true;
$managed = false;
$checks = $reads = 0;
$amount = 10;
$recipient = 'Fixture';
$url = fn() => Approval::pending_order_url($order);
$held = fn() => Approval::has_payment_review($order);
$legacy = static function () use ($order) { ob_start(); Approval::order_link($order); return ob_get_clean(); };
check(!$held() && !$url(), 'Regular checkout is not held for approval');
$source = ['customer_id' => 4, 'order_id' => 17];
$post = fixture($source);
check($held() && $url() === Approval::customer_url(21), 'Exact manager request for current order');
check(str_contains($legacy(), $url()), 'Original link remains available on unmanaged orders');
$managed = true;
check($legacy() === '', 'Managed order shows no duplicate button');
foreach ([0, 9] as $user) check(!$url() && $held(), 'Visitor has no access; background payment guard stays active');
$user = 4;
$allowed = false;
check(!$url(), 'Customer lost wholesale access');
$allowed = true;
$post->post_author = 9;
check(!$url() && $held(), 'Post author mismatch');
$post->post_author = 4;
$stored = json_decode($post->post_content, true);
foreach ([['status' => 'confirmed'], ['status' => 'cancelled'], ['requested_by' => 0],
          ['source' => ['customer_id' => 4, 'order_id' => 88]], ['revision' => 'stale']] as $override) {
    $post->post_content = json_encode(array_replace($stored, $override));
    check(!$url() && $held(), 'No actionable link for an invalid or completed request');
}
$post->post_content = '{';
check(!$url() && $held(), 'Malformed private record blocks payment, not a fatal error');
$post->post_content = json_encode($stored);
$order->total = '12';
check(!$url() && $held(), 'Locally edited order still requires manager review');
$order->total = '10';
$order->status = 'completed';
check(!$url(), 'Closed orders are not actionable');
$order->status = 'processing';
$order->meta['_folio_document_id'] = '32';
check(!$url(), 'Added document invalidates a prior order snapshot');
fixture($source);
$amount = 15;
$reads = 0;
check($url() && $held() && !$reads, 'Order link does not poll the live Folio service');
check(!Approval::pending_order_url($order, true) && $reads === 1, 'Full refresh catches a remote change');
$posts = [];
$order->docs = [['document_id' => '32'], ['documentId' => 31]];
fixture(['customer_id' => 4, 'order_id' => 0, 'document_ids' => '31,32,33']);
check(!$url() && !$held(), 'Do not match a bundle by partial overlap');
$bundle = ['customer_id' => 4, 'order_id' => 0, 'document_ids' => '31,32', 'include_payment' => '1'];
fixture($bundle, 22);
$reads = 0;
check($held() && $url() === Approval::customer_url(22), 'Exact bundle with normalized document order');
$recipient = 'Changed';
check(!$url() && $held(), 'Changed payment details suppress an obsolete bundle');
check(!$reads, 'No remote lookups for local bundle checks');
echo "$checks approval link checks passed\n";
