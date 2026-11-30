<?php

namespace App\Support;

use RuntimeException;
use ZipArchive;

/**
 * A plain .xlsx file without a package: one sheet, a bold frozen header,
 * text kept as text (Bangla included), numbers as numbers so Excel can add
 * them up. Enough for lists; not a spreadsheet library.
 */
final class Xlsx
{
    /**
     * @param  list<string>  $headers
     * @param  iterable<list<string|int|float|null>>  $rows
     * @param  list<int>  $widths  column widths (characters)
     * @return string path of a temporary file (delete it after sending)
     */
    public static function write(string $sheetName, array $headers, iterable $rows, array $widths = []): string
    {
        return self::writeSheets([[$sheetName, $headers, $rows, $widths]]);
    }

    /**
     * One file with a sheet for each: [name, headers, rows, widths].
     *
     * @param  list<array{0: string, 1: list<string>, 2: iterable, 3?: list<int>}>  $sheets
     * @return string path of a temporary file (delete it after sending)
     */
    public static function writeSheets(array $sheets): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the Excel file.');
        }

        $types = $names = $rels = '';
        foreach (array_values($sheets) as $n => $one) {
            [$sheetName, $headers, $rows] = $one;
            $widths = $one[3] ?? [];
            $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>';
            if ($widths) {
                $sheet .= '<cols>';
                foreach ($widths as $i => $w) {
                    $sheet .= '<col min="'.($i + 1).'" max="'.($i + 1).'" width="'.$w.'" customWidth="1"/>';
                }
                $sheet .= '</cols>';
            }
            $sheet .= '<sheetData>'.self::row(1, $headers, 1);
            $r = 1;
            foreach ($rows as $row) {
                $sheet .= self::row(++$r, $row, 0);
            }
            $sheet .= '</sheetData></worksheet>';
            $no = $n + 1;
            $zip->addFromString("xl/worksheets/sheet{$no}.xml", $sheet);
            $types .= '<Override PartName="/xl/worksheets/sheet'.$no.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $names .= '<sheet name="'.self::esc(mb_substr($sheetName, 0, 31)).'" sheetId="'.$no.'" r:id="rId'.$no.'"/>';
            $rels .= '<Relationship Id="rId'.$no.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$no.'.xml"/>';
        }
        $styleRel = 'rId'.(count($sheets) + 1);

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .$types
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'.$names.'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .$rels
            .'<Relationship Id="'.$styleRel.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>');
        // Style 0 = normal, 1 = bold header with a light fill.
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            .'<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFEAF3DE"/><bgColor indexed="64"/></patternFill></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs>'
            .'</styleSheet>');
        $zip->close();

        return $path;
    }

    private static function row(int $r, array $cells, int $style): string
    {
        $xml = '<row r="'.$r.'">';
        foreach (array_values($cells) as $i => $v) {
            $ref = self::col($i).$r;
            $s = $style ? ' s="'.$style.'"' : '';
            if ($v === null || $v === '') {
                continue;
            }
            $xml .= is_int($v) || is_float($v)
                ? '<c r="'.$ref.'"'.$s.'><v>'.$v.'</v></c>'
                : '<c r="'.$ref.'"'.$s.' t="inlineStr"><is><t xml:space="preserve">'.self::esc((string) $v).'</t></is></c>';
        }

        return $xml.'</row>';
    }

    /** 0 => A, 25 => Z, 26 => AA */
    private static function col(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26).$s;
        }

        return $s;
    }

    private static function esc(string $v): string
    {
        // Control characters are not allowed in XML; a stray one would make Excel refuse the file.
        return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $v), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
