<?php
// Real order payload builder and preflight; no WordPress, database, HTTP or Folio documents.
if (PHP_SAPI !== 'cli') exit;
const ABSPATH = __DIR__, MINUTE_IN_SECONDS = 60;
function add_action(...$args) {}
function add_filter(...$args) {}
function __($s) { return $s; }
function is_wp_error($v) { return false; }
function get_term($id) { return (object)['slug'=>'test', 'name'=>'Test']; }
function pc_folio_get_order_customer_link($order) { return ['id'=>'test']; }
function pc_folio_get_order_document_link($order) { return []; }
function pc_folio_build_account_header_preview($order, $client) { return []; }
function pc_folio_get_location_warehouses_for_preview($id) { return [['id'=>(string)$id, 'priority'=>1]]; }
function pc_get_order_item_plan($item) { return $item->plan; }
function pc_folio_order_has_saved_documents($order) { return false; }
function pc_folio_order_link_java_post(...$args) { throw new LogicException('unexpected HTTP'); }
function check($ok, $why) { if (!$ok) throw new RuntimeException($why); }
class WC_Order_Item_Product {
    public $sku = '0', $qty = 3, $plan = [11=>2, 22=>1];
    function get_product() { return $this->sku === null ? false : $this; }
    function get_id() { return 11; }
    function get_sku() { return $this->sku; }
    function get_quantity() { return $this->qty; }
    function get_name() { return 'Test'; }
    function get_total() { return 15; }
    function get_subtotal() { return 15; }
}
class WC_Order {
    public function __construct(public array $items) {}
    function get_items($type) { return $this->items; }
    function __call($method, $args) {
        if (str_starts_with($method, 'get_')) return '';
        throw new LogicException("Unexpected order write: $method");
    }
}
require dirname(__DIR__, 2) . '/wp-content/mu-plugins/pc-folio-order-link.php';

$line = new WC_Order_Item_Product();
$order = new WC_Order([$line]);
$valid = pc_folio_build_order_preview_payload($order);
check(!pc_folio_validate_order_payload_for_create($valid), 'two warehouses, literal zero SKU');
foreach ([null, ' ', ''] as $sku) {
    $line->sku = $sku;
    check(!pc_folio_create_documents_for_order_unlocked($order)['ok'], 'missing product or blank SKU');
}
$line->sku = '001 A';
foreach ([[11=>1], [11=>4], [11=>4, 22=>-1], [11=>3, 22=>0], []] as $plan) {
    $line->plan = $plan;
    check(!pc_folio_create_documents_for_order_unlocked($order)['ok'], 'reject bad split before recording an attempt');
}
$line->plan = [11=>2];
$extra = clone $line;
$extra->plan = [22=>4];
check(!pc_folio_create_documents_for_order_unlocked(new WC_Order([$line, $extra]))['ok'], 'same SKU cannot offset a different line');
$line->qty = 0.3;
$line->plan = [11=>0.1, 22=>0.2];
check(!pc_folio_validate_order_payload_for_create(pc_folio_build_order_preview_payload($order)), 'fractional sum');
$draft = $valid;
$draft['items'][0]['allocations'] = [['quantity'=>3, 'woo_location_id'=>0, 'folio_warehouses'=>[['id'=>'11']]]];
check(!pc_folio_validate_order_payload_for_create($draft), 'non-accounting draft');
foreach ([[], [null], [['quantity'=>3]], [['quantity'=>null, 'folio_warehouses'=>[['id'=>'11']]]]] as $bad) {
    $draft['items'][0]['allocations'] = $bad;
    check(pc_folio_validate_order_payload_for_create($draft), 'invalid allocation');
}
echo "Folio preflight: missing product, SKU, per-line quantity, split and draft OK\n";
