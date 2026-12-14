<?php
// Standalone hook scope test; no WordPress/database required.
define('ABSPATH', __DIR__);
$hooks = [];
$enqueued = [];
$cart = false;
class WP_Post {
    public $post_content = '[woocommerce_cart]';
    public $post_type = 'page';
    public $ID = 57;
}
$page = new WP_Post();
$flags = ['admin' => false, 'ajax' => false, 'checkout' => false, 'block' => false];
function is_admin() { return $GLOBALS['flags']['admin']; }
function wp_doing_ajax() { return $GLOBALS['flags']['ajax']; }
function is_checkout() { return $GLOBALS['flags']['checkout']; }
function has_block($name, $post) { return $GLOBALS['flags']['block']; }
function has_shortcode($content, $name) { return $content === "[$name]"; }
function get_queried_object() { return $GLOBALS['page']; }
function add_action($name, $callback, $priority = 10) { $GLOBALS['hooks'][$name] = $callback; }
function add_filter($name, $callback, $priority = 10) { $GLOBALS['hooks'][$name] = $callback; }
function remove_filter($name, $callback, $priority) {
    if (($GLOBALS['hooks'][$name] ?? null) === $callback) unset($GLOBALS['hooks'][$name]);
}
function is_cart() { return $GLOBALS['cart']; }
function plugins_url($path, $file) { return $path; }
function wp_enqueue_style(...$args) { $GLOBALS['enqueued'][] = $args; }
function expect($value, $message) { if (!$value) throw new RuntimeException($message); }
require dirname(__DIR__) . '/inc/cart-layout.php';
$hooks['wp_enqueue_scripts']();
expect(!$enqueued, 'No cart CSS outside the cart');
expect($hooks['generate_sidebar_layout']('right-sidebar') === 'right-sidebar', 'Other sidebars unchanged');
expect(!psu_is_classic_cart_page(), 'Other pages excluded');
$cart = true;
$hooks['wp_enqueue_scripts']();
expect(count($enqueued) === 1 && $enqueued[0][0] === 'psu-cart-layout', 'Cart stylesheet loaded');
expect(ctype_digit($enqueued[0][3]), 'Stylesheet cache version follows file');
expect($hooks['generate_sidebar_layout']('right-sidebar') === 'no-sidebar', 'Cart has no sidebar');
foreach (array_keys($flags) as $flag) {
    $flags[$flag] = true;
    expect(!psu_is_classic_cart_page(), "Exclude $flag");
    $flags[$flag] = false;
}
$page->post_content = '[some_other_cart]';
expect(!psu_is_classic_cart_page(), 'Alternate cart template excluded');
$page->post_content = '[woocommerce_cart]';
$hooks['woocommerce_before_cart_contents']();
$image = $hooks['wp_get_attachment_image_attributes'];
$attachment = new WP_Post();
$attachment->post_type = 'attachment';
$attrs = ['class' => 'attachment-woocommerce_thumbnail size-woocommerce_thumbnail',
    'src' => 'https://media.example.test/p-295-080.jpg', 'alt' => 'Фарба', 'loading' => 'lazy'];
$expected = $attrs;
$expected['class'] .= ' wp-image-57';
expect($image($attrs, $attachment, 'woocommerce_thumbnail') === $expected, 'Keep the actual attachment ID and original attributes');
expect($image($attrs, $page, 'woocommerce_thumbnail') === $attrs, 'No product or page IDs');
expect($image($attrs, $attachment, 'full') === $attrs, 'Skip other sizes');
foreach ([' wp-image-8', ' mcloud-attachment-4', ' custom'] as $class) {
    $custom = $attrs;
    $custom['class'] .= $class;
    expect($image($custom, $attachment, 'woocommerce_thumbnail') === $custom, 'Custom markup is preserved');
}
$hooks['woocommerce_after_cart_contents']();
expect(!isset($hooks['wp_get_attachment_image_attributes']), 'Filter removed before cross-sells and footer');
echo "Cart layout hooks: OK\n";
