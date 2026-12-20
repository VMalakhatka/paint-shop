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
    const ORIGINAL_ISSUES = ['terms', 'contact', 'address', 'city', 'point', 'directory', 'shipping', 'payment', 'connection', 'other'];

    const ISSUES = [...self::ORIGINAL_ISSUES,
        'phone_missing', 'phone', 'email_missing', 'email', 'name', 'postcode', 'saved_address', 'courier', 'quote',
        'ttn', 'cod', 'wayforpay', 'review', 'server', 'timeout', 'bad_response', 'rejected'];
    const OUTCOMES = ['checkout_interrupted', 'checkout_diag_v2', 'checkout_retry', 'checkout_recovered', 'checkout_review_fixed'];

    public static function issue_labels(): array {
        return [
            'terms'=>__('Store terms', 'lavka-customer-analytics'),
            'contact'=>__('Contact details', 'lavka-customer-analytics'),
            'address'=>__('Address fields', 'lavka-customer-analytics'),
            'city'=>__('Nova Poshta city', 'lavka-customer-analytics'),
            'point'=>__('Nova Poshta branch or locker', 'lavka-customer-analytics'),
            'directory'=>__('Nova Poshta directory failed to load', 'lavka-customer-analytics'),
            'shipping'=>__('Shipping method or quote', 'lavka-customer-analytics'),
            'payment'=>__('Payment method unavailable', 'lavka-customer-analytics'),
            'connection'=>__('Checkout request failed', 'lavka-customer-analytics'),
            'other'=>__('Unclassified checkout error', 'lavka-customer-analytics'),
            'phone_missing'=>__('Phone number missing', 'lavka-customer-analytics'),
            'phone'=>__('Invalid phone number', 'lavka-customer-analytics'),
            'email_missing'=>__('Email address missing', 'lavka-customer-analytics'),
            'email'=>__('Invalid email address', 'lavka-customer-analytics'),
            'name'=>__('First or last name', 'lavka-customer-analytics'),
            'postcode'=>__('Postal code', 'lavka-customer-analytics'),
            'saved_address'=>__('Saved delivery address', 'lavka-customer-analytics'),
            'courier'=>__('Courier street or building', 'lavka-customer-analytics'),
            'quote'=>__('Shipping cost unavailable', 'lavka-customer-analytics'),
            'ttn'=>__('Customer waybill or shipment plan', 'lavka-customer-analytics'),
            'cod'=>__('Payment on delivery unavailable', 'lavka-customer-analytics'),
            'wayforpay'=>__('WayForPay unavailable at checkout', 'lavka-customer-analytics'),
            'review'=>__('Order total update failed', 'lavka-customer-analytics'),
            'server'=>__('Store error during submission (5xx)', 'lavka-customer-analytics'),
            'timeout'=>__('Order submission timed out', 'lavka-customer-analytics'),
            'bad_response'=>__('Invalid checkout response', 'lavka-customer-analytics'),
            'rejected'=>__('Checkout request rejected (4xx)', 'lavka-customer-analytics'),
        ];
    }

    public static function tag_errors(array $data, WP_Error $errors): void {
        if (!Lavka_Customer_Analytics::enabled() || !Lavka_Customer_Analytics::consent() || Lavka_Customer_Analytics::staff()) return;
        $known = ['terms'=>'terms', 'pnpm_city_required'=>'city', 'pnpm_point_required'=>'point',
            'shipping'=>'shipping', 'payment'=>'payment',
            'pnpm_recipient_phone'=>'phone', 'pnpm_saved_address'=>'saved_address',
            'pnpm_address_required'=>'courier', 'pnpm_quote_missing'=>'quote', 'pnpm_quote_error'=>'quote',
            'pc_wfp_unavailable'=>'wayforpay', 'psu_cod_unavailable'=>'cod', 'pnpm_external_cod'=>'cod',
        ];
        foreach ($errors->get_error_codes() as $code) {
            $category = $known[$code] ?? 'other';
            if (preg_match('/^pnpm_external_(locked|denied|confirm|plan|number|duplicate)$/D', $code)) $category = 'ttn';
            if (preg_match('/^(billing|shipping)_(first_name|last_name|phone|email|address_[12]|city|country|state|postcode)_(required|validation)$/D', $code, $field)) {
                $category = match ($field[2]) {
                    'first_name','last_name'=>'name',
                    'phone','email'=>$field[2] . ($field[3] === 'required' ? '_missing' : ''),
                    'postcode'=>'postcode',
                    default=>'address',
                };
            }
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

    /** GA gives user-level abandonments for step 1. Never subtract event counts.
     * Ignore totals, unexpected rows and data that could conceal a recovery. */
    public static function retry_users(array $table): ?array {
        if (!empty($table['metadata']['samplingMetadatas']) || !empty($table['metadata']['subjectToThresholding'])
            || !empty($table['metadata']['dataLossFromOtherRow'])) return null;
        $headers = array_column($table['metricHeaders'] ?? [], 'name');
        $active = array_search('activeUsers', $headers, true);
        $lost = array_search('funnelStepAbandonments', $headers, true);
        if ($active === false || $lost === false) return null;
        $result = [];
        foreach ($table['rows'] ?? [] as $row) {
            [$step, $device] = array_pad(array_column($row['dimensionValues'] ?? [], 'value'), 2, '');
            if (!preg_match('/^(?:1\.\s*)?problem$/D', $step) || !in_array($device, self::DEVICES, true)) continue;
            $n = (string) ($row['metricValues'][$active]['value'] ?? '');
            $missing = (string) ($row['metricValues'][$lost]['value'] ?? '');
            if (!ctype_digit($n) || !ctype_digit($missing) || $missing > $n || !$n) continue;
            $result[$device] = ['users'=>(int) $n, 'completed'=>(int) $n - (int) $missing, 'missing'=>(int) $missing];
        }
        return $result;
    }

    private const NO_GA = ['funnel'=>null, 'events'=>null, 'retries'=>null, 'limited'=>false];

    /** A null return means a cold week. A disconnected source has no pending work. */
    private static function ga(array $range, string $segment, bool $cacheOnly = false): ?array {
        $config = (array) get_option('rank_math_google_analytic_options', []);
        $property = (string) ($config['property_id'] ?? '');
        $stream = (string) ($config['stream_id'] ?? $config['view_id'] ?? '');
        if (!ctype_digit($property) || !ctype_digit($stream) || !class_exists('RankMath\\Google\\Api')) return self::NO_GA;
        $cacheKey = 'lca_funnel_v9_' . md5(implode(':', [$segment, $property, $stream, $range['startDate'], $range['endDate']]));
        $cached = get_transient($cacheKey);
        if (is_array($cached)) return $cached;
        if ($cacheOnly) return null;
        $out = self::NO_GA;
        $api = \RankMath\Google\Api::get();
        // A single week needs two calls, or three if GA4 observed interruptions.
        // Leave time for WordPress and Rank Math's own pacing. Isolate each failure.
        $post = static function (string $url, array $body) use ($api): ?array {
            try {
                $data = $api->http_post($url, $body, 4);
                return $api->is_success() && is_array($data) ? $data : null;
            } catch (Throwable $e) {
                return null;
            }
        };
        $stream_filter = ['filter'=>['fieldName'=>'streamId', 'stringFilter'=>['matchType'=>'EXACT', 'value'=>$stream]]];
        $conditions = [$stream_filter];
        if ($segment !== 'all') {
            $conditions[] = ['filter'=>['fieldName'=>'customEvent:customer_segment',
                'stringFilter'=>['matchType'=>'EXACT','value'=>$segment]]];
        }
        $steps = [];
        foreach (self::STEPS as $name) $steps[] = ['name'=>$name, 'filterExpression'=>['funnelEventFilter'=>['eventName'=>$name]]];
        $base = 'https://analyticsdata.googleapis.com/';
        $funnel = $post($base . 'v1alpha/properties/' . $property . ':runFunnelReport', [
            'dateRanges'=>[$range], 'dimensionFilter'=>['andGroup'=>['expressions'=>$conditions]], 'funnel'=>['isOpenFunnel'=>false, 'steps'=>$steps],
            'funnelBreakdown'=>['breakdownDimension'=>['name'=>'deviceCategory']],
        ]);
        if (isset($funnel['funnelTable']['dimensionHeaders'])) {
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
        $names = array_merge($names, self::ACTIVITY, self::OUTCOMES);
        foreach (self::ISSUES as $issue) {
            $names[] = 'checkout_issue_' . $issue;
            $names[] = 'checkout_resumed_' . $issue;
        }
        foreach (array_merge(self::SIGNALS, self::CART_SIGNALS) as $signal) $names[] = 'ux_' . $signal;
        foreach (self::TIMERS as $timer) {
            foreach (['fast','mid','slow'] as $band) $names[] = 'ux_' . $timer . '_' . $band;
        }
        $scope = $conditions;
        $conditions[] = ['orGroup'=>['expressions'=>[
            ['filter'=>['fieldName'=>'eventName', 'inListFilter'=>['values'=>$names]]],
            ['filter'=>['fieldName'=>'eventName', 'stringFilter'=>['matchType'=>'BEGINS_WITH','value'=>'ux_jsd_']]],
        ]]];
        $report = $post($base . 'v1beta/properties/' . $property . ':runReport', [
            'dateRanges'=>[$range], 'dimensions'=>[['name'=>'eventName'], ['name'=>'deviceCategory'], ['name'=>'customEvent:search_empty']],
            'metrics'=>[['name'=>'eventCount']],
            'dimensionFilter'=>['andGroup'=>['expressions'=>$conditions]],
            'limit'=>2000,
        ]);
        if (isset($report['dimensionHeaders']) && ($report['rowCount'] ?? 0) <= count($report['rows'] ?? [])) {
            $out['events'] = [];
            $out['limited'] = $out['limited'] || !empty($report['metadata']['subjectToThresholding'])
                || !empty($report['metadata']['dataLossFromOtherRow']) || !empty($report['metadata']['samplingMetadatas']);
            foreach ($report['rows'] ?? [] as $row) {
                [$name, $device, $empty] = array_pad(array_column($row['dimensionValues'], 'value'), 3, '');
                if (!in_array($device, self::DEVICES, true) || (!in_array($name, $names, true) && !self::script_fault($name))) continue;
                $count = (int) $row['metricValues'][0]['value'];
                $out['events'][$device][$name] = ($out['events'][$device][$name] ?? 0) + $count;
                if ($name === 'view_search_results' && in_array($empty, ['true','false','1','0'], true)) {
                    $bucket = in_array($empty, ['true','1'], true) ? 'empty' : 'found';
                    $out['events'][$device][$bucket] = ($out['events'][$device][$bucket] ?? 0) + $count;
                }
            }
        }
        // No extra API call on storefront requests or periods without a measured issue.
        if (array_sum(array_column($out['events'] ?? [], 'checkout_interrupted')) > 0) {
            $retry = $post($base . 'v1alpha/properties/' . $property . ':runFunnelReport', [
                'dateRanges'=>[$range], 'dimensionFilter'=>['andGroup'=>['expressions'=>$scope]],
                'funnel'=>['isOpenFunnel'=>false, 'steps'=>[
                    ['name'=>'problem', 'filterExpression'=>['funnelEventFilter'=>['eventName'=>'checkout_interrupted']]],
                    ['name'=>'recovered', 'withinDurationFromPriorStep'=>'1800s',
                        'filterExpression'=>['funnelEventFilter'=>['eventName'=>'checkout_recovered']]],
                ]],
                'funnelBreakdown'=>['breakdownDimension'=>['name'=>'deviceCategory']],
            ]);
            if (isset($retry['funnelTable']['dimensionHeaders'])) {
                $out['retries'] = self::retry_users($retry['funnelTable']);
            } else {
                $out['retryUnavailable'] = true;
            }
        }
        if (is_admin()) {
            // Keep partial weeks available during the second request. Never turn
            // an unavailable metric into zero or cache a failed call for 15 minutes.
            $complete = $out['funnel'] !== null && $out['events'] !== null && empty($out['retryUnavailable']);
            set_transient($cacheKey, $out, $complete ? 15 * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS);
        }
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

    /** Bind the refresh to exactly the two weeks and segment shown on screen. */
    private static function refresh_args(): array {
        $segment = $_POST['segment'] ?? '';
        $end = $_POST['end'] ?? '';
        $week = $_POST['week'] ?? '';
        $nonce = $_POST['lca_ga_nonce'] ?? '';
        if (!current_user_can('manage_options') || !in_array($segment, self::SEGMENTS, true)
            || !is_string($end) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $end)
            || !in_array($week, ['0','1'], true) || !is_string($nonce)
            || !wp_verify_nonce($nonce, 'lca_checkout_ga:' . $segment . ':' . $end)
            || self::periods($end)[0]['endDate'] !== $end) {
            wp_die(esc_html__('Access denied.', 'lavka-customer-analytics'), '', ['response'=>403]);
        }
        return [self::periods($end), $segment, (int) $week];
    }

    /** At most one remote week per request. Concurrent tabs never queue PHP workers. */
    private static function admin_ga(array $ranges, string $segment, ?int $week): array {
        global $wpdb;
        $report = $pending = [];
        foreach ($ranges as $i=>$range) {
            if ($i === $week) {
                // Claim before reading even the transient to avoid a stale negative cache hit.
                $lock = 'lca_ga_' . md5($wpdb->prefix . ':' . $segment . ':' . $range['endDate']);
                if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) {
                    wp_die(esc_html__('This report is already loading. Try again shortly.', 'lavka-customer-analytics'), '', ['response'=>409]);
                }
                try {
                    $ga = self::ga($range, $segment);
                } finally {
                    $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
                }
            } else {
                $ga = self::ga($range, $segment, true);
            }
            if ($ga === null) $pending[] = $i;
            $report[] = ['range'=>$range, 'segment'=>$segment, 'pending'=>$ga === null] + ($ga ?? self::NO_GA);
        }
        return [$report, $pending];
    }

    public static function ajax_ga(): void {
        [$ranges, $segment, $week] = self::refresh_args();
        [$report, $pending] = self::admin_ga($ranges, $segment, $week);
        $gaOnly = true;
        ob_start();
        include __DIR__ . '/checkout-report-view.php';
        wp_send_json_success(['html'=>ob_get_clean(), 'next'=>$pending[0] ?? null]);
    }

    public static function screen(): void {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.', 'lavka-customer-analytics'));
        if (isset($_POST['lca_ga_nonce'])) {
            // Explicit one-week fallback when the admin browser cannot run JavaScript.
            [$ranges, $segment, $week] = self::refresh_args();
        } else {
            $end = isset($_GET['end']) && is_string($_GET['end']) ? sanitize_text_field(wp_unslash($_GET['end'])) : '';
            $ranges = self::periods($end);
            $segment = in_array($_GET['segment'] ?? '', self::SEGMENTS, true) ? $_GET['segment'] : 'all';
            $week = null;
        }
        [$report, $pending] = self::admin_ga($ranges, $segment, $week);
        foreach ($ranges as $i=>$range) $report[$i]['orders'] = self::orders($range, $segment);
        if ($pending) {
            wp_enqueue_script('lca-checkout-report', plugins_url('assets/checkout-report.js', __FILE__), [], Lavka_Customer_Analytics::VERSION, true);
        }
        include __DIR__ . '/checkout-report-view.php';
    }
}
