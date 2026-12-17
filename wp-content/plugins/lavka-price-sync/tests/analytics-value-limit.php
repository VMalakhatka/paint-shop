<?php
// CLI only. Any unexpected database write, Java call or export fails the test.
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/analytics-conditions.php';
require __DIR__ . '/../inc/product-analytics-export.php';
define('LPS_CAP', 'manage_options');
define('ARRAY_A', 'ARRAY_A');
function current_user_can($cap) { return true; }
function get_userdata($id) { return false; }
function get_current_user_id() { return 7; }
function current_time($format) { return '2026-12-17 10:00:00'; }
function check_ajax_referer($action) {}
function check_admin_referer($action) {}
function wp_unslash($value) { return $value; }
function sanitize_textarea_field($value) { return trim($value); }
function esc_html__($message, $domain) { return $message; }
function esc_html($message) { return $message; }
function wp_send_json_error($data, $status) { throw new RuntimeException($data['message'], $status); }
function wp_die($message, $title, $args) { throw new RuntimeException($message, $args['response']); }

function expect_limit_failure(callable $run, int $status = 0): void {
    try {
        $run();
    } catch (InvalidArgumentException | RuntimeException $error) {
        if ($error->getCode() !== $status || $error->getMessage() !== $GLOBALS['LPS_CONDITIONS_I18N']['valueLimit']) throw $error;
        return;
    }
    throw new RuntimeException('An oversized selection was accepted');
}

$messages = $GLOBALS['LPS_CONDITIONS_I18N'];
if ($messages['maxValues'] !== 500 || !str_contains($messages['valueLimit'], '500')) {
    throw new RuntimeException('Editor and PHP limits differ');
}
$values = array_map(fn($i) => sprintf('%04d', $i), range(0, 500));
$request = $profile + ['sourceDatabase'=>'Paint_Ua', 'warehouseIds'=>[7]];
foreach (['INCLUDE', 'EXCLUDE'] as $mode) {
    foreach ([499, 500, 501] as $count) {
        $expected = array_slice($values, 0, $count);
        $raw = [...$expected, ' ', '', ' 0000 ', '0001'];
        $selection = ['mode'=>$mode, 'values'=>$expected];
        foreach (['productFilters'=>'skus', 'movementFilters'=>'operationKinds'] as $section => $key) {
            $input = $request;
            $input[$section][$key] = ['mode'=>$mode, 'values'=>$raw];
            $row = ['id'=>4, 'name'=>'Test', 'scenario_uuid'=>'test', 'schema_version'=>4,
                'created_by'=>7, 'profile_json'=>json_encode($input)];
            $saved = lps_analytics_scenario_decode_row($row)['profile'];
            if ($saved[$section][$key] !== $selection) throw new RuntimeException('Saved values were lost on read');
            foreach (['lps_analytics_scenario_sanitize_profile', 'lps_product_analytics_v4_sanitize_query'] as $sanitize) {
                if ($count === 501) {
                    expect_limit_failure(fn() => $sanitize($input));
                } elseif ($sanitize($input)[$section][$key] !== $selection) {
                    throw new RuntimeException('Valid selection changed');
                }
            }
        }
    }
}

// Two full fields are legal together. ANY is inactive and "0" is a real code.
$full = ['mode'=>'INCLUDE', 'values'=>['0', ...array_slice($values, 0, 499)]];
$pair = $request;
$pair['productFilters']['skus'] = $full;
$pair['productFilters']['barcodes'] = ['mode'=>'ANY', 'values'=>$values];
$pair['movementFilters']['operationKinds'] = $full;
foreach (['lps_analytics_scenario_sanitize_profile', 'lps_product_analytics_v4_sanitize_query'] as $sanitize) {
    $clean = $sanitize($pair);
    if ($clean['productFilters']['skus'] !== $full || $clean['movementFilters']['operationKinds'] !== $full ||
        isset($clean['productFilters']['barcodes'])) throw new RuntimeException('Limits must be per active field');
}
expect_limit_failure(fn() => lps_analytics_scenario_sanitize_values(implode("\n", $values)));
if (count(lps_analytics_scenario_profile_from_legacy(['supplierValues'=>$values])['products']['supplierValues']) !== 100) {
    throw new RuntimeException('Legacy supplier limit changed');
}

// Exercise the actual handlers with a direct request, bypassing JS.
$oversized = ['mode'=>'EXCLUDE', 'values'=>$values];
$input = $request;
$input['movementFilters']['operationKinds'] = $oversized;
$wpdb = new class {
    public $prefix = 'test_';
    public $row;
    function prepare($sql, $args) { return $sql; }
    function get_row($sql, $format) { return $this->row; }
};
$wpdb->row = ['id'=>4, 'name'=>'Test', 'scenario_uuid'=>'test', 'schema_version'=>4,
    'created_by'=>7, 'profile_json'=>json_encode($input)];
$_POST = ['name'=>'Test', 'scenarioId'=>4, 'payloadJson'=>json_encode($input), 'profileJson'=>json_encode($input)];
foreach (['save','duplicate'] as $operation) {
    $_POST['operation'] = $operation;
    expect_limit_failure('lps_analytics_scenarios_ajax', 400);
}
$_POST['operation'] = 'v4_query';
expect_limit_failure('lps_product_analytics_ajax', 400);
foreach (['csv','xlsx'] as $format) {
    $_POST['format'] = $format;
    expect_limit_failure('lps_product_analytics_export', 400);
}
$args = [];
expect_limit_failure(function () use ($oversized, &$args) {
    lps_investment_scenario_selection($oversized, ['code'], $args);
});
if ($args) throw new RuntimeException('An oversized condition reached SQL');
echo "PASS: 499/500/501 per field, saved profiles, AJAX, duplication, CSV/XLSX and monthly filters\n";
