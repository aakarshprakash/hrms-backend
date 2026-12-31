<?php

namespace App\Services\Enquiries;

use Generator;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/** Reads the rows of an uploaded Excel (.xlsx) or CSV file as trimmed text, whichever program saved it. */
class EnquiryFile
{
    /** @return Generator<int, list<string>> line number in the file => cells; blank rows are left out */
    public static function rows(UploadedFile $file): Generator
    {
        $path = $file->getRealPath();
        $start = (string) file_get_contents($path, length: 4);

        $rows = match (true) {
            str_starts_with($start, "PK\x03\x04") => self::excel($path),
            // Excel 97-2003 (.xls) files.
            str_starts_with($start, "\xD0\xCF\x11\xE0") => self::unreadable('This is an old Excel file (.xls). Open it in Excel, save it as .xlsx and upload that.'),
            default => self::csv((string) file_get_contents($path)),
        };
        foreach ($rows as $line => $cells) {
            $cells = array_map(fn ($cell) => trim((string) $cell), $cells);
            if (implode('', $cells) !== '') {
                yield $line => $cells;
            }
        }
    }

    private static function excel(string $path): Generator
    {
        try {
            yield from (new ExcelSheet($path))->rows();
        } catch (\RuntimeException $e) {
            report($e);
            self::unreadable('This Excel file could not be opened. Save it again as .xlsx or CSV and try once more.');
        }
    }

    private static function csv(string $content): Generator
    {
        // Meta exports CSV as UTF-16 with tabs; Excel in many countries uses semicolons.
        $content = match (true) {
            str_starts_with($content, "\xFF\xFE") => mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16LE'),
            str_starts_with($content, "\xFE\xFF") => mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16BE'),
            str_starts_with($content, "\xEF\xBB\xBF") => substr($content, 3),
            mb_check_encoding($content, 'UTF-8') => $content,
            default => mb_convert_encoding($content, 'UTF-8', 'Windows-1252'),
        };
        if (str_contains($content, "\0")) {
            self::unreadable('This is not an Excel or CSV file.');
        }

        $header = strtok($content, "\r\n") ?: '';
        $separator = collect([',', "\t", ';'])->sortByDesc(fn ($s) => substr_count($header, $s))->first();

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);
        for ($line = 1; ($cells = fgetcsv($stream, null, $separator, '"', '')) !== false; $line++) {
            yield $line => $cells;
        }
        fclose($stream);
    }

    private static function unreadable(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
