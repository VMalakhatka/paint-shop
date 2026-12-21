<?php
namespace Paint\NovaPoshta\Domain;

defined('ABSPATH') || exit;

/** A completed Folio split uses the actual child invoice lines, even when the source is a technical draft. */
final class SplitShipmentPlan
{
    public static function forOrder(\WC_Order $order, array $shippedChildren): ?array
    {
        $ids = $order->get_meta('_folio_child_order_ids');
        $job = $order->get_meta('_pcoe_quick_order');
        if (is_array($job) && ($job['flow'] ?? '') === 'direct_children') {
            if (!in_array($job['status'] ?? '', ['approvals','complete'], true)) self::invalid();
            $ids = $job['children'] ?? [];
        } elseif ($order->get_meta('_folio_split_status') !== 'split_created') {
            if ($ids) self::invalid();
            return null;
        }
        if (!is_array($ids) || !$ids) self::invalid();

        $warehouses = FolioWarehouseLocations::byWarehouse();
        $original = $order->get_items();
        $groups = $quantities = $skipped = $seen = [];
        $unpaid = 0.0;
        // Kept outside shipments: this must not change existing allocation fingerprints.
        $collection = $invoiced = [];
        $reconciled = true;
        $goods = 0;
        foreach ($ids as $id) {
            if (!is_scalar($id) || !ctype_digit((string)$id) || (int)$id <= 0 || isset($seen[(int)$id])) self::invalid();
            $id = (int)$id;
            $seen[$id] = true;
            $child = wc_get_order($id);
            if (!$child instanceof \WC_Order || $child instanceof \WC_Order_Refund
                || (int)$child->get_parent_id() !== (int)$order->get_id()
                || (int)($child->get_meta('_folio_parent_order_id') ?: $child->get_meta('_folio_split_from_order_id')) !== (int)$order->get_id()
                || $child->get_customer_id() !== $order->get_customer_id()
                || (!$order->get_customer_id() && $child->get_billing_email() !== $order->get_billing_email())
                || $child->get_currency() !== $order->get_currency()) self::invalid();
            $kind = $child->get_meta('_folio_split_document_kind');
            if (!in_array($kind, ['account','missing_stock','awaiting_transfer'], true)) self::invalid();
            // A completed invoice on an issued TTN still belongs to that location when the next one ships.
            if ($kind !== 'account' || $child->has_status(['cancelled','refunded','failed','pc-draft','trash']) || $child->get_refunds()
                || ($child->has_status('completed') && !isset($shippedChildren[$id]))) {
                $skipped[] = $id;
                continue;
            }

            $lines = $child->get_items();
            if (!$lines) self::invalid();
            $paid = (bool)$child->get_date_paid();
            $invoice = 0;
            if ($child->get_payment_method() !== 'cod' || (!$paid && $child->get_transaction_id())
                || $child->get_items('fee') || (float)$child->get_shipping_total() !== 0.0
                || (float)$child->get_shipping_tax() !== 0.0) $reconciled = false;
            foreach ($lines as $item) {
                $sourceId = (int)$item->get_meta('_folio_source_order_item_id');
                $source = $original[$sourceId] ?? null;
                $location = $warehouses[(string)$item->get_meta('_folio_warehouse_id')] ?? 0;
                $qty = (float)$item->get_quantity();
                if (!$location || !$source instanceof \WC_Order_Item_Product || $qty <= 0
                    || $source->get_product_id() !== $item->get_product_id()
                    || $source->get_variation_id() !== $item->get_variation_id()) self::invalid();
                $quantities[$sourceId] = ($quantities[$sourceId] ?? 0.0) + $qty;
                if ($quantities[$sourceId] > (float)$source->get_quantity() + 0.000001) self::invalid();
                if (!isset($groups[$location])) {
                    $term = get_term($location, 'location');
                    if (!$term || is_wp_error($term)) self::invalid();
                    $groups[$location] = ['location_id'=>$location, 'location_name'=>$term->name,
                        'items'=>[], 'quantity'=>0.0, 'child_order_ids'=>[]];
                }
                $value = (int)round(((float)$item->get_total() + (float)$item->get_total_tax()) * 100);
                if ($value < 0) $reconciled = false;
                $invoice += $value;
                $invoiced[$location] = ($invoiced[$location] ?? 0) + $value;
                $collection[$location] = ($collection[$location] ?? 0) + ($paid ? 0 : $value);
                $group = &$groups[$location];
                $group['child_order_ids'][$id] = $id;
                if (!isset($group['items'][$sourceId])) {
                    $sku = $item->get_meta('_folio_sku');
                    if (!$sku && ($product = $source->get_product())) $sku = $product->get_sku();
                    $group['items'][$sourceId] = [
                        'order_item_id'=>$sourceId, 'product_id'=>$source->get_product_id(), 'variation_id'=>$source->get_variation_id(),
                        'sku'=>(string)$sku, 'name'=>$source->get_name(), 'quantity'=>0.0,
                        'line_subtotal'=>0.0, 'line_total'=>0.0, 'source'=>'folio_split',
                    ];
                }
                $group['items'][$sourceId]['quantity'] += $qty;
                $group['items'][$sourceId]['line_subtotal'] += (float)$item->get_subtotal();
                $group['items'][$sourceId]['line_total'] += (float)$item->get_total();
                $group['quantity'] += $qty;
                unset($group);
            }
            if ($invoice !== (int)round((float)$child->get_total() * 100)) $reconciled = false;
            $goods += $invoice;
            if (!$paid) $unpaid += (float)$child->get_total();
        }
        if (!$groups) throw new \RuntimeException(__('No active warehouse invoices are ready for shipment.', 'paint-nova-poshta-multishipping'));
        ksort($groups, SORT_NUMERIC);
        foreach ($groups as &$group) {
            ksort($group['items'], SORT_NUMERIC);
            $group['items'] = array_values($group['items']);
            sort($group['child_order_ids'], SORT_NUMERIC);
        }
        unset($group);
        sort($skipped, SORT_NUMERIC);
        ksort($collection, SORT_NUMERIC);
        ksort($invoiced, SORT_NUMERIC);
        $limit = (int)round((float)$order->get_total() * 100);
        if ($goods > $limit || (!$skipped && $goods !== $limit)) $reconciled = false;
        return ['shipments'=>array_values($groups), 'errors'=>[], 'skipped'=>$skipped, 'unpaid'=>round($unpaid, 2),
            'collection'=>$reconciled ? $collection : [], 'invoiced'=>$invoiced];
    }

    private static function invalid(): never
    {
        throw new \RuntimeException(__('Check the linked warehouse orders, their original items and the Folio warehouse mapping before preparing shipments.', 'paint-nova-poshta-multishipping'));
    }
}
