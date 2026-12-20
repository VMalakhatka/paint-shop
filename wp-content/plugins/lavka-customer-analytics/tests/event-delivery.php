<?php
/** Isolated Woo fixture. No HTTP, real customer data or order creation. */
if (PHP_SAPI !== 'cli') exit;
ob_start();
require __DIR__.'/model.php';
ob_end_clean();
$n = 0;
class SentBatch extends RuntimeException {
    function __construct(public array $body) { parent::__construct(); }
}
function wp_send_json_success($body) { throw new SentBatch($body); }
function nocache_headers() {}
function check_ajax_referer($action,$key) {
    if ($action!=='lca_events'||$key!=='nonce') throw new RuntimeException('Unexpected nonce action');
}
function read_batch($token, $retry=false, $ack='') {
    $_POST=['batch'=>$token,'retry'=>$retry?'1':'0','received'=>$ack];
    try { Lavka_Customer_Analytics::flush(); } catch (SentBatch $result) { return $result->body; }
    throw new RuntimeException('No response');
}
$admin=false; $caps=[]; $fixture_user=7;
$options['lca_settings']['enabled']=true;
$wc->session=new Session;
$_COOKIE['lca_consent']='granted_v2';
$_REQUEST=['wc-ajax'=>'add_to_cart'];
$a=str_repeat('a',32); $b=str_repeat('b',32);
$cache=Lavka_Event_Delivery::LAST;
function add_fixture() {
    Lavka_Customer_Analytics::queue('add_to_cart',[Lavka_Customer_Analytics::item(new WC_Product(),1)]);
}
Lavka_Delivery_Health::save();
add_fixture();
$first=read_batch($a);
check(count($first['events'])===1 && strlen($first['receipt'])===32,'Receipt issued');
add_fixture();
check(read_batch($a,true)===$first,'Same browser batch after loss, same event ID');
$second=read_batch($b,false,$first['receipt']);
check(count($second['events'])===1 && $second['events'][0]['id']!==$first['events'][0]['id'],'Later cart edit not swallowed');
add_fixture();
$wc->session->set(Lavka_Order_Events::PENDING, [999=>['time'=>time()]]);
check(!read_batch($a,true)['events'] && count($wc->session->get(Lavka_Customer_Analytics::QUEUE))===1 &&
    $wc->session->get(Lavka_Order_Events::PENDING) && $wc->session->get($cache)['token']===$b, 'Old tab cannot drain fresh queues');
$wc->session->set(Lavka_Customer_Analytics::QUEUE, []);
$wc->session->set(Lavka_Order_Events::PENDING, []);
check(read_batch($a,false,'wrong')['events']===[] && $wc->session->get($cache),'Invalid receipt has no effect');
check(read_batch($a,false,$second['receipt'])['events']===[] && !$wc->session->get($cache),'Receipt clears cache');
check(!read_batch($b,true)['events'],'No duplicate after acknowledgement');
add_fixture();
read_batch($a);
$fixture_user=8;
check(!read_batch($a,true)['events'],'No replay to a different customer');
add_fixture(); read_batch($a);
$wc->session->data[$cache]['at']=time()-91;
check(!read_batch($a,true)['events'],'No replay outside the short window');
add_fixture();read_batch($a);
$wc->session->data[$cache]['cart'][0]['time']=time()-1801;
check(!read_batch($a,true)['events'],'Original event lifetime not extended');
add_fixture();read_batch($a);
$_COOKIE['lca_consent']='denied';
check(!read_batch($a,true)['events'] && !$wc->session->get($cache),'Withdrawal clears cache');
$_COOKIE['lca_consent']='granted';
add_fixture();
check(!isset(read_batch(['bad'])['receipt']) && !$wc->session->get($cache),'Legacy one-shot read for invalid or missing token');
$pending=Lavka_Order_Events::PENDING;
$order=$orders[60]=new WC_Order(60);
$order->customer=$fixture_user;
$order->method='wayforpay';
$order->status='pending';
$order->meta=['_lca_consent'=>'granted'];
$wc->session->set($pending,[60=>['time'=>time(),'purchase'=>true,'owner'=>$fixture_user,'card'=>true]]);
$buy=read_batch($a);
check(array_column($buy['events'],'name')===['purchase'] && $buy['waiting'],'Eligible checkout recovery');
check(!str_contains(json_encode($wc->session->data[$cache]),'SKU'),'No order items cached');
$order->paid=true; $order->status='processing'; $order->transaction='private-ref';
$order->meta['_pc_wfp_verified']=['reference'=>'private-ref','currency'=>'UAH','amount_cents'=>5000];
check(array_column(read_batch($a,true)['events'],'name')===['purchase'],'Retry cannot consume a new payment');
check(array_column(read_batch($b)['events'],'name')===['payment_confirmed'],'New payment still available');
$order->status='cancelled';
check(!read_batch($b,true)['events'],'Order eligibility rechecked');
$admin=true; $caps=['manage_options'=>true];
define('ARRAY_A','ARRAY_A');
function wp_date($pattern) { return '2026-12-20'; }
$options[Lavka_Delivery_Health::SCHEMA]='1';
$wpdb=new class {
    public $prefix='test_', $last_error='', $queries=[], $rows=[];
    function prepare($sql,...$params) {return vsprintf(str_replace('%s',"'%s'",$sql),$params);}
    function query($sql){ $this->queries[]=$sql; }
    function get_results($sql,$mode) {return $this->rows;}
};
Lavka_Delivery_Health::record('unknown-code');
Lavka_Delivery_Health::save();
Lavka_Delivery_Health::save();
check(count($wpdb->queries)===1,'One aggregate upsert');
$sql=$wpdb->queries[0];
check(str_contains($sql,"'batch_ack',2") && str_contains($sql,"'cart_queued',8") && str_contains($sql,'ON DUPLICATE KEY UPDATE'),'Delivery diagnostics updated');
foreach (['unknown-code','private-ref','SKU',$first['receipt'],$a] as $private) check(!str_contains($sql,$private),'Anonymous counters only');
$report=[['range'=>['startDate'=>'2026-12-13','endDate'=>'2026-12-19'],'orders'=>['total_created'=>5,'segments'=>[]]]];
function view_health($report) {ob_start(); require dirname(__DIR__).'/delivery-health-view.php'; return ob_get_clean();}
$html=view_health($report);
check(str_contains($html,'No consent marks') && str_contains($html,'<td>—</td>'),'No data distinct from no issues');
$wpdb->rows=[['metric'=>'issue_failed','hits'=>3]];
check(str_contains(view_health($report),'Check journal write errors'),'Actionable error warning');
$caps=[];
check(!view_health($report) && Lavka_Delivery_Health::summary($report[0]['range'])===null,'Private summary');
echo "PASS: $n delivery, recovery and health checks\n";
