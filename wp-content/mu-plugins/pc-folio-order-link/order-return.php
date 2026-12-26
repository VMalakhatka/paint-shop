<?php
/** Resume an order through WooCommerce’s authenticated view-order endpoint. */
defined('ABSPATH') || exit;

final class PC_Folio_Order_Return {
    // A route hint, never a credential. Do not copy the checkout key or accept a return URL.
    private const HINT = 'pc_view_order';

    private static function id($value): int {
        if (!is_string($value) && !is_int($value)) return 0;
        $id = (int) $value;
        return $id > 0 && (string) $id === (string) $value ? $id : 0;
    }

    private static function owned(int $id, $user): ?WC_Order {
        if (!$id || !$user instanceof WP_User || $user->ID <= 0) return null;
        $order = wc_get_order($id);
        return $order instanceof WC_Order && (int) $order->get_customer_id() === (int) $user->ID
            && user_can($user, 'view_order', $id) ? $order : null;
    }

    private static function destination(int $id, $user): string {
        $order = self::owned($id, $user);
        if (!$order) return '';
        $url = $order->get_view_order_url();
        if ($url !== wc_get_endpoint_url('view-order', $id, wc_get_page_permalink('myaccount'))) return '';
        $url = wp_validate_redirect($url, '');
        foreach ([PHP_URL_SCHEME, PHP_URL_HOST, PHP_URL_PORT] as $part) {
            if (!$url || wp_parse_url($url, $part) !== wp_parse_url(home_url(), $part)) return '';
        }
        return $url;
    }

    /** Both the My Account and the classic order-received login forms use this hook. */
    public static function form(): void {
        global $wp;
        if (is_view_order_page()) {
            // Do not signal whether this order exists before login.
            $id = self::id($wp->query_vars['view-order'] ?? null);
        } elseif (is_order_received_page()) {
            $id = self::id($wp->query_vars['order-received'] ?? null);
            $key = $_GET['key'] ?? '';
            $order = $id ? wc_get_order($id) : null;
            if (!$order instanceof WC_Order || !is_string($key) || $key === ''
                || !hash_equals($order->get_order_key(), wp_unslash($key))
                || $order->get_payment_method() !== 'bacs' || !$order->get_customer_id()) return;
        } else {
            return;
        }
        if (!$id) return;
        echo '<p class="woocommerce-info pc-order-login-help">'
            . esc_html__('Sign in with the email you used at checkout to return to your order. If you have just reset your password, use the new one.', 'pc-folio-order-link')
            . '</p>';
        echo '<input type="hidden" name="' . self::HINT . '" value="' . $id . '">';
        $link = static fn($url) => add_query_arg(self::HINT, $id, $url);
        add_filter('lostpassword_url', $link, 20);
        add_action('woocommerce_login_form_end', static function () use ($link) {
            remove_filter('lostpassword_url', $link, 20);
        });
    }

    public static function login($redirect, $user) {
        if (!isset($_POST[self::HINT])) return $redirect;
        // wp_signon() returns the authenticated WP_User before the next request's auth cookie.
        return self::destination(self::id($_POST[self::HINT]), $user) ?: wc_get_page_permalink('myaccount');
    }

    /** Only the matching account may get the hint in its HTML/plain reset email. */
    public static function recovery_email($login): void {
        $id = self::id($_GET[self::HINT] ?? null);
        if (!$id || !self::owned($id, get_user_by('login', $login))) return;
        add_filter('woocommerce_get_endpoint_url', [self::class, 'recovery_url'], 20, 2);
    }

    /** Keep the hint when Woo strips reset credentials before showing the password form. */
    public static function recovery_form(): void {
        if (isset($_GET[self::HINT], $_GET['key']) && (isset($_GET['id']) || isset($_GET['login'])) && is_account_page()) {
            add_filter('woocommerce_get_endpoint_url', [self::class, 'recovery_url'], 20, 2);
        }
    }

    public static function clear_recovery(): void {
        remove_filter('woocommerce_get_endpoint_url', [self::class, 'recovery_url'], 20);
    }

    public static function recovery_url($url, $endpoint) {
        if ($endpoint !== get_option('woocommerce_myaccount_lost_password_endpoint', 'lost-password')) return $url;
        $id = self::id($_GET[self::HINT] ?? null);
        return $id ? add_query_arg(self::HINT, $id, $url) : $url;
    }

    public static function setup_url($url, $order) {
        if ($order instanceof WC_Order && $order->get_payment_method() === 'bacs') {
            return add_query_arg(self::HINT, $order->get_id(), $url);
        }
        return $url;
    }

    /** WC_Form_Handler hardcodes My Account immediately after this successful reset hook. */
    public static function reset($user): void {
        $id = self::id($_GET[self::HINT] ?? null);
        // Woo 11.3 leaves guests signed out after reset. The verified reset user may
        // resume at view-order's login form, which still requires normal sign-in.
        $current = get_current_user_id();
        if (!$id || !$user instanceof WP_User || ($current && $current !== (int) $user->ID)) return;
        $view = self::destination($id, $user);
        if (!$view) return;
        $default = wp_validate_redirect(add_query_arg('password-reset', 'true', wc_get_page_permalink('myaccount')), '');
        if (!$default) return;
        add_filter('wp_redirect', static function ($url) use ($default, $view) {
            return $url === $default ? add_query_arg('password-reset', 'true', $view) : $url;
        });
    }
}
add_action('woocommerce_login_form_start', [PC_Folio_Order_Return::class, 'form']);
add_filter('woocommerce_login_redirect', [PC_Folio_Order_Return::class, 'login'], 40, 2);
add_action('woocommerce_reset_password_notification', [PC_Folio_Order_Return::class, 'recovery_email'], 5);
add_action('woocommerce_reset_password_notification', [PC_Folio_Order_Return::class, 'clear_recovery'], 15);
add_action('template_redirect', [PC_Folio_Order_Return::class, 'recovery_form'], 5);
add_action('template_redirect', [PC_Folio_Order_Return::class, 'clear_recovery'], 15);
add_filter('pc_guest_customer_account_url', static function ($url, $order) {
    return $order instanceof WC_Order && $order->get_payment_method() === 'bacs' && $order->get_customer_id()
        ? wc_get_endpoint_url('view-order', $order->get_id(), wc_get_page_permalink('myaccount')) : $url;
}, 10, 2);
add_filter('pc_guest_customer_set_password_url', [PC_Folio_Order_Return::class, 'setup_url'], 10, 2);
add_action('woocommerce_customer_reset_password', [PC_Folio_Order_Return::class, 'reset'], 100);
