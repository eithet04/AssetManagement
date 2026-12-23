<?php

namespace App\Actions\Purchases;

use App\Models\AssetPurchaseRecord;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Supplier;
use App\Support\SpreadsheetReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PurchaseCsvImport
{
    public const HEADERS = [
        'Item Name', 'Item', 'Brand', 'Model', 'Quantity', 'Unit Cost', 'Supplier', 'Purchase Order Reference', 'Received Date', 'Description',
    ];

    public function __construct(private SpreadsheetReader $spreadsheet) {}

    /**
     * @return array{headers: list<string>, rows: list<array{number: int, values: list<string>, data: array<string, mixed>, errors: list<string>, duplicate: bool}>, fileErrors: list<string>}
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

        $exactHeaders = array_map(static fn (mixed $header): string => SpreadsheetReader::exactHeader((string) $header), $headerRow);
        $missingHeaders = array_values(array_diff(self::HEADERS, $exactHeaders));
        $duplicateHeaders = array_values(array_diff_assoc($exactHeaders, array_unique($exactHeaders)));
        $fileErrors = [];
        if ($missingHeaders !== []) {
            $fileErrors[] = 'Missing or wrongly capitalized columns (case-sensitive): '.implode(', ', $missingHeaders).'. Download the Excel template for the exact header row.';
        }
        if ($duplicateHeaders !== []) {
            $fileErrors[] = 'The header row contains duplicate columns.';
        }
        if ($fileErrors !== []) {
            return ['headers' => self::HEADERS, 'rows' => [], 'fileErrors' => $fileErrors];
        }

        $rows = [];
        $activeCategories = Category::query()->where('is_active', true)->get(['id', 'name']);
        $categoriesExact = $activeCategories->mapWithKeys(fn (Category $category): array => [trim($category->name) => $category->id])->all();
        $categoriesLower = $activeCategories->mapWithKeys(fn (Category $category): array => [$this->fold($category->name) => trim($category->name)])->all();

        $activeBrands = Brand::query()->where('is_active', true)->get(['id', 'name', 'normalized_name']);
        $brandsExact = $activeBrands->mapWithKeys(fn (Brand $brand): array => [trim($brand->name) => $brand->id])->all();
        $brandsLower = $activeBrands->mapWithKeys(fn (Brand $brand): array => [$brand->normalized_name => trim($brand->name)])->all();

        $activeSuppliersLower = Supplier::query()->where('is_active', true)->get(['name', 'normalized_name'])
            ->mapWithKeys(fn (Supplier $supplier): array => [$supplier->normalized_name => trim($supplier->name)])->all();
        $inactiveSuppliers = Supplier::query()->where('is_active', false)->pluck('normalized_name')->flip()->all();
        $headerCount = count($exactHeaders);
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
            $data = [];
            if ($extension !== 'xlsx' && count($stringValues) !== $headerCount) {
                $errors[] = 'The row has '.count($stringValues).' columns; the header has '.$headerCount.'. Check the commas and quoted fields.';
            } elseif ($extension === 'xlsx' && count($stringValues) > $headerCount) {
                $errors[] = 'The row contains extra columns beyond the header row.';
            } else {
                $padded = array_pad($stringValues, $headerCount, '');
                $source = array_combine($exactHeaders, $padded);
                $data = $this->validateRow($source, $errors, $categoriesExact, $categoriesLower, $brandsExact, $brandsLower, $activeSuppliersLower, $inactiveSuppliers);
                $stringValues = array_map(fn (string $header): string => $source[$header] ?? '', self::HEADERS);
            }

            $rows[] = ['number' => $rowNumber, 'values' => $stringValues, 'data' => $data, 'errors' => $errors, 'duplicate' => false];
        }

        if ($dataRowCount === 0) {
            $fileErrors[] = 'The uploaded file does not contain any purchase rows.';
        }

        return ['headers' => self::HEADERS, 'rows' => $rows, 'fileErrors' => $fileErrors];
    }

    /**
     * Mark duplicate rows within the file and against existing purchase records.
     *
     * @param  list<array{number: int, values: list<string>, data: array<string, mixed>, errors: list<string>, duplicate: bool}>  $rows
     * @return list<array{number: int, values: list<string>, data: array<string, mixed>, errors: list<string>, duplicate: bool}>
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

                continue;
            }
            $seen[$fingerprint] = true;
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
                    $base = $this->baseFingerprint($master->supplier, $master->received_at->toDateString(), $record->item_name);
                    if ($master->purchase_order_reference) {
                        $existingKeys[$base.'|invoice:'.$this->fold($master->purchase_order_reference)] = true;
                    }
                    $existingKeys[$base.'|quantity:'.$record->quantity.'|cost:'.number_format((float) $record->purchase_cost, 2, '.', '')] = true;
                }
            });

        foreach ($rows as $index => $row) {
            if ($row['errors'] !== [] || $row['duplicate']) {
                continue;
            }
            if (isset($existingKeys[$this->fingerprint($row['data'])])) {
                $rows[$index]['duplicate'] = true;
            }
        }

        return $rows;
    }

    /** @param array<string, string> $source
     * @param  list<string>  $errors
     * @param  array<string, int>  $categoriesExact
     * @param  array<string, string>  $categoriesLower
     * @param  array<string, int>  $brandsExact
     * @param  array<string, string>  $brandsLower
     * @param  array<string, string>  $activeSuppliersLower
     * @param  array<string, int>  $inactiveSuppliers
     * @return array<string, mixed>
     */
    private function validateRow(
        array $source,
        array &$errors,
        array $categoriesExact,
        array $categoriesLower,
        array $brandsExact = [],
        array $brandsLower = [],
        array $activeSuppliersLower = [],
        array $inactiveSuppliers = [],
    ): array {
        $purchaseDate = $source['Received Date'] ?? '';
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $purchaseDate);
            if (! $date || $date->format('Y-m-d') !== $purchaseDate || $date->isAfter(CarbonImmutable::today())) {
                $errors[] = 'Received Date must be a valid date in YYYY-MM-DD format and cannot be in the future.';
                $date = null;
            }
        } catch (\Throwable) {
            $errors[] = 'Received Date must be a valid date in YYYY-MM-DD format.';
            $date = null;
        }

        $itemName = $source['Item Name'] ?? '';
        $supplier = $source['Supplier'] ?? '';
        $categoryName = $source['Item'] ?? '';
        $categoryId = $categoryName === '' ? null : ($categoriesExact[$categoryName] ?? null);
        if ($itemName === '') {
            $errors[] = 'Item Name is required.';
        } elseif (mb_strlen($itemName) > 255) {
            $errors[] = 'Item Name cannot exceed 255 characters.';
        }
        if ($categoryName === '') {
            $errors[] = 'Item is required.';
        } elseif ($categoryId === null) {
            $suggestion = $categoriesLower[$this->fold($categoryName)] ?? null;
            $errors[] = $suggestion
                ? "Item '{$categoryName}' has wrong capitalization (case-sensitive). Use '{$suggestion}'."
                : 'Item must match an active item in Asset Management.';
        }
        if ($supplier === '') {
            $errors[] = 'Supplier is required.';
        } elseif (mb_strlen($supplier) > 255) {
            $errors[] = 'Supplier cannot exceed 255 characters.';
        } else {
            $normalizedSupplier = Supplier::normalize($supplier);
            if (isset($inactiveSuppliers[$normalizedSupplier])) {
                $errors[] = 'Supplier is inactive in Supplier Management.';
            } elseif (isset($activeSuppliersLower[$normalizedSupplier]) && $activeSuppliersLower[$normalizedSupplier] !== $supplier) {
                $errors[] = "Supplier '{$supplier}' has wrong capitalization (case-sensitive). Use '{$activeSuppliersLower[$normalizedSupplier]}'.";
            }
        }
        foreach (['Item Name', 'Supplier', 'Purchase Order Reference', 'Brand', 'Model'] as $field) {
            if (($source[$field] ?? '') !== '' && preg_match('/^[=@]/', $source[$field])) {
                $errors[] = "{$field} cannot start with '=' or '@'.";
            }
        }

        $quantityText = $source['Quantity'] ?? '';
        $quantity = filter_var($quantityText, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($quantity === false) {
            $errors[] = 'Quantity must be a whole number between 1 and 1,000.';
        }

        $costText = $source['Unit Cost'] ?? '';
        if (! preg_match('/^(?:\d{1,10}(?:\.\d{1,2})?|\.\d{1,2})$/', $costText) || (float) $costText > 9999999999.99) {
            $errors[] = 'Unit Cost must be a non-negative amount with up to two decimal places.';
        }

        $purchaseOrderReference = $source['Purchase Order Reference'] ?? '';
        if (mb_strlen($purchaseOrderReference) > 255) {
            $errors[] = 'Purchase Order Reference cannot exceed 255 characters.';
        }
        $description = $source['Description'] ?? '';
        if (mb_strlen($description) > \App\Support\TextLimits::NOTE_MAX) {
            $errors[] = 'Description cannot exceed '.\App\Support\TextLimits::NOTE_MAX.' characters.';
        }
        foreach (['Brand', 'Model'] as $field) {
            if (mb_strlen($source[$field] ?? '') > 255) {
                $errors[] = "{$field} cannot exceed 255 characters.";
            }
        }
        $brandInput = $source['Brand'] ?? '';
        $brandId = null;
        if ($brandInput !== '') {
            $brandId = $brandsExact[$brandInput] ?? null;
            if ($brandId === null) {
                $suggestion = $brandsLower[Brand::normalize($brandInput)] ?? null;
                $errors[] = $suggestion
                    ? "Brand '{$brandInput}' has wrong capitalization (case-sensitive). Use '{$suggestion}'."
                    : 'Brand must match an active brand in Brand Management.';
            }
        }

        return [
            'supplier' => $supplier,
            'purchase_order_reference' => $purchaseOrderReference !== '' ? $purchaseOrderReference : null,
            'received_at' => $date?->toDateString(),
            'category_id' => $categoryId,
            'item_name' => $itemName,
            'brand' => $brandInput !== '' ? $brandInput : null,
            'brand_id' => $brandId,
            'model' => ($source['Model'] ?? '') !== '' ? $source['Model'] : null,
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
