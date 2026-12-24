<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\InteractsWithAssetOperations;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetDisposal;
use App\Models\AssetReturn;
use App\Models\AssetVerificationItem;
use App\Models\MaintenanceRecord;
use App\Models\User;
use App\Services\Disposals\DisposalService;
use App\Services\Disposals\VerificationService;
use App\Services\Operations\AssignmentService;
use App\Services\Operations\ReturnService;
use App\Services\Operations\TransferService;
use App\Services\Purchases\PurchaseService;
use App\Support\TextLimits;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Thin dispatcher for editing and soft-deleting operational transaction records.
 * All business rules and transactions are delegated to their respective domain Services.
 */
class RecordManagementController extends Controller
{
    use InteractsWithAssetOperations;

    public function __construct(
        private readonly AssignmentService $assignments,
        private readonly ReturnService $returns,
        private readonly TransferService $transfers,
        private readonly PurchaseService $purchases,
        private readonly VerificationService $verifications,
        private readonly DisposalService $disposals,
    ) {}

    public function update(Request $request, string $type, int $record): RedirectResponse
    {
        $section = $this->sectionForType($type);
        $this->authorizeMutation($request->user(), $section);
        $departmentScopeId = $this->isManager($request->user()) ? $this->departmentId($request->user()) : null;

        match ($type) {
            'assignment' => $this->updateAssignment($request, $record, $departmentScopeId),
            'return' => $this->updateReturn($request, $record, $departmentScopeId),
            'transfer' => $this->updateTransfer($request, $record),
            'purchase' => $this->purchases->updateLineItem($request, $record),
            'verification' => $this->updateVerification($request, $record),
            'disposal' => $this->updateDisposal($request, $record),
            default => abort(404),
        };

        return to_route('operations.'.$section)->with('status', 'Record updated.');
    }

    public function destroy(Request $request, string $type, string $record): RedirectResponse
    {
        $section = $this->sectionForType($type);
        $this->authorizeMutation($request->user(), $section);
        $role = $request->user()->role?->slug;

        if ($type === 'disposal') {
            $disposal = AssetDisposal::query()->findOrFail((int) $record);
            abort_unless(
                in_array($role, [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER], true)
                || ($role === User::ROLE_IT_TECHNICIAN && $disposal->requested_by_user_id === $request->user()->id && $disposal->status === 'pending'),
                403,
            );
        } elseif ($type !== 'notification') {
            abort_unless(in_array($role, [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER, User::ROLE_MANAGER], true), 403);
        }

        $departmentScopeId = $this->isManager($request->user()) ? $this->departmentId($request->user()) : null;

        match ($type) {
            'assignment' => $this->assignments->delete((int) $record, $request->user(), $departmentScopeId),
            'return' => $this->returns->delete(AssetReturn::query()->findOrFail((int) $record), $request->user(), $departmentScopeId),
            'transfer' => $this->transfers->delete((int) $record, $request->user()),
            'purchase' => $this->deletePurchase($request, (int) $record),
            'verification' => $this->verifications->delete(AssetVerificationItem::query()->with('session')->findOrFail((int) $record)),
            'disposal' => $this->disposals->delete(AssetDisposal::query()->findOrFail((int) $record), $request->user()),
            'maintenance' => $this->deleteMaintenance($request, (int) $record),
            'notification' => $request->user()->notifications()->findOrFail($record)->delete(),
            default => abort(404),
        };

        return to_route('operations.'.$section)->with('status', 'Record deleted and preserved in history.');
    }

    private function updateAssignment(Request $request, int $record, ?int $departmentScopeId): void
    {
        AssetAssignment::query()->findOrFail($record);
        $validated = $request->validate([
            'assigned_at' => ['required', 'date'],
            'remarks' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
        ]);
        $this->assignments->update($record, $validated, $request->user(), $departmentScopeId);
    }

