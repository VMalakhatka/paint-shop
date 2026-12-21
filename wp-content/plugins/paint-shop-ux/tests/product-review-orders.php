<?php
/** Offline checks with an in-memory order store. Run php tests/product-review-orders.php. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function expect($ok, $case) { if (!$ok) throw new RuntimeException($case); }
function get_current_user_id() { return $GLOBALS['user']; }
function get_current_blog_id() { return $GLOBALS['site']; }

class TestOrderUtil {
    public static function custom_orders_table_usage_is_enabled() { return $GLOBALS['hpos']; }
    public static function get_orders_table_name() { return 'shop_wc_orders'; }
}
class_alias(TestOrderUtil::class, 'Automattic\WooCommerce\Utilities\OrderUtil');
class_alias(TestOrderUtil::class, 'Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore');

class TestOrderDB {
    public $posts = 'shop_posts', $postmeta = 'shop_postmeta', $prefix = 'shop_', $reads = 0;
    public PDO $db;
    public function __construct() {
        $this->db = new PDO('sqlite::memory:');
        $this->db->exec("CREATE TABLE shop_wc_orders (id INTEGER, customer_id INTEGER, status TEXT, type TEXT);
            CREATE TABLE shop_posts (ID INTEGER, post_status TEXT, post_type TEXT);
            CREATE TABLE shop_postmeta (post_id INTEGER, meta_key TEXT, meta_value TEXT);
            CREATE TABLE shop_woocommerce_order_items (order_item_id INTEGER, order_id INTEGER, order_item_type TEXT);
            CREATE TABLE shop_woocommerce_order_itemmeta (order_item_id INTEGER, meta_key TEXT, meta_value TEXT)");
    }
    public function prepare($sql, ...$args) {
        return preg_replace_callback('/%[ds]/', function ($m) use (&$args) {
            $value = array_shift($args);
            return $m[0] === '%d' ? (int) $value : $this->db->quote((string) $value);
        }, $sql);
    }
    public function get_var($sql) {
        $this->reads++;
        expect(str_starts_with($sql, 'SELECT 1 ') && str_contains($sql, 'LIMIT 1'), 'Expected a bounded existence check');
        return $this->db->query($sql)->fetchColumn();
    }
}

require dirname(__DIR__) . '/inc/product-review-orders.php';
foreach ([true, false] as $hpos) {
    $site = $hpos ? 1 : 2;
    $wpdb = new TestOrderDB();
    $db = $wpdb->db;
    $user = 0;
    expect(!PSU_Product_Review_Orders::eligible(201), 'Guest');
    $user = 31;
    expect(!PSU_Product_Review_Orders::eligible(0) && !$wpdb->reads, 'Invalid product ID');
    // Each warehouse owns its own lines. The other store deliberately disagrees.
    $states = [1 => 'processing', 'completed', 'pc-draft', 'on-hold', 'cancelled', 'failed', 'pending', 'refunded',
        'processing', 'processing', 'processing', 'processing', 'processing'];
    foreach ($states as $id => $state) {
        $owner = $id === 9 ? 32 : 31;
        $type = $id === 10 ? 'shop_order_refund' : 'shop_order';
        $line = $id === 11 ? 'fee' : 'line_item';
        $qty = [12 => 0, 13 => -1][$id] ?? 2;
        $product = 200 + $id;
        $shadow = $id <= 2 ? 'cancelled' : 'processing';
        $primary = $hpos ? $state : $shadow;
        $legacy = $hpos ? $shadow : $state;
        $db->exec("INSERT INTO shop_wc_orders VALUES ($id, $owner, 'wc-$primary', '$type');
            INSERT INTO shop_posts VALUES ($id, 'wc-$legacy', '$type');
            INSERT INTO shop_postmeta VALUES ($id, '_customer_user', '$owner');
            INSERT INTO shop_woocommerce_order_items VALUES ($id, $id, '$line');
            INSERT INTO shop_woocommerce_order_itemmeta VALUES ($id, '_product_id', '$product'), ($id, '_qty', '$qty')");
    }
    $db->exec("INSERT INTO shop_woocommerce_order_itemmeta VALUES (1, '_variation_id', '400')");
    foreach ($states as $id => $state) {
        expect(PSU_Product_Review_Orders::eligible(200 + $id) === ($id <= 2), "Order $id / $state on site $site");
    }
    expect(!PSU_Product_Review_Orders::eligible(400), 'Review the parent product, not the variation');
    $reads = $wpdb->reads;
    expect(PSU_Product_Review_Orders::eligible(201) && !PSU_Product_Review_Orders::eligible(203)
        && $reads === $wpdb->reads, 'Reuse both answers within a request');
    $user = 32;
    expect(!PSU_Product_Review_Orders::eligible(201) && PSU_Product_Review_Orders::eligible(209), 'Scope cache to customer');
    $user = 31;
    $db->exec($hpos ? "UPDATE shop_wc_orders SET status = 'wc-cancelled' WHERE id = 1"
        : "UPDATE shop_posts SET post_status = 'wc-cancelled' WHERE ID = 1");
    expect(!PSU_Product_Review_Orders::eligible(201, true) && !PSU_Product_Review_Orders::eligible(201), 'Recheck at submission');
    $db->exec("DELETE FROM shop_woocommerce_order_items WHERE order_id = 2");
    expect(!PSU_Product_Review_Orders::eligible(202, true), 'Removed line');
}

class WC_Order_Item_Product {
    public function __construct(public int $id, public int $product, public int $order = 71, public int $quantity = 1) {}
    public function get_id() { return $this->id; }
    public function get_order_id() { return $this->order; }
    public function get_product_id() { return $this->product; }
    public function get_quantity() { return $this->quantity; }
}
class WC_Order {
    public $customer = 31, $status = 'processing', $type = 'shop_order', $lines = [], $loads = 0;
    public function get_id() { return 71; }
    public function get_type() { return $this->type; }
    public function get_customer_id() { return $this->customer; }
    public function has_status($states) { return in_array($this->status, $states, true); }
    public function get_items($type) {
        expect($type === 'line_item', 'Only load product lines');
        $this->loads++;
        return $this->lines;
    }
}
class PSU_Product_Reviews {
    public static $batches = [];
    public static function prime_own($ids) { self::$batches[] = $ids; }
    public static function enabled($id) { return !in_array($id, [303, 304], true); }
    public static function own($id) {
        expect(in_array($id, self::$batches[0], true), 'Own review must be primed');
        return $id === 302 ? (object) ['comment_ID' => 1] : null;
    }
}
function add_action($name, $handler, $priority, $count) {
    expect($name === 'woocommerce_order_item_meta_end' && $count === 4, 'Order item hook');
    $GLOBALS['handler'] = $handler;
}
function _prime_post_caches($ids, $terms, $meta) {
    expect($terms && $meta, 'Batch product terms and meta');
    $GLOBALS['batches'][] = $ids;
}
function is_admin() { return $GLOBALS['admin']; }
function is_account_page() { return $GLOBALS['account']; }
function is_wc_endpoint_url($name) { return $name === 'view-order' && $GLOBALS['endpoint']; }
function doing_action($name) { return in_array($name, $GLOBALS['actions'], true); }
function get_permalink($id) { return "https://shop.test/item/$id/"; }
function __($message, $domain) { expect($domain === 'paint-shop-ux', 'Translation domain'); return $message; }
function esc_html($text) { return htmlspecialchars($text); }
function esc_url($url) { return htmlspecialchars($url); }
function line_link($item, $plain = false) {
    ob_start();
    $GLOBALS['handler']($item->id, $item, $GLOBALS['order'], $plain);
    return ob_get_clean();
}

PSU_Product_Review_Orders::boot();
$account = $endpoint = true;
$admin = false;
$order = new WC_Order();
foreach ([301, 302, 303, 304, 301] as $i => $product) {
    $order->lines[$i + 1] = new WC_Order_Item_Product($i + 1, $product);
}
$line = $order->lines[1];
$actions = [];
expect(line_link($line) === '', 'Outside the account order table');
$actions = ['woocommerce_view_order', 'woocommerce_email_order_details'];
expect(line_link($line) === '', 'HTML email');
$actions = ['woocommerce_view_order'];
expect(line_link($line, true) === '', 'Plain text email');
$admin = true;
expect(line_link($line) === '', 'Backend');
$admin = $account = false;
expect(line_link($line) === '', 'Tracking page');
$account = true;
$endpoint = false;
expect(line_link($line) === '', 'Other endpoint');
$endpoint = true;
foreach ([0, 32] as $user) expect(line_link($line) === '', 'Guests and unrelated accounts');
$user = 31;
foreach (['pc-draft', 'on-hold', 'cancelled', 'refunded'] as $state) {
    $order->status = $state;
    expect(line_link($line) === '', "Ineligible order $state");
}
$order->status = 'processing';
expect(line_link(new WC_Order_Item_Product(6, 301, 72)) === '', 'Line from another order');
expect(line_link(new WC_Order_Item_Product(7, 301, 71, 0)) === '', 'Empty line');
expect(!$order->loads, 'No reads for unrelated contexts');
$reads = $wpdb->reads;
$links = array_map('line_link', $order->lines);
expect(str_contains($links[1], '/301/#reviews') && str_contains($links[1], 'Rate this product'), 'Link to review');
expect(str_contains($links[2], '/302/#reviews') && str_contains($links[2], 'My review'), 'Existing review');
expect(!$links[3] && !$links[4], 'Hidden and archived products');
$order->status = 'completed';
expect($links[5] === $links[1] && line_link($line) === $links[1], 'Repeated product and completed order');
expect($order->loads === 1 && $wpdb->reads === $reads && $batches === [[301, 302, 303, 304]]
    && PSU_Product_Reviews::$batches === $batches, 'One batch, no order queries in the loop');
echo "Review eligibility and account order links passed (HPOS and legacy)\n";
