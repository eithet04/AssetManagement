<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\MasterData\SaveLocationRequest;
use App\Models\Location;
use App\Services\Admin\MasterDataService;
use App\Support\RecordDeletionGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LocationController extends Controller
{
    public function __construct(private readonly MasterDataService $masterData) {}

    public function index(): View
    {
        return view('admin.management', [
            'section' => 'locations',
            'pageTitle' => 'Locations',
            'locations' => Location::query()
                ->withCount(['assets', 'employees', 'assetAssignments', 'storedConsumables', 'children'])
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function store(SaveLocationRequest $request): RedirectResponse
    {
        Location::query()->create($request->validated());

        return to_route('admin.locations')->with('status', 'Location created.');
    }

    public function update(SaveLocationRequest $request, Location $location): RedirectResponse
    {
        $validated = $request->validated();

        DB::transaction(function () use ($location, $validated): void {
            $location = Location::query()->lockForUpdate()->findOrFail($location->id);
            $departmentChanged = array_key_exists('department_id', $validated)
                && (int) ($validated['department_id'] ?? 0) !== (int) $location->department_id;
            $deactivating = $location->is_active && ! (bool) $validated['is_active'];

            if ($deactivating) {
                $this->masterData->assertCanDeactivate(RecordDeletionGuard::locationBlockingReason($location));
            }
            if ($departmentChanged && ($reason = $this->departmentChangeBlockingIssue($location))) {
                throw ValidationException::withMessages(['department_id' => $reason]);
            }

            $location->update($validated);
        });

        return to_route('admin.locations')->with('status', 'Location updated.');
    }

    public function destroy(Location $location): RedirectResponse
    {
        DB::transaction(function () use ($location): void {
            $location = Location::query()->lockForUpdate()->findOrFail($location->id);
            $this->masterData->assertCanDeactivate(RecordDeletionGuard::locationBlockingReason($location));
            $location->update(['is_active' => false]);
        });

        return to_route('admin.locations')->with('status', 'Location deleted from active use.');
    }

    private function departmentChangeBlockingIssue(Location $location): ?string
    {
        if ($location->assets()->where('status', 'assigned')->exists()) {
            return 'Move or return the assigned assets before changing this location\'s department.';
        }
        if ($location->assetAssignments()->whereNull('closed_at')->exists()) {
            return 'Close or transfer the active location assignments first.';
        }
        if ($location->employees()->where('employment_status', 'active')->whereNull('department_id')->exists()) {
            return 'Assign a department to employees linked to this location first.';
        }
        if ($location->storedConsumables()->exists()) {
            return 'Move the consumable stock to another location first.';
        }
        if ($location->children()->where('is_active', true)->exists()) {
            return 'Move or deactivate the child locations first.';
        }

        return null;
    }
}
