<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Location;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LocationController extends Controller
{
    public function index(): View
    {
        return view('admin.management', [
            'section' => 'locations',
            'pageTitle' => 'Locations',
            'locations' => Location::query()->withCount('assets')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'department_id' => ['nullable', Rule::exists('departments', 'id')],
        ]);

        Location::query()->create($validated);

        return to_route('admin.locations')->with('status', 'Location created.');
    }

    public function update(Request $request, Location $location): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'department_id' => [
                'nullable',
                Rule::exists('departments', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)
                    ->orWhere('id', $location->department_id ?? 0)),
            ],
            'is_active' => ['required', 'boolean'],
        ]);

        DB::transaction(function () use ($location, $validated): void {
            $location = Location::query()->lockForUpdate()->findOrFail($location->id);
            $departmentChanged = array_key_exists('department_id', $validated)
                && (int) ($validated['department_id'] ?? 0) !== (int) $location->department_id;
            $deactivating = $location->is_active && ! (bool) $validated['is_active'];

            if (($departmentChanged || $deactivating) && ($reason = $this->blockingUseIssue($location))) {
                throw ValidationException::withMessages([$deactivating ? 'is_active' : 'department_id' => $reason]);
            }

            if ($deactivating) {
                $location->employees()->update(['location_id' => null]);
            }

            $location->update($validated);
        });

        return to_route('admin.locations')->with('status', 'Location updated.');
    }

    public function destroy(Location $location): RedirectResponse
    {
        DB::transaction(function () use ($location): void {
            $location = Location::query()->lockForUpdate()->findOrFail($location->id);
            if ($location->is_active && ($reason = $this->blockingUseIssue($location))) {
                throw ValidationException::withMessages(['is_active' => $reason]);
            }

            $location->employees()->update(['location_id' => null]);
            $location->update(['is_active' => false]);
        });

        return to_route('admin.locations')
            ->with('status', 'Location deleted from active use. Existing asset records were retained.');
    }

    private function blockingUseIssue(Location $location): ?string
    {
        if ($location->assets()->where('status', 'assigned')->exists()) {
            return 'Move or return the assigned assets before deactivating this location or changing its department.';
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
