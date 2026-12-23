<?php

namespace App\Http\Controllers\Maintenance;

use App\Actions\Maintenance\NotifyMaintenanceParticipants;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Maintenance\Concerns\RecordsMaintenanceHistory;
use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetAssignment;
use App\Models\AssetStatusHistory;
use App\Models\MaintenanceRecord;
use App\Models\User;
use App\Notifications\AssetOperationNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MaintenanceCompletionController extends Controller
{
    use RecordsMaintenanceHistory;

    private const REVIEWERS = [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER];

    public function complete(Request $request, MaintenanceRecord $maintenanceRecord): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('maintenance.manage'), 403);

        $validated = $request->validate([
            'final_condition' => ['required', Rule::in(['good', 'fair', 'damaged'])],
            'asset_status' => ['required', Rule::in(['available', 'assigned'])],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'repair_description' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
            'handover_remarks' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
        ]);

        $record = DB::transaction(function () use ($maintenanceRecord, $request, $validated): MaintenanceRecord {
            $record = MaintenanceRecord::query()->lockForUpdate()->findOrFail($maintenanceRecord->id);
            abort_unless(
                in_array($record->status, ['approved', 'requested', 'in_progress', 'awaiting_receipt'], true),
                422,
                'Only active maintenance tasks can be completed.',
            );
            $asset = Asset::query()->lockForUpdate()->findOrFail($record->asset_id);
            abort_if($asset->status === 'disposed', 422, 'This asset has been disposed.');

            $previousAssetStatus = $asset->status;
            $previousCondition = $asset->condition;
            $finalCondition = $validated['final_condition'];
            $outcome = in_array($finalCondition, Asset::ASSIGNABLE_CONDITIONS, true) ? 'repaired' : 'not_repairable';
            $hasActiveAssignment = $asset->current_employee_id !== null
                || AssetAssignment::query()->where('asset_id', $asset->id)->whereNull('closed_at')->exists();

            $targetStatus = ($outcome === 'not_repairable' || ! $hasActiveAssignment)
                ? 'available'
                : $validated['asset_status'];

            $assetUpdates = [
                'status' => $targetStatus,
                'condition' => $finalCondition,
                'updated_by' => $request->user()->id,
            ];

            if ($targetStatus === 'available') {
                AssetAssignment::query()
                    ->where('asset_id', $asset->id)
                    ->whereNull('closed_at')
                    ->update(['closed_at' => now()]);
                $assetUpdates['current_employee_id'] = null;
            }

            $asset->update($assetUpdates);

            if ($previousAssetStatus !== $asset->status || $previousCondition !== $asset->condition) {
                AssetStatusHistory::query()->create([
                    'asset_id' => $asset->id,
                    'changed_by_user_id' => $request->user()->id,
                    'old_status' => $previousAssetStatus,
                    'new_status' => $asset->status,
                    'old_condition' => $previousCondition,
                    'new_condition' => $asset->condition,
                    'changed_at' => now(),
                    'remarks' => $validated['handover_remarks'] ?? "Maintenance #{$record->id} completed; status set to {$asset->status} ({$asset->condition}).",
                ]);
            }

            $previousStatus = $record->status;
            $record->update([
                'status' => 'completed',
                'outcome' => $outcome,
                'final_condition' => $finalCondition,
                'cost' => $validated['cost'] ?? $record->cost,
                'repair_description' => $validated['repair_description'] ?? $record->repair_description,
                'handover_remarks' => $validated['handover_remarks'] ?? null,
                'completed_at' => now(),
                'received_by_user_id' => $request->user()->id,
                'received_at' => now(),
            ]);

            $this->recordMaintenanceHistory(
                $record,
                'maintenance_completed',
                $previousStatus,
                'completed',
                $request->user(),
                $validated['handover_remarks'] ?? $validated['repair_description'] ?? "Status restored to {$asset->status} ({$asset->condition}).",
            );

            AssetActivity::query()->create([
                'asset_id' => $asset->id,
                'user_id' => $request->user()->id,
                'action_type' => 'maintenance_completed',
                'previous_status' => $previousAssetStatus,
                'new_status' => $asset->status,
                'previous_condition' => $previousCondition,
                'new_condition' => $asset->condition,
                'description' => "Maintenance #{$record->id} completed for {$asset->asset_code}; asset is now {$asset->status} ({$asset->condition}).",
                'details' => ['maintenance_record_id' => $record->id, 'outcome' => $outcome],
                'occurred_at' => now(),
            ]);

            return $record->load(['asset', 'createdBy']);
        });

        $summary = $record->outcome === 'repaired'
            ? "Maintenance for {$record->asset?->name} ({$record->asset?->asset_code}) is complete. The asset is ready to use again (Status: {$record->asset?->status}, Condition: {$record->asset?->condition})."
            : "Maintenance for {$record->asset?->name} ({$record->asset?->asset_code}) is closed. The asset could not be repaired and remains Damaged.";

        $record->createdBy?->notify(new AssetOperationNotification(
            kind: 'maintenance_completed',
            title: 'Asset maintenance completed',
            message: $summary,
            url: route('operations.my-maintenance'),
            details: [
                'maintenance_record_id' => $record->id,
                'request_id' => $record->id,
                'asset_id' => $record->asset_id,
            ],
        ));

        return to_route('operations.maintenance')
            ->with('status', 'Maintenance completed and asset status updated.');
    }

    public function update(Request $request, MaintenanceRecord $maintenanceRecord): RedirectResponse
    {
        abort_unless($request->user()->role?->slug === User::ROLE_IT_TECHNICIAN, 403, 'Only IT staff can update repair progress.');
        abort_unless($maintenanceRecord->assigned_to_user_id === $request->user()->id, 403);

        $validated = $request->validate([
            'status' => ['required', Rule::in(['in_progress', 'awaiting_receipt'])],
            'cost' => ['nullable', 'numeric', 'min:0'],
            'outcome' => ['required_if:status,awaiting_receipt', Rule::in(array_keys(MaintenanceRecord::OUTCOMES))],
            'condition' => ['required_if:status,awaiting_receipt', Rule::in(['good', 'fair', 'damaged'])],
            'repair_description' => ['required_if:status,awaiting_receipt', 'nullable', 'string', 'min:3', 'max:'.\App\Support\TextLimits::NOTE_MAX],
            'technical_notes' => ['required', 'string', 'min:3', 'max:'.\App\Support\TextLimits::NOTE_MAX],
            'replaced_parts' => ['nullable', 'string', 'max:2000'],
        ], ['outcome.required_if' => 'Choose whether the asset was repaired or cannot be repaired.']);

        DB::transaction(function () use ($validated, $maintenanceRecord, $request): void {
            $record = MaintenanceRecord::query()->lockForUpdate()->findOrFail($maintenanceRecord->id);
            abort_unless($record->assigned_to_user_id === $request->user()->id, 403);
            abort_unless(in_array($record->status, ['requested', 'in_progress'], true), 422, 'Only your assigned task can be updated.');

            $asset = Asset::query()->lockForUpdate()->findOrFail($record->asset_id);
            abort_unless($asset->condition === 'under_maintenance', 422, 'The asset condition must remain Under maintenance during repair.');

            $previousStatus = $record->status;
            $outcome = $validated['status'] === 'awaiting_receipt' ? $validated['outcome'] : null;
            abort_if($outcome === 'repaired' && ($validated['condition'] ?? null) === 'damaged', 422, 'A repaired asset must have Good or Fair condition.');

            $record->update([
                'cost' => $validated['cost'] ?? $record->cost,
                'status' => $validated['status'],
                'outcome' => $outcome ?? $record->outcome,
                'repair_description' => $validated['repair_description'] ?? $record->repair_description,
                'technical_notes' => $validated['technical_notes'],
                'replaced_parts' => $validated['replaced_parts'] ?? $record->replaced_parts,
                'final_condition' => $outcome && $outcome !== 'repaired' ? 'damaged' : ($validated['condition'] ?? $record->final_condition),
                'completed_at' => $validated['status'] === 'awaiting_receipt' ? now() : $record->completed_at,
                'returned_at' => $validated['status'] === 'awaiting_receipt' ? now() : $record->returned_at,
            ]);

            $this->recordMaintenanceHistory(
                $record,
                $validated['status'] === 'awaiting_receipt' ? 'repair_completed' : 'repair_progress_updated',
                $previousStatus,
                $record->status,
                $request->user(),
                $validated['technical_notes'],
            );

            app(NotifyMaintenanceParticipants::class)->handle(
                $record,
                'Maintenance progress updated',
                "Maintenance #{$record->id} for {$asset->asset_code} updated: {$record->statusLabel()}.",
            );
        });

        return to_route('operations.maintenance.show', $maintenanceRecord)
            ->with('status', 'Repair progress updated.');
    }
}
