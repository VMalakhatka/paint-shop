<?php
// wp eval-file on a disposable WooCommerce installation with outbound HTTP and cron disabled.
if (PHP_SAPI !== 'cli' || !defined('WP_CLI') || !WP_CLI || DB_NAME !== 'kreul_lookup_fixture'
    || wp_get_environment_type() !== 'local' || !WP_HTTP_BLOCK_EXTERNAL || !DISABLE_WP_CRON) {
    throw new RuntimeException('An empty isolated WooCommerce installation is required');
}
(static function () {
    global $wpdb;
    $check = static function ($condition, string $label): void {
        if (!$condition) throw new RuntimeException('Stock index test failed: ' . $label);
    };
    $lookup = $wpdb->wc_product_meta_lookup;
    $check($wpdb->get_var('SELECT DATABASE()') === 'kreul_lookup_fixture' &&
        (int)$wpdb->get_var("SELECT COUNT(*) FROM $lookup") === 0 &&
        (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation')") === 0, 'empty database');
    register_taxonomy('location', ['product']);
    $term = wp_insert_term('Local stock', 'location');
    update_term_meta($term['term_id'], 'lavka_ext_codes', ['1']);
    update_option(LAVKA_SYNC_OPTION, ['java_base_url' => 'https://stock.invalid']);
    $ids = [];
    foreach (['TEST-A'=>7, 'TEST-B'=>0, 'TEST-C'=>11] as $sku => $qty) {
        $p = new WC_Product_Simple();
        $p->set_name($sku);
        $p->set_status('draft');
        $p->set_sku($sku);
        $p->set_regular_price('12.50');
        $p->set_price('12.50');
        $p->set_manage_stock(true);
        $p->set_stock_quantity($qty);
        $p->set_stock_status($qty ? 'instock' : 'outofstock');
        $ids[$sku] = $p->save();
    }
    $a = $ids['TEST-A'];
    $b = $ids['TEST-B'];
    $c = $ids['TEST-C'];
    $get = static fn($id) => $wpdb->get_row("SELECT * FROM $lookup WHERE product_id=" . (int)$id, ARRAY_A);
    $expected = array_map($get, $ids);
    $check($wpdb->query("UPDATE $lookup SET stock_quantity=0,stock_status='outofstock' WHERE product_id=$a") === 1, 'stale positive');
    $check($wpdb->query("UPDATE $lookup SET stock_quantity=4,stock_status='instock' WHERE product_id=$b") === 1, 'stale zero');
    $calls = [];
    add_filter('pre_http_request', static function ($pre, $opts, $url) use (&$calls) {
        if (!str_starts_with($url, 'https://stock.invalid/')) return new WP_Error('test_offline');
        $body = json_decode($opts['body'], true);
        $calls[] = $body['skus'];
        if (in_array('TEST-C', $body['skus'], true)) {
            return ['response'=>['code'=>409], 'body'=>wp_json_encode(['code'=>'STOCK_SKU_AMBIGUOUS','indexes'=>[2]])];
        }
        $items = [];
        foreach ($body['skus'] as $s) {
            $items[] = ['sku'=>$s, 'lines'=>[['id'=>$body['locations'][0]['id'], 'qty'=>$s==='TEST-A'?7:0]]];
        }
        return ['response'=>['code'=>200], 'body'=>wp_json_encode(['items'=>$items])];
    }, 10, 3);
    $dry = lavka_sync_java_query_and_apply(['TEST-A','TEST-B'], ['dry'=>true, 'require_complete'=>true]);
    $check($dry['ok'] && (int)$get($a)['stock_quantity'] === 0 && (int)$get($b)['stock_quantity'] === 4, 'dry');
    $trace = new Lavka_Full_Stock_Trace();
    $trace->page(1,1);
    $res = lavka_sync_java_query_and_apply(array_keys($ids), ['isolate_conflicts'=>true], $trace, static fn()=>true);
    $trace->pause();
    $check(!$res['ok'] && $res['processed']===2 && $res['conflicts']===['TEST-C'], 'isolation');
    $check(count($calls)===3 && end($calls)===['TEST-A','TEST-B'], 'one extra read');
    $check(array_map($get, $ids)===$expected, 'both directions, price and SKU retained');
    $check(!metadata_exists('post',$c,'_stock_at_'.$term['term_id']), 'disputed SKU untouched');
    lavka_reconcile_stock_lookup([$a, $b]);
    $check(array_map($get, $ids)===$expected, 'unchanged replay');
    $reject = static function ($fn, $reason) use ($check) {
        try { $fn(); } catch (RuntimeException $e) { $check($e->getMessage()===$reason,'exception type'); return; }
        throw new RuntimeException('Expected ' . $reason);
    };
    $reject(static fn()=>lavka_reconcile_stock_lookup([$a],static fn()=>false), 'STOCK_LEASE_LOST');
    add_post_meta($a, '_stock', 50);
    $reject(static fn()=>lavka_reconcile_stock_lookup([$a]), 'STOCK_LOOKUP_NOT_CONFIRMED');
    $check($get($a)===$expected['TEST-A'], 'duplicate meta not used');
    $wpdb->delete($lookup, ['product_id'=>$b]);
    $reject(static fn()=>lavka_reconcile_stock_lookup([$b]), 'STOCK_LOOKUP_NOT_CONFIRMED');
    echo "PASS: stale positive/zero, dry, replay, SKU and price, dispute, lost lease, duplicate meta, missing index\n";
})();
