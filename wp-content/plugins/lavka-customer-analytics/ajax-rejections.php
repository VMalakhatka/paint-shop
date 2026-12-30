<?php
/** Aggregate rejected admin-ajax requests. Do not retain request data or inspect response bodies. */
defined('ABSPATH') || exit;

final class Lavka_Ajax_Rejections {
    public const GROUPS = ['cart','stock','ship','search','account','events','pulse','mcloud','media','sync',
        'manager','issue','maker','receipt','report','wpadmin','members','other'];
    public const OPTIONS = ['woo_options_session','woo_options_same','woo_options_other'];
    public const REASONS = ['nonce','missing','unbound','other'];
    private static bool $active = false;
    private static bool $nonce_failed = false;

    public static function boot(): void {
        // Woo's wc-ajax and other entry points also set DOING_AJAX.
        if (!defined('DOING_AJAX') || !DOING_AJAX || !defined('WP_ADMIN') || !WP_ADMIN
            || !str_ends_with($_SERVER['SCRIPT_NAME'] ?? '', '/wp-admin/admin-ajax.php')
            || !in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET','POST'], true)) return;
        self::$active = true;
        self::$nonce_failed = false;
        add_action('check_ajax_referer', [self::class, 'checked'], 10, 2);
        add_action('shutdown', [self::class, 'finish'], 5, 0);
    }

    /** The hook fires even for a non-stopping check. Only the latest result and final 403 qualify. */
    public static function checked($_unused, $result): void {
        $route = $_REQUEST['action'] ?? null;
        self::$nonce_failed = $result === false && is_string($route) && strlen($route) <= 96
            && (doing_action('wp_ajax_' . $route) || doing_action('wp_ajax_nopriv_' . $route));
    }

    public static function valid(string $code): bool {
        if (in_array($code, self::OPTIONS, true)) return true;
        $parts = explode('_', $code, 5);
        return count($parts) === 4 && $parts[0] === 'ajax' && in_array($parts[1], ['400','403'], true)
            && in_array($parts[2], self::GROUPS, true) && in_array($parts[3], self::REASONS, true);
    }

    private static function group(string $action): string {
        return match ($action) {
            'pc_cart_item_extras','pc_cart_adjust','pc_cart_update_item','pc_cart_refresh_nonce',
            'pc_bulk_add_to_cart' => 'cart',
            'pc_set_alloc_pref','pc_recalc_alloc_plans' => 'stock',
            'pnpm_search_recipient_cities','pnpm_search_recipient_points','pnpm_recipient_point',
            'pnpm_address_book' => 'ship',
            'psu_catalog_suggest' => 'search',
            'pc_folio_customer_balance','pc_folio_customer_invoice','pc_folio_customer_documents',
            'pc_folio_customer_document_detail','pc_folio_customer_document_repeat','pcoe_approval_quote',
            'pcoe_chat_poll','pcoe_catalog_draft','pcoe_import_cart','pcoe_import_order_draft',
            'pcoe_cart_to_draft','pcoe_draft_to_cart','pcoe_export','pcoe_price_list' => 'account',
            'lca_events' => 'events',
            'lca_issue' => 'issue',
            'pcoe_maker_event' => 'maker',
            'lca_checkout_ga' => 'report',
            'mcloud_task_heartbeat' => 'mcloud',
            'mcloud_all_task_statuses','mcloud_task_status','ilab_upload_process_batch' => 'media',
            'lts_full_job_status','lts_job_status','lts_bg_status','lts_media_cron_status',
            'lts_media_reindex_cron_status','lts_media_repair_queue_status' => 'sync',
            'pcoe_manager','pc_folio_customer_debtors_snapshot_status' => 'manager',
            'pc_wfp_receipt_status' => 'receipt',
            'wp-remove-post-lock','wp-refresh-post-lock','autosave','wp-auth-check',
            'closed-postboxes','meta-box-order','query-attachments' => 'wpadmin',
            'heartbeat' => 'pulse',
            default => 'other',
        };
    }

    /** Woo's legacy permission callback returns integer 500 for an absent options list.
     * Preserve every permission check, error code and message. Never touch updates or valid reads.
     */
    public static function options_error($response, $handler, $request) {
        if (!$response instanceof WP_Error || $request->get_method() !== 'GET'
            || rtrim($request->get_route(), '/') !== '/wc-admin/options'
            || $request->get_param('options') !== null
            || $response->get_error_code() !== 'woocommerce_rest_cannot_view'
            || $response->get_error_data() !== 500) return $response;
        $check = $handler['permission_callback'] ?? null;
        if (!is_array($check) || !($check[0] ?? null) instanceof \Automattic\WooCommerce\Admin\API\Options
            || ($check[1] ?? '') !== 'get_item_permissions_check') return $response;
        $response->add_data(['status'=>400]);
        try {
            $source = is_user_logged_in() ? 'session'
                : (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'same-origin' ? 'same' : 'other');
            Lavka_Delivery_Health::ajax_rejected('woo_options_' . $source);
        } catch (Throwable $ignored) {
            // Diagnostics must not change the result.
        }
        return $response;
    }

    public static function finish(): void {
        if (!self::$active) return;
        self::$active = false;
        $status = http_response_code();
        if ($status !== 400 && $status !== 403) return;
        try {
            $action = $_REQUEST['action'] ?? null;
            $missing = empty($action) || !is_scalar($action);
            if (!$missing && strlen((string) $action) > 96) return;
            $action = $missing ? '' : (string) $action;
            $group = self::group($action);
            $dispatched = !$missing && (did_action('wp_ajax_' . $action) || did_action('wp_ajax_nopriv_' . $action));
            // Skip unsolicited probes of arbitrary/missing routes. Fetch metadata is a noise filter only.
            if ($group === 'other' && !$dispatched && ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') !== 'same-origin') return;
            $reason = 'other';
            if ($status === 403 && self::$nonce_failed) $reason = 'nonce';
            elseif ($status === 400 && $missing) $reason = 'missing';
            // Core stops at 400 after admin_init when no route exists for the current access level.
            elseif ($status === 400 && !$dispatched && did_action('admin_init') && !doing_action('admin_init')) $reason = 'unbound';
            if ($reason === 'unbound' && $group === 'other' && !is_user_logged_in()
                && has_action('wp_ajax_' . $action) !== false) $group = 'members';
            Lavka_Delivery_Health::ajax_rejected("ajax_{$status}_{$group}_{$reason}");
        } catch (Throwable $ignored) {
            // Diagnostics must not change the original response.
        }
    }
}
