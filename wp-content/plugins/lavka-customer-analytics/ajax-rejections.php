<?php
/** Aggregate rejected admin-ajax requests. Do not retain request data or inspect response bodies. */
defined('ABSPATH') || exit;

final class Lavka_Ajax_Rejections {
    public const GROUPS = ['cart','stock','ship','search','account','events','pulse','other'];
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
            'lca_events','lca_issue','pcoe_maker_event' => 'events',
            'heartbeat' => 'pulse',
            default => 'other',
        };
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
            Lavka_Delivery_Health::ajax_rejected("ajax_{$status}_{$group}_{$reason}");
        } catch (Throwable $ignored) {
            // Diagnostics must not change the original response.
        }
    }
}
