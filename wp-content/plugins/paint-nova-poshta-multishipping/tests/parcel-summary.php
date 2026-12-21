<?php
/** Synthetic classic cart/checkout fragments. Reuse the carrier and Woo session test doubles. */
use Paint\NovaPoshta\Checkout\CheckoutIntegration;
use Paint\NovaPoshta\Domain\DeliveryPolicy;

require __DIR__ . '/checkout-delivery.php';
foreach (['Domain/ExternalShipmentPolicy', 'Infrastructure/RecipientDirectory', 'Infrastructure/WarehouseDirectory',
    'Domain/ParcelCollection', 'Checkout/CheckoutIntegration', 'Checkout/ParcelSummary'] as $class) require_once __DIR__ . '/../src/' . $class . '.php';

class PC_Folio_COD_Checkout { public static function validatedParcels(array $parts) {} }
function psu_checkout_cod_allowed() { return true; }
function is_admin() { return false; }
function esc_attr($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function esc_html($value) { return esc_attr($value); }
function esc_html__($value, $domain) { return esc_html(__($value, $domain)); }
function esc_html_e($value, $domain) { echo esc_html__($value, $domain); }
function wp_kses_post($html) { return $html; }
function _n($one, $many, $n, $domain) { return $n === 1 ? $one : $many; }

$wc = new class($wc->session) {
    public array $packages = [];
    public float $freight = 0;
    public float $balance = 1000;
    public $cart;
    public function __construct(public $session) { $this->cart = $this; }
    public bool $cod = false;
    public function payment_gateways() { return $this; }
    public function get_available_payment_gateways() { return $this->cod ? ['cod'=>true] : []; }
    public function shipping() { return $this; }
    public function get_packages() { return $this->packages; }
    public function get_shipping_total() { return $this->freight; }
    public function get_shipping_tax() { return 0; }
    public function get_total($context) { return $context === 'edit' ? $this->balance : 'formatted'; }
};
$checks = 0;
$api_failure = false;
$roles = [];
$options[DeliveryPolicy::OPTION_NAME] = DeliveryPolicy::defaults();
$method = ['pnpm_nova_poshta:2'];
$wc->session->set('chosen_shipping_methods', $method);
$wc->session->set('pnpm_recipient', []);
$wc->session->set('pnpm_quote', []);
$multi = package(1000, 200, [1 => 1, 2 => 2]);
$wc->packages = [$multi];
$integration = CheckoutIntegration::create();
function parcel_fragment(): string {
    global $integration, $calls, $wc;
    $before = [$calls, (array) $wc->session];
    ob_start();
    $integration->renderQuoteSummary();
    $html = trim(ob_get_clean());
    check($before === [$calls, (array) $wc->session], 'Rendering must not issue requests or change session');
    return $html;
}

$initial = parcel_fragment();
check(str_contains($initial, '2 parcels') && str_contains($initial, 'Warehouse 1') && str_contains($initial, 'Warehouse 2'), 'Preview both origins');
check(str_contains($initial, 'Enter the destination city') && !str_contains($initial, '0.00'), 'No price before destination');
$wc->packages[0]['contents']['test']['quantity'] = 4;
check(parcel_fragment() === '', 'No parcel promise for an incomplete plan');
$wc->packages = [$multi];
$wc->packages[0]['contents']['test']['pc_retail_location_review'] = true;
check(parcel_fragment() === '', 'Do not promise a shipment for a legacy line in review');
$wc->packages = [$multi];
$address = ['city_ref' => 'recipient', 'delivery_type' => 'branch'];
$wc->session->set('pnpm_recipient', $address);
$quote = calculate($multi);
$html = parcel_fragment();
check(substr_count($html, 'pnpm-parcel-origin"') === 2 && str_contains($html, '1200.00'), 'Two estimates plus discounted Woo total');
check(!isset($integration->filterPaymentGateways(['cod' => true])['cod']), 'No COD on two parcels');
check(str_contains($html, 'Choose another payment method') && !str_contains($html, 'Covered by the store'), 'Explain restriction without fake store credit');

$quote['shipments'][0]['customer_label'] = 'Kyiv';
$quote['shipments'][1]['customer_label'] = 'Odesa';
$quote['quotes'][0]['carrier_cost'] = 80;
$quote['quotes'][1]['carrier_cost'] = 90;
$quote['quotes'] = array_reverse($quote['quotes']);
$quote['policy'] = array_replace($quote['policy'], ['store_total' => 50, 'customer_total' => 120, 'total' => 170]);
$wc->session->set('pnpm_quote', $quote);
$example = parcel_fragment();
check(preg_match('~Kyiv</dt><dd>80.00</dd>.*Odesa</dt><dd>90.00</dd>~s', $example), 'Match by location, independent of quote order');
check(str_contains($example, '−50.00') && str_contains($example, '≈ 120.00') && str_contains($example, '≈ 1120.00'), 'Deduct store contribution only once');
$allowed = $quote;
$allowed['policy']['cod_allowed'] = true;
$allowed['shipments'][0]['items'][0]['line_units'] = 1;
$allowed['shipments'][0]['items'][0]['line_amount_cents'] = 60000;
$allowed['shipments'][1]['items'][0]['cart_item_key'] = 'another';
$allowed['shipments'][1]['items'][0]['line_units'] = 2;
$allowed['shipments'][1]['items'][0]['line_amount_cents'] = 40000;
$wc->session->set('pnpm_quote', $allowed);
check(!str_contains(parcel_fragment(), 'If you choose'), 'A disabled Woo gateway cannot be offered');
check(str_contains(parcel_fragment(), 'Choose a branch or parcel locker'), 'Do not rule out COD while the recipient is choosing a branch');
$allowed['recipient']['point_ref'] = 'selected';
$wc->session->set('pnpm_recipient', $allowed['recipient']);
$wc->session->set('pnpm_quote', $allowed);
check(str_contains(parcel_fragment(), 'Choose another payment method'), 'Disabled COD after branch selection');
$wc->cod = true;
$codExample = parcel_fragment();
check(str_contains($codExample, 'If you choose') && str_contains($codExample, '600.00') && str_contains($codExample, '400.00')
    && str_contains($codExample, '1120.00') && !str_contains($codExample, 'Choose another'), 'Two separate collections without transfer or delivery charges');
$wc->cod = false;
$wc->session->set('pnpm_recipient', $address);
$wc->session->set('pnpm_quote', $quote);
$wc->packages = [package(1000, 200, [1 => 2, 2 => 1])];
check(parcel_fragment() === '', 'Hide a stale estimate after reallocating quantities');
$wc->packages = [package(1000, 200, [2 => 3])];
check(parcel_fragment() === '', 'Hide a stale estimate after removing one origin');
$wc->packages = [$multi];
$wc->freight = 120;
check(!str_contains(parcel_fragment(), 'Total including delivery'), 'Do not double-count shipping charged in Woo');
$wc->freight = 0;
$wc->session->set('pnpm_recipient', ['city_ref' => 'other']);
check(parcel_fragment() === '', 'Do not show a quote from a previous destination');
$wc->session->set('pnpm_recipient', $address);
foreach ([['pnpm_pickup:1'], ['pnpm_customer_ttn'], ['pnpm_nova_poshta:2', 'flat_rate:1']] as $chosen) {
    $wc->session->set('chosen_shipping_methods', $chosen);
    check(parcel_fragment() === '', 'Skip pickup, external TTN or ambiguous packages');
}
$wc->session->set('chosen_shipping_methods', $method);
foreach (['missing', 'duplicate', 'mismatch', 'negative', 'price'] as $problem) {
    $bad = $quote;
    switch ($problem) {
        case 'missing': unset($bad['quotes'][1]); break;
        case 'duplicate': $bad['quotes'][0]['location_id'] = 1; break;
        case 'mismatch': $bad['policy']['customer_total'] = 119.99; break;
        case 'negative': $bad['quotes'][0]['parcel_locker_surcharge'] = -5; break;
        case 'price': $bad['quotes'][0]['carrier_cost'] = 99; break;
    }
    $wc->session->set('pnpm_quote', $bad);
    $html = parcel_fragment();
    check(str_contains($html, 'will determine the price') && !str_contains($html, 'pnpm-parcel-line '), 'No misleading estimate on ' . $problem);
}
$quote['quotes'][0]['parcel_locker_surcharge'] = 10.01;
$quote['policy']['total'] = 180.01;
$quote['policy']['customer_total'] = 130.01;
$wc->session->set('pnpm_quote', $quote);
check(str_contains(parcel_fragment(), '100.01') && str_contains(parcel_fragment(), '1130.01'), 'Locker fee and cents included once');
$wc->balance = 1500;
$wc->packages = [package(1500, 200, [1 => 1, 2 => 1])];
calculate($wc->packages[0]);
$html = parcel_fragment();
check(str_contains($html, '−200.00') && str_contains($html, '≈ 0.00') && str_contains($html, '≈ 1500.00'), 'Genuine full coverage distinguished from unknown');
$api_failure = true;
calculate($wc->packages[0]);
$unknown = parcel_fragment();
check(str_contains($unknown, '2 parcels') && str_contains($unknown, 'will determine the price') && !str_contains($unknown, '0.00'), 'Carrier outage');
$api_failure = false;
calculate(package(1500, 0, [1 => 1, 2 => 1]));
check(str_contains(parcel_fragment(), 'will determine the price'), 'Missing weight');
calculate(package(1500, 200, [9 => 1]));
check(str_contains(parcel_fragment(), 'pnpm-checkout-summary-error'), 'Keep allocation errors');
$wc->packages = [package(1500, 200)];
calculate($wc->packages[0]);
$html = parcel_fragment();
check(str_contains($html, '1 parcel') && !str_contains($html, 'pnpm-parcel-summary'), 'Keep single shipment UI');
echo "Parcel summary: $checks checks passed.\n";
