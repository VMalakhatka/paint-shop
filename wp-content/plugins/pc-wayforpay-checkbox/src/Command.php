<?php
namespace Paint\WayForPayCheckbox;

final class Command
{
    public static function build(\WC_Order $order, array $payment, int $tax, string $uuid): array
    {
        if ($tax < 0 || $tax > 999 || $order->get_currency() !== 'UAH'
            || Protocol::cents($order->get_total()) !== $payment['amount']) {
            throw new \RuntimeException('order_total_mismatch');
        }
        $goods = [];
        foreach (OrderLines::allocate($order, $payment['amount']) as $line) {
            $item = $line['item'];
            $code = 'woo-item-' . $line['id'];
            if ($item->get_type() === 'line_item') {
                $product = $item->get_product();
                if ($product && $product->get_sku() !== '') {
                    $code = $product->get_sku();
                }
            }
            $goods[] = ['code' => $code, 'name' => $line['name'], 'price_cents' => $line['price_cents'],
                'quantity_thousandths' => $line['count'] * 1000, 'line_total_cents' => $line['line_total_cents'],
                'tax_codes' => [$tax], 'discounts' => []];
        }
        $command = ['schema_version' => '1.0',
            'operation_key' => 'wfp:' . substr($payment['merchant_hash'], 0, 24) . ':woo:' . $order->get_id() . ':SELL:v1',
            'receipt_id' => $uuid, 'operation_type' => 'SELL',
            'source' => ['system' => 'woocommerce', 'entity_type' => 'order', 'entity_id' => (string) $order->get_id()],
            'currency' => 'UAH', 'expected_total_cents' => $payment['amount'], 'goods' => $goods,
            'payments' => [['type' => 'CASHLESS', 'value_cents' => $payment['amount'], 'label' => 'WayForPay',
                'code' => 1, 'transaction_id' => $payment['reference']]], 'discounts' => []];
        return (new \Paint\CheckboxFiscalization\Domain\CommandValidator())->normalize($command);
    }
}
