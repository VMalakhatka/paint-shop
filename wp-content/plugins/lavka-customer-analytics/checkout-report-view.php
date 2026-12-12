<?php
/** Included by the restricted admin screen, or the offline aggregate report renderer. */
defined('ABSPATH') || exit;
$devices = ['mobile'=>__('Phone', 'lavka-customer-analytics'), 'desktop'=>__('Computer', 'lavka-customer-analytics')];
$stages = [
    'view_item'=>__('Viewed a product', 'lavka-customer-analytics'),
    'add_to_cart'=>__('Added to cart', 'lavka-customer-analytics'),
    'begin_checkout'=>__('Began checkout', 'lavka-customer-analytics'),
    'purchase'=>__('Purchase observed by GA4', 'lavka-customer-analytics'),
];
$issues = [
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
];
$headers = [];
foreach ($report as $period) {
    foreach ($devices as $device=>$name) $headers[] = $name . ' · ' . $period['range']['startDate'] . ' – ' . $period['range']['endDate'];
}
$table = static function (string $title, string $note, array $rows) use ($headers): void {
    echo '<h2>' . esc_html($title) . '</h2><p>' . esc_html($note) . '</p><div style="overflow-x:auto"><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__('Metric', 'lavka-customer-analytics') . '</th>';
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
$funnel = $diagnostics = $recovery = $orders = [];
foreach ($report as $period) {
    foreach ($devices as $device=>$unused) {
        $previous = 0;
        foreach ($stages as $key=>$label) {
            $count = $period['funnel'][$device][$key] ?? 0;
            $funnel[$label][] = $period['funnel'] === null ? '—' : $ratio($count, $previous);
            $previous = $count;
        }
        $events = $period['events'][$device] ?? [];
        $measured = !empty($events['checkout_diag_ready']);
        foreach ([
            'checkout_diag_ready'=>__('Checkout page with detailed diagnostics', 'lavka-customer-analytics'),
            'checkout_submit'=>__('Submit attempts', 'lavka-customer-analytics'),
            'checkout_error'=>__('WooCommerce error responses', 'lavka-customer-analytics'),
            'checkout_terms_checked'=>__('Terms checked after a prompt', 'lavka-customer-analytics'),
            'checkout_accepted'=>__('Order accepted in browser', 'lavka-customer-analytics'),
            'checkout_card_continue'=>__('Card payment redirect offered', 'lavka-customer-analytics'),
        ] as $key=>$label) {
            $legacy = in_array($key, ['checkout_submit','checkout_error'], true);
            $diagnostics[$label][] = $period['events'] === null || (!$measured && !$legacy) ? '—' : ($events[$key] ?? 0);
        }
        foreach ($issues as $code=>$label) {
            $seen = $events['checkout_issue_' . $code] ?? 0;
            $continued = $events['checkout_resumed_' . $code] ?? 0;
            $recovery[$label][] = $measured ? $seen . ' / ' . $continued : '—';
        }
        $woo = $period['orders'][$device] ?? [];
        $orders[__('Orders created', 'lavka-customer-analytics')][] = $woo['created'] ?? 0;
        $orders[__('WayForPay orders', 'lavka-customer-analytics')][] = $woo['card'] ?? 0;
        $orders[__('Signed WayForPay confirmations', 'lavka-customer-analytics')][] = $ratio($woo['verified'] ?? 0, $woo['card'] ?? 0);
    }
}
?>
<div class="wrap">
<h1><?php esc_html_e('Where mobile shoppers drop off', 'lavka-customer-analytics'); ?></h1>
<?php if (empty($snapshot)): ?>
<form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
<input type="hidden" name="page" value="lca-checkout-funnel">
<label><?php esc_html_e('Compare two weeks ending on', 'lavka-customer-analytics'); ?>
<input type="date" name="end" required max="<?php echo esc_attr((new DateTimeImmutable('yesterday', wp_timezone()))->format('Y-m-d')); ?>" value="<?php echo esc_attr($report[0]['range']['endDate']); ?>"></label>
<button class="button"><?php esc_html_e('Show report', 'lavka-customer-analytics'); ?></button>
</form>
<?php endif; ?>
<?php if (array_filter($report, static fn($period) => $period['events'] === null || $period['funnel'] === null)): ?>
<p role="status"><?php esc_html_e('Some GA4 data could not be loaded. Check the Analytics connection in Rank Math. WooCommerce totals are available separately.', 'lavka-customer-analytics'); ?></p>
<?php endif; ?>
<?php if (array_filter($report, static fn($period) => $period['limited'])): ?>
<p><?php esc_html_e('GA4 indicates sampling, thresholds or grouped rows. Treat the affected counts as approximate.', 'lavka-customer-analytics'); ?></p>
<?php endif; ?>
<?php
$table(__('Product to purchase', 'lavka-customer-analytics'),
    __('GA4 users who took these steps in order. Percentages use the previous step. Customers who started elsewhere or did not return to the receipt page may be absent.', 'lavka-customer-analytics'), $funnel);
$table(__('Checkout activity', 'lavka-customer-analytics'),
    __('Event counts include repeat attempts. A dash means unavailable data or no detailed coverage observed. A card redirect is the next step offered by the shop.', 'lavka-customer-analytics'), $diagnostics);
$table(__('What interrupted checkout', 'lavka-customer-analytics'),
    __('Each cell shows checkouts with this problem / checkouts subsequently accepted on the same page. Each cause counts once until success or reload. A checkout can have several causes. Events are dated when observed.', 'lavka-customer-analytics'), $recovery);
$table(__('Orders and card payments', 'lavka-customer-analytics'),
    __('WooCommerce checkout orders with analytics consent and a known device, by creation date. Warehouse children are excluded. The percentage uses card orders. A signed confirmation is counted even when the buyer closes the bank page.', 'lavka-customer-analytics'), $orders);
?>
</div>
