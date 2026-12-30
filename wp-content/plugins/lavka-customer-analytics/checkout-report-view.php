<?php
/** Included by the restricted admin screen, or the offline aggregate report renderer. */
defined('ABSPATH') || exit;
$segments = [
    'all'=>__('All shoppers', 'lavka-customer-analytics'),
    'retail'=>__('Retail and guests', 'lavka-customer-analytics'),
    'wholesale'=>__('Wholesale, partners and schools', 'lavka-customer-analytics'),
];
$segment = $report[0]['segment'] ?? 'all';
$kinds = [
    'guest'=>__('Guest', 'lavka-customer-analytics'),
    'member'=>__('Registered retail shopper', 'lavka-customer-analytics'),
    'partner'=>__('Partner', 'lavka-customer-analytics'),
    'opt'=>__('Wholesale', 'lavka-customer-analytics'),
    'opt_osn'=>__('Main wholesale', 'lavka-customer-analytics'),
    'schule'=>__('School', 'lavka-customer-analytics'),
    'other'=>__('Other or multiple roles', 'lavka-customer-analytics'),
];
$signalLabels = [
    'js_item'=>__('JS errors on product pages', 'lavka-customer-analytics'),
    'js_catalog'=>__('JS errors in catalog or search', 'lavka-customer-analytics'),
    'js_cart'=>__('JS errors in cart', 'lavka-customer-analytics'),
    'js_checkout'=>__('JS errors at checkout', 'lavka-customer-analytics'),
    'js_other'=>__('JS errors on other pages', 'lavka-customer-analytics'),
    'cart_failed'=>__('Cart request error (including recovered requests)', 'lavka-customer-analytics'),
    'review_failed'=>__('Checkout recalculation failed', 'lavka-customer-analytics'),
    'empty_filtered'=>__('Empty search with filters', 'lavka-customer-analytics'),
    'empty_plain'=>__('Empty search without filters', 'lavka-customer-analytics'),
    'search_recovered'=>__('Search found products after an empty result', 'lavka-customer-analytics'),
    'repeat_add'=>__('Repeated add click', 'lavka-customer-analytics'),
    'repeat_checkout'=>__('Repeated submit click', 'lavka-customer-analytics'),
    'repeat_search'=>__('Repeated search click', 'lavka-customer-analytics'),
    'quiet_add'=>__('No response observed after add click', 'lavka-customer-analytics'),
    'quiet_checkout'=>__('No response observed after submit click', 'lavka-customer-analytics'),
    'quiet_search'=>__('No response observed after search click', 'lavka-customer-analytics'),
    'blocked_checkout'=>__('Order button pressed while updating the total', 'lavka-customer-analytics'),
    'search_wait'=>__('Search still loading after three seconds', 'lavka-customer-analytics'),
];
$cartLabels = [
    'cart_watch'=>__('Pages with a quantity update request', 'lavka-customer-analytics'),
    'cart_retry'=>__('Temporary error · automatic retry started', 'lavka-customer-analytics'),
    'cart_auto'=>__('Automatic retry succeeded', 'lavka-customer-analytics'),
    'cart_unconfirmed'=>__('Update unconfirmed · manual retry offered', 'lavka-customer-analytics'),
    'cart_manual'=>__('Manual retry succeeded', 'lavka-customer-analytics'),
    'cart_reload'=>__('Update stopped · reload required', 'lavka-customer-analytics'),
];
$timerLabels = [
    'load'=>__('Page load · <2 / 2–<4 / ≥4 s', 'lavka-customer-analytics'),
    'cart'=>__('Cart update · <1 / 1–<3 / ≥3 s', 'lavka-customer-analytics'),
    'review'=>__('Checkout update · <1 / 1–<3 / ≥3 s', 'lavka-customer-analytics'),
    'item_add'=>__('Product → add · <1 / 1–<5 / ≥5 min', 'lavka-customer-analytics'),
    'add_checkout'=>__('Add → checkout · <1 / 1–<5 / ≥5 min', 'lavka-customer-analytics'),
    'checkout_done'=>__('Checkout → accepted · <1 / 1–<5 / ≥5 min', 'lavka-customer-analytics'),
];
$devices = [
    'desktop'=>__('Computer', 'lavka-customer-analytics'),
    'mobile'=>__('Phone', 'lavka-customer-analytics'),
    'tablet'=>__('Tablet', 'lavka-customer-analytics'),
];
$activityLabels = [
    'view_item_list'=>__('Product list impressions (batches)', 'lavka-customer-analytics'),
    'select_item'=>__('Product clicks', 'lavka-customer-analytics'),
    'view_item'=>__('Product page views', 'lavka-customer-analytics'),
    'view_search_results'=>__('Search result views', 'lavka-customer-analytics'),
    'catalog_filter'=>__('Filtered or sorted catalog views', 'lavka-customer-analytics'),
    'add_to_cart'=>__('Additions to cart', 'lavka-customer-analytics'),
    'remove_from_cart'=>__('Removals from cart', 'lavka-customer-analytics'),
    'view_cart'=>__('Cart views', 'lavka-customer-analytics'),
    'begin_checkout'=>__('Checkout starts', 'lavka-customer-analytics'),
    'purchase'=>__('Orders placed in GA4 (purchase)', 'lavka-customer-analytics'),
    'payment_confirmed'=>__('Payments observed in GA4 (payment_confirmed)', 'lavka-customer-analytics'),
];
$stages = [
    'view_item'=>__('Viewed a product', 'lavka-customer-analytics'),
    'add_to_cart'=>__('Added to cart', 'lavka-customer-analytics'),
    'begin_checkout'=>__('Began checkout', 'lavka-customer-analytics'),
    'purchase'=>__('Purchase observed by GA4', 'lavka-customer-analytics'),
];
$issues = Lavka_Checkout_Report::issue_labels();
$headers = [];
foreach ($report as $period) {
    foreach ($devices as $device=>$name) $headers[] = $name . ' · ' . $period['range']['startDate'] . ' – ' . $period['range']['endDate'];
}
$table = static function (string $title, string $note, array $rows) use ($headers): void {
    echo '<h2>' . esc_html($title) . '</h2><p>' . esc_html($note) . '</p><div style="overflow-x:auto"><table class="widefat striped" style="min-width:850px"><thead><tr><th scope="col">' . esc_html__('Metric', 'lavka-customer-analytics') . '</th>';
    foreach ($headers as $heading) echo '<th scope="col">' . esc_html($heading) . '</th>';
    echo '</tr></thead><tbody>';
    foreach ($rows as $name=>$cells) {
        echo '<tr><th scope="row">' . esc_html($name) . '</th>';
        foreach ($cells as $cell) echo '<td>' . esc_html((string) $cell) . '</td>';
        echo '</tr>';
    }
    echo '</tbody></table></div>';
};
$ratio = static function (int $a, int $b): string {
    return $b > 0 ? $a . ' (' . number_format_i18n(100 * $a / $b, 1) . '%)' : (string) $a;
};
$retryUsers = $cartOutcomes = $signals = $timings = $activity = $funnel = $diagnostics = $recovery = $orders = [];
foreach ($report as $period) {
    foreach ($devices as $device=>$unused) {
        // Never fill missing GA4 rows with zero when Google reports suppression
        // or sampling. Keep every positive count even when its baseline is absent.
        $complete = empty($period['limited']);
        $observed = static fn(int $value, bool $covered) => ($value > 0 || ($complete && $covered)) ? $value : '—';
        $previous = 0;
        foreach ($stages as $key=>$label) {
            $count = $period['funnel'][$device][$key] ?? 0;
            $funnel[$label][] = $count || ($complete && $previous) ? $ratio($count, $previous) : '—';
            $previous = $count;
        }
        $events = $period['events'][$device] ?? [];
        $catalog = !empty($events['view_item_list']) || !empty($events['view_search_results']) || !empty($events['catalog_filter']);
        $cart = !empty($events['view_cart']) || !empty($events['add_to_cart']);
        foreach ($activityLabels as $key=>$label) {
            $covered = match ($key) {
                'view_item_list', 'view_search_results', 'catalog_filter' => $catalog,
                'select_item' => !empty($events['view_item_list']),
                'view_item' => !empty($events['select_item']),
                'add_to_cart' => $catalog || !empty($events['view_item']),
                'view_cart', 'remove_from_cart', 'begin_checkout' => $cart,
                'purchase' => !empty($events['begin_checkout']) || !empty($events['checkout_accepted']),
                'payment_confirmed' => !empty($events['checkout_card_continue']),
                default => false,
            };
            $activity[$label][] = $observed($events[$key] ?? 0, $covered);
        }
        $searches = ($events['empty'] ?? 0) + ($events['found'] ?? 0);
        $empty = $events['empty'] ?? 0;
        $activity[__('Empty searches / searches with a known outcome', 'lavka-customer-analytics')][] = $searches && ($empty || $complete) ? $empty . ' / ' . $searches . ' (' . number_format_i18n(100 * $empty / $searches, 1) . '%)' : '—';
        $timed = [];
        foreach ($timerLabels as $key=>$label) {
            $values = [];
            foreach (['fast','mid','slow'] as $band) $values[] = $events['ux_' . $key . '_' . $band] ?? 0;
            $timed[$key] = array_sum($values) > 0;
            $timings[$label][] = $timed[$key] ? implode(' / ', array_map(static fn($v) => $observed($v, true), $values)) : '—';
        }
        // Basic consent and a page load cannot establish that the extended
        // diagnostics ran on a particular page or observed a recalculation.
        $detailed = !empty($events['checkout_diag_v2']);
        $measured = !empty($events['checkout_diag_ready']);
        $submitted = !empty($events['checkout_submit']);
        $cartWatch = !empty($events['ux_cart_watch']);
        $review = $timed['review'] || !empty($events['ux_review_failed']);
        $emptySearch = !empty($events['ux_empty_filtered']) || !empty($events['ux_empty_plain']);
        foreach ($signalLabels as $key=>$label) {
            $covered = match ($key) {
                'cart_failed' => $cartWatch || $timed['cart'],
                'review_failed' => $review,
                'js_cart' => $cartWatch,
                'js_checkout', 'blocked_checkout' => $detailed,
                'repeat_checkout', 'quiet_checkout' => $detailed && $submitted,
                'js_item', 'repeat_add', 'quiet_add' => $timed['item_add'],
                'js_catalog', 'repeat_search', 'quiet_search', 'search_wait' => $emptySearch || !empty($events['ux_search_recovered']),
                'empty_filtered', 'empty_plain', 'search_recovered' => $emptySearch,
                default => false,
            };
            $signals[$label][] = $observed($events['ux_' . $key] ?? 0, $covered);
        }
        foreach ($cartLabels as $key=>$label) {
            $covered = match ($key) {
                'cart_auto' => !empty($events['ux_cart_retry']),
                'cart_manual' => !empty($events['ux_cart_unconfirmed']),
                default => $cartWatch,
            };
            $cartOutcomes[$label][] = $observed($events['ux_' . $key] ?? 0, $covered);
        }
        $counts = $period['retries'][$device] ?? null;
        $retryUsers[__('GA4 users with a problem', 'lavka-customer-analytics')][] = $counts['users'] ?? '—';
        $retryUsers[__('Order accepted within 30 minutes', 'lavka-customer-analytics')][] = $counts ? $ratio($counts['completed'], $counts['users']) : '—';
        $retryUsers[__('No acceptance observed within 30 minutes', 'lavka-customer-analytics')][] = $counts ? $ratio($counts['missing'], $counts['users']) : '—';
        foreach ([
            'checkout_diag_ready'=>__('Checkout page with detailed diagnostics', 'lavka-customer-analytics'),
            'checkout_submit'=>__('Submit attempts', 'lavka-customer-analytics'),
            'checkout_error'=>__('WooCommerce error responses', 'lavka-customer-analytics'),
            'checkout_terms_checked'=>__('Terms checked after a prompt', 'lavka-customer-analytics'),
            'checkout_accepted'=>__('Order accepted in browser', 'lavka-customer-analytics'),
            'checkout_card_continue'=>__('Card payment redirect offered', 'lavka-customer-analytics'),
        ] as $key=>$label) {
            $covered = match ($key) {
                'checkout_submit' => $measured,
                'checkout_error', 'checkout_accepted' => $submitted,
                'checkout_terms_checked' => !empty($events['checkout_issue_terms']),
                'checkout_card_continue' => !empty($events['checkout_accepted']),
                default => false,
            };
            $diagnostics[$label][] = $observed($events[$key] ?? 0, $covered);
        }
        foreach ([
            'checkout_diag_v2'=>__('Checkout diagnostics with retry tracking', 'lavka-customer-analytics'),
            'checkout_retry'=>__('Submissions after a problem', 'lavka-customer-analytics'),
            'checkout_recovered'=>__('Orders accepted after a problem', 'lavka-customer-analytics'),
            'checkout_review_fixed'=>__('Total updated after a failed recalculation', 'lavka-customer-analytics'),
        ] as $key=>$label) {
            $covered = $key === 'checkout_review_fixed'
                ? !empty($events['checkout_issue_review']) : !empty($events['checkout_interrupted']);
            $diagnostics[$label][] = $observed($events[$key] ?? 0, $covered && $detailed);
        }
        foreach ($issues as $code=>$label) {
            $seen = $events['checkout_issue_' . $code] ?? 0;
            $continued = $events['checkout_resumed_' . $code] ?? 0;
            $covered = match ($code) {
                'review' => $review,
                'directory' => $measured,
                default => $submitted && ($detailed || ($measured && in_array($code, Lavka_Checkout_Report::ORIGINAL_ISSUES, true))),
            };
            $recovery[$label][] = ($complete && $covered) || $seen || $continued
                ? $observed($seen, $covered) . ' / ' . $observed($continued, (bool) $seen) : '—';
        }
        if (!empty($gaOnly)) continue;
        $woo = $period['orders'][$device] ?? [];
        $orders[__('Orders created', 'lavka-customer-analytics')][] = $woo['created'] ?? '—';
        $orders[__('Orders with status Failed', 'lavka-customer-analytics')][] = $woo['failed'] ?? '—';
        $orders[__('Orders with status Cancelled', 'lavka-customer-analytics')][] = $woo['cancelled'] ?? '—';
        $orders[__('WayForPay orders', 'lavka-customer-analytics')][] = $woo['card'] ?? '—';
        $orders[__('Signed WayForPay confirmations', 'lavka-customer-analytics')][] = isset($woo['verified'])
            ? $ratio($woo['verified'], $woo['card'] ?? 0) : '—';
    }
}
if (empty($gaOnly)):
?>
<div class="wrap">
<h1><?php esc_html_e('Shopping by device', 'lavka-customer-analytics'); ?></h1>
<p><strong><?php echo esc_html(__('Customer category', 'lavka-customer-analytics')); ?> · <?php echo esc_html($segments[$segment]); ?></strong></p>
<?php if (empty($snapshot)): ?>
<form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
<input type="hidden" name="page" value="lca-checkout-funnel">
<label><?php echo esc_html(__('Customer category', 'lavka-customer-analytics')); ?>
<select name="segment">
<?php foreach ($segments as $key=>$name): ?>
<option value="<?php echo esc_attr($key); ?>" <?php selected($key, $segment); ?>><?php echo esc_html($name); ?></option>
<?php endforeach; ?>
</select></label>
<label><?php esc_html_e('Compare two weeks ending on', 'lavka-customer-analytics'); ?>
<input type="date" name="end" required max="<?php echo esc_attr((new DateTimeImmutable('yesterday', wp_timezone()))->format('Y-m-d')); ?>" value="<?php echo esc_attr($report[0]['range']['endDate']); ?>"></label>
<button class="button"><?php esc_html_e('Show report', 'lavka-customer-analytics'); ?></button>
</form>
<?php endif; ?>
<?php if (empty($snapshot) && class_exists('Lavka_Delivery_Health')) include __DIR__ . '/delivery-health-view.php'; ?>
<h2><?php echo esc_html(__('All web orders and category coverage', 'lavka-customer-analytics')); ?></h2>
<p><?php echo esc_html(__('This summary always includes all original checkout orders, even unpaid or cancelled ones. Orders without a saved segment stay unclassified.', 'lavka-customer-analytics')); ?></p>
<div style="overflow-x:auto"><table class="widefat striped" style="min-width:1040px">
<thead><tr>
<th scope="col"><?php esc_html_e('Period', 'lavka-customer-analytics'); ?></th>
<th scope="col"><?php esc_html_e('Web orders', 'lavka-customer-analytics'); ?></th>
<th scope="col"><?php esc_html_e('Orders with analytics consent', 'lavka-customer-analytics'); ?></th>
<th scope="col"><?php esc_html_e('No consent recorded', 'lavka-customer-analytics'); ?></th>
<th scope="col"><?php esc_html_e('Consent recorded, device missing', 'lavka-customer-analytics'); ?></th>
<th scope="col"><?php echo esc_html(__('Retail and guests', 'lavka-customer-analytics')); ?></th>
<th scope="col"><?php echo esc_html(__('Wholesale, partners and schools', 'lavka-customer-analytics')); ?></th>
<th scope="col"><?php echo esc_html(__('No category recorded', 'lavka-customer-analytics')); ?></th>
<th scope="col"><?php echo esc_html(__('Category coverage', 'lavka-customer-analytics')); ?></th>
<th scope="col"><?php esc_html_e('With device data', 'lavka-customer-analytics'); ?></th>
</tr></thead><tbody>
<?php foreach ($report as $period):
    $all = $period['orders']['total_created'] ?? null;
    $retail = $period['orders']['segments']['retail'] ?? 0;
    $wholesale = $period['orders']['segments']['wholesale'] ?? 0;
    $known = $retail + $wholesale;
    // Every consented root contributes one segment, including 'unknown', before filtering.
    $consented = isset($period['orders']['segments']) ? array_sum($period['orders']['segments']) : null;
    $devicesKnown = $period['orders']['with_device'] ?? null;
    ?>
    <tr>
    <th scope="row"><?php echo esc_html($period['range']['startDate'] . ' – ' . $period['range']['endDate']); ?></th>
    <td><?php echo esc_html((string) ($all ?? '—')); ?></td>
    <td><?php echo esc_html($all === null || $consented === null ? '—' : $ratio($consented, $all)); ?></td>
    <td><?php echo esc_html($all === null || $consented === null ? '—' : (string) ($all - $consented)); ?></td>
    <td><?php echo esc_html($consented === null || $devicesKnown === null ? '—' : (string) ($consented - $devicesKnown)); ?></td>
    <td><?php echo esc_html((string) $retail); ?></td>
    <td><?php echo esc_html((string) $wholesale); ?></td>
    <td><?php echo esc_html($all === null ? '—' : (string) ($all - $known)); ?></td>
    <td><?php echo esc_html($all === null ? '—' : $ratio($known, $all)); ?></td>
    <td><?php echo esc_html($all !== null && isset($period['orders']['with_device']) ? $ratio($period['orders']['with_device'], $all) : '—'); ?></td>
    </tr>
