<?php
/** Offline tests, no WordPress or database required. */
define('WP_CLI', true);
function home_url() { return 'https://fixture.invalid'; }
function wp_parse_url($url, $part) { return parse_url($url, $part); }
function check_stock_test($ok, $label) {
    if (!$ok) throw new RuntimeException($label);
}
ob_start();
require dirname(__DIR__).'/check_stock_index.php';
$output = ob_get_clean();
check_stock_test(str_contains($output, '"state":"wrong_site"'), 'wrong site refused before querying');
$zero = Lavka_Daily_Stock_Check::ZERO;
$row = ['valid'=>'1','has_row'=>'1','kind'=>'product','managed'=>'yes','state'=>'instock',
    'lookup_status'=>'instock','qty'=>'1.5','lookup_qty'=>'1.500000','has_term'=>'0'];
$visible = $zero;
Lavka_Daily_Stock_Check::tally($visible, $row);
Lavka_Daily_Stock_Check::tally($visible, ['managed'=>'no','lookup_qty'=>null] + $row);
Lavka_Daily_Stock_Check::tally($visible, ['kind'=>'product_variation','has_term'=>'1'] + $row);
check_stock_test($visible === ['products'=>3] + $zero, 'healthy, unmanaged and variation');
Lavka_Daily_Stock_Check::tally($visible, ['lookup_status'=>'outofstock','has_term'=>'1','lookup_qty'=>'0'] + $row);
check_stock_test($visible === array_replace($zero, ['products'=>4,'affected'=>1,'status'=>1,'qty'=>1,'term'=>1,'false_out'=>1]), 'overlap');
Lavka_Daily_Stock_Check::tally($visible, ['state'=>'outofstock','has_term'=>'1','qty'=>'0','lookup_qty'=>null] + $row);
Lavka_Daily_Stock_Check::tally($visible, ['lookup_status'=>''] + $row);
Lavka_Daily_Stock_Check::tally($visible, ['has_row'=>'0','valid'=>'0'] + $row);
Lavka_Daily_Stock_Check::tally($visible, ['valid'=>null] + $row);
check_stock_test($visible === array_replace($zero, ['products'=>8,'affected'=>5,'status'=>3,'qty'=>2,'term'=>1,'false_out'=>1,
    'false_in'=>1,'blank_status'=>1,'missing_row'=>1,'ambiguous'=>2]), 'missing data, null quantity and false availability');
$today = '2026-12-31';
$last = ['ts'=>$today.' 01:02:03','status'=>'OK','not_found'=>'0','updated'=>'10'];
$report = ['last'=>$last,'scheduled'=>true,'verifier'=>true,'visible'=>$zero,'other'=>$zero];
check_stock_test(Lavka_Daily_Stock_Check::problems($report, $today) === [], 'healthy report');
foreach ([null,['ts'=>'2026-12-30 01:02:03']+$last,['status'=>'CHECKPOINT']+$last,
    ['not_found'=>'1']+$last,['updated'=>'0']+$last] as $bad) {
    check_stock_test(Lavka_Daily_Stock_Check::problems(['last'=>$bad]+$report, $today) === ['full_sync'], 'nightly alert');
}
check_stock_test(Lavka_Daily_Stock_Check::problems(['scheduled'=>false,'verifier'=>false,'visible'=>$visible,
    'other'=>$visible]+$report, $today) === ['schedule','verifier','visible','other'], 'independent alarms');
echo "OK stock monitor\n";
