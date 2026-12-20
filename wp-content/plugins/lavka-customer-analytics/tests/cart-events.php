<?php
/** Offline reproduction of the Woo 11.3.2 cart hook order, without a store or an order. */
if (PHP_SAPI !== 'cli') exit;
ob_start();
require __DIR__ . '/model.php';
ob_end_clean();

// Keep dispatcher frames between set_quantity and the registered callback.
final class CartEventDispatcher {
    public function dispatch(...$args): void { $this->invoke(...$args); }
    private function invoke(...$args): void { Lavka_Customer_Analytics::quantity(...$args); }
}
function quantity_hook(...$args): void { (new CartEventDispatcher())->dispatch(...$args); }

class WC_Cart extends Cart {
    public array $lines = [];
    public $onChange = null;
    public function get_cart_item($key) { return $this->lines[$key] ?? []; }
    public function set_quantity($key, $quantity, $refresh = true): void {
        $old = $this->lines[$key]['quantity'];
        $this->lines[$key]['quantity'] = $quantity;
        if ($this->onChange) ($this->onChange)($this);
        quantity_hook($key, $quantity, $old, $this);
    }
    public function add_to_cart($key, $quantity, $variation = 0): void {
        if (isset($this->lines[$key])) {
            $this->set_quantity($key, $this->lines[$key]['quantity'] + $quantity, false);
        } else {
            $this->lines[$key] = ['data'=>new WC_Product(), 'quantity'=>$quantity];
        }
        Lavka_Customer_Analytics::add_to_cart($key, 1, $quantity, $variation);
    }
}
function drain_events(): array {
    $events = WC()->session->get(Lavka_Customer_Analytics::QUEUE, []);
    WC()->session->set(Lavka_Customer_Analytics::QUEUE, []);
    check(count($events) === count(array_unique(array_column($events, 'id'))), 'Unique IDs for distinct mutations');
    return array_map(static fn($e) => [$e['name'], $e['params']['items'][0]['quantity'], $e['params']['value']], $events);
}

$n = 0;
$wc->session = new Session();
$cart = $wc->cart = new WC_Cart();
$ajax = true;
$admin = false;
$caps = [];
$_COOKIE['lca_consent'] = 'granted_v2';
$_REQUEST = ['wc-ajax'=>'add_to_cart'];
$one = ['add_to_cart', 1.0, 25.0];
$cart->add_to_cart('paint', 1);
check(drain_events() === [$one], 'New line');
$cart->add_to_cart('paint', 1);
check(drain_events() === [$one] && $cart->lines['paint']['quantity'] === 2, 'Repeat add counts 25 once');

$_REQUEST = ['action'=>'pc_bulk_add_to_cart'];
$cart->add_to_cart('paint', 1);
$cart->add_to_cart('paint', 1);
$cart->add_to_cart('variation', 2, 99);
$cart->add_to_cart('variation', 0.5, 99);
check(drain_events() === [$one, $one, ['add_to_cart', 2.0, 50.0], ['add_to_cart', 0.5, 12.5]],
    'Repeated adds, same request, variation and fractional stock');

$_REQUEST = ['action'=>'pc_cart_update_item'];
$cart->set_quantity('paint', 5, false);
$cart->add_to_cart('paint', 1);
$cart->set_quantity('paint', 7);
$cart->set_quantity('paint', 7);
$cart->set_quantity('paint', 4);
check(drain_events() === [$one, $one, $one, ['remove_from_cart', 3.0, 75.0]], 'Independent edits and decrement');

$cart->onChange = static function ($cart) {
    $cart->onChange = null;
    $cart->set_quantity('variation', 4.5, false);
    $cart->add_to_cart('variation', 3, 99);
};
$cart->add_to_cart('paint', 1);
check(drain_events() === [['add_to_cart', 2.0, 50.0], ['add_to_cart', 3.0, 75.0], $one],
    'Nested independent edit and nested add');

$_COOKIE['lca_consent'] = 'denied';
$cart->add_to_cart('paint', 1);
$cart->set_quantity('paint', 9);
$_COOKIE['lca_consent'] = 'granted';
$caps['manage_woocommerce'] = true;
$cart->add_to_cart('paint', 1);
$cart->set_quantity('paint', 12);
$caps = [];
$_REQUEST = ['wc-ajax'=>'checkout'];
$cart->add_to_cart('paint', 1);
check(drain_events() === [], 'Refusal, staff and checkout exclusions');
echo "PASS: $n cart mutation assertions\n";
