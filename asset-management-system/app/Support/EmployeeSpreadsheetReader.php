<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Parses and normalizes Employee import spreadsheets (.xlsx or .csv)
 * while preserving exact 1-based Excel row numbers for accurate error reporting.
 */
class EmployeeSpreadsheetReader
{
    private const MAX_ROWS = 5000;

    public const REQUIRED_COLUMNS = ['employee_code', 'full_name', 'email'];

    public const OPTIONAL_COLUMNS = ['phone', 'department', 'job_title', 'role'];

    private const LEGACY_NAME_COLUMNS = ['name', 'first_name', 'last_name'];

    public function __construct(private SpreadsheetReader $spreadsheet) {}

    /** @return list<array<string, string|int>> */
    public function rows(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        if (! in_array($extension, ['csv', 'xlsx'], true)) {
            throw new RuntimeException('Upload an Excel (.xlsx) or CSV (.csv) file.');
        }

        $rawRows = $this->spreadsheet->read($file->getRealPath(), $extension);

        if (count($rawRows) < 2) {
            throw new RuntimeException('The file must include a header row and at least one employee row.');
        }

        $headerEntry = array_shift($rawRows);
        $headers = array_map(
            static fn (string $value): string => SpreadsheetReader::normalizeHeader($value),
            $headerEntry['cells'],
        );

        $nonEmptyHeaders = array_values(array_filter($headers, static fn (string $header): bool => $header !== ''));
        if (count($nonEmptyHeaders) !== count(array_unique($nonEmptyHeaders))) {
            throw new RuntimeException('The header row contains duplicate columns.');
        }

        $hasFullName = in_array('full_name', $nonEmptyHeaders, true) || in_array('name', $nonEmptyHeaders, true);
        $hasLegacySplitName = in_array('first_name', $nonEmptyHeaders, true) && in_array('last_name', $nonEmptyHeaders, true);

        $missing = array_values(array_diff(['employee_code', 'email'], $nonEmptyHeaders));
        if (! $hasFullName && ! $hasLegacySplitName) {
            $missing[] = 'full_name';
        }
        if ($missing !== []) {
            throw new RuntimeException('Missing required columns: '.implode(', ', $missing).'. Download the Excel template for the expected column names.');
        }

        $allowed = [...self::REQUIRED_COLUMNS, ...self::OPTIONAL_COLUMNS, ...self::LEGACY_NAME_COLUMNS];
        $unknown = array_values(array_diff($nonEmptyHeaders, $allowed));
        if ($unknown !== []) {
            throw new RuntimeException('Unknown columns: '.implode(', ', $unknown).'. Download the Excel template for the expected column names.');
        }

        $rows = [];
        foreach ($rawRows as $entry) {
            if (count($rows) >= self::MAX_ROWS) {
                throw new RuntimeException('Import files may contain at most 5,000 employee rows.');
            }

            $row = ['_row_number' => $entry['row']];
            foreach ($headers as $index => $header) {
                if ($header !== '') {
                    $row[$header] = $this->normalizeCell((string) ($entry['cells'][$index] ?? ''), $header);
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
        if ($header === 'employee_code') {
            return mb_strtoupper($trimmed);
        }
        if ($header === 'email') {
            return mb_strtolower($trimmed);
        }
        if ($header === 'phone' && $trimmed !== '') {
            if (preg_match('/^\d+(?:\.\d+)?(?:[eE][+\-]?\d+)?$/', $trimmed)) {
                $trimmed = number_format((float) $trimmed, 0, '', '');
            }
            // Restore leading zero if Excel saved a Myanmar mobile number (09...) as a plain integer (9...).
            if (preg_match('/^9[2-9]\d{6,8}$/', $trimmed)) {
                $trimmed = '0'.$trimmed;
            }
        }

        return $trimmed;
    }
}
