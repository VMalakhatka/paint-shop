<?php
/** Local fixture with WordPress hooks and Woo's installed loop template. No DB or server bootstrap. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', rtrim(getenv('WP_ROOT') ?: dirname(__DIR__, 4), '/') . '/');
require ABSPATH . 'wp-includes/plugin.php';

function check_case($pass, $message) {
    if (!$pass) throw new RuntimeException($message);
}
function wp_parse_url($url, $part) { return parse_url($url, $part); }
function wp_parse_str($text, &$args) { parse_str($text, $args); }
function wp_unslash($value) { return stripslashes($value); }
function wp_doing_ajax() { return $GLOBALS['ajax'] ?? false; }
function get_option($key) { return $GLOBALS['cart_redirect'] ?? 'no'; }
function home_url($path) { return 'https://store.test' . $path; }
function remove_query_arg($keys, $url) {
    parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $args);
    $query = http_build_query(array_diff_key($args, array_flip($keys)));
    return parse_url($url, PHP_URL_PATH) . ($query ? '?' . $query : '');
}
function get_pagenum_link($number, $escape) {
    check_case($number === 1 && !$escape, 'page reset');
    return home_url('/category/paint/?pp=24&per_page=20&paged=3&in_stock=1&orderby=price&location%5B%5D=one&location%5B%5D=two&unit=50+ml&psu_filters=1&catalog_search=Blue%26Red&add-to-cart=98&_wpnonce=ignored');
}
function wc_get_loop_prop($name) { return $name === 'per_page' ? 24 : false; }
function is_shop() { return true; }
function woocommerce_product_loop() { return true; }
function esc_attr($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8', false); }
function esc_html($value) { return esc_attr($value); }
function esc_url($value) { return esc_attr($value); }
function esc_attr__($value, $domain) { return esc_attr($value); }
function esc_html__($value, $domain) { return esc_html($value); }
function wp_strip_all_tags($value) { return strip_tags($value); }
function wc_implode_html_attributes($attrs) {
    $out = [];
    foreach ($attrs as $name => $value) $out[] = $name . '="' . esc_attr($value) . '"';
    return implode(' ', $out);
}
function slu_total_available_qty($product) { return $product->stock; }
function wc_get_product($id) { return $GLOBALS['product']; }
function wc_add_notice($message, $type) { $GLOBALS['notice'] = $type; }
function __($value, $domain) { return $value; }
class WC_Product {
    public function __construct(public int $id, public int $stock, public string $type, public bool $single) {}
    function is_sold_individually() { return $this->single; }
    function is_type($type) { return $this->type === $type; }
    function get_id() { return $this->id; }
    function add_to_cart_url() { return $this->type === 'simple' ? '?pp=24&add-to-cart='.$this->id : '/p/choices/'; }
    function add_to_cart_text() { return $this->type === 'simple' ? '' : 'Options'; }
}

require __DIR__ . '/../../../mu-plugins/01-lavka-catalog-guard.php';
require __DIR__ . '/../../paint-core/inc/catalog-qty-add-to-cart.php';
require __DIR__ . '/../inc/catalog-page-size.php';
do_action('init');
$add = ['add-to-cart' => '98'];
foreach (['GET', 'HEAD'] as $method) {
    check_case(lavka_retired_catalog_add($method, '/category/paints/?pp=12&add-to-cart=98', $add) === '/category/paints/', 'legacy category');
    foreach (['/p/paint/', '/brand/paint/'] as $path) {
        check_case(lavka_retired_catalog_add($method, $path, $add) === $path, 'related products and brands');
        check_case(lavka_retired_catalog_add('POST', $path, $add) === null, 'product form');
    }
    check_case(lavka_retired_catalog_add($method, '/?pp=24&add-to-cart=98', $add + ['pp'=>'24']) === '/', 'shop variant');
    check_case(lavka_retired_catalog_add($method, '/category/%0d%0aevil/', $add) === '/', 'unsafe target');
}
foreach (['/', '/checkout/', '/cart_lh_klassick/', '/wp-json/wc/', '/wp-admin/'] as $path) {
    check_case(lavka_retired_catalog_add('GET', $path, $add) === null, 'outside scope ' . $path);
}
check_case(lavka_retired_catalog_add('POST', '/category/paint/', $add) === null, 'preserve POST');
check_case(lavka_retired_catalog_add('GET', '/category/paint/', ['pp'=>'24']) === null, 'ordinary page');
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/category/paint/?pp=24&quantity=2&add-to-cart=98';
$_POST = $add + ['pc_loop_buy'=>'1'];
check_case(apply_filters('woocommerce_add_to_cart_redirect', false) === '/category/paint/?pp=24', 'refresh must not replay POST');
check_case(apply_filters('woocommerce_add_to_cart_redirect', '/cart/') === '/cart/', 'existing redirect wins');
$ajax = true;
check_case(apply_filters('woocommerce_add_to_cart_redirect', false) === false, 'AJAX unchanged');
$ajax = false;
$cart_redirect = 'yes';
check_case(apply_filters('woocommerce_add_to_cart_redirect', false) === false, 'Woo redirects to cart');
$cart_redirect = 'no';
$_SERVER['REQUEST_URI'] = '//other.example/';
check_case(apply_filters('woocommerce_add_to_cart_redirect', false) === home_url('/'), 'no host override');
$_POST = [];
check_case(apply_filters('woocommerce_add_to_cart_redirect', false) === false, 'other POST');

add_action('woocommerce_after_shop_loop_item', function () {
    global $product;
    $args = ['class'=>'button product_type_'.$product->type.' add_to_cart_button' . ($product->is_type('simple') ? ' ajax_add_to_cart' : ''),
        'quantity'=>1, 'attributes'=>['data-product_id'=>$product->get_id(), 'aria-label'=>'Add paint', 'rel'=>'nofollow', 'role'=>'button'],
        'aria-describedby_text'=>'Details'];
    require ABSPATH . 'wp-content/plugins/woocommerce/templates/loop/add-to-cart.php';
});
ob_start();
do_action('woocommerce_shop_loop_header');
echo '<ul class="products">';
foreach ([[98, 3, 'simple', false], [99, 0, 'simple', false], [100, 1, 'simple', true], [101, 2, 'variable', false]] as $spec) {
    $product = new WC_Product(...$spec);
    echo '<li class="product type-product">';
    do_action('woocommerce_after_shop_loop_item');
    echo '</li>';
    if (!$product->is_type('simple')) continue;
    check_case(apply_filters('woocommerce_add_to_cart_validation', true, $spec[0], 1) === ($spec[1] > 0), 'stock check');
    check_case(!apply_filters('woocommerce_add_to_cart_validation', true, $spec[0], $spec[1]+1), 'quantity limit');
}
echo '</ul>';
$fragment = ob_get_clean();
check_case(substr_count($fragment, 'class="loop-buy-row pc-loop-buy"') === 3, 'simple forms');
check_case(substr_count($fragment, 'name="quantity"') === 2, 'quantity only when applicable');
check_case(str_contains($fragment, 'href="/p/choices/"'), 'variable product link intact');
check_case(!str_contains($fragment, 'add-to-cart=') && !str_contains($fragment, 'ignored') && !str_contains($fragment, 'href="?pp='), 'no action links or copied nonces');
echo in_array('--html', $argv, true) ? $fragment : "Catalogue PHP checks passed\n";
