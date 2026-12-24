<?php

namespace Paint\NovaPoshta\Checkout;

use Paint\NovaPoshta\Infrastructure\ApiClient;
use Paint\NovaPoshta\Infrastructure\RecipientDirectory;
use Paint\NovaPoshta\Infrastructure\RecipientIdentity;
use Paint\NovaPoshta\Domain\ExternalShipmentPolicy;
use Paint\NovaPoshta\Infrastructure\WarehouseDirectory;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Paint\NovaPoshta\Infrastructure\DeliveryAddresses;
use Paint\NovaPoshta\Shipping\CheckoutRates;
use WC_Order;

defined('ABSPATH') || exit;

final class CheckoutIntegration
{
    private array $checkedAddress = [];
    /** Manual destination verified in this checkout request only. */
    private ?array $checkedPoint = null;

    public function __construct(
        private readonly RecipientDirectory $recipients,
        private readonly WarehouseDirectory $warehouses
    ) {
    }

    public static function create(): self
    {
        $api = new ApiClient();
        return new self(new RecipientDirectory($api), new WarehouseDirectory($api));
    }

    public function hooks(): void
    {
        add_action('wp_enqueue_scripts', [$this, 'assets']);
        add_action('woocommerce_after_order_notes', [$this, 'renderFields']);
        add_action('woocommerce_checkout_update_order_review', [$this, 'captureState']);
        add_action('woocommerce_store_api_checkout_update_order_from_request', [$this, 'validateStorePhone'], 10, 2);
        add_filter('pcoe_np_recipient_phone_error', static fn(string $error, string $phone): string => $error ?: RecipientIdentity::phoneError($phone), 10, 2);
        add_filter('woocommerce_checkout_fields', [$this, 'phoneFields'], 1001);
        add_action('woocommerce_after_checkout_validation', [$this, 'validate'], 10, 2);
        add_action('woocommerce_checkout_create_order', [$this, 'saveOrder'], 20, 2);
        add_action('woocommerce_checkout_order_processed', static function () {
            if (!WC()->session) return;
            $choice = WC()->session->get('pnpm_book_choice', []);
            if (!$choice) return;
            WC()->session->__unset('pnpm_book_choice');
            if (!empty($choice['revision'])) {
                WC()->session->__unset('pnpm_recipient');
                WC()->session->__unset('pnpm_quote');
            }
        }, 100);
        add_filter('psu_pnpm_saved_courier', fn(bool $selected): bool => $selected || ($this->checkedAddress['delivery_type'] ?? '') === 'address');
        add_filter('woocommerce_available_payment_gateways', [$this, 'filterPaymentGateways'], 900);
        add_action('woocommerce_review_order_after_shipping', [$this, 'renderQuoteSummary']);
        add_action('woocommerce_cart_totals_after_shipping', [$this, 'renderQuoteSummary']);
        add_action('wp_ajax_pnpm_search_recipient_cities', [$this, 'searchCities']);
        add_action('wp_ajax_nopriv_pnpm_search_recipient_cities', [$this, 'searchCities']);
        add_action('wp_ajax_pnpm_search_recipient_points', [$this, 'searchPoints']);
        add_action('wp_ajax_nopriv_pnpm_search_recipient_points', [$this, 'searchPoints']);
        add_action('wp_ajax_pnpm_recipient_point', [$this, 'pointDetails']);
        add_action('wp_ajax_nopriv_pnpm_recipient_point', [$this, 'pointDetails']);
    }

    public function assets(): void
    {
        if (function_exists('is_cart') && is_cart()) {
            wp_enqueue_style('pnpm-checkout', PNPM_URL . 'assets/checkout.css', [], PNPM_VERSION);
        }
        if (!function_exists('is_checkout') || !is_checkout() || is_order_received_page()) {
            return;
        }
        $this->enqueueAssets();
    }

