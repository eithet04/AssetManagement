<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\InteractsWithAssetOperations;
use App\Http\Requests\Purchases\StorePurchaseRequest;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CompanySetting;
use App\Models\PurchaseMaster;
use App\Models\Supplier;
use App\Services\Purchases\PurchaseService;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PurchaseController extends Controller
{
    use InteractsWithAssetOperations;

    public function __construct(private readonly PurchaseService $purchases) {}

    public function index(Request $request): View
    {
        $this->authorizeSection($request->user(), 'purchases');

        $purchaseFilters = [
            'q' => trim((string) $request->query('q', '')),
            'supplier_id' => (string) $request->query('supplier_id', ''),
            'brand_id' => (string) $request->query('brand_id', ''),
            'inventory_type' => in_array($request->query('inventory_type'), ['asset', 'consumable'], true)
                ? (string) $request->query('inventory_type')
                : '',
        ];

        return view('operations.index', [
            'section' => 'purchases',
            'pageTitle' => 'Purchases',
            'reportType' => 'assets',
            'maintenanceStatus' => null,
            'currency' => CompanySetting::query()->value('currency') ?: 'USD',
            'purchaseFilters' => $purchaseFilters,
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
            'brands' => Brand::query()->orderBy('name')->get(),
            'suppliers' => Supplier::query()->orderBy('name')->get(),
            'drafts' => PurchaseMaster::query()->where('status', 'draft')->where('recorded_by_user_id', $request->user()->id)->latest()->get(),
            'purchaseVouchers' => $this->purchases->paginateVouchers($purchaseFilters),
        ]);
    }

    public function create(Request $request): View
    {
        $this->authorizeSection($request->user(), 'purchases');

        $draft = $request->integer('draft') ? PurchaseMaster::query()->with('items')->findOrFail($request->integer('draft')) : null;
        if ($draft && ($draft->status !== 'draft' || $draft->recorded_by_user_id !== $request->user()->id)) {
            abort(403);
        }

        return view('operations.purchase-create', [
            'draft' => $draft,
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
            'brands' => Brand::query()->orderBy('name')->get(),
            'suppliers' => Supplier::query()->where('is_active', true)->orderBy('name')->get(),
            'currency' => CompanySetting::query()->value('currency') ?: 'USD',
            'recordedBy' => $request->user(),
            'role' => $request->user()->role?->slug,
        ]);
    }

    public function store(StorePurchaseRequest $request): RedirectResponse
    {
        if ($request->input('save_action') === 'draft') {
            $this->purchases->saveDraft(
                $request->validated(),
                $request->input('items', []),
                $request->file('invoice'),
                $request->user(),
            );

            return to_route('operations.purchases')
                ->with('status', 'Purchase draft saved. You can continue it from the purchases page.');
        }

        $this->purchases->submit(
            $request->validated(),
            $request->file('invoice'),
            $request->boolean('master_only'),
            $request->user(),
        );

        return to_route('operations.purchases')
            ->with('status', 'Purchase submitted. Register asset units or receive consumable stock from each item line.');
    }

    public function show(Request $request, PurchaseMaster $purchaseMaster): View
    {
        $this->authorizeSection($request->user(), 'purchases');
        abort_unless($purchaseMaster->status === 'submitted', 404);

        $purchaseMaster->load([
            'recordedBy',
            'items' => fn (HasMany $query) => $query->with(['category'])->withCount('registeredAssets')->orderBy('id'),
        ]);

        return view('operations.purchase-show', [
            'master' => $purchaseMaster,
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
            'brands' => Brand::query()->orderBy('name')->get(),
            'suppliers' => Supplier::query()->orderBy('name')->get(),
            'currency' => CompanySetting::query()->value('currency') ?: 'USD',
            'role' => $request->user()->role?->slug,
        ]);
    }
}
