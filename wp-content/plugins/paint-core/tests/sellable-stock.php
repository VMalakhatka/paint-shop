<?php
// Offline regression for Woo product reads, SLW's signed sum and Paint Core's order plan.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function check($ok, $why) { if (!$ok) throw new RuntimeException($why); }
function add_filter($hook, $fn, $priority = 10) { $GLOBALS['hooks'][$hook][$priority] = $fn; }
function add_action(...$args) { add_filter(...$args); }
function apply_filters($hook, $value) { return $value; }
function current_filter() { return 'woocommerce_product_is_in_stock'; }
function has_filter($hook, $fn) { return $fn === 'slw_woocommerce_product_is_in_stock' ? 10 : false; }
function get_slw_stock_location_selected() { return $GLOBALS['selected']; }
function get_option($key, $default) { return $default; }
function get_post_meta($id, $key = '', $single = false) {
    global $meta;
    return $key === '' ? array_map(fn($value) => [$value], $meta) : ($meta[$key] ?? '');
}
function update_post_meta($id, $key, $value) {
    $GLOBALS['writes'][] = $key;
    $GLOBALS['meta'][$key] = $value;
    return true;
}
function get_terms($args) { return [11, 22]; }
function get_the_terms($id, $tax) { return array_map(fn($id) => (object)['term_id'=>$id], get_terms([])); }
function wp_list_pluck($rows, $key) { return array_column($rows, $key); }
function is_wp_error($v) { return false; }
function taxonomy_exists($tax) { return false; }
function wc_stock_amount($v) { return (int)$v; }
function wc_format_decimal($v, $digits) { return number_format($v, $digits, '.', ''); }
class WC_Product {
    public function get_id() { return 7; }
    public function is_type($types) { return in_array('simple', (array)$types, true); }
    public function get_stock_quantity($context = 'view') {
        $raw = (int)get_post_meta(7, '_stock', true);
        return $context === 'edit' ? $raw : $GLOBALS['hooks']['woocommerce_product_get_stock_quantity'][11]($raw, $this);
    }
    public function get_stock_status() {
        return $GLOBALS['hooks']['woocommerce_product_get_stock_status'][11](get_post_meta(7, '_stock_status', true), $this);
    }
    public function get_manage_stock($context) { return true; }
    public function get_changes() { return ['stock_quantity' => $this->get_stock_quantity('edit')]; }
    public function set_stock_quantity($v) { update_post_meta(7, '_stock', $v); }
    public function set_stock_status($v) { update_post_meta(7, '_stock_status', $v); }
}
function pc_get_order_item_plan($item) { return [22=>4]; }
class WC_Order_Item_Product {
    public function get_product() { return new WC_Product(); }
}
class WC_Order {
    private array $data = [];
    public function get_items($type) { return [new WC_Order_Item_Product()]; }
    public function get_meta($key) { return $this->data[$key] ?? null; }
    public function update_meta_data($key, $value) { $this->data[$key] = $value; }
    public function delete_meta_data($key) { unset($this->data[$key]); }
    public function save() {}
}
require dirname(__DIR__, 3) . '/mu-plugins/pc-stock-availability.php';
require dirname(__DIR__) . '/inc/order-allocator.php';

$product = new WC_Product();
$selected = 0;
$available = $hooks['woocommerce_product_is_in_stock'][11];
$meta = ['_sku'=>'ITEM', '_stock_at_11'=>-18, '_stock_at_22'=>4, '_stock_at_old_slug'=>80,
    '_stock_at_999'=>50, '_stock'=>-14, '_stock_status'=>'outofstock', '_manage_stock'=>'yes'];
check(pc_stock_location_quantities(7) === [11=>-18.0,22=>4.0], 'exclude duplicate slug and deleted warehouse');
check($product->get_stock_quantity() === 4 && $product->get_stock_status() === 'instock', 'read old signed stock');
check($available(false, $product) && $meta['_stock'] === -14, 'override SLW without writing on view');
$selected = 11;
check(!$available(false, $product), 'selected empty location must stay unavailable');
$selected = 22;
check($available(true, $product), 'selected stocked location remains available');
$selected = 0;
$meta['_stock'] = 0;
check(!$available(false, $product) && $product->get_stock_quantity() === 0, 'independent manual zero stays zero');
$meta['_stock_at_11'] = -4;
check($available(false, $product), 'signed zero must not mask stock');
$meta['_stock_at_11'] = -1;
$meta['_stock'] = 3;
$meta['_stock_status'] = 'instock';
check($product->get_stock_quantity() === 4, 'positive signed total still undercounts');
$hooks['woocommerce_before_product_object_save'][10]($product);
check((float)$meta['_stock'] === 4.0, 'correct SLW before product save');

$order = new WC_Order();
$hooks['woocommerce_order_status_processing'][60]($order);
$hooks['woocommerce_order_status_completed'][60]($order);
check((float)$meta['_stock'] === 0.0 && $meta['_stock_status'] === 'outofstock', 'sell final units');
check(array_count_values($writes)['_stock_at_22'] === 1, 'completion cannot deduct the same order twice');
$hooks['woocommerce_order_action_pc_restore_from_plan'][10]($order);
check((float)$meta['_stock'] === 4.0 && $meta['_stock_status'] === 'instock', 'restore by plan');
check($meta['_stock_at_11'] === -1 && (float)$meta['_stock_at_22'] === 4.0, 'preserve other signed stock');
$meta['_stock_at_11'] = 2;
PaintCore\Stock\recalc_total_stock(7);
check((float)$meta['_stock'] === 6.0, 'two positive warehouses both contribute once');

$meta['_sku'] = 'P-050-014';
check(!$available(true, $product) && !$hooks['woocommerce_is_purchasable'][999](true, $product), 'held SKU cannot sell');
check($product->get_stock_quantity() === 0 && $product->get_stock_status() === 'outofstock', 'held Woo display');
PaintCore\Stock\recalc_total_stock(7);
check((float)$meta['_stock'] === 0.0 && (float)$meta['_stock_at_22'] === 4.0, 'hold survives recalculation');
require_once dirname(__DIR__, 2) . '/pc-order-import-export/inc/PriceList.php';
check(\PaintCore\PCOE\PriceList::stock_total([11,22], 7, 0, static fn() => 4) === 0.0, 'held stock excluded from price list');
echo "Sellable stock, SLW selections, order reduction/restore and quality hold OK\n";
