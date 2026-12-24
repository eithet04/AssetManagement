<?php

namespace App\Services\Assets;

use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetStatusHistory;
use App\Models\User;
use App\Notifications\AssetOperationNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Notification;

/**
 * Shared service for recording asset status history, activity ledger entries,
 * checking downstream transaction ordering, and notifying role recipients.
 */
class AssetHistoryService
{
    public function recordStatusChange(
        Asset $asset,
        User $actor,
        string $oldStatus,
        string $newStatus,
        string $oldCondition,
        string $newCondition,
        ?string $remarks = null,
        mixed $occurredAt = null,
    ): void {
        if ($oldStatus === $newStatus && $oldCondition === $newCondition) {
            return;
        }

        AssetStatusHistory::query()->create([
            'asset_id' => $asset->id,
            'changed_by_user_id' => $actor->id,
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'old_condition' => $oldCondition,
            'new_condition' => $newCondition,
            'changed_at' => $occurredAt ?? now(),
            'remarks' => $remarks,
        ]);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public function recordActivity(
        Asset $asset,
        User $actor,
        string $action,
        string $description,
        array $details = [],
        mixed $occurredAt = null,
    ): void {
        AssetActivity::query()->create([
            'asset_id' => $asset->id,
            'user_id' => $actor->id,
            'action_type' => $action,
            'description' => $description,
            'details' => $details ?: null,
            'occurred_at' => $occurredAt ?? now(),
        ]);
    }

    public function hasLaterAssetActivity(int $assetId, mixed $at, string $ignoreType, int $ignoreId): bool
    {
        return AssetActivity::query()
            ->where('asset_id', $assetId)
            ->where('occurred_at', '>', $at)
            ->whereNot(fn (Builder $query) => $query->where('reference_type', $ignoreType)->where('reference_id', $ignoreId))
            ->exists();
    }

    public function hasLaterStatusHistory(int $assetId, mixed $at): bool
    {
        return AssetStatusHistory::query()
            ->where('asset_id', $assetId)
            ->where('changed_at', '>', $at)
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  list<string>  $roles
     */
    public function notifyRoleUsers(
        string $kind,
        string $title,
        string $message,
        string $url,
        array $details = [],
        array $roles = [User::ROLE_ADMIN, User::ROLE_MANAGER, User::ROLE_ASSET_CONTROLLER],
        ?int $departmentId = null,
    ): void {
        $recipients = User::query()
            ->where('is_active', true)
            ->whereHas('role', fn (Builder $query) => $query->whereIn('slug', $roles))
            ->when($departmentId !== null && in_array(User::ROLE_MANAGER, $roles, true), fn (Builder $query) => $query
                ->where(fn (Builder $scope) => $scope
                    ->whereHas('role', fn (Builder $role) => $role->where('slug', '!=', User::ROLE_MANAGER))
                    ->orWhereHas('employee', fn (Builder $employee) => $employee->where('department_id', $departmentId))))
            ->get();

        Notification::send($recipients, new AssetOperationNotification($kind, $title, $message, $url, $details));
    }
}
