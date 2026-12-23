<?php

namespace App\Actions\Assets;

use App\Models\Asset;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Location;
use App\Support\SpreadsheetReader;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ImportAssetsFromCsv
{
    private const MAX_ROWS = 5000;

    public function __construct(
        private RegisterAsset $registerAsset,
        private SpreadsheetReader $spreadsheet,
    ) {}

    public function handle(UploadedFile $file, int $userId): int
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: 'csv');

        try {
            $rawRows = $this->spreadsheet->read($file->getPathname(), $extension);
        } catch (RuntimeException $exception) {
            $this->fail([$exception->getMessage()]);
        }

        if ($rawRows === []) {
            $this->fail(['The import file must include a header row and at least one asset row.']);
        }

        $headerEntry = array_shift($rawRows);
        $headers = $headerEntry['cells'];
        $headerNames = array_map(
            static fn (string $header): string => SpreadsheetReader::exactHeader($header),
            $headers,
        );
        $expectedColumns = [
            'Asset' => 'name',
            'Asset code' => 'asset_code',
            'Item' => 'category',
            'Serial number' => 'serial_number',
            'Location' => 'location',
            'Purchase Date' => 'purchase_date',
            'Purchase Cost' => 'purchase_cost',
            'Condition' => 'condition',
            'Status' => 'status',
        ];
        $optionalColumns = [
            'Brand' => 'brand',
            'Model' => 'model',
        ];
        $knownColumns = [...$expectedColumns, ...$optionalColumns];

        if (
            array_diff(array_keys($expectedColumns), $headerNames) !== []
            || array_diff($headerNames, array_keys($knownColumns)) !== []
            || count(array_unique($headerNames)) !== count($headerNames)
        ) {
            $this->fail([
                'Headers must match exact capitalization (case-sensitive): Asset, Asset code, Item, Serial number, Location, Purchase Date, Purchase Cost, Condition, and Status. Brand and Model are optional.',
            ]);
        }

        $columnIndexes = [];
        foreach ($knownColumns as $header => $field) {
            $columnIndex = array_search($header, $headerNames, true);
            if ($columnIndex !== false) {
                $columnIndexes[$field] = $columnIndex;
            }
        }

        $rows = [];
        $errors = [];
        $headerCount = count($headers);

        foreach ($rawRows as $entry) {
            $lineNumber = $entry['row'];
            $cells = $entry['cells'];

            if ($extension !== 'xlsx' && count($cells) !== $headerCount) {
                $errors[] = "Row {$lineNumber} must contain exactly {$headerCount} columns, the same as the header row.";

                continue;
            }
            if ($extension === 'xlsx' && count($cells) > $headerCount) {
                $errors[] = "Row {$lineNumber} contains extra columns beyond the header row.";

                continue;
            }

            if (count($rows) === self::MAX_ROWS) {
                $errors[] = 'Import files may contain no more than 5,000 asset rows.';

                break;
            }

            $data = [];
            foreach ($columnIndexes as $field => $columnIndex) {
                $value = trim((string) ($cells[$columnIndex] ?? ''));
                $data[$field] = $value === '' ? null : $value;
            }

            $rows[] = ['line' => $lineNumber, 'data' => $data];
        }

        if ($errors !== []) {
            $this->fail($errors);
        }

        if ($rows === []) {
            $this->fail(['The import file must contain at least one asset row.']);
        }

        $conditionMap = [
            'Good' => 'good',
            'Fair' => 'fair',
            'Damaged' => 'damaged',
            'Under maintenance' => 'under_maintenance',
        ];
        $conditionLower = [
            'good' => 'Good',
            'fair' => 'Fair',
            'damaged' => 'Damaged',
            'under maintenance' => 'Under maintenance',
            'under_maintenance' => 'Under maintenance',
        ];
        $statusMap = [
            'Available' => 'available',
            'Disposed' => 'disposed',
        ];

        foreach ($rows as &$row) {
            $validator = Validator::make($row['data'], [
                'name' => ['required', 'string', 'max:255'],
                'asset_code' => ['required', 'string', 'max:255'],
                'category' => ['required', 'string', 'max:255'],
                'serial_number' => ['nullable', 'string', 'max:255'],
                'location' => ['nullable', 'string', 'max:255'],
                'purchase_date' => ['nullable', 'date', 'before_or_equal:today'],
                'purchase_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99', 'regex:/^\d{1,10}(?:\.\d{1,2})?$/'],
                'condition' => ['required', 'string', 'max:255'],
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
        unset($row);

        if ($errors !== []) {
            $this->fail($errors);
        }

        $activeCategories = Category::query()->where('is_active', true)->get(['id', 'name']);
        $categoriesExact = $activeCategories->keyBy(static fn (Category $category): string => trim($category->name));
        $categoriesLower = $activeCategories->mapWithKeys(static fn (Category $category): array => [mb_strtolower(trim($category->name)) => trim($category->name)]);

        $activeLocations = Location::query()->where('is_active', true)->get(['id', 'name']);
        $locationsExact = $activeLocations->groupBy(static fn (Location $location): string => trim($location->name));
        $locationsLower = $activeLocations->mapWithKeys(static fn (Location $location): array => [mb_strtolower(trim($location->name)) => trim($location->name)]);

        $activeBrandsByNormalized = Brand::query()
            ->where('is_active', true)
            ->get(['name', 'normalized_name'])
            ->mapWithKeys(static fn (Brand $brand): array => [$brand->normalized_name => trim($brand->name)])
            ->all();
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
            if (($data['brand'] ?? null) !== null) {
                $brandNormalized = Brand::normalize($data['brand']);
                if (isset($inactiveBrands[$brandNormalized])) {
                    $errors[] = "Row {$row['line']}: Brand '{$data['brand']}' is inactive.";
                } elseif (isset($activeBrandsByNormalized[$brandNormalized]) && $activeBrandsByNormalized[$brandNormalized] !== $data['brand']) {
                    $errors[] = "Row {$row['line']}: Brand '{$data['brand']}' has wrong capitalization (case-sensitive). Use '{$activeBrandsByNormalized[$brandNormalized]}'.";
                }
            }

            $rawCondition = (string) ($data['condition'] ?? '');
            if (isset($conditionMap[$rawCondition])) {
                $data['condition'] = $conditionMap[$rawCondition];
            } else {
                $suggestion = $conditionLower[mb_strtolower($rawCondition)] ?? null;
                $errors[] = $suggestion
                    ? "Row {$row['line']}: Condition '{$rawCondition}' has wrong capitalization (case-sensitive). Use '{$suggestion}'."
                    : "Row {$row['line']}: Condition must be Good, Fair, Damaged, or Under maintenance (case-sensitive).";
            }

            $rawStatus = (string) $data['status'];
            if (isset($statusMap[$rawStatus])) {
                $data['status'] = $statusMap[$rawStatus];
            } elseif (mb_strtolower($rawStatus) === 'assigned') {
                $errors[] = "Row {$row['line']}: Assigned assets must be registered through the assignment workflow.";
            } elseif (in_array(mb_strtolower($rawStatus), ['available', 'disposed'], true)) {
                $expectedStatus = ucfirst(mb_strtolower($rawStatus));
                $errors[] = "Row {$row['line']}: Status '{$rawStatus}' has wrong capitalization (case-sensitive). Use '{$expectedStatus}'.";
            } else {
                $errors[] = "Row {$row['line']}: Status must be Available or Disposed (case-sensitive). Under maintenance is a condition.";
            }

            $category = $categoriesExact->get($data['category']);

            if ($category === null) {
                $suggestion = $categoriesLower->get(mb_strtolower($data['category']));
                $errors[] = $suggestion
                    ? "Row {$row['line']}: Item '{$data['category']}' has wrong capitalization (case-sensitive). Use '{$suggestion}'."
                    : "Row {$row['line']}: Item '{$data['category']}' was not found or is inactive.";
            } else {
                $row['category_id'] = $category->id;
            }

            $locationId = null;

            if ($data['location'] !== null) {
                $locations = $locationsExact->get($data['location']);

                if ($locations === null || $locations->count() !== 1) {
                    $suggestion = $locationsLower->get(mb_strtolower($data['location']));
                    $errors[] = $suggestion && $suggestion !== $data['location']
                        ? "Row {$row['line']}: Location '{$data['location']}' has wrong capitalization (case-sensitive). Use '{$suggestion}'."
                        : "Row {$row['line']}: Location '{$data['location']}' was not found, is inactive, or is ambiguous.";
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

        $lowerAssetCodes = array_values(array_unique(array_map('mb_strtolower', $assetCodes)));
        $lowerSerialNumbers = array_values(array_unique(array_map('mb_strtolower', $serialNumbers)));

        $existingAssetCodes = $lowerAssetCodes === []
            ? []
            : array_fill_keys(
                Asset::query()
                    ->whereIn(DB::raw('LOWER(asset_code)'), $lowerAssetCodes)
                    ->pluck('asset_code')
                    ->map(static fn (string $code): string => mb_strtolower($code))
                    ->all(),
                true,
            );
        $existingSerialNumbers = $lowerSerialNumbers === []
            ? []
            : array_fill_keys(
                Asset::query()
                    ->whereIn(DB::raw('LOWER(serial_number)'), $lowerSerialNumbers)
                    ->pluck('serial_number')
                    ->map(static fn (string $serial): string => mb_strtolower($serial))
                    ->all(),
                true,
            );

        foreach ($rows as $row) {
            $assetCode = $row['data']['asset_code'];

            if (isset($existingAssetCodes[mb_strtolower($assetCode)])) {
                $errors[] = "Row {$row['line']}: Asset code '{$assetCode}' already exists.";
            }

            $serialNumber = $row['data']['serial_number'];

            if ($serialNumber !== null && isset($existingSerialNumbers[mb_strtolower($serialNumber)])) {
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
