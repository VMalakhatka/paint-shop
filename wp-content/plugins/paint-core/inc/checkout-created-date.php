<?php
/** Keep the checkout creation instant independent of the display time zone. */
defined('ABSPATH') || exit;

function pc_checkout_set_created_date(WC_Order $order, $data): void {
    // A resumed checkout can reuse a pending order. Never reset its creation time.
    if ($order->get_id() || $order->get_date_created('edit')) return;
    // WooCommerce converts Unix seconds to the store time zone on display.
    $order->set_date_created(time());
}
add_action('woocommerce_checkout_create_order', 'pc_checkout_set_created_date', 10, 2);
