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
check(array_column(array_values($errors->codes),'lca-issue') === ['terms','city','phone','other','postcode'], 'Only bounded categories');
$errors->codes = array_fill_keys(['shipping_phone_required','billing_email_required','billing_email_validation',
    'billing_last_name_required','pnpm_saved_address','pnpm_quote_missing','pnpm_point_required','pnpm_address_required',
    'psu_cod_unavailable','pc_wfp_unavailable','pnpm_external_number','pnpm_recipient_phone','billing_city_required'], null);
Lavka_Checkout_Report::tag_errors([], $errors);
check(array_column(array_values($errors->codes),'lca-issue') === ['phone_missing','email_missing','email','name',
    'saved_address','quote','point','courier','cod','wayforpay','ttn','phone','address'], 'Typed checkout error sources');
check(array_keys(Lavka_Checkout_Report::issue_labels()) === Lavka_Checkout_Report::ISSUES, 'Consistent issue labels');
foreach (Lavka_Checkout_Report::ISSUES as $code) {
    check(strlen($code) <= 20 && strlen('checkout_resumed_'.$code)<=40 && preg_match('/^[a-z_]+$/D',$code), 'Bounded issue code');
}
// All orders contribute to the operational denominator. Only consented, known
// devices can contribute to device/payment attribution. No Google API in tests.
function get_option($key, $fallback) { return $GLOBALS["mockConfig"] ?? $fallback; }
function wc_get_order_statuses() {
    return ['wc-pending'=>'Pending', 'wc-on-hold'=>'On hold', 'wc-failed'=>'Failed',
        'wc-cancelled'=>'Cancelled', 'wc-completed'=>'Completed'];
}
function add_action(...$args) {}
function add_filter(...$args) {}
class WC_Order {}
class DeviceFixture extends WC_Order {
    public function __construct(private string $device, private string $consent = 'granted',
        private string $source = 'checkout', private bool $child = false, private string $status = '') {}
    function get_created_via() { return $this->source; }
    function get_status() {
        if ($this->status !== '') return $this->status;
        if ($this->consent === 'denied') return 'cancelled';
        return ['desktop'=>'completed', 'tablet'=>'pending', 'mobile'=>'on-hold'][$this->device] ?? 'failed';
    }
    function get_payment_method() { return 'wayforpay'; }
    function get_currency() { return 'UAH'; }
    function get_transaction_id() { return $this->device === 'unknown' ? 'mismatch' : 'transaction'; }
    function get_date_paid() { return new DateTimeImmutable(); }
    function get_meta($key) {
        if ($this->consent !== 'granted' && in_array($key, ['_lca_device','_lca_kind','_lca_group','_lca_segment'], true))
            throw new RuntimeException('Unexpected attribution lookup');
        return ['_lca_segment'=>$this->device === 'desktop' ? 'wholesale' : 'retail',
            '_lca_kind'=>$this->device === 'desktop' ? 'partner' : '',
            '_lca_group'=>'<private>', '_lca_device'=>$this->device, '_lca_consent'=>$this->consent,
            '_folio_parent_order_id'=>$this->child ? 4 : 0, '_pc_wfp_verified'=>['reference'=>'transaction','currency'=>'UAH','amount_cents'=>3456]][$key] ?? '';
    }
}
function wc_get_orders($args) {
    if (isset($GLOBALS['outcomes'])) return $GLOBALS['outcomes'];
    return [new DeviceFixture('desktop'), new DeviceFixture('tablet'), new DeviceFixture('mobile'),
        new DeviceFixture('desktop', 'denied'), new DeviceFixture('unknown'),
        new DeviceFixture('mobile','granted','admin'), new DeviceFixture('desktop','granted','checkout',true)];
}
$unavailable = Lavka_Checkout_Report::collect([$ranges[0]])[0]['orders'];
check($unavailable['card_total'] === 5 && $unavailable['paid_total'] === null && $unavailable['paid_cents'] === null
    && $unavailable['mobile']['verified'] === null, 'No verifier means unknown, not zero or refused');
