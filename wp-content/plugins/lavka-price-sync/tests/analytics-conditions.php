<?php
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH',__DIR__);
function add_action(...$a) {}
function __($s,$d=''){return $s;}
function wp_enqueue_script(...$args) {}
function wp_enqueue_style(...$args) {}
function plugins_url($path, $plugin) { return $path; }
function wp_localize_script($handle, $name, $messages) { $GLOBALS[$name] = $messages; }
function absint($v){return abs((int)$v);}
function sanitize_text_field($v){return trim(strip_tags((string)$v));}
function sanitize_key($v){return strtolower(preg_replace('/[^a-zA-Z0-9_-]/','',(string)$v));}
function rest_sanitize_boolean($v){return (bool)$v;}
function lps_purchase_profile($v){return $v;}
function lps_analytics_stock_only_ids($v,$ids){return [];}
function lps_transit_configuration(){return [];}
function lps_availability_profile($input){return [];}
require __DIR__.'/../inc/analytics-period.php';
require __DIR__.'/../inc/analytics-scenarios.php';
require __DIR__.'/../inc/product-analytics.php';
lps_analytics_conditions_enqueue();
$limit = $GLOBALS['LPS_CONDITIONS_I18N']['branchLimit'] ?? '';
$paths = array_map(fn($i) => ['mode'=>'INCLUDE', 'path'=>["G$i"]], range(1, 101));
foreach ([99, 100] as $count) {
    $valid = array_slice($paths, 0, $count);
    if (lps_analytics_group_branches($valid) !== $valid) throw new RuntimeException('Valid branches changed');
}
try {
    lps_analytics_group_branches($paths);
    throw new RuntimeException('Accepted 101 branches');
} catch (InvalidArgumentException $e) {
    if (!$limit || $e->getMessage() !== $limit) throw new RuntimeException('Editor and server limit warnings differ');
}
$branches=[['mode'=>'INCLUDE','path'=>['Textile','Opaque']],['mode'=>'EXCLUDE','path'=>['Textile','Opaque','Kreul']]];
$profile=['schemaVersion'=>4,'context'=>['warehouseIds'=>[7]],'period'=>['mode'=>'FIXED','from'=>'2026-01-01','to'=>'2026-10-17'],'productFilters'=>['groupBranches'=>$branches,'currentSuppliers'=>['mode'=>'INCLUDE','values'=>['Kreul']]]];
$saved=lps_analytics_scenario_sanitize_profile($profile);
if($saved['productFilters']['groupBranches']!==$branches)throw new RuntimeException('Scenario dropped branch paths');
if(lps_analytics_scenario_sanitize_profile(json_decode(json_encode($saved),true))!==$saved)throw new RuntimeException('Roundtrip changed scenario');
foreach ([null, '', '   ', '0', ' NEW '] as $term) {
    $input = $profile;
    if ($term !== null) $input['productFilters']['search'] = $term;
    $expected = $saved['productFilters'];
    if (trim((string)$term) !== '') $expected['search'] = trim($term);
    ksort($expected);
    $scenario = lps_analytics_scenario_sanitize_profile($input);
    $query = lps_product_analytics_v4_sanitize_query($input + $input['context'] + ['sourceDatabase'=>'Paint_Ua']);
    foreach ([$scenario['productFilters'], $query['productFilters']] as $filters) {
        ksort($filters);
        if ($filters !== $expected) throw new RuntimeException('Unexpected filters after saving or building a report');
    }
}
foreach([[['mode'=>'ANY','path'=>['A']]],[['mode'=>'INCLUDE','path'=>[]]],[['mode'=>'EXCLUDE','path'=>['A','']]],array_fill(0,101,['mode'=>'INCLUDE','path'=>['A']])] as $invalid){
 try{lps_analytics_group_branches($invalid);throw new RuntimeException('Accepted invalid branches');}catch(InvalidArgumentException $e){}
}
echo "PASS: branch validation, saved scenario roundtrip and product search in scenarios and queries\n";
