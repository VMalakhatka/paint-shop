<?php
namespace PaintCore\PCOE;
defined('ABSPATH') || exit;

use PhpOffice\PhpSpreadsheet\Shared\StringHelper;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Keep the standard price-list template, but never allocate a Spreadsheet cell per catalogue value. */
final class BroadcastXlsx {
    private const SHEET = 'xl/worksheets/sheet1.xml';
    private const STRINGS = 'xl/sharedStrings.xml';
    private const RELS = 'xl/worksheets/_rels/sheet1.xml.rels';

    private static function failed(): \RuntimeException {
        return new \RuntimeException(__('Could not write the Excel file. Check temporary storage and free disk space.', 'pc-order-import-export'));
    }

    private static function invalidTemplate(): \RuntimeException {
        return new \RuntimeException(__('The Excel template is missing expected columns or formatting. Ask the administrator to check the spreadsheet library.', 'pc-order-import-export'));
    }

    private static function write($stream, string $text): void {
        if (fwrite($stream, $text) !== strlen($text)) throw self::failed();
    }

    private static function xml(string $text): string {
        return htmlspecialchars(StringHelper::controlCharacterPHP2OOXML($text), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Obtain styles, print settings, translated headers and validation from the same renderer as small exports. */
    private static function template(\ZipArchive $archive, array $headers): string {
        $samples = [];
        for ($depth = 0; $depth <= 7; ++$depth) $samples[] = ['heading'=>' ', 'depth'=>$depth];
        $samples[] = ['depth'=>1, 'values'=>[' ', ' ', ' ', '', ' ', 1, 1, null, 'https://example.invalid/']];
        $book = PriceList::from_rows($headers, $samples);
        try {
            $writer = new Xlsx($book);
            $writer->setPreCalculateFormulas(false);
            // ZipStream requests a 16 MiB buffer even for a tiny template. Use the same
            // ZipArchive for fixed workbook parts and streamed catalogue data.
            $book->garbageCollect();
            $strings = $writer->createStringTable();
            $writer->createStyleDictionaries();
            $parts = [
                '[Content_Types].xml' => $writer->getWriterPartContentTypes()->writeContentTypes($book, false),
                '_rels/.rels' => $writer->getWriterPartRels()->writeRelationships($book),
                'xl/_rels/workbook.xml.rels' => $writer->getWriterPartRels()->writeWorkbookRelationships($book),
                'docProps/app.xml' => $writer->getWriterPartDocProps()->writeDocPropsApp($book),
                'docProps/core.xml' => $writer->getWriterPartDocProps()->writeDocPropsCore($book),
                'xl/theme/theme1.xml' => $writer->getWriterPartTheme()->writeTheme($book),
                'xl/styles.xml' => $writer->getWriterPartStyle()->writeStyles($book),
                'xl/workbook.xml' => $writer->getWriterPartWorkbook()->writeWorkbook($book, false),
            ];
            foreach ($parts as $name => $xml) {
                if (!$archive->addFromString($name, $xml)) throw self::failed();
            }
            return $writer->getWriterPartWorksheet()->writeWorksheet($book->getActiveSheet(), $strings, false);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    /** Keep only the tiny template in DOM. Stream the three variable-length sections in OOXML order. */
    private static function worksheet(string $xml, array $entries, $sheet, $links, $stringsFile, array $headers): void {
        $dom = new \DOMDocument();
        if (!$dom->loadXML($xml, LIBXML_NONET)) throw self::invalidTemplate();
        $element = static function (string $name) use ($dom): \DOMElement {
            return $dom->getElementsByTagName($name)->item(0) ?? throw self::invalidTemplate();
        };
        $last = count($entries) + 1;
        $element('dimension')->setAttribute('ref', 'A1:H'.$last);
        $element('dataValidation')->setAttribute('sqref', 'G2:G'.max(2, $last));
        $data = $element('sheetData');
        $styles = [];
        $heights = [];
        foreach (iterator_to_array($data->getElementsByTagName('row')) as $index => $row) {
            $sample = $index - 1;
            foreach ($row->getElementsByTagName('c') as $cell) {
                $styles[$sample][$cell->getAttribute('r')[0]] = (int)$cell->getAttribute('s');
            }
            if (count($styles[$sample] ?? []) !== 8) throw self::invalidTemplate();
            $heights[$sample] = (int)$row->getAttribute('ht');
            $data->removeChild($row);
        }
        if (count($styles) !== 10) throw self::invalidTemplate();
        $data->appendChild($dom->createComment('catalogue'));
        foreach (['mergeCells','hyperlinks'] as $name) {
            $node = $element($name);
            $node->parentNode->replaceChild($dom->createComment($name), $node);
        }
        $parts = preg_split('/<!--(?:catalogue|mergeCells|hyperlinks)-->/', $dom->saveXML());
        if (count($parts) !== 4) throw self::invalidTemplate();
        self::write($sheet, $parts[0]);
        $strings = [];
        $references = 0;
        $text = static function (string $value) use (&$strings, &$references): string {
            // Use real string cells so the ordering importer reads SKUs as plain text, including leading zeroes.
            $index = $strings[$value] ??= count($strings);
            ++$references;
            return ' t="s"><v>'.$index.'</v></c>';
        };
        array_splice($headers, 3, 1);
        $line = '<row r="1" customHeight="1" ht="'.$heights[-1].'">';
        foreach ($styles[-1] as $col => $xf) {
            $line .= '<c r="'.$col.'1" s="'.$xf.'"'.$text($headers[ord($col) - 65]);
        }
        self::write($sheet, $line.'</row>');
        $number = 1;
        $linkLabel = __('View product', 'pc-order-import-export');
        foreach ($entries as $entry) {
            ++$number;
            $depth = min(7, max(0, (int)$entry['depth']));
            $heading = isset($entry['heading']);
            $style = $styles[$heading ? $depth : 8];
            $height = $heading ? ' ht="'.$heights[$depth].'" customHeight="1"' : '';
            $line = '<row r="'.$number.'" outlineLevel="'.$depth.'"'.$height.'>';
            if ($heading) {
                $values = ['C'=>$entry['heading']];
            } else {
                $v = $entry['values'];
                // Supplier stays internal. Excel column G is the customer's blank order quantity.
                $values = ['A'=>$v[0], 'B'=>$v[1], 'C'=>$v[2], 'D'=>$v[4], 'E'=>$v[5], 'F'=>$v[6], 'H'=>$linkLabel];
            }
            foreach ($style as $col => $xf) {
                $line .= '<c r="'.$col.$number.'" s="'.$xf.'"';
                $value = $values[$col] ?? null;
                if ($value === null) {
                    $line .= '/>';
                } elseif ($col === 'E' || $col === 'F') {
                    if (!is_numeric($value) || !is_finite((float)$value)) {
                        throw new \RuntimeException(sprintf(__('Invalid price or stock for SKU %s. Check the product data.', 'pc-order-import-export'), $v[0]));
                    }
                    $line .= '><v>'.(float)$value.'</v></c>';
                } else {
                    $line .= $text((string)$value);
                }
            }
            self::write($sheet, $line.'</row>');
        }
        self::write($stringsFile, '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="'.$references.'" uniqueCount="'.count($strings).'">');
        foreach ($strings as $value => $index) {
            self::write($stringsFile, '<si><t xml:space="preserve">'.self::xml((string)$value).'</t></si>');
        }
        self::write($stringsFile, '</sst>');
        unset($text, $strings);
        self::write($sheet, $parts[1]);
        $merges = false;
        foreach ($entries as $offset => $entry) {
            if (!isset($entry['heading'])) continue;
            if (!$merges) self::write($sheet, '<mergeCells>');
            $merges = true;
            $n = $offset + 2;
            self::write($sheet, '<mergeCell ref="C'.$n.':H'.$n.'"/>');
        }
        if ($merges) self::write($sheet, '</mergeCells>');
        self::write($sheet, $parts[2]);
        self::write($links, '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">');
        $hyperlinks = false;
        foreach ($entries as $offset => $entry) {
            $url = $entry['values'][8] ?? '';
            if (!preg_match('~^https?://~i', $url)) continue;
            if (!$hyperlinks) self::write($sheet, '<hyperlinks>');
            $hyperlinks = true;
            $n = $offset + 2;
            self::write($sheet, '<hyperlink ref="H'.$n.'" r:id="rId'.$n.'"/>');
            self::write($links, '<Relationship Id="rId'.$n.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="'.self::xml($url).'" TargetMode="External"/>');
        }
        self::write($links, '</Relationships>');
        if ($hyperlinks) self::write($sheet, '</hyperlinks>');
        self::write($sheet, $parts[3]);
    }

    /** The caller owns the final file. Intermediate XML stays outside the web root. */
    public static function save(string $path, array $headers, array $entries): void {
        if (!class_exists(\ZipArchive::class) || !class_exists(\DOMDocument::class)) {
            throw new \RuntimeException(__('Excel export requires PHP ZIP and DOM. Contact the administrator.', 'pc-order-import-export'));
        }
        $archive = new \ZipArchive();
        if ($archive->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) throw self::failed();
        $paths = $streams = [];
        try {
            foreach ([self::SHEET, self::RELS, self::STRINGS] as $part) {
                $paths[$part] = BroadcastStore::temporary_file();
                $streams[$part] = fopen($paths[$part], 'wb');
                if (!$streams[$part]) throw self::failed();
            }
            self::worksheet(self::template($archive, $headers), $entries, $streams[self::SHEET], $streams[self::RELS], $streams[self::STRINGS], $headers);
            foreach ($paths as $part => $file) {
                if (!fflush($streams[$part]) || !fclose($streams[$part]) || !$archive->addFile($file, $part)) throw self::failed();
            }
            if (!$archive->close()) throw self::failed();
        } finally {
            unset($archive);
            foreach ($streams as $stream) if (is_resource($stream)) fclose($stream);
            foreach ($paths as $file) if (is_file($file)) unlink($file);
        }
    }
}
