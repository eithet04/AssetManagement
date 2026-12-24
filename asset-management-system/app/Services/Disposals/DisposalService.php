<?php

namespace App\Services\Disposals;

use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetAssignment;
use App\Models\AssetDisposal;
use App\Models\AssetStatusHistory;
use App\Models\DisposalMethod;
use App\Models\DisposalReason;
use App\Models\MaintenanceRecord;
use App\Models\User;
use App\Services\Assets\AssetHistoryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Business logic for recording, updating, and reversing asset disposals.
 */
class DisposalService
{
    public function __construct(private readonly AssetHistoryService $history) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function record(array $validated, User $actor): AssetDisposal
    {
        $disposalMethod = $this->resolveMethod(
            isset($validated['disposal_method_id']) ? (int) $validated['disposal_method_id'] : null,
            $validated['method'] ?? null,
        );
        $disposalReason = $this->resolveReason(
            isset($validated['disposal_reason_id']) ? (int) $validated['disposal_reason_id'] : null,
            $validated['reason'] ?? null,
        );
        $reasonText = $disposalReason?->name ?? trim((string) ($validated['reason'] ?? ''));
        $remarks = filled($validated['remarks'] ?? null) ? trim((string) $validated['remarks']) : null;
        $statusRemarks = collect([$reasonText, $remarks])->filter()->implode(' — ');

        return DB::transaction(function () use ($validated, $actor, $disposalMethod, $disposalReason, $reasonText, $remarks, $statusRemarks): AssetDisposal {
            $asset = Asset::query()->lockForUpdate()->findOrFail($validated['asset_id']);
            abort_unless($asset->status === 'available' && $asset->condition !== 'under_maintenance', 422,
                'Only available assets can be disposed of.');
            abort_if($asset->current_employee_id !== null || AssetAssignment::query()->where('asset_id', $asset->id)
                ->whereNull('closed_at')->exists(), 422, 'Return the asset and close its active assignment before disposal.');
            abort_if(MaintenanceRecord::query()->where('asset_id', $asset->id)->open()->exists(), 422,
                'Complete maintenance before disposal.');

            $disposal = AssetDisposal::query()->where('asset_id', $asset->id)->where('status', 'pending')
                ->lockForUpdate()->first();
            $details = [
                'asset_id' => $asset->id,
                'requested_by_user_id' => $actor->id,
                'performed_by_user_id' => $actor->id,
                'reason' => $reasonText,
                'disposal_reason_id' => $disposalReason?->id,
                'remarks' => $remarks,
                'method' => $disposalMethod->code,
                'disposal_method_id' => $disposalMethod->id,
                'status' => 'completed',
                'disposed_at' => $validated['disposed_at'],
            ];

            if ($disposal) {
                unset($details['requested_by_user_id']);
                $disposal->update($details);
            } else {
                $disposal = AssetDisposal::query()->create($details);
            }

            $asset->update(['status' => 'disposed', 'location_id' => null, 'updated_by' => $actor->id]);

            $this->history->recordStatusChange(
                $asset,
                $actor,
                'available',
                'disposed',
                $asset->condition,
                $asset->condition,
                $statusRemarks,
                $validated['disposed_at'],
            );
            $this->history->recordActivity($asset, $actor, 'disposed', "{$asset->asset_code} was disposed of.", array_filter([
                'disposal_id' => $disposal->id,
                'previous_status' => 'available',
                'status' => 'disposed',
                'previous_condition' => $asset->condition,
                'condition' => $asset->condition,
                'reason' => $reasonText,
                'disposal_reason_id' => $disposalReason?->id,
                'remarks' => $remarks,
                'method' => $disposalMethod->name,
                'disposal_method_id' => $disposalMethod->id,
            ], fn ($value) => $value !== null), $validated['disposed_at']);

            return $disposal;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function update(AssetDisposal $disposal, array $validated): void
    {
        abort_if(
            $this->history->hasLaterAssetActivity($disposal->asset_id, $disposal->disposed_at, 'asset_disposals', $disposal->id)
            || $this->history->hasLaterStatusHistory($disposal->asset_id, $disposal->disposed_at),
            422,
            'This disposal has later transactions. Edit the later transaction first.',
        );

        $disposalMethod = $this->resolveMethod(
            isset($validated['disposal_method_id']) ? (int) $validated['disposal_method_id'] : null,
            $validated['method'] ?? null,
            $disposal->disposal_method_id,
        );
        $disposalReason = $this->resolveReason(
            isset($validated['disposal_reason_id']) ? (int) $validated['disposal_reason_id'] : null,
            $validated['reason'] ?? null,
            $disposal->disposal_reason_id,
        );
        $reasonText = $disposalReason?->name ?? trim((string) ($validated['reason'] ?? ''));
        $remarks = filled($validated['remarks'] ?? null) ? trim((string) $validated['remarks']) : null;
        $statusRemarks = collect([$reasonText, $remarks])->filter()->implode(' — ');

        DB::transaction(function () use ($disposal, $validated, $disposalMethod, $disposalReason, $reasonText, $remarks, $statusRemarks): void {
            $asset = Asset::query()->lockForUpdate()->findOrFail($disposal->asset_id);
            abort_unless($asset->status === 'disposed', 422,
                'This disposal cannot be edited because the asset state changed.');

            $disposal->update([
                'reason' => $reasonText,
                'disposal_reason_id' => $disposalReason?->id,
                'remarks' => $remarks,
                'method' => $disposalMethod->code,
                'disposal_method_id' => $disposalMethod->id,
                'disposed_at' => $validated['disposed_at'],
            ]);

            AssetStatusHistory::query()->where('asset_id', $asset->id)
                ->where('new_status', 'disposed')
                ->latest('changed_at')->latest('id')
                ->first()?->update([
                    'changed_at' => $validated['disposed_at'],
                    'remarks' => $statusRemarks,
                ]);

            AssetActivity::query()->where('reference_type', 'asset_disposals')
                ->where('reference_id', $disposal->id)
                ->get()->each(function (AssetActivity $activity) use ($validated, $asset, $disposalMethod, $disposalReason, $reasonText, $remarks): void {
                    $updatedDetails = array_replace($activity->details ?? [], [
                        'reason' => $reasonText,
                        'disposal_reason_id' => $disposalReason?->id,
                        'remarks' => $remarks,
                        'method' => $disposalMethod->name,
                        'disposal_method_id' => $disposalMethod->id,
                    ]);
                    $activity->update([
                        'occurred_at' => $validated['disposed_at'],
                        'description' => "{$asset->asset_code} was disposed of.",
                        'details' => array_filter($updatedDetails, fn ($value) => $value !== null),
                    ]);
                });
        });
    }

    public function delete(AssetDisposal $disposal, User $actor): void
    {
        abort_if(
            $this->history->hasLaterAssetActivity($disposal->asset_id, $disposal->disposed_at, 'asset_disposals', $disposal->id)
            || $this->history->hasLaterStatusHistory($disposal->asset_id, $disposal->disposed_at),
            422,
            'This disposal has later transactions and cannot be deleted.',
        );

        DB::transaction(function () use ($disposal, $actor): void {
            if ($disposal->status === 'completed') {
                $asset = Asset::query()->lockForUpdate()->findOrFail($disposal->asset_id);
                abort_unless($asset->status === 'disposed', 422,
                    'This disposal cannot be deleted because the asset state changed.');
                $previousCondition = $asset->condition;
                $asset->update(['status' => 'available', 'location_id' => null, 'updated_by' => $actor->id]);
                $this->history->recordStatusChange($asset, $actor, 'disposed', 'available', $previousCondition, $previousCondition, 'Disposal transaction deleted.');
                $this->history->recordActivity($asset, $actor, 'disposal_reversed', "Disposal transaction for {$asset->asset_code} was deleted.", ['disposal_id' => $disposal->id]);
            }

            AssetStatusHistory::query()->where('asset_id', $disposal->asset_id)
                ->where('new_status', 'disposed')
                ->where('changed_at', $disposal->disposed_at)
                ->get()->each(fn (AssetStatusHistory $history) => $history->delete());

            $disposal->delete();
        });
    }

    public function resolveMethod(?int $methodId, ?string $methodCode, ?int $allowExistingId = null): DisposalMethod
    {
        if ($methodId) {
            $method = DisposalMethod::query()
                ->whereKey($methodId)
                ->where(fn (Builder $q) => $q->where('is_active', true)->when($allowExistingId, fn (Builder $sub) => $sub->orWhere('id', $allowExistingId)))
                ->first();
            if ($method) {
                return $method;
            }
            throw ValidationException::withMessages(['disposal_method_id' => 'Select an active disposal method.']);
        }

        $normalized = DisposalMethod::normalize((string) $methodCode);
        $method = DisposalMethod::query()
            ->where(fn (Builder $q) => $q->where('code', $normalized)->orWhere('normalized_name', $normalized))
            ->where(fn (Builder $q) => $q->where('is_active', true)->when($allowExistingId, fn (Builder $sub) => $sub->orWhere('id', $allowExistingId)))
            ->first();

        if (! $method) {
            throw ValidationException::withMessages(['method' => 'Select an active disposal method.']);
        }

        return $method;
    }

    public function resolveReason(?int $reasonId, ?string $reasonText, ?int $allowExistingId = null): ?DisposalReason
    {
        if ($reasonId) {
            $reason = DisposalReason::query()
                ->whereKey($reasonId)
                ->where(fn (Builder $q) => $q->where('is_active', true)->when($allowExistingId, fn (Builder $sub) => $sub->orWhere('id', $allowExistingId)))
                ->first();
            if ($reason) {
                return $reason;
            }
            throw ValidationException::withMessages(['disposal_reason_id' => 'Select an active disposal reason.']);
        }

        $normalized = DisposalReason::normalize((string) $reasonText);
        if ($normalized === '') {
            return null;
        }

        return DisposalReason::query()
            ->where(fn (Builder $q) => $q->where('code', $normalized)->orWhere('normalized_name', $normalized))
            ->where(fn (Builder $q) => $q->where('is_active', true)->when($allowExistingId, fn (Builder $sub) => $sub->orWhere('id', $allowExistingId)))
            ->first();
    }
}
