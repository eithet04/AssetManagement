<?php

namespace App\Http\Controllers\Maintenance;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Maintenance\Concerns\RecordsMaintenanceHistory;
use App\Http\Controllers\Operations\Concerns\InteractsWithAssetOperations;
use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\Employee;
use App\Models\MaintenanceRecord;
use App\Models\User;
use App\Notifications\AssetOperationNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class MaintenanceReportController extends Controller
{
    use InteractsWithAssetOperations;
    use RecordsMaintenanceHistory;

    private const REVIEWERS = [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER];

    private const REQUESTERS = [
        User::ROLE_EMPLOYEE,
        User::ROLE_MANAGER,
        User::ROLE_HR_ADMIN_STAFF,
        User::ROLE_FINANCE_OFFICER,
    ];

    public function index(Request $request): View
    {
        $this->authorizeSection($request->user(), 'my-maintenance');

        return view('operations.index', [
            'section' => 'my-maintenance',
            'pageTitle' => 'My maintenance requests',
            'reportType' => 'assets',
            'maintenanceStatus' => null,
            'reportableAssets' => $this->reportableAssets($request->user())->get(),
            'maintenanceRecords' => MaintenanceRecord::query()
                ->with(['asset.category', 'assignedTo', 'sentBy', 'receivedBy', 'history.performedBy'])
                ->where('created_by_user_id', $request->user()->id)
                ->latest('reported_at')
                ->paginate(20),
        ]);
    }

    public function show(Request $request, MaintenanceRecord $maintenanceRecord): View
    {
        $role = $request->user()->role?->slug;
        $canManage = in_array($role, self::REVIEWERS, true);
        $canView = $canManage
            || $maintenanceRecord->created_by_user_id === $request->user()->id
            || ($role === User::ROLE_IT_TECHNICIAN && $maintenanceRecord->assigned_to_user_id === $request->user()->id);
        abort_unless($canView, 403);

        return view('operations.maintenance-details', [
            'maintenanceRecord' => $maintenanceRecord->load([
                'asset.category', 'createdBy.role', 'createdBy.employee.department',
                'assignedTo', 'sentBy', 'approvedBy', 'receivedBy', 'history.performedBy',
            ]),
            'canManage' => $canManage,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless(in_array($user->role?->slug, self::REQUESTERS, true), 403);

        $employee = Employee::query()->where('user_id', $user->id)->first();
        abort_unless($employee, 403, 'Your account needs an employee profile before reporting an asset problem.');

        $validated = $request->validate([
            'asset_id' => ['required', 'integer', 'exists:assets,id'],
            'description' => ['required', 'string', 'min:5', 'max:5000'],
            'problem_type' => ['nullable', Rule::in(array_keys(MaintenanceRecord::PROBLEM_TYPES))],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ]);

        $record = DB::transaction(function () use ($validated, $request, $employee): MaintenanceRecord {
            $asset = Asset::query()->lockForUpdate()->findOrFail($validated['asset_id']);
            $role = $request->user()->role?->slug;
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
                'created_by_user_id' => $request->user()->id,
                'status' => 'reported',
                'reported_at' => now(),
                'attachment_path' => $request->file('photo')?->store('maintenance-photos', 'local'),
            ]);

            AssetActivity::query()->create([
                'asset_id' => $asset->id,
                'user_id' => $request->user()->id,
                'action_type' => 'problem_reported',
                'description' => "Problem reported for {$asset->asset_code}: {$validated['description']}",
                'details' => ['maintenance_record_id' => $record->id],
                'occurred_at' => now(),
            ]);

            $this->recordMaintenanceHistory($record, 'request_submitted', null, 'reported', $request->user(), $record->description);

            return $record;
        });

        $asset = $record->asset;
        $reviewers = User::query()
            ->where('is_active', true)
            ->whereHas('role', fn ($query) => $query->whereIn('slug', self::REVIEWERS))
            ->get();

        foreach ($reviewers as $reviewer) {
            $reviewer->notify(new AssetOperationNotification(
                kind: 'maintenance_report',
                title: 'Problem reported',
                message: "{$request->user()->name} reported a problem with {$asset->asset_code} · {$asset->name}: {$record->description}",
                url: route('operations.maintenance').'#reported',
                details: ['maintenance_record_id' => $record->id, 'request_id' => $record->id, 'asset_id' => $asset->id],
            ));
        }

        $request->user()->notify(new AssetOperationNotification(
            kind: 'maintenance_report',
            title: 'Problem report sent',
            message: "Your report about {$asset->asset_code} was sent for maintenance review.",
            url: route('operations.my-maintenance'),
            details: ['maintenance_record_id' => $record->id, 'request_id' => $record->id, 'asset_id' => $asset->id],
        ));

        return to_route('operations.my-maintenance')
            ->with('status', 'Your maintenance report has been submitted for review.');
    }

    private function reportableAssets(User $user): Builder
    {
        $employee = Employee::query()->where('user_id', $user->id)->first();
        if (! $employee) {
            return Asset::query()->whereRaw('1 = 0');
        }

        return Asset::query()->with('category')
            ->where(function (Builder $query) use ($employee, $user): void {
                $query->where('current_employee_id', $employee->id);
                if ($user->role?->slug === User::ROLE_MANAGER && $employee->department_id) {
                    $query->orWhere(fn (Builder $departmentAssets) => $departmentAssets->forDepartment($employee->department_id));
                }
            })
            ->whereNotIn('status', ['disposed'])
            ->whereDoesntHave('maintenanceRecords', fn (Builder $query) => $query->open())
            ->orderBy('asset_code');
    }
}
