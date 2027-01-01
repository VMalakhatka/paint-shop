<?php
/**
 * Plugin Name: Lavka Customer Analytics
 * Description: Consent-gated storefront events and anonymous Woo order segmentation.
 * Version: 0.21.0
 * Requires PHP: 8.0
 * Requires Plugins: woocommerce
 * Text Domain: lavka-customer-analytics
 * Domain Path: /languages
 */
defined('ABSPATH') || exit;

add_action('before_woocommerce_init', static function () {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

final class Lavka_Customer_Analytics {
    const VERSION = '0.21.0';
    const QUEUE = 'lca_event_queue';
    private static int $resuming = 0;

    public static function settings(): array {
        $raw = (array) get_option('lca_settings', []);
        $id = (string) ($raw['measurement_id'] ?? '');
        return ['enabled' => in_array($raw['enabled'] ?? false, [true, 1, '1'], true) && preg_match('/^G-[A-Z0-9]{6,20}$/', $id),
            'measurement_id' => $id, 'debug' => !empty($raw['debug']), 'notice_page_id' => absint($raw['notice_page_id'] ?? 0)];
    }

    public static function enabled(): bool { return (bool) self::settings()['enabled']; }

    public static function staff(): bool {
        return current_user_can('manage_woocommerce') || current_user_can('manage_options') || current_user_can('edit_products')
            || current_user_can('manage_lavka_prices') || current_user_can('edit_lavka_workshops');
    }

    public static function consent(): bool {
        return in_array($_COOKIE['lca_consent'] ?? '', ['granted', 'granted_v2'], true);
    }

    private static function maker_browser(): bool {
        $agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        return is_string($agent) && $agent !== ''
            && !preg_match('/bot|crawl|spider|slurp|facebookexternalhit|lighthouse|preview/i', $agent);
    }

    /** Re-check on the collector request. Basic consent excludes interaction diagnostics. */
    public static function maker_consent(): bool {
        // A prefetched HTML document may be used for a real navigation later.
        // Reject speculative collector requests, not the config in that document.
        $purpose = $_SERVER['HTTP_SEC_PURPOSE'] ?? $_SERVER['HTTP_PURPOSE'] ?? '';
        return ($_COOKIE['lca_consent'] ?? '') === 'granted_v2' && self::maker_browser()
            && !str_contains(strtolower((string) $purpose), 'prefetch')
            && self::enabled() && !self::staff();
    }

    public static function segment(): string {
        if (self::staff()) { return 'staff'; }
        $roles = function_exists('pc_wholesale_customer_roles') ? pc_wholesale_customer_roles() : ['opt', 'partner', 'opt_osn', 'schule'];
        return array_intersect($roles, (array) wp_get_current_user()->roles) ? 'wholesale' : 'retail';
    }

    /** Never export URLs from private routes, query strings or order receipt identifiers. */
    public static function public_path(string $url): string {
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        if (!$path || preg_match('~(?:wp-admin|wp-json|wp-login|my-account|miy-akaunt|order-pay|order-received|view-order|customer|balance|documents)~i', $path)) {
            return '/';
        }
        return substr($path, 0, 300);
    }

    public static function token($value): string {
        return is_string($value) && preg_match('/^[a-zA-Z0-9._-]{1,60}$/', $value) && !preg_match('/\d{5,}/', $value) ? $value : '';
    }

    public static function item(WC_Product $product, float $quantity = 1, ?float $price = null): array {
        return ['item_id' => $product->get_sku() ?: 'woo:' . $product->get_id(), 'item_name' => $product->get_name(),
            'price' => round($price ?? (float) wc_get_price_excluding_tax($product), 4), 'quantity' => $quantity];
    }

    public static function ecommerce(array $items): array {
        return ['currency' => get_woocommerce_currency(), 'value' => round(array_sum(array_map(static fn($i) => $i['price'] * $i['quantity'], $items)), 2),
            'items' => array_slice($items, 0, 200), 'items_truncated' => count($items) > 200];
    }

    public static function cart_items(): array {
        $items = [];
        if (!WC()->cart) { return $items; }
        foreach (WC()->cart->get_cart() as $row) {
            if (($row['data'] ?? null) instanceof WC_Product && $row['quantity'] > 0) {
                $price = isset($row['line_total']) ? (float) $row['line_total'] / $row['quantity'] : null;
                $items[] = self::item($row['data'], (float) $row['quantity'], $price);
            }
        }
        return $items;
    }

    public static function collection_request(): bool {
        if (!self::enabled() || !self::consent() || self::staff() || !function_exists('WC') || !WC()->session || defined('WP_CLI') && WP_CLI) { return false; }
        // Checkout/order payment cart-emptying is not a customer removal.
        if (!empty($_REQUEST['wc-ajax']) && $_REQUEST['wc-ajax'] === 'checkout') { return false; }
        if (wp_doing_ajax() || is_admin()) {
            $action = isset($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : '';
            return in_array($action, ['pc_cart_adjust', 'pc_cart_update_item', 'pc_bulk_add_to_cart', 'pcoe_import_cart', 'pcoe_draft_to_cart',
                    'pcoe_draft_folio_apply', 'pcoe_waitlist', 'pc_folio_customer_document_repeat'], true)
                || in_array($_REQUEST['wc-ajax'] ?? '', ['add_to_cart', 'remove_from_cart'], true);
        }
        return !is_admin() && !is_order_received_page() && !is_checkout_pay_page();
    }

    /** Queue actual Woo mutations, not button clicks. Nothing sends to Google on the server. */
    public static function queue(string $name, array $items): void {
        if (!self::collection_request() || !$items) { return; }
        $queue = (array) WC()->session->get(self::QUEUE, []);
        $queue[] = ['id' => wp_generate_uuid4(), 'name' => $name, 'params' => self::ecommerce($items), 'time' => time()];
        Lavka_Delivery_Health::record('cart_queued');
        Lavka_Delivery_Health::record('cart_dropped', count($queue)-100);
        WC()->session->set(self::QUEUE, array_slice($queue, -100));
    }

    public static function add_to_cart($key, $id, $quantity, $variation): void {
        $row = WC()->cart ? WC()->cart->get_cart_item($key) : [];
        $product = $row['data'] ?? wc_get_product($variation ?: $id);
        if ($product instanceof WC_Product) { self::queue('add_to_cart', [self::item($product, (float) $quantity)]); }
    }

    /**
     * Woo 11.x merges an existing line through set_quantity() before announcing
     * the successful add. Only that direct call belongs to the add hook. An
     * independent adjustment inside another listener must still count.
     */
    private static function merging_line($cart): bool {
        if (!($cart instanceof WC_Cart) || !function_exists('debug_backtrace')) return false;
        // Bounded to the hook dispatcher and its callers. Never collect arguments.
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS | DEBUG_BACKTRACE_PROVIDE_OBJECT, 10);
        foreach ($trace as $i => $frame) {
            if (($frame['function'] ?? null) !== 'set_quantity' || ($frame['object'] ?? null) !== $cart) continue;
            $caller = $trace[$i + 1] ?? [];
            return ($caller['object'] ?? null) === $cart && ($caller['function'] ?? null) === 'add_to_cart';
        }
        return false;
    }

    public static function quantity($key, $quantity, $old, $cart): void {
        if ($quantity == $old || !self::consent() || ($quantity > $old && self::merging_line($cart))) return;
        $row = $cart->get_cart_item($key);
        if (!(($row['data'] ?? null) instanceof WC_Product)) { return; }
        self::queue($quantity > $old ? 'add_to_cart' : 'remove_from_cart', [self::item($row['data'], abs((float) $quantity - (float) $old))]);
    }

    public static function removed($key, $cart): void {
        $row = $cart->removed_cart_contents[$key] ?? [];
        if (($row['data'] ?? null) instanceof WC_Product) { self::queue('remove_from_cart', [self::item($row['data'], (float) $row['quantity'])]); }
    }

    public static function emptied(): void {
        if (self::collection_request()) { self::queue('remove_from_cart', self::cart_items()); }
    }

    public static function flush(): void {
        check_ajax_referer('lca_events', 'nonce');
        nocache_headers();
        if (!self::enabled() || self::staff() || !function_exists('WC')) { wp_send_json_success(['events' => []]); }
        // A missing startup or a counter retry must never consume the cart or purchase queue.
        if (($_POST['observation_only'] ?? '') === '1') {
            wp_send_json_success(['events'=>[], 'observation_saved'=>Lavka_Delivery_Health::observe()]);
        }
        if (!WC()->session && function_exists('wc_load_cart')) { wc_load_cart(); }
        if (!WC()->session) { wp_send_json_success(['events' => []]); }
        if (!self::consent()) {
            WC()->session->set(self::QUEUE, []);
            WC()->session->set(Lavka_Order_Events::PENDING, []);
            WC()->session->set(Lavka_Event_Delivery::LAST, []);
            wp_send_json_success(['events'=>[]]);
        }
        $observed = Lavka_Delivery_Health::observe();
        $response = Lavka_Event_Delivery::read() + ['segment'=>self::segment()];
        if ($observed !== null) $response['observation_saved'] = $observed;
        wp_send_json_success($response);
    }

    public static function resume($id): void {
        self::$resuming = absint($id);
    }

    public static function snapshot(WC_Order $order): void {
        // Classic Woo may reuse a pending/failed order. Only reset our own
        // attribution on this exact resume, before rechecking the current choice.
        if (self::$resuming && self::$resuming === $order->get_id()) {
            self::$resuming = 0;
            foreach (['consent','segment','kind','group','source','medium','campaign','device'] as $name) {
                $order->delete_meta_data('_lca_' . $name);
            }
        }
        if (!self::enabled() || !self::consent() || self::staff()) { return; }
        $order->update_meta_data('_lca_segment', self::segment());
        $order->update_meta_data('_lca_consent', 'granted');
        // Local snapshot only. Do not send price roles, CRM group keys or labels to analytics.
        if (($_COOKIE['lca_consent'] ?? '') === 'granted_v2') {
            $roles = array_intersect(['opt_osn','opt','partner','schule'], (array) wp_get_current_user()->roles);
            $user = get_current_user_id();
            $kind = !$user ? 'guest' : (!$roles ? (self::segment() === 'retail' ? 'member' : 'other') :
                (count($roles) === 1 ? reset($roles) : 'other'));
            $order->update_meta_data('_lca_kind', $kind);
            if ($user && class_exists(\PaintCore\PCOE\CustomerGroups::class)) {
                $group = get_user_meta($user, \PaintCore\PCOE\CustomerGroups::META, true);
                if (is_string($group) && preg_match('/^(schools-studios|retail-store|online-store|group-[1-9][0-9]{0,18})$/D', $group))
                    $order->update_meta_data('_lca_group', $group);
            }
        }
        // Source labels are untrusted. Only short public campaign tokens are stored; never full URLs/search.
        $raw = $_POST['lca_attribution'] ?? '';
        $data = is_string($raw) && strlen($raw) <= 1024 ? json_decode(wp_unslash($raw), true) : null;
        if (is_array($data)) {
            foreach (['source', 'medium', 'campaign'] as $field) {
                $order->update_meta_data('_lca_' . $field, self::token($data[$field] ?? ''));
            }
            if (($_COOKIE['lca_consent'] ?? '') === 'granted_v2' && is_bool($data['tag_loaded'] ?? null)) {
                Lavka_Delivery_Health::record($data['tag_loaded'] ? 'order_tag_ready' : 'order_tag_wait');
            }
            $device = $data['device'] ?? '';
            if (in_array($device, ['mobile', 'tablet', 'desktop'], true)) { $order->update_meta_data('_lca_device', $device); }
        }
        // Woo saves this order after the checkout_create_order hook.
    }

    /** Children inherit attribution only, never their parent's payment evidence. */
    public static function inherit($order): void {
        if (!self::enabled() || !($order instanceof WC_Order)) { return; }
        $id = (int) ($order->get_meta('_folio_parent_order_id') ?: $order->get_meta('_folio_split_from_order_id'));
        $root = $id && $id !== $order->get_id() ? wc_get_order($id) : false;
        if (!$root || $root->get_customer_id() !== $order->get_customer_id() || $root->get_meta('_lca_consent') !== 'granted') { return; }
        foreach (['segment', 'consent', 'source', 'medium', 'campaign', 'device'] as $field) {
            if (!$order->meta_exists('_lca_' . $field)) { $order->update_meta_data('_lca_' . $field, $root->get_meta('_lca_' . $field)); }
        }
    }

    public static function loop_item(): void {
        if (!self::enabled() || self::staff()) { return; }
        global $product;
        if ($product instanceof WC_Product) {
            echo '<span hidden data-lca-item="' . esc_attr(wp_json_encode(self::item($product))) . '"></span>';
        }
    }

    public static function receipt_events(): array {
        if (!self::consent() || !self::enabled() || self::staff()) return [];
        $id = absint(get_query_var('order-received'));
        $order = $id ? wc_get_order($id) : false;
        $key = is_string($_GET['key'] ?? null) ? wc_clean(wp_unslash($_GET['key'])) : '';
        // Receipt exception is key/owner-protected; page URL/key/address never exported.
        if (!$order || !$key || !hash_equals($order->get_order_key(), $key)
            || ($order->get_customer_id() && $order->get_customer_id() !== get_current_user_id())
            || $order->get_meta('_lca_consent') !== 'granted') { return []; }
        try {
            return Lavka_Order_Events::for_order($order);
        } catch (Throwable $ignored) {
            return []; // Analytics must not prevent rendering the Woo confirmation.
        }
    }

    public static function assets(): void {
        // Guest contact submissions render the reply on the same page. Keep those
        // private responses completely out of the tag, even with prior consent.
        if (isset($_POST['pcoe_guest_submit'])) return;
        if (!self::enabled() || self::staff() || !function_exists('is_shop') || is_admin()) { return; }
        $receipt = is_order_received_page();
        if (is_account_page() || is_checkout_pay_page() || (!is_shop() && !is_product_taxonomy() && !is_product() && !is_cart() && !is_checkout()
                && !is_search() && !is_front_page() && !is_singular(['post', 'page'])
                && !has_shortcode((string) get_post_field('post_content', get_queried_object_id()), 'pc_quick_order'))) { return; }
        $path = (string) wp_parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        if (!$receipt && $path !== '/' && self::public_path($path) === '/') { return; }
        if ($receipt) { nocache_headers(); }
        $events = [];
        if (is_product()) {
            $product = wc_get_product(get_queried_object_id());
            if ($product) { $events[] = ['name' => 'view_item', 'params' => self::ecommerce([self::item($product)])]; }
        }
        if (is_cart() || (is_checkout() && !$receipt)) {
            $items = self::cart_items();
            if ($items) { $events[] = ['name' => is_cart() ? 'view_cart' : 'begin_checkout', 'params' => self::ecommerce($items)]; }
        }
        if ($receipt) { $events = self::receipt_events(); }
        $query = is_string($_GET['catalog_search'] ?? null) ? wp_unslash($_GET['catalog_search']) :
            (is_string($_GET['s'] ?? null) && (is_shop() || is_product_taxonomy() || is_search()) ? wp_unslash($_GET['s']) : get_search_query(false));
        global $wp_query;
        $count = (int) ($wp_query->found_posts ?? 0);
        if (!$receipt && is_string($query) && trim($query) !== '') {
            $events[] = ['name' => 'view_search_results', 'params' => ['search_term' => 'catalog_query_redacted', 'result_count' => $count, 'search_empty' => $count === 0]];
        }
        $filters = [];
        foreach (['brand', 'unit', 'location', 'in_stock', 'min_price', 'max_price', 'orderby'] as $field) {
            if (!empty($_GET[$field])) { $filters[] = $field; }
        }
        if (!$receipt && $filters) { $events[] = ['name' => 'catalog_filter', 'params' => ['filter_set' => implode(',', $filters), 'result_count' => $count]]; }
        $settings = self::settings();
        // Do not embed the entire basket again on every page. Cart and checkout
        // already contain one event with the ecommerce payload.
        $surface = is_product() ? 'item' : (is_cart() ? 'cart' : (is_checkout() ? 'checkout' :
            (is_shop() || is_product_taxonomy() || is_search() || $query !== '' ? 'catalog' : 'other')));
        $config = ['delivery'=>true, 'surface'=>$surface, 'issueCodes'=>is_checkout() ? Lavka_Checkout_Report::ISSUES : [], 'filtered'=>!empty($_GET['product_cat']) || (bool) array_diff($filters, ['orderby']), 'id' => $settings['measurement_id'], 'debug' => $settings['debug'], 'segment' => self::segment(),
            'url' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('lca_events'), 'receipt' => $receipt,
            'page' => $receipt ? home_url('/analytics/order-receipt/') :
                (is_search() || (is_string($query) && trim($query) !== '') ? home_url('/analytics/search/') : home_url(self::public_path((string) ($_SERVER['REQUEST_URI'] ?? '/')))),
            'events' => $events, 'currency' => get_woocommerce_currency(),
            'privacy' => $settings['notice_page_id'] && get_post_status($settings['notice_page_id']) === 'publish'
                ? get_permalink($settings['notice_page_id']) : get_privacy_policy_url(), 'labels' => [
                'message' => __('Allow Google Analytics to measure searches, purchases and errors? Your choice will not affect your order.', 'lavka-customer-analytics'),
                'details' => __('We also measure page speed and repeated clicks. The store can group orders by customer category. We do not send your search text or form entries to Google Analytics.', 'lavka-customer-analytics'),
                'allow' => __('Allow analytics', 'lavka-customer-analytics'),
                'deny' => __('Refuse analytics', 'lavka-customer-analytics'),
                'customize' => __('Customize', 'lavka-customer-analytics'),
                'close' => __('Close without changes', 'lavka-customer-analytics'),
                'privacy' => __('About cookies', 'lavka-customer-analytics'),
                'legacy' => __('Your earlier choice allows basic analytics only. Choose Allow analytics to include the measurements described here.', 'lavka-customer-analytics'),
                'blocked' => __('Analytics is off because this browser did not save your choice. You can continue shopping.', 'lavka-customer-analytics'),
                'settings' => __('Analytics preferences', 'lavka-customer-analytics')]];
        if (!$receipt && self::maker_browser() && has_action('wp_ajax_nopriv_pcoe_maker_event')
            && function_exists('psu_makers_landing_url')) {
            $config['makerNonce'] = wp_create_nonce('pcoe_maker_event');
            // Other cooperation offers can be published independently.
            $config['makerUrl'] = psu_makers_landing_url();
            $config['labels']['details'] .= ' ' . self::maker_notice();
        }
        if (!$receipt && is_string($query)) {
            $config['labels']['details'] .= ' ' . self::coverage_notice();
            $restricted = $config['filtered'] || is_product_taxonomy() || !empty($_GET['product_tag'])
                || !empty($_GET['rating_filter']) || (bool) preg_grep('/^(?:filter_|query_type_)/', array_keys($_GET));
            $observation = Lavka_Delivery_Health::observation($surface, $query, $count, $restricted);
            if ($observation !== '') $config['observation'] = $observation;
        }
        if (function_exists('pc_wholesale_customer_can_access') && function_exists('pc_wholesale_help_url') && pc_wholesale_customer_can_access()) {
            $config['help'] = pc_wholesale_help_url('analytics-preferences');
            $config['labels']['help'] = __('Guide to analytics preferences', 'lavka-customer-analytics');
        }
        if (Lavka_Shopper_Issues::ready()) {
            $config['labels']['support'] = __('Optional: let the store link issues, SKUs, quantities and warehouse changes to my account and order for 14 days. Only administrators see this log.', 'lavka-customer-analytics');
            $config['labels']['earlierSupport'] = __('Your earlier choice covers the original support log. Check the box to include warehouse events, or save with the box clear to turn off the log.', 'lavka-customer-analytics');
            if (!$receipt && (is_cart() || is_checkout())) {
                $config['journalNonce'] = wp_create_nonce('lca_issue');
                if (Lavka_Shopper_Issues::delivery_ready()) $config['journalRetry'] = true;
            }
        }
        // Keep jQuery in its normal WordPress group. Printing the supervisor at
        // body open must not pull any Woo or jQuery dependencies forward.
        wp_enqueue_script('jquery');
        wp_enqueue_script('lca-storefront', plugins_url('assets/storefront.js', __FILE__), [], self::VERSION,
            ['in_footer'=>true, 'strategy'=>'defer']);
        if (!$receipt) {
            // Install before our catalog scripts, without another network request.
            $file = __DIR__ . '/assets/script-faults.js';
            $listener = is_readable($file) ? file_get_contents($file) : false;
            if ($listener) wp_add_inline_script('jquery-core', $listener . '(' . wp_json_encode(Lavka_Checkout_Report::SCRIPTS, JSON_HEX_TAG) . ');', 'before');
        }
        $probe = '';
        if (!$receipt) {
            $file = __DIR__ . '/assets/page-check.js';
            $probe = is_readable($file) ? (string) file_get_contents($file) : '';
            if ($probe !== '') {
                $kind = is_front_page() && $query === '' && !$filters ? 'home' : $surface;
                $config['pageProbe'] = $kind . '.' . wp_create_nonce('lca_page/' . $kind);
                add_action('wp_footer', static function () {
                    echo '<span hidden id="lca-page-end"></span>';
                }, PHP_INT_MAX);
            }
        }
        wp_add_inline_script('lca-storefront', 'window.lavkaAnalyticsConfig=' . wp_json_encode($config,
            JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';' . $probe, 'before');
        // Get the configuration and deferred script out before the catalog.
        // WP_Scripts marks this handle done. Themes without wp_body_open()
        // still print it once with the regular footer queue.
        add_action('wp_body_open', static function () {
            if (wp_script_is('lca-storefront', 'enqueued') && !wp_script_is('lca-storefront', 'done')) {
                wp_scripts()->do_items('lca-storefront');
            }
        }, 1);
        wp_enqueue_style('lca-consent', plugins_url('assets/consent.css', __FILE__), [], self::VERSION);
    }

    public static function boot(): void {
        // Replaces only the frontend snippet; admin sees persisted Rank Math settings.
        add_filter('option_rank_math_google_analytic_options', static function ($value) {
            if (self::enabled() && !is_admin() && is_array($value)) { $value['install_code'] = false; }
            return $value;
        });
        add_action('init', static function () { load_plugin_textdomain('lavka-customer-analytics', false, dirname(plugin_basename(__FILE__)) . '/languages'); });
        add_filter('the_content', [self::class, 'notice']);
        add_action('wp_enqueue_scripts', [self::class, 'assets'], 90);
        add_action('woocommerce_after_shop_loop_item', [self::class, 'loop_item'], 99);
        add_action('woocommerce_add_to_cart', [self::class, 'add_to_cart'], 999, 4);
        add_action('woocommerce_after_cart_item_quantity_update', [self::class, 'quantity'], 999, 4);
        add_action('woocommerce_cart_item_removed', [self::class, 'removed'], 999, 2);
        add_action('woocommerce_before_cart_emptied', [self::class, 'emptied'], 999, 0);
        add_action('wp_ajax_lca_events', [self::class, 'flush']);
        add_action('wp_ajax_nopriv_lca_events', [self::class, 'flush']);
        add_action('woocommerce_resume_order', [self::class, 'resume'], 10, 1);
        add_action('woocommerce_checkout_create_order', [self::class, 'snapshot'], 999, 1);
        add_action('woocommerce_before_order_object_save', [self::class, 'inherit'], 999, 1);
        Lavka_Order_Events::boot();
        add_action('pc_wholesale_help_after_sections', [self::class, 'help']);
    }

    private static function maker_notice(): string {
        return __('With your updated consent, the store and Google Analytics count views of the makers banner and page, clicks on discount buttons, menu and footer links, and views and clicks on cooperation offers in categories and on product pages. We do not include contact details or messages in these events.', 'lavka-customer-analytics');
    }

    private static function coverage_notice(): string {
        return __('With updated permission the store counts saved permissions, checkout forms, Google tag loads at checkout and search outcomes by topic for 35 days. These totals include checks for the end of the page and startup of the supervisor and jQuery by page type. They contain no search text or personal identifiers.', 'lavka-customer-analytics');
    }

    private static function retry_notice(): string {
        return esc_html__('With updated analytics consent, this tab can remember checkout problem categories for up to 30 minutes to count retries and successful orders after errors. We do not save field values or error messages in diagnostics. Linking problems to an account or order requires separate support log permission.', 'lavka-customer-analytics');
    }

    private static function order_notice(): string {
        return esc_html__('With analytics consent, the store can report a placed order before opening the account or bank page. A verified WayForPay payment is recorded separately. For up to 30 minutes the store can check recent orders in this shopping session when you return to the storefront. No bank details are sent to Google Analytics.', 'lavka-customer-analytics');
    }

    public static function notice(string $html): string {
        if (is_admin() || !is_page() || !in_the_loop() || !is_main_query() || !self::enabled()
            || get_the_ID() !== self::settings()['notice_page_id']) return $html;
        return $html . '<h2>' . esc_html__('Store diagnostics', 'lavka-customer-analytics') . '</h2><p>'
            . esc_html(self::maker_notice()) . '</p><p>' . esc_html(self::coverage_notice()) . '</p><p>' . self::order_notice() . '</p><p>' . self::retry_notice() . '</p><p>'
            . esc_html__('With your updated choice, the store can measure page speed, cart recalculation, JavaScript errors, empty searches, repeated clicks and time between steps. No typed search terms, form values or error messages are sent. Customer roles and manager groups stay in the store.', 'lavka-customer-analytics')
            . ' ' . esc_html__('For script errors the store counts the page type, a known script code and the error category. The store does not send exception messages or stack traces.', 'lavka-customer-analytics')
            . ' ' . esc_html__('This includes attempts to press the order button while the total is updating. No tap coordinates are recorded.', 'lavka-customer-analytics') . '</p><p>'
            . esc_html__('With your consent, the store can count automatic and manual recovery after cart update errors. These measurements do not include the support log details.', 'lavka-customer-analytics') . ' '
            . esc_html__('For these measurements the browser stores step times in this tab for up to 30 minutes of use. GA4 receives only time ranges and predefined event types. Some clicks may be counted as having no visible response. The store saves a category with new orders. Use Analytics preferences to withdraw consent.', 'lavka-customer-analytics') . '</p><p>'
            . esc_html__('With your separate permission, the wholesale cart logs warehouse changes, the first unavailable SKU per warning, removal of unavailable items, changes to allocation mode during a warning and when checkout becomes available again. Warehouse names and addresses are not recorded.', 'lavka-customer-analytics') . ' '
            . esc_html__('The optional support log links cart adjustments and checkout problems to the product, quantities, device type, customer category, account if signed in and resulting order. Entries are visible to administrators for 14 days. This log stays in the store. A random reference in this tab links events for up to 30 minutes. Turn it off in Analytics preferences.', 'lavka-customer-analytics') . '</p>';
    }

    public static function help(): void {
        if (!self::enabled()) { return; }
        echo '<section class="pc-help-section" id="analytics-preferences"><h2>' . esc_html__('Analytics preferences', 'lavka-customer-analytics') . '</h2><p>';
        echo esc_html__('Choose Allow analytics or Refuse analytics on the storefront. Customize opens the optional support log setting. Closing the panel keeps your previous choice. You can shop without making a choice.', 'lavka-customer-analytics');
        echo '</p>';
        if (function_exists('pc_wholesale_help_image')) {
            pc_wholesale_help_image('analytics-consent-mobile.png',
                __('Analytics choices on a phone', 'lavka-customer-analytics'),
                __('Open Customize to review the optional support log. To enable it, check the box and choose Allow analytics.', 'lavka-customer-analytics'));
        }
        echo '<p>' . esc_html__('In the cart, Analytics preferences appear below the cart. At checkout, they appear below the form. You can continue without making a choice.', 'lavka-customer-analytics');
        echo '</p><p>' . esc_html__('On product pages, look below the purchase options and product code. In categories and search results, scroll to the end of the list. After you close the panel or make a choice, Analytics preferences stay in the same place.', 'lavka-customer-analytics');
        echo '</p><p>' . esc_html__('On the home page, look below the makers banner. On the makers page, look below the contact options.', 'lavka-customer-analytics');
        echo '</p><p>' . esc_html(self::maker_notice()) . '</p><p>' . esc_html(self::coverage_notice()) . '</p><p>' . self::order_notice() . '</p><p>' . self::retry_notice();
        echo '</p><p>' . esc_html__('With your updated choice, the store can measure page speed, cart recalculation, JavaScript errors, empty searches, repeated clicks and time between steps. No typed search terms, form values or error messages are sent. Customer roles and manager groups stay in the store.', 'lavka-customer-analytics')
            . ' ' . esc_html__('For script errors the store counts the page type, a known script code and the error category. The store does not send exception messages or stack traces.', 'lavka-customer-analytics')
            . ' ' . esc_html__('This includes attempts to press the order button while the total is updating. No tap coordinates are recorded.', 'lavka-customer-analytics');
        echo '</p><p>' . esc_html__('With your separate permission, the wholesale cart logs warehouse changes, the first unavailable SKU per warning, removal of unavailable items, changes to allocation mode during a warning and when checkout becomes available again. Warehouse names and addresses are not recorded.', 'lavka-customer-analytics') . ' '
            . esc_html__('The optional support log links cart adjustments and checkout problems to the product, quantities, device type, customer category, account if signed in and resulting order. Entries are visible to administrators for 14 days. This log stays in the store. A random reference in this tab links events for up to 30 minutes. Turn it off in Analytics preferences.', 'lavka-customer-analytics');
        echo '</p><p>' . esc_html__('Use Analytics preferences on the storefront to change your choice. The customer account, balances, documents and payment forms are excluded from this analytics module.', 'lavka-customer-analytics') . '</p></section>';
    }
}
require_once __DIR__ . '/delivery-health.php';
require_once __DIR__ . '/observation-receipts.php';
require_once __DIR__ . '/checkout-outcomes.php';
Lavka_Checkout_Outcomes::boot();
Lavka_Ajax_Rejections::boot();
add_filter('rest_request_after_callbacks', [Lavka_Ajax_Rejections::class, 'options_error'], 20, 3);
add_action('admin_enqueue_scripts', static function () {
    if (wp_script_is('task-manager-heartbeat', 'enqueued')) {
        wp_enqueue_script('lca-media-heartbeat', plugins_url('assets/media-heartbeat.js', __FILE__),
            ['jquery', 'task-manager-heartbeat'], Lavka_Customer_Analytics::VERSION, true);
    }
}, PHP_INT_MAX);
require_once __DIR__ . '/event-delivery.php';
require_once __DIR__ . '/checkout-report.php';
require_once __DIR__ . '/issues.php';
add_action('admin_init', [Lavka_Delivery_Health::class, 'install']);
add_action('admin_init', [Lavka_Observation_Receipts::class, 'install'], 11);
add_action('wp_scheduled_delete', [Lavka_Observation_Receipts::class, 'prune']);
add_action('wp_scheduled_delete', [Lavka_Delivery_Health::class, 'prune']);
add_action('psu_registration_outcome', [Lavka_Delivery_Health::class, 'registration_outcome']);
add_action('pc_folio_cod_outcome', [Lavka_Delivery_Health::class, 'cod_outcome']);
// The COD producer flags incomplete requests at shutdown priority 1, before the shared flush.
add_action('shutdown', [Lavka_Delivery_Health::class, 'save'], 10);
Lavka_Shopper_Issues::boot();
Lavka_Customer_Analytics::boot();
add_action('woocommerce_after_checkout_validation', [Lavka_Checkout_Report::class, 'tag_errors'], PHP_INT_MAX, 2);
add_action('admin_menu', [Lavka_Checkout_Report::class, 'menu']);
add_action('wp_ajax_lca_checkout_ga', [Lavka_Checkout_Report::class, 'ajax_ga']);
