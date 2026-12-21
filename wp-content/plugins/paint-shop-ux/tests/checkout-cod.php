<?php
/** Standalone contract tests. No DB, HTTP, mail, payment or stock operations. */
namespace Paint\NovaPoshta\Domain {
    class CartShipmentBuilder {
        public function build($package) { return $GLOBALS['plan']; }
    }
    class PolicyCalculator {
        public function calculate($components, $total, $count) { return ['profile'=>'retail', 'cod_allowed'=>$GLOBALS['policy_allowed'] && ($count === 1 || $GLOBALS['allow_split'])]; }
    }
}
namespace {
    define('ABSPATH', __DIR__);
    $hooks = []; $checks = 0; $admin = false; $ajax = false; $pay = false; $settings = [];
    function add_action($name, $callback, $priority = 10, $args = 1) { add_filter($name, $callback, $priority, $args); }
    function add_filter($name, $callback, $priority = 10, $args = 1) { $GLOBALS['hooks'][$name] = [$callback, $priority, $args]; }
    function __($text, $domain = '') { return $text; }
    function WC() { return $GLOBALS['wc']; }
    function is_admin() { return $GLOBALS['admin']; }
    function wp_doing_ajax() { return $GLOBALS['ajax']; }
    function is_wc_endpoint_url($endpoint) { return $GLOBALS['pay']; }
    function get_option($name, $default = []) { return $GLOBALS['settings']; }
    function get_woocommerce_currency() { return $GLOBALS['currency']; }
    class WC_Product { public function needs_shipping() { return true; } }
    class PC_Folio_COD_Checkout {
        public static $split = [];
        public static function validated() { self::$split = []; }
        public static function validatedParcels($amounts) { self::$split = $amounts; }
        public static function dispatching() { return false; }
    }
    class WC_Shipping_Rate {
        public function __construct(private $method = 'pnpm_nova_poshta') {}
        public function get_method_id() { return $this->method; }
    }
    class WP_Error {
        public $errors = [];
        public function add($code, $message) { $this->errors[$code] = $message; }
    }
    class WC_Order {
        public $method = 'cod'; public $paid = null; public $external = []; public $shipping = [];
        public function get_payment_method() { return $this->method; }
        public function get_date_paid() { return $this->paid; }
        public function get_meta($key, $single) { return $this->external; }
        public function get_shipping_methods() { return $this->shipping; }
    }
    $wc = new class {
        public $cart; public $session; public $shipping;
        public function shipping() { return $this->shipping; }
    };
    $wc->cart = new class {
        public $physical = true, $shipping = 0, $tax = 0, $fees = [], $total = 100;
        public function needs_shipping() { return $this->physical; }
        public function get_total($context) { return $context === 'edit' ? $this->total : 'formatted'; }
        public function get_shipping_total() { return $this->shipping; }
        public function get_shipping_tax() { return $this->tax; }
        public function get_fees() { return $this->fees; }
        public function get_cart_contents_total() { return 85.50; }
        public function get_cart_contents_tax() { return 14.50; }
    };
    $wc->session = new class {
        public $data = [];
        public function get($key, $default = []) { return $this->data[$key] ?? $default; }
    };
    $wc->shipping = new class { public $packages = []; public function get_packages() { return $this->packages; } };
    $rate = new WC_Shipping_Rate();
    $package = ['contents_cost' => 100, 'rates' => ['np:7' => $rate, 'pickup:2' => new WC_Shipping_Rate('local_pickup'), 'external:4' => new WC_Shipping_Rate('pnpm_customer_ttn')]];
    $recipient = ['city_ref' => 'fixture', 'delivery_type' => 'branch'];
    $quote = ['recipient' => $recipient, 'errors' => [], 'shipments' => [['location_id' => 7]], 'policy' => ['cod_allowed' => true], 'estimate_available' => false];
    $reset = static function () use ($wc, $package, $recipient, $quote) {
        $GLOBALS['settings'] = []; $GLOBALS['pay'] = false; $GLOBALS['admin'] = false; $GLOBALS['ajax'] = false;
        $GLOBALS['plan'] = ['shipments' => [['location_id' => 7]], 'errors' => []]; $GLOBALS['policy_allowed'] = true;
        $GLOBALS['currency'] = 'UAH'; $GLOBALS['allow_split'] = false;
        $wc->cart->total = 100; $wc->cart->tax = $wc->cart->shipping = 0; $wc->cart->fees = [];
        $wc->cart->physical = true; $wc->shipping->packages = [3 => $package];
        $wc->session->data = ['chosen_shipping_methods' => [3 => 'np:7'], 'pnpm_recipient' => $recipient, 'pnpm_quote' => $quote];
    };
    $assert = static function ($ok, $label) use (&$checks) { if (!$ok) throw new \RuntimeException($label); $checks++; };
    require_once dirname(__DIR__, 2) . '/paint-nova-poshta-multishipping/src/Domain/ParcelCollection.php';
    require_once dirname(__DIR__, 2) . '/paint-nova-poshta-multishipping/src/Shipping/CheckoutRates.php';
    require dirname(__DIR__) . '/inc/checkout-cod.php';
    $reset();
    $assert(psu_checkout_cod_allowed(), 'Eligible single parcel, unknown tariff/weight allowed');
    $gateways = ['bacs' => new \stdClass(), 'cod' => new \stdClass()];
    $assert(psu_checkout_cod_gateways($gateways) === $gateways, 'Existing COD retained');
    $assert(psu_checkout_cod_gateways(['bacs'=>$gateways['bacs']]) === ['bacs'=>$gateways['bacs']], 'Disabled or previously removed COD never reinserted');
    foreach ([[], [3=>'unknown'], [3=>'pickup:2'], [3=>'external:4'], [3=>['np:7']], [0=>'np:7'], [3=>'np:7',4=>'np:7']] as $methods) {
        $assert(!psu_checkout_cod_allowed($methods), 'Reject missing, forged, pickup, external, malformed, wrong-index or multiple rates');
    }
    foreach ([
        static function () use ($wc) { $wc->cart->physical = false; },
        static function () { $GLOBALS['pay'] = true; },
        static function () { $GLOBALS['settings'] = ['checkout_enabled'=>'no']; },
        static function () use ($wc) { $wc->shipping->packages = []; },
        static function () use ($wc, $package) { $wc->shipping->packages[4] = $package; },
        static function () use ($wc) { $wc->session->data['pnpm_quote'] = []; },
        static function () use ($wc) { $wc->session->data['pnpm_quote']['errors'] = ['allocation error']; },
        static function () use ($wc) { $wc->session->data['pnpm_quote']['policy']['cod_allowed'] = false; },
        static function () use ($wc) { $wc->session->data['pnpm_quote']['policy']['cod_allowed'] = 'yes'; },
        static function () use ($wc) { $wc->session->data['pnpm_quote']['shipments'][] = ['location_id'=>8]; },
        static function () use ($wc) { $wc->session->data['pnpm_recipient']['city_ref'] = 'changed'; },
        static function () { $GLOBALS['plan']['shipments'][] = ['location_id'=>8]; },
        static function () { $GLOBALS['plan']['errors'] = ['allocation changed']; },
        static function () { $GLOBALS['policy_allowed'] = false; },
    ] as $mutate) {
        $reset(); $mutate();
        $assert(!psu_checkout_cod_allowed(), 'Unsafe or stale checkout is denied');
        $assert(psu_checkout_cod_gateways($gateways) === ['bacs'=>$gateways['bacs']], 'Only COD removed');
        $errors = new WP_Error(); $errors->add('other', 'Keep');
        psu_checkout_cod_validate(['payment_method'=>'cod','shipping_method'=>[3=>'np:7']], $errors);
        $assert(isset($errors->errors['psu_cod_unavailable'], $errors->errors['other']), 'Forged POST rejected without clearing other errors');
    }
    $split = static function ($type = 'branch') use ($reset, $wc) {
        $reset();
        $GLOBALS['allow_split'] = true;
        $pkg = &$wc->shipping->packages[3];
        $pkg['destination'] = ['country'=>'UA'];
        $pkg['contents'] = ['shared'=>['data'=>new WC_Product(),'quantity'=>3,'pc_alloc_plan'=>[7=>1, 8=>2]]];
        $line = ['cart_item_key'=>'shared','line_amount_cents'=>10000,'line_units'=>3];
        $shipments = [
            ['location_id'=>7,'quantity'=>1,'items'=>[$line + ['quantity'=>1]]],
            ['location_id'=>8,'quantity'=>2,'items'=>[$line + ['quantity'=>2]]],
        ];
        $GLOBALS['plan']['shipments'] = $shipments;
        $wc->session->data['pnpm_recipient'] = ['city_ref'=>'city','point_ref'=>'point','delivery_type'=>$type];
        $wc->session->data['pnpm_quote'] = [
            'recipient'=>$wc->session->data['pnpm_recipient'], 'shipments'=>$shipments,
            'payment_collection'=>'carrier','errors'=>[], 'estimate_available'=>false,
            'policy'=>['shipment_count'=>2, 'profile'=>'retail', 'cod_allowed'=>true],
        ];
    };
    foreach (['branch','parcel_locker'] as $type) {
        $split($type);
        $assert(psu_checkout_cod_allowed(null, $amounts) && $amounts === [7=>3333,8=>6667], 'Per-parcel goods incl. tax reconciled to cents');
        $assert(psu_checkout_cod_gateways($gateways) === $gateways, 'Eligible native COD remains');
        $assert(!isset(psu_checkout_cod_gateways(['bacs'=>true])['cod']), 'Admin-disabled gateway remains disabled');
        $errors = new WP_Error();
        psu_checkout_cod_validate(['payment_method'=>'cod','shipping_method'=>[3=>'np:7']], $errors);
        $assert(!$errors->errors && PC_Folio_COD_Checkout::$split === $amounts, 'Pass validated amounts to Folio hand-off');
        PC_Folio_COD_Checkout::$split = [];
        $errors->add('payment', 'Gateway disabled');
        psu_checkout_cod_validate(['payment_method'=>'cod','shipping_method'=>[3=>'np:7']], $errors);
        $assert(!PC_Folio_COD_Checkout::$split, 'A rejected gateway cannot authorize a split');
    }
    foreach ([
        'profile disabled' => static function () { $GLOBALS['allow_split'] = false; },
        'session disabled' => static function () use ($wc) { $wc->session->data['pnpm_quote']['policy']['cod_allowed'] = false; },
        'stale role' => static function () use ($wc) { $wc->session->data['pnpm_quote']['policy']['profile'] = 'partner'; },
        'another country' => static function () use ($wc) { $wc->shipping->packages[3]['destination']['country'] = 'PL'; },
        'not UAH' => static function () { $GLOBALS['currency'] = 'EUR'; },
        'address' => static function () use ($split) { $split('address'); },
        'missing point' => static function () use ($wc) {
            $wc->session->data['pnpm_recipient']['point_ref'] = $wc->session->data['pnpm_quote']['recipient']['point_ref'] = '';
        },
        'external' => static function () use ($wc) { $wc->session->data['chosen_shipping_methods'] = [3=>'external:4']; },
        'charge in Woo' => static function () use ($wc) { $wc->session->data['pnpm_quote']['payment_collection'] = 'order'; },
        'shipping' => static function () use ($wc) { $wc->cart->shipping = 10; },
        'shipping tax' => static function () use ($wc) { $wc->cart->tax = 0.01; },
        'fee' => static function () use ($wc) { $wc->cart->fees = ['other']; },
        'mismatched total' => static function () use ($wc) { $wc->cart->total += 0.01; },
        'old quote' => static function () use ($wc) { $wc->session->data['pnpm_quote']['shipments'][0]['location_id'] = 1; },
        'changed split' => static function () use ($wc) { $wc->shipping->packages[3]['contents']['shared']['pc_alloc_plan'] = [7=>2,8=>1]; },
        'blocked line' => static function () use ($wc) { $wc->shipping->packages[3]['contents']['shared']['pc_retail_location_review'] = 1; },
        'amount cannot be reconciled' => static function () use ($wc) {
            $bad = &$GLOBALS['plan']['shipments'];
            foreach ($bad as &$group) $group['items'][0]['line_amount_cents']++;
            $wc->session->data['pnpm_quote']['shipments'] = $bad;
        },
    ] as $case=>$mutate) {
        $split(); $mutate();
        $assert(!psu_checkout_cod_allowed(null, $amounts) && !$amounts, 'Deny split for '.$case);
        $errors = new WP_Error();
        psu_checkout_cod_validate(['payment_method'=>'cod','shipping_method'=>[3=>'np:7']], $errors);
        $assert(isset($errors->errors['psu_cod_unavailable']), 'Reject forged split for '.$case);
    }
    $reset(); $errors = new WP_Error();
    psu_checkout_cod_validate(['payment_method'=>'cod','shipping_method'=>[3=>'np:7']], $errors);
    $assert(!$errors->errors, 'Valid POST accepted');
    psu_checkout_cod_validate(['payment_method'=>'bacs','shipping_method'=>[]], $errors);
    $assert(!$errors->errors, 'Other payments not affected');
    $wc->session->data = []; $admin = true;
    $assert(psu_checkout_cod_gateways($gateways) === $gateways, 'Admin editor unaffected');
    $ajax = true;
    $assert(!isset(psu_checkout_cod_gateways($gateways)['cod']), 'AJAX remains guarded');
    $reset(); $session = $wc->session; $wc->session = null;
    $assert(!psu_checkout_cod_allowed(), 'No session is denied'); $wc->session = $session;
    $cart = $wc->cart; $wc->cart = null;
    $assert(!psu_checkout_cod_allowed(), 'No cart is denied'); $wc->cart = $cart;
    $order = new WC_Order(); $order->shipping = [$rate];
    $before = serialize($order);
    $assert(psu_checkout_cod_order_status('processing', $order) === 'on-hold', 'Unpaid native NP COD stays on hold');
    $assert(serialize($order) === $before, 'No order, collection amount or paid flag mutation');
    $order->paid = 'already-paid';
    $assert(psu_checkout_cod_order_status('processing', $order) === 'processing', 'Existing paid fact untouched');
    $order->paid = null; $order->external = ['fixture'];
    $assert(psu_checkout_cod_order_status('processing', $order) === 'processing', 'External TTN not rewritten');
    $order->external = []; $order->method = 'bacs';
    $assert(psu_checkout_cod_order_status('processing', $order) === 'processing', 'Other gateway untouched');
    $order->method = 'cod'; $order->shipping = [new WC_Shipping_Rate('local_pickup')];
    $assert(psu_checkout_cod_order_status('processing', $order) === 'processing', 'Other shipping untouched');
    $assert($hooks['woocommerce_gateway_title'][0]('Title', 'bacs') === 'Title', 'Other payment title unchanged');
    $assert($hooks['woocommerce_gateway_title'][0]('Title', 'cod') === 'Payment on receipt (Nova Poshta)', 'COD title');
    $assert($hooks['woocommerce_available_payment_gateways'][1] > 1000, 'Does not override NP external-TTN filter');
    echo "Checkout COD: {$checks} checks passed; no external operations.\n";
}
