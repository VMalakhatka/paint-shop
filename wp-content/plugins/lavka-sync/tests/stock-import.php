<?php
// Offline test of the actual Java response writer and CSV worker, with in-memory WordPress stores.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
define('ARRAY_A', 'ARRAY_A');
require dirname(__DIR__) . '/inc/core.php';
require dirname(__DIR__) . '/inc/sync-java-query.php';
require dirname(__DIR__, 3) . '/mu-plugins/stock-sync-to-woo.php';

function check($ok, $why) { if (!$ok) throw new RuntimeException($why); }
function add_action(...$args) {}
function add_filter(...$args) {}
function register_activation_hook(...$args) {}
function wc_get_product_id_by_sku($sku) { return 7; }
function wc_format_decimal($v, $decimals) { return number_format($v, $decimals, '.', ''); }
function is_wp_error($v) { return false; }
function sanitize_title($v) { return $v; }
function get_term($id, $tax) {
    $slug = [11 => 'left', 22 => 'right'][$id] ?? '';
    return $slug ? (object)['term_id' => $id, 'slug' => $slug] : null;
}
function get_terms($args) { return [11, 22]; }
function get_term_by($field, $slug, $tax) {
    return get_term(['left' => 11, 'right' => 22][$slug] ?? 0, $tax);
}
function get_post_meta($id, $key, $single) {
    $GLOBALS['reads'][] = $key;
    return $GLOBALS['meta'][$key] ?? '';
}
function update_post_meta($id, $key, $value) {
    global $meta, $writes, $reject;
    $writes[] = $key;
    if ($reject === true || $reject === $key || ($meta[$key] ?? null) === $value) return false;
    $meta[$key] = $value;
    return true;
}
function wp_set_object_terms($id, $terms, $tax, $append) {
    check($tax === 'location' && $append, 'must preserve previous locations');
    $GLOBALS['attachments'][] = $terms;
}
function lavka_sync_get_options() { return []; }
function lavka_map_collect() { return [['term_id'=>11,'codes'=>['A']], ['term_id'=>22,'codes'=>['B']]]; }
function wp_json_encode($v) { return json_encode($v); }
function wp_remote_retrieve_response_code($v) { return 200; }
function wp_remote_retrieve_body($v) { return $v; }
function wp_remote_post($url, $args) {
    return json_encode(['items'=>[['sku'=>'ITEM', 'total'=>-14, 'lines'=>$GLOBALS['java']]]]);
}
function apply_filters($key, $value) { return $value; }
function taxonomy_exists($tax) { return false; }
function lavka_stock_index_error($ids, $status, $guard = null) {
    check($ids === [7], 'check only the accepted IDs in this slice');
    $GLOBALS['indexChecks'][] = $status;
    return $GLOBALS['indexError'] ?? null;
}
function csv(array $lines, array $opts = []) {
    global $wpdb;
    $wpdb = new class {
        public $prefix = 'wp_', $data = [], $deleted = [];
        function prepare($sql, $args) { return $args; }
        function get_results() { return $this->data; }
        function query($args) { $this->deleted = $args; }
    };
    foreach ($lines as [$loc, $qty]) $wpdb->data[] = ['sku'=>'ITEM', 'location_slug'=>$loc, 'qty'=>$qty];
    return (new ReflectionMethod(PC_Stock_Sync_Woo::class, 'run_sync'))->invoke(new PC_Stock_Sync_Woo(), $opts + [
        'dry'=>false, 'upd_status'=>true, 'batch'=>20, 'sku_prefix'=>'', 'delete_rows'=>true,
        'hard_loop_sec'=>20, 'hard_request_sec'=>20, 'duplicate_slug_meta'=>true,
    ]);
}
$reject = false;
$meta = ['_stock_at_right'=>'99', '_stock_at_99'=>'99', '_stock_at_0'=>'99'];
$writes = $reads = $attachments = [];
$java = [['id'=>11, 'qty'=>-18], ['id'=>22, 'qty'=>4]];
$r = lavka_sync_java_query_and_apply(['ITEM'], ['dry'=>true]);
check(empty($GLOBALS['indexChecks']), 'dry run never writes index');
check($r['results'][0]['total'] === 4.0 && !$reads && !$writes && !$attachments, 'full Java preview, no reads/writes');
$r = lavka_sync_java_query_and_apply(['ITEM']);
check($meta['_stock'] === '4.000' && $meta['_stock_status'] === 'instock', 'standalone Java positive total');
check($meta['_stock_at_11'] === '-18.000' && $meta['_stock_at_22'] === '4.000', 'preserve signed values');
check(!$reads && $attachments === [[11,22]], 'full batch uses mapped locations once');
$r = lavka_write_stock_for_sku('ITEM', [['location_slug'=>'left','qty'=>2.25]], []);
check($r['total'] === 6.25 && $meta['_stock_at_0'] === '99', 'partial slug import, ignore stale and duplicate keys');
$r = csv([['left',-1], ['unknown',90]]);
check($r['sum_by_sku']['ITEM'] === 4.0 && $meta['_stock_at_left'] === '-1.000', 'CSV only counts recognized terms');
check($wpdb->deleted === ['ITEM','left'], 'preserve unprocessed rows');
$r = csv([['right',0]]);
check($meta['_stock_status'] === 'outofstock' && $meta['_stock'] === '0.000', 'zero replaces previous quantity');

