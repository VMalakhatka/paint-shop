<?php
/** Moderated WooCommerce product reviews tied to an account and a real order line. */
defined('ABSPATH') || exit;

final class PSU_Product_Reviews {
    private static $mine = [];
    private static $notices = [];

    public static function boot(): void {
        add_filter('comments_template', [self::class, 'template'], 99);
        add_filter('comments_template_query_args', [self::class, 'approved_only']);
        add_filter('comments_template_top_level_query_args', [self::class, 'approved_only']);
        add_action('woocommerce_login_form_end', [self::class, 'return_field']);
        add_filter('woocommerce_login_redirect', [self::class, 'after_login'], 30);
        add_action('admin_post_psu_product_review', [self::class, 'submit']);
        add_action('admin_post_nopriv_psu_product_review', [self::class, 'submit']);
        // WP posts, XML-RPC and the REST controller must not create parallel reviews.
        add_filter('pre_comment_approved', [self::class, 'guard'], PHP_INT_MAX, 2);
        add_filter('rest_pre_insert_comment', [self::class, 'guard_rest'], PHP_INT_MAX);
    }

    public static function enabled(int $product_id): bool {
        return $product_id > 0 && get_post_type($product_id) === 'product'
            && get_post_status($product_id) === 'publish' && !post_password_required($product_id)
            && wc_review_ratings_enabled()
            && comments_open($product_id) && !PSU_Hidden_Products::hidden($product_id)
            && !PSU_Archive_Sitemap::contains_product($product_id);
    }

    public static function eligible(int $product_id): bool {
        return is_user_logged_in() && PSU_Product_Review_Orders::eligible($product_id);
    }

    private static function scope(): string {
        return get_current_blog_id() . ':' . get_current_user_id() . ':';
    }

    public static function prime_own(array $ids): void {
        if (!is_user_logged_in()) return;
        $scope = self::scope();
        $missing = [];
        foreach ($ids as $id) {
            if ($id > 0 && !array_key_exists($scope . $id, self::$mine)) {
                $missing[] = (int) $id;
                self::$mine[$scope . $id] = null;
            }
        }
        if (!$missing) return;
        $comments = get_comments([
            'post__in' => $missing, 'user_id' => get_current_user_id(), 'parent' => 0,
            'type__in' => ['comment', 'review'], 'status' => ['approve', 'hold'],
            'orderby' => 'comment_ID', 'order' => 'ASC',
        ]);
        foreach ($comments as $comment) {
            self::$mine[$scope . $comment->comment_post_ID] = $comment;
        }
    }

    public static function own(int $product_id): ?WP_Comment {
        if (!is_user_logged_in()) return null;
        self::prime_own([$product_id]);
        return self::$mine[self::scope() . $product_id] ?? null;
    }

    public static function template($template) {
        return is_singular('product') && get_the_ID() === get_queried_object_id()
            ? dirname(__DIR__) . '/templates/product-reviews.php' : $template;
    }

    public static function approved_only(array $args): array {
        if (!empty($args['post_id']) && get_post_type($args['post_id']) === 'product') {
            $args['status'] = 'approve';
            // Keep replies with their parent, even when the discussion setting is flat.
            if (!empty($args['count'])) $args['parent'] = 0;
            else $args['hierarchical'] = 'threaded';
            unset($args['include_unapproved']);
        }
        return $args;
    }

    public static function verified_label($translation, $original) {
        return $original === 'verified owner' ? __('Verified purchase', 'paint-shop-ux') : $translation;
    }

    /** Only moderators may reply to an existing review on that same product. */
    public static function guard($result, array $data) {
        $id = (int) ($data['comment_post_ID'] ?? 0);
        if (!$id || get_post_type($id) !== 'product' || is_wp_error($result)) return $result;
        if (!empty($data['comment_parent']) && (current_user_can('moderate_comments') || current_user_can('manage_woocommerce'))) {
            $parent = get_comment((int) $data['comment_parent']);
            if ($parent && (int) $parent->comment_post_ID === $id) return $result;
        }
        // wp-comments-post.php casts error data to an integer, REST needs an array.
        $status = defined('REST_REQUEST') && REST_REQUEST ? ['status' => 403] : 403;
        return new WP_Error('psu_review_form', __('Please use the review form on the product page.', 'paint-shop-ux'), $status);
    }

    public static function guard_rest($data) {
        return is_wp_error($data) ? $data : self::guard($data, (array) $data);
    }

    private static function number(array $input, string $key): int {
        $value = $input[$key] ?? '';
        return is_scalar($value) && ctype_digit((string) $value) ? (int) $value : 0;
    }

    public static function login_url(int $product_id): string {
        return add_query_arg('psu_review_product', $product_id, wc_get_page_permalink('myaccount'));
    }

    public static function return_field(): void {
        $id = self::number($_POST, 'psu_review_product') ?: self::number($_GET, 'psu_review_product');
        if (self::enabled($id)) echo '<input type="hidden" name="psu_review_product" value="' . $id . '">';
    }

    public static function after_login($redirect) {
        $id = self::number($_POST, 'psu_review_product');
        $url = self::enabled($id) ? get_permalink($id) : false;
        return $url ? $url . '#reviews' : $redirect;
    }

    private static function has_link(string $raw): bool {
        $text = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[\p{Cf}]/u', '', $text);
        return (bool) preg_match('~(?:[a-z][a-z0-9+.-]*://|//\S|www\.|(?:mailto|tel):|<\s*a\b|(?:href|src)\s*=|'
            . '[\p{L}\d-]+\.(?:[a-z]{2,63}|xn--[a-z\d-]+|укр|рф)(?![\p{L}\d-]))~iu', $text);
    }

