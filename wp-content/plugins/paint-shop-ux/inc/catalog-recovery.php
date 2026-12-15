<?php
/** Recover known missing catalogue routes after WP has resolved the main query. */
defined('ABSPATH') || exit;

/** Reject ambiguous path separators, dot segments, malformed escapes and subdirectory escapes. */
function psu_catalog_route(string $path): string {
    $base = trailingslashit((string) wp_parse_url(home_url('/'), PHP_URL_PATH));
    if (strlen($path) > 2048 || !str_starts_with($path, $base)
        || preg_match('~%2f|%5c~i', $path)) return '';
    $route = rawurldecode(substr($path, strlen($base)));
    if (!preg_match('~^[\p{L}\p{N}_-]+(?:/[\p{L}\p{N}_-]+)*/?$~uD', $route)) return '';
    return rtrim($route, '/');
}

/** Match the exact current permalink, including ancestors. Never forward a request URL. */
function psu_catalog_link_matches($url, string $route): bool {
    if (!is_string($url) || !str_starts_with($url, home_url('/'))) return false;
    $parts = wp_parse_url($url);
    return is_array($parts) && !isset($parts['query']) && !isset($parts['fragment'])
        && psu_catalog_route($parts['path'] ?? '') === $route;
}

function psu_catalog_brand_visible(int $id): bool {
    // The supplier list also enforces Woo's public count, including in CLI tests.
    if (!function_exists('psu_catalog_supplier_terms')
        || !in_array($id, wp_list_pluck(psu_catalog_supplier_terms(true), 'term_id'), true)) return false;
    $visibility = wc_get_product_visibility_term_ids();
    $hidden = [$visibility['exclude-from-catalog'] ?? 0];
    if (get_option('woocommerce_hide_out_of_stock_items') === 'yes') $hidden[] = $visibility['outofstock'] ?? 0;
    return (bool) get_posts([
        'post_type' => 'product', 'post_status' => 'publish', 'has_password' => false,
        'fields' => 'ids', 'posts_per_page' => 1, 'orderby' => 'none',
        'update_post_meta_cache' => false, 'update_post_term_cache' => false,
        'tax_query' => [
            ['taxonomy' => 'product_brand', 'terms' => [$id], 'include_children' => false],
            ['taxonomy' => 'product_visibility', 'field' => 'term_taxonomy_id',
                'terms' => array_filter($hidden), 'operator' => 'NOT IN'],
            ['taxonomy' => 'product_cat', 'field' => 'slug', 'terms' => ['a-neisp'], 'operator' => 'NOT IN'],
        ],
    ]);
}

/** Return a local Location and HTTP status, or leave the request to WordPress. */
function psu_catalog_recovery_target(string $uri): array {
    [$path, $query] = array_pad(explode('?', $uri, 2), 2, '');
    $source = psu_catalog_route($path);
    if ($source === '') return [];
    if (in_array($source, ['contact', 'contact-us', 'contactus'], true)) {
        if ($query !== '') return [];
        $slug = 'kontakty-ta-rekvizyty';
        $page = get_page_by_path($slug, OBJECT, ['page']);
        if (!$page || $page->post_status !== 'publish' || $page->post_password !== '') return [];
        $url = get_permalink($page);
        return psu_catalog_link_matches($url, $slug) ? [$url, 301] : [];
    }
    if (!function_exists('wc_get_product_visibility_term_ids')) return [];
    if ($source === 'register' || $source === 'category') {
        if ($query !== '') return [];
        $register = $source === 'register';
        if ($register && (is_user_logged_in() || get_option('woocommerce_enable_myaccount_registration') !== 'yes')) return [];
        $id = wc_get_page_id($register ? 'myaccount' : 'shop');
        $page = $id > 0 ? get_post($id) : null;
        if (!$page || $page->post_type !== 'page' || $page->post_status !== 'publish' || $page->post_password !== '') return [];
        $url = get_permalink($page);
        if (!is_string($url) || !str_starts_with($url, home_url('/'))) return [];
        $route = psu_catalog_route((string) wp_parse_url($url, PHP_URL_PATH));
        if ($route === $source || ($route === '' && ($register || $url !== home_url('/')))) return [];
        return [$url, 302];
    }
    // Preserve a valid explicit page size. Never strip filters, searches or cart actions.
    if ($query !== '') {
        if (!preg_match('~^(pp|per_page)=([1-9][0-9]{0,2})$~D', $query, $size)) return [];
        $n = (int) $size[2];
        if ($size[1] === 'pp' ? ($n < 6 || $n > 120) : $n > 200) return [];
    }
    if (preg_match('~^((?:category|brand)/.+)/page/([1-9][0-9]{0,5})$~D', $source, $match)) {
        // Stock and page size can change. A valid page bypasses this entire 404 handler.
        $route = $match[1];
        $status = 302;
    } elseif (str_starts_with($source, 'category/') || str_starts_with($source, 'product-category/')) {
        $aliases = require __DIR__ . '/catalog-aliases.php';
        if (!isset($aliases[$source])) return [];
        $route = $aliases[$source];
        $status = 301;
    } else {
        return [];
    }

    $brand = str_starts_with($route, 'brand/');
    if (!$brand && in_array('a-neisp', explode('/', $route), true)) return [];
    $term = get_term_by('slug', substr($route, strrpos($route, '/') + 1), $brand ? 'product_brand' : 'product_cat');
    if (!$term || is_wp_error($term)) return [];
    $url = get_term_link($term);
    if (!psu_catalog_link_matches($url, $route)) return [];
    $id = (int) $term->term_id;
    if ($brand) {
        if (!psu_catalog_brand_visible($id)) return [];
    } else {
        $index = PSU_Category_Menu::index();
        if (!is_array($index) || empty($index['visible'][$id]) || isset($index['blocked'][$id])) return [];
    }
    return [$url . ($query === '' ? '' : '?' . $query), $status];
}

function psu_recover_catalog_404(): void {
    if (!is_404() || !in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)
        || is_admin() || wp_doing_ajax() || is_feed() || is_embed() || is_preview()
        || (defined('REST_REQUEST') && REST_REQUEST)) return;
    $target = psu_catalog_recovery_target(wp_unslash($_SERVER['REQUEST_URI'] ?? ''));
    if ($target && wp_safe_redirect($target[0], $target[1], 'Paint Shop UX')) exit;
}
add_action('template_redirect', 'psu_recover_catalog_404', 5);
