<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/analytics-one-off.php';

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

function lps_investment_export_button(array $report): void {
    $report['generatedAt'] = wp_date('Y-m-d H:i:s T');
    $payload = base64_encode(wp_json_encode($report, JSON_UNESCAPED_UNICODE));
    ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:1em 0">
        <input type="hidden" name="action" value="lps_investment_xlsx">
        <input type="hidden" name="report" value="<?php echo esc_attr($payload); ?>">
        <?php wp_nonce_field('lps_investment_xlsx_' . hash('sha256', $payload), '_wpnonce', false); ?>
        <button type="submit" class="button"><?php esc_html_e('Export XLSX', 'lavka-price-sync'); ?></button>
    </form>
    <?php
}

function lps_investment_workbook(array $report) {
    if (!class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class)) {
        $autoload = WP_CONTENT_DIR . '/vendor/autoload.php';
        if (is_readable($autoload)) require_once $autoload;
    }
    if (!class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class)) wp_die(esc_html__('The XLSX library is unavailable.', 'lavka-price-sync'));
    $columns = [['key' => 'month', 'label' => __('Month', 'lavka-price-sync')]];
    foreach ($report['metrics'] as $metric => $label) {
        foreach ($report['warehouses'] as $id => $warehouse) {
            $columns[] = ['key' => $metric . '_' . $id, 'label' => $label . "\n" . $warehouse, 'numberFormat' => '#,##0.00'];
        }
    }
    $rows = [];
    foreach ($report['grid'] + ['period' => $report['summary']] as $month => $values) {
        $row = ['month' => $month === 'period' ? __('Selected period', 'lavka-price-sync') : $month];
        foreach ($report['metrics'] as $metric => $_label) {
            foreach ($report['warehouses'] as $id => $_name) {
                $row[$metric . '_' . $id] = $values[$id][$metric] ?? null;
            }
        }
        $rows[] = $row;
    }

    $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $book->getActiveSheet();
    $sheet->setTitle(__('Analytics', 'lavka-price-sync'));
    lps_product_analytics_export_xlsx_sheet($sheet, $columns, $rows, true);
    $last = Coordinate::stringFromColumnIndex(count($columns));
    $total = count($rows) + 1;
    $sheet->freezePane('B2');
    $sheet->getRowDimension(1)->setRowHeight(82);
    $sheet->setAutoFilter('A1:' . $last . ($total - 1));
    $sheet->getStyle("A{$total}:{$last}{$total}")->getFont()->setBold(true);

    $parameters = [
        [__('Parameter', 'lavka-price-sync'), __('Value', 'lavka-price-sync')],
        [__('Generated at', 'lavka-price-sync'), $report['generatedAt']],
        [__('Report period', 'lavka-price-sync'), $report['from'] . ' — ' . $report['to']],
        [__('Currency', 'lavka-price-sync'), 'UAH'],
        [__('Supplier', 'lavka-price-sync'), $report['supplier'] ?: __('All suppliers', 'lavka-price-sync')],
    ];
    foreach ($report['warehouses'] as $id => $warehouse) {
        if ($id !== 'network') $parameters[] = [__('Folio warehouses', 'lavka-price-sync'), $warehouse . ' (#' . $id . ')'];
    }
    if (!empty($report['scenario_name'])) $parameters[] = [__('Analytics scenario', 'lavka-price-sync'), $report['scenario_name']];
    if (($report['catalogue_scope'] ?? '') === 'custom') {
        $parameters[] = [__('Group or subgroup', 'lavka-price-sync'), __('Scenario group filters are off for this report.', 'lavka-price-sync')];
    }
    foreach ($report['group_labels'] ?? [] as [$mode, $caption]) {
        $parameters[] = [$mode === 'EXCLUDE' ? __('Excluded condition', 'lavka-price-sync') : __('Included condition', 'lavka-price-sync'), $caption];
    }
    foreach ($report['rules'] as $rule) {
        $label = $rule['mode'] === 'EXCLUDE' ? __('Excluded condition', 'lavka-price-sync') : __('Included condition', 'lavka-price-sync');
        $parameters[] = [$label, implode(' › ', $rule['path'])];
    }
    if (!$report['rules'] && empty($report['group_labels'])) $parameters[] = [__('Group or subgroup', 'lavka-price-sync'), __('All groups', 'lavka-price-sync')];
    $parameters[] = [__('One-off sales (*РАЗОВАЯ)', 'lavka-price-sync'), lps_one_off_modes()[$report['one_off'] ?? 'EXCLUDE']];
    $settings = $book->createSheet();
    $settings->setTitle(__('Report parameters', 'lavka-price-sync'));
    foreach ($parameters as $index => [$key, $value]) {
        $settings->setCellValueExplicit('A' . ($index + 1), $key, DataType::TYPE_STRING);
        $settings->setCellValueExplicit('B' . ($index + 1), $value, DataType::TYPE_STRING);
    }
    $settings->getColumnDimension('A')->setWidth(32);
    $settings->getColumnDimension('B')->setWidth(80);
    $settings->getStyle('B1:B' . count($parameters))->getAlignment()->setWrapText(true);
    $settings->getStyle('A1:B1')->getFont()->setBold(true);
    $book->setActiveSheetIndex(0);
    return $book;
}

add_action('admin_post_lps_investment_xlsx', static function (): void {
    if (!current_user_can(LPS_CAP)) wp_die(esc_html__('Access denied.', 'lavka-price-sync'), '', ['response' => 403]);
    $payload = isset($_POST['report']) && is_string($_POST['report']) ? wp_unslash($_POST['report']) : '';
    check_admin_referer('lps_investment_xlsx_' . hash('sha256', $payload));
    $report = json_decode(base64_decode($payload, true), true);
    if (!is_array($report)) wp_die(esc_html__('Export failed', 'lavka-price-sync'), '', ['response' => 400]);
    $filename = sanitize_file_name('monthly-investment-' . ($report['supplier'] ?: 'all') . '-' . $report['from'] . '-' . $report['to'] . '.xlsx');
    lps_product_analytics_send_xlsx(lps_investment_workbook($report), $filename);
});
