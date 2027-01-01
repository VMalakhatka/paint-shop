<?php
/** The guard can only report fixed server outcomes to the existing supervisor. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
define('ARRAY_A','ARRAY_A');
$checks=0;
$admin=false;
$enabled=true;
$actions=[];
function check($ok,$why) {
    if (!$ok) throw new RuntimeException($why);
    $GLOBALS['checks']++;
}
function add_filter(...$args) {}
function add_action($name,$callback,$priority=10) { $GLOBALS['actions'][$name][$priority][]=$callback; }
function do_action($name,...$args) {
    $items=$GLOBALS['actions'][$name] ?? [];
    ksort($items);
    foreach ($items as $list) foreach ($list as $fn) $fn(...$args);
}
function get_option($key,$default=false) {
    if ($key==='lca_settings') return ['enabled'=>$GLOBALS['enabled'],'measurement_id'=>'G-TEST1234'];
    return $key==='lca_delivery_schema' ? '1' : $default;
}
function current_user_can($cap) { return $cap==='manage_options' && $GLOBALS['admin']; }
function absint($value) { return abs((int)$value); }
function wp_date($pattern) { return '2027-01-01'; }
function __($s,$domain) { return $s; }
function esc_html($s) { return htmlspecialchars($s); }
function esc_html_e($s,$domain) { echo esc_html($s); }
function render($report) { ob_start(); require dirname(__DIR__).'/delivery-health-view.php'; return ob_get_clean(); }
$wpdb=new class {
    public $prefix='test_', $last_error='', $queries=[], $rows=[];
    function prepare($sql,...$params) { return vsprintf(str_replace('%s',"'%s'",$sql),$params); }
    function query($sql) { $this->queries[]=$sql; }
    function get_results($sql,$mode) { return $this->rows; }
};
require dirname(__DIR__).'/lavka-customer-analytics.php';
$_POST=['email'=>'never-store@example.org','psu_site_link'=>'never-store','psu_registration_outcome'=>'created'];
$_COOKIE=[];
foreach (['reg_attempt','reg_prompt','reg_created','reg_recovered','reg_form','reg_quick','reg_trap','reg_burst','reg_unconfirmed'] as $label) {
    Lavka_Delivery_Health::record($label);
    do_action('psu_registration_outcome',$label);
}
foreach ([null,1,[],'unknown','never-store'] as $value) do_action('psu_registration_outcome',$value);
$enabled=false;
do_action('psu_registration_outcome','created');
do_action('shutdown');
check(!$wpdb->queries,'Ignore client metrics, invalid labels and disabled supervisor');
$enabled=true;
foreach (['trap','quick','quick','form','burst','created','recovered','unconfirmed'] as $outcome) {
    do_action('psu_registration_outcome',$outcome);
}
check(!$wpdb->queries,'No early writes');
do_action('shutdown');
check(count($wpdb->queries)===1,'One aggregate upsert');
$sql=$wpdb->queries[0];
foreach (['attempt'=>8,'prompt'=>5,'trap'=>1,'form'=>1,'quick'=>2,'burst'=>1,'created'=>2,'recovered'=>1,'unconfirmed'=>1] as $code=>$count) {
    check(str_contains($sql,"('2027-01-01','reg_$code',$count)"),$code);
}
check(substr_count($sql,"'reg_")===9 && !str_contains($sql,'never-store'),'Only expected counters');
$range=['startDate'=>'2027-01-01','endDate'=>'2027-01-01'];
$report=[['range'=>$range]];
check(render($report)==='' && Lavka_Delivery_Health::summary($range)===null,'Admin only');
$admin=true;
$wpdb->rows=[['metric'=>'checkout_attempt','hits'=>1]];
check(!isset(Lavka_Delivery_Health::summary($range)['reg_attempt']),'No historic zeroes');
$wpdb->rows[]=['metric'=>'reg_attempt','hits'=>1];
$wpdb->rows[]=['metric'=>'reg_created','hits'=>1];
$stats=Lavka_Delivery_Health::summary($range);
check($stats['reg_attempt']===1 && $stats['reg_created']===1 && $stats['reg_prompt']===0 && $stats['reg_recovered']===0,'No prompts when normal');
$html=render($report);
check(str_contains($html,'My Account registration') && str_contains($html,'Accounts created at checkout are excluded.') && !str_contains($html,'never-store'),'Local interpretation');
echo "PASS: $checks signup supervisor checks\n";
