<?php
/** Local admin fragment, with real counter aggregation over synthetic daily rows. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
define('ARRAY_A', 'ARRAY_A');
require dirname(__DIR__) . '/delivery-health.php';
require dirname(__DIR__) . '/observation-receipts.php';

function check($ok, $message) { if (!$ok) throw new RuntimeException($message); }
function get_option($key) { return $GLOBALS['options'][$key] ?? null; }
function current_user_can($permission) { return $permission === 'manage_options' && $GLOBALS['admin']; }
function wp_date($pattern) { return '2026-12-22'; }
function __($s, $domain) { return $s; }
function esc_html($s) { return htmlspecialchars($s); }
function esc_html_e($s, $domain) { echo esc_html($s); }
class Lavka_Customer_Analytics { static function enabled() { return true; } }
class Lavka_Shopper_Issues { static function delivery_ready() { return true; } }
function render($report) {
    ob_start();
    require dirname(__DIR__) . '/delivery-health-view.php';
    return ob_get_clean();
}
function row($html, $label, $expected) {
    $values = implode('', array_map(fn($n) => "<td>$n</td>", $expected));
    check(str_contains($html, ">$label</th>$values</tr>"), "Unexpected values for $label");
}

$wpdb = new class {
    public $prefix='test_', $last_error='', $reads=0;
    public $fixtures=[
        '2026-12-22'=>['checkout_attempt'=>4, 'checkout_success'=>3, 'checkout_incomplete'=>1,
            'form_observed'=>3, 'form_ready'=>1, 'form_error'=>1, 'form_missing'=>1],
        '2026-12-21'=>['checkout_attempt'=>10, 'checkout_success'=>6, 'checkout_failed'=>3,
            'checkout_validation'=>2, 'checkout_incomplete'=>1, 'observation_retry'=>1],
        '2026-12-14'=>['cod_success'=>1],
    ];
    function prepare($sql, $start, $end) { return $end; }
    function get_results($day, $mode) {
        ++$this->reads;
        $rows = [];
        foreach ($this->fixtures[$day] ?? [] as $metric=>$hits) $rows[] = compact('metric','hits');
        return $rows;
    }
};
$report = [
    ['range'=>['startDate'=>'2026-12-15', 'endDate'=>'2026-12-21']],
    ['range'=>['startDate'=>'2026-12-08', 'endDate'=>'2026-12-14']],
];
$admin = false;
$options = ['lca_delivery_schema'=>'1', 'lca_observation_schema'=>'1'];
check(render($report)==='' && $wpdb->reads===0, 'No reads or counters outside the admin report');
$admin = true;
$html = preg_replace('/>\s+</', '><', render($report));
check($wpdb->reads===3, 'Reuse one summary per period');
check(str_contains($html, 'regardless of analytics consent') && str_contains($html, 'Events with consent')
    && str_contains($html, 'does not confirm payment'), 'Server, consent and payment semantics');
row($html, 'Attempts started in WooCommerce', [4,10,'—']);
row($html, 'Submitted forms with updated analytics consent', [3,'—','—']);
row($html, 'Tag loaded at submission', [1,'—','—']);
row($html, 'Tag still pending at submission', [0,'—','—']);
row($html, 'Tag failed to load', [1,'—','—']);
row($html, 'Form did not report tag status', [1,'—','—']);
check(str_contains($html,'no tag status') && str_contains($html,'Google tag load error'), 'Guide diagnosis for both failure modes');
row($html, 'Success responses prepared with a redirect', [3,6,'—']);
row($html, 'WooCommerce reported an error', [0,3,'—']);
row($html, 'Of these, cart or form validation errors', [0,2,'—']);
row($html, 'No outcome recorded', [1,1,'—']);
row($html, 'Retries that recovered permissions, page checks, checkout views or search results', ['—',1,'—']);
row($html, 'Cart events queued by WooCommerce', ['—','—','—']);
check(substr_count($html,'Some checkout attempts have no recorded outcome')===1, 'One warning for two periods');
check(!str_contains($html, 'Check the database upgrade'), 'All schemas ready');
$wpdb->fixtures = [
    '2026-12-22'=>['cart_queued'=>4, 'cart_sent'=>3, 'batch_ack'=>1],
    '2026-12-21'=>['batch_sent'=>2, 'issue_duplicate'=>1, 'cod_busy'=>1],
    '2026-12-14'=>['issue_received'=>3, 'issue_stored'=>3, 'cart_queued'=>0],
];
$html = preg_replace('/>\s+</', '><', render($report));
check(str_contains($html,'A dash (—)') && str_contains($html,'Zero means'), 'Explain missing observations');
row($html, 'Cart events dropped at expiry or overflow', [0,'—','—']);
row($html, 'Nonempty batches issued with a receipt', ['—',2,'—']);
row($html, 'Browser receipts returned on a later read', [1,0,'—']);
row($html, 'Validated support log attempts', ['—','—',3]);
row($html, 'Support log write errors', ['—','—',0]);
row($html, 'Duplicate support entries prevented', ['—',1,0]);
row($html, 'No success response recorded after acceptance', ['—','—','—']);
row($html, 'WooCommerce reported an error', ['—','—','—']);
unset($options['lca_observation_schema']);
$wpdb->fixtures = [];
$html = preg_replace('/>\s+</', '><', render($report));
row($html, 'Attempts started in WooCommerce', ['—','—','—']);
check(str_contains($html, 'Check the database upgrade to enable retries') && !str_contains($html,'Some checkout attempts have no recorded outcome'),
    'Missing receipt storage is distinct from an incomplete checkout');
echo "PASS: checkout and consent counters in the local admin report\n";