    public function enqueueAssets(bool $approval = false, bool $manager = false): void
    {
        wp_enqueue_style('pnpm-checkout', PNPM_URL . 'assets/checkout.css', [], PNPM_VERSION);
        wp_enqueue_script('pnpm-checkout', PNPM_URL . 'assets/checkout.js', ($approval || $manager) ? ['jquery'] : ['jquery', 'wc-checkout'], filemtime(PNPM_DIR . 'assets/checkout.js'), true);
        wp_localize_script('pnpm-checkout', 'pnpmCheckout', [
            'approval' => $approval,
            'manager' => $manager,
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('pnpm_checkout_directory'),
            'searching' => __('Searching Nova Poshta...', 'paint-nova-poshta-multishipping'),
            'nothingFound' => __('Nothing was found. Refine the search.', 'paint-nova-poshta-multishipping'),
            'requestFailed' => __('Nova Poshta directory could not be loaded.', 'paint-nova-poshta-multishipping'),
            'branchLabel' => __('Nova Poshta branch', 'paint-nova-poshta-multishipping'),
            'parcelLockerLabel' => __('Nova Poshta parcel locker', 'paint-nova-poshta-multishipping'),
            'point' => PointCard::labels(),
        ]);
    }

    public function renderFields($checkout): void
    {
        if (!$this->checkoutEnabled()) {
            return;
        }
        $state = WC()->session ? (array) WC()->session->get('pnpm_recipient', []) : [];
        $this->renderDestination($state, false, 'checkout');
    }

    public function renderDestination(array $state = [], bool $approval = false, string $bookMode = ''): void
    {
        echo '<section class="pnpm-checkout-fields" id="pnpm-checkout-fields">';
        echo '<h3>' . esc_html__('Nova Poshta delivery', 'paint-nova-poshta-multishipping') . '</h3>';
        echo '<p class="pnpm-checkout-intro">' . esc_html__('Choose the destination. Delivery is paid separately to Nova Poshta, not with the goods. The estimate and any store contribution are shown below.', 'paint-nova-poshta-multishipping') . '</p>';

        if ($bookMode !== '' && is_user_logged_in()) AddressBook::render(get_current_user_id(), $bookMode, $state);
        woocommerce_form_field('pnpm_city_label', [
            'type' => 'text',
            'required' => true,
            'class' => ['form-row-wide', 'pnpm-directory-field'],
            'label' => __('City or settlement', 'paint-nova-poshta-multishipping'),
            'placeholder' => __('Start typing and choose a city from the list', 'paint-nova-poshta-multishipping'),
            'custom_attributes' => ['autocomplete' => 'off'],
        ], (string) ($state['city_label'] ?? ''));
        echo '<input type="hidden" id="pnpm_city_ref" name="pnpm_city_ref" value="' . esc_attr((string) ($state['city_ref'] ?? '')) . '">';
        echo '<div class="pnpm-directory-results" id="pnpm-city-results" hidden></div>';

        woocommerce_form_field('pnpm_delivery_type', [
            'type' => 'select',
            'required' => true,
            'class' => ['form-row-wide'],
            'label' => __('How to receive the parcel', 'paint-nova-poshta-multishipping'),
            'options' => [
                'branch' => __('Nova Poshta branch', 'paint-nova-poshta-multishipping'),
                'parcel_locker' => __('Nova Poshta parcel locker', 'paint-nova-poshta-multishipping'),
                'address' => __('Courier delivery to the address', 'paint-nova-poshta-multishipping'),
            ],
        ], (string) ($state['delivery_type'] ?? 'branch'));

        echo '<div id="pnpm-point-fields">';
        woocommerce_form_field('pnpm_point_label', [
            'type' => 'text',
            'required' => true,
            'class' => ['form-row-wide', 'pnpm-directory-field'],
            'label' => __('Branch or parcel locker', 'paint-nova-poshta-multishipping'),
            'placeholder' => __('Enter a number or address and choose from the list', 'paint-nova-poshta-multishipping'),
            'custom_attributes' => ['autocomplete' => 'off'],
        ], (string) ($state['point_label'] ?? ''));
        echo '<input type="hidden" id="pnpm_point_ref" name="pnpm_point_ref" value="' . esc_attr((string) ($state['point_ref'] ?? '')) . '">';
        echo '<div class="pnpm-directory-results" id="pnpm-point-results" aria-live="polite" hidden></div>';
        echo '<div id="pnpm-point-card" class="pnpm-point-card" aria-live="polite" hidden></div></div>';
        echo '<div class="pnpm-address-help" id="pnpm-address-help"' . (($state['delivery_type'] ?? 'branch') === 'address' ? '' : ' style="display:none"') . '>';
        echo '<p class="pnpm-point-warning" role="status">' . esc_html__('Address delivery costs more than delivery to a branch. You can choose a Nova Poshta branch in the delivery type above.', 'paint-nova-poshta-multishipping') . '</p>';
        if ($approval) woocommerce_form_field('pnpm_address', ['type'=>'text', 'class'=>['form-row-wide'],
            'label'=>__('Courier street and building', 'paint-nova-poshta-multishipping'),
            'autocomplete'=>'shipping street-address', 'custom_attributes'=>['maxlength'=>'300']], (string)($state['address'] ?? ''));
        else echo '<p>' . esc_html__('For courier delivery, fill in the shipping street and building in the standard address fields above.', 'paint-nova-poshta-multishipping') . '</p>';
        echo '</div>';
        echo '</section>';
    }

