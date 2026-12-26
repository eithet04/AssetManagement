<?php

namespace App\Support;

use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

/**
 * Pure-PHP Microsoft Excel (.xlsx) template generator with built-in styling
 * and a dedicated "Instructions" worksheet so users immediately know every
 * column rule, required/optional status, and valid master-data values.
 */
final class XlsxTemplateBuilder
{
    public const MIME_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /**
     * Build a multi-sheet .xlsx template and stream it as a browser download.
     *
     * @param  string  $filename  Download filename (e.g. "employee-import-template.xlsx")
     * @param  string  $dataSheetName  Worksheet 1 title (max 31 chars, e.g. "Employees")
     * @param  list<string>  $headers  Exact header columns for Sheet 1
     * @param  list<list<string>>  $sampleRows  Realistic example data rows for Sheet 1
     * @param  string  $guideTitle  Title displayed at the top of Sheet 2 ("Instructions")
     * @param  list<array{column: string, required: string, format: string, example: string}>  $columnGuide
     * @param  array<string, list<string>>  $referenceLists  Live active master data lists (e.g. ["Active Departments" => ["Finance", "IT"]])
     */
    public static function download(
        string $filename,
        string $dataSheetName,
        array $headers,
        array $sampleRows,
        string $guideTitle,
        array $columnGuide,
        array $referenceLists = [],
    ): StreamedResponse {
        $binary = self::buildBinary(
            $dataSheetName,
            $headers,
            $sampleRows,
            $guideTitle,
            $columnGuide,
            $referenceLists,
        );

        return response()->streamDownload(
            static function () use ($binary): void {
                echo $binary;
            },
            $filename,
            [
                'Content-Type' => self::MIME_TYPE,
                'Content-Length' => (string) strlen($binary),
            ],
        );
    }

    /**
     * Build a re-uploadable .xlsx workbook containing only failed/duplicate rows on Sheet 1
     * (using the exact import headers) and a human-readable "Error Details" reference on Sheet 2.
     *
     * @param  list<string>  $headers
     * @param  list<list<string>>  $errorRows
     * @param  list<array{row: int, status: string, errors: string}>  $errorDetails
     */
    public static function downloadErrorRows(
        string $filename,
        string $dataSheetName,
        array $headers,
        array $errorRows,
        array $errorDetails,
    ): StreamedResponse {
        $binary = self::buildErrorRowsBinary($dataSheetName, $headers, $errorRows, $errorDetails);

        return response()->streamDownload(
            static function () use ($binary): void {
                echo $binary;
            },
            $filename,
            [
                'Content-Type' => self::MIME_TYPE,
                'Content-Length' => (string) strlen($binary),
            ],
        );
    }

    /**
     * Generate raw .xlsx binary bytes for failed/duplicate rows (Sheet 1 = clean re-uploadable rows, Sheet 2 = Error Details).
     *
     * @param  list<string>  $headers
     * @param  list<list<string>>  $errorRows
     * @param  list<array{row: int, status: string, errors: string}>  $errorDetails
     */
    public static function buildErrorRowsBinary(
        string $dataSheetName,
        array $headers,
        array $errorRows,
        array $errorDetails,
    ): string {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP ZipArchive extension is required to generate Excel error workbooks.');
        }

        $safeDataSheetName = self::sanitizeSheetName($dataSheetName);
        $dataSheetXml = self::buildDataSheetXml($headers, $errorRows);
        $errorSheetXml = self::buildErrorDetailsSheetXml($safeDataSheetName, $errorDetails);

        $tmpPath = tempnam(sys_get_temp_dir(), 'axora_err_xlsx_');
        if ($tmpPath === false) {
            throw new RuntimeException('Could not create temporary file for Excel error workbook.');
        }

