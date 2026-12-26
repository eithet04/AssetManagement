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
        return $this->viewAny($user)
            && $this->isVisibleToInspector($user, $asset)
            && $this->withinDataScope($user, $asset);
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
            && $this->isVisibleToInspector($user, $asset)
            && $this->withinDataScope($user, $asset);
    }

    public function viewHistory(User $user, Asset $asset): bool
    {
        if ($user->dataScope() === Role::SCOPE_OWN) {
            return $this->isOwnedByUser($user, $asset);
        }

        if ($user->dataScope() === Role::SCOPE_DEPARTMENT) {
            return ($this->viewAny($user) || $user->hasPermission('reports.view'))
                && $this->withinDataScope($user, $asset);
        }

        return ($this->viewAny($user) || $user->hasPermission('reports.view'))
            && $this->isVisibleToInspector($user, $asset);
    }

    public function inspectCondition(User $user, Asset $asset): bool
    {
        return $user->hasPermission('maintenance.inspect') && $asset->isMaintainable();
    }

    private function withinDataScope(User $user, Asset $asset): bool
    {
        $scope = $user->dataScope();
        if ($scope === Role::SCOPE_ALL) {
            return true;
        }

        if ($scope === Role::SCOPE_OWN) {
            return $this->isOwnedByUser($user, $asset);
        }

        if ($scope === Role::SCOPE_DEPARTMENT) {
            $departmentId = $user->employee?->department_id;
            if (! $departmentId) {
                return false;
            }

            return Asset::query()->forDepartment((int) $departmentId)->whereKey($asset->id)->exists();
        }

        return false;
    }

    private function isOwnedByUser(User $user, Asset $asset): bool
    {
        $asset->loadMissing('currentEmployee');

        return $asset->currentEmployee?->user_id === $user->id;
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
