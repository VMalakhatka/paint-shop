<?php
/** Aggregate GA4 diagnostics and independent Woo order evidence. No customer list or payment payload. */
defined('ABSPATH') || exit;

final class Lavka_Checkout_Report {
    const DEVICES = ['desktop', 'mobile', 'tablet'];
    const ACTIVITY = ['view_item_list', 'select_item', 'view_item', 'view_search_results', 'catalog_filter', 'add_to_cart', 'remove_from_cart', 'view_cart', 'begin_checkout'];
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

    private static function ga(array $range): array {
        $config = (array) get_option('rank_math_google_analytic_options', []);
        $property = (string) ($config['property_id'] ?? '');
        $stream = (string) ($config['stream_id'] ?? $config['view_id'] ?? '');
        $out = ['funnel'=>null, 'events'=>null, 'limited'=>false];
        if (!ctype_digit($property) || !ctype_digit($stream) || !class_exists('RankMath\\Google\\Api')) return $out;
        $key = 'lca_funnel_v2_' . md5($property . ':' . $stream . ':' . $range['endDate']);
        $cached = get_transient($key);
        if (is_array($cached)) return $cached;
        $api = \RankMath\Google\Api::get();
        $stream_filter = ['filter'=>['fieldName'=>'streamId', 'stringFilter'=>['matchType'=>'EXACT', 'value'=>$stream]]];
        $steps = [];
        foreach (self::STEPS as $name) $steps[] = ['name'=>$name, 'filterExpression'=>['funnelEventFilter'=>['eventName'=>$name]]];
        $base = 'https://analyticsdata.googleapis.com/';
        $funnel = $api->http_post($base . 'v1alpha/properties/' . $property . ':runFunnelReport', [
            'dateRanges'=>[$range], 'dimensionFilter'=>$stream_filter, 'funnel'=>['isOpenFunnel'=>false, 'steps'=>$steps],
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
        // Reuse the same stream and eventCount request. No new storefront events.
        $names = array_merge($names, self::ACTIVITY);
        foreach (self::ISSUES as $issue) {
            $names[] = 'checkout_issue_' . $issue;
            $names[] = 'checkout_resumed_' . $issue;
        }
        $report = $api->http_post($base . 'v1beta/properties/' . $property . ':runReport', [
            'dateRanges'=>[$range], 'dimensions'=>[['name'=>'eventName'], ['name'=>'deviceCategory']],
            'metrics'=>[['name'=>'eventCount']],
            'dimensionFilter'=>['andGroup'=>['expressions'=>[$stream_filter,
                ['filter'=>['fieldName'=>'eventName', 'inListFilter'=>['values'=>$names]]]]]],
            'limit'=>500,
        ]);
        if ($api->is_success() && isset($report['dimensionHeaders'])) {
            $out['events'] = [];
            $out['limited'] = $out['limited'] || !empty($report['metadata']['subjectToThresholding'])
                || !empty($report['metadata']['dataLossFromOtherRow']) || !empty($report['metadata']['samplingMetadatas']);
            foreach ($report['rows'] ?? [] as $row) {
                [$name, $device] = array_column($row['dimensionValues'], 'value');
                if (in_array($device, self::DEVICES, true) && in_array($name, $names, true))
                    $out['events'][$device][$name] = (int) $row['metricValues'][0]['value'];
            }
        }
        if (is_admin() && $out['funnel'] !== null && $out['events'] !== null) set_transient($key, $out, 15 * MINUTE_IN_SECONDS);
        return $out;
    }

    /** Classic checkout roots by creation date, including late signed approvals. */
    private static function orders(array $range): array {
        $zone = wp_timezone();
        $start = new DateTimeImmutable($range['startDate'], $zone);
        $end = (new DateTimeImmutable($range['endDate'], $zone))->modify('+1 day');
        $totals = ['total_created'=>0];
        $page = 1;
        do {
            $orders = wc_get_orders(['type'=>'shop_order', 'status'=>array_keys(wc_get_order_statuses()),
                'date_created'=>$start->getTimestamp() . '...' . ($end->getTimestamp() - 1),
                'limit'=>100, 'paged'=>$page++, 'orderby'=>'ID', 'order'=>'ASC']);
            foreach ($orders as $order) {
                if ($order->get_created_via() !== 'checkout'
                    || $order->get_meta('_folio_parent_order_id') || $order->get_meta('_folio_split_from_order_id')) continue;
                // One operational total. Never infer a device or read attribution for an opt-out.
                ++$totals['total_created'];
                if ($order->get_meta('_lca_consent') !== 'granted') continue;
                $device = $order->get_meta('_lca_device');
                if (!in_array($device, self::DEVICES, true)) continue;
                $totals[$device] ??= ['created'=>0, 'card'=>0, 'verified'=>0];
                ++$totals[$device]['created'];
                if ($order->get_payment_method() !== 'wayforpay') continue;
                ++$totals[$device]['card'];
                if ($order->get_meta('_pc_wfp_verified')) ++$totals[$device]['verified'];
            }
        } while (count($orders) === 100);
        return $totals;
    }

    public static function collect(array $ranges): array {
        $report = [];
        foreach ($ranges as $range) $report[] = ['range'=>$range, 'orders'=>self::orders($range)] + self::ga($range);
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
        $report = self::collect($ranges);
        include __DIR__ . '/checkout-report-view.php';
    }
}
