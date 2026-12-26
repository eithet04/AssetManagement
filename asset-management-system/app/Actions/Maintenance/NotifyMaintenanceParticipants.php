<?php

namespace App\Actions\Maintenance;

use App\Models\MaintenanceRecord;
use App\Models\User;
use App\Notifications\AssetOperationNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

/**
 * Notifies maintenance participants dynamically based on RBAC permissions
 * (anyone whose role grants `maintenance.manage` or `maintenance.inspect`),
 * plus the reporter and assigned technician.
 */
class NotifyMaintenanceParticipants
{
    /**
     * @param  bool  $skipReporter  the caller tells the reporter separately
     */
    public function handle(MaintenanceRecord $record, string $title, string $message, ?User $except = null, bool $skipReporter = false): void
    {
        $record->loadMissing(['asset.category', 'createdBy.role.permissions', 'assignedTo.role.permissions']);

        $permissionUsers = User::query()
            ->with('role.permissions')
            ->where('is_active', true)
            ->whereNotNull('role_id')
            ->get()
            ->filter(fn (User $user): bool => $user->hasAnyPermission(['maintenance.manage', 'maintenance.inspect']));

        /** @var Collection<int, User> $recipients */
        $recipients = collect([$skipReporter ? null : $record->createdBy, $record->assignedTo])
            ->filter()
            ->merge($permissionUsers)
            ->unique('id')
            ->reject(fn (User $user): bool => $except !== null && $user->is($except))
            ->values();

        [$canOpenMaintenance, $others] = $recipients->partition(
            fn (User $user): bool => $user->hasAnyPermission(['maintenance.view', 'maintenance.manage', 'maintenance.inspect']),
        );

        $details = [
            'maintenance_record_id' => $record->id,
            'request_id' => $record->id,
            'asset_id' => $record->asset_id,
            'assigned_it_staff_id' => $record->assigned_to_user_id,
        ];

        Notification::send($canOpenMaintenance, new AssetOperationNotification(
            kind: 'maintenance_update',
            title: $title,
            message: $message,
            url: route('operations.maintenance'),
            details: $details,
        ));
        Notification::send($others, new AssetOperationNotification(
            kind: 'maintenance_update',
            title: $title,
            message: $message,
            url: route('operations.my-maintenance'),
            details: $details,
        ));
    }
}
