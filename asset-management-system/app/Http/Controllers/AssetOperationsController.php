<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Operations\Concerns\InteractsWithAssetOperations;
use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetAssignment;
use App\Models\AssetRequest;
use App\Models\AssetReturn;
use App\Models\AssetStatusHistory;
use App\Models\Category;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Renders the core multi-tab Asset Operations workspace (assignments, returns,
 * transfers, requests) along with Asset History and Employee Assets views.
 */
class AssetOperationsController extends Controller
{
    use InteractsWithAssetOperations;

    public function index(Request $request, string $section): View
    {
        $this->authorizeSection($request->user(), $section);

        $titles = [
            'assignments' => 'Asset operations',
            'returns' => 'Returns',
            'transfers' => 'Transfers',
            'requests' => 'Asset requests',
            'history' => 'Asset history',
            'people' => 'Employee assets',
        ];
        abort_unless(isset($titles[$section]), 404);

        $data = match ($section) {
            'assignments' => $this->assignmentsData($request),
            'returns' => [
                'openAssignments' => AssetAssignment::query()->with(['asset', 'employee.department', 'location.department'])
                    ->when($this->isManager($request->user()), fn (Builder $query) => $query->forDepartment($this->departmentId($request->user())))
                    ->whereNull('closed_at')->latest('assigned_at')->get(),
                'returns' => AssetReturn::query()->with(['asset', 'assetAssignment.employee', 'assetAssignment.location', 'returnLocation', 'receivedBy'])
                    ->when($this->isManager($request->user()), fn (Builder $query) => $query->whereHas('assetAssignment', fn (Builder $assignment) => $assignment->forDepartment($this->departmentId($request->user()))))
                    ->latest('returned_at')->paginate(20),
            ],
            'transfers' => ['employees' => $this->activeEmployees($request->user())->get(), ...$this->transfersData($request)],
            'requests' => $this->requestsData($request),
            'history' => $this->historyData($request),
            'people' => [
                'employees' => Employee::query()->with(['user', 'department', 'jobTitle', 'assets.category', 'assets.location'])
                    ->when($this->isManager($request->user()), fn (Builder $query) => $query->where('department_id', $this->departmentId($request->user())))
                    ->orderBy('first_name')->orderBy('last_name')->paginate(20),
            ],
        };

        return view('operations.index', [
            ...$data,
            'section' => $section,
            'pageTitle' => $titles[$section],
            'reportType' => 'assets',
            'maintenanceStatus' => null,
        ]);
    }

    public function openOperationsTab(Request $request, string $section): RedirectResponse
    {
        $this->authorizeSection($request->user(), $section);
        session()->reflash();

        $filters = $request->query();
        if ($section === 'requests') {
            foreach (['status', 'category_id'] as $field) {
                if (array_key_exists($field, $filters)) {
                    $filters['request_'.$field] ??= $filters[$field];
                    unset($filters[$field]);
                }
            }
        }

        return redirect()->to(route('operations.assignments', $filters).'#'.$section);
    }

