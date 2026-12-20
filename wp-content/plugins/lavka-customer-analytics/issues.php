<?php
/** Local support journal. Separate choice, no raw form data, no Google export. */
defined('ABSPATH') || exit;

final class Lavka_Shopper_Issues {
    private const DAYS = 14;
    private const CART = ['adjusted', 'cart_failed', 'changed', 'recovered', 'manual'];
    private const WAREHOUSE = ['stock_blocked', 'stock_removed', 'stock_switch', 'stock_mode', 'stock_cleared', 'warehouse_change'];
    private const SCHEMA = 'lca_issues_schema';
    private const DELIVERY_SCHEMA = 'lca_issues_delivery_schema';

    public static function boot(): void {
        add_action('admin_init', [self::class, 'install']);
        add_action('admin_menu', [self::class, 'menu']);
        add_action('wp_scheduled_delete', [self::class, 'prune']);
        add_action('wp_ajax_lca_issue', [self::class, 'receive']);
        add_action('wp_ajax_nopriv_lca_issue', [self::class, 'receive']);
        add_action('woocommerce_checkout_order_created', [self::class, 'created'], 5);
        add_action('deleted_user', [self::class, 'erase']);
    }

    private static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'lca_issues';
    }

    public static function ready(): bool {
        return get_option(self::SCHEMA) === '1';
    }

    // Keep the original marker for existing installations and rollback.
    public static function delivery_ready(): bool {
        return self::ready() && get_option(self::DELIVERY_SCHEMA) === '1';
    }

    /** Only the administrative request can provision storage. No storefront DDL. */
    public static function install(): void {
        if (wp_doing_ajax() || !current_user_can('manage_options') || !Lavka_Customer_Analytics::enabled() || self::delivery_ready()) return;
        global $wpdb;
        $table = self::table();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            occurred bigint(20) unsigned NOT NULL,
            flow_key char(64) NOT NULL,
            event_key char(64) DEFAULT NULL,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            segment varchar(12) NOT NULL,
            device varchar(12) NOT NULL,
            code varchar(20) NOT NULL,
            product_id bigint(20) unsigned NOT NULL DEFAULT 0,
            requested int NOT NULL DEFAULT -1,
            accepted int NOT NULL DEFAULT -1,
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY delivery (event_key),
            KEY occurred (occurred),
            KEY journey (flow_key,code),
            KEY customer (user_id)
        ) " . $wpdb->get_charset_collate() . ';');
        if (!$wpdb->last_error && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table) {
            if (!self::ready()) update_option(self::SCHEMA, '1', false);
            if (self::verified_schema()) update_option(self::DELIVERY_SCHEMA, '1', false);
        }
    }

    // Existing rows, old clients and order markers must accept NULL.
    // Advertise replays only after verifying the entire unique key.
    private static function verified_schema(): bool {
        global $wpdb;
        $table = self::table();
        $column = $wpdb->get_row("SHOW COLUMNS FROM $table WHERE Field = 'event_key'", ARRAY_A);
        $index = $wpdb->get_results("SHOW INDEX FROM $table WHERE Key_name = 'delivery'", ARRAY_A);
        return ($column['Null'] ?? '') === 'YES' && strtolower($column['Type'] ?? '') === 'char(64)'
            && is_array($index) && count($index) === 1 && $index[0]['Column_name'] === 'event_key'
            && (int) $index[0]['Non_unique'] === 0 && $index[0]['Sub_part'] === null;
    }

    public static function prune(): void {
        global $wpdb;
        if (self::ready()) $wpdb->query($wpdb->prepare('DELETE FROM ' . self::table() . ' WHERE occurred < %d', self::cutoff()));
    }

    public static function erase(int $user): void {
        global $wpdb;
        if ($user > 0 && self::ready()) $wpdb->delete(self::table(), ['user_id'=>$user], ['%d']);
    }

    private static function cutoff(): int {
        return time() - self::DAYS * DAY_IN_SECONDS;
    }

    /** The browser never supplies a customer, order number or stored key. */
    private static function key(): string {
        $raw = $_POST['lca_flow'] ?? '';
        if (!is_string($raw) || !preg_match('/^[a-f0-9]{32}$/D', $raw)
            || ($_COOKIE['lca_consent'] ?? '') !== 'granted_v2' || !in_array($_COOKIE['lca_support'] ?? '', ['allow1', 'allow2'], true)
            || !self::ready() || !Lavka_Customer_Analytics::enabled() || Lavka_Customer_Analytics::staff()
            || !function_exists('WC') || !WC()->session || !WC()->session->has_session()) return '';
        $actor = get_current_user_id() ? 'user:' . get_current_user_id() : 'guest:' . WC()->session->get_customer_id();
        if ($actor === 'guest:') return '';
        // A server-derived visitor prefix bounds writes even if many tab references are submitted.
        $salt = wp_salt('nonce');
        return substr(hash_hmac('sha256', $actor, $salt), 0, 24)
            . substr(hash_hmac('sha256', $actor . ':' . $raw, $salt), 0, 40);
    }

    public static function fields(array $input): ?array {
        $code = $input['code'] ?? '';
        if (in_array($code, Lavka_Checkout_Report::ORIGINAL_ISSUES, true)) return ['code'=>$code];
        if ($code === 'retry' || in_array($code, Lavka_Checkout_Report::ISSUES, true)) {
            return ($_COOKIE['lca_support'] ?? '') === 'allow2' ? ['code'=>$code] : null;
        }
        if (in_array($code, self::WAREHOUSE, true)) {
            if (($_COOKIE['lca_support'] ?? '') !== 'allow2' || !get_current_user_id()
                || Lavka_Customer_Analytics::segment() !== 'wholesale') return null;
            if (!in_array($code, ['stock_blocked', 'stock_removed'], true)) return ['code'=>$code];
        } elseif (!in_array($code, self::CART, true)) return null;
        $out = ['code'=>$code];
        foreach (['product_id'=>12, 'requested'=>7, 'accepted'=>7] as $key=>$digits) {
            if ($key === 'accepted' && in_array($code, ['cart_failed', 'changed', 'stock_blocked'], true)) continue;
            $value = $input[$key] ?? null;
            if (!is_string($value) || !ctype_digit($value) || strlen($value) > $digits) return null;
            $out[$key] = (int) $value;
        }
        if (!$out['product_id'] || ($code === 'adjusted' && $out['requested'] === $out['accepted'])) return null;
        if ($code === 'stock_blocked' && !$out['requested']) return null;
        if ($code === 'stock_removed' && (!$out['requested'] || $out['accepted'] !== 0)) return null;
        return $out;
    }

    private static function write(string $key, array $fields): bool {
        global $wpdb;
        $device = $_POST['lca_device'] ?? '';
        return $wpdb->insert(self::table(), $fields + [
            'occurred'=>time(), 'flow_key'=>$key, 'user_id'=>get_current_user_id(),
            'segment'=>Lavka_Customer_Analytics::segment(),
            'device'=>in_array($device, Lavka_Checkout_Report::DEVICES, true) ? $device : '',
        ]) === 1;
    }

    private static function outcome(string $code, int $status): void {
        // The local aggregate contains no reference to the tab, actor or event.
        if (class_exists('Lavka_Delivery_Health')) {
            try {
                if ($code !== 'issue_duplicate') Lavka_Delivery_Health::record('issue_received');
                Lavka_Delivery_Health::record($code);
            } catch (Throwable $ignored) {}
        }
        if ($status === 200) wp_send_json_success();
        else wp_send_json_error(null, $status);
    }

    public static function receive(): void {
        check_ajax_referer('lca_issue', 'nonce');
        $key = self::key();
        $row = self::fields($_POST);
        if (!$key || !$row) wp_send_json_error(null, 400);
        global $wpdb;
        $table = self::table();
        // Only product IDs, never client-supplied names, SKU strings or form values.
        if (isset($row['product_id']) && !in_array(get_post_type($row['product_id']), ['product','product_variation'], true)) wp_send_json_error(null, 400);
        $id = $_POST['delivery_id'] ?? null;
        if ($id !== null) {
            if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id) || !self::delivery_ready()) wp_send_json_error(null, 400);
            $row['event_key'] = hash_hmac('sha256', $key . ':' . $id, wp_salt('nonce'));
        }
        // Bound unsolicited traffic as well as very long multi-item corrections.
        $count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE flow_key LIKE %s AND occurred >= %d",
            substr($key, 0, 24) . '%', time()-1800));
        if ($count === null) self::outcome('issue_failed', 500);
        if ((int) $count < 40) {
            // A concurrent retry races only on the unique index. Suppress the
            // expected duplicate-key warning and verify the row before ACK.
            if ($id !== null) $previous = $wpdb->suppress_errors(true);
            try {
                $stored = self::write($key, $row);
            } finally {
                if ($id !== null) $wpdb->suppress_errors($previous);
            }
            if ($stored) self::outcome('issue_stored', 200);
        }
        if ($id !== null) {
            $duplicate = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE event_key = %s", $row['event_key']));
            if ($duplicate === null) self::outcome('issue_failed', 500);
            if ((int) $duplicate === 1) self::outcome('issue_duplicate', 200);
        }
        if ((int) $count >= 40) self::outcome('issue_limited', 429);
        self::outcome('issue_failed', 500);
    }

    /** Independent marker allows the last keepalive request to arrive out of order. */
    public static function created($order): void {
        if (empty($_POST['lca_flow'])) return;
        try {
            $key = self::key();
            if (!$key || !($order instanceof WC_Order) || !$order->get_id()
                || $order->get_created_via() !== 'checkout'
                || (int) $order->get_customer_id() !== get_current_user_id()
                || $order->get_meta('_folio_parent_order_id') || $order->get_meta('_folio_split_from_order_id')) return;
            self::write($key, ['code'=>'order', 'order_id'=>$order->get_id()]);
        } catch (Throwable $ignored) {
            // Diagnostics must never turn an accepted order into a checkout error.
        }
    }

    public static function menu(): void {
        $title = __('Customer issues', 'lavka-customer-analytics');
        add_submenu_page('woocommerce', $title, $title, 'manage_options', 'lca-issues', [self::class,'screen']);
    }

    /** Count accounts once per outcome, never raw event rows or a full cart per SKU.
     * Group by the same actor/tab first. A switch which caused a warning is not a recovery. */
    private static function warehouse_summary(): array {
        global $wpdb;
        $table = self::table();
        $sql = "SELECT
            COUNT(DISTINCT CASE WHEN switched > 0 THEN user_id END) AS switches,
            COUNT(DISTINCT CASE WHEN blocked > 0 THEN user_id END) AS blocked,
            COUNT(DISTINCT CASE WHEN after_switch BETWEEN blocked-15 AND blocked+1800 THEN user_id END) AS changed,
            COUNT(DISTINCT CASE WHEN after_mode BETWEEN blocked-15 AND blocked+1800 THEN user_id END) AS modes,
            COUNT(DISTINCT CASE WHEN removed_at BETWEEN blocked-15 AND blocked+1800 THEN user_id END) AS removed,
            COUNT(DISTINCT CASE WHEN cleared_at BETWEEN blocked-15 AND blocked+1800 THEN user_id END) AS cleared,
            COUNT(DISTINCT CASE WHEN created_at BETWEEN blocked-15 AND blocked+1800 THEN user_id END) AS orders
          FROM (
            SELECT user_id, flow_key,
              MAX(CASE WHEN code IN ('warehouse_change','stock_switch') THEN occurred END) AS switched,
              MIN(CASE WHEN code='stock_blocked' THEN occurred END) AS blocked,
              MAX(CASE WHEN code='stock_switch' THEN occurred END) AS after_switch,
              MAX(CASE WHEN code='stock_mode' THEN occurred END) AS after_mode,
              MAX(CASE WHEN code='stock_removed' THEN occurred END) AS removed_at,
              MAX(CASE WHEN code='stock_cleared' THEN occurred END) AS cleared_at,
              MAX(CASE WHEN code='order' AND order_id>0 THEN occurred END) AS created_at
            FROM $table WHERE occurred >= %d AND segment='wholesale' AND user_id>0
              AND code IN ('warehouse_change','stock_blocked','stock_switch','stock_mode','stock_removed','stock_cleared','order')
            GROUP BY user_id, flow_key
          ) AS journeys";
        $summary = $wpdb->get_results($wpdb->prepare($sql, self::cutoff()), ARRAY_A);
        if ($wpdb->last_error || empty($summary[0])) wp_die(esc_html__('The support journal is unavailable. Check analytics settings and the database upgrade.', 'lavka-customer-analytics'));
        return array_map('intval', $summary[0]);
    }

    /** One affected tab per server-side actor/reference. Count orders only from Woo.
     * Repeated reasons and retry rows never become extra abandoned checkouts. */
    private static function checkout_summary(string $segment, int $now): array {
        global $wpdb;
        $table = self::table();
        // These are static, allowlisted codes. Never interpolate a browser value.
        $codes = "'" . implode("','", Lavka_Checkout_Report::ISSUES) . "'";
        $where = $segment === 'all' ? '' : $wpdb->prepare(' AND i.segment=%s', $segment);
        $sql = "SELECT device, COUNT(*) AS affected,
            SUM(CASE WHEN retried=1 THEN 1 ELSE 0 END) AS retries,
            SUM(CASE WHEN placed=1 THEN 1 ELSE 0 END) AS created,
            SUM(CASE WHEN placed=0 AND latest>%d THEN 1 ELSE 0 END) AS waiting,
            SUM(CASE WHEN placed=0 AND latest<=%d THEN 1 ELSE 0 END) AS missing
          FROM (
            SELECT x.*,
              EXISTS(SELECT 1 FROM $table o WHERE o.flow_key=x.flow_key AND o.code='order' AND o.order_id>0
                AND o.occurred BETWEEN x.earliest-15 AND x.latest+1800) AS placed,
              EXISTS(SELECT 1 FROM $table r WHERE r.flow_key=x.flow_key AND r.code='retry'
                AND r.occurred BETWEEN x.earliest-15 AND x.latest+1800) AS retried
            FROM (
              SELECT i.flow_key, MIN(i.occurred) AS earliest, MAX(i.occurred) AS latest,
                 CASE WHEN MIN(i.device)=MAX(i.device) THEN MIN(i.device) ELSE '' END AS device
              FROM $table i WHERE i.occurred >= %d AND i.code IN ($codes) $where GROUP BY i.flow_key
            ) x
          ) flows GROUP BY device ORDER BY affected DESC";
        $summary = $wpdb->get_results($wpdb->prepare($sql, $now-1800, $now-1800, self::cutoff()), ARRAY_A);
        if ($wpdb->last_error || !is_array($summary)) wp_die(esc_html__('The support journal is unavailable. Check analytics settings and the database upgrade.', 'lavka-customer-analytics'));
        return $summary;
    }

    public static function screen(): void {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.', 'lavka-customer-analytics'));
        if (!self::ready()) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('The support journal is unavailable. Check analytics settings and the database upgrade.', 'lavka-customer-analytics') . '</p></div>';
            return;
        }
        global $wpdb;
        $table = self::table();
        $segment = in_array($_GET['segment'] ?? '', Lavka_Checkout_Report::SEGMENTS, true) ? $_GET['segment'] : 'all';
        $where = $segment === 'all' ? '' : $wpdb->prepare(' AND i.segment=%s', $segment);
        $page = max(1, min(10000, (int) ($_GET['paged'] ?? 1)));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT i.*, (SELECT o.order_id FROM $table o
                WHERE o.flow_key=i.flow_key AND o.code='order' AND o.occurred >= i.occurred-15
                AND o.occurred <= i.occurred+1800 ORDER BY o.id LIMIT 1) AS linked
             FROM $table i WHERE i.occurred >= %d AND i.code <> 'order' $where
             ORDER BY i.id DESC LIMIT 51 OFFSET %d", self::cutoff(), ($page-1)*50), ARRAY_A);
        if ($wpdb->last_error || !is_array($rows)) wp_die(esc_html__('The support journal is unavailable. Check analytics settings and the database upgrade.', 'lavka-customer-analytics'));
        $more = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        $now = time();
        $checkout = self::checkout_summary($segment, $now);
        $warehouse = $segment === 'retail' ? [] : self::warehouse_summary();
        include __DIR__ . '/issues-view.php';
    }
}
