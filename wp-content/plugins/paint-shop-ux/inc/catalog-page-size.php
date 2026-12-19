<?php
defined('ABSPATH') || exit;

/** A GET form preserves shareable results without advertising three links on every page. */
function psu_render_page_sizes(): void {
    if (wc_get_loop_prop('is_shortcode')) return;
    if (!is_shop() && !is_product_taxonomy() && !(is_search() && get_query_var('post_type') === 'product')) return;
    if (!woocommerce_product_loop()) return;

    $cur = function_exists('psufp_calc_per_page') ? psufp_calc_per_page() : (int) wc_get_loop_prop('per_page');
    $base = get_pagenum_link(1, false);
    $state = [];
    wp_parse_str((string) wp_parse_url($base, PHP_URL_QUERY), $state);
    $action = explode('?', $base, 2)[0];

    echo '<form method="get" action="' . esc_url($action) . '" class="psu-per-page" aria-label="' . esc_attr__('Products per page', 'paint-shop-ux') . '">';
    // Explicit allowlist. Do not copy pagination, action parameters, nonces or tracking IDs.
    foreach ($state as $key => $value) {
        if (!in_array($key, ['s', 'post_type', 'page_id', 'product_cat', 'product_tag', 'product_brand', 'psu_filters',
            'catalog_search', 'brand', 'unit', 'location', 'in_stock', 'min_price', 'max_price', 'orderby', 'rating_filter'], true)
            && !preg_match('/^(?:filter|query_type)_[a-z0-9_-]+$/D', $key)) continue;
        foreach ((array) $value as $item) {
            if (!is_string($item) || $item === '') continue;
            $name = $key . (is_array($value) ? '[]' : '');
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($item) . '">';
        }
    }
    echo '<span class="psu-per-page__label">' . esc_html__('Show:', 'paint-shop-ux') . '</span>';
    foreach ([12, 24, 48] as $v) {
        echo '<button type="submit" name="pp" value="' . $v . '" class="psu-per-page__btn' . ($cur === $v ? ' is-active' : '') . '"' . ($cur === $v ? ' aria-current="true"' : '') . '>' . $v . '</button>';
    }
    echo '</form>';
}
add_action('woocommerce_shop_loop_header', 'psu_render_page_sizes', 7);
