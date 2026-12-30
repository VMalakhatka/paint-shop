<?php
/** Aggregate local checks, using the same store dates and queries as delivery health. */
defined('ABSPATH') || exit;
if (!current_user_can('manage_options')) return;

$surfaces = [
    'home'=>__('Home page', 'lavka-customer-analytics'),
    'catalog'=>__('Catalog and search', 'lavka-customer-analytics'),
    'item'=>__('Product page', 'lavka-customer-analytics'),
    'cart'=>__('Cart', 'lavka-customer-analytics'),
    'checkout'=>__('Checkout', 'lavka-customer-analytics'),
    'other'=>__('Other public pages', 'lavka-customer-analytics'),
];
$ajax_groups = [
    'mcloud'=>__('Media Cloud heartbeat', 'lavka-customer-analytics'),
    'media'=>__('Media Cloud tasks', 'lavka-customer-analytics'),
    'sync'=>__('Catalog sync progress', 'lavka-customer-analytics'),
    'manager'=>__('Manager tools', 'lavka-customer-analytics'),
    'issue'=>__('Support journal', 'lavka-customer-analytics'),
    'maker'=>__('Maker campaign events', 'lavka-customer-analytics'),
    'receipt'=>__('Receipt status', 'lavka-customer-analytics'),
    'report'=>__('Analytics report', 'lavka-customer-analytics'),
    'wpadmin'=>__('WordPress administration', 'lavka-customer-analytics'),
    'members'=>__('Signed-in action without a session', 'lavka-customer-analytics'),
    'cart'=>__('Cart', 'lavka-customer-analytics'),
    'stock'=>__('Warehouse choice', 'lavka-customer-analytics'),
    'ship'=>__('Nova Poshta', 'lavka-customer-analytics'),
    'search'=>__('Search', 'lavka-customer-analytics'),
    'account'=>__('Account and drafts', 'lavka-customer-analytics'),
    'events'=>__('Analytics and support', 'lavka-customer-analytics'),
    'pulse'=>__('WordPress heartbeat', 'lavka-customer-analytics'),
    'other'=>__('Other actions', 'lavka-customer-analytics'),
];
$reasons = [
    'nonce'=>__('Security token check failed', 'lavka-customer-analytics'),
    'missing'=>__('Missing or invalid action', 'lavka-customer-analytics'),
    'unbound'=>__('No handler for this access level', 'lavka-customer-analytics'),
    'other'=>__('Cause unknown', 'lavka-customer-analytics'),
];
$options_rows = [
    'woo_options_session'=>__('Signed-in REST request', 'lavka-customer-analytics'),
    'woo_options_same'=>__('Same-origin request without a session', 'lavka-customer-analytics'),
    'woo_options_other'=>__('Other or unknown origin', 'lavka-customer-analytics'),
];
$ajax_rows = [];
$checks = $windows;
foreach ($windows as $i=>[, $stats]) {
    foreach ($stats ?? [] as $metric=>$hits) {
        if (str_starts_with($metric, 'ajax_')) {
            [, $status, $group, $reason] = explode('_', $metric);
            if (isset($ajax_groups[$group], $reasons[$reason])) {
                $ajax_rows[$metric] = 'HTTP ' . $status . ' · ' . $ajax_groups[$group] . ' · ' . $reasons[$reason];
            }
        }
        if (!str_starts_with($metric, 'page_')) continue;
        [, $surface, $flags] = explode('_', $metric);
        if (!isset($surfaces[$surface])) continue;
        // A single observation can lack several signals. Count the affected page only once.
        foreach (['checks'=>true, 'warning'=>$flags !== '111', 'footer'=>$flags[0] === '0',
            'script'=>$flags[1] === '0', 'jquery'=>$flags[2] === '0', $surface.'_checks'=>true,
            $surface.'_warning'=>$flags !== '111'] as $name=>$include) {
            $checks[$i][1][$name] = ($checks[$i][1][$name] ?? 0) + ($include ? $hits : 0);
        }
    }
}
$check_rows = [
    'checks'=>__('Page checks received', 'lavka-customer-analytics'),
    'warning'=>__('Pages missing at least one signal', 'lavka-customer-analytics'),
    'footer'=>__('End of page marker missing', 'lavka-customer-analytics'),
    'script'=>__('Storefront supervisor did not start', 'lavka-customer-analytics'),
    'jquery'=>__('jQuery unavailable at the check', 'lavka-customer-analytics'),
];
foreach ($surfaces as $surface=>$label) {
    $check_rows[$surface.'_checks'] = $label . ' · ' . __('Checked', 'lavka-customer-analytics');
    $check_rows[$surface.'_warning'] = $label . ' · ' . __('Missing a signal', 'lavka-customer-analytics');
}
ksort($ajax_rows);
?>
<h3><?php esc_html_e('Storefront loading checks', 'lavka-customer-analytics'); ?></h3>
<p><?php esc_html_e('Only browsers with updated permission that returned a check are counted. A missing marker can indicate incomplete HTML or a theme issue. The script checks cover the supervisor and jQuery. A page can lack several signals. If no JavaScript runs, no check can be sent.', 'lavka-customer-analytics'); ?></p>
<?php $render_health(__('Page signals', 'lavka-customer-analytics'), $check_rows, $checks); ?>
<h3><?php esc_html_e('Rejected AJAX requests', 'lavka-customer-analytics'); ?></h3>
<p><?php esc_html_e('The server counts rejected WordPress AJAX requests, including background activity, without personal data. Unrecognized requests without a handler are counted only from the same origin. A dash means no rejection was observed in that group. A rejection does not establish that an order failed.', 'lavka-customer-analytics'); ?></p>
<?php if ($ajax_rows) {
    $render_health(__('HTTP status, action group and reason', 'lavka-customer-analytics'), $ajax_rows);
} else {
    echo '<p>' . esc_html(__('No rejected requests recorded in these periods.', 'lavka-customer-analytics')) . '</p>';
}
$render_health(__('WooCommerce REST requests missing the options parameter (HTTP 400)', 'lavka-customer-analytics'), $options_rows);
