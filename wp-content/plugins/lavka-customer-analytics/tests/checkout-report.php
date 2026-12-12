<?php
/** Offline checks for checkout codes, consent, calendar windows and the manager report. */
define('ABSPATH', __DIR__);
require dirname(__DIR__) . '/checkout-report.php';
function wp_timezone() { return new DateTimeZone('Europe/Kyiv'); }
function __($s, $domain) { return $s; }
function esc_html($s) { return htmlspecialchars((string) $s); }
function esc_html__($s, $domain) { return esc_html($s); }
function esc_html_e($s, $domain) { echo esc_html($s); }
function number_format_i18n($v, $d) { return number_format($v, $d); }
class Lavka_Customer_Analytics {
    static bool $collect = true;
    static function enabled() { return true; }
    static function consent() { return self::$collect; }
    static function staff() { return false; }
}
class WP_Error {
    public array $codes = ['terms'=>['id'=>'terms'], 'pnpm_city_required'=>null, 'billing_phone_validation'=>['id'=>'billing_phone'],
        'unexpected_message'=>null, 'shipping_postcode_required'=>null];
    function get_error_codes() { return array_keys($this->codes); }
    function get_error_data($k) { return $this->codes[$k]; }
    function add_data($data,$k) { $this->codes[$k]=$data; }
}
function check($ok, $what) { if (!$ok) throw new RuntimeException($what); }
$ranges = Lavka_Checkout_Report::periods('2024-03-03');
check($ranges === [['startDate'=>'2024-02-26','endDate'=>'2024-03-03'],['startDate'=>'2024-02-19','endDate'=>'2024-02-25']], 'Calendar boundary');
check(Lavka_Checkout_Report::periods('2024-02-31') === Lavka_Checkout_Report::periods(''), 'Invalid end date');
$errors = new WP_Error;
Lavka_Customer_Analytics::$collect = false;
Lavka_Checkout_Report::tag_errors([], $errors);
check($errors->codes['terms'] === ['id'=>'terms'], 'No consent');
Lavka_Customer_Analytics::$collect = true;
Lavka_Checkout_Report::tag_errors([], $errors);
check($errors->codes['terms'] === ['id'=>'terms', 'lca-issue'=>'terms'], 'Keep Woo field reference');
check(array_column(array_values($errors->codes),'lca-issue') === ['terms','city','contact','other','address'], 'Only bounded categories');
$snapshot = true;
$common = ['orders'=>['mobile'=>['created'=>8,'card'=>4,'verified'=>3]], 'limited'=>false];
$report = [
    ['range'=>$ranges[0], 'events'=>['mobile'=>['checkout_diag_ready'=>6,'checkout_issue_point'=>3,'checkout_resumed_point'=>2]], 'funnel'=>['mobile'=>['view_item'=>20,'add_to_cart'=>5]]]+$common,
    ['range'=>$ranges[1], 'events'=>null, 'funnel'=>null]+$common,
];
ob_start(); include dirname(__DIR__) . '/checkout-report-view.php'; $html = ob_get_clean();
check(str_contains($html,'3 / 2') && str_contains($html,'5 (25.0%)') && str_contains($html,'3 (75.0%)'), 'Distinct denominators');
check(str_contains($html,'could not be loaded') && str_contains($html,'—') && !str_contains($html,'<form'), 'Missing data and static snapshot');
echo "Checkout report assertions passed\n";
