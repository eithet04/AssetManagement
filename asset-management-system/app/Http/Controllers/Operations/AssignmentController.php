<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\InteractsWithAssetOperations;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetReturn;
use App\Models\Employee;
use App\Models\Location;
use App\Models\MaintenanceHistory;
use App\Models\MaintenanceRecord;
use App\Models\User;
use App\Notifications\AssetOperationNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;

class AssignmentController extends Controller
{
    use InteractsWithAssetOperations;

    public function availableAssetsJson(Request $request): JsonResponse
    {
        $this->authorizeMutation($request->user(), 'assignments');
        $validated = $request->validate([
            'category_id' => ['required', 'integer', 'exists:items,id'],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $search = trim((string) ($validated['q'] ?? ''));
        $query = Asset::query()
            ->assignable()
            ->where('category_id', (int) $validated['category_id'])
            ->when($search !== '', function (Builder $builder) use ($search): void {
                $like = '%'.mb_strtolower($search).'%';
                $builder->where(function (Builder $match) use ($like): void {
                    $match->whereRaw('LOWER(asset_code) LIKE ?', [$like])
                        ->orWhereRaw("LOWER(COALESCE(serial_number, '')) LIKE ?", [$like])
                        ->orWhereHas('catalogItem', fn (Builder $item) => $item
                            ->whereRaw('LOWER(name) LIKE ?', [$like])
                            ->orWhereRaw("LOWER(COALESCE(model, '')) LIKE ?", [$like]));
                });
            })
            ->orderBy('asset_code');

        $paginator = $query->paginate(5, ['id', 'asset_code', 'serial_number', 'catalog_item_id', 'category_id']);

        return response()->json([
            'data' => collect($paginator->items())->map(fn (Asset $asset): array => [
                'id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'name' => $asset->name,
                'serial_number' => $asset->serial_number,
            ])->values()->all(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'total' => $paginator->total(),
            'from' => $paginator->firstItem() ?? 0,
            'to' => $paginator->lastItem() ?? 0,
            'has_prev' => $paginator->currentPage() > 1,
            'has_more' => $paginator->hasMorePages(),
        ]);
    }

    public function storeAssignment(Request $request): RedirectResponse
    {
        $this->authorizeMutation($request->user(), 'assignments');
        $request->merge(['assignment_type' => strtolower((string) $request->input('assignment_type', 'employee'))]);
        $validated = $request->validate([
            'asset_id' => ['required_without:asset_ids', 'prohibits:asset_ids', 'exists:assets,id'],
            'asset_ids' => ['required_without:asset_id', 'array', 'min:1', 'max:100'],
            'asset_ids.*' => ['required', 'integer', 'distinct', 'exists:assets,id'],
            'assignment_type' => ['required', Rule::in(['employee', 'location'])],
            'employee_id' => ['required_if:assignment_type,employee', 'prohibited_unless:assignment_type,employee', 'nullable', Rule::exists('employees', 'id')->where('employment_status', 'active')],
            'location_id' => ['required_if:assignment_type,location', 'prohibited_unless:assignment_type,location', 'nullable', Rule::exists('locations', 'id')->where('is_active', true)],
            'assigned_at' => ['required', 'date'],
            'remarks' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
        ]);

        $assetIds = $validated['asset_ids'] ?? [$validated['asset_id']];
        DB::transaction(function () use ($validated, $assetIds, $request): void {
            $employee = ($validated['assignment_type'] === 'employee')
                ? Employee::query()->with('user')->lockForUpdate()->findOrFail($validated['employee_id']) : null;
            $location = $validated['assignment_type'] === 'location'
                ? Location::query()->lockForUpdate()->findOrFail($validated['location_id']) : null;
            if ($this->isManager($request->user())) {
                abort_unless(($employee?->department_id ?? $location?->department_id) === $this->departmentId($request->user()), 403);
            }
            abort_if($employee && ($employee->employment_status !== 'active' || ($employee->user && ! $employee->user->is_active)), 422,
                'Only active employees can receive assets.');
            abort_if($location && ! $location->is_active, 422, 'Only active locations can receive assets.');
            foreach ($assetIds as $assetId) {
                $asset = Asset::query()->lockForUpdate()->findOrFail($assetId);
                if ($this->isManager($request->user())) {
                    abort_unless($this->departmentCanUseAsset($request->user(), $asset), 403);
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
                    'assigned_by_user_id' => $request->user()->id,
                ]);
                $asset->update([
                    'status' => 'assigned',
                    'current_employee_id' => $employee?->id,
                    'location_id' => $location?->id,
                    'updated_by' => $request->user()->id,
                ]);
                $this->recordStatusChange($asset, $request, $oldStatus, 'assigned', $asset->condition, $asset->condition, $validated['remarks'] ?? null);
                $target = $employee ? trim("{$employee->first_name} {$employee->last_name}") : $location->name;
                $this->recordActivity($asset, $request, 'assigned', "Assigned {$asset->asset_code} to {$target}.", [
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

        return $this->redirectAfter($request, 'operations.assignments', count($assetIds) === 1 ? 'Asset assigned successfully.' : count($assetIds).' assets assigned successfully.');
    }

    public function storeReturn(Request $request, AssetAssignment $assignment): RedirectResponse
    {
        $this->authorizeMutation($request->user(), 'returns');
        $validated = $request->validate([
            'returned_at' => ['required', 'date'],
            'returned_condition' => ['required', Rule::in(['good', 'fair', 'damaged'])],
            'return_location_id' => ['required', Rule::exists('locations', 'id')->where('is_active', true)],
            'next_status' => ['required', Rule::in(['available', 'send_to_it'])],
            'remarks' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
        ]);

        $result = DB::transaction(function () use ($validated, $request, $assignment): array {
            $asset = Asset::query()->lockForUpdate()->findOrFail($assignment->asset_id);
            $lockedAssignment = AssetAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
            if ($request->user()->role?->slug === User::ROLE_EMPLOYEE) {
                abort_unless((int) $lockedAssignment->employee_id === (int) Employee::query()->where('user_id', $request->user()->id)->value('id'), 403);
            }
            abort_if($lockedAssignment->closed_at !== null || AssetReturn::query()->where('asset_assignment_id', $lockedAssignment->id)->exists(), 422, 'This assignment has already been returned.');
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
                'received_by_user_id' => $request->user()->id,
            ]);
            $lockedAssignment->update(['closed_at' => $validated['returned_at']]);
            $asset->update([
                'current_employee_id' => null,
                'location_id' => $returnLocation->id,
                'status' => $validated['next_status'],
                'condition' => $validated['returned_condition'],
                'updated_by' => $request->user()->id,
            ]);
            $this->recordStatusChange($asset, $request, $oldStatus, $asset->status, $oldCondition, $asset->condition, $validated['remarks'] ?? null, $validated['returned_at']);
            $this->recordActivity($asset, $request, 'returned', "{$asset->asset_code} was returned to {$returnLocation->name}.", [
                'return_id' => $return->id,
                'assignment_id' => $lockedAssignment->id,
                'return_location_id' => $returnLocation->id,
                'previous_status' => $oldStatus,
                'status' => $asset->status,
                'previous_condition' => $oldCondition,
                'condition' => $asset->condition,
            ], $validated['returned_at']);
            if ($sendForRepair) {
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
                    'performed_by_user_id' => $request->user()->id,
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
            $lockedAssignment->employee?->user?->notify(new AssetOperationNotification(
                kind: 'asset_return',
                title: 'Asset return recorded',
                message: "{$asset->asset_code} was recorded as returned.",
                url: route('employee.dashboard'),
                details: ['asset_id' => $asset->id, 'assignment_id' => $lockedAssignment->id],
            ));

            return ['sent_for_repair' => $sendForRepair, 'return_id' => $return->id, 'asset_code' => $asset->asset_code];
        });

        if ($request->user()->role?->slug === User::ROLE_EMPLOYEE) {
            $this->notifyRoleUsers(
                'asset_return',
                'Asset returned',
                "{$request->user()->name} returned {$result['asset_code']}.",
                route('operations.assignments').'#return-history',
                ['asset_id' => $assignment->asset_id, 'assignment_id' => $assignment->id, 'return_id' => $result['return_id']],
                [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER],
            );
        }

        return $this->redirectAfter($request, $request->user()->role?->slug === User::ROLE_EMPLOYEE ? 'employee.dashboard' : 'operations.returns', $result['sent_for_repair']
            ? 'Asset return recorded and a maintenance request was sent for review. The asset shows Damaged.'
            : 'Asset return recorded.');
    }

    public function storeReturnForAsset(Request $request): RedirectResponse
    {
        $this->authorizeMutation($request->user(), 'returns');
        $validated = $request->validate(['asset_id' => ['required', 'integer', 'exists:assets,id']]);
        $assignment = AssetAssignment::query()->where('asset_id', $validated['asset_id'])->whereNull('closed_at')->first();
        abort_unless($assignment, 422, 'This asset is not assigned to anyone, so there is nothing to return.');

        return $this->storeReturn($request, $assignment);
    }

    public function storeEmployeeReturn(Request $request): RedirectResponse
    {
        $this->authorizeMutation($request->user(), 'returns');
        $validated = $request->validate(['assignment_id' => ['required', 'integer', 'exists:asset_assignments,id']]);
        $assignment = AssetAssignment::query()->findOrFail($validated['assignment_id']);

        return $this->storeReturn($request, $assignment);
    }

    public function storeTransfer(Request $request): RedirectResponse
    {
        $employeeTransfer = $request->routeIs('employee.transfers.store');
        $this->authorizeMutation($request->user(), 'transfers');
        $validated = $request->validate([
            'asset_id' => ['required', 'exists:assets,id'],
            'to_employee_id' => ['prohibits:to_location_id', 'nullable', Rule::exists('employees', 'id')->where('employment_status', 'active')],
            'to_location_id' => ['nullable', Rule::exists('locations', 'id')->where('is_active', true)],
            'transferred_at' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:5000'],
        ]);
        if (empty($validated['to_employee_id']) && empty($validated['to_location_id'])) {
            return back()->withErrors(['to_employee_id' => 'Select a new holder or a new location.'])->withInput();
        }

        DB::transaction(function () use ($validated, $request, $employeeTransfer): void {
            $asset = Asset::query()->lockForUpdate()->findOrFail($validated['asset_id']);
            if ($employeeTransfer) {
                $employeeId = $request->user()->employee()->value('id');
                abort_unless($employeeId && $asset->current_employee_id === $employeeId, 403,
                    'You can only transfer assets currently assigned to you.');
            }
            abort_if($asset->status === 'disposed'
                || MaintenanceRecord::query()->where('asset_id', $asset->id)->open()->exists(), 422,
                'Disposed assets and assets under maintenance cannot be transferred.');
            $newEmployeeId = filled($validated['to_employee_id'] ?? null) ? (int) $validated['to_employee_id'] : null;
            abort_unless($asset->canReceiveAssignment(), 422, 'Damaged assets and assets Under maintenance cannot receive a new assignment or transfer.');
            $newLocationId = $newEmployeeId ? null : (filled($validated['to_location_id'] ?? null) ? (int) $validated['to_location_id'] : null);
            abort_if(
                $asset->current_employee_id === $newEmployeeId && $asset->location_id === $newLocationId,
                422,
                'Choose a destination different from the current holder and location.',
            );

            if ($newLocationId) {
                $destination = Location::query()->lockForUpdate()->findOrFail($newLocationId);
                abort_unless($destination->is_active, 422, 'Only active locations can receive assets.');
            }
            $fromEmployeeId = $asset->current_employee_id;
            $fromLocationId = $asset->location_id;
            $newEmployee = $newEmployeeId
                ? Employee::query()->with('user')->lockForUpdate()->findOrFail($newEmployeeId)
                : null;
            if ($this->isManager($request->user())) {
                $departmentId = $this->departmentId($request->user());
                abort_unless($asset->currentEmployee()->value('department_id') === $departmentId, 403);
                abort_if($newEmployee && $newEmployee->department_id !== $departmentId, 403);
            }
            abort_if($newEmployee && ($newEmployee->employment_status !== 'active' || ($newEmployee->user && ! $newEmployee->user->is_active)), 422,
                'Only active employees can receive assets.');
            $openAssignments = AssetAssignment::query()->where('asset_id', $asset->id)->whereNull('closed_at')
                ->lockForUpdate()->get();
            abort_if($openAssignments->count() > 1, 422, 'This asset has multiple open assignment records; resolve them before transferring.');
            abort_if($openAssignments->isNotEmpty()
                && $openAssignments->first()->employee_id !== $fromEmployeeId, 422,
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
                'updated_by' => $request->user()->id,
            ]);
            $newAssignment = AssetAssignment::query()->create([
                'asset_id' => $asset->id,
                'previous_assignment_id' => $openAssignments->first()?->id,
                'source_action' => 'TRANSFER',
                'transfer_reason' => $validated['reason'],
                'assignment_type' => $newEmployeeId ? 'employee' : 'location',
                'employee_id' => $newEmployeeId,
                'location_id' => $newLocationId,
                'assigned_by_user_id' => $request->user()->id,
                'assigned_at' => $validated['transferred_at'],
                'remarks' => $validated['reason'],
            ]);
            $this->recordStatusChange($asset, $request, $oldStatus, $asset->status, $oldCondition, $asset->condition, $validated['reason'], $validated['transferred_at']);
            $this->recordActivity($asset, $request, 'transferred', $newAssignment->historyDescription(), [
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
            $fromEmployee = $fromEmployeeId
                ? Employee::query()->with('user')->find($fromEmployeeId)
                : null;
            if ($fromEmployee && $fromEmployee->id !== $newEmployeeId) {
                $destinationLabel = $newEmployee
                    ? trim("{$newEmployee->first_name} {$newEmployee->last_name}")
                    : ($newLocationId ? Location::query()->whereKey($newLocationId)->value('name') : 'another holder');
                $fromEmployee->user?->notify(new AssetOperationNotification(
                    kind: 'asset_transfer',
                    title: 'Asset transferred from you',
                    message: "{$asset->asset_code} — {$asset->name} has been transferred from you to {$destinationLabel}.",
                    url: route('employee.assets'),
                    details: ['asset_id' => $asset->id, 'assignment_id' => $newAssignment->id],
                ));
            }
            $newEmployee?->user?->notify(new AssetOperationNotification(
                kind: 'asset_transfer',
                title: 'Asset transferred to you',
                message: "{$asset->asset_code} — {$asset->name} has been transferred to you.",
                url: route('employee.assets'),
                details: ['asset_id' => $asset->id, 'assignment_id' => $newAssignment->id],
            ));
        });

        return $this->redirectAfter($request, $employeeTransfer ? 'employee.dashboard' : 'operations.transfers', 'Asset transfer recorded.');
    }
}
