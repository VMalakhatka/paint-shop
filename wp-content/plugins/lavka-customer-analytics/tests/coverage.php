<?php
/** Synthetic orders, dictionary and aggregate database only. */
if (PHP_SAPI !== 'cli') exit;
ob_start();
require __DIR__ . '/event-delivery.php';
ob_end_clean();
require_once dirname(__DIR__,2) . '/paint-shop-ux/inc/search-intent.php';
function wp_verify_nonce($value,$action) { return $value==='test' && in_array($action, ['lca_observe/'.$GLOBALS['expected'], 'lca_page/checkout'], true); }
$n=0;
$admin=false; $caps=[]; $checkout_fixture=false; $fixture_user=7; $fixture_roles=['customer'];
$options['lca_settings']['enabled']=true;
$_SERVER['HTTP_USER_AGENT']='Mozilla/5.0';
$_SERVER['REQUEST_URI']='/search/private@example.invalid/';
$_POST=[];
$wp_query=(object)['found_posts'=>0];
$_GET=['catalog_search'=>'фарби для скла private@example.invalid'];
Lavka_Customer_Analytics::assets();
check(str_contains($inline,'miss_glass.test') && !str_contains($inline,'private@') && !str_contains($inline,'скла'),'Fixed signatures only, also on pretty permalinks');
$_GET['brand']='xx';
Lavka_Customer_Analytics::assets();
check(str_contains($inline,'miss_filtered.test') && !str_contains($inline,'miss_glass'),'Filters separated');
$_GET=['catalog_search'=>'P 050 015'];
Lavka_Customer_Analytics::assets();
check(str_contains($inline,'miss_sku.test') && !str_contains($inline,'050'),'SKU not stored');
$test_query_vars=['paged'=>2];
Lavka_Customer_Analytics::assets();
check(!str_contains($inline,'"observation":'),'Skip pagination');
$test_query_vars=[];
$wp_query->found_posts=10;
Lavka_Customer_Analytics::assets();
check(str_contains($inline,'search_found.test'),'Search with results');
$_GET=[];
$checkout_fixture=true;
Lavka_Customer_Analytics::assets();
check(str_contains($inline,'checkout_open.test'),'Checkout signature');
$expected='miss_glass';
$wpdb->queries=[];
$_POST=['observation'=>'miss_glass.test','grant_saved'=>'1'];
foreach (['denied','granted',''] as $choice) {
    $_COOKIE['lca_consent']=$choice;
    Lavka_Delivery_Health::observe();
}
$_COOKIE['lca_consent']='granted_v2';
$_POST['retry']='1'; Lavka_Delivery_Health::observe(); unset($_POST['retry']);
$caps=['manage_options'=>true]; Lavka_Delivery_Health::observe(); $caps=[];
$_SERVER['HTTP_SEC_PURPOSE']='prefetch'; Lavka_Delivery_Health::observe(); unset($_SERVER['HTTP_SEC_PURPOSE']);
$_SERVER['HTTP_USER_AGENT']='Googlebot'; Lavka_Delivery_Health::observe(); $_SERVER['HTTP_USER_AGENT']='Mozilla/5.0';
unset($_POST['grant_saved']);
foreach (['miss_glass.tampered','order_prepared.test','miss_not_a_topic.test','miss_clay.test','private@example.invalid',[]] as $entry) {
    $_POST['observation']=$entry;
    Lavka_Delivery_Health::observe();
}
Lavka_Delivery_Health::save();
check(!$wpdb->queries,'Legacy/denied/absent permission, bots, retries, staff, invalid signatures and unknown labels skipped');
$_POST=['observation'=>'miss_glass.test','grant_saved'=>'1'];
try { Lavka_Customer_Analytics::flush(); } catch (SentBatch $ok) {}
$expected='checkout_open';
$_POST=['observation'=>'checkout_open.test'];
Lavka_Delivery_Health::observe();
$order=new WC_Order(1001);
$_POST=['lca_attribution'=>'{"tag_loaded":false,"device":"mobile","source":"google"}'];
Lavka_Customer_Analytics::snapshot($order);
check($order->get_meta('_lca_device')==='mobile' && !$order->get_meta('_lca_tag_loaded'),'Tag state is aggregate only');
$order->meta['_pc_wfp_verified']='preserve';
$_COOKIE['lca_consent']='denied';
Lavka_Customer_Analytics::resume(1001);
Lavka_Customer_Analytics::snapshot(new WC_Order(1002));
Lavka_Customer_Analytics::snapshot($order);
check($order->meta===['_pc_wfp_verified'=>'preserve'],'Withdrawal clears old attribution only on the resumed order');
$_COOKIE['lca_consent']='granted_v2';
$_POST=['lca_attribution'=>'{"tag_loaded":true,"device":"desktop"}'];
Lavka_Customer_Analytics::snapshot($order);
Lavka_Customer_Analytics::resume(1001);
$_POST=[]; $_COOKIE['lca_consent']='granted';
Lavka_Customer_Analytics::snapshot($order);
check(!$order->meta_exists('_lca_device') && !$order->meta_exists('_lca_kind') && $order->get_meta('_lca_consent')==='granted','Basic restart cannot inherit detailed data');
$order->customer=$fixture_user;
$wc->cart->row=['data'=>new WC_Product()];
Lavka_Order_Events::capture($order->get_id(), [], $order);
$result=Lavka_Order_Events::success(['result'=>'success'], $order->get_id());
check(isset($result['lca_purchase']), 'Successful checkout hands off a purchase once');
Lavka_Order_Events::success(['result'=>'success'], $order->get_id());
Lavka_Delivery_Health::save();
check(count($wpdb->queries)===1,'Batched upsert');
foreach (['miss_glass','grant_saved','checkout_open','order_tag_ready','order_tag_wait','order_prepared','order_accepted'] as $code)
    check(str_contains($wpdb->queries[0],"'$code',1"),'One observation for '.$code);
$caps=['manage_options'=>true];
$wpdb->rows=[['metric'=>'miss_glass','hits'=>5],['metric'=>'miss_clay','hits'=>8],['metric'=>'miss_fake','hits'=>90]];
$html=view_health($report);
check(strpos($html,'Polymer clay')<strpos($html,'Glass paints') && !str_contains($html,'miss_fake') && str_contains($html,'<td>8</td>'),'Only known topics sorted by demand');
check(!str_contains($html,'private@') && !str_contains($html,'050'),'No raw query rendered');
echo "PASS: $n consent, resume and unmet demand checks\n";
