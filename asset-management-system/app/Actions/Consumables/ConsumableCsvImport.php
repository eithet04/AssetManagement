<?php

namespace App\Actions\Consumables;

use App\Models\Brand;
use App\Models\Category;
use App\Models\ConsumableItem;
use App\Models\Location;
use App\Models\Supplier;
use Carbon\CarbonImmutable;

class ConsumableCsvImport
{
    public const HEADERS = [
        'Item Name', 'Item Type', 'Brand', 'Description', 'Unit', 'Minimum Stock',
        'Opening Quantity', 'Unit Cost', 'Storage Location', 'Supplier', 'Purchase Reference', 'Received Date',
    ];

    public function parse(string $path): array
    {
        $stream = fopen($path, 'rb');
        if ($stream === false) return ['rows' => [], 'fileErrors' => ['The file could not be read.']];
        $header = fgetcsv($stream, null, ',', '"', '');
        if (! is_array($header)) {
            fclose($stream);
            return ['rows' => [], 'fileErrors' => ['The CSV is empty.']];
        }
        $headers = array_map(fn ($value) => $this->fold((string) $value), $header);
        $expected = array_map($this->fold(...), self::HEADERS);
        $fileErrors = [];
        if (count($headers) !== count(array_unique($headers))) $fileErrors[] = 'The header row contains duplicate columns.';
        $missing = array_diff($expected, $headers);
        if ($missing) $fileErrors[] = 'Missing columns: '.implode(', ', $missing).'.';
        if ($fileErrors) {
            fclose($stream);
            return ['rows' => [], 'fileErrors' => $fileErrors];
        }

        $categories = Category::query()->where('is_active', true)->get(['id', 'name'])
            ->mapWithKeys(fn ($record) => [$this->fold($record->name) => $record->id])->all();
        $brands = Brand::query()->where('is_active', true)->get(['id', 'name'])
            ->mapWithKeys(fn ($record) => [$this->fold($record->name) => $record->id])->all();
        $locations = Location::query()->where('is_active', true)->get(['id', 'name'])
            ->mapWithKeys(fn ($record) => [$this->fold($record->name) => $record->id])->all();
        $inactiveSuppliers = Supplier::query()->where('is_active', false)->pluck('normalized_name')->flip()->all();
        $existing = ConsumableItem::query()->with('masterItem')->get(['item_id', 'name', 'category_id'])->mapWithKeys(
            fn ($item) => [$item->category_id.'|'.$this->fold($item->name) => true]
        )->all();
        $seen = [];
        $rows = [];
        $number = 1;
        while (($values = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $number++;
            if ($values === [null] || ! collect($values)->contains(fn ($value) => trim((string) $value) !== '')) continue;
            if (count($rows) >= 5000) {
                $fileErrors[] = 'A CSV can contain at most 5,000 non-empty item rows.';
                break;
            }
            $errors = [];
            $data = [];
            $values = array_map(fn ($value) => trim((string) $value), $values);
            if (count($values) !== count($headers)) {
                $errors[] = 'Column count does not match the header. Check commas and quoted text.';
            } else {
                $source = array_combine($headers, $values);
                $data = $this->validateRow($source, $categories, $brands, $locations, $inactiveSuppliers, $errors);
                if ($data['category_id'] !== null && $data['name'] !== '') {
                    $key = $data['category_id'].'|'.$this->fold($data['name']);
                    if (isset($seen[$key])) $errors[] = 'This item appears more than once in the CSV.';
                    if (isset($existing[$key])) $errors[] = 'This item already exists in the selected item type.';
                    $seen[$key] = true;
                }
            }
            $rows[] = ['number' => $number, 'values' => $values, 'data' => $data, 'errors' => $errors];
        }
        fclose($stream);
        if (! $rows && ! $fileErrors) $fileErrors[] = 'The CSV contains no item rows.';
        return ['rows' => $rows, 'fileErrors' => $fileErrors];
    }

    private function validateRow(array $source, array $categories, array $brands, array $locations, array $inactiveSuppliers, array &$errors): array
    {
        $value = fn (string $key): string => trim($source[$this->fold($key)] ?? '');
        $name = preg_replace('/\s+/u', ' ', $value('Item Name'));
        $category = $categories[$this->fold($value('Item Type'))] ?? null;
        $brandName = $value('Brand');
        $brand = $brandName === '' ? null : ($brands[$this->fold($brandName)] ?? null);
        $locationName = $value('Storage Location');
        $location = $locationName === '' ? null : ($locations[$this->fold($locationName)] ?? null);
        $unit = $value('Unit');
        $description = $value('Description');
        $minimum = $value('Minimum Stock');
        $opening = $value('Opening Quantity');
        $cost = $value('Unit Cost');
        $supplier = $value('Supplier');
        $reference = $value('Purchase Reference');
        $date = $value('Received Date');

        if ($name === '' || mb_strlen($name) > 255) $errors[] = 'Item Name is required and must be at most 255 characters.';
        if ($category === null) $errors[] = 'Item Type must match an active Item.';
        if ($brandName !== '' && $brand === null) $errors[] = 'Brand must match an active Brand or be blank.';
        if ($locationName !== '' && $location === null) $errors[] = 'Storage Location must match an active Location or be blank.';
        if ($unit === '' || mb_strlen($unit) > 40) $errors[] = 'Unit is required and must be at most 40 characters.';
        if (mb_strlen($description) > 5000) $errors[] = 'Description is too long.';
        if (! ctype_digit($minimum) || (float) $minimum > 100000000) $errors[] = 'Minimum Stock must be a whole number from 0 to 100,000,000.';
        if (! ctype_digit($opening) || (float) $opening > 100000000) $errors[] = 'Opening Quantity must be a whole number from 0 to 100,000,000.';
        if ($cost !== '' && (! is_numeric($cost) || (float) $cost < 0 || (float) $cost > 9999999999.99 || ! preg_match('/^\d+(?:\.\d{1,2})?$/', $cost))) $errors[] = 'Unit Cost must be a non-negative amount with at most two decimals.';
        if (mb_strlen($supplier) > 255 || mb_strlen($reference) > 255) $errors[] = 'Supplier and Purchase Reference must be at most 255 characters.';
        if ($supplier !== '' && isset($inactiveSuppliers[Supplier::normalize($supplier)])) $errors[] = 'Supplier is inactive in Supplier Management.';
        foreach ([$name => 'Item Name', $unit => 'Unit', $supplier => 'Supplier', $reference => 'Purchase Reference'] as $val => $label) {
            if ($val !== '' && preg_match('/^[=@]/', (string) $val)) $errors[] = "{$label} cannot start with '=' or '@'.";
        }
        if (ctype_digit($opening) && (int) $opening > 0) {
            if ($cost === '') $errors[] = 'Unit Cost is required when Opening Quantity is greater than zero.';
            if ($supplier === '') $errors[] = 'Supplier is required when Opening Quantity is greater than zero.';
            if (! $this->validDate($date)) $errors[] = 'Received Date is required as YYYY-MM-DD and cannot be in the future.';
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