    public function captureState(string $posted_data): void
    {
        if (!WC()->session) {
            return;
        }
        parse_str($posted_data, $data);
        $state = $this->sanitizeState($data);
        if (isset($data['pnpm_book_id']) && is_user_logged_in()) {
            WC()->session->set('pnpm_book_choice', [
                'owner'=>get_current_user_id(),
                'id'=>sanitize_text_field((string)$data['pnpm_book_id']),
                'revision'=>sanitize_text_field((string)($data['pnpm_book_revision'] ?? '')),
            ]);
        }
        $previous = (array) WC()->session->get('pnpm_recipient', []);
        WC()->session->set('pnpm_recipient', $state);
        if ($previous !== $state) {
            foreach (array_keys((array) (WC()->cart?->get_shipping_packages() ?? [])) as $package_index) {
                WC()->session->set('shipping_for_package_' . $package_index, false);
            }
            WC()->session->set('pnpm_quote', []);
        }
    }

    public function phoneFields(array $fields): array
    {
        // Woo normally supplies billing_phone only. Another recipient needs an editable number.
        foreach (['billing', 'shipping'] as $section) {
            $key = $section . '_phone';
            if (!isset($fields[$section][$key])) {
                $fields[$section][$key] = [
                    'label' => __('Recipient phone', 'paint-nova-poshta-multishipping'),
                    'type' => 'tel', 'required' => false, 'priority' => 100,
                    'autocomplete' => $section . ' tel', 'class' => ['form-row-wide', 'pnpm-phone-only'],
                ];
            }
        }
        return $fields;
    }

