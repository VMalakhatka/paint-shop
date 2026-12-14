<?php
if (!defined('ABSPATH')) exit;

function psu_is_classic_cart_page(): bool {
    if (!function_exists('is_cart') || is_admin() || wp_doing_ajax() || !is_cart() || is_checkout()) return false;
    $page = get_queried_object();
    return $page instanceof WP_Post && has_shortcode($page->post_content, 'woocommerce_cart')
        && !has_block('woocommerce/cart', $page);
}

// WooCommerce already resolved the attachment (including variation fallback).
// Give late content filters the ID so they don't reverse-search postmeta by URL.
// In particular, a numeric SKU suffix like "-080.jpg" is not a resize suffix.
function psu_cart_thumbnail_attributes($attrs, $attachment, $size) {
    if ($size === 'woocommerce_thumbnail'
        && ($attrs['class'] ?? '') === 'attachment-woocommerce_thumbnail size-woocommerce_thumbnail'
        && !empty($attrs['src']) && $attachment instanceof WP_Post
        && $attachment->post_type === 'attachment' && (int) $attachment->ID > 0) {
        $attrs['class'] .= ' wp-image-' . (int) $attachment->ID;
    }
    return $attrs;
}

add_action('woocommerce_before_cart_contents', function (): void {
    if (!psu_is_classic_cart_page()) return;
    add_filter('wp_get_attachment_image_attributes', 'psu_cart_thumbnail_attributes', 20, 3);
});
add_action('woocommerce_after_cart_contents', function (): void {
    remove_filter('wp_get_attachment_image_attributes', 'psu_cart_thumbnail_attributes', 20);
});

add_action('wp_enqueue_scripts', function (): void {
    if (!function_exists('is_cart') || !is_cart()) return;
    $path = dirname(__DIR__) . '/assets/cart-layout.css';
    wp_enqueue_style('psu-cart-layout', plugins_url('assets/cart-layout.css', dirname(__DIR__) . '/paint-shop-ux.php'), [], (string) filemtime($path));
}, 100);

add_filter('generate_sidebar_layout', function ($layout) {
    return function_exists('is_cart') && is_cart() ? 'no-sidebar' : $layout;
}, 100);
