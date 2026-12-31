<?php
/** Offline classic Woo hook sequences. No DB, customer, order creation, session or HTTP. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
define('ARRAY_A', 'ARRAY_A');
$n = 0;
$hooks = [];
$options = ['lca_settings'=>['enabled'=>true,'measurement_id'=>'G-TEST1234'], 'lca_delivery_schema'=>'1'];
function check($ok, $message) { if (!$ok) throw new RuntimeException($message); ++$GLOBALS['n']; }
function get_option($name, $default=false) {
    if (!empty($GLOBALS['settings_fail'])) throw new RuntimeException('fixture');
    return $GLOBALS['options'][$name] ?? $default;
}
function current_user_can($cap) { return empty($GLOBALS['shopper']) && $cap === 'manage_options'; }
function absint($value) { return abs((int)$value); }
function wp_unslash($value) { return stripslashes($value); }
function wp_date($pattern) { return '2026-12-22'; }
function add_action($name, $cb, $priority=10, $args=1) {
    if (is_array($cb) && in_array($cb[0], ['Lavka_Checkout_Outcomes','Lavka_Delivery_Health'], true))
        $GLOBALS['hooks'][$name][$priority][implode('::',$cb)] = [$cb, $args];
}
function add_filter(...$args) { add_action(...$args); }
function apply_filters($name, $value, ...$args) {
    $items = $GLOBALS['hooks'][$name] ?? [];
    ksort($items);
    foreach ($items as $group) foreach ($group as [$callback,$count])
        $value = $callback(...array_slice([$value, ...$args], 0, $count));
    return $value;
}
function do_action($name, ...$args) {
    $items = $GLOBALS['hooks'][$name] ?? [];
    ksort($items);
    foreach ($items as $group) foreach ($group as [$callback,$count])
        $callback(...array_slice($args, 0, $count));
}
class WP_Error {
    public array $errors=[];
    function __construct(public bool $invalid=false) {}
    function has_errors() { return $this->invalid || !empty($this->errors); }
    function get_error_data($key) { return []; }
}
$wpdb = new class {
    public $prefix='test_', $last_error='', $queries=[], $rows=[];
    function prepare($sql,...$params) { return vsprintf(str_replace('%s',"'%s'",$sql),$params); }
    function query($sql) { $this->queries[]=$sql; return 1; }
    function get_results($sql,$mode) { return $this->rows; }
};
require dirname(__DIR__).'/lavka-customer-analytics.php';
function result(array $codes): void {
    global $wpdb;
    check(!$wpdb->queries, 'No early writes');
    do_action('shutdown');
    do_action('shutdown');
    check(count($wpdb->queries) === ($codes ? 1 : 0), 'At most one upsert');
    if (!$codes) return;
    $sql = array_pop($wpdb->queries);
    check(substr_count($sql, "('2026-12-22'") === count($codes) && !str_contains($sql, 'private'), 'Only expected codes, no identifiers or messages');
    foreach ($codes as $code) check(str_contains($sql, "('2026-12-22','$code',1)"), $code);
}
function begin_attempt(): void { do_action('woocommerce_before_checkout_process'); }
function validated(bool $bad=false): void { do_action('woocommerce_after_checkout_validation', $_POST, new WP_Error($bad)); }
function processed(): void { do_action('woocommerce_checkout_order_processed', 99, $_POST, new stdClass); }
function error_notice(): void {
    check(apply_filters('woocommerce_add_error','private message') === 'private message','Error passes through unchanged');
}
function gateway_result(array $payload): void {
    check(apply_filters('woocommerce_payment_successful_result',$payload,99) === $payload,'Preserve gateway result');
}
$_SERVER['REQUEST_METHOD']='POST';
$_POST=['billing_email'=>'private@example.invalid','checkout_success'=>'1'];
$_COOKIE=[];
$success=['checkout_attempt','checkout_success'];
$failure=['checkout_attempt','checkout_failed'];
$validation=[...$failure,'checkout_validation'];
$unknown=['checkout_attempt','checkout_incomplete'];
$handoff=['result'=>'success','redirect'=>'/private/order','extra'=>['fixture']];

// Exclude unrelated notices, pay-for-order, direct client codes, non-POST and totals-only updates.
error_notice(); processed(); gateway_result($handoff);
foreach (array_unique([...$success,...$validation,...$unknown]) as $code) Lavka_Delivery_Health::record($code);
Lavka_Delivery_Health::checkout_outcome('checkout_attempt');
Lavka_Delivery_Health::checkout_outcome('private');
result([]);
$_SERVER['REQUEST_METHOD']='GET'; begin_attempt(); result([]);
$_SERVER['REQUEST_METHOD']='POST';
$_POST['woocommerce_checkout_update_totals']=''; begin_attempt(); validated(true); error_notice(); result([]);
unset($_POST['woocommerce_checkout_update_totals']);

// Woo may add several notices and clear them before sending the failure JSON.
begin_attempt(); validated(true); error_notice(); error_notice(); result($validation);
begin_attempt(); error_notice(); validated(); result($validation);
begin_attempt(); error_notice(); result($failure); // Empty cart or exception before validation.
begin_attempt(); validated(); error_notice(); result($failure); // Customer / order creation.
begin_attempt(); validated(); processed(); error_notice(); result($failure);
begin_attempt(); validated(); processed(); gateway_result(['result'=>'failure']); result($failure);
begin_attempt(); validated(); processed(); gateway_result(['result'=>'success','redirect'=>'']); result($unknown);
begin_attempt(); gateway_result($handoff); result($unknown); // No processed checkout.
begin_attempt(); validated(); processed(); result($unknown); // Silent gateway exit.

// Neither order cookies nor a paid status are required. A redirect is a hand-off only.
begin_attempt(); begin_attempt(); validated(); processed(); gateway_result($handoff); gateway_result($handoff); result($success);
$_COOKIE=['lca_consent'=>'denied'];
$_POST['woocommerce_checkout_place_order']='1';
begin_attempt(); validated(); processed();
check(apply_filters('woocommerce_checkout_no_payment_needed_redirect','/private/thanks') === '/private/thanks','Preserve standard form redirect');
result($success);
begin_attempt(); validated(); processed(); do_action('pc_folio_cod_outcome','accepted');
do_action('pc_folio_cod_outcome','success'); gateway_result($handoff);
result([...$success,'cod_accepted','cod_success']);
do_action('pc_folio_cod_outcome','replay'); result(['cod_replay']);
$options['lca_settings']['enabled']=false; begin_attempt(); validated(true); result([]);
$options['lca_settings']['enabled']=true; $options['lca_delivery_schema']='0'; begin_attempt(); result([]);
$options['lca_delivery_schema']='1'; $settings_fail=true; begin_attempt(); result([]); $settings_fail=false;
$range=['startDate'=>'2026-12-21','endDate'=>'2026-12-22'];
$wpdb->rows=[['metric'=>'cod_success','hits'=>1]];
check(!isset(Lavka_Delivery_Health::summary($range)['checkout_attempt']), 'No false zero before rollout');
$wpdb->rows[]=['metric'=>'checkout_attempt','hits'=>3];
$wpdb->rows[]=['metric'=>'checkout_success','hits'=>3];
$totals=Lavka_Delivery_Health::summary($range);
check($totals['checkout_success']===3 && $totals['checkout_attempt']===3 && $totals['checkout_failed']===0 &&
    $totals['checkout_incomplete']===0 && $totals['checkout_validation']===0, 'Observed range supplies zeros');
check(!isset($totals['form_observed']), 'No invented browser coverage before rollout');
$_SERVER['HTTP_USER_AGENT']='Test mobile browser';
$_COOKIE=['lca_consent'=>'granted_v2'];
begin_attempt(); result($unknown); // Staff never included in the consent diagnostics.
$shopper=true;
foreach (['denied','granted',''] as $choice) {
    $_COOKIE=['lca_consent'=>$choice];
    $_POST['lca_attribution']='{"tag_loaded":true}';
    begin_attempt(); validated(true); result($validation);
}
$_COOKIE=['lca_consent'=>'granted_v2'];
foreach ([['{"tag_loaded":true,"private":"private"}','form_ready'],
    ['{"tag_loaded":false}','form_wait'],['{"tag_loaded":false,"tag_failed":true}','form_error'],
    ['{"tag_loaded":1}','form_missing'],[str_repeat('x',1025),'form_missing'],[[], 'form_missing']] as [$input,$code]) {
    $_POST['lca_attribution']=is_string($input)?addslashes($input):$input;
    begin_attempt(); begin_attempt(); validated(true); result([...$validation,'form_observed',$code]);
}
unset($_POST['lca_attribution']);
begin_attempt();validated();do_action('woocommerce_checkout_order_processed');gateway_result($handoff);
result([...$success,'form_observed','form_missing']);
$_SERVER['HTTP_USER_AGENT']='Googlebot';begin_attempt();result($unknown);
$shopper=false;
$wpdb->rows[]=['metric'=>'form_observed','hits'=>1];
$wpdb->rows[]=['metric'=>'form_error','hits'=>1];
$totals=Lavka_Delivery_Health::summary($range);
check($totals['form_error']===1 && $totals['form_ready']===0 && $totals['form_missing']===0,'Only measured statuses have zeros');
echo "PASS: $n checkout health checks\n";
