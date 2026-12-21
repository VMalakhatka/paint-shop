<?php
/** Offline rendering of the real catalogue callbacks with a counted product factory. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
class WP_Widget {}
function add_action(...$unused) {}
function add_filter(...$unused) {}
function add_shortcode(...$unused) {}
function is_admin() { return false; }
function is_product_category() { return false; }
function get_the_ID() { return 42; }
function get_the_title() { return 'Paint | Blue & Green'; }
function wp_strip_all_tags($text) { return strip_tags($text); }
function esc_attr($value) { return htmlspecialchars($value); }
function esc_html($value) { return htmlspecialchars($value); }
class WC_Product {
    public function __construct(private int $id) {}
    public function get_id() { return $this->id; }
    public function get_sku() { return 'A&B-' . $this->id; }
}
function wc_get_product($id) {
    $GLOBALS['loads'][] = $id;
    return $GLOBALS['available'] ? new WC_Product($id) : false;
}
require dirname(__DIR__) . '/paint-shop-ux.php';

$title = '<h2 class="woocommerce-loop-product__title compact-title" title="Paint | Blue &amp; Green">Paint Blue &amp; Green</h2>';
$sku = '<div class="psu-loop-sku">A&amp;B-42</div>';
foreach ([
    'current' => [new WC_Product(42), true, []],
    'outer loop' => [new WC_Product(7), true, [42]],
    'missing global' => [null, true, [42]],
    'missing product' => [false, false, [42]],
] as $case => [$current, $available, $expected]) {
    $product = $current;
    $loads = [];
    ob_start();
    psu_loop_title();
    psu_loop_sku();
    $html = ob_get_clean();
    if ($loads !== $expected || $product !== $current || $html !== $title . ($available ? $sku : '')) {
        throw new RuntimeException('Unexpected product load or markup for ' . $case);
    }
}
echo "Catalogue loop product checks passed.\n";
