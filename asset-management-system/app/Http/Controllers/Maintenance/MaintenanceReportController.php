<?php

namespace App\Http\Controllers\Maintenance;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\InteractsWithAssetOperations;
use App\Http\Requests\Maintenance\StoreMaintenanceReportRequest;
use App\Models\Asset;
use App\Models\Employee;
use App\Models\MaintenanceProblemType;
use App\Models\MaintenanceRecord;
use App\Models\User;
use App\Services\Maintenance\MaintenanceWorkflowService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MaintenanceReportController extends Controller
{
    use InteractsWithAssetOperations;

    public function __construct(private readonly MaintenanceWorkflowService $maintenance) {}

    public function index(Request $request): View
    {
        $this->authorizeSection($request->user(), 'my-maintenance');

        return view('operations.index', [
            'section' => 'my-maintenance',
            'pageTitle' => 'My maintenance requests',
            'reportType' => 'assets',
            'maintenanceStatus' => null,
            'reportableAssets' => $this->reportableAssets($request->user())->get(),
            'problemTypes' => MaintenanceProblemType::activeOptions(),
            'maintenanceRecords' => MaintenanceRecord::query()
                ->with(['asset.category', 'problemTypeMaster', 'approvedBy', 'assignedTo', 'sentBy', 'receivedBy', 'history.performedBy'])
                ->where('created_by_user_id', $request->user()->id)
                ->latest('reported_at')
                ->paginate(20),
        ]);
    }

    public function show(Request $request, MaintenanceRecord $maintenanceRecord): View
    {
        $canManage = $request->user()->hasPermission('maintenance.manage');
        $canView = $canManage
            || $maintenanceRecord->created_by_user_id === $request->user()->id
            || ($request->user()->hasPermission('maintenance.inspect') && $maintenanceRecord->assigned_to_user_id === $request->user()->id);
        abort_unless($canView, 403);

        return view('operations.maintenance-details', [
            'maintenanceRecord' => $maintenanceRecord->load([
                'asset.category', 'problemTypeMaster', 'createdBy.role', 'createdBy.employee.department', 'createdBy.employee.jobTitle',
                'assignedTo', 'sentBy', 'approvedBy', 'receivedBy', 'history.performedBy',
            ]),
            'canManage' => $canManage,
        ]);
    }

    public function store(StoreMaintenanceReportRequest $request): RedirectResponse
    {
        $this->maintenance->reportProblem($request->validated(), $request->file('photo'), $request->user());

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
