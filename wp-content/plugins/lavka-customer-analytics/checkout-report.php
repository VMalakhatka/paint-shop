<?php
/** Aggregate GA4 diagnostics and independent Woo order evidence. No customer list or payment payload. */
defined('ABSPATH') || exit;

require_once __DIR__ . '/order-events.php';

final class Lavka_Checkout_Report {
    const DEVICES = ['desktop', 'mobile', 'tablet'];
    const ORDER_STATES = ['pending', 'on-hold', 'failed', 'cancelled', 'other'];
    const ACTIVITY = ['view_item_list', 'select_item', 'view_item', 'view_search_results', 'catalog_filter', 'add_to_cart', 'remove_from_cart', 'view_cart', 'begin_checkout', 'purchase', 'payment_confirmed'];
    const SEGMENTS = ['all', 'retail', 'wholesale'];
    const KINDS = ['guest','member','partner','opt','opt_osn','schule','other'];
    const CART_SIGNALS = ['cart_watch','cart_retry','cart_auto','cart_unconfirmed','cart_manual','cart_reload'];
    // The browser sends a fixed code only. Neither paths nor exception data
    // are accepted as report labels. Keep names under GA4's 40-character limit.
    const SCRIPTS = [
        'search'=>'plugins/paint-shop-ux/assets/catalog-search.js',
        'context'=>'plugins/paint-shop-ux/assets/catalog-context.js',
        'menu'=>'plugins/paint-shop-ux/assets/category-menu.js',
        'entry'=>'plugins/paint-shop-ux/assets/category-entry.js',
        'visibility'=>'plugins/paint-shop-ux/assets/category-visibility.js',
        'header'=>'plugins/paint-shop-ux/assets/site-header.js',
        'item'=>'plugins/paint-shop-ux/assets/single-product.js',
        'comfort'=>'plugins/paint-shop-ux/assets/checkout-comfort.js',
        'mobile'=>'plugins/paint-shop-ux/assets/mobile-cart.js',
        'qty'=>'plugins/paint-core/assets/js/catalog-qty.js',
        'add'=>'plugins/paint-core/assets/js/single-ajax-add-to-cart.js',
        'analytics'=>'plugins/lavka-customer-analytics/assets/storefront.js',
        'nova'=>'plugins/paint-nova-poshta-multishipping/assets/checkout.js',
        'jquery'=>'wp-includes/js/jquery/jquery.js',
        'wcadd'=>'plugins/woocommerce/assets/js/frontend/add-to-cart.js',
        'wccart'=>'plugins/woocommerce/assets/js/frontend/cart.js',
        'wccheck'=>'plugins/woocommerce/assets/js/frontend/checkout.js',
        'wcvar'=>'plugins/woocommerce/assets/js/frontend/add-to-cart-variation.js',
    ];
    const FAULTS = ['type'=>'TypeError', 'reference'=>'ReferenceError', 'syntax'=>'SyntaxError',
        'range'=>'RangeError', 'quota'=>'QuotaExceededError', 'security'=>'SecurityError',
        'error'=>'Error', 'promise'=>'Unhandled rejection', 'load'=>'Script load error'];

    public static function script_fault(string $name): ?array {
        if (strlen($name) > 40 || !preg_match('/^ux_jsd_(catalog|item|cart|checkout|other)_([a-z]+)_([a-z]+)$/D', $name, $m)) return null;
        if ((!isset(self::SCRIPTS[$m[2]]) && !in_array($m[2], ['unknown','inline','external'], true))
            || !isset(self::FAULTS[$m[3]])) return null;
        return [$m[1], $m[2], $m[3]];
    }

    const TIMERS = ['load','cart','review','item_add','add_checkout','checkout_done'];
    const SIGNALS = ['js_item','js_catalog','js_cart','js_checkout','js_other','cart_failed','review_failed',
        'empty_filtered','empty_plain','search_recovered','repeat_add','repeat_checkout','repeat_search',
        'quiet_add','quiet_checkout','quiet_search','blocked_checkout','search_wait'];
    const STEPS = ['view_item', 'add_to_cart', 'begin_checkout', 'purchase'];
    const ISSUES = ['terms', 'contact', 'address', 'city', 'point', 'directory', 'shipping', 'payment', 'connection', 'other'];

