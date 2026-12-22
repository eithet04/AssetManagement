<?php

namespace App\Policies;

use App\Models\Asset;
use App\Models\User;

class AssetPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->hasAnyRole($user, [
            User::ROLE_ADMIN,
            User::ROLE_MANAGER,
            User::ROLE_ASSET_CONTROLLER,
            User::ROLE_MANAGEMENT_VIEWER,
            User::ROLE_IT_TECHNICIAN,
        ]);
    }

    public function view(User $user, Asset $asset): bool
    {
        return $this->viewAny($user) && $this->isVisibleToTechnician($user, $asset);
    }

    public function viewStatistics(User $user): bool
    {
        return $this->hasAnyRole($user, [
            User::ROLE_ADMIN,
            User::ROLE_MANAGER,
            User::ROLE_ASSET_CONTROLLER,
            User::ROLE_MANAGEMENT_VIEWER,
            User::ROLE_IT_TECHNICIAN,
        ]);
    }

    public function viewSensitiveDetails(User $user, Asset $asset): bool
    {
        return $this->hasAnyRole($user, [
            User::ROLE_ADMIN,
            User::ROLE_MANAGER,
            User::ROLE_ASSET_CONTROLLER,
            User::ROLE_IT_TECHNICIAN,
            User::ROLE_MANAGEMENT_VIEWER,
        ]) && $this->isVisibleToTechnician($user, $asset);
    }

    public function viewCurrentHolder(User $user, Asset $asset): bool
    {
        return $this->hasAnyRole($user, [
            User::ROLE_ADMIN,
            User::ROLE_MANAGER,
            User::ROLE_ASSET_CONTROLLER,
            User::ROLE_IT_TECHNICIAN,
        ]) && $this->isVisibleToTechnician($user, $asset);
    }

    public function viewHistory(User $user, Asset $asset): bool
    {
        if ($user->role?->slug === User::ROLE_EMPLOYEE) {
            return $asset->currentEmployee?->user_id === $user->id;
        }
        return $this->hasAnyRole($user, [
            User::ROLE_ADMIN,
            User::ROLE_MANAGER,
            User::ROLE_ASSET_CONTROLLER,
            User::ROLE_IT_TECHNICIAN,
            User::ROLE_MANAGEMENT_VIEWER,
        ]) && $this->isVisibleToTechnician($user, $asset);
    }

    public function inspectCondition(User $user, Asset $asset): bool
    {
        return $user->role?->slug === User::ROLE_IT_TECHNICIAN && $asset->isItAsset();
    }

    private function hasAnyRole(User $user, array $roles): bool
    {
        return in_array($user->role?->slug, $roles, true);
    }

    private function isVisibleToTechnician(User $user, Asset $asset): bool
    {
        return $user->role?->slug !== User::ROLE_IT_TECHNICIAN || $asset->isItAsset();
    }
}
