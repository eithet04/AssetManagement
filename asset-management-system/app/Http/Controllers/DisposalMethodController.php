<?php

namespace App\Http\Controllers;

use App\Http\Requests\MasterData\SaveCatalogEntryRequest;
use App\Models\DisposalMethod;
use App\Models\User;
use App\Services\Admin\MasterDataService;
use App\Support\RecordDeletionGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DisposalMethodController extends Controller
{
    public function __construct(private readonly MasterDataService $masterData) {}

    public function index(Request $request): View
    {
        abort_unless($request->user()->hasPermission('assets.manage'), 403);
        $search = trim((string) $request->query('q', ''));
        $status = $request->query('status', 'all');
        abort_unless(in_array($status, ['all', 'active', 'inactive'], true), 404);

        return view('operations.disposal-methods', [
            'methods' => DisposalMethod::query()
                ->withCount('disposals')
                ->when($search !== '', fn ($q) => $q->where('normalized_name', 'like', '%'.DisposalMethod::normalize($search).'%'))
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
            DisposalMethod::class,
            $data['name'],
            'Enter a disposal method name.',
            'This disposal method already exists.',
        );
        $data['code'] = $this->masterData->uniqueCode(DisposalMethod::class, $data['name'], 'disposal_method');
        DisposalMethod::query()->create($data);

        return to_route('operations.disposal-methods')->with('status', 'Disposal method created.');
    }

    public function update(SaveCatalogEntryRequest $request, DisposalMethod $disposalMethod): RedirectResponse
    {
        abort_unless($request->user()->role?->slug === User::ROLE_ADMIN, 403);
        $data = $request->validated();
        [$data['name'], $data['normalized_name']] = $this->masterData->ensureUniqueNormalizedName(
            DisposalMethod::class,
            $data['name'],
            'Enter a disposal method name.',
            'This disposal method already exists.',
            $disposalMethod->id,
        );

        if ($disposalMethod->is_active && ! (bool) $data['is_active']) {
            $this->masterData->assertCanDeactivate(RecordDeletionGuard::disposalMethodBlockingReason($disposalMethod));
        }
        $disposalMethod->update($data);

        return to_route('operations.disposal-methods')->with('status', 'Disposal method updated.');
    }

    public function toggle(Request $request, DisposalMethod $disposalMethod): RedirectResponse
    {
        abort_unless($request->user()->role?->slug === User::ROLE_ADMIN, 403);
        if ($disposalMethod->is_active) {
            $this->masterData->assertCanDeactivate(RecordDeletionGuard::disposalMethodBlockingReason($disposalMethod));
        }
        $disposalMethod->update(['is_active' => ! $disposalMethod->is_active]);

        return to_route('operations.disposal-methods')->with(
            'status',
            $disposalMethod->is_active ? 'Disposal method activated.' : 'Disposal method deactivated.',
        );
    }
}
