<?php

namespace App\Actions\Assets;

use App\Models\Asset;
use App\Models\Brand;
use App\Models\CatalogItem;
use App\Models\Category;
use App\Models\Location;
use App\Support\SpreadsheetReader;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Parses, validates, previews, and imports Asset spreadsheets (.xlsx or .csv).
 *
 * Asset import is ALL-OR-NOTHING: if any row has validation or duplicate errors,
 * no assets are created so asset codes and serial numbers stay completely consistent.
 */
class ImportAssetsFromCsv
{
    private const MAX_ROWS = 5000;

    public const HEADERS = [
        'Asset',
        'Asset code',
        'Item',
        'Serial number',
        'Location',
        'Purchase Date',
        'Purchase Cost',
        'Condition',
        'Status',
        'Brand',
        'Model',
    ];

    public function __construct(
        private RegisterAsset $registerAsset,
        private SpreadsheetReader $spreadsheet,
    ) {}

    public function handle(UploadedFile $file, int $userId): int
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: 'csv');
        $parsed = $this->parse($file->getPathname(), $extension);

        if ($parsed['fileErrors'] !== []) {
            $this->fail($parsed['fileErrors']);
        }

        $rowErrors = [];
        foreach ($parsed['rows'] as $row) {
            foreach ($row['errors'] as $error) {
                $rowErrors[] = "Row {$row['number']}: {$error}";
            }
        }

        if ($rowErrors !== []) {
            $this->fail($rowErrors);
        }

        return $this->importRows($parsed['rows'], $userId);
    }

    /**
     * Parse and validate an uploaded .xlsx or .csv file for preview or direct import.
     *
     * @return array{
     *     rows: list<array{
     *         number: int,
     *         data: array<string, mixed>,
     *         errors: list<string>,
     *         duplicate: bool,
     *         category_id: ?int,
     *         brand_id: ?int,
     *         location_id: ?int
     *     }>,
     *     fileErrors: list<string>
     * }
     */
    public function parse(string $path, ?string $extension = null): array
    {
        $ext = strtolower($extension ?: (pathinfo($path, PATHINFO_EXTENSION) ?: 'csv'));

        try {
            $rawRows = $this->spreadsheet->read($path, $ext);
        } catch (RuntimeException $exception) {
            return ['rows' => [], 'fileErrors' => [$exception->getMessage()]];
        }

        if ($rawRows === []) {
            return ['rows' => [], 'fileErrors' => ['The import file must include a header row and at least one asset row.']];
        }

        $headerEntry = array_shift($rawRows);
        $headers = $headerEntry['cells'];
        $headerNames = array_map(
            static fn (string $header): string => SpreadsheetReader::normalizeHeader($header),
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
            return [
                'rows' => [],
                'fileErrors' => [
                    'Headers must include: Asset, Asset code, Item, Serial number, Location, Purchase Date, Purchase Cost, Condition, and Status. Brand and Model are optional.',
                ],
            ];
        }

        $columnIndexes = [];
        foreach ($knownColumns as $header => $field) {
            $columnIndex = array_search($header, $headerNames, true);
            if ($columnIndex !== false) {
                $columnIndexes[$field] = $columnIndex;
            }
        }

        $rows = [];
        $fileErrors = [];
        $headerCount = count($headers);

        foreach ($rawRows as $entry) {
            $lineNumber = $entry['row'];
            $cells = $entry['cells'];

            if (count($rows) === self::MAX_ROWS) {
                $fileErrors[] = 'Import files may contain no more than 5,000 asset rows.';

                break;
            }

            if ($ext !== 'xlsx' && count($cells) !== $headerCount) {
                $rows[] = [
                    'number' => $lineNumber,
                    'data' => [],
                    'errors' => ["Row must contain exactly {$headerCount} columns, the same as the header row."],
                    'duplicate' => false,
                    'category_id' => null,
                    'brand_id' => null,
                    'location_id' => null,
                ];

                continue;
            }
            if ($ext === 'xlsx' && count($cells) > $headerCount) {
                $rows[] = [
                    'number' => $lineNumber,
                    'data' => [],
                    'errors' => ['Row contains extra columns beyond the header row.'],
                    'duplicate' => false,
                    'category_id' => null,
                    'brand_id' => null,
                    'location_id' => null,
                ];

                continue;
            }

            $data = [];
            foreach ($columnIndexes as $field => $columnIndex) {
                $value = trim((string) ($cells[$columnIndex] ?? ''));
                $data[$field] = $value === '' ? null : $value;
            }

            $rows[] = [
                'number' => $lineNumber,
                'data' => $data,
                'errors' => [],
                'duplicate' => false,
                'category_id' => null,
                'brand_id' => null,
                'location_id' => null,
            ];
        }

        if ($rows === []) {
            $fileErrors[] = 'The import file must contain at least one asset row.';

            return ['rows' => [], 'fileErrors' => $fileErrors];
        }

        $conditionMap = [
            'good' => 'good',
            'fair' => 'fair',
            'damaged' => 'damaged',
            'under maintenance' => 'under_maintenance',
            'under_maintenance' => 'under_maintenance',
        ];
        $statusMap = [
            'available' => 'available',
            'disposed' => 'disposed',
        ];

        $categoriesByLower = Category::query()
            ->where('is_active', true)
            ->get(['id', 'name'])
            ->keyBy(static fn (Category $category): string => mb_strtolower(trim($category->name)));

        $locationsByLower = Location::query()
            ->where('is_active', true)
            ->get(['id', 'name'])
            ->groupBy(static fn (Location $location): string => mb_strtolower(trim($location->name)));

        $activeBrandsByNormalized = Brand::query()
            ->where('is_active', true)
            ->get(['id', 'name', 'normalized_name'])
            ->mapWithKeys(static fn (Brand $brand): array => [
                $brand->normalized_name => ['id' => $brand->id, 'name' => trim($brand->name)],
            ])
            ->all();
        $inactiveBrands = Brand::query()
            ->where('is_active', false)
            ->pluck('normalized_name')
            ->flip()
            ->all();

        $catalogLookup = $this->buildCatalogLookup($categoriesByLower->keys()->all(), array_keys($activeBrandsByNormalized));

        $seenAssetCodes = [];
        $seenSerialNumbers = [];
        $seenFileCatalogItems = [];
        $assetCodes = [];
        $serialNumbers = [];

        foreach ($rows as &$row) {
            if ($row['errors'] !== []) {
                continue;
            }

            $data = $row['data'];
            $validator = Validator::make($data, [
                'name' => ['required', 'string', 'max:255'],
                'asset_code' => ['required', 'string', 'max:255'],
                'category' => ['required', 'string', 'max:255'],
                'serial_number' => ['nullable', 'string', 'max:255'],
                'location' => ['nullable', 'string', 'max:255'],
                'purchase_date' => ['nullable', 'date', 'date_format:Y-m-d', 'before_or_equal:today'],
                'purchase_cost' => ['nullable', 'numeric', 'gt:0', 'max:9999999999.99', 'regex:/^\d{1,10}(?:\.\d{1,2})?$/'],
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
                $row['errors'][] = $message;
            }

            foreach (['name' => 'Asset', 'asset_code' => 'Asset code', 'serial_number' => 'Serial number', 'brand' => 'Brand', 'model' => 'Model'] as $field => $label) {
                if (($data[$field] ?? null) !== null && preg_match('/^[=@]/', (string) $data[$field])) {
                    $row['errors'][] = "{$label} cannot start with '=' or '@'.";
                }
            }

            if (($data['brand'] ?? null) !== null) {
                $brandNormalized = Brand::normalize($data['brand']);
                if (isset($inactiveBrands[$brandNormalized])) {
                    $row['errors'][] = "Brand '{$data['brand']}' is inactive.";
                } elseif (isset($activeBrandsByNormalized[$brandNormalized])) {
                    $row['brand_id'] = $activeBrandsByNormalized[$brandNormalized]['id'];
                    $data['brand'] = $activeBrandsByNormalized[$brandNormalized]['name'];
                } else {
                    $row['errors'][] = "Brand '{$data['brand']}' was not found in active Brands master data.";
                }
            }

            $rawCondition = trim((string) ($data['condition'] ?? ''));
            if ($rawCondition !== '') {
                $conditionKey = preg_replace('/\s+/u', ' ', mb_strtolower($rawCondition)) ?? '';
                if (isset($conditionMap[$conditionKey])) {
                    $data['condition'] = $conditionMap[$conditionKey];
                } else {
                    $row['errors'][] = 'Condition must be Good, Fair, Damaged, or Under maintenance.';
                }
            }

            $rawStatus = trim((string) ($data['status'] ?? ''));
            if ($rawStatus !== '') {
                $statusKey = mb_strtolower($rawStatus);
                if (isset($statusMap[$statusKey])) {
                    $data['status'] = $statusMap[$statusKey];
                } elseif ($statusKey === 'assigned') {
                    $row['errors'][] = 'Assigned assets must be registered through the assignment workflow.';
                } else {
                    $row['errors'][] = 'Status must be Available or Disposed. Under maintenance is a condition.';
                }
            }

            if (filled($data['category'] ?? null)) {
                $category = $categoriesByLower->get(mb_strtolower(trim((string) $data['category'])));
                if ($category === null) {
                    $row['errors'][] = "Item '{$data['category']}' was not found or is inactive.";
                } else {
                    $row['category_id'] = $category->id;
                    $data['category'] = $category->name;
                }
            }

            if ($row['category_id'] !== null && filled($data['name'] ?? null)) {
                $this->validateItemBrandModelConsistency(
                    $data,
                    $row['category_id'],
                    $row['brand_id'],
                    $activeBrandsByNormalized,
                    $catalogLookup,
                    $seenFileCatalogItems,
                    $row['errors'],
                );
            }

            if (($data['location'] ?? null) !== null) {
                $locations = $locationsByLower->get(mb_strtolower(trim((string) $data['location'])));
                if ($locations === null || $locations->count() !== 1) {
                    $row['errors'][] = "Location '{$data['location']}' was not found, is inactive, or is ambiguous.";
                } else {
                    $matchedLocation = $locations->first();
                    $row['location_id'] = $matchedLocation->id;
                    $data['location'] = $matchedLocation->name;
                }
            }

            if (($data['purchase_date'] ?? null) !== null && strtotime((string) $data['purchase_date']) !== false && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $data['purchase_date'])) {
                $data['purchase_date'] = Carbon::parse($data['purchase_date'])->toDateString();
            }

            if (filled($data['asset_code'] ?? null)) {
                $assetCode = (string) $data['asset_code'];
                $assetCodeKey = mb_strtolower($assetCode);
                $assetCodes[] = $assetCode;
                if (isset($seenAssetCodes[$assetCodeKey])) {
                    $row['errors'][] = "Asset code '{$assetCode}' appears more than once in the file.";
                    $row['duplicate'] = true;
                }
                $seenAssetCodes[$assetCodeKey] = true;
            }

            if (($data['serial_number'] ?? null) !== null) {
                $serialNumber = (string) $data['serial_number'];
                $serialKey = mb_strtolower($serialNumber);
                $serialNumbers[] = $serialNumber;
                if (isset($seenSerialNumbers[$serialKey])) {
                    $row['errors'][] = "Serial number '{$serialNumber}' appears more than once in the file.";
                    $row['duplicate'] = true;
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

        foreach ($rows as &$row) {
            $assetCode = $row['data']['asset_code'] ?? null;
            if (filled($assetCode) && isset($existingAssetCodes[mb_strtolower((string) $assetCode)])) {
                $row['errors'][] = "Asset code '{$assetCode}' already exists.";
                $row['duplicate'] = true;
            }

            $serialNumber = $row['data']['serial_number'] ?? null;
            if (filled($serialNumber) && isset($existingSerialNumbers[mb_strtolower((string) $serialNumber)])) {
                $row['errors'][] = "Serial number '{$serialNumber}' already exists.";
                $row['duplicate'] = true;
            }
        }
        unset($row);

        return ['rows' => $rows, 'fileErrors' => $fileErrors];
    }

    /**
     * Persist validated rows atomically inside a database transaction.
     *
     * @param  list<array{number: int, data: array<string, mixed>, errors: list<string>, duplicate: bool, category_id: ?int, brand_id: ?int, location_id: ?int}>  $rows
     */
    public function importRows(array $rows, int $userId): int
    {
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
                    'brand_id' => $row['brand_id'] ?? null,
                    'model' => $row['data']['model'] ?? null,
                ], $userId);
            }
        });

        return count($rows);
    }

    /**
     * Build lookup indexes from existing catalog items so imports can catch
     * mismatched Item, Brand, or Model values against known company equipment.
     *
     * @param  list<string>  $genericCategoryNames
     * @param  list<string>  $genericBrandNames
     * @return array{
     *     byName: array<string, array{categories: array<int, string>, brands: array<int, string>, models: array<string, string>}>,
     *     byBrandModel: array<string, array{categories: array<int, string>}>,
     *     byModel: array<string, array{categories: array<int, string>, brands: array<int, string>}>
     * }
     */
    private function buildCatalogLookup(array $genericCategoryNames, array $genericBrandNames): array
    {
        $genericNames = array_fill_keys(
            array_map($this->normalizeText(...), [...$genericCategoryNames, ...$genericBrandNames]),
            true,
        );

        $byName = [];
        $byBrandModel = [];
        $byModel = [];

        $catalogItems = CatalogItem::query()
            ->with(['category:id,name', 'brand:id,name'])
            ->whereNotNull('category_id')
            ->get(['id', 'category_id', 'brand_id', 'name', 'model']);

        foreach ($catalogItems as $catalogItem) {
            if ($catalogItem->category === null) {
                continue;
            }

            $categoryId = (int) $catalogItem->category_id;
            $categoryName = trim($catalogItem->category->name);
            $brandId = $catalogItem->brand_id !== null ? (int) $catalogItem->brand_id : null;
            $brandName = $catalogItem->brand !== null ? trim($catalogItem->brand->name) : null;

            $nameKey = $this->normalizeText($catalogItem->name);
            $rawModel = trim((string) ($catalogItem->model ?? ''));
            $modelKeys = $rawModel !== '' ? $this->modelVariantKeys($rawModel, $brandName) : [];

            if ($nameKey !== '' && ! isset($genericNames[$nameKey])) {
                $byName[$nameKey] ??= ['categories' => [], 'brands' => [], 'models' => []];
                $byName[$nameKey]['categories'][$categoryId] = $categoryName;
                if ($brandId !== null && $brandName !== null) {
                    $byName[$nameKey]['brands'][$brandId] = $brandName;
                }
                if ($rawModel !== '') {
                    foreach ($modelKeys as $modelKey) {
                        $byName[$nameKey]['models'][$modelKey] = $rawModel;
                    }
                }
            }

            foreach ($modelKeys as $modelKey) {
                if ($brandId !== null) {
                    $pairKey = "{$brandId}|{$modelKey}";
                    $byBrandModel[$pairKey] ??= ['categories' => []];
                    $byBrandModel[$pairKey]['categories'][$categoryId] = $categoryName;
                }

                if (mb_strlen($modelKey) >= 4 && ! isset($genericNames[$modelKey])) {
                    $byModel[$modelKey] ??= ['categories' => [], 'brands' => []];
                    $byModel[$modelKey]['categories'][$categoryId] = $categoryName;
                    if ($brandId !== null && $brandName !== null) {
                        $byModel[$modelKey]['brands'][$brandId] = $brandName;
                    }
                }
            }
        }

        return [
            'byName' => $byName,
            'byBrandModel' => $byBrandModel,
            'byModel' => $byModel,
        ];
    }

    /**
     * Validate that Item, Brand, Model, and Asset name agree with existing catalog records,
     * with each other, and across rows in the same spreadsheet.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, array{id: int, name: string}>  $activeBrandsByNormalized
     * @param  array{
     *     byName: array<string, array{categories: array<int, string>, brands: array<int, string>, models: array<string, string>}>,
     *     byBrandModel: array<string, array{categories: array<int, string>}>,
     *     byModel: array<string, array{categories: array<int, string>, brands: array<int, string>}>
     * }  $catalogLookup
     * @param  array<string, array{category_id: int, category_name: string}>  $seenFileCatalogItems
     * @param  list<string>  $errors
     */
    private function validateItemBrandModelConsistency(
        array $data,
        int $categoryId,
        ?int $brandId,
        array $activeBrandsByNormalized,
        array $catalogLookup,
        array &$seenFileCatalogItems,
        array &$errors,
    ): void {
        $assetName = trim((string) ($data['name'] ?? ''));
        $categoryName = trim((string) ($data['category'] ?? ''));
        $brandName = filled($data['brand'] ?? null) ? trim((string) $data['brand']) : null;
        $modelName = filled($data['model'] ?? null) ? trim((string) $data['model']) : null;

        $nameKey = $this->normalizeText($assetName);
        $modelKeys = $modelName !== null ? $this->modelVariantKeys($modelName, $brandName) : [];

        $reportedItemMismatch = false;
        $reportedBrandMismatch = false;
        $reportedModelMismatch = false;

        // 1. Check against existing CatalogItem by Asset name.
        if (isset($catalogLookup['byName'][$nameKey])) {
            $entry = $catalogLookup['byName'][$nameKey];

            if (count($entry['categories']) === 1 && ! isset($entry['categories'][$categoryId])) {
                $expectedItem = reset($entry['categories']);
                $errors[] = "Item '{$categoryName}' does not match '{$assetName}' (expected Item: {$expectedItem}).";
                $reportedItemMismatch = true;
            }

            if ($brandId !== null && count($entry['brands']) === 1 && ! isset($entry['brands'][$brandId])) {
                $expectedBrand = reset($entry['brands']);
                if (! $this->areCompatibleBrands($brandName ?? '', $expectedBrand)) {
                    $errors[] = "Brand '{$brandName}' does not match '{$assetName}' (expected Brand: {$expectedBrand}).";
                    $reportedBrandMismatch = true;
                }
            }

            if ($modelName !== null && $entry['models'] !== []) {
                $modelMatched = false;
                foreach ($modelKeys as $key) {
                    if (isset($entry['models'][$key])) {
                        $modelMatched = true;
                        break;
                    }
                }
                if (! $modelMatched) {
                    $expectedModels = implode(', ', array_unique(array_values($entry['models'])));
                    $errors[] = "Model '{$modelName}' does not match '{$assetName}' (expected Model: {$expectedModels}).";
                    $reportedModelMismatch = true;
                }
            }
        }

        // 2. Check against existing CatalogItem by (Brand + Model) pair.
        if ($brandId !== null && $modelKeys !== [] && ! $reportedItemMismatch) {
            foreach ($modelKeys as $modelKey) {
                $pairKey = "{$brandId}|{$modelKey}";
                if (! isset($catalogLookup['byBrandModel'][$pairKey])) {
                    continue;
                }
                $categories = $catalogLookup['byBrandModel'][$pairKey]['categories'];
                if (count($categories) === 1 && ! isset($categories[$categoryId])) {
                    $expectedItem = reset($categories);
                    $errors[] = "Item '{$categoryName}' does not match {$brandName} {$modelName} (expected Item: {$expectedItem}).";
                    $reportedItemMismatch = true;
                    break;
                }
            }
        }

        // 3. Check against existing CatalogItem by Model alone (for distinct models).
        if ($modelKeys !== []) {
            foreach ($modelKeys as $modelKey) {
                if (! isset($catalogLookup['byModel'][$modelKey])) {
                    continue;
                }
                $entry = $catalogLookup['byModel'][$modelKey];

                if (! $reportedBrandMismatch && $brandId !== null && count($entry['brands']) === 1 && ! isset($entry['brands'][$brandId])) {
                    $expectedBrand = reset($entry['brands']);
                    if (! $this->areCompatibleBrands($brandName ?? '', $expectedBrand)) {
                        $errors[] = "Brand '{$brandName}' does not match model '{$modelName}' (expected Brand: {$expectedBrand}).";
                        $reportedBrandMismatch = true;
                    }
                }

                if (! $reportedItemMismatch && count($entry['categories']) === 1 && ! isset($entry['categories'][$categoryId])) {
                    $expectedItem = reset($entry['categories']);
                    $errors[] = "Item '{$categoryName}' does not match model '{$modelName}' (expected Item: {$expectedItem}).";
                    $reportedItemMismatch = true;
                }
            }
        }

        // 4. Catch Brand conflict inside Asset name even for brand-new models not yet in catalog.
        if (! $reportedBrandMismatch && $brandName !== null) {
            $assetHasRowBrand = $this->containsWholePhrase($assetName, $brandName);
            if (! $assetHasRowBrand) {
                foreach ($activeBrandsByNormalized as $candidateBrand) {
                    if ($this->areCompatibleBrands($brandName, $candidateBrand['name'])) {
                        continue;
                    }
                    if ($this->containsWholePhrase($assetName, $candidateBrand['name'])) {
                        $errors[] = "Brand '{$brandName}' does not match '{$candidateBrand['name']}' in Asset name '{$assetName}'.";
                        $reportedBrandMismatch = true;
                        break;
                    }
                }
            }
        }

        // 5. Catch Model conflict when Asset name starts with Brand (e.g. "Dell Latitude 5440" + Model "Swift 3").
        if (! $reportedModelMismatch && ! $reportedBrandMismatch && $brandName !== null && $modelName !== null) {
            $brandPrefixPattern = '/^'.preg_quote($brandName, '/').'\s+(.+)$/iu';
            if (preg_match($brandPrefixPattern, $assetName, $matches) === 1) {
                $assetModelPart = trim($matches[1]);
                $assetModelCompact = $this->compactAlnum($assetModelPart);
                $fullAssetCompact = $this->compactAlnum($assetName);
                $rowModelCompact = $this->compactAlnum($modelName);
                $strippedRowModel = trim((string) preg_replace('/^'.preg_quote($brandName, '/').'\s+/iu', '', $modelName));
                $strippedCompact = $this->compactAlnum($strippedRowModel);

                $matchesAsset = $assetModelCompact !== ''
                    && ($rowModelCompact === $assetModelCompact
                        || $rowModelCompact === $fullAssetCompact
                        || $strippedCompact === $assetModelCompact
                        || str_contains($assetModelCompact, $strippedCompact)
                        || str_contains($strippedCompact, $assetModelCompact));

                if (! $matchesAsset) {
                    $errors[] = "Model '{$modelName}' does not match Asset name '{$assetName}' (expected Model: {$assetModelPart}).";
                    $reportedModelMismatch = true;
                }
            }
        }

        // 6. Catch clear Item-type keyword conflicts inside Asset name (e.g. "Office Laptop" marked as "Mobile Phone").
        if (! $reportedItemMismatch) {
            $distinctItemTypes = ['Laptop', 'Desktop', 'Mobile Phone', 'Tablet', 'Printer'];
            $normalizedRowItem = mb_strtolower($categoryName);
            if (in_array($normalizedRowItem, array_map('mb_strtolower', $distinctItemTypes), true)
                && ! $this->containsWholePhrase($assetName, $categoryName)
            ) {
                foreach ($distinctItemTypes as $otherType) {
                    if (mb_strtolower($otherType) === $normalizedRowItem) {
                        continue;
                    }
                    if ($this->containsWholePhrase($assetName, $otherType)) {
                        $errors[] = "Item '{$categoryName}' conflicts with '{$otherType}' in Asset name '{$assetName}'.";
                        $reportedItemMismatch = true;
                        break;
                    }
                }
            }
        }

        // 7. Catch conflicting Item assignments for the same Brand + Model within the uploaded file.
        if (! $reportedItemMismatch && $brandId !== null && $modelKeys !== []) {
            $primaryModelKey = $modelKeys[0];
            $filePairKey = "{$brandId}|{$primaryModelKey}";
            if (isset($seenFileCatalogItems[$filePairKey]) && $seenFileCatalogItems[$filePairKey]['category_id'] !== $categoryId) {
                $firstItem = $seenFileCatalogItems[$filePairKey]['category_name'];
                $errors[] = "Item '{$categoryName}' conflicts with an earlier row for {$brandName} {$modelName} (Item: {$firstItem}).";
            } else {
                $seenFileCatalogItems[$filePairKey] = ['category_id' => $categoryId, 'category_name' => $categoryName];
            }
        }
    }

    /**
     * Return normalized lookup keys for a model (both raw and without leading brand prefix).
     *
     * @return list<string>
     */
    private function modelVariantKeys(string $model, ?string $brandName): array
    {
        $keys = [];
        $full = $this->normalizeText($model);
        if ($full !== '') {
            $keys[] = $full;
        }

        if ($brandName !== null && $brandName !== '') {
            $stripped = trim((string) preg_replace('/^'.preg_quote($brandName, '/').'\s+/iu', '', $model));
            $strippedKey = $this->normalizeText($stripped);
            if ($strippedKey !== '' && $strippedKey !== $full) {
                $keys[] = $strippedKey;
            }
        }

        return $keys;
    }

    private function normalizeText(string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value)));
    }

    private function compactAlnum(string $value): string
    {
        return mb_strtolower((string) preg_replace('/[^a-z0-9]+/iu', '', $value));
    }

    private function containsWholePhrase(string $haystack, string $needle): bool
    {
        $needle = trim($needle);
        if ($needle === '') {
            return false;
        }

        return preg_match('/(?<![a-z0-9])'.preg_quote($needle, '/').'(?![a-z0-9])/iu', $haystack) === 1;
    }

    private function areCompatibleBrands(string $first, string $second): bool
    {
        $a = Brand::normalize($first);
        $b = Brand::normalize($second);
        if ($a === $b) {
            return true;
        }

        $appleFamily = ['apple', 'macbook', 'iphone', 'ipad'];

        return in_array($a, $appleFamily, true) && in_array($b, $appleFamily, true);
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
