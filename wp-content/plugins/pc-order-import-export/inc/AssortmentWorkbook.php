<?php
namespace PaintCore\PCOE;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

defined('ABSPATH') || exit;

final class AssortmentWorkbook {
    /** Build the whole saved selection in the recipient's catalogue and price context. */
    public static function attachment(int $user, int $report): array {
        $data = AssortmentDelivery::read($user,$report);
        if (!isset($data['shares'])) throw new \RuntimeException(__('Generate the report again to see turnover shares and export Excel.', 'pc-order-import-export'));
        if (!class_exists(Xlsx::class) && is_file(WP_CONTENT_DIR.'/vendor/autoload.php')) {
            require_once WP_CONTENT_DIR.'/vendor/autoload.php';
        }
        if (!class_exists(Xlsx::class)) throw new \RuntimeException(__('Excel export is unavailable. Contact the site administrator.', 'pc-order-import-export'));
        $path = BroadcastStore::temporary_file();
        try {
            BroadcastPricing::scope($user, static function () use ($data,$user,$path) {
                $book = new Spreadsheet();
                try {
                    $sheet = $book->getActiveSheet();
                    $sheet->setCellValueExplicit('A1',__('Assortment report','pc-order-import-export'), DataType::TYPE_STRING);
                    $sheet->mergeCells('A1:E1');
                    $role = AssortmentReport::context($user)['role'];
                    $sheet->setCellValueExplicit('A2',AssortmentWorkspace::scope_label($data['scope'],$role).' · '.$data['from'].' – '.$data['end'],DataType::TYPE_STRING);
                    $sheet->mergeCells('A2:E2');
                    $sheet->setCellValueExplicit('A3',__('Shares are based on total net sales for the selected scope and period. An empty share means the total is zero or negative.', 'pc-order-import-export'),DataType::TYPE_STRING);
                    $sheet->mergeCells('A3:E3');
                    $sheet->getStyle('A3')->getAlignment()->setWrapText(true);
                    $sheet->getRowDimension(3)->setRowHeight(32);
                    $headers = [__('SKU','pc-order-import-export'),__('Product','pc-order-import-export'),
                        __('Your price','pc-order-import-export').' ('.get_woocommerce_currency().')',
                        __('Share of units sold','pc-order-import-export'),__('Share of sales value','pc-order-import-export')];
                    $sheet->fromArray($headers,null,'A4');
                    $sheet->getStyle('A1')->getFont()->setSize(16)->setBold(true);
                    $sheet->getStyle('A4:E4')->getFont()->setBold(true);
                    foreach (['A'=>22,'B'=>85,'C'=>20,'D'=>26,'E'=>26] as $col=>$width) $sheet->getColumnDimension($col)->setWidth($width);
                    $row = 4;
                    foreach (array_chunk($data['products'],150,true) as $products) {
                        _prime_post_caches(array_keys($products),true,true);
                        foreach ($products as $id=>$sku) {
                            $product = AssortmentDelivery::product($id,$sku);
                            if (!$product) continue;
                            ++$row;
                            $sheet->setCellValueExplicit("A$row",$sku,DataType::TYPE_STRING);
                            $sheet->setCellValueExplicit("B$row",wp_strip_all_tags($product->get_name()),DataType::TYPE_STRING);
                            if ($product->get_price() !== '') $sheet->setCellValue("C$row",wc_get_price_to_display($product));
                            foreach (['D'=>'quantity','E'=>'amount'] as $col=>$key) {
                                $fraction = $data['shares'][$id][$key] ?? null;
                                if ($fraction !== null) $sheet->setCellValue($col.$row,(float)$fraction);
                            }
                        }
                        if (wp_cache_supports('flush_runtime')) wp_cache_flush_runtime();
                    }
                    if ($row>4) {
                        $sheet->getStyle("C5:C$row")->getNumberFormat()->setFormatCode('#,##0.00');
                        $sheet->getStyle("D5:E$row")->getNumberFormat()->setFormatCode('0.0000%');
                    }
                    $sheet->freezePane('C5');
                    $sheet->setAutoFilter("A4:E$row");
                    (new Xlsx($book))->save($path);
                } finally { $book->disconnectWorksheets(); }
            });
            if (!filesize($path)) throw new \RuntimeException('Empty workbook');
            return ['assortment-'.$report.'-'.$data['end'].'.xlsx'=>$path];
        } catch (\Throwable $e) {
            if (is_file($path)) unlink($path);
            throw new \RuntimeException(__('Could not create the Excel file. Nothing was sent.', 'pc-order-import-export'),0,$e);
        }
    }

    public static function download(int $user, int $report): void {
        $files = self::attachment($user,$report);
        $path = reset($files);
        try {
            nocache_headers();
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="'.array_key_first($files).'"');
            readfile($path);
        } finally { unlink($path); }
    }
}
