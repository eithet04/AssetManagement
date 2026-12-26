<?php

namespace App\Actions\Consumables;

use App\Models\Brand;
use App\Models\Category;
use App\Models\ConsumableItem;
use App\Models\Location;
use App\Models\Supplier;
use App\Support\ImportMessageHelper;
use App\Support\SpreadsheetReader;
use App\Support\TextLimits;
use RuntimeException;

class ConsumableCsvImport
{
    public const HEADERS = [
        'Item Name', 'Item Type', 'Brand', 'Description', 'Unit', 'Minimum Stock',
        'Opening Quantity', 'Unit Cost', 'Storage Location', 'Supplier', 'Purchase Reference', 'Received Date',
    ];

    public function __construct(private SpreadsheetReader $spreadsheet) {}

    /**
     * @return array{
     *     rows: list<array{
     *         number: int,
     *         values: list<string>,
     *         data: array<string, mixed>,
     *         errors: list<string>,
     *         error_fields: list<string>,
     *         duplicate: bool,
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
            return ['rows' => [], 'fileErrors' => [$exception->getMessage()]];
        }

        if ($rawRows === []) {
            return ['rows' => [], 'fileErrors' => ['The uploaded file is empty.']];
        }

        $headerEntry = array_shift($rawRows);
        $header = $headerEntry['cells'];
        $headers = array_map(static fn ($value): string => SpreadsheetReader::normalizeHeader((string) $value), $header);
        $expectedHeaders = array_map(static fn (string $h): string => SpreadsheetReader::normalizeHeader($h), self::HEADERS);
        $fileErrors = [];
        if (count($headers) !== count(array_unique($headers))) {
            $fileErrors[] = 'The header row contains duplicate columns.';
        }
        $missingNormalized = array_values(array_diff($expectedHeaders, $headers));
        if ($missingNormalized !== []) {
            $missingLabels = array_values(array_filter(
                self::HEADERS,
                static fn (string $h): bool => in_array(SpreadsheetReader::normalizeHeader($h), $missingNormalized, true),
            ));
            $fileErrors[] = 'Missing required columns: '.implode(', ', $missingLabels).'. Download the Excel template for the expected header row.';
        }
        if ($fileErrors) {
            return ['rows' => [], 'fileErrors' => $fileErrors];
        }

        $categories = Category::query()->where('is_active', true)->get(['id', 'name']);
        $categoriesByLower = $categories
            ->mapWithKeys(fn ($record) => [$this->fold($record->name) => ['id' => $record->id, 'name' => $record->name]])->all();
        $activeCategoryNames = $categories->pluck('name')->values()->all();

        $brands = Brand::query()->where('is_active', true)->get(['id', 'name', 'normalized_name']);
        $brandsByNormalized = $brands
            ->mapWithKeys(fn ($record) => [$record->normalized_name => ['id' => $record->id, 'name' => trim($record->name)]])->all();
        $activeBrandNames = $brands->pluck('name')->values()->all();

        $locations = Location::query()->where('is_active', true)->get(['id', 'name']);
        $locationsByLower = $locations
            ->mapWithKeys(fn ($record) => [$this->fold($record->name) => $record->id])->all();
        $activeLocationNames = $locations->pluck('name')->values()->all();

        $activeSuppliersByNormalized = Supplier::query()->where('is_active', true)->get(['name', 'normalized_name'])
            ->mapWithKeys(fn ($record) => [$record->normalized_name => trim($record->name)])->all();
        $inactiveSuppliers = Supplier::query()->where('is_active', false)->pluck('normalized_name')->flip()->all();

        $existing = ConsumableItem::query()->with('category:id,name')->get(['item_id', 'name', 'category_id'])->mapWithKeys(
            fn ($item) => [$item->category_id.'|'.$this->fold($item->name) => ($item->category?->name ?? 'the selected item type')]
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
            $errorFields = [];
            $isDuplicate = false;
            $hasInvalid = false;
            $data = [];
            $values = array_map(fn ($value) => trim((string) $value), $entry['cells']);
            if ($extension !== 'xlsx' && count($values) !== $headerCount) {
                $errors[] = 'Column count does not match the header row. Check commas and quoted text.';
                $hasInvalid = true;
            } elseif ($extension === 'xlsx' && count($values) > $headerCount) {
                $errors[] = 'Row contains extra columns beyond the header row. Remove extra columns and try again.';
                $hasInvalid = true;
            } else {
                $padded = array_pad($values, $headerCount, '');
                $source = array_combine($headers, $padded);
                $data = $this->validateRow(
                    $source,
                    $categoriesByLower,
                    $activeCategoryNames,
                    $brandsByNormalized,
                    $activeBrandNames,
                    $locationsByLower,
                    $activeLocationNames,
                    $activeSuppliersByNormalized,
                    $inactiveSuppliers,
                    $errors,
                    $errorFields,
                );
                if ($errors !== []) {
                    $hasInvalid = true;
                }
                $values = array_map(fn (string $col) => $source[SpreadsheetReader::normalizeHeader($col)] ?? '', self::HEADERS);
                if ($data['category_id'] !== null && $data['name'] !== '') {
                    $key = $data['category_id'].'|'.$this->fold($data['name']);
                    if (isset($existing[$key])) {
                        $errors[] = "Consumable '{$data['name']}' already exists under {$existing[$key]}. Update its stock on the Consumables page instead.";
                        $errorFields[] = 'name';
                        $isDuplicate = true;
                    } elseif (isset($seen[$key])) {
                        $errors[] = "Consumable '{$data['name']}' duplicates Row {$seen[$key]} in this file. Remove or combine duplicate rows.";
                        $errorFields[] = 'name';
                        $isDuplicate = true;
                    } else {
                        $seen[$key] = $number;
                    }
                }
            }
            $rows[] = [
                'number' => $number,
                'values' => array_pad(array_slice($values, 0, count(self::HEADERS)), count(self::HEADERS), ''),
                'data' => $data,
                'errors' => $errors,
                'error_fields' => array_values(array_unique($errorFields)),
                'duplicate' => $isDuplicate,
                'has_invalid' => $hasInvalid,
            ];
        }

        if (! $rows && ! $fileErrors) {
            $fileErrors[] = 'The uploaded file contains no item rows.';
        }

        return ['rows' => $rows, 'fileErrors' => $fileErrors];
    }

    /**
     * @param  array<string, string>  $source
     * @param  array<string, array{id: int, name: string}>  $categoriesByLower
     * @param  list<string>  $activeCategoryNames
     * @param  array<string, array{id: int, name: string}>  $brandsByNormalized
     * @param  list<string>  $activeBrandNames
     * @param  array<string, int>  $locationsByLower
     * @param  list<string>  $activeLocationNames
     * @param  array<string, string>  $activeSuppliersByNormalized
     * @param  array<string, int>  $inactiveSuppliers
     * @param  list<string>  $errors
     * @param  list<string>  $errorFields
     * @return array<string, mixed>
     */
    private function validateRow(
        array $source,
        array $categoriesByLower,
        array $activeCategoryNames,
        array $brandsByNormalized,
        array $activeBrandNames,
        array $locationsByLower,
        array $activeLocationNames,
        array $activeSuppliersByNormalized,
        array $inactiveSuppliers,
        array &$errors,
        array &$errorFields,
    ): array {
        $value = fn (string $key): string => trim($source[SpreadsheetReader::normalizeHeader($key)] ?? '');
        $name = preg_replace('/\s+/u', ' ', $value('Item Name'));
        $categoryRaw = $value('Item Type');
        $categoryEntry = $categoryRaw === '' ? null : ($categoriesByLower[$this->fold($categoryRaw)] ?? null);
        $category = $categoryEntry['id'] ?? null;
        $brandName = $value('Brand');
        $brandEntry = $brandName === '' ? null : ($brandsByNormalized[Brand::normalize($brandName)] ?? null);
        $brand = $brandEntry['id'] ?? null;
        $locationName = $value('Storage Location');
        $location = $locationName === '' ? null : ($locationsByLower[$this->fold($locationName)] ?? null);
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
            $errorFields[] = 'name';
        }
        if ($categoryRaw === '') {
            $errors[] = 'Item Type is required. Choose an active Item from Items master data.';
            $errorFields[] = 'category';
        } elseif ($category === null) {
            $errors[] = ImportMessageHelper::missingMasterMessage('Item Type', $categoryRaw, 'Items', $activeCategoryNames);
            $errorFields[] = 'category';
        }
        if ($brandName !== '' && $brand === null) {
            $errors[] = ImportMessageHelper::missingMasterMessage('Brand', $brandName, 'Brands', $activeBrandNames);
            $errorFields[] = 'brand';
        }
        if ($locationName !== '' && $location === null) {
            $errors[] = ImportMessageHelper::missingMasterMessage('Storage Location', $locationName, 'Locations', $activeLocationNames);
            $errorFields[] = 'storage_location';
        }
        if ($unit === '' || mb_strlen($unit) > 40) {
            $errors[] = 'Unit is required (e.g. piece, box, pack) and must be at most 40 characters.';
            $errorFields[] = 'unit_of_measure';
        }
        if (mb_strlen($description) > TextLimits::NOTE_MAX) {
            $errors[] = 'Description cannot exceed '.TextLimits::NOTE_MAX.' characters.';
            $errorFields[] = 'description';
        }
        if (! ctype_digit($minimum) || (float) $minimum > 100000000) {
            $errors[] = "Minimum Stock '{$minimum}' is invalid. Enter a whole number from 0 to 100,000,000.";
            $errorFields[] = 'minimum_stock';
        }
        if (! ctype_digit($opening) || (float) $opening > 100000000) {
            $errors[] = "Opening Quantity '{$opening}' is invalid. Enter a whole number from 0 to 100,000,000.";
            $errorFields[] = 'opening_quantity';
        }
        if ($cost !== '' && (! is_numeric($cost) || (float) $cost <= 0 || (float) $cost > 9999999999.99 || ! preg_match('/^\d+(?:\.\d{1,2})?$/', $cost))) {
            $errors[] = "Unit Cost '{$cost}' is invalid. Enter an amount greater than 0 with up to 2 decimals (e.g. 8.50).";
            $errorFields[] = 'unit_cost';
        }
        if (mb_strlen($supplier) > 255) {
            $errors[] = 'Supplier cannot exceed 255 characters.';
            $errorFields[] = 'supplier';
        }
        if (mb_strlen($reference) > 255) {
            $errors[] = 'Purchase Reference cannot exceed 255 characters.';
            $errorFields[] = 'reference';
        }
        if ($supplier !== '') {
            $normalizedSupplier = Supplier::normalize($supplier);
            if (isset($inactiveSuppliers[$normalizedSupplier])) {
                $errors[] = "Supplier '{$supplier}' is inactive in Supplier Management. Reactivate it or choose an active supplier.";
                $errorFields[] = 'supplier';
            } elseif (isset($activeSuppliersByNormalized[$normalizedSupplier])) {
                $supplier = $activeSuppliersByNormalized[$normalizedSupplier];
            }
        }
        foreach ([['val' => $name, 'label' => 'Item Name', 'field' => 'name'], ['val' => $unit, 'label' => 'Unit', 'field' => 'unit_of_measure'], ['val' => $supplier, 'label' => 'Supplier', 'field' => 'supplier'], ['val' => $reference, 'label' => 'Purchase Reference', 'field' => 'reference']] as $check) {
            if ($check['val'] !== '' && preg_match('/^[=@]/', (string) $check['val'])) {
                $errors[] = "{$check['label']} cannot start with '=' or '@'.";
                $errorFields[] = $check['field'];
            }
        }

