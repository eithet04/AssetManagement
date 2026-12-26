<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\InteractsWithAssetOperations;
use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetAssignment;
use App\Models\AssetDisposal;
use App\Models\AssetRequest;
use App\Models\Category;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Location;
use App\Models\Role;
use App\Models\User;
use App\Support\ActivityText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ReportController extends Controller
{
    use InteractsWithAssetOperations;

    private const REPORT_TYPES = ['assets', 'current_assignments', 'assignments', 'available', 'status_condition', 'disposals', 'department', 'location', 'category', 'movements'];

    private const DEPARTMENT_REPORT_TYPES = ['employee_allocation', 'department_summary'];

    public function __invoke(Request $request): View
    {
        $this->authorizeSection($request->user(), 'reports');

        if (in_array($request->query('download'), ['1', 'pdf'], true)) {
            return $this->downloadReport($request);
        }

        $reportType = $this->resolveReportType($request);

        return view('operations.index', [
            ...$this->reportData($reportType, $request->user()),
            'section' => 'reports',
            'pageTitle' => 'Reports',
            'reportType' => $reportType,
            'maintenanceStatus' => null,
        ]);
    }

    private function reportData(string $type, User $user): array
    {
        abort_unless(in_array($type, [...self::REPORT_TYPES, ...self::DEPARTMENT_REPORT_TYPES], true), 404);
        $isOwnScoped = $user->dataScope() === Role::SCOPE_OWN;
        if ($isOwnScoped) {
            abort_unless(in_array($type, ['assets', 'assignments', 'movements'], true), 403);
        } elseif ($this->isManager($user)) {
            abort_unless(in_array($type, ['assets', 'assignments', 'available', 'movements', ...self::DEPARTMENT_REPORT_TYPES], true), 403);
        } else {
            abort_unless(in_array($type, self::REPORT_TYPES, true), 403);
        }
        if ($type === 'department_summary') {
            abort_unless($this->isManager($user), 403);

            return [
                'reportRows' => null,
                'reportTypes' => [...self::REPORT_TYPES, ...self::DEPARTMENT_REPORT_TYPES],
                'departmentSummary' => $this->departmentSummary($user),
            ];
        }

        $ownEmployeeId = $isOwnScoped ? ($user->employee?->id ?? 0) : null;
        $ownAssetIds = $isOwnScoped
            ? Asset::query()->where('current_employee_id', $ownEmployeeId)->pluck('id')->all()
            : [];

        $rows = match ($type) {
            'current_assignments', 'status_condition', 'disposals' => $this->requiredReportQuery($type)->paginate(20)->withQueryString(),
            'assignments' => AssetAssignment::query()->with(['asset.category', 'employee', 'location.department', 'employee.department', 'assignedBy', 'previousAssignment.employee.user', 'previousAssignment.location', 'assetReturn.returnLocation'])
                ->when($isOwnScoped, fn (Builder $query) => $query->where('employee_id', $ownEmployeeId))
                ->when(! $isOwnScoped && $this->isManager($user), fn (Builder $query) => $query->forDepartment($this->departmentId($user)))
                ->latest('assigned_at')->paginate(20)->withQueryString(),
            'employee_allocation' => AssetAssignment::query()->with(['asset', 'employee.department', 'location.department', 'assignedBy'])
                ->whereNull('closed_at')
                ->when($this->isManager($user), fn (Builder $query) => $query->forDepartment($this->departmentId($user)))
                ->latest('assigned_at')->paginate(20)->withQueryString(),
            'movements' => AssetActivity::query()->with(['asset', 'user'])->latest('occurred_at')
                ->when($isOwnScoped, fn (Builder $query) => $query->whereIn('asset_id', $ownAssetIds ?: [0]))
                ->when(! $isOwnScoped && $this->isManager($user), fn (Builder $query) => $query->whereIn('asset_id', $this->departmentAssetIds($user) ?: [0]))
                ->paginate(20)->withQueryString(),
            'department' => Department::query()->withAssignmentCount('assigned_assets_count', true)
                ->orderBy('name')->paginate(20)->withQueryString(),
            'location' => Location::query()->withCount('assets')->orderBy('name')->paginate(20)->withQueryString(),
            'category' => Category::query()->withCount('assets')->orderBy('name')->paginate(20)->withQueryString(),
            'available' => $this->scopedAvailableAssets($user)
                ->paginate(20)->withQueryString(),
            default => $this->scopedAssetQuery($user)->with(['category', 'brandMaster', 'location', 'currentEmployee', 'currentAssignment.employee.user', 'currentAssignment.location'])->orderBy('asset_code')->paginate(20)->withQueryString(),
        };

        return [
            'reportRows' => $rows,
            'reportTypes' => $this->isManager($user)
                ? [...self::REPORT_TYPES, ...self::DEPARTMENT_REPORT_TYPES]
                : self::REPORT_TYPES,
            'departmentSummary' => null,
        ];
    }

    /**
     * @return array<string, int|string>
     */
    private function departmentSummary(User $user): array
    {
        $departmentId = $this->departmentId($user);
        $assets = $this->departmentAssetQuery($user)->get(['status', 'condition']);

        return [
            'department' => Department::query()->whereKey($departmentId)->value('name') ?? 'Department',
            'employees' => Employee::query()->where('department_id', $departmentId)->where('employment_status', 'active')->count(),
            'total_assets' => $assets->count(),
            'available' => $assets->where('status', 'available')->whereIn('condition', Asset::ASSIGNABLE_CONDITIONS)->count(),
            'assigned' => $assets->where('status', 'assigned')->count(),
            'under_maintenance' => $assets->where('condition', 'under_maintenance')->count(),
            'damaged' => $assets->where('condition', 'damaged')->count(),
            'pending_requests' => AssetRequest::query()
                ->where('status', 'pending')
                ->whereHas('requester.employee', fn (Builder $query) => $query->where('department_id', $departmentId))
                ->count(),
        ];
    }

    private function downloadReport(Request $request): View
    {
        $type = $this->resolveReportType($request);
        $user = $request->user();
        $isOwnScoped = $user->dataScope() === Role::SCOPE_OWN;
        if ($isOwnScoped) {
            abort_unless(in_array($type, ['assets', 'assignments', 'movements'], true), 403);
        } elseif ($this->isManager($user)) {
            abort_unless(in_array($type, ['assets', 'assignments', 'available', 'movements', ...self::DEPARTMENT_REPORT_TYPES], true), 403);
        } else {
            abort_unless(in_array($type, self::REPORT_TYPES, true), 403);
        }
        if ($type === 'department_summary') {
            abort_unless($this->isManager($user), 403);
            $summary = $this->departmentSummary($user);

            return view('operations.reports-pdf', [
                'title' => 'Department asset summary',
                'headers' => ['Metric', 'Count'],
                'rows' => collect($summary)->except('department')->map(fn ($value, $metric) => [$metric, $value])->values(),
                'generatedAt' => now(),
            ]);
        }

        $ownEmployeeId = $isOwnScoped ? ($user->employee?->id ?? 0) : null;
        $ownAssetIds = $isOwnScoped
            ? Asset::query()->where('current_employee_id', $ownEmployeeId)->pluck('id')->all()
            : [];

        $query = match ($type) {
            'current_assignments', 'status_condition', 'disposals' => $this->requiredReportQuery($type),
            'assignments' => AssetAssignment::query()->with(['asset.category', 'employee', 'location.department', 'employee.department', 'assignedBy', 'previousAssignment.employee.user', 'previousAssignment.location', 'assetReturn.returnLocation'])
                ->when($isOwnScoped, fn (Builder $query) => $query->where('employee_id', $ownEmployeeId))
                ->when(! $isOwnScoped && $this->isManager($user), fn (Builder $query) => $query->forDepartment($this->departmentId($user)))
                ->latest('assigned_at'),
            'employee_allocation' => AssetAssignment::query()->with(['asset', 'employee.department', 'location.department', 'assignedBy'])
                ->whereNull('closed_at')
                ->when($this->isManager($user), fn (Builder $query) => $query->forDepartment($this->departmentId($user)))
                ->latest('assigned_at'),
            'movements' => AssetActivity::query()->with(['asset', 'user'])
                ->when($isOwnScoped, fn (Builder $query) => $query->whereIn('asset_id', $ownAssetIds ?: [0]))
                ->when(! $isOwnScoped && $this->isManager($user), fn (Builder $query) => $query->whereIn('asset_id', $this->departmentAssetIds($user) ?: [0]))
                ->latest('occurred_at'),
            'department' => Department::query()->withAssignmentCount('assigned_assets_count', true)->orderBy('name'),
            'location' => Location::query()->withCount('assets')->orderBy('name'),
            'category' => Category::query()->withCount('assets')->orderBy('name'),
            'available' => $this->scopedAvailableAssets($user),
            default => $this->scopedAssetQuery($user)->with(['category', 'location', 'currentEmployee', 'currentAssignment.employee.user', 'currentAssignment.location'])->orderBy('asset_code'),
        };
        $headers = match ($type) {
            'current_assignments' => ['Asset code', 'Asset', 'Holder type', 'Current holder', 'Assigned by', 'Assigned at'],
            'status_condition' => ['Status', 'Condition', 'Asset count'],
            'disposals' => ['Asset code', 'Asset', 'Reason', 'Method', 'Disposal date', 'Performed by'],
            'assignments' => ['Asset code', 'Asset', 'Assignment type', 'Assigned to', 'Department', 'Assigned by', 'Assigned at', 'Closed at', 'Source action', 'Previous holder', 'Returned at', 'Return location'],
            'employee_allocation' => ['Asset code', 'Asset', 'Employee', 'Department', 'Assigned at'],
            'movements' => ['Asset code', 'Asset', 'Action', 'Description', 'Responsible user', 'Date', 'Reference', 'Previous status', 'New status', 'Previous condition', 'New condition'],
            'department' => ['Department', 'Current assignments'],
            'location' => ['Location', 'Assets'],
            'category' => ['Item', 'Assets'],
            default => ['Asset code', 'Asset', 'Item', 'Location', 'Holder', 'Status', 'Condition'],
        };
        $rows = $query->get()->map(fn ($row) => match ($type) {
            'current_assignments' => [$row->asset?->asset_code, $row->asset?->name, $row->assignment_type, $row->holderLabel(), $row->assignedBy?->name, $row->assigned_at?->format('d M Y')],
            'status_condition' => [Str::headline($row->display_status), Str::headline($row->condition), $row->asset_count],
            'disposals' => [
                $row->asset?->asset_code,
                $row->asset?->name,
                collect([$row->reason_label, $row->remarks])->filter()->implode(' — '),
                $row->method_label,
                $row->disposed_at?->format('d M Y'),
                $row->performedBy?->name ?? $row->reviewedBy?->name,
            ],
            'assignments' => [
                $row->asset?->asset_code, $row->asset?->name, ucfirst($row->assignment_type ?? 'employee'),
                $row->assignment_type === 'location' ? $row->location?->name : trim(($row->employee?->first_name ?? '').' '.($row->employee?->last_name ?? '')),
                $row->department?->name, $row->assignedBy?->name, $row->assigned_at?->format('d M Y'), $row->closed_at?->format('d M Y'),
                $row->source_action, $row->previousAssignment?->holderLabel(), $row->assetReturn?->returned_at?->format('d M Y'), $row->assetReturn?->returnLocation?->name,
            ],
            'employee_allocation' => [
                $row->asset?->asset_code, $row->asset?->name, trim(($row->employee?->first_name ?? '').' '.($row->employee?->last_name ?? '')),
                $row->department?->name, $row->assigned_at?->format('d M Y'),
            ],
            'movements' => [
                $row->asset?->asset_code, $row->asset?->name, $row->action_type, ActivityText::description($row->description, $row->details), $row->user?->name, $row->occurred_at?->format('d M Y'),
                $row->referenceLabel(), $row->previous_status, $row->new_status, $row->previous_condition, $row->new_condition,
            ],
            'department' => [$row->name, $row->assigned_assets_count],
            'location' => [$row->name, $row->assets_count],
            'category' => [$row->name, $row->assets_count],
            default => [
                $row->asset_code, $row->name, $row->category?->name, $row->location?->name,
                $row->currentAssignment?->holderLabel() ?? trim(($row->currentEmployee?->first_name ?? '').' '.($row->currentEmployee?->last_name ?? '')),
                $row->display_status, $row->condition,
            ],
        });

        return view('operations.reports-pdf', [
            'title' => ($type === 'category' ? 'Item' : Str::headline($type)).' report',
            'headers' => $headers,
            'rows' => $rows,
            'generatedAt' => now(),
        ]);
    }

    private function resolveReportType(Request $request): string
    {
        $type = $request->query('type', 'assets');
        abort_unless(is_string($type) && in_array($type, [...self::REPORT_TYPES, ...self::DEPARTMENT_REPORT_TYPES], true), 404);

        return $type;
    }

    private function scopedAssetQuery(User $user): Builder
    {
        if ($user->dataScope() === Role::SCOPE_OWN) {
            $employeeId = $user->employee?->id;

            return $employeeId
                ? Asset::query()->where('current_employee_id', $employeeId)
                : Asset::query()->whereRaw('1 = 0');
        }

        return $this->departmentAssetQuery($user);
    }

    private function scopedAvailableAssets(User $user): Builder
    {
        if ($this->isManager($user)) {
            return $this->departmentAssetQuery($user)
                ->with(['category', 'brandMaster', 'location', 'currentEmployee', 'currentAssignment.employee.user', 'currentAssignment.location'])
                ->available()
                ->whereDoesntHave('assignments', fn (Builder $query) => $query->whereNull('closed_at'))
                ->whereNull('current_employee_id')
                ->orderBy('asset_code');
        }

        return $this->unassignedAssets($user);
    }

    private function requiredReportQuery(string $type): Builder
    {
        return match ($type) {
            'current_assignments' => AssetAssignment::query()->with(['asset', 'employee.user', 'location', 'assignedBy'])
                ->whereNull('closed_at')->whereHas('asset', fn (Builder $query) => $query->where('status', 'assigned'))
                ->latest('assigned_at'),
            'status_condition' => Asset::query()->select('status', 'condition')->selectRaw('COUNT(*) AS asset_count')
                ->groupBy('status', 'condition')->orderBy('status')->orderBy('condition'),
            'disposals' => AssetDisposal::query()->with(['asset', 'disposalMethod', 'disposalReason', 'performedBy', 'reviewedBy'])
                ->whereNotNull('disposed_at')->latest('disposed_at'),
        };
    }
}
