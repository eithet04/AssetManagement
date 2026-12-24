<?php

namespace App\Http\Controllers;

use App\Http\Requests\Maintenance\StoreInspectionRequest;
use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetStatusHistory;
use App\Models\Category;
use App\Models\Department;
use App\Models\Location;
use App\Services\Maintenance\InspectionService;
use App\Support\ActivityText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Portal controller for Maintenance Technician dashboard, asset inspection, and technical reports.
 */
class MaintenanceTechnicianDashboardController extends Controller
{
    public function __construct(private readonly InspectionService $inspections) {}

    public function index(Request $request, string $page = 'dashboard'): View
    {
        Gate::authorize('viewAny', Asset::class);
        Gate::authorize('viewStatistics', Asset::class);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'integer', 'exists:items,id'],
            'department' => ['nullable', 'integer', 'exists:departments,id'],
            'location' => ['nullable', 'integer', 'exists:locations,id'],
            'status' => ['nullable', Rule::in(Asset::DISPLAY_STATUSES)],
            'condition' => ['nullable', Rule::in(Asset::CONDITIONS)],
        ]);

        $user = $request->user();
        $user->loadMissing('role');
        $assets = $this->inspections->assetQuery($filters)
            ->orderBy('asset_code')
            ->paginate(12, ['*'], 'assets_page')
            ->withQueryString();

        $assets->getCollection()->each(function (Asset $asset) use ($user): void {
            Gate::authorize('view', $asset);
            $asset->setAttribute('can_view_sensitive_details', $user->can('viewSensitiveDetails', $asset));
            $asset->setAttribute('can_view_current_holder', $user->can('viewCurrentHolder', $asset));
        });

        return view('it-technician.'.$page, [
            'user' => $user->load('role'),
            'assets' => $assets,
            'filters' => $filters,
            'statusCounts' => Asset::displayStatusCounts(Asset::query()->maintainable()),
            'conditionCounts' => Asset::query()->maintainable()
                ->select('condition')->selectRaw('COUNT(*) AS aggregate')->groupBy('condition')
                ->pluck('aggregate', 'condition'),
            'maintenanceCounts' => $this->inspections->maintenanceQuery($user)
                ->select('status')->selectRaw('COUNT(*) AS aggregate')->groupBy('status')
                ->pluck('aggregate', 'status'),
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
            'recentInspections' => $this->inspections->inspectionQuery()
                ->latest('occurred_at')->paginate(8, ['*'], 'inspections_page')->withQueryString(),
            'openMaintenanceRecords' => $this->inspections->maintenanceQuery($user)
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
            'currentAssignment.employee.department:id,name',
            'currentAssignment.location.department:id,name',
        ]);
        $user = $request->user();
        $canViewHistory = $user->can('viewHistory', $asset);
        $activities = $canViewHistory ? $asset->activities()->with('user')->latest('occurred_at')->limit(30)->get() : collect();
        $histories = $canViewHistory ? $asset->statusHistories()->with('changedBy')->latest('changed_at')->limit(30)->get() : collect();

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
            'departmentName' => $asset->currentEmployee?->department?->name ?? $asset->currentAssignment?->department?->name,
            'canViewCurrentHolder' => $user->can('viewCurrentHolder', $asset),
            'canViewSensitiveDetails' => $user->can('viewSensitiveDetails', $asset),
            'canViewHistory' => $canViewHistory,
            'historyRows' => $historyRows,
            'lastInspection' => $canViewHistory
                ? $asset->activities()->with('user')->where('action_type', 'condition_inspected')->latest('occurred_at')->first()
                : null,
        ]);
    }

    public function storeInspection(StoreInspectionRequest $request, Asset $asset): RedirectResponse
    {
        $this->inspections->recordInspection($asset, $request->validated(), $request->user());

        return to_route('it.assets.show', $asset)->with('status', 'Technical inspection recorded.');
    }

    public function reports(Request $request): View
    {
        Gate::authorize('viewAny', Asset::class);
        $filters = $this->validateReportFilters($request);
        $type = $filters['type'] ?? 'register';

        return view('it-technician.reports', [
            'user' => $request->user()->load('role'),
            'filters' => $filters,
            'reportType' => $type,
            'reportTypes' => InspectionService::REPORT_TYPES,
            'rows' => $this->inspections->reportQuery($type, $filters, $request->user())->paginate(30)->withQueryString(),
        ]);
    }

    public function exportReport(Request $request): View
    {
        Gate::authorize('viewAny', Asset::class);
        $filters = $this->validateReportFilters($request);
        $type = $filters['type'] ?? 'register';
        $rows = $this->inspections->reportQuery($type, $filters, $request->user())->get();

        return view('it-technician.reports-pdf', [
            'title' => (InspectionService::REPORT_TYPES[$type] ?? ucfirst($type)).' report',
            'headers' => $this->inspections->reportHeaders($type),
            'rows' => $rows->map(fn ($row) => $this->inspections->reportValues($type, $row)),
            'filters' => $filters,
            'generatedAt' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateReportFilters(Request $request): array
    {
        return $request->validate([
            'type' => ['nullable', Rule::in(array_keys(InspectionService::REPORT_TYPES))],
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
    }
}