        $hasOpeningStock = ctype_digit($opening) && (int) $opening > 0;
        $dateCheck = ImportMessageHelper::validateDate($date, 'Received Date', $hasOpeningStock);
        if ($hasOpeningStock) {
            if ($cost === '') {
                $errors[] = 'Unit Cost is required when Opening Quantity is greater than 0.';
                $errorFields[] = 'unit_cost';
            }
            if ($supplier === '') {
                $errors[] = 'Supplier is required when Opening Quantity is greater than 0.';
                $errorFields[] = 'supplier';
            }
            if ($dateCheck['error'] !== null) {
                $errors[] = $dateCheck['error'];
                $errorFields[] = 'received_at';
            }
        } elseif ($date !== '' && $dateCheck['error'] !== null) {
            $errors[] = $dateCheck['error'];
            $errorFields[] = 'received_at';
        }

        // Cross-validate Item Name <-> Item Type <-> Brand consistency
        if ($name !== '' && $category !== null) {
            ImportMessageHelper::validateItemConsistency(
                itemName: $name,
                categoryName: $categoryEntry['name'] ?? $categoryRaw,
                brandName: $brandEntry['name'] ?? null,
                activeCategoryNames: $activeCategoryNames,
                activeBrandNames: $activeBrandNames,
                errors: $errors,
                errorFields: $errorFields,
                categoryFieldLabel: 'Item Type',
            );
        }

        return [
            'name' => $name, 'category_id' => $category, 'brand_id' => $brand,
            'description' => $description ?: null, 'unit_of_measure' => $unit,
            'minimum_stock' => $minimum, 'opening_quantity' => $opening,
            'unit_cost' => $cost === '' ? null : $cost, 'storage_location_id' => $location,
            'supplier' => $supplier, 'reference' => $reference ?: null, 'received_at' => $dateCheck['date'],
        ];
    }

    private function fold(string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', preg_replace('/^\xEF\xBB\xBF/', '', $value))));
    }
}
