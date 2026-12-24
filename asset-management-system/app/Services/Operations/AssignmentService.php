<?php

namespace App\Services\Operations;

use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetAssignment;
use App\Models\AssetStatusHistory;
use App\Models\Employee;
use App\Models\Location;
use App\Models\User;
use App\Notifications\AssetOperationNotification;
use App\Services\Assets\AssetHistoryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Business logic for assigning assets, editing open assignments, and reversing assignments.
 */
class AssignmentService
{
    public function __construct(private readonly AssetHistoryService $history) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return int Number of assigned assets
     */
    public function assign(array $validated, User $actor, ?int $departmentScopeId = null): int
    {
        $assetIds = $validated['asset_ids'] ?? [$validated['asset_id']];

        DB::transaction(function () use ($validated, $assetIds, $actor, $departmentScopeId): void {
            $employee = ($validated['assignment_type'] === 'employee')
                ? Employee::query()->with('user')->lockForUpdate()->findOrFail($validated['employee_id']) : null;
            $location = $validated['assignment_type'] === 'location'
                ? Location::query()->lockForUpdate()->findOrFail($validated['location_id']) : null;

            if ($departmentScopeId !== null) {
                abort_unless(($employee?->department_id ?? $location?->department_id) === $departmentScopeId, 403);
            }
            abort_if($employee && ($employee->employment_status !== 'active' || ($employee->user && ! $employee->user->is_active)), 422,
                'Only active employees can receive assets.');
            abort_if($location && ! $location->is_active, 422, 'Only active locations can receive assets.');

            foreach ($assetIds as $assetId) {
                $asset = Asset::query()->lockForUpdate()->findOrFail($assetId);
                if ($departmentScopeId !== null) {
                    $allowed = Asset::query()->forDepartment($departmentScopeId)->whereKey($asset->id)->exists()
                        || ! AssetAssignment::query()->where('asset_id', $asset->id)->exists();
                    abort_unless($allowed, 403);
                }
                abort_unless($asset->status === 'available' && $asset->current_employee_id === null, 422,
                    'Only available assets can be assigned.');
                abort_if(AssetAssignment::query()->where('asset_id', $asset->id)->whereNull('closed_at')->exists(), 422,
                    'This asset already has an open assignment record.');
                abort_unless($asset->canReceiveAssignment(), 422, 'Only Good or Fair assets without an active maintenance request can be assigned.');

                $oldStatus = $asset->status;
                $assignment = AssetAssignment::query()->create([
                    'asset_id' => $asset->id,
                    'assignment_type' => $validated['assignment_type'],
                    'assigned_at' => $validated['assigned_at'],
                    'remarks' => $validated['remarks'] ?? null,
                    'employee_id' => $employee?->id,
                    'location_id' => $location?->id,
                    'assigned_by_user_id' => $actor->id,
                ]);
                $asset->update([
                    'status' => 'assigned',
                    'current_employee_id' => $employee?->id,
                    'location_id' => $location?->id,
                    'updated_by' => $actor->id,
                ]);
                $this->history->recordStatusChange($asset, $actor, $oldStatus, 'assigned', $asset->condition, $asset->condition, $validated['remarks'] ?? null);

                $target = $employee ? trim("{$employee->first_name} {$employee->last_name}") : $location->name;
                $this->history->recordActivity($asset, $actor, 'assigned', "Assigned {$asset->asset_code} to {$target}.", [
                    'assignment_id' => $assignment->id,
                    'previous_condition' => $asset->condition,
                    'condition' => $asset->condition,
                    'assignment_type' => $validated['assignment_type'],
                    'employee_id' => $employee?->id,
                    'location_id' => $location?->id,
                    'previous_status' => $oldStatus,
                    'status' => $asset->status,
                ], $assignment->assigned_at);

                $employee?->user?->notify(new AssetOperationNotification(
                    kind: 'asset_assignment',
                    title: 'Asset assigned to you',
                    message: "{$asset->asset_code} — {$asset->name} has been assigned to you.",
                    url: route('employee.dashboard'),
                    details: ['asset_id' => $asset->id],
                ));
            }
        });

        return count($assetIds);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function update(int $recordId, array $validated, User $actor, ?int $departmentScopeId = null): void
    {
        DB::transaction(function () use ($recordId, $validated, $actor, $departmentScopeId): void {
            $assignment = AssetAssignment::query()->lockForUpdate()->findOrFail($recordId);
            abort_if($assignment->source_action === 'TRANSFER' || $assignment->nextAssignments()->exists(), 422,
                'Assignments in a transfer chain cannot be edited. Edit or delete the later transfer first.');
            abort_if($assignment->closed_at !== null || $assignment->assetReturn()->exists(), 422,
                'Closed assignments are historical records. Edit the associated return or transfer instead.');
            $this->assertDepartmentAccess($assignment, $departmentScopeId);
            abort_if($this->history->hasLaterAssetActivity($assignment->asset_id, $assignment->assigned_at, 'asset_assignments', $assignment->id)
                || $this->history->hasLaterStatusHistory($assignment->asset_id, $assignment->assigned_at), 422,
                'This assignment has later asset transactions. Edit or delete the later transaction first.');
            abort_if(AssetAssignment::query()->where('asset_id', $assignment->asset_id)
                ->where('id', '!=', $assignment->id)
                ->where(function (Builder $query) use ($assignment): void {
                    $query->where('assigned_at', '>=', $assignment->assigned_at)
                        ->orWhere('closed_at', '>', $assignment->assigned_at);
                })->exists(), 422,
                'This assignment has dependent transactions. Edit or delete the later transaction first.');

            $asset = Asset::query()->lockForUpdate()->findOrFail($assignment->asset_id);
            abort_unless($this->matchesCurrentAsset($assignment, $asset), 422,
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
            $asset->update(['updated_by' => $actor->id]);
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

    public function delete(int $recordId, User $actor, ?int $departmentScopeId = null): void
    {
        $assignment = AssetAssignment::query()->findOrFail($recordId);
        abort_if($assignment->source_action === 'TRANSFER', 422, 'Delete a transfer through its transfer history record.');
        abort_if($assignment->closed_at !== null, 422, 'Closed assignments are historical records. Delete the associated return or transfer first.');
        abort_if($assignment->nextAssignments()->exists(), 422, 'This assignment has dependent transfers. Delete the later transfer first.');
        $this->assertDepartmentAccess($assignment, $departmentScopeId);
        abort_if($assignment->assetReturn()->exists(), 422, 'Delete the associated return first, then delete this assignment.');
        abort_if($this->history->hasLaterAssetActivity($assignment->asset_id, $assignment->assigned_at, 'asset_assignments', $assignment->id), 422,
            'This assignment has later asset transactions. Delete the later transaction first.');
        abort_if($this->history->hasLaterStatusHistory($assignment->asset_id, $assignment->assigned_at), 422,
            'This assignment has later status transactions. Delete the later transaction first.');

        DB::transaction(function () use ($recordId, $actor, $departmentScopeId): void {
            $assignment = AssetAssignment::query()->lockForUpdate()->findOrFail($recordId);
            abort_if($assignment->source_action === 'TRANSFER' || $assignment->closed_at !== null
                || $assignment->nextAssignments()->exists() || $assignment->assetReturn()->exists(), 422,
                'Only a current open assignment without returns or transfers can be deleted.');
            $this->assertDepartmentAccess($assignment, $departmentScopeId);
            abort_if($this->history->hasLaterAssetActivity($assignment->asset_id, $assignment->assigned_at, 'asset_assignments', $assignment->id)
                || $this->history->hasLaterStatusHistory($assignment->asset_id, $assignment->assigned_at), 422,
                'This assignment has later asset transactions. Delete the later transaction first.');

            $asset = Asset::query()->lockForUpdate()->findOrFail($assignment->asset_id);
            abort_unless($this->matchesCurrentAsset($assignment, $asset), 422,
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
                'updated_by' => $actor->id,
            ]);
            $this->history->recordStatusChange($asset, $actor, 'assigned', 'available', $asset->condition, $asset->condition, 'Assignment transaction deleted.');
            $this->history->recordActivity($asset, $actor, 'assignment_reversed', "Assignment for {$asset->asset_code} was deleted.", ['assignment_id' => $assignment->id]);
            $assignment->delete();
        });
    }

    public function matchesCurrentAsset(AssetAssignment $assignment, Asset $asset): bool
    {
        return $asset->status === 'assigned'
            && $asset->currentAssignment?->id === $assignment->id
            && ($assignment->assignment_type === 'location'
                ? $asset->current_employee_id === null && (int) $asset->location_id === (int) $assignment->location_id
                : (int) $asset->current_employee_id === (int) $assignment->employee_id);
    }

    public function assertDepartmentAccess(AssetAssignment $assignment, ?int $departmentScopeId): void
    {
        if ($departmentScopeId === null) {
            return;
        }
        $assignment->loadMissing(['employee', 'location']);
        $holderDepartmentId = $assignment->employee?->department_id ?? $assignment->location?->department_id;
        abort_unless((int) $holderDepartmentId === $departmentScopeId, 403);
    }
}
