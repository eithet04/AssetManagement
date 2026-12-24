<?php

namespace App\Services\Operations;

use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetAssignment;
use App\Models\AssetReturn;
use App\Models\AssetStatusHistory;
use App\Models\Employee;
use App\Models\Location;
use App\Models\MaintenanceHistory;
use App\Models\MaintenanceRecord;
use App\Models\User;
use App\Notifications\AssetOperationNotification;
use App\Services\Assets\AssetHistoryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Business logic for recording, updating, and reversing asset returns.
 */
class ReturnService
{
    public function __construct(
        private readonly AssetHistoryService $history,
        private readonly AssignmentService $assignments,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array{sent_for_repair: bool, return_id: int, asset_code: string}
     */
    public function record(AssetAssignment $assignment, array $validated, User $actor): array
    {
        $result = DB::transaction(function () use ($validated, $actor, $assignment): array {
            $asset = Asset::query()->lockForUpdate()->findOrFail($assignment->asset_id);
            $lockedAssignment = AssetAssignment::query()->lockForUpdate()->findOrFail($assignment->id);

            if ($actor->role?->slug === User::ROLE_EMPLOYEE) {
                abort_unless((int) $lockedAssignment->employee_id === (int) Employee::query()->where('user_id', $actor->id)->value('id'), 403);
            }
            abort_if($lockedAssignment->closed_at !== null || AssetReturn::query()->where('asset_assignment_id', $lockedAssignment->id)->exists(), 422,
                'This assignment has already been returned.');

            $returnLocation = Location::query()->lockForUpdate()->findOrFail($validated['return_location_id']);
            abort_unless($returnLocation->is_active, 422, 'Select an active return location.');
            abort_unless($lockedAssignment->assignment_type === 'location'
                ? $asset->location_id === $lockedAssignment->location_id
                : $asset->current_employee_id === $lockedAssignment->employee_id, 422,
                'The asset holder no longer matches this assignment.');
            abort_if($lockedAssignment->assigned_at && Carbon::parse($validated['returned_at'])->startOfDay()->lt($lockedAssignment->assigned_at->copy()->startOfDay()), 422,
                'The return date cannot be earlier than the assignment date.');

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $validated['returned_at']) && $lockedAssignment->assigned_at && Carbon::parse($validated['returned_at'])->lt($lockedAssignment->assigned_at)) {
                $validated['returned_at'] = $lockedAssignment->assigned_at->copy()->addSecond()->toDateTimeString();
            }

            $atIt = MaintenanceRecord::query()->where('asset_id', $asset->id)
                ->whereIn('status', MaintenanceRecord::AT_IT)->exists();
            $sendForRepair = ! $atIt && $validated['next_status'] === 'send_to_it';
            $validated['next_status'] = 'available';
            if ($atIt) {
                $validated['returned_condition'] = 'under_maintenance';
            }
            $reportedProblem = MaintenanceRecord::query()->where('asset_id', $asset->id)->open()->first();

            $oldStatus = $asset->status;
            $oldCondition = $asset->condition;
            $return = AssetReturn::query()->create([
                ...$validated,
                'asset_assignment_id' => $lockedAssignment->id,
                'asset_id' => $asset->id,
                'received_by_user_id' => $actor->id,
            ]);
            $lockedAssignment->update(['closed_at' => $validated['returned_at']]);
            $asset->update([
                'current_employee_id' => null,
                'location_id' => $returnLocation->id,
                'status' => $validated['next_status'],
                'condition' => $validated['returned_condition'],
                'updated_by' => $actor->id,
            ]);

            $this->history->recordStatusChange($asset, $actor, $oldStatus, $asset->status, $oldCondition, $asset->condition, $validated['remarks'] ?? null, $validated['returned_at']);
            $this->history->recordActivity($asset, $actor, 'returned', "{$asset->asset_code} was returned to {$returnLocation->name}.", [
                'return_id' => $return->id,
                'assignment_id' => $lockedAssignment->id,
                'return_location_id' => $returnLocation->id,
                'previous_status' => $oldStatus,
                'status' => $asset->status,
                'previous_condition' => $oldCondition,
                'condition' => $asset->condition,
            ], $validated['returned_at']);

            if ($sendForRepair) {
                $this->createRepairRequestOnReturn($asset, $lockedAssignment, $reportedProblem, $validated, $actor);
            }

            $lockedAssignment->employee?->user?->notify(new AssetOperationNotification(
                kind: 'asset_return',
                title: 'Asset return recorded',
                message: "{$asset->asset_code} was recorded as returned.",
                url: route('employee.dashboard'),
                details: ['asset_id' => $asset->id, 'assignment_id' => $lockedAssignment->id],
            ));

            return ['sent_for_repair' => $sendForRepair, 'return_id' => $return->id, 'asset_code' => $asset->asset_code];
        });

