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
        $parts[] = $model['rows'];
    }
    $rows = pc_folio_combined_items($parts);
    $itemTotal = array_sum(array_map(static fn($row) => (int) round($row[5] * 100), $rows));
    if ($itemTotal !== $total) {
        return new WP_Error('combined_total', __('The document has incomplete or inconsistent amounts. Contact the manager.', 'pc-folio-customer-balance'));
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
            'sources' => $references, 'parts' => $parts, 'rows' => $rows,
            'missing' => count(array_filter($rows, static fn($row) => $row[1] === ''))],
    ];
}

/** Preserve first occurrence and historical unit prices. Sum the actual charged amounts in kopecks. */
function pc_folio_combined_items(array $parts): array {
    $items = [];
    foreach ($parts as $part) {
        foreach ($part as [$sku, $barcode, $name, $quantity, $price, $amount]) {
            // Missing SKUs cannot identify a product. Keep each such line individually.
            $key = $sku === '' ? count($items) : serialize([$sku, $name, $price]);
            $items[$key] ??= [$sku, $barcode, $name, 0, $price, 0];
            $items[$key][3] += $quantity;
            $items[$key][5] += (int) round($amount * 100);
        }
    }
    $rows = [];
    foreach ($items as $item) {
        $item[5] /= 100;
        $rows[] = $item;
    }
    return $rows;
}

/** Separate reconciliation sheet. The active payment sheet uses the standard item table. */
function pc_folio_combined_details(Spreadsheet $book, array $model, array $headers): void {
    $sheet = $book->createSheet();
    $sheet->setTitle(__('Items by expense invoice', 'pc-folio-customer-balance'));
    $headers[0] = __('Expense invoice', 'pc-folio-customer-balance');
    $headers[] = __('Date', 'pc-folio-customer-balance');
    $headers[] = __('Folio warehouse', 'pc-folio-customer-balance');
    foreach ($headers as $index => $label) {
        $sheet->setCellValueExplicit(chr(65 + $index) . '1', $label, DataType::TYPE_STRING);
    }
    $row = 2;
    foreach ($model['sources'] as $index => $source) {
        foreach ($model['parts'][$index] as $values) {
            $sheet->setCellValueExplicit("A$row", $source['number'], DataType::TYPE_STRING);
            $values[5] = round($values[5], 2);
            pc_folio_invoice_write_item($sheet, $row, $values);
            $sheet->setCellValueExplicit("H$row", date('d.m.Y', strtotime($source['date'])), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("I$row", $source['warehouse'], DataType::TYPE_STRING);
            $row++;
        }
    }
    $sheet->mergeCells("A$row:F$row");
    $sheet->setCellValueExplicit("A$row", __('Total, UAH', 'pc-folio-customer-balance'), DataType::TYPE_STRING);
    $sheet->setCellValue("G$row", '=SUM(G2:G' . ($row - 1) . ')');
    $sheet->getStyle("A$row:G$row")->getFont()->setBold(true);
    $sheet->getStyle('E2:E' . ($row - 1))->getNumberFormat()->setFormatCode('0.###');
    $sheet->getStyle("F2:G$row")->getNumberFormat()->setFormatCode('#,##0.00');
    $sheet->getStyle('A1:I1')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
    $sheet->getStyle('A1:I1')->getFill()->setFillType('solid')->getStartColor()->setRGB('25634D');
    $sheet->getRowDimension(1)->setRowHeight(32);
    $sheet->getRowDimension($row)->setRowHeight(24);
    $sheet->getStyle("A1:I$row")->getAlignment()->setWrapText(true)->setVertical('center');
    foreach ([18, 19, 20, 44, 13, 16, 19, 15, 20] as $index => $width) {
        $sheet->getColumnDimension(chr(65 + $index))->setWidth($width);
    }
    $sheet->setAutoFilter('A1:I' . ($row - 1));
    $sheet->freezePane('B2');
    $sheet->setShowGridlines(false);
    $sheet->getPageSetup()->setPaperSize(9)->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0)
        ->setRowsToRepeatAtTopByStartAndEnd(1, 1)->setPrintArea("A1:I$row");
    $book->setActiveSheetIndex(0);
}
