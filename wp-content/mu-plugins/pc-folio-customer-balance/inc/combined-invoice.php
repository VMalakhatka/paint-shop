<?php
defined('ABSPATH') || exit;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

function pc_folio_combined_amount_note(): string {
    return __('The total includes the full amounts of the selected expense invoices. Check the balance for previous payments. No new Folio document is created.', 'pc-folio-customer-balance');
}

/** Use the same manager context and fresh Folio details for preview, download and email. */
function pc_folio_combined_invoice(array $context, array $settings, $selection, bool $preview) {
    $invalid = new WP_Error('combined_selection', __('Select 2 to 20 different accounted expense invoices for the same customer.', 'pc-folio-customer-balance'), ['status' => 400]);
    if (!is_string($selection) || !preg_match('/^[1-9]\d{0,17}(?:,[1-9]\d{0,17}){1,19}$/D', $selection)) return $invalid;
    $ids = array_map('intval', explode(',', $selection));
    if (count($ids) !== count(array_unique($ids))) return $invalid;
    sort($ids, SORT_NUMERIC);
    $parts = $references = $tokens = $keys = [];
    $payer = null;
    $total = 0;
    foreach ($ids as $id) {
        $result = pc_folio_documents_fetch_detail($context, 'EXPENSE', $id, false);
        if (is_wp_error($result)) return $result;
        $doc = $result['document'];
        if (($doc['accounted'] ?? null) !== true || !empty($doc['returnDocument'])) return $invalid;
        $model = pc_folio_invoice_model($result, 'EXPENSE', $id, !$preview);
        if (is_wp_error($model)) return $model;
        $name = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $model['customer'])), 'UTF-8');
        if ($name === '' || ($payer !== null && $payer !== $name)) {
            return new WP_Error('combined_payer', __('The payers on these expense invoices differ or are missing. Check the documents separately.', 'pc-folio-customer-balance'), ['status' => 409]);
        }
        $payer = $name;
        $total += (int) round($model['total'] * 100);
        $keys[] = pc_folio_delivery_history_key($context, $doc);
        $tokens[] = pc_folio_delivery_token($context, $doc);
        $references[] = ['id' => $id, 'number' => $model['number'], 'date' => $model['date'],
            'warehouse' => $model['warehouse'], 'amount' => $model['total'], 'count' => count($model['rows'])];
        if (!$preview) $parts[] = $model['rows'];
    }
    $today = wp_date('Y-m-d');
    $customer = $model['customer'];
    $user = (int) $context['user_id'];
    $email = (string) (get_userdata($user)->user_email ?? '');
    $key = '_pc_folio_mail_' . hash('sha256', wp_json_encode(['combined_xlsx', $keys]));
    // Nothing from the browser determines the payable amount, payee, document lines or destination.
    $token = wp_create_nonce('pc_folio_combined_' . hash('sha256', wp_json_encode([
        $key, $tokens, $references, $customer, $today, $settings, $email,
    ])));
    return [
        'key' => $key, 'token' => $token,
        'model' => ['date' => $today, 'customer' => $customer, 'total' => $total / 100,
            'sources' => $references, 'parts' => $parts],
    ];
}

/** The first sheet retains the single-invoice payment header. Keep each SKU at its historical price. */
function pc_folio_combined_workbook(Spreadsheet $book, array $model): Spreadsheet {
    $summary = $book->getActiveSheet();
    $details = $book->createSheet();
    $details->setTitle(__('Items by expense invoice', 'pc-folio-customer-balance'));
    $invoice = __('Expense invoice', 'pc-folio-customer-balance');
    $amount = __('Amount, UAH', 'pc-folio-customer-balance');
    $detailHeaders = [$invoice, __('SKU', 'pc-folio-customer-balance'), __('Barcode', 'pc-folio-customer-balance'),
        __('Name', 'pc-folio-customer-balance'), __('Quantity', 'pc-folio-customer-balance'),
        __('Price, UAH', 'pc-folio-customer-balance'), $amount];
    foreach ($detailHeaders as $index => $label) $details->setCellValueExplicit(chr(65 + $index) . '1', $label, DataType::TYPE_STRING);
    $summaryRow = static function (int $row, array $values) use ($summary): void {
        $summary->mergeCells("A$row:B$row")->mergeCells("D$row:E$row");
        foreach (['A', 'C', 'D', 'F', 'G'] as $i => $column) {
            $summary->setCellValueExplicit($column . $row, $values[$i], is_string($values[$i]) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
        }
        $summary->getRowDimension($row)->setRowHeight(32);
    };
    $summaryRow(13, [$invoice, __('Date', 'pc-folio-customer-balance'), __('Folio warehouse', 'pc-folio-customer-balance'),
        __('Items', 'pc-folio-customer-balance'), $amount]);
    $i = 14;
    $j = 2;
    foreach ($model['sources'] as $index => $source) {
        $summaryRow($i++, [$source['number'], date('d.m.Y', strtotime($source['date'])), $source['warehouse'], $source['count'], $source['amount']]);
        foreach ($model['parts'][$index] as $values) {
            $details->setCellValueExplicit("A$j", $source['number'], DataType::TYPE_STRING);
            foreach ($values as $col => $value) {
                $details->setCellValueExplicit(chr(66 + $col) . $j, $value, $col < 3 ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
            }
            $details->getRowDimension($j)->setRowHeight(max(34, 15 * (int) ceil(mb_strlen($values[2]) / 38)));
            $j++;
        }
    }
    $summary->getRowDimension(11)->setRowHeight(46);
    $details->setAutoFilter('A1:G' . ($j - 1));
    $details->getStyle('E2:E' . ($j - 1))->getNumberFormat()->setFormatCode('0.###');
    $details->getStyle('F2:F' . ($j - 1))->getNumberFormat()->setFormatCode('#,##0.00');
    foreach ([[$summary, 13, $i], [$details, 1, $j]] as [$sheet, $head, $last]) {
        $sheet->mergeCells("A$last:F$last");
        $sheet->setCellValueExplicit("A$last", __('Total, UAH', 'pc-folio-customer-balance'), DataType::TYPE_STRING);
        $sheet->setCellValue("G$last", '=SUM(G' . ($head + 1) . ':G' . ($last - 1) . ')');
        $sheet->getStyle("A$last:G$last")->getFont()->setBold(true);
        $sheet->getStyle("G$head:G$last")->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle("A$head:G$head")->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle("A$head:G$head")->getFill()->setFillType('solid')->getStartColor()->setRGB('25634D');
        $sheet->getRowDimension($head)->setRowHeight(32);
        $sheet->getRowDimension($last)->setRowHeight(24);
        $sheet->getStyle("A1:G$last")->getAlignment()->setWrapText(true)->setVertical('center');
        foreach ([18, 19, 20, 44, 13, 16, 19] as $index => $width) $sheet->getColumnDimension(chr(65 + $index))->setWidth($width);
        $sheet->freezePane('B' . ($head + 1));
        $sheet->setShowGridlines(false);
        $sheet->getPageSetup()->setPaperSize(9)->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0)
            ->setRowsToRepeatAtTopByStartAndEnd($head, $head)->setPrintArea("A1:G$last");
    }
    $book->setActiveSheetIndex(0);
    return $book;
}
