<?php

namespace App\Http\Controllers\Operations;

use App\Actions\Assets\GenerateAssetCode;
use App\Actions\Assets\GenerateSerialNumber;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\InteractsWithAssetOperations;
use App\Http\Requests\Assets\StoreAssetRequest;
use App\Http\Requests\Assets\UpdateAssetRequest;
use App\Http\Requests\Assets\UpdateAssetStatusRequest;
use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CompanySetting;
use App\Models\Department;
use App\Models\Location;
use App\Models\User;
use App\Services\Assets\AssetRegistryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * HTTP endpoints for the Asset Register, Stock by Model, Status & Condition,
 * and Asset Controller dashboard. Business rules live in AssetRegistryService.
 */
class AssetRegistryController extends Controller
{
    use InteractsWithAssetOperations;

    public function __construct(
        private readonly AssetRegistryService $registry,
    ) {}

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
            ->latest('occurred_at')
            ->paginate(12)
            ->withQueryString();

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

    public function index(Request $request, GenerateAssetCode $generateAssetCode, GenerateSerialNumber $generateSerialNumber): View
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

        $assets = Asset::query()
            ->with(['category', 'location', 'currentEmployee.department', 'assignments.employee.department', 'assignments.location.department'])
            ->with(['maintenanceRecords' => fn (HasMany $query) => $query->open()])
            ->when($filters['q'] ?? null, function (Builder $query, string $term): void {
                $like = '%'.mb_strtolower($term).'%';
                $query->where(fn (Builder $search) => $search
                    ->whereRaw('LOWER(asset_code) LIKE ?', [$like])
                    ->orWhereHas('catalogItem', fn (Builder $item) => $item->whereRaw('LOWER(name) LIKE ?', [$like]))
                    ->orWhereRaw('LOWER(serial_number) LIKE ?', [$like])
                    ->orWhereHas('category', fn (Builder $category) => $category->whereRaw('LOWER(name) LIKE ?', [$like])));
            })
            ->when($filters['category_id'] ?? null, fn (Builder $query, int $id) => $query->where('category_id', $id))
            ->when($filters['brand_id'] ?? null, fn (Builder $query, int $id) => $query->whereHas('catalogItem', fn (Builder $item) => $item->where('brand_id', $id)))
            ->when($filters['location_id'] ?? null, fn (Builder $query, int $id) => $query->where('location_id', $id))
            ->when($filters['condition'] ?? null, fn (Builder $query, string $condition) => $query->where('condition', $condition))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->filterStatus($status))
            ->when($filters['department_id'] ?? null, fn (Builder $query, int $id) => $query->forDepartment($id))
            ->orderBy('asset_code')
            ->paginate(15)
            ->withQueryString();

        return view('operations.index', [
            'section' => 'assets',
            'pageTitle' => 'Asset register',
            'assets' => $assets,
            'purchasesToRegister' => $this->registry->pendingPurchaseRegistrations(),
            'prefillPurchaseId' => $request->integer('purchase') ?: null,
            'employees' => $this->activeEmployees($request->user())->get(),
            'technicians' => User::query()->where('is_active', true)
                ->whereHas('role', fn (Builder $query) => $query->where('slug', User::ROLE_IT_TECHNICIAN))
                ->orderBy('name')
                ->get(),
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
            'brands' => Brand::query()->orderBy('name')->get(),
            'locations' => Location::query()->where('is_active', true)->orderBy('name')->get(),
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(),
            'filters' => $filters,
            'nextAssetCode' => $generateAssetCode->next(),
            'nextSerialNumber' => $generateSerialNumber->next(),
        ]);
    }

    public function create(Request $request, GenerateAssetCode $generateAssetCode, GenerateSerialNumber $generateSerialNumber): View
    {
        abort_unless($request->user()->hasPermission('assets.manage'), 403);

        return view('operations.asset-create', [
            'purchasesToRegister' => $this->registry->pendingPurchaseRegistrations(),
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

        return view('operations.stock-by-model', [
            ...$this->registry->stockByModel($filters),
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
                ->orderBy('name')
                ->paginate(20),
        ]);
    }

    public function store(StoreAssetRequest $request): RedirectResponse
    {
        $registration = $this->registry->register($request->validated(), $request->user(), $request);
        $purchase = $registration['purchase'];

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

    public function update(UpdateAssetRequest $request, Asset $asset): RedirectResponse
    {
        $this->registry->updateDetails($asset, $request->validated(), $request->user());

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
                    $like = '%'.mb_strtolower($search).'%';
                    $query->where(fn (Builder $matches) => $matches
                        ->whereRaw('LOWER(asset_code) LIKE ?', [$like])
                        ->orWhereHas('catalogItem', fn (Builder $item) => $item->whereRaw('LOWER(name) LIKE ?', [$like]))
                        ->orWhereRaw("LOWER(COALESCE(serial_number, '')) LIKE ?", [$like]));
                })
                ->when($statusFilters['status'] ?? null, fn (Builder $query, string $status) => $query->filterStatus($status))
                ->when($statusFilters['condition'] ?? null, fn (Builder $query, string $condition) => $query->where('condition', $condition))
                ->when($statusFilters['category_id'] ?? null, fn (Builder $query, int $categoryId) => $query->where('category_id', $categoryId))
                ->orderBy('asset_code')
                ->paginate(20)
                ->withQueryString(),
            'statusFilters' => $statusFilters,
            'statusCategories' => Category::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'employees' => $this->activeEmployees($request->user())->get(),
            'departments' => Department::query()->where('is_active', true)
                ->when($this->isManager($request->user()), fn (Builder $query) => $query->whereKey($this->departmentId($request->user())))
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function updateStatus(UpdateAssetStatusRequest $request, Asset $asset): RedirectResponse
    {
        $this->registry->updateCondition($asset, $request->validated(), $request->user());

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
}
