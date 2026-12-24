<?php

namespace App\Http\Controllers\Maintenance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Maintenance\CompleteMaintenanceRequest;
use App\Http\Requests\Maintenance\UpdateMaintenanceProgressRequest;
use App\Models\MaintenanceRecord;
use App\Services\Maintenance\MaintenanceWorkflowService;
use Illuminate\Http\RedirectResponse;

class MaintenanceCompletionController extends Controller
{
    public function __construct(private readonly MaintenanceWorkflowService $maintenance) {}

    public function complete(CompleteMaintenanceRequest $request, MaintenanceRecord $maintenanceRecord): RedirectResponse
    {
        $this->maintenance->complete($maintenanceRecord, $request->validated(), $request->user());

        return to_route('operations.maintenance')
            ->with('status', 'Maintenance completed and asset status updated.');
    }

    public function update(UpdateMaintenanceProgressRequest $request, MaintenanceRecord $maintenanceRecord): RedirectResponse
    {
        $this->maintenance->updateProgress($maintenanceRecord, $request->validated(), $request->user());

        return to_route('operations.maintenance.show', $maintenanceRecord)
            ->with('status', 'Repair progress updated.');
    }
}