        if ($actor->role?->slug === User::ROLE_EMPLOYEE) {
            $this->history->notifyRoleUsers(
                'asset_return',
                'Asset returned',
                "{$actor->name} returned {$result['asset_code']}.",
                route('operations.assignments').'#return-history',
                ['asset_id' => $assignment->asset_id, 'assignment_id' => $assignment->id, 'return_id' => $result['return_id']],
                [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER],
            );
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function update(AssetReturn $return, array $validated, User $actor, ?int $departmentScopeId = null): void
    {
        $return->loadMissing('assetAssignment');
        $this->assignments->assertDepartmentAccess($return->assetAssignment, $departmentScopeId);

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

        DB::transaction(function () use ($return, $validated, $actor, $history): void {
            $return->update($validated);
            $return->assetAssignment->update(['closed_at' => $validated['returned_at']]);
            $return->asset->update([
                'status' => $validated['next_status'],
                'condition' => $validated['returned_condition'],
                'location_id' => $validated['return_location_id'],
                'updated_by' => $actor->id,
            ]);
            $history->update([
                'new_status' => $validated['next_status'],
                'new_condition' => $validated['returned_condition'],
                'changed_at' => $validated['returned_at'],
                'remarks' => $validated['remarks'] ?? null,
            ]);
            AssetActivity::query()->where('asset_id', $return->asset_id)
                ->where('action_type', 'returned')->where('reference_type', 'asset_returns')->where('reference_id', $return->id)
                ->get()
                ->each(function (AssetActivity $activity) use ($validated): void {
                    $activity->update([
                        'occurred_at' => $validated['returned_at'],
                        'new_status' => $validated['next_status'],
                        'new_condition' => $validated['returned_condition'],
                        'details' => array_replace($activity->details ?? [], [
                            'status' => $validated['next_status'],
                            'condition' => $validated['returned_condition'],
                        ]),
                    ]);
                });
        });
    }

    public function delete(AssetReturn $return, User $actor, ?int $departmentScopeId = null): void
    {
        $return->loadMissing('assetAssignment');
        $this->assignments->assertDepartmentAccess($return->assetAssignment, $departmentScopeId);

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

        DB::transaction(function () use ($return, $history, $actor): void {
            $return->asset->update([
                'status' => $history->old_status ?? 'assigned',
                'condition' => $history->old_condition ?? $return->returned_condition,
                'current_employee_id' => $return->assetAssignment->employee_id,
                'location_id' => $return->assetAssignment->location_id,
                'updated_by' => $actor->id,
            ]);
            $return->assetAssignment->update(['closed_at' => null]);
            $return->delete();
            $history->delete();
            $this->history->recordStatusChange(
                $return->asset,
                $actor,
                $history->new_status,
                $history->old_status ?? 'assigned',
                $history->new_condition ?? $return->returned_condition,
                $history->old_condition ?? $return->returned_condition,
                'Return transaction deleted.',
            );
            $this->history->recordActivity(
                $return->asset,
                $actor,
                'return_reversed',
                "Return transaction for {$return->asset->asset_code} was deleted.",
                ['return_id' => $return->id, 'assignment_id' => $return->asset_assignment_id],
            );
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function createRepairRequestOnReturn(
        Asset $asset,
        AssetAssignment $lockedAssignment,
        ?MaintenanceRecord $reportedProblem,
        array $validated,
        User $actor,
    ): void {
        $problemDescription = $validated['remarks'] ?? "Returned in {$asset->condition} condition and needs checking.";
        $record = $reportedProblem ?? MaintenanceRecord::query()->create([
            'asset_id' => $asset->id,
            'created_by_user_id' => $lockedAssignment->employee?->user_id,
            'description' => $problemDescription,
            'status' => 'reported',
            'reported_at' => now(),
        ]);
        if ($reportedProblem) {
            $record->update(['description' => trim($record->description."\n\nReturn handover: ".$problemDescription)]);
        }
        MaintenanceHistory::query()->create([
            'maintenance_record_id' => $record->id,
            'asset_id' => $asset->id,
            'action' => $reportedProblem ? 'returned_with_existing_request' : 'request_submitted_on_return',
            'previous_status' => $reportedProblem?->status,
            'new_status' => $record->status,
            'performed_by_user_id' => $actor->id,
            'occurred_at' => now(),
            'remarks' => $problemDescription,
        ]);

        $reviewers = User::query()->where('is_active', true)
            ->whereHas('role', fn (Builder $role) => $role->whereIn('slug', [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER]))->get();
        Notification::send($reviewers, new AssetOperationNotification(
            kind: 'maintenance_report',
            title: 'Returned asset needs maintenance review',
            message: "Returned asset {$asset->asset_code} was reported for maintenance: {$problemDescription}",
            url: route('operations.maintenance').'#reported',
            details: ['maintenance_record_id' => $record->id, 'request_id' => $record->id, 'asset_id' => $asset->id],
        ));
    }
}
