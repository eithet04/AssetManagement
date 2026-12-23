<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\InteractsWithAssetOperations;
use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetAssignment;
use App\Models\AssetDisposal;
use App\Models\AssetPurchaseRecord;
use App\Models\AssetReturn;
use App\Models\AssetStatusHistory;
use App\Models\AssetVerificationItem;
use App\Models\Category;
use App\Models\MaintenanceRecord;
use App\Models\PurchaseMaster;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RecordManagementController extends Controller
{
    use InteractsWithAssetOperations;

    public function update(Request $request, string $type, int $record): RedirectResponse
    {
        $section = match ($type) {
            'assignment' => 'assignments',
            'return' => 'returns',
            'transfer' => 'transfers',
            'purchase' => 'purchases',
            'verification' => 'verification',
            'disposal' => 'disposals',
            default => abort(404),
        };
        if ($type === 'disposal') {
            abort_unless(in_array($request->user()->role?->slug, [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER], true), 403);
        } else {
            $this->authorizeMutation($request->user(), $section);
        }

        match ($type) {
            'assignment' => $this->updateAssignmentRecord($request, $record),
            'return' => $this->updateReturnRecord($request, $record),
            'transfer' => $this->updateTransferRecord($request, $record),
            'purchase' => $this->updatePurchaseRecord($request, $record),
            'verification' => $this->updateVerificationRecord($request, $record),
            'disposal' => $this->updateDisposalRecord($request, $record),
        };

        return to_route('operations.'.$section)->with('status', 'Record updated.');
    }

    public function destroy(Request $request, string $type, string $record): RedirectResponse
    {
        $section = match ($type) {
            'assignment' => 'assignments',
            'return' => 'returns',
            'transfer' => 'transfers',
            'purchase' => 'purchases',
            'verification' => 'verification',
            'disposal' => 'disposals',
            'maintenance' => 'maintenance',
            'notification' => 'notifications',
            default => abort(404),
        };
        if ($type === 'disposal') {
            $role = $request->user()->role?->slug;
            $disposal = AssetDisposal::query()->findOrFail($record);
            abort_unless(in_array($role, [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER], true)
                || ($role === User::ROLE_IT_TECHNICIAN && $disposal->requested_by_user_id === $request->user()->id && $disposal->status === 'pending'), 403);
        } elseif (! ($type === 'notification' && $request->user()->role?->slug === 'employee')) {
            $this->authorizeMutation($request->user(), $section);
        }

        switch ($type) {
            case 'assignment':
                $this->deleteAssignmentRecord($request, (int) $record);
                break;
            case 'return':
                $this->deleteReturnRecord($request, (int) $record);
                break;
            case 'transfer':
                $this->deleteTransferRecord($request, (int) $record);
                break;
            case 'purchase':
                abort_if($request->user()->role?->slug === User::ROLE_FINANCE_OFFICER, 403,
                    'Purchase records are kept for financial reporting. Ask an administrator to delete one.');
                $this->deletePurchaseRecord((int) $record);
                break;
            case 'verification':
                $this->deleteVerificationRecord((int) $record);
                break;
            case 'disposal':
                $this->deleteDisposalRecord($request, (int) $record);
                break;
            case 'maintenance':
                $this->deleteMaintenanceRecord($request, (int) $record);
                break;
            case 'notification':
                $request->user()->notifications()->findOrFail($record)->delete();
                break;
        }

        return to_route('operations.'.$section)->with('status', 'Record deleted and preserved in history.');
    }

    private function updateAssignmentRecord(Request $request, int $record): void
    {
        AssetAssignment::query()->findOrFail($record);
        $validated = $request->validate([
            'assigned_at' => ['required', 'date'],
            'remarks' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
        ]);
        DB::transaction(function () use ($record, $validated, $request): void {
            $assignment = AssetAssignment::query()->lockForUpdate()->findOrFail($record);
            abort_if($assignment->source_action === 'TRANSFER' || $assignment->nextAssignments()->exists(), 422,
                'Assignments in a transfer chain cannot be edited. Edit or delete the later transfer first.');
            abort_if($assignment->closed_at !== null || $assignment->assetReturn()->exists(), 422,
                'Closed assignments are historical records. Edit the associated return or transfer instead.');
            $this->assertDepartmentAssignmentAccess($request, $assignment);
            abort_if($this->hasLaterAssetActivity($assignment->asset_id, $assignment->assigned_at, 'asset_assignments', $assignment->id)
                || $this->hasLaterStatusHistory($assignment->asset_id, $assignment->assigned_at), 422,
                'This assignment has later asset transactions. Edit or delete the later transaction first.');
            abort_if(AssetAssignment::query()->where('asset_id', $assignment->asset_id)
                ->where('id', '!=', $assignment->id)
                ->where(function (Builder $query) use ($assignment): void {
                    $query->where('assigned_at', '>=', $assignment->assigned_at)
                        ->orWhere('closed_at', '>', $assignment->assigned_at);
                })->exists(), 422,
                'This assignment has dependent transactions. Edit or delete the later transaction first.');

            $asset = Asset::query()->lockForUpdate()->findOrFail($assignment->asset_id);
            abort_unless($this->assignmentMatchesCurrentAsset($assignment, $asset), 422,
                'Only the current open assignment can be edited. The asset holder must still match this record.');
            $history = AssetStatusHistory::query()->where('asset_id', $asset->id)
                ->where('changed_at', $assignment->assigned_at)
                ->where('new_status', 'assigned')->latest('id')->lockForUpdate()->first();
            abort_unless($history, 422,
                'This assignment cannot be edited because its status history record is unavailable.');
            $latestHistoryId = AssetStatusHistory::query()->where('asset_id', $asset->id)
                ->latest('changed_at')->latest('id')->value('id');
            abort_unless((int) $latestHistoryId === $history->id, 422,
                'This assignment cannot be edited because a later status transaction exists.');
            abort_if(AssetAssignment::query()->where('asset_id', $asset->id)
                ->where('id', '!=', $assignment->id)
                ->where('assigned_at', '<', $assignment->assigned_at)
                ->where('assigned_at', '>', Carbon::parse($validated['assigned_at']))
                ->exists(), 422,
                'The revised date would conflict with another assignment.');

            $oldAssignedAt = $assignment->assigned_at;
            $assignment->update($validated);
            $asset->update(['updated_by' => $request->user()->id]);
            $history->update([
                'changed_at' => $validated['assigned_at'],
                'remarks' => $validated['remarks'] ?? null,
            ]);
            AssetActivity::query()->where('reference_type', 'asset_assignments')
                ->where('reference_id', $assignment->id)->get()
                ->each(function (AssetActivity $activity) use ($validated, $oldAssignedAt): void {
                    $activity->update([
                        'occurred_at' => $validated['assigned_at'],
                        'details' => array_replace($activity->details ?? [], [
                            'assigned_at' => $validated['assigned_at'],
                            'previous_assigned_at' => $oldAssignedAt?->toDateTimeString(),
                        ]),
                    ]);
                });
        });
    }

    private function updateReturnRecord(Request $request, int $record): void
    {
        $return = AssetReturn::query()->with('assetAssignment')->findOrFail($record);
        $this->assertDepartmentAssignmentAccess($request, $return->assetAssignment);
        $minReturnDate = $return->assetAssignment->assigned_at?->toDateString();
        $validated = $request->validate([
            'returned_at' => ['required', 'date', ...($minReturnDate ? ['after_or_equal:'.$minReturnDate] : [])],
            'returned_condition' => ['required', Rule::in(['good', 'fair', 'damaged', 'under_maintenance'])],
            'return_location_id' => ['required', Rule::exists('locations', 'id')->where('is_active', true)],
            'next_status' => ['required', Rule::in(['available'])],
            'remarks' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
        ]);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $validated['returned_at']) && $return->assetAssignment->assigned_at && Carbon::parse($validated['returned_at'])->lt($return->assetAssignment->assigned_at)) {
            $validated['returned_at'] = $return->assetAssignment->assigned_at->copy()->addSecond()->toDateTimeString();
        }
        abort_if(AssetAssignment::query()->where('asset_id', $return->asset_id)
            ->where('assigned_at', '>', $return->assetAssignment->assigned_at)->exists(), 422,
            'A return with a later assignment cannot be changed.');
        $atIt = MaintenanceRecord::query()->where('asset_id', $return->asset_id)->open()->exists();
        abort_if($atIt && $validated['returned_condition'] !== 'under_maintenance', 422,
            'This asset is under maintenance for repair. Finish the repair before changing the return.');
        $history = AssetStatusHistory::query()->where('asset_id', $return->asset_id)
            ->where('changed_at', $return->returned_at)->latest('id')->first();
        abort_unless($history, 422, 'The return cannot be changed because its asset history record is unavailable.');
        $latestHistoryId = AssetStatusHistory::query()->where('asset_id', $return->asset_id)
            ->latest('changed_at')->latest('id')->value('id');
        abort_unless((int) $latestHistoryId === $history->id
            && $return->asset->status === $history->new_status
            && $return->asset->condition === $history->new_condition
            && $return->asset->current_employee_id === null, 422,
            'This return cannot be changed because the asset has a newer status or assignment.');

        DB::transaction(function () use ($return, $validated, $request, $history): void {
            $return->update($validated);
            $return->assetAssignment->update(['closed_at' => $validated['returned_at']]);
            $return->asset->update([
                'status' => $validated['next_status'],
                'condition' => $validated['returned_condition'],
                'location_id' => $validated['return_location_id'],
                'updated_by' => $request->user()->id,
            ]);
            $history->update([
                'new_status' => $validated['next_status'],
                'new_condition' => $validated['returned_condition'],
                'changed_at' => $validated['returned_at'],
                'remarks' => $validated['remarks'] ?? null,
            ]);
            $activities = AssetActivity::query()->where('asset_id', $return->asset_id)
                ->where('action_type', 'returned')->where('reference_type', 'asset_returns')->where('reference_id', $return->id)->get();
            foreach ($activities as $activity) {
                $activity->update([
                    'occurred_at' => $validated['returned_at'],
                    'new_status' => $validated['next_status'],
                    'new_condition' => $validated['returned_condition'],
                    'details' => array_replace($activity->details ?? [], ['status' => $validated['next_status'], 'condition' => $validated['returned_condition']]),
                ]);
            }
        });
    }

    private function updateTransferRecord(Request $request, int $record): void
    {
        $transfer = AssetAssignment::query()->with('previousAssignment')->findOrFail($record);
        abort_unless($transfer->source_action === 'TRANSFER', 404);
        abort_if($transfer->nextAssignments()->exists() || $transfer->assetReturn()->exists(), 422,
            'This transfer has dependent transactions. Edit or delete the later transaction first.');
        $minTransferDate = $transfer->previousAssignment?->assigned_at?->toDateString();
        $validated = $request->validate([
            'to_employee_id' => ['nullable', 'integer', Rule::exists('employees', 'id')->where('employment_status', 'active')],
            'to_location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')->where('is_active', true)],
            'transferred_at' => ['required', 'date', ...($minTransferDate ? ['after_or_equal:'.$minTransferDate] : [])],
            'reason' => ['required', 'string', 'max:5000'],
        ]);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $validated['transferred_at']) && $transfer->previousAssignment?->assigned_at && Carbon::parse($validated['transferred_at'])->lt($transfer->previousAssignment->assigned_at)) {
            $validated['transferred_at'] = $transfer->previousAssignment->assigned_at->copy()->addSecond()->toDateTimeString();
        }
        abort_if((bool) ($validated['to_employee_id'] ?? null) === (bool) ($validated['to_location_id'] ?? null), 422,
            'Select exactly one new holder: an employee or a location.');
        abort_unless($this->transferMatchesCurrentAsset($transfer, $transfer->asset), 422,
            'This transfer cannot be edited because the asset is no longer held by this transfer destination.');
        abort_if($this->hasLaterAssetActivity($transfer->asset_id, $transfer->assigned_at, 'asset_assignments', $transfer->id)
            || $this->hasLaterStatusHistory($transfer->asset_id, $transfer->assigned_at), 422,
            'This transfer has later asset transactions. Edit or delete the later transaction first.');

        DB::transaction(function () use ($record, $validated, $request): void {
            $transfer = AssetAssignment::query()->with('previousAssignment')->lockForUpdate()->findOrFail($record);
            abort_unless($transfer->source_action === 'TRANSFER', 404);
            $asset = Asset::query()->lockForUpdate()->findOrFail($transfer->asset_id);
            abort_unless($this->transferMatchesCurrentAsset($transfer, $asset), 422,
                'This transfer cannot be edited because the asset is no longer held by this transfer destination.');
            abort_if($transfer->nextAssignments()->exists() || $transfer->assetReturn()->exists(), 422,
                'This transfer has dependent transactions. Edit or delete the later transaction first.');
            abort_if($this->hasLaterAssetActivity($transfer->asset_id, $transfer->assigned_at, 'asset_assignments', $transfer->id)
                || $this->hasLaterStatusHistory($transfer->asset_id, $transfer->assigned_at), 422,
                'This transfer has later asset transactions. Edit or delete the later transaction first.');

            $previous = $transfer->previousAssignment;
            if ($previous) {
                $previous = AssetAssignment::query()->lockForUpdate()->findOrFail($previous->id);
                abort_unless($previous->closed_at?->equalTo($transfer->assigned_at), 422,
                    'The previous assignment date no longer matches this transfer. Resolve the assignment history first.');
                abort_if(Carbon::parse($validated['transferred_at'])->startOfDay()->lt($previous->assigned_at->copy()->startOfDay()), 422,
                    'The transfer date cannot be earlier than its previous assignment.');
            }
            $history = AssetStatusHistory::query()->where('asset_id', $asset->id)
                ->where('changed_at', $transfer->assigned_at)
                ->where('new_status', 'assigned')->latest('id')->lockForUpdate()->first();
            abort_unless($history, 422,
                'This transfer cannot be edited because its status history record is unavailable.');
            $latestHistoryId = AssetStatusHistory::query()->where('asset_id', $asset->id)
                ->latest('changed_at')->latest('id')->value('id');
            abort_unless((int) $latestHistoryId === $history->id, 422,
                'This transfer cannot be edited because a later status transaction exists.');

            $employeeId = $validated['to_employee_id'] ?? null;
            $locationId = $validated['to_location_id'] ?? null;
            $oldAssignedAt = $transfer->assigned_at;
            $transfer->update([
                'employee_id' => $employeeId,
                'location_id' => $locationId,
                'assignment_type' => $employeeId ? 'employee' : 'location',
                'assigned_at' => $validated['transferred_at'],
                'transfer_reason' => $validated['reason'],
            ]);
            $previous?->update(['closed_at' => $validated['transferred_at']]);
            $asset->update([
                'current_employee_id' => $employeeId,
                'location_id' => $locationId,
                'updated_by' => $request->user()->id,
            ]);
            $history->update([
                'changed_at' => $validated['transferred_at'],
                'remarks' => $validated['reason'],
            ]);
            AssetActivity::query()->where('reference_type', 'asset_assignments')
                ->where('reference_id', $transfer->id)->where('action_type', 'transferred')
                ->get()->each(function (AssetActivity $activity) use ($transfer, $validated, $employeeId, $locationId, $oldAssignedAt): void {
                    $activity->update([
                        'occurred_at' => $validated['transferred_at'],
                        'description' => $transfer->historyDescription(),
                        'details' => array_replace($activity->details ?? [], [
                            'previous_assigned_at' => $oldAssignedAt->toDateTimeString(),
                            'transfer_reason' => $validated['reason'],
                            'reason' => $validated['reason'],
                            'to_holder' => $transfer->holderLabel(),
                            'employee_id' => $employeeId,
                            'location_id' => $locationId,
                        ]),
                    ]);
                });
        });
    }

    private function updatePurchaseRecord(Request $request, int $record): void
    {
        DB::transaction(fn () => $this->updateLockedPurchaseRecord($request, $record));
    }

    private function updateLockedPurchaseRecord(Request $request, int $record): void
    {
        $purchase = AssetPurchaseRecord::query()->withCount('registeredAssets')->lockForUpdate()->findOrFail($record);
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
            'description' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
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
        $masterHasAllocations = $purchase->purchaseMaster->items()
            ->where(function (Builder $query): void {
                $query->whereHas('registeredAssets')->orWhereHas('consumableReceipts');
            })->exists();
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
                $original = in_array($field, ['supplier_id', 'supplier', 'purchase_order_reference', 'received_at'], true) ? $purchase->purchaseMaster->{$field} : $purchase->{$field};
                if ($field === 'supplier_id' && ! $original
                    && Supplier::normalize($validated['supplier']) === Supplier::normalize($purchase->purchaseMaster->supplier)) {
                    continue;
                }
                if ($field === 'received_at') {
                    $original = $original?->toDateString();
                }
                $same = $field === 'purchase_cost' ? (float) $validated[$field] === (float) $original : (string) ($validated[$field] ?? '') === (string) ($original ?? '');
                if (! $same) {
                    throw ValidationException::withMessages([$field => 'This purchase has received stock. Its item, cost, and voucher details are retained for the receipt history.']);
                }
            }
        }
        if (($validated['inventory_type'] ?? $purchase->inventory_type) === 'consumable') {
            abort_if($purchase->registered_assets_count > 0, 422, 'A purchase with registered assets cannot become a consumable purchase.');
            $validated['item_name'] = Category::query()->findOrFail($validated['category_id'])->name;
        }
        $validated = $this->resolveBrandSelection($validated);
        $purchase->update(collect($validated)->except(['supplier', 'purchase_order_reference', 'received_at'])->all());
        $purchase->purchaseMaster->update(collect($validated)->only(['supplier_id', 'supplier', 'purchase_order_reference', 'received_at'])->all());
    }

    private function updateVerificationRecord(Request $request, int $record): void
    {
        $item = AssetVerificationItem::query()->with('session')->findOrFail($record);
        $validated = $request->validate([
            'finding' => ['required', Rule::in(['verified', 'missing', 'mismatch', 'unregistered'])],
            'observed_asset_code' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
            'verified_at' => ['required', 'date'],
        ]);
        $item->update(collect($validated)->except('verified_at')->all());
        $item->session->update(['verified_at' => $validated['verified_at'], 'notes' => $validated['notes']]);
    }

    private function deleteAssignmentRecord(Request $request, int $record): void
    {
        $assignment = AssetAssignment::query()->findOrFail($record);
        abort_if($assignment->source_action === 'TRANSFER', 422,
            'Delete a transfer through its transfer history record.');
        abort_if($assignment->closed_at !== null, 422,
            'Closed assignments are historical records. Delete the associated return or transfer first.');
        abort_if($assignment->nextAssignments()->exists(), 422,
            'This assignment has dependent transfers. Delete the later transfer first.');
        $this->assertDepartmentAssignmentAccess($request, $assignment);
        abort_if($assignment->assetReturn()->exists(), 422,
            'Delete the associated return first, then delete this assignment.');
        abort_if($this->hasLaterAssetActivity($assignment->asset_id, $assignment->assigned_at, 'asset_assignments', $assignment->id), 422,
            'This assignment has later asset transactions. Delete the later transaction first.');
        abort_if($this->hasLaterStatusHistory($assignment->asset_id, $assignment->assigned_at), 422,
            'This assignment has later status transactions. Delete the later transaction first.');

        DB::transaction(function () use ($record, $request): void {
            $assignment = AssetAssignment::query()->lockForUpdate()->findOrFail($record);
            abort_if($assignment->source_action === 'TRANSFER' || $assignment->closed_at !== null
                || $assignment->nextAssignments()->exists() || $assignment->assetReturn()->exists(), 422,
                'Only a current open assignment without returns or transfers can be deleted.');
            $this->assertDepartmentAssignmentAccess($request, $assignment);
            abort_if($this->hasLaterAssetActivity($assignment->asset_id, $assignment->assigned_at, 'asset_assignments', $assignment->id)
                || $this->hasLaterStatusHistory($assignment->asset_id, $assignment->assigned_at), 422,
                'This assignment has later asset transactions. Delete the later transaction first.');
            $asset = Asset::query()->lockForUpdate()->findOrFail($assignment->asset_id);
            abort_unless($this->assignmentMatchesCurrentAsset($assignment, $asset), 422,
                "This assignment cannot be deleted because it is not the asset's current holder.");
            $latestHistory = AssetStatusHistory::query()->where('asset_id', $asset->id)
                ->where('changed_at', $assignment->assigned_at)
                ->where('new_status', 'assigned')->latest('id')->first();
            $latestHistoryId = AssetStatusHistory::query()->where('asset_id', $asset->id)
                ->latest('changed_at')->latest('id')->value('id');
            abort_unless($latestHistory && (int) $latestHistoryId === $latestHistory->id, 422,
                'This assignment cannot be deleted because its current status history is unavailable or has later changes.');
            $assignment->update(['closed_at' => now()]);
            $asset->update([
                'status' => 'available',
                'location_id' => null,
                'current_employee_id' => null,
                'updated_by' => $request->user()->id,
            ]);
            $this->recordStatusChange($asset, $request, 'assigned', 'available', $asset->condition, $asset->condition,
                'Assignment transaction deleted.');
            $this->recordActivity($asset, $request, 'assignment_reversed',
                "Assignment for {$asset->asset_code} was deleted.", ['assignment_id' => $assignment->id]);
            $assignment->delete();
        });
    }

    private function deleteTransferRecord(Request $request, int $record): void
    {
        $transfer = AssetAssignment::query()->with('previousAssignment')->findOrFail($record);
        abort_unless($transfer->source_action === 'TRANSFER', 404);
        abort_if($transfer->nextAssignments()->exists() || $transfer->assetReturn()->exists(), 422,
            'This transfer has dependent transactions. Delete the later transaction first.');
        abort_if($this->hasLaterAssetActivity($transfer->asset_id, $transfer->assigned_at, 'asset_assignments', $transfer->id)
            || $this->hasLaterStatusHistory($transfer->asset_id, $transfer->assigned_at), 422,
            'This transfer has later asset transactions. Delete the later transaction first.');

        DB::transaction(function () use ($transfer, $request): void {
            $asset = Asset::query()->lockForUpdate()->findOrFail($transfer->asset_id);
            $isCurrent = $this->transferMatchesCurrentAsset($transfer, $asset);
            abort_if($transfer->closed_at === null && ! $isCurrent, 422,
                "This open transfer is no longer the asset's current assignment and cannot be deleted.");
            if ($isCurrent) {
                $transfer->update(['closed_at' => now()]);
                $previous = $transfer->previousAssignment;
                if ($previous) {
                    $previous->update(['closed_at' => null]);
                    $asset->update([
                        'status' => 'assigned',
                        'current_employee_id' => $previous->employee_id,
                        'location_id' => $previous->location_id,
                        'updated_by' => $request->user()->id,
                    ]);
                } else {
                    $asset->update([
                        'status' => 'available',
                        'current_employee_id' => null,
                        'location_id' => null,
                        'updated_by' => $request->user()->id,
                    ]);
                }
            }
            $transfer->delete();
            $this->recordActivity($asset, $request, 'transfer_reversed',
                "Transfer transaction for {$asset->asset_code} was deleted.",
                ['assignment_id' => $transfer->id, 'previous_assignment_id' => $transfer->previous_assignment_id]);
        });
    }

    private function deleteReturnRecord(Request $request, int $record): void
    {
        $return = AssetReturn::query()->with('assetAssignment')->findOrFail($record);
        $this->assertDepartmentAssignmentAccess($request, $return->assetAssignment);
        abort_if(AssetAssignment::query()->where('asset_id', $return->asset_id)
            ->where('assigned_at', '>', $return->assetAssignment->assigned_at)->exists(), 422,
            'This return cannot be deleted because the asset has a later assignment.');
        abort_if(MaintenanceRecord::query()->where('asset_id', $return->asset_id)->open()->exists(), 422,
            'This asset has an active maintenance request. Complete that workflow before deleting the return.');
        $history = AssetStatusHistory::query()->where('asset_id', $return->asset_id)
            ->where('changed_at', $return->returned_at)->latest('id')->first();
        abort_unless($history, 422, 'The return cannot be deleted because its prior asset state is unavailable.');
        $latestHistoryId = AssetStatusHistory::query()->where('asset_id', $return->asset_id)
            ->latest('changed_at')->latest('id')->value('id');
        abort_unless((int) $latestHistoryId === $history->id
            && $return->asset->status === $history->new_status
            && $return->asset->condition === $history->new_condition
            && $return->asset->current_employee_id === null, 422,
            'This return cannot be deleted because the asset has a newer status or assignment.');

        DB::transaction(function () use ($return, $history, $request): void {
            $return->asset->update([
                'status' => $history->old_status ?? 'assigned',
                'condition' => $history->old_condition ?? $return->returned_condition,
                'current_employee_id' => $return->assetAssignment->employee_id,
                'location_id' => $return->assetAssignment->location_id,
                'updated_by' => $request->user()->id,
            ]);
            $return->assetAssignment->update(['closed_at' => null]);
            $return->delete();
            $history->delete();
            $this->recordStatusChange($return->asset, $request, $history->new_status, $history->old_status ?? 'assigned',
                $history->new_condition ?? $return->returned_condition, $history->old_condition ?? $return->returned_condition,
                'Return transaction deleted.');
            $this->recordActivity($return->asset, $request, 'return_reversed',
                "Return transaction for {$return->asset->asset_code} was deleted.",
                ['return_id' => $return->id, 'assignment_id' => $return->asset_assignment_id]);
        });
    }

    private function deletePurchaseRecord(int $record): void
    {
        DB::transaction(function () use ($record): void {
            $purchase = AssetPurchaseRecord::query()->lockForUpdate()->findOrFail($record);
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

    private function deleteVerificationRecord(int $record): void
    {
        $item = AssetVerificationItem::query()->findOrFail($record);
        $session = $item->session;
        $item->delete();
        if (! $session->items()->exists()) {
            $session->delete();
        }
    }

    private function deleteMaintenanceRecord(Request $request, int $record): void
    {
        abort_unless(in_array($request->user()->role?->slug, [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER], true), 403);
        DB::transaction(function () use ($record): void {
            $maintenance = MaintenanceRecord::query()->lockForUpdate()->findOrFail($record);
            Asset::query()->lockForUpdate()->findOrFail($maintenance->asset_id);
            abort_unless($maintenance->status === 'reported' && ! $maintenance->history()->exists(), 422,
                'This maintenance record has dependent workflow history and cannot be deleted.');
            $maintenance->delete();
        });
    }

    private function updateDisposalRecord(Request $request, int $record): void
    {
        abort_unless(in_array($request->user()->role?->slug, [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER], true), 403);
        $disposal = AssetDisposal::query()->findOrFail($record);
        abort_if($this->hasLaterAssetActivity($disposal->asset_id, $disposal->disposed_at, 'asset_disposals', $disposal->id)
            || $this->hasLaterStatusHistory($disposal->asset_id, $disposal->disposed_at), 422,
            'This disposal has later transactions. Edit the later transaction first.');

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:5000'],
            'disposal_method_id' => ['required_without:method', 'nullable', 'integer'],
            'method' => ['required_without:disposal_method_id', 'nullable', 'string', 'max:255'],
            'disposed_at' => ['required', 'date', 'before_or_equal:today'],
        ]);
        $disposalMethod = $this->resolveDisposalMethod(
            isset($validated['disposal_method_id']) ? (int) $validated['disposal_method_id'] : null,
            $validated['method'] ?? null,
            $disposal->disposal_method_id,
        );

        DB::transaction(function () use ($disposal, $validated, $disposalMethod): void {
            $asset = Asset::query()->lockForUpdate()->findOrFail($disposal->asset_id);
            abort_unless($asset->status === 'disposed', 422,
                'This disposal cannot be edited because the asset state changed.');
            $disposal->update([
                'reason' => $validated['reason'],
                'method' => $disposalMethod->code,
                'disposal_method_id' => $disposalMethod->id,
                'disposed_at' => $validated['disposed_at'],
            ]);
            AssetStatusHistory::query()->where('asset_id', $asset->id)
                ->where('new_status', 'disposed')
                ->latest('changed_at')->latest('id')
                ->first()?->update([
                    'changed_at' => $validated['disposed_at'],
                    'remarks' => $validated['reason'],
                ]);
            AssetActivity::query()->where('reference_type', 'asset_disposals')
                ->where('reference_id', $disposal->id)
                ->get()->each(function (AssetActivity $activity) use ($validated, $asset, $disposalMethod): void {
                    $activity->update([
                        'occurred_at' => $validated['disposed_at'],
                        'description' => "{$asset->asset_code} was disposed of.",
                        'details' => array_replace($activity->details ?? [], [
                            'reason' => $validated['reason'],
                            'method' => $disposalMethod->name,
                        ]),
                    ]);
                });
        });
    }

    private function deleteDisposalRecord(Request $request, int $record): void
    {
        $disposal = AssetDisposal::query()->findOrFail($record);
        abort_if($this->hasLaterAssetActivity($disposal->asset_id, $disposal->disposed_at, 'asset_disposals', $disposal->id)
            || $this->hasLaterStatusHistory($disposal->asset_id, $disposal->disposed_at), 422,
            'This disposal has later transactions and cannot be deleted.');

        DB::transaction(function () use ($disposal, $request): void {
            if ($disposal->status === 'completed') {
                $asset = Asset::query()->lockForUpdate()->findOrFail($disposal->asset_id);
                abort_unless($asset->status === 'disposed', 422,
                    'This disposal cannot be deleted because the asset state changed.');
                $previousCondition = $asset->condition;
                $asset->update(['status' => 'available', 'location_id' => null, 'updated_by' => $request->user()->id]);
                $this->recordStatusChange($asset, $request, 'disposed', 'available', $previousCondition, $previousCondition,
                    'Disposal transaction deleted.');
                $this->recordActivity($asset, $request, 'disposal_reversed',
                    "Disposal transaction for {$asset->asset_code} was deleted.", ['disposal_id' => $disposal->id]);
            }
            AssetStatusHistory::query()->where('asset_id', $disposal->asset_id)
                ->where('new_status', 'disposed')
                ->where('changed_at', $disposal->disposed_at)
                ->get()->each(fn (AssetStatusHistory $history) => $history->delete());
            $disposal->delete();
        });
    }

    private function transferMatchesCurrentAsset(AssetAssignment $transfer, Asset $asset): bool
    {
        return $this->assignmentMatchesCurrentAsset($transfer, $asset);
    }

    private function assignmentMatchesCurrentAsset(AssetAssignment $assignment, Asset $asset): bool
    {
        return $asset->status === 'assigned'
            && $asset->currentAssignment?->id === $assignment->id
            && $asset->current_employee_id === $assignment->employee_id
            && $asset->location_id === $assignment->location_id;
    }

    private function assertDepartmentAssignmentAccess(Request $request, AssetAssignment $assignment): void
    {
        if ($this->isManager($request->user())) {
            abort_unless($assignment->department_id === $this->departmentId($request->user()), 403);
        }
    }

    private function hasLaterAssetActivity(int $assetId, Carbon $occurredAt, string $referenceType, int $referenceId): bool
    {
        return AssetActivity::query()->where('asset_id', $assetId)
            ->where('occurred_at', '>', $occurredAt)
            ->where(fn (Builder $query) => $query
                ->whereNull('reference_type')->orWhere('reference_type', '!=', $referenceType)
                ->orWhereNull('reference_id')->orWhere('reference_id', '!=', $referenceId))
            ->exists();
    }

    private function hasLaterStatusHistory(int $assetId, Carbon $occurredAt): bool
    {
        return AssetStatusHistory::query()->where('asset_id', $assetId)
            ->where('changed_at', '>', $occurredAt)->exists();
    }
}
