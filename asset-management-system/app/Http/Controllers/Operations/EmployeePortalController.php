<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetRequest;
use App\Models\Category;
use App\Models\ConsumableTransaction;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\View\View;

class EmployeePortalController extends Controller
{
    public function dashboard(Request $request): View
    {
        $employeeId = Employee::createForUser($request->user())->id;
        $consumableByItem = ConsumableTransaction::query()
            ->with('item.masterItem')
            ->select('consumable_item_id')
            ->selectRaw('COUNT(*) as handout_count, SUM(-quantity_change) as received_quantity')
            ->where('type', 'out')->where('recipient_employee_id', $employeeId)
            ->groupBy('consumable_item_id')->get()
            ->sortBy(fn (ConsumableTransaction $row) => mb_strtolower($row->item?->name ?? ''))
            ->values();
        $assets = Asset::query()
            ->with(['category', 'location'])
            ->with(['maintenanceRecords' => fn (HasMany $query) => $query->open()->latest('reported_at')])
            ->where('current_employee_id', $employeeId ?? 0)
            ->orderBy('asset_code')
            ->get();

        return view('employee.dashboard', [
            'assignedAssets' => $assets,
            'consumableByItem' => $consumableByItem,
            'consumableHandoutCount' => $consumableByItem->sum('handout_count'),
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
            'pendingRequestCount' => AssetRequest::query()
                ->where('requester_user_id', $request->user()->id)
                ->where('status', 'pending')->count(),
            'approvedRequestCount' => AssetRequest::query()
                ->where('requester_user_id', $request->user()->id)
                ->whereIn('status', ['approved', 'fulfilled'])->count(),
            'unreadNotificationCount' => $request->user()->unreadNotifications()->count(),
        ]);
    }

    public function assets(Request $request): View
    {
        $employeeId = Employee::createForUser($request->user())->id;
        $assets = Asset::query()
            ->with(['category', 'location'])
            ->with(['maintenanceRecords' => fn (HasMany $query) => $query->open()->latest('reported_at')])
            ->with(['assignments' => fn (HasMany $query) => $query
                ->where('employee_id', $employeeId ?? 0)
                ->whereNull('closed_at')
                ->latest('assigned_at')])
            ->where('current_employee_id', $employeeId ?? 0)
            ->orderBy('asset_code')
            ->get();

        return view('employee.assets', [
            'assignedAssets' => $assets,
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
        ]);
    }
}
