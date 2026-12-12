<?php
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__); define('HOUR_IN_SECONDS', 3600); define('LPS_CAP', 'manage_options');
define('LPS_PRODUCT_ANALYTICS_QUERY_PATH', '/analytics/query');
define('LPS_PRODUCT_ANALYTICS_CAPABILITIES_PATH', '/analytics/capabilities');
class WP_Error {
    public function __construct(private string $code, private string $message, private array $data) {}
    public function get_error_data() { return $this->data; }
    public function get_error_message() { return $this->message; }
}
function add_action($name, $callback, ...$args) { $GLOBALS['actions'][$name] = $callback; }
function __($s, $d = '') { return $s; }
function sanitize_key($s) { return strtolower((string)$s); }
function sanitize_text_field($s) { return (string)$s; }
function absint($n) { return abs((int)$n); }
function get_current_user_id() { return $GLOBALS['user'] ?? 1; }
function get_transient($key) { return $GLOBALS['sessions'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['sessions'][$key] = $value; }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function wp_date($format) { return isset($GLOBALS['testClock']) ? (new DateTimeImmutable($GLOBALS['testClock']))->format($format) : date($format); }
function lps_analytics_scenario_row($id) { return $id === 1 ? $GLOBALS['scenario'] : null; }
function lps_analytics_scenario_decode_row($row) { return $row; }
function lavka_get_global_warehouse_groups_revision() { return $GLOBALS['revision'] ?? 'revision-1'; }
function lavka_get_transit_warehouse_ids() { return $GLOBALS['transitIds'] ?? [9]; }
function lavka_get_global_warehouse_groups() { return [['code' => 'group', 'name' => 'Group', 'warehouseIds' => [1, 7]]]; }
function lps_product_analytics_v4_sanitize_query($query) { return $query; }
require __DIR__ . '/fixtures/current-network-stock.php';
function lps_product_analytics_v4_request_java($path, $query) {
    if ($path === LPS_CURRENT_NETWORK_STOCK_PATH) return current_stock_fixture($query, lps_product_analytics_v4_request_java(LPS_ASSEMBLY_PATH, $query));
    if ($path === LPS_ASSEMBLY_PATH) return $GLOBALS['graph'] ?? ['version'=>2,'revision'=>'fixture','nodes'=>array_map(static fn($sku)=>['sku'=>$sku,'manufactured'=>false,'issues'=>[]],$query['rootSkus']),'edges'=>[]];
    if ($path === LPS_PRODUCT_ANALYTICS_CAPABILITIES_PATH) return $GLOBALS['capabilities'];
    $GLOBALS['queries'][] = $query; return !empty($GLOBALS['responseQueue']) ? array_shift($GLOBALS['responseQueue']) : $GLOBALS['response'];
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function lps_product_analytics_v4_probe_capabilities($query) { $GLOBALS['capabilityQueries'][] = $query; return ['ok' => true]; }
require __DIR__ . '/../inc/purchase-planning-model.php';
require __DIR__ . '/../inc/purchase-planning.php';
function check($condition, $message) { if (!$condition) throw new RuntimeException($message); }
function rejected(callable $call, string $message): void {
    $rejected = false;
    try { $call(); } catch (InvalidArgumentException | RuntimeException $expected) { $rejected = true; }
    check($rejected, $message);
}
$scenario = ['id' => 1, 'uuid' => 'scenario-1', 'version' => 2, 'status' => 'active', 'schemaVersion' => 4, 'name' => 'Test', 'profile' => [
    'context' => ['sourceDatabase' => 'Paint_Ua', 'warehouseIds' => [1, 7]], 'period' => ['from' => '2026-08-01', 'to' => '2026-08-30'],
    'productFilters' => ['currentSuppliers' => ['mode' => 'INCLUDE', 'values' => ['Kreul']]],
    'movementFilters' => ['operationKinds' => ['mode' => 'EXCLUDE', 'values' => ['TRANSFER']]],
    'calculation' => ['includeReturns' => true], 'purchasePlanning' => ['enabled' => true, 'allowTransfers' => false, 'groups' => [
        ['code' => 'group', 'receivingWarehouseId' => 7, 'leadTimeDays' => 5, 'targetDays' => 20, 'safetyDays' => 5]]]]];
$token = lps_purchase_start(1, 2)['token'];
check(lps_purchase_session($token)['query']['calculation']['availability']['enabled'] === true, 'Days of stockout are requested even with correction disabled');
check(count($capabilityQueries) === 1, 'Start warms Java capabilities before the paginated preview');
$answers = ['transit'=>'EXCLUDE','other'=>'LIST','lines'=>['group'=>"abc  7,5"]];
$run = lps_purchase_start(1, 2, $answers);
check(lps_purchase_session($run['token'])['receiptAnswers']['quantities'] === ['ABC'=>['group'=>7.5]], 'Receipt answers normalized and pinned at start');
foreach ([[], ['other'=>'NONE','transit'=>'invalid'], array_merge($answers,['lines'=>[]]), array_merge($answers,['lines'=>['wrong'=>'ABC 1']]),
    array_merge($answers,['lines'=>['group'=>"ABC 1\nabc 2"]]),array_merge($answers,['lines'=>['group'=>'ABC -4']])] as $invalid) {
    rejected(fn()=>lps_purchase_start(1,2,$invalid),'Invalid or incomplete run receipts must be rejected');
}
$includedRun = lps_purchase_start(1, 2, $answers + ['oneOffSales'=>'INCLUDE']);
$includedState = lps_purchase_session($includedRun['token']);
check($includedState['groups'][0]['includeOneOffSales'] && $includedState['query']['calculation']['oneOffSales']==='INCLUDE', 'Order override pins the same mode for every page and draft edit');
check(lps_purchase_session($token)['query']['calculation']['oneOffSales']==='EXCLUDE', 'Previous run stays unchanged');
rejected(fn()=>lps_purchase_start(1,2,$answers+['oneOffSales'=>'bad']), 'Reject invalid run mode');
$user = 2;
rejected(fn() => lps_purchase_session($token), 'Preview token must be user-bound');
$user = 1;
rejected(fn() => lps_purchase_start(1, 1), 'Reject stale scenario version');
$transit = ['warehouseId' => 9, 'generationId' => 99, 'status' => 'NO_IN_TRANSIT_STOCK'];
$response = ['ok' => true, 'rows' => [['sku' => 'ONE', 'inTransitStock' => $transit]], 'context' => ['analyticsSchemaVersion' => 7,
    'periodFrom' => '2026-08-01', 'periodTo' => '2026-08-30', 'warehouses' => [['id' => 1, 'generationId' => 10], ['id' => 7, 'generationId' => 11]]],
    'totals' => ['productCount' => 2], 'errors' => [], 'nextCursor' => 'page-two'];
$response['context']['analyticsSchemaVersion'] = 5;
rejected(fn() => lps_purchase_page($token, 0), 'Old free-stock interpretation is rejected');
$response['context']['analyticsSchemaVersion'] = 7;
$response['rows'][0]['internalTransferReservations']=['calculationVersion'=>1,'status'=>'CAPTURED','accounts'=>[
    ['sourceWarehouseId'=>7,'generationId'=>999,'documentId'=>123,'quantity'=>6]]];
rejected(fn() => lps_purchase_page($token, 0), 'Reservation generation must match the stock snapshot');
$response['rows'][0]['internalTransferReservations']['accounts']=[];
$first = lps_purchase_page($token, 0);
check(!$first['complete'] && $first['loaded'] === 1, 'Partial pagination stays incomplete');
check($queries[0]['productFilters'] === $scenario['profile']['productFilters'], 'Keep supplier filter on query');
check($queries[0]['movementFilters'] === $scenario['profile']['movementFilters'], 'Keep operation filter on query');
rejected(fn() => lps_purchase_adjust($token, 'ONE', []), 'Reject editing incomplete preview');
rejected(fn() => lps_purchase_page($token, 0), 'Reject duplicate page');
$response['context']['warehouses'][0]['generationId'] = 11;
rejected(fn() => lps_purchase_page($token, 1), 'Reject generation drift');
$response['context']['warehouses'][0]['generationId'] = 10;
$response['rows'] = [['sku' => 'TWO', 'inTransitStock' => $transit]]; $response['nextCursor'] = null;
$response['rows'][0]['inTransitStock']['generationId'] = 100;
rejected(fn() => lps_purchase_page($token, 1), 'Reject transit source generation drift');
$response['rows'][0]['inTransitStock']['generationId'] = 99;
$last = lps_purchase_page($token, 1);
check($last['complete'] && $last['loaded'] === 2, 'Only accept complete unique SKU set');
$transitIds = [9, 10];
rejected(fn() => lps_purchase_session($token), 'Transport configuration change invalidates adjustment and export');
$transitIds = [];
rejected(fn() => lps_purchase_session($token), 'Disabling transit also invalidates preview');
$transitIds = [9];
$revision = 'revision-2';
rejected(fn() => lps_purchase_session($token), 'Reject changed group revision');
$revision = 'revision-1';
$scenario['version']++;
rejected(fn() => lps_purchase_session($token), 'Reject changed scenario after completion');
echo "PASS: user isolation, scenario versions, immutable filters, pagination completeness and generation/group drift\n";

$scenario['profile']['purchasePlanning']['packRounding'] = 'DOWN';
$scenario['profile']['purchasePlanning']['stockoutCorrectionEnabled'] = true;
$scenario['profile']['purchasePlanning']['maxDemandMultiplier'] = 1.1;
$scenario['profile']['calculation']['availability'] = ['enabled' => false, 'groupCode' => 'group', 'filter' => ['availabilityStatus' => ['MEASURED']]];
$start = lps_purchase_start(1, $scenario['version']);
check($start['groups'][0]['packRounding'] === 'DOWN' && $start['groups'][0]['maxDemandMultiplier'] === 1.1, 'Preview freezes scenario rounding and cap');
check($start['query']['calculation']['availability']['enabled'] === true
    && $start['query']['calculation']['availability']['groupCode'] === 'group'
    && $start['query']['calculation']['availability']['filter'] === ['availabilityStatus' => ['MEASURED']], 'Correction enables history without erasing availability filters');
$key = lps_purchase_session_key($start['token']);
$sessions[$key]['previewVersion'] = 11;
rejected(fn() => lps_purchase_session($start['token']), 'Old calculation version requires a fresh preview');
echo "PASS: scenario demand/rounding snapshot, history request and old-preview invalidation\n";

$graph = ['version'=>2,'revision'=>'fixture-with-child','nodes'=>[
    ['sku'=>'PARENT','manufactured'=>false,'issues'=>[]], ['sku'=>'CHILD','manufactured'=>true,'issues'=>[]]],
    'edges'=>[['parent'=>'PARENT','child'=>'CHILD','factor'=>0.25,'source'=>'ALL_RAZBORKA_SLOJ','rowId'=>'1']]];
$token = lps_purchase_start(1, $scenario['version'])['token'];
$response['rows'] = [['sku'=>'PARENT','inTransitStock'=>$transit]]; $response['totals']['productCount']=1;
$page=lps_purchase_page($token,0);
check(!$page['complete'] && $page['total']===2, 'Finding unselected children extends loading');
$response['context']['warehouses'][0]['generationId']=99;
$response['rows'] = [['sku'=>'CHILD','inTransitStock'=>$transit]];
rejected(fn()=>lps_purchase_page($token,1),'Dependent analytics must use the same snapshot generations');
$response['context']['warehouses'][0]['generationId']=10;
$page=lps_purchase_page($token,1);
$query=end($queries);
check($query['productFilters']===['skus'=>['mode'=>'INCLUDE','values'=>['CHILD']]],'Child query clears supplier and all other product filters');
check(!isset($query['calculation']['availability']['filter']),'Availability must not hide a consuming child');
check($page['complete'] && $page['replaceItems'] && count($page['items'])===2,'Complete network replaces provisional rows');
check(count(lps_purchase_adjust($token,'CHILD',[])['items'])===2,'Editing child recalculates the network');
$token = lps_purchase_start(1, $scenario['version'])['token'];
$response['rows'] = [['sku'=>'PARENT'],['sku'=>'CHILD']]; $response['totals']['productCount']=2;
$page=lps_purchase_page($token,0);
check($page['complete'] && count($page['items'])===2,'Already selected child is forecast once');
$scenario['profile']['productFilters']['currentSuppliers']['values'][]='Other';
rejected(fn()=>lps_purchase_start(1,$scenario['version']),'A supplier order requires exactly one supplier');
echo "PASS: descendant discovery, independent supplier scope, generation checks, recalculation and deduplication\n";

function current_user_can($cap) { return true; }
function check_admin_referer($nonce) {}
function wp_unslash($value) { return $value; }
function esc_html($value) { return $value; }
function wp_die($message) { throw new RuntimeException($message); }
function lps_product_analytics_export_metadata($query,$extra) { return []; }
function lps_product_analytics_export_csv($columns,$rows,$filename) { $GLOBALS['exported']=$rows; }
function lps_product_analytics_export_xlsx($columns,$rows,$metadata,$filename,$details=[],$title='') { $GLOBALS['xlsxDetails']=$details; }
array_pop($scenario['profile']['productFilters']['currentSuppliers']['values']);
$graph['nodes'][]=['sku'=>'FOREIGN','manufactured'=>false,'issues'=>[]];
$token=lps_purchase_start(1,$scenario['version'])['token'];
$response['rows']=[['sku'=>'PARENT','dimensions'=>['currentSuppliers'=>['Kreul']]],
    ['sku'=>'CHILD','dimensions'=>['currentSuppliers'=>['Kreul']]], ['sku'=>'FOREIGN','dimensions'=>['currentSuppliers'=>['Other']]]];
$response['totals']['productCount']=3;
$response['rows'][0]['internalTransferReservations']=['calculationVersion'=>1,'status'=>'CAPTURED','accounts'=>[]];
$response['rows'][0]['warehouseBreakdown']=array_map(static fn($id)=>['warehouseId'=>$id,
    'metrics'=>['physicalQuantity'=>20,'availableQuantity'=>20,'regularSoldUnits'=>5,'expenseQuantity'=>10,'returnQuantity'=>0],
    'orderPolicy'=>['orderAllowed'=>true,'reserveAboveForecast'=>0,'maximumStockLimited'=>false]], [1,7]);
lps_purchase_page($token,0);
$_POST=['token'=>$token,'format'=>'csv'];
$actions['admin_post_lps_purchase_export']();
check(array_column($exported,'sku')===['CHILD','PARENT'],'Actual export includes analytical children and excludes foreign-supplier roots');
$exportBySku=array_column($exported,null,'sku');
check($exportBySku['CHILD']['final']===0.0 && $exportBySku['CHILD']['supplierAmount']===0.0,'A child with incomplete analytics still has zero supplier order and amount');
check($exportBySku['CHILD']['status']==='Review required','A zero child order does not conceal incomplete manufacturing data');
check($exportBySku['PARENT']['children']==='CHILD' && $exportBySku['CHILD']['parents']==='PARENT','Report exposes both sides of the recipe');
check($exportBySku['PARENT']['periodExpense']===20.0 && $exportBySku['PARENT']['analysisPhysical']===20.0 && $exportBySku['PARENT']['stockMonths']===1.2,'Summary export contains historical expense and current captured stock/months');
$_POST['format']='xlsx'; $actions['admin_post_lps_purchase_export']();
$detailChildren=array_values(array_filter($xlsxDetails[0]['rows'],static fn($row)=>$row['sku']==='CHILD'));
check(count($detailChildren)===1 && $detailChildren[0]['purchase']===0.0 && $detailChildren[0]['final']===0.0 && $detailChildren[0]['parents']==='PARENT',
    'The real XLSX action also includes child group detail with zero supplier order');
$graph['revision']='changed';
rejected(fn()=>$actions['admin_post_lps_purchase_export'](),'Changed recipes block actual export until recalculation');
echo "PASS: actual CSV export supplier isolation and recipe revision guard\n";

$scenario['profile']['movementFilters']['operationKinds']=['mode'=>'INCLUDE','values'=>['*РОЗНИЦА','МУЛЬТИСБОРКА','РАСХОДНИКИ']];
$start=lps_purchase_start(1,$scenario['version']);
check($start['query']['movementFilters']===$scenario['profile']['movementFilters'],'Legacy scenario starts and preserves actual outgoing filters; Java v2 excludes assembly from demand');
$graph['version']=1;
rejected(fn()=>lps_purchase_assembly_graph(['rootSkus'=>['PARENT'],'query'=>$start['query']]),'Old Java demand semantics cannot be used with the new planner');
check(array_key_exists('childCoverageShortfall',$exported[0]) && array_key_exists('childCoverageWarning',$exported[0]),'Export includes explicit child coverage columns');
echo "PASS: legacy assembly selection, old-backend guard and coverage export fields\n";

$graph=['version'=>2,'revision'=>'missing-child','nodes'=>[
    ['sku'=>'PARENT','manufactured'=>false,'issues'=>[]],
    ['sku'=>'CHILD','manufactured'=>true,'issues'=>[]],
    ['sku'=>'MISSING','manufactured'=>true,'issues'=>['ASSEMBLY_ROLE_REQUIRED']]],
    'edges'=>[['parent'=>'PARENT','child'=>'CHILD','factor'=>1,'source'=>'ALL_RAZBORKA','rowId'=>'1'],
        ['parent'=>'PARENT','child'=>'MISSING','factor'=>1,'source'=>'ALL_RAZBORKA','rowId'=>'2']]];
$error=new WP_Error('java_request_failed','Unknown SKU', ['httpStatus'=>400,'code'=>'UNSUPPORTED_FILTER_VALUE',
    'body'=>['details'=>['filter'=>'skus','values'=>['MISSING']]]]);
$response['rows']=[['sku'=>'PARENT','inTransitStock'=>$transit]];$response['totals']['productCount']=1;
$token=lps_purchase_start(1,$scenario['version'])['token'];lps_purchase_page($token,0);
$response['rows']=[['sku'=>'CHILD','inTransitStock'=>$transit]];
$responseQueue=[$error,$response];$page=lps_purchase_page($token,1);
check($page['complete'] && $page['loaded']===2 && $page['total']===3,'Missing child does not abort known descendants');
check(end($queries)['productFilters']['skus']['values']===['CHILD'],'Retry requests only known children');
check(lps_purchase_session($token)['missingChildren']===['MISSING'],'Missing child is retained explicitly');
$items=array_column($page['items'],null,'sku');
check(in_array('ASSEMBLY_CHILD_DATA_REQUIRED',$items['MISSING']['groups'][0]['issues'],true),'Missing child data is unknown');
check(in_array('ASSEMBLY_DEPENDENCY_REQUIRED',$items['PARENT']['groups'][0]['issues'],true),'Missing child blocks parent');
check($items['MISSING']['stockReport']['total']['physical']===null,'Missing child stock is not fabricated as zero');
check($items['PARENT']['groups'][0]['recommendedQuantity']===null,'No supplier order from unknown child');

$graph['nodes']=[$graph['nodes'][0],$graph['nodes'][2]];$graph['edges']=[$graph['edges'][1]];
$response['rows']=[['sku'=>'PARENT','inTransitStock'=>$transit]];
$response['context']['transit']['sources']=[['warehouseId'=>9,'generationId'=>99]];
$token=lps_purchase_start(1,$scenario['version'])['token'];lps_purchase_page($token,0);
$capabilities=['compatibleGeneration'=>true,'analyticsSchemaVersion'=>7,'warehouses'=>$response['context']['warehouses'],'transit'=>['sources'=>[['warehouseId'=>9,'generationId'=>99]]]];
$capabilities['warehouses'][0]['generationId']=99;$responseQueue=[$error];
rejected(fn()=>lps_purchase_page($token,1),'Empty child batch still rejects snapshot drift');
$capabilities['warehouses'][0]['generationId']=10;$capabilities['transit']['sources'][0]['generationId']=100;$responseQueue=[$error];
rejected(fn()=>lps_purchase_page($token,1),'Empty child batch still rejects transit generation drift');
$capabilities['transit']['sources'][0]['generationId']=99;$responseQueue=[$error];$page=lps_purchase_page($token,1);
check($page['complete'] && $page['loaded']===1 && $page['total']===2,'All missing children complete as unknown without querying all products');
$bad=new WP_Error('java_request_failed','Unknown SKU',['httpStatus'=>400,'code'=>'UNSUPPORTED_FILTER_VALUE','body'=>['details'=>['filter'=>'skus','values'=>['UNREQUESTED']]]]);
check(lps_purchase_missing_child_skus($bad,['MISSING'])===[],'Unrequested SKU cannot be removed');
$bad=new WP_Error('java_transport_error','Timeout',['httpStatus'=>0]);
check(lps_purchase_missing_child_skus($bad,['MISSING'])===[],'Transport failure must not be accepted as missing data');
echo "PASS: missing descendants, exact backend errors, bounded retry, empty-batch generation guard and unknown stock\n";

$scenario['profile']['period'] = ['mode'=>'ROLLING_DAYS','days'=>190];
$testClock = '2026-10-14 23:59:59';
$relative = lps_purchase_start(1,$scenario['version']);
$relativeState = lps_purchase_session($relative['token']);
check($relative['query']['period'] === ['from'=>'2026-04-08','to'=>'2026-10-14'] && $relativeState['periodDays']===190,
    'A new forecast resolves exactly 190 inclusive days from the site date');
$testClock = '2026-10-15 00:00:01';
check(lps_purchase_session($relative['token'])['query']['period'] === $relative['query']['period'],
    'A running forecast keeps its dates across midnight');
$next = lps_purchase_start(1,$scenario['version']);
check($next['query']['period'] === ['from'=>'2026-04-09','to'=>'2026-10-15'], 'The next forecast advances both dates');
check($scenario['profile']['period'] === ['mode'=>'ROLLING_DAYS','days'=>190], 'Calculated dates never replace the saved duration');
unset($testClock);
echo "PASS: relative forecast dates, inclusive day count, midnight stability and next-run refresh\n";
