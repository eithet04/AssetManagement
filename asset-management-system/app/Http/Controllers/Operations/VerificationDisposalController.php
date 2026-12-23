<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\InteractsWithAssetOperations;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetDisposal;
use App\Models\AssetVerificationSession;
use App\Models\DisposalMethod;
use App\Models\MaintenanceRecord;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class VerificationDisposalController extends Controller
{
    use InteractsWithAssetOperations;

    public function verifications(Request $request): View
    {
        $this->authorizeSection($request->user(), 'verification');

        return view('operations.index', [
            'section' => 'verification',
            'pageTitle' => 'Verification',
            'reportType' => 'assets',
            'maintenanceStatus' => null,
            'assets' => Asset::query()->orderBy('asset_code')->get(),
            'verificationSessions' => AssetVerificationSession::query()
                ->with(['verifier', 'items.asset'])->latest('verified_at')->paginate(15),
        ]);
    }

    public function disposals(Request $request): View
    {
        $this->authorizeSection($request->user(), 'disposals');

        return view('operations.index', [
            'section' => 'disposals',
            'pageTitle' => 'Disposals',
            'reportType' => 'assets',
            'maintenanceStatus' => null,
            'assets' => Asset::query()->where('status', 'available')->where('condition', '!=', 'under_maintenance')->whereNull('current_employee_id')
                ->whereDoesntHave('assignments', fn (Builder $query) => $query->whereNull('closed_at'))
                ->whereDoesntHave('maintenanceRecords', fn (Builder $query) => $query->open())
                ->orderBy('asset_code')->get(),
            'disposals' => AssetDisposal::query()->with(['asset', 'disposalMethod', 'performedBy', 'reviewedBy'])
                ->latest()->paginate(20),
            'disposalMethods' => DisposalMethod::query()->orderBy('name')->get(),
        ]);
    }

    public function storeVerification(Request $request): RedirectResponse
    {
        $this->authorizeMutation($request->user(), 'verification');
        $validated = $request->validate([
            'asset_id' => ['nullable', 'exists:assets,id', 'required_unless:finding,unregistered'],
            'observed_asset_code' => ['nullable', 'string', 'max:255'],
            'finding' => ['required', Rule::in(['verified', 'missing', 'mismatch', 'unregistered'])],
            'notes' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
            'verified_at' => ['required', 'date'],
        ]);

        $session = DB::transaction(function () use ($validated, $request): AssetVerificationSession {
            $session = AssetVerificationSession::query()->create([
                'verified_by_user_id' => $request->user()->id,
                'verified_at' => $validated['verified_at'],
                'notes' => $validated['notes'] ?? null,
            ]);
            $item = $session->items()->create([
                'asset_id' => $validated['asset_id'] ?? null,
                'observed_asset_code' => $validated['observed_asset_code'] ?? null,
                'finding' => $validated['finding'],
                'notes' => $validated['notes'] ?? null,
            ]);
            if ($item->asset_id) {
                $this->recordActivity($item->asset, $request, 'asset_verified',
                    "Asset verification finding: {$item->finding}.", [
                        'verification_session_id' => $session->id,
                        'finding' => $item->finding,
                        'observed_asset_code' => $item->observed_asset_code,
                    ], $session->verified_at);
            }

            return $session;
        });

        if ($validated['finding'] !== 'verified') {
            $this->notifyRoleUsers(
                'asset_verification',
                'Asset verification finding',
                "A {$validated['finding']} finding was recorded during asset verification.",
                route('operations.verification'),
                ['verification_session_id' => $session->id],
                [User::ROLE_ADMIN, User::ROLE_MANAGER, User::ROLE_ASSET_CONTROLLER],
            );
        }

        return to_route('operations.verification')->with('status', 'Verification finding recorded.');
    }

    public function storeDisposal(Request $request): RedirectResponse
    {
        abort_unless(in_array($request->user()->role?->slug, [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER], true), 403);
        $validated = $request->validate([
            'asset_id' => ['required', 'exists:assets,id'],
            'reason' => ['required', 'string', 'max:5000'],
            'disposal_method_id' => ['required_without:method', 'nullable', 'integer', Rule::exists('disposal_methods', 'id')->where('is_active', true)],
            'method' => ['required_without:disposal_method_id', 'nullable', 'string', 'max:255'],
            'disposed_at' => ['required', 'date', 'before_or_equal:today'],
            'confirm' => ['accepted'],
        ]);
        $disposalMethod = $this->resolveDisposalMethod(
            isset($validated['disposal_method_id']) ? (int) $validated['disposal_method_id'] : null,
            $validated['method'] ?? null,
        );

        DB::transaction(function () use ($validated, $request, $disposalMethod): void {
            $asset = Asset::query()->lockForUpdate()->findOrFail($validated['asset_id']);
            abort_unless($asset->status === 'available' && $asset->condition !== 'under_maintenance', 422,
                'Only available assets can be disposed of.');
            abort_if($asset->current_employee_id !== null || AssetAssignment::query()->where('asset_id', $asset->id)
                ->whereNull('closed_at')->exists(), 422, 'Return the asset and close its active assignment before disposal.');
            abort_if(MaintenanceRecord::query()->where('asset_id', $asset->id)->open()->exists(), 422,
                'Complete maintenance before disposal.');

            $disposal = AssetDisposal::query()->where('asset_id', $asset->id)->where('status', 'pending')
                ->lockForUpdate()->first();
            $details = [
                'asset_id' => $asset->id,
                'requested_by_user_id' => $request->user()->id,
                'performed_by_user_id' => $request->user()->id,
                'reason' => $validated['reason'],
                'method' => $disposalMethod->code,
                'disposal_method_id' => $disposalMethod->id,
                'status' => 'completed',
                'disposed_at' => $validated['disposed_at'],
            ];
            if ($disposal) {
                unset($details['requested_by_user_id']);
                $disposal->update($details);
            } else {
                $disposal = AssetDisposal::query()->create($details);
            }
            $asset->update(['status' => 'disposed', 'location_id' => null, 'updated_by' => $request->user()->id]);
            $this->recordStatusChange($asset, $request, 'available', 'disposed', $asset->condition, $asset->condition,
                $validated['reason'], $validated['disposed_at']);
            $this->recordActivity($asset, $request, 'disposed', "{$asset->asset_code} was disposed of.", [
                'disposal_id' => $disposal->id,
                'previous_status' => 'available',
                'status' => 'disposed',
                'previous_condition' => $asset->condition,
                'condition' => $asset->condition,
                'reason' => $validated['reason'],
                'method' => $disposalMethod->name,
                'disposal_method_id' => $disposalMethod->id,
            ], $validated['disposed_at']);
        });

        return to_route('operations.disposals')->with('status', 'Asset disposal recorded.');
    }
}