    public function validate(array $data, \WP_Error $errors): void
    {
        $this->checkedAddress = [];
        $this->checkedPoint = null;
        $methods = $this->shippingMethods($data);
        $storeShipment = $this->novaPoshtaSelected($methods);
        if (!$this->needsPhone($methods)) return;
        $field = empty($data['ship_to_different_address']) ? 'billing_phone' : 'shipping_phone';
        if ($storeShipment && !empty($_POST['pnpm_book_id'])) {
            try {
                $this->checkedAddress = DeliveryAddresses::selection(get_current_user_id(), wp_unslash($_POST), false);
            } catch (\RuntimeException $error) {
                $errors->add('pnpm_saved_address', $error->getMessage());
                return;
            }
        }
        $phone = $this->checkedAddress['phone'] ?? $data[$field] ?? '';
        $phoneError = RecipientIdentity::phoneError(is_string($phone) ? $phone : '');
        if ($phoneError !== '') {
            $errors->add('pnpm_recipient_phone', $phoneError, ['id' => $field]);
        }
        if (!$storeShipment) return;
        $posted = wp_unslash($_POST);
        $input = $data + (is_array($posted) ? $posted : []);
        $state = $this->sanitizeState($input);
        if ($this->checkedAddress && array_diff_assoc($state, $this->checkedAddress)) {
            $errors->add('pnpm_saved_address', __('Select the saved delivery address again or enter the delivery details manually.', 'paint-nova-poshta-multishipping'));
        }
        if (($input['pnpm_delivery_type'] ?? 'branch') !== $state['delivery_type']) {
            $errors->add('pnpm_point_invalid', __('Choose a Nova Poshta branch or parcel locker from the list.', 'paint-nova-poshta-multishipping'));
            return;
        }
        if ($state['city_ref'] === '') {
            $errors->add('pnpm_city_required', __('Choose a city from the Nova Poshta list.', 'paint-nova-poshta-multishipping'));
        }
        if ($state['delivery_type'] !== 'address' && $state['point_ref'] === '') {
            $errors->add('pnpm_point_required', __('Choose a Nova Poshta branch or parcel locker from the list.', 'paint-nova-poshta-multishipping'));
        }
        if (!$this->checkedAddress && $state['delivery_type'] === 'address') {
            $different = !empty($data['ship_to_different_address']);
            $address = trim((string) ($data[$different ? 'shipping_address_1' : 'billing_address_1'] ?? ''));
            if ($address === '') {
                $errors->add('pnpm_address_required', __('Enter the courier delivery street and building.', 'paint-nova-poshta-multishipping'));
            }
        }
        $quote = WC()->session ? (array) WC()->session->get('pnpm_quote', []) : [];
        foreach ((array) ($quote['errors'] ?? []) as $quoteError) {
            $errors->add('pnpm_quote_error', sanitize_text_field((string) $quoteError));
        }
        if (empty($quote['policy']) || ($quote['recipient'] ?? []) !== $state) {
            $errors->add('pnpm_quote_missing', __('Delivery has not been calculated yet. Check the Nova Poshta destination.', 'paint-nova-poshta-multishipping'));
            return;
        }

        // A price covers the city and service only. Saved addresses already did their own exact lookup.
        if ($this->checkedAddress || $state['delivery_type'] === 'address' || $phoneError !== ''
            || $state['city_ref'] === '' || $state['point_ref'] === '' || !empty($quote['errors'])) return;

        $kind = $state['delivery_type'] === 'parcel_locker' ? 'postomat' : 'branch';
        $point = $this->warehouses->find($state['city_ref'], $state['point_ref'], $kind);
        if (is_wp_error($point) && !in_array($point->get_error_code(), ['pnpm_point_invalid', 'pnpm_point_unavailable'], true)) {
            $errors->add('pnpm_directory_unavailable', __('The Nova Poshta directory is temporarily unavailable. Your selection is kept. Please try placing the order again later.', 'paint-nova-poshta-multishipping'));
            return;
        }
        if (is_wp_error($point) || !$point['selectable'] || $point['label'] === ''
            || mb_strtolower($point['label']) !== mb_strtolower($state['point_label'])) {
            $errors->add('pnpm_point_unavailable', __('The selected point could not be verified. Search and select it again.', 'paint-nova-poshta-multishipping'), ['id'=>'pnpm_point_label']);
            return;
        }
        $this->checkedPoint = ['state'=>$state, 'label'=>$point['label']];
    }

    /** Store API also updates draft orders while typing. Validate at final submission only. */
    public function validateStorePhone(WC_Order $order, \WP_REST_Request $request): void
    {
        if ($request->get_method() !== 'POST' || !str_ends_with(rtrim($request->get_route(), '/'), '/checkout')) return;
        $methods = array_map(static fn($line) => $line->get_method_id(), $order->get_shipping_methods());
        if (!$this->needsPhone($methods)) return;
        $error = RecipientIdentity::phoneError(RecipientIdentity::orderPhone($order));
        if ($error !== '') throw new RouteException('pnpm_recipient_phone', $error, 400);
    }

    private function needsPhone(array $methods): bool
    {
        foreach ($methods as $rate) {
            if (is_string($rate) && in_array(explode(':', $rate, 2)[0], ['pnpm_nova_poshta', ExternalShipmentPolicy::RATE, 'novaposhta'], true)) return true;
        }
        return false;
    }

    public function saveOrder(WC_Order $order, array $data): void
    {
        if (!$this->novaPoshtaSelected($this->shippingMethods($data))) {
            return;
        }
        $state = WC()->session ? (array) WC()->session->get('pnpm_recipient', []) : $this->sanitizeState($data);
        $quote = WC()->session ? (array) WC()->session->get('pnpm_quote', []) : [];
        if ($this->checkedAddress) {
            if ((int)$order->get_customer_id() !== get_current_user_id() || array_diff_assoc($state, $this->checkedAddress)) {
                throw new \RuntimeException(__('Select the saved delivery address again or enter the delivery details manually.', 'paint-nova-poshta-multishipping'));
            }
            DeliveryAddresses::apply($order, $this->checkedAddress);
        } else {
            // Do not write an unverified session selection if it changed after validation.
            if ($this->checkedPoint !== null || ($state['delivery_type'] ?? '') !== 'address') {
                if (($this->checkedPoint['state'] ?? null) !== $state || ($quote['recipient'] ?? null) !== $state) {
                    throw new \RuntimeException(__('The selected point could not be verified. Search and select it again.', 'paint-nova-poshta-multishipping'));
                }
                $state['point_label'] = $this->checkedPoint['label'];
                $quote['recipient'] = $state;
            }
            $order->update_meta_data('_pnpm_recipient', $state);
        }
        $order->update_meta_data('_pnpm_checkout_quote', $quote);
        $order->update_meta_data('_pnpm_shipment_count', count((array) ($quote['shipments'] ?? [])));
    }