<?php endforeach; ?>
</tbody></table></div>
<p><?php esc_html_e('A missing consent record does not prove refusal. If consent is recorded but the device is missing, check the checkout form. The customer account is excluded from analytics.', 'lavka-customer-analytics'); ?></p>
<p><?php echo esc_html(__('GA4 groups actions by the role at that moment. WooCommerce uses the category saved at checkout. The same visitor can change groups after signing in.', 'lavka-customer-analytics')); ?></p>
<h3><?php esc_html_e('Web orders and verified card payments', 'lavka-customer-analytics'); ?></h3>
<p><?php esc_html_e('All original web orders by date created, including those without analytics consent. WayForPay confirmations include late approvals and count once per original order. Amounts are before refunds. Bank transfers and cash on delivery are outside the card totals.', 'lavka-customer-analytics'); ?>
<?php esc_html_e('Only the original WooCommerce order counts towards the total. The card confirmation rate uses WayForPay orders as its denominator.', 'lavka-customer-analytics'); ?></p>
<div style="overflow-x:auto"><table class="widefat striped" style="min-width:740px">
<thead><tr>
<th scope="col"><?php esc_html_e('Period', 'lavka-customer-analytics'); ?></th>
<th scope="col"><?php esc_html_e('Orders created', 'lavka-customer-analytics'); ?></th>
<th scope="col"><?php esc_html_e('WayForPay orders', 'lavka-customer-analytics'); ?></th>
<th scope="col"><?php esc_html_e('Signed WayForPay confirmations', 'lavka-customer-analytics'); ?></th>
<th scope="col"><?php esc_html_e('WayForPay without confirmation', 'lavka-customer-analytics'); ?></th>
<th scope="col"><?php esc_html_e('Confirmed amount, UAH', 'lavka-customer-analytics'); ?></th>
</tr></thead><tbody>
<?php foreach ($report as $period):
    $totals = $period['orders'];
    $hasPayments = isset($totals['card_total'], $totals['paid_total'], $totals['paid_cents']);
    ?>
    <tr>
    <th scope="row"><?php echo esc_html($period['range']['startDate'] . ' – ' . $period['range']['endDate']); ?></th>
    <td><?php echo esc_html((string) ($totals['total_created'] ?? '—')); ?></td>
    <td><?php echo esc_html((string) ($totals['card_total'] ?? '—')); ?></td>
    <td><?php echo esc_html($hasPayments ? $ratio($totals['paid_total'], $totals['card_total']) : '—'); ?></td>
    <td><?php echo esc_html($hasPayments ? (string) ($totals['card_total'] - $totals['paid_total']) : '—'); ?></td>
    <td><?php echo esc_html($hasPayments ? number_format_i18n($totals['paid_cents'] / 100, 2) : '—'); ?></td>
    </tr>
