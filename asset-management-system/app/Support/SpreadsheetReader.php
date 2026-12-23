<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Clean, zero-dependency reader for Excel (.xlsx) and CSV (.csv) import files.
 *
 * Returns exact 1-based spreadsheet row numbers so validation errors always point
 * users to the exact row in Excel, even when blank rows exist in the worksheet.
 */
final class SpreadsheetReader
{
    /**
     * Built-in Excel date/time number format IDs (OOXML standard).
     *
     * @var list<int>
     */
    private const EXCEL_DATE_FORMAT_IDS = [14, 15, 16, 17, 18, 19, 20, 21, 22, 45, 46, 47];

    /**
     * Read a .csv or .xlsx file into a list of non-empty rows with their 1-based row numbers.
     *
     * @return list<array{row: int, cells: list<string>}>
     */
    public function read(string $path, ?string $extension = null): array
    {
        $ext = strtolower($extension ?: pathinfo($path, PATHINFO_EXTENSION));

        return match ($ext) {
            'xlsx' => $this->readXlsx($path),
            'csv', 'txt', '' => $this->readCsv($path),
            default => throw new RuntimeException('Unsupported file format. Upload an Excel (.xlsx) or CSV (.csv) file.'),
        };
    }

    /**
     * Clean a header cell while preserving exact letter casing (strips UTF-8 BOM and collapses spaces).
     */
    public static function exactHeader(string $header): string
    {
        $clean = preg_replace('/^\xEF\xBB\xBF/', '', $header) ?? $header;

        return trim(preg_replace('/\s+/u', ' ', $clean) ?? $clean);
    }

    /**
     * Normalize a header cell (strip UTF-8 BOM, collapse spaces, lowercase).
     */
    public static function normalizeHeader(string $header): string
    {
        return mb_strtolower(self::exactHeader($header));
    }

    /**
     * Convert an Excel numeric date serial (1900 date system) into YYYY-MM-DD.
     */
    public static function excelSerialToDate(float $serial): ?string
    {
        if ($serial < 1 || $serial > 2958465) {
            return null;
        }

        // Excel's 1900 leap-year bug treats 1900-02-29 as day 60; 1899-12-30 compensates cleanly for all modern dates.
        $days = (int) floor($serial);

        return CarbonImmutable::create(1899, 12, 30, 0, 0, 0, 'UTC')
            ->addDays($days)
            ->format('Y-m-d');
    }

