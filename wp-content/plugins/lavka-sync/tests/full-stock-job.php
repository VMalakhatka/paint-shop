<?php
// Offline coordinator test with the real PHP worker, Java response validator and progress journal.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
define('MINUTE_IN_SECONDS', 60);
define('LAVKA_BATCH_MIN', 10);
define('LAVKA_ECOSYSTEM_LOCK_OPTION', 'lease');
require dirname(__DIR__) . '/inc/full-stock-trace.php';
require dirname(__DIR__) . '/inc/sync-java-query.php';
require dirname(__DIR__) . '/inc/full-stock-job.php';

function check($ok, $why) { if (!$ok) throw new RuntimeException($why); }
function __($s, $domain) { return $s; }
function add_action($k, $f) { $GLOBALS['hooks'][$k] = $f; }
function wp_next_scheduled($k) { return $GLOBALS['events'][$k] ?? false; }
function wp_schedule_single_event($t,$k) { $GLOBALS['events'][$k] = $t; return true; }
function wp_clear_scheduled_hook($k) { unset($GLOBALS['events'][$k]); }
function wp_doing_cron() { return true; }
function wp_cache_delete($key,$group) {}
function wp_generate_uuid4() { static $n = 0; return 'job-' . ++$n; }
function get_option($k) { return $GLOBALS['opts'][$k] ?? false; }
function delete_option($k) { unset($GLOBALS['opts'][$k]); }
function add_option($k,$v) { return !get_option($k) && update_option($k,$v); }
function update_option($k,$v) {
    if (get_option($k) === $v) return false;
    $GLOBALS['opts'][$k] = $v;
    return true;
}
function lavka_get_auto_full_cfg() { return ['batch'=>200]; }
function lavka_calc_next_ts($cfg) { return $GLOBALS['next']; }
function lavka_ecosystem_lock_get() { return get_option('lease'); }
function lavka_ecosystem_lock_is_stale($lock) { return !empty($lock['expired']); }
function lavka_ecosystem_lock_acquire() {}
function lavka_sync_lock_acquire() {
    $l = lavka_ecosystem_lock_get();
    if ($l && !lavka_ecosystem_lock_is_stale($l)) return ['ok'=>false];
    update_option('lease',['token'=>'own']);
    return ['ok'=>true,'token'=>'own'];
}
function lavka_sync_lock_release($t) { check(lavka_full_stock_owns($t),'foreign lease'); delete_option('lease'); }
function lavka_get_skus_slice() { return array_map(fn($i) => "SKU-$i",range(1,$GLOBALS['size'])); }
function lavka_sync_release_memory() {}
function wp_html_excerpt($s,$n) { return substr($s,0,$n); }
function lavka_log_write($row) { global $wpdb; $wpdb->rows[]=$row; return count($wpdb->rows); }
function lavka_sync_get_options() { return []; }
function lavka_map_collect() { return [['term_id'=>1,'codes'=>['1']]]; }
function wp_json_encode($v) { return json_encode($v); }
function lavka_sync_debug_log($s) {}
function is_wp_error($v) { return false; }
function wp_remote_retrieve_response_code($v) { return isset(json_decode($v)->code) ? 409 : 200; }
function wp_remote_retrieve_body($v) { return $v; }
function wp_remote_post($url,$params) {
    global $requests,$mode;
    check(wp_next_scheduled(LAVKA_STOCK_TICK),'recovery must be scheduled before IO');
    $list=json_decode($params['body'],true)['skus'];
    $requests[]=$list[0];
    if (in_array($mode, ['conflict', 'conflict-index'], true) && in_array('SKU-1', $list, true)) {
        return json_encode(['code'=>'STOCK_SKU_AMBIGUOUS','indexes'=>[0,2,6,9,175]]);
    }
    if ($mode==='all') return json_encode(['code'=>'STOCK_SKU_AMBIGUOUS','indexes'=>array_keys($list)]);
    if ($mode==='again') return json_encode(['code'=>'STOCK_SKU_AMBIGUOUS','indexes'=>[0]]);
    if ($mode==='invalid') return json_encode(['code'=>'STOCK_SKU_AMBIGUOUS','indexes'=>$GLOBALS['bad']]);
    if ($mode==='partial'  && $list[0]==='SKU-1') array_pop($list);
    if ($mode==='lost') update_option('lease',['token'=>'foreign']);
    return json_encode(['items'=>array_map(fn($s)=>['sku'=>$s,'lines'=>[['id'=>1,'qty'=>1]]],$list)]);
}
function lavka_write_stock_for_sku($sku,$lines,$flags) {
    global $mode, $written;
    if ($mode==='crash' && $sku==='SKU-8855') throw new RuntimeException('fixture');
    $written[$sku]=($written[$sku]??0)+1;
    return ['sku'=>$sku,'found'=>true,'product_id'=>(int)substr($sku,4)];
}
function lavka_stock_index_error($ids, $status, $guard) {
    check($ids && $ids[0]>0 && $status && $guard(), 'verify scheduled batch under lock');
    if (in_array($GLOBALS['mode'], ['conflict', 'conflict-index'], true)) {
        check(!array_intersect([1,3,7,10,176],$ids), 'disputed items reached the stock index');
    }
    return in_array($GLOBALS['mode'], ['index', 'conflict-index'], true) ? 'STOCK_LOOKUP_NOT_CONFIRMED' : null;
}
function fire($hook=LAVKA_STOCK_TICK) {
    wp_clear_scheduled_hook($hook);
    $GLOBALS['hooks'][$hook]();
}
$wpdb=new class {
    public $rows=[], $prefix='wp_', $last_error='';
    function update($t,$data,$where) {
        $i=$where['id']-1;
        if (isset($where['status']) && $this->rows[$i]['status']!==$where['status']) return;
        $this->rows[$i]=array_merge($this->rows[$i],$data);
    }
};
$next=time()+86400;
check(lavka_stock_query_skus([' X','X ','  ', '0'])===['X','0'],'frozen SKU normalization');
$mode='crash'; $size=37220; $written=[]; $requests=[];
fire('lavka_auto_pull_all');
for ($i=0; $i<8; ++$i) fire();
$job=get_option(LAVKA_STOCK_JOB);
check($job['processed']===8800 && $job['pages']===187 && $job['attempts']===1,'44 confirmed before crash');
check(!lavka_ecosystem_lock_get() && wp_next_scheduled(LAVKA_STOCK_TICK),'released on exception');
wp_clear_scheduled_hook(LAVKA_STOCK_TICK);
fire('init');
check(wp_next_scheduled(LAVKA_STOCK_TICK),'lost recovery event repaired');
$mode='ok';
update_option('lease',['token'=>'foreign']);
fire('lavka_auto_pull_all');
check(get_option(LAVKA_STOCK_JOB)===$job && count($requests)===45,'busy calendar event cannot reset a job');
delete_option('lease');
for ($i=0; $i<50 && wp_next_scheduled(LAVKA_STOCK_TICK); ++$i) fire();
$last=end($wpdb->rows);
check($last['status']==='OK' && $last['updated']===37220 && count($written)===37220,'full coverage');
check(count($requests)===188 && $requests[45]==='SKU-8801' && $written['SKU-8800']===1,'only unfinished page re-read');
check(!get_option(LAVKA_STOCK_JOB) && wp_next_scheduled('lavka_auto_pull_all')===$next,'calendar preserved');