<?php endforeach; ?>
</tbody></table></div>
<h3><?php esc_html_e('Current status of web orders', 'lavka-customer-analytics'); ?></h3>
<p><?php esc_html_e('Each original order appears once, in the period when it was created. This summary covers all customer groups. A hold or cancellation alone does not establish a payment error.', 'lavka-customer-analytics'); ?></p>
<?php
$statusNames = [
    'pending'=>__('Pending payment', 'lavka-customer-analytics'),
    'on-hold'=>__('On hold', 'lavka-customer-analytics'),
    'failed'=>__('Failed', 'lavka-customer-analytics'),
    'cancelled'=>__('Cancelled', 'lavka-customer-analytics'),
    'other'=>__('Other statuses', 'lavka-customer-analytics'),
];
?>
<div style="overflow-x:auto"><table class="widefat striped" style="min-width:680px">
<thead><tr>
<th scope="col"><?php esc_html_e('Period', 'lavka-customer-analytics'); ?></th>
<?php foreach ($statusNames as $statusName): ?>
    <th scope="col"><?php echo esc_html($statusName); ?></th>
<?php endforeach; ?>
</tr></thead><tbody>
<?php foreach ($report as $period): ?>
    <tr>
    <th scope="row"><?php echo esc_html($period['range']['startDate'] . ' – ' . $period['range']['endDate']); ?></th>
    <?php foreach ($statusNames as $state => $statusName): ?>
        <td><?php echo esc_html((string) ($period['orders']['states'][$state] ?? '—')); ?></td>
    <?php endforeach; ?>
    </tr>
