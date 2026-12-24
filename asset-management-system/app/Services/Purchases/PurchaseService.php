<?php

namespace App\Services\Purchases;

use App\Models\Asset;
use App\Models\AssetPurchaseRecord;
use App\Models\Brand;
use App\Models\Category;
use App\Models\PurchaseMaster;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Assets\AssetHistoryService;
use App\Support\TextLimits;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Business logic for purchase vouchers (drafts, submissions, line edits, and protected deletion).
 */
class PurchaseService
{
    public function __construct(private readonly AssetHistoryService $history) {}

    /**
     * @param  array<string, string>  $filters
     */
    public function paginateVouchers(array $filters): LengthAwarePaginator
    {
        return PurchaseMaster::query()
            ->where('status', 'submitted')
            ->whereHas('items')
            ->with([
                'recordedBy',
                'items' => fn (HasMany $query) => $query
                    ->with(['category'])
                    ->withCount('registeredAssets')
                    ->orderBy('id'),
            ])
            ->when($filters['q'] !== '', function (Builder $query) use ($filters): void {
                $like = '%'.mb_strtolower($filters['q']).'%';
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
            ->when($filters['brand_id'] !== '', fn (Builder $query) => $query->whereHas('items.catalogItem', fn (Builder $item) => $item->where('brand_id', $filters['brand_id'])))
            ->when((int) $filters['supplier_id'] > 0, fn (Builder $query) => $query->where('supplier_id', (int) $filters['supplier_id']))
            ->when($filters['inventory_type'] !== '', fn (Builder $query) => $query->whereHas('items', fn (Builder $items) => $items->where('inventory_type', $filters['inventory_type'])))
            ->latest('received_at')
            ->latest('id')
            ->paginate(20)
            ->withQueryString();
    }

    /**
     * @param  array<string, mixed>  $draftInput
     * @param  array<int, mixed>  $rawItems
     */
    public function saveDraft(array $draftInput, array $rawItems, ?UploadedFile $invoice, User $actor): PurchaseMaster
    {
        return DB::transaction(function () use ($draftInput, $rawItems, $invoice, $actor): PurchaseMaster {
            $master = isset($draftInput['draft_id'])
                ? PurchaseMaster::query()->lockForUpdate()->findOrFail($draftInput['draft_id'])
                : new PurchaseMaster;

            if ($master->exists && ($master->status !== 'draft' || $master->recorded_by_user_id !== $actor->id)) {
                abort(403);
            }

            $supplier = isset($draftInput['supplier_id']) ? Supplier::query()->findOrFail($draftInput['supplier_id']) : null;
            $master->fill([
                'recorded_by_user_id' => $actor->id,
                'supplier_id' => $supplier?->id,
                'supplier' => $supplier?->name,
                'received_at' => $draftInput['received_at'] ?? null,
                'purchase_order_reference' => $draftInput['purchase_order_reference'] ?? null,
                'payment_method' => $draftInput['payment_method'] ?? null,
                'discount' => $draftInput['discount'] ?? 0,
                'notes' => $draftInput['notes'] ?? null,
                'status' => 'draft',
                'draft_payload' => ['items' => $rawItems],
                'invoice_path' => $invoice?->store('asset-invoices', 'local') ?? $master->invoice_path,
            ]);
            $master->save();

            return $master;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function submit(array $validated, ?UploadedFile $invoice, bool $masterOnly, User $actor): PurchaseMaster
    {
        $subtotalCents = collect($validated['items'])->sum(fn (array $item): int => (int) round((float) $item['purchase_cost'] * 100) * (int) $item['quantity']);
        if ((int) round((float) ($validated['discount'] ?? 0) * 100) > $subtotalCents) {
            throw ValidationException::withMessages(['discount' => 'Discount cannot exceed the subtotal.']);
        }

        $purchase = DB::transaction(function () use ($validated, $invoice, $masterOnly, $actor): PurchaseMaster {
            $supplier = isset($validated['supplier_id'])
                ? Supplier::query()->findOrFail($validated['supplier_id'])
                : Supplier::resolveOrCreate($validated['supplier']);
            if (! $supplier->is_active) {
                throw ValidationException::withMessages(['supplier_id' => 'Select an active supplier.']);
            }

            $draft = isset($validated['draft_id']) ? PurchaseMaster::query()->lockForUpdate()->findOrFail($validated['draft_id']) : null;
            if ($draft && ($draft->status !== 'draft' || $draft->recorded_by_user_id !== $actor->id)) {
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
                'recorded_by_user_id' => $actor->id,
                'invoice_path' => $invoice?->store('asset-invoices', 'local') ?? $draft?->invoice_path,
            ]);
            $master->save();

            if ($draft) {
                $master->items()->delete();
            }

            foreach ($validated['items'] as $item) {
                if ($masterOnly || ($item['inventory_type'] ?? 'asset') === 'consumable') {
                    $item['item_name'] = Category::query()->findOrFail($item['category_id'])->name;
                }
                $master->items()->create($this->resolveBrandSelection($item));
            }

            return $master->load('items');
        });

        $this->history->notifyRoleUsers(
            'purchase_recorded',
            'Purchased items ready for inventory',
            count($purchase->items).' purchase items from '.$purchase->supplier.' are ready for asset registration or stock receipt.',
            route('operations.purchases'),
            ['purchase_master_id' => $purchase->id, 'item_count' => $purchase->items->count()],
            [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER],
        );

        return $purchase;
    }

    public function updateLineItem(Request $request, int $recordId): void
    {
        DB::transaction(function () use ($request, $recordId): void {
            $purchase = AssetPurchaseRecord::query()->withCount('registeredAssets')->lockForUpdate()->findOrFail($recordId);
            $registeredAssets = $purchase->registeredAssets()->lockForUpdate()->get();
            $receivedQuantity = $purchase->receivedConsumableQuantity();
            $allocated = $registeredAssets->count() + $receivedQuantity;

            $validated = $request->validate([
                'supplier_id' => [
                    'nullable',
                    'required_without:supplier',
                    'integer',
                    Rule::exists('suppliers', 'id')->where(fn ($query) => $query
                        ->where('is_active', true)->orWhere('id', $purchase->purchaseMaster->supplier_id)),
                ],
                'supplier' => ['nullable', 'required_without:supplier_id', 'string', 'max:255'],
                'purchase_order_reference' => ['nullable', 'string', 'max:255'],
                'received_at' => ['required', 'date', 'before_or_equal:today'],
                'category_id' => ['required', Rule::exists('items', 'id')->where('is_active', true)],
                'inventory_type' => ['sometimes', Rule::in(['asset', 'consumable'])],
                'item_name' => ['required', 'string', 'max:255'],
                'brand' => ['nullable', 'string', 'max:255'],
                'brand_id' => ['nullable', Rule::exists('brands', 'id')],
                'model' => ['nullable', 'string', 'max:255'],
                'quantity' => ['required', 'integer', 'min:'.max(1, $allocated), 'max:1000'],
                'purchase_cost' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
                'description' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
            ], [
                'quantity.min' => "{$allocated} units from this purchase are already registered or received, so the quantity cannot be lower.",
            ]);

            $supplier = isset($validated['supplier_id'])
                ? Supplier::query()->findOrFail($validated['supplier_id'])
                : Supplier::resolveOrCreate($validated['supplier']);
            if (! $supplier->is_active && (int) $supplier->getKey() !== (int) $purchase->purchaseMaster->supplier_id) {
                throw ValidationException::withMessages(['supplier_id' => 'Select an active supplier.']);
            }
            $validated['supplier_id'] = $supplier->id;
            $validated['supplier'] = (int) $supplier->getKey() === (int) $purchase->purchaseMaster->supplier_id
                ? $purchase->purchaseMaster->supplier
                : $supplier->name;

            $this->guardAllocatedPurchaseMutations($purchase, $registeredAssets, $validated);

            if (($validated['inventory_type'] ?? $purchase->inventory_type) === 'consumable') {
                abort_if($purchase->registered_assets_count > 0, 422, 'A purchase with registered assets cannot become a consumable purchase.');
                $validated['item_name'] = Category::query()->findOrFail($validated['category_id'])->name;
            }

            $validated = $this->resolveBrandSelection($validated);
            $purchase->update(collect($validated)->except(['supplier', 'purchase_order_reference', 'received_at'])->all());
            $purchase->purchaseMaster->update(collect($validated)->only(['supplier_id', 'supplier', 'purchase_order_reference', 'received_at'])->all());
        });
    }

    public function deleteLineItem(int $recordId): void
    {
        DB::transaction(function () use ($recordId): void {
            $purchase = AssetPurchaseRecord::query()->lockForUpdate()->findOrFail($recordId);
            abort_if($purchase->registeredAssets()->exists(), 422,
                'This purchase has registered assets and must be retained as their source transaction.');
            abort_if($purchase->consumableReceipts()->exists(), 422, 'Purchases linked to stock receipts cannot be deleted.');

            $master = PurchaseMaster::query()->lockForUpdate()->findOrFail($purchase->purchase_master_id);
            $purchase->delete();
            if (! $master->items()->exists()) {
                $master->delete();
            }
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function resolveBrandSelection(array $attributes): array
    {
        $brand = filled($attributes['brand_id'] ?? null)
            ? Brand::query()->find($attributes['brand_id'])
            : (filled($attributes['brand'] ?? null)
                ? Brand::query()->where('normalized_name', Brand::normalize($attributes['brand']))->first()
                : null);

        if (filled($attributes['brand_id'] ?? $attributes['brand'] ?? null) && ! $brand) {
            throw ValidationException::withMessages(['brand_id' => 'Select an existing brand from the brand list.']);
        }

        $attributes['brand_id'] = $brand?->id;
        $attributes['brand'] = $brand?->name;

        return $attributes;
    }

    /**
     * @param  Collection<int, Asset>  $registeredAssets
     * @param  array<string, mixed>  $validated
     */
    private function guardAllocatedPurchaseMutations(AssetPurchaseRecord $purchase, $registeredAssets, array $validated): void
    {
        $masterHasAllocations = $purchase->purchaseMaster->items()
            ->where(fn (Builder $query) => $query->whereHas('registeredAssets')->orWhereHas('consumableReceipts'))
            ->exists();

        if ($masterHasAllocations) {
            foreach (['supplier_id', 'supplier', 'purchase_order_reference', 'received_at'] as $field) {
                if (! array_key_exists($field, $validated)) {
                    continue;
                }
                $original = $purchase->purchaseMaster->{$field};
                if ($field === 'supplier_id' && ! $original
                    && Supplier::normalize($validated['supplier']) === Supplier::normalize($purchase->purchaseMaster->supplier)) {
                    continue;
                }
                if ($field === 'received_at') {
                    $original = $original?->toDateString();
                }
                if ((string) ($validated[$field] ?? '') !== (string) ($original ?? '')) {
                    throw ValidationException::withMessages([$field => 'This voucher has registered assets or received stock. Its supplier, reference, and date must be retained.']);
                }
            }
        }

        if ($registeredAssets->isNotEmpty()) {
            foreach (['category_id', 'brand_id', 'inventory_type', 'item_name', 'brand', 'model', 'purchase_cost'] as $field) {
                if (! array_key_exists($field, $validated)) {
                    continue;
                }
                $original = $purchase->{$field};
                $same = match ($field) {
                    'category_id', 'brand_id' => (int) ($validated[$field] ?? 0) === (int) ($original ?? 0),
                    'purchase_cost' => round((float) ($validated[$field] ?? 0), 2) === round((float) ($original ?? 0), 2),
                    default => (string) ($validated[$field] ?? '') === (string) ($original ?? ''),
                };
                if (! $same) {
                    throw ValidationException::withMessages([
                        $field => 'This purchase item has registered assets. Its item, model, brand, and cost details must be retained.',
                    ]);
                }
            }
        }

        if ($purchase->consumableReceipts()->exists()) {
            foreach (['category_id', 'brand_id', 'inventory_type', 'purchase_cost', 'supplier_id', 'supplier', 'purchase_order_reference', 'received_at'] as $field) {
                if (! array_key_exists($field, $validated)) {
                    continue;
                }
                $original = in_array($field, ['supplier_id', 'supplier', 'purchase_order_reference', 'received_at'], true)
                    ? $purchase->purchaseMaster->{$field}
                    : $purchase->{$field};
                if ($field === 'supplier_id' && ! $original
                    && Supplier::normalize($validated['supplier']) === Supplier::normalize($purchase->purchaseMaster->supplier)) {
                    continue;
                }
                if ($field === 'received_at') {
                    $original = $original?->toDateString();
                }
                $same = $field === 'purchase_cost'
                    ? (float) $validated[$field] === (float) $original
                    : (string) ($validated[$field] ?? '') === (string) ($original ?? '');
                if (! $same) {
                    throw ValidationException::withMessages([$field => 'This purchase has received stock. Its item, cost, and voucher details are retained for the receipt history.']);
                }
            }
        }
    }
}