require dirname(__DIR__,3) . '/mu-plugins/pc-folio-order-link.php';
$totals = Lavka_Checkout_Report::collect([$ranges[0]])[0]['orders'];
check($totals['total_created'] === 5 && $totals['segments'] === ['wholesale'=>1,'retail'=>3], 'Root checkout denominator');
check($totals['card_total']===5 && $totals['paid_total']===4 && $totals['paid_cents']===13824, 'Signed payments include orders without consent but no duplicates or mismatched references');
check($totals['states'] === ['pending'=>1,'on-hold'=>1,'failed'=>1,'cancelled'=>1,'other'=>1], 'Every root counted once by operational status');
foreach (Lavka_Checkout_Report::DEVICES as $device) check($totals[$device]['verified']===1, 'Consented devices');
check($totals['kinds'] === ['partner'=>1] && $totals['groups'] === ['unassigned'=>1], 'Local groups only from bounded snapshots');
$only = Lavka_Checkout_Report::collect([$ranges[0]],'wholesale')[0]['orders'];
check($only['paid_total']===4 && $only['paid_cents']===$totals['paid_cents'], 'Unfiltered payment totals');
check($only['states'] === $totals['states'], 'No attribution or customer filter on status totals');
check($only['total_created']===5 && $only['with_device']===3 && isset($only['desktop']) && !isset($only['mobile']) && !isset($only['tablet']), 'Filtered devices, unfiltered operational totals');
try { Lavka_Checkout_Report::collect([], 'private'); check(false,'Reject arbitrary segments'); } catch (InvalidArgumentException $expected) {}
$outcomes = [
    new DeviceFixture('desktop',status:'failed'), new DeviceFixture('desktop',status:'cancelled'),
    new DeviceFixture('desktop',child:true,status:'failed'), new DeviceFixture('desktop','denied'),
    new DeviceFixture('mobile',status:'failed'),
];
$filtered = Lavka_Checkout_Report::collect([$ranges[0]],'wholesale')[0]['orders'];
check($filtered['desktop']['failed']===1 && $filtered['desktop']['cancelled']===1 && !isset($filtered['mobile']), 'Consented root failures by segment and device');
unset($outcomes);
$gaTable = ['metricHeaders'=>[['name'=>'funnelStepAbandonments'],['name'=>'activeUsers']],
    'rows'=>[['dimensionValues'=>[['value'=>'1. problem'],['value'=>'mobile']], 'metricValues'=>[['value'=>'1'],['value'=>'4']]],
        ['dimensionValues'=>[['value'=>'1. problem'],['value'=>'RESERVED_TOTAL']], 'metricValues'=>[['value'=>'1'],['value'=>'4']]],
        ['dimensionValues'=>[['value'=>'2. recovered'],['value'=>'mobile']], 'metricValues'=>[['value'=>'3'],['value'=>'3']]]]];
$retries=Lavka_Checkout_Report::retry_users($gaTable);
check($retries===['mobile'=>['users'=>4,'completed'=>3,'missing'=>1]],'Closed funnel counts users only once');
check(Lavka_Checkout_Report::retry_users(['metadata'=>['subjectToThresholding'=>true]]+$gaTable)===null,'Thresholded funnel is unavailable');
check(Lavka_Checkout_Report::retry_users([])===null,'No headers means no reliable retry report');
$gaTable['rows'][0]['metricValues'][0]['value']='5';
check(Lavka_Checkout_Report::retry_users($gaTable)===[],'Invalid abandonment count is hidden');
$snapshot = true;
$common = ['orders'=>['total_created'=>10,'segments'=>['wholesale'=>1,'retail'=>7],'mobile'=>['created'=>8,'card'=>4,'verified'=>3]], 'limited'=>false];
$report = [
    ['range'=>$ranges[0], 'events'=>['desktop'=>['view_search_results'=>42,'empty'=>7,'found'=>35,'ux_load_fast'=>8,'ux_load_slow'=>2,'ux_js_catalog'=>1], 'tablet'=>['catalog_filter'=>17], 'mobile'=>['checkout_diag_ready'=>6,'checkout_issue_point'=>3,'checkout_resumed_point'=>2]], 'funnel'=>['mobile'=>['view_item'=>20,'add_to_cart'=>5]]]+$common,
    ['range'=>$ranges[1], 'events'=>null, 'funnel'=>null]+$common,
];
$report[0]['retries']=$retries;
$report[0]['events']['mobile'] += ['checkout_diag_v2'=>3,'checkout_retry'=>2,'checkout_recovered'=>1,
    'checkout_issue_phone'=>2,'checkout_resumed_phone'=>1,'ux_blocked_checkout'=>4, 'ux_cart_watch'=>10, 'ux_cart_retry'=>5, 'ux_cart_auto'=>4,
    'ux_cart_failed'=>7, 'ux_cart_unconfirmed'=>3, 'ux_cart_manual'=>2];
