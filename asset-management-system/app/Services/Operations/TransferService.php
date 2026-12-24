<?php

namespace App\Services\Operations;

use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetAssignment;
use App\Models\AssetStatusHistory;
use App\Models\Employee;
use App\Models\Location;
use App\Models\MaintenanceRecord;
use App\Models\User;
use App\Notifications\AssetOperationNotification;
use App\Services\Assets\AssetHistoryService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Business logic for transferring assets, editing transfers, reversing transfers,
 * and notifying affected employees.
 */
class TransferService
{
    public function __construct(
        private readonly AssetHistoryService $history,
        private readonly AssignmentService $assignments,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function transfer(array $validated, User $actor, bool $employeeTransfer = false, ?int $departmentScopeId = null): void
    {
        DB::transaction(function () use ($validated, $actor, $employeeTransfer, $departmentScopeId): void {
            $asset = Asset::query()->lockForUpdate()->findOrFail($validated['asset_id']);
            if ($employeeTransfer) {
                $employeeId = $actor->employee()->value('id');
                abort_unless($employeeId && $asset->current_employee_id === $employeeId, 403,
                    'You can only transfer assets currently assigned to you.');
            }
            abort_if($asset->status === 'disposed'
                || MaintenanceRecord::query()->where('asset_id', $asset->id)->open()->exists(), 422,
                'Disposed assets and assets under maintenance cannot be transferred.');

            $newEmployeeId = filled($validated['to_employee_id'] ?? null) ? (int) $validated['to_employee_id'] : null;
            abort_unless($asset->canReceiveAssignment(), 422, 'Damaged assets and assets Under maintenance cannot receive a new assignment or transfer.');
            $newLocationId = $newEmployeeId ? null : (filled($validated['to_location_id'] ?? null) ? (int) $validated['to_location_id'] : null);
            abort_if($asset->current_employee_id === $newEmployeeId && $asset->location_id === $newLocationId, 422,
                'Choose a destination different from the current holder and location.');

            if ($newLocationId) {
                $destination = Location::query()->lockForUpdate()->findOrFail($newLocationId);
                abort_unless($destination->is_active, 422, 'Only active locations can receive assets.');
            }

            $fromEmployeeId = $asset->current_employee_id;
            $fromLocationId = $asset->location_id;
            $newEmployee = $newEmployeeId
                ? Employee::query()->with('user')->lockForUpdate()->findOrFail($newEmployeeId)
                : null;

            if ($departmentScopeId !== null) {
                abort_unless($asset->currentEmployee()->value('department_id') === $departmentScopeId, 403);
                abort_if($newEmployee && $newEmployee->department_id !== $departmentScopeId, 403);
            }
            abort_if($newEmployee && ($newEmployee->employment_status !== 'active' || ($newEmployee->user && ! $newEmployee->user->is_active)), 422,
                'Only active employees can receive assets.');

            $openAssignments = AssetAssignment::query()->where('asset_id', $asset->id)->whereNull('closed_at')
                ->lockForUpdate()->get();
            abort_if($openAssignments->count() > 1, 422, 'This asset has multiple open assignment records; resolve them before transferring.');
            abort_if($openAssignments->isNotEmpty() && $openAssignments->first()->employee_id !== $fromEmployeeId, 422,
                'The open assignment does not match the current asset holder.');
            abort_if($openAssignments->isNotEmpty()
                && Carbon::parse($validated['transferred_at'])->startOfDay()->lt($openAssignments->first()->assigned_at->copy()->startOfDay()), 422,
                'The transfer date cannot be earlier than the current assignment date.');

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $validated['transferred_at']) && $openAssignments->isNotEmpty() && Carbon::parse($validated['transferred_at'])->lt($openAssignments->first()->assigned_at)) {
                $validated['transferred_at'] = $openAssignments->first()->assigned_at->copy()->addSecond()->toDateTimeString();
            }
            abort_if($employeeTransfer && $openAssignments->isEmpty(), 422,
                'This asset needs an open assignment before you can transfer it.');

            foreach ($openAssignments as $assignment) {
                $assignment->update(['closed_at' => $validated['transferred_at']]);
            }

            $oldStatus = $asset->status;
            $oldCondition = $asset->condition;
            $asset->update([
                'current_employee_id' => $newEmployeeId,
                'location_id' => $newLocationId,
                'status' => 'assigned',
                'updated_by' => $actor->id,
            ]);
            $newAssignment = AssetAssignment::query()->create([
                'asset_id' => $asset->id,
                'previous_assignment_id' => $openAssignments->first()?->id,
                'source_action' => 'TRANSFER',
                'transfer_reason' => $validated['reason'],
                'assignment_type' => $newEmployeeId ? 'employee' : 'location',
                'employee_id' => $newEmployeeId,
                'location_id' => $newLocationId,
                'assigned_by_user_id' => $actor->id,
                'assigned_at' => $validated['transferred_at'],
                'remarks' => $validated['reason'],
            ]);

            $this->history->recordStatusChange($asset, $actor, $oldStatus, $asset->status, $oldCondition, $asset->condition, $validated['reason'], $validated['transferred_at']);
            $this->history->recordActivity($asset, $actor, 'transferred', $newAssignment->historyDescription(), [
                'assignment_id' => $newAssignment->id,
                'previous_assignment_id' => $newAssignment->previous_assignment_id,
                'from_holder' => $newAssignment->previousAssignment?->holderLabel() ?? 'Unassigned',
                'to_holder' => $newAssignment->holderLabel(),
                'from_employee_id' => $fromEmployeeId,
                'to_employee_id' => $newEmployeeId,
                'from_location_id' => $fromLocationId,
                'to_location_id' => $newLocationId,
                'previous_condition' => $oldCondition,
                'condition' => $asset->condition,
                'previous_status' => $oldStatus,
                'status' => $asset->status,
                'reason' => $validated['reason'],
            ], $validated['transferred_at']);

            $this->notifyTransferParticipants($asset, $newAssignment, $fromEmployeeId, $fromLocationId, $newEmployee, $newLocationId, $actor, (string) $validated['reason'], $employeeTransfer);
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function update(int $recordId, array $validated, User $actor): void
    {
        $transfer = AssetAssignment::query()->with('previousAssignment')->findOrFail($recordId);
        abort_unless($transfer->source_action === 'TRANSFER', 404);
        abort_if($transfer->nextAssignments()->exists() || $transfer->assetReturn()->exists(), 422,
            'This transfer has dependent transactions. Edit or delete the later transaction first.');

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $validated['transferred_at']) && $transfer->previousAssignment?->assigned_at && Carbon::parse($validated['transferred_at'])->lt($transfer->previousAssignment->assigned_at)) {
            $validated['transferred_at'] = $transfer->previousAssignment->assigned_at->copy()->addSecond()->toDateTimeString();
        }
        abort_if((bool) ($validated['to_employee_id'] ?? null) === (bool) ($validated['to_location_id'] ?? null), 422,
            'Select exactly one new holder: an employee or a location.');
        abort_unless($this->assignments->matchesCurrentAsset($transfer, $transfer->asset), 422,
            'This transfer cannot be edited because the asset is no longer held by this transfer destination.');
        abort_if($this->history->hasLaterAssetActivity($transfer->asset_id, $transfer->assigned_at, 'asset_assignments', $transfer->id)
            || $this->history->hasLaterStatusHistory($transfer->asset_id, $transfer->assigned_at), 422,
            'This transfer has later asset transactions. Edit or delete the later transaction first.');

        DB::transaction(function () use ($recordId, $validated, $actor): void {
            $transfer = AssetAssignment::query()->with('previousAssignment')->lockForUpdate()->findOrFail($recordId);
            abort_unless($transfer->source_action === 'TRANSFER', 404);
            $asset = Asset::query()->lockForUpdate()->findOrFail($transfer->asset_id);
            abort_unless($this->assignments->matchesCurrentAsset($transfer, $asset), 422,
                'This transfer cannot be edited because the asset is no longer held by this transfer destination.');
            abort_if($transfer->nextAssignments()->exists() || $transfer->assetReturn()->exists(), 422,
                'This transfer has dependent transactions. Edit or delete the later transaction first.');
            abort_if($this->history->hasLaterAssetActivity($transfer->asset_id, $transfer->assigned_at, 'asset_assignments', $transfer->id)
                || $this->history->hasLaterStatusHistory($transfer->asset_id, $transfer->assigned_at), 422,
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
            if ($history) {
                $latestHistoryId = AssetStatusHistory::query()->where('asset_id', $asset->id)
                    ->latest('changed_at')->latest('id')->value('id');
                abort_unless((int) $latestHistoryId === $history->id, 422,
                    'This transfer cannot be edited because a later status transaction exists.');
            }

            $oldEmployeeId = $transfer->employee_id;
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
                'updated_by' => $actor->id,
            ]);
            $history?->update([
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

            if ((int) $oldEmployeeId !== (int) $employeeId) {
                $transferReason = trim((string) $validated['reason']);
                if ($oldEmployeeId) {
                    Employee::query()->with('user')->find($oldEmployeeId)?->user?->notify(new AssetOperationNotification(
                        kind: 'asset_transfer',
                        title: 'Asset transfer updated',
                        message: "{$asset->asset_code} — {$asset->name} is no longer assigned to you because the transfer record was updated by {$actor->name}.",
                        url: route('employee.assets'),
                        details: ['asset_id' => $asset->id, 'assignment_id' => $transfer->id],
                    ));
                }
                if ($employeeId) {
                    Employee::query()->with('user')->find($employeeId)?->user?->notify(new AssetOperationNotification(
                        kind: 'asset_transfer',
                        title: 'Asset transferred to you',
                        message: "{$asset->asset_code} — {$asset->name} was transferred to you by {$actor->name}. Reason: {$transferReason}",
                        url: route('employee.assets'),
                        details: ['asset_id' => $asset->id, 'assignment_id' => $transfer->id],
                    ));
                }
            }
        });
    }

    public function delete(int $recordId, User $actor): void
    {
        $transfer = AssetAssignment::query()->with('previousAssignment')->findOrFail($recordId);
        abort_unless($transfer->source_action === 'TRANSFER', 404);
        abort_if($transfer->nextAssignments()->exists() || $transfer->assetReturn()->exists(), 422,
            'This transfer has dependent transactions. Delete the later transaction first.');
        abort_if($this->history->hasLaterAssetActivity($transfer->asset_id, $transfer->assigned_at, 'asset_assignments', $transfer->id)
            || $this->history->hasLaterStatusHistory($transfer->asset_id, $transfer->assigned_at), 422,
            'This transfer has later asset transactions. Delete the later transaction first.');

        DB::transaction(function () use ($transfer, $actor): void {
            $asset = Asset::query()->lockForUpdate()->findOrFail($transfer->asset_id);
            $isCurrent = $this->assignments->matchesCurrentAsset($transfer, $asset);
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
                        'updated_by' => $actor->id,
                    ]);
                } else {
                    $asset->update([
                        'status' => 'available',
                        'current_employee_id' => null,
                        'location_id' => null,
                        'updated_by' => $actor->id,
                    ]);
                }
            }

