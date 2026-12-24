<?php

namespace App\Http\Controllers\Maintenance;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\InteractsWithAssetOperations;
use App\Http\Requests\Maintenance\RejectMaintenanceRequest;
use App\Http\Requests\Maintenance\StoreAdminMaintenanceRequest;
use App\Models\Asset;
use App\Models\Category;
use App\Models\Department;
use App\Models\MaintenanceRecord;
use App\Models\User;
use App\Services\Maintenance\MaintenanceWorkflowService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class MaintenanceReviewController extends Controller
{
    use InteractsWithAssetOperations;

    public function __construct(private readonly MaintenanceWorkflowService $maintenance) {}

    public function index(Request $request): View
    {
        $this->authorizeSection($request->user(), 'maintenance');

        $maintenanceFilters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(array_keys(MaintenanceRecord::STATUSES))],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'category_id' => ['nullable', 'integer', 'exists:items,id'],
        ]);
        $maintenanceStatus = $maintenanceFilters['status'] ?? null;

        $maintenanceQuery = fn (): Builder => MaintenanceRecord::query()
            ->when($maintenanceFilters['q'] ?? null, function (Builder $query, string $term): void {
                $term = trim($term);
                $query->where(fn (Builder $match) => $match
                    ->when(ctype_digit($term), fn (Builder $id) => $id->where('id', (int) $term))
                    ->orWhereHas('asset', fn (Builder $asset) => $asset->where('asset_code', 'like', '%'.$term.'%'))
                    ->orWhereHas('createdBy', fn (Builder $requester) => $requester->where('name', 'like', '%'.$term.'%')));
            })
            ->when($maintenanceFilters['department_id'] ?? null, fn (Builder $query, int $id) => $query->whereHas('createdBy.employee', fn (Builder $employee) => $employee->where('department_id', $id)))
            ->when($maintenanceFilters['category_id'] ?? null, fn (Builder $query, int $id) => $query->whereHas('asset', fn (Builder $asset) => $asset->where('category_id', $id)))
            ->when($maintenanceFilters['status'] ?? null, fn (Builder $query, string $status) => $query->filterStatus($status));

        return view('operations.index', [
            'section' => 'maintenance',
            'pageTitle' => 'Maintenance',
            'reportType' => 'assets',
            'maintenanceStatus' => $maintenanceStatus,
            'assets' => Asset::query()->where('status', '!=', 'disposed')
                ->whereDoesntHave('maintenanceRecords', fn (Builder $query) => $query->open())
                ->orderBy('asset_code')->get(),
            'reportedRecords' => ! $request->user()->hasPermission('maintenance.manage')
                ? collect()
                : $maintenanceQuery()->with(['asset.currentEmployee', 'createdBy.employee.department'])
                    ->where('status', 'reported')->oldest('reported_at')
                    ->paginate(10, ['*'], 'pending_page')->withQueryString(),
            'maintenanceRecords' => $maintenanceQuery()->with(['asset.category', 'problemTypeMaster', 'assignedTo', 'createdBy.role', 'createdBy.employee.department', 'sentBy'])
                ->where('status', '!=', 'reported')
                ->when(! $request->user()->hasPermission('maintenance.manage') && $request->user()->hasPermission('maintenance.inspect'), fn (Builder $query) => $query
                    ->whereIn('status', ['requested', 'in_progress', 'awaiting_receipt'])
                    ->where('assigned_to_user_id', $request->user()->id))
                ->when($maintenanceStatus, fn (Builder $query, string $status) => $query->filterStatus($status))
                ->latest('reported_at')->paginate(20, ['*'], 'maintenance_page')->withQueryString(),
            'maintenanceDepartments' => Department::query()->orderBy('name')->pluck('name', 'id')->all(),
            'maintenanceCategories' => Category::query()->orderBy('name')->pluck('name', 'id')->all(),
            'maintenanceFilters' => $maintenanceFilters,
            'technicians' => User::query()->where('is_active', true)
                ->whereHas('role', fn (Builder $query) => $query->where('slug', User::ROLE_IT_TECHNICIAN))
                ->orderBy('name')->get(),
        ]);
    }

    public function store(StoreAdminMaintenanceRequest $request): RedirectResponse
    {
        $this->maintenance->startDirect($request->validated(), $request->file('photo'), $request->user());

        return $request->input('redirect_to') === 'assets'
            ? to_route('operations.assets')->with('status', 'Asset marked under maintenance.')
            : to_route('operations.maintenance')->with('status', 'Asset marked under maintenance.');
    }

    public function approve(Request $request, MaintenanceRecord $maintenanceRecord): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('maintenance.manage'), 403);
        $this->maintenance->approve($maintenanceRecord, $request->user());

        return to_route('operations.maintenance')
            ->with('status', 'Maintenance request approved. Update the asset status once it is ready to use again.');
    }

    public function reject(RejectMaintenanceRequest $request, MaintenanceRecord $maintenanceRecord): RedirectResponse
    {
        $this->maintenance->reject($maintenanceRecord, $request->validated('rejection_reason'), $request->user());

        return to_route('operations.maintenance')
            ->with('status', 'Report turned down. The person who reported it has been told.');
    }
}