$report[0]['orders']['segments']['unknown'] = 1;
$report[0]['orders']['with_device'] = 6;
$report[0]['orders'] += ['card_total'=>5,'paid_total'=>2,'paid_cents'=>65212];
$report[0]['events']['desktop'] += ['purchase'=>3,'payment_confirmed'=>1];
$report[0]['orders']['mobile'] += ['failed'=>1,'cancelled'=>2];
$report[0]['orders']['states'] = ['pending'=>0,'on-hold'=>1,'failed'=>0,'cancelled'=>2,'other'=>7];
ob_start(); include dirname(__DIR__) . '/checkout-report-view.php'; $html = ob_get_clean();
check($recovery['Invalid phone number'][1]==='2 / 1' && $recovery['Invalid phone number'][0]==='—', 'Only measured diagnostics show zeros');
check($diagnostics['Submissions after a problem'][1]===2 && $diagnostics['Orders accepted after a problem'][1]===1, 'Multiple retries versus eventual order');
check(str_contains($html,'3 / 2') && str_contains($html,'5 (25.0%)') && str_contains($html,'3 (75.0%)'), 'Distinct denominators');
check(str_contains($html,'could not be loaded') && str_contains($html,'—') && !str_contains($html,'<form'), 'Missing data and static snapshot');
check(array_keys($activityLabels) === Lavka_Checkout_Report::ACTIVITY, 'Every requested event has a label');
check(array_keys($devices) === Lavka_Checkout_Report::DEVICES, 'Header order');
check(array_keys($statusNames) === Lavka_Checkout_Report::ORDER_STATES, 'Every status has a translated label');
check(preg_match('~<td>10</td>\s*<td>9 \(90.0%\)</td>\s*<td>1</td>\s*<td>3</td>~', $html), 'Consent includes unknown categories and differs from device coverage');
check(str_contains($html,'8 (80.0%)') && substr_count($html,'<table')===14, 'Coverage and tables');
check($retryUsers['No acceptance observed within 30 minutes']===['—','1 (25.0%)','—','—','—','—'],'User funnel rendered separately from event counts');
check(str_contains($html,'2 (40.0%)') && str_contains($html,'652.12'), 'Gross confirmed amount and card denominator');
check($activity['Orders placed in GA4 (purchase)'][0]===3 && $activity['Payments observed in GA4 (payment_confirmed)'][0]===1, 'GA order and confirmation events independent');
check(str_contains($html,'On hold') && preg_match('~<td>0</td>\s*<td>1</td>\s*<td>0</td>\s*<td>2</td>\s*<td>7</td>~', $html), 'Root states including zero');
check($activity['Search result views'] === [42,'—',0,'—','—','—'] && $activity['Filtered or sorted catalog views'][2] === 17, 'Devices, zero and unavailable GA4');
check($activity['Payments observed in GA4 (payment_confirmed)'][2]==='—' && $activity['Orders placed in GA4 (purchase)'][2]==='—',
    'Catalog activity cannot establish payment or purchase coverage');
check(array_keys($signalLabels)===Lavka_Checkout_Report::SIGNALS && array_keys($timerLabels)===Lavka_Checkout_Report::TIMERS,'All metrics rendered');
check(str_contains($html,'7 / 42 (16.7%)') && str_contains($html,'8 / 0 / 2'), 'Search coverage and timing histogram');
check($signals['JS errors in catalog or search'] === [1,'—','—','—','—','—'], 'Cart observations alone give no catalog coverage');
check($signals['Order button pressed while updating the total'] === ['—',4,'—','—','—','—'], 'Unrelated page load gives no checkout coverage');
check(array_keys($cartLabels)===Lavka_Checkout_Report::CART_SIGNALS, 'Cart outcomes queried and rendered');
check(array_column(array_values($cartOutcomes),1)===[10,5,4,3,2,0], 'Recovery is observed, not inferred');
check($cartOutcomes['Automatic retry succeeded']===['—',4,'—','—','—','—'], 'No inferred failures before coverage');
check($orders['Orders with status Failed'][1]===1 && $orders['Orders with status Cancelled'][1]===2, 'Woo outcomes separate from AJAX');
check(!Lavka_Checkout_Report::script_fault('ux_jsd_catalog_secret_type') && !Lavka_Checkout_Report::script_fault('ux_jsd_item_search_custom'), 'Only known codes');
foreach (Lavka_Checkout_Report::SCRIPTS as $key=>$path) {
    foreach (Lavka_Checkout_Report::FAULTS as $type=>$name) {
        check(Lavka_Checkout_Report::script_fault("ux_jsd_checkout_{$key}_{$type}")===['checkout',$key,$type], 'GA4 event length and dictionary');
    }
}
$report[0]['events']['mobile'] += ['ux_jsd_catalog_search_type'=>3, 'ux_jsd_item_private_type'=>8,
    'ux_jsd_checkout_nova_load'=>1, 'ux_jsd_checkout_wccheck_load'=>4];
