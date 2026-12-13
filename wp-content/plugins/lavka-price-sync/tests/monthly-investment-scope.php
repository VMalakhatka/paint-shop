<?php
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function __($s, $domain = '') { return $s; }
require __DIR__ . '/../inc/monthly-investment.php';

// Overlapping includes select a SKU once. Excluding a subgroup preserves its namesake on another branch.
$legacy = ['movementFilters'=>['operationKinds'=>['mode'=>'EXCLUDE','values'=>['*РАЗОВАЯ','МУЛЬТИСБОРКА']]]];
$onlyRegular = ['movementFilters'=>['demandModes'=>['mode'=>'INCLUDE','values'=>['REGULAR']]]];
$explicit = ['calculation'=>['oneOffSales'=>'INCLUDE']] + $legacy;
if (lps_investment_one_off_mode([], '') !== 'INCLUDE' || lps_investment_one_off_mode($legacy, '') !== 'EXCLUDE'
    || lps_investment_one_off_mode($onlyRegular, '') !== 'EXCLUDE' || lps_investment_one_off_mode($explicit, '') !== 'INCLUDE'
    || lps_investment_one_off_mode($explicit, 'EXCLUDE') !== 'EXCLUDE' || lps_investment_one_off_mode($legacy,'INCLUDE') !== 'INCLUDE')
    throw new RuntimeException('Monthly one-off mode priority changed');
$db = new PDO('sqlite::memory:');
$db->exec("CREATE TABLE catalogue (sku TEXT, parent TEXT, child TEXT)");
$db->exec("INSERT INTO catalogue VALUES ('1','Paint','Sets'),('2','Paint','Other'),('3','Paper','Sets'),('4','Clay','Sets')");
$filters = [
    ['mode' => 'EXCLUDE', 'path' => ['Paint','Sets']],
    ['mode' => 'INCLUDE', 'path' => ['Paint']],
    ['mode' => 'INCLUDE', 'path' => ['Paint','Other']],
    ['mode' => 'INCLUDE', 'path' => ['Paper','Sets']],
];
foreach ([[$filters, ['2','3']], [[$filters[0]], ['2','3','4']], [[], ['1','2','3','4']]] as [$rules, $expected]) {
    $args = [];
    $sql = lps_investment_branch_filter($rules, ['parent','child'], $args);
    $query = $db->prepare('SELECT sku FROM catalogue WHERE 1=1' . str_replace('%s','?',$sql) . ' ORDER BY sku');
    $query->execute($args);
    if ($query->fetchAll(PDO::FETCH_COLUMN) !== $expected) throw new RuntimeException('Unexpected catalogue selection');
}

// Legacy scenarios match group codes at their own levels. Tree branches further restrict that result.
$fields = [];
for ($i = 1; $i <= 6; $i++) $fields[] = "group_level_{$i}_code TEXT";
$db->exec('CREATE TABLE scenario_cards (sku TEXT, current_supplier TEXT, ' . implode(',', $fields) . ')');
$db->exec("INSERT INTO scenario_cards (sku,current_supplier,group_level_1_code,group_level_2_code) VALUES
    ('1','Kreul','Я_НЕИСП','Basic'),('2','Kreul','Paint','Basic'),('3','Pebeo','Paint','Basic'),
    ('4','Pebeo','Я_НЕИСП','Basic'),('5','Pebeo','Paper','Basic'),('6','Pebeo','Paint','Sets')");
$filters = ['groupLevel1' => ['mode'=>'EXCLUDE','values'=>['Я_НЕИСП']],
    'groupLevel2' => ['mode'=>'INCLUDE','values'=>['Basic']],
    'groupBranches'=>[['mode'=>'EXCLUDE','path'=>['Paper']]]];
foreach (['Kreul'=>'2','Pebeo'=>'3'] as $supplier => $expected) {
    $args = [];
    $sql = lps_investment_scenario_groups($filters, $args);
    $query = $db->prepare('SELECT sku FROM scenario_cards c WHERE 1=1' . str_replace('%s','?',$sql) . ' AND current_supplier=?');
    $query->execute([...$args, $supplier]);
    if ($query->fetchAll(PDO::FETCH_COLUMN) !== [$expected]) throw new RuntimeException('Lost a saved exclusion after changing supplier');
}
// The custom run can explicitly select a branch excluded in the template. Supplier still applies.
$profile = $filters + ['currentSuppliers'=>['mode'=>'INCLUDE','values'=>['Kreul']]];
foreach (['scenario'=>[], 'custom'=>['4']] as $mode=>$expected) {
    [$original,$active] = lps_investment_catalogue_scope($profile, $mode);
    if ($original !== $filters || $active !== ($mode === 'custom' ? [] : $filters)) throw new RuntimeException('Scope changed template');
    $args = [];
    $sql = lps_investment_scenario_groups($active, $args);
    $sql .= lps_investment_branch_filter([['mode'=>'INCLUDE','path'=>['Я_НЕИСП']]], ['c.group_level_1_code','c.group_level_2_code'], $args);
    $query = $db->prepare('SELECT sku FROM scenario_cards c WHERE 1=1' . str_replace('%s','?',$sql) . ' AND current_supplier=?');
    $query->execute([...$args, 'Pebeo']);
    if ($query->fetchAll(PDO::FETCH_COLUMN) !== $expected) throw new RuntimeException('Incorrect catalogue override');
}
try {
    lps_investment_catalogue_scope($profile, 'unknown');
    throw new RuntimeException('Unknown group mode accepted');
} catch (InvalidArgumentException $expected) {}
$row = ['closing' => 80.0,'invested' => 50.0,'turnover' => 15.0,'profit' => 5.0];
$data = ['coverage' => [9 => ['2026-10-01','2026-12-01'], 10 => ['2026-11-01','2026-12-01']],
    'amounts' => ['2026-11-01' => [9 => $row, 7 => $row]]];
[$months,$period] = lps_investment_grid('2026-10','2026-11',$data,[9,10]);
if ($months['2026-10']['network'] !== null || $months['2026-11']['network'] !== $row ||
    isset($months['2026-11'][7]) || $period['network']['invested'] !== null || $period[9]['invested'] !== 25.0) {
    throw new RuntimeException('Selection or coverage changed monthly totals');
}
echo "PASS: catalogue branch sets and selected warehouse totals\n";
