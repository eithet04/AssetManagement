<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\InteractsWithAssetOperations;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CompanySetting;
use App\Models\PurchaseMaster;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PurchaseController extends Controller
{
    use InteractsWithAssetOperations;

    public function index(Request $request): View
    {
        $this->authorizeSection($request->user(), 'purchases');

        $purchaseFilters = [
            'q' => trim((string) $request->query('q', '')),
            'supplier_id' => $request->query('supplier_id', ''),
            'brand_id' => $request->query('brand_id', ''),
            'inventory_type' => in_array($request->query('inventory_type'), ['asset', 'consumable'], true)
                ? (string) $request->query('inventory_type')
                : '',
        ];

        $purchaseVouchers = PurchaseMaster::query()
            ->where('status', 'submitted')
            ->whereHas('items')
            ->with([
                'recordedBy',
                'items' => fn (HasMany $query) => $query
                    ->with(['category'])
                    ->withCount('registeredAssets')
                    ->orderBy('id'),
            ])
            ->when($purchaseFilters['q'] !== '', function (Builder $query) use ($purchaseFilters): void {
                $like = '%'.mb_strtolower($purchaseFilters['q']).'%';
                $query->where(function (Builder $search) use ($like): void {
                    $search->whereRaw("LOWER(COALESCE(supplier, '')) LIKE ?", [$like])
                        ->orWhereRaw("LOWER(COALESCE(purchase_order_reference, '')) LIKE ?", [$like])
                        ->orWhereRaw("LOWER(COALESCE(notes, '')) LIKE ?", [$like])
                        ->orWhereHas('items', fn (Builder $items) => $items
                            ->whereHas('catalogItem', fn (Builder $item) => $item
                                ->whereRaw('LOWER(name) LIKE ?', [$like])
                                ->orWhereRaw("LOWER(COALESCE(model, '')) LIKE ?", [$like]))
                            ->orWhereHas('category', fn (Builder $category) => $category->whereRaw('LOWER(name) LIKE ?', [$like])));
                });
            })
            ->when($purchaseFilters['brand_id'] !== '', fn (Builder $query) => $query->whereHas('items.catalogItem', fn (Builder $item) => $item->where('brand_id', $purchaseFilters['brand_id'])))
            ->when((int) $purchaseFilters['supplier_id'] > 0, fn (Builder $query) => $query->where('supplier_id', (int) $purchaseFilters['supplier_id']))
            ->when($purchaseFilters['inventory_type'] !== '', fn (Builder $query) => $query->whereHas('items', fn (Builder $items) => $items->where('inventory_type', $purchaseFilters['inventory_type'])))
            ->latest('received_at')
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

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
            'purchaseVouchers' => $purchaseVouchers,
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

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeMutation($request->user(), 'purchases');
        if ($request->input('save_action') === 'draft') {
            $draftInput = $request->validate([
                'draft_id' => ['nullable', 'integer', 'exists:purchase_masters,id'],
                'supplier_id' => ['nullable', 'integer', Rule::exists('suppliers', 'id')->where('is_active', true)],
                'received_at' => ['nullable', 'date', 'before_or_equal:today'],
                'purchase_order_reference' => ['nullable', 'string', 'max:255'],
                'payment_method' => ['nullable', Rule::in(['cash', 'bank_transfer', 'card', 'cheque', 'other'])],
                'discount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
                'notes' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
                'items' => ['nullable', 'array', 'max:100'],
                'invoice' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            ]);
            DB::transaction(function () use ($request, $draftInput): PurchaseMaster {
                $master = isset($draftInput['draft_id'])
                    ? PurchaseMaster::query()->lockForUpdate()->findOrFail($draftInput['draft_id'])
                    : new PurchaseMaster;
                if ($master->exists && ($master->status !== 'draft' || $master->recorded_by_user_id !== $request->user()->id)) {
                    abort(403);
                }
                $supplier = isset($draftInput['supplier_id']) ? Supplier::query()->findOrFail($draftInput['supplier_id']) : null;
                $master->fill([
                    'recorded_by_user_id' => $request->user()->id,
                    'supplier_id' => $supplier?->id,
                    'supplier' => $supplier?->name,
                    'received_at' => $draftInput['received_at'] ?? null,
                    'purchase_order_reference' => $draftInput['purchase_order_reference'] ?? null,
                    'payment_method' => $draftInput['payment_method'] ?? null,
                    'discount' => $draftInput['discount'] ?? 0,
                    'notes' => $draftInput['notes'] ?? null,
                    'status' => 'draft',
                    'draft_payload' => ['items' => $request->input('items', [])],
                    'invoice_path' => $request->file('invoice')?->store('asset-invoices', 'local') ?? $master->invoice_path,
                ]);
                $master->save();

                return $master;
            });

            return to_route('operations.purchases')->with('status', 'Purchase draft saved. You can continue it from the purchases page.');
        }

        if (! $request->has('items') && $request->filled('item_name')) {
            $request->merge(['items' => [[
                'item_name' => $request->input('item_name'),
                'inventory_type' => $request->input('inventory_type', 'asset'),
                'category_id' => $request->input('category_id'),
                'brand' => $request->input('brand'),
                'brand_id' => $request->input('brand_id'),
                'model' => $request->input('model'),
                'quantity' => $request->input('quantity'),
                'purchase_cost' => $request->input('purchase_cost'),
                'description' => $request->input('description'),
            ]]]);
        }

        $validated = $request->validate([
            'draft_id' => ['nullable', 'integer', 'exists:purchase_masters,id'],
            'save_action' => ['nullable', Rule::in(['draft', 'submit'])],
            'supplier_id' => [$request->boolean('master_only') ? 'required' : 'nullable', 'integer', Rule::exists('suppliers', 'id')->where('is_active', true)],
            'supplier' => [$request->boolean('master_only') ? 'prohibited' : 'nullable', 'required_without:supplier_id', 'string', 'max:255'],
            'purchase_order_reference' => ['nullable', 'string', 'max:255'],
            'payment_method' => ['nullable', Rule::in(['cash', 'bank_transfer', 'card', 'cheque', 'other'])],
            'discount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'notes' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
            'received_at' => ['required', 'date', 'before_or_equal:today'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.category_id' => ['required', Rule::exists('items', 'id')->where('is_active', true)],
            'items.*.inventory_type' => ['sometimes', Rule::in(['asset', 'consumable'])],
            'items.*.item_name' => [$request->boolean('master_only') ? 'prohibited' : 'required_unless:items.*.inventory_type,consumable', 'nullable', 'string', 'max:255'],
            'items.*.brand' => ['nullable', 'string', 'max:255'],
            'items.*.brand_id' => ['nullable', Rule::exists('brands', 'id')->where('is_active', true)],
            'items.*.model' => ['nullable', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'items.*.purchase_cost' => ['required', 'numeric', 'decimal:0,2', $request->boolean('master_only') ? 'gt:0' : 'min:0', 'max:9999999999.99'],
            'items.*.description' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
            'invoice' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);

        $subtotalCents = collect($validated['items'])->sum(fn (array $item): int => (int) round((float) $item['purchase_cost'] * 100) * (int) $item['quantity']);
        if ((int) round((float) ($validated['discount'] ?? 0) * 100) > $subtotalCents) {
            throw ValidationException::withMessages(['discount' => 'Discount cannot exceed the subtotal.']);
        }

        $purchase = DB::transaction(function () use ($validated, $request): PurchaseMaster {
            $supplier = isset($validated['supplier_id'])
                ? Supplier::query()->findOrFail($validated['supplier_id'])
                : Supplier::resolveOrCreate($validated['supplier']);
            if (! $supplier->is_active) {
                throw ValidationException::withMessages(['supplier_id' => 'Select an active supplier.']);
            }
            $draft = isset($validated['draft_id']) ? PurchaseMaster::query()->lockForUpdate()->findOrFail($validated['draft_id']) : null;
            if ($draft && ($draft->status !== 'draft' || $draft->recorded_by_user_id !== $request->user()->id)) {
                abort(403);
            }
            $master = $draft ?? new PurchaseMaster;
            $master->fill([
                'supplier_id' => $supplier->id,
                'supplier' => $supplier->name,
                'purchase_order_reference' => $validated['purchase_order_reference'] ?? null,
                'payment_method' => $validated['payment_method'] ?? null,
                'discount' => $validated['discount'] ?? 0,
                'notes' => $validated['notes'] ?? null,
                'status' => 'submitted',
                'draft_payload' => null,
                'received_at' => $validated['received_at'],
                'recorded_by_user_id' => $request->user()->id,
                'invoice_path' => $request->file('invoice')?->store('asset-invoices', 'local') ?? $draft?->invoice_path,
            ]);
            $master->save();
            if ($draft) {
                $master->items()->delete();
            }
            foreach ($validated['items'] as $item) {
                if ($request->boolean('master_only') || ($item['inventory_type'] ?? 'asset') === 'consumable') {
                    $item['item_name'] = Category::query()->findOrFail($item['category_id'])->name;
                }
                $master->items()->create($this->resolveBrandSelection($item));
            }

            return $master->load('items');
        });

        if ($purchase->status === 'submitted') {
            $this->notifyRoleUsers(
                'purchase_recorded',
                'Purchased items ready for inventory',
                count($purchase->items).' purchase items from '.$purchase->supplier.' are ready for asset registration or stock receipt.',
                route('operations.purchases'),
                ['purchase_master_id' => $purchase->id, 'item_count' => $purchase->items->count()],
                [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER],
            );
        }

        return to_route('operations.purchases')->with('status', $purchase->status === 'draft'
            ? 'Purchase saved as draft. Open it from the purchases list to finish it.'
            : 'Purchase submitted. Register asset units or receive consumable stock from each item line.');
    }

    public function show(Request $request, PurchaseMaster $purchaseMaster): View
    {
        $this->authorizeSection($request->user(), 'purchases');
        abort_unless($purchaseMaster->status === 'submitted', 404);

        $purchaseMaster->load([
            'recordedBy',
            'items' => fn (HasMany $query) => $query
                ->with(['category'])
                ->withCount('registeredAssets')
                ->orderBy('id'),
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
