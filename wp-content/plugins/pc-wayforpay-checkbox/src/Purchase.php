<?php
namespace Paint\WayForPayCheckbox;

/** Build the unsigned Purchase fields. The installed gateway signs and renders them. */
final class Purchase
{
    private static function decimal(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    public static function fields(\WC_Order $order, array $settings): array
    {
        $id = $order->get_id();
        $created = $order->get_date_created();
        $amount = Protocol::cents($order->get_total());
        if (!$created || $order->get_currency() !== 'UAH' || $amount <= 0) {
            throw new \RuntimeException('invalid_purchase_order');
        }
        $lines = OrderLines::allocate($order, $amount);

        // Gateway 1.0 uses the selected return page for serviceUrl as well.
        // Its manual URL override only applies to the browser return.
        $page = (int) ($settings['returnUrl'] ?? 0);
        $base = $page > 0 ? get_permalink($page) : get_site_url() . '/';
        if (!$base) throw new \RuntimeException('invalid_callback_page');
        $return = trim((string) ($settings['returnUrl_m'] ?? ''));
        $phone = str_replace(['+', ' ', '(', ')'], '', $order->get_billing_phone());
        $phone = match (strlen($phone)) { 10 => '38' . $phone, 11 => '3' . $phone, default => $phone };
        $country = $order->get_billing_country();
        return [
            'orderReference' => $id . '_woo_w4p_' . time(),
            'orderDate' => $created->getTimestamp(),
            'currency' => $order->get_currency(),
            'amount' => self::decimal($amount),
            'returnUrl' => add_query_arg(['key' => $order->get_order_key(), 'order' => $id], $return ?: $base),
            'serviceUrl' => add_query_arg('wc-api', 'WC_wayforpay', $base),
            'language' => substr(get_bloginfo('language'), 0, 2),
            'productName' => array_column($lines, 'name'),
            'productCount' => array_column($lines, 'count'),
            'productPrice' => array_map([self::class, 'decimal'], array_column($lines, 'price_cents')),
            'clientFirstName' => $order->get_billing_first_name(),
            'clientLastName' => $order->get_billing_last_name(),
            'clientAddress' => $order->get_billing_address_1() . ' ' . $order->get_billing_address_2(),
            'clientCity' => $order->get_billing_city(),
            'clientPhone' => $phone,
            'clientEmail' => $order->get_billing_email(),
            'clientCountry' => strlen($country) === 3 ? $country : 'UKR',
            'clientZipCode' => $order->get_billing_postcode(),
        ];
    }
}
