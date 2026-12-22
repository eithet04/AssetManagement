<?php

namespace App\Actions\Purchases;

use App\Models\AssetPurchaseRecord;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Supplier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class PurchaseCsvImport
{
    private const HEADERS = [
        'item name', 'item', 'brand', 'model', 'quantity', 'unit cost', 'supplier', 'purchase order reference', 'received date', 'description',
    ];

    /**
     * @return array{headers: list<string>, rows: list<array{number: int, values: list<string>, data: array<string, mixed>, errors: list<string>, duplicate: bool}>, fileErrors: list<string>}
     */
    public function parse(string $path): array
    {
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            return ['headers' => self::HEADERS, 'rows' => [], 'fileErrors' => ['The uploaded CSV could not be read. Upload it again.']];
        }

        $headerRow = fgetcsv($stream, null, ',', '"', '');
        if (! is_array($headerRow)) {
            fclose($stream);

            return ['headers' => self::HEADERS, 'rows' => [], 'fileErrors' => ['The CSV file is empty or has no header row.']];
        }

        $normalizedHeaders = array_map(fn (mixed $header): string => $this->normalizeHeader((string) $header), $headerRow);
        $missingHeaders = array_values(array_diff(self::HEADERS, $normalizedHeaders));
        $duplicateHeaders = array_values(array_diff_assoc($normalizedHeaders, array_unique($normalizedHeaders)));
        $fileErrors = [];
        if ($missingHeaders !== []) {
            $fileErrors[] = 'Missing columns: '.implode(', ', $missingHeaders).'. Download the sample template for the required header row.';
        }
        if ($duplicateHeaders !== []) {
            $fileErrors[] = 'The header row contains duplicate columns.';
        }

        $rows = [];
        $categoryIds = Category::query()->where('is_active', true)->get(['id', 'name'])
            ->mapWithKeys(fn (Category $category): array => [$this->fold($category->name) => $category->id])->all();
        $activeBrandIds = Brand::query()->where('is_active', true)->get(['id', 'normalized_name'])
            ->pluck('id', 'normalized_name')->all();
        $inactiveSuppliers = Supplier::query()->where('is_active', false)->pluck('normalized_name')->flip()->all();
        $rowNumber = 1;
        $dataRowCount = 0;
        while (($values = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $rowNumber++;
            if ($values === [null] || count(array_filter($values, fn (mixed $value): bool => trim((string) $value) !== '')) === 0) {
                continue;
            }
            $dataRowCount++;
            if ($dataRowCount > 5000) {
                $fileErrors[] = 'CSV files may contain at most 5,000 non-empty purchase rows.';
                break;
            }

            $stringValues = array_map(fn (mixed $value): string => trim((string) $value), $values);
            $errors = [];
            $data = [];
            if (count($values) !== count($normalizedHeaders)) {
                $errors[] = 'The row has '.count($values).' columns; the header has '.count($normalizedHeaders).'. Check the commas and quoted fields.';
            } else {
                $source = array_combine($normalizedHeaders, $stringValues);
                $data = $this->validateRow($source, $errors, $categoryIds, $activeBrandIds, $inactiveSuppliers);
                $stringValues = array_map(fn (string $header): string => $source[$header] ?? '', self::HEADERS);
            }

            $rows[] = ['number' => $rowNumber, 'values' => $stringValues, 'data' => $data, 'errors' => $errors, 'duplicate' => false];
        }

        fclose($stream);

        if ($dataRowCount === 0) {
            $fileErrors[] = 'The CSV file does not contain any purchase rows.';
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
     * @return array<string, mixed>
     */
    private function validateRow(array $source, array &$errors, array $categoryIds, array $activeBrandIds = [], array $inactiveSuppliers = []): array
    {
        $purchaseDate = $source['received date'] ?? '';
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

        $itemName = $source['item name'] ?? '';
        $supplier = $source['supplier'] ?? '';
        $categoryName = $source['item'] ?? '';
        $categoryId = $categoryIds[$this->fold($categoryName)] ?? null;
        if ($itemName === '') {
            $errors[] = 'Item Name is required.';
        } elseif (mb_strlen($itemName) > 255) {
            $errors[] = 'Item Name cannot exceed 255 characters.';
        }
        if ($categoryName === '') {
            $errors[] = 'Item is required.';
        } elseif ($categoryId === null) {
            $errors[] = 'Item must match an active item in Asset Management.';
        }
        if ($supplier === '') {
            $errors[] = 'Supplier is required.';
        } elseif (mb_strlen($supplier) > 255) {
            $errors[] = 'Supplier cannot exceed 255 characters.';
        } elseif (isset($inactiveSuppliers[Supplier::normalize($supplier)])) {
            $errors[] = 'Supplier is inactive in Supplier Management.';
        }
        foreach (['item name' => 'Item Name', 'supplier' => 'Supplier', 'purchase order reference' => 'Purchase Order Reference', 'brand' => 'Brand', 'model' => 'Model'] as $field => $label) {
            if (($source[$field] ?? '') !== '' && preg_match('/^[=@]/', $source[$field])) {
                $errors[] = "{$label} cannot start with '=' or '@'.";
            }
        }

        $quantityText = $source['quantity'] ?? '';
        $quantity = filter_var($quantityText, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($quantity === false) {
            $errors[] = 'Quantity must be a whole number between 1 and 1,000.';
        }

        $costText = $source['unit cost'] ?? '';
        if (! preg_match('/^(?:\d{1,10}(?:\.\d{1,2})?|\.\d{1,2})$/', $costText) || (float) $costText > 9999999999.99) {
            $errors[] = 'Unit Cost must be a non-negative amount with up to two decimal places.';
        }

        $purchaseOrderReference = $source['purchase order reference'] ?? '';
        if (mb_strlen($purchaseOrderReference) > 255) {
            $errors[] = 'Purchase Order Reference cannot exceed 255 characters.';
        }
        $description = $source['description'] ?? '';
        if (mb_strlen($description) > 5000) {
            $errors[] = 'Description cannot exceed 5,000 characters.';
        }
        foreach (['brand' => 'Brand', 'model' => 'Model'] as $field => $label) {
            if (mb_strlen($source[$field] ?? '') > 255) {
                $errors[] = "{$label} cannot exceed 255 characters.";
            }
        }
        $brandInput = $source['brand'] ?? '';
        $brandId = null;
        if ($brandInput !== '') {
            $brandId = $activeBrandIds[Brand::normalize($brandInput)] ?? null;
            if ($brandId === null) {
                $errors[] = 'Brand must match an active brand in Brand Management.';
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
            'model' => ($source['model'] ?? '') !== '' ? $source['model'] : null,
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

    private function normalizeHeader(string $value): string
    {
        $value = preg_replace('/^\xEF\xBB\xBF/', '', $value) ?? $value;

        return mb_strtolower(preg_replace('/\s+/', ' ', trim($value)) ?? trim($value));
    }
}