<?php endforeach; ?>
</tbody></table></div>
<?php
$groups = ['unassigned'=>__('No manager group', 'lavka-customer-analytics')];
$assigned = [];
foreach ($report as $period) $assigned += $period['orders']['groups'] ?? [];
if ($assigned) {
    // Resolve only the saved keys. Never classify historical orders by a current user profile.
    $labels = class_exists(\PaintCore\PCOE\CustomerGroups::class) ? \PaintCore\PCOE\CustomerGroups::labels() : [];
    foreach (array_keys($assigned) as $key) {
        if ($key !== 'unassigned') $groups[$key] = $labels[$key] ?? __('Former group', 'lavka-customer-analytics');
    }
}
foreach (['kinds'=>[__('Orders by role at checkout', 'lavka-customer-analytics'),$kinds], 'groups'=>[__('Orders by manager group', 'lavka-customer-analytics'),$groups]] as $source=>[$title,$choices]):
?>
<details style="margin:10px 0">
<summary style="cursor:pointer"><strong><?php echo esc_html($title); ?></strong></summary>
<p><?php echo esc_html(__('These are two views of the same orders. Details are available only for new orders with updated consent. A dash means no detailed observations.', 'lavka-customer-analytics')); ?></p>
<table class="widefat striped">
<thead><tr><th scope="col"><?php echo esc_html(__('Customer category', 'lavka-customer-analytics')); ?></th>
<?php foreach ($report as $period): ?>
<th scope="col"><?php echo esc_html($period['range']['startDate'] . ' – ' . $period['range']['endDate']); ?></th>
<?php endforeach; ?>
</tr></thead>
<tbody>
<?php foreach ($choices as $key=>$name): ?>
<tr><th scope="row"><?php echo esc_html($name); ?></th>
<?php foreach ($report as $period): $counts = $period['orders'][$source] ?? []; ?>
<td><?php echo esc_html($counts ? (string) ($counts[$key] ?? 0) : '—'); ?></td>
<?php endforeach; ?>
</tr>
<?php endforeach; ?>
</tbody></table>
</details>
<?php endforeach; ?>
<?php
$table(__('Orders and card payments', 'lavka-customer-analytics'),
    __('WooCommerce checkout orders with analytics consent and a known device, by creation date. Warehouse children are excluded. The percentage uses card orders. A signed confirmation is counted even when the buyer closes the bank page.', 'lavka-customer-analytics')
    . ' ' . __('The current WooCommerce status can change. A cancellation does not identify who cancelled the order. Unsubmitted carts have no order status.', 'lavka-customer-analytics'), $orders);
