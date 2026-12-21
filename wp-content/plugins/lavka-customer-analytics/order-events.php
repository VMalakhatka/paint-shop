<?php
/** Consent-gated classic checkout. No account tag, gateway calls or redirect changes. */
defined('ABSPATH') || exit;

final class Lavka_Order_Events {
    const PENDING = 'lca_checkout_pending';
    private static ?array $current = null;

    public static function boot(): void {
        // Use the order Woo just saved, before guest association (20) and Folio split (90).
        add_action('woocommerce_checkout_order_processed', [self::class, 'capture'], 5, 3);
        add_filter('woocommerce_payment_successful_result', [self::class, 'success'], 999, 2);
        add_filter('woocommerce_checkout_no_payment_needed_redirect', [self::class, 'free'], 999, 2);
    }

    private static function eligible($order): bool {
        return $order instanceof WC_Order && $order->get_created_via() === 'checkout'
            && !$order->get_meta('_folio_parent_order_id') && !$order->get_meta('_folio_split_from_order_id')
            && $order->get_meta('_lca_consent') === 'granted'
            && Lavka_Customer_Analytics::enabled() && Lavka_Customer_Analytics::consent()
            && !Lavka_Customer_Analytics::staff();
    }

    /** Operational evidence. The verified parent carries the original charge even after a split. */
    public static function paid_cents($order): int {
        if (!function_exists('pc_folio_order_has_verified_wayforpay_payment')
            || $order->get_meta('_folio_parent_order_id') || $order->get_meta('_folio_split_from_order_id')
            || !pc_folio_order_has_verified_wayforpay_payment($order)) return 0;
        return (int) $order->get_meta('_pc_wfp_verified')['amount_cents'];
    }

    private static function payment(WC_Order $root): ?array {
        $cents = self::paid_cents($root);
        if (!$cents) return null;
        return ['name'=>'payment_confirmed', 'params'=>[
            'transaction_id'=>'woo-' . $root->get_id(), 'currency'=>'UAH', 'value'=>$cents / 100,
            'payment_type'=>'wayforpay', 'payment_state'=>'confirmed',
        ]];
    }

    /** Only product data and saved line totals. Never serialize an order, address or redirect. */
    private static function purchase(WC_Order $root, array $parts, array $products = []): ?array {
        $items = [];
        $shipping = $tax = $value = 0.0;
        foreach ($parts as $part) {
            $shipping += (float) $part->get_shipping_total();
            $tax += (float) $part->get_total_tax();
            foreach ($part->get_items() as $line) {
                $qty = (float) $line->get_quantity();
                if ($qty <= 0) continue;
                $id = $line->get_variation_id() ?: $line->get_product_id();
                $product = $products[$id] ?? $line->get_product();
                if (!$product instanceof WC_Product) return null;
                $value += (float) $line->get_total();
                $items[] = Lavka_Customer_Analytics::item($product, $qty, (float) $line->get_total() / $qty);
            }
        }
        if (!$items) return null;
        $params = Lavka_Customer_Analytics::ecommerce($items);
        // Do not multiply the rounded display price back into wholesale quantities.
        $params['value'] = round($value, 2);
        $params['currency'] = $root->get_currency();
        $params['transaction_id'] = 'woo-' . $root->get_id();
        $params['shipping'] = round($shipping, 2);
        $params['tax'] = round($tax, 2);
        $params['payment_state'] = self::paid_cents($root) ? 'confirmed' : 'unconfirmed';
        return ['name'=>'purchase', 'params'=>$params];
    }

