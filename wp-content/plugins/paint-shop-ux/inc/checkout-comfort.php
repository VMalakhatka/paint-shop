<?php
defined('ABSPATH') || exit;

// Woo may have saved the English default as an option, bypassing its translated fallback.
add_filter('woocommerce_get_privacy_policy_text', static function ($text, $type) {
    if ($type === 'registration' && trim((string) $text) === 'Your personal data will be used to support your experience throughout this website, to manage access to your account, and for other purposes described in our [privacy_policy].') {
        return sprintf(
            /* translators: %s is the WooCommerce privacy policy link placeholder. */
            __('Your personal data will be used to support your experience throughout this website, to manage access to your account, and for other purposes described in our %s.', 'paint-shop-ux'),
            '[privacy_policy]'
        );
    }
    if ($type !== 'checkout' || trim((string) $text) !== 'Your personal data will be used to process your order, support your experience throughout this website, and for other purposes described in our [privacy_policy].') {
        return $text;
    }
    return sprintf(
        /* translators: %s is the WooCommerce privacy policy link placeholder. */
        __('Your personal data will be used to process your order, support your experience throughout this website, and for other purposes described in our %s.', 'paint-shop-ux'),
        '[privacy_policy]'
    );
}, 10, 2);

// Woo's temporary-password messages can arrive before their language packs.
add_action('wp', static function (): void {
    if (!function_exists('is_account_page') || !is_account_page()) return;
    add_filter('gettext_woocommerce', static function ($translation, $original) {
        if ($translation !== $original) return $translation;
        return match ($original) {
            /* translators: %1$s and %2$s wrap the link to resend a password email. */
            '%1$sResend%2$s' => __('%1$sResend%2$s', 'paint-shop-ux'),
            'Your account is using a temporary password. We emailed you a link to change your password.' =>
                __('Your account is using a temporary password. We emailed you a link to change your password.', 'paint-shop-ux'),
            'Please wait a moment before requesting another link to change your password.' =>
                __('Please wait a moment before requesting another link to change your password.', 'paint-shop-ux'),
            'Sorry, we were unable to resend the link. Please try again.' =>
                __('Sorry, we were unable to resend the link. Please try again.', 'paint-shop-ux'),
            'We have emailed you a new link to change your password.' =>
                __('We have emailed you a new link to change your password.', 'paint-shop-ux'),
            default => $translation,
        };
    }, 10, 2);
});

/** Keep classic checkout on the existing, email-based guest account workflow. */
add_filter('pre_option_woocommerce_enable_checkout_login_reminder', static function ($value) {
    return function_exists('is_checkout') && is_checkout() ? 'yes' : $value;
});
add_action('woocommerce_before_checkout_form', static function (): void {
    if (is_user_logged_in() || !function_exists('pc_guest_customer_attach_order')) return;
    echo '<section class="psu-checkout-account" aria-label="' . esc_attr__('Your account', 'paint-shop-ux') . '">';
    echo '<strong>' . esc_html__('Register while placing your order', 'paint-shop-ux') . '</strong>';
    echo '<p>' . esc_html__('You can sign in above or continue without signing in. After placing the order, we will create an account using your email and send a password setup link. If an account already uses that email, the order will be linked to it; signing in is required to access the account.', 'paint-shop-ux') . '</p>';
    echo '<a href="#billing_email">' . esc_html__('Continue and create an account', 'paint-shop-ux') . '</a></section>';
}, 11);

/** Match selected rates against the available rates for every actual package. */
function psu_checkout_all_rates_match(array $methods, array $packages, string $method_id): bool {
    if (!$packages || count($methods) !== count($packages)) return false;
    foreach ($packages as $index => $package) {
        $id = $methods[$index] ?? '';
        if (!is_string($id)) return false;
        $rate = $package['rates'][$id] ?? null;
        if (!$rate instanceof WC_Shipping_Rate || $rate->get_method_id() !== $method_id) return false;
    }
    return true;
}

add_filter('woocommerce_checkout_fields', static function (array $fields): array {
    if (isset($fields['billing']['billing_email'])) {
        $fields['billing']['billing_email']['required'] = true;
        $fields['billing']['billing_email']['validate'] = array_unique(array_merge(
            (array) ($fields['billing']['billing_email']['validate'] ?? []), ['email']
        ));
    }
    return $fields;
}, 1000);