if (!empty($pending)):
    $reportEnd = $report[0]['range']['endDate'];
?>
<form id="lca-ga-loader" method="post" data-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>"
    data-loading="<?php echo esc_attr(__('Loading GA4 data…', 'lavka-customer-analytics')); ?>"
    data-error="<?php echo esc_attr(__('GA4 data could not be refreshed. Try again shortly.', 'lavka-customer-analytics')); ?>">
    <input type="hidden" name="segment" value="<?php echo esc_attr($segment); ?>">
    <input type="hidden" name="end" value="<?php echo esc_attr($reportEnd); ?>">
    <input type="hidden" name="week" value="<?php echo esc_attr((string) $pending[0]); ?>">
    <input type="hidden" name="lca_ga_nonce" value="<?php echo esc_attr(wp_create_nonce('lca_checkout_ga:' . $segment . ':' . $reportEnd)); ?>">
    <p role="status"></p>
    <button class="button" type="submit"><?php esc_html_e('Load GA4 data', 'lavka-customer-analytics'); ?></button>
</form>
<?php endif; ?>
<div id="lca-ga-tables">
<?php endif; ?>
<?php if (count($pending ?? []) < count($report)): ?>
<p><strong><?php esc_html_e('A dash (—) means there are too few observations to assess this metric. Zero means the operation was observed and this outcome was not recorded.', 'lavka-customer-analytics'); ?></strong></p>
<p><?php esc_html_e('Check coverage for each device and period. A page load alone does not confirm that cart updates or checkout attempts were measured. Missing signals can hide errors.', 'lavka-customer-analytics'); ?></p>
<?php if (array_filter($report, static fn($period) => empty($period['pending']) && ($period['events'] === null || $period['funnel'] === null || !empty($period['retryUnavailable'])))): ?>
<p role="status"><?php esc_html_e('Some GA4 data could not be loaded. Check the Analytics connection in Rank Math. WooCommerce totals are available separately.', 'lavka-customer-analytics'); ?></p>
<?php endif; ?>
<?php if (array_filter($report, static fn($period) => $period['limited'])): ?>
<p><?php esc_html_e('GA4 indicates sampling, thresholds or grouped rows. Treat the affected counts as approximate.', 'lavka-customer-analytics'); ?></p>
<?php endif; ?>
<?php
$table(__('Product to purchase', 'lavka-customer-analytics'),
    __('GA4 users who took these steps in order. Percentages use the previous step. The final step is a placed order, regardless of payment. Buyers who skipped earlier steps may be absent.', 'lavka-customer-analytics'), $funnel);
