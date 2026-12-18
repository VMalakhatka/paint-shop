<?php
// Synthetic WordPress, Folio and mail fixtures only. Also exercises the single-document path.
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) exit;
require __DIR__ . '/document-delivery-offline.php';

$fail_history = false;
$fail = '';
$manager = true;
$options = $meta = $mails = [];
$fixture['document']['accounted'] = true;
$second = $fixture;
$second['document']['documentId'] = 8;
$second['document']['documentNumber'] = '=2+2';
$second['document']['warehouseName'] = 'Київ';
$second['document']['items'] = [$doc['items'][0]];
$second['document']['totalAmount'] = 93.75;
$documents = [7 => $fixture, 8 => $second];
unset($post['document_id']);
$post['format'] = 'combined_xlsx';
$post['document_ids'] = '8,7';
$post['mode'] = 'preview';
check(!invoke()->ok, 'Customer endpoint cannot produce combined invoices');
$manager = false;
check(!invoke([], true)->ok, 'Manager capability required');
$manager = true;
$context['short_name'] = 'ИНЕТ КЛ';
check(!invoke([], true)->ok, 'No grouped invoice for shared partner');
$context['short_name'] = 'TEST';
foreach (['', '7', '7,7', '7,08', '7,-8', '7,8,', ['7', '8'], implode(',', range(1,21)), '7,99'] as $ids) {
    check(!invoke(['document_ids'=>$ids], true)->ok, 'Invalid or missing selection rejected');
}
check(!invoke(['document_type'=>'ACCOUNT'], true)->ok, 'Confirmation accounts cannot enter the payment workflow');
foreach (['accounted'=>false, 'returnDocument'=>true, 'payerName'=>'Other', 'totalAmount'=>200, 'documentId'=>42, 'documentType'=>'ACCOUNT'] as $key=>$v) {
    $documents[8]['document'][$key] = $v;
    check(!invoke([], true)->ok, 'Entire selection rejected for invalid '.$key);
    $documents[8] = $second;
}
$documents[8]['partner']['shortName'] = 'OTHER';
check(!invoke([], true)->ok, 'Cross-customer detail rejected');
$documents[8] = $second;
$confirmed = false;
check(!invoke([], true)->ok, 'No combined invoice without a verified wholesale recipient, even with valid BACS');
$confirmed = true;
$preview = invoke([], true);
check($preview->ok && !$mails && !$meta, 'Read-only combined preview');
$result = $preview->data['result'];
check($result['totalAmount'] == 907.50 && $result['payee'] === 'Test payee' && strlen($result['ibanEnd']) === 4
    && array_column($result['sources'], 'id') === [7,8], 'Preview uses exact server totals and stable order');
check(count($result['items']) === 7 && $result['items'][0]['sku'] === 'XX-0001'
    && $result['items'][0]['quantity'] == 3 && $result['items'][0]['amount'] == 187.50,
    'Manager preview shows consolidated products');
$post['mode'] = 'email';
$post['preview'] = $result['token'];
check(!invoke(['email'=>'wrong@example.invalid'], true)->ok, 'Manager locked to profile email');
$bankName = 'Updated bank';
check(!invoke([], true)->ok, 'Even confirmed payee changes require new preview');
unset($bankName);
$documents[8]['document']['items'][0]['name'] = 'Changed';
check(!invoke([], true)->ok && !invoke(['mode'=>'download'], true)->ok, 'Line changed before email or download');
$documents[8] = $second;
check(!invoke(['preview'=>'wrong'], true)->ok && !$mails, 'Stale preview cannot send');
$out = invoke(['document_ids'=>'7,8'], true);
check($out->ok && count($mails) === 1 && $mails[0][0] === 'client@example.invalid'
    && str_ends_with($mails[0][2], '.xlsx') && !file_exists($tmp), 'One combined Excel attachment, private file removed');
check(str_contains($mails[0][4], '907.50') && !str_contains($mails[0][4], '00042'), 'Email points to the itemized workbook and gives a single total');
$summary = $reopen($mails[0][3]);
$details = $summary->getParent()->getSheet(1);
check($summary->getCell('C8')->getValue() === pc_folio_wholesale_default()['iban'] && $summary->getCell('C6')->getValue() === 'Test payee',
    'Workbook uses confirmed wholesale payment settings');
check($summary->getParent()->getActiveSheetIndex() === 0 && $summary->getCell('B13')->getValue() === __('SKU')
    && $summary->getCell('B14')->getValue() === 'XX-0001' && $summary->getCell('D14')->getValue() === $doc['items'][0]['name']
    && $summary->getCell('E14')->getValue() == 3 && $summary->getCell('F14')->getValue() == 62.50
    && $summary->getCell('G14')->getValue() == 187.50 && $summary->getCell('B20')->getValue() === 'XX-0007',
    'Active payment sheet lists every product and merges matching SKUs at the same price');
check($summary->getCell('G10')->getValue() == 907.50 && $summary->getCell('G21')->getCalculatedValue() == 907.50
    && $details->getCell('G10')->getCalculatedValue() == 907.50, 'Amounts reconcile across both sheets');
check($details->getCell('A2')->getValue() === '00042' && $details->getCell('A9')->getDataType() === 's'
    && $details->getCell('A9')->getValue() === '=2+2' && $details->getCell('H9')->getValue() === '01.02.2026'
    && $details->getCell('I9')->getValue() === 'Київ' && $details->getCell('B2')->getValue() === $details->getCell('B9')->getValue(),
    'Source sheet retains original lines, warehouse, date and document numbers as plain text');
$line = ['S', '001', 'Paint', 1.5, 1.11, 1.67];
$anonymous = ['', '', 'Other', 1, 2, 2];
$merged = pc_folio_combined_items([[$line, $anonymous], [$line, $anonymous,
    ['S', '001', 'Paint', 1, 1.10, 1.10], ['S', '', 'Different product', 1, 1.11, 1.11]]]);
check(count($merged) === 5 && $merged[0][3] == 3 && $merged[0][5] == 3.34
    && $merged[3][4] == 1.10 && $merged[4][2] === 'Different product',
    'Prices, different names and missing SKUs stay separate. Sum charged cents without repricing');
check(invoke([], true)->ok && count($mails) === 1, 'Same mail key with reordered selection is idempotent');
$again = invoke(['mode'=>'preview'], true)->data['result']['history'];
check(count($again) === 1 && $again[0]['status'] === 'accepted' && $again[0]['format'] === 'combined_xlsx', 'Reopening selection shows its history');
$options = [];
$fail = 'throw';
$post['request_key'] = '00000000-0000-4000-8000-000000000022';
check(!invoke([], true)->ok && !invoke([], true)->ok && count($mails) === 2, 'Unknown transport result never automatically resends');
