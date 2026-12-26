<?php

namespace App\Actions\Purchases;

use App\Models\AssetPurchaseRecord;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Supplier;
use App\Support\ImportMessageHelper;
use App\Support\SpreadsheetReader;
use App\Support\TextLimits;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PurchaseCsvImport
{
    public const HEADERS = [
        'Item Name', 'Item', 'Brand', 'Model', 'Quantity', 'Unit Cost', 'Supplier', 'Purchase Order Reference', 'Received Date', 'Description',
    ];

    public function __construct(private SpreadsheetReader $spreadsheet) {}

    /**
     * @return array{
     *     headers: list<string>,
     *     rows: list<array{
     *         number: int,
     *         values: list<string>,
     *         data: array<string, mixed>,
     *         errors: list<string>,
     *         error_fields: list<string>,
     *         duplicate: bool,
     *         duplicate_reason: ?string,
     *         has_invalid: bool
     *     }>,
     *     fileErrors: list<string>
     * }
     */
    public function parse(string $path): array
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION) ?: 'csv');

        try {
            $rawRows = $this->spreadsheet->read($path, $extension);
        } catch (RuntimeException $exception) {
            return ['headers' => self::HEADERS, 'rows' => [], 'fileErrors' => [$exception->getMessage()]];
        }

        if ($rawRows === []) {
            return ['headers' => self::HEADERS, 'rows' => [], 'fileErrors' => ['The uploaded file is empty or has no header row.']];
        }

        $headerEntry = array_shift($rawRows);
        $headerRow = $headerEntry['cells'];

        $normalizedHeaders = array_map(static fn (mixed $header): string => SpreadsheetReader::normalizeHeader((string) $header), $headerRow);
        $expectedNormalized = array_map(static fn (string $header): string => SpreadsheetReader::normalizeHeader($header), self::HEADERS);
        $missingNormalized = array_values(array_diff($expectedNormalized, $normalizedHeaders));
        $duplicateHeaders = array_values(array_diff_assoc($normalizedHeaders, array_unique($normalizedHeaders)));
        $fileErrors = [];
        if ($missingNormalized !== []) {
            $missingLabels = array_values(array_filter(
                self::HEADERS,
                static fn (string $header): bool => in_array(SpreadsheetReader::normalizeHeader($header), $missingNormalized, true),
            ));
            $fileErrors[] = 'Missing required columns: '.implode(', ', $missingLabels).'. Download the Excel template for the expected header row.';
        }
        if ($duplicateHeaders !== []) {
            $fileErrors[] = 'The header row contains duplicate columns.';
        }
        if ($fileErrors !== []) {
            return ['headers' => self::HEADERS, 'rows' => [], 'fileErrors' => $fileErrors];
        }

        $rows = [];
        $categories = Category::query()->where('is_active', true)->get(['id', 'name']);
        $categoriesByLower = $categories
            ->mapWithKeys(fn (Category $category): array => [$this->fold($category->name) => $category->id])->all();
        $activeCategoryNames = $categories->pluck('name')->values()->all();

        $brands = Brand::query()->where('is_active', true)->get(['id', 'name', 'normalized_name']);
        $brandsByNormalized = $brands
            ->mapWithKeys(fn (Brand $brand): array => [$brand->normalized_name => ['id' => $brand->id, 'name' => trim($brand->name)]])->all();
        $activeBrandNames = $brands->pluck('name')->values()->all();

        $activeSuppliersByNormalized = Supplier::query()->where('is_active', true)->get(['name', 'normalized_name'])
            ->mapWithKeys(fn (Supplier $supplier): array => [$supplier->normalized_name => trim($supplier->name)])->all();
        $inactiveSuppliers = Supplier::query()->where('is_active', false)->pluck('normalized_name')->flip()->all();
        $headerCount = count($normalizedHeaders);
        $dataRowCount = 0;

        foreach ($rawRows as $entry) {
            $rowNumber = $entry['row'];
            $values = $entry['cells'];
            $dataRowCount++;
            if ($dataRowCount > 5000) {
                $fileErrors[] = 'Import files may contain at most 5,000 non-empty purchase rows.';
                break;
            }

            $stringValues = array_map(fn (mixed $value): string => trim((string) $value), $values);
            $errors = [];
            $errorFields = [];
            $data = [];
            if ($extension !== 'xlsx' && count($stringValues) !== $headerCount) {
                $errors[] = 'Row has '.count($stringValues).' columns; expected '.$headerCount.' columns matching the header row.';
            } elseif ($extension === 'xlsx' && count($stringValues) > $headerCount) {
                $errors[] = 'Row contains extra columns beyond the header row. Remove extra columns and try again.';
            } else {
                $padded = array_pad($stringValues, $headerCount, '');
                $source = array_combine($normalizedHeaders, $padded);
                $data = $this->validateRow(
                    $source,
                    $errors,
                    $errorFields,
                    $categoriesByLower,
                    $activeCategoryNames,
                    $brandsByNormalized,
                    $activeBrandNames,
                    $activeSuppliersByNormalized,
                    $inactiveSuppliers,
                );
                $stringValues = array_map(fn (string $header): string => $source[SpreadsheetReader::normalizeHeader($header)] ?? '', self::HEADERS);
            }

            $rows[] = [
                'number' => $rowNumber,
                'values' => $stringValues,
                'data' => $data,
                'errors' => $errors,
                'error_fields' => array_values(array_unique($errorFields)),
                'duplicate' => false,
                'duplicate_reason' => null,
                'has_invalid' => $errors !== [],
            ];
        }

        if ($dataRowCount === 0) {
            $fileErrors[] = 'The uploaded file does not contain any purchase rows.';
        }

        return ['headers' => self::HEADERS, 'rows' => $rows, 'fileErrors' => $fileErrors];
    }

    /**
     * Mark duplicate rows within the file and against existing purchase records, with a clear reason.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public function markDuplicates(array $rows): array
    {
        $seen = [];
        foreach ($rows as $index => $row) {
            if ($row['errors'] !== []) {
                continue;
            }

            $fingerprint = $this->fingerprint($row['data']);
            if (isset($seen[$fingerprint])) {
                $rows[$index]['duplicate'] = true;
                $rows[$index]['duplicate_reason'] = "Duplicate purchase — matches Row {$seen[$fingerprint]} in this file.";
                $rows[$index]['error_fields'] = array_values(array_unique([...$rows[$index]['error_fields'], 'item_name', 'supplier']));

                continue;
            }
            $seen[$fingerprint] = $row['number'];
        }

        $validRows = array_values(array_filter($rows, fn (array $row): bool => $row['errors'] === [] && ! $row['duplicate']));
        if ($validRows === []) {
            return $rows;
        }

        $dates = array_column(array_column($validRows, 'data'), 'received_at');
        $suppliers = array_values(array_unique(array_map($this->fold(...), array_column(array_column($validRows, 'data'), 'supplier'))));
        $itemNames = array_values(array_unique(array_map($this->fold(...), array_column(array_column($validRows, 'data'), 'item_name'))));
        $existingKeys = [];

        AssetPurchaseRecord::query()->with(['purchaseMaster', 'catalogItem'])
            ->whereHas('purchaseMaster', fn ($query) => $query
                ->whereBetween('received_at', [min($dates), max($dates)])
                ->whereIn(DB::raw('LOWER(supplier)'), $suppliers))
            ->whereHas('catalogItem', fn ($query) => $query->whereIn(DB::raw('LOWER(name)'), $itemNames))
            ->select(['id', 'purchase_master_id', 'catalog_item_id', 'quantity', 'purchase_cost'])
            ->chunk(500, function ($records) use (&$existingKeys): void {
                foreach ($records as $record) {
                    $master = $record->purchaseMaster;
                    $refLabel = $master->purchase_order_reference
                        ? "{$master->purchase_order_reference} ({$master->supplier}, {$master->received_at->format('d M Y')})"
                        : "{$master->supplier} on {$master->received_at->format('d M Y')}";
                    $base = $this->baseFingerprint($master->supplier, $master->received_at->toDateString(), $record->item_name);
                    if ($master->purchase_order_reference) {
                        $existingKeys[$base.'|invoice:'.$this->fold($master->purchase_order_reference)] = $refLabel;
                    }
                    $existingKeys[$base.'|quantity:'.$record->quantity.'|cost:'.number_format((float) $record->purchase_cost, 2, '.', '')] = $refLabel;
                }
            });

        foreach ($rows as $index => $row) {
            if ($row['errors'] !== [] || $row['duplicate']) {
                continue;
            }
            $fp = $this->fingerprint($row['data']);
            if (isset($existingKeys[$fp])) {
                $rows[$index]['duplicate'] = true;
                $rows[$index]['duplicate_reason'] = "Duplicate purchase — already recorded under {$existingKeys[$fp]}.";
                $rows[$index]['error_fields'] = array_values(array_unique([...$rows[$index]['error_fields'], 'item_name', 'supplier']));
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, string>  $source
     * @param  list<string>  $errors
     * @param  list<string>  $errorFields
     * @param  array<string, int>  $categoriesByLower
     * @param  list<string>  $activeCategoryNames
     * @param  array<string, array{id: int, name: string}>  $brandsByNormalized
     * @param  list<string>  $activeBrandNames
     * @param  array<string, string>  $activeSuppliersByNormalized
     * @param  array<string, int>  $inactiveSuppliers
     * @return array<string, mixed>
     */
    private function validateRow(
        array $source,
        array &$errors,
        array &$errorFields,
        array $categoriesByLower,
        array $activeCategoryNames,
        array $brandsByNormalized = [],
        array $activeBrandNames = [],
        array $activeSuppliersByNormalized = [],
        array $inactiveSuppliers = [],
    ): array {
        $value = static fn (string $key): string => trim($source[SpreadsheetReader::normalizeHeader($key)] ?? '');

        $dateCheck = ImportMessageHelper::validateDate($value('Received Date'), 'Received Date', true);
        if ($dateCheck['error'] !== null) {
            $errors[] = $dateCheck['error'];
            $errorFields[] = 'received_at';
        }

        $itemName = $value('Item Name');
        $supplier = $value('Supplier');
        $categoryName = $value('Item');
        $categoryId = $categoryName === '' ? null : ($categoriesByLower[$this->fold($categoryName)] ?? null);
        if ($itemName === '') {
            $errors[] = 'Item Name is required (e.g. Dell Latitude 5440).';
            $errorFields[] = 'item_name';
        } elseif (mb_strlen($itemName) > 255) {
            $errors[] = 'Item Name cannot exceed 255 characters.';
            $errorFields[] = 'item_name';
        }

        if ($categoryName === '') {
            $errors[] = 'Item is required. Choose an active Item from Items master data.';
            $errorFields[] = 'category';
        } elseif ($categoryId === null) {
            $errors[] = ImportMessageHelper::missingMasterMessage('Item', $categoryName, 'Items', $activeCategoryNames);
            $errorFields[] = 'category';
        }

        if ($supplier === '') {
            $errors[] = 'Supplier is required.';
            $errorFields[] = 'supplier';
        } elseif (mb_strlen($supplier) > 255) {
            $errors[] = 'Supplier cannot exceed 255 characters.';
            $errorFields[] = 'supplier';
        } else {
            $normalizedSupplier = Supplier::normalize($supplier);
            if (isset($inactiveSuppliers[$normalizedSupplier])) {
                $errors[] = "Supplier '{$supplier}' is inactive in Supplier Management. Reactivate it or choose an active supplier.";
                $errorFields[] = 'supplier';
            } elseif (isset($activeSuppliersByNormalized[$normalizedSupplier])) {
                $supplier = $activeSuppliersByNormalized[$normalizedSupplier];
            }
        }

        $fieldKeyMap = [
            'Item Name' => 'item_name',
            'Supplier' => 'supplier',
            'Purchase Order Reference' => 'purchase_order_reference',
            'Brand' => 'brand',
            'Model' => 'model',
        ];
        foreach ($fieldKeyMap as $field => $key) {
            $fieldValue = $value($field);
            if ($fieldValue !== '' && preg_match('/^[=@]/', $fieldValue)) {
                $errors[] = "{$field} cannot start with '=' or '@'.";
                $errorFields[] = $key;
            }
        }

        $quantityText = $value('Quantity');
        $quantity = filter_var($quantityText, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($quantity === false) {
            $errors[] = "Quantity '{$quantityText}' is invalid. Enter a whole number from 1 to 1,000.";
            $errorFields[] = 'quantity';
        }

        $costText = $value('Unit Cost');
        if (! preg_match('/^(?:\d{1,10}(?:\.\d{1,2})?|\.\d{1,2})$/', $costText) || (float) $costText <= 0 || (float) $costText > 9999999999.99) {
            $errors[] = "Unit Cost '{$costText}' is invalid. Enter an amount greater than 0 with up to 2 decimals (e.g. 850.00).";
            $errorFields[] = 'purchase_cost';
        }

        $purchaseOrderReference = $value('Purchase Order Reference');
        if (mb_strlen($purchaseOrderReference) > 255) {
            $errors[] = 'Purchase Order Reference cannot exceed 255 characters.';
            $errorFields[] = 'purchase_order_reference';
        }
        $description = $value('Description');
        if (mb_strlen($description) > TextLimits::NOTE_MAX) {
            $errors[] = 'Description cannot exceed '.TextLimits::NOTE_MAX.' characters.';
            $errorFields[] = 'description';
        }
        foreach (['Brand' => 'brand', 'Model' => 'model'] as $field => $key) {
            if (mb_strlen($value($field)) > 255) {
                $errors[] = "{$field} cannot exceed 255 characters.";
                $errorFields[] = $key;
            }
        }
        $brandInput = $value('Brand');
        $brandId = null;
        $brandName = null;
        if ($brandInput !== '') {
            $brandEntry = $brandsByNormalized[Brand::normalize($brandInput)] ?? null;
            if ($brandEntry === null) {
                $errors[] = ImportMessageHelper::missingMasterMessage('Brand', $brandInput, 'Brands', $activeBrandNames);
                $errorFields[] = 'brand';
            } else {
                $brandId = $brandEntry['id'];
                $brandName = $brandEntry['name'];
            }
        }

        // Cross-validate Item Name <-> Item <-> Brand consistency
        if ($itemName !== '' && $categoryId !== null) {
            ImportMessageHelper::validateItemConsistency(
                itemName: $itemName,
                categoryName: $categoryName,
                brandName: $brandName,
                activeCategoryNames: $activeCategoryNames,
                activeBrandNames: $activeBrandNames,
                errors: $errors,
                errorFields: $errorFields,
                categoryFieldLabel: 'Item',
            );
        }

        return [
            'supplier' => $supplier,
            'purchase_order_reference' => $purchaseOrderReference !== '' ? $purchaseOrderReference : null,
            'received_at' => $dateCheck['date'],
            'category_id' => $categoryId,
            'item_name' => $itemName,
            'brand' => $brandName,
            'brand_id' => $brandId,
            'model' => $value('Model') !== '' ? $value('Model') : null,
            'quantity' => $quantity === false ? null : $quantity,
            'purchase_cost' => is_numeric($costText) ? number_format((float) $costText, 2, '.', '') : null,
            'description' => $description !== '' ? $description : null,
        ];
    }

    /** @param array<string, mixed> $data */
    private function fingerprint(array $data): string
    {
        $base = $this->baseFingerprint($data['supplier'], $data['received_at'], $data['item_name']);

        return $data['purchase_order_reference'] !== null
            ? $base.'|invoice:'.$this->fold($data['purchase_order_reference'])
            : $base.'|quantity:'.$data['quantity'].'|cost:'.$data['purchase_cost'];
    }

    private function baseFingerprint(string $supplier, string $date, string $itemName): string
    {
        return implode('|', [$this->fold($supplier), $date, $this->fold($itemName)]);
    }

    private function fold(string $value): string
    {
        return mb_strtolower(trim($value));
    }
}
