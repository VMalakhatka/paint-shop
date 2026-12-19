<?php
/** The first storefront page owns its snippet. Leave catalogue variants to Rank Math. */
defined('ABSPATH') || exit;

function psu_is_storefront_home(): bool {
    if (is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)
        || is_feed() || is_preview() || is_404() || is_search() || is_tax() || is_paged()
        || (int) get_query_var('page') > 1 || (int) get_query_var('paged') > 1) return false;

    // Woo may convert the configured front page to a product archive. A separate /shop/ is not home.
    if (!is_front_page() && !(function_exists('is_shop') && is_shop())) return false;
    $path = explode('?', $_SERVER['REQUEST_URI'] ?? '', 2)[0];
    if ($path !== wp_parse_url(home_url('/'), PHP_URL_PATH)) return false;
    foreach (array_keys($_GET) as $key) {
        // Keep campaign visits, but never override search, filters, sorting or pagination.
        if (!preg_match('/^(?:utm_[a-z0-9_]+|gclid|gbraid|wbraid|gad_source|fbclid|msclkid|_gl)$/iD', (string) $key)) return false;
    }

    return true;
}

add_action('wp', static function (): void {
    if (!psu_is_storefront_home()) return;
    $title = __('Lavka Khudozhnyka — art supplies and craft materials in Ukraine', 'paint-shop-ux');
    $description = __('Artist paints, craft supplies and decorative materials from Pébéo, KREUL and Cernit. For artists, makers, studios and shops. Wholesale and retail. Delivery across Ukraine.', 'paint-shop-ux');

    add_filter('rank_math/frontend/title', static fn() => $title, 99);
    add_filter('rank_math/frontend/description', static fn() => $description, 99);
    // WordPress prints this value directly. Run after Rank Math's optional title capitalisation.
    add_filter('pre_get_document_title', static fn() => esc_html($title), 99);
    add_action('wp_head', static function () use ($description): void {
        // Rank Math runs its head at wp_head priority 1 and prints the description there.
        if (!did_action('rank_math/head')) {
            echo '<meta name="description" content="' . esc_attr($description) . '">' . "\n";
        }
    }, 2);
}, 1);
