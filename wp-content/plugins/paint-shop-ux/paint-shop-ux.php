<?php
/*
Plugin Name: Paint Shop UX
Description: UX improvements for WooCommerce catalog: compact titles, square thumbnails, per-page switcher, graceful fallbacks.
Author: Volodymyr
Version: 1.20.0
Text Domain: paint-shop-ux
Domain Path: /languages
*/
if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/inc/category-menu.php';
require_once __DIR__ . '/inc/category-widget.php';
require_once __DIR__ . '/inc/category-menu-visibility.php';
require_once __DIR__ . '/inc/catalog-search.php';
require_once __DIR__ . '/inc/category-menu-migration.php';
require_once __DIR__ . '/inc/cart-layout.php';
require_once __DIR__ . '/inc/cart-stores.php';
require_once __DIR__ . '/inc/slw-assets.php';
require_once __DIR__ . '/inc/social-assets.php';
require_once __DIR__ . '/inc/mobile-cart.php';
require_once __DIR__ . '/inc/checkout-comfort.php';
require_once __DIR__ . '/inc/checkout-cod.php';
require_once __DIR__ . '/inc/catalog-cards.php';
require_once __DIR__ . '/inc/single-product.php';
require_once __DIR__ . '/inc/store-presentation.php';
require_once __DIR__ . '/inc/storefront-styles.php';
require_once __DIR__ . '/inc/public-pages.php';
require_once __DIR__ . '/inc/home-seo.php';
require_once __DIR__ . '/inc/catalog-seo.php';
require_once __DIR__ . '/inc/registration-guard.php';
PSU_Registration_Guard::boot();
require_once __DIR__ . '/inc/makers.php';
require_once __DIR__ . '/inc/cooperation.php';
require_once __DIR__ . '/inc/cooperation-links.php';
PSU_Cooperation::boot();
require_once __DIR__ . '/inc/site-footer.php';
require_once __DIR__ . '/inc/site-header.php';
require_once __DIR__ . '/inc/category-thumbnails.php';
require_once __DIR__ . '/inc/category-description-media.php';
require_once __DIR__ . '/inc/category-sitemap.php';
require_once __DIR__ . '/inc/hidden-products.php';
require_once __DIR__ . '/inc/archive-sitemap.php';
require_once __DIR__ . '/inc/product-sitemaps.php';
require_once __DIR__ . '/inc/catalog-sitemap.php';
require_once __DIR__ . '/inc/catalog-recovery.php';
require_once __DIR__ . '/inc/product-review-orders.php';
require_once __DIR__ . '/inc/product-reviews.php';
require_once __DIR__ . '/inc/product-review-ui.php';
PSU_Product_Reviews::boot();
PSU_Product_Review_Orders::boot();
PSU_Product_Review_UI::boot();

/** =======================
 *  i18n
 *  ======================= */
add_action('init', function () {
    load_plugin_textdomain('paint-shop-ux', false, dirname(plugin_basename(__FILE__)) . '/languages');
});

require_once __DIR__ . '/inc/catalog-page-size.php';

/** =======================
 *  Compact catalog title
 *  ======================= */
add_action('init', function () {
    remove_action('woocommerce_shop_loop_item_title', 'woocommerce_template_loop_product_title', 10);
    add_action('woocommerce_shop_loop_item_title', 'psu_loop_title', 10);
    add_action('woocommerce_shop_loop_item_title', 'psu_loop_sku', 11);
});

function psu_loop_title() {
    $raw = get_the_title();
    $display = psu_get_catalog_title($raw, (int) get_the_ID());

    echo '<h2 class="woocommerce-loop-product__title compact-title" title="' . esc_attr($raw) . '">' . esc_html($display) . '</h2>';
}

function psu_loop_sku() {
    $id = (int) get_the_ID();
    $product = $GLOBALS['product'] ?? null;
    // Nested product loops can leave the outer product in the global.
    if (!($product instanceof WC_Product) || $product->get_id() !== $id) {
        $product = wc_get_product($id);
    }
    if (!($product instanceof WC_Product)) return;

    $sku = (string) $product->get_sku();
    echo '<div class="psu-loop-sku">' . esc_html($sku) . '</div>';
}

