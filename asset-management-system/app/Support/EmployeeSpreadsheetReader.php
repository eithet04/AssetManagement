<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

class EmployeeSpreadsheetReader
{
    private const MAX_ROWS = 5000;

    /** @return list<array<string, string>> */
    public function rows(UploadedFile $file): array
    {
        $matrix = match (strtolower($file->getClientOriginalExtension())) {
            'csv' => $this->csv($file->getRealPath()),
            'xlsx' => $this->xlsx($file->getRealPath()),
            default => throw new RuntimeException('Upload a .csv or .xlsx file.'),
        };

        if (count($matrix) < 2) {
            throw new RuntimeException('The file must include a header row and at least one employee.');
        }

        $headers = array_map(fn ($value) => Str::snake(trim(ltrim((string) $value, "\xEF\xBB\xBF"))), array_shift($matrix));
        $nonEmptyHeaders = array_values(array_filter($headers, fn (string $header): bool => $header !== ''));
        if (count($nonEmptyHeaders) !== count(array_unique($nonEmptyHeaders))) {
            throw new RuntimeException('The file header row contains duplicate columns.');
        }

        $required = ['employee_code', 'first_name', 'last_name', 'email'];
        $missing = array_diff($required, $headers);
        if ($missing !== []) {
            throw new RuntimeException('Missing required columns: '.implode(', ', $missing).'.');
        }

        $rows = [];
        foreach ($matrix as $cells) {
            if (count(array_filter($cells, fn ($value) => trim((string) $value) !== '')) === 0) {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                throw new RuntimeException('Import files may contain at most 5,000 employee rows.');
            }
            $row = [];
            foreach ($headers as $index => $header) {
                if ($header !== '') {
                    $row[$header] = $this->normalizeCell((string) ($cells[$index] ?? ''), $header);
                }
            }
            $rows[] = $row;
        }

        if ($rows === []) {
            throw new RuntimeException('The file contains no employee rows.');
        }

        return $rows;
    }

    private function normalizeCell(string $value, string $header): string
    {
        $trimmed = trim($value);
        if ($header === 'phone' && $trimmed !== '' && preg_match('/^\d+(?:\.\d+)?(?:[eE][+\-]?\d+)?$/', $trimmed)) {
            $trimmed = number_format((float) $trimmed, 0, '', '');
        }

        return $trimmed;
    }

    /** @return list<list<string>> */
    private function csv(string $path): array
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
            $delimiter = ',';
            $bestCount = 0;
            foreach ([',', ';', "\t"] as $candidate) {
                $count = count(str_getcsv($firstLine, $candidate));
                if ($count > $bestCount) {
                    $delimiter = $candidate;
                    $bestCount = $count;
                }
            }
            rewind($handle);
            $rows = [];
            while (($row = fgetcsv($handle, separator: $delimiter)) !== false) {
                $rows[] = array_map(fn ($value) => (string) $value, $row);
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    /** @return list<list<string>> */
    private function xlsx(string $path): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('XLSX import needs the PHP zip extension. Save the workbook as CSV instead.');
        }

        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('The uploaded Excel workbook could not be opened.');
        }

        try {
            $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
            if ($sheetXml === false) {
                throw new RuntimeException('The workbook does not contain a first worksheet.');
            }
            $strings = [];
            $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
            if ($sharedXml !== false) {
                $shared = $this->xml($sharedXml);
                foreach ($shared->xpath('//*[local-name()="si"]') ?: [] as $item) {
                    $strings[] = implode('', array_map('strval', $item->xpath('.//*[local-name()="t"]') ?: []));
                }
            }

            $sheet = $this->xml($sheetXml);
            $matrix = [];
            foreach ($sheet->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]') ?: [] as $rowNode) {
                $cells = [];
                foreach ($rowNode->xpath('./*[local-name()="c"]') ?: [] as $cell) {
                    $reference = (string) $cell['r'];
                    preg_match('/^([A-Z]+)/i', $reference, $match);
                    $column = $this->columnIndex(strtoupper($match[1] ?? 'A'));
                    $type = (string) $cell['t'];
                    $value = (string) (($cell->xpath('./*[local-name()="v"]')[0] ?? null) ?? '');
                    if ($type === 's') {
                        $value = $strings[(int) $value] ?? '';
                    } elseif ($type === 'inlineStr') {
                        $value = implode('', array_map('strval', $cell->xpath('.//*[local-name()="t"]') ?: []));
                    }
                    $cells[$column] = $value;
                }
                if ($cells !== []) {
                    ksort($cells);
                    $matrix[] = array_map(fn ($index) => (string) ($cells[$index] ?? ''), range(0, max(array_keys($cells))));
                }
            }

            return $matrix;
        } finally {
            $zip->close();
        }
    }

    private function xml(string $contents): SimpleXMLElement
    {
        $xml = simplexml_load_string($contents, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        if ($xml === false) {
            throw new RuntimeException('The Excel workbook contains invalid worksheet data.');
        }

        return $xml;
    }

    private function columnIndex(string $letters): int
    {
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + ord($letter) - 64;
        }

        return max(0, $index - 1);
    }
}