            $transfer->delete();
            $this->history->recordActivity($asset, $actor, 'transfer_reversed', "Transfer transaction for {$asset->asset_code} was deleted.", [
                'assignment_id' => $transfer->id,
                'previous_assignment_id' => $transfer->previous_assignment_id,
            ]);

            if ($isCurrent) {
                $previous = $transfer->previousAssignment;
                if ($transfer->employee_id) {
                    Employee::query()->with('user')->find($transfer->employee_id)?->user?->notify(new AssetOperationNotification(
                        kind: 'asset_transfer',
                        title: 'Asset transfer reversed',
                        message: "The transfer of {$asset->asset_code} — {$asset->name} to you was reversed by {$actor->name}.",
                        url: route('employee.assets'),
                        details: ['asset_id' => $asset->id, 'assignment_id' => $transfer->id],
                    ));
                }
                if ($previous?->employee_id && (int) $previous->employee_id !== (int) $transfer->employee_id) {
                    Employee::query()->with('user')->find($previous->employee_id)?->user?->notify(new AssetOperationNotification(
                        kind: 'asset_transfer',
                        title: 'Asset returned to your assignment',
                        message: "The transfer of {$asset->asset_code} — {$asset->name} was reversed by {$actor->name}, and the asset is assigned back to you.",
                        url: route('employee.assets'),
                        details: ['asset_id' => $asset->id, 'assignment_id' => $previous->id],
                    ));
                }
            }
        });
    }

    private function notifyTransferParticipants(
        Asset $asset,
        AssetAssignment $newAssignment,
        ?int $fromEmployeeId,
        ?int $fromLocationId,
        ?Employee $newEmployee,
        ?int $newLocationId,
        User $actor,
        string $reason,
        bool $employeeTransfer,
    ): void {
        $transferReason = trim($reason);
        $fromEmployee = $fromEmployeeId ? Employee::query()->with('user')->find($fromEmployeeId) : null;
        $sourceLabel = $fromEmployee
            ? trim("{$fromEmployee->first_name} {$fromEmployee->last_name}")
            : ($fromLocationId ? Location::query()->whereKey($fromLocationId)->value('name') : null);
        $destinationLabel = $newEmployee
            ? trim("{$newEmployee->first_name} {$newEmployee->last_name}")
            : ($newLocationId ? Location::query()->whereKey($newLocationId)->value('name') : 'another holder');

        if ($fromEmployee && $fromEmployee->id !== $newEmployee?->id && ! $employeeTransfer) {
            $fromEmployee->user?->notify(new AssetOperationNotification(
                kind: 'asset_transfer',
                title: 'Asset transferred from you',
                message: "{$asset->asset_code} — {$asset->name} was transferred from you to {$destinationLabel} by {$actor->name}. Reason: {$transferReason}",
                url: route('employee.assets'),
                details: ['asset_id' => $asset->id, 'assignment_id' => $newAssignment->id],
            ));
        }
        if ($newEmployee && $newEmployee->id !== $fromEmployeeId) {
            $fromClause = $sourceLabel ? " from {$sourceLabel}" : '';
            $newEmployee->user?->notify(new AssetOperationNotification(
                kind: 'asset_transfer',
                title: 'Asset transferred to you',
                message: "{$asset->asset_code} — {$asset->name} was transferred to you{$fromClause} by {$actor->name}. Reason: {$transferReason}",
                url: route('employee.assets'),
                details: ['asset_id' => $asset->id, 'assignment_id' => $newAssignment->id],
            ));
        }
    }
}