function psu_get_compact_title(string $title, int $product_id = 0): string {
    $clean = trim(wp_strip_all_tags($title));

    $meta_key = '_psu_compact_title';
    if ($product_id) {
        $custom = trim((string)get_post_meta($product_id, $meta_key, true));
        if ($custom !== '') return $custom;
    }

    $p1 = strpos($clean, '|');
    if ($p1 !== false) {
        $p2 = strpos($clean, '|', $p1 + 1);
        if ($p2 !== false) {
            $mid = trim(substr($clean, $p1 + 1, $p2 - $p1 - 1));
            if ($mid !== '') return $mid;
        } else {
            $after = trim(substr($clean, $p1 + 1));
            if ($after !== '') return $after;
        }
    }

    return $clean;
}

/** Admin field */
add_action('woocommerce_product_options_general_product_data', function () {
    woocommerce_wp_text_input([
        'id' => '_psu_compact_title',
        'label' => __('Compact catalog title', 'paint-shop-ux'),
        'description' => __('Shown in product grid only.', 'paint-shop-ux'),
    ]);
});

add_action('woocommerce_admin_process_product_object', function (WC_Product $product) {
    if (isset($_POST['_psu_compact_title'])) {
        $product->update_meta_data('_psu_compact_title', sanitize_text_field($_POST['_psu_compact_title']));
    }
});

/** =======================
 *  Category thumbnail fallback
 *  ======================= */
add_action('init', function () {
    remove_action('woocommerce_before_subcategory_title', 'woocommerce_subcategory_thumbnail', 10);
    add_action('woocommerce_before_subcategory_title', 'psu_subcategory_thumbnail', 10);
});

function psu_subcategory_thumbnail( $category ) {
    $size = apply_filters('subcategory_archive_thumbnail_size', 'woocommerce_thumbnail');

    /** =========================
     *  1) Если у категории есть своя картинка — показываем её
     *  ========================= */
    $thumb_id = get_term_meta( $category->term_id, 'thumbnail_id', true );
    if ( $thumb_id ) {
        echo wp_get_attachment_image( $thumb_id, $size, false, ['loading' => 'lazy'] );
        return;
    }

    // Prefer the first product image in the branch by configured supplier order.
    $fallback_id = psu_category_fallback_thumbnail_id((int) $category->term_id);
    if ($fallback_id > 0) {
        echo wp_get_attachment_image($fallback_id, $size, false, ['loading' => 'lazy']);
        return;
    }


    
    /** =========================
     *  3) Fallback — текстовый бокс
     *  ========================= */
    $name = $category->name ?? '';
    echo '<div class="psu-cat-faux-thumb" role="img" aria-label="' . esc_attr( $name ) . '">';
    echo '<span class="psu-cat-faux-title">' . esc_html( $name ) . '</span>';
    echo '</div>';
}

/**
 * Starting with the second visible category level, keep child tiles and show
 * every product from the selected branch on the same page.
 */
function psu_category_archive_has_filters(): bool {
    $known = ['s', 'catalog_search', 'brand', 'location', 'in_stock', 'min_price', 'max_price', 'rating_filter'];
    foreach (array_keys($_GET) as $raw_key) {
        $key = sanitize_key((string) $raw_key);
        $value = $_GET[$raw_key];
        $has_value = is_array($value) ? count($value) > 0 : trim((string) $value) !== '';
        if ($has_value && (in_array($key, $known, true) || strpos($key, 'filter_') === 0 || strpos($key, 'query_type_') === 0)) {
            return true;
        }
    }
    return false;
}

function psu_is_expanded_category_archive(): bool {
    if (!function_exists('is_product_category') || !is_product_category()) return false;
    if (is_paged() || psu_category_archive_has_filters()) return false;

    $term_id = get_queried_object_id();
    if ($term_id <= 0) return false;

    return count(get_ancestors($term_id, 'product_cat', 'taxonomy')) >= 1;
}

add_action('wp', function () {
    if (!psu_is_expanded_category_archive()) return;

    remove_filter('woocommerce_product_loop_start', 'woocommerce_maybe_show_product_subcategories');
    $category_id = get_queried_object_id();
    // Woo counters and pagination must also know this archive displays products.
    add_filter('get_term_metadata', static function ($value, $object_id, $key, $single) use ($category_id) {
        if ((int) $object_id !== $category_id || $key !== 'display_type') return $value;
        return $single ? 'both' : ['both'];
    }, 10, 4);
});