$size=209; $mode='conflict'; $written=[]; $requests=[];
fire('lavka_auto_pull_all');
$last=end($wpdb->rows);
$details=json_decode($last['errors'],true);
check($last['status']==='ERR' && $last['updated']===204 && $details['conflict_count']===5,'retain 5 disputes, publish 204');
check($requests===['SKU-1','SKU-2','SKU-201'] && count($written)===204 && max($written)===1,'retry only remaining reads once, continue next page');
foreach ([1,3,7,10,176] as $i) check(!isset($written["SKU-$i"]), 'conflict touched');
check(!get_option(LAVKA_STOCK_JOB) && str_contains($last['message'],'STOCK_SKU_AMBIGUOUS'),'report partial not success');
// A split response must not mask a subsequent Woo verification failure.
$size=209; $mode='conflict-index'; $written=[]; $requests=[];
fire('lavka_auto_pull_all');
$job=get_option(LAVKA_STOCK_JOB);
check($job['last_error']==='STOCK_LOOKUP_NOT_CONFIRMED' && !$job['completed'] && !$job['failed']
    && !$job['processed'] && empty($job['details']['conflict_count']), 'failed index keeps split page pending');
$mode='conflict';
fire();
$last=end($wpdb->rows);
check(!get_option(LAVKA_STOCK_JOB) && $last['status']==='ERR' && $last['updated']===204
    && json_decode($last['errors'],true)['conflict_count']===5 && count($written)===204,
    'count the disputed page only once after successful index retry');
echo "Split batch verified after index retry, disputed IDs excluded\n";

$size=10; $mode='all'; $written=[]; $requests=[];
fire('lavka_auto_pull_all');
check(!$written && count($requests)===1 && end($wpdb->rows)['status']==='ERR','entire page disputed');
foreach ([[],[-1],[0,0],[10],[1.5],['1'],(object)['1'=>1]] as $bad) {
    $mode='invalid'; $requests=[];
    fire('lavka_auto_pull_all'); fire(); fire(); fire();
    check(!$written && count($requests)===3 && end($wpdb->rows)['status']==='ERR','invalid indexes must fail closed');
}
$mode='again'; $requests=[];
fire('lavka_auto_pull_all'); fire(); fire(); fire();
check(!$written && count($requests)===6 && end($wpdb->rows)['status']==='ERR','second conflict never loops');
echo "5 ambiguous positions retained, 204 confirmed, invalid and repeated conflicts blocked\n";
$size=209; $mode='partial'; $written=[];
fire('lavka_auto_pull_all'); fire(); fire();
check(!$written && get_option(LAVKA_STOCK_JOB)['attempts']===3,'reject partial page before writing');
fire();
$last=end($wpdb->rows);
check($last['status']==='ERR' && $last['updated']===9 && str_contains($last['message'],'failedPages=1'),'failed page not counted or reported as OK');
$size=5; $mode='index'; $written=[];
fire('lavka_auto_pull_all');
$job=get_option(LAVKA_STOCK_JOB);
check(!$job['completed'] && !$job['processed'] && $job['last_error']==='STOCK_LOOKUP_NOT_CONFIRMED',
    'index failure must not confirm a page');
$mode='ok';
fire();
check(!get_option(LAVKA_STOCK_JOB) && $written['SKU-1']===2 && end($wpdb->rows)['updated']===5,
    'retry index error with same page, confirm only once');
$mode='lost'; $written=[];
fire('lavka_auto_pull_all');
check(!$written && lavka_ecosystem_lock_get()['token']==='foreign','lost lease during Java call');
delete_option('lease');
$next=0;
fire();
check(!get_option(LAVKA_STOCK_JOB) && !wp_next_scheduled(LAVKA_STOCK_TICK) && !$written,'disable cancels recovery');
echo "37,220/37,220 items, 187 pages, recovery from page 45; retry limit, lease loss and disable OK\n";