    private static function text(array $input): string {
        $raw = is_string($input['review_text'] ?? null) ? $input['review_text'] : '';
        return preg_replace('/^[\s\p{Cf}]+|[\s\p{Cf}]+$/u', '', sanitize_textarea_field($raw));
    }

    /** Unslashed form input. Never trust a posted identity, verification flag, status or author. */
    public static function save(array $input): string {
        global $wpdb;
        $id = self::number($input, 'product_id');
        $review = self::number($input, 'review_id');
        $nonce = $input['psu_review_nonce'] ?? '';
        if (!is_user_logged_in() || !$id || !is_scalar($input['review_id'] ?? null)
            || (string) $input['review_id'] !== (string) $review || !is_string($nonce)
            || !wp_verify_nonce($nonce, 'psu_product_review_' . $id . '_' . $review)
            || !self::enabled($id) || !PSU_Product_Review_Orders::eligible($id, true)) return 'denied';

        $rating = $input['rating'] ?? '';
        $text = self::text($input);
        if (!is_scalar($rating) || !preg_match('/^[1-5]$/D', (string) $rating)
            || $text === '' || mb_strlen($text, 'UTF-8') > 3000) return 'invalid';
        if (self::has_link($input['review_text']) || self::has_link($text)) return 'links';

        // Serialize two simultaneous submissions, including a retry from a stale browser tab.
        $key = 'psu_review_' . md5($wpdb->prefix . '|' . self::scope() . $id);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 1)', $key)) !== 1) return 'retry';
        try {
            // Read authoritative ownership inside the lock, bypassing cached comment queries.
            $current = $wpdb->get_var($wpdb->prepare(
                "SELECT comment_ID FROM {$wpdb->comments} WHERE user_id = %d AND comment_post_ID = %d
                 AND comment_parent = 0 AND comment_type IN ('review','comment','')
                 AND comment_approved IN ('0','1') ORDER BY comment_ID DESC LIMIT 1",
                get_current_user_id(), $id
            ));
            if ($wpdb->last_error || (int) $current !== $review) return 'retry';

            $data = [
                'comment_content' => $text, 'comment_approved' => 0,
                'comment_meta' => ['rating' => (int) $rating, 'verified' => 1],
            ];
            if ($review) {
                $updated = wp_update_comment(wp_slash($data + ['comment_ID' => $review]), true);
                // Zero affected rows is valid for a change to the rating alone.
                if (is_wp_error($updated) || $updated === false) return 'retry';
            } else {
                $review = wp_insert_comment(wp_slash($data + [
                    'comment_post_ID' => $id, 'comment_type' => 'review', 'comment_parent' => 0,
                    'user_id' => get_current_user_id(), 'comment_author' => __('Shop customer', 'paint-shop-ux'),
                ]));
            }
            unset(self::$mine[self::scope() . $id]);
            if (!$review || (int) get_comment_meta($review, 'rating', true) !== (int) $rating
                || (int) get_comment_meta($review, 'verified', true) !== 1) return 'retry';
            return 'saved';
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
        }
    }

    public static function submit(): void {
        $input = wp_unslash($_POST);
        $id = self::number($input, 'product_id');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !self::enabled($id)) {
            wp_die(esc_html__('Please use the review form on the product page.', 'paint-shop-ux'), '', ['response' => 403]);
        }
        if (!is_user_logged_in()) {
            wp_safe_redirect(self::login_url($id), 303);
            exit;
        }
        $code = self::save($input);
        $flash = ['code' => $code];
        if ($code !== 'saved' && $code !== 'denied') {
            $rating = self::number($input, 'rating');
            $flash['draft'] = ['rating' => $rating, 'text' => mb_substr(self::text($input), 0, 3000, 'UTF-8')];
        }
        // Only a random reference in the URL. No review text, order number or customer ID.
        $token = wp_generate_password(24, false, false);
        set_transient('psu_review_' . self::scope() . $id . '_' . $token, $flash, 5 * MINUTE_IN_SECONDS);
        wp_safe_redirect(add_query_arg('psu_review', $token, get_permalink($id)) . '#reviews', 303);
        exit;
    }

    private static function flash(int $id): array {
        $token = $_GET['psu_review'] ?? '';
        if (!is_user_logged_in() || !is_string($token) || !preg_match('/^[A-Za-z0-9]{24}$/D', $token)) return [];
        $key = 'psu_review_' . self::scope() . $id . '_' . $token;
        if (!isset(self::$notices[$key])) {
            $value = get_transient($key);
            if ($value !== false) delete_transient($key);
            self::$notices[$key] = is_array($value) ? $value : [];
        }
        return self::$notices[$key];
    }

    public static function draft(int $id): ?array {
        return self::flash($id)['draft'] ?? null;
    }

    public static function notice(int $id): string {
        return match (self::flash($id)['code'] ?? '') {
            '' => '',
            'saved' => __('Thank you! Your review is awaiting moderation.', 'paint-shop-ux'),
            'invalid' => __('Choose a rating from 1 to 5 and write up to 3,000 characters.', 'paint-shop-ux'),
            'links' => __('Please remove links from your review.', 'paint-shop-ux'),
            default => __('Please refresh the page and try again.', 'paint-shop-ux'),
        };
    }
}