    public static function capture($id, $unused, $order): void {
        self::$current = null;
        try {
            if (!self::eligible($order) || (int) $id !== $order->get_id()
                || (int) $order->get_customer_id() !== get_current_user_id()
                || !in_array($order->get_status(), ['pending','on-hold','processing','completed'], true)) return;
            // Keep the 120-line wholesale path on already loaded cart products.
            $products = [];
            foreach (WC()->cart ? WC()->cart->get_cart() : [] as $row) {
                $product = $row['data'] ?? null;
                if ($product instanceof WC_Product) $products[$product->get_id()] = $product;
            }
            $event = self::purchase($order, [$order], $products);
            if ($event) {
                self::$current = ['id'=>(int) $id, 'event'=>$event, 'owner'=>get_current_user_id(),
                    'card'=>$order->get_payment_method() === 'wayforpay'];
                Lavka_Delivery_Health::record('order_prepared');
                if (!self::$current['owner']) self::$current['origin'] = self::guest_proof($order);
            }
        } catch (Throwable $ignored) {
            // Diagnostics must never turn a valid checkout into a retry.
        }
    }

    /**
     * The guest plugin associates the saved order with a user at priority 20
     * without authenticating the shopper. Bind recovery to the originating
     * session, order secret and association at acceptance. A Woo cart copied
     * to another guest session cannot use this proof. No raw key in storage.
     */
    private static function guest_proof(WC_Order $order, bool $beforeLink = false): string {
        $session = WC()->session;
        if (get_current_user_id() !== 0 || !$session || !is_callable([$session, 'get_customer_id'])) return '';
        $guest = (string) $session->get_customer_id();
        $key = (string) $order->get_order_key();
        $owner = (int) $order->get_customer_id();
        if ($guest === '' || ctype_digit($guest) || $key === '') return '';
        if ($owner && ($order->get_meta('_pc_guest_customer_register_status') !== 'attached'
            || (string) $order->get_meta('_pc_guest_customer_user_id') !== (string) $owner)) return '';
        // The customer may change between capture and success. The session,
        // order ID and key must still match the original guest checkout.
        return hash_hmac('sha256', 'lca-guest:' . $order->get_id() . ':' . ($beforeLink ? 0 : $owner)
            . ':' . $guest . ':' . $key, wp_salt('nonce'));
    }

    private static function owns_reference(WC_Order $order, array $row): bool {
        $actor = get_current_user_id();
        if ($actor) return (int) $order->get_customer_id() === $actor;
        $proof = $row['guest_proof'] ?? '';
        return is_string($proof) && $proof !== '' && hash_equals($proof, self::guest_proof($order));
    }

    /** Only a successful result from the same checkout can release the snapshot. */
    private static function accepted(int $id): ?array {
        $current = self::$current;
        if (!$current || $id !== $current['id'] || get_current_user_id() !== $current['owner'] || !Lavka_Customer_Analytics::consent()
            || !Lavka_Customer_Analytics::enabled() || Lavka_Customer_Analytics::staff()) return null;
        self::$current = null;
        Lavka_Delivery_Health::record('order_accepted');
        // The next public page can recover a missed hand-off. Store no lines or order keys.
        try {
            if (!WC()->session) return $current['event']['params'];
            $pending = (array) WC()->session->get(self::PENDING, []);
            $ref = ['time'=>time(), 'purchase'=>true, 'card'=>$current['card'], 'owner'=>$current['owner']];
            if (!$current['owner']) {
                $saved = wc_get_order($id);
                if (empty($current['origin']) || !self::eligible($saved) || $saved->get_id() !== $id
                    || !hash_equals($current['origin'], self::guest_proof($saved, true))) {
                    return $current['event']['params'];
                }
                $ref['guest_proof'] = self::guest_proof($saved);
            }
            $pending[$id] = $ref;
            WC()->session->set(self::PENDING, array_slice($pending, -3, null, true));
        } catch (Throwable $ignored) {} // The in-request hand-off is independent of later recovery.
        return $current['event']['params'];
    }

    public static function success($result, $id) {
        try {
            if (!is_array($result) || ($result['result'] ?? '') !== 'success'
                || (int) ($result['order_id'] ?? $id) !== (int) $id) return $result;
            $params = self::accepted((int) $id);
            if ($params && wp_doing_ajax()) $result['lca_purchase'] = $params;
        } catch (Throwable $ignored) {}
        return $result;
    }

