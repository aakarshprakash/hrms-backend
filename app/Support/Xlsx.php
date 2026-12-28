<?php

namespace App\Support;

use RuntimeException;

/**
 * Minimal .xlsx writer, one or more sheets (ZipArchive only, no extra dependency).
 * Strings are written as text cells, so bank account numbers and codes keep
 * every digit and never turn into 1.46E+13; ints/floats become number cells.
 *
 * shortcut: no formulas, merged cells or number formats; switch to
 * phpoffice/phpspreadsheet if an export ever needs those.
 */
final class Xlsx
{
    /**
     * @param  list<list<string|int|float|null>>  $rows
     * @param  list<int>  $widths  column widths in characters
     * @param  list<int>  $boldRows  zero-based row indexes to print bold
     */
    public static function build(array $rows, array $widths = [], array $boldRows = [], string $sheetName = 'Sheet1'): string
    {
        return self::workbook([['name' => $sheetName, 'rows' => $rows, 'widths' => $widths, 'bold' => $boldRows]]);
    }

    /**
     * Several sheets (tabs) in one file. Names are cut to Excel's 31 characters,
     * stripped of the characters Excel forbids, and made unique.
     *
     * @param  list<array{name: string, rows: list<list<string|int|float|null>>, widths?: list<int>, bold?: list<int>}>  $sheets
     */
    public static function workbook(array $sheets): string
    {
        $sheets = array_values($sheets) ?: [['name' => 'Sheet1', 'rows' => []]];
        $names = [];
        foreach ($sheets as $i => $sheet) {
            $base = mb_substr(trim(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', (string) $sheet['name']), " '") ?: 'Sheet' . ($i + 1), 0, 31);
            $name = $base;
            for ($n = 2; in_array(mb_strtolower($name), array_map('mb_strtolower', $names), true); $n++) {
                $name = mb_substr($base, 0, 31 - strlen(" ({$n})")) . " ({$n})";
            }
            $names[] = $name;
        }

        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the Excel file.');
        }

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . implode('', array_map(fn ($i) => '<Override PartName="/xl/worksheets/sheet' . ($i + 1) . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>', array_keys($sheets)))
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . implode('', array_map(fn ($i) => '<sheet name="' . self::esc($names[$i]) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>', array_keys($sheets))) . '</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . implode('', array_map(fn ($i) => '<Relationship Id="rId' . ($i + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . ($i + 1) . '.xml"/>', array_keys($sheets)))
            . '<Relationship Id="rId' . (count($sheets) + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>');
        // Style 0 = normal, style 1 = bold.
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>');
        foreach ($sheets as $i => $sheet) {
            $zip->addFromString('xl/worksheets/sheet' . ($i + 1) . '.xml', self::sheet($sheet['rows'], $sheet['widths'] ?? [], $sheet['bold'] ?? []));
        }
        $zip->close();

        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    private static function sheet(array $rows, array $widths, array $boldRows): string
    {
        $cols = '';
        foreach ($widths as $i => $w) {
            $n = $i + 1;
            $cols .= "<col min=\"{$n}\" max=\"{$n}\" width=\"{$w}\" customWidth=\"1\"/>";
        }

        $data = '';
        foreach ($rows as $r => $row) {
            $style = in_array($r, $boldRows, true) ? ' s="1"' : '';
            $data .= '<row>';
            foreach ($row as $value) {
                $data .= match (true) {
                    $value === null || $value === '' => '<c/>',
                    is_int($value) || is_float($value) => "<c{$style}><v>" . (0 + $value) . '</v></c>',
                    default => "<c t=\"inlineStr\"{$style}><is><t>" . self::esc((string) $value) . '</t></is></c>',
                };
            }
            $data .= '</row>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . ($cols ? "<cols>{$cols}</cols>" : '')
            . "<sheetData>{$data}</sheetData></worksheet>";
    }

    private static function esc(string $s): string
    {
        // Drop control characters XML 1.0 forbids, then escape.
        return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
