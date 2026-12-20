<?php

namespace App\Services\Accounting;

use RuntimeException;
use XMLWriter;
use ZipArchive;

/** One report, one RTL worksheet; all label/reference cells are inline strings, never formulas. */
final class ArabicLedgerSpreadsheet
{
    public function download(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ledger-xlsx-');
        $zip = new ZipArchive;
        if ($path === false || $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            if ($path !== false && is_file($path)) {
                unlink($path);
            }
            throw new RuntimeException('Unable to prepare the spreadsheet.');
        }
        try {
            $parts = [
                '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
                '_rels/.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
                'xl/workbook.xml' => '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><bookViews><workbookView/></bookViews><sheets><sheet name="التقرير المالي" sheetId="1" r:id="rId1"/></sheets></workbook>',
                'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
                'xl/styles.xml' => '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                    .'<fonts count="1"><font><sz val="11"/><name val="Arial"/></font></fonts>'
                    .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
                    .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                    .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                    .'<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
                    .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
                'xl/worksheets/sheet1.xml' => $this->sheet($rows),
            ];
            foreach ($parts as $name => $xml) {
                if (! $zip->addFromString($name, $xml)) {
                    throw new RuntimeException('Unable to write the spreadsheet.');
                }
            }
            if (! $zip->close()) {
                throw new RuntimeException('Unable to finish the spreadsheet.');
            }
        } catch (\Throwable $e) {
            if (file_exists($path)) {
                unlink($path);
            }
            throw $e;
        }

        return $path;
    }

    private function sheet(array $rows): string
    {
        $x = new XMLWriter;
        $x->openMemory();
        $x->startDocument('1.0', 'UTF-8');
        $x->startElement('worksheet');
        $x->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $x->startElement('sheetViews');
        $x->startElement('sheetView');
        $x->writeAttribute('workbookViewId', '0');
        $x->writeAttribute('rightToLeft', '1');
        $x->endElement();
        $x->endElement();
        $x->startElement('cols');
        $x->startElement('col');
        foreach (['min' => '1', 'max' => '9', 'width' => '24', 'customWidth' => '1'] as $key => $value) {
            $x->writeAttribute($key, $value);
        }
        $x->endElement();
        $x->endElement();
        $x->startElement('sheetData');
        foreach ($rows as $i => $row) {
            $x->startElement('row');
            $x->writeAttribute('r', (string) ($i + 1));
            foreach ($row as $j => $cell) {
                $x->startElement('c');
                $x->writeAttribute('r', chr(65 + $j).($i + 1));
                if (is_int($cell) && abs($cell) <= 999999999999999) {
                    $x->writeAttribute('t', 'n');
                    $x->writeAttribute('s', '1');
                    $x->writeElement('v', FinancialLedgerReport::money($cell));
                } else {
                    $x->writeAttribute('t', 'inlineStr');
                    $x->startElement('is');
                    $x->startElement('t');
                    $x->writeAttribute('xml:space', 'preserve');
                    $text = is_int($cell) ? FinancialLedgerReport::money($cell) : (string) $cell;
                    $x->text(preg_replace('/[^\x{0009}\x{000A}\x{000D}\x{0020}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text) ?? '');
                    $x->endElement();
                    $x->endElement();
                }
                $x->endElement();
            }
            $x->endElement();
        }
        $x->endElement();
        $x->endElement();
        $x->endDocument();

        return $x->outputMemory();
    }
}