    /** Zero-total orders have a redirect filter but no payment-result filter in classic Woo. */
    public static function free($url, $order) {
        try {
            if ($order instanceof WC_Order) self::accepted($order->get_id());
        } catch (Throwable $ignored) {}
        return $url;
    }

    /** No ID lookup from request input. Only references saved by this Woo session. */
    public static function collect(?array $replay = null): array {
        $events = $keep = $refs = [];
        $pending = $replay ?? (array) WC()->session->get(self::PENDING, []);
        foreach ($pending as $id=>$row) {
            if (($row['time'] ?? 0) <= time() - 1800 || ($row['owner'] ?? null) !== get_current_user_id()) continue;
            try {
                $order = wc_get_order($id);
                if (!self::eligible($order) || $order->get_id() !== (int) $id || !self::owns_reference($order, $row)
                    || in_array($order->get_status(), ['failed','cancelled','refunded','trash'], true)) continue;
                $start = count($events);
                $original = $row;
                if ($row['purchase']) {
                    $ready = self::for_order($order);
                    $events = array_merge($events, $ready);
                    if ($ready) $row['purchase'] = false;
                } elseif ($payment = self::payment($order)) {
                    // A Folio split can happen between the first read and
                    // payment confirmation. Recheck it without loading lines.
                    if (!self::parts($order)) continue;
                    $events[] = $payment;
                }
                // Recheck the order on a replay, but never expand the original
                // hand-off to include a new payment or consume its pending entry.
                if ($replay !== null) {
                    $delta = array_splice($events, $start);
                    foreach ($delta as $event) {
                        if (in_array($event['name'], $original['sent'] ?? [], true)) $events[] = $event;
                    }
                    continue;
                }
                if (count($events) > $start) {
                    $original['sent'] = array_column(array_slice($events, $start), 'name');
                    $refs[$id] = $original;
                }
                if ($row['card'] && !self::paid_cents($order)) $keep[$id] = $row;
            } catch (Throwable $ignored) {}
        }
        if ($replay === null && $keep !== $pending) WC()->session->set(self::PENDING, $keep);
        return ['events'=>$events, 'waiting'=>(bool) $keep, 'refs'=>$refs];
    }

    /** Receipt fallback and same-session recovery use the same validated split and root ID. */
    public static function for_order(WC_Order $root): array {
        if (!self::eligible($root) || in_array($root->get_status(), ['failed','cancelled','refunded','trash'], true)) return [];
        $parts = self::parts($root);
        if (!$parts) return [];
        return array_values(array_filter([self::purchase($root, $parts), self::payment($root)]));
    }

    private static function parts(WC_Order $root): array {
        $ids = $root->get_meta('_folio_child_order_ids') ?: [];
        if (!is_array($ids)) return [];
        $parts = [];
        foreach ($ids as $id) {
            if ((!is_string($id) && !is_int($id)) || !ctype_digit((string) $id) || !(int) $id || (int) $id === $root->get_id() || isset($parts[(int) $id])) return [];
            $part = wc_get_order((int) $id);
            if (!$part instanceof WC_Order || $part->get_id() !== (int) $id || $part->get_customer_id() !== $root->get_customer_id()
                || $part->get_currency() !== $root->get_currency()) return [];
            $parents = array_filter([$part->get_meta('_folio_parent_order_id'), $part->get_meta('_folio_split_from_order_id')]);
            if (!$parents) return [];
            foreach ($parents as $idRef) {
                if ((!is_int($idRef) && !is_string($idRef)) || (string) $idRef !== (string) $root->get_id()) return [];
            }
            $parts[(int) $id] = $part;
        }
        if (!$parts) $parts = [$root];
        foreach ($parts as $part) {
            if (!in_array($part->get_status(), ['pending','on-hold','processing','completed'], true)) return [];
        }
        return array_values($parts);
    }
}
