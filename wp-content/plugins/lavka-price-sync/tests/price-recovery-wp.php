<?php
// wp eval-file tests/price-recovery-wp.php {setup|interrupt|resume|finish}
// Separate CLI processes, with only "interrupt" expected to fail.
if (!defined('WP_CLI') || !WP_CLI || DB_NAME !== 'price_recovery_test'
    || wp_get_environment_type() !== 'local' || !WP_HTTP_BLOCK_EXTERNAL || !DISABLE_WP_CRON) {
    throw new RuntimeException('Requires an empty disposable local WooCommerce test database');
}
global $wpdb;
$phase = $args[0] ?? '';
$check = static function ($condition, $why) {
    if (!$condition) throw new RuntimeException($why);
};
$sku = static fn($n) => sprintf('PRICE-%03d', $n);
if ($phase === 'setup') {
    $check(!lps_count_all_skus(), 'empty fixture');
    update_option(LPS_OPT_CRON, ['enabled' => true, 'mode' => 'daily', 'batch' => 50]);
    update_option(LPS_OPT_MAIN, ['java_base_url' => 'https://prices.invalid']);
    update_option(LPS_OPT_MAPPING, ['partner' => 'Partner']);
    lps_cron_reschedule_price();
    for ($i = 1; $i <= 307; ++$i) {
        $p = new WC_Product_Simple();
        $p->set_name($sku($i));
        $p->set_sku($sku($i));
        $p->set_status('draft');
        $p->save();
    }
    $check(lps_count_all_skus() === 307, 'fixture created');
    echo "Setup: 307 products\n";
    return;
}

$queried = [];
add_filter('pre_http_request', static function ($response, $opts, $url) use ($phase, &$queried) {
    if (strpos($url, 'https://prices.invalid/') !== 0) return $response;
    $body = json_decode($opts['body'], true);
    $price = $phase === 'interrupt' ? 100 : 200;
    $items = [];
    foreach ($body['skus'] as $s) {
        $queried[] = $s;
        $items[] = ['sku' => $s, 'price' => $price, 'prices' => ['partner' => $price / 2]];
    }
    return ['response' => ['code' => 200], 'headers' => ['content-type' => 'application/json'],
        'body' => wp_json_encode(['items' => $items])];
}, 10, 3);

if ($phase === 'interrupt') {
    $target = wc_get_product_id_by_sku($sku(59));
    $check($target > 0, 'target product');
    $crash = static function ($mid, $id, $key) use ($target) {
        if ($key === '_price' && (int)$id === (int)$target) {
            trigger_error('Simulated PHP interruption while writing price 59', E_USER_ERROR);
        }
    };
    add_action('added_post_meta', $crash, 10, 3);
    add_action('updated_post_meta', $crash, 10, 3);
    do_action(LPS_CRON_HOOK);
    throw new RuntimeException('Planned interruption did not occur');
}

$job = get_option(LPS_PRICE_JOB);
$check($job && wp_next_scheduled(LPS_PRICE_TICK, [$job['id']]) && wp_next_scheduled(LPS_CRON_HOOK), 'two events');
$fire = static function () use ($job) {
    wp_clear_scheduled_hook(LPS_PRICE_TICK, [$job['id']]);
    do_action(LPS_PRICE_TICK, $job['id']);
};
$price = static fn($n, $key = '_price') => (float)get_post_meta(wc_get_product_id_by_sku($sku($n)), $key, true);
if ($phase === 'resume') {
    $check($job['offset'] === 50 && $job['attempts'] === 1 && $price(59) === 100.0, 'partial write and checkpoint');
    $lock = lavka_ecosystem_lock_get();
    if ($lock) {
        $check($lock['process'] === 'price_sync_scheduled' && $lock['ttl'] === 300, 'short lease');
        $fire();
        $check(!$queried && get_option(LPS_PRICE_JOB) === $job, 'live lock not stolen');
        update_option(LAVKA_ECOSYSTEM_LOCK_OPTION, ['expires_at' => time()-1] + $lock);
    }
    $other = lavka_ecosystem_lock_acquire('lavka-sync', 'stock_movement_auto', 'cron', 'test movement', 60);
    $fire();
    $check($other['ok'] && !$queried && get_option(LPS_PRICE_JOB) === $job, 'foreign lock not charged');
    $check(lavka_ecosystem_lock_release($other['token']), 'other lock preserved');
    $stale = lavka_ecosystem_lock_acquire('lavka-price-sync', 'price_sync_scheduled', 'cron', 'abandoned', 300);
    $check($stale['ok'], 'orphan lease');
    update_option(LAVKA_ECOSYSTEM_LOCK_OPTION, ['expires_at' => time()-1] + $stale['lock']);
    wp_delete_post(wc_get_product_id_by_sku($sku(1)), true); // A live OFFSET would skip #51.
    $fire();
    $after = get_option(LPS_PRICE_JOB);
    $check($after['id'] === $job['id'] && $after['offset'] === 300, 'same job and bounded slice');
    $row = $wpdb->get_row('SELECT * FROM ' . lps_logs_table(), ARRAY_A);
    $check(lps_log_status($row, $after, []) === __('Waiting', 'lavka-price-sync'), 'waiting between ticks');
    $check(lps_log_status($row, [], []) === __('Interrupted', 'lavka-price-sync'), 'orphan log not shown as running');
    $check(str_contains(lps_log_progress_label($row), '300'), 'confirmed SKU in the log');
    $check($queried === array_map($sku, range(51, 300)) && $price(51) === 200.0 && $price(59) === 200.0, 'fresh prices on replay');
    $check($price(50) === 100.0 && $price(59, '_wpc_price_role_partner') === 100.0 && !lavka_ecosystem_lock_get(), 'confirmed page preserved');
    echo "Recovery: 300/307 confirmed, no replay of first page\n";
    return;
}
$check($phase === 'finish', 'known phase');
$fire();
$fire();
$check($queried === array_map($sku, range(301, 307)), 'last partial page, stale tick no-op');
$check(!get_option(LPS_PRICE_JOB) && !get_option(LPS_PRICE_LIST) && !wp_next_scheduled(LPS_PRICE_TICK, [$job['id']])
    && wp_next_scheduled(LPS_CRON_HOOK) && !lavka_ecosystem_lock_get(), 'cleanup and calendar');
$logs = $wpdb->get_results('SELECT * FROM ' . lps_logs_table(), ARRAY_A);
$check(count($logs) === 1 && $logs[0]['finished_at'] && $logs[0]['ok'] && (int)$logs[0]['updated_retail'] === 307
    && (int)$logs[0]['updated_roles'] === 307 && (int)$logs[0]['not_found'] === 0, 'one cumulative success');
$progress = json_decode($logs[0]['sample_json'], true)['progress'];
$check($progress['retries'] === 1 && $progress['page'] === 7 && $progress['confirmed'] === 307, 'history');
echo "Complete: 307/307, 7/7 pages, 307 retail and 307 role prices\n";
