<?php
/** Aggregate outcomes only. Run over WP-CLI eval-file. No response bodies or customer rows. */
if (!defined('WP_CLI') || !WP_CLI) exit(1);
if (count($args) < 2 || count($args) > 3 || (isset($args[2]) && $args[2] !== 'ga')) {
    WP_CLI::error('Expected deployment start and end in UTC and optional ga.');
}
$bounds = [];
foreach (array_slice($args, 0, 2) as $iso) {
    $time = strtotime($iso);
    if (!$time || gmdate('Y-m-d\TH:i:s\Z', $time) !== $iso) WP_CLI::error('Expected YYYY-MM-DDTHH:MM:SSZ');
    $bounds[] = $time;
}
[$start, $end] = $bounds;
$now = time();
if ($now <= $end || $end < $start || $end - $start >= DAY_IN_SECONDS) WP_CLI::error('Check timestamps.');
$windows = ['before'=>[$start-DAY_IN_SECONDS, $start], 'day1'=>[$end, min($now, $end+DAY_IN_SECONDS)]];
if ($now > $end+DAY_IN_SECONDS) $windows['day2'] = [$end+DAY_IN_SECONDS, min($now, $end+2*DAY_IN_SECONDS)];

function storefront_window_woo(int $a, int $b): array {
    $statuses = array_unique(array_merge(array_keys(wc_get_order_statuses()), ['wc-pc-draft']));
    $result = ['created'=>0, 'analytics_consent'=>0, 'wayforpay'=>0, 'verified'=>class_exists('Lavka_Order_Events')
        && function_exists('pc_folio_order_has_verified_wayforpay_payment') ? 0 : null];
    $page = 1;
    do {
        $orders = wc_get_orders(['type'=>'shop_order', 'status'=>$statuses, 'limit'=>50, 'paged'=>$page++,
            'date_created'=>$a.'...'.($b-1), 'orderby'=>'ID', 'order'=>'ASC']);
        foreach ($orders as $order) {
            if ($order->get_created_via() !== 'checkout' || $order->get_meta('_folio_parent_order_id')
                || $order->get_meta('_folio_split_from_order_id')) continue;
            $result['created']++;
            if ($order->get_meta('_lca_consent') === 'granted') $result['analytics_consent']++;
            if ($order->get_payment_method() !== 'wayforpay') continue;
            $result['wayforpay']++;
            if ($result['verified'] !== null && Lavka_Order_Events::paid_cents($order) > 0) $result['verified']++;
        }
    } while (count($orders) === 50);
    return $result;
}

function storefront_window_issues(int $a, int $b, int $now): ?array {
    if (!class_exists('Lavka_Shopper_Issues') || !Lavka_Shopper_Issues::ready()
        || !class_exists('Lavka_Checkout_Report') || $a < $now-14*DAY_IN_SECONDS) return null;
    global $wpdb;
    $table = $wpdb->prefix.'lca_issues';
    $codes = "'" . implode("','", Lavka_Checkout_Report::ISSUES) . "'";
    $query = "SELECT COUNT(*) AS affected, SUM(messages) AS messages, SUM(placed) AS recovered,
        SUM(placed=0 AND latest>%d) AS waiting, SUM(placed=0 AND latest<=%d) AS unmatched
        FROM (SELECT x.*, EXISTS(SELECT 1 FROM $table o WHERE o.flow_key=x.flow_key
            AND o.code='order' AND o.order_id>0 AND o.occurred BETWEEN x.earliest-15 AND x.latest+1800) AS placed
        FROM (SELECT flow_key, COUNT(*) AS messages, MIN(occurred) AS earliest, MAX(occurred) AS latest
            FROM $table WHERE occurred>=%d AND occurred<%d AND code IN ($codes) GROUP BY flow_key) x) flows";
    $row = $wpdb->get_row($wpdb->prepare($query, $now-1800, $now-1800, $a, $b), ARRAY_A);
    return $wpdb->last_error || !is_array($row) ? null : array_map('intval', $row);
}

// Only the selected stream. Group by minute internally and never request URLs or user dimensions.
function storefront_window_ga(array $windows, bool $load): ?array {
    $config = (array) get_option('rank_math_google_analytic_options', []);
    $property = (string) ($config['property_id'] ?? '');
    $stream = (string) ($config['stream_id'] ?? $config['view_id'] ?? '');
    if (!ctype_digit($property) || !ctype_digit($stream) || !class_exists('RankMath\\Google\\Api')) return null;
    $names = $load ? ['ux_load_fast','ux_load_mid','ux_load_slow']
        : ['add_to_cart','begin_checkout','purchase','checkout_interrupted','checkout_recovered'];
    $filters = [
        ['filter'=>['fieldName'=>'streamId','stringFilter'=>['matchType'=>'EXACT','value'=>$stream]]],
        ['filter'=>['fieldName'=>'eventName','inListFilter'=>['values'=>$names]]],
    ];
    if ($load) $filters[] = ['filter'=>['fieldName'=>'pagePath','stringFilter'=>['matchType'=>'BEGINS_WITH','value'=>'/category/']]];
    $api = \RankMath\Google\Api::get();
    $report = $api->http_post('https://analyticsdata.googleapis.com/v1beta/properties/'.$property.':runReport', [
        'dateRanges'=>[['startDate'=>gmdate('Y-m-d', $windows['before'][0]-DAY_IN_SECONDS),
            'endDate'=>gmdate('Y-m-d', max(array_column($windows, 1))+DAY_IN_SECONDS)]],
        'dimensions'=>[['name'=>'dateHourMinute'],['name'=>'eventName']], 'metrics'=>[['name'=>'eventCount']],
        'dimensionFilter'=>['andGroup'=>['expressions'=>$filters]], 'limit'=>20000,
    ]);
    if (!$api->is_success() || empty($report['dimensionHeaders']) || empty($report['metadata']['timeZone'])
        || ($report['rowCount'] ?? 0) > count($report['rows'] ?? [])) return null;
    $meta = $report['metadata'];
    $zone = new DateTimeZone($meta['timeZone']);
    $out = ['limited'=>!empty($meta['subjectToThresholding']) || !empty($meta['dataLossFromOtherRow'])
        || !empty($meta['samplingMetadatas']), 'totals'=>array_fill_keys(array_keys($windows), array_fill_keys($names, 0))];
    foreach ($report['rows'] ?? [] as $row) {
        [$minute, $name] = array_column($row['dimensionValues'], 'value');
        $dt = DateTimeImmutable::createFromFormat('!YmdHi', $minute, $zone);
        if (!$dt || !in_array($name, $names, true)) continue;
        $ts = $dt->getTimestamp();
        foreach ($windows as $label => [$a, $b]) {
            if ($a <= $ts && $ts+60 <= $b) $out['totals'][$label][$name] += (int)$row['metricValues'][0]['value'];
        }
    }
    return $out;
}

$result = [];
foreach ($windows as $label => [$a, $b]) {
    $result[$label] = ['seconds'=>$b-$a,'woo'=>function_exists('wc_get_orders') ? storefront_window_woo($a, $b) : null,
        'issues'=>storefront_window_issues($a, $b, $now)];
}
if (isset($args[2])) {
    foreach (['ga_events'=>false, 'ga_category_load'=>true] as $key=>$load) {
        try {
            $result[$key] = storefront_window_ga($windows, $load);
        } catch (Throwable $e) {
            $result[$key] = null;
        }
    }
}
echo wp_json_encode($result), "\n";
