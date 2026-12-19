<?php
/** CLI-only fixtures. No WP bootstrap, GA connection, or customer data. */
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) exit(1);
define('WP_CLI', true);
define('DAY_IN_SECONDS', 86400);
function expect_window($passed) {
    if (!$passed) throw new RuntimeException('Unexpected comparison output');
}
function wc_get_order_statuses() { return ['wc-pending'=>'Pending']; }
function wp_json_encode($value) { return json_encode($value); }
function get_option($key, $fallback) { return $fallback; }

final class WindowOrder {
    function __construct(private string $via, private bool $child = false) {}
    function get_created_via() { return $this->via; }
    function get_meta($key) { return $this->child && $key === '_folio_split_from_order_id' ? 99 : ''; }
    function get_payment_method() { return 'wayforpay'; }
}
function wc_get_orders($query) {
    expect_window(in_array('wc-pc-draft', $query['status'], true));
    [$a, $b] = explode('...', $query['date_created']);
    expect_window($b - $a === DAY_IN_SECONDS-1);
    return [new WindowOrder('checkout'), new WindowOrder('checkout', true), new WindowOrder('admin')];
}
$args = ['2025-01-19T10:03:53Z','2025-01-19T10:04:18Z','ga'];
ob_start();
require dirname(__DIR__).'/storefront-window.php';
$out = json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
foreach (['before','day1','day2'] as $label) {
    expect_window($out[$label]['woo'] === ['created'=>1, 'analytics_consent'=>0, 'wayforpay'=>1, 'verified'=>null]);
    expect_window($out[$label]['issues'] === null);
}
expect_window($out['ga_events'] === null && $out['ga_category_load'] === null);
echo "Woo windows, split exclusion and unavailable reports OK\n";