    public static function tag_errors(array $data, WP_Error $errors): void {
        if (!Lavka_Customer_Analytics::enabled() || !Lavka_Customer_Analytics::consent() || Lavka_Customer_Analytics::staff()) return;
        $known = ['terms'=>'terms', 'pnpm_city_required'=>'city', 'pnpm_point_required'=>'point',
            'pnpm_recipient_phone'=>'contact', 'pnpm_address_required'=>'address', 'pnpm_quote_missing'=>'shipping',
            'pnpm_quote_error'=>'shipping', 'shipping'=>'shipping', 'payment'=>'payment',
            'pc_wfp_unavailable'=>'payment', 'psu_cod_unavailable'=>'payment'];
        foreach ($errors->get_error_codes() as $code) {
            $category = $known[$code] ?? 'other';
            if (preg_match('/^(billing|shipping)_(first_name|last_name|phone|email)_(required|validation)$/D', $code)) $category = 'contact';
            if (preg_match('/^(billing|shipping)_(address_[12]|city|country|state|postcode)_(required|validation)$/D', $code)) $category = 'address';
            $meta = $errors->get_error_data($code);
            if ($meta === null || is_array($meta)) $errors->add_data(array_merge($meta ?? [], ['lca-issue'=>$category]), $code);
        }
    }