add_action('woocommerce_before_shop_loop', function () {
    if (!psu_is_expanded_category_archive()) return;

    $columns = max(1, (int) wc_get_loop_prop('columns', wc_get_default_products_per_row()));
    woocommerce_output_product_categories([
        'parent_id' => get_queried_object_id(),
        'before'    => '<ul class="products columns-' . esc_attr($columns) . ' psu-expanded-subcategories">',
        'after'     => '</ul>',
    ]);
}, 5);

/**
 * Force alphabetical order for product categories
 */
add_filter('woocommerce_product_subcategories_args', function ($args) {
    $args['orderby'] = 'name';
    $args['order']   = 'ASC';

    // ❗ КЛЮЧЕВО: отключаем menu_order
    $args['menu_order'] = false;

    return $args;
}, 99);

/** =======================
 *  Product thumbnail fallback
 *  ======================= */
add_action('init', function () {
    remove_action('woocommerce_before_shop_loop_item_title', 'woocommerce_template_loop_product_thumbnail', 10);
    add_action('woocommerce_before_shop_loop_item_title', 'psu_loop_product_thumbnail', 10);
});

function psu_loop_product_thumbnail() {
    global $product;
    if (!$product) $product = wc_get_product(get_the_ID());

    if ($product && has_post_thumbnail($product->get_id())) {
        echo woocommerce_get_product_thumbnail();
        return;
    }

    $title = psu_get_catalog_title(get_the_title(), $product ? $product->get_id() : 0);
    echo '<div class="psu-prod-faux-thumb" role="img"><span class="psu-prod-faux-title">' . esc_html($title) . '</span></div>';
}

/** =======================
 *  Desktop search on single product
 *  ======================= */
add_action('woocommerce_single_product_summary', 'psu_single_product_search', 41);

function psu_single_product_search() {
    if (!function_exists('is_product') || !is_product()) return;

    $query = get_search_query();

    echo '<form role="search" method="get" class="psu-single-product-search" action="' . esc_url(home_url('/')) . '">';
    echo '<label class="screen-reader-text" for="psu-single-product-search-field">' . esc_html__('Search products', 'woocommerce') . '</label>';
    echo '<input type="search" id="psu-single-product-search-field" class="psu-single-product-search__field" name="s" value="' . esc_attr($query) . '" placeholder="' . esc_attr__('Search products&hellip;', 'woocommerce') . '">';
    echo '<input type="hidden" name="post_type" value="product">';
    echo '<button type="submit" class="psu-single-product-search__button" aria-label="' . esc_attr__('Search', 'woocommerce') . '"><svg aria-hidden="true" viewBox="0 0 24 24" focusable="false"><path d="M10.5 5a5.5 5.5 0 1 0 3.47 9.77l3.13 3.13a1 1 0 0 0 1.41-1.41l-3.13-3.13A5.5 5.5 0 0 0 10.5 5Zm0 2a3.5 3.5 0 1 1 0 7 3.5 3.5 0 0 1 0-7Z"/></svg></button>';
    echo '</form>';
}
/** =======================
 *  CSS + JS
 *  ======================= */
add_action('wp_enqueue_scripts', function () {

    wp_enqueue_style('psu-inline', plugins_url('assets/storefront-base.css', __FILE__), [],
        (string) filemtime(__DIR__ . '/assets/storefront-base.css'));

    // Grid nudge (safety)
    wp_register_script('psu-nudge', '', [], false, true);
    wp_enqueue_script('psu-nudge');
    wp_add_inline_script('psu-nudge',
        "window.addEventListener('load',()=>{setTimeout(()=>window.dispatchEvent(new Event('resize')),120);});"
    );
});

/**
 * FORCE alphabetical order for product categories everywhere
 * (fix GeneratePress / server cache behaviour)
 */
add_action('pre_get_posts', function ($q) {
    if (is_admin() || !$q->is_main_query()) return;

    // shop + category pages
    if ((is_shop() || is_product_category()) && empty($_GET['orderby']) && !$q->get('_psu_original_search')) {

        // ❗ важно: именно tax_query
        $q->set('orderby', 'name');
        $q->set('order', 'ASC');
    }
}, 30);