    /**
     * @return list<array{row: int, cells: list<string>}>
     */
    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('The uploaded CSV file could not be read.');
        }

        try {
            $firstLine = fgets($handle);
            if ($firstLine === false) {
                return [];
            }

            $delimiter = $this->detectDelimiter($firstLine);
            rewind($handle);

            $rows = [];
            $rowNumber = 0;

            while (($raw = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
                $rowNumber++;
                if ($raw === [null]) {
                    continue;
                }

                $cells = array_map(static fn ($value): string => (string) $value, $raw);
                if ($rowNumber === 1 && isset($cells[0])) {
                    $cells[0] = preg_replace('/^\xEF\xBB\xBF/', '', $cells[0]) ?? $cells[0];
                }

                if ($this->isRowEmpty($cells)) {
                    continue;
                }

                $rows[] = ['row' => $rowNumber, 'cells' => $cells];
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return list<array{row: int, cells: list<string>}>
     */
    private function readXlsx(string $path): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('Excel (.xlsx) import requires the PHP zip extension. Save the file as CSV instead.');
        }

        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('The uploaded Excel file could not be opened. Ensure it is a valid, unencrypted .xlsx workbook.');
        }

        try {
            $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
            if ($sheetXml === false) {
                throw new RuntimeException('The Excel workbook does not contain a readable first worksheet.');
            }

            $sharedStrings = $this->parseSharedStrings($zip);
            $dateStyleIndexes = $this->parseDateStyleIndexes($zip);
            $sheet = $this->parseXml($sheetXml);

            $rows = [];
            $fallbackRow = 0;

            foreach ($sheet->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]') ?: [] as $rowNode) {
                $fallbackRow++;
                $rowNumber = isset($rowNode['r']) && ctype_digit((string) $rowNode['r'])
                    ? (int) $rowNode['r']
                    : $fallbackRow;

                $cellsByIndex = [];
                $colFallback = 0;

                foreach ($rowNode->xpath('./*[local-name()="c"]') ?: [] as $cell) {
                    $reference = (string) ($cell['r'] ?? '');
                    if ($reference !== '' && preg_match('/^([A-Z]+)/i', $reference, $match)) {
                        $colIndex = $this->columnLettersToIndex(strtoupper($match[1]));
                    } else {
                        $colIndex = $colFallback;
                    }
                    $colFallback = $colIndex + 1;

                    $cellsByIndex[$colIndex] = $this->extractCellValue($cell, $sharedStrings, $dateStyleIndexes);
                }

                if ($cellsByIndex === []) {
                    continue;
                }

                ksort($cellsByIndex);
                $maxCol = max(array_keys($cellsByIndex));
                $cells = [];
                for ($i = 0; $i <= $maxCol; $i++) {
                    $cells[] = $cellsByIndex[$i] ?? '';
                }

                // Trim trailing empty cells caused by Excel formatting empty columns.
                while ($cells !== [] && trim((string) end($cells)) === '') {
                    array_pop($cells);
                }

                if ($this->isRowEmpty($cells)) {
                    continue;
                }

                $rows[] = ['row' => $rowNumber, 'cells' => $cells];
            }

            return $rows;
        } finally {
            $zip->close();
        }
    }

    /** @return list<string> */
    private function parseSharedStrings(ZipArchive $zip): array
    {
        $xmlContent = $zip->getFromName('xl/sharedStrings.xml');
        if ($xmlContent === false) {
            return [];
        }

        $xml = $this->parseXml($xmlContent);
        $strings = [];

        foreach ($xml->xpath('//*[local-name()="si"]') ?: [] as $item) {
            $parts = $item->xpath('.//*[local-name()="t"]') ?: [];
            $strings[] = implode('', array_map('strval', $parts));
        }

        return $strings;
    }

    /**
     * Identify style indexes (`s` attribute on `<c>`) that represent Excel date formats.
     *
     * @return array<int, true>
     */
    private function parseDateStyleIndexes(ZipArchive $zip): array
    {
        $xmlContent = $zip->getFromName('xl/styles.xml');
        if ($xmlContent === false) {
            return [];
        }

        $xml = $this->parseXml($xmlContent);
        $customFormats = [];

        foreach ($xml->xpath('//*[local-name()="numFmts"]/*[local-name()="numFmt"]') ?: [] as $fmt) {
            $id = (int) ($fmt['numFmtId'] ?? 0);
            $code = (string) ($fmt['formatCode'] ?? '');
            $customFormats[$id] = $code;
        }

        $dateStyles = [];
        $index = 0;

        foreach ($xml->xpath('//*[local-name()="cellXfs"]/*[local-name()="xf"]') ?: [] as $xf) {
            $numFmtId = (int) ($xf['numFmtId'] ?? 0);
            $isDate = in_array($numFmtId, self::EXCEL_DATE_FORMAT_IDS, true);

            if (! $isDate && isset($customFormats[$numFmtId])) {
                $stripped = preg_replace('/"[^"]*"|\[[^\]]*\]/', '', $customFormats[$numFmtId]) ?? '';
                $isDate = preg_match('/[ymd]/i', $stripped) === 1 && ! str_contains($stripped, '#') && ! str_contains($stripped, '0.0');
            }

            if ($isDate) {
                $dateStyles[$index] = true;
            }
            $index++;
        }

        return $dateStyles;
    }

    /**
     * @param  list<string>  $sharedStrings
     * @param  array<int, true>  $dateStyleIndexes
     */
    private function extractCellValue(SimpleXMLElement $cell, array $sharedStrings, array $dateStyleIndexes): string
    {
        $type = (string) ($cell['t'] ?? '');
        $styleIndex = isset($cell['s']) && ctype_digit((string) $cell['s']) ? (int) $cell['s'] : null;

        if ($type === 'inlineStr') {
            $parts = $cell->xpath('.//*[local-name()="t"]') ?: [];

            return implode('', array_map('strval', $parts));
        }

        $valueNodes = $cell->xpath('./*[local-name()="v"]') ?: [];
        $raw = isset($valueNodes[0]) ? (string) $valueNodes[0] : '';

        if ($type === 's') {
            return $sharedStrings[(int) $raw] ?? '';
        }

        if ($type === 'b') {
            return $raw === '1' ? 'TRUE' : 'FALSE';
        }

        if ($type === 'str' || $type === 'e') {
            return $raw;
        }

        // Numeric cell: convert Excel date serials when styled as a date.
        if ($raw !== '' && is_numeric($raw) && $styleIndex !== null && isset($dateStyleIndexes[$styleIndex])) {
            return self::excelSerialToDate((float) $raw) ?? $raw;
        }

        return $raw;
    }

    private function detectDelimiter(string $firstLine): string
    {
        $delimiter = ',';
        $bestCount = 0;

        foreach ([',', ';', "\t"] as $candidate) {
            $count = count(str_getcsv($firstLine, $candidate, '"', ''));
            if ($count > $bestCount) {
                $delimiter = $candidate;
                $bestCount = $count;
            }
        }

        return $delimiter;
    }

    /** @param list<string> $cells */
    private function isRowEmpty(array $cells): bool
    {
        foreach ($cells as $cell) {
            if (trim($cell) !== '') {
                return false;
            }
        }

        return true;
    }

    private function parseXml(string $contents): SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($contents, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($xml === false) {
            throw new RuntimeException('The Excel workbook contains invalid or corrupted worksheet XML.');
        }

        return $xml;
    }

    private function columnLettersToIndex(string $letters): int
    {
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return max(0, $index - 1);
    }
}