$table(__('Catalog and cart activity', 'lavka-customer-analytics'),
    __('GA4 events include repeated actions. Lists are sent in batches of up to 200 items. Device categories in GA4 and WooCommerce can differ.', 'lavka-customer-analytics')
    . ' ' . __('GA4 counts browser events. An order can be recorded before the redirect to the account or the bank. The payment event requires a verified confirmation and an active browser. Use the WooCommerce totals above to check late approvals.', 'lavka-customer-analytics'), $activity);
$table(__('Storefront diagnostics', 'lavka-customer-analytics'), __('New signals require updated consent. Counts refer to pages, once per type on each page. A rapid repeat is within one second. No observed response within three seconds is a signal to investigate, not proof of failure.', 'lavka-customer-analytics'), $signals);
// Show only observed, recognized combinations. Never render a raw GA4 event name.
$pages = ['item'=>__('Product page', 'lavka-customer-analytics'), 'catalog'=>__('Catalog and search', 'lavka-customer-analytics'),
    'cart'=>__('Cart', 'lavka-customer-analytics'), 'checkout'=>__('Checkout', 'lavka-customer-analytics'), 'other'=>__('Other page', 'lavka-customer-analytics')];
$scripts = ['unknown'=>__('Unknown script', 'lavka-customer-analytics'), 'external'=>__('External script', 'lavka-customer-analytics'),
    'inline'=>__('Inline script', 'lavka-customer-analytics')];
