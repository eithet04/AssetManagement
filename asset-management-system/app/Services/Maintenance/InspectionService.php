<?php

namespace App\Services\Maintenance;

use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetAssignment;
use App\Models\AssetStatusHistory;
use App\Models\MaintenanceRecord;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Business logic for Maintenance Technician asset queries, technical inspections, and reports.
 */
class InspectionService
{
    public const REPORT_TYPES = [
        'register' => 'Maintainable Asset Register',
        'department' => 'Maintainable Assets by Department',
        'location' => 'Maintainable Assets by Location',
        'condition' => 'Maintainable Assets by Condition',
        'damaged' => 'Damaged Maintainable Assets',
        'under_maintenance' => 'Assets Under Maintenance',
        'inspections' => 'Technical Inspection History',
        'maintenance' => 'Maintenance Report',
    ];

    /**
     * @param  array<string, mixed>  $validated
     */
    public function recordInspection(Asset $asset, array $validated, User $actor): void
    {
        DB::transaction(function () use ($actor, $asset, $validated): void {
            $lockedAsset = Asset::query()->maintainable()->lockForUpdate()->findOrFail($asset->id);
            Gate::forUser($actor)->authorize('inspectCondition', $lockedAsset);

            abort_if(
                MaintenanceRecord::query()->where('asset_id', $lockedAsset->id)->whereIn('status', MaintenanceRecord::AT_IT)->exists()
                && $validated['condition'] !== 'under_maintenance',
                422,
                'Record the final condition through maintenance receipt confirmation.',
            );

            $previousStatus = $lockedAsset->status;
            $previousCondition = $lockedAsset->condition;
            $lockedAsset->update([
                'condition' => $validated['condition'],
                'status' => $lockedAsset->status,
                'updated_by' => $actor->id,
            ]);
            $recordedAt = now();

            AssetStatusHistory::query()->create([
                'asset_id' => $lockedAsset->id,
                'changed_by_user_id' => $actor->id,
                'old_status' => $previousStatus,
                'new_status' => $lockedAsset->status,
                'old_condition' => $previousCondition,
                'new_condition' => $lockedAsset->condition,
                'changed_at' => $recordedAt,
                'remarks' => $validated['technical_notes'],
            ]);

            AssetActivity::query()->create([
                'asset_id' => $lockedAsset->id,
                'user_id' => $actor->id,
                'action_type' => 'condition_inspected',
                'previous_status' => $previousStatus,
                'new_status' => $lockedAsset->status,
                'previous_condition' => $previousCondition,
                'new_condition' => $lockedAsset->condition,
                'description' => "Inspected {$lockedAsset->asset_code}: {$previousCondition} to {$lockedAsset->condition}.",
                'details' => [
                    'previous_condition' => $previousCondition,
                    'updated_condition' => $lockedAsset->condition,
                    'technical_notes' => $validated['technical_notes'],
                ],
                'occurred_at' => $recordedAt,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function assetQuery(array $filters): Builder
    {
        return Asset::query()->maintainable()->with([
            'category:id,name,code,requires_maintenance',
            'location:id,name',
            'currentEmployee:id,department_id,user_id,first_name,last_name',
            'currentEmployee.department:id,name',
            'currentAssignment.employee.department:id,name',
            'currentAssignment.location.department:id,name',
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

    public function inspectionQuery(): Builder
    {
        return AssetActivity::query()->with(['asset.category', 'user'])
            ->where('action_type', 'condition_inspected')
            ->whereHas('asset', fn (Builder $asset) => $asset->maintainable());
    }

    public function maintenanceQuery(User $user): Builder
    {
        return MaintenanceRecord::query()
            ->with(['asset.category', 'asset.location', 'assignedTo', 'createdBy.role', 'createdBy.employee.department'])
            ->where('assigned_to_user_id', $user->id);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function reportQuery(string $type, array $filters, User $user): Builder|QueryBuilder
    {
        if (in_array($type, ['register', 'damaged', 'under_maintenance'], true)) {
            $status = match ($type) {
                'damaged' => 'damaged',
                'under_maintenance' => 'under_maintenance',
                default => null,
            };

            return $this->assetQuery(['search' => $filters['search'] ?? null])
                ->when($status, fn (Builder $query, string $assetStatus) => $query->where('condition', $assetStatus))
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

    /**
     * @return list<string>
     */
    public function reportHeaders(string $type): array
    {
        return match ($type) {
            'department' => ['Department', 'Maintainable assets', 'Assigned', 'Available'],
            'location' => ['Location', 'Maintainable assets'],
            'condition' => ['Condition', 'Maintainable assets'],
            'inspections' => ['Date', 'Asset code', 'Asset name', 'Previous condition', 'Updated condition', 'Technical notes', 'Inspected by'],
            'maintenance' => ['Maintenance ID', 'Asset code', 'Asset name', 'Problem', 'Reported by', 'Technician', 'Request date', 'Status', 'Cost', 'Completed'],
            default => ['Asset code', 'Asset name', 'Item', 'Serial number', 'Department', 'Location', 'Condition', 'Status'],
        };
    }

    /**
     * @return list<mixed>
     */
    public function reportValues(string $type, mixed $row): array
    {
        if (in_array($type, ['department', 'location', 'condition'], true)) {
            return match ($type) {
                'department' => [$row->label, $row->total, $row->assigned, $row->available],
                default => [$row->label, $row->total],
            };
        }

        if ($row instanceof AssetActivity) {
            return [
                $row->occurred_at?->format('M j, Y'),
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
                $row->reported_at?->format('M j, Y'),
                $row->status,
                $row->cost,
                $row->completed_at?->format('M j, Y'),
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

    /**
     * @param  array<string, mixed>  $filters
     */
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
}
