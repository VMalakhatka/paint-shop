<?php
/** Classic Woo COD hand-off. No payment, stock or document writes here. */
defined('ABSPATH') || exit;

final class PC_Folio_COD_Checkout {
    private static bool $validated = false;
    /** @var array<int,int> Request-local approved kopecks by location. */
    private static array $amounts = [];
    private static int $accepted = 0;
    private static bool $dispatch = false;
    private const RECEIPT = 'pc_cod_received';

    /** Called only by the live PSU validation of the posted NP rate, policy and cart. */
    public static function validated(): void {
        self::$validated = true;
        self::$amounts = [];
    }

    /** Called only for a split verified against the live cart before reservation. */
    public static function validatedParcels(array $amounts): void {
        self::$validated = count($amounts) > 1;
        self::$amounts = $amounts;
    }

    /** Called after the submitted Woo order and Folio result have both been saved. */
    public static function accepted(WC_Order $order): void {
        if (self::$accepted || !self::$validated) return;
        $amounts = self::$amounts;
        self::$amounts = [];
        self::$validated = false;
        if (!self::received($order)) return;
        $quote = $order->get_meta('_pnpm_checkout_quote');
        $shipping = $order->get_shipping_methods();
        if (count($shipping) !== 1 || reset($shipping)->get_method_id() !== 'pnpm_nova_poshta'
            || $order->get_meta('_pnpm_external_plan') || !empty($quote['errors'])
            || !is_array($quote['shipments'] ?? null) || count($quote['shipments']) !== ($amounts ? count($amounts) : 1)
            || ($quote['policy']['cod_allowed'] ?? false) !== true) return;

        // After reservation use the persisted order, never a new stock check or an empty session.
        if ($amounts && ($order->get_currency() !== 'UAH' || $order->get_transaction_id() || $order->get_fees()
            || ($quote['payment_collection'] ?? '') !== 'carrier'
            || ($quote['policy']['shipment_count'] ?? null) !== count($amounts)
            || !in_array($quote['recipient']['delivery_type'] ?? '', ['branch', 'parcel_locker'], true)
            || (float) $order->get_shipping_total() !== 0.0 || (float) $order->get_shipping_tax() !== 0.0
            || !is_callable([\Paint\NovaPoshta\Domain\ParcelCollection::class, 'checkout'])
            || $amounts !== \Paint\NovaPoshta\Domain\ParcelCollection::checkout($quote['shipments'], (float) $order->get_total()))) return;

        self::$accepted = (int) $order->get_id();
        add_action('shutdown', [self::class, 'incomplete'], 1);
        do_action('pc_folio_cod_outcome', 'accepted');
    }

    /**
     * Woo checks needs_payment AFTER order_processed. If the order object already
     * reflects Folio's status, the free-order path would call payment_complete().
     * Route positive, validated COD through the real gateway in both cases.
     */
    public static function dispatch($needed, $cart) {
        if (!self::$accepted || doing_action('woocommerce_checkout_order_processed')
            || !$cart || $cart !== WC()->cart) return $needed;
        self::$dispatch = true;
        return true;
    }

    public static function dispatching(): bool {
        return self::$dispatch;
    }

    /** Respect a gateway removed by Woo or any other filter. Avoid a blank AJAX failure. */
    public static function check_gateway(array $gateways): array {
        if (self::$dispatch && !isset($gateways['cod'])) {
            self::$dispatch = false;
            wc_add_notice(__('Your order is being processed. Do not place the order again. Check its status or contact the store.', 'pc-folio-order-link'), 'error');
        }
        return $gateways;
    }

    /** Keep the existing Folio workflow status, especially the non-sellable split parent. */
    public static function status($status, $order) {
        if (!self::$dispatch || !$order instanceof WC_Order || (int) $order->get_id() !== self::$accepted
            || $order->get_payment_method() !== 'cod') return $status;
        self::$dispatch = false;
        return $order->get_status();
    }

    public static function success($result, $id) {
        if (!self::$accepted || (int) $id !== self::$accepted || ($result['result'] ?? '') !== 'success'
            || (int) ($result['order_id'] ?? $id) !== self::$accepted || empty($result['redirect'])) return $result;
        self::$accepted = 0;
        self::$dispatch = false;
        // Guest orders can be linked to an account automatically. Woo then hides the order until login.
        if (!is_user_logged_in() && WC()->session) WC()->session->set(self::RECEIPT, [(int) $id, time()]);
        do_action('pc_folio_cod_outcome', 'success');
        return $result;
    }

    public static function incomplete(): void {
        if (!self::$accepted) return;
        self::$accepted = 0;
        self::$dispatch = false;
        do_action('pc_folio_cod_outcome', 'incomplete');
    }

    private static function received(WC_Order $order): bool {
        return $order->get_payment_method() === 'cod' && $order->get_created_via() === 'checkout'
            && !$order->get_parent_id() && !$order->get_date_paid() && (float) $order->get_total() > 0
            && $order->get_meta('_folio_auto_status') === 'success'
            && ($order->has_status(['on-hold', 'processing'])
                || ($order->has_status('pc-draft') && $order->get_meta('_folio_child_order_ids')))
            && pc_folio_order_has_saved_documents($order);
    }

    private static function message(WC_Order $order): string {
        /* translators: %s: Original checkout order number. */
        $heading = sprintf(__('Order #%s has been received.', 'pc-folio-order-link'), $order->get_order_number());
        return '<strong>' . esc_html($heading) . '</strong> '
            . esc_html__('Pay on delivery. There is no need to place this order again.', 'pc-folio-order-link');
    }

    /** No change to Woo login or email checks. Do not expose details on the login screen. */
    public static function thankyou($text, $order) {
        if (!$order && !is_user_logged_in() && WC()->session) {
            $id = absint(get_query_var('order-received'));
            $ref = WC()->session->get(self::RECEIPT, []);
            $key = isset($_GET['key']) && is_string($_GET['key']) ? wc_clean(wp_unslash($_GET['key'])) : '';
            if (!$id || !$key || ($ref[0] ?? 0) !== $id || ($ref[1] ?? 0) < time() - 15 * MINUTE_IN_SECONDS) return $text;
            $order = wc_get_order($id);
            if (!$order || !hash_equals($order->get_order_key(), $key)) return $text;
        }
        return $order instanceof WC_Order && self::received($order) ? self::message($order) : $text;
    }

    /** Existing Folio redirect for authenticated customers lands in My account. */
    public static function account($order): void {
        if (self::received($order)) {
            echo '<div class="woocommerce-message pc-cod-received" role="status">' . self::message($order) . '</div>';
        }
    }
}

add_filter('woocommerce_cart_needs_payment', [PC_Folio_COD_Checkout::class, 'dispatch'], PHP_INT_MAX, 2);
add_filter('woocommerce_available_payment_gateways', [PC_Folio_COD_Checkout::class, 'check_gateway'], PHP_INT_MAX);
add_filter('woocommerce_cod_process_payment_order_status', [PC_Folio_COD_Checkout::class, 'status'], PHP_INT_MAX, 2);
add_filter('woocommerce_payment_successful_result', [PC_Folio_COD_Checkout::class, 'success'], PHP_INT_MAX, 2);
add_filter('woocommerce_thankyou_order_received_text', [PC_Folio_COD_Checkout::class, 'thankyou'], 20, 2);
