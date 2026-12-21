<?php
/** Fake hooks + aggregate DB only. No customers, Woo orders, network or browser required. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
define('ARRAY_A', 'ARRAY_A');
$n = 0;
$admin = false;
$hooks = [];
$options = ['lca_settings'=>['enabled'=>true, 'measurement_id'=>'G-TEST1234'], 'lca_delivery_schema'=>'1',
    'lca_issues_schema'=>'1', 'lca_issues_delivery_schema'=>'1'];
function check($ok, $message) { if (!$ok) throw new RuntimeException($message); $GLOBALS['n']++; }
function add_filter(...$args) {}
function add_action($name, $cb, $priority=10, $args=1) { $GLOBALS['hooks'][$name][$priority][] = $cb; }
function do_action($name, ...$args) {
    $items = $GLOBALS['hooks'][$name] ?? [];
    ksort($items);
    foreach ($items as $callbacks) foreach ($callbacks as $callback) $callback(...$args);
}
function get_option($key, $default=false) { return $GLOBALS['options'][$key] ?? $default; }
function current_user_can($cap) { return $cap==='manage_options' && $GLOBALS['admin']; }
function absint($value) { return abs((int) $value); }
function wp_date($pattern) { return '2026-12-21'; }
function __($s, $domain) { return $s; }
function esc_html($s) { return htmlspecialchars($s); }
function esc_html_e($s, $domain) { echo esc_html($s); }
function view_health($report) { ob_start(); require dirname(__DIR__).'/delivery-health-view.php'; return ob_get_clean(); }
$wpdb = new class {
    public $prefix='test_', $last_error='', $queries=[], $rows=[], $fail=false;
    function prepare($sql,...$params) { return vsprintf(str_replace('%s',"'%s'",$sql),$params); }
    function query($sql) {
        if ($this->fail) throw new RuntimeException('Simulated database error');
        $this->queries[] = $sql;
    }
    function get_results($sql,$mode) { return $this->rows; }
};
require dirname(__DIR__).'/lavka-customer-analytics.php';

function outcome($label) { do_action('pc_folio_cod_outcome', $label); }
$_POST = ['observation'=>'cod_success.test','billing_email'=>'never-store','pc_folio_cod_outcome'=>'accepted'];
$_COOKIE = ['lca_consent'=>'granted_v2'];
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
Lavka_Delivery_Health::observe();
Lavka_Delivery_Health::record('cod_success');
foreach (['cod_accepted','payment_confirmed','accepted/123','unknown',[],null,1] as $label) outcome($label);
do_action('shutdown');
check(!$wpdb->queries, 'Client values and invalid labels cannot increment COD outcomes');
$options['lca_settings']['enabled'] = false;
outcome('success');
do_action('shutdown');
$options['lca_settings']['enabled'] = true;
$options['lca_delivery_schema'] = '0';
outcome('accepted');
do_action('shutdown');
check(!$wpdb->queries, 'Disabled store or unavailable schema must skip counters');
$options['lca_delivery_schema'] = '1';
$_COOKIE = ['lca_consent'=>'denied'];
outcome('accepted');
outcome('success');
$_COOKIE = [];
outcome('replay');
outcome('busy');
outcome('accepted');
check(!$wpdb->queries, 'No early writes');
add_action('shutdown', static function() { outcome('incomplete'); }, 1);
do_action('shutdown');
check(count($wpdb->queries)===1, 'One shutdown upsert, also for the late outcome');
$sql = $wpdb->queries[0];
check(str_contains($sql, 'test_lca_health (local_day,metric,hits)') && str_contains($sql,'ON DUPLICATE KEY UPDATE'), 'Existing aggregate storage');
foreach (['accepted'=>2,'success'=>1,'incomplete'=>1,'busy'=>1,'replay'=>1] as $code=>$count) {
    check(str_contains($sql,"('2026-12-21','cod_$code',$count)"), "Unexpected $code");
}
check(substr_count($sql,"('2026-12-21'")===5 && !str_contains($sql,'never-store'), 'Only five fixed labels and counts');
$wpdb->fail = true;
outcome('replay');
Lavka_Delivery_Health::save();
$wpdb->fail = false;
Lavka_Delivery_Health::save();
check(count($wpdb->queries)===1, 'Counter failure does not propagate or replay');

$range = ['startDate'=>'2026-12-15','endDate'=>'2026-12-21'];
$report = [['range'=>$range]];
check(view_health($report)==='' && Lavka_Delivery_Health::summary($range)===null, 'Administrator only');
$admin = true;
$wpdb->rows = [['metric'=>'order_accepted','hits'=>9]];
check(!isset(Lavka_Delivery_Health::summary($range)['cod_accepted']), 'No COD observations before rollout');
$wpdb->rows[] = ['metric'=>'cod_accepted','hits'=>3];
$wpdb->rows[] = ['metric'=>'cod_success','hits'=>2];
$stats = Lavka_Delivery_Health::summary($range);
check($stats['cod_accepted']===3 && $stats['cod_success']===2 && $stats['cod_incomplete']===0, 'No lost orders inferred from differences');
$wpdb->rows[] = ['metric'=>'cod_incomplete','hits'=>1];
$html = view_health($report);
check(substr_count($html,'Check WooCommerce and FOLIO before creating another order')===1, 'Single warning for overlapping periods');
check(str_contains($html,'Payment and display in the browser remain unconfirmed.') && str_contains($html,'Cash on delivery checkout'), 'Local report interpretation');
echo "PASS: $n COD server health checks\n";
