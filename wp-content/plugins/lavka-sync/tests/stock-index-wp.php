<?php
/** Disposable integration fixture. wp eval-file .../tests/stock-index-wp.php */
if (!defined('WP_CLI') || !WP_CLI || DB_NAME !== 'stock_index_test'
    || wp_get_environment_type() !== 'local' || !WP_HTTP_BLOCK_EXTERNAL || !DISABLE_WP_CRON) {
    throw new RuntimeException('An isolated stock_index_test database is required');
}
global $wpdb;
$check = static function ($ok, $why) { if (!$ok) throw new RuntimeException($why); };
register_taxonomy('location', ['product']);
$term = static function ($name, $tax, $args = []) {
    $id = term_exists($name, $tax);
    if (!$id) $id = wp_insert_term($name, $tax, $args);
    if (is_wp_error($id)) throw new RuntimeException('fixture term');
    return (int)$id['term_id'];
};
$a = $term('Warehouse A', 'location');
$b = $term('Warehouse B', 'location');
update_term_meta($a, 'lavka_ext_codes', ['A']);
update_term_meta($b, 'lavka_ext_codes', ['B']);
$archive = $term('Я_НЕИСП', 'product_cat', ['slug'=>'a-neisp']);
$branch = $term('Archive branch', 'product_cat', ['parent'=>$archive]);
$hide = get_term_by('slug','outofstock','product_visibility');
$check($hide && $a !== $b, 'WooCommerce terms and two locations');
$prefix = 'LOCAL-' . wp_generate_password(8, false) . '-';
$ids = [];
$targets = [];
foreach (['stale','zero','hidden','archive','search','draft','change','failed','held','signed','readonly'] as $name) {
    $sku = $prefix . $name;
    $qty = in_array($name,['zero','signed','held'], true) ? 0 : 8;
    $product = new WC_Product_Simple();
    $product->set_name($sku);
    $product->set_sku($sku);
    $product->set_regular_price('30');
    $product->set_manage_stock(true);
    $product->set_stock_quantity($qty);
    if ($name==='search' || $name==='hidden') $product->set_catalog_visibility($name);
    $product->set_status($name==='draft' ? 'draft' : 'publish');
    if ($name==='archive') $product->set_category_ids([$branch]);
    $id = $ids[$name] = $product->save();
    update_post_meta($id,'_stock_at_'.$a, $name==='signed' ? -1 : ($qty ? 3 : 0));
    update_post_meta($id,'_stock_at_'.$b, $name==='signed' ? 1 : ($qty ? 5 : 0));
    $targets[$id] = ['sku'=>$sku,'total'=>$qty];
    if (in_array($name,['signed','held'],true)) continue;
    $wpdb->update($wpdb->wc_product_meta_lookup,['stock_quantity'=>($qty ? 0 : 7),
        'stock_status'=>($qty ? 'outofstock' : 'instock')],['product_id'=>$id]);
    if ($qty) wp_add_object_terms($id,(int)$hide->term_id,'product_visibility');
    else wp_remove_object_terms($id,(int)$hide->term_id,'product_visibility');
}
$read = static function ($id) use ($wpdb) {
    $r = $wpdb->get_row($wpdb->prepare("SELECT stock_quantity,stock_status FROM {$wpdb->wc_product_meta_lookup} WHERE product_id=%d", $id));
    return [(float)$r->stock_quantity,$r->stock_status,(bool)has_term('outofstock','product_visibility',$id)];
};
$test = array_intersect_key($targets, array_flip(array_slice($ids,0,6)));
$dirty = [0.0, 'outofstock', true];
$check($read($ids['stale'])===$dirty,'stale fixture');
$before = Lavka_Stock_Index::audit([$a,$b]);
$check($before['stock_term']>=2 && $read($ids['stale'])===$dirty,'read-only preview');
$check(Lavka_Stock_Index::reconcile($test,true)['fixed']===2,'repair both directions');
$check($read($ids['stale'])===[8.0,'instock',false] && $read($ids['zero'])===$dirty,'index + term');
$check(!wp_defer_term_counting(), 'restore term counting');
foreach (['archive','hidden','draft','search'] as $name) $check($read($ids[$name])===$dirty, 'excluded '.$name);
$check(!Lavka_Stock_Index::reconcile($test,true)['fixed'], 'idempotent');
$check((float)get_post_meta($ids['stale'],'_stock_at_'.$a,true)===3.0,'warehouse ledger unchanged');
$one = static fn($name) => [$ids[$name]=>$targets[$ids[$name]]];
$check(Lavka_Stock_Index::reconcile($one('readonly'),false)['fixed']===1
    && $read($ids['readonly'])===[8.0,'outofstock',true], 'status update opt-out');
