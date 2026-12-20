<?php
/** Aggregate storage contract: no WordPress install, network, customer or order required. */
use PaintCore\PCOE\MakerFunnel;

define('ABSPATH', __DIR__);
define('ARRAY_A', 'ARRAY_A');
require dirname(__DIR__) . '/inc/MakerFunnel.php';

$now = new DateTimeImmutable('2026-03-30 00:01', new DateTimeZone('Europe/Kyiv'));
function current_datetime() { return $GLOBALS['now']; }
function wp_date($format, $time=null) { return current_datetime()->setTimestamp($time ?? current_datetime()->getTimestamp())->format($format); }
function current_user_can($cap) { return $GLOBALS['manager'] && $cap === 'manage_woocommerce'; }
function wp_verify_nonce($nonce, $key) { return $nonce === 'good' && $key === 'pcoe_maker_event'; }
class Lavka_Customer_Analytics { static function maker_consent() { return $GLOBALS['consented']; } }
class Response extends RuntimeException {}
function wp_send_json_success() { throw new Response('', 200); }
function wp_send_json_error($data, $status) { throw new Response('', $status); }
function check($ok, $test) { if (!$ok) throw new RuntimeException($test); }
function add_action($name,$callback,$priority=10,$args=1) { $GLOBALS['hooks'][$name] = $callback; }
function add_filter(...$args) { add_action(...$args); }
MakerFunnel::boot();
final class CounterFixture {
    public $options = 'options', $last_error = '', $writes = 0, $failed = false;
    public PDO $db;
    function __construct() {
        $this->db = new PDO('sqlite::memory:');
        $this->db->exec('CREATE TABLE options(option_name TEXT PRIMARY KEY,option_value INTEGER,autoload TEXT)');
    }
    function esc_like($s) { return addcslashes($s, '_%'); }
    function prepare($sql, ...$args) {
        if (is_array($args[0])) $args = $args[0];
        $sql = str_replace('LIKE %s', "LIKE %s ESCAPE '\\'", $sql);
        return preg_replace_callback('/%s/', function () use (&$args) {return $this->db->quote(array_shift($args));}, $sql);
    }
    function get_results($sql, $output) { return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC); }
    function query($sql) {
        ++$this->writes;
        if ($this->failed) return false;
        return $this->db->exec(str_replace('ON DUPLICATE KEY UPDATE','ON CONFLICT(option_name) DO UPDATE SET', $sql));
    }
}
function receive($events, $expected, $nonce='good') {
    $_POST = compact('events', 'nonce');
    try { MakerFunnel::receive(); throw new RuntimeException('no response'); }
    catch (Response $r) { check($r->getCode()===$expected, 'wrong HTTP result'); }
}
$wpdb = new CounterFixture();
$manager = $consented = false;
$_SERVER['REQUEST_METHOD'] = 'POST';
receive('banner_view',403);
receive('maker_product_view,schools_category_click',403);
$consented = true;
receive('banner_view',403,'bad');
$_SERVER['REQUEST_METHOD'] = 'GET';
receive('banner_view',403);
$_SERVER['REQUEST_METHOD'] = 'POST';
foreach (['', ['cta_top'], 'registered','cta_top,paid','banner_click,other',str_repeat('x',129),
    'guest_received','maker_category_click,guest_received','maker_guest_received','maker_category_open',
    'category_view','unknown_product_click','schools_landing_view','schools_registered'] as $payload) receive($payload,400);
check(!$wpdb->writes, 'no partial or unapproved increments');
receive('banner_view,banner_view,menu_click',200);
check($wpdb->writes === 1,'one write per batch');
receive('maker_product_view,maker_product_click,maker_category_view,maker_category_view,maker_category_click',200);
receive('schools_category_view,wholesale_product_click,promotions_category_click',200);
$wpdb->failed=true;
receive('landing_view',503);
$wpdb->failed=false;
$base=$now->setTime(0,0);
$until=$base->modify('+1 day')->getTimestamp();
$week=$base->modify('-6 days')->getTimestamp();
$month=$base->modify('-29 days')->getTimestamp();
foreach ([6,7,29,30] as $i) {
    $now = $base->modify("-$i days");
    receive('banner_view',200);
}
$now=$base;
$consented=false;
MakerFunnel::registered(0);
MakerFunnel::registered(9999999);
$hooks['pcoe_maker_guest_received']();
$offers = $hooks['pcoe_cooperation_counts'];
check(MakerFunnel::counts([], $week, $until)===[], 'report is manager-only');
check($offers([], 'makers', $week, $until)===[], 'offer counts are manager-only');
$manager=true;
$short=MakerFunnel::counts([], $week, $until);
$long=MakerFunnel::counts([], $month, $until);
check($short['banner_view']===2 && $long['banner_view']===4, 'day boundaries spanning DST');
check($short['registered']===1 && $short['menu_click']===1 && !$long['landing_view'], 'business registration, unique keys, failed write');
check($short['guest_received']===1 && $long['guest_received']===1, 'guest success is server-only and independent of browser consent');
$placements=['category_view'=>1,'category_click'=>1,'product_view'=>1,'product_click'=>1];
check(array_intersect_key($short,$placements)===$placements && $offers([], 'makers', $week, $until)===$placements, 'maker placement counters match both reports');
foreach (['schools'=>'category_view','wholesale'=>'product_click','promotions'=>'category_click'] as $offer=>$key) {
    $result = $offers([], $offer, $week, $until);
    check(array_keys($result)===array_keys($placements) && $result[$key]===1 && array_sum($result)===1, 'offer isolation ' . $offer);
    check(!array_sum($offers([], $offer, $month, $base->getTimestamp())), 'exclusive local-date upper bound');
}
check($offers([], 'ghost', $week, $until)===[], 'unknown offer ignored');
check(!$wpdb->db->query("SELECT COUNT(*) FROM options WHERE autoload<>'no' OR option_name LIKE '%9999999%'")->fetchColumn(), 'private aggregates without account IDs');
$wpdb->db->exec("INSERT INTO options VALUES('Xpcoe_maker_day_2000-01-01_banner_view',1,'yes')");
MakerFunnel::expire();
check($wpdb->db->query("SELECT COUNT(*) FROM options")->fetchColumn()===15, 'daily cleanup excludes adjacent options');
check(MakerFunnel::counts([], $month, $until)===$long, 'retains 30 days');
echo "PASS consent, nonce, event allowlist, registration, guest receipt, cooperation counters, DST, cleanup and access\n";
