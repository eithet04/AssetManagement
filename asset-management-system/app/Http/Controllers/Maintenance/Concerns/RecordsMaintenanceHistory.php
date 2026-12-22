<?php

namespace App\Http\Controllers\Maintenance\Concerns;

use App\Models\MaintenanceHistory;
use App\Models\MaintenanceRecord;
use App\Models\User;

trait RecordsMaintenanceHistory
{
    protected function recordMaintenanceHistory(
        MaintenanceRecord $record,
        string $action,
        ?string $previousStatus,
        string $newStatus,
        ?User $actor,
        ?string $remarks = null,
    ): void {
        MaintenanceHistory::query()->create([
            'maintenance_record_id' => $record->id,
            'asset_id' => $record->asset_id,
            'action' => $action,
            'previous_status' => $previousStatus,
            'new_status' => $newStatus,
            'performed_by_user_id' => $actor?->id,
            'occurred_at' => now(),
            'remarks' => $remarks,
        ]);
    }
}
