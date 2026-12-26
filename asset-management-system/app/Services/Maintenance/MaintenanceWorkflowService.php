<?php

namespace App\Services\Maintenance;

use App\Actions\Maintenance\NotifyMaintenanceParticipants;
use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetAssignment;
use App\Models\AssetStatusHistory;
use App\Models\Employee;
use App\Models\MaintenanceHistory;
use App\Models\MaintenanceRecord;
use App\Models\User;
use App\Notifications\AssetOperationNotification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Business logic for the complete maintenance lifecycle:
 * problem reporting, direct start, approval, rejection, repair progress, and completion.
 */
class MaintenanceWorkflowService
{
    /**
     * @param  array<string, mixed>  $validated
     */
    public function reportProblem(array $validated, ?UploadedFile $photo, User $reporter): MaintenanceRecord
    {
        $employee = Employee::query()->where('user_id', $reporter->id)->first();
        abort_unless($employee, 403, 'Your account needs an employee profile before reporting an asset problem.');

        $record = DB::transaction(function () use ($validated, $photo, $reporter, $employee): MaintenanceRecord {
            $asset = Asset::query()->lockForUpdate()->findOrFail($validated['asset_id']);
            $role = $reporter->role?->slug;
            $authorized = $asset->current_employee_id === $employee->id
                || ($role === User::ROLE_MANAGER
                    && $employee->department_id
                    && Asset::query()->forDepartment($employee->department_id)->whereKey($asset->id)->exists());
            abort_unless($authorized, 404);
            abort_if(
                MaintenanceRecord::query()->where('asset_id', $asset->id)->open()->exists(),
                422,
                'A problem with this asset has already been reported. The administrator will review it.',
            );

            $record = MaintenanceRecord::query()->create([
                'asset_id' => $asset->id,
                'description' => $validated['description'],
                'problem_type' => $validated['problem_type'] ?? null,
                'created_by_user_id' => $reporter->id,
                'status' => 'reported',
                'reported_at' => now(),
                'attachment_path' => $photo?->store('maintenance-photos', 'local'),
            ]);

            AssetActivity::query()->create([
                'asset_id' => $asset->id,
                'user_id' => $reporter->id,
                'action_type' => 'problem_reported',
                'description' => "Problem reported for {$asset->asset_code}: {$validated['description']}",
                'details' => ['maintenance_record_id' => $record->id],
                'occurred_at' => now(),
            ]);

            $this->recordHistory($record, 'request_submitted', null, 'reported', $reporter, $record->description);

            return $record;
        });

        $asset = $record->asset;
        // Notify all active users whose role grants `maintenance.manage` or `maintenance.inspect` (built-in or custom roles),
        // excluding the reporter (who receives their own confirmation notification below).
        $reviewers = User::query()
            ->with('role.permissions')
            ->where('is_active', true)
            ->whereNotNull('role_id')
            ->whereKeyNot($reporter->id)
            ->get()
            ->filter(fn (User $user): bool => $user->hasAnyPermission(['maintenance.manage', 'maintenance.inspect']));

        foreach ($reviewers as $reviewer) {
            $url = $reviewer->hasAnyPermission(['maintenance.manage', 'maintenance.view'])
                ? route('operations.maintenance').'#reported'
                : route('it.assets.show', $asset);

            $reviewer->notify(new AssetOperationNotification(
                kind: 'maintenance_report',
                title: 'Problem reported',
                message: "{$reporter->name} reported a problem with {$asset->asset_code} · {$asset->name}: {$record->description}",
                url: $url,
                details: ['maintenance_record_id' => $record->id, 'request_id' => $record->id, 'asset_id' => $asset->id],
            ));
        }

        $reporter->notify(new AssetOperationNotification(
            kind: 'maintenance_report',
            title: 'Problem report sent',
            message: "Your report about {$asset->asset_code} was sent for maintenance review.",
            url: route('operations.my-maintenance'),
            details: ['maintenance_record_id' => $record->id, 'request_id' => $record->id, 'asset_id' => $asset->id],
        ));

        return $record;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function startDirect(array $validated, ?UploadedFile $photo, User $actor): MaintenanceRecord
    {
        return DB::transaction(function () use ($validated, $photo, $actor): MaintenanceRecord {
            $asset = Asset::query()->lockForUpdate()->findOrFail($validated['asset_id']);
            abort_if($asset->status === 'disposed', 422, 'This asset has been disposed.');
            abort_if(MaintenanceRecord::query()->where('asset_id', $asset->id)->open()->exists(), 422, 'This asset already has an open maintenance request.');

            $previousAssetStatus = $asset->status;
            $previousCondition = $asset->condition;

            $record = MaintenanceRecord::query()->create([
                'asset_id' => $asset->id,
                'description' => $validated['description'],
                'problem_type' => $validated['problem_type'] ?? null,
                'created_by_user_id' => $actor->id,
                'approved_by_user_id' => $actor->id,
                'approved_at' => now(),
                'status' => 'in_progress',
                'reported_at' => now(),
                'attachment_path' => $photo?->store('maintenance-photos', 'local'),
            ]);

            $asset->update(['condition' => 'under_maintenance', 'updated_by' => $actor->id]);

            if ($previousCondition !== $asset->condition) {
                AssetStatusHistory::query()->create([
                    'asset_id' => $asset->id,
                    'changed_by_user_id' => $actor->id,
                    'old_status' => $previousAssetStatus,
                    'new_status' => $asset->status,
                    'old_condition' => $previousCondition,
                    'new_condition' => $asset->condition,
                    'changed_at' => now(),
                    'remarks' => "Maintenance #{$record->id} started.",
                ]);
            }

            AssetActivity::query()->create([
                'asset_id' => $asset->id,
                'user_id' => $actor->id,
                'action_type' => 'maintenance_started',
                'previous_status' => $previousAssetStatus,
                'new_status' => $asset->status,
                'previous_condition' => $previousCondition,
                'new_condition' => $asset->condition,
                'description' => "Started maintenance for {$asset->asset_code}: {$validated['description']}",
                'details' => ['maintenance_record_id' => $record->id],
                'occurred_at' => now(),
            ]);

            $this->recordHistory($record, 'maintenance_started', null, 'in_progress', $actor, $validated['description']);

            return $record;
        });
    }

    public function approve(MaintenanceRecord $maintenanceRecord, User $actor): void
    {
        DB::transaction(function () use ($maintenanceRecord, $actor): void {
            $record = MaintenanceRecord::query()->lockForUpdate()->findOrFail($maintenanceRecord->id);
            abort_unless($record->status === 'reported', 422, 'Only pending requests can be approved.');
            $asset = Asset::query()->lockForUpdate()->findOrFail($record->asset_id);
            abort_if($asset->status === 'disposed', 422, 'This asset has been disposed.');

            $previousAssetStatus = $asset->status;
            $previousCondition = $asset->condition;

            $record->update([
                'status' => 'in_progress',
                'approved_by_user_id' => $actor->id,
                'approved_at' => now(),
            ]);
            $asset->update(['condition' => 'under_maintenance', 'updated_by' => $actor->id]);

            if ($previousCondition !== $asset->condition) {
                AssetStatusHistory::query()->create([
                    'asset_id' => $asset->id,
                    'changed_by_user_id' => $actor->id,
                    'old_status' => $previousAssetStatus,
                    'new_status' => $asset->status,
                    'old_condition' => $previousCondition,
                    'new_condition' => $asset->condition,
                    'changed_at' => now(),
                    'remarks' => "Maintenance #{$record->id} approved and started.",
                ]);
            }

            AssetActivity::query()->create([
                'asset_id' => $asset->id,
                'user_id' => $actor->id,
                'action_type' => 'maintenance_started',
                'previous_status' => $previousAssetStatus,
                'new_status' => $asset->status,
                'previous_condition' => $previousCondition,
                'new_condition' => $asset->condition,
                'description' => "Maintenance #{$record->id} approved for {$asset->asset_code}; asset condition set to Under maintenance.",
                'details' => ['maintenance_record_id' => $record->id],
                'occurred_at' => now(),
            ]);

            $this->recordHistory($record, 'request_approved', 'reported', 'in_progress', $actor, 'Approved and marked under maintenance.');

            $record->createdBy?->notify(new AssetOperationNotification(
                kind: 'maintenance_update',
                title: 'Maintenance request approved',
                message: "Your maintenance request #{$record->id} for {$asset->asset_code} was approved and is now under maintenance.",
                url: route('operations.my-maintenance'),
                details: ['maintenance_record_id' => $record->id, 'request_id' => $record->id, 'asset_id' => $record->asset_id],
            ));
        });
    }

    public function reject(MaintenanceRecord $maintenanceRecord, string $rejectionReason, User $actor): void
    {
        $record = DB::transaction(function () use ($maintenanceRecord, $rejectionReason, $actor): MaintenanceRecord {
            $record = MaintenanceRecord::query()->lockForUpdate()->findOrFail($maintenanceRecord->id);
            abort_unless($record->status === 'reported', 422, 'Only pending requests can be turned down.');
            $previousStatus = $record->status;

            $record->update([
                'status' => 'rejected',
                'rejection_reason' => $rejectionReason,
            ]);

            $this->recordHistory($record, 'request_rejected', $previousStatus, 'rejected', $actor, $rejectionReason);

            AssetActivity::query()->create([
                'asset_id' => $record->asset_id,
                'user_id' => $actor->id,
                'action_type' => 'problem_report_rejected',
                'description' => "Problem report #{$record->id} turned down: {$rejectionReason}",
                'details' => ['maintenance_record_id' => $record->id],
                'occurred_at' => now(),
            ]);

            return $record;
        });

        $record->createdBy?->notify(new AssetOperationNotification(
            kind: 'maintenance_report',
            title: 'Problem report turned down',
            message: "Your report about {$record->asset?->asset_code} was turned down: {$record->rejection_reason}",
            url: route('operations.my-maintenance'),
            details: ['maintenance_record_id' => $record->id, 'request_id' => $record->id, 'asset_id' => $record->asset_id],
        ));
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function complete(MaintenanceRecord $maintenanceRecord, array $validated, User $actor): void
    {
        $record = DB::transaction(function () use ($maintenanceRecord, $actor, $validated): MaintenanceRecord {
            $record = MaintenanceRecord::query()->lockForUpdate()->findOrFail($maintenanceRecord->id);
            abort_unless(
                in_array($record->status, ['approved', 'requested', 'in_progress', 'awaiting_receipt'], true),
                422,
                'Only active maintenance tasks can be completed.',
            );
            $asset = Asset::query()->lockForUpdate()->findOrFail($record->asset_id);
            abort_if($asset->status === 'disposed', 422, 'This asset has been disposed.');

            $previousAssetStatus = $asset->status;
            $previousCondition = $asset->condition;
            $finalCondition = $validated['final_condition'];
            $outcome = in_array($finalCondition, Asset::ASSIGNABLE_CONDITIONS, true) ? 'repaired' : 'not_repairable';
            $hasActiveAssignment = $asset->current_employee_id !== null
                || AssetAssignment::query()->where('asset_id', $asset->id)->whereNull('closed_at')->exists();

            $targetStatus = ($outcome === 'not_repairable' || ! $hasActiveAssignment)
                ? 'available'
                : $validated['asset_status'];

            $assetUpdates = [
                'status' => $targetStatus,
                'condition' => $finalCondition,
                'updated_by' => $actor->id,
            ];
            if ($targetStatus === 'available') {
                AssetAssignment::query()->where('asset_id', $asset->id)->whereNull('closed_at')->update(['closed_at' => now()]);
                $assetUpdates['current_employee_id'] = null;
            }
            $asset->update($assetUpdates);

            if ($previousAssetStatus !== $asset->status || $previousCondition !== $asset->condition) {
                AssetStatusHistory::query()->create([
                    'asset_id' => $asset->id,
                    'changed_by_user_id' => $actor->id,
                    'old_status' => $previousAssetStatus,
                    'new_status' => $asset->status,
                    'old_condition' => $previousCondition,
                    'new_condition' => $asset->condition,
                    'changed_at' => now(),
                    'remarks' => $validated['handover_remarks'] ?? "Maintenance #{$record->id} completed; status set to {$asset->status} ({$asset->condition}).",
                ]);
            }

            $previousStatus = $record->status;
            $record->update([
                'status' => 'completed',
                'outcome' => $outcome,
                'final_condition' => $finalCondition,
                'cost' => $validated['cost'] ?? $record->cost,
                'repair_description' => $validated['repair_description'] ?? $record->repair_description,
                'handover_remarks' => $validated['handover_remarks'] ?? null,
                'completed_at' => now(),
                'received_by_user_id' => $actor->id,
                'received_at' => now(),
            ]);

            $this->recordHistory(
                $record,
                'maintenance_completed',
                $previousStatus,
                'completed',
                $actor,
                $validated['handover_remarks'] ?? $validated['repair_description'] ?? "Status restored to {$asset->status} ({$asset->condition}).",
            );

            AssetActivity::query()->create([
                'asset_id' => $asset->id,
                'user_id' => $actor->id,
                'action_type' => 'maintenance_completed',
                'previous_status' => $previousAssetStatus,
                'new_status' => $asset->status,
                'previous_condition' => $previousCondition,
                'new_condition' => $asset->condition,
                'description' => "Maintenance #{$record->id} completed for {$asset->asset_code}; asset is now {$asset->status} ({$asset->condition}).",
                'details' => ['maintenance_record_id' => $record->id, 'outcome' => $outcome],
                'occurred_at' => now(),
            ]);

            return $record->load(['asset', 'createdBy']);
        });

        $summary = $record->outcome === 'repaired'
            ? "Maintenance for {$record->asset?->name} ({$record->asset?->asset_code}) is complete. The asset is ready to use again (Status: {$record->asset?->status}, Condition: {$record->asset?->condition})."
            : "Maintenance for {$record->asset?->name} ({$record->asset?->asset_code}) is closed. The asset could not be repaired and remains Damaged.";

        $record->createdBy?->notify(new AssetOperationNotification(
            kind: 'maintenance_completed',
            title: 'Asset maintenance completed',
            message: $summary,
            url: route('operations.my-maintenance'),
            details: ['maintenance_record_id' => $record->id, 'request_id' => $record->id, 'asset_id' => $record->asset_id],
        ));
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function updateProgress(MaintenanceRecord $maintenanceRecord, array $validated, User $technician): void
    {
        DB::transaction(function () use ($validated, $maintenanceRecord, $technician): void {
            $record = MaintenanceRecord::query()->lockForUpdate()->findOrFail($maintenanceRecord->id);
            abort_unless($record->assigned_to_user_id === $technician->id, 403);
            abort_unless(in_array($record->status, ['requested', 'in_progress'], true), 422, 'Only your assigned task can be updated.');

            $asset = Asset::query()->lockForUpdate()->findOrFail($record->asset_id);
            abort_unless($asset->condition === 'under_maintenance', 422, 'The asset condition must remain Under maintenance during repair.');

            $previousStatus = $record->status;
            $outcome = $validated['status'] === 'awaiting_receipt' ? $validated['outcome'] : null;
            abort_if($outcome === 'repaired' && ($validated['condition'] ?? null) === 'damaged', 422, 'A repaired asset must have Good or Fair condition.');

            $record->update([
                'cost' => $validated['cost'] ?? $record->cost,
                'status' => $validated['status'],
                'outcome' => $outcome ?? $record->outcome,
                'repair_description' => $validated['repair_description'] ?? $record->repair_description,
                'technical_notes' => $validated['technical_notes'],
                'replaced_parts' => $validated['replaced_parts'] ?? $record->replaced_parts,
                'final_condition' => $outcome && $outcome !== 'repaired' ? 'damaged' : ($validated['condition'] ?? $record->final_condition),
                'completed_at' => $validated['status'] === 'awaiting_receipt' ? now() : $record->completed_at,
                'returned_at' => $validated['status'] === 'awaiting_receipt' ? now() : $record->returned_at,
            ]);

            $this->recordHistory(
                $record,
                $validated['status'] === 'awaiting_receipt' ? 'repair_completed' : 'repair_progress_updated',
                $previousStatus,
                $record->status,
                $technician,
                $validated['technical_notes'],
            );

            app(NotifyMaintenanceParticipants::class)->handle(
                $record,
                'Maintenance progress updated',
                "Maintenance #{$record->id} for {$asset->asset_code} updated: {$record->statusLabel()}.",
            );
        });
    }

    private function recordHistory(
        MaintenanceRecord $record,
        string $action,
        ?string $previousStatus,
        string $newStatus,
        User $performedBy,
        ?string $remarks = null,
    ): void {
        MaintenanceHistory::query()->create([
            'maintenance_record_id' => $record->id,
            'asset_id' => $record->asset_id,
            'action' => $action,
            'previous_status' => $previousStatus,
            'new_status' => $newStatus,
            'performed_by_user_id' => $performedBy->id,
            'occurred_at' => now(),
            'remarks' => $remarks,
        ]);
    }
}
