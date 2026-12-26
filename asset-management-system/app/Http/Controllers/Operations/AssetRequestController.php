<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\InteractsWithAssetOperations;
use App\Http\Requests\Operations\ReviewAssetRequestForm;
use App\Http\Requests\Operations\StoreAssetRequestForm;
use App\Http\Requests\Operations\UpdateOwnAssetRequestForm;
use App\Models\Asset;
use App\Models\AssetRequest;
use App\Models\Category;
use App\Models\User;
use App\Services\Operations\AssetRequestService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AssetRequestController extends Controller
{
    use InteractsWithAssetOperations;

    public function __construct(private readonly AssetRequestService $requests) {}

    public function myRequests(Request $request): View
    {
        $this->authorizeSection($request->user(), 'my-requests');

        return view('operations.index', [
            'section' => 'my-requests',
            'pageTitle' => 'My requests',
            'reportType' => 'assets',
            'maintenanceStatus' => null,
            'requests' => AssetRequest::query()->with(['category', 'department', 'reviewedBy', 'fulfilledAsset', 'cancelledBy'])
                ->where('requester_user_id', $request->user()->id)->latest()->paginate(20),
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
        ]);
    }

    public function store(StoreAssetRequestForm $request): RedirectResponse
    {
        $this->requests->submit($request->validated(), $request->user());

        return to_route($request->user()->role?->slug === User::ROLE_EMPLOYEE ? 'employee.requests' : 'operations.my-requests')
            ->with('status', 'Your asset request has been submitted for approval.');
    }

    public function show(Request $request, AssetRequest $assetRequest): View
    {
        $user = $request->user();
        $isRequester = $assetRequest->requester_user_id === $user->id;
        $isSameDepartmentManager = $user->isDepartmentScoped()
            && $user->employee?->department_id !== null
            && $assetRequest->department_id !== null
            && $assetRequest->department_id === $user->employee->department_id;

        if ($user->isOwnScoped()) {
            $canManage = false;
            abort_unless($isRequester, 403);
        } elseif ($user->isDepartmentScoped()) {
            $canManage = $user->hasPermission('requests.review') && $isSameDepartmentManager;
            abort_unless($isRequester || $isSameDepartmentManager, 403);
        } else {
            $canManage = $user->hasPermission('requests.review');
            abort_unless($canManage || $isRequester, 403);
        }

        $assetRequest->load([
            'requester.role', 'requester.employee.department', 'requester.employee.jobTitle', 'category', 'department', 'reviewedBy',
            'fulfilledAsset.category', 'cancelledBy', 'history.performedBy', 'history.asset',
        ]);
        $requesterEmployee = $assetRequest->requester?->employee;
        $assignedAssets = $requesterEmployee
            ? $requesterEmployee->assets()->with(['category', 'currentAssignment'])->where('status', 'assigned')->orderBy('asset_code')->get()
            : collect();
        $availableAssets = Asset::query()->with(['category', 'location'])
            ->assignable()
            ->whereNull('current_employee_id')
            ->when($assetRequest->category_id, fn (Builder $query, int $categoryId) => $query->where('category_id', $categoryId))
            ->orderBy('asset_code')->get();

        return view('operations.request-details', [
            'assetRequest' => $assetRequest,
            'assignedAssets' => $assignedAssets,
            'availableAssets' => $availableAssets,
            'canManage' => $canManage,
            'requesterRole' => $assetRequest->requester?->role?->slug,
        ]);
    }

    public function updateOwn(UpdateOwnAssetRequestForm $request, AssetRequest $assetRequest): RedirectResponse
    {
        $this->requests->updateOwn($assetRequest, $request->validated(), $request->user());

        return to_route($request->user()->role?->slug === User::ROLE_EMPLOYEE ? 'employee.requests' : 'operations.my-requests')
            ->with('status', 'Asset request updated.');
    }

    public function review(ReviewAssetRequestForm $request, AssetRequest $assetRequest): RedirectResponse
    {
        $validated = $request->validated();
        $this->requests->review($assetRequest, $validated, $request->user());

        return to_route('operations.requests')->with('status', $validated['decision'] === 'approve'
            ? 'Request approved and asset assigned.'
            : 'Request cancelled with a recorded reason.');
    }

    public function fulfill(Request $request, AssetRequest $assetRequest): RedirectResponse
    {
        abort_unless(in_array($request->user()->role?->slug, [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER], true), 403);
        $validated = $request->validate(['asset_id' => ['required', 'exists:assets,id']]);
        $this->requests->fulfill($assetRequest, (int) $validated['asset_id'], $request->user());

        return to_route('operations.requests')->with('status', 'Approved request fulfilled with the selected asset.');
    }
}
