<?php
/** Same-session hand-off only. Never accept order numbers or event data from the browser. */
defined('ABSPATH') || exit;

final class Lavka_Event_Delivery {
    const LAST = 'lca_last_batch';

    private static function token(string $name): string {
        $raw = $_POST[$name] ?? '';
        return is_string($raw) && preg_match('/^[a-f0-9]{32}$/D', $raw) ? $raw : '';
    }

    /** The caller already checked the nonce, current grant, staff status and Woo session. */
    public static function read(): array {
        $session = WC()->session;
        $now = time();
        $owner = get_current_user_id();
        $token = self::token('batch');
        $last = $session->get(self::LAST, []);
        $ack = self::token('received');
        $retry = ($_POST['retry'] ?? '') === '1';
        if ($retry && $token !== '') Lavka_Delivery_Health::record('batch_retry');

        // One cached non-empty batch. Piggyback the receipt on a later read so
        // measuring delivery never adds a request on the success path.
        if ($last && (($last['owner'] ?? null) !== $owner || ($last['at'] ?? 0) <= $now - 1800)) {
            $session->set(self::LAST, []);
            $last = [];
        }
        if ($last && $ack !== '' && hash_equals($last['receipt'], $ack)) {
            Lavka_Delivery_Health::record('batch_ack');
            $session->set(self::LAST, []);
            $last = [];
        }
        if ($last && $retry && hash_equals($last['token'], $token) && $last['at'] > $now - 90) {
            $cart = self::fresh($last['cart'], $now);
            $orders = Lavka_Order_Events::collect($last['refs']);
            Lavka_Delivery_Health::record('batch_replay');
            return ['events'=>array_merge($cart, $orders['events']), 'waiting'=>$last['waiting'],
                'receipt'=>$last['receipt']];
        }

        // A late or unmatched retry must not consume a later cart edit or
        // payment. Leave both queues for the next ordinary collection.
        if ($retry) return ['events'=>[], 'waiting'=>(bool) $session->get(Lavka_Order_Events::PENDING, [])];

        $queued = (array) $session->get(Lavka_Customer_Analytics::QUEUE, []);
        $cart = self::fresh($queued, $now);
        if ($queued) $session->set(Lavka_Customer_Analytics::QUEUE, []);
        Lavka_Delivery_Health::record('cart_dropped', count($queued) - count($cart));
        Lavka_Delivery_Health::record('cart_sent', count($cart));
        $orders = Lavka_Order_Events::collect();
        $result = ['events'=>array_merge($cart, $orders['events']), 'waiting'=>$orders['waiting']];
        if ($token !== '' && $result['events']) {
            // Store only references for orders. Never retain their payload or redirect.
            try { $result['receipt'] = bin2hex(random_bytes(16)); }
            catch (Throwable $ignored) { return $result; }
            $session->set(self::LAST, ['at'=>$now, 'owner'=>$owner, 'token'=>$token, 'cart'=>$cart,
                'refs'=>$orders['refs'], 'waiting'=>$orders['waiting'], 'receipt'=>$result['receipt']]);
            Lavka_Delivery_Health::record('batch_sent');
        }
        return $result;
    }

    private static function fresh(array $events, int $now): array {
        return array_values(array_filter($events, static fn($e) => ($e['time'] ?? 0) > $now - 1800));
    }
}
