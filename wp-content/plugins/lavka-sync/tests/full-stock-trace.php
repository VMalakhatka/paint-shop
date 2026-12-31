<?php
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
require dirname(__DIR__) . '/inc/full-stock-trace.php';
require dirname(__DIR__) . '/inc/sync-java-query.php';

function check($ok, string $reason): void { if (!$ok) throw new RuntimeException($reason); }
function wp_html_excerpt($s, $n) { return substr(strip_tags($s), 0, $n); }
function lavka_log_write($row) { global $wpdb; $wpdb->rows[] = $row; return count($wpdb->rows); }
function lavka_sync_get_options() { return ['java_base_url'=>'unused', 'api_token'=>'not for logs']; }
function lavka_map_collect() { return [['term_id'=>1, 'codes'=>['A']]]; }
function wp_json_encode($v) { return json_encode($v); }
function lavka_sync_debug_log($s) {}
function wp_remote_post($url,$args) { global $wpdb; check(str_contains(end($wpdb->rows)['message'],'stage=JAVA_STOCK_QUERY'),'query stage'); return []; }
function is_wp_error($v) { return false; }
function wp_remote_retrieve_response_code($v) { return 200; }
function wp_remote_retrieve_body($v) { return '{"items":[{"sku":"A-7","lines":[{"id":1,"qty":2}]}]}'; }
function lavka_write_stock_for_sku($sku,$lines,$flags) {
    global $wpdb, $mode;
    check(str_contains(end($wpdb->rows)['message'],'stage=APPLY_WOO_STOCK'),'apply stage');
    if ($mode === 'fatal' && str_contains(end($wpdb->rows)['message'], 'page=2/3'))
        trigger_error('Maximum execution time of 90 seconds exceeded; private data', E_USER_ERROR);
    return ['sku'=>$sku,'found'=>true,'product_id'=>7];
}
function lavka_stock_index_error($ids, $status, $guard) {
    global $wpdb;
    check($ids===[7] && str_contains(end($wpdb->rows)['message'],'stage=VERIFY_WOO_STOCK'),'verification stage');
    return null;
}
$wpdb = new class {
    public $rows = [];
    public $prefix = 'wp_';
    function update($t,$data,$where) {
        $i = $where['id'] - 1;
        $this->rows[$i] = array_merge($this->rows[$i],$data);
        return 1;
    }
};
$mode = $argv[1] ?? '';
$trace = new Lavka_Full_Stock_Trace();
$trace->page(1,3);
$res = lavka_sync_java_query_and_apply(['A-7'], [], $trace);
$trace->pageDone($res['processed'],$res['not_found']);
$trace->page(2,3);
if ($mode === 'fatal') {
    // Registered after the trace: observe what its real PHP shutdown callback persisted.
    register_shutdown_function(static function() use ($wpdb) { echo json_encode($wpdb->rows); });
    lavka_sync_java_query_and_apply(['A-7'], [], $trace);
    exit(3);
}
$trace->pageFailed('JAVA_HTTP_503');
$trace->page(3,3);
$res = lavka_sync_java_query_and_apply(['A-7'], [], $trace);
$trace->pageDone($res['processed'],$res['not_found']);
$trace->finish('finished','{}');
$trace->shutdown();
check(count($wpdb->rows)===1 && $wpdb->rows[0]['status']==='ERR','one terminal row for partial run');
check($wpdb->rows[0]['updated']===2 && str_contains($wpdb->rows[0]['message'],'firstFailure=2:JAVA_HTTP_503'),'confirmed counters and first error');
$ok = new Lavka_Full_Stock_Trace();
$ok->page(1,1); $ok->pageDone(1,0); $ok->finish('finished','{}'); $ok->shutdown();
check($wpdb->rows[1]['status']==='OK','success stays OK');
exec(escapeshellarg(PHP_BINARY).' -d display_errors=0 -d log_errors=0 '.escapeshellarg(__FILE__).' fatal', $lines, $exit);
$rows = json_decode(implode("\n",$lines),true);
check($exit !== 0 && count($rows ?? [])===1,'subprocess died with a durable row');
$row = $rows[0];
check($row['status']==='ERR' && $row['updated']===1,'only finished page counted');
foreach (['page=2/3','stage=APPLY_WOO_STOCK','currentSku=A-7','PHP_TIMEOUT_90S','at=full-stock-trace.php:'] as $s)
    check(str_contains($row['message'],$s),$s);
check(!str_contains(json_encode($row),'private data') && !str_contains(json_encode($row),'not for logs'),'no raw failure or credentials');
echo "Full stock progress, rejection and fatal shutdown: OK\n";