    private function assignmentsData(Request $request): array
    {
        $assignmentFilters = $request->validate([
            'asset_id' => ['nullable', 'integer', 'exists:assets,id'],
            'location_id' => ['nullable', 'integer', 'exists:locations,id'],
            'category_id' => ['nullable', 'integer', 'exists:items,id'],
            'status' => ['nullable', Rule::in(['active', 'returned', 'transferred', 'closed'])],
        ]);
        $showCurrentAssignments = in_array($request->user()->role?->slug, [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER], true);
        $currentAssignmentFilters = $showCurrentAssignments ? $request->validate([
            'holder_type' => ['nullable', Rule::in(['employee', 'location'])],
        ]) : [];
        $showTransfers = $this->canOpenSection($request->user(), 'transfers');
        $showRequests = $this->canOpenSection($request->user(), 'requests');

        return [
            'assignmentAssets' => $this->departmentAssetQuery($request->user())->orderBy('asset_code')->get(['id', 'asset_code', 'catalog_item_id']),
            'assignmentLocations' => Location::query()
                ->when($this->isManager($request->user()), fn (Builder $query) => $query->where(fn (Builder $locations) => $locations
                    ->where('department_id', $this->departmentId($request->user()))
                    ->orWhereHas('employees', fn (Builder $employees) => $employees->where('department_id', $this->departmentId($request->user())))))
                ->orderBy('name')->get(),
            'assignmentCategories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
            'assignmentFilters' => $assignmentFilters,
            'showCurrentAssignments' => $showCurrentAssignments,
            'currentAssignmentFilters' => $currentAssignmentFilters,
            'currentAssignments' => $showCurrentAssignments
                ? AssetAssignment::query()->with(['asset.category', 'employee.user', 'employee.location', 'location', 'assignedBy'])
                    ->whereNull('closed_at')
                    ->whereHas('asset', fn (Builder $query) => $query->where('status', 'assigned'))
                    ->when($currentAssignmentFilters['holder_type'] ?? null, fn (Builder $query, string $type) => $query->where('assignment_type', $type))
                    ->latest('assigned_at')->latest('id')->paginate(20, ['*'], 'current_assignments_page')->withQueryString()->fragment('current-assignments')
                : null,
            'showTransfers' => $showTransfers,
            'showRequests' => $showRequests,
            ...($showTransfers ? $this->transfersData($request) : []),
            ...($showRequests ? $this->requestsData($request) : []),
            'oldSelectedAssets' => old('_dialog') === 'assign-asset' && is_array(old('asset_ids')) && old('asset_ids') !== []
                ? Asset::query()->whereIn('id', array_map('intval', old('asset_ids')))
                    ->orderBy('asset_code')
                    ->get(['id', 'asset_code', 'catalog_item_id', 'category_id'])
                : collect(),
            'employees' => $this->activeEmployees($request->user())->get(),
            'locations' => Location::query()->where('is_active', true)->orderBy('name')->get(),
            'departments' => Department::query()->where('is_active', true)
                ->when($this->isManager($request->user()), fn (Builder $query) => $query->whereKey($this->departmentId($request->user())))
                ->orderBy('name')->get(),
            'assignments' => AssetAssignment::query()->with(['asset.category', 'employee', 'location.department', 'employee.department', 'assignedBy', 'assetReturn', 'previousAssignment.employee', 'previousAssignment.location', 'nextAssignments.employee', 'nextAssignments.location'])
                ->when($this->isManager($request->user()), fn (Builder $query) => $query->forDepartment($this->departmentId($request->user())))
                ->when($assignmentFilters['asset_id'] ?? null, fn (Builder $query, int $assetId) => $query->where('asset_id', $assetId))
                ->when($assignmentFilters['location_id'] ?? null, fn (Builder $query, int $locationId) => $query->where(fn (Builder $matches) => $matches
                    ->where('location_id', $locationId)
                    ->orWhereHas('employee', fn (Builder $employee) => $employee->where('location_id', $locationId))))
                ->when($assignmentFilters['category_id'] ?? null, fn (Builder $query, int $categoryId) => $query->whereHas('asset', fn (Builder $asset) => $asset->where('category_id', $categoryId)))
                ->when($assignmentFilters['status'] ?? null, function (Builder $query, string $status): void {
                    match ($status) {
                        'active' => $query->whereNull('closed_at')->whereDoesntHave('nextAssignments'),
                        'returned' => $query->whereNotNull('closed_at')->whereHas('assetReturn'),
                        'transferred' => $query->whereHas('nextAssignments'),
                        'closed' => $query->whereNotNull('closed_at')->whereDoesntHave('assetReturn')->whereDoesntHave('nextAssignments'),
                    };
                })
                ->latest('assigned_at')->latest('id')->paginate(20, ['*'], 'assignments_page')->withQueryString()->fragment('assignment-history'),
            'openAssignments' => AssetAssignment::query()->with(['asset', 'employee', 'location.department', 'employee.department'])
                ->when($this->isManager($request->user()), fn (Builder $query) => $query->forDepartment($this->departmentId($request->user())))
                ->whereNull('closed_at')->latest('assigned_at')->get(),
            'returns' => AssetReturn::query()->with(['asset', 'assetAssignment.employee', 'assetAssignment.location', 'returnLocation', 'receivedBy'])
                ->when($this->isManager($request->user()), fn (Builder $query) => $query->whereHas('assetAssignment', fn (Builder $assignment) => $assignment->forDepartment($this->departmentId($request->user()))))
                ->latest('returned_at')->paginate(20, ['*'], 'returns_page')->withQueryString()->fragment('return-history'),
        ];
    }

    private function transfersData(Request $request): array
    {
        return [
            'transferAssets' => Asset::query()->with(['currentEmployee', 'location'])
                ->when($this->isManager($request->user()), fn (Builder $query) => $query->whereIn('id', $this->departmentAssetIds($request->user())))
                ->where('status', '!=', 'disposed')->whereIn('condition', Asset::ASSIGNABLE_CONDITIONS)
                ->whereDoesntHave('maintenanceRecords', fn (Builder $query) => $query->open())
                ->orderBy('asset_code')->get(),
            'locations' => Location::query()->where('is_active', true)->orderBy('name')->get(),
            'transfers' => AssetAssignment::query()->where('source_action', 'TRANSFER')->with([
                'asset', 'previousAssignment.employee', 'previousAssignment.location', 'employee', 'location', 'assignedBy',
            ])->when($this->isManager($request->user()), fn (Builder $query) => $query->whereIn('asset_id', $this->departmentAssetIds($request->user())))
                ->latest('assigned_at')->latest('id')->paginate(20, ['*'], 'transfers_page')->withQueryString()->fragment('transfers'),
        ];
    }

