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
$consented = true;
receive('banner_view',403,'bad');
$_SERVER['REQUEST_METHOD'] = 'GET';
receive('banner_view',403);
$_SERVER['REQUEST_METHOD'] = 'POST';
foreach (['', ['cta_top'], 'registered','cta_top,paid','banner_click,other',str_repeat('x',129)] as $payload) receive($payload,400);
check(!$wpdb->writes, 'no partial or unapproved increments');
receive('banner_view,banner_view,menu_click',200);
check($wpdb->writes === 1,'one write per batch');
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
check(MakerFunnel::counts([], $week, $until)===[], 'report is manager-only');
$manager=true;
$short=MakerFunnel::counts([], $week, $until);
$long=MakerFunnel::counts([], $month, $until);
check($short['banner_view']===2 && $long['banner_view']===4, 'day boundaries spanning DST');
check($short['registered']===1 && $short['menu_click']===1 && !$long['landing_view'], 'business registration, unique keys, failed write');
check(!$wpdb->db->query("SELECT COUNT(*) FROM options WHERE autoload<>'no' OR option_name LIKE '%9999999%'")->fetchColumn(), 'private aggregates without account IDs');
$wpdb->db->exec("INSERT INTO options VALUES('Xpcoe_maker_day_2000-01-01_banner_view',1,'yes')");
MakerFunnel::expire();
check($wpdb->db->query("SELECT COUNT(*) FROM options")->fetchColumn()===7, 'daily cleanup excludes adjacent options');
check(MakerFunnel::counts([], $month, $until)===$long, 'retains 30 days');
echo "PASS consent, nonce, event allowlist, registration, daily counters, DST, cleanup and access\n";
