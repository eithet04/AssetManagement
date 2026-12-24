<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\InteractsWithAssetOperations;
use App\Http\Requests\Disposals\StoreDisposalRequest;
use App\Http\Requests\Disposals\StoreVerificationRequest;
use App\Models\Asset;
use App\Models\AssetDisposal;
use App\Models\AssetVerificationSession;
use App\Models\DisposalMethod;
use App\Models\DisposalReason;
use App\Services\Disposals\DisposalService;
use App\Services\Disposals\VerificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class VerificationDisposalController extends Controller
{
    use InteractsWithAssetOperations;

    public function __construct(
        private readonly VerificationService $verifications,
        private readonly DisposalService $disposals,
    ) {}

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
            'disposals' => AssetDisposal::query()->with(['asset', 'disposalMethod', 'disposalReason', 'performedBy', 'reviewedBy'])
                ->latest()->paginate(20),
            'disposalMethods' => DisposalMethod::query()->orderBy('name')->get(),
            'disposalReasons' => DisposalReason::query()->orderBy('name')->get(),
        ]);
    }

    public function storeVerification(StoreVerificationRequest $request): RedirectResponse
    {
        $this->verifications->record($request->validated(), $request->user());

        return to_route('operations.verification')->with('status', 'Verification finding recorded.');
    }

    public function storeDisposal(StoreDisposalRequest $request): RedirectResponse
    {
        $this->disposals->record($request->validated(), $request->user());

        return to_route('operations.disposals')->with('status', 'Asset disposal recorded.');
    }
}
