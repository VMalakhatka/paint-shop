<?php
// CLI-only, deterministic fixtures. No WordPress bootstrap or Folio access.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function sanitize_key($value) { return strtolower((string)$value); }
function sanitize_text_field($value) { return strip_tags((string)$value); }
function absint($value) { return abs((int)$value); }
function rest_sanitize_boolean($value) { return filter_var($value, FILTER_VALIDATE_BOOLEAN); }
function __($value, $domain = '') { return $value; }
function add_action(...$args) {}
require __DIR__ . '/../inc/purchase-planning-model.php';
require __DIR__ . '/../inc/analytics-scenarios.php';
function check($condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function member(int $id, float $stock, float $sales): array {
    return ['warehouseId' => $id, 'metrics' => ['physicalQuantity' => $stock, 'availableQuantity' => $stock, 'regularSoldUnits' => $sales, 'returnQuantity' => 2],
        'orderPolicy' => ['orderAllowed' => true, 'reserveAboveForecast' => 0, 'maximumStockLimited' => false]];
}
$configured = [
    ['code' => 'kyiv', 'name' => 'Kyiv', 'warehouseIds' => [1, 7]],
    ['code' => 'odesa', 'name' => 'Odesa', 'warehouseIds' => [5]],
];
$profile = lps_analytics_scenario_default_profile_v4();
$profile['context']['warehouseIds'] = [1, 5, 7];
$profile['productFilters'] = ['currentSuppliers' => ['mode' => 'INCLUDE', 'values' => ['Kreul']]];
$profile['movementFilters'] = ['operationKinds' => ['mode' => 'EXCLUDE', 'values' => ['TRANSFER']]];
$profile['purchasePlanning'] = ['version' => 1, 'enabled' => true, 'allowTransfers' => true, 'groups' => [
    ['code' => 'kyiv', 'receivingWarehouseId' => 7, 'leadTimeDays' => 5, 'targetDays' => 20, 'safetyDays' => 5],
    ['code' => 'odesa', 'receivingWarehouseId' => 5, 'leadTimeDays' => 5, 'targetDays' => 20, 'safetyDays' => 5],
]];
$saved = lps_analytics_scenario_sanitize_profile($profile);
check($saved === lps_analytics_scenario_sanitize_profile($saved), 'Scenario survives repeated sanitization');
check($saved['period'] === ['mode'=>'ROLLING_DAYS','days'=>190], 'New scenarios store a relative duration without stale dates');
check(lps_analytics_period_resolve(['mode'=>'ROLLING_DAYS','days'=>2], '2024-03-01') === ['from'=>'2024-02-29','to'=>'2024-03-01'], 'Relative period crosses leap day');
check(lps_analytics_period_resolve(['mode'=>'ROLLING_DAYS','days'=>1], '2026-01-01') === ['from'=>'2026-01-01','to'=>'2026-01-01'], 'One day includes today exactly once');
check(lps_analytics_period_resolve(['mode'=>'ROLLING_DAYS','days'=>3], '2026-01-01') === ['from'=>'2025-12-30','to'=>'2026-01-01'], 'Relative period crosses the year boundary');
check(lps_analytics_period_resolve(['from'=>'2026-08-01','to'=>'2026-08-30'],'2026-10-14') === ['from'=>'2026-08-01','to'=>'2026-08-30'], 'Historical fixed scenarios keep their dates');
foreach ([0,-1,1.5,3651,'bad'] as $invalidDays) {
    $rejectedDays = false;
    try { lps_analytics_period_profile(['mode'=>'ROLLING_DAYS','days'=>$invalidDays]); }
    catch (InvalidArgumentException $e) { $rejectedDays = true; }
    check($rejectedDays,'Reject invalid relative day count');
}
check($saved['productFilters'] === $profile['productFilters'] && $saved['movementFilters'] === $profile['movementFilters'], 'Purchase settings do not erase analytics filters');
check($saved['purchasePlanning']['groups'][0]['code'] === 'kyiv', 'Keep stable group identity');
check(!isset($saved['purchasePlanning']['groups'][0]['warehouseIds']), 'Do not copy mutable global composition into scenario');
$groups = lps_purchase_resolve_groups($saved, $configured);
$row = ['internalTransferReservations' => ['calculationVersion' => 1, 'status' => 'CAPTURED', 'accounts' => []], 'sku' => 'TEST-1', 'productName' => 'Test', 'dimensions' => ['currentSuppliers' => ['Kreul'], 'packageQuantity' => 10, 'minimumOrderQuantity' => 10],
    'metrics' => ['grossProfit' => 100], 'networkOrderPolicy' => ['orderAllowed' => true, 'status' => 'ALLOWED'],
    'inTransitStock' => ['warehouseId' => 9, 'generationId' => 99, 'status' => 'NO_IN_TRANSIT_STOCK'],
    'warehouseBreakdown' => [member(1, 10, 60), member(7, 20, 30), member(5, 200, 30)]];
$inputs = ['kyiv' => ['openOrders' => 0, 'receiptsReviewed' => true], 'odesa' => ['openOrders' => 0, 'receiptsReviewed' => true]];
$a = lps_purchase_calculate($row, $groups, 30, false, $inputs);
check($a['groups'][0]['regularSales'] === 90.0 && $a['groups'][0]['target'] === 90.0, 'Aggregate group demand exactly once');
check($a['groups'][0]['coverageDays'] === 10.0, 'Group coverage is computed from total stock and demand');
check($a['groups'][0]['recommendedQuantity'] === 60.0, 'Purchase subtracts stock once');
$testProfile = $profile;
$testProfile['calculation']['oneOffSales'] = 'EXCLUDE';
$testProfile['purchasePlanning']['includeOneOffSales'] = true;
$testProfile = lps_analytics_scenario_sanitize_profile($testProfile);
check($testProfile['calculation']['oneOffSales'] === 'EXCLUDE' && $testProfile['purchasePlanning']['includeOneOffSales'], 'Independent scenario modes');
$including = lps_purchase_resolve_groups($testProfile, $configured);
$withExtra = $row;
foreach ([4, 6, 0] as $i => $extra) $withExtra['warehouseBreakdown'][$i]['metrics']['oneOffSoldUnits'] = $extra;
$withResult = lps_purchase_calculate($withExtra, $including, 30, false, $inputs);
check($withResult['groups'][0]['regularSales'] === 100.0 && $withResult['groups'][0]['recommendedQuantity'] === 70.0, 'Extra units once per warehouse before pack rounding');
check($withResult['stockReport']['groups']['kyiv']['regularSales'] === 100.0, 'Stock summary uses the forecast basis');
check(lps_purchase_calculate($withExtra, $groups, 30, false, $inputs)['groups'][0]['recommendedQuantity'] === 60.0, 'Existing plans omit extra sales');
check(lps_purchase_calculate($row, $including, 30, false, $inputs)['groups'][0]['recommendedQuantity'] === null, 'Missing extra sales cannot act as confirmed zero');
check($a['groups'][0]['returns'] === 4.0, 'Show returns without silently netting unclassified returns');
$a = lps_purchase_calculate($row, $groups, 30, true, $inputs);
check($a['groups'][0]['transferIn'] === 60.0 && $a['groups'][1]['transferOut'] === 60.0, 'Transfer conserves quantity');
check($a['groups'][0]['recommendedQuantity'] === 0.0, 'Transfer reduces purchase need');
check($a['groups'][1]['available'] - $a['groups'][1]['transferOut'] >= $a['groups'][1]['target'], 'Protect donor target');
$a = lps_purchase_calculate($row, $groups, 30, false);
check($a['groups'][0]['finalQuantity'] === null, 'Unknown incoming orders are not silently zero');
$edits = $inputs;
$edits['kyiv'] += ['pack' => 14, 'moq' => 100];
$a = lps_purchase_calculate($row, $groups, 30, false, $edits);
check($a['groups'][0]['recommendedQuantity'] === 112.0, 'Round to supplier pack after MOQ');
$edits['kyiv'] = ['openOrders' => 0, 'quantity' => 20, 'reason' => 'Manager confirmed', 'receiptsReviewed' => true];
$a = lps_purchase_calculate($row, $groups, 30, false, $edits);
check($a['groups'][0]['finalQuantity'] === 20.0, 'Allow valid manager adjustment with reason');
$edits['kyiv']['quantity'] = 21;
$a = lps_purchase_calculate($row, $groups, 30, false, $edits);
check($a['groups'][0]['finalQuantity'] === null, 'Reject adjustment violating pack');
$bad = $row;
$bad['networkOrderPolicy']['orderAllowed'] = false;
$a = lps_purchase_calculate($bad, $groups, 30, false, $inputs);
check($a['groups'][0]['recommendedQuantity'] === null, 'Respect network purchase ban');
$bad = $row;
$bad['warehouseBreakdown'][1]['orderPolicy']['orderAllowed'] = false;
$a = lps_purchase_calculate($bad, $groups, 30, false, $inputs);
check($a['groups'][0]['finalQuantity'] === null, 'Respect receiving warehouse MIN=0');
$bad = $row;
array_shift($bad['warehouseBreakdown']);
$a = lps_purchase_calculate($bad, $groups, 30, false, $inputs);
check($a['groups'][0]['available'] === null && $a['groups'][0]['finalQuantity'] === null, 'Missing member is not zero');
$bad = $row;
$bad['inTransitStock'] = ['warehouseId' => 9, 'generationId' => 99, 'status' => 'CONFIRMED_SUPPLIER_ORIGIN', 'supplierOriginConfirmed' => true, 'availableForPlanningQuantity' => 20];
$edits = ['kyiv' => ['openOrders' => 0, 'inTransit' => 15], 'odesa' => ['openOrders' => 0, 'inTransit' => 10]];
$a = lps_purchase_calculate($bad, $groups, 30, true, $edits);
check($a['groups'][0]['finalQuantity'] === null && $a['groups'][1]['transferOut'] === 0, 'Do not allocate transit twice');
$single = [$groups[0]];
$a = lps_purchase_calculate($bad, $single, 30, false, $inputs);
check($a['groups'][0]['inputs']['inTransit'] === 20.0 && $a['groups'][0]['recommendedQuantity'] === 40.0, 'Single destination automatically deducts confirmed transit');
check($a['groups'][0]['target'] === 90.0 && $a['groups'][0]['regularSales'] === 90.0, 'Transit must not change demand forecast');
$a = lps_purchase_calculate($bad, $groups, 30, false, ['kyiv' => ['openOrders' => 0, 'inTransit' => 20, 'receiptsReviewed' => true], 'odesa' => ['openOrders' => 0, 'inTransit' => 0, 'receiptsReviewed' => true]]);
check($a['groups'][0]['recommendedQuantity'] === 40.0 && $a['groups'][1]['inputs']['inTransit'] === 0.0, 'Shared pool deducted only from allocated group');
$a = lps_purchase_calculate($bad, $groups, 30, false, $inputs);
check($a['groups'][0]['finalQuantity'] === null, 'Several destinations require explicit allocation');
foreach ([[9, 10], [10]] as $ids) {
    $a = lps_purchase_calculate($bad, $single, 30, false, $edits, $ids);
    check($a['transitPool'] === null && in_array('TRANSIT_SOURCE_MISMATCH', $a['groups'][0]['issues'], true), 'Never use legacy source for another configured set');
}
$a = lps_purchase_calculate($bad, $single, 30, false, $inputs, []);
check($a['groups'][0]['recommendedQuantity'] === 60.0 && $a['transitPool'] === 0.0, 'Explicit empty configuration disables deduction');
$bad['inTransitStock']['warehouseId'] = 7;
$a = lps_purchase_calculate($bad, $single, 30, false, $inputs, [7]);
check(in_array('TRANSIT_DESTINATION_OVERLAP', $a['groups'][0]['issues'], true), 'Prevent double counting on-hand and in-transit stock');
$bad['inTransitStock']['warehouseId'] = 9;
foreach (['MIXED_ORIGIN', 'NEGATIVE_TRANSIT_STOCK', 'OPENING_BALANCE_UNATTRIBUTED', 'UNKNOWN'] as $status) {
    $bad['inTransitStock']['status'] = $status;
    $a = lps_purchase_calculate($bad, $single, 30, false, $edits);
    check($a['transitPool'] === null && $a['groups'][0]['finalQuantity'] === null, 'Manual allocation must not bypass unconfirmed source: ' . $status);
}
$bad['inTransitStock']['status'] = 'CONFIRMED_SUPPLIER_ORIGIN';
$bad['inTransitStock']['generationId'] = null;
$a = lps_purchase_calculate($bad, $single, 30, false, $edits);
check($a['groups'][0]['finalQuantity'] === null, 'Require a source snapshot generation');
$bad = $row;
$bad['warehouseBreakdown'][1]['orderPolicy']['maximumStockLimited'] = true;
$bad['warehouseBreakdown'][1]['orderPolicy']['maximumStockLimit'] = 25;
$a = lps_purchase_calculate($bad, $groups, 30, true, $inputs);
check($a['groups'][0]['transferIn'] <= 5 && $a['groups'][0]['finalQuantity'] === null, 'Respect destination cap including transfers and pack rounding');
// Existing excess stock at a routed destination must not block zero replenishment or its donor.
$overCap = $row;
$overCap['warehouseBreakdown'][2]['orderPolicy']['maximumStockLimited'] = true;
$overCap['warehouseBreakdown'][2]['orderPolicy']['maximumStockLimit'] = 6;
$routed = $groups; $routed[1]['supplyFromGroupCode'] = 'kyiv';
$a = lps_purchase_calculate($overCap, $routed, 30, false, $inputs);
check($a['groups'][1]['plannedTransferIn'] === 0.0 && $a['groups'][1]['finalQuantity'] === 0.0, 'Existing over-cap stock permits zero receipt');
check($a['groups'][0]['finalQuantity'] === 60.0, 'Zero receipt into over-cap Odessa does not block Kyiv purchase');
$overlapping = $configured;
$overlapping[1]['warehouseIds'][] = 7;
try { lps_purchase_resolve_groups($saved, $overlapping); throw new RuntimeException('Accepted overlapping groups'); }
catch (InvalidArgumentException $expected) {}
check(lps_purchase_period_days(['from' => '2024-02-01', 'to' => '2024-02-29']) === 29, 'Inclusive leap-year period');
$filter = lps_purchase_filter_data(['minimumStock' => 0, 'groupLevel1Code' => 'ART', 'groupLevel1Name' => 'Art',
    'groupLevel2Code' => 'PAINT', 'groupLevel2Name' => 'Paint', 'groupLevel3Code' => 'ACRYLIC', 'groupLevel3Name' => 'Acrylic']);
check($filter['minimumStock'] === 0.0 && $filter['group']['value'] === 'ART', 'Expose exact minimum stock and primary group for result filters');
check($filter['subgroups'][1] === ['value' => '3:ACRYLIC', 'label' => 'Art › Paint › Acrylic'], 'Expose hierarchical subgroup paths without guessing from names');
try { lps_purchase_period_days(['from' => '2026-02-30', 'to' => '2026-03-01']); throw new RuntimeException('Accepted invalid date'); }
catch (InvalidArgumentException $expected) {}
echo "PASS: scenario roundtrip, group demand, transfer conservation, policy gates, transit, pack/MOQ and manager adjustments\n";

// User's KR-17817: observed sales 11, free stock 6, one pack of 6.
$one = [['code' => 'one', 'name' => 'One', 'warehouseIds' => [1], 'receivingWarehouseId' => 1,
    'leadTimeDays' => 0, 'targetDays' => 30, 'safetyDays' => 0]];
$fixture = ['internalTransferReservations' => ['calculationVersion' => 1, 'status' => 'CAPTURED', 'accounts' => []], 'sku' => 'KR-17817', 'dimensions' => ['currentSuppliers' => ['Kreul'], 'packageQuantity' => 6, 'minimumOrderQuantity' => 0],
    'metrics' => ['grossProfit' => 100], 'networkOrderPolicy' => ['orderAllowed' => true, 'status' => 'ALLOWED'],
    'warehouseBreakdown' => [member(1, 6, 11)]];
$edits = ['one' => ['openOrders' => 0]];
check(lps_purchase_calculate($fixture, $one, 30, false, $edits, [])['groups'][0]['finalQuantity'] === 6.0, 'Pack rounding uses database pack');
$edits['one']['respectPack'] = false;
check(lps_purchase_calculate($fixture, $one, 30, false, $edits, [])['groups'][0]['finalQuantity'] === 5.0, 'Without pack rounding only the need is purchased');
$edits['one'] += ['quantity' => 2, 'reason' => 'Unit purchase confirmed'];
check(lps_purchase_calculate($fixture, $one, 30, false, $edits, [])['groups'][0]['finalQuantity'] === 2.0, 'Two units allowed without pack rounding');
$edits['one']['respectPack'] = true;
check(lps_purchase_calculate($fixture, $one, 30, false, $edits, [])['groups'][0]['finalQuantity'] === null, 'Two units rejected when pack rounding enabled');
$edits['one']['respectPack'] = false;
$fixture['dimensions']['minimumOrderQuantity'] = 3;
check(lps_purchase_calculate($fixture, $one, 30, false, $edits, [])['groups'][0]['finalQuantity'] === null, 'Ignoring pack does not ignore supplier MOQ');
$fixture['dimensions']['minimumOrderQuantity'] = 0;
$fixture['dimensions']['packageQuantity'] = null;
check(lps_purchase_calculate($fixture, $one, 30, false, $edits, [])['groups'][0]['finalQuantity'] === 2.0, 'Unknown pack is not required when disabled');
$edits['one']['quantity'] = 0;
check(lps_purchase_calculate($fixture, $one, 30, false, $edits, [])['groups'][0]['finalQuantity'] === 0.0, 'Explicit zero manager override is retained');
$fixture['warehouseBreakdown'][0]['metrics']['availableQuantity'] = -11;
$fixture['warehouseBreakdown'][0]['metrics']['physicalQuantity'] = 19;
unset($edits['one']['quantity']);
$negative = lps_purchase_calculate($fixture, $one, 30, false, $edits, [])['groups'][0];
check($negative['available'] === -11.0 && $negative['finalQuantity'] === 22.0, 'Negative free stock increases deficit and is not missing data');
$profile['purchasePlanning']['respectPack'] = false;
check(lps_analytics_scenario_sanitize_profile($profile)['purchasePlanning']['respectPack'] === false, 'Scenario retains unpacked mode');
echo "PASS: packing modes, manual unit orders, MOQ, zero override and negative free stock\n";

// Java returns every positive MIN as reserveAboveForecast, including 1 and 0.001.
$fixture['warehouseBreakdown'][0] = member(1, 6, 12);
$fixture['dimensions']['packageQuantity'] = 6;
$edits = ['one' => ['openOrders' => 0, 'respectPack' => false]];
$fixture['warehouseBreakdown'][0]['orderPolicy']['reserveAboveForecast'] = 1;
$minimum = lps_purchase_calculate($fixture, $one, 30, false, $edits, [])['groups'][0];
check($minimum['target'] === 13.0 && $minimum['finalQuantity'] === 7.0, 'MIN=1 is added to forecast through the Java policy');
$fixture['warehouseBreakdown'][0]['orderPolicy']['reserveAboveForecast'] = 0.001;
$minimum = lps_purchase_calculate($fixture, $one, 30, false, $edits, [])['groups'][0];
check($minimum['finalQuantity'] === 6.0 && abs($minimum['target'] - 12.001) < 0.000001, 'Fractional MIN retained in target, whole-unit rounding applied at purchase');
$edits['one']['respectPack'] = true;
check(lps_purchase_calculate($fixture, $one, 30, false, $edits, [])['groups'][0]['finalQuantity'] === 6.0, 'Fractional MIN no longer forces an additional pack');
echo "PASS: positive minimum reserve and fractional pack boundary\n";

foreach ([[6.001, 'UP', 6], [6.5, 'UP', 6], [6.5001, 'UP', 12], [6.5001, 'NONE', 7],
          [11.4, 'DOWN', 6], [5, 'DOWN', 0], [12.5, 'DOWN', 12], [0.001, 'UP', 0]] as [$need, $mode, $expected]) {
    check(lps_purchase_rounded_quantity($need, 0, 6, $mode) === (float)$expected, "Unit and pack boundary: $need $mode");
}
$fixture['warehouseBreakdown'][0] = member(1, 0, 100);
$one[0]['stockoutCorrectionEnabled'] = true;
$one[0]['maxDemandMultiplier'] = 1.1;
$fixture['warehouseGroupBreakdown'] = [['code' => 'one', 'warehouseIds' => [1], 'availability' => ['status' => 'MEASURED'],
    'stockoutDemand' => ['status' => 'ESTIMATED', 'method' => 'SALES_ON_AVAILABLE_END_OF_DAY_DAYS_V1', 'estimatedLostSales' => 120]]];
$edits = ['one' => ['openOrders' => 0, 'packRounding' => 'NONE']];
$forecast = lps_purchase_calculate($fixture, $one, 30, false, $edits, [])['groups'][0];
check(abs($forecast['demand']['adjustedSales'] - 110) < 0.000001 && $forecast['finalQuantity'] === 110.0, '100 actual + 120 estimated is capped at 110');
$fixture['warehouseGroupBreakdown'][0]['stockoutDemand']['estimatedLostSales'] = 5;
check(lps_purchase_calculate($fixture, $one, 30, false, $edits, [])['groups'][0]['finalQuantity'] === 105.0, '100 actual + 5 estimated remains 105');
$fixture['warehouseGroupBreakdown'] = [];
check(lps_purchase_calculate($fixture, $one, 30, false, $edits, [])['groups'][0]['target'] === null, 'Missing group history is not zero lost sales');
$one[0]['maxDemandMultiplier'] = 1;
check(lps_purchase_calculate($fixture, $one, 30, false, $edits, [])['groups'][0]['finalQuantity'] === 100.0, 'K=1 needs no estimate');
$fixture['warehouseBreakdown'][0] = member(1, 0, 0);
$one[0]['maxDemandMultiplier'] = 1.1;
check(lps_purchase_calculate($fixture, $one, 30, false, $edits, [])['groups'][0]['finalQuantity'] === 0.0, 'Zero actual sales cannot be inflated by correction');
$saved['purchasePlanning']['packRounding'] = 'DOWN';
$saved['purchasePlanning']['stockoutCorrectionEnabled'] = true;
$saved['purchasePlanning']['maxDemandMultiplier'] = 1.25;
check(lps_analytics_scenario_sanitize_profile($saved) === $saved, 'New scenario controls roundtrip');

// Odessa needs 30 - 10 = 20. Kyiv needs 90 + 20 - 30 = 80, only at the supplier destination.
$groups[1]['supplyFromGroupCode'] = 'kyiv';
$row['warehouseBreakdown'][2] = member(5, 10, 30);
$routed = lps_purchase_calculate($row, $groups, 30, true, $inputs)['groups'];
check($routed[1]['plannedTransferIn'] === 20.0 && $routed[0]['plannedTransferOut'] === 20.0, 'Destination requirement is conserved as source deduction');
check($routed[1]['recommendedQuantity'] === 0.0 && $routed[0]['recommendedQuantity'] === 80.0, 'Order only at source, after reserving destination need');
$inputs['odesa']['requiredTransfer'] = 50; $inputs['odesa']['reason'] = 'Manager demand';
$routed = lps_purchase_calculate($row, $groups, 30, false, $inputs)['groups'];
check($routed[0]['recommendedQuantity'] === 110.0 && $routed[1]['plannedTransferIn'] === 50.0, 'Manual replenishment can exceed current source stock and increases future purchase');
$inputs['odesa']['requiredTransfer'] = 0;
check(lps_purchase_calculate($row, $groups, 30, false, $inputs)['groups'][0]['recommendedQuantity'] === 60.0, 'Explicit transfer zero is retained');
$inputs['odesa']['openOrders'] = null;
check(lps_purchase_calculate($row, $groups, 30, false, $inputs)['groups'][0]['finalQuantity'] === null, 'Incomplete destination blocks linked source recommendation');
$badPlan = $saved;
$badPlan['purchasePlanning']['groups'][0]['supplyFromGroupCode'] = 'odesa';
$badPlan['purchasePlanning']['groups'][1]['supplyFromGroupCode'] = 'kyiv';
try { lps_purchase_resolve_groups($badPlan, $configured); throw new RuntimeException('Accepted circular replenishment'); }
catch (InvalidArgumentException $expected) {}
echo "PASS: whole-unit half-down rounding, all pack modes, capped lost demand and destination-first replenishment\n";

$inputs['odesa'] = ['openOrders' => 0, 'receiptsReviewed' => true, 'requiredTransfer' => 50, 'reason' => 'Planned replenishment'];
$inputs['kyiv'] = ['openOrders' => 0, 'receiptsReviewed' => true, 'quantity' => 0, 'reason' => 'No purchase'];
$routed = lps_purchase_calculate($row, $groups, 30, false, $inputs)['groups'];
check($routed[0]['finalQuantity'] === null && $routed[1]['finalQuantity'] === null, 'Manual source reduction cannot promise uncovered destination supply');
$inputs['kyiv'] = ['openOrders' => 0, 'receiptsReviewed' => true];
$reverse = lps_purchase_calculate($row, array_reverse($groups), 30, false, $inputs)['groups'];
check($reverse[1]['finalQuantity'] === 110.0 && $reverse[0]['plannedTransferIn'] === 50.0, 'Route result does not depend on scenario group order');
$groups[0]['packRounding'] = 'DOWN'; $inputs['kyiv']['moq'] = 115; $inputs['kyiv']['pack'] = 14;
check(lps_purchase_calculate($row, $groups, 30, false, $inputs)['groups'][0]['finalQuantity'] === null, 'Pack down does not silently override supplier MOQ');
echo "PASS: linked replenishment coverage, group order independence and down/MOQ review\n";

$stockProfile = ['context'=>['warehouseIds'=>[5,15]], 'calculation'=>['stockOnlyWarehouseIds'=>[15]],
    'purchasePlanning'=>lps_purchase_profile(['enabled'=>true,'stockoutCorrectionEnabled'=>true,'maxDemandMultiplier'=>1.1,
        'groups'=>[['code'=>'odesa','receivingWarehouseId'=>5,'leadTimeDays'=>0,'targetDays'=>30,'safetyDays'=>0]]])];
$stockGroups = lps_purchase_resolve_groups($stockProfile,[['code'=>'odesa','name'=>'Odesa','warehouseIds'=>[5,15]]]);
check($stockGroups[0]['demandWarehouseIds'] === [5], 'Stock-only storage is absent from demand history');
$stockRow=['internalTransferReservations' => ['calculationVersion' => 1, 'status' => 'CAPTURED', 'accounts' => []], 'sku'=>'STOCK-ONLY','dimensions'=>['currentSuppliers'=>['Kreul'],'packageQuantity'=>1,'minimumOrderQuantity'=>0],
    'metrics'=>['grossProfit'=>1],'networkOrderPolicy'=>['orderAllowed'=>true,'status'=>'ALLOWED'],
    'warehouseBreakdown'=>[member(5,10,100),member(15,40,1000)],
    'warehouseGroupBreakdown'=>[['code'=>'odesa','warehouseIds'=>[5],'availability'=>['status'=>'MEASURED'],
        'stockoutDemand'=>['status'=>'ESTIMATED','method'=>'SALES_ON_AVAILABLE_END_OF_DAY_DAYS_V1','estimatedLostSales'=>20]]]];
$stockRow['warehouseBreakdown'][0]['orderPolicy']['reserveAboveForecast']=2;
$stockRow['warehouseBreakdown'][1]['orderPolicy']=['orderAllowed'=>null,'reserveAboveForecast'=>999,'maximumStockLimited'=>true,'maximumStockLimit'=>0];
$stockResult=lps_purchase_calculate($stockRow,$stockGroups,30,false,['odesa'=>['openOrders'=>0]],[])['groups'][0];
check($stockResult['available']===50.0 && $stockResult['regularSales']===100.0, 'Storage contributes stock but no sales');
check(abs($stockResult['target']-112)<0.00001 && $stockResult['finalQuantity']===62.0, 'Storage MIN/MAX cannot inflate or block purchase; stock reduces it');
check($stockResult['returns']===2.0, 'Storage returns do not contribute');
$stockRow['warehouseBreakdown'][1]['metrics']=null;
check(in_array('INCOMPLETE_WAREHOUSE_DATA',lps_purchase_calculate($stockRow,$stockGroups,30,false,[],[])['groups'][0]['issues'],true), 'Missing storage stock stays unknown');
$stockProfile['purchasePlanning']['groups'][0]['receivingWarehouseId']=15;
try {lps_purchase_resolve_groups($stockProfile,[['code'=>'odesa','name'=>'Odesa','warehouseIds'=>[5,15]]]);throw new RuntimeException('Stock-only receipt accepted');}
catch(InvalidArgumentException $expected) {}
check(lps_analytics_stock_only_ids(['stockOnlyWarehouseIds'=>['15',15]],[5,15])===[15], 'Stable stock-only normalization');
try {lps_analytics_stock_only_ids(['stockOnlyWarehouseIds'=>[20]],[5,15]);throw new RuntimeException('Foreign warehouse accepted');}
catch(InvalidArgumentException $expected) {}
echo "PASS: stock-only quantities, ignored sales/returns/MIN/MAX, demand masks, missing stock and receipt validation\n";

$stockRow['warehouseGroupBreakdown'][0]['availability'] = ['status'=>'MEASURED','availableDays'=>12,'stockoutDays'=>18];
$history = lps_purchase_availability($stockGroups[0], $stockRow);
check($history['availableDays'] === 12.0 && $history['stockoutDays'] === 18.0, 'Report uses demand group days, excluding stock-only members');
$stockRow['warehouseGroupBreakdown'][0]['availability']['stockoutDays'] = 0;
check(lps_purchase_availability($stockGroups[0], $stockRow)['stockoutDays'] === 0.0, 'Measured zero stockout days stays zero');
$stockRow['warehouseGroupBreakdown'][0]['availability']['status'] = 'DATA_INCOMPLETE';
check(lps_purchase_availability($stockGroups[0], $stockRow)['stockoutDays'] === null, 'Incomplete history never displays zero days');
$stockRow['warehouseGroupBreakdown'][0]['availability']['status'] = 'MEASURED';
$stockRow['warehouseGroupBreakdown'][0]['warehouseIds'] = [5,15];
check(lps_purchase_availability($stockGroups[0], $stockRow)['stockoutDays'] === null, 'A history containing stock-only warehouses cannot be reused');
echo "PASS: group stockout day reporting and unknown history\n";

$minRow = $row;
$minRow['warehouseBreakdown'][0]['orderPolicy']['reserveAboveForecast'] = 6;
$minRow['warehouseBreakdown'][1]['orderPolicy']['reserveAboveForecast'] = 1;
$minRow['warehouseBreakdown'][2]['orderPolicy']['reserveAboveForecast'] = 2;
$minResult = lps_purchase_calculate($minRow, $groups, 30, false, $inputs)['groups'][0];
check($minResult['minimumWarehouseId'] === 7 && $minResult['minimumReserve'] === 1.0 && $minResult['target'] === 91.0, 'Kyiv adds only the selected wholesale MIN, not both warehouse minimums');
$otherSource = $groups;
$otherSource[0]['minimumWarehouseId'] = 1;
$otherResult = lps_purchase_calculate($minRow, $otherSource, 30, false, $inputs)['groups'][0];
check($otherResult['target'] === 96.0 && $otherResult['regularSales'] === $minResult['regularSales'] && $otherResult['available'] === $minResult['available'], 'Changing MIN source preserves group sales and stock');
$minRow['warehouseBreakdown'][0]['orderPolicy']['reserveAboveForecast'] = 0.001;
check(abs(lps_purchase_calculate($minRow, $otherSource, 30, false, $inputs)['groups'][0]['target'] - 90.001) < 0.000001, 'Fractional selected MIN is not rounded prematurely');
unset($minRow['warehouseBreakdown'][0]['orderPolicy']['reserveAboveForecast']);
check(lps_purchase_calculate($minRow, $otherSource, 30, false, $inputs)['groups'][0]['target'] === null, 'Unknown selected MIN blocks the target instead of using other warehouses');
$badSource = $stockProfile;
$badSource['purchasePlanning']['groups'][0]['minimumWarehouseId'] = 15;
try { lps_purchase_resolve_groups($badSource, [['code'=>'odesa','name'=>'Odesa','warehouseIds'=>[5,15]]]); check(false, 'Stock-only warehouse cannot supply MIN'); }
catch (InvalidArgumentException $expected) {}
$badSource['purchasePlanning']['groups'][0]['minimumWarehouseId'] = 999;
try { lps_purchase_resolve_groups($badSource, [['code'=>'odesa','name'=>'Odesa','warehouseIds'=>[5,15]]]); check(false, 'MIN source must belong to its group'); }
catch (InvalidArgumentException $expected) {}
check($saved['purchasePlanning']['groups'][0]['minimumWarehouseId'] === 7, 'Legacy scenario selects the receiving warehouse as MIN source');
echo "PASS: selected MIN source, unchanged group demand, fractional/unknown MIN and source validation\n";

// Internal reservations are stock, never extra demand or a second outgoing transfer.
$internalGroups = [
    ['code'=>'kyiv','name'=>'Kyiv','warehouseIds'=>[1,7],'receivingWarehouseId'=>7,'leadTimeDays'=>0,'targetDays'=>30,'safetyDays'=>0,'packRounding'=>'NONE'],
    ['code'=>'odesa','name'=>'Odesa','warehouseIds'=>[5],'receivingWarehouseId'=>5,'leadTimeDays'=>0,'targetDays'=>30,'safetyDays'=>0,'supplyFromGroupCode'=>'kyiv'],
];
$internalRow = ['sku'=>'INTERNAL', 'dimensions'=>['currentSuppliers'=>['Kreul'],'packageQuantity'=>6,'minimumOrderQuantity'=>0],
    'metrics'=>['grossProfit'=>100], 'networkOrderPolicy'=>['orderAllowed'=>true,'status'=>'ALLOWED'],
    'inTransitStock'=>['networkSnapshotConsistency'=>['confirmed'=>true]],
    'warehouseBreakdown'=>[member(1,0,10),member(7,20,20),member(5,0,10)],
    'internalTransferReservations'=>['calculationVersion'=>1,'status'=>'CAPTURED','accounts'=>[
        ['sourceWarehouseId'=>7,'generationId'=>11,'documentId'=>100,'documentNumber'=>555279,'sourceInfo'=>'Odesa assembly','quantity'=>10],
        ['sourceWarehouseId'=>7,'generationId'=>11,'documentId'=>101,'documentNumber'=>555291,'sourceInfo'=>'Kyiv assembly','quantity'=>5],
    ]]];
$internalRow['warehouseBreakdown'][1]['metrics']['availableQuantity']=2; // 15 internal + 3 client reserved.
$internalInputs=['kyiv'=>['openOrders'=>0],'odesa'=>['openOrders'=>0]];
$calc=static fn($r)=>lps_purchase_calculate($r,$internalGroups,30,false,$internalInputs,[]);
$ir=$calc($internalRow);
check($ir['groups'][0]['available']===2.0 && $ir['groups'][0]['internalReserved']===15.0, 'Preserve free stock and expose internal reserved quantity');
check($ir['groups'][0]['planningAvailable']===17.0 && $ir['groups'][0]['internalAtReceivingWarehouse']===15.0, 'Both accounts restore reserve at warehouse 7 only; client reserve remains deducted');
check($ir['groups'][1]['planningAvailable']===0.0 && $ir['groups'][1]['plannedTransferIn']===10.0, 'Account recipient does not change Odesa stock or its replenishment forecast');
check($ir['groups'][0]['recommendedQuantity']===23.0 && $ir['groups'][0]['plannedTransferOut']===10.0, 'Purchase uses restored stock before the separate planned replenishment');
check($ir['groups'][0]['regularSales']===30.0, 'Reservations do not alter sales or forecast');
$independent=$internalRow; unset($independent['inTransitStock']);
$independent['internalTransferReservations']['accounts'][0]['sourceInfo']='Unknown recipient';
$independent['internalTransferReservations']['accounts'][1]['sourceInfo']=null;
$ir=$calc($independent);
check($ir['groups'][0]['planningAvailable']===17.0 && $ir['groups'][0]['finalQuantity']===23.0, 'No routing or network reconciliation needed for source-warehouse restoration');
$stale=$internalRow; unset($stale['internalTransferReservations']);
check(in_array('INTERNAL_TRANSFER_DATA_REQUIRED',$calc($stale)['groups'][0]['issues'],true), 'Old backend requires new snapshots');
$duplicate=$internalRow; $duplicate['internalTransferReservations']['accounts'][]=$duplicate['internalTransferReservations']['accounts'][0];
$ir=$calc($duplicate);
check($ir['groups'][0]['planningAvailable']===2.0 && $ir['groups'][0]['finalQuantity']===null, 'Duplicate account cannot inflate stock');
$mismatch=$internalRow; $mismatch['warehouseBreakdown'][1]['metrics']['availableQuantity']=19;
$ir=$calc($mismatch);
check(in_array('INTERNAL_TRANSFER_RESERVE_MISMATCH',$ir['groups'][0]['issues'],true) && $ir['groups'][0]['internalRestored']===0.0, 'Only quantities deducted from free stock can be restored');
$clientOnly=$internalRow; $clientOnly['internalTransferReservations']['accounts']=[];
check($calc($clientOnly)['groups'][0]['planningAvailable']===2.0, 'Client reservations do not get restored');
$elsewhere=$internalRow;
$elsewhere['internalTransferReservations']['accounts'][0]['sourceWarehouseId']=5;
$elsewhere['warehouseBreakdown'][2]['metrics']['physicalQuantity']=10;
$elsewhere['warehouseBreakdown'][1]['metrics']['availableQuantity']=12;
$ir=$calc($elsewhere);
check($ir['groups'][0]['planningAvailable']===17.0 && $ir['groups'][1]['planningAvailable']===10.0, 'An account physically on warehouse 5 restores stock only in Odesa');
$legacy=lps_purchase_profile(['internalTransferRoutes'=>'old invalid route']);
check(!isset($legacy['internalTransferRoutes']), 'Legacy recipient rules are discarded and do not block saved scenarios');
// Corrected stock is also available to the existing surplus-transfer planner.
$surplusGroups=$internalGroups; unset($surplusGroups[1]['supplyFromGroupCode']);
$surplus=$internalRow;
$surplus['warehouseBreakdown'][0]['metrics']['regularSoldUnits']=0;
$surplus['warehouseBreakdown'][1]['metrics']['regularSoldUnits']=0;
$ir=lps_purchase_calculate($surplus,$surplusGroups,30,true,$internalInputs,[]);
check($ir['groups'][0]['transferOut']===10.0 && $ir['groups'][1]['transferIn']===10.0, 'Surplus calculation uses the same corrected source stock');
echo "PASS: source-only internal reserve correction, client reserves, recipient independence, replenishment and surplus transfers\n";

// Non-accounted preorders are independent demand; unrelated Folio reserves never cover them.
$preorderGroups = [['code'=>'one','name'=>'One','warehouseIds'=>[1],'receivingWarehouseId'=>1,'minimumWarehouseId'=>1,
    'leadTimeDays'=>0,'targetDays'=>30,'safetyDays'=>0,'packRounding'=>'NONE','stockOnlyWarehouseIds'=>[],'demandWarehouseIds'=>[1]]];
$preorderRow = ['sku'=>'PREORDER', 'dimensions'=>['currentSuppliers'=>['Kreul'],'packageQuantity'=>1,'minimumOrderQuantity'=>0],
    'metrics'=>['grossProfit'=>1], 'networkOrderPolicy'=>['orderAllowed'=>true,'status'=>'ALLOWED'],
    'currentStockCapture'=>['captureId'=>'cut','method'=>'FOLIO_SERIALIZABLE_READ'], 'internalTransferReservations'=>['calculationVersion'=>2,'status'=>'CAPTURED','captureId'=>'cut','accounts'=>[]],
    'inTransitStock'=>['calculationVersion'=>4,'warehouseIds'=>[9],'configurationRevision'=>hash('sha256',json_encode([9])),'captureId'=>'cut','networkPlanningReady'=>true,
        'availableForNetworkPlanningQuantity'=>10,'networkSnapshotConsistency'=>['captureId'=>'cut','confirmed'=>true],
        'sources'=>[['warehouseId'=>9,'captureId'=>'cut','status'=>'CAPTURED','availableForNetworkPlanningQuantity'=>10]]],
    'customerPreorders'=>['calculationVersion'=>1,'status'=>'CAPTURED','captureId'=>'cut','asOfDate'=>'2026-10-14','lines'=>[['warehouseId'=>1,'documentId'=>1,'lineId'=>2,'quantity'=>10]]],
    'warehouseBreakdown'=>[['warehouseId'=>1,'metrics'=>['physicalQuantity'=>0,'availableQuantity'=>0,'reservedQuantity'=>0,'regularSoldUnits'=>20,'returnQuantity'=>0],
        'orderPolicy'=>['orderAllowed'=>true,'maximumStockLimited'=>false,'reserveAboveForecast'=>0]]]];
$preorderNoTransit=lps_purchase_calculate($preorderRow,$preorderGroups,30,false,['one'=>['openOrders'=>0,'inTransit'=>0,'packRounding'=>'NONE','receiptsReviewed'=>true]],[9],[] )['groups'][0];
check($preorderNoTransit['customerPreorders']==10.0 && $preorderNoTransit['preorderAdditionalDemand']==10.0 && $preorderNoTransit['finalQuantity']==30.0,
    'An uncovered preorder is added once to the supplier need');
$preorderTransit=lps_purchase_calculate($preorderRow,$preorderGroups,30,false,['one'=>['openOrders'=>0,'inTransit'=>10,'packRounding'=>'NONE','receiptsReviewed'=>true]], [9],[] )['groups'][0];
check($preorderTransit['expectedFreeAfterPreorders']==0.0 && $preorderTransit['preorderUncoveredAfterReceipts']==0.0 && $preorderTransit['finalQuantity']==20.0,
    'Transit is reserved for the preorder before the statistical forecast');
$preorderReserved=$preorderRow; $preorderReserved['warehouseBreakdown'][0]['metrics']['physicalQuantity']=10; $preorderReserved['warehouseBreakdown'][0]['metrics']['availableQuantity']=0; $preorderReserved['warehouseBreakdown'][0]['metrics']['reservedQuantity']=10;
$preorderReservedTransit=lps_purchase_calculate($preorderReserved,$preorderGroups,30,false,['one'=>['openOrders'=>0,'inTransit'=>10,'packRounding'=>'NONE','receiptsReviewed'=>true]],[9],[] )['groups'][0];
check($preorderReservedTransit['preorderAdditionalDemand']==10.0 && $preorderReservedTransit['expectedFreeAfterPreorders']==0.0 && $preorderReservedTransit['finalQuantity']==20.0,
    'Transit covers the whole non-accounted preorder even when other accounts already reserve physical stock');
$preorderReserved=lps_purchase_calculate($preorderReserved,$preorderGroups,30,false,['one'=>['openOrders'=>0,'inTransit'=>0,'packRounding'=>'NONE','receiptsReviewed'=>true]],[9],[] )['groups'][0];
check($preorderReserved['preorderAdditionalDemand']==10.0 && $preorderReserved['finalQuantity']==30.0,
    'An unrelated current Folio reserve cannot cover a non-accounted preorder');
echo "PASS: non-accounted customer preorder demand, transit allocation and independent client reserves\n";
