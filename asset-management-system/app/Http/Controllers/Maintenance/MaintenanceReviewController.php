<?php

namespace App\Http\Controllers\Maintenance;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Maintenance\Concerns\RecordsMaintenanceHistory;
use App\Http\Controllers\Operations\Concerns\InteractsWithAssetOperations;
use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetStatusHistory;
use App\Models\Category;
use App\Models\Department;
use App\Models\MaintenanceRecord;
use App\Models\User;
use App\Notifications\AssetOperationNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class MaintenanceReviewController extends Controller
{
    use InteractsWithAssetOperations;
    use RecordsMaintenanceHistory;

    private const REVIEWERS = [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER];

    public function index(Request $request): View
    {
        $this->authorizeSection($request->user(), 'maintenance');

        $maintenanceStatus = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(MaintenanceRecord::STATUSES))],
        ])['status'] ?? null;

        $maintenanceFilters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(array_keys(MaintenanceRecord::STATUSES))],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'category_id' => ['nullable', 'integer', 'exists:items,id'],
        ]);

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

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('maintenance.manage'), 403);

        $validated = $request->validate([
            'asset_id' => ['required', 'exists:assets,id'],
            'description' => ['required', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
            'problem_type' => ['nullable', Rule::exists('maintenance_problem_types', 'code')->where('is_active', true)],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ]);

        DB::transaction(function () use ($validated, $request): void {
            $asset = Asset::query()->lockForUpdate()->findOrFail($validated['asset_id']);
            abort_if($asset->status === 'disposed', 422, 'This asset has been disposed.');
            abort_if(
                MaintenanceRecord::query()->where('asset_id', $asset->id)->open()->exists(),
                422,
                'This asset already has an open maintenance request.',
            );

            $previousAssetStatus = $asset->status;
            $previousCondition = $asset->condition;

            $record = MaintenanceRecord::query()->create([
                'asset_id' => $asset->id,
                'description' => $validated['description'],
                'problem_type' => $validated['problem_type'] ?? null,
                'created_by_user_id' => $request->user()->id,
                'approved_by_user_id' => $request->user()->id,
                'approved_at' => now(),
                'status' => 'in_progress',
                'reported_at' => now(),
                'attachment_path' => $request->file('photo')?->store('maintenance-photos', 'local'),
            ]);

            $asset->update(['condition' => 'under_maintenance', 'updated_by' => $request->user()->id]);

            if ($previousCondition !== $asset->condition) {
                AssetStatusHistory::query()->create([
                    'asset_id' => $asset->id,
                    'changed_by_user_id' => $request->user()->id,
                    'old_status' => $previousAssetStatus,
                    'new_status' => $asset->status,
                    'old_condition' => $previousCondition,
                    'new_condition' => $asset->condition,
                    'changed_at' => now(),
                    'remarks' => "Maintenance #{$record->id} started.",
                ]);
            }

            AssetActivity::query()->create([
                'asset_id' => $asset->id,
                'user_id' => $request->user()->id,
                'action_type' => 'maintenance_started',
                'previous_status' => $previousAssetStatus,
                'new_status' => $asset->status,
                'previous_condition' => $previousCondition,
                'new_condition' => $asset->condition,
                'description' => "Started maintenance for {$asset->asset_code}: {$validated['description']}",
                'details' => ['maintenance_record_id' => $record->id],
                'occurred_at' => now(),
            ]);

            $this->recordMaintenanceHistory($record, 'maintenance_started', null, 'in_progress', $request->user(), $validated['description']);
        });

        return $request->input('redirect_to') === 'assets'
            ? to_route('operations.assets')->with('status', 'Asset marked under maintenance.')
            : to_route('operations.maintenance')->with('status', 'Asset marked under maintenance.');
    }

    public function approve(Request $request, MaintenanceRecord $maintenanceRecord): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('maintenance.manage'), 403);

        DB::transaction(function () use ($maintenanceRecord, $request): void {
            $record = MaintenanceRecord::query()->lockForUpdate()->findOrFail($maintenanceRecord->id);
            abort_unless($record->status === 'reported', 422, 'Only pending requests can be approved.');
            $asset = Asset::query()->lockForUpdate()->findOrFail($record->asset_id);
            abort_if($asset->status === 'disposed', 422, 'This asset has been disposed.');

            $previousAssetStatus = $asset->status;
            $previousCondition = $asset->condition;

            $record->update([
                'status' => 'in_progress',
                'approved_by_user_id' => $request->user()->id,
                'approved_at' => now(),
            ]);

            $asset->update([
                'condition' => 'under_maintenance',
                'updated_by' => $request->user()->id,
            ]);

            if ($previousCondition !== $asset->condition) {
                AssetStatusHistory::query()->create([
                    'asset_id' => $asset->id,
                    'changed_by_user_id' => $request->user()->id,
                    'old_status' => $previousAssetStatus,
                    'new_status' => $asset->status,
                    'old_condition' => $previousCondition,
                    'new_condition' => $asset->condition,
                    'changed_at' => now(),
                    'remarks' => "Maintenance #{$record->id} approved and started.",
                ]);
            }

            AssetActivity::query()->create([
                'asset_id' => $asset->id,
                'user_id' => $request->user()->id,
                'action_type' => 'maintenance_started',
                'previous_status' => $previousAssetStatus,
                'new_status' => $asset->status,
                'previous_condition' => $previousCondition,
                'new_condition' => $asset->condition,
                'description' => "Maintenance #{$record->id} approved for {$asset->asset_code}; asset condition set to Under maintenance.",
                'details' => ['maintenance_record_id' => $record->id],
                'occurred_at' => now(),
            ]);

            $this->recordMaintenanceHistory($record, 'request_approved', 'reported', 'in_progress', $request->user(), 'Approved and marked under maintenance.');

            $record->createdBy?->notify(new AssetOperationNotification(
                kind: 'maintenance_update',
                title: 'Maintenance request approved',
                message: "Your maintenance request #{$record->id} for {$asset->asset_code} was approved and is now under maintenance.",
                url: route('operations.my-maintenance'),
                details: ['maintenance_record_id' => $record->id, 'request_id' => $record->id, 'asset_id' => $record->asset_id],
            ));
        });

        return to_route('operations.maintenance')
            ->with('status', 'Maintenance request approved. Update the asset status once it is ready to use again.');
    }

    public function reject(Request $request, MaintenanceRecord $maintenanceRecord): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('maintenance.manage'), 403);

        $validated = $request->validate(
            ['rejection_reason' => ['required', 'string', 'min:3', 'max:2000']],
            ['rejection_reason.required' => 'Say why the report is turned down.'],
        );

        $record = DB::transaction(function () use ($maintenanceRecord, $validated, $request): MaintenanceRecord {
            $record = MaintenanceRecord::query()->lockForUpdate()->findOrFail($maintenanceRecord->id);
            abort_unless($record->status === 'reported', 422, 'Only pending requests can be turned down.');
            $previousStatus = $record->status;

            $record->update([
                'status' => 'rejected',
                'rejection_reason' => $validated['rejection_reason'],
            ]);

            $this->recordMaintenanceHistory($record, 'request_rejected', $previousStatus, 'rejected', $request->user(), $validated['rejection_reason']);

            AssetActivity::query()->create([
                'asset_id' => $record->asset_id,
                'user_id' => $request->user()->id,
                'action_type' => 'problem_report_rejected',
                'description' => "Problem report #{$record->id} turned down: {$validated['rejection_reason']}",
                'details' => ['maintenance_record_id' => $record->id],
                'occurred_at' => now(),
            ]);

            return $record;
        });

        $record->createdBy?->notify(new AssetOperationNotification(
            kind: 'maintenance_report',
            title: 'Problem report turned down',
            message: "Your report about {$record->asset?->asset_code} was turned down: {$record->rejection_reason}",
            url: route('operations.my-maintenance'),
            details: ['maintenance_record_id' => $record->id, 'request_id' => $record->id, 'asset_id' => $record->asset_id],
        ));

        return to_route('operations.maintenance')
            ->with('status', 'Report turned down. The person who reported it has been told.');
    }
}
