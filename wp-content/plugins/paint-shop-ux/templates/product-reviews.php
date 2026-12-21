<?php
/** Keep WooCommerce review output, ratings and replies. Only our checked form can post. */
defined('ABSPATH') || exit;
global $product;
if (!$product instanceof WC_Product || !comments_open($product->get_id())) return;
?>
<div id="reviews" class="woocommerce-Reviews">
    <div id="comments">
        <h2 class="woocommerce-Reviews-title"><?php esc_html_e('Reviews', 'woocommerce'); ?></h2>
        <?php if (have_comments()) : ?>
            <ol class="commentlist">
                <?php
                add_filter('gettext_woocommerce', [PSU_Product_Reviews::class, 'verified_label'], 10, 2);
                wp_list_comments(apply_filters('woocommerce_product_review_list_args', ['callback' => 'woocommerce_comments']));
                remove_filter('gettext_woocommerce', [PSU_Product_Reviews::class, 'verified_label']);
                ?>
            </ol>
            <?php if (get_comment_pages_count() > 1 && get_option('page_comments')) : ?>
                <nav class="woocommerce-pagination">
                    <?php paginate_comments_links(apply_filters('woocommerce_comment_pagination_args', ['type' => 'list'])); ?>
                </nav>
            <?php endif; ?>
        <?php else : ?>
            <p class="woocommerce-noreviews"><?php esc_html_e('No reviews yet.', 'paint-shop-ux'); ?></p>
        <?php endif; ?>
    </div>
    <?php PSU_Product_Review_UI::form($product); ?>
</div>
