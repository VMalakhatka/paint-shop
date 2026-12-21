<?php
/** One classic COD checkout per browser session, cart generation and set of lines. */
defined('ABSPATH') || exit;

final class PC_Folio_COD_Retry {
    private const GENERATION = 'pc_cod_generation';
    private const TTL = 15 * MINUTE_IN_SECONDS;
    private static $lock = '';
    private static $receipt = '';
    private static $order_id = 0;

    /** Do not use order emails, posted customer IDs, IPs or the shared logged-out WP nonce as identity. */
    private static function owner(): string {
        if (!WC()->session || !WC()->cart) return '';
        $session = (string) WC()->session->get_customer_id();
        if ($session === '') return '';
        return wp_hash(get_current_blog_id() . ':' . $session . ':' . get_current_user_id() . ':' . wp_get_session_token(), 'nonce');
    }

    /** Two simultaneously opened tabs issue the same token. Rebuilding the cart after acceptance starts another generation. */
    private static function token(string $owner): string {
        $lines = [];
        foreach (WC()->cart->get_cart() as $key => $line) $lines[$key] = (string) $line['quantity'];
        if (!$lines) return '';
        ksort($lines);
        $generation = WC()->session->get(self::GENERATION, 'first');
        return hash_hmac('sha256', wp_json_encode([$owner, $generation, $lines]), wp_salt('nonce'));
    }

    public static function field(): void {
        $owner = self::owner();
        if (!$owner) return;
        $token = self::token($owner);
        if ($token) echo '<input type="hidden" name="pc_cod_intent" value="' . esc_attr($token) . '">';
    }

    public static function form(): void {
        if (isset($_POST['woocommerce_checkout_place_order'])) self::guard();
    }

    /** Run before WC's empty-cart shortcut and before customer creation, stock, Folio, payment or analytics. */
    public static function guard(): void {
        global $wpdb;
        if (self::$lock || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !function_exists('WC')
            || isset($_POST['woocommerce_checkout_update_totals']) || !is_string($_POST['payment_method'] ?? null)
            || wc_clean(wp_unslash($_POST['payment_method'])) !== 'cod') return;
        $nonce = $_POST['woocommerce-process-checkout-nonce'] ?? $_POST['_wpnonce'] ?? '';
        if (!is_string($nonce) || !wp_verify_nonce(wp_unslash($nonce), 'woocommerce-process_checkout')) {
            self::stop(false);
        }

        $owner = self::owner();
        $token = $_POST['pc_cod_intent'] ?? '';
        if (!$owner || !is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) self::stop(false);
        $lock = 'pc-cod:' . substr(hash('sha256', $wpdb->prefix . ':' . $owner), 0, 48);
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== '1') self::stop(true);
        self::$lock = $lock;
        add_action('shutdown', [self::class, 'unlock'], PHP_INT_MAX);

