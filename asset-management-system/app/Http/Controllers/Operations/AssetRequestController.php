<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\InteractsWithAssetOperations;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetRequest;
use App\Models\AssetRequestHistory;
use App\Models\Category;
use App\Models\Employee;
use App\Models\User;
use App\Notifications\AssetOperationNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AssetRequestController extends Controller
{
    use InteractsWithAssetOperations;

    public function myRequests(Request $request): View
    {
        $this->authorizeSection($request->user(), 'my-requests');

        return view('operations.index', [
            'section' => 'my-requests',
            'pageTitle' => 'My requests',
            'reportType' => 'assets',
            'maintenanceStatus' => null,
            'requests' => AssetRequest::query()->with(['category', 'department', 'reviewedBy', 'fulfilledAsset', 'cancelledBy'])
                ->where('requester_user_id', $request->user()->id)->latest()->paginate(20),
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless(in_array($user->role?->slug, [User::ROLE_EMPLOYEE, User::ROLE_MANAGER], true), 403);
        $validated = $request->validate([
            'category_id' => ['required', Rule::exists('items', 'id')->where('is_active', true)],
            'business_reason' => ['required', 'string', 'min:10', 'max:3500'],
            'requested_asset' => ['nullable', 'string', 'max:255'],
            'additional_remarks' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
        ]);
        $employee = $user->employee;
        $departmentId = $employee?->department_id;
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
            $this->recordRequestHistory($assetRequest, 'submitted', null, 'pending', $user);

            return $assetRequest;
        });

        $this->notifyRoleUsers(
            'asset_request',
            'New asset request',
            "{$user->name} submitted an asset request for review.",
            route('operations.requests'),
            ['request_id' => $assetRequest->id, 'requester_user_id' => $user->id],
            [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER],
            $departmentId,
        );

        return to_route($user->role?->slug === User::ROLE_EMPLOYEE ? 'employee.requests' : 'operations.my-requests')
            ->with('status', 'Your asset request has been submitted for approval.');
    }

    public function show(Request $request, AssetRequest $assetRequest): View
    {
        $user = $request->user();
        $role = $user->role?->slug;
        $canManage = in_array($role, [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER], true);
        $isRequester = $assetRequest->requester_user_id === $user->id
            && in_array($role, [User::ROLE_EMPLOYEE, User::ROLE_MANAGER], true);
        $isSameDepartmentManager = $role === User::ROLE_MANAGER
            && $assetRequest->department_id !== null
            && $assetRequest->department_id === $user->employee?->department_id;
        abort_unless($canManage || $isRequester || $isSameDepartmentManager, 403);

        $assetRequest->load([
            'requester.role', 'requester.employee.department', 'requester.employee.jobTitle', 'category', 'department', 'reviewedBy',
            'fulfilledAsset.category', 'cancelledBy', 'history.performedBy', 'history.asset',
        ]);
        $requesterEmployee = $assetRequest->requester?->employee;
        $assignedAssets = $requesterEmployee
            ? $requesterEmployee->assets()
                ->with(['category', 'currentAssignment'])
                ->where('status', 'assigned')
                ->orderBy('asset_code')
                ->get()
            : collect();
        $availableAssets = Asset::query()->with(['category', 'location'])
            ->assignable()
            ->whereNull('current_employee_id')
            ->when($assetRequest->category_id, fn (Builder $query, int $categoryId) => $query->where('category_id', $categoryId))
            ->orderBy('asset_code')->get();

        return view('operations.request-details', [
            'assetRequest' => $assetRequest,
            'assignedAssets' => $assignedAssets,
            'availableAssets' => $availableAssets,
            'canManage' => $canManage,
            'requesterRole' => $assetRequest->requester?->role?->slug,
        ]);
    }

    public function updateOwn(Request $request, AssetRequest $assetRequest): RedirectResponse
    {
        abort_unless($assetRequest->requester_user_id === $request->user()->id
            && $assetRequest->status === 'pending'
            && in_array($request->user()->role?->slug, [User::ROLE_EMPLOYEE, User::ROLE_MANAGER], true), 403);
        $validated = $request->validate([
            'category_id' => ['required', Rule::exists('items', 'id')->where('is_active', true)],
            'business_reason' => ['required', 'string', 'min:10', 'max:5000'],
        ]);
        $assetRequest->update([
            'category_id' => $validated['category_id'],
            'department_id' => $request->user()->employee?->department_id,
            'business_reason' => $validated['business_reason'],
        ]);
        $this->recordRequestHistory($assetRequest, 'updated', 'pending', 'pending', $request->user());

        return to_route($request->user()->role?->slug === User::ROLE_EMPLOYEE ? 'employee.requests' : 'operations.my-requests')
            ->with('status', 'Asset request updated.');
    }

    public function review(Request $request, AssetRequest $assetRequest): RedirectResponse
    {
        $this->authorizeRequestManagement($request->user());
        $decision = $request->input('decision');
        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'cancel'])],
            'asset_id' => [Rule::requiredIf($decision === 'approve'), Rule::prohibitedIf($decision !== 'approve'), 'nullable', 'integer', 'exists:assets,id'],
            'reviewer_remarks' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
            'cancellation_reason' => [Rule::requiredIf($decision === 'cancel'), Rule::prohibitedIf($decision !== 'cancel'), 'nullable', 'string', 'min:5', 'max:5000'],
        ]);

        DB::transaction(function () use ($validated, $request, $assetRequest): void {
            $assetRequest = AssetRequest::query()->lockForUpdate()->findOrFail($assetRequest->id);
            abort_unless($assetRequest->status === 'pending', 422, 'Only pending requests can be approved or cancelled.');

            $requester = User::query()->with(['employee.department', 'role'])->find($assetRequest->requester_user_id);
            abort_unless($requester, 422, 'The requester account is no longer available.');
            $previousStatus = $assetRequest->status;

            if ($validated['decision'] === 'cancel') {
                $assetRequest->update([
                    'status' => 'cancelled',
                    'reviewed_by_user_id' => $request->user()->id,
                    'reviewed_at' => now(),
                    'cancelled_by_user_id' => $request->user()->id,
                    'cancelled_at' => now(),
                    'cancellation_reason' => $validated['cancellation_reason'],
                ]);
                $this->recordRequestHistory($assetRequest, 'cancelled', $previousStatus, 'cancelled', $request->user(), null, $validated['cancellation_reason']);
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
            abort_unless($asset->status === 'available' && $asset->current_employee_id === null, 422,
                'The selected asset is no longer available.');
            abort_if($asset->category_id !== $assetRequest->category_id, 422,
                'The selected asset does not match the requested item.');
            abort_if(AssetAssignment::query()->where('asset_id', $asset->id)->whereNull('closed_at')->exists(), 422,
                'The selected asset already has an active assignment.');

            $employee = Employee::query()->where('user_id', $requester->id)->where('employment_status', 'active')->first();
            abort_unless($employee && $requester->is_active, 422,
                'An active employee profile is required before assigning an asset.');

            $assetRequest->update([
                'status' => 'fulfilled',
                'reviewed_by_user_id' => $request->user()->id,
                'reviewed_at' => now(),
                'reviewer_remarks' => $validated['reviewer_remarks'] ?? null,
                'fulfilled_asset_id' => $asset->id,
            ]);
            $this->recordRequestHistory($assetRequest, 'approved', $previousStatus, 'fulfilled', $request->user(), $asset, $validated['reviewer_remarks'] ?? null);
            $this->recordRequestHistory($assetRequest, 'asset_selected', 'pending', 'fulfilled', $request->user(), $asset);
            $remarks = 'Assigned to fulfill request #'.$assetRequest->id;
            if (! empty($validated['reviewer_remarks'])) {
                $remarks .= ': '.$validated['reviewer_remarks'];
            }
            $this->assignLockedAsset($asset, $employee, $request, $remarks, false);
            $this->recordRequestHistory($assetRequest, 'asset_assigned', 'pending', 'fulfilled', $request->user(), $asset, $validated['reviewer_remarks'] ?? null);
            $requester->notify(new AssetOperationNotification(
                kind: 'asset_request_approved',
                title: 'Asset request approved',
                message: "Your request for {$asset->category?->name} was approved. {$asset->name} ({$asset->asset_code}) has been assigned to you.",
                url: $this->requesterRequestsUrl($requester),
                details: ['request_id' => $assetRequest->id, 'asset_id' => $asset->id, 'status' => 'fulfilled', 'action_at' => now()->toIso8601String()],
            ));
        });

        return to_route('operations.requests')->with('status', $validated['decision'] === 'approve'
            ? 'Request approved and asset assigned.'
            : 'Request cancelled with a recorded reason.');
    }

    public function fulfill(Request $request, AssetRequest $assetRequest): RedirectResponse
    {
        $this->authorizeRequestManagement($request->user());
        $validated = $request->validate(['asset_id' => ['required', 'exists:assets,id']]);

        DB::transaction(function () use ($validated, $request, $assetRequest): void {
            $assetRequest = AssetRequest::query()->lockForUpdate()->findOrFail($assetRequest->id);
            abort_unless($assetRequest->status === 'approved' && $assetRequest->fulfilled_asset_id === null, 422,
                'Only approved, unfulfilled requests can be assigned an asset.');
            $asset = Asset::query()->lockForUpdate()->findOrFail($validated['asset_id']);
            abort_unless($asset->status === 'available' && $asset->current_employee_id === null, 422,
                'The selected asset is no longer available.');
            abort_if(AssetAssignment::query()->where('asset_id', $asset->id)->whereNull('closed_at')->exists(), 422,
                'The selected asset already has an active assignment.');
            abort_if($assetRequest->category_id && $asset->category_id !== $assetRequest->category_id, 422,
                'The selected asset does not match the requested item.');
            $employee = Employee::query()->where('user_id', $assetRequest->requester_user_id)
                ->where('employment_status', 'active')
                ->whereHas('user', fn (Builder $query) => $query->where('is_active', true))
                ->first();
            abort_unless($employee, 422, 'An active employee profile is required to fulfill this request.');
            $previousStatus = $assetRequest->status;
            $assetRequest->update(['status' => 'fulfilled', 'fulfilled_asset_id' => $asset->id]);
            $this->recordRequestHistory($assetRequest, 'asset_selected', $previousStatus, 'fulfilled', $request->user(), $asset);
            $this->assignLockedAsset($asset, $employee, $request, 'Assigned to fulfill asset request #'.$assetRequest->id, false);
            $this->recordRequestHistory($assetRequest, 'asset_assigned', $previousStatus, 'fulfilled', $request->user(), $asset);
            $this->recordActivity($asset, $request, 'request_fulfilled',
                "Asset request #{$assetRequest->id} was fulfilled.", ['request_id' => $assetRequest->id]);
            $assetRequest->requester->notify(new AssetOperationNotification(
                kind: 'asset_request_approved',
                title: 'Asset request approved',
                message: "{$asset->asset_code} — {$asset->name} has been assigned to you.",
                url: $this->requesterRequestsUrl($assetRequest->requester),
                details: ['request_id' => $assetRequest->id, 'asset_id' => $asset->id, 'status' => 'fulfilled', 'action_at' => now()->toIso8601String()],
            ));
        });

        return to_route('operations.requests')->with('status', 'Approved request fulfilled with the selected asset.');
    }

    private function assignLockedAsset(Asset $asset, Employee $employee, Request $request, string $remarks, bool $notifyEmployee = true): void
    {
        abort_unless($asset->canReceiveAssignment(), 422, 'Only Good or Fair assets without an active maintenance request can be assigned.');
        $oldStatus = $asset->status;
        $assignment = AssetAssignment::query()->create([
            'asset_id' => $asset->id,
            'employee_id' => $employee->id,
            'assigned_by_user_id' => $request->user()->id,
            'assigned_at' => now(),
            'remarks' => $remarks,
        ]);
        $asset->update([
            'status' => 'assigned',
            'current_employee_id' => $employee->id,
            'location_id' => null,
            'updated_by' => $request->user()->id,
        ]);
        $this->recordStatusChange($asset, $request, $oldStatus, 'assigned', $asset->condition, $asset->condition, $remarks);
        $this->recordActivity($asset, $request, 'assigned', "Assigned {$asset->asset_code} to fulfill an asset request.", [
            'assignment_id' => $assignment->id,
            'previous_condition' => $asset->condition,
            'condition' => $asset->condition,
            'employee_id' => $employee->id,
            'previous_status' => $oldStatus,
            'status' => $asset->status,
        ], $assignment->assigned_at);
        if ($notifyEmployee) {
            $employee->user?->notify(new AssetOperationNotification(
                kind: 'asset_assignment',
                title: 'Asset assigned to you',
                message: "{$asset->asset_code} — {$asset->name} has been assigned to you.",
                url: route('employee.dashboard'),
                details: ['asset_id' => $asset->id],
            ));
        }
    }

    private function recordRequestHistory(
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

    private function authorizeRequestManagement(User $user): void
    {
        abort_unless(in_array($user->role?->slug, [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER], true), 403);
    }
}
