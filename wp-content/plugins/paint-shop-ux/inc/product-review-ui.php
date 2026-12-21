<?php
/** Product review entry point and the buyer's own form inside Woo's reviews tab. */
if (!defined('ABSPATH')) exit;

final class PSU_Product_Review_UI {
    public static function boot(): void {
        add_action('wp_enqueue_scripts', [self::class, 'styles'], 115);
        add_action('woocommerce_single_product_summary', [self::class, 'summary'], 7);
    }

    public static function styles(): void {
        if (!function_exists('is_product') || !is_product() || !PSU_Product_Reviews::enabled((int) get_queried_object_id())) return;

        $plugin = dirname(__DIR__);
        wp_enqueue_style('psu-product-reviews', plugins_url('assets/product-reviews.css', $plugin . '/paint-shop-ux.php'),
            [], (string) filemtime($plugin . '/assets/product-reviews.css'));
    }

    public static function summary(): void {
        global $product;
        if (!$product instanceof WC_Product || !is_product() || $product->get_id() !== (int) get_queried_object_id()) return;
        $id = $product->get_id();
        if (!PSU_Product_Reviews::enabled($id)) return;

        // Woo keeps its own aggregate rating and opens the correct tab for this anchor.
        if (is_user_logged_in() && PSU_Product_Reviews::eligible($id)) {
            if (PSU_Product_Reviews::own($id)) {
                $label = __('Edit your review', 'paint-shop-ux');
            } else {
                $label = $product->get_review_count() ? __('Rate this product', 'paint-shop-ux') : __('Leave the first review', 'paint-shop-ux');
            }
        } else {
            $label = __('Product reviews', 'paint-shop-ux');
        }
        ?>
        <div class="psu-review-action">
            <a class="woocommerce-review-link" href="#reviews"><?php echo esc_html($label); ?></a>
        </div>
        <?php
    }

    public static function form(WC_Product $product): void {
        $id = $product->get_id();
        if (!PSU_Product_Reviews::enabled($id)) return;

        $notice = PSU_Product_Reviews::notice($id);
        if ($notice !== '') {
            echo '<p class="psu-review-notice" role="status">' . esc_html($notice) . '</p>';
        }
        if (!is_user_logged_in() || !PSU_Product_Reviews::eligible($id)) {
            echo '<p>' . esc_html__('Only customers with a processing or completed order for this product can leave a review.', 'paint-shop-ux') . '</p>';
            if (!is_user_logged_in()) {
                echo '<a class="psu-review-button" href="' . esc_url(PSU_Product_Reviews::login_url($id)) . '">'
                    . esc_html__('Sign in to rate this product', 'paint-shop-ux') . '</a>';
            }
            return;
        }

        $own = PSU_Product_Reviews::own($id);
        $review_id = (int) ($own->comment_ID ?? 0);
        $draft = PSU_Product_Reviews::draft($id);
        $text = $draft['text'] ?? $own->comment_content ?? '';
        $rating = (int) ($draft['rating'] ?? ($review_id ? get_comment_meta($review_id, 'rating', true) : 0));
        ?>
        <form class="psu-review-form" aria-labelledby="psu-review-heading" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="psu_product_review">
            <input type="hidden" name="product_id" value="<?php echo (int) $id; ?>">
            <input type="hidden" name="review_id" value="<?php echo $review_id; ?>">
            <?php wp_nonce_field('psu_product_review_' . $id . '_' . $review_id, 'psu_review_nonce', false); ?>
            <h3 id="psu-review-heading"><?php echo $own ? esc_html__('Edit your review', 'paint-shop-ux') : esc_html__('Rate this product', 'paint-shop-ux'); ?></h3>
            <?php if ($own) : ?>
                <p class="psu-review-status"><?php echo (string) $own->comment_approved === '1'
                    ? esc_html__('Your review is published.', 'paint-shop-ux')
                    : esc_html__('Your review is awaiting moderation.', 'paint-shop-ux'); ?></p>
            <?php endif; ?>
            <fieldset>
                <legend><?php echo esc_html__('Your rating', 'paint-shop-ux'); ?></legend>
                <div class="psu-review-stars">
                    <?php for ($star = 1; $star <= 5; $star++) : ?>
                        <label>
                            <input type="radio" name="rating" value="<?php echo $star; ?>" required <?php checked($rating, $star); ?>
                                aria-label="<?php
                                /* translators: %d is the number of stars selected, from 1 to 5. */
                                echo esc_attr(sprintf(__('%d out of 5', 'paint-shop-ux'), $star)); ?>">
                            <svg viewBox="0 0 24 24" width="32" height="32" aria-hidden="true" focusable="false">
                                <path d="M12 2l3 6.5 7 1-5 5 1.2 7L12 18l-6.2 3.5L7 14.5l-5-5 7-1z" stroke-width="1.5" stroke-linejoin="round"/>
                            </svg>
                        </label>
                    <?php endfor; ?>
                </div>
            </fieldset>
            <label for="psu-review-text"><?php echo esc_html__('Your review', 'paint-shop-ux'); ?></label>
            <p id="psu-review-hint"><?php echo esc_html__('Share your experience with this product. Please omit links and contact details.', 'paint-shop-ux'); ?></p>
            <textarea id="psu-review-text" name="review_text" aria-describedby="psu-review-hint" rows="4" maxlength="3000" required><?php echo esc_textarea($text); ?></textarea>
            <p><?php echo esc_html__('All ratings are welcome. New and edited reviews are published after moderation.', 'paint-shop-ux'); ?></p>
            <button type="submit" class="psu-review-button"><?php echo esc_html__('Submit for moderation', 'paint-shop-ux'); ?></button>
            <?php if (function_exists('pc_wholesale_customer_can_access') && pc_wholesale_customer_can_access() && function_exists('pc_wholesale_help_url')) : ?>
                <a class="psu-review-help" href="<?php echo esc_url(pc_wholesale_help_url('vidhuky')); ?>" target="_blank" rel="noopener">
                    <?php echo esc_html__('How to leave a review', 'paint-shop-ux'); ?>
                </a>
            <?php endif; ?>
        </form>
        <?php
    }
}
