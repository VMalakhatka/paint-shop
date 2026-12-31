<?php
// Run the scheduled callback, page reader and stock writer against in-memory WP and Java.
if (PHP_SAPI !== 'cli') exit;
const ABSPATH = __DIR__, MINUTE_IN_SECONDS = 60, HOUR_IN_SECONDS = 3600, DAY_IN_SECONDS = 86400;
const OLD_TO = '2026-01-30T11:15:00Z', START = '2026-01-30T00:00:00Z', END_TO = '2026-01-31T00:15:00Z';
function check($ok, $why) { if (!$ok) throw new RuntimeException($why); }
function add_action($name, $cb) { $GLOBALS['hooks'][$name] = $cb; }
function add_filter(...$args) {}
function register_activation_hook(...$args) {}
function register_deactivation_hook(...$args) {}
function __($s) { return $s; }
function apply_filters($key, $value) { return $value; }
function wp_parse_args($options, $defaults) { return $options + $defaults; }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value) {
    if ($key === ($GLOBALS['rejectOption'] ?? null)) return false;
    $GLOBALS['options'][$key] = $value;
    return true;
}
function delete_option($key) { unset($GLOBALS['options'][$key]); }
function wp_timezone() { return new DateTimeZone('UTC'); }
function wp_clear_scheduled_hook($name) { unset($GLOBALS['next'][$name]); }
function wp_schedule_single_event($ts, $name) { $GLOBALS['next'][$name] = $ts; }
function lavka_ecosystem_lock_acquire() {
    check(empty($GLOBALS['locked']), 'lock leaked');
    $GLOBALS['locked'] = true;
    return ['ok' => true, 'token' => 'test'];
}
function lavka_ecosystem_lock_release($token) {
    check($token === 'test' && $GLOBALS['locked'], 'wrong lock');
    $GLOBALS['locked'] = false;
}
function get_term($id) { return (object)['term_id' => $id, 'name' => "store$id", 'slug' => "store$id"]; }
function get_terms() { return [get_term(11), get_term(22)]; }
function get_term_meta($id) { return [(string)$id]; }
function wc_get_product_id_by_sku($sku) { return ['A' => 1, '0' => 2][$sku]; }
function wc_format_decimal($v, $precision) { return number_format($v, $precision, '.', ''); }
function wp_set_object_terms(...$args) {}
function lavka_stock_index_error($ids, $status, $guard) {
    check($ids && $status, 'movement index batch');
    return $GLOBALS['indexError'] ?? null;
}
function get_post_meta($id, $key) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function update_post_meta($id, $key, $val) {
    if (!empty($GLOBALS['rejectStock']) || get_post_meta($id, $key) === $val) return false;
    $GLOBALS['meta'][$id][$key] = $val;
    return true;
}
function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags | JSON_THROW_ON_ERROR); }
function wp_html_excerpt($s, $length) { return substr($s, 0, $length); }
function is_wp_error($v) { return $v instanceof WP_Error; }
class WP_Error { function get_error_message() { return 'timeout'; } }
function wp_remote_retrieve_response_code($r) { return $r[0]; }
function wp_remote_retrieve_body($r) { return $r[1]; }
function wp_remote_post($url, $args) {
    global $queue, $requests;
    $requests[] = json_decode($args['body'], true, 512, JSON_THROW_ON_ERROR);
    $reply = array_shift($queue);
    check($reply && str_ends_with($url, '/' . $reply[0]), 'unexpected request: ' . $url);
    [, $body, $status] = $reply;
    if ($body instanceof Throwable) throw $body;
    if ($body instanceof WP_Error) return $body;
    return [$status, is_string($body) ? $body : wp_json_encode($body)];
}
$wpdb = new class {
    public $prefix = 'test_', $last_error = '', $insert_id = 0, $full = '', $logs = [];
    function get_var($sql) { return $this->full; }
    function update($table, $data, $where) { $this->logs[$where['id'] - 1] = $data; }
    function insert($table, $data) { $this->logs[] = $data; $this->insert_id++; }
};
foreach (['core', 'warehouse-map', 'rest-api', 'sync-java-query', 'full-stock-trace', 'admin-ui'] as $file) {
    require dirname(__DIR__) . '/inc/' . $file . '.php';
}
$options = [LAVKA_AUTO_MOV_OPTION => ['enabled'=>true, 'mode'=>'interval'], LAVKA_LAST_TO_OPTION => OLD_TO];
function movement($skus = ['A'], $page = 0, $last = true, $to = END_TO) {
    return ['movements', ['page'=>$page, 'last'=>$last, 'serverFrom'=>START, 'serverTo'=>$to,
        'items'=>array_map(fn($sku) => ['sku'=>$sku], $skus)], 200];
}
function stock($sku = 'A', $qty = 5) {
    return ['sku'=>$sku, 'lines'=>[['id'=>11, 'qty'=>$qty], ['id'=>22, 'qty'=>0]]];
}
function query(...$items) { return ['query', ['items'=>$items], 200]; }
function runAuto(...$steps) {
    global $queue, $requests, $hooks, $wpdb, $locked, $next;
    $queue = $steps;
    $requests = $next = [];
    $before = count($wpdb->logs);
    $hooks['lavka_auto_pull_movement']();
    check(!$queue && !$locked && isset($next['lavka_auto_pull_movement']), 'response sequence, unlock and next run');
    check(count($wpdb->logs) === $before + 1, 'one journal entry');
    return end($wpdb->logs);
}

