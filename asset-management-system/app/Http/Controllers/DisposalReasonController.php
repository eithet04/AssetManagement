<?php

namespace App\Http\Controllers;

use App\Http\Requests\MasterData\SaveCatalogEntryRequest;
use App\Models\DisposalReason;
use App\Models\User;
use App\Services\Admin\MasterDataService;
use App\Support\RecordDeletionGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DisposalReasonController extends Controller
{
    public function __construct(private readonly MasterDataService $masterData) {}

    public function index(Request $request): View
    {
        abort_unless($request->user()->hasPermission('assets.manage'), 403);
        $search = trim((string) $request->query('q', ''));
        $status = $request->query('status', 'all');
        abort_unless(in_array($status, ['all', 'active', 'inactive'], true), 404);

        return view('operations.disposal-reasons', [
            'reasons' => DisposalReason::query()
                ->withCount('disposals')
                ->when($search !== '', fn ($q) => $q->where('normalized_name', 'like', '%'.DisposalReason::normalize($search).'%'))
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
        [$data['name'], $data['normalized_name']] = $this->masterData->ensureUniqueNormalizedName(
            DisposalReason::class,
            $data['name'],
            'Enter a disposal reason name.',
            'This disposal reason already exists.',
        );
        $data['code'] = $this->masterData->uniqueCode(DisposalReason::class, $data['name'], 'disposal_reason');
        DisposalReason::query()->create($data);

        return to_route('operations.disposal-reasons')->with('status', 'Disposal reason created.');
    }

    public function update(SaveCatalogEntryRequest $request, DisposalReason $disposalReason): RedirectResponse
    {
        abort_unless($request->user()->role?->slug === User::ROLE_ADMIN, 403);
        $data = $request->validated();
        [$data['name'], $data['normalized_name']] = $this->masterData->ensureUniqueNormalizedName(
            DisposalReason::class,
            $data['name'],
            'Enter a disposal reason name.',
            'This disposal reason already exists.',
            $disposalReason->id,
        );

        if ($disposalReason->is_active && ! (bool) $data['is_active']) {
            $this->masterData->assertCanDeactivate(RecordDeletionGuard::disposalReasonBlockingReason($disposalReason));
        }
        $disposalReason->update($data);

        return to_route('operations.disposal-reasons')->with('status', 'Disposal reason updated.');
    }

    public function toggle(Request $request, DisposalReason $disposalReason): RedirectResponse
    {
        abort_unless($request->user()->role?->slug === User::ROLE_ADMIN, 403);
        if ($disposalReason->is_active) {
            $this->masterData->assertCanDeactivate(RecordDeletionGuard::disposalReasonBlockingReason($disposalReason));
        }
        $disposalReason->update(['is_active' => ! $disposalReason->is_active]);

        return to_route('operations.disposal-reasons')->with(
            'status',
            $disposalReason->is_active ? 'Disposal reason activated.' : 'Disposal reason deactivated.',
        );
    }
}
