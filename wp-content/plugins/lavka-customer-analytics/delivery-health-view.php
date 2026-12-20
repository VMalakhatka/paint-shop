<?php
/** Local only. Rendered once alongside Woo figures, never inside the GA4 fragment. */
defined('ABSPATH') || exit;
if (!current_user_can('manage_options')) return;
$today = wp_date('Y-m-d');
$windows = [[$today, Lavka_Delivery_Health::summary(['startDate'=>$today,'endDate'=>$today])]];
foreach ($report as $week) {
    $dates = $week['range'];
    $windows[] = [$dates['startDate'] . ' – ' . $dates['endDate'], Lavka_Delivery_Health::summary($dates)];
}
$latest = $report[0]['orders'] ?? [];
$marked = array_sum($latest['segments'] ?? []);
$alerts = [];
if (!Lavka_Customer_Analytics::enabled()) $alerts[] = __('Store analytics is disabled.', 'lavka-customer-analytics');
if (!Lavka_Delivery_Health::ready() || !Lavka_Shopper_Issues::delivery_ready()) {
    $alerts[] = __('Delivery counters or journal retries are not ready. Check the database upgrade.', 'lavka-customer-analytics');
}
if (!empty($latest['total_created']) && !$marked) {
    $alerts[] = __('No consent marks on orders in the selected week. Check the consent panel and cookies. This does not prove refusal.', 'lavka-customer-analytics');
} elseif ($marked > ($latest['with_device'] ?? 0)) {
    $alerts[] = __('Some consented orders lack a device. Check the checkout script and form.', 'lavka-customer-analytics');
}
foreach (array_slice($windows, 0, 2) as [, $stats]) {
    if (!$stats) continue;
    if ($stats['cart_dropped']) $alerts[] = __('Some cart events expired or exceeded the queue limit.', 'lavka-customer-analytics');
    if ($stats['issue_failed'] || $stats['issue_limited']) {
        $alerts[] = __('Check journal write errors and rate limits. A later retry may have succeeded.', 'lavka-customer-analytics');
    }
}
$rows = [
    'cart_queued'=>__('Cart events queued by WooCommerce', 'lavka-customer-analytics'),
    'cart_sent'=>__('Cart events returned on first read', 'lavka-customer-analytics'),
    'cart_dropped'=>__('Cart events dropped at expiry or overflow', 'lavka-customer-analytics'),
    'batch_sent'=>__('Nonempty batches issued with a receipt', 'lavka-customer-analytics'),
    'batch_ack'=>__('Browser receipts returned on a later read', 'lavka-customer-analytics'),
    'batch_retry'=>__('Queue read retries', 'lavka-customer-analytics'),
    'batch_replay'=>__('Batches restored from the session', 'lavka-customer-analytics'),
    'issue_received'=>__('Validated support log attempts', 'lavka-customer-analytics'),
    'issue_stored'=>__('Support log entries saved', 'lavka-customer-analytics'),
    'issue_duplicate'=>__('Duplicate support entries prevented', 'lavka-customer-analytics'),
    'issue_failed'=>__('Support log write errors', 'lavka-customer-analytics'),
    'issue_limited'=>__('Support log attempts rate limited', 'lavka-customer-analytics'),
];
?>
<section id="lca-delivery">
<h2><?php esc_html_e('Supervisor coverage and delivery', 'lavka-customer-analytics'); ?></h2>
<?php foreach (array_unique($alerts) as $alert): ?>
<p><strong><?php echo esc_html($alert); ?></strong></p>
<?php endforeach; ?>
<p><?php esc_html_e('All shoppers. Today and two weeks in store time. A dash means no counters are available. Support entries require separate permission. Only the last 35 days since activation are available. Some weeks may be partial.', 'lavka-customer-analytics'); ?></p>
<div style="overflow-x:auto"><table class="widefat striped" style="min-width:620px">
<thead><tr><th scope="col"><?php esc_html_e('Delivery stage', 'lavka-customer-analytics'); ?></th>
<?php foreach ($windows as [$label]): ?><th scope="col"><?php echo esc_html($label); ?></th><?php endforeach; ?>
</tr></thead><tbody>
<?php foreach ($rows as $metric=>$label): ?>
<tr><th scope="row"><?php echo esc_html($label); ?></th>
<?php foreach ($windows as [, $stats]): ?><td><?php echo esc_html((string) ($stats[$metric] ?? '—')); ?></td><?php endforeach; ?>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<p><?php esc_html_e('A batch may contain several events. Closing the tab may prevent a receipt. A receipt shows that the browser read the response. Check GA4 separately for recorded events.', 'lavka-customer-analytics'); ?></p>
</section>
