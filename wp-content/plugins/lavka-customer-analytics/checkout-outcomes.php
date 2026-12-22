<?php
/** Classic Woo checkout health. Only the outcome survives until the shared daily upsert. */
defined('ABSPATH') || exit;

final class Lavka_Checkout_Outcomes {
    private static ?string $outcome = null;
    private static bool $processed = false;

    public static function boot(): void {
        // WC_Checkout has checked the nonce. Folio's early COD replay guard runs at priority 1.
        add_action('woocommerce_before_checkout_process', [self::class, 'begin'], 2, 0);
    }

    public static function begin(): void {
        if (self::$outcome !== null || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
            || isset($_POST['woocommerce_checkout_update_totals'])) return;
        self::$outcome = 'checkout_incomplete';
        // Register these only for a real checkout and after the store's validation and gateway filters.
        add_filter('woocommerce_add_error', [self::class, 'error'], PHP_INT_MAX, 1);
        add_action('woocommerce_after_checkout_validation', [self::class, 'validated'], PHP_INT_MAX, 2);
        add_action('woocommerce_checkout_order_processed', [self::class, 'processed'], 0, 0);
        add_filter('woocommerce_payment_successful_result', [self::class, 'gateway'], PHP_INT_MAX, 1);
        add_filter('woocommerce_checkout_no_payment_needed_redirect', [self::class, 'redirect'], PHP_INT_MAX, 1);
        add_action('shutdown', [self::class, 'finish'], 5, 0);
    }

    /** WC_Checkout turns caught exceptions into notices and clears notices before AJAX shutdown. */
    public static function error($message) {
        if (self::$outcome === 'checkout_incomplete' && !empty($message)) self::$outcome = 'checkout_failed';
        return $message;
    }

    public static function validated($_unused, $errors): void {
        if (self::$outcome === null || self::$processed) return;
        try {
            if (self::$outcome === 'checkout_failed' || ($errors instanceof WP_Error && $errors->has_errors())) {
                self::$outcome = 'checkout_validation';
            }
        } catch (Throwable $ignored) {
            // Do not change validation if a third-party error object misbehaves.
        }
    }

    public static function processed(): void {
        if (self::$outcome !== null) self::$processed = true;
    }

    /** The gateway hand-off may precede the payment itself. Never touch the redirect or order. */
    public static function gateway($result) {
        if (self::$processed && is_array($result)) {
            if (($result['result'] ?? '') === 'success') self::redirect($result['redirect'] ?? null);
            elseif (($result['result'] ?? '') === 'failure') self::$outcome = 'checkout_failed';
        }
        return $result;
    }

    public static function redirect($redirect) {
        if (self::$processed && is_string($redirect) && trim($redirect) !== '') self::$outcome = 'checkout_success';
        return $redirect;
    }

    public static function finish(): void {
        if (self::$outcome === null) return;
        $result = self::$outcome;
        self::$outcome = null;
        self::$processed = false;
        Lavka_Delivery_Health::checkout_outcome($result);
    }
}