    public function filterPaymentGateways(array $gateways): array
    {
        if ((is_admin() && !wp_doing_ajax()) || !$this->novaPoshtaSelected() || !isset($gateways['cod']) || !WC()->session) {
            return $gateways;
        }
        $quote = (array) WC()->session->get('pnpm_quote', []);
        if (isset($quote['policy']['cod_allowed']) && !$quote['policy']['cod_allowed']) {
            unset($gateways['cod']);
        }
        return $gateways;
    }

    public function renderQuoteSummary(): void
    {
        if (!WC()->session || !$this->novaPoshtaSelected() || \Paint\NovaPoshta\Domain\ExternalShipmentPolicy::selected()) {
            return;
        }
        $quote = (array) WC()->session->get('pnpm_quote', []);
        $quote_errors = array_values(array_filter(array_map('sanitize_text_field', (array) ($quote['errors'] ?? []))));
        if ($quote_errors !== []) {
            echo '<tr class="pnpm-checkout-summary pnpm-checkout-summary-error"><th>' . esc_html__('Nova Poshta calculation', 'paint-nova-poshta-multishipping') . '</th><td>';
            echo '<span class="pnpm-cod-note">' . esc_html(implode(' ', $quote_errors)) . '</span></td></tr>';
            return;
        }
        $policy = is_array($quote['policy'] ?? null) ? $quote['policy'] : [];
        $recipient = (array) WC()->session->get('pnpm_recipient', []);
        // There is one saved NP quote per checkout, not one per independent Woo package.
        if (count($this->shippingMethods()) !== 1) return;
        if (!$policy || ($quote['recipient'] ?? []) !== $recipient) {
            if (empty($recipient['city_ref'])) {
                $packages = WC()->shipping()->get_packages();
                if (count($packages) === 1) {
                    $locations = CheckoutRates::allocatedLocations(reset($packages), true);
                    if (count($locations) > 1) ParcelSummary::preview(array_keys($locations));
                }
            }
            return;
        }
        $shipments = count((array) ($quote['shipments'] ?? []));
        if ($shipments > 1) {
            // Cart fragments can outlive a quote after changing quantities or stores.
            $packages = WC()->shipping()->get_packages();
            if (count($packages) !== 1) return;
            $origins = CheckoutRates::allocatedLocations(reset($packages), true);
            if (count($origins) !== $shipments || $origins != array_column($quote['shipments'], 'quantity', 'location_id')) return;
            ParcelSummary::render($quote);
            return;
        }
        echo '<tr class="pnpm-checkout-summary"><th>' . esc_html__('Nova Poshta calculation', 'paint-nova-poshta-multishipping') . '</th><td>';
        echo '<strong>' . esc_html(sprintf(
            /* translators: %d: parcel count. */
            _n('%d parcel', '%d parcels', $shipments, 'paint-nova-poshta-multishipping'),
            $shipments
        )) . '</strong><br>';
        if (empty($quote['estimate_available'])) {
            echo esc_html__('The delivery price will be determined by Nova Poshta. No delivery fee is included in the payment for goods.', 'paint-nova-poshta-multishipping');
        } else {
            echo esc_html(sprintf(
            /* translators: 1: carrier total, 2: store contribution. */
            __('Carrier total: %1$s. Store contribution: %2$s.', 'paint-nova-poshta-multishipping'),
            wp_strip_all_tags(wc_price((float) ($policy['total'] ?? 0))),
            wp_strip_all_tags(wc_price((float) ($policy['store_total'] ?? 0)))
            ));
            echo '<br>' . esc_html(sprintf(
                /* translators: %s: estimated amount payable to carrier. */
                __('Estimated payment to Nova Poshta: %s. Final packaging and charges are confirmed by the carrier.', 'paint-nova-poshta-multishipping'),
                wp_strip_all_tags(wc_price((float) ($policy['customer_total'] ?? 0)))
            ));
        }
        if (!empty($quote['base_transport_free'])) {
            echo '<br>' . esc_html__('Free delivery covers the base tariff only. Insurance and additional services are paid by the recipient.', 'paint-nova-poshta-multishipping');
        }
        if (isset($policy['cod_allowed']) && !$policy['cod_allowed']) {
            echo '<br><span class="pnpm-cod-note">' . esc_html__('Cash on delivery is not available for this order. Choose prepayment.', 'paint-nova-poshta-multishipping') . '</span>';
        }
        echo '</td></tr>';
    }