    private function updateReturn(Request $request, int $record, ?int $departmentScopeId): void
    {
        $return = AssetReturn::query()->with('assetAssignment')->findOrFail($record);
        $minReturnDate = $return->assetAssignment->assigned_at?->toDateString();
        $validated = $request->validate([
            'returned_at' => ['required', 'date', ...($minReturnDate ? ['after_or_equal:'.$minReturnDate] : [])],
            'returned_condition' => ['required', Rule::in(['good', 'fair', 'damaged', 'under_maintenance'])],
            'return_location_id' => ['required', Rule::exists('locations', 'id')->where('is_active', true)],
            'next_status' => ['required', Rule::in(['available'])],
            'remarks' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
        ]);
        $this->returns->update($return, $validated, $request->user(), $departmentScopeId);
    }

    private function updateTransfer(Request $request, int $record): void
    {
        $transfer = AssetAssignment::query()->with('previousAssignment')->findOrFail($record);
        $minTransferDate = $transfer->previousAssignment?->assigned_at?->toDateString();
        $validated = $request->validate([
            'to_employee_id' => ['nullable', 'integer', Rule::exists('employees', 'id')->where('employment_status', 'active')],
            'to_location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')->where('is_active', true)],
            'transferred_at' => ['required', 'date', ...($minTransferDate ? ['after_or_equal:'.$minTransferDate] : [])],
            'reason' => ['required', 'string', 'max:5000'],
        ]);
        $this->transfers->update($record, $validated, $request->user());
    }

    private function updateVerification(Request $request, int $record): void
    {
        $item = AssetVerificationItem::query()->with('session')->findOrFail($record);
        $validated = $request->validate([
            'finding' => ['required', Rule::in(['verified', 'missing', 'mismatch', 'unregistered'])],
            'observed_asset_code' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
            'verified_at' => ['required', 'date'],
        ]);
        $this->verifications->update($item, $validated);
    }

    private function updateDisposal(Request $request, int $record): void
    {
        abort_unless(in_array($request->user()->role?->slug, [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER], true), 403);
        $disposal = AssetDisposal::query()->findOrFail($record);
        $validated = $request->validate([
            'disposal_reason_id' => ['required_without:reason', 'nullable', 'integer'],
            'reason' => ['required_without:disposal_reason_id', 'nullable', 'string', 'max:5000'],
            'remarks' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
            'disposal_method_id' => ['required_without:method', 'nullable', 'integer'],
            'method' => ['required_without:disposal_method_id', 'nullable', 'string', 'max:255'],
            'disposed_at' => ['required', 'date', 'before_or_equal:today'],
        ]);
        $this->disposals->update($disposal, $validated);
    }

    private function deletePurchase(Request $request, int $record): void
    {
        abort_if($request->user()->role?->slug === User::ROLE_FINANCE_OFFICER, 403,
            'Purchase records are kept for financial reporting. Ask an administrator to delete one.');
        $this->purchases->deleteLineItem($record);
    }

    private function deleteMaintenance(Request $request, int $record): void
    {
        abort_unless(in_array($request->user()->role?->slug, [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER], true), 403);
        DB::transaction(function () use ($record): void {
            $maintenance = MaintenanceRecord::query()->lockForUpdate()->findOrFail($record);
            Asset::query()->lockForUpdate()->findOrFail($maintenance->asset_id);
            abort_unless($maintenance->status === 'reported' && ! $maintenance->history()->exists(), 422,
                'This maintenance record has dependent workflow history and cannot be deleted.');
            $maintenance->delete();
        });
    }

    private function sectionForType(string $type): string
    {
        return match ($type) {
            'assignment' => 'assignments',
            'return' => 'returns',
            'transfer' => 'transfers',
            'purchase' => 'purchases',
            'verification' => 'verification',
            'disposal' => 'disposals',
            'maintenance' => 'maintenance',
            'notification' => 'notifications',
            default => abort(404),
        };
    }
}