function psu_checkout_validate_contact_and_pickup(array $data, WP_Error $errors): void {
    // Also reject missing fields, which Woo's standard field loop may skip.
    if (empty($data['billing_email']) && !$errors->get_error_message('billing_email_required')) {
        $errors->add('billing_email_required', __('Enter your email address.', 'paint-shop-ux'), ['id' => 'billing_email']);
    }
    if (!empty($data['billing_email']) && !is_email($data['billing_email']) && !$errors->get_error_message('billing_email_validation')) {
        $errors->add('billing_email_validation', __('Enter a valid email address.', 'paint-shop-ux'), ['id' => 'billing_email']);
    }
    $packages = WC()->shipping()->get_packages();
    $methods = (array) ($data['shipping_method'] ?? []);
    $type = $data['pnpm_delivery_type'] ?? $_POST['pnpm_delivery_type'] ?? '';
    // Only the NP validator can attest a saved courier address for this owner and request.
    $point = (in_array($type, ['branch', 'parcel_locker'], true)
        || ($type === 'address' && !empty($_POST['pnpm_book_id']) && apply_filters('psu_pnpm_saved_courier', false)))
        && psu_checkout_all_rates_match($methods, $packages, 'pnpm_nova_poshta');
    if (!$point && !psu_checkout_all_rates_match($methods, $packages, 'local_pickup')) return;
    foreach (['billing', 'shipping'] as $section) {
        foreach (['address_1', 'address_2', 'city', 'state', 'postcode'] as $field) {
            // These fields are hidden and unused for pickup or a carrier collection point; a stale postcode or
            // region must not leave an error that the buyer cannot correct.
            $errors->remove($section . '_' . $field . '_required');
            $errors->remove($section . '_' . $field . '_validation');
        }
    }
}
add_action('woocommerce_after_checkout_validation', 'psu_checkout_validate_contact_and_pickup', 1000, 2);

add_action('wp_enqueue_scripts', static function (): void {
    if (!function_exists('is_checkout') || !is_checkout() || is_wc_endpoint_url()) return;
    $base = dirname(__DIR__);
    $url = plugins_url('assets/', $base . '/paint-shop-ux.php');
    wp_enqueue_style('psu-checkout-comfort', $url . 'checkout-comfort.css', [], (string) filemtime($base . '/assets/checkout-comfort.css'));
    wp_enqueue_script('psu-checkout-comfort', $url . 'checkout-comfort.js', ['jquery', 'wc-checkout', 'wc-address-i18n'], (string) filemtime($base . '/assets/checkout-comfort.js'), true);
    wp_localize_script('psu-checkout-comfort', 'psuCheckoutReview', [
        'updating' => __('Updating total…', 'paint-shop-ux'),
        'failed' => __('Could not update the total. Check your connection and try again.', 'paint-shop-ux'),
        'retry' => __('Update total', 'paint-shop-ux'),
    ]);
});

// Publish the actual rate IDs after each recalculation, rather than guessing by label.
add_action('woocommerce_review_order_after_shipping', static function (): void {
    $ids = [];
    $point_rates = [];
    foreach (WC()->shipping()->get_packages() as $package) {
        foreach ($package['rates'] ?? [] as $id => $rate) {
            if ($rate->get_method_id() === 'local_pickup') $ids[] = (string) $id;
            if ($rate->get_method_id() === 'pnpm_nova_poshta') $point_rates[] = (string) $id;
        }
    }
    echo '<tr class="psu-pickup-hint" data-pickup-rates="' . esc_attr(wp_json_encode($ids)) . '" data-point-rates="' . esc_attr(wp_json_encode($point_rates)) . '" hidden><td colspan="2">';
    echo esc_html__('Store pickup: no street address is needed. Email is required.', 'paint-shop-ux') . '</td></tr>';
});

add_filter('woocommerce_available_payment_gateways', static function (array $gateways): array {
    if (isset($gateways['wayforpay'])) {
        $gateways['wayforpay']->order_button_text = __('Continue to card payment', 'paint-shop-ux');
    }
    return $gateways;
});

add_action('woocommerce_checkout_after_terms_and_conditions', static function (): void {
    if (!wc_terms_and_conditions_checkbox_enabled()) return;
    echo '<p id="psu-terms-error" hidden>' . esc_html__('To continue, agree to the store terms.', 'paint-shop-ux') . '</p>';
});