foreach (Lavka_Checkout_Report::SCRIPTS as $code=>$file) {
    $scripts[$code] = match ($code) {
        'nova'=>'Nova Poshta / checkout.js', 'wccheck'=>'WooCommerce / checkout.js',
        default=>basename($file),
    };
}
$errors = Lavka_Checkout_Report::FAULTS;
$errors['load'] = __('Script load error', 'lavka-customer-analytics');
$errors['promise'] = __('Unhandled promise rejection', 'lavka-customer-analytics');
$faultRows = [];
foreach ($report as $i=>$period) {
    foreach (array_keys($devices) as $j=>$device) {
        foreach ($period['events'][$device] ?? [] as $event=>$count) {
            $parts = Lavka_Checkout_Report::script_fault($event);
            if (!$parts || !$count) continue;
            [$area,$source,$type] = $parts;
            $title = $pages[$area] . ' · ' . $scripts[$source] . ' · ' . $errors[$type];
            $faultRows[$title] ??= array_fill(0, count($headers), '—');
            $faultRows[$title][$i * count($devices) + $j] = $count;
        }
    }
}
if ($faultRows) {
    ksort($faultRows);
    $table(__('JavaScript errors by page, script and type', 'lavka-customer-analytics'),
        __('Up to three different errors per page view. A dash means no recorded signal. The browser may hide the source. No messages or stack traces are sent.', 'lavka-customer-analytics'), $faultRows);
}
$table(__('Cart updates and recovery', 'lavka-customer-analytics'),
    __('GA4 counts each outcome once per cart page. One page can have several outcomes. Do not add or subtract these rows. A dash means no coverage. A failed request does not prove that the shopper left. See order statuses below.', 'lavka-customer-analytics'), $cartOutcomes);
