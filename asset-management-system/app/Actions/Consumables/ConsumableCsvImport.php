<?php

namespace App\Actions\Consumables;

use App\Models\Brand;
use App\Models\Category;
use App\Models\ConsumableItem;
use App\Models\Location;
use App\Models\Supplier;
use App\Support\SpreadsheetReader;
use Carbon\CarbonImmutable;
use RuntimeException;

class ConsumableCsvImport
{
    public const HEADERS = [
        'Item Name', 'Item Type', 'Brand', 'Description', 'Unit', 'Minimum Stock',
        'Opening Quantity', 'Unit Cost', 'Storage Location', 'Supplier', 'Purchase Reference', 'Received Date',
    ];

    public function __construct(private SpreadsheetReader $spreadsheet) {}

    public function parse(string $path): array
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION) ?: 'csv');

        try {
            $rawRows = $this->spreadsheet->read($path, $extension);
        } catch (RuntimeException $exception) {
            return ['rows' => [], 'fileErrors' => [$exception->getMessage()]];
        }

        if ($rawRows === []) {
            return ['rows' => [], 'fileErrors' => ['The uploaded file is empty.']];
        }

        $headerEntry = array_shift($rawRows);
        $header = $headerEntry['cells'];
        $headers = array_map(static fn ($value): string => SpreadsheetReader::exactHeader((string) $value), $header);
        $fileErrors = [];
        if (count($headers) !== count(array_unique($headers))) {
            $fileErrors[] = 'The header row contains duplicate columns.';
        }
        $missing = array_values(array_diff(self::HEADERS, $headers));
        if ($missing !== []) {
            $fileErrors[] = 'Missing or wrongly capitalized columns (case-sensitive): '.implode(', ', $missing).'. Download the Excel template for the exact header row.';
        }
        if ($fileErrors) {
            return ['rows' => [], 'fileErrors' => $fileErrors];
        }

        $activeCategories = Category::query()->where('is_active', true)->get(['id', 'name']);
        $categoriesExact = $activeCategories->mapWithKeys(fn ($record) => [trim($record->name) => $record->id])->all();
        $categoriesLower = $activeCategories->mapWithKeys(fn ($record) => [$this->fold($record->name) => trim($record->name)])->all();

        $activeBrands = Brand::query()->where('is_active', true)->get(['id', 'name', 'normalized_name']);
        $brandsExact = $activeBrands->mapWithKeys(fn ($record) => [trim($record->name) => $record->id])->all();
        $brandsLower = $activeBrands->mapWithKeys(fn ($record) => [$record->normalized_name => trim($record->name)])->all();

        $activeLocations = Location::query()->where('is_active', true)->get(['id', 'name']);
        $locationsExact = $activeLocations->mapWithKeys(fn ($record) => [trim($record->name) => $record->id])->all();
        $locationsLower = $activeLocations->mapWithKeys(fn ($record) => [$this->fold($record->name) => trim($record->name)])->all();

        $activeSuppliersLower = Supplier::query()->where('is_active', true)->get(['name', 'normalized_name'])
            ->mapWithKeys(fn ($record) => [$record->normalized_name => trim($record->name)])->all();
        $inactiveSuppliers = Supplier::query()->where('is_active', false)->pluck('normalized_name')->flip()->all();
        $existing = ConsumableItem::query()->with('masterItem')->get(['item_id', 'name', 'category_id'])->mapWithKeys(
            fn ($item) => [$item->category_id.'|'.$this->fold($item->name) => true]
        )->all();
        $seen = [];
        $rows = [];
        $headerCount = count($headers);

        foreach ($rawRows as $entry) {
            $number = $entry['row'];
            if (count($rows) >= 5000) {
                $fileErrors[] = 'Import files can contain at most 5,000 non-empty item rows.';
                break;
            }
            $errors = [];
            $data = [];
            $values = array_map(fn ($value) => trim((string) $value), $entry['cells']);
            if ($extension !== 'xlsx' && count($values) !== $headerCount) {
                $errors[] = 'Column count does not match the header. Check commas and quoted text.';
            } elseif ($extension === 'xlsx' && count($values) > $headerCount) {
                $errors[] = 'The row contains extra columns beyond the header row.';
            } else {
                $padded = array_pad($values, $headerCount, '');
                $source = array_combine($headers, $padded);
                $data = $this->validateRow(
                    $source,
                    $categoriesExact,
                    $categoriesLower,
                    $brandsExact,
                    $brandsLower,
                    $locationsExact,
                    $locationsLower,
                    $activeSuppliersLower,
                    $inactiveSuppliers,
                    $errors,
                );
                $values = array_map(fn (string $col) => $source[$col] ?? '', self::HEADERS);
                if ($data['category_id'] !== null && $data['name'] !== '') {
                    $key = $data['category_id'].'|'.$this->fold($data['name']);
                    if (isset($seen[$key])) {
                        $errors[] = 'This item appears more than once in the file.';
                    }
                    if (isset($existing[$key])) {
                        $errors[] = 'This item already exists in the selected item type.';
                    }
                    $seen[$key] = true;
                }
            }
            $rows[] = ['number' => $number, 'values' => $values, 'data' => $data, 'errors' => $errors];
        }

        if (! $rows && ! $fileErrors) {
            $fileErrors[] = 'The uploaded file contains no item rows.';
        }

        return ['rows' => $rows, 'fileErrors' => $fileErrors];
    }

    private function validateRow(
        array $source,
        array $categoriesExact,
        array $categoriesLower,
        array $brandsExact,
        array $brandsLower,
        array $locationsExact,
        array $locationsLower,
        array $activeSuppliersLower,
        array $inactiveSuppliers,
        array &$errors,
    ): array {
        $value = fn (string $key): string => trim($source[$key] ?? '');
        $name = preg_replace('/\s+/u', ' ', $value('Item Name'));
        $categoryRaw = $value('Item Type');
        $category = $categoryRaw === '' ? null : ($categoriesExact[$categoryRaw] ?? null);
        $brandName = $value('Brand');
        $brand = $brandName === '' ? null : ($brandsExact[$brandName] ?? null);
        $locationName = $value('Storage Location');
        $location = $locationName === '' ? null : ($locationsExact[$locationName] ?? null);
        $unit = $value('Unit');
        $description = $value('Description');
        $minimum = $value('Minimum Stock');
        $opening = $value('Opening Quantity');
        $cost = $value('Unit Cost');
        $supplier = $value('Supplier');
        $reference = $value('Purchase Reference');
        $date = $value('Received Date');

        if ($name === '' || mb_strlen($name) > 255) {
            $errors[] = 'Item Name is required and must be at most 255 characters.';
        }
        if ($categoryRaw === '') {
            $errors[] = 'Item Type is required.';
        } elseif ($category === null) {
            $suggestion = $categoriesLower[$this->fold($categoryRaw)] ?? null;
            $errors[] = $suggestion
                ? "Item Type '{$categoryRaw}' has wrong capitalization (case-sensitive). Use '{$suggestion}'."
                : 'Item Type must match an active Item.';
        }
        if ($brandName !== '' && $brand === null) {
            $suggestion = $brandsLower[Brand::normalize($brandName)] ?? null;
            $errors[] = $suggestion
                ? "Brand '{$brandName}' has wrong capitalization (case-sensitive). Use '{$suggestion}'."
                : 'Brand must match an active Brand or be blank.';
        }
        if ($locationName !== '' && $location === null) {
            $suggestion = $locationsLower[$this->fold($locationName)] ?? null;
            $errors[] = $suggestion
                ? "Storage Location '{$locationName}' has wrong capitalization (case-sensitive). Use '{$suggestion}'."
                : 'Storage Location must match an active Location or be blank.';
        }
        if ($unit === '' || mb_strlen($unit) > 40) {
            $errors[] = 'Unit is required and must be at most 40 characters.';
        }
        if (mb_strlen($description) > \App\Support\TextLimits::NOTE_MAX) {
            $errors[] = 'Description cannot exceed '.\App\Support\TextLimits::NOTE_MAX.' characters.';
        }
        if (! ctype_digit($minimum) || (float) $minimum > 100000000) {
            $errors[] = 'Minimum Stock must be a whole number from 0 to 100,000,000.';
        }
        if (! ctype_digit($opening) || (float) $opening > 100000000) {
            $errors[] = 'Opening Quantity must be a whole number from 0 to 100,000,000.';
        }
        if ($cost !== '' && (! is_numeric($cost) || (float) $cost < 0 || (float) $cost > 9999999999.99 || ! preg_match('/^\d+(?:\.\d{1,2})?$/', $cost))) {
            $errors[] = 'Unit Cost must be a non-negative amount with at most two decimals.';
        }
        if (mb_strlen($supplier) > 255 || mb_strlen($reference) > 255) {
            $errors[] = 'Supplier and Purchase Reference must be at most 255 characters.';
        }
        if ($supplier !== '') {
            $normalizedSupplier = Supplier::normalize($supplier);
            if (isset($inactiveSuppliers[$normalizedSupplier])) {
                $errors[] = 'Supplier is inactive in Supplier Management.';
            } elseif (isset($activeSuppliersLower[$normalizedSupplier]) && $activeSuppliersLower[$normalizedSupplier] !== $supplier) {
                $errors[] = "Supplier '{$supplier}' has wrong capitalization (case-sensitive). Use '{$activeSuppliersLower[$normalizedSupplier]}'.";
            }
        }
        foreach ([$name => 'Item Name', $unit => 'Unit', $supplier => 'Supplier', $reference => 'Purchase Reference'] as $val => $label) {
            if ($val !== '' && preg_match('/^[=@]/', (string) $val)) {
                $errors[] = "{$label} cannot start with '=' or '@'.";
            }
        }
        if (ctype_digit($opening) && (int) $opening > 0) {
            if ($cost === '') {
                $errors[] = 'Unit Cost is required when Opening Quantity is greater than zero.';
            }
            if ($supplier === '') {
                $errors[] = 'Supplier is required when Opening Quantity is greater than zero.';
            }
            if (! $this->validDate($date)) {
                $errors[] = 'Received Date is required as YYYY-MM-DD and cannot be in the future.';
            }
        } elseif ($date !== '' && ! $this->validDate($date)) {
            $errors[] = 'Received Date must be YYYY-MM-DD and cannot be in the future.';
        }

        return [
            'name' => $name, 'category_id' => $category, 'brand_id' => $brand,
            'description' => $description ?: null, 'unit_of_measure' => $unit,
            'minimum_stock' => $minimum, 'opening_quantity' => $opening,
            'unit_cost' => $cost === '' ? null : $cost, 'storage_location_id' => $location,
            'supplier' => $supplier, 'reference' => $reference ?: null, 'received_at' => $date ?: null,
        ];
    }

    private function validDate(string $value): bool
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return false;
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);
            return $date && $date->format('Y-m-d') === $value && $date->lte(today());
        } catch (\Throwable) {
            return false;
        }
    }

    private function fold(string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', preg_replace('/^\xEF\xBB\xBF/', '', $value))));
    }
}
