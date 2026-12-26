<?php

namespace App\Actions\Assets;

use App\Models\Asset;
use App\Models\Brand;
use App\Models\CatalogItem;
use App\Models\Category;
use App\Models\Location;
use App\Support\ImportMessageHelper;
use App\Support\SpreadsheetReader;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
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

    private const FIELD_ORDER = [
        'name',
        'asset_code',
        'category',
        'serial_number',
        'location',
        'purchase_date',
        'purchase_cost',
        'condition',
        'status',
        'brand',
        'model',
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
     *         raw_row: list<string>,
     *         errors: list<string>,
     *         error_fields: list<string>,
     *         duplicate: bool,
     *         has_invalid: bool,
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
                    'raw_row' => array_pad(array_slice(array_map('strval', $cells), 0, count(self::FIELD_ORDER)), count(self::FIELD_ORDER), ''),
                    'errors' => ["Row must contain exactly {$headerCount} columns, matching the header row."],
                    'error_fields' => [],
                    'duplicate' => false,
                    'has_invalid' => true,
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
                    'raw_row' => array_pad(array_slice(array_map('strval', $cells), 0, count(self::FIELD_ORDER)), count(self::FIELD_ORDER), ''),
                    'errors' => ['Row contains extra columns beyond the header row. Remove extra columns and try again.'],
                    'error_fields' => [],
                    'duplicate' => false,
                    'has_invalid' => true,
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

            $rawRow = array_map(
                static fn (string $field): string => (string) ($data[$field] ?? ''),
                self::FIELD_ORDER,
            );

            $rows[] = [
                'number' => $lineNumber,
                'data' => $data,
                'raw_row' => $rawRow,
                'errors' => [],
                'error_fields' => [],
                'duplicate' => false,
                'has_invalid' => false,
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
        $activeCategoryNames = $categoriesByLower->pluck('name')->values()->all();

        $locationsByLower = Location::query()
            ->where('is_active', true)
            ->get(['id', 'name'])
            ->groupBy(static fn (Location $location): string => mb_strtolower(trim($location->name)));
        $activeLocationNames = Location::query()->where('is_active', true)->orderBy('name')->pluck('name')->all();

        $activeBrandsByNormalized = Brand::query()
            ->where('is_active', true)
            ->get(['id', 'name', 'normalized_name'])
            ->mapWithKeys(static fn (Brand $brand): array => [
                $brand->normalized_name => ['id' => $brand->id, 'name' => trim($brand->name)],
            ])
            ->all();
        $activeBrandNames = array_column($activeBrandsByNormalized, 'name');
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
            $errorFields = [];
            $hasInvalid = false;

            // Required & length checks (single crisp message per field).
            if (! filled($data['name'] ?? null)) {
                $row['errors'][] = 'Asset name is required (e.g. Dell Latitude 5440).';
                $errorFields[] = 'name';
                $hasInvalid = true;
            } elseif (mb_strlen((string) $data['name']) > 255) {
                $row['errors'][] = 'Asset name cannot exceed 255 characters.';
                $errorFields[] = 'name';
                $hasInvalid = true;
            }

            if (! filled($data['asset_code'] ?? null)) {
                $row['errors'][] = 'Asset code is required (e.g. AST-1001).';
                $errorFields[] = 'asset_code';
                $hasInvalid = true;
            } elseif (mb_strlen((string) $data['asset_code']) > 255) {
                $row['errors'][] = 'Asset code cannot exceed 255 characters.';
                $errorFields[] = 'asset_code';
                $hasInvalid = true;
            }

            if (! filled($data['category'] ?? null)) {
                $row['errors'][] = 'Item is required. Choose an active Item from Items master data.';
                $errorFields[] = 'category';
                $hasInvalid = true;
            }

            if (($data['serial_number'] ?? null) !== null && mb_strlen((string) $data['serial_number']) > 255) {
                $row['errors'][] = 'Serial number cannot exceed 255 characters.';
                $errorFields[] = 'serial_number';
                $hasInvalid = true;
            }

            if (($data['brand'] ?? null) !== null && mb_strlen((string) $data['brand']) > 255) {
                $row['errors'][] = 'Brand cannot exceed 255 characters.';
                $errorFields[] = 'brand';
                $hasInvalid = true;
            }

            if (($data['model'] ?? null) !== null && mb_strlen((string) $data['model']) > 255) {
                $row['errors'][] = 'Model cannot exceed 255 characters.';
                $errorFields[] = 'model';
                $hasInvalid = true;
            }

            foreach (['name' => 'Asset', 'asset_code' => 'Asset code', 'serial_number' => 'Serial number', 'brand' => 'Brand', 'model' => 'Model'] as $field => $label) {
                if (($data[$field] ?? null) !== null && preg_match('/^[=@]/', (string) $data[$field])) {
                    $row['errors'][] = "{$label} cannot start with '=' or '@'.";
                    $errorFields[] = $field;
                    $hasInvalid = true;
                }
            }

            // Single-line Purchase Date validation (never stacked 3 Laravel errors).
            if (($data['purchase_date'] ?? null) !== null) {
                $dateCheck = ImportMessageHelper::validateDate((string) $data['purchase_date'], 'Purchase Date', false);
                if ($dateCheck['error'] !== null) {
                    $row['errors'][] = $dateCheck['error'];
                    $errorFields[] = 'purchase_date';
                    $hasInvalid = true;
                } else {
                    $data['purchase_date'] = $dateCheck['date'];
                }
            }

            // Single-line Purchase Cost validation.
            if (($data['purchase_cost'] ?? null) !== null) {
                $costText = (string) $data['purchase_cost'];
                if (! is_numeric($costText) || (float) $costText <= 0 || (float) $costText > 9999999999.99 || ! preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $costText)) {
                    $row['errors'][] = "Purchase Cost '{$costText}' is invalid. Enter a number greater than 0 with up to 2 decimals (e.g. 1250.00).";
                    $errorFields[] = 'purchase_cost';
                    $hasInvalid = true;
                }
            }

            // Brand master validation with closest-match suggestion.
            if (($data['brand'] ?? null) !== null && ! in_array('brand', $errorFields, true)) {
                $brandNormalized = Brand::normalize($data['brand']);
                if (isset($inactiveBrands[$brandNormalized])) {
                    $row['errors'][] = "Brand '{$data['brand']}' is inactive. Reactivate it in Brands or choose an active brand.";
                    $errorFields[] = 'brand';
                    $hasInvalid = true;
                } elseif (isset($activeBrandsByNormalized[$brandNormalized])) {
                    $row['brand_id'] = $activeBrandsByNormalized[$brandNormalized]['id'];
                    $data['brand'] = $activeBrandsByNormalized[$brandNormalized]['name'];
                } else {
                    $row['errors'][] = ImportMessageHelper::missingMasterMessage('Brand', (string) $data['brand'], 'Brands', $activeBrandNames);
                    $errorFields[] = 'brand';
                    $hasInvalid = true;
                }
            }

            // Condition validation.
            $rawCondition = trim((string) ($data['condition'] ?? ''));
            if ($rawCondition === '') {
                $row['errors'][] = 'Condition is required (Good, Fair, Damaged, or Under maintenance).';
                $errorFields[] = 'condition';
                $hasInvalid = true;
            } else {
                $conditionKey = preg_replace('/\s+/u', ' ', mb_strtolower($rawCondition)) ?? '';
                if (isset($conditionMap[$conditionKey])) {
                    $data['condition'] = $conditionMap[$conditionKey];
                } else {
                    $row['errors'][] = "Condition '{$rawCondition}' is invalid. Use Good, Fair, Damaged, or Under maintenance.";
                    $errorFields[] = 'condition';
                    $hasInvalid = true;
                }
            }

            // Status validation.
            $rawStatus = trim((string) ($data['status'] ?? ''));
            if ($rawStatus === '') {
                $row['errors'][] = 'Status is required (Available or Disposed).';
                $errorFields[] = 'status';
                $hasInvalid = true;
            } else {
                $statusKey = mb_strtolower($rawStatus);
                if (isset($statusMap[$statusKey])) {
                    $data['status'] = $statusMap[$statusKey];
                } elseif ($statusKey === 'assigned') {
                    $row['errors'][] = 'Assigned assets must be registered as Available first, then assigned through Daily Operations.';
                    $errorFields[] = 'status';
                    $hasInvalid = true;
                } else {
                    $row['errors'][] = "Status '{$rawStatus}' is invalid. Use Available or Disposed (Under maintenance is a Condition).";
                    $errorFields[] = 'status';
                    $hasInvalid = true;
                }
            }

            // Item master validation with closest-match suggestion.
            if (filled($data['category'] ?? null)) {
                $category = $categoriesByLower->get(mb_strtolower(trim((string) $data['category'])));
                if ($category === null) {
                    $row['errors'][] = ImportMessageHelper::missingMasterMessage('Item', (string) $data['category'], 'Items', $activeCategoryNames);
                    $errorFields[] = 'category';
                    $hasInvalid = true;
                } else {
                    $row['category_id'] = $category->id;
                    $data['category'] = $category->name;
                }
            }

            // Location master validation with closest-match suggestion.
            if (($data['location'] ?? null) !== null) {
                $locations = $locationsByLower->get(mb_strtolower(trim((string) $data['location'])));
                if ($locations === null || $locations->count() === 0) {
                    $row['errors'][] = ImportMessageHelper::missingMasterMessage('Location', (string) $data['location'], 'Locations', $activeLocationNames);
                    $errorFields[] = 'location';
                    $hasInvalid = true;
                } elseif ($locations->count() > 1) {
                    $row['errors'][] = "Location '{$data['location']}' matches multiple active locations. Use a unique location name.";
                    $errorFields[] = 'location';
                    $hasInvalid = true;
                } else {
                    $matchedLocation = $locations->first();
                    $row['location_id'] = $matchedLocation->id;
                    $data['location'] = $matchedLocation->name;
                }
            }

            // Item <-> Brand <-> Model consistency cross-check.
            if ($row['category_id'] !== null && filled($data['name'] ?? null)) {
                $beforeCount = count($row['errors']);
                $this->validateItemBrandModelConsistency(
                    $data,
                    $row['category_id'],
                    $row['brand_id'],
                    $activeBrandsByNormalized,
                    $catalogLookup,
                    $seenFileCatalogItems,
                    $row['errors'],
                    $errorFields,
                );
                if (count($row['errors']) > $beforeCount) {
                    $hasInvalid = true;
                }
            }

            // In-file duplicate checks (referencing the exact earlier Row #).
            if (filled($data['asset_code'] ?? null)) {
                $assetCode = (string) $data['asset_code'];
                $assetCodeKey = mb_strtolower($assetCode);
                $assetCodes[] = $assetCode;
                if (isset($seenAssetCodes[$assetCodeKey])) {
                    $row['errors'][] = "Asset code '{$assetCode}' duplicates Row {$seenAssetCodes[$assetCodeKey]} in this file. Enter a unique asset code.";
                    $errorFields[] = 'asset_code';
                    $row['duplicate'] = true;
                } else {
                    $seenAssetCodes[$assetCodeKey] = $row['number'];
                }
            }

            if (($data['serial_number'] ?? null) !== null) {
                $serialNumber = (string) $data['serial_number'];
                $serialKey = mb_strtolower($serialNumber);
                $serialNumbers[] = $serialNumber;
                if (isset($seenSerialNumbers[$serialKey])) {
                    $row['errors'][] = "Serial number '{$serialNumber}' duplicates Row {$seenSerialNumbers[$serialKey]} in this file. Enter a unique serial number.";
                    $errorFields[] = 'serial_number';
                    $row['duplicate'] = true;
                } else {
                    $seenSerialNumbers[$serialKey] = $row['number'];
                }
            }

            $row['has_invalid'] = $hasInvalid;
            $row['error_fields'] = array_values(array_unique($errorFields));
            $row['data'] = $data;
        }
        unset($row);

        // Bulk DB duplicate checks naming the existing conflicting Asset!
        $lowerAssetCodes = array_values(array_unique(array_map('mb_strtolower', $assetCodes)));
        $lowerSerialNumbers = array_values(array_unique(array_map('mb_strtolower', $serialNumbers)));

        $existingAssetCodes = [];
        if ($lowerAssetCodes !== []) {
            foreach (Asset::query()->with('catalogItem:id,name')->whereIn(DB::raw('LOWER(asset_code)'), $lowerAssetCodes)->get(['id', 'asset_code', 'catalog_item_id']) as $existing) {
                $existingAssetCodes[mb_strtolower($existing->asset_code)] = $existing->name ?: $existing->asset_code;
            }
        }

        $existingSerialNumbers = [];
        if ($lowerSerialNumbers !== []) {
            foreach (Asset::query()->with('catalogItem:id,name')->whereIn(DB::raw('LOWER(serial_number)'), $lowerSerialNumbers)->get(['id', 'asset_code', 'serial_number', 'catalog_item_id']) as $existing) {
                $label = $existing->name ? "{$existing->asset_code} ({$existing->name})" : $existing->asset_code;
                $existingSerialNumbers[mb_strtolower((string) $existing->serial_number)] = $label;
            }
        }

        foreach ($rows as &$row) {
            $assetCode = $row['data']['asset_code'] ?? null;
            if (filled($assetCode) && isset($existingAssetCodes[mb_strtolower((string) $assetCode)])) {
                $holder = $existingAssetCodes[mb_strtolower((string) $assetCode)];
                $row['errors'][] = "Asset code '{$assetCode}' is already used by {$holder}. Enter a unique asset code.";
                $row['error_fields'] = array_values(array_unique([...$row['error_fields'], 'asset_code']));
                $row['duplicate'] = true;
            }

            $serialNumber = $row['data']['serial_number'] ?? null;
            if (filled($serialNumber) && isset($existingSerialNumbers[mb_strtolower((string) $serialNumber)])) {
                $holder = $existingSerialNumbers[mb_strtolower((string) $serialNumber)];
                $row['errors'][] = "Serial number '{$serialNumber}' is already used by {$holder}. Enter a unique serial number.";
                $row['error_fields'] = array_values(array_unique([...$row['error_fields'], 'serial_number']));
                $row['duplicate'] = true;
            }
        }
        unset($row);

        return ['rows' => $rows, 'fileErrors' => $fileErrors];
    }

    /**
     * Persist validated rows atomically inside a database transaction.
     *
     * @param  list<array<string, mixed>>  $rows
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
     * @param  array<string, mixed>  $data
     * @param  array<string, array{id: int, name: string}>  $activeBrandsByNormalized
     * @param  array{
     *     byName: array<string, array{categories: array<int, string>, brands: array<int, string>, models: array<string, string>}>,
     *     byBrandModel: array<string, array{categories: array<int, string>}>,
     *     byModel: array<string, array{categories: array<int, string>, brands: array<int, string>}>
     * }  $catalogLookup
     * @param  array<string, array{category_id: int, category_name: string}>  $seenFileCatalogItems
     * @param  list<string>  $errors
     * @param  list<string>  $errorFields
     */
    private function validateItemBrandModelConsistency(
        array $data,
        int $categoryId,
        ?int $brandId,
        array $activeBrandsByNormalized,
        array $catalogLookup,
        array &$seenFileCatalogItems,
        array &$errors,
        array &$errorFields,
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

        if (isset($catalogLookup['byName'][$nameKey])) {
            $entry = $catalogLookup['byName'][$nameKey];

            if (count($entry['categories']) === 1 && ! isset($entry['categories'][$categoryId])) {
                $expectedItem = reset($entry['categories']);
                $errors[] = "Item '{$categoryName}' does not match '{$assetName}' (expected Item: {$expectedItem}).";
                $errorFields[] = 'category';
                $reportedItemMismatch = true;
            }

            if ($brandId !== null && count($entry['brands']) === 1 && ! isset($entry['brands'][$brandId])) {
                $expectedBrand = reset($entry['brands']);
                if (! $this->areCompatibleBrands($brandName ?? '', $expectedBrand)) {
                    $errors[] = "Brand '{$brandName}' does not match '{$assetName}' (expected Brand: {$expectedBrand}).";
                    $errorFields[] = 'brand';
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
                    $errorFields[] = 'model';
                    $reportedModelMismatch = true;
                }
            }
        }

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
                    $errorFields[] = 'category';
                    $reportedItemMismatch = true;
                    break;
                }
            }
        }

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
                        $errorFields[] = 'brand';
                        $reportedBrandMismatch = true;
                    }
                }

                if (! $reportedItemMismatch && count($entry['categories']) === 1 && ! isset($entry['categories'][$categoryId])) {
                    $expectedItem = reset($entry['categories']);
                    $errors[] = "Item '{$categoryName}' does not match model '{$modelName}' (expected Item: {$expectedItem}).";
                    $errorFields[] = 'category';
                    $reportedItemMismatch = true;
                }
            }
        }

        if (! $reportedBrandMismatch && $brandName !== null) {
            $assetHasRowBrand = $this->containsWholePhrase($assetName, $brandName);
            if (! $assetHasRowBrand) {
                foreach ($activeBrandsByNormalized as $candidateBrand) {
                    if ($this->areCompatibleBrands($brandName, $candidateBrand['name'])) {
                        continue;
                    }
                    if ($this->containsWholePhrase($assetName, $candidateBrand['name'])) {
                        $errors[] = "Brand '{$brandName}' does not match '{$candidateBrand['name']}' in Asset name '{$assetName}'.";
                        $errorFields[] = 'brand';
                        $reportedBrandMismatch = true;
                        break;
                    }
                }
            }
        }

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
                    $errorFields[] = 'model';
                    $reportedModelMismatch = true;
                }
            }
        }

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
                        $errorFields[] = 'category';
                        $reportedItemMismatch = true;
                        break;
                    }
                }
            }
        }

        if (! $reportedItemMismatch && $brandId !== null && $modelKeys !== []) {
            $primaryModelKey = $modelKeys[0];
            $filePairKey = "{$brandId}|{$primaryModelKey}";
            if (isset($seenFileCatalogItems[$filePairKey]) && $seenFileCatalogItems[$filePairKey]['category_id'] !== $categoryId) {
                $firstItem = $seenFileCatalogItems[$filePairKey]['category_name'];
                $errors[] = "Item '{$categoryName}' conflicts with an earlier row for {$brandName} {$modelName} (Item: {$firstItem}).";
                $errorFields[] = 'category';
            } else {
                $seenFileCatalogItems[$filePairKey] = ['category_id' => $categoryId, 'category_name' => $categoryName];
            }
        }
    }

    /**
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
            $messages = [...array_slice($messages, 0, 50), 'Only the first 50 import errors are shown.'];
        }

        throw ValidationException::withMessages([
            'csv_file' => $messages,
        ])->errorBag('import');
    }
}
