<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetDisposal;
use App\Models\AssetRequest;
use App\Models\AssetReturn;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CompanySetting;
use App\Models\Department;
use App\Models\MaintenanceRecord;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class ReportsDashboardController extends Controller
{
    public function __invoke(Request $request): View
    {
        $period = $request->query('period', 'week');
        abort_unless(is_string($period) && in_array($period, ['week', 'month', 'year'], true), 404);

        $today = CarbonImmutable::today();
        $dateValue = $request->query('date');
        $yearValue = $request->query('year');

        if ($period === 'week') {
            $anchor = $this->parseDate($dateValue, 'Y-m-d') ?? $today;
            $start = $anchor->startOfWeek();
            $end = $start->addDays(6)->endOfDay();
            $labels = collect(range(0, 6))->map(fn (int $offset): string => $start->addDays($offset)->format('Y-m-d'));
            $dateInput = $anchor->format('Y-m-d');
            $periodLabel = $start->format('M j').' to '.$end->format('M j, Y');
        } elseif ($period === 'month') {
            $anchor = $this->parseDate($dateValue, '!Y-m') ?? $today;
            $start = $anchor->startOfMonth();
            $end = $anchor->endOfMonth()->endOfDay();
            $labels = collect(range(1, $anchor->daysInMonth))->map(fn (int $day): string => $anchor->format('Y-m-').str_pad((string) $day, 2, '0', STR_PAD_LEFT));
            $dateInput = $anchor->format('Y-m');
            $periodLabel = $anchor->format('F Y');
        } else {
            $selectedYear = is_string($yearValue) && preg_match('/^\d{4}$/', $yearValue) ? (int) $yearValue : (int) $today->format('Y');
            abort_unless($selectedYear >= 2000 && $selectedYear <= 2100, 404);
            $anchor = CarbonImmutable::create($selectedYear, 1, 1);
            $start = $anchor->startOfYear();
            $end = $anchor->endOfYear()->endOfDay();
            $labels = collect(range(1, 12))->map(fn (int $month): string => $anchor->month($month)->format('Y-m'));
            $dateInput = (string) $selectedYear;
            $periodLabel = (string) $selectedYear;
        }

        $assetsByStatus = Asset::displayStatusCounts();
        $assetsByCondition = Asset::query()->select('condition', DB::raw('COUNT(*) as total'))->groupBy('condition')->pluck('total', 'condition');
        $assetsByCategory = Category::query()->withCount('assets')->orderByDesc('assets_count')->get();
        $purchaseValueByBrand = DB::table('asset_purchase_records')
            ->join('catalog_items', 'catalog_items.id', '=', 'asset_purchase_records.catalog_item_id')
            ->whereNotNull('catalog_items.brand_id')
            ->selectRaw('catalog_items.brand_id, SUM(asset_purchase_records.quantity * asset_purchase_records.purchase_cost) as total')
            ->groupBy('catalog_items.brand_id')->pluck('total', 'catalog_items.brand_id');
        $assetsByBrand = Brand::query()->withCount('assets')->get()
            ->sortByDesc(fn (Brand $brand) => (float) ($purchaseValueByBrand[$brand->id] ?? 0))
            ->take(10)->values();
        $assetsByDepartment = Department::query()->withAssignmentCount('total', true)->orderByDesc('total')->get();

        $requests = $this->dailyCounts(AssetRequest::query(), 'created_at', $start, $end);
        $maintenance = $this->dailyCounts(MaintenanceRecord::query(), 'reported_at', $start, $end);
        $assignments = $this->dailyCounts(AssetAssignment::query(), 'assigned_at', $start, $end);
        $returns = $this->dailyCounts(AssetReturn::query(), 'returned_at', $start, $end);
        $disposals = $this->dailyCounts(AssetDisposal::query()->whereNotNull('disposed_at'), 'disposed_at', $start, $end);

        $fiveYearStart = $today->startOfYear()->subYears(4);
        $purchaseYearExpression = $this->dateBucketExpression('purchase_date', 'year');
        $purchaseCosts = Asset::query()->whereNotNull('purchase_date')->whereNotNull('purchase_cost')
            ->whereBetween('purchase_date', [$fiveYearStart->toDateString(), $today->endOfYear()->toDateString()])
            ->selectRaw("{$purchaseYearExpression} as report_period, SUM(purchase_cost) as total")
            ->groupByRaw($purchaseYearExpression)->pluck('total', 'report_period');
        $purchaseYears = collect(range((int) $fiveYearStart->format('Y'), (int) $today->format('Y')));

        $monthStart = $today->startOfMonth()->subMonths(11);
        $monthEnd = $today->endOfMonth();
        $reportMonths = collect(range(0, 11))->map(fn (int $offset) => $monthStart->addMonths($offset));
        $monthExpression = $this->dateBucketExpression('completed_at', 'month');
        $maintenanceCosts = MaintenanceRecord::query()->whereIn('status', ['completed', 'awaiting_receipt'])
            ->whereNotNull('completed_at')->whereBetween('completed_at', [$monthStart, $monthEnd])
            ->selectRaw("{$monthExpression} as report_period, COALESCE(SUM(cost), 0) as total")
            ->groupByRaw($monthExpression)->pluck('total', 'report_period');
        $repairCostsByCategory = DB::table('maintenance_records')
            ->join('assets', 'assets.id', '=', 'maintenance_records.asset_id')
            ->join('items', 'items.id', '=', 'assets.category_id')
            ->whereNull('maintenance_records.deleted_at')
            ->whereIn('maintenance_records.status', ['completed', 'awaiting_receipt'])
            ->whereNotNull('maintenance_records.completed_at')
            ->whereBetween('maintenance_records.completed_at', [$monthStart, $monthEnd])
            ->selectRaw('items.name as category_name, COALESCE(SUM(maintenance_records.cost), 0) as total')
            ->groupBy('items.id', 'items.name')->orderByDesc('total')->get();
        $departmentValues = DB::table('assets')
            ->leftJoin('employees', 'employees.id', '=', 'assets.current_employee_id')
            ->leftJoin('departments', 'departments.id', '=', 'employees.department_id')
            ->whereNotIn('assets.status', ['disposed', 'retired'])
            ->selectRaw("COALESCE(departments.name, 'Unassigned') as department_name, COALESCE(SUM(assets.purchase_cost), 0) as total")
            ->groupBy('departments.id', 'departments.name')->orderByDesc('total')->get();

        $bucket = function (array $counts) use ($labels, $period): array {
            return $labels->map(function (string $label) use ($counts, $period): int {
                if ($period === 'year') {
                    return collect($counts)->filter(fn (int $count, string $day): bool => str_starts_with($day, $label))->sum();
                }

                return $counts[$label] ?? 0;
            })->values()->all();
        };

        return view('operations.analytics', [
            'period' => $period,
            'dateInput' => $dateInput,
            'periodLabel' => $periodLabel,
            'periodStart' => $start,
            'periodEnd' => $end,
            'totalAssets' => Asset::query()->count(),
            'availableAssets' => (int) ($assetsByStatus['available'] ?? 0),
            'assignedAssets' => (int) ($assetsByStatus['assigned'] ?? 0),
            'maintenanceAssets' => Asset::query()->where('condition', 'under_maintenance')->count(),
            'damagedAssets' => Asset::query()->where('condition', 'damaged')->count(),
            'retiredAssets' => (int) ($assetsByStatus['retired'] ?? 0) + (int) ($assetsByStatus['disposed'] ?? 0),
            'periodRequests' => AssetRequest::query()->whereBetween('created_at', [$start, $end])->count(),
            'periodMaintenance' => MaintenanceRecord::query()->whereBetween('reported_at', [$start, $end])->count(),
            'periodAssignments' => AssetAssignment::query()->whereBetween('assigned_at', [$start, $end])->count(),
            'periodReturns' => AssetReturn::query()->whereBetween('returned_at', [$start, $end])->count(),
            'periodDisposals' => AssetDisposal::query()->whereNotNull('disposed_at')->whereBetween('disposed_at', [$start, $end])->count(),
            'conditionChart' => ['labels' => $assetsByCondition->keys()->map(fn (string $key): string => str($key)->replace('_', ' ')->title())->values(), 'values' => $assetsByCondition->values()],
            'categoryChart' => ['labels' => $assetsByCategory->pluck('name'), 'values' => $assetsByCategory->pluck('assets_count')],
            'brandChart' => ['labels' => $assetsByBrand->pluck('name'), 'values' => $assetsByBrand->pluck('assets_count'), 'costs' => $assetsByBrand->map(fn (Brand $brand) => (float) ($purchaseValueByBrand[$brand->id] ?? 0))],
            'departmentChart' => ['labels' => $assetsByDepartment->pluck('name'), 'values' => $assetsByDepartment->pluck('total')],
            'trendChart' => [
                'labels' => $labels->map(fn (string $label): string => $period === 'year' ? CarbonImmutable::createFromFormat('Y-m', $label)->format('M') : CarbonImmutable::parse($label)->format('M j'))->values(),
                'requests' => $bucket($requests),
                'maintenance' => $bucket($maintenance),
                'assignments' => $bucket($assignments),
                'returns' => $bucket($returns),
                'disposals' => $bucket($disposals),
            ],
            'currency' => CompanySetting::query()->value('currency') ?: 'USD',
            'purchaseCostChart' => [
                'labels' => $purchaseYears->map(fn (int $year): string => (string) $year)->values(),
                'values' => $purchaseYears->map(fn (int $year): float => (float) ($purchaseCosts[(string) $year] ?? 0))->values(),
            ],
            'departmentValueChart' => [
                'labels' => $departmentValues->pluck('department_name')->values(),
                'values' => $departmentValues->map(fn ($row): float => (float) $row->total)->values(),
            ],
            'maintenanceExpenseChart' => [
                'labels' => $reportMonths->map(fn (CarbonImmutable $month): string => $month->format('M Y'))->values(),
                'values' => $reportMonths->map(fn (CarbonImmutable $month): float => (float) ($maintenanceCosts[$month->format('Y-m')] ?? 0))->values(),
            ],
            'repairCategoryChart' => [
                'labels' => $repairCostsByCategory->pluck('category_name')->values(),
                'values' => $repairCostsByCategory->map(fn ($row): float => (float) $row->total)->values(),
            ],
        ]);
    }

    private function dateBucketExpression(string $column, string $granularity): string
    {
        $format = $granularity === 'year' ? 'YYYY' : 'YYYY-MM';
        $sqliteFormat = $granularity === 'year' ? '%Y' : '%Y-%m';
        $mysqlFormat = $granularity === 'year' ? '%Y' : '%Y-%m';

        return match (DB::connection()->getDriverName()) {
            'sqlite' => "strftime('{$sqliteFormat}', {$column})",
            'pgsql' => "TO_CHAR({$column}, '{$format}')",
            default => "DATE_FORMAT({$column}, '{$mysqlFormat}')",
        };
    }

    /** @return array<string, int> */
    private function dailyCounts(Builder $query, string $column, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $driver = DB::connection()->getDriverName();
        $dateExpression = $driver === 'sqlite' ? "strftime('%Y-%m-%d', {$column})" : "DATE({$column})";

        return $query->whereBetween($column, [$start, $end])
            ->selectRaw("{$dateExpression} as report_date, COUNT(*) as total")
            ->groupBy('report_date')->pluck('total', 'report_date')->map(fn ($total): int => (int) $total)->all();
    }

    private function parseDate(mixed $value, string $format): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match($format === 'Y-m-d' ? '/^\d{4}-\d{2}-\d{2}$/' : '/^\d{4}-\d{2}$/', $value)) {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat($format === 'Y-m-d' ? '!Y-m-d' : $format, $value);

            return $date && $date->format($format === 'Y-m-d' ? 'Y-m-d' : 'Y-m') === $value ? $date : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