    public function searchCities(): void
    {
        check_ajax_referer('pnpm_checkout_directory', 'nonce');
        $result = $this->recipients->searchCities(wp_unslash((string) ($_GET['query'] ?? '')));
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()], 400);
        }
        wp_send_json_success(['items' => $result]);
    }

    public function searchPoints(): void
    {
        check_ajax_referer('pnpm_checkout_directory', 'nonce');
        $city_ref = sanitize_text_field(wp_unslash((string) ($_GET['cityRef'] ?? '')));
        $query = sanitize_text_field(wp_unslash((string) ($_GET['query'] ?? '')));
        $kind = sanitize_key(wp_unslash((string) ($_GET['kind'] ?? 'branch')));
        $expected = $kind === 'parcel_locker' ? 'postomat' : 'branch';
        $result = $this->warehouses->searchRecipientPage($city_ref, $query, max(1, (int) ($_GET['page'] ?? 1)), $expected);
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()], 400);
        }
        wp_send_json_success($result);
    }

    public function pointDetails(): void
    {
        check_ajax_referer('pnpm_checkout_directory', 'nonce');
        $city = sanitize_text_field(wp_unslash((string) ($_GET['cityRef'] ?? '')));
        $ref = sanitize_text_field(wp_unslash((string) ($_GET['ref'] ?? '')));
        $result = $this->warehouses->find($city, $ref);
        $kind = sanitize_key(wp_unslash((string) ($_GET['kind'] ?? 'branch')));
        if (is_wp_error($result) || $result['kind'] !== ($kind === 'parcel_locker' ? 'postomat' : 'branch')) {
            wp_send_json_error(['message' => __('The selected point could not be verified. Search and select it again.', 'paint-nova-poshta-multishipping')], 400);
        }
        wp_send_json_success(['item' => $result]);
    }

    /** @param array<string,mixed> $data @return array<string,string> */
    private function sanitizeState(array $data): array
    {
        $delivery_type = sanitize_key((string) ($data['pnpm_delivery_type'] ?? 'branch'));
        if (!in_array($delivery_type, ['branch', 'parcel_locker', 'address'], true)) {
            $delivery_type = 'branch';
        }
        return [
            'city_label' => sanitize_text_field((string) ($data['pnpm_city_label'] ?? '')),
            'city_ref' => sanitize_text_field((string) ($data['pnpm_city_ref'] ?? '')),
            'delivery_type' => $delivery_type,
            'point_label' => sanitize_text_field((string) ($data['pnpm_point_label'] ?? '')),
            'point_ref' => sanitize_text_field((string) ($data['pnpm_point_ref'] ?? '')),
        ];
    }

    private function shippingMethods(array $data = []): array
    {
        $chosen = function_exists('WC') && WC() && WC()->session ? (array) WC()->session->get('chosen_shipping_methods', []) : [];
        $posted = $data['shipping_method'] ?? [];
        return is_array($posted) ? array_replace($chosen, array_filter($posted, 'is_string')) : $chosen;
    }

    private function novaPoshtaSelected(?array $methods = null): bool
    {
        foreach ($methods ?? $this->shippingMethods() as $rate) {
            if (is_string($rate) && explode(':', $rate, 2)[0] === 'pnpm_nova_poshta') return true;
        }
        return false;
    }

    private function checkoutEnabled(): bool
    {
        $settings = get_option('pnpm_settings', []);
        return !is_array($settings) || ($settings['checkout_enabled'] ?? 'yes') === 'yes';
    }
}
