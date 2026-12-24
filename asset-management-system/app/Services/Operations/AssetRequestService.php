<?php

namespace App\Services\Operations;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetRequest;
use App\Models\AssetRequestHistory;
use App\Models\Employee;
use App\Models\User;
use App\Notifications\AssetOperationNotification;
use App\Services\Assets\AssetHistoryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Business logic for employee/manager asset request submission, review, fulfillment, and cancellation.
 */
class AssetRequestService
{
    public function __construct(private readonly AssetHistoryService $history) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function submit(array $validated, User $user): AssetRequest
    {
        $departmentId = $user->employee?->department_id;
        if ($user->role?->slug === User::ROLE_MANAGER) {
            abort_unless($departmentId, 422, 'Your account must be linked to a department before you can submit a request.');
        }

        $businessReason = $validated['business_reason'];
        if (! empty($validated['requested_asset'])) {
            $businessReason = "Requested asset: {$validated['requested_asset']}\n\n{$businessReason}";
        }
        if (! empty($validated['additional_remarks'])) {
            $businessReason .= "\n\nAdditional remarks: {$validated['additional_remarks']}";
        }

        $assetRequest = DB::transaction(function () use ($validated, $businessReason, $departmentId, $user): AssetRequest {
            $assetRequest = AssetRequest::query()->create([
                'category_id' => $validated['category_id'],
                'business_reason' => $businessReason,
                'requester_user_id' => $user->id,
                'department_id' => $departmentId,
                'status' => 'pending',
            ]);
            $this->recordHistory($assetRequest, 'submitted', null, 'pending', $user);

            return $assetRequest;
        });

        $this->history->notifyRoleUsers(
            'asset_request',
            'New asset request',
            "{$user->name} submitted an asset request for review.",
            route('operations.requests'),
            ['request_id' => $assetRequest->id, 'requester_user_id' => $user->id],
            [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER],
            $departmentId,
        );

        return $assetRequest;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function updateOwn(AssetRequest $assetRequest, array $validated, User $user): void
    {
        $assetRequest->update([
            'category_id' => $validated['category_id'],
            'department_id' => $user->employee?->department_id,
            'business_reason' => $validated['business_reason'],
        ]);

        $this->recordHistory($assetRequest, 'updated', 'pending', 'pending', $user);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function review(AssetRequest $assetRequest, array $validated, User $reviewer): void
    {
        DB::transaction(function () use ($validated, $reviewer, $assetRequest): void {
            $assetRequest = AssetRequest::query()->lockForUpdate()->findOrFail($assetRequest->id);
            abort_unless($assetRequest->status === 'pending', 422, 'Only pending requests can be approved or cancelled.');

            $requester = User::query()->with(['employee.department', 'role'])->find($assetRequest->requester_user_id);
            abort_unless($requester, 422, 'The requester account is no longer available.');
            $previousStatus = $assetRequest->status;

            if ($validated['decision'] === 'cancel') {
                $assetRequest->update([
                    'status' => 'cancelled',
                    'reviewed_by_user_id' => $reviewer->id,
                    'reviewed_at' => now(),
                    'cancelled_by_user_id' => $reviewer->id,
                    'cancelled_at' => now(),
                    'cancellation_reason' => $validated['cancellation_reason'],
                ]);
                $this->recordHistory($assetRequest, 'cancelled', $previousStatus, 'cancelled', $reviewer, null, $validated['cancellation_reason']);
                $requester->notify(new AssetOperationNotification(
                    kind: 'asset_request_cancelled',
                    title: 'Asset request cancelled',
                    message: "Your request for {$assetRequest->category?->name} was cancelled. Reason: {$validated['cancellation_reason']}",
                    url: $this->requesterRequestsUrl($requester),
                    details: ['request_id' => $assetRequest->id, 'status' => 'cancelled', 'action_at' => now()->toIso8601String()],
                ));

                return;
            }

            $asset = Asset::query()->with('category')->lockForUpdate()->findOrFail($validated['asset_id']);
            abort_unless($asset->status === 'available' && $asset->current_employee_id === null, 422, 'The selected asset is no longer available.');
            abort_if($asset->category_id !== $assetRequest->category_id, 422, 'The selected asset does not match the requested item.');
            abort_if(AssetAssignment::query()->where('asset_id', $asset->id)->whereNull('closed_at')->exists(), 422, 'The selected asset already has an active assignment.');

            $employee = Employee::query()->where('user_id', $requester->id)->where('employment_status', 'active')->first();
            abort_unless($employee && $requester->is_active, 422, 'An active employee profile is required before assigning an asset.');

            $assetRequest->update([
                'status' => 'fulfilled',
                'reviewed_by_user_id' => $reviewer->id,
                'reviewed_at' => now(),
                'reviewer_remarks' => $validated['reviewer_remarks'] ?? null,
                'fulfilled_asset_id' => $asset->id,
            ]);
            $this->recordHistory($assetRequest, 'approved', $previousStatus, 'fulfilled', $reviewer, $asset, $validated['reviewer_remarks'] ?? null);
            $this->recordHistory($assetRequest, 'asset_selected', 'pending', 'fulfilled', $reviewer, $asset);

            $remarks = 'Assigned to fulfill request #'.$assetRequest->id;
            if (! empty($validated['reviewer_remarks'])) {
                $remarks .= ': '.$validated['reviewer_remarks'];
            }
            $this->assignLockedAsset($asset, $employee, $reviewer, $remarks);
            $this->recordHistory($assetRequest, 'asset_assigned', 'pending', 'fulfilled', $reviewer, $asset, $validated['reviewer_remarks'] ?? null);

            $requester->notify(new AssetOperationNotification(
                kind: 'asset_request_approved',
                title: 'Asset request approved',
                message: "Your request for {$asset->category?->name} was approved. {$asset->name} ({$asset->asset_code}) has been assigned to you.",
                url: $this->requesterRequestsUrl($requester),
                details: ['request_id' => $assetRequest->id, 'asset_id' => $asset->id, 'status' => 'fulfilled', 'action_at' => now()->toIso8601String()],
            ));
        });
    }

    public function fulfill(AssetRequest $assetRequest, int $assetId, User $actor): void
    {
        DB::transaction(function () use ($assetId, $actor, $assetRequest): void {
            $assetRequest = AssetRequest::query()->lockForUpdate()->findOrFail($assetRequest->id);
            abort_unless($assetRequest->status === 'approved' && $assetRequest->fulfilled_asset_id === null, 422,
                'Only approved, unfulfilled requests can be assigned an asset.');

            $asset = Asset::query()->lockForUpdate()->findOrFail($assetId);
            abort_unless($asset->status === 'available' && $asset->current_employee_id === null, 422, 'The selected asset is no longer available.');
            abort_if(AssetAssignment::query()->where('asset_id', $asset->id)->whereNull('closed_at')->exists(), 422, 'The selected asset already has an active assignment.');
            abort_if($assetRequest->category_id && $asset->category_id !== $assetRequest->category_id, 422, 'The selected asset does not match the requested item.');

            $employee = Employee::query()->where('user_id', $assetRequest->requester_user_id)
                ->where('employment_status', 'active')
                ->whereHas('user', fn (Builder $query) => $query->where('is_active', true))
                ->first();
            abort_unless($employee, 422, 'An active employee profile is required to fulfill this request.');

            $previousStatus = $assetRequest->status;
            $assetRequest->update(['status' => 'fulfilled', 'fulfilled_asset_id' => $asset->id]);
            $this->recordHistory($assetRequest, 'asset_selected', $previousStatus, 'fulfilled', $actor, $asset);
            $this->assignLockedAsset($asset, $employee, $actor, 'Assigned to fulfill asset request #'.$assetRequest->id);
            $this->recordHistory($assetRequest, 'asset_assigned', $previousStatus, 'fulfilled', $actor, $asset);
            $this->history->recordActivity($asset, $actor, 'request_fulfilled', "Asset request #{$assetRequest->id} was fulfilled.", ['request_id' => $assetRequest->id]);

            $assetRequest->requester->notify(new AssetOperationNotification(
                kind: 'asset_request_approved',
                title: 'Asset request approved',
                message: "{$asset->asset_code} — {$asset->name} has been assigned to you.",
                url: $this->requesterRequestsUrl($assetRequest->requester),
                details: ['request_id' => $assetRequest->id, 'asset_id' => $asset->id, 'status' => 'fulfilled', 'action_at' => now()->toIso8601String()],
            ));
        });
    }

    private function assignLockedAsset(Asset $asset, Employee $employee, User $actor, string $remarks): void
    {
        abort_unless($asset->canReceiveAssignment(), 422, 'Only Good or Fair assets without an active maintenance request can be assigned.');
        $oldStatus = $asset->status;
        $assignment = AssetAssignment::query()->create([
            'asset_id' => $asset->id,
            'employee_id' => $employee->id,
            'assigned_by_user_id' => $actor->id,
            'assigned_at' => now(),
            'remarks' => $remarks,
        ]);
        $asset->update([
            'status' => 'assigned',
            'current_employee_id' => $employee->id,
            'location_id' => null,
            'updated_by' => $actor->id,
        ]);
        $this->history->recordStatusChange($asset, $actor, $oldStatus, 'assigned', $asset->condition, $asset->condition, $remarks);
        $this->history->recordActivity($asset, $actor, 'assigned', "Assigned {$asset->asset_code} to fulfill an asset request.", [
            'assignment_id' => $assignment->id,
            'previous_condition' => $asset->condition,
            'condition' => $asset->condition,
            'employee_id' => $employee->id,
            'previous_status' => $oldStatus,
            'status' => $asset->status,
        ], $assignment->assigned_at);
    }

    private function recordHistory(
        AssetRequest $assetRequest,
        string $action,
        ?string $previousStatus,
        string $newStatus,
        User $performedBy,
        ?Asset $asset = null,
        ?string $remarks = null,
    ): void {
        AssetRequestHistory::query()->create([
            'asset_request_id' => $assetRequest->id,
            'action' => $action,
            'previous_status' => $previousStatus,
            'new_status' => $newStatus,
            'performed_by_user_id' => $performedBy->id,
            'asset_id' => $asset?->id,
            'remarks' => $remarks,
            'created_at' => now(),
        ]);
    }

    private function requesterRequestsUrl(User $requester): string
    {
        return $requester->role?->slug === User::ROLE_EMPLOYEE
            ? route('employee.requests')
            : route('operations.my-requests');
    }
}