// Load the real MU handlers after the standalone fallback assertions.
require dirname(__DIR__, 3) . '/mu-plugins/pc-stock-availability.php';
$writes = $reads = $attachments = [];
$meta['_sku'] = 'ITEM';
$java = [['id'=>11, 'qty'=>3], ['id'=>22, 'qty'=>-2]];
$r = lavka_sync_java_query_and_apply(['ITEM']);
check($meta['_stock'] === '3.000' && $meta['_stock_status'] === 'instock', 'full Java, MU publication');
check(!array_intersect($reads, ['_stock_at_11', '_stock_at_22']), 'no extra location reads for full batches');
$writes = [];
$r = lavka_sync_java_query_and_apply(['ITEM']);
check($r['results'][0]['lines'] === [] && !in_array('_stock', $writes, true), 'unchanged values do not signal a write failure');
$java = [['id'=>22,'qty'=>4]];
$meta['_stock_status'] = 'outofstock';
$r = lavka_sync_java_query_and_apply(['ITEM'], ['upd_status'=>false]);
check(end($GLOBALS['indexChecks']) === false, 'status setting reaches verification');
check($meta['_stock'] === '7.000' && $meta['_stock_status'] === 'outofstock', 'partial Java packet keeps previous warehouse and status flag');
$r = lavka_write_stock_for_sku('ITEM', [['id'=>22,'qty'=>6], ['location_slug'=>'right','qty'=>-5]], []);
check($r['total'] === 3.0 && $meta['_stock_at_22'] === '-5.000', 'one effective value per location');
$r = csv([['right',2], ['right',4]], ['upd_status'=>false]);
check($meta['_stock'] === '7.000' && $meta['_stock_status'] === 'outofstock', 'CSV split by SKU, duplicate aliases and status flag');
$meta['_sku'] = 'P-050-014';
$meta['_stock_status'] = 'instock';
$writes = $attachments = [];
$r = lavka_sync_java_query_and_apply(['ITEM'], ['dry'=>true]);
$c = csv([['right',20]], ['dry'=>true]);
check(!$writes && !$attachments && !$wpdb->deleted, 'preview does not mutate data');
check($c['sum_by_sku']['ITEM'] === 0.0 && $r['results'][0]['total'] === 0.0, 'preview respects a sales ban');
$r = lavka_sync_java_query_and_apply(['ITEM']);
$c = csv([['right',20]]);
check($c['sum_by_sku']['ITEM'] === 0.0 && $r['results'][0]['total'] === 0.0, 'publish returns blocked total');
check($meta['_stock'] === '0.000' && $meta['_stock_status'] === 'outofstock' && $meta['_stock_at_22'] === '20.000', 'hold keeps signed balances and prevents sale');
$reject = true;
$meta['_sku'] = 'ITEM';
$writes = $attachments = [];
$r = lavka_write_stock_for_sku('ITEM', [['id'=>22,'qty'=>9]], ['attach_terms'=>true]);
check(!in_array('_stock', $writes, true) && !$attachments && $r['lines'][0]['error'] === 'stock_write_failed', 'blocked writes cannot publish');
$r = lavka_sync_java_query_and_apply(['ITEM']);
check(!$r['ok'] && $r['diagnostic'] === 'WOO_STOCK_LINE_FAILED', 'blocked writes fail the movement batch');
$c = csv([['right',9]]);
check(!in_array('_stock', $writes, true) && !$wpdb->deleted && !$c['processed_rows'], 'denied CSV writes stay in staging');
$reject = '_stock';
$r = lavka_sync_java_query_and_apply(['ITEM']);
check(!$r['ok'] && $r['diagnostic'] === 'WOO_STOCK_LINE_FAILED', 'aggregate failures must stop the movement cursor');
$c = csv([['right',9]]);
check(!$wpdb->deleted && !$c['processed_rows'], 'keep staging rows if the total cannot be written');
$reject = false;
$indexError = 'STOCK_LOOKUP_WRITE_FAILED';
$c = csv([['right',9]]);
check(!$wpdb->deleted && !$c['ok'] && $c['error']===$indexError, 'keep staging rows on index error');
$indexError = null;
$c = csv([['right',9]]);
check($wpdb->deleted === ['ITEM','right'] && $c['ok'], 'staging replay acknowledges confirmed slice');
echo "Java and CSV stock import, partial updates, previews and sale blocks OK\n";
