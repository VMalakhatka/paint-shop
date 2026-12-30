<?php
/** Folio status 0 sets BOTH WooCommerce exclusions. Stock is a separate signal. */
defined('ABSPATH') || exit;

final class PSU_Hidden_Products {
    private const FLAGS = ['exclude-from-catalog', 'exclude-from-search'];
    private static $blocked = false;

    /** WooCommerce returns term_taxonomy_ids, as used in term_relationships. */
    public static function flags(): array {
        if (!function_exists('wc_get_product_visibility_term_ids') || !taxonomy_exists('product_visibility')) return [];
        $terms = wc_get_product_visibility_term_ids();
        $ids = array_map(static fn($slug) => (int) ($terms[$slug] ?? 0), self::FLAGS);
        return min($ids) > 0 && $ids[0] !== $ids[1] ? $ids : [];
    }

    public static function hidden($id): bool {
        if ((int) $id < 1) return false;
        $post = get_post((int) $id);
        if ($post && $post->post_type === 'product_variation') {
            $post = $post->post_parent ? get_post($post->post_parent) : null;
        }
        if (!$post || $post->post_type !== 'product') return false;
        $terms = get_the_terms($post, 'product_visibility');
        return is_array($terms) && !array_diff(self::FLAGS, wp_list_pluck($terms, 'slug'));
    }

    public static function blocked(): bool {
        return self::$blocked;
    }

    /** Before WP registers globals, canonical redirects, theme rendering and product schema. */
    public static function handle_page($handled, $query) {
        if (is_admin() || !$query->is_main_query()) return $handled;
        // A bare ?p=ID may have no queried object but still trigger a permalink redirect.
        $id = $query->is_singular(['product', 'product_variation']) ? $query->get_queried_object_id() : 0;
        if (!$id && !$query->posts) $id = absint($query->get('p'));
        if (!$id || !self::hidden($id)) return $handled;

        self::$blocked = true;
        // Remember the feed flag before set_404 clears the query. A normal product
        // GET keeps the theme's search / navigation, even for an old bookmark.
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method === 'HEAD' || ($method === 'GET' && !empty($query->is_feed))) {
            add_action('template_redirect', [self::class, 'empty_404'], -1000);
        }
        $query->posts = [];
        $query->post = $query->queried_object = null;
        $query->post_count = $query->found_posts = $query->max_num_pages = $query->queried_object_id = 0;
        $query->set_404();
        $query->is_feed = false;
        remove_action('template_redirect', 'redirect_canonical');
        remove_action('template_redirect', 'wp_old_slug_redirect');
        remove_action('template_redirect', 'psu_recover_catalog_404', 5);
        status_header(404);
        nocache_headers();
        if (!headers_sent()) header('X-Robots-Tag: noindex', true);
        return true;
    }

    /** Skip the expensive theme and related product widgets for bodyless responses. */
    public static function empty_404(): void {
        if (!self::$blocked) return;
        status_header(404);
        nocache_headers();
        if (!headers_sent()) header('X-Robots-Tag: noindex', true);
        exit;
    }

    public static function embeddable($allowed, $post) {
        return $allowed && !self::hidden($post->ID);
    }

    /** Store API returns published products directly by ID and slug, even when hidden. */
    public static function store_response($response, $handler, $request) {
        if (!$response instanceof WP_REST_Response || !in_array($request->get_method(), ['GET', 'HEAD'], true)) return $response;
        $route = rtrim($request->get_route(), '/');
        if (!preg_match('~^/wc/store/(?:v1/)?products(?:/[^/]+)?$~', $route)) return $response;
        $data = $response->get_data();
        if (!is_array($data)) return $response;
        $params = $request->get_url_params();
        if (isset($params['id']) || isset($params['slug'])) {
            if (!empty($data['id']) && self::hidden($data['id'])) {
                return new WP_Error('woocommerce_rest_product_invalid_id', __('Invalid product ID.', 'woocommerce'), ['status' => 404]);
            }
        } elseif (in_array($route, ['/wc/store/v1/products', '/wc/store/products'], true)) {
            // Also cover collections requested explicitly with catalog_visibility=hidden/any.
            $response->set_data(array_values(array_filter($data, static function ($item) {
                return empty($item['id']) || !self::hidden($item['id']);
            })));
        }
        return $response;
    }

    public static function allow_add($allowed, $product_id) {
        return $allowed && !self::hidden($product_id);
    }

    /** WordPress fallback when its core product sitemaps are active. */
    public static function core_sitemap($args, $type) {
        if ($type !== 'product' || !taxonomy_exists('product_visibility')) return $args;
        $visible = ['relation' => 'OR'];
        foreach (self::FLAGS as $flag) {
            $visible[] = ['taxonomy' => 'product_visibility', 'field' => 'slug', 'terms' => [$flag], 'operator' => 'NOT IN'];
        }
        $args['tax_query'] = empty($args['tax_query']) ? $visible : ['relation' => 'AND', $args['tax_query'], $visible];
        return $args;
    }
}

add_filter('pre_handle_404', ['PSU_Hidden_Products', 'handle_page'], 1, 2);
add_filter('is_post_embeddable', ['PSU_Hidden_Products', 'embeddable'], 20, 2);
add_filter('rest_request_after_callbacks', ['PSU_Hidden_Products', 'store_response'], 20, 3);
add_filter('woocommerce_add_to_cart_validation', ['PSU_Hidden_Products', 'allow_add'], 20, 2);
add_filter('wp_sitemaps_posts_query_args', ['PSU_Hidden_Products', 'core_sitemap'], 20, 2);
