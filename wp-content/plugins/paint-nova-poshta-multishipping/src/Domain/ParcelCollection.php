<?php
namespace Paint\NovaPoshta\Domain;

defined('ABSPATH') || exit;

/** Goods only. Delivery and the transfer commission are never collected a second time. */
final class ParcelCollection
{
    /** Allocate each discounted line in cents, with stable location order for equal remainders. */
    private static function allocate(array $lines, array $locations): array
    {
        $parts = array_fill_keys($locations, 0);
        ksort($parts, SORT_NUMERIC);
        foreach ($lines as $line) {
            $units = $line['units'];
            $cents = $line['amount'];
            if ($units <= 0 || $cents < 0 || $units !== array_sum($line['quantities'])) return [];
            $left = $cents;
            $remainders = [];
            ksort($line['quantities'], SORT_NUMERIC);
            foreach ($line['quantities'] as $location=>$quantity) {
                if ($quantity <= 0 || $cents > intdiv(PHP_INT_MAX, $quantity)) return [];
                $amount = intdiv($cents * $quantity, $units);
                $parts[$location] += $amount;
                $left -= $amount;
                $remainders[$location] = ($cents * $quantity) % $units;
            }
            arsort($remainders, SORT_NUMERIC);
            foreach ($remainders as $location=>$_) {
                if ($left === 0) break;
                ++$parts[$location];
                --$left;
            }
        }
        return $parts;
    }

    /** @return array<int,int> location ID => kopecks, or empty when the cart cannot be reconciled. */
    public static function checkout(array $shipments, float $payable): array
    {
        if (count($shipments) < 2 || !is_finite($payable) || $payable <= 0) return [];
        $lines = $locations = [];
        foreach ($shipments as $shipment) {
            $id = (int)($shipment['location_id'] ?? 0);
            if ($id < 1 || isset($locations[$id]) || empty($shipment['items'])) return [];
            $locations[$id] = $id;
            foreach ($shipment['items'] as $item) {
                $key = (string)($item['cart_item_key'] ?? '');
                $qty = (int)($item['quantity'] ?? 0);
                if ($key === '' || $qty <= 0 || (float)$item['quantity'] !== (float)$qty
                    || isset($lines[$key]['quantities'][$id]) || !isset($item['line_amount_cents'], $item['line_units'])) return [];
                $amount = (int)$item['line_amount_cents'];
                $units = (int)$item['line_units'];
                if (isset($lines[$key]) && ($lines[$key]['amount'] !== $amount || $lines[$key]['units'] !== $units)) return [];
                $lines[$key]['amount'] = $amount;
                $lines[$key]['units'] = $units;
                $lines[$key]['quantities'][$id] = $qty;
            }
        }
        $parts = self::allocate($lines, $locations);
        return $parts && min($parts) > 0 && array_sum($parts) === (int)round($payable * 100) ? $parts : [];
    }

    /** Never prorate a payment, arbitrary fee or unknown residual across other invoices. */
    public static function forOrder(\WC_Order $order, array $groups, ?array $split): array
    {
        if ($order->get_payment_method() !== 'cod' || $order->get_date_paid() || $order->get_transaction_id()
            || $order->get_meta('_pnpm_external_plan') || $order->get_items('fee')
            || (float)$order->get_shipping_total() !== 0.0 || (float)$order->get_shipping_tax() !== 0.0) return [];
        $total = (int)round((float)$order->get_total() * 100);
        if ($split !== null) {
            $parts = $split['collection'] ?? [];
            if (!$parts || array_keys($groups) !== array_keys($parts) || min($parts) < 0
                || array_sum($parts) > $total || array_sum($parts) !== (int)round($split['unpaid'] * 100)) return [];
        } else {
            $lines = [];
            foreach ($order->get_items() as $key=>$item) {
                $amount = (int)round(((float)$item->get_total() + (float)$item->get_total_tax()) * 100);
                $lines[$key] = ['amount'=>$amount, 'units'=>(int)$item->get_quantity(), 'quantities'=>[]];
            }
            foreach ($groups as $location=>$group) {
                foreach ($group['items'] as $item) {
                    $key = $item['order_item_id'];
                    $qty = (int)$item['quantity'];
                    if (!isset($lines[$key]) || isset($lines[$key]['quantities'][$location])
                        || (float)$qty !== (float)$item['quantity']) return [];
                    $lines[$key]['quantities'][$location] = $qty;
                }
            }
            $parts = self::allocate($lines, array_keys($groups));
            if (!$parts || min($parts) < 1 || array_sum($parts) !== $total) return [];
        }
        // A matching grand total is not enough: never move a charge between cities.
        $quote = $order->get_meta('_pnpm_checkout_quote');
        if ($order->get_created_via() === 'checkout' || (int)$order->get_meta('_pnpm_shipment_count') > 1 || $quote) {
            if (!is_array($quote)) return [];
            $expected = self::checkout((array)($quote['shipments'] ?? []), (float)$order->get_total());
            if (!$expected || ($quote['policy']['cod_allowed'] ?? false) !== true) return [];
            foreach ($split['invoiced'] ?? $parts as $id=>$invoice) {
                if ($invoice > ($expected[$id] ?? -1)) return [];
            }
        }
        return $parts;
    }
}
