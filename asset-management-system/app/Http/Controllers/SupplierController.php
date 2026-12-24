<?php

namespace App\Http\Controllers;

use App\Http\Requests\MasterData\SaveCatalogEntryRequest;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Admin\MasterDataService;
use App\Support\RecordDeletionGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SupplierController extends Controller
{
    public function __construct(private readonly MasterDataService $masterData) {}

    public function index(Request $request): View
    {
        abort_unless($request->user()->hasPermission('assets.manage'), 403);
        $supplierId = $request->query('supplier_id');
        abort_if($supplierId !== null && $supplierId !== '' && (! is_string($supplierId) || ! ctype_digit($supplierId) || ! Supplier::query()->whereKey($supplierId)->exists()), 404);
        $status = $request->query('status', 'all');
        abort_unless(in_array($status, ['all', 'active', 'inactive'], true), 404);

        return view('operations.suppliers', [
            'suppliers' => Supplier::query()->withCount('purchaseMasters')
                ->when($supplierId, fn ($query) => $query->whereKey($supplierId))
                ->when($status !== 'all', fn ($query) => $query->where('is_active', $status === 'active'))
                ->orderBy('name')->paginate(20)->withQueryString(),
            'supplierOptions' => Supplier::query()->orderBy('name')->pluck('name', 'id')->all(),
            'selectedSupplierId' => $supplierId,
            'status' => $status,
        ]);
    }

    public function store(SaveCatalogEntryRequest $request): RedirectResponse
    {
        $data = $request->validated();
        [$data['name'], $data['normalized_name']] = $this->masterData->ensureUniqueNormalizedName(
            Supplier::class,
            $data['name'],
            'Enter a supplier name.',
            'This supplier already exists.',
        );
        Supplier::query()->create($data);

        return to_route('operations.suppliers')->with('status', 'Supplier created.');
    }

    public function update(SaveCatalogEntryRequest $request, Supplier $supplier): RedirectResponse
    {
        abort_unless($request->user()->role?->slug === User::ROLE_ADMIN, 403);
        $data = $request->validated();
        [$data['name'], $data['normalized_name']] = $this->masterData->ensureUniqueNormalizedName(
            Supplier::class,
            $data['name'],
            'Enter a supplier name.',
            'This supplier already exists.',
            $supplier->getKey(),
        );

        if ($supplier->is_active && ! (bool) $data['is_active']) {
            $this->masterData->assertCanDeactivate(RecordDeletionGuard::supplierBlockingReason($supplier));
        }
        $supplier->update($data);

        return to_route('operations.suppliers')->with('status', 'Supplier updated.');
    }

    public function toggle(Request $request, Supplier $supplier): RedirectResponse
    {
        abort_unless($request->user()->role?->slug === User::ROLE_ADMIN, 403);
        if ($supplier->is_active) {
            $this->masterData->assertCanDeactivate(RecordDeletionGuard::supplierBlockingReason($supplier));
        }
        $supplier->update(['is_active' => ! $supplier->is_active]);

        return to_route('operations.suppliers')->with('status', $supplier->is_active ? 'Supplier activated.' : 'Supplier deactivated.');
    }
}