ob_start(); include dirname(__DIR__).'/checkout-report-view.php'; $details = ob_get_clean();
check($faultRows['Catalog and search · catalog-search.js · TypeError'] === ['—',3,'—','—','—','—'], 'JS detail columns');
check(count($faultRows)===3 && !str_contains($details,'private') && str_contains($details,'Nova Poshta / checkout.js'), 'Bounded source and distinct same-name checkout scripts');
// A successful API response may include no events, partial observations or a
// threshold flag. No zeros should leak across devices, periods or operations.
$scopes = [
    'desktop'=>['ux_load_slow'=>1],
    'mobile'=>['ux_cart_watch'=>2,'ux_review_fast'=>1,'checkout_diag_ready'=>1,'checkout_submit'=>1],
    'tablet'=>['ux_review_failed'=>1,'checkout_issue_review'=>1],
];
$report[0]['events'] = $scopes;
$report[1]['events'] = $scopes;
$report[1]['limited'] = true;
ob_start(); include dirname(__DIR__).'/checkout-report-view.php'; $coverageHtml = ob_get_clean();
check(str_contains($coverageHtml, 'A dash (—)') && str_contains($coverageHtml, 'Missing signals can hide errors.'), 'Explain observed zero vs missing coverage');
check($signals['Checkout recalculation failed'] === ['—',0,1,'—','—',1], 'Only a measured review supplies a zero. Keep positive reports without a timer.');
check($signals['Cart request error (including recovered requests)'] === ['—',0,'—','—','—','—'], 'A page load is not a cart update');
check($activity['Additions to cart'][0] === '—', 'A timing alone is not shopping activity coverage');
check($diagnostics['WooCommerce error responses'] === ['—',0,'—','—','—','—'], 'Require checkout attempts, not unrelated data');
check($diagnostics['Orders accepted after a problem'] === array_fill(0,6,'—'), 'Basic consent gives no retry baseline');
check($cartOutcomes['Automatic retry succeeded'] === array_fill(0,6,'—'), 'Without an automatic retry, do not claim zero recoveries');
check($orders['Orders with status Failed'] === ['—',1,'—','—','—','—'], 'Device-level Woo counts do not inherit GA4 limits');
$report[0]['events'] = [];
ob_start(); include dirname(__DIR__).'/checkout-report-view.php'; ob_end_clean();
check($activity['Search result views'][0]==='—' && $diagnostics['Submit attempts'][0]==='—','Empty GA4 response is not a measured zero');
// Exercise the live query builder with fake GA4 responses and a period without errors.
class OfflineGA {
    public static array $calls=[];
    public static bool $interrupted=true;
    static function get(){return new self();}
    function is_success(){return true;}
    function http_post($url,$body){
        self::$calls[]=$body;
        if (str_ends_with($url,':runReport')) {
            return ['dimensionHeaders'=>[], 'rows'=>self::$interrupted ? [
                ['dimensionValues'=>[['value'=>'checkout_interrupted'],['value'=>'mobile'],['value'=>'']],
                 'metricValues'=>[['value'=>'5']]]] : []];
        }
        return ['funnelTable'=>['dimensionHeaders'=>[], 'metricHeaders'=>[['name'=>'activeUsers'],['name'=>'funnelStepAbandonments']],
          'rows'=>[['dimensionValues'=>[['value'=>'1. problem'],['value'=>'mobile']],
                    'metricValues'=>[['value'=>'3'],['value'=>'2']]]]]];
    }
}
class_alias(OfflineGA::class,'RankMath\\Google\\Api');
$GLOBALS['mockConfig']=['property_id'=>'123','stream_id'=>'456'];
function get_transient($key){return false;}
function is_admin(){return false;}
$metrics=Lavka_Checkout_Report::collect([$ranges[0]],'retail')[0];
check($metrics['retries']['mobile']===['users'=>3,'completed'=>1,'missing'=>2], 'Report uses users, not the five recorded interruptions');
$retryQuery=OfflineGA::$calls[2];
check(count(OfflineGA::$calls)===3 && $retryQuery['dimensionFilter']===OfflineGA::$calls[0]['dimensionFilter']
    && count($retryQuery['dimensionFilter']['andGroup']['expressions'])===2, 'Preserve stream and shopper filters only');
check($retryQuery['funnel']['isOpenFunnel']===false && $retryQuery['funnel']['steps'][1]['withinDurationFromPriorStep']==='1800s'
    && $retryQuery['funnel']['steps'][1]['filterExpression']['funnelEventFilter']['eventName']==='checkout_recovered', 'Closed recovery window');
OfflineGA::$calls=[];
OfflineGA::$interrupted=false;
check(Lavka_Checkout_Report::collect([$ranges[0]])[0]['retries']===null && count(OfflineGA::$calls)===2, 'Skip calls without eligible signals');
echo "Checkout report assertions passed\n";
