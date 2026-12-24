<?php

namespace App\Http\Controllers;

use App\Http\Requests\MasterData\SaveCatalogEntryRequest;
use App\Models\Brand;
use App\Models\CompanySetting;
use App\Models\User;
use App\Services\Admin\MasterDataService;
use App\Support\RecordDeletionGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class BrandController extends Controller
{
    public function __construct(private readonly MasterDataService $masterData) {}

    public function options(): JsonResponse
    {
        return response()->json(Brand::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']));
    }

    public function index(Request $request): View
    {
        abort_unless($request->user()->hasPermission('assets.manage'), 403);
        $search = trim((string) $request->query('q', ''));
        $brandId = $request->query('brand_id');
        abort_if($brandId !== null && $brandId !== '' && (! is_string($brandId) || ! ctype_digit($brandId) || ! Brand::query()->whereKey($brandId)->exists()), 404);
        $status = $request->query('status', 'all');
        abort_unless(in_array($status, ['all', 'active', 'inactive'], true), 404);

        return view('operations.brands', [
            'brands' => Brand::query()->withCount(['assets', 'purchaseItems', 'consumableItems'])
                ->withSum('assets as registered_asset_cost', 'purchase_cost')
                ->withSum('purchaseItems as purchased_units', 'quantity')
                ->when($search !== '', fn ($q) => $q->where('normalized_name', 'like', '%'.Brand::normalize($search).'%'))
                ->when($brandId, fn ($q) => $q->whereKey($brandId))
                ->when($status !== 'all', fn ($q) => $q->where('is_active', $status === 'active'))
                ->latest('id')->paginate(20)->withQueryString(),
            'brandOptions' => Brand::query()->orderBy('name')->pluck('name', 'id')->all(),
            'selectedBrandId' => $brandId,
            'status' => $status,
            'currency' => CompanySetting::query()->value('currency') ?: 'USD',
            'purchaseValues' => DB::table('asset_purchase_records')
                ->join('catalog_items', 'catalog_items.id', '=', 'asset_purchase_records.catalog_item_id')
                ->whereNull('asset_purchase_records.deleted_at')
                ->whereNotNull('catalog_items.brand_id')
                ->selectRaw('catalog_items.brand_id, SUM(asset_purchase_records.quantity * asset_purchase_records.purchase_cost) as total')
                ->groupBy('catalog_items.brand_id')->pluck('total', 'catalog_items.brand_id'),
        ]);
    }

    public function store(SaveCatalogEntryRequest $request): RedirectResponse|JsonResponse
    {
        $data = $request->validated();
        [$data['name'], $data['normalized_name']] = $this->masterData->ensureUniqueNormalizedName(
            Brand::class,
            $data['name'],
            'Enter a brand name.',
            'This brand already exists.',
        );

        $brand = Brand::query()->create($data);
        if ($request->expectsJson()) {
            return response()->json(['id' => $brand->id, 'name' => $brand->name], 201);
        }

        return to_route('operations.brands')->with('status', 'Brand created.');
    }

    public function update(SaveCatalogEntryRequest $request, Brand $brand): RedirectResponse
    {
        abort_unless($request->user()->role?->slug === User::ROLE_ADMIN, 403);
        $data = $request->validated();
        [$data['name'], $data['normalized_name']] = $this->masterData->ensureUniqueNormalizedName(
            Brand::class,
            $data['name'],
            'Enter a brand name.',
            'This brand already exists.',
            $brand->id,
        );

        if ($brand->is_active && ! (bool) $data['is_active']) {
            $this->masterData->assertCanDeactivate(RecordDeletionGuard::brandBlockingReason($brand));
        }
        $brand->update($data);

        return to_route('operations.brands')->with('status', 'Brand updated.');
    }

    public function toggle(Request $request, Brand $brand): RedirectResponse
    {
        abort_unless($request->user()->role?->slug === User::ROLE_ADMIN, 403);
        if ($brand->is_active) {
            $this->masterData->assertCanDeactivate(RecordDeletionGuard::brandBlockingReason($brand));
        }
        $brand->update(['is_active' => ! $brand->is_active]);

        return to_route('operations.brands')->with('status', $brand->is_active ? 'Brand activated.' : 'Brand deactivated.');
    }
}
