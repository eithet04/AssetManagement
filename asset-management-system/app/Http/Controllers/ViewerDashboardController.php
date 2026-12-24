<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\Category;
use App\Models\CompanySetting;
use App\Models\Department;
use App\Models\Location;
use App\Models\MaintenanceRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ViewerDashboardController extends Controller
{
    private const STATUSES = Asset::DISPLAY_STATUSES;

    private const CONDITIONS = Asset::CONDITIONS;

    /**
     * The viewer's pages share one set of data: the dashboard (counts), the asset list and the breakdown.
     */
    public function index(Request $request, string $page = 'dashboard'): View
    {
        $user = $request->user();
        Gate::authorize('viewAny', Asset::class);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'integer', 'exists:items,id'],
            'department' => ['nullable', 'integer', 'exists:departments,id'],
            'location' => ['nullable', 'integer', 'exists:locations,id'],
            'status' => ['nullable', 'in:'.implode(',', self::STATUSES)],
            'condition' => ['nullable', 'in:'.implode(',', self::CONDITIONS)],
        ]);

        $assets = Asset::query()
            ->with([
                'category:id,name,code',
                'location:id,name',
                'currentEmployee:id,department_id,user_id',
                'currentEmployee.department:id,name',
                'currentAssignment.employee.department:id,name', 'currentAssignment.location.department:id,name',
            ])
            ->when($filters['search'] ?? null, function (Builder $query, string $search): void {
                $search = mb_strtolower($search);
                $query->where(function (Builder $matches) use ($search): void {
                    $matches->whereRaw('LOWER(asset_code) LIKE ?', ["%{$search}%"])
                        ->orWhereHas('catalogItem', fn (Builder $item) => $item->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"]));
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
            ->when($filters['condition'] ?? null, fn (Builder $query, string $condition) => $query->where('condition', $condition))
            ->orderBy('asset_code')
            ->paginate(12)
            ->withQueryString();

        $statusCounts = Asset::displayStatusCounts();
        $categories = Category::query()->where('is_active', true)->withCount('assets')->orderBy('name')->get();
        $departments = $this->departmentsWithAssetCounts();
        $locations = Location::query()
            ->where('is_active', true)
            ->withCount([
                'assets',
                'assets as assigned_assets_count' => fn (Builder $query) => $query->where('status', 'assigned'),
            ])
            ->orderBy('name')
            ->get();

        $locationDepartments = $this->locationDepartmentNames();
        foreach ($locations as $location) {
            $location->setAttribute(
                'department_names',
                $locationDepartments->get($location->id, collect())->pluck('department_name')->unique()->values(),
            );
        }

        $canViewStatistics = $user->can('viewStatistics', Asset::class);
        $dashboardInsights = $page === 'dashboard' && $canViewStatistics
            ? $this->dashboardInsights($departments)
            : null;

        return view('viewer.'.$page, [
            'user' => $user->load('role'),
            'assets' => $assets,
            'categories' => $categories,
            'departments' => $departments,
            'locations' => $locations,
            'filters' => $filters,
            'statusCounts' => $statusCounts,
            'conditionCounts' => Asset::query()->select('condition')->selectRaw('COUNT(*) AS aggregate')->groupBy('condition')->pluck('aggregate', 'condition'),
            'canViewStatistics' => $canViewStatistics,
            'dashboardInsights' => $dashboardInsights,
        ]);
    }

    /** @return array<string, mixed> */
    private function dashboardInsights(EloquentCollection $departments): array
    {
        $categories = Category::query()->withCount([
            'assets' => fn (Builder $query) => $query->whereNotIn('status', ['disposed', 'retired']),
        ])->orderBy('name')->get();
        $locations = Location::query()
            ->whereHas('assets', fn (Builder $query) => $query->whereNotIn('status', ['disposed', 'retired']))
            ->withCount([
                'assets' => fn (Builder $query) => $query->whereNotIn('status', ['disposed', 'retired']),
            ])
            ->orderBy('name')->get();
        $today = now()->toImmutable()->startOfDay();
        $monthStart = $today->startOfMonth()->subMonths(11);
        $monthEnd = $today->endOfMonth();
        $months = collect(range(0, 11))->map(fn (int $offset) => $monthStart->addMonths($offset));
        $activeAssets = Asset::query()->whereNotIn('status', ['disposed', 'retired']);
        $assetValue = (float) (clone $activeAssets)->sum('purchase_cost');
        $assignedCount = (clone $activeAssets)->where('status', 'assigned')->count();
        $availableCount = (clone $activeAssets)->available()->count();
        $serviceableCount = $assignedCount + $availableCount;

        $departmentValue = DB::table('assets')
            ->leftJoin('employees as current_employee', 'current_employee.id', '=', 'assets.current_employee_id')
            ->leftJoinSub(
                AssetAssignment::query()->selectRaw('asset_id, MAX(id) AS latest_id')->groupBy('asset_id'),
                'latest_assignment_ids',
                'latest_assignment_ids.asset_id',
                '=',
                'assets.id',
            )
            ->leftJoinSub(AssetAssignment::withHolderDepartment(), 'latest_assignment', 'latest_assignment.id', '=', 'latest_assignment_ids.latest_id')
            ->leftJoin('departments', function (JoinClause $join): void {
                $join->on('departments.id', '=', DB::raw('COALESCE(current_employee.department_id, latest_assignment.department_id)'));
            })
            ->whereNotIn('assets.status', ['disposed', 'retired'])
            ->selectRaw("COALESCE(departments.name, 'Unassigned') as department_name, COALESCE(SUM(assets.purchase_cost), 0) as total")
            ->groupBy('departments.id', 'departments.name')->orderByDesc('total')->get();

        $dateExpression = $this->monthBucketExpression('purchase_masters.received_at');
        $monthlyExpenditure = DB::table('asset_purchase_records')
            ->join('purchase_masters', 'purchase_masters.id', '=', 'asset_purchase_records.purchase_master_id')
            ->whereBetween('purchase_masters.received_at', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->selectRaw("{$dateExpression} as report_month, COALESCE(SUM(asset_purchase_records.purchase_cost * asset_purchase_records.quantity), 0) as total")
            ->groupByRaw($dateExpression)->pluck('total', 'report_month');

        $maintenanceExpression = $this->monthBucketExpression('completed_at');
        $monthlyMaintenanceCosts = MaintenanceRecord::query()
            ->whereIn('status', ['completed', 'awaiting_receipt'])
            ->whereNotNull('completed_at')
            ->whereBetween('completed_at', [$monthStart, $monthEnd])
            ->selectRaw("{$maintenanceExpression} as report_month, COALESCE(SUM(cost), 0) as total")
            ->groupByRaw($maintenanceExpression)->pluck('total', 'report_month');

        $fourYearsAgo = $today->subYears(4)->toDateString();
        $fiveYearsAgo = $today->subYears(5)->toDateString();
        $lifecycleQuery = fn () => Asset::query()->whereNotIn('status', ['disposed', 'retired']);

        return [
            'currency' => CompanySetting::query()->value('currency') ?: 'USD',
            'assetValue' => $assetValue,
            'utilizationRate' => $serviceableCount > 0 ? round($assignedCount / $serviceableCount * 100, 1) : 0.0,
            'departmentValueChart' => [
                'labels' => $departmentValue->pluck('department_name')->values(),
                'values' => $departmentValue->map(fn ($row): float => (float) $row->total)->values(),
            ],
            'categoryChart' => [
                'labels' => $categories->pluck('name')->values(),
                'values' => $categories->map(fn (Category $category): int => (int) $category->assets_count)->values(),
            ],
            'locationChart' => [
                'labels' => $locations->sortByDesc('assets_count')->take(10)->pluck('name')->values(),
                'values' => $locations->sortByDesc('assets_count')->take(10)->map(fn (Location $location): int => (int) $location->assets_count)->values(),
            ],
            'departmentChart' => [
                'labels' => $departments->pluck('name')->values(),
                'assigned' => $departments->map(fn (Department $department): int => (int) $department->assigned_assets_count)->values(),
                'available' => $departments->map(fn (Department $department): int => (int) $department->available_assets_count)->values(),
                'other' => $departments->map(fn (Department $department): int => max(0, (int) $department->assets_count - (int) $department->assigned_assets_count - (int) $department->available_assets_count))->values(),
            ],
            'lifecycleChart' => [
                'labels' => ['Under 4 years', '4 to under 5 years', '5+ years', 'Purchase date unknown'],
                'values' => [
                    (clone $lifecycleQuery())->whereDate('purchase_date', '>', $fourYearsAgo)->count(),
                    (clone $lifecycleQuery())->whereDate('purchase_date', '<=', $fourYearsAgo)->whereDate('purchase_date', '>', $fiveYearsAgo)->count(),
                    (clone $lifecycleQuery())->whereDate('purchase_date', '<=', $fiveYearsAgo)->count(),
                    (clone $lifecycleQuery())->whereNull('purchase_date')->count(),
                ],
            ],
            'expenditureChart' => [
                'labels' => $months->map(fn ($month): string => $month->format('M Y'))->values(),
                'values' => $months->map(fn ($month): float => (float) ($monthlyExpenditure[$month->format('Y-m')] ?? 0))->values(),
            ],
            'maintenanceChart' => [
                'labels' => $months->map(fn ($month): string => $month->format('M Y'))->values(),
                'values' => $months->map(fn ($month): float => (float) ($monthlyMaintenanceCosts[$month->format('Y-m')] ?? 0))->values(),
            ],
        ];
    }

    private function monthBucketExpression(string $column): string
    {
        return match (DB::connection()->getDriverName()) {
            'sqlite' => "strftime('%Y-%m', {$column})",
            'pgsql' => "TO_CHAR({$column}, 'YYYY-MM')",
            default => "DATE_FORMAT({$column}, '%Y-%m')",
        };
    }

    public function show(Request $request, Asset $asset): View
    {
        Gate::authorize('view', $asset);

        $asset->load([
            'category:id,name',
            'location:id,name',
            'currentEmployee.user:id,name',
            'currentEmployee.department:id,name',
            'currentAssignment.employee.department:id,name', 'currentAssignment.location.department:id,name',
        ]);

        $user = $request->user();
        $canViewHistory = $user->can('viewHistory', $asset);
        if ($canViewHistory) {
            $asset->load([
                'statusHistories' => fn ($query) => $query->latest('changed_at'),
                'activities' => fn ($query) => $query->latest('occurred_at'),
            ]);
        }

        return view('viewer.asset-details', [
            'asset' => $asset,
            'user' => $user->load('role'),
            'departmentName' => $asset->currentEmployee?->department?->name
                ?? $asset->currentAssignment?->department?->name,
            'canViewSensitiveDetails' => $user->can('viewSensitiveDetails', $asset),
            'canViewCurrentHolder' => $user->can('viewCurrentHolder', $asset),
            'canViewHistory' => $canViewHistory,
        ]);
    }

    private function departmentsWithAssetCounts(): EloquentCollection
    {
        $departmentExpression = 'COALESCE(current_employee.department_id, latest_assignment.department_id)';

        $counts = DB::table('assets')
            ->leftJoin('employees as current_employee', 'assets.current_employee_id', '=', 'current_employee.id')
            ->leftJoinSub(
                AssetAssignment::query()->selectRaw('asset_id, MAX(id) AS latest_id')->groupBy('asset_id'),
                'latest_assignment_ids',
                'latest_assignment_ids.asset_id',
                '=',
                'assets.id',
            )
            ->leftJoinSub(AssetAssignment::withHolderDepartment(), 'latest_assignment', 'latest_assignment.id', '=', 'latest_assignment_ids.latest_id')
            ->selectRaw("{$departmentExpression} AS department_id")
            ->selectRaw('COUNT(DISTINCT assets.id) AS assets_count')
            ->selectRaw("COUNT(DISTINCT CASE WHEN assets.status = 'assigned' THEN assets.id END) AS assigned_assets_count")
            ->selectRaw("COUNT(DISTINCT CASE WHEN assets.status = 'available' AND assets.condition IN ('good', 'fair') THEN assets.id END) AS available_assets_count")
            ->whereRaw("{$departmentExpression} IS NOT NULL")
            ->groupByRaw($departmentExpression)
            ->get()
            ->keyBy('department_id');

        return Department::query()->where('is_active', true)->orderBy('name')->get()
            ->each(function (Department $department) use ($counts): void {
                $count = $counts->get($department->id);
                $department->setAttribute('assets_count', (int) ($count->assets_count ?? 0));
                $department->setAttribute('assigned_assets_count', (int) ($count->assigned_assets_count ?? 0));
                $department->setAttribute('available_assets_count', (int) ($count->available_assets_count ?? 0));
            });
    }

    private function locationDepartmentNames(): Collection
    {
        return DB::table('assets as location_assets')
            ->leftJoin('employees as current_employee', 'location_assets.current_employee_id', '=', 'current_employee.id')
            ->leftJoinSub(
                AssetAssignment::query()->selectRaw('asset_id, MAX(id) AS latest_id')->groupBy('asset_id'),
                'latest_assignment_ids',
                'latest_assignment_ids.asset_id',
                '=',
                'location_assets.id',
            )
            ->leftJoinSub(AssetAssignment::withHolderDepartment(), 'latest_assignment', 'latest_assignment.id', '=', 'latest_assignment_ids.latest_id')
            ->leftJoin('departments', function (JoinClause $join): void {
                $join->on('departments.id', '=', 'current_employee.department_id')
                    ->orOn('departments.id', '=', 'latest_assignment.department_id');
            })
            ->whereNotNull('location_assets.location_id')
            ->whereNotNull('departments.name')
            ->select('location_assets.location_id', 'departments.name as department_name')
            ->distinct()
            ->orderBy('departments.name')
            ->get()
            ->groupBy('location_id');
    }
}