$table(__('Speed and time between steps', 'lavka-customer-analytics'), __('Three counts per cell, from shortest to longest. Page load ends at the load event. Up to three successful recalculations per type per page. Steps must occur in the same tab and segment within 30 minutes. Times include shopper pauses.', 'lavka-customer-analytics'), $timings);
$table(__('Checkout activity', 'lavka-customer-analytics'),
    __('Event counts include repeat attempts. A dash means unavailable data or no detailed coverage observed. A card redirect is the next step offered by the shop.', 'lavka-customer-analytics'), $diagnostics);
$table(__('Users after a checkout problem · 30 minutes', 'lavka-customer-analytics'),
    __('GA4 counts users in sequence, including those without a support log. A dash means no reliable measurement. Lost signals and the end of a reporting period can hide a successful retry. Check WooCommerce before concluding that a sale was lost.', 'lavka-customer-analytics'), $retryUsers);
$table(__('What interrupted checkout', 'lavka-customer-analytics'),
    __('Problems / subsequent acceptances by cause. With updated consent, the same tab can match a retry across reloads for up to 30 minutes. Several causes can affect one checkout. Missing acceptance does not prove abandonment.', 'lavka-customer-analytics'), $recovery);
endif;
if (empty($gaOnly)): ?>
</div>
</div>
<?php endif; ?>
