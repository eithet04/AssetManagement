<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Services\Assets\AssetLifecycleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class AssetLifecycleController extends Controller
{
    public function __construct(private readonly AssetLifecycleService $lifecycle) {}

    public function show(Request $request, Asset $asset): View
    {
        Gate::authorize('viewHistory', $asset);

        $filters = $request->validate([
            'type' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'status' => ['nullable', 'string', 'max:50'],
        ]);

        $timeline = $this->lifecycle->buildTimeline($asset, $filters, $request->url(), $request->query());

        return view('operations.asset-lifecycle', [
            ...$timeline,
            'filters' => $filters,
        ]);
    }
}
