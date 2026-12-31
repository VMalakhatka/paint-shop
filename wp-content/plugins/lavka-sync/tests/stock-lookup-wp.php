<?php
// wp eval-file on a NEW offline fixture. No HTTP, cron, email, orders or production data.
if (PHP_SAPI !== 'cli' || !defined('WP_CLI') || !WP_CLI || DB_NAME !== 'kreul_lookup_fixture'
    || wp_get_environment_type() !== 'local' || !WP_HTTP_BLOCK_EXTERNAL || !DISABLE_WP_CRON
    || wp_parse_url(home_url(), PHP_URL_HOST) !== 'kreul.invalid') {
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
    $stock = ['TEST-A'=>7, 'TEST-B'=>0, 'TEST-C'=>11, 'TEST-D'=>5, 'P-050-014'=>4];
    foreach ($stock as $sku => $qty) {
        $p = new WC_Product_Simple();
        $p->set_name($sku);
        $p->set_status('publish');
        $p->set_sku($sku);
        $p->set_regular_price('12.50');
        $p->set_price('12.50');
        $p->set_manage_stock(true);
        $p->set_stock_quantity($sku === 'P-050-014' ? 0 : $qty);
        $p->set_stock_status($p->get_stock_quantity() ? 'instock' : 'outofstock');
        $ids[$sku] = $p->save();
        update_post_meta($ids[$sku], '_stock_at_'.$term['term_id'], wc_format_decimal($qty, 3));
    }
    [$a, $b, $c, $d, $held] = array_values($ids);
    $get = static fn($id) => $wpdb->get_row("SELECT * FROM $lookup WHERE product_id=" . (int)$id, ARRAY_A);
    $expected = array_map($get, $ids);
    $out = (int)get_term_by('slug','outofstock','product_visibility')->term_id;
    $hidden = (int)get_term_by('slug','exclude-from-search','product_visibility')->term_id;
    $has = static fn($id) => has_term($out, 'product_visibility', $id);
    $check($out && $hidden && $has($b), 'Woo visibility terms');
    wp_add_object_terms($d, [$hidden, $out], 'product_visibility');
    wp_remove_object_terms($b, $out, 'product_visibility');
    $check($wpdb->query("UPDATE $lookup SET stock_quantity=0,stock_status='outofstock' WHERE product_id=$a") === 1, 'stale positive');
    $check($wpdb->query("UPDATE $lookup SET stock_quantity=4,stock_status='instock' WHERE product_id=$b") === 1, 'stale zero');
    $check($wpdb->query("UPDATE $lookup SET stock_status='' WHERE product_id=$c") === 1, 'blank state');
    $api = static function ($id, $state) use ($check) {
        $req = new WP_REST_Request('GET','/wc/store/v1/products');
        $req->set_param('include', [$id]);
        $req->set_param('stock_status', [$state]);
        $req->set_param('_fields', 'id,sku,is_in_stock');
        $res = rest_do_request($req);
        $check($res->get_status()===200,'Store API HTTP '.$res->get_status());
        return in_array($id, array_column($res->get_data(), 'id'), true);
    };
    $content = dirname(realpath(LAVKA_SYNC_DIR), 2);
    require_once $content . '/mu-plugins/psu-search-filters.php';
    require_once $content . '/plugins/paint-shop-ux/inc/catalog-search.php';
    $metaSearch = static fn($id) => in_array($id, array_column(PSU_Catalog_Search::products([
        'catalog_search'=>get_post_meta($id,'_sku',true), 'in_stock'=>'1',
    ]), 'id'), true);
    $check($metaSearch($a) && !$metaSearch($b) && wc_get_product($a)->is_in_stock(), 'meta filter and card');
    $check(!$api($a,'instock') && $api($a,'outofstock') && $api($b,'instock'), 'reproduce Store API contradiction');
    echo "Before: metadata filter + card in stock, Store API out of stock\n";
    $calls = 0;
    $dispute = false;
    $retried = [];
    add_filter('pre_http_request', static function ($pre, $opts, $url) use (&$calls, $stock, &$dispute, &$retried) {
        if (!str_starts_with($url, 'https://stock.invalid/')) return new WP_Error('test_offline');
        $body = json_decode($opts['body'], true);
        $calls++;
        if ($dispute) {
            $retried[] = $body['skus'];
            if (in_array('TEST-C', $body['skus'], true)) {
                return ['response'=>['code'=>409], 'body'=>wp_json_encode([
                    'code'=>'STOCK_SKU_AMBIGUOUS','indexes'=>[2],
                ])];
            }
        }
        $items = [];
        foreach ($body['skus'] as $s) {
            $items[] = ['sku'=>$s, 'lines'=>[['id'=>$body['locations'][0]['id'], 'qty'=>$stock[$s]]]];
        }
        return ['response'=>['code'=>200], 'body'=>wp_json_encode(['items'=>$items])];
    }, 10, 3);
    $stale = array_map($get, $ids);
    $pull = static fn($dry=false) => lavka_sync_java_query_and_apply(array_keys($ids),
        ['dry'=>$dry, 'require_complete'=>true], null, static fn()=>true);
    $dry = $pull(true);
    $check($dry['ok'] && array_map($get, $ids)===$stale && $has($d) && !$has($b), 'preview');
    $res = $pull();
    $check($res['ok'] && $res['processed']===5 && $calls===2, 'one Java call per batch '.($res['diagnostic'] ?? ''));
    $check(array_map($get, $ids)===$expected, 'unchanged replay repairs index, preserving price and SKU');
    $check($has($b) && !$has($d) && has_term($hidden,'product_visibility',$d), 'repair only stock visibility');
    $check($api($a,'instock') && !$api($a,'outofstock') && !$api($b,'instock') && $api($b,'outofstock') &&
        $api($c,'instock') && $metaSearch($a) && !$metaSearch($b) && !$metaSearch($d), 'Store API and search after replay');
    $check($has($held) && !wc_get_product($held)->is_purchasable() && !$api($held,'instock'), 'quality hold');
    echo "After: both filters agree, blank status repaired, hidden flag, quality hold, price and SKU retained\n";

    // Exercise the scheduled conflict path with real Woo lookup and visibility changes.
    $dispute = true;
    $wpdb->query("UPDATE $lookup SET stock_quantity=0,stock_status='outofstock' WHERE product_id IN ($a,$c)");
    wp_add_object_terms($a, $out, 'product_visibility');
    wp_add_object_terms($c, $out, 'product_visibility');
    $disputed = $get($c);
    $prior = get_post_meta($c);
    $trace = new Lavka_Full_Stock_Trace();
    $trace->page(1,1);
    $res = lavka_sync_java_query_and_apply(['TEST-A','TEST-B','TEST-C'], ['isolate_conflicts'=>true], $trace, static fn()=>true);
    $trace->pause();
    $check(!$res['ok'] && $res['diagnostic']==='STOCK_SKU_AMBIGUOUS'
        && $res['processed']===2 && $res['conflicts']===['TEST-C'], 'isolation');
    $check($retried===[['TEST-A','TEST-B','TEST-C'],['TEST-A','TEST-B']], 'one extra read');
    $check($get($a)===$expected['TEST-A'] && !$has($a) && $get($b)===$expected['TEST-B'] && $has($b), 'repair confirmed stock');
    $check($get($c)===$disputed && $has($c) && get_post_meta($c)===$prior, 'disputed item unchanged');
    $dispute = false;
    $check($pull()['ok'] && !$has($c) && array_map($get,$ids)===$expected, 'resolved dispute on replay');
    echo "PASS: disputed stock, index and visibility untouched until resolution\n";

    $writes = 0;
    $countWrites = static function ($sql) use ($lookup, &$writes) {
        if (str_contains($sql,$lookup) && preg_match('/^\s*(UPDATE|INSERT|DELETE|REPLACE)\b/i',$sql)) $writes++;
        return $sql;
    };
    add_filter('query', $countWrites);
    $check(lavka_stock_index_error([$a,$a,$b,$c,$d,$held], true)===null && !$writes, 'no redundant index writes');
    remove_filter('query',$countWrites);
    $wpdb->query("UPDATE $lookup SET stock_quantity=0 WHERE product_id=$a");
    $leaseChecks = 0;
    $guard = static function () use (&$leaseChecks) { return ++$leaseChecks === 1; };
    $check(lavka_stock_index_error([$a],true,$guard)==='STOCK_LEASE_LOST' &&
        (int)$get($a)['stock_quantity']===0, 'lease lost before update');
    $check(lavka_stock_index_error([$a],true)===null && $get($a)===$expected['TEST-A'], 'quantity alone');
    update_post_meta($c, '_manage_stock', 'no');
    $wpdb->query("UPDATE $lookup SET stock_quantity=NULL,stock_status='outofstock' WHERE product_id=$c");
    $check(lavka_stock_index_error([$c],false)===null && $get($c)['stock_status']==='outofstock', 'status opt-out');
    $check(lavka_stock_index_error([$c],true)===null && $get($c)['stock_quantity']===null &&
        $get($c)['stock_status']==='instock', 'unmanaged quantity left alone');
    // Simulate an interrupted write between the initial read and the final check.
    $wpdb->query("UPDATE $lookup SET stock_quantity=NULL WHERE product_id=$a");
    $ignore = static function ($sql) use ($lookup) {
        return str_starts_with($sql,"UPDATE $lookup AS l ") ? "UPDATE $lookup SET stock_quantity=0 WHERE 1=0" : $sql;
    };
    add_filter('query', $ignore);
    $check(lavka_stock_index_error([$a],true)==='STOCK_LOOKUP_NOT_CONFIRMED','zero affected is not a successful write');
    remove_filter('query',$ignore);
    $check(lavka_stock_index_error([$a],true)===null && $get($a)===$expected['TEST-A'], 'null quantity repaired');

    $bulk = static function () {
        $req = new WP_REST_Request('POST','/lavka/v1/stock/bulk');
        $req->set_header('Content-Type','application/json');
        $req->set_body(wp_json_encode(['upd_status'=>true, 'items'=>[
            ['sku'=>'TEST-A','stocks'=>[['location_slug'=>'local-stock','qty'=>7]]],
        ]]));
        return rest_do_request($req);
    };
    wp_set_current_user((int)get_users(['role'=>'administrator','fields'=>'ID','number'=>1])[0]);
    $wpdb->query("UPDATE $lookup SET stock_quantity=1 WHERE product_id=$a");
    $check($bulk()->get_status()===200 && $get($a)===$expected['TEST-A'], 'bulk import rechecks unchanged stock');
    add_post_meta($a, '_stock', 50);
    $check(lavka_stock_index_error([$a],true)==='STOCK_LOOKUP_NOT_CONFIRMED' &&
        $get($a)===$expected['TEST-A'], 'duplicate metadata not used');
    $check($bulk()->get_status()===500, 'bulk import reports unconfirmed stock');
    wp_set_current_user(0);
    $wpdb->delete($lookup, ['product_id'=>$b]);
    $check(lavka_stock_index_error([$b],true)==='STOCK_LOOKUP_NOT_CONFIRMED' && !$get($b), 'missing row not fabricated');
    echo "PASS: idempotent replay, quantity, ownership, unmanaged stock, ambiguous metadata and missing index\n";
})();
