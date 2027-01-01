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
$health_ready = Lavka_Delivery_Health::ready();
if (!$health_ready || !Lavka_Shopper_Issues::delivery_ready()) {
    $alerts[] = __('Delivery counters or journal retries are not ready. Check the database upgrade.', 'lavka-customer-analytics');
}
if ($health_ready && !Lavka_Observation_Receipts::ready()) {
    $alerts[] = __('Only the first delivery attempt counts for consent, checkout views and search results. Check the database upgrade to enable retries.', 'lavka-customer-analytics');
}
if (!empty($latest['total_created']) && !$marked) {
    $alerts[] = __('No consent marks on orders in the selected week. Check the consent panel and cookies. This does not prove refusal.', 'lavka-customer-analytics');
} elseif ($marked > ($latest['with_device'] ?? 0)) {
    $alerts[] = __('Some consented orders lack a device. Check the checkout script and form.', 'lavka-customer-analytics');
}
foreach (array_slice($windows, 0, 2) as [, $stats]) {
    if (!$stats) continue;
    if (!empty($stats['form_missing'])) {
        $alerts[] = __('A permitted checkout had no tag status. Check the storefront script and checkout form.', 'lavka-customer-analytics');
    }
    if (!empty($stats['form_error'])) {
        $alerts[] = __('The browser reported a Google tag load error. Check network and script restrictions.', 'lavka-customer-analytics');
    }
    if (!empty($stats['checkout_incomplete'])) {
        $alerts[] = __('Some checkout attempts have no recorded outcome. Check WooCommerce orders and server logs before retrying.', 'lavka-customer-analytics');
    }
    if (!empty($stats['cod_incomplete'])) {
        $alerts[] = __('Some accepted cash on delivery requests have no recorded success response. Check WooCommerce and FOLIO before creating another order.', 'lavka-customer-analytics');
    }
    if (!empty($stats['cart_dropped'])) $alerts[] = __('Some cart events expired or exceeded the queue limit.', 'lavka-customer-analytics');
    if (!empty($stats['issue_failed']) || !empty($stats['issue_limited'])) {
        $alerts[] = __('Check journal write errors and rate limits. A later retry may have succeeded.', 'lavka-customer-analytics');
    }
}
$render_health = static function (string $heading, array $rows, ?array $series = null) use ($windows): void {
    $windows = $series ?? $windows;
?>
<div style="overflow-x:auto"><table class="widefat striped" style="min-width:620px">
<thead><tr><th scope="col"><?php echo esc_html($heading); ?></th>
<?php foreach ($windows as [$label]): ?><th scope="col"><?php echo esc_html($label); ?></th><?php endforeach; ?>
</tr></thead><tbody>
<?php foreach ($rows as $metric=>$label): ?>
<tr><th scope="row"><?php echo esc_html($label); ?></th>
<?php foreach ($windows as [, $stats]): ?><td><?php echo esc_html((string) ($stats[$metric] ?? '—')); ?></td><?php endforeach; ?>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php
};
$checkout_rows = [
    'checkout_attempt'=>__('Attempts started in WooCommerce', 'lavka-customer-analytics'),
    'checkout_success'=>__('Success responses prepared with a redirect', 'lavka-customer-analytics'),
    'checkout_failed'=>__('WooCommerce reported an error', 'lavka-customer-analytics'),
    'checkout_validation'=>__('Of these, cart or form validation errors', 'lavka-customer-analytics'),
    'checkout_incomplete'=>__('No outcome recorded', 'lavka-customer-analytics'),
];
$rows = [
    'form_observed'=>__('Submitted forms with updated analytics consent', 'lavka-customer-analytics'),
    'form_ready'=>__('Tag loaded at submission', 'lavka-customer-analytics'),
    'form_wait'=>__('Tag still pending at submission', 'lavka-customer-analytics'),
    'form_error'=>__('Tag failed to load', 'lavka-customer-analytics'),
    'form_missing'=>__('Form did not report tag status', 'lavka-customer-analytics'),
    'grant_saved'=>__('New or updated analytics permissions saved', 'lavka-customer-analytics'),
    'checkout_open'=>__('Checkout forms opened with updated permission', 'lavka-customer-analytics'),
    'order_tag_ready'=>__('Checkout attempts with the Google tag loaded', 'lavka-customer-analytics'),
    'order_tag_wait'=>__('Checkout attempts before the Google tag loaded', 'lavka-customer-analytics'),
    'order_prepared'=>__('Purchase payloads prepared by WooCommerce', 'lavka-customer-analytics'),
    'order_accepted'=>__('Purchase payloads released after successful checkout', 'lavka-customer-analytics'),
    'cart_queued'=>__('Cart events queued by WooCommerce', 'lavka-customer-analytics'),
    'cart_sent'=>__('Cart events returned on first read', 'lavka-customer-analytics'),
    'cart_dropped'=>__('Cart events dropped at expiry or overflow', 'lavka-customer-analytics'),
    'batch_sent'=>__('Nonempty batches issued with a receipt', 'lavka-customer-analytics'),
    'batch_ack'=>__('Browser receipts returned on a later read', 'lavka-customer-analytics'),
    'batch_retry'=>__('Queue read retries', 'lavka-customer-analytics'),
    'batch_replay'=>__('Batches restored from the session', 'lavka-customer-analytics'),
    'observation_retry'=>__('Retries that recovered permissions, page checks, checkout views or search results', 'lavka-customer-analytics'),
    'issue_received'=>__('Validated support log attempts', 'lavka-customer-analytics'),
    'issue_stored'=>__('Support log entries saved', 'lavka-customer-analytics'),
    'issue_duplicate'=>__('Duplicate support entries prevented', 'lavka-customer-analytics'),
    'issue_failed'=>__('Support log write errors', 'lavka-customer-analytics'),
    'issue_limited'=>__('Support log attempts rate limited', 'lavka-customer-analytics'),
];
?>
<section id="lca-delivery">
<h2><?php esc_html_e('Supervisor coverage and delivery', 'lavka-customer-analytics'); ?></h2>
<p><strong><?php esc_html_e('A dash (—) means there are too few observations to assess this metric. Zero means the operation was observed and this outcome was not recorded.', 'lavka-customer-analytics'); ?></strong></p>
<?php foreach (array_unique($alerts) as $alert): ?>
<p><strong><?php echo esc_html($alert); ?></strong></p>
<?php endforeach; ?>
<p><?php esc_html_e('All shoppers. Today and two weeks in store time. Support entries require separate permission. Only the last 35 days since activation are available. Some weeks may be partial.', 'lavka-customer-analytics'); ?></p>
<h3><?php esc_html_e('My Account registration', 'lavka-customer-analytics'); ?></h3>
<p><?php esc_html_e('Each form submission checked by the guard counts separately. A prompt is only a precaution. Accounts created at checkout are excluded.', 'lavka-customer-analytics'); ?></p>
<?php $render_health(__('Registration outcome', 'lavka-customer-analytics'), [
    'reg_attempt'=>__('Submissions checked', 'lavka-customer-analytics'),
    'reg_created'=>__('Accounts created', 'lavka-customer-analytics'),
    'reg_recovered'=>__('Of these, created after a confirmation prompt', 'lavka-customer-analytics'),
    'reg_prompt'=>__('Prompts to submit again', 'lavka-customer-analytics'),
    'reg_trap'=>__('Hidden field filled in', 'lavka-customer-analytics'),
    'reg_form'=>__('Missing, invalid or expired form marker', 'lavka-customer-analytics'),
    'reg_quick'=>__('Fast submission with an unusual email pattern', 'lavka-customer-analytics'),
    'reg_burst'=>__('Fast submission during a registration spike', 'lavka-customer-analytics'),
    'reg_unconfirmed'=>__('Forwarded to WooCommerce without a recorded creation', 'lavka-customer-analytics'),
]); ?>
<h3><?php esc_html_e('Classic checkout attempts by all shoppers', 'lavka-customer-analytics'); ?></h3>
<p><?php esc_html_e('The server counts each checkout submission it processes, including repeat attempts, regardless of analytics consent. The totals exclude cart recalculations and contain no personal data.', 'lavka-customer-analytics'); ?></p>
<?php $render_health(__('Checkout outcome', 'lavka-customer-analytics'), $checkout_rows); ?>
<p><?php esc_html_e('A dash means no attempts were recorded. Zero means none of the attempts had that outcome. A redirect does not confirm payment or that the shopper saw the next page. See verified card payments below.', 'lavka-customer-analytics'); ?></p>
<h3><?php esc_html_e('Events with consent', 'lavka-customer-analytics'); ?></h3>
<p><?php esc_html_e('Each eligible submission has one tag status, including forms that fail validation. Other attempts may lack permission or use an older version. A loaded tag does not prove that GA4 received an event.', 'lavka-customer-analytics'); ?></p>
<?php $render_health(__('Delivery stage', 'lavka-customer-analytics'), $rows); ?>
<p><?php esc_html_e('A batch may contain several events. Closing the tab may prevent a receipt. A receipt shows that the browser read the response. Check GA4 separately for recorded events.', 'lavka-customer-analytics'); ?></p>
<p><?php esc_html_e('Only positive choices are counted. The form and tag checks require updated permission. A loaded tag does not confirm delivery to GA4. Attempts can repeat. A dash means no observation.', 'lavka-customer-analytics'); ?></p>
<?php
$cod_rows = [
    'cod_accepted'=>__('Requests accepted by WooCommerce and FOLIO', 'lavka-customer-analytics'),
    'cod_success'=>__('Success responses prepared with a redirect', 'lavka-customer-analytics'),
    'cod_incomplete'=>__('No success response recorded after acceptance', 'lavka-customer-analytics'),
    'cod_replay'=>__('Repeat requests served with the existing result', 'lavka-customer-analytics'),
    'cod_busy'=>__('Requests blocked while busy or awaiting a result', 'lavka-customer-analytics'),
];
?>
<h3><?php esc_html_e('Cash on delivery checkout', 'lavka-customer-analytics'); ?></h3>
<p><?php esc_html_e('These local server totals cover all groups regardless of analytics consent. Several rows can refer to the same request. Success means the server prepared a redirect. Payment and display in the browser remain unconfirmed.', 'lavka-customer-analytics'); ?></p>
<?php $render_health(__('Server outcome', 'lavka-customer-analytics'), $cod_rows); ?>
<?php require __DIR__ . '/integrity-view.php'; ?>
<?php if (class_exists('PSU_Search_Intent')):
    $topics = [];
    foreach (PSU_Search_Intent::labels() as $key=>$name) {
        $code = 'miss_' . $key;
        foreach ($windows as [, $stats]) {
            if (!empty($stats[$code])) { $topics[$code] = $name; break; }
        }
    }
    // Rank by the selected week. Today may overlap that week.
    uksort($topics, static fn($a,$b) => ($windows[1][1][$b] ?? 0) <=> ($windows[1][1][$a] ?? 0));
    $search_rows = [
        'search_found'=>__('With results', 'lavka-customer-analytics'),
        'miss_filtered'=>__('No results within filters or a category', 'lavka-customer-analytics'),
    ] + $topics;
?>
<h3><?php esc_html_e('Search results and unmet demand', 'lavka-customer-analytics'); ?></h3>
<p><?php esc_html_e('First results pages with updated permission. Empty searches without filters are grouped by topic below. Similar products do not count as matches. Search text is not stored in this report.', 'lavka-customer-analytics'); ?></p>
<?php $render_health(__('Search outcome or missing topic', 'lavka-customer-analytics'), $search_rows); ?>
<?php endif; ?>
</section>
