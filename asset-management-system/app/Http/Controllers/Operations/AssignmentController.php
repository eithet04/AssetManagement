<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\InteractsWithAssetOperations;
use App\Http\Requests\Operations\StoreAssignmentRequest;
use App\Http\Requests\Operations\StoreReturnRequest;
use App\Http\Requests\Operations\StoreTransferRequest;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\User;
use App\Services\Operations\AssignmentService;
use App\Services\Operations\ReturnService;
use App\Services\Operations\TransferService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AssignmentController extends Controller
{
    use InteractsWithAssetOperations;

    public function __construct(
        private readonly AssignmentService $assignments,
        private readonly ReturnService $returns,
        private readonly TransferService $transfers,
    ) {}

    public function availableAssetsJson(Request $request): JsonResponse
    {
        $this->authorizeMutation($request->user(), 'assignments');
        $validated = $request->validate([
            'category_id' => ['required', 'integer', 'exists:items,id'],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $search = trim((string) ($validated['q'] ?? ''));
        $query = $this->availableAssets($request->user())
            ->where('category_id', (int) $validated['category_id'])
            ->when($search !== '', function (Builder $builder) use ($search): void {
                $like = '%'.mb_strtolower($search).'%';
                $builder->where(function (Builder $match) use ($like): void {
                    $match->whereRaw('LOWER(asset_code) LIKE ?', [$like])
                        ->orWhereRaw("LOWER(COALESCE(serial_number, '')) LIKE ?", [$like])
                        ->orWhereHas('catalogItem', fn (Builder $item) => $item
                            ->whereRaw('LOWER(name) LIKE ?', [$like])
                            ->orWhereRaw("LOWER(COALESCE(model, '')) LIKE ?", [$like]));
                });
            });

        $paginator = $query->paginate(5);

        return response()->json([
            'data' => $paginator->getCollection()->map(fn (Asset $asset) => [
                'id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'name' => $asset->name,
                'serial_number' => $asset->serial_number,
            ])->values()->all(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'total' => $paginator->total(),
            'from' => $paginator->firstItem() ?? 0,
            'to' => $paginator->lastItem() ?? 0,
            'has_prev' => $paginator->currentPage() > 1,
            'has_more' => $paginator->hasMorePages(),
        ]);
    }

    public function storeAssignment(StoreAssignmentRequest $request): RedirectResponse
    {
        $departmentScopeId = $this->isManager($request->user()) ? $this->departmentId($request->user()) : null;
        $count = $this->assignments->assign($request->validated(), $request->user(), $departmentScopeId);

        return $this->redirectAfter(
            $request,
            'operations.assignments',
            $count === 1 ? 'Asset assigned successfully.' : "{$count} assets assigned successfully.",
        );
    }

    public function storeReturn(StoreReturnRequest $request, AssetAssignment $assignment): RedirectResponse
    {
        $result = $this->returns->record($assignment, $request->validated(), $request->user());

        return $this->redirectAfter(
            $request,
            $request->user()->role?->slug === User::ROLE_EMPLOYEE ? 'employee.dashboard' : 'operations.returns',
            $result['sent_for_repair']
                ? 'Asset return recorded and a maintenance request was sent for review. The asset shows Damaged.'
                : 'Asset return recorded.',
        );
    }

    public function storeReturnForAsset(StoreReturnRequest $request): RedirectResponse
    {
        $validated = $request->validate(['asset_id' => ['required', 'integer', 'exists:assets,id']]);
        $assignment = AssetAssignment::query()->where('asset_id', $validated['asset_id'])->whereNull('closed_at')->first();
        abort_unless($assignment, 422, 'This asset is not assigned to anyone, so there is nothing to return.');

        return $this->storeReturn($request, $assignment);
    }

    public function storeEmployeeReturn(StoreReturnRequest $request): RedirectResponse
    {
        $validated = $request->validate(['assignment_id' => ['required', 'integer', 'exists:asset_assignments,id']]);
        $assignment = AssetAssignment::query()->findOrFail($validated['assignment_id']);

        return $this->storeReturn($request, $assignment);
    }

    public function storeTransfer(StoreTransferRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        if (empty($validated['to_employee_id']) && empty($validated['to_location_id'])) {
            return back()->withErrors(['to_employee_id' => 'Select a new holder or a new location.'])->withInput();
        }

        $employeeTransfer = $request->routeIs('employee.transfers.store');
        $departmentScopeId = $this->isManager($request->user()) ? $this->departmentId($request->user()) : null;
        $this->transfers->transfer($validated, $request->user(), $employeeTransfer, $departmentScopeId);

        return $this->redirectAfter(
            $request,
            $employeeTransfer ? 'employee.assets' : 'operations.transfers',
            'Asset transferred successfully.',
        );
    }
}