    private function requestsData(Request $request): array
    {
        $requestFilters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'requester_role' => ['nullable', Rule::in([User::ROLE_EMPLOYEE, User::ROLE_MANAGER])],
            'request_category_id' => ['nullable', 'integer', 'exists:items,id'],
            'request_status' => ['nullable', Rule::in(['pending', 'approved', 'fulfilled', 'cancelled'])],
        ]);

        return [
            'requests' => AssetRequest::query()
                ->when($requestFilters['q'] ?? null, function (Builder $query, string $term): void {
                    $like = '%'.mb_strtolower($term).'%';
                    $query->whereHas('requester', fn (Builder $requester) => $requester
                        ->whereRaw('LOWER(name) LIKE ?', [$like])
                        ->orWhereHas('employee', fn (Builder $employee) => $employee
                            ->whereRaw('LOWER(employee_code) LIKE ?', [$like])
                            ->orWhereRaw("LOWER(first_name || ' ' || last_name) LIKE ?", [$like])));
                })
                ->when($requestFilters['department_id'] ?? null, fn (Builder $query, int $departmentId) => $query->where('department_id', $departmentId))
                ->when($requestFilters['requester_role'] ?? null, fn (Builder $query, string $role) => $query->whereHas('requester.role', fn (Builder $roleQuery) => $roleQuery->where('slug', $role)))
                ->when($requestFilters['request_category_id'] ?? null, fn (Builder $query, int $categoryId) => $query->where('category_id', $categoryId))
                ->when($requestFilters['request_status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
                ->with([
                    'requester.role', 'requester.employee.department', 'requester.employee.assets.category',
                    'requester.employee.assets.currentAssignment', 'category', 'department', 'reviewedBy',
                    'fulfilledAsset', 'cancelledBy',
                ])->latest()->paginate(20, ['*'], 'requests_page')->withQueryString()->fragment('requests'),
            'requestFilters' => $requestFilters,
            'requestDepartments' => Department::query()->orderBy('name')->pluck('name', 'id')->all(),
            'requestCategories' => Category::query()->orderBy('name')->pluck('name', 'id')->all(),
        ];
    }

    private function historyData(Request $request): array
    {
        return [
            'assignmentHistory' => AssetAssignment::query()->with([
                'asset', 'employee.user', 'location', 'assignedBy', 'previousAssignment.employee.user', 'previousAssignment.location', 'nextAssignments', 'assetReturn',
            ])
                ->when($this->isManager($request->user()), fn (Builder $query) => $query->forDepartment($this->departmentId($request->user())))
                ->when($request->user()->role?->slug === User::ROLE_IT_TECHNICIAN, fn (Builder $query) => $query->whereHas('asset', fn (Builder $asset) => $asset->maintainable()))
                ->when($request->integer('asset_id'), fn (Builder $query, int $assetId) => $query->where('asset_id', $assetId))
                ->latest('assigned_at')->latest('id')->paginate(20, ['*'], 'assignment_history_page')->withQueryString(),
            'assets' => $this->departmentAssetQuery($request->user())
                ->when($request->user()->role?->slug === User::ROLE_IT_TECHNICIAN, fn (Builder $query) => $query->maintainable())
                ->orderBy('asset_code')->get(['id', 'asset_code', 'catalog_item_id']),
            'activities' => AssetActivity::query()->with(['asset', 'user'])
                ->when($this->isManager($request->user()), fn (Builder $query) => $query->whereIn('asset_id', $this->departmentAssetIds($request->user())))
                ->when($request->user()->role?->slug === User::ROLE_IT_TECHNICIAN, fn (Builder $query) => $query->whereHas('asset', fn (Builder $asset) => $asset->maintainable()))
                ->when($request->integer('asset_id'), fn (Builder $query, int $assetId) => $query->where('asset_id', $assetId))
                ->latest('occurred_at')->latest('id')->paginate(20, ['*'], 'activities_page')->withQueryString(),
            'statusHistories' => AssetStatusHistory::query()->with(['asset', 'changedBy'])
                ->when($this->isManager($request->user()), fn (Builder $query) => $query->whereIn('asset_id', $this->departmentAssetIds($request->user())))
                ->when($request->user()->role?->slug === User::ROLE_IT_TECHNICIAN, fn (Builder $query) => $query->whereHas('asset', fn (Builder $asset) => $asset->maintainable()))
                ->when($request->integer('asset_id'), fn (Builder $query, int $assetId) => $query->where('asset_id', $assetId))
                ->latest('changed_at')->latest('id')->paginate(20, ['*'], 'status_history_page')->withQueryString(),
        ];
    }
}
