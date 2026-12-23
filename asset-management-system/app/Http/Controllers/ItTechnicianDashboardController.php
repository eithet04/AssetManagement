<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetAssignment;
use App\Models\AssetStatusHistory;
use App\Models\Category;
use App\Models\Department;
use App\Models\Location;
use App\Models\MaintenanceRecord;
use App\Models\User;
use App\Support\ActivityText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ItTechnicianDashboardController extends Controller
{
    private const STATUSES = Asset::DISPLAY_STATUSES;

    private const CONDITIONS = Asset::CONDITIONS;

    private const REPORT_TYPES = [
        'register' => 'IT Asset Register',
        'department' => 'IT Assets by Department',
        'location' => 'IT Assets by Location',
        'condition' => 'IT Assets by Condition',
        'damaged' => 'Damaged IT Assets',
        'under_maintenance' => 'IT Assets Under Maintenance',
        'inspections' => 'Technical Inspection History',
        'maintenance' => 'Maintenance Report',
    ];

    /**
     * The technician's pages share one set of data: the dashboard, the IT asset list and the inspection records.
     */
    public function index(Request $request, string $page = 'dashboard'): View
    {
        Gate::authorize('viewAny', Asset::class);
        Gate::authorize('viewStatistics', Asset::class);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'integer', 'exists:items,id'],
            'department' => ['nullable', 'integer', 'exists:departments,id'],
            'location' => ['nullable', 'integer', 'exists:locations,id'],
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'condition' => ['nullable', Rule::in(self::CONDITIONS)],
        ]);

        $user = $request->user();
        $user->loadMissing('role');
        $assets = $this->assetQuery($filters)
            ->orderBy('asset_code')
            ->paginate(12, ['*'], 'assets_page')
            ->withQueryString();
        $assets->getCollection()->each(function (Asset $asset) use ($user): void {
            Gate::authorize('view', $asset);
            $asset->setAttribute('can_view_sensitive_details', $user->can('viewSensitiveDetails', $asset));
            $asset->setAttribute('can_view_current_holder', $user->can('viewCurrentHolder', $asset));
        });
        $statusCounts = Asset::displayStatusCounts(Asset::query()->maintainable());
        $conditionCounts = Asset::query()->maintainable()
            ->select('condition')->selectRaw('COUNT(*) AS aggregate')->groupBy('condition')
            ->pluck('aggregate', 'condition');
        $maintenanceCounts = $this->maintenanceQuery($user)
            ->select('status')->selectRaw('COUNT(*) AS aggregate')->groupBy('status')
            ->pluck('aggregate', 'status');

        return view('it-technician.'.$page, [
            'user' => $user->load('role'),
            'assets' => $assets,
            'filters' => $filters,
            'statusCounts' => $statusCounts,
            'conditionCounts' => $conditionCounts,
            'maintenanceCounts' => $maintenanceCounts,
            'categories' => Category::query()->where('requires_maintenance', true)
                ->where('is_active', true)
                ->withCount(['assets as assets_count' => fn (Builder $query) => $query->maintainable()])
                ->orderBy('name')->get(),
            'departments' => Department::query()->where('is_active', true)
                ->where(function (Builder $query): void {
                    $query->whereHas('employees.assetAssignments.asset', fn (Builder $asset) => $asset->maintainable())
                        ->orWhereHas('locations.assetAssignments.asset', fn (Builder $asset) => $asset->maintainable())
                        ->orWhereHas('employees.assets', fn (Builder $asset) => $asset->maintainable());
                })
                ->orderBy('name')->get(),
            'locations' => Location::query()->where('is_active', true)
                ->whereHas('assets', fn (Builder $asset) => $asset->maintainable())
                ->orderBy('name')->get(),
            'recentInspections' => $this->inspectionQuery()
                ->latest('occurred_at')->paginate(8, ['*'], 'inspections_page')->withQueryString(),
            'openMaintenanceRecords' => $this->maintenanceQuery($user)
                ->whereIn('status', ['requested', 'in_progress', 'awaiting_receipt'])
                ->latest('reported_at')->limit(8)->get(),
        ]);
    }

    public function showAsset(Request $request, Asset $asset): View
    {
        Gate::authorize('view', $asset);

        $asset->load([
            'category:id,name,code,requires_maintenance',
            'location:id,name',
            'currentEmployee.user:id,name',
            'currentEmployee.department:id,name',
            'currentAssignment.employee.department:id,name', 'currentAssignment.location.department:id,name',
        ]);
        $user = $request->user();
        $canViewHistory = $user->can('viewHistory', $asset);
        $activities = $canViewHistory
            ? $asset->activities()->with('user')->latest('occurred_at')->limit(30)->get()
            : collect();
        $histories = $canViewHistory
            ? $asset->statusHistories()->with('changedBy')->latest('changed_at')->limit(30)->get()
            : collect();
        $historyRows = $activities->map(function (AssetActivity $activity): array {
            $details = implode(' · ', ActivityText::details($activity->details));
            $description = ActivityText::description($activity->description, $activity->details);
            if ($activity->details['technical_notes'] ?? null) {
                $description .= ' Technical notes: '.$activity->details['technical_notes'];
            }

            return [
                'date' => $activity->occurred_at,
                'event' => str_replace('_', ' ', $activity->action_type),
                'details' => $description ?: $details,
                'user' => $activity->user?->name,
            ];
        })->merge($histories->map(fn (AssetStatusHistory $history): array => [
            'date' => $history->changed_at,
            'event' => 'status / condition update',
            'details' => $history->remarks ?: (($history->old_condition ?? '—').' → '.($history->new_condition ?? '—')),
            'user' => $history->changedBy?->name,
        ]))->sortByDesc('date')->values();

        return view('it-technician.asset-details', [
            'asset' => $asset,
            'user' => $user->load('role'),
            'departmentName' => $asset->currentEmployee?->department?->name
                ?? $asset->currentAssignment?->department?->name,
            'canViewCurrentHolder' => $user->can('viewCurrentHolder', $asset),
            'canViewSensitiveDetails' => $user->can('viewSensitiveDetails', $asset),
            'canViewHistory' => $canViewHistory,
            'historyRows' => $historyRows,
            'lastInspection' => $canViewHistory
                ? $asset->activities()->with('user')
                    ->where('action_type', 'condition_inspected')->latest('occurred_at')->first()
                : null,
        ]);
    }

    public function storeInspection(Request $request, Asset $asset): RedirectResponse
    {
        Gate::authorize('inspectCondition', $asset);
        $validated = $request->validate([
            'condition' => ['required', Rule::in(self::CONDITIONS)],
            'technical_notes' => ['required', 'string', 'min:3', 'max:'.\App\Support\TextLimits::NOTE_MAX],
        ]);

        DB::transaction(function () use ($request, $asset, $validated): void {
            $lockedAsset = Asset::query()->maintainable()->lockForUpdate()->findOrFail($asset->id);
            Gate::authorize('inspectCondition', $lockedAsset);

            abort_if(MaintenanceRecord::query()->where('asset_id', $lockedAsset->id)->whereIn('status', MaintenanceRecord::AT_IT)->exists()
                && $validated['condition'] !== 'under_maintenance', 422, 'Record the final condition through maintenance receipt confirmation.');
            $previousStatus = $lockedAsset->status;
            $previousCondition = $lockedAsset->condition;
            $lockedAsset->update([
                'condition' => $validated['condition'],
                'status' => $lockedAsset->status,
                'updated_by' => $request->user()->id,
            ]);
            $recordedAt = now();

            AssetStatusHistory::query()->create([
                'asset_id' => $lockedAsset->id,
                'changed_by_user_id' => $request->user()->id,
                'old_status' => $previousStatus,
                'new_status' => $lockedAsset->status,
                'old_condition' => $previousCondition,
                'new_condition' => $lockedAsset->condition,
                'changed_at' => $recordedAt,
                'remarks' => $validated['technical_notes'],
            ]);
            AssetActivity::query()->create([
                'asset_id' => $lockedAsset->id,
                'user_id' => $request->user()->id,
                'action_type' => 'condition_inspected',
                'previous_status' => $previousStatus, 'new_status' => $lockedAsset->status,
                'previous_condition' => $previousCondition, 'new_condition' => $lockedAsset->condition,
                'description' => "Inspected {$lockedAsset->asset_code}: {$previousCondition} to {$lockedAsset->condition}.",
                'details' => [
                    'previous_condition' => $previousCondition,
                    'updated_condition' => $lockedAsset->condition,
                    'technical_notes' => $validated['technical_notes'],
                ],
                'occurred_at' => $recordedAt,
            ]);
        });

        return to_route('it.assets.show', $asset)->with('status', 'Technical inspection recorded.');
    }

    public function reports(Request $request): View
    {
        Gate::authorize('viewAny', Asset::class);
        $filters = $this->validateReportFilters($request);
        $type = $filters['type'] ?? 'register';
        $rows = $this->reportQuery($type, $filters, $request->user())->paginate(30)->withQueryString();

        return view('it-technician.reports', [
            'user' => $request->user()->load('role'),
            'filters' => $filters,
            'reportType' => $type,
            'reportTypes' => self::REPORT_TYPES,
            'rows' => $rows,
        ]);
    }

    public function exportReport(Request $request): View
    {
        Gate::authorize('viewAny', Asset::class);
        $filters = $this->validateReportFilters($request);
        $type = $filters['type'] ?? 'register';
        $rows = $this->reportQuery($type, $filters, $request->user())->get();

        return view('it-technician.reports-pdf', [
            'title' => (self::REPORT_TYPES[$type] ?? ucfirst($type)).' report',
            'headers' => $this->reportHeaders($type),
            'rows' => $rows->map(fn ($row) => $this->reportValues($type, $row)),
            'filters' => $filters,
            'generatedAt' => now(),
        ]);
    }

    private function assetQuery(array $filters): Builder
    {
        return Asset::query()->maintainable()->with([
            'category:id,name,code,requires_maintenance',
            'location:id,name',
            'currentEmployee:id,department_id,user_id,first_name,last_name',
            'currentEmployee.department:id,name',
            'currentAssignment.employee.department:id,name', 'currentAssignment.location.department:id,name',
        ])
            ->when($filters['search'] ?? null, function (Builder $query, string $search): void {
                $term = mb_strtolower($search);
                $query->where(function (Builder $matches) use ($term): void {
                    $matches->whereRaw('LOWER(asset_code) LIKE ?', ["%{$term}%"])
                        ->orWhereHas('catalogItem', fn (Builder $item) => $item->whereRaw('LOWER(name) LIKE ?', ["%{$term}%"]))
                        ->orWhereRaw('LOWER(serial_number) LIKE ?', ["%{$term}%"]);
                });
            })
            ->when($filters['category'] ?? null, fn (Builder $query, int $category) => $query->where('category_id', $category))
            ->when($filters['department'] ?? null, function (Builder $query, int $department): void {
                $query->where(function (Builder $matches) use ($department): void {
                    $matches->whereHas('currentEmployee', fn (Builder $employee) => $employee->where('department_id', $department))
                        ->orWhereHas('currentAssignment', fn (Builder $assignment) => $assignment->forDepartment($department));
                });
            })
            ->when($filters['location'] ?? null, fn (Builder $query, int $location) => $query->where('location_id', $location))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->filterStatus($status))
            ->when($filters['condition'] ?? null, fn (Builder $query, string $condition) => $query->where('condition', $condition));
    }

    private function inspectionQuery(): Builder
    {
        return AssetActivity::query()->with(['asset.category', 'user'])
            ->where('action_type', 'condition_inspected')
            ->whereHas('asset', fn (Builder $asset) => $asset->maintainable());
    }

    private function maintenanceQuery(User $user): Builder
    {
        return MaintenanceRecord::query()->with(['asset.category', 'asset.location', 'assignedTo', 'createdBy.role', 'createdBy.employee.department'])
            ->where('assigned_to_user_id', $user->id);
    }

    private function validateReportFilters(Request $request): array
    {
        return $request->validate([
            'type' => ['nullable', Rule::in(array_keys(self::REPORT_TYPES))],
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
    }

    private function reportQuery(string $type, array $filters, User $user): Builder|QueryBuilder
    {
        if (in_array($type, ['register', 'damaged', 'under_maintenance'], true)) {
            $status = match ($type) {
                'damaged' => 'damaged',
                'under_maintenance' => 'under_maintenance',
                default => null,
            };

            return $this->assetQuery(['search' => $filters['search'] ?? null])
                ->when($status, fn (Builder $query, string $assetStatus) => in_array($assetStatus, ['damaged', 'under_maintenance'], true) ? $query->where('condition', $assetStatus) : $query->filterStatus($assetStatus))
                ->when($filters['from'] ?? null, fn (Builder $query, string $date) => $query->whereDate('assets.created_at', '>=', $date))
                ->when($filters['to'] ?? null, fn (Builder $query, string $date) => $query->whereDate('assets.created_at', '<=', $date))
                ->orderBy('asset_code');
        }

        if (in_array($type, ['department', 'location', 'condition'], true)) {
            $query = $this->groupedAssetQuery($filters);

            return match ($type) {
                'department' => $this->departmentReportQuery($query),
                'location' => $this->locationReportQuery($query),
                default => $query->selectRaw('assets.condition AS label, COUNT(assets.id) AS total')
                    ->groupBy('assets.condition')->orderBy('label'),
            };
        }

        if ($type === 'inspections') {
            return $this->inspectionQuery()
                ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->whereHas('asset', fn (Builder $asset) => $asset
                    ->whereRaw('LOWER(asset_code) LIKE ?', ['%'.mb_strtolower($search).'%'])
                    ->orWhereHas('catalogItem', fn (Builder $item) => $item->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%']))
                    ->orWhereRaw('LOWER(serial_number) LIKE ?', ['%'.mb_strtolower($search).'%'])))
                ->when($filters['from'] ?? null, fn (Builder $query, string $date) => $query->whereDate('occurred_at', '>=', $date))
                ->when($filters['to'] ?? null, fn (Builder $query, string $date) => $query->whereDate('occurred_at', '<=', $date))
                ->latest('occurred_at');
        }

        return $this->maintenanceQuery($user)
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->whereHas('asset', fn (Builder $asset) => $asset
                ->whereRaw('LOWER(asset_code) LIKE ?', ['%'.mb_strtolower($search).'%'])
                ->orWhereHas('catalogItem', fn (Builder $item) => $item->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%']))
                ->orWhereRaw('LOWER(serial_number) LIKE ?', ['%'.mb_strtolower($search).'%'])))
            ->when($filters['from'] ?? null, fn (Builder $query, string $date) => $query->whereDate('reported_at', '>=', $date))
            ->when($filters['to'] ?? null, fn (Builder $query, string $date) => $query->whereDate('reported_at', '<=', $date))
            ->latest('reported_at');
    }

    private function groupedAssetQuery(array $filters): QueryBuilder
    {
        $query = DB::table('assets')->join('items', 'items.id', '=', 'assets.category_id')
            ->join('catalog_items', 'catalog_items.id', '=', 'assets.catalog_item_id')
            ->where('items.requires_maintenance', true);

        if ($filters['search'] ?? null) {
            $term = '%'.mb_strtolower($filters['search']).'%';
            $query->where(function ($matches) use ($term): void {
                $matches->whereRaw('LOWER(assets.asset_code) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(catalog_items.name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(assets.serial_number) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(items.name) LIKE ?', [$term]);
            });
        }

        return $query
            ->when($filters['from'] ?? null, fn ($builder, string $date) => $builder->whereDate('assets.created_at', '>=', $date))
            ->when($filters['to'] ?? null, fn ($builder, string $date) => $builder->whereDate('assets.created_at', '<=', $date));
    }

    private function departmentReportQuery(QueryBuilder $query): QueryBuilder
    {
        $latestAssignmentIds = DB::table('asset_assignments')
            ->selectRaw('asset_id, MAX(id) AS latest_id')->groupBy('asset_id');

        return $query
            ->leftJoin('employees as current_employee', 'assets.current_employee_id', '=', 'current_employee.id')
            ->leftJoinSub($latestAssignmentIds, 'latest_assignment_ids', 'latest_assignment_ids.asset_id', '=', 'assets.id')
            ->leftJoinSub(AssetAssignment::withHolderDepartment(), 'latest_assignment', 'latest_assignment.id', '=', 'latest_assignment_ids.latest_id')
            ->leftJoin('departments', function (JoinClause $join): void {
                $join->on('departments.id', '=', DB::raw('COALESCE(current_employee.department_id, latest_assignment.department_id)'));
            })
            ->selectRaw("COALESCE(departments.name, 'Unassigned') AS label")
            ->selectRaw('COUNT(DISTINCT assets.id) AS total')
            ->selectRaw("COUNT(DISTINCT CASE WHEN assets.status = 'assigned' THEN assets.id END) AS assigned")
            ->selectRaw("COUNT(DISTINCT CASE WHEN assets.status = 'available' AND assets.condition IN ('good', 'fair') THEN assets.id END) AS available")
            ->groupByRaw("COALESCE(departments.name, 'Unassigned')")
            ->orderBy('label');
    }

    private function locationReportQuery(QueryBuilder $query): QueryBuilder
    {
        return $query->leftJoin('locations', 'locations.id', '=', 'assets.location_id')
            ->selectRaw("COALESCE(locations.name, 'Unassigned') AS label")
            ->selectRaw('COUNT(assets.id) AS total')
            ->groupByRaw("COALESCE(locations.name, 'Unassigned')")
            ->orderBy('label');
    }

    private function reportHeaders(string $type): array
    {
        return match ($type) {
            'department' => ['Department', 'IT assets', 'Assigned', 'Available'],
            'location' => ['Location', 'IT assets'],
            'condition' => ['Condition', 'IT assets'],
            'inspections' => ['Date', 'Asset code', 'Asset name', 'Previous condition', 'Updated condition', 'Technical notes', 'Inspected by'],
            'maintenance' => ['Maintenance ID', 'Asset code', 'Asset name', 'Problem', 'Reported by', 'Technician', 'Request date', 'Status', 'Cost', 'Completed'],
            default => ['Asset code', 'Asset name', 'Item', 'Serial number', 'Department', 'Location', 'Condition', 'Status'],
        };
    }

    private function reportValues(string $type, mixed $row): array
    {
        if (in_array($type, ['department', 'location', 'condition'], true)) {
            return match ($type) {
                'department' => [$row->label, $row->total, $row->assigned, $row->available],
                default => [$row->label, $row->total],
            };
        }

        if ($row instanceof AssetActivity) {
            return [
                $row->occurred_at?->toDateTimeString(),
                $row->asset?->asset_code,
                $row->asset?->name,
                $row->details['previous_condition'] ?? '',
                $row->details['updated_condition'] ?? '',
                $row->details['technical_notes'] ?? '',
                $row->user?->name,
            ];
        }

        if ($row instanceof MaintenanceRecord) {
            return [
                $row->id,
                $row->asset?->asset_code,
                $row->asset?->name,
                $row->description,
                $row->createdBy?->name,
                $row->assignedTo?->name,
                $row->reported_at?->toDateTimeString(),
                $row->status,
                $row->cost,
                $row->completed_at?->toDateTimeString(),
            ];
        }

        return [
            $row->asset_code,
            $row->name,
            $row->category?->name,
            $row->serial_number,
            $row->currentEmployee?->department?->name ?? $row->currentAssignment?->department?->name,
            $row->location?->name,
            $row->condition,
            $row->display_status,
        ];
    }
}
