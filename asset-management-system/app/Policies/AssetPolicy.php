<?php

namespace App\Policies;

use App\Models\Asset;
use App\Models\Role;
use App\Models\User;

/**
 * Authorizes asset viewing and technical inspection using dynamic RBAC permissions.
 */
class AssetPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission(['assets.view', 'assets.manage', 'maintenance.inspect']);
    }

    public function view(User $user, Asset $asset): bool
    {
        return $this->viewAny($user) && $this->isVisibleToInspector($user, $asset);
    }

    public function viewStatistics(User $user): bool
    {
        return $user->hasAnyPermission(['assets.view', 'assets.manage', 'reports.view', 'maintenance.inspect']);
    }

    public function viewSensitiveDetails(User $user, Asset $asset): bool
    {
        return $this->view($user, $asset);
    }

    public function viewCurrentHolder(User $user, Asset $asset): bool
    {
        return $user->hasAnyPermission(['assets.manage', 'assignments.view', 'maintenance.inspect', 'people.view'])
            && $this->isVisibleToInspector($user, $asset);
    }

    public function viewHistory(User $user, Asset $asset): bool
    {
        if ($user->dataScope() === Role::SCOPE_OWN && ! $this->viewAny($user)) {
            return $asset->currentEmployee?->user_id === $user->id;
        }

        return ($this->viewAny($user) || $user->hasPermission('reports.view'))
            && $this->isVisibleToInspector($user, $asset);
    }

    public function inspectCondition(User $user, Asset $asset): bool
    {
        return $user->hasPermission('maintenance.inspect') && $asset->isMaintainable();
    }

    /**
     * Users whose only asset access is `maintenance.inspect` (without `assets.manage` or `reports.view`)
     * are scoped to maintainable assets only.
     */
    private function isVisibleToInspector(User $user, Asset $asset): bool
    {
        if ($user->hasAnyPermission(['assets.manage', 'reports.view', 'assignments.view'])) {
            return true;
        }

        if ($user->hasPermission('maintenance.inspect')) {
            return $asset->isMaintainable();
        }

        return true;
    }
}
