<?php
defined('ABSPATH') || exit;

/**
 * Use the native Woo COD gateway. Never enable it over an administrator's setting.
 * @param array<int,int>|null $amounts Receivable kopecks per location, only for a valid split.
 */
function psu_checkout_cod_allowed(?array $methods = null, ?array &$amounts = null): bool {
    $amounts = [];
    if (!function_exists('WC') || !WC()->cart || !WC()->session || !WC()->cart->needs_shipping()
        || is_wc_endpoint_url('order-pay')
        || !class_exists(\Paint\NovaPoshta\Domain\CartShipmentBuilder::class)
        || !class_exists(\Paint\NovaPoshta\Domain\PolicyCalculator::class)) return false;

    $settings = (array) get_option('pnpm_settings', []);
    if (($settings['checkout_enabled'] ?? 'yes') !== 'yes') return false;
    $methods ??= (array) WC()->session->get('chosen_shipping_methods', []);
    $packages = WC()->shipping()->get_packages();
    // One Woo package may contain multiple physical parcels, each with its own TTN.
    if (count($packages) !== 1 || count($methods) !== 1) return false;
    $index = array_key_first($packages);
    $package = $packages[$index];
    $id = $methods[$index] ?? null;
    if (!is_string($id)) return false;
    $rate = $package['rates'][$id] ?? null;
    if (!$rate instanceof WC_Shipping_Rate || $rate->get_method_id() !== 'pnpm_nova_poshta') return false;

    $quote = (array) WC()->session->get('pnpm_quote', []);
    $recipient = (array) WC()->session->get('pnpm_recipient', []);
    if (!$recipient || ($quote['recipient'] ?? []) !== $recipient || !empty($quote['errors'])
        || !is_array($quote['shipments'] ?? null) || empty($quote['shipments'])
        || ($quote['policy']['cod_allowed'] ?? false) !== true) return false;

    // Recheck allocation and role policy, even when Woo restored cached rates.
    // These domain services only read local data; no carrier request is made.
    $plan = (new \Paint\NovaPoshta\Domain\CartShipmentBuilder())->build($package);
    $count = count($quote['shipments']);
    if (!empty($plan['errors']) || count($plan['shipments']) !== $count) return false;
    $policy = (new \Paint\NovaPoshta\Domain\PolicyCalculator())->calculate([], max(0, (float) ($package['contents_cost'] ?? 0)), $count);
    if (($policy['cod_allowed'] ?? false) !== true) return false;
    if ($count === 1) return true;

    // Require all parts of the parcel hand-off, including after a partial rollout.
    if (!is_callable(['PC_Folio_COD_Checkout', 'validatedParcels'])
        || !is_callable([\Paint\NovaPoshta\Domain\ParcelCollection::class, 'checkout'])
        || !is_callable([\Paint\NovaPoshta\Shipping\CheckoutRates::class, 'allocatedLocations'])
        || $methods !== (array) WC()->session->get('chosen_shipping_methods', [])
        || ($quote['payment_collection'] ?? '') !== 'carrier'
        || ($quote['policy']['shipment_count'] ?? null) !== $count
        || ($quote['policy']['profile'] ?? '') !== $policy['profile']
        || $quote['shipments'] !== $plan['shipments']
        || !in_array($recipient['delivery_type'] ?? '', ['branch', 'parcel_locker'], true)
        || empty($recipient['city_ref']) || empty($recipient['point_ref'])
        || ($package['destination']['country'] ?? '') !== 'UA'
        || get_woocommerce_currency() !== 'UAH') return false;

    // Do not infer the origin of a blocked retail line or an incomplete allocation.
    $origins = \Paint\NovaPoshta\Shipping\CheckoutRates::allocatedLocations($package, true);
    if (count($origins) !== $count || $origins != array_column($plan['shipments'], 'quantity', 'location_id')) return false;

    $cart = WC()->cart;
    $payable = (float) $cart->get_total('edit');
    $goods = (float) $cart->get_cart_contents_total() + (float) $cart->get_cart_contents_tax();
    if ($payable <= 0 || $cart->get_fees() || (float) $cart->get_shipping_total() !== 0.0
        || (float) $cart->get_shipping_tax() !== 0.0 || round($goods * 100) !== round($payable * 100)) return false;

    $split = \Paint\NovaPoshta\Domain\ParcelCollection::checkout($plan['shipments'], $payable);
    if (count($split) !== $count || array_diff_key($origins, $split)) return false;
    $amounts = $split;
    return true;
}

function psu_checkout_cod_gateways(array $gateways): array {
    if (is_admin() && !wp_doing_ajax()) return $gateways;
    // After stock reservation the live cart no longer describes the validated shipment.
    // Keep a still-available gateway only for the final dispatch of this same request.
    if (class_exists('PC_Folio_COD_Checkout') && PC_Folio_COD_Checkout::dispatching()) return $gateways;
    if (isset($gateways['cod']) && !psu_checkout_cod_allowed()) unset($gateways['cod']);
    return $gateways;
}
// Run after NP's policy and external-TTN filters. Never reinsert a removed gateway.
add_filter('woocommerce_available_payment_gateways', 'psu_checkout_cod_gateways', 1100);

function psu_checkout_cod_validate(array $data, WP_Error $errors): void {
    if (($data['payment_method'] ?? '') !== 'cod') return;
    if (!psu_checkout_cod_allowed((array) ($data['shipping_method'] ?? []), $amounts)) {
        $errors->add('psu_cod_unavailable', __('Payment on receipt is unavailable for this order. Check your Nova Poshta delivery details or choose another payment method.', 'paint-shop-ux'));
    } elseif ($amounts) {
        // Other validators may have already rejected the gateway or posted recipient.
        if (empty($errors->errors)) PC_Folio_COD_Checkout::validatedParcels($amounts);
    } elseif (class_exists('PC_Folio_COD_Checkout')) {
        PC_Folio_COD_Checkout::validated();
    }
}
add_action('woocommerce_after_checkout_validation', 'psu_checkout_cod_validate', 1100, 2);

add_filter('woocommerce_gateway_title', static function ($title, $id) {
    return $id === 'cod' ? __('Payment on receipt (Nova Poshta)', 'paint-shop-ux') : $title;
}, 20, 2);
add_filter('woocommerce_gateway_description', static function ($description, $id) {
    return $id === 'cod'
        ? __('Pay for the goods in each parcel separately when you receive it. The manager confirms the amounts before shipping. Delivery and money transfer fees are calculated separately for each parcel.', 'paint-shop-ux')
        : $description;
}, 20, 2);

function psu_checkout_cod_order_status($status, $order) {
    if (!$order instanceof WC_Order || $order->get_payment_method() !== 'cod'
        || $order->get_date_paid() || $order->get_meta('_pnpm_external_plan', true)) return $status;
    $shipping = $order->get_shipping_methods();
    if (!$shipping) return $status;
    foreach ($shipping as $item) {
        if ($item->get_method_id() !== 'pnpm_nova_poshta') return $status;
    }
    // Native COD otherwise uses processing, which WC_Order::is_paid treats as paid.
    return 'on-hold';
}
add_filter('woocommerce_cod_process_payment_order_status', 'psu_checkout_cod_order_status', 1100, 2);
