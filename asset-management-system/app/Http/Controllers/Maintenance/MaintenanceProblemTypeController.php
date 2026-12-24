<?php

namespace App\Http\Controllers\Maintenance;

use App\Http\Controllers\Controller;
use App\Http\Requests\MasterData\SaveCatalogEntryRequest;
use App\Models\MaintenanceProblemType;
use App\Models\User;
use App\Services\Admin\MasterDataService;
use App\Support\RecordDeletionGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Manages industry-agnostic maintenance problem types (e.g. Hardware, Calibration, Electrical).
 */
class MaintenanceProblemTypeController extends Controller
{
    public function __construct(private readonly MasterDataService $masterData) {}

    public function index(Request $request): View
    {
        abort_unless($request->user()->hasPermission('assets.manage'), 403);
        $search = trim((string) $request->query('q', ''));
        $status = $request->query('status', 'all');
        abort_unless(in_array($status, ['all', 'active', 'inactive'], true), 404);

        return view('operations.problem-types', [
            'problemTypes' => MaintenanceProblemType::query()
                ->withCount('maintenanceRecords')
                ->when($search !== '', fn ($q) => $q->where('normalized_name', 'like', '%'.MaintenanceProblemType::normalize($search).'%'))
                ->when($status !== 'all', fn ($q) => $q->where('is_active', $status === 'active'))
                ->orderBy('name')
                ->paginate(20)
                ->withQueryString(),
            'search' => $search,
            'status' => $status,
        ]);
    }

    public function store(SaveCatalogEntryRequest $request): RedirectResponse
    {
        $data = $request->validated();
        [$name, $normalized] = $this->masterData->ensureUniqueNormalizedName(
            MaintenanceProblemType::class,
            $data['name'],
            'Enter a problem type name.',
            'This problem type already exists.',
        );

        MaintenanceProblemType::query()->create([
            'name' => $name,
            'normalized_name' => $normalized,
            'code' => $this->masterData->uniqueCode(MaintenanceProblemType::class, $name, 'problem_type'),
            'description' => filled($data['description'] ?? null) ? trim((string) $data['description']) : null,
            'is_active' => (bool) $data['is_active'],
        ]);

        return to_route('operations.problem-types')->with('status', 'Problem type created.');
    }

    public function update(SaveCatalogEntryRequest $request, MaintenanceProblemType $problemType): RedirectResponse
    {
        abort_unless($request->user()->role?->slug === User::ROLE_ADMIN, 403);
        $data = $request->validated();
        [$name, $normalized] = $this->masterData->ensureUniqueNormalizedName(
            MaintenanceProblemType::class,
            $data['name'],
            'Enter a problem type name.',
            'This problem type already exists.',
            $problemType->id,
        );

        if ($problemType->is_active && ! (bool) $data['is_active']) {
            $this->masterData->assertCanDeactivate(RecordDeletionGuard::problemTypeBlockingReason($problemType));
        }

        $problemType->update([
            'name' => $name,
            'normalized_name' => $normalized,
            'description' => filled($data['description'] ?? null) ? trim((string) $data['description']) : null,
            'is_active' => (bool) $data['is_active'],
        ]);

        return to_route('operations.problem-types')->with('status', 'Problem type updated.');
    }

    public function toggle(Request $request, MaintenanceProblemType $problemType): RedirectResponse
    {
        abort_unless($request->user()->role?->slug === User::ROLE_ADMIN, 403);
        if ($problemType->is_active) {
            $this->masterData->assertCanDeactivate(RecordDeletionGuard::problemTypeBlockingReason($problemType));
        }
        $problemType->update(['is_active' => ! $problemType->is_active]);

        return to_route('operations.problem-types')->with(
            'status',
            $problemType->is_active ? 'Problem type activated.' : 'Problem type deactivated.',
        );
    }
}
