<?php
/** Synthetic WordPress admin with no Google, database, orders, or logged-in account. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
define('MINUTE_IN_SECONDS', 60);
require dirname(__DIR__) . '/checkout-report.php';

function check($ok, $message) { if (!$ok) throw new RuntimeException($message); }
function wp_timezone() { return new DateTimeZone('Europe/Kyiv'); }
function __($s, $domain) { return $s; }
function esc_html($s) { return htmlspecialchars((string) $s); }
function esc_html__($s, $domain) { return esc_html($s); }
function esc_html_e($s, $domain) { echo esc_html($s); }
function esc_attr($s) { return esc_html($s); }
function esc_url($s) { return esc_html($s); }
function number_format_i18n($v, $d) { return number_format($v, $d); }
function wp_unslash($s) { return $s; }
function sanitize_text_field($s) { return $s; }
function selected($a, $b) { if ($a === $b) echo 'selected'; }
function admin_url($s) { return '/wp-admin/' . $s; }
function plugins_url($s) { return '/' . $s; }
function wp_enqueue_script($handle, $url) { $GLOBALS['enqueued'][] = $url; }
function is_admin() { return true; }
function current_user_can($permission) { return $permission === 'manage_options' && $GLOBALS['admin']; }
function wp_create_nonce($action) { return 'nonce-' . $action; }
function wp_verify_nonce($nonce, $action) { return $nonce === wp_create_nonce($action); }
function wp_die($message, $title = '', $args = []) { throw new RuntimeException($message, $args['response'] ?? 500); }
function wp_send_json_success($data) { $GLOBALS['response'] = ['success'=>true, 'data'=>$data]; }
function wc_get_order_statuses() { return ['wc-completed'=>'Completed']; }
function wc_get_orders($args) { ++$GLOBALS['orderReads']; return []; }
function get_option($key, $default) { return $GLOBALS['config']; }
function get_transient($key) { return $GLOBALS['cache'][$key][0] ?? false; }
function set_transient($key, $data, $ttl) { $GLOBALS['cache'][$key] = [$data, $ttl]; }
class Lavka_Customer_Analytics { const VERSION = 'test'; }
class FakeGA {
    static function get() { return new self(); }
    function is_success() { return true; }
    function http_post($url, $body, $timeout) {
        $GLOBALS['requests'][] = [$body, $timeout];
        if (str_ends_with($url, ':runReport')) {
            if ($GLOBALS['fail']) throw new RuntimeException('Private technical details');
            return ['dimensionHeaders'=>[], 'rows'=>[
                ['dimensionValues'=>[['value'=>'view_search_results'], ['value'=>'mobile'], ['value'=>'true']],
                    'metricValues'=>[['value'=>'7']]],
                ['dimensionValues'=>[['value'=>'view_search_results'], ['value'=>'mobile'], ['value'=>'false']],
                    'metricValues'=>[['value'=>'35']]],
            ]];
        }
        return ['funnelTable'=>['dimensionHeaders'=>[], 'rows'=>[
            ['dimensionValues'=>[['value'=>'1. view_item'],['value'=>'desktop']], 'metricValues'=>[['value'=>'19']]]
        ]]];
    }
}
class_alias(FakeGA::class,'RankMath\\Google\\Api');
$wpdb = new class {
    public string $prefix = 'test_';
    public bool $busy = false;
    public function prepare($sql, $key) { return sprintf($sql, $key); }
    public function get_var($sql) {
        if (str_contains($sql, 'GET_LOCK')) {
            if ($this->busy) return 0;
            $this->busy = true;
        } else {
            check(str_contains($sql, 'RELEASE_LOCK') && $this->busy, 'Unexpected lock release');
            $this->busy = false;
        }
        return 1;
    }
};
function screen() {
    ob_start();
    Lavka_Checkout_Report::screen();
    return ob_get_clean();
}
function request_week($index) {
    $_POST = $_GET + ['week'=>(string) $index, 'lca_ga_nonce'=>wp_create_nonce('lca_checkout_ga:' . $_GET['segment'] . ':' . $_GET['end'])];
    Lavka_Checkout_Report::ajax_ga();
    $_POST = [];
    return $GLOBALS['response'];
}
function expect_error($code) {
    try { Lavka_Checkout_Report::ajax_ga(); check(false, 'Unexpected access'); }
    catch (RuntimeException $e) { check($e->getCode() === $code, 'Unexpected status'); }
}

$config = ['property_id'=>'123','stream_id'=>'456'];
$_GET = ['end'=>'2024-03-03', 'segment'=>'wholesale'];
$admin = true;
$fail = false;
$orderReads = 0;
$cache = $enqueued = $requests = [];
$cold = screen();
check($orderReads === 2 && !$requests && !$cache && !$wpdb->busy, 'Zero remote calls on cold navigation');
check(str_contains($cold, 'Orders and card payments') && str_contains($cold, 'id="lca-ga-loader"')
    && !str_contains($cold, 'could not be loaded') && count($enqueued) === 1, 'Local report first');
$_POST = $_GET + ['week'=>'0', 'lca_ga_nonce'=>'invalid'];
expect_error(403);
$_POST['lca_ga_nonce'] = wp_create_nonce('lca_checkout_ga:wholesale:2024-03-03');
$admin = false;
expect_error(403);
$admin = true;
$_POST['segment'] = 'all';
expect_error(403);
$_POST['segment'] = 'wholesale';
$_POST['week'] = '2';
expect_error(403);
$_POST['week'] = '0';
$wpdb->busy = true;
expect_error(409);
check(!$requests && $wpdb->busy, 'No remote calls on rejection or release of borrowed lock');
$wpdb->busy = false;
$first = request_week(0);
check(!$wpdb->busy && count($requests) === 2 && $orderReads === 2, 'Only GA4 for one week');
check($first['data']['next'] === 1 && !str_contains($first['data']['html'], 'Orders and card payments')
    && substr_count($first['data']['html'], '7 / 42') === 1, 'GA4 fragment for the first week');
check($requests[0][1] === 4 && $requests[0][0]['dimensionFilter']['andGroup']['expressions'][1]['filter']['stringFilter']['value'] === 'wholesale', 'Capped, filtered remote read');
$second = request_week(1);
check($second['data']['next'] === null && count($requests) === 4 && substr_count($second['data']['html'],'7 / 42') === 2, 'Both week columns preserved');
check(count($cache) === 2 && !isset($cache['empty']) && !isset($cache['found']) && array_unique(array_values(array_column($cache, 1))) === [900], 'Scoped success entries');
$warm = screen();
request_week(1);
check(count($requests) === 4 && $orderReads === 4 && count($enqueued) === 1 && substr_count($warm, '7 / 42') === 2
    && !str_contains($warm, 'id="lca-ga-loader"'), 'Repeat navigation and duplicate requests use cache, Woo remains current');
$_GET['segment'] = 'retail';
check(!str_contains(screen(),'7 / 42'), 'Segment isolation');
$_GET['segment'] = 'wholesale';
$config['stream_id'] = '789';
check(!str_contains(screen(),'7 / 42'), 'Stream isolation');
$config['stream_id'] = '456';
$config['property_id'] = '987';
check(!str_contains(screen(),'7 / 42'), 'Property isolation');
$fail = true;
$partial = request_week(0);
check(!$wpdb->busy && end($cache)[1] === 60 && str_contains($partial['data']['html'], 'could not be loaded')
    && str_contains($partial['data']['html'], '<td>19</td>') && !str_contains($partial['data']['html'], 'Private technical details')
    && str_contains($partial['data']['html'], 'Search result views</th><td>—</td>'), 'Keep working funnel, mark unavailable events and limit failure cache');
$_POST = $_GET + ['week'=>'1', 'lca_ga_nonce'=>wp_create_nonce('lca_checkout_ga:wholesale:2024-03-03')];
check(str_contains(screen(), 'could not be loaded') && count($requests) === 8, 'Manual no-JS fallback selects one week');
$_POST = [];
$config = [];
$offline = screen();
check(str_contains($offline, 'could not be loaded') && str_contains($offline, 'Orders and card payments')
    && !str_contains($offline, 'id="lca-ga-loader"'), 'No retries without a configured connection');
echo ($argv[1] ?? '') === '--fixtures' ? json_encode(compact('cold','first','second'), JSON_THROW_ON_ERROR)
    : "Async checkout report assertions passed\n";
