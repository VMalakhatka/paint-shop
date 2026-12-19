<?php
namespace PaintCore\PCOE;

defined('ABSPATH') || exit;

/** Read-only Woo queries shared by the request list and the two account cohorts. */
final class MakerOrders
{
    private const PER_REQUEST = 21;
    private const BATCH = 50;
    private const MAX_CANDIDATES = 500;
    private const ACTIVE = ['pending', 'on-hold', 'processing', 'completed'];
    private int $partsRead = 0;

    private static function query(int $start, int $end): array {
        return [
            'type'=>'shop_order', 'parent'=>0, 'order'=>'ASC',
            'status'=>array_map(static fn($s) => 'wc-' . $s, [...self::ACTIVE, 'pc-draft']),
            'date_created'=>$start . '...' . ($end - 1),
        ];
    }

    /** A submitted checkout may become a draft when Folio creates its warehouse parts. */
    private function submitted(\WC_Order $order): bool {
        if (!in_array($order->get_created_via(), ['checkout','store-api'], true) || $order->get_parent_id()
            || $order->get_meta('_folio_parent_order_id') || $order->get_meta('_folio_split_from_order_id')
            || $order->get_meta('_pcoe_execution_source_id')) return false;
        $draft = $order->get_status() === 'pc-draft';
        if (!$draft && !in_array($order->get_status(), self::ACTIVE, true)) return false;
        $ids = $order->get_meta('_folio_child_order_ids');
        if (!$ids) return !$draft;
        if (!is_array($ids) || count($ids) > 20) throw new \RuntimeException();

        $seen = [];
        foreach ($ids as $id) {
            if ((!is_string($id) && !is_int($id)) || !ctype_digit((string)$id) || !(int)$id
                || (int)$id === $order->get_id() || isset($seen[(int)$id])
                || ++$this->partsRead > self::MAX_CANDIDATES) throw new \RuntimeException();
            $seen[(int)$id] = true;
            $part = wc_get_order((int)$id);
            if (!$part instanceof \WC_Order || $part->get_customer_id() !== $order->get_customer_id()
                || $part->get_currency() !== $order->get_currency()) throw new \RuntimeException();
            $parents = array_filter([$part->get_parent_id(), $part->get_meta('_folio_parent_order_id'),
                $part->get_meta('_folio_split_from_order_id')]);
            if (!$parents || array_diff(array_map('intval', $parents), [$order->get_id()])) throw new \RuntimeException();
            if (!in_array($part->get_status(), self::ACTIVE, true)) return false;
        }
        return true;
    }

    /** One original checkout in [request, next request). Null means unknown, false means none. */
    public function first(int $customer, int $start, int $end) {
        if ($customer < 1 || $start < 1) return null;
        if ($start >= $end) return false;
        try {
            $orders = wc_get_orders(self::query($start, $end) + [
                'customer_id'=>$customer, 'orderby'=>'date', 'limit'=>self::PER_REQUEST,
            ]);
            if (!is_array($orders)) return null;
            $first = false;
            foreach ($orders as $order) {
                if (!$order instanceof \WC_Order || (int)$order->get_customer_id() !== $customer) continue;
                $date = $order->get_date_created();
                if (!$date || $date->getTimestamp() < $start || $date->getTimestamp() >= $end || !$this->submitted($order)) continue;
                if (!$first || [$date->getTimestamp(), $order->get_id()] < [$first->get_date_created()->getTimestamp(), $first->get_id()]) {
                    $first = $order;
                }
            }
            // Do not assume a missing order or resolve an ambiguous timestamp at the scan boundary.
            if (count($orders) >= self::PER_REQUEST) {
                $last = end($orders);
                if (!$first || !$last->get_date_created()
                    || $last->get_date_created()->getTimestamp() <= $first->get_date_created()->getTimestamp()) return null;
            }
            return $first;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Both windows share one paged scan, restricted to customers with a request.
     * Each window maps account ID to its first request in that window. Count distinct
     * checkouts and verified transactions per account, never the number of threads.
     */
    public function outcomes(array $windows, int $end): array {
        $all = $windows[30];
        $verify = function_exists('pc_folio_order_has_verified_wayforpay_payment');
        $placed = $paid = $seen = $result = [];
        if ($all) {
            $args = self::query(min($all), $end) + [
                'customer'=>array_keys($all), 'orderby'=>'ID', 'limit'=>self::BATCH,
            ];
            $page = 1;
            $scanned = 0;
            do {
                $orders = wc_get_orders($args + ['page'=>$page++]);
                if (!is_array($orders) || ($scanned += count($orders)) > self::MAX_CANDIDATES) {
                    throw new \RuntimeException();
                }
                foreach ($orders as $order) {
                    if (!$order instanceof \WC_Order || !$order->get_date_created()) throw new \RuntimeException();
                    $id = $order->get_id();
                    $account = $order->get_customer_id();
                    $created = $order->get_date_created()->getTimestamp();
                    if (isset($seen[$id]) || !isset($all[$account]) || $created < $all[$account]
                        || $created >= $end || !$this->submitted($order)) continue;
                    $seen[$id] = true;
                    $confirmed = $verify && pc_folio_order_has_verified_wayforpay_payment($order);
                    foreach ($windows as $days=>$customers) {
                        if (!isset($customers[$account]) || $created < $customers[$account]) continue;
                        $placed[$days][$account] = ($placed[$days][$account] ?? 0) + 1;
                        if ($confirmed) $paid[$days][$account][$order->get_transaction_id()] = true;
                    }
                }
            } while (count($orders) === self::BATCH);
        }
        foreach ($windows as $days=>$_) {
            $result[$days] = [
                'ordered'=>count($placed[$days] ?? []),
                'repeat_ordered'=>count(array_filter($placed[$days] ?? [], static fn($n) => $n > 1)),
                'paid'=>$verify ? count($paid[$days] ?? []) : null,
                'repeat_paid'=>$verify ? count(array_filter($paid[$days] ?? [], static fn($refs) => count($refs) > 1)) : null,
            ];
        }
        return $result;
    }
}
