<?php

namespace App\Services\Assets;

use App\Actions\Assets\RegisterAsset;
use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetAssignment;
use App\Models\AssetPurchaseRecord;
use App\Models\Brand;
use App\Models\ConsumableItem;
use App\Models\MaintenanceRecord;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Business logic for registering assets (standalone or from submitted purchases),
 * updating asset master details, changing asset conditions, and aggregating stock by model.
 */
class AssetRegistryService
{
    public function __construct(
        private readonly RegisterAsset $registerAsset,
        private readonly AssetHistoryService $history,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Submitted asset purchase lines that still have unregistered units remaining.
     *
     * @return Collection<int, AssetPurchaseRecord>
     */
    public function pendingPurchaseRegistrations(): Collection
    {
        return AssetPurchaseRecord::query()
            ->where('inventory_type', 'asset')
            ->whereHas('purchaseMaster', fn (Builder $query) => $query->where('status', 'submitted'))
            ->with(['category', 'purchaseMaster'])
            ->withCount('registeredAssets')
            ->orderBy('id')
            ->get()
            ->filter(fn (AssetPurchaseRecord $purchase) => $purchase->remainingToRegister() > 0)
            ->values();
    }

    /**
     * Aggregate asset stock counts grouped by item + brand/model, plus matching consumables.
     *
     * @param  array<string, mixed>  $filters
     * @return array{stockSummary: Collection<int, array<string, mixed>>, consumableStock: Collection<int, ConsumableItem>}
     */
    public function stockByModel(array $filters): array
    {
        $modelLabel = static function (Asset $row): string {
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
                $query->where(fn (Builder $match) => $match
                    ->whereRaw('LOWER(catalog.name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(catalog_brand.name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(catalog.model) LIKE ?', [$like])
                    ->orWhereHas('category', fn (Builder $item) => $item->whereRaw('LOWER(name) LIKE ?', [$like])));
            })
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->filterStatus($status))
            ->when($filters['condition'] ?? null, fn (Builder $query, string $condition) => $query->where('condition', $condition))
            ->select(['assets.category_id', 'catalog.name as catalog_name', 'catalog_brand.name as catalog_brand', 'catalog.model as catalog_model', 'assets.status', 'assets.condition'])
            ->selectRaw('count(*) as total')
            ->groupBy('assets.category_id', 'catalog.name', 'catalog_brand.name', 'catalog.model', 'assets.status', 'assets.condition')
            ->get()
            ->groupBy(fn (Asset $row) => $row->category_id.'|'.preg_replace('/\s+/', ' ', mb_strtolower($modelLabel($row))))
            ->map(function (Collection $rows) use ($modelLabel): array {
                $first = $rows->first();
                $count = fn (string $status): int => (int) $rows->where('status', $status)->sum('total');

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
            ->sortBy(fn (array $row) => mb_strtolower($row['category'].' '.$row['label']))
            ->values();

        $consumableStock = collect();
        if (! filled($filters['status'] ?? null) && ! filled($filters['condition'] ?? null)) {
            $consumableStock = ConsumableItem::query()->with(['masterItem', 'brand'])
                ->when($filters['category_id'] ?? null, fn (Builder $query, int $id) => $query
                    ->where(fn (Builder $match) => $match->where('item_id', $id)->orWhere('category_id', $id)))
                ->when($filters['q'] ?? null, function (Builder $query, string $term): void {
                    $like = '%'.mb_strtolower($term).'%';
                    $query->where(fn (Builder $match) => $match
                        ->whereRaw('LOWER(consumable_items.name) LIKE ?', [$like])
                        ->orWhereHas('masterItem', fn (Builder $item) => $item->whereRaw('LOWER(name) LIKE ?', [$like]))
                        ->orWhereHas('brand', fn (Builder $brand) => $brand->whereRaw('LOWER(name) LIKE ?', [$like])));
                })
                ->orderBy('name')
                ->get();
        }

        return [
            'stockSummary' => $stockSummary,
            'consumableStock' => $consumableStock,
        ];
    }

    /**
     * Register one or more assets (standalone or linked to a submitted purchase record).
     *
     * @param  array<string, mixed>  $validated
     * @return array{purchase: ?AssetPurchaseRecord, registered: int}
     */
    public function register(array $validated, User $actor, Request $request): array
    {
        $registrationQuantity = (int) ($validated['registration_quantity'] ?? 1);
        $purchaseRecordId = $validated['purchase_record_id'] ?? null;

        $this->assertRegistrationRules($validated, $purchaseRecordId, $registrationQuantity);
        $serialNumbers = $this->resolveSerialNumbers($validated, $registrationQuantity);

        $registration = DB::transaction(function () use ($validated, $actor, $registrationQuantity, $purchaseRecordId, $serialNumbers): array {
            $remarks = $validated['remarks'] ?? null;
            unset($validated['remarks']);

            $purchase = null;
            if ($purchaseRecordId) {
                $purchase = $this->preparePurchaseLinkedAttributes($purchaseRecordId, $registrationQuantity, $validated);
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

                $asset = $this->registerAsset->handle($assetAttributes, $actor->id);

                if ($remarks) {
                    $activity = $asset->activities()->latest('occurred_at')->first();
                    $activity?->update(['details' => [...($activity->details ?? []), 'remarks' => $remarks]]);
                    $asset->statusHistories()->latest('changed_at')->first()?->update(['remarks' => $remarks]);
                }
            }

            return [
                'purchase' => $purchase?->loadCount('registeredAssets'),
                'registered' => $registrationQuantity,
            ];
        });

        if ($registration['purchase']) {
            $purchase = $registration['purchase'];
            $this->auditLogger->record(
                actor: $actor,
                module: 'assets',
                action: 'registered',
                description: "{$actor->name} registered {$registration['registered']} assets from purchase PUR-".str_pad((string) $purchase->id, 3, '0', STR_PAD_LEFT).'.',
                subject: $purchase,
                details: ['registered_quantity' => $registration['registered'], 'total_quantity' => $purchase->quantity],
                request: $request,
            );
        }

        return $registration;
    }

    /**
     * Update an existing asset's master details while enforcing location, disposal,
     * purchase-linkage, and maintenance immutability rules.
     *
     * @param  array<string, mixed>  $validated
     */
    public function updateDetails(Asset $asset, array $validated, User $actor): void
    {
        $validated = $this->resolveBrandSelection($validated);

        DB::transaction(function () use ($asset, $validated, $actor): void {
            $asset = Asset::query()->lockForUpdate()->findOrFail($asset->id);
            $remarks = $validated['remarks'] ?? null;
            unset($validated['remarks']);

            $oldStatus = $asset->status;
            $oldCondition = $asset->condition;

            if (array_key_exists('location_id', $validated) && (int) $validated['location_id'] !== (int) $asset->location_id) {
                throw ValidationException::withMessages([
                    'location_id' => 'Use the assignment and return processes to change the asset location.',
                ]);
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

            $this->assertLinkedPurchaseFieldsUnchanged($asset, $validated);

            abort_if(
                MaintenanceRecord::query()->where('asset_id', $asset->id)->whereIn('status', MaintenanceRecord::AT_IT)->exists()
                && $validated['condition'] !== 'under_maintenance',
                422,
                'Record the final condition through maintenance receipt confirmation.',
            );

            $descriptionChanges = array_keys(array_filter([
                'name' => (string) ($validated['name'] ?? '') !== (string) $asset->name,
                'brand_id' => (int) ($validated['brand_id'] ?? 0) !== (int) ($asset->brand_id ?? 0),
                'model' => (string) ($validated['model'] ?? '') !== (string) ($asset->model ?? ''),
            ]));

            $asset->fill([...$validated, 'updated_by' => $actor->id]);
            $changed = array_values(array_unique([
                ...array_diff(array_keys($asset->getDirty()), ['updated_by']),
                ...$descriptionChanges,
            ]));

            if ($changed === []) {
                return;
            }

            $asset->save();

            if ($oldStatus !== $asset->status || $oldCondition !== $asset->condition) {
                $this->history->recordStatusChange($asset, $actor, $oldStatus, $asset->status, $oldCondition, $asset->condition, $remarks);
            }

            AssetActivity::query()->create([
                'asset_id' => $asset->id,
                'user_id' => $actor->id,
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
    }

    /**
     * Update an asset's condition from the Status & Condition screen.
     *
     * @param  array<string, mixed>  $validated
     */
    public function updateCondition(Asset $asset, array $validated, User $actor): void
    {
        DB::transaction(function () use ($validated, $actor, $asset): void {
            $asset = Asset::query()->lockForUpdate()->findOrFail($asset->id);

            if (isset($validated['status']) && $validated['status'] !== $asset->status) {
                throw ValidationException::withMessages([
                    'status' => 'Asset status changes only through assignment, return, transfer, or disposal transactions.',
                ]);
            }

            abort_if($asset->status === 'disposed', 422, 'A disposed asset cannot have its condition changed.');
            abort_if(
                MaintenanceRecord::query()->where('asset_id', $asset->id)->whereIn('status', MaintenanceRecord::AT_IT)->exists()
                && $validated['condition'] !== 'under_maintenance',
                422,
                'Confirm maintenance receipt before changing the maintenance condition.',
            );

            $openAssignment = AssetAssignment::query()
                ->where('asset_id', $asset->id)
                ->whereNull('closed_at')
                ->lockForUpdate()
                ->first();

            abort_if(
                $asset->current_employee_id === null && $openAssignment && $openAssignment->assignment_type !== 'location',
                422,
                'Resolve the open assignment record before changing this asset.',
            );
            abort_if(
                $openAssignment && ($openAssignment->assignment_type === 'location'
                    ? $openAssignment->location_id !== $asset->location_id
                    : $openAssignment->employee_id !== $asset->current_employee_id),
                422,
                'The open assignment does not match the current asset holder.',
            );

            $oldStatus = $asset->status;
            $oldCondition = $asset->condition;

            $asset->update([
                'condition' => $validated['condition'],
                'updated_by' => $actor->id,
            ]);

            $this->history->recordStatusChange($asset, $actor, $oldStatus, $asset->status, $oldCondition, $asset->condition, $validated['remarks'] ?? null);
            $this->history->recordActivity($asset, $actor, 'status_changed', "Updated {$asset->asset_code} to {$asset->status} ({$asset->condition}).", [
                'previous_status' => $oldStatus,
                'status' => $asset->status,
                'previous_condition' => $oldCondition,
                'condition' => $asset->condition,
                'reason' => $validated['remarks'] ?? null,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function assertRegistrationRules(array $validated, mixed $purchaseRecordId, int $registrationQuantity): void
    {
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
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return list<?string>
     */
    private function resolveSerialNumbers(array $validated, int $registrationQuantity): array
    {
        if ($registrationQuantity <= 1) {
            if (filled($validated['registration_serial_numbers'] ?? null)) {
                throw ValidationException::withMessages([
                    'registration_serial_numbers' => 'Use the Serial Number field when registering one item.',
                ]);
            }

            return [$validated['serial_number'] ?? null];
        }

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

        return $serialNumbers;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function preparePurchaseLinkedAttributes(int $purchaseRecordId, int $registrationQuantity, array &$validated): AssetPurchaseRecord
    {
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

        return $purchase;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function assertLinkedPurchaseFieldsUnchanged(Asset $asset, array $validated): void
    {
        $purchase = $asset->purchaseRecord;
        if (! $purchase) {
            return;
        }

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
                default => (string) ($requestedValue ?? '') === (string) ($sourceValue ?? ''),
            };
            if (! $sameValue) {
                throw ValidationException::withMessages([
                    $field => 'This value is controlled by the linked purchase record and must be retained to preserve the registration reference.',
                ]);
            }
        }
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
}
