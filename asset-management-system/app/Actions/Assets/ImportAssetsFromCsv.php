<?php

namespace App\Actions\Assets;

use App\Models\Asset;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Location;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ImportAssetsFromCsv
{
    private const MAX_ROWS = 5000;

    public function __construct(private RegisterAsset $registerAsset) {}

    public function handle(UploadedFile $file, int $userId): int
    {
        $stream = fopen($file->getPathname(), 'rb');

        if ($stream === false) {
            $this->fail(['The CSV file could not be read.']);
        }

        $rows = [];
        $errors = [];

        try {
            $headers = fgetcsv($stream, null, ',', '"', '');

            if ($headers === false) {
                $this->fail(['The CSV file must include a header row.']);
            }

            $headers[0] = ltrim((string) ($headers[0] ?? ''), "\xEF\xBB\xBF");
            $headerNames = array_map(
                static fn ($header): string => mb_strtolower(trim((string) $header)),
                $headers,
            );
            $expectedColumns = [
                'asset' => 'name',
                'asset code' => 'asset_code',
                'item' => 'category',
                'serial number' => 'serial_number',
                'location' => 'location',
                'purchase date' => 'purchase_date',
                'purchase cost' => 'purchase_cost',
                'condition' => 'condition',
                'status' => 'status',
            ];
            $optionalColumns = [
                'brand' => 'brand',
                'model' => 'model',
            ];
            $knownColumns = [...$expectedColumns, ...$optionalColumns];

            if (
                array_diff(array_keys($expectedColumns), $headerNames) !== []
                || array_diff($headerNames, array_keys($knownColumns)) !== []
                || count(array_unique($headerNames)) !== count($headerNames)
            ) {
                $this->fail([
                    'CSV headers must be Asset, Asset code, Item, Serial number, Location, Purchase Date, Purchase Cost, Condition, and Status. Brand and Model columns are optional.',
                ]);
            }

            $columnIndexes = [];

            foreach ($knownColumns as $header => $field) {
                $columnIndex = array_search($header, $headerNames, true);

                if ($columnIndex !== false) {
                    $columnIndexes[$field] = $columnIndex;
                }
            }

            $lineNumber = 1;

            while (($csvRow = fgetcsv($stream, null, ',', '"', '')) !== false) {
                $lineNumber++;

                if (array_filter($csvRow, static fn ($value): bool => trim((string) $value) !== '') === []) {
                    continue;
                }

                if (count($csvRow) !== count($headers)) {
                    $errors[] = "Row {$lineNumber} must contain exactly ".count($headers).' columns, the same as the header row.';

                    continue;
                }

                if (count($rows) === self::MAX_ROWS) {
                    $errors[] = 'CSV files may contain no more than 5,000 asset rows.';

                    break;
                }

                $data = [];

                foreach ($columnIndexes as $field => $columnIndex) {
                    $value = trim((string) ($csvRow[$columnIndex] ?? ''));

                    if ($field === 'condition' && $value !== '') {
                        $value = preg_replace('/[\s-]+/u', '_', mb_strtolower($value)) ?? $value;
                    }

                    $data[$field] = $value === '' ? null : $value;
                }

                $rows[] = ['line' => $lineNumber, 'data' => $data];
            }
        } finally {
            fclose($stream);
        }

        if ($errors !== []) {
            $this->fail($errors);
        }

        if ($rows === []) {
            $this->fail(['The CSV file must contain at least one asset row.']);
        }

        foreach ($rows as $row) {
            $validator = Validator::make($row['data'], [
                'name' => ['required', 'string', 'max:255'],
                'asset_code' => ['required', 'string', 'max:255'],
                'category' => ['required', 'string', 'max:255'],
                'serial_number' => ['nullable', 'string', 'max:255'],
                'location' => ['nullable', 'string', 'max:255'],
                'purchase_date' => ['nullable', 'date', 'before_or_equal:today'],
                'purchase_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99', 'regex:/^\d{1,10}(?:\.\d{1,2})?$/'],
                'condition' => ['required', Rule::in(Asset::CONDITIONS)],
                'status' => ['required', 'string', 'max:255'],
                'brand' => ['nullable', 'string', 'max:255'],
                'model' => ['nullable', 'string', 'max:255'],
            ], [], [
                'name' => 'Asset',
                'asset_code' => 'Asset code',
                'category' => 'Item',
                'serial_number' => 'Serial number',
                'location' => 'Location',
                'purchase_date' => 'Purchase date',
                'purchase_cost' => 'Purchase cost',
                'condition' => 'Condition',
                'status' => 'Status',
                'brand' => 'Brand',
                'model' => 'Model',
            ]);

            foreach ($validator->errors()->all() as $message) {
                $errors[] = "Row {$row['line']}: {$message}";
            }
        }

        if ($errors !== []) {
            $this->fail($errors);
        }

        $categoriesByName = Category::query()
            ->where('is_active', true)
            ->get(['id', 'name'])
            ->keyBy(static fn (Category $category): string => mb_strtolower($category->name));
        $locationsByName = Location::query()
            ->where('is_active', true)
            ->get(['id', 'name'])
            ->groupBy(static fn (Location $location): string => mb_strtolower($location->name));
        $inactiveBrands = Brand::query()
            ->where('is_active', false)
            ->pluck('normalized_name')
            ->flip()
            ->all();
        $seenAssetCodes = [];
        $seenSerialNumbers = [];
        $assetCodes = [];
        $serialNumbers = [];

        foreach ($rows as &$row) {
            $data = $row['data'];
            foreach (['name' => 'Asset', 'asset_code' => 'Asset code', 'serial_number' => 'Serial number', 'brand' => 'Brand', 'model' => 'Model'] as $field => $label) {
                if (($data[$field] ?? null) !== null && preg_match('/^[=@]/', (string) $data[$field])) {
                    $errors[] = "Row {$row['line']}: {$label} cannot start with '=' or '@'.";
                }
            }
            if (($data['brand'] ?? null) !== null && isset($inactiveBrands[Brand::normalize($data['brand'])])) {
                $errors[] = "Row {$row['line']}: Brand '{$data['brand']}' is inactive.";
            }
            $data['status'] = preg_replace('/[\s-]+/u', '_', mb_strtolower($data['status'])) ?? $data['status'];

            if (! in_array($data['status'], ['available', 'disposed'], true)) {
                $errors[] = $data['status'] === 'assigned'
                    ? "Row {$row['line']}: Assigned assets must be registered through the assignment workflow."
                    : "Row {$row['line']}: Status must be Available or Disposed. Under maintenance is a condition.";
            }

            $category = $categoriesByName->get(mb_strtolower($data['category']));

            if ($category === null) {
                $errors[] = "Row {$row['line']}: Item '{$data['category']}' was not found or is inactive.";
            } else {
                $row['category_id'] = $category->id;
            }

            $locationId = null;

            if ($data['location'] !== null) {
                $locations = $locationsByName->get(mb_strtolower($data['location']));

                if ($locations === null || $locations->count() !== 1) {
                    $errors[] = "Row {$row['line']}: Location '{$data['location']}' was not found, is inactive, or is ambiguous.";
                } else {
                    $locationId = $locations->first()->id;
                }
            }

            $row['location_id'] = $locationId;
            $data['purchase_date'] = $data['purchase_date'] === null
                ? null
                : Carbon::parse($data['purchase_date'])->toDateString();

            $assetCode = $data['asset_code'];
            $assetCodeKey = mb_strtolower($assetCode);
            $assetCodes[] = $assetCode;

            if (isset($seenAssetCodes[$assetCodeKey])) {
                $errors[] = "Row {$row['line']}: Asset code '{$assetCode}' appears more than once in the CSV.";
            }

            $seenAssetCodes[$assetCodeKey] = true;

            if ($data['serial_number'] !== null) {
                $serialNumber = $data['serial_number'];
                $serialKey = mb_strtolower($serialNumber);
                $serialNumbers[] = $serialNumber;

                if (isset($seenSerialNumbers[$serialKey])) {
                    $errors[] = "Row {$row['line']}: Serial number '{$serialNumber}' appears more than once in the CSV.";
                }

                $seenSerialNumbers[$serialKey] = true;
            }

            $row['data'] = $data;
        }
        unset($row);

        $existingAssetCodes = array_fill_keys(
            Asset::query()->whereIn('asset_code', $assetCodes)->pluck('asset_code')->all(),
            true,
        );
        $existingSerialNumbers = array_fill_keys(
            Asset::query()->whereIn('serial_number', $serialNumbers)->pluck('serial_number')->all(),
            true,
        );

        foreach ($rows as $row) {
            $assetCode = $row['data']['asset_code'];

            if (isset($existingAssetCodes[$assetCode])) {
                $errors[] = "Row {$row['line']}: Asset code '{$assetCode}' already exists.";
            }

            $serialNumber = $row['data']['serial_number'];

            if ($serialNumber !== null && isset($existingSerialNumbers[$serialNumber])) {
                $errors[] = "Row {$row['line']}: Serial number '{$serialNumber}' already exists.";
            }
        }

        if ($errors !== []) {
            $this->fail($errors);
        }

        DB::transaction(function () use ($rows, $userId): void {
            foreach ($rows as $row) {
                $this->registerAsset->handle([
                    'asset_code' => $row['data']['asset_code'],
                    'name' => $row['data']['name'],
                    'category_id' => $row['category_id'],
                    'location_id' => $row['location_id'],
                    'serial_number' => $row['data']['serial_number'],
                    'purchase_date' => $row['data']['purchase_date'],
                    'purchase_cost' => $row['data']['purchase_cost'],
                    'condition' => $row['data']['condition'],
                    'status' => $row['data']['status'],
                    'brand' => $row['data']['brand'] ?? null,
                    'brand_id' => filled($row['data']['brand'] ?? null)
                        ? Brand::query()->firstOrCreate(
                            ['normalized_name' => Brand::normalize($row['data']['brand'])],
                            ['name' => trim(preg_replace('/\s+/u', ' ', $row['data']['brand'])), 'is_active' => true]
                        )->id : null,
                    'model' => $row['data']['model'] ?? null,
                ], $userId);
            }
        });

        return count($rows);
    }

    /**
     * @param  list<string>  $messages
     */
    private function fail(array $messages): never
    {
        if (count($messages) > 50) {
            $messages = [...array_slice($messages, 0, 50), 'Only the first 50 CSV errors are shown.'];
        }

        throw ValidationException::withMessages([
            'csv_file' => $messages,
        ])->errorBag('import');
    }
}
