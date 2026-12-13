<?php
// wp eval-file .../tests/full-stock-recovery-wp.php {setup|interrupt|resume|finish}
// Each phase is a separate PHP process. Only "interrupt" should exit unsuccessfully.
if (!defined('WP_CLI') || !WP_CLI || DB_NAME !== 'stock_recovery_test'
    || wp_get_environment_type() !== 'local' || !WP_HTTP_BLOCK_EXTERNAL || !DISABLE_WP_CRON) {
    throw new RuntimeException('An empty disposable local WooCommerce test database is required');
}
global $wpdb;
$phase = $args[0] ?? '';
$check = static function ($condition, $why) {
    if (!$condition) throw new RuntimeException($why);
};
register_taxonomy('location', ['product']);
$fire = static function ($hook) {
    wp_clear_scheduled_hook($hook);
    do_action($hook);
};
$logs = $wpdb->prefix . 'lavka_sync_logs';
$sku = static fn($n) => sprintf('STOCK-%03d', $n);
if ($phase === 'setup') {
    $check(!lavka_count_all_skus(), 'empty fixture');
    $term = wp_insert_term('Local stock', 'location');
    update_term_meta($term['term_id'], 'lavka_ext_codes', ['1']);
    update_option(LAVKA_AUTO_FULL_OPTION, ['enabled' => true, 'mode' => 'daily', 'batch' => 10]);
    update_option(LAVKA_SYNC_OPTION, ['java_base_url' => 'https://stock.invalid']);
    for ($i = 1; $i <= 68; ++$i) {
        $p = new WC_Product_Simple();
        $p->set_name($sku($i));
        $p->set_sku($sku($i));
        $p->set_status('draft');
        $p->save();
    }
    $check(lavka_count_all_skus() === 68, 'created 68 SKUs');
    echo "Setup OK\n";
    return;
}

$queried = [];
add_filter('pre_http_request', static function ($response, $opts, $url) use ($phase, &$queried) {
    if (strpos($url, 'https://stock.invalid/') !== 0) return $response;
    $body = json_decode($opts['body'], true);
    $qty = $phase === 'interrupt' ? 3 : 7;
    $items = [];
    foreach ($body['skus'] as $s) {
        $queried[] = $s;
        $items[] = ['sku' => $s, 'lines' => [['id' => $body['locations'][0]['id'], 'qty' => $qty]]];
    }
    return ['response' => ['code' => 200], 'body' => wp_json_encode(['items' => $items])];
}, 10, 3);

if ($phase === 'interrupt') {
    $target = wc_get_product_id_by_sku($sku(14));
    $check($target > 0, 'target SKU');
    $crash = static function ($mid, $id, $key) use ($target) {
        if ($key === '_stock' && (int)$id === (int)$target) {
            trigger_error('Maximum execution time of 30 seconds exceeded', E_USER_ERROR);
        }
    };
    add_action('added_post_meta', $crash, 10, 3);
    add_action('updated_post_meta', $crash, 10, 3);
    $fire('lavka_auto_pull_all');
    throw new RuntimeException('Planned interruption did not occur');
}

$job = get_option(LAVKA_STOCK_JOB);
$check($job && wp_next_scheduled(LAVKA_STOCK_TICK) && wp_next_scheduled('lavka_auto_pull_all'), 'continuation and calendar');
$stock = static fn($n) => (float)get_post_meta(wc_get_product_id_by_sku($sku($n)), '_stock', true);
if ($phase === 'resume') {
    $check($job['processed'] === 10 && $job['attempts'] === 1 && $stock(14) === 3.0, 'partial write, first page confirmed');
    // WP-CLI may exit in its own fatal handler before PHP reaches plugin shutdown callbacks.
    $abandoned = lavka_ecosystem_lock_get();
    if ($abandoned) {
        $check($abandoned['process'] === 'stock_full_auto' && $abandoned['ttl'] === 300, 'short lease on hard exit');
        $fire(LAVKA_STOCK_TICK);
        $check(!$queried && get_option(LAVKA_STOCK_JOB) === $job, 'live lock not stolen');
        update_option(LAVKA_ECOSYSTEM_LOCK_OPTION, ['expires_at' => time()-1] + $abandoned);
    }
    $other = lavka_ecosystem_lock_acquire('lavka-sync', 'stock_movement_auto', 'cron', 'test movement', 60);
    $fire(LAVKA_STOCK_TICK);
    $check($other['ok'] && !$queried && get_option(LAVKA_STOCK_JOB) === $job, 'busy lock does not advance job');
    $check(lavka_ecosystem_lock_release($other['token']), 'other lock preserved');
    // Simulate a process killed without shutdown, followed by lease expiry.
    $stale = lavka_ecosystem_lock_acquire('lavka-sync', 'stock_full_auto', 'cron', 'dead worker', 60);
    $check($stale['ok'], 'fixture lock');
    update_option(LAVKA_ECOSYSTEM_LOCK_OPTION, ['expires_at' => time()-1] + $stale['lock']);
    wp_delete_post(wc_get_product_id_by_sku($sku(1)), true); // live OFFSET would skip #11
    $fire(LAVKA_STOCK_TICK);
    $after = get_option(LAVKA_STOCK_JOB);
    $check($after['id'] === $job['id'] && $after['processed'] === 60, 'same job and bounded slice');
    $check($queried === array_map($sku, range(11,60)) && $stock(11) === 7.0 && $stock(14) === 7.0, 'fresh absolute stock from retry');
    $check($stock(10) === 3.0 && !lavka_ecosystem_lock_get(), 'no replay of confirmed page or leftover lock');
    echo "Recovery OK\n";
    return;
}
$check($phase === 'finish', 'unknown test phase');
$fire(LAVKA_STOCK_TICK);
$fire(LAVKA_STOCK_TICK);
$check($queried === array_map($sku, range(61,68)), 'exact final partial page, stale tick no-op');
$check(!get_option(LAVKA_STOCK_JOB) && !get_option(LAVKA_STOCK_LIST) && !wp_next_scheduled(LAVKA_STOCK_TICK)
    && wp_next_scheduled('lavka_auto_pull_all') && !lavka_ecosystem_lock_get(), 'cleanup and next calendar');
$rows = $wpdb->get_results("SELECT * FROM $logs WHERE action='auto_pull_all' ORDER BY id", ARRAY_A);
$check(($rows[0]['status'] === 'ERR' && str_contains($rows[0]['message'], 'PHP_TIMEOUT_30S'))
    || ($rows[0]['status'] === 'INTERRUPTED' && str_contains($rows[0]['message'], 'stage=APPLY_WOO_STOCK')), 'fatal evidence retained');
$last = end($rows);
$check($last['status'] === 'OK' && (int)$last['updated'] === 68 && str_contains($last['message'], 'confirmedPages=7')
    && count(json_decode($last['errors'],true)['updated']) === 68, 'one cumulative success');
echo "Complete: 68/68, 7/7 pages, no duplicate counters\n";