foreach (['2026-01-30T12:15:00Z', END_TO] as $end) {
    $log = runAuto(movement(['A'], 0, true, $end), ['query', '<html>Unavailable</html>', 503]);
    check($log['status'] === 'ERR' && str_contains($log['message'], 'STOCK page=1: JAVA_HTTP_503'), 'nested 503');
    check(get_option(LAVKA_LAST_TO_OPTION) === OLD_TO && $requests[0]['from'] === START, 'do not advance across midnight');
}
foreach ([
    [['movements', '{', 200]], [['movements', [], 503]], [movement([], 0, false)],
    [['movements', ['last'=>true, 'serverTo'=>END_TO, 'items'=>(object)[]], 200]],
    [movement(), ['query', new RuntimeException('fixture'), 0]],
    [movement(['A'], 1)], [movement([''])], [movement(['A'], 0, true, 'not a date')],
    [movement(['A'], 0, null)], [movement(), ['query', '{', 200]], [movement(), ['query', new WP_Error(), 0]],
    [movement(), query()], [movement(), query(stock('0'))], [movement(['A','0']), query(stock())],
    [movement(['A','0']), query(stock(), stock('0', 'bad'))],
    [movement(), query(['sku'=>'A', 'lines'=>[['id'=>11, 'qty'=>1]]])],
    [movement(), query(['sku'=>'A', 'lines'=>[['id'=>11], ['id'=>22, 'qty'=>0]]])],
] as $index => $steps) {
    $log = runAuto(...$steps);
    check($log['status'] === 'ERR' && empty($meta) && get_option(LAVKA_LAST_TO_OPTION) === OLD_TO
        && !str_contains($log['message'], 'fixture'), "invalid response $index");
}

$rejectStock = true;
$log = runAuto(movement(), query(stock()));
check($log['status'] === 'ERR' && get_option(LAVKA_LAST_TO_OPTION) === OLD_TO, 'write refused');
$rejectStock = false;

$indexError = 'STOCK_LOOKUP_NOT_CONFIRMED';
$log = runAuto(movement(), query(stock()));
check($log['status'] === 'ERR' && get_option(LAVKA_LAST_TO_OPTION) === OLD_TO
    && $meta[1]['_stock'] === '5.000', 'written stock but unconfirmed index must not advance movement cursor');
$indexError = null;

$beforeMidnight = '2026-01-30T23:59:59.999Z';
$log = runAuto(movement(['A'], 0, false, $beforeMidnight), query(stock()), movement(['0'], 1), query());
check($log['updated'] === 1 && $log['status'] === 'ERR' && json_decode($log['errors'], true)['failedPage'] === 2, 'confirmed prefix');
check($meta[1]['_stock'] === '5.000' && !isset($meta[2]) && get_option(LAVKA_LAST_TO_OPTION) === OLD_TO, 'partial write, same checkpoint');
$log = runAuto(movement(['A'], 0, false, $beforeMidnight), query(stock()), movement(['0'], 1), query(stock('0', 0)));
check($requests[0]['page'] === 0 && $requests[0]['from'] === START && $requests[3]['skus'] === ['0'], 'replay window and literal zero SKU');
check($log['status'] === 'OK' && $log['updated'] === 2 && $meta[2]['_stock'] === '0.000', 'replay and explicit zero stock');
check(get_option(LAVKA_LAST_TO_OPTION) === $beforeMidnight, 'conservative boundary across pages');

$fromMovement = $meta;
$meta = [];
$queue = [query(stock(), stock('0', 0))];
$trace = new Lavka_Full_Stock_Trace();
$full = lavka_sync_java_query_and_apply(['A', '0'], [], $trace);
$trace->pause();
check($full['ok'] && $full['processed'] === 2 && $meta === $fromMovement, 'same per-location and total values as full stock');

$rejectOption = LAVKA_LAST_TO_OPTION;
check(runAuto(movement([]))['status'] === 'ERR', 'cannot save cursor');
$rejectOption = null;
check(runAuto(movement([]))['status'] === 'OK' && get_option(LAVKA_LAST_TO_OPTION) === END_TO, 'valid empty last page');
$queue = [movement(), query(stock('A', 99))];
check(lavka_sync_java_movement_apply_loop(['dry'=>true, 'from'=>START])['ok'], 'preview');
check($meta[1]['_stock'] === '5.000' && get_option(LAVKA_LAST_TO_OPTION) === END_TO, 'preview does not write');
$queue = [movement(['A'], 0, true, '2026-02-01T01:00:00Z'), query(stock())];
check(lavka_sync_java_movement_apply_loop(['from'=>START])['ok'] && get_option(LAVKA_LAST_TO_OPTION) === END_TO,
    'explicit manual range does not acknowledge the automatic window');

unset($options[LAVKA_LAST_TO_OPTION]);
$wpdb->full = OLD_TO;
runAuto(movement(), ['query', [], 503]);
$wpdb->full = END_TO;
check(!get_option(LAVKA_LAST_TO_OPTION), 'first failure is not a successful cursor');
check(runAuto(movement(), query(stock()))['status'] === 'OK' && $requests[0]['from'] === START, 'pin first start despite newer full run');
check(!get_option('lavka_sync_movement_pending_from') && get_option(LAVKA_LAST_TO_OPTION) === END_TO, 'initial window closed');
echo "Movement: errors, partial pages, midnight replay, dry run, lock and checkpoint OK\n";
