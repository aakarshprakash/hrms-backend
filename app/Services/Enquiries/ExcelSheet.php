<?php

namespace App\Services\Enquiries;

use Carbon\CarbonImmutable;
use Generator;
use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Reads the first sheet of an .xlsx file as text. An .xlsx is a ZIP of XML files, and uploads are untrusted,
 * so every part is size-limited before it is parsed.
 */
class ExcelSheet
{
    private const MAX_PART_BYTES = 10 * 1024 * 1024;

    private const MAX_COLUMNS = 200;

    /** Excel's built-in date and time formats. */
    private const DATE_FORMATS = [14, 15, 16, 17, 18, 19, 20, 21, 22, 45, 46, 47];

    private ZipArchive $zip;

    public function __construct(string $path)
    {
        $this->zip = new ZipArchive;
        if ($this->zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Not a readable ZIP file.');
        }
    }

    /** @return Generator<int, list<string>> row number => cells */
    public function rows(): Generator
    {
        $strings = $this->sharedStrings();
        $dates = $this->dateStyles();
        $xml = $this->part($this->firstSheet()) ?? throw new RuntimeException('The workbook has no sheet.');

        $line = 0;
        $cells = [];
        $column = -1;
        $type = $style = $value = '';
        while ($xml->read()) {
            $name = $xml->localName;
            if ($xml->nodeType === XMLReader::ELEMENT && $name === 'row') {
                $line = (int) ($xml->getAttribute('r') ?: $line + 1);
                $cells = [];
                $column = -1;
            } elseif ($xml->nodeType === XMLReader::ELEMENT && $name === 'c') {
                $column = $this->column($xml->getAttribute('r')) ?? $column + 1;
                [$type, $style, $value] = [$xml->getAttribute('t'), (int) $xml->getAttribute('s'), ''];
            } elseif ($xml->nodeType === XMLReader::ELEMENT && in_array($name, ['v', 't'], true)) {
                $value .= $xml->readString();
            } elseif ($xml->nodeType === XMLReader::END_ELEMENT && $name === 'c' && $column < self::MAX_COLUMNS) {
                $cells[$column] = match (true) {
                    $type === 's' => $strings[(int) $value] ?? '',
                    $type === null || $type === 'n' => $this->number($value, isset($dates[$style])),
                    default => $value,
                };
            } elseif ($xml->nodeType === XMLReader::END_ELEMENT && $name === 'row' && $cells) {
                // Empty cells are missing from the file, so fill the gaps.
                yield $line => array_values(array_replace(array_fill(0, max(array_keys($cells)) + 1, ''), $cells));
            }
        }
    }

    /** "AB12" is column 27, counting from 0. */
    private function column(?string $reference): ?int
    {
        if (! preg_match('/^([A-Z]{1,3})\d+$/', (string) $reference, $m)) {
            return null;
        }

        return array_reduce(str_split($m[1]), fn ($n, $letter) => $n * 26 + ord($letter) - 64, 0) - 1;
    }

    private function number(string $value, bool $isDate): string
    {
        if (! is_numeric($value)) {
            return $value;
        }
        if ($isDate) {
            // Days since 30 Dec 1899.
            return CarbonImmutable::create(1899, 12, 30)->addSeconds((int) round((float) $value * 86400))->format('Y-m-d H:i');
        }

        // Large numbers may be stored as 9.19876543210E+11: write phone numbers out in full.
        return floor((float) $value) === (float) $value && abs((float) $value) < 1e15 ? number_format((float) $value, 0, '', '') : $value;
    }

    /** @return list<string> */
    private function sharedStrings(): array
    {
        $strings = [];
        $xml = $this->part('xl/sharedStrings.xml');
        while ($xml?->read()) {
            if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'si') {
                $strings[] = '';
            } elseif ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 't' && $strings) {
                $strings[array_key_last($strings)] .= $xml->readString();
            }
        }

        return $strings;
    }

    /** @return array<int, true> cell style numbers that show a date */
    private function dateStyles(): array
    {
        $custom = $dates = [];
        $index = 0;
        $inCells = false;
        $xml = $this->part('xl/styles.xml');
        while ($xml?->read()) {
            if ($xml->localName === 'cellXfs') {
                $inCells = $xml->nodeType === XMLReader::ELEMENT;
            } elseif ($xml->nodeType !== XMLReader::ELEMENT) {
                continue;
            } elseif ($xml->localName === 'numFmt' && preg_match('/[ymdh]/i', preg_replace('/"[^"]*"|\[[^\]]*\]|\\\\./', '', (string) $xml->getAttribute('formatCode')))) {
                $custom[] = (int) $xml->getAttribute('numFmtId');
            } elseif ($inCells && $xml->localName === 'xf') {
                if (in_array((int) $xml->getAttribute('numFmtId'), [...self::DATE_FORMATS, ...$custom], true)) {
                    $dates[$index] = true;
                }
                $index++;
            }
        }

        return $dates;
    }

    /** The sheet shown first in Excel, which need not be sheet1.xml. */
    private function firstSheet(): string
    {
        $id = null;
        $book = $this->part('xl/workbook.xml');
        while ($id === null && $book?->read()) {
            if ($book->nodeType === XMLReader::ELEMENT && $book->localName === 'sheet') {
                $id = $book->getAttribute('r:id');
            }
        }
        $links = $this->part('xl/_rels/workbook.xml.rels');
        while ($links?->read()) {
            if ($links->nodeType === XMLReader::ELEMENT && $links->localName === 'Relationship' && $links->getAttribute('Id') === $id) {
                $target = (string) $links->getAttribute('Target');

                return str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    private function part(string $name): ?XMLReader
    {
        $xml = $this->zip->getFromName($name, self::MAX_PART_BYTES + 1);
        if ($xml === false || $xml === '') {
            return null;
        }
        // Real workbooks never declare a DOCTYPE; hostile ones use it for entity tricks.
        if (strlen($xml) > self::MAX_PART_BYTES || stripos($xml, '<!DOCTYPE') !== false) {
            throw new RuntimeException("Refused {$name}: too large or unsafe.");
        }

        return XMLReader::XML($xml, null, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) ?: throw new RuntimeException("Could not parse {$name}.");
    }
}
