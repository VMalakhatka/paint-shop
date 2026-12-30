<?php
/** Synthetic HTML, local counters and fake Woo session only. */
if (PHP_SAPI !== 'cli') exit;
ob_start();
require __DIR__ . '/event-delivery.php';
ob_end_clean();
function wp_verify_nonce($value, $action) {
    return $value === 'test' && in_array($action, ['lca_page/home', 'lca_observe/checkout_open'], true);
}
$n=0; $caps=[]; $admin=false; $fixture_user=0; $fixture_roles=[]; $maker_enabled=false;
$front_fixture=true; $checkout_fixture=false;
$_SERVER=['HTTP_USER_AGENT'=>'Mozilla/5.0', 'REQUEST_URI'=>'/'];
$_GET=$_POST=$_REQUEST=[];
$wp_query=(object)['found_posts'=>12];
$options['lca_settings']['enabled']=true;
$wpdb->queries=[];
Lavka_Customer_Analytics::assets();
check(str_contains($inline,'"pageProbe":"home.test"') && str_contains($inline,'takePageCheck'), 'Signed homepage check in the early configuration');
check($footer_marker[2]===PHP_INT_MAX, 'Marker is at the end of the footer');
ob_start();
$footer_marker[1]();
$end=ob_get_clean();
check(str_contains($end,'hidden id="lca-page-end"'), 'Non-visible marker');
if (($argv[1]??'')==='--fixture') { echo json_encode(compact('inline','end')); exit; }
$_GET=['catalog_search'=>'synthetic'];
Lavka_Customer_Analytics::assets();
check(str_contains($inline,'"pageProbe":"catalog.test"'), 'Search on the homepage gets separate checks');
$_GET=[];
$_POST=['observation_only'=>'1','page_check'=>'home.test.111'];
foreach (['denied','granted',''] as $cookie) {
    $_COOKIE=['lca_consent'=>$cookie];
    Lavka_Delivery_Health::observe();
}
$_COOKIE=['lca_consent'=>'granted_v2'];
$caps=['manage_options'=>true]; Lavka_Delivery_Health::observe(); $caps=[];
$_SERVER['HTTP_SEC_PURPOSE']='prefetch'; Lavka_Delivery_Health::observe(); unset($_SERVER['HTTP_SEC_PURPOSE']);
$_SERVER['HTTP_USER_AGENT']='Testbot'; Lavka_Delivery_Health::observe(); $_SERVER['HTTP_USER_AGENT']='Mozilla';
foreach (['home.test.1111','other.test.011','home.bad.010','home.test.301','home.test.111/hidden','staff.test.101',[]] as $entry) {
    $_POST['page_check']=$entry;
    Lavka_Delivery_Health::observe();
}
Lavka_Delivery_Health::record('page_home_111');
Lavka_Delivery_Health::save();
check(!$wpdb->queries, 'Skip unsigned / invalid data, staff, bots, prefetch and insufficient consent');
$wc->session=null;
$_POST=['observation_only'=>'1','page_check'=>'home.test.001'];
try { Lavka_Customer_Analytics::flush(); } catch (SentBatch $sent) {check(!$sent->body['events'], 'No commerce payload');}
$wc->session=new Session;
$_POST=['page_check'=>'home.test.111','observation'=>'checkout_open.test'];
Lavka_Delivery_Health::observe();
$_POST['retry']='1'; Lavka_Delivery_Health::observe();
Lavka_Delivery_Health::save();
check(count($wpdb->queries)===1, 'One aggregate insert');
foreach (['page_home_001','page_home_111','checkout_open'] as $code)
    check(str_contains($wpdb->queries[0], "'$code',1"), 'One observation per signal group');
$caps=['manage_options'=>true];
$wpdb->rows=[];
foreach (['page_home_111'=>5, 'page_home_011'=>2,'page_catalog_000'=>1,'ajax_403_cart_nonce'=>2,
    'page_unknown_000'=>99, 'page_checkout_201'=>90, 'ajax_403_bad_nonce'=>20] as $metric=>$hits)
    $wpdb->rows[]=compact('metric','hits');
$html=preg_replace('/>\s+</','><',view_health($report));
foreach (['Page checks received'=>8,'Pages missing at least one signal'=>3, 'End of page marker missing'=>3,
    'Storefront supervisor did not start'=>1,'jQuery unavailable at the check'=>1,'Home page · Checked'=>7,
    'Home page · Missing a signal'=>2,'Cart · Missing a signal'=>'—','HTTP 403 · Cart · Security token check failed'=>2] as $label=>$hits)
    check(str_contains($html, ">$label</th><td>$hits</td>"), 'Admin report '.$label);
check(!str_contains($html,'bad_nonce') && !str_contains($html,'page_unknown'), 'Unknown groups stay private');
echo "PASS: $n page check and admin summary assertions\n";
