<?php

namespace App\Http\Controllers\Operations;

use App\Actions\Assets\GenerateAssetCode;
use App\Actions\Assets\GenerateSerialNumber;
use App\Actions\Assets\RegisterAsset;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\InteractsWithAssetOperations;
use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetAssignment;
use App\Models\AssetPurchaseRecord;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CompanySetting;
use App\Models\ConsumableItem;
use App\Models\Department;
use App\Models\Location;
use App\Models\MaintenanceRecord;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AssetRegistryController extends Controller
{
    use InteractsWithAssetOperations;

    public function assetControllerDashboard(Request $request): View
    {
        abort_unless($request->user()->role?->slug === User::ROLE_ASSET_CONTROLLER, 403);

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'type' => ['nullable', Rule::in(['assigned', 'returned', 'transferred', 'disposed', 'status_changed', 'updated'])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $activities = AssetActivity::query()->with(['asset', 'user'])
            ->whereHas('asset')
            ->when($filters['q'] ?? null, fn (Builder $query, string $term) => $query->whereHas('asset', fn (Builder $asset) => $asset
                ->whereRaw('LOWER(asset_code) LIKE ?', ['%'.mb_strtolower($term).'%'])
                ->orWhereHas('catalogItem', fn (Builder $item) => $item->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($term).'%']))))
            ->when($filters['type'] ?? null, fn (Builder $query, string $type) => $query->where('action_type', $type))
            ->when($filters['from'] ?? null, fn (Builder $query, string $date) => $query->whereDate('occurred_at', '>=', $date))
            ->when($filters['to'] ?? null, fn (Builder $query, string $date) => $query->whereDate('occurred_at', '<=', $date))
            ->latest('occurred_at')->paginate(12)->withQueryString();

        return view('asset-controller.dashboard', [
            'totalAssets' => Asset::query()->count(),
            'availableAssets' => Asset::query()->available()->count(),
            'assignedAssets' => Asset::query()->where('status', 'assigned')->count(),
            'maintenanceAssets' => Asset::query()->where('condition', 'under_maintenance')->count(),
            'damagedAssets' => Asset::query()->where('condition', 'damaged')->count(),
            'disposedAssets' => Asset::query()->where('status', 'disposed')->count(),
            'activities' => $activities,
            'filters' => $filters,
            'user' => $request->user(),
        ]);
    }

    public function index(Request $request, GenerateAssetCode $generateAssetCode): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer', 'exists:items,id'],
            'brand_id' => ['nullable', 'integer', 'exists:brands,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'location_id' => ['nullable', 'integer', 'exists:locations,id'],
            'condition' => ['nullable', Rule::in(Asset::CONDITIONS)],
            'status' => ['nullable', Rule::in(Asset::DISPLAY_STATUSES)],
        ]);
        $assets = Asset::query()->with(['category', 'location', 'currentEmployee.department', 'assignments.employee.department', 'assignments.location.department'])
            ->with(['maintenanceRecords' => fn (HasMany $query) => $query->open()])
            ->when($filters['q'] ?? null, function (Builder $query, string $term): void {
                $query->where(function (Builder $search) use ($term): void {
                    $like = '%'.mb_strtolower($term).'%';
                    $search->whereRaw('LOWER(asset_code) LIKE ?', [$like])
                        ->orWhereHas('catalogItem', fn (Builder $item) => $item->whereRaw('LOWER(name) LIKE ?', [$like]))
                        ->orWhereRaw('LOWER(serial_number) LIKE ?', [$like])
                        ->orWhereHas('category', fn (Builder $category) => $category->whereRaw('LOWER(name) LIKE ?', [$like]));
                });
            })
            ->when($filters['category_id'] ?? null, fn (Builder $query, int $id) => $query->where('category_id', $id))
            ->when($filters['brand_id'] ?? null, fn (Builder $query, int $id) => $query->whereHas('catalogItem', fn (Builder $item) => $item->where('brand_id', $id)))
            ->when($filters['location_id'] ?? null, fn (Builder $query, int $id) => $query->where('location_id', $id))
            ->when($filters['condition'] ?? null, fn (Builder $query, string $condition) => $query->where('condition', $condition))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->filterStatus($status))
            ->when($filters['department_id'] ?? null, fn (Builder $query, int $id) => $query->forDepartment($id))
            ->orderBy('asset_code')->paginate(15)->withQueryString();

        $purchasesToRegister = AssetPurchaseRecord::query()->where('inventory_type', 'asset')->whereHas('purchaseMaster', fn (Builder $query) => $query->where('status', 'submitted'))->with(['category', 'purchaseMaster'])->withCount('registeredAssets')
            ->orderBy('id')->get()->filter(fn (AssetPurchaseRecord $purchase) => $purchase->remainingToRegister() > 0)->values();

        return view('operations.index', [
            'section' => 'assets',
            'pageTitle' => 'Asset register',
            'assets' => $assets,
            'purchasesToRegister' => $purchasesToRegister,
            'prefillPurchaseId' => $request->integer('purchase') ?: null,
            'employees' => $this->activeEmployees($request->user())->get(),
            'technicians' => User::query()->where('is_active', true)
                ->whereHas('role', fn (Builder $query) => $query->where('slug', User::ROLE_IT_TECHNICIAN))->orderBy('name')->get(),
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
            'brands' => Brand::query()->orderBy('name')->get(),
            'locations' => Location::query()->where('is_active', true)->orderBy('name')->get(),
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(),
            'filters' => $filters,
            'nextAssetCode' => $generateAssetCode->next(),
            'nextSerialNumber' => app(GenerateSerialNumber::class)->next(),
        ]);
    }

    public function create(Request $request, GenerateAssetCode $generateAssetCode, GenerateSerialNumber $generateSerialNumber): View
    {
        $this->authorizeAssetRegistry($request->user());

        $purchasesToRegister = AssetPurchaseRecord::query()
            ->where('inventory_type', 'asset')
            ->whereHas('purchaseMaster', fn (Builder $query) => $query->where('status', 'submitted'))
            ->with(['category', 'purchaseMaster'])
            ->withCount('registeredAssets')
            ->orderBy('id')
            ->get()
            ->filter(fn (AssetPurchaseRecord $purchase) => $purchase->remainingToRegister() > 0)
            ->values();

        return view('operations.asset-create', [
            'purchasesToRegister' => $purchasesToRegister,
            'prefillPurchaseId' => $request->integer('purchase') ?: null,
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
            'brands' => Brand::query()->orderBy('name')->get(),
            'locations' => Location::query()->where('is_active', true)->orderBy('name')->get(),
            'currency' => CompanySetting::query()->value('currency') ?: 'USD',
            'nextAssetCode' => $generateAssetCode->next(),
            'nextSerialNumber' => $generateSerialNumber->next(),
            'role' => $request->user()->role?->slug,
        ]);
    }

    public function stockByModel(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer', 'exists:items,id'],
            'status' => ['nullable', Rule::in(Asset::DISPLAY_STATUSES)],
            'condition' => ['nullable', Rule::in(Asset::CONDITIONS)],
        ]);
        $modelLabel = function (Asset $row): string {
            $brand = trim((string) $row->catalog_brand);
            $model = trim((string) $row->catalog_model);

            return match (true) {
                $brand === '' && $model === '' => trim((string) $row->catalog_name),
                $brand !== '' && str_starts_with(mb_strtolower($model), mb_strtolower($brand)) => $model,
                default => trim($brand.' '.$model),
            };
        };
        $stockSummary = Asset::query()->with('category')
            ->join('catalog_items as catalog', 'catalog.id', '=', 'assets.catalog_item_id')
            ->leftJoin('brands as catalog_brand', 'catalog_brand.id', '=', 'catalog.brand_id')
            ->when($filters['category_id'] ?? null, fn (Builder $query, int $id) => $query->where('assets.category_id', $id))
            ->when($filters['q'] ?? null, function (Builder $query, string $term): void {
                $like = '%'.mb_strtolower($term).'%';
                $query->where(fn (Builder $match) => $match->whereRaw('LOWER(catalog.name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(catalog_brand.name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(catalog.model) LIKE ?', [$like])
                    ->orWhereHas('category', fn (Builder $item) => $item->whereRaw('LOWER(name) LIKE ?', [$like])));
            })
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->filterStatus($status))
            ->when($filters['condition'] ?? null, fn (Builder $query, string $condition) => $query->where('condition', $condition))
            ->select(['assets.category_id', 'catalog.name as catalog_name', 'catalog_brand.name as catalog_brand', 'catalog.model as catalog_model', 'assets.status', 'assets.condition'])
            ->selectRaw('count(*) as total')
            ->groupBy('assets.category_id', 'catalog.name', 'catalog_brand.name', 'catalog.model', 'assets.status', 'assets.condition')->get()
            ->groupBy(fn (Asset $row) => $row->category_id.'|'.preg_replace('/\s+/', ' ', mb_strtolower($modelLabel($row))))
            ->map(function ($rows) use ($modelLabel) {
                $first = $rows->first();
                $count = fn (string $status) => (int) $rows->where('status', $status)->sum('total');

                return [
                    'category' => $first->category?->name ?? '—',
                    'label' => $modelLabel($first),
                    'brand' => $first->catalog_brand,
                    'model' => $first->catalog_model,
                    'available' => (int) $rows->where('status', 'available')->whereIn('condition', Asset::ASSIGNABLE_CONDITIONS)->sum('total'),
                    'assigned' => $count('assigned'),
                    'damaged' => (int) $rows->where('condition', 'damaged')->sum('total'),
                    'under_maintenance' => (int) $rows->where('condition', 'under_maintenance')->sum('total'),
                    'disposed' => $count('disposed'),
                    'in_use_total' => (int) $rows->where('status', '!=', 'disposed')->sum('total'),
                ];
            })
            ->sortBy(fn (array $row) => mb_strtolower($row['category'].' '.$row['label']))->values();

        $consumableStock = collect();
        if (! filled($filters['status'] ?? null) && ! filled($filters['condition'] ?? null)) {
            $consumableStock = ConsumableItem::query()->with(['masterItem', 'brand'])
                ->when($filters['category_id'] ?? null, fn (Builder $query, int $id) => $query
                    ->where(fn (Builder $match) => $match->where('item_id', $id)->orWhere('category_id', $id)))
                ->when($filters['q'] ?? null, function (Builder $query, string $term): void {
                    $like = '%'.mb_strtolower($term).'%';
                    $query->where(fn (Builder $match) => $match->whereRaw('LOWER(consumable_items.name) LIKE ?', [$like])
                        ->orWhereHas('masterItem', fn (Builder $item) => $item->whereRaw('LOWER(name) LIKE ?', [$like]))
                        ->orWhereHas('brand', fn (Builder $brand) => $brand->whereRaw('LOWER(name) LIKE ?', [$like])));
                })
                ->orderBy('name')->get();
        }

        return view('operations.stock-by-model', [
            'stockSummary' => $stockSummary,
            'consumableStock' => $consumableStock,
            'filters' => $filters,
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
        ]);
    }

    public function categories(): View
    {
        return view('operations.index', [
            'section' => 'categories',
            'pageTitle' => 'Items',
            'categories' => Category::query()->withCount('assets')
                ->withSum('consumableItems as consumable_stock', 'current_stock')
                ->orderBy('name')->paginate(20),
        ]);
    }

    public function store(Request $request, RegisterAsset $registerAsset): RedirectResponse
    {
        $this->authorizeAssetRegistry($request->user());
        $validated = $request->validate([
            'asset_code' => ['nullable', 'string', 'max:255', 'unique:assets,asset_code'],
            'name' => ['nullable', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:255'],
            'brand_id' => ['nullable', Rule::exists('brands', 'id')->where('is_active', true)],
            'model' => ['nullable', 'string', 'max:255'],
            'category_id' => ['nullable', Rule::exists('items', 'id')->where('is_active', true)],
            'location_id' => ['nullable', Rule::exists('locations', 'id')->where('is_active', true)],
            'serial_number' => ['nullable', 'string', 'max:255', 'unique:assets,serial_number'],
            'registration_quantity' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'registration_serial_numbers' => ['nullable', 'string', 'max:256000'],
            'unit_details' => ['nullable', 'array'],
            'unit_details.*.serial_number' => ['nullable', 'string', 'max:255'],
            'unit_details.*.location_id' => ['nullable', Rule::exists('locations', 'id')->where('is_active', true)],
            'unit_details.*.condition' => ['nullable', Rule::in(Asset::CONDITIONS)],
            'purchase_date' => ['nullable', 'date', 'before_or_equal:today'],
            'purchase_cost' => ['nullable', 'numeric', 'gt:0', 'max:9999999999.99'],
            'condition' => ['required', Rule::in(Asset::CONDITIONS)],
            'status' => ['required', Rule::in(['available'])],
            'purchase_record_id' => ['nullable', 'integer', 'exists:asset_purchase_records,id'],
            'description' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
            'remarks' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
        ]);

        $registrationQuantity = (int) ($validated['registration_quantity'] ?? 1);
        $purchaseRecordId = $validated['purchase_record_id'] ?? null;
        if (! $purchaseRecordId && (blank($validated['name'] ?? null) || blank($validated['category_id'] ?? null))) {
            throw ValidationException::withMessages(['name' => 'Asset name and item are required for standalone registration.']);
        }
        if (! $purchaseRecordId && $registrationQuantity !== 1) {
            throw ValidationException::withMessages([
                'registration_quantity' => 'Quantity can be greater than one only when registering items from a purchase record.',
            ]);
        }
        if ($registrationQuantity > 1 && filled($validated['asset_code'] ?? null)) {
            throw ValidationException::withMessages([
                'registration_quantity' => 'Leave Asset Code blank when registering multiple items. A unique code will be generated for each asset.',
            ]);
        }

        if ($registrationQuantity > 1) {
            if (filled($validated['serial_number'] ?? null)) {
                throw ValidationException::withMessages([
                    'registration_serial_numbers' => 'Use the per-unit serial number fields when registering multiple items.',
                ]);
            }
            $serialText = trim((string) ($validated['registration_serial_numbers'] ?? ''));
            $unitDetailsInput = $validated['unit_details'] ?? [];
            $hasUnitSerials = collect($unitDetailsInput)->contains(fn ($unit) => filled($unit['serial_number'] ?? null));

            if ($serialText !== '') {
                $serialNumbers = array_map('trim', preg_split('/\R/', $serialText) ?: []);
                if (count($serialNumbers) !== $registrationQuantity || in_array('', $serialNumbers, true)) {
                    throw ValidationException::withMessages([
                        'registration_serial_numbers' => "Enter exactly {$registrationQuantity} non-empty serial numbers, one per line, or leave the field empty to generate unique serial numbers automatically.",
                    ]);
                }
            } elseif ($hasUnitSerials) {
                $serialNumbers = [];
                for ($index = 0; $index < $registrationQuantity; $index++) {
                    $raw = trim((string) ($unitDetailsInput[$index]['serial_number'] ?? ''));
                    $serialNumbers[] = $raw === '' ? null : $raw;
                }
            } else {
                $serialNumbers = array_fill(0, $registrationQuantity, null);
            }

            $providedSerials = array_values(array_filter($serialNumbers, fn ($serial) => $serial !== null && $serial !== ''));
            if (count(array_unique(array_map('mb_strtolower', $providedSerials))) !== count($providedSerials)) {
                throw ValidationException::withMessages([
                    'registration_serial_numbers' => 'Each serial number must be unique.',
                ]);
            }
            if (collect($providedSerials)->contains(fn (string $serialNumber): bool => mb_strlen($serialNumber) > 255)) {
                throw ValidationException::withMessages([
                    'registration_serial_numbers' => 'Each serial number must be 255 characters or fewer.',
                ]);
            }
            if ($providedSerials !== [] && Asset::query()->whereIn(DB::raw('LOWER(serial_number)'), array_map('mb_strtolower', $providedSerials))->exists()) {
                throw ValidationException::withMessages([
                    'registration_serial_numbers' => 'One or more serial numbers are already used by another asset.',
                ]);
            }
        } else {
            if (filled($validated['registration_serial_numbers'] ?? null)) {
                throw ValidationException::withMessages([
                    'registration_serial_numbers' => 'Use the Serial Number field when registering one item.',
                ]);
            }
            $serialNumbers = [$validated['serial_number'] ?? null];
        }

        $registration = DB::transaction(function () use ($validated, $request, $registerAsset, $registrationQuantity, $purchaseRecordId, $serialNumbers): array {
            $remarks = $validated['remarks'] ?? null;
            unset($validated['remarks']);
            $purchase = null;
            if ($purchaseRecordId) {
                $purchase = AssetPurchaseRecord::query()->lockForUpdate()->findOrFail($purchaseRecordId);
                abort_unless($purchase->purchaseMaster?->status === 'submitted', 422, 'Submit the purchase draft before registering assets.');
                abort_unless($purchase->inventory_type === 'asset', 422, 'Receive consumable purchases through Consumable inventory.');
                $registered = Asset::query()->where('purchase_record_id', $purchase->id)->count() + $purchase->receivedConsumableQuantity();
                $remaining = max(0, (int) $purchase->quantity - $registered);
                if ($remaining < $registrationQuantity) {
                    throw ValidationException::withMessages([
                        'registration_quantity' => $remaining === 0
                            ? 'All items from this purchase are already registered.'
                            : "Only {$remaining} unregistered items remain in this purchase.",
                    ]);
                }
                $validated['name'] = $purchase->itemLabel();
                $validated['category_id'] = $purchase->category_id;
                $validated['brand'] = $purchase->brand;
                $validated['brand_id'] = $purchase->brand_id;
                $validated['model'] = $purchase->model;
                $validated['purchase_date'] = $purchase->purchaseMaster->received_at?->toDateString();
                $validated['purchase_cost'] = $purchase->purchase_cost;
            }
            $unitDetails = $validated['unit_details'] ?? [];
            unset($validated['registration_quantity'], $validated['registration_serial_numbers'], $validated['unit_details']);
            if (! $purchase) {
                $validated = $this->resolveBrandSelection($validated);
            }

            for ($index = 0; $index < $registrationQuantity; $index++) {
                $assetAttributes = $validated;
                $assetAttributes['serial_number'] = $serialNumbers[$index] ?? null;
                if ($registrationQuantity > 1) {
                    $assetAttributes['location_id'] = $unitDetails[$index]['location_id'] ?? $validated['location_id'] ?? null;
                    $assetAttributes['condition'] = $unitDetails[$index]['condition'] ?? $validated['condition'];
                    $assetAttributes['asset_code'] = null;
                }
                $asset = $registerAsset->handle($assetAttributes, $request->user()->id);
                if ($remarks) {
                    $activity = $asset->activities()->latest('occurred_at')->first();
                    $activity?->update(['details' => [...($activity->details ?? []), 'remarks' => $remarks]]);
                    $asset->statusHistories()->latest('changed_at')->first()?->update(['remarks' => $remarks]);
                }
            }

            return ['purchase' => $purchase?->loadCount('registeredAssets'), 'registered' => $registrationQuantity];
        });
        $purchase = $registration['purchase'];

        if ($purchase) {
            $actor = $request->user();
            app(AuditLogger::class)->record(
                actor: $actor,
                module: 'assets',
                action: 'registered',
                description: "{$actor->name} registered {$registration['registered']} assets from purchase PUR-".str_pad((string) $purchase->id, 3, '0', STR_PAD_LEFT).'.',
                subject: $purchase,
                details: ['registered_quantity' => $registration['registered'], 'total_quantity' => $purchase->quantity],
                request: $request,
            );
        }

        if ($purchase && $purchase->remainingToRegister() > 0) {
            if ($request->input('_from_page') === 'asset-create') {
                return to_route('operations.assets.create', ['purchase' => $purchase->id])
                    ->with('status', "Registered {$purchase->registered_assets_count} of {$purchase->quantity} × {$purchase->itemLabel()}. Continue registering the remaining units.");
            }

            return redirect()->to(route('operations.assets', ['purchase' => $purchase->id]).'#register-asset')
                ->with('status', "Registered {$purchase->registered_assets_count} of {$purchase->quantity} × {$purchase->itemLabel()}. Fill in the next serial number.");
        }

        return to_route('operations.assets')->with('status', $purchase
            ? "All {$purchase->quantity} × {$purchase->itemLabel()} are registered."
            : 'Asset registered successfully.');
    }

    public function update(Request $request, Asset $asset): RedirectResponse
    {
        $this->authorizeAssetRegistry($request->user());
        $validated = $request->validate([
            'status' => ['sometimes', Rule::in([$asset->status])],
            'asset_code' => ['required', 'string', 'max:255', Rule::unique('assets', 'asset_code')->ignore($asset->id)],
            'name' => ['required', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:255'],
            'brand_id' => [
                'nullable',
                Rule::exists('brands', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)
                    ->orWhere('id', $asset->brand_id ?? 0)),
            ],
            'model' => ['nullable', 'string', 'max:255'],
            'category_id' => [
                'required',
                Rule::exists('items', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)
                    ->orWhere('id', $asset->category_id)),
            ],
            'location_id' => [
                'nullable',
                Rule::exists('locations', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)
                    ->orWhere('id', $asset->location_id ?? 0)),
            ],
            'serial_number' => ['nullable', 'string', 'max:255', Rule::unique('assets', 'serial_number')->ignore($asset->id)],
            'purchase_date' => ['nullable', 'date', 'before_or_equal:today'],
            'purchase_cost' => ['nullable', 'numeric', 'gt:0', 'max:9999999999.99'],
            'condition' => ['required', Rule::in(Asset::CONDITIONS)],
            'description' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
            'remarks' => [Rule::requiredIf($request->input('condition') !== $asset->condition), 'nullable', 'string', 'min:3', 'max:'.\App\Support\TextLimits::NOTE_MAX],
        ]);

        $validated = $this->resolveBrandSelection($validated);
        DB::transaction(function () use ($asset, $validated, $request): void {
            $asset = Asset::query()->lockForUpdate()->findOrFail($asset->id);
            $remarks = $validated['remarks'] ?? null;
            unset($validated['remarks']);
            $oldStatus = $asset->status;
            $oldCondition = $asset->condition;
            if (array_key_exists('location_id', $validated) && (int) $validated['location_id'] !== (int) $asset->location_id) {
                throw ValidationException::withMessages(['location_id' => 'Use the assignment and return processes to change the asset location.']);
            }
            unset($validated['location_id'], $validated['status']);
            if ($asset->status === 'disposed') {
                foreach (['condition', 'location_id'] as $field) {
                    if (array_key_exists($field, $validated) && (string) ($validated[$field] ?? '') !== (string) ($asset->{$field} ?? '')) {
                        throw ValidationException::withMessages([
                            $field => 'A disposed asset is final; correct its disposal transaction instead of changing its current state.',
                        ]);
                    }
                }
            }
            $purchase = $asset->purchaseRecord;
            if ($purchase) {
                $purchaseFields = [
                    'name' => $purchase->itemLabel(),
                    'category_id' => $purchase->category_id,
                    'brand' => $purchase->brand,
                    'brand_id' => $purchase->brand_id,
                    'model' => $purchase->model,
                    'purchase_date' => $purchase->purchaseMaster?->received_at?->toDateString(),
                    'purchase_cost' => $purchase->purchase_cost,
                ];
                foreach ($purchaseFields as $field => $sourceValue) {
                    if (! array_key_exists($field, $validated)) {
                        continue;
                    }
                    $requestedValue = $validated[$field] ?? null;
                    $sameValue = match ($field) {
                        'category_id', 'brand_id' => (int) ($requestedValue ?? 0) === (int) ($sourceValue ?? 0),
                        'purchase_cost' => round((float) $requestedValue, 2) === round((float) $sourceValue, 2),
                        'purchase_date' => (string) ($requestedValue ?? '') === (string) ($sourceValue ?? ''),
                        default => (string) ($requestedValue ?? '') === (string) ($sourceValue ?? ''),
                    };
                    if (! $sameValue) {
                        throw ValidationException::withMessages([
                            $field => 'This value is controlled by the linked purchase record and must be retained to preserve the registration reference.',
                        ]);
                    }
                }
            }
            abort_if(MaintenanceRecord::query()->where('asset_id', $asset->id)->whereIn('status', MaintenanceRecord::AT_IT)->exists()
                && $validated['condition'] !== 'under_maintenance', 422, 'Record the final condition through maintenance receipt confirmation.');
            $descriptionChanges = array_keys(array_filter([
                'name' => (string) ($validated['name'] ?? '') !== (string) $asset->name,
                'brand_id' => (int) ($validated['brand_id'] ?? 0) !== (int) ($asset->brand_id ?? 0),
                'model' => (string) ($validated['model'] ?? '') !== (string) ($asset->model ?? ''),
            ]));
            $asset->fill([...$validated, 'updated_by' => $request->user()->id]);
            $changed = array_values(array_unique([...array_diff(array_keys($asset->getDirty()), ['updated_by']), ...$descriptionChanges]));
            if ($changed === []) {
                return;
            }
            $asset->save();
            if ($oldStatus !== $asset->status || $oldCondition !== $asset->condition) {
                $this->recordStatusChange($asset, $request, $oldStatus, $asset->status, $oldCondition, $asset->condition, $remarks);
            }
            AssetActivity::query()->create([
                'asset_id' => $asset->id,
                'user_id' => $request->user()->id,
                'action_type' => 'updated',
                'description' => "Updated {$asset->asset_code}.",
                'details' => [
                    'changed_fields' => $changed,
                    'previous_status' => $oldStatus,
                    'status' => $asset->status,
                    'previous_condition' => $oldCondition,
                    'condition' => $asset->condition,
                    'remarks' => $remarks,
                ],
                'occurred_at' => now(),
            ]);
        });

        return $this->redirectAfterAssetEdit($request, $asset, 'operations.assets', 'Asset details updated.');
    }

    public function status(Request $request): View
    {
        $this->authorizeSection($request->user(), 'status');

        $statusFilters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(Asset::DISPLAY_STATUSES)],
            'condition' => ['nullable', Rule::in(Asset::CONDITIONS)],
            'category_id' => ['nullable', 'integer'],
        ]);

        return view('operations.index', [
            'section' => 'status',
            'pageTitle' => $this->isManager($request->user()) ? 'Department assets' : 'Status & condition',
            'reportType' => 'assets',
            'maintenanceStatus' => null,
            'locations' => Location::query()->where('is_active', true)->orderBy('name')->get(),
            'assets' => Asset::query()->with(['category', 'location', 'currentEmployee.user', 'currentAssignment.location'])
                ->when($this->isManager($request->user()), fn (Builder $query) => $query->whereIn('id', $this->departmentAssetIds($request->user())))
                ->when($statusFilters['q'] ?? null, function (Builder $query, string $search): void {
                    $search = '%'.mb_strtolower($search).'%';
                    $query->where(fn (Builder $matches) => $matches
                        ->whereRaw('LOWER(asset_code) LIKE ?', [$search])
                        ->orWhereHas('catalogItem', fn (Builder $item) => $item->whereRaw('LOWER(name) LIKE ?', [$search]))
                        ->orWhereRaw("LOWER(COALESCE(serial_number, '')) LIKE ?", [$search]));
                })
                ->when($statusFilters['status'] ?? null, fn (Builder $query, string $status) => $query->filterStatus($status))
                ->when($statusFilters['condition'] ?? null, fn (Builder $query, string $condition) => $query->where('condition', $condition))
                ->when($statusFilters['category_id'] ?? null, fn (Builder $query, int $categoryId) => $query->where('category_id', $categoryId))
                ->orderBy('asset_code')->paginate(20)->withQueryString(),
            'statusFilters' => $statusFilters,
            'statusCategories' => Category::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'employees' => $this->activeEmployees($request->user())->get(),
            'departments' => Department::query()->where('is_active', true)
                ->when($this->isManager($request->user()), fn (Builder $query) => $query->whereKey($this->departmentId($request->user())))
                ->orderBy('name')->get(),
        ]);
    }

    public function updateStatus(Request $request, Asset $asset): RedirectResponse
    {
        $this->authorizeMutation($request->user(), 'status');
        $validated = $request->validate([
            'status' => ['sometimes', Rule::in(Asset::STATUSES)],
            'condition' => ['required', Rule::in(Asset::CONDITIONS)],
            'remarks' => [$request->user()->role?->slug === User::ROLE_ASSET_CONTROLLER ? 'required' : 'nullable', 'string', 'min:3', 'max:'.\App\Support\TextLimits::NOTE_MAX],
        ]);

        DB::transaction(function () use ($validated, $request, $asset): void {
            $asset = Asset::query()->lockForUpdate()->findOrFail($asset->id);
            if (isset($validated['status']) && $validated['status'] !== $asset->status) {
                throw ValidationException::withMessages(['status' => 'Asset status changes only through assignment, return, transfer, or disposal transactions.']);
            }
            abort_if($asset->status === 'disposed', 422, 'A disposed asset cannot have its condition changed.');

            abort_if(MaintenanceRecord::query()->where('asset_id', $asset->id)->whereIn('status', MaintenanceRecord::AT_IT)->exists()
                && $validated['condition'] !== 'under_maintenance', 422, 'Confirm maintenance receipt before changing the maintenance condition.');
            $oldStatus = $asset->status;
            $openAssignment = AssetAssignment::query()->where('asset_id', $asset->id)
                ->whereNull('closed_at')->lockForUpdate()->first();
            abort_if($asset->current_employee_id === null && $openAssignment && $openAssignment->assignment_type !== 'location', 422,
                'Resolve the open assignment record before changing this asset.');
            abort_if($openAssignment && ($openAssignment->assignment_type === 'location'
                ? $openAssignment->location_id !== $asset->location_id
                : $openAssignment->employee_id !== $asset->current_employee_id), 422,
                'The open assignment does not match the current asset holder.');
            $oldCondition = $asset->condition;
            $asset->update([
                'condition' => $validated['condition'],
                'updated_by' => $request->user()->id,
            ]);
            $this->recordStatusChange($asset, $request, $oldStatus, $asset->status, $oldCondition, $asset->condition, $validated['remarks'] ?? null);
            $this->recordActivity($asset, $request, 'status_changed', "Updated {$asset->asset_code} to {$asset->status} ({$asset->condition}).", [
                'previous_status' => $oldStatus,
                'status' => $asset->status,
                'previous_condition' => $oldCondition,
                'condition' => $asset->condition,
                'reason' => $validated['remarks'] ?? null,
            ]);
        });

        return $this->redirectAfterAssetEdit($request, $asset, 'operations.status', 'Asset condition updated.');
    }

    private function redirectAfterAssetEdit(Request $request, Asset $asset, string $route, string $message): RedirectResponse
    {
        $list = $request->query('list');
        if (! is_array($list) || ! isset($list['page'])) {
            return to_route($route)->with('status', $message);
        }

        $filters = array_intersect_key($list, array_flip([
            'q', 'category_id', 'brand_id', 'department_id', 'location_id', 'condition', 'status', 'page',
        ]));

        return to_route($route, array_filter($filters, 'is_scalar'))
            ->with('status', $message)
            ->with('edited_asset_id', $asset->id)
            ->withFragment('asset-row-'.$asset->id);
    }

    private function authorizeAssetRegistry(User $user): void
    {
        abort_unless($user->hasPermission('assets.manage'), 403);
    }
}
