<?php
namespace Paint\WayForPayCheckbox;

/** The same post-discount allocation for Purchase and the subsequent Checkbox sale. */
final class OrderLines
{
    /** @return list<array{id:int,item:\WC_Order_Item,name:string,count:int,price_cents:int,line_total_cents:int}> */
    public static function allocate(\WC_Order $order, int $amount): array
    {
        $lines = [];
        foreach ($order->get_items(['line_item', 'shipping', 'fee']) as $id => $item) {
            $total = Protocol::cents($item->get_total()) + Protocol::cents($item->get_total_tax());
            if ($total === 0) {
                continue;
            }
            $quantity = $item->get_type() === 'line_item' ? (string) $item->get_quantity() : '1';
            // Integer quantities only in this adapter. The generic executor still supports fractional goods.
            if (!preg_match('/^[1-9][0-9]{0,5}$/D', $quantity)) {
                throw new \RuntimeException('fractional_quantity_requires_mapping');
            }
            $qty = (int) $quantity;
            $name = trim($item->get_name());
            if ($name === '') {
                throw new \RuntimeException('empty_item_name');
            }
            // Split the same item into at most two prices; discounts are already included in Woo totals.
            $base = intdiv($total, $qty);
            $remainder = $total % $qty;
            if ($base === 0) {
                throw new \RuntimeException('zero_price_allocation_requires_mapping');
            }
            foreach ([[$qty - $remainder, $base], [$remainder, $base + 1]] as [$count, $price]) {
                if ($count === 0) continue;
                $lines[] = ['id' => $id, 'item' => $item, 'name' => $name, 'count' => $count,
                    'price_cents' => $price, 'line_total_cents' => $count * $price];
            }
        }
        if (!$lines || array_sum(array_column($lines, 'line_total_cents')) !== $amount) {
            throw new \RuntimeException('goods_total_mismatch');
        }
        return $lines;
    }
}