        $receipt = 'pc_cod_' . wp_hash($owner . ':' . $token, 'nonce');
        $saved = get_transient($receipt);
        $current = self::token($owner);
        // An old tab may never order, clear, or send a newly filled cart to the previous thank-you page.
        if ($current !== '' && !hash_equals($current, $token)) self::stop(false);
        if (is_array($saved)) {
            if (empty($saved['done'])) self::stop(true);
            $order = wc_get_order((int) $saved['id']);
            if (!$order instanceof WC_Order || $order->get_payment_method() !== 'cod'
                || !hash_equals($receipt, (string) $order->get_meta('_pc_cod_receipt'))
                || (int) $order->get_customer_id() !== $saved['customer']
                || (get_current_user_id() && get_current_user_id() !== $saved['customer'])
                || $order->has_status(['failed', 'cancelled', 'refunded', 'trash'])) self::stop(false);
            // Rebuild Woo's local URL. Never cache or replay order keys, gateway payloads or lca_purchase.
            $url = wp_validate_redirect($order->get_checkout_order_received_url(), '');
            if (!$url || wp_parse_url($url, PHP_URL_HOST) !== wp_parse_url(home_url(), PHP_URL_HOST)
                || wp_parse_url($url, PHP_URL_SCHEME) !== wp_parse_url(home_url(), PHP_URL_SCHEME)
                || wp_parse_url($url, PHP_URL_PORT) !== wp_parse_url(home_url(), PHP_URL_PORT)) self::stop(false);
            do_action('pc_folio_cod_outcome', 'replay');
            self::respond(['result' => 'success', 'redirect' => $url]);
        }
        if ($current === '') self::stop(false);
        self::$receipt = $receipt;
    }

    /** Rejected checkout validation never reaches this hook and does not consume the token. */
    public static function stamp($order): void {
        if (self::$receipt && $order->get_payment_method() === 'cod') $order->update_meta_data('_pc_cod_receipt', self::$receipt);
    }

    public static function created($order): void {
        if (!self::$receipt || $order->get_meta('_pc_cod_receipt') !== self::$receipt) return;
        self::$order_id = (int) $order->get_id();
        set_transient(self::$receipt, ['id' => self::$order_id, 'done' => false], self::TTL);
    }

    private static function accepted(int $id): void {
        if (!$id || $id !== self::$order_id) return;
        $order = wc_get_order($id);
        if (!$order || $order->get_payment_method() !== 'cod' || $order->get_meta('_pc_cod_receipt') !== self::$receipt) return;
        // A guest may now be linked to an account. Bind to the actual post-checkout owner, never their email.
        set_transient(self::$receipt, ['id' => $id, 'customer' => (int) $order->get_customer_id(), 'done' => true], self::TTL);
        WC()->session->set(self::GENERATION, wp_generate_uuid4());
    }

    public static function success($result, $id) {
        if (is_array($result) && ($result['result'] ?? '') === 'success'
            && (int) ($result['order_id'] ?? $id) === (int) $id && !empty($result['redirect'])) self::accepted((int) $id);
        return $result;
    }

    public static function free($url, $order) {
        if ($url && $order instanceof WC_Order) self::accepted((int) $order->get_id());
        return $url;
    }

    private static function stop(bool $busy): void {
        if ($busy) do_action('pc_folio_cod_outcome', 'busy');
        $text = $busy
            ? __('Your order is being processed. Do not place the order again. Check its status or contact the store.', 'pc-folio-order-link')
            : __('Your cart or session has changed. Check your orders and refresh checkout before continuing.', 'pc-folio-order-link');
        self::respond(['result' => 'failure', 'messages' => '<ul class="woocommerce-error" role="alert"><li>' . esc_html($text) . '</li></ul>']);
    }

    private static function respond(array $response): void {
        // A concurrent request can still hold an old in-memory cart. Never let it overwrite the winning session.
        if (WC()->session) remove_action('shutdown', [WC()->session, 'save_data'], 20);
        nocache_headers();
        if (wp_doing_ajax()) wp_send_json($response);
        if (isset($response['redirect'])) {
            wp_safe_redirect($response['redirect'], 303);
            exit;
        }
        wp_die(wp_kses_post($response['messages']), '', ['response' => 409, 'back_link' => true]);
    }

    public static function unlock(): void {
        global $wpdb;
        if (self::$lock) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::$lock));
        self::$lock = self::$receipt = '';
        self::$order_id = 0;
    }
}

add_action('woocommerce_checkout_before_order_review', [PC_Folio_COD_Retry::class, 'field']);
add_action('wp_loaded', [PC_Folio_COD_Retry::class, 'form'], 19);
add_action('wc_ajax_checkout', [PC_Folio_COD_Retry::class, 'guard'], 1);
add_action('woocommerce_before_checkout_process', [PC_Folio_COD_Retry::class, 'guard'], 1);
add_action('woocommerce_checkout_create_order', [PC_Folio_COD_Retry::class, 'stamp'], 1000);
add_action('woocommerce_checkout_order_created', [PC_Folio_COD_Retry::class, 'created'], 0);
add_filter('woocommerce_payment_successful_result', [PC_Folio_COD_Retry::class, 'success'], PHP_INT_MAX, 2);
add_filter('woocommerce_checkout_no_payment_needed_redirect', [PC_Folio_COD_Retry::class, 'free'], PHP_INT_MAX, 2);