        $zip = new ZipArchive;
        if ($zip->open($tmpPath, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
            @unlink($tmpPath);
            throw new RuntimeException('Could not initialize Excel error workbook archive.');
        }

        try {
            $zip->addFromString('[Content_Types].xml', self::contentTypesXml());
            $zip->addFromString('_rels/.rels', self::rootRelsXml());
            $zip->addFromString('xl/workbook.xml', self::workbookXml($safeDataSheetName, 'Error Details'));
            $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRelsXml());
            $zip->addFromString('xl/styles.xml', self::stylesXml());
            $zip->addFromString('xl/worksheets/sheet1.xml', $dataSheetXml);
            $zip->addFromString('xl/worksheets/sheet2.xml', $errorSheetXml);
            $zip->close();

            $contents = file_get_contents($tmpPath);
            if ($contents === false) {
                throw new RuntimeException('Could not read generated Excel error workbook.');
            }

            return $contents;
        } finally {
            @unlink($tmpPath);
        }
    }

    /**
     * Generate raw .xlsx binary bytes (handy for tests and downloads).
     *
     * @param  list<string>  $headers
     * @param  list<list<string>>  $sampleRows
     * @param  list<array{column: string, required: string, format: string, example: string}>  $columnGuide
     * @param  array<string, list<string>>  $referenceLists
     */
    public static function buildBinary(
        string $dataSheetName,
        array $headers,
        array $sampleRows,
        string $guideTitle,
        array $columnGuide,
        array $referenceLists = [],
    ): string {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP ZipArchive extension is required to generate Excel templates.');
        }

        $safeDataSheetName = self::sanitizeSheetName($dataSheetName);
        $dataSheetXml = self::buildDataSheetXml($headers, $sampleRows);
        $guideSheetXml = self::buildInstructionsSheetXml($safeDataSheetName, $guideTitle, $columnGuide, $referenceLists);

        $tmpPath = tempnam(sys_get_temp_dir(), 'axora_xlsx_');
        if ($tmpPath === false) {
            throw new RuntimeException('Could not create temporary file for Excel template.');
        }

        $zip = new ZipArchive;
        if ($zip->open($tmpPath, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
            @unlink($tmpPath);
            throw new RuntimeException('Could not initialize Excel template archive.');
        }

        try {
            $zip->addFromString('[Content_Types].xml', self::contentTypesXml());
            $zip->addFromString('_rels/.rels', self::rootRelsXml());
            $zip->addFromString('xl/workbook.xml', self::workbookXml($safeDataSheetName));
            $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRelsXml());
            $zip->addFromString('xl/styles.xml', self::stylesXml());
            $zip->addFromString('xl/worksheets/sheet1.xml', $dataSheetXml);
            $zip->addFromString('xl/worksheets/sheet2.xml', $guideSheetXml);
            $zip->close();

            $contents = file_get_contents($tmpPath);
            if ($contents === false) {
                throw new RuntimeException('Could not read generated Excel template.');
            }

            return $contents;
        } finally {
            @unlink($tmpPath);
        }
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string>>  $sampleRows
     */
    private static function buildDataSheetXml(array $headers, array $sampleRows): string
    {
        $colCount = count($headers);
        $widths = [];
        for ($i = 0; $i < $colCount; $i++) {
            $maxLen = mb_strlen($headers[$i]);
            foreach ($sampleRows as $row) {
                $maxLen = max($maxLen, mb_strlen((string) ($row[$i] ?? '')));
            }
            $widths[$i] = min(42, max(16, $maxLen + 5));
        }

        $colsXml = '<cols>';
        foreach ($widths as $index => $width) {
            $colNum = $index + 1;
            // Style 4 = Text format (@) on entire column so Excel preserves leading zeros (e.g. 09...) and YYYY-MM-DD dates.
            $colsXml .= '<col min="'.$colNum.'" max="'.$colNum.'" width="'.$width.'" customWidth="1" style="4"/>';
        }
        $colsXml .= '</cols>';

        $rowsXml = self::buildRowXml(1, $headers, styleId: 1, height: 24);
        foreach ($sampleRows as $offset => $row) {
            $padded = array_pad(array_slice($row, 0, $colCount), $colCount, '');
            $rowsXml .= self::buildRowXml($offset + 2, $padded, styleId: 4, height: 20);
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="20"/>'
            .$colsXml
            .'<sheetData>'.$rowsXml.'</sheetData>'
            .'</worksheet>';
    }

    /**
     * @param  list<array{column: string, required: string, format: string, example: string}>  $columnGuide
     * @param  array<string, list<string>>  $referenceLists
     */
    private static function buildInstructionsSheetXml(
        string $dataSheetName,
        string $guideTitle,
        array $columnGuide,
        array $referenceLists,
    ): string {
        $colsXml = '<cols>'
            .'<col min="1" max="1" width="28" customWidth="1"/>'
            .'<col min="2" max="2" width="16" customWidth="1"/>'
            .'<col min="3" max="3" width="56" customWidth="1"/>'
            .'<col min="4" max="4" width="28" customWidth="1"/>'
            .'</cols>';

        $rowsXml = '';
        $rowNum = 1;

        // Title Banner
        $rowsXml .= self::buildRowXml($rowNum++, [$guideTitle, '', '', ''], styleId: 2, height: 28);
        $rowsXml .= self::buildRowXml($rowNum++, [
            "How to use: 1) Enter your records in the \"{$dataSheetName}\" sheet.  2) Replace or delete the sample row.  3) Do not rename or delete column headers.  4) Save as .xlsx or .csv and upload.",
            '',
            '',
            '',
        ], styleId: 5, height: 26);
        $rowNum++; // Blank spacing row

        // Column guide table
        $rowsXml .= self::buildRowXml($rowNum++, ['Column Name', 'Required?', 'Accepted Format & Validation Rules', 'Example'], styleId: 1, height: 22);
        foreach ($columnGuide as $item) {
            $style = str_starts_with(strtolower($item['required']), 'required') ? 6 : 3;
            $rowsXml .= self::buildRowXml(
                $rowNum++,
                [$item['column'], $item['required'], $item['format'], $item['example']],
                styleId: $style,
                height: 22,
            );
        }

        // Live Master Data Reference Lists
        if ($referenceLists !== []) {
            $rowNum++; // Blank spacing row
            $rowsXml .= self::buildRowXml($rowNum++, ['Available Master Data Values (Copy exact spelling into the data sheet)', '', '', ''], styleId: 2, height: 24);
            $rowsXml .= self::buildRowXml($rowNum++, ['Reference Type', 'Count', 'Active Values in System', ''], styleId: 1, height: 22);

            foreach ($referenceLists as $label => $values) {
                $display = $values === []
                    ? '(None configured yet — add in system first)'
                    : implode(', ', array_slice($values, 0, 100)).(count($values) > 100 ? ' ...' : '');
                $rowsXml .= self::buildRowXml(
                    $rowNum++,
                    [$label, (string) count($values), $display, ''],
                    styleId: 3,
                    height: 24,
                );
            }
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetViews><sheetView workbookViewId="0"/></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="20"/>'
            .$colsXml
            .'<sheetData>'.$rowsXml.'</sheetData>'
            .'</worksheet>';
    }

    /**
     * @param  list<array{row: int, status: string, errors: string}>  $errorDetails
     */
    private static function buildErrorDetailsSheetXml(string $dataSheetName, array $errorDetails): string
    {
        $colsXml = '<cols>'
            .'<col min="1" max="1" width="16" customWidth="1"/>'
            .'<col min="2" max="2" width="18" customWidth="1"/>'
            .'<col min="3" max="3" width="18" customWidth="1"/>'
            .'<col min="4" max="4" width="76" customWidth="1"/>'
            .'</cols>';

        $rowsXml = '';
        $rowNum = 1;
        $rowsXml .= self::buildRowXml($rowNum++, ['Import Error Rows — Fix & Re-upload Guide', '', '', ''], styleId: 2, height: 28);
        $rowsXml .= self::buildRowXml($rowNum++, [
            "How to fix: 1) Correct the highlighted issues on the \"{$dataSheetName}\" sheet.  2) Save this file as .xlsx.  3) Upload this same file directly — Sheet 1 already has the exact required headers.",
            '',
            '',
            '',
        ], styleId: 5, height: 26);
        $rowNum++;
        $rowsXml .= self::buildRowXml($rowNum++, ['Sheet 1 Row', 'Original Row', 'Status', 'What Needs Fixing'], styleId: 1, height: 22);

        foreach ($errorDetails as $offset => $detail) {
            $rowsXml .= self::buildRowXml(
                $rowNum++,
                [(string) ($offset + 2), (string) $detail['row'], $detail['status'], $detail['errors']],
                styleId: 3,
                height: 24,
            );
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetViews><sheetView workbookViewId="0"/></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="20"/>'
            .$colsXml
            .'<sheetData>'.$rowsXml.'</sheetData>'
            .'</worksheet>';
    }

    /** @param list<string> $cells */
    private static function buildRowXml(int $rowNumber, array $cells, int $styleId, int $height = 20): string
    {
        $xml = '<row r="'.$rowNumber.'" ht="'.$height.'" customHeight="1">';
        foreach ($cells as $colIndex => $value) {
            $ref = self::indexToColumnLetters($colIndex).$rowNumber;
            $escaped = self::escapeXml($value);
            $xml .= '<c r="'.$ref.'" t="inlineStr" s="'.$styleId.'"><is><t xml:space="preserve">'.$escaped.'</t></is></c>';
        }
        $xml .= '</row>';

        return $xml;
    }

    private static function indexToColumnLetters(int $index): string
    {
        $letters = '';
        $num = $index + 1;
        while ($num > 0) {
            $mod = ($num - 1) % 26;
            $letters = chr(65 + $mod).$letters;
            $num = intdiv($num - 1, 26);
        }

        return $letters;
    }

    private static function sanitizeSheetName(string $name): string
    {
        $cleaned = preg_replace('/[\\\\\/?\*\[\]:]/', '', trim($name)) ?: 'Data';

        return mb_substr($cleaned, 0, 31);
    }

    private static function escapeXml(string $value): string
    {
        // Strip invalid XML control characters while preserving tabs/newlines.
        $safe = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value) ?? $value;

        return htmlspecialchars($safe, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function contentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'</Types>';
    }

    private static function rootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    private static function workbookXml(string $dataSheetName, string $secondSheetName = 'Instructions'): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'
            .'<sheet name="'.self::escapeXml($dataSheetName).'" sheetId="1" r:id="rId1"/>'
            .'<sheet name="'.self::escapeXml($secondSheetName).'" sheetId="2" r:id="rId2"/>'
            .'</sheets>'
            .'</workbook>';
    }

    private static function workbookRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
            .'<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>';
    }

    /**
     * Stylesheet definitions:
     *  0 = Default
     *  1 = Table Header (blue fill, bold white text)
     *  2 = Section Title Banner (soft blue fill, bold dark blue text)
     *  3 = Standard Guide Cell (wrapped text, light border)
     *  4 = Text Data Cell (numFmtId 49 "@" text format — prevents Excel from stripping leading zeros or mutating dates)
     *  5 = Tip / How-to Banner (soft amber fill, italic dark text)
     *  6 = Required Guide Row (wrapped text, soft red-tinted highlight)
     */
    private static function stylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="4">'
            .'<font><sz val="11"/><color rgb="FF131C2B"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="12"/><color rgb="FF1B45AD"/><name val="Calibri"/></font>'
            .'<font><i/><sz val="10"/><color rgb="FF78350F"/><name val="Calibri"/></font>'
            .'</fonts>'
            .'<fills count="6">'
            .'<fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF2456D3"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFE9EFFC"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFFEF3C7"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/><bgColor indexed="64"/></patternFill></fill>'
            .'</fills>'
            .'<borders count="2">'
            .'<border><left/><right/><top/><bottom/><diagonal/></border>'
            .'<border>'
            .'<left style="thin"><color rgb="FFE2E7EE"/></left>'
            .'<right style="thin"><color rgb="FFE2E7EE"/></right>'
            .'<top style="thin"><color rgb="FFE2E7EE"/></top>'
            .'<bottom style="thin"><color rgb="FFE2E7EE"/></bottom>'
            .'<diagonal/>'
            .'</border>'
            .'</borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="7">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="49" fontId="1" fillId="2" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="2" fillId="3" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            .'<xf numFmtId="49" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="3" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            .'<xf numFmtId="0" fontId="0" fillId="5" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            .'</cellXfs>'
            .'</styleSheet>';
    }
}
