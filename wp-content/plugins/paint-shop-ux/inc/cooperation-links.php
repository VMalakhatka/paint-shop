<?php
/** The offer is part of the original document. No DOM insertion or customer data in links. */
defined('ABSPATH') || exit;

// Fail closed if this settings module is missing. Other plugins can still veto later.
add_filter('pcoe_maker_guest_enabled', [PSU_Cooperation::class, 'guest_enabled'], 5, 0);

add_action('wp', static function (): void {
    if (is_admin() || wp_doing_ajax() || is_feed() || is_404() || is_search()
        || !function_exists('is_product_category') || (!is_product_category() && !is_product())) return;
    $id = get_queried_object_id();
    if (!$id) return;
    if (is_product_category()) {
        if (function_exists('psu_catalog_search_text') && psu_catalog_search_text() !== '') return;
        $placement = 'category';
        $offer = PSU_Cooperation::for_terms([$id], $placement);
    } else {
        if (get_post_status($id) !== 'publish' || post_password_required($id)) return;
        $terms = get_the_terms($id, 'product_cat');
        if (!$terms || is_wp_error($terms)) return;
        $placement = 'product';
        $offer = PSU_Cooperation::for_terms(wp_list_pluck($terms, 'term_id'), $placement, $id);
    }
    if (!$offer) return;

    add_action('wp_enqueue_scripts', static function (): void {
        $path = 'assets/cooperation-links.css';
        wp_enqueue_style('psu-cooperation-links', plugins_url($path, dirname(__DIR__) . '/paint-shop-ux.php'),
            [], (string) filemtime(dirname(__DIR__) . '/' . $path));
    }, 120);

    $category = $placement === 'category';
    // Inside the archive header before the term description, or below the single product metadata.
    add_action($category ? 'woocommerce_archive_description' : 'woocommerce_single_product_summary',
        static function () use ($offer, $id, $placement, $category): void {
            static $shown = false;
            if ($shown || $id !== get_queried_object_id() || ($category ? wc_get_loop_prop('is_shortcode') : get_the_ID() !== $id)) return;
            $shown = true;
            ?>
            <div class="<?php echo $category ? 'psu-cooperation-slot' : 'psu-cooperation-note'; ?>">
                <?php if (!$category && $offer['intro'] !== ''): ?>
                    <span><?php echo esc_html($offer['intro']); ?></span>
                <?php endif; ?>
                <a class="psu-cooperation-link" data-offer="<?php echo esc_attr($offer['key']); ?>"
                   data-placement="<?php echo esc_attr($placement); ?>" href="<?php echo esc_url($offer['url']); ?>">
                    <span><?php echo esc_html($offer['label']); ?></span>
                    <svg width="16" height="16" aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor"
                         stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 10h14m-6-6 6 6-6 6"/></svg>
                </a>
            </div>
            <?php
        }, $category ? 1 : 98);
});

/** A manual opt-out for existing partners, independent of price rules and user roles. */
function psu_cooperation_customer($user): bool {
    if (!$user || !current_user_can('manage_woocommerce') || !current_user_can('edit_user', $user->ID)) return false;
    return in_array(PSU_Cooperation::customer_audience($user), ['retail', 'wholesale'], true);
}

add_action('edit_user_profile', static function ($user): void {
    if (!psu_cooperation_customer($user)) return;
    wp_nonce_field('psu_partner_' . $user->ID, '_psu_partner_nonce', false);
    ?>
    <h2><?php esc_html_e('Cooperation', 'paint-shop-ux'); ?></h2>
    <p><label><input type="checkbox" name="psu_maker_partner" value="yes"
        <?php checked(get_user_meta($user->ID, '_pcoe_maker_partner', true), 'yes'); ?>>
        <?php esc_html_e('Already a maker partner. Hide the maker offer in categories and on product pages for this account.', 'paint-shop-ux'); ?></label></p>
    <p class="description"><?php esc_html_e('This setting does not change the customer’s role, prices or discount.', 'paint-shop-ux'); ?></p>
    <?php
});

add_action('profile_update', static function ($id): void {
    $nonce = $_POST['_psu_partner_nonce'] ?? '';
    if (!$nonce || !is_string($nonce) || !wp_verify_nonce(wp_unslash($nonce), 'psu_partner_' . $id)
        || !psu_cooperation_customer(get_userdata($id))) return;
    if (($_POST['psu_maker_partner'] ?? '') === 'yes') update_user_meta($id, '_pcoe_maker_partner', 'yes');
    else delete_user_meta($id, '_pcoe_maker_partner');
});
