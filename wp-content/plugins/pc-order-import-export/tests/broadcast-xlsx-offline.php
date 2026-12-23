<?php
/** php -d memory_limit=32M tests/broadcast-xlsx-offline.php. No database or email. */
use PaintCore\PCOE\{BroadcastStore, BroadcastXlsx, PriceList};
use PhpOffice\PhpSpreadsheet\IOFactory;

define('ABSPATH', __DIR__);
require dirname(__DIR__,3).'/vendor/autoload.php';
foreach (['PriceList','BroadcastStore','BroadcastXlsx'] as $name) require dirname(__DIR__).'/inc/'.$name.'.php';
function __($s, $domain) { return $s; }
function get_bloginfo($key) { return 'Fixture'; }
function wp_date($format) { return date($format); }
function check($ok, $message) { if (!$ok) throw new RuntimeException($message); }

$headers = ['SKU','EAN','Title','Supplier','Category','Price','Stock','Order','URL'];
$rows = [];
for ($i=0; $i<8656; $i++) {
    if ($i%40 === 0) $rows[] = ['heading'=>'Група '.$i,'depth'=>intdiv($i,40)%8];
    $rows[] = ['depth'=>3, 'product_id'=>100+$i, 'category_id'=>2, 'brand_ids'=>[5],
        'values'=>['00TEST-'.$i,'0123456789012','=Фарба & засоби '.$i,'INTERNAL','Категорія / Засоби',
            $i === 1 ? null : 145.19, $i === 2 ? null : 0, null, 'https://example.invalid/test/'.$i.'?v=1&b=2']];
}
$path = BroadcastStore::temporary_file();
try {
    BroadcastXlsx::save($path,$headers,$rows);
    $peak=memory_get_peak_usage(true);
    check($peak <= 32*1048576, 'Price workbook exceeded 32 MB in the isolated fixture');
    $zip=new ZipArchive();
    check($zip->open($path,ZipArchive::CHECKCONS)===true,'Unreadable workbook');
    foreach (['[Content_Types].xml','_rels/.rels','xl/_rels/workbook.xml.rels','docProps/app.xml',
        'docProps/core.xml','xl/theme/theme1.xml','xl/styles.xml','xl/workbook.xml',
        'xl/sharedStrings.xml','xl/worksheets/sheet1.xml','xl/worksheets/_rels/sheet1.xml.rels'] as $part) {
        check(($zip->statName($part)['size']??0)>0,'Empty or missing XLSX part '.$part);
    }
    check(!str_contains($zip->getFromName('xl/sharedStrings.xml'),'INTERNAL'),'Internal supplier leaked');
    $reader=new XMLReader();
    $reader->open('zip://'.$path.'#xl/worksheets/sheet1.xml',null,LIBXML_NONET);
    $count=$links=$merges=0;
    while ($reader->read()) {
        if ($reader->nodeType!==XMLReader::ELEMENT) continue;
        if ($reader->localName==='row') $count++;
        if ($reader->localName==='hyperlink') $links++;
        if ($reader->localName==='mergeCell') $merges++;
        check($reader->localName!=='f','Unexpected formula in product text');
    }
    $reader->close();
    $zip->close();
    check($count===count($rows)+1 && $links===8656 && $merges===217,'Rows, category headings or links lost');
    $rows=array_slice($rows,0,45);
    $rows[5]['values'][8]='file:///not-a-product';
    BroadcastXlsx::save($path,$headers,$rows);
    $book=IOFactory::load($path);
    $sheet=$book->getActiveSheet();
    check($sheet->getHighestColumn()==='H' && $sheet->getFreezePane()==='D2' && !$sheet->getShowSummaryBelow(),'Columns and outline');
    check($sheet->getCell('A3')->getValue()==='00TEST-0' && $sheet->getCell('B3')->getValue()==='0123456789012','Leading zeroes');
    check($sheet->getCell('C3')->getDataType()==='s' && $sheet->getCell('C3')->getValue()==='=Фарба & засоби 0','Text safety');
    check($sheet->getCell('E3')->getValue()===145.19 && $sheet->getCell('F3')->getValue()===0,'Numeric price and stock');
    check($sheet->getCell('E4')->getValue()===null && $sheet->getCell('F5')->getValue()===null,'Unknown quantities and prices stay blank');
    check($sheet->getCell('G3')->getValue()===null && $sheet->getStyle('G3')->getFill()->getStartColor()->getRGB()==='FFF2B3','Order column');
    check($sheet->getCell('H3')->getHyperlink()->getUrl()===$rows[1]['values'][8] && !$sheet->hyperlinkExists('H7'),'Product links');
    check($sheet->getRowDimension(43)->getOutlineLevel()===1 && $sheet->getStyle('C43')->getFill()->getStartColor()->getRGB()==='D9B3B3','Subgroups');
    check($sheet->getCell('G3')->getDataValidation()->getType()==='decimal','Order validation');
    $book->disconnectWorksheets();
    $rows[1]['values'][5]=INF;
    try {
        BroadcastXlsx::save($path,$headers,$rows);
        throw new LogicException('Invalid price should stop preparation');
    } catch (RuntimeException $error) {
        check(str_contains($error->getMessage(),'00TEST-0'),'Price diagnostic must identify product');
    }
    echo 'PASS 8656 products, peak '.round($peak/1048576,1)." MiB, XLSX round trip.\n";
} finally { if (is_file($path)) unlink($path); }