    /** Complete site-local calendar weeks relative to the selected end date. */
    public static function periods(string $end): array {
        $zone = wp_timezone();
        $yesterday = new DateTimeImmutable('yesterday', $zone);
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $end, $zone);
        if (!$day || $day->format('Y-m-d') !== $end || $day > $yesterday) $day = $yesterday;
        $periods = [];
        for ($i = 0; $i < 2; $i++) {
            $start = $day->modify('-6 days');
            $periods[] = ['startDate'=>$start->format('Y-m-d'), 'endDate'=>$day->format('Y-m-d')];
            $day = $start->modify('-1 day');
        }
        return $periods;
    }

    private static function ga(array $range, string $segment): array {
        $config = (array) get_option('rank_math_google_analytic_options', []);
        $property = (string) ($config['property_id'] ?? '');
        $stream = (string) ($config['stream_id'] ?? $config['view_id'] ?? '');
        $out = ['funnel'=>null, 'events'=>null, 'limited'=>false];
        if (!ctype_digit($property) || !ctype_digit($stream) || !class_exists('RankMath\\Google\\Api')) return $out;
        $key = 'lca_funnel_v7_' . md5($segment . ':' . $property . ':' . $stream . ':' . $range['endDate']);
        $cached = get_transient($key);
        if (is_array($cached)) return $cached;
        $api = \RankMath\Google\Api::get();
        $stream_filter = ['filter'=>['fieldName'=>'streamId', 'stringFilter'=>['matchType'=>'EXACT', 'value'=>$stream]]];
        $conditions = [$stream_filter];
        if ($segment !== 'all') {
            $conditions[] = ['filter'=>['fieldName'=>'customEvent:customer_segment',
                'stringFilter'=>['matchType'=>'EXACT','value'=>$segment]]];
        }
        $steps = [];
        foreach (self::STEPS as $name) $steps[] = ['name'=>$name, 'filterExpression'=>['funnelEventFilter'=>['eventName'=>$name]]];
        $base = 'https://analyticsdata.googleapis.com/';
        $funnel = $api->http_post($base . 'v1alpha/properties/' . $property . ':runFunnelReport', [
            'dateRanges'=>[$range], 'dimensionFilter'=>['andGroup'=>['expressions'=>$conditions]], 'funnel'=>['isOpenFunnel'=>false, 'steps'=>$steps],
            'funnelBreakdown'=>['breakdownDimension'=>['name'=>'deviceCategory']],
        ]);
        if ($api->is_success() && isset($funnel['funnelTable']['dimensionHeaders'])) {
            $table = $funnel['funnelTable'];
            $out['funnel'] = [];
            $out['limited'] = !empty($table['metadata']['samplingMetadatas']) || !empty($table['metadata']['subjectToThresholding']);
            foreach ($table['rows'] ?? [] as $row) {
                [$step, $device] = array_column($row['dimensionValues'], 'value');
                $stage = preg_replace('/^\d+\.\s*/', '', $step);
                if (in_array($stage, self::STEPS, true) && in_array($device, self::DEVICES, true))
                    $out['funnel'][$device][$stage] = (int) $row['metricValues'][0]['value'];
            }
        }
        $names = ['checkout_error','checkout_diag_ready','checkout_submit','checkout_accepted','checkout_card_continue','checkout_terms_checked'];
        // Count checkout and payment events outside the sequential user funnel as well.
        $names = array_merge($names, self::ACTIVITY);
        foreach (self::ISSUES as $issue) {
            $names[] = 'checkout_issue_' . $issue;
            $names[] = 'checkout_resumed_' . $issue;
        }
        foreach (array_merge(self::SIGNALS, self::CART_SIGNALS) as $signal) $names[] = 'ux_' . $signal;
        foreach (self::TIMERS as $timer) {
            foreach (['fast','mid','slow'] as $band) $names[] = 'ux_' . $timer . '_' . $band;
        }
        $conditions[] = ['orGroup'=>['expressions'=>[
            ['filter'=>['fieldName'=>'eventName', 'inListFilter'=>['values'=>$names]]],
            ['filter'=>['fieldName'=>'eventName', 'stringFilter'=>['matchType'=>'BEGINS_WITH','value'=>'ux_jsd_']]],
        ]]];
        $report = $api->http_post($base . 'v1beta/properties/' . $property . ':runReport', [
            'dateRanges'=>[$range], 'dimensions'=>[['name'=>'eventName'], ['name'=>'deviceCategory'], ['name'=>'customEvent:search_empty']],
            'metrics'=>[['name'=>'eventCount']],
            'dimensionFilter'=>['andGroup'=>['expressions'=>$conditions]],
            'limit'=>2000,
        ]);
        if ($api->is_success() && isset($report['dimensionHeaders'])) {
            if (($report['rowCount'] ?? 0) > count($report['rows'] ?? [])) return $out;
            $out['events'] = [];
            $out['limited'] = $out['limited'] || !empty($report['metadata']['subjectToThresholding'])
                || !empty($report['metadata']['dataLossFromOtherRow']) || !empty($report['metadata']['samplingMetadatas']);
            foreach ($report['rows'] ?? [] as $row) {
                [$name, $device, $empty] = array_pad(array_column($row['dimensionValues'], 'value'), 3, '');
                if (!in_array($device, self::DEVICES, true) || (!in_array($name, $names, true) && !self::script_fault($name))) continue;
                $count = (int) $row['metricValues'][0]['value'];
                $out['events'][$device][$name] = ($out['events'][$device][$name] ?? 0) + $count;
                if ($name === 'view_search_results' && in_array($empty, ['true','false','1','0'], true)) {
                    $key = in_array($empty, ['true','1'], true) ? 'empty' : 'found';
                    $out['events'][$device][$key] = ($out['events'][$device][$key] ?? 0) + $count;
                }
            }
        }
        if (is_admin() && $out['funnel'] !== null && $out['events'] !== null) set_transient($key, $out, 15 * MINUTE_IN_SECONDS);
        return $out;
    }

    /** Classic checkout roots by creation date, including late signed approvals. */
    private static function orders(array $range, string $segment): array {
        $zone = wp_timezone();
        $start = new DateTimeImmutable($range['startDate'], $zone);
        $end = (new DateTimeImmutable($range['endDate'], $zone))->modify('+1 day');
        $totals = ['total_created'=>0, 'card_total'=>0, 'paid_total'=>0, 'paid_cents'=>0, 'with_device'=>0, 'segments'=>[], 'kinds'=>[], 'groups'=>[],
            'states'=>array_fill_keys(self::ORDER_STATES, 0)];
        $statuses = array_keys(wc_get_order_statuses());
        if (!in_array('wc-pc-draft', $statuses, true)) $statuses[] = 'wc-pc-draft';
        $page = 1;
        do {
            $orders = wc_get_orders(['type'=>'shop_order', 'status'=>$statuses,
                'date_created'=>$start->getTimestamp() . '...' . ($end->getTimestamp() - 1),
                'limit'=>100, 'paged'=>$page++, 'orderby'=>'ID', 'order'=>'ASC']);
            foreach ($orders as $order) {
                if ($order->get_created_via() !== 'checkout'
                    || $order->get_meta('_folio_parent_order_id') || $order->get_meta('_folio_split_from_order_id')) continue;
                // Operational totals only. Never infer a device or read attribution for an opt-out.
                ++$totals['total_created'];
                // Operational card totals are independent of browser consent and GA delivery.
                $card = $order->get_payment_method() === 'wayforpay';
                $paid = $card ? Lavka_Order_Events::paid_cents($order) : 0;
                if ($card) ++$totals['card_total'];
                if ($paid) {
                    ++$totals['paid_total'];
                    $totals['paid_cents'] += $paid;
                }
                $status = $order->get_status();
                ++$totals['states'][isset($totals['states'][$status]) ? $status : 'other'];
                if ($order->get_meta('_lca_consent') !== 'granted') continue;
                $device = $order->get_meta('_lca_device');
                if (in_array($device, self::DEVICES, true)) ++$totals['with_device'];
                $saved = $order->get_meta('_lca_segment');
                if (!in_array($saved, ['retail','wholesale'], true)) $saved = 'unknown';
                $totals['segments'][$saved] = ($totals['segments'][$saved] ?? 0) + 1;
                if ($segment !== 'all' && $saved !== $segment) continue;
                $kind = $order->get_meta('_lca_kind');
                if (in_array($kind, self::KINDS, true)) {
                    $totals['kinds'][$kind] = ($totals['kinds'][$kind] ?? 0) + 1;
                    $group = $order->get_meta('_lca_group');
                    if (!is_string($group) || !preg_match('/^(schools-studios|retail-store|online-store|group-[1-9][0-9]{0,18})$/D', $group))
                        $group = 'unassigned';
                    $totals['groups'][$group] = ($totals['groups'][$group] ?? 0) + 1;
                }
                if (!in_array($device, self::DEVICES, true)) continue;
                $totals[$device] ??= ['created'=>0, 'card'=>0, 'verified'=>0, 'failed'=>0, 'cancelled'=>0];
                if (in_array($status, ['failed','cancelled'], true)) ++$totals[$device][$status];
                ++$totals[$device]['created'];
                if (!$card) continue;
                ++$totals[$device]['card'];
                if ($paid) ++$totals[$device]['verified'];
            }
        } while (count($orders) === 100);
        if (!function_exists('pc_folio_order_has_verified_wayforpay_payment')) {
            // An unavailable verifier cannot establish zero approvals or a failed payment.
            $totals['paid_total'] = $totals['paid_cents'] = null;
            foreach (self::DEVICES as $device) {
                if (isset($totals[$device])) $totals[$device]['verified'] = null;
            }
        }
        return $totals;
    }

    public static function collect(array $ranges, string $segment = 'all'): array {
        if (!in_array($segment, self::SEGMENTS, true)) throw new InvalidArgumentException('Invalid shopper segment');
        $report = [];
        foreach ($ranges as $range) $report[] = ['range'=>$range, 'segment'=>$segment, 'orders'=>self::orders($range, $segment)] + self::ga($range, $segment);
        return $report;
    }

    public static function menu(): void {
        $title = __('Shopping by device', 'lavka-customer-analytics');
        add_submenu_page('woocommerce', $title, $title, 'manage_options', 'lca-checkout-funnel', [self::class, 'screen']);
    }

    public static function screen(): void {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.', 'lavka-customer-analytics'));
        $end = isset($_GET['end']) && is_string($_GET['end']) ? sanitize_text_field(wp_unslash($_GET['end'])) : '';
        $ranges = self::periods($end);
        $segment = in_array($_GET['segment'] ?? '', self::SEGMENTS, true) ? $_GET['segment'] : 'all';
        $report = self::collect($ranges, $segment);
        include __DIR__ . '/checkout-report-view.php';
    }
}
