<?php
/** Real AJAX handler with an in-memory transactional fixture. No HTTP, DB or WP bootstrap. */
if (PHP_SAPI !== 'cli') exit;
ob_start();
require __DIR__ . '/coverage.php';
ob_end_clean();

$n=0; $caps=[]; $fixture_user=0; $expected='checkout_open';
$options['lca_observation_schema']='1';
$wc->session=new Session;
$_COOKIE=['lca_consent'=>'granted_v2'];
$_SERVER['HTTP_USER_AGENT']='Mozilla/5.0';
Lavka_Delivery_Health::save();
$wpdb=new class {
    public $prefix='test_', $commands=[], $counts=[], $keys=[], $before=null, $fail=false;
    function prepare($sql,...$params) {return vsprintf(str_replace('%s',"'%s'",$sql),$params);}
    function query($sql) {
        $this->commands[]=$sql;
        if ($sql==='SET TRANSACTION READ WRITE') return 0;
        if ($sql==='START TRANSACTION') { $this->before=[$this->keys,$this->counts]; return 0; }
        if ($sql==='ROLLBACK') { [$this->keys,$this->counts]=$this->before; $this->before=null; return 0; }
        if ($sql==='COMMIT') { $this->before=null; return 0; }
        if (str_starts_with($sql,'INSERT IGNORE INTO test_lca_observation_receipts')) {
            if (!preg_match("/UNHEX\\('([a-f0-9]{64})'\\)/",$sql,$m)) throw new RuntimeException('Invalid receipt SQL');
            if (isset($this->keys[$m[1]])) return 0;
            $this->keys[$m[1]]=true;
            return 1;
        }
        if (str_starts_with($sql,'INSERT INTO test_lca_health')) {
            if ($this->fail) return false;
            preg_match_all("/'2026-12-20','([a-z0-9_]+)',([0-9]+)/",$sql,$rows,PREG_SET_ORDER);
            foreach($rows as $item) $this->counts[$item[1]]=($this->counts[$item[1]]??0)+(int)$item[2];
            return count($rows);
        }
        throw new RuntimeException('Unexpected SQL');
    }
};
function collect_observation($token, $retry=false, $only=false) {
    $_POST=['batch'=>$token,'observation'=>'checkout_open.test','grant_saved'=>'1',
        'retry'=>$retry?'1':'0','observation_only'=>$only?'1':'0'];
    try { Lavka_Customer_Analytics::flush(); } catch (SentBatch $response) { return $response->body; }
    throw new RuntimeException('No response');
}
$once=str_repeat('1',32);
$lost=str_repeat('2',32);
$broken=str_repeat('3',32);
$before=collect_observation($once);
check($before['observation_saved'] && !$before['events'],'Observations persist even with an empty Woo queue');
$wc->session=new Session;
collect_observation($once,true);
collect_observation($once);
check($wpdb->counts===['checkout_open'=>1,'grant_saved'=>1], 'A missing reply and overlapping batches do not double count');
add_fixture();
$reply=collect_observation($lost,true);
check($reply['observation_saved'] && $wpdb->counts['observation_retry']===1,'First request never reached PHP');
check(count($wc->session->get(Lavka_Customer_Analytics::QUEUE))===1,'Late read cannot drain a new cart mutation');
$wpdb->fail=true;
$reply=collect_observation($broken);
check(!$reply['observation_saved'] && count($reply['events'])===1 && count($wpdb->keys)===2 && $wpdb->before===null,
    'Failed upsert rolls back receipt and preserves the cart response');
$wpdb->fail=false;
$cache=$wc->session->data;
check(collect_observation($broken,true,true)['observation_saved'], 'Retry after a database fault');
check($cache===$wc->session->data,'Counter-only retry cannot consume a cart or a purchase');
check($wpdb->counts===['checkout_open'=>3,'grant_saved'=>3,'observation_retry'=>2], 'One recovery per newly delivered batch');
$pageKey=str_repeat('e',32);
$_POST=['batch'=>$pageKey,'page_check'=>'checkout.test.011','observation'=>'checkout_open.test'];
check(Lavka_Delivery_Health::observe()===true, 'Both measurements in the same transaction');
$_POST['retry']='1';
check(Lavka_Delivery_Health::observe()===true && $wpdb->counts['page_checkout_011']===1 &&
    $wpdb->counts['checkout_open']===4, 'Page checks and form views deduplicated together');
$attempts=count($wpdb->commands);
foreach (['denied','granted',''] as $choice) {
    $_COOKIE['lca_consent']=$choice;
    collect_observation(str_repeat('7',32),true);
}
$_COOKIE['lca_consent']='granted_v2';
foreach ([[], 'invalid', ''] as $invalid) collect_observation($invalid,true);
check(count($wpdb->commands)===$attempts, 'No receipt writes without permission or a valid retry key');
$all=implode(' ',$wpdb->commands);
foreach ([$once,$broken,$lost,'checkout_open.test','@','SKU'] as $secret) check(!str_contains($all,$secret), 'No raw client fields');
echo "PASS: $n observation recovery assertions\n";
