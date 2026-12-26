<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Assets\GenerateAssetCode;
use App\Actions\Assets\ImportAssetsFromCsv;
use App\Actions\Assets\RegisterAsset;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetStatusHistory;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Location;
use App\Models\MaintenanceRecord;
use App\Support\XlsxTemplateBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AssetController extends Controller
{
    public function index(Request $request, GenerateAssetCode $generateAssetCode): View
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(Asset::DISPLAY_STATUSES)],
        ]);

        $assets = $this->applyAssetFilters(
            Asset::query()->with(['category', 'location', 'currentEmployee']),
            $validated,
        )
            ->latest()
            ->paginate(10)
            ->withQueryString();

        return view('admin.dashboard', [
            'assets' => $assets,
            'nextAssetCode' => $generateAssetCode->next(),
            'categories' => Category::query()
                ->where('is_active', true)
                ->when(old('category_id'), fn ($query, $id) => $query->orWhereKey($id))
                ->orderBy('name')
                ->get(),
            'locations' => Location::query()
                ->where('is_active', true)
                ->when(old('location_id'), fn ($query, $id) => $query->orWhereKey($id))
                ->orderBy('name')
                ->get(),
            'totalAssets' => Asset::query()->count(),
            'availableAssets' => Asset::query()->available()->count(),
            'assignedAssets' => Asset::query()->where('status', 'assigned')->count(),
            'maintenanceAssets' => Asset::query()->where('condition', 'under_maintenance')->count(),
            'damagedAssets' => Asset::query()->where('condition', 'damaged')->count(),
            'disposedAssets' => Asset::query()->where('status', 'disposed')->count(),
            'recentActivities' => AssetActivity::query()
                ->with(['asset', 'user'])
                ->latest('occurred_at')
                ->limit(3)
                ->get(),
            'filters' => $validated,
        ]);
    }

    public function store(Request $request, RegisterAsset $registerAsset): RedirectResponse
    {
        $validated = $request->validate([
            'asset_code' => ['nullable', 'string', 'max:255', 'unique:assets,asset_code'],
            'name' => ['required', 'string', 'max:255'],
            'category_id' => ['required', Rule::exists('items', 'id')->where('is_active', true)],
            'location_id' => ['nullable', Rule::exists('locations', 'id')->where('is_active', true)],
            'serial_number' => ['nullable', 'string', 'max:255', 'unique:assets,serial_number'],
            'purchase_date' => ['nullable', 'date'],
            'purchase_cost' => ['nullable', 'numeric', 'gt:0', 'max:9999999999.99'],
            'condition' => ['required', Rule::in(Asset::CONDITIONS)],
            // New assets start Available; maintenance is represented by their condition. Repairs and disposal have their own steps.
            'status' => ['required', Rule::in(['available'])],
        ]);

        DB::transaction(function () use ($validated, $request, $registerAsset): void {
            $registerAsset->handle($validated, $request->user()->id);
        });

        return to_route('admin.dashboard')
            ->with('asset_form_success', 'Asset added to the registry.');
    }

    public function import(Request $request, ImportAssetsFromCsv $importAssets): RedirectResponse
    {
        $validated = $request->validateWithBag('import', [
            'csv_file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'extensions:csv,xlsx', 'max:10240'],
        ]);
        $importedCount = $importAssets->handle($validated['csv_file'], $request->user()->id);

        return to_route('operations.assets')
            ->with('status', "Imported {$importedCount} assets.");
    }

    public function importIndex(Request $request, ImportAssetsFromCsv $importer): View
    {
        $token = $request->query('token');
        $preview = null;

        if (is_string($token) && Str::isUuid($token)) {
            $staged = $this->stagedAssetImport($request, $token);
            if ($staged && Storage::disk('local')->exists($staged['path'])) {
                $preview = $importer->parse(Storage::disk('local')->path($staged['path']), $staged['extension'] ?? null);
            }
        }

        return view('admin.assets-import', compact('preview', 'token'));
    }

    public function importPreview(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'csv_file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'extensions:csv,xlsx', 'max:10240'],
        ]);

        $token = (string) Str::uuid();
        $extension = strtolower($validated['csv_file']->getClientOriginalExtension() ?: 'csv');
        $path = Storage::disk('local')->putFileAs('asset-imports', $validated['csv_file'], $token.'.'.$extension);
        abort_unless(is_string($path), 500, 'The file could not be stored for preview.');

        $request->session()->put('asset_csv_imports.'.$token, [
            'path' => $path,
            'extension' => $extension,
            'user_id' => $request->user()->id,
        ]);

        return to_route('admin.assets.import.index', ['token' => $token]);
    }

    public function importConfirm(Request $request, ImportAssetsFromCsv $importer): RedirectResponse
    {
        $validated = $request->validate(['token' => ['required', 'uuid']]);
        $token = $validated['token'];
        $staged = $this->stagedAssetImport($request, $token);
        abort_unless($staged && Storage::disk('local')->exists($staged['path']), 404);

        $parsed = $importer->parse(Storage::disk('local')->path($staged['path']), $staged['extension'] ?? null);
        $hasErrors = $parsed['fileErrors'] !== [] || collect($parsed['rows'])->contains(fn (array $row): bool => $row['errors'] !== []);

        if ($hasErrors || $parsed['rows'] === []) {
            return to_route('admin.assets.import.index', ['token' => $token])
                ->withErrors(['csv_file' => 'Fix all errors before importing. Asset import is all-or-nothing.']);
        }

        $importedCount = $importer->importRows($parsed['rows'], $request->user()->id);
        Storage::disk('local')->delete($staged['path']);
        $request->session()->forget('asset_csv_imports.'.$token);

        return to_route('operations.assets')
            ->with('status', "Imported {$importedCount} assets.");
    }

    public function importErrorRows(Request $request, string $token, ImportAssetsFromCsv $importer): StreamedResponse
    {
        abort_unless(Str::isUuid($token), 404);
        $staged = $this->stagedAssetImport($request, $token);
        abort_unless($staged && Storage::disk('local')->exists($staged['path']), 404);

        $parsed = $importer->parse(Storage::disk('local')->path($staged['path']), $staged['extension'] ?? null);
        $errorRows = array_values(array_filter($parsed['rows'], fn (array $row): bool => $row['errors'] !== []));
        abort_if($errorRows === [], 404);

        $rawRows = [];
        $details = [];
        foreach ($errorRows as $row) {
            $rawRows[] = $row['raw_row'] ?? array_map(
                static fn (string $field): string => (string) ($row['data'][$field] ?? ''),
                ['name', 'asset_code', 'category', 'serial_number', 'location', 'purchase_date', 'purchase_cost', 'condition', 'status', 'brand', 'model'],
            );
            $status = ($row['duplicate'] ?? false) && ($row['has_invalid'] ?? false)
                ? 'Duplicate & Invalid'
                : (($row['duplicate'] ?? false) ? 'Duplicate' : 'Invalid');
            $details[] = [
                'row' => $row['number'],
                'status' => $status,
                'errors' => implode(' | ', $row['errors']),
            ];
        }

        return XlsxTemplateBuilder::downloadErrorRows(
            filename: 'asset-import-error-rows.xlsx',
            dataSheetName: 'Assets',
            headers: ImportAssetsFromCsv::HEADERS,
            errorRows: $rawRows,
            errorDetails: $details,
        );
    }

    /** @return array{path: string, extension?: string, user_id: int}|null */
    private function stagedAssetImport(Request $request, string $token): ?array
    {
        $staged = $request->session()->get('asset_csv_imports.'.$token);

        return is_array($staged) && (int) ($staged['user_id'] ?? 0) === $request->user()->id ? $staged : null;
    }

    public function importTemplate(): StreamedResponse
    {
        $items = Category::query()->where('is_active', true)->orderBy('name')->pluck('name')->all();
        $brands = Brand::query()->where('is_active', true)->orderBy('name')->pluck('name')->all();
        $locations = Location::query()->where('is_active', true)->orderBy('name')->pluck('name')->all();

        $sampleItem = $items[0] ?? 'Laptop';
        $sampleBrand = $brands[0] ?? '';
        $sampleLocation = $locations[0] ?? '';

        return XlsxTemplateBuilder::download(
            filename: 'asset-import-template.xlsx',
            dataSheetName: 'Assets',
            headers: ['Asset', 'Asset code', 'Item', 'Serial number', 'Location', 'Purchase Date', 'Purchase Cost', 'Condition', 'Status', 'Brand', 'Model'],
            sampleRows: [
                ['Dell Latitude 5440', 'AST-9001', $sampleItem, 'SN-9001', $sampleLocation, now()->subMonth()->toDateString(), '1250.00', 'Good', 'Available', $sampleBrand, 'Latitude 5440'],
            ],
            guideTitle: 'Asset Import — Format Guide & Validation Rules',
            columnGuide: [
                ['column' => 'Asset', 'required' => 'Required', 'format' => 'Asset name, max 255 chars. Cannot start with = or @.', 'example' => 'Dell Latitude 5440'],
                ['column' => 'Asset code', 'required' => 'Required', 'format' => 'Unique asset code across the system, max 255 chars.', 'example' => 'AST-9001'],
                ['column' => 'Item', 'required' => 'Required', 'format' => 'Matched case-insensitively against active Items listed below.', 'example' => $sampleItem],
                ['column' => 'Serial number', 'required' => 'Optional', 'format' => 'Unique serial number if provided, max 255 chars.', 'example' => 'SN-9001'],
                ['column' => 'Location', 'required' => 'Optional', 'format' => 'Matched case-insensitively against active Locations listed below, or leave blank.', 'example' => $sampleLocation ?: 'Main Store'],
                ['column' => 'Purchase Date', 'required' => 'Optional', 'format' => 'Valid date in YYYY-MM-DD format (e.g. 2026-12-24), cannot be in the future.', 'example' => now()->subMonth()->toDateString()],
                ['column' => 'Purchase Cost', 'required' => 'Optional', 'format' => 'Number greater than 0 with up to 2 decimal places (no currency symbols).', 'example' => '1250.00'],
                ['column' => 'Condition', 'required' => 'Required', 'format' => 'Case-insensitive: Good, Fair, Damaged, or Under maintenance.', 'example' => 'Good'],
                ['column' => 'Status', 'required' => 'Required', 'format' => 'Case-insensitive: Available or Disposed. (Assigned assets must use Assignment workflow.)', 'example' => 'Available'],
                ['column' => 'Brand', 'required' => 'Optional', 'format' => 'Matched case-insensitively against active Brands listed below (must exist in Brand master data).', 'example' => $sampleBrand ?: 'Dell'],
                ['column' => 'Model', 'required' => 'Optional', 'format' => 'Model name/number matching the Asset, Brand, and Item, max 255 chars.', 'example' => 'Latitude 5440'],
            ],
            referenceLists: [
                'Active Items' => $items,
                'Active Locations' => $locations,
                'Active Brands' => $brands,
            ],
        );
    }

    public function export(Request $request): StreamedResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(Asset::DISPLAY_STATUSES)],
        ]);
        $assets = $this->applyAssetFilters(
            Asset::query()->with(['category', 'location']),
            $validated,
        )->lazyById(500);

        return response()->streamDownload(function () use ($assets): void {
            $stream = fopen('php://output', 'wb');

            if ($stream === false) {
                throw new RuntimeException('Unable to open the CSV output stream.');
            }

            try {
                fwrite($stream, "\xEF\xBB\xBF");
                fputcsv($stream, [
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
                ], ',', '"', '');

                foreach ($assets as $asset) {
                    fputcsv($stream, [
                        $this->spreadsheetSafeCsvValue($asset->name),
                        $this->spreadsheetSafeCsvValue($asset->asset_code),
                        $this->spreadsheetSafeCsvValue($asset->category?->name),
                        $this->spreadsheetSafeCsvValue($asset->serial_number),
                        $this->spreadsheetSafeCsvValue($asset->location?->name),
                        $this->spreadsheetSafeCsvValue($asset->purchase_date?->format('Y-m-d')),
                        $this->spreadsheetSafeCsvValue($asset->purchase_cost),
                        $this->spreadsheetSafeCsvValue(Str::headline($asset->condition)),
                        $this->spreadsheetSafeCsvValue(Str::headline($asset->display_status)),
                        $this->spreadsheetSafeCsvValue($asset->brand),
                        $this->spreadsheetSafeCsvValue($asset->model),
                    ], ',', '"', '');
                }
            } finally {
                fclose($stream);
            }
        }, 'asset-registry.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function exportPdf(Request $request): View
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer', 'exists:items,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'location_id' => ['nullable', 'integer', 'exists:locations,id'],
            'condition' => ['nullable', Rule::in(Asset::CONDITIONS)],
            'status' => ['nullable', Rule::in(Asset::DISPLAY_STATUSES)],
        ]);
        $assets = $this->applyAssetFilters(
            Asset::query()->with(['category', 'location']),
            $validated,
        )->orderBy('asset_code')->get();

        return view('admin.assets-pdf', [
            'assets' => $assets,
            'filters' => $validated,
            'generatedAt' => now(),
        ]);
    }

    public function update(Request $request, Asset $asset): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', Rule::in([$asset->status])],
            'name' => ['required', 'string', 'max:255'],
            'category_id' => ['required', Rule::exists('items', 'id')->where(
                fn ($query) => $query->where('is_active', true)->orWhere('id', $asset->category_id)
            )],
            'location_id' => ['nullable', Rule::exists('locations', 'id')->where(
                fn ($query) => $query->where('is_active', true)->orWhere('id', $asset->location_id)
            )],
            'asset_code' => ['required', 'string', 'max:255', Rule::unique('assets', 'asset_code')->ignore($asset->id)],
            'serial_number' => ['nullable', 'string', 'max:255', Rule::unique('assets', 'serial_number')->ignore($asset->id)],
            'purchase_date' => ['nullable', 'date'],
            'purchase_cost' => ['nullable', 'numeric', 'gt:0', 'max:9999999999.99'],
            'condition' => ['required', Rule::in(Asset::CONDITIONS)],
        ]);

        DB::transaction(function () use ($validated, $request, $asset): void {
            $asset = Asset::query()->lockForUpdate()->findOrFail($asset->id);
            if (array_key_exists('location_id', $validated) && (int) $validated['location_id'] !== (int) $asset->location_id) {
                throw ValidationException::withMessages(['location_id' => 'Use the assignment and return processes to change the asset location.']);
            }
            unset($validated['location_id'], $validated['status']);
            $oldStatus = $asset->status;
            $oldCondition = $asset->condition;
            abort_if(MaintenanceRecord::query()->where('asset_id', $asset->id)->whereIn('status', MaintenanceRecord::AT_IT)->exists()
                && $validated['condition'] !== 'under_maintenance', 422, 'Record the final condition through maintenance receipt confirmation.');
            $nameChanged = array_key_exists('name', $validated) && $validated['name'] !== $asset->name;
            $asset->fill([...$validated, 'updated_by' => $request->user()->id]);
            $changes = $asset->getDirty();
            $changedFields = array_values(array_diff(array_keys($changes), ['updated_by']));
            if ($nameChanged) {
                $changedFields[] = 'name';
            }

            if ($changedFields === []) {
                return;
            }

            $asset->save();
            if ($oldStatus !== $asset->status || $oldCondition !== $asset->condition) {
                AssetStatusHistory::query()->create([
                    'asset_id' => $asset->id, 'changed_by_user_id' => $request->user()->id,
                    'old_status' => $oldStatus, 'new_status' => $asset->status,
                    'old_condition' => $oldCondition, 'new_condition' => $asset->condition,
                    'changed_at' => now(), 'remarks' => 'Asset condition updated.',
                ]);
            }
            AssetActivity::query()->create([
                'asset_id' => $asset->id,
                'user_id' => $request->user()->id,
                'action_type' => 'updated',
                'previous_status' => $oldStatus, 'new_status' => $asset->status,
                'previous_condition' => $oldCondition, 'new_condition' => $asset->condition,
                'description' => "Updated {$asset->asset_code}: ".implode(', ', $changedFields).'.',
                'details' => ['changed_fields' => $changedFields],
                'occurred_at' => now(),
            ]);
        });

        return to_route('admin.dashboard')
            ->withInput([...$validated, '_method' => 'PUT', 'asset_id' => $asset->id])
            ->with('asset_form_success', 'Asset details updated.');
    }

    /**
     * @param  array{q?: string|null, category_id?: int|null, department_id?: int|null, location_id?: int|null, condition?: string|null, status?: string|null}  $filters
     */
    private function applyAssetFilters(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['q'] ?? null, function (Builder $query, string $search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('asset_code', 'like', "%{$search}%")
                        ->orWhereHas('catalogItem', fn (Builder $item) => $item->where('name', 'like', "%{$search}%"))
                        ->orWhere('serial_number', 'like', "%{$search}%")
                        ->orWhereHas('category', fn (Builder $query) => $query->where('name', 'like', "%{$search}%"));
                });
            })
            ->when($filters['category_id'] ?? null, fn (Builder $query, int $id) => $query->where('category_id', $id))
            ->when($filters['department_id'] ?? null, fn (Builder $query, int $id) => $query->forDepartment($id))
            ->when($filters['location_id'] ?? null, fn (Builder $query, int $id) => $query->where('location_id', $id))
            ->when($filters['condition'] ?? null, fn (Builder $query, string $condition) => $query->where('condition', $condition))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->filterStatus($status));
    }

    private function spreadsheetSafeCsvValue(?string $value): string
    {
        $value ??= '';

        return preg_match('/^[\t\r ]*[=+\-@]/', $value) === 1 ? "'".$value : $value;
    }
}
