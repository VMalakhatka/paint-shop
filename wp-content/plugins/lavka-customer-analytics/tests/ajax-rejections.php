<?php
/** Offline WordPress dispatch, HTTP response and shared counter tests. No network or database. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
define('DOING_AJAX', true);
define('WP_ADMIN', true);
define('ARRAY_A', 'ARRAY_A');
$n = 0;
$options = ['lca_settings'=>['enabled'=>true,'measurement_id'=>'G-TEST1234'], 'lca_delivery_schema'=>'1'];
function check($ok, $message) { if (!$ok) throw new RuntimeException($message); ++$GLOBALS['n']; }
function get_option($name, $default=false) {
    if (!empty($GLOBALS['settings_fail'])) throw new RuntimeException('fixture');
    return $GLOBALS['options'][$name] ?? $default;
}
function is_user_logged_in() { return $GLOBALS['logged_in'] ?? false; }
function has_action($action) { return $action === 'wp_ajax_test_private' ? 10 : false; }
function current_user_can($cap) { return $cap === 'manage_options'; }
function absint($value) { return abs((int)$value); }
function wp_date($pattern) { return '2026-12-30'; }
function add_action($name, $cb, $priority=10, $args=1) {
    if (is_array($cb) && in_array($cb[0], ['Lavka_Ajax_Rejections','Lavka_Delivery_Health'], true))
        $GLOBALS['hooks'][$name][$priority][implode('::',$cb)] = [$cb, $args];
}
function add_filter(...$args) { add_action(...$args); }
function did_action($name) { return (int)isset($GLOBALS['ran'][$name]); }
function doing_action($name) { return $name === ($GLOBALS['running'] ?? ''); }
function do_action($name, ...$args) {
    $items = $GLOBALS['hooks'][$name] ?? [];
    ksort($items);
    foreach ($items as $group) foreach ($group as [$callback,$count])
        $callback(...array_slice($args, 0, $count));
}
$wpdb = new class {
    public $prefix='test_', $last_error='', $queries=[], $rows=[];
    function prepare($sql,...$params) { return vsprintf(str_replace('%s',"'%s'",$sql),$params); }
    function query($sql) { $this->queries[]=$sql; return 1; }
    function get_results($sql,$mode) { return $this->rows; }
};

$_SERVER['SCRIPT_NAME'] = '/wp-admin/admin-ajax.php';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_COOKIE = ['lca_consent'=>'denied'];
require dirname(__DIR__).'/lavka-customer-analytics.php';
check(isset($hooks['check_ajax_referer'], $hooks['shutdown'][5], $hooks['shutdown'][10]), 'Real plugin boot and shutdown order');

function request_case($action, int $status, ?string $expected, array $checks=[], bool $dispatch=true, bool $same=true): void {
    global $wpdb, $ran;
    Lavka_Ajax_Rejections::boot();
    $_REQUEST = ['action'=>$action, 'nonce'=>'private-token', 'message'=>'private-fields'];
    $_SERVER['HTTP_SEC_FETCH_SITE'] = $same ? 'same-origin' : 'cross-site';
    $ran = ['admin_init'=>true];
    if ($dispatch) $ran['wp_ajax_nopriv_' . $action] = true;
    http_response_code($status);
    if ($dispatch) $GLOBALS['running'] = 'wp_ajax_nopriv_' . $action;
    foreach ($checks as $result) do_action('check_ajax_referer','private-check',$result);
    if ($dispatch) $GLOBALS['running'] = '';
    check(!$wpdb->queries, 'No early writes');
    do_action('shutdown');
    do_action('shutdown');
    check(http_response_code() === $status, 'Original status preserved');
    check(count($wpdb->queries) === ($expected ? 1 : 0), 'At most one upsert for ' . ($expected ?? 'ignored'));
    if (!$expected) return;
    $sql = array_pop($wpdb->queries);
    check(str_contains($sql, "('2026-12-30','$expected',1)") && substr_count($sql, "('2026-12-30'") === 1
        && !str_contains($sql, 'private'), "Only the fixed label $expected");
}
request_case('pc_cart_update_item',403,'ajax_403_cart_nonce',[false]);
request_case('pc_cart_adjust',403,'ajax_403_cart_other',[false,2]);
request_case('pc_bulk_add_to_cart',400,'ajax_400_cart_other',[1]);
request_case('pc_set_alloc_pref',403,'ajax_403_stock_nonce',[false]);
request_case('pcoe_cart_to_draft',400,'ajax_400_account_unbound',[],false);
request_case('lca_issue',400,'ajax_400_issue_other',[1]);
request_case('lca_events',403,'ajax_403_events_nonce',[false]);
request_case('heartbeat',403,'ajax_403_pulse_other');
request_case('mcloud_task_heartbeat',400,'ajax_400_mcloud_unbound',[],false);
request_case('mcloud_all_task_statuses',403,'ajax_403_media_nonce',[false]);
request_case('lts_full_job_status',400,'ajax_400_sync_unbound',[],false);
request_case('pcoe_manager',403,'ajax_403_manager_nonce',[false]);
request_case('pcoe_maker_event',403,'ajax_403_maker_nonce',[false]);
request_case('test_private',400,'ajax_400_members_unbound',[],false);
request_case('test_private',400,null,[],false,false);
request_case('private@example.invalid',403,'ajax_403_other_nonce',[false],true,false);
request_case('private-query',400,'ajax_400_other_unbound',[],false);
request_case('private-query',400,null,[],false,false);
request_case('private-query',403,null,[],false,false);
request_case(null,400,'ajax_400_other_missing',[],false);
request_case(['private'],400,'ajax_400_other_missing',[],false);
request_case([],400,null,[],false,false);
request_case(str_repeat('x',100),400,null,[],false);
$running='admin_init';
request_case('pc_cart_adjust',400,'ajax_400_cart_other',[],false);
request_case('pc_cart_adjust',403,'ajax_403_cart_other',[false],false);
$running='';
$_SERVER['REQUEST_METHOD']='GET';
request_case('pnpm_search_recipient_points',403,'ajax_403_ship_nonce',[false]);
request_case('psu_catalog_suggest',400,'ajax_400_search_other');
foreach ([200,302,404,409,429,500] as $status) request_case('pc_cart_update_item',$status,null,[false]);
$_SERVER['REQUEST_METHOD']='OPTIONS';
request_case('pc_cart_update_item',403,null,[false]);
$_SERVER['REQUEST_METHOD']='POST';
$_SERVER['SCRIPT_NAME']='/index.php';
request_case('pc_cart_update_item',403,null,[false]);
$_SERVER['SCRIPT_NAME']='/wp-admin/admin-ajax.php';
$options['lca_settings']['enabled']=false;
request_case('heartbeat',403,null,[false]);
$options['lca_settings']['enabled']=true;
$settings_fail = true;
request_case('heartbeat',403,null,[false]);
$settings_fail = false;
Lavka_Delivery_Health::record('ajax_403_cart_nonce');
foreach (['ajax_200_cart_nonce','ajax_403_private_nonce','ajax_400_cart_private','ajax_400_cart_nonce_more'] as $bad) {
    check(!Lavka_Ajax_Rejections::valid($bad), 'Invalid label rejected');
    Lavka_Delivery_Health::ajax_rejected($bad);
}
Lavka_Delivery_Health::save();
check(!$wpdb->queries,'Server-only labels cannot be forged via record or unknown values');
foreach (Lavka_Ajax_Rejections::GROUPS as $group) foreach (Lavka_Ajax_Rejections::REASONS as $reason) {
    $code = "ajax_400_{$group}_{$reason}";
    check(strlen($code) <= 24 && Lavka_Ajax_Rejections::valid($code), 'Fits the health schema');
}
$wpdb->rows = [['metric'=>'ajax_403_cart_nonce','hits'=>4], ['metric'=>'ajax_403_private_nonce','hits'=>1]];
$stats = Lavka_Delivery_Health::summary(['startDate'=>'2026-12-30','endDate'=>'2026-12-30']);
check($stats === ['ajax_403_cart_nonce'=>4], 'Only observed valid AJAX metrics are reported');
echo "PASS: $n AJAX rejection checks\n";
