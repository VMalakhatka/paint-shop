<?php
/** One BACS checkout notification for the purchase, never a bill per warehouse. */
defined('ABSPATH') || exit;

final class PC_Folio_BACS_Mail {
    private const EVENT = 'pc_folio_bacs_split_checkout';
    private const ATTEMPT = '_pc_folio_bacs_mail_attempted_at';
    private static $checkout_id = 0;

    public static function register(): void {
        add_action('woocommerce_checkout_order_processed', [self::class, 'checkout'], 1);
        add_action('woocommerce_store_api_checkout_order_processed', [self::class, 'checkout'], 1);
        add_action('woocommerce_order_status_pc-draft_to_on-hold', [self::class, 'queue'], 10, 2);
        // Respect Woo's deferred email setting. Never replay a native status change:
        // it would also notify admins and run unrelated business hooks a second time.
        add_filter('woocommerce_email_actions', static function ($actions) {
            $actions[] = self::EVENT;
            return $actions;
        });
        add_action(self::EVENT . '_notification', [self::class, 'notify']);
        add_filter('woocommerce_email_enabled_customer_processing_order', [self::class, 'allow_child'], 20, 2);
        add_filter('woocommerce_email_enabled_customer_on_hold_order', [self::class, 'allow_child'], 20, 2);
        add_action('woocommerce_email_before_order_table', [self::class, 'summary'], 8, 4);
    }

    public static function checkout($order): void {
        self::$checkout_id = $order instanceof WC_Order ? (int) $order->get_id() : (int) $order;
    }

    private static function purchase($order): bool {
        return $order instanceof WC_Order && !$order->get_parent_id()
            && !$order->get_meta('_folio_split_from_order_id')
            && $order->get_payment_method() === 'bacs'
            && in_array($order->get_created_via(), ['checkout', 'store-api'], true);
    }

    public static function allow_child($enabled, $order) {
        if (!$enabled || !$order instanceof WC_Order || $order->get_payment_method() !== 'bacs'
            || $order->get_created_via() !== 'pc-folio-split'
            || !(doing_action('woocommerce_order_status_pending_to_processing_notification')
                || doing_action('woocommerce_order_status_pending_to_on-hold_notification'))) return $enabled;
        // A child can enter processing before the parent's list of child IDs is saved.
        $id = (int) $order->get_parent_id();
        if (!$id || $id !== (int) $order->get_meta('_folio_split_from_order_id')) return $enabled;
        $parent = wc_get_order($id);
        if (!self::purchase($parent)
            || (int) $parent->get_customer_id() !== (int) $order->get_customer_id()
            || !in_array($parent->get_meta('_folio_auto_status'), ['running', 'success'], true)) return $enabled;
        return false;
    }

    private static function eligible($order): bool {
        return self::purchase($order) && $order->has_status('on-hold')
            && $order->get_meta('_folio_auto_status') === 'success'
            && $order->get_meta('_folio_split_status') === 'split_created'
            && $order->get_meta('_folio_child_order_ids')
            && !$order->is_paid() && !$order->get_date_paid()
            && (float) $order->get_total_refunded() === 0.0
            && !$order->get_meta(self::ATTEMPT);
    }

    public static function queue($id, $order): void {
        // A manager editing an old draft is not a new checkout.
        if (!self::$checkout_id || (int) $id !== self::$checkout_id || !self::eligible($order)) return;
        self::$checkout_id = 0;
        do_action(self::EVENT, (int) $id);
    }

    public static function notify($id): void {
        $email = WC()->mailer()->get_emails()['WC_Email_Customer_On_Hold_Order'] ?? null;
        if (!$email) return;
        // Claim before handing off to the mailer. A timeout does not prove non-delivery.
        // Leave the transport result to Woo's email log and never mark the order paid.
        $order = pc_folio_order_locked((int) $id, static function () use ($id) {
            $fresh = pc_folio_fresh_order((int) $id);
            if (!self::eligible($fresh) || !$fresh->get_billing_email()) return null;
            $fresh->update_meta_data(self::ATTEMPT, gmdate('c'));
            $fresh->save_meta_data();
            $fresh->read_meta_data(true);
            return $fresh->get_meta(self::ATTEMPT) ? $fresh : null;
        });
        if ($order instanceof WC_Order) $email->trigger((int) $id, $order);
    }

    public static function summary($order, $admin, $plain = false, $email = null): void {
        if ($admin || ($email->id ?? '') !== 'customer_on_hold_order'
            || !self::purchase($order) || !$order->has_status('on-hold')
            || !$order->get_meta('_folio_child_order_ids') || pc_folio_bacs_stage($order) !== 'pay') return;
        /* translators: 1: main Woo order number, 2: formatted total including currency. */
        $title = sprintf(__('One transfer for order #%1$s · %2$s', 'pc-folio-order-link'),
            $order->get_order_number(),
            html_entity_decode(wp_strip_all_tags($order->get_formatted_order_total()), ENT_QUOTES, 'UTF-8'));
        $notice = __('Warehouse documents are parts of this order. Do not pay them separately. If you have already transferred the money, do not pay again.', 'pc-folio-order-link');
        echo $plain ? $title . "\n" . $notice . "\n\n"
            : '<p><strong>' . esc_html($title) . '</strong><br>' . esc_html($notice) . '</p>';
    }
}
PC_Folio_BACS_Mail::register();
