<?php
/** Review eligibility is tied to the customer's own WooCommerce order line. */
defined('ABSPATH') || exit;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;

final class PSU_Product_Review_Orders {
    private const STATUSES = ['processing', 'completed'];
    private static $purchases = [];
    private static $primed = [];

    public static function boot(): void {
        add_action('woocommerce_order_item_meta_end', [self::class, 'order_link'], 20, 4);
    }

    /**
     * Ask the authoritative order store, not the async reporting lookup or
     * wc_customer_bought_product's cached list of all products. A status, line
     * or customer can change without altering the customer's order count.
     * Each warehouse order stands on its own. Never inherit a sibling's status.
     */
    public static function eligible(int $product_id, bool $fresh = false): bool {
        global $wpdb;
        $customer = get_current_user_id();
        if ($product_id < 1 || $customer < 1 || !class_exists(OrderUtil::class)) return false;
        $key = get_current_blog_id() . ':' . $customer . ':' . $product_id;
        if (!$fresh && isset(self::$purchases[$key])) return self::$purchases[$key];

        if (OrderUtil::custom_orders_table_usage_is_enabled()) {
            $from = OrdersTableDataStore::get_orders_table_name() . ' AS o';
            $where = "o.type = 'shop_order' AND o.customer_id = %d AND o.status";
        } else {
            $from = "{$wpdb->posts} AS o JOIN {$wpdb->postmeta} AS owner
                ON owner.post_id = o.ID AND owner.meta_key = '_customer_user'";
            $where = "o.post_type = 'shop_order' AND owner.meta_value = %s AND o.post_status";
        }

        // Woo stores the reviewable parent ID in _product_id for variations too.
        $sql = "SELECT 1 FROM $from
            JOIN {$wpdb->prefix}woocommerce_order_items AS i ON i.order_id = o.ID
            JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS product ON product.order_item_id = i.order_item_id
            JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS qty ON qty.order_item_id = i.order_item_id
            WHERE $where IN (%s, %s)
            AND i.order_item_type = 'line_item'
            AND product.meta_key = '_product_id' AND product.meta_value = %s
            AND qty.meta_key = '_qty' AND CAST(qty.meta_value AS DECIMAL(20,6)) > 0
            LIMIT 1";
        $query = $wpdb->prepare($sql, $customer, 'wc-' . self::STATUSES[0], 'wc-' . self::STATUSES[1], $product_id);
        return self::$purchases[$key] = (int) $wpdb->get_var($query) === 1;
    }

    /** Load each order's products and the owner's reviews once, even for large split orders. */
    private static function prime(WC_Order $order): void {
        $key = get_current_blog_id() . ':' . get_current_user_id() . ':' . $order->get_id();
        if (isset(self::$primed[$key])) return;
        self::$primed[$key] = true;
        $ids = [];
        foreach ($order->get_items('line_item') as $item) {
            $id = (int) $item->get_product_id();
            if ($id > 0) $ids[$id] = $id;
        }
        if (!$ids) return;
        _prime_post_caches(array_values($ids), true, true);
        PSU_Product_Reviews::prime_own(array_values($ids));
    }

    /** The same item hook also runs in emails, order tracking and the thank-you table. */
    public static function order_link($item_id, $item, $order, $plain): void {
        if ($plain || is_admin() || !doing_action('woocommerce_view_order') || doing_action('woocommerce_email_order_details')
            || !is_account_page() || !is_wc_endpoint_url('view-order')) return;
        $customer = get_current_user_id();
        if (!$customer || !$order instanceof WC_Order || $order->get_type() !== 'shop_order'
            || (int) $order->get_customer_id() !== $customer || !$order->has_status(self::STATUSES)
            || !$item instanceof WC_Order_Item_Product || (int) $item->get_order_id() !== (int) $order->get_id()
            || (int) $item_id !== (int) $item->get_id() || $item->get_quantity() <= 0) return;

        // The current line is the purchase proof. Do not query order history per product.
        self::prime($order);
        $product_id = (int) $item->get_product_id();
        if ($product_id < 1 || !PSU_Product_Reviews::enabled($product_id)) return;
        $url = get_permalink($product_id);
        if (!$url) return;
        $label = PSU_Product_Reviews::own($product_id)
            ? __('My review', 'paint-shop-ux') : __('Rate this product', 'paint-shop-ux');
        echo '<div><a class="psu-product-review-order-link" href="' . esc_url($url . '#reviews') . '">'
            . esc_html($label) . '</a></div>';
    }
}
