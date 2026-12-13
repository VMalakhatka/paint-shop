<?php
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
define('WP_CONTENT_DIR', getenv('LPS_TEST_WP_CONTENT') ?: dirname(__DIR__, 3));
function add_action(...$args) {}
function __($s, $domain = '') { return $s; }
require __DIR__ . '/../inc/product-analytics-export.php';
require __DIR__ . '/../inc/monthly-investment-export.php';

$monthly = [9 => ['closing' => 28.45, 'profit' => 0], 'network' => ['closing' => 28.45, 'profit' => 0]];
$report = [
    'from' => '2026-01', 'to' => '2026-02', 'generatedAt' => '2026-03-01',
    'one_off' => 'INCLUDE', 'supplier' => '=sample', 'rules' => [['mode' => 'EXCLUDE', 'path' => ['Paint', 'Sets']]],
    'warehouses' => [9 => 'Transport', 'network' => 'Selected warehouses total'],
    'metrics' => ['closing' => 'Closing', 'profit' => 'Profit'],
    'grid' => ['2026-01' => [9 => null, 'network' => null], '2026-02' => $monthly],
    'summary' => [9 => ['closing' => 28.45, 'profit' => null], 'network' => ['closing' => 28.45, 'profit' => null]],
];
$book = lps_investment_workbook($report);
$sheet = $book->getActiveSheet();
if ($sheet->getCell('B2')->getValue() !== null || $sheet->getCell('D3')->getDataType() !== 'n' ||
    $sheet->getCell('D3')->getValue() != 0 || $sheet->getCell('C4')->getValue() !== 28.45 ||
    $sheet->getCell('E4')->getValue() !== null || $sheet->getAutoFilter()->getRange() !== 'A1:E3') {
    throw new RuntimeException('Workbook differs from the displayed months, coverage or totals');
}
$params = $book->getSheet(1);
if ($params->getCell('B8')->getValue() !== 'Include one-off sales') throw new RuntimeException('Missing sales basis');
if ($params->getCell('B5')->getDataType() !== 's' || $params->getCell('B5')->getValue() !== '=sample' ||
    $params->getCell('A7')->getValue() !== 'Excluded condition' || $params->getCell('B7')->getValue() !== 'Paint › Sets') {
    throw new RuntimeException('Workbook lost the applied conditions');
}
$report['catalogue_scope'] = 'custom';
$report['scenario_name'] = 'Kreul';
$report['rules'] = [['mode'=>'INCLUDE','path'=>['Paint','Basic']]];
$params = lps_investment_workbook($report)->getSheet(1);
if ($params->getCell('B7')->getValue() !== 'Kreul' ||
    $params->getCell('B8')->getValue() !== 'Scenario group filters are off for this report.' ||
    $params->getCell('A9')->getValue() !== 'Included condition' || $params->getCell('B9')->getValue() !== 'Paint › Basic') {
    throw new RuntimeException('Missing branch override in Excel');
}
echo "PASS: monthly XLSX amounts, coverage, totals and applied filters\n";
