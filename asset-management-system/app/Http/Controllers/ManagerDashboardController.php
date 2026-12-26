<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Phase 4: the Manager's own overview page (it used to open Assignments).
 */
class ManagerDashboardController extends Controller
{
    public function __invoke(Request $request): View|RedirectResponse
    {
        $departmentId = $request->user()->employee?->department_id;
        $assetQuery = $departmentId
            ? Asset::query()->forDepartment((int) $departmentId)
            : Asset::query()->whereRaw('1 = 0');
        $departmentAssetIds = (clone $assetQuery)->pluck('id');

        $statusCounts = Asset::displayStatusCounts($assetQuery);
        $pendingQuery = AssetRequest::query()
            ->where('status', 'pending')
            ->when(
                $departmentId,
                fn ($query) => $query->where('department_id', (int) $departmentId),
                fn ($query) => $query->whereRaw('1 = 0'),
            );

        return view('manager.dashboard', [
            'statusCounts' => $statusCounts,
            'pendingRequestCount' => (clone $pendingQuery)->count(),
            'pendingRequests' => (clone $pendingQuery)->with(['requester', 'category', 'department'])
                ->latest()->limit(5)->get(),
            'recentActivities' => AssetActivity::query()->with(['asset', 'user'])
                ->whereIn('asset_id', $departmentAssetIds)
                ->latest('occurred_at')->limit(6)->get(),
        ]);
    }
}