update_post_meta($ids['change'],'_stock',0);
$check(Lavka_Stock_Index::reconcile($one('change'),true)['pending']===1 && $read($ids['change'])===$dirty,'newer quantity wins');
$guarded = false;
try { Lavka_Stock_Index::reconcile($one('failed'),true,static fn()=>false); }
catch (RuntimeException $e) { $guarded = $e->getMessage()==='STOCK_LEASE_LOST'; }
$check($guarded && $read($ids['failed'])===$dirty,'lost lease');
add_filter('pc_stock_held_skus', static fn($skus)=>array_merge($skus,[strtoupper($prefix.'held')]));
update_option(LAVKA_SYNC_OPTION,['java_base_url'=>'https://stock.invalid']);
$batch = ['stale','signed','held'];
$mode = 'ok';
add_filter('pre_http_request',static function ($val,$args,$url) use ($a,$b,$prefix,&$mode) {
    if (!str_starts_with($url,'https://stock.invalid/')) return $val;
    $items = [];
    if (str_ends_with($url,'/movements')) {
        $body = ['items'=>[['sku'=>$prefix.'failed']], 'last'=>true, 'serverTo'=>1900000000];
    } else {
        foreach (json_decode($args['body'], true)['skus'] as $sku) {
            $lines = [['id'=>$a,'qty'=>3],['id'=>$b,'qty'=>5]];
            if ($sku===$prefix.'signed') $lines=[['id'=>$a,'qty'=>-1],['id'=>$b,'qty'=>1]];
            $items[] = ['sku'=>$sku,'lines'=>$lines];
        }
        $body = ['items'=>$mode==='incomplete' ? [] : $items];
    }
    return ['response'=>['code'=>200], 'body'=>wp_json_encode($body)];
},10,3);
$wpdb->update($wpdb->wc_product_meta_lookup,['stock_quantity'=>0],['product_id'=>$ids['stale']]);
$skus = array_map(static fn($n)=>$prefix.$n,$batch);
$preview = lavka_sync_java_query_and_apply($skus,['dry'=>true]);
$check($preview['ok'] && !$preview['index'] && $read($ids['stale'])[0]===0.0,'Java preview');
$result = lavka_sync_java_query_and_apply($skus);
$check($result['ok'] && $result['index']['fixed']===1 && $result['index']['pending']===0,'automatic Java repair');
$check($read($ids['signed'])===[1.0,'instock',false] && $read($ids['held'])===$dirty,'signed and quality hold');
$check((float)get_post_meta($ids['held'],'_stock_at_'.$b,true)===5.0,'held stock preserved');
$check((float)get_post_meta($ids['signed'],'_stock_at_'.$a,true)===-1.0,'negative not overwritten');
$cursor='2026-01-01T00:00:00Z';
update_option(LAVKA_LAST_TO_OPTION,$cursor);
$mode='incomplete';
$r=lavka_sync_java_movement_apply_loop(['from'=>$cursor]);
$check(!$r['ok'] && get_option(LAVKA_LAST_TO_OPTION)===$cursor,'movement failure cannot advance cursor');
$mode='ok';
$r=lavka_sync_java_movement_apply_loop(['from'=>$cursor]);
$check($r['ok'] && get_option(LAVKA_LAST_TO_OPTION)!==$cursor && $read($ids['failed'])===[8.0,'instock',false],'movement recovery');
echo "Stock index: preview, repair, exclusions, stale inputs, guard, Java movement and quality hold OK\n";
