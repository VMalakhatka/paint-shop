<?php
defined('ABSPATH') || exit;

/** Render only local text from the verified EXPENSE. No HTML, images or links from Folio. */
function pc_folio_expense_pdf(array $model): string {
    $options = new \Dompdf\Options();
    $options->setIsRemoteEnabled(false);
    $options->setIsPhpEnabled(false);
    $options->setIsJavascriptEnabled(false);
    $options->setDefaultFont('DejaVu Sans');
    $options->setIsFontSubsettingEnabled(true);
    $pdf = new \Dompdf\Dompdf($options);
    $pdf->setPaper('A4');
    $escape = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $money = static fn($n) => number_format($n, 2, ',', ' ');
    $date = date('d.m.Y', strtotime($model['date']));
    $title = $escape(pc_folio_delivery_title($model, true));
    $html = <<<HTML
<!doctype html><html><head><meta charset="utf-8"><title>$title</title><style>
@page { margin: 35pt 33pt 49pt }
body { margin: 0; font: 9pt "DejaVu Sans"; color: #172f32 }
header { border-top: 3pt solid #21634f; padding: 10pt 0 7pt; font-size: 9pt; color: #21634f }
header span { float: right }
h1 { margin: 0 0 10pt; font-size: 17pt; line-height: 1.28; overflow-wrap: anywhere }
p { margin: 4pt 0; overflow-wrap: anywhere }
.label { color: #506662; padding-right: 6pt }
table { width: 100%; border-collapse: collapse; table-layout: fixed; margin-top: 13pt }
th,td { text-align: left; vertical-align: middle; padding: 6pt 4pt; font-size: 8.5pt; overflow-wrap: anywhere }
th { color: #fff; background: #205949; font-size: 8pt }
td { border-bottom: .6pt solid #d5e0dc }
tr:nth-child(even) td { background: #f3f7f5 }
.num { text-align: right }
.total { text-align: right; font-size: 12pt; font-weight: bold; color: #205949; padding-top: 9pt }
.note { color: #506662; font-size: 8.5pt; margin-top: 8pt }
.end { page-break-inside: avoid }
</style></head><body>
HTML;
    $html .= '<header><span>' . $date . '</span>' . $escape(wp_parse_url(home_url(), PHP_URL_HOST)) . '</header><h1>' . $title . '</h1>';
    foreach ([__('Customer', 'pc-folio-customer-balance') => $model['customer'],
              __('Folio warehouse', 'pc-folio-customer-balance') => $model['warehouse']] as $label => $value) {
        $html .= '<p><span class="label">' . $escape($label) . '</span>' . $escape($value) . '</p>';
    }
    $html .= '<table><thead><tr>';
    $labels = ['№', __('SKU', 'pc-folio-customer-balance'), __('Name', 'pc-folio-customer-balance'),
        __('Quantity', 'pc-folio-customer-balance'), __('Price, UAH', 'pc-folio-customer-balance'), __('Amount, UAH', 'pc-folio-customer-balance')];
    foreach ([5, 17, 38, 11, 14, 15] as $idx => $width) {
        $html .= '<th style="width:' . $width . '%" class="' . ($idx >= 3 ? 'num' : '') . '">' . $escape($labels[$idx]) . '</th>';
    }
    $html .= '</tr></thead><tbody>';
    foreach ($model['rows'] as $i => [$sku, , $name, $qty, $price, $amount]) {
        $html .= '<tr><td>' . ($i + 1) . '</td><td>' . $escape($sku) . '</td><td>' . $escape($name)
            . '</td><td class="num">' . $escape(str_replace('.', ',', (string) $qty)) . '</td><td class="num">'
            . $money($price) . '</td><td class="num">' . $money($amount) . '</td></tr>';
    }
    $html .= '</tbody></table><div class="end"><p class="total">' . $escape(__('Total, UAH', 'pc-folio-customer-balance'))
        . ' &nbsp; ' . $money($model['total']) . '</p><p class="note">' . $escape(pc_folio_delivery_copy_note()) . '</p></div></body></html>';
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->render();
    $canvas = $pdf->getCanvas();
    $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
    $canvas->page_text(33, 811, '№ ' . $model['number'] . '    /    ' . $date, $font, 8, [.3, .4, .38]);
    $canvas->page_text(505, 811, '{PAGE_NUM} / {PAGE_COUNT}', $font, 8, [.3, .4, .38]);
    return $pdf->output();
}
