<?php

namespace App\Services\Disposals;

use App\Models\AssetVerificationItem;
use App\Models\AssetVerificationSession;
use App\Models\User;
use App\Services\Assets\AssetHistoryService;
use Illuminate\Support\Facades\DB;

/**
 * Business logic for physical asset verification checks.
 */
class VerificationService
{
    public function __construct(private readonly AssetHistoryService $history) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function record(array $validated, User $actor): AssetVerificationSession
    {
        $session = DB::transaction(function () use ($validated, $actor): AssetVerificationSession {
            $session = AssetVerificationSession::query()->create([
                'verified_by_user_id' => $actor->id,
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
                $this->history->recordActivity(
                    $item->asset,
                    $actor,
                    'asset_verified',
                    "Asset verification finding: {$item->finding}.",
                    [
                        'verification_session_id' => $session->id,
                        'finding' => $item->finding,
                        'observed_asset_code' => $item->observed_asset_code,
                    ],
                    $session->verified_at,
                );
            }

            return $session;
        });

        if ($validated['finding'] !== 'verified') {
            $this->history->notifyRoleUsers(
                'asset_verification',
                'Asset verification finding',
                "A {$validated['finding']} finding was recorded during asset verification.",
                route('operations.verification'),
                ['verification_session_id' => $session->id],
                [User::ROLE_ADMIN, User::ROLE_MANAGER, User::ROLE_ASSET_CONTROLLER],
            );
        }

        return $session;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function update(AssetVerificationItem $item, array $validated): void
    {
        $item->update(collect($validated)->except('verified_at')->all());
        $item->session->update([
            'verified_at' => $validated['verified_at'],
            'notes' => $validated['notes'] ?? null,
        ]);
    }

    public function delete(AssetVerificationItem $item): void
    {
        $session = $item->session;
        $item->delete();
        if (! $session->items()->exists()) {
            $session->delete();
        }
    }
}
