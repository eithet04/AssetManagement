<?php

namespace App\Http\Controllers\Operations\Concerns;

use App\Models\Asset;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Shared permission checks, department-scope queries, and redirect helpers
 * for Operations controllers.
 */
trait InteractsWithAssetOperations
{
    /**
     * Permissions required to open each Operations workspace section (OR logic).
     *
     * @var array<string, list<string>>
     */
    private const SECTION_VIEW_PERMISSIONS = [
        'assets' => ['assets.manage'],
        'categories' => ['assets.manage'],
        'assignments' => ['assignments.view', 'assignments.manage'],
        'returns' => ['assignments.view', 'returns.manage'],
        'transfers' => ['transfers.manage'],
        'requests' => ['requests.review'],
        'my-requests' => ['requests.own'],
        'status' => ['assets.status', 'assets.manage'],
        'history' => ['reports.view', 'assets.manage'],
        'reports' => ['reports.view'],
        'people' => ['people.view'],
        'purchases' => ['purchases.manage'],
        'verification' => ['verification.manage'],
        'disposals' => ['disposals.manage'],
        'maintenance' => ['maintenance.view', 'maintenance.manage', 'maintenance.inspect'],
        'my-maintenance' => ['maintenance.report', 'maintenance.manage'],
    ];

    /**
     * Permissions required to mutate records in each Operations section (OR logic).
     *
     * @var array<string, list<string>>
     */
    private const SECTION_MUTATION_PERMISSIONS = [
        'assignments' => ['assignments.manage'],
        'returns' => ['returns.manage'],
        'transfers' => ['transfers.manage'],
        'requests' => ['requests.review'],
        'status' => ['assets.status', 'assets.manage'],
        'purchases' => ['purchases.manage'],
        'verification' => ['verification.manage'],
        'disposals' => ['disposals.manage'],
        'maintenance' => ['maintenance.manage'],
    ];

    protected function canOpenSection(User $user, string $section): bool
    {
        try {
            $this->authorizeSection($user, $section);

            return true;
        } catch (HttpException) {
            return false;
        }
    }

    protected function authorizeSection(User $user, string $section): void
    {
        if ($section === 'notifications') {
            abort_unless($user->is_active && $user->role !== null, 403);

            return;
        }

        if ($section === 'my-requests') {
            abort_unless($user->hasPermission('requests.own') && ! $user->isAdmin(), 403);

            return;
        }

        $requiredPermissions = self::SECTION_VIEW_PERMISSIONS[$section] ?? null;
        abort_unless($requiredPermissions !== null && $user->hasAnyPermission($requiredPermissions), 403);

        if ($user->isDepartmentScoped()) {
            $this->departmentId($user);
        }
    }

    protected function authorizeMutation(User $user, string $section): void
    {
        if ($section === 'notifications') {
            abort_unless($user->is_active && $user->role !== null, 403);

            return;
        }

        $requiredPermissions = self::SECTION_MUTATION_PERMISSIONS[$section] ?? null;
        abort_unless($requiredPermissions !== null && $user->hasAnyPermission($requiredPermissions), 403);
    }

    protected function isManager(User $user): bool
    {
        return $user->isDepartmentScoped();
    }

    protected function departmentId(User $user): int
    {
        $departmentId = $user->employee()->value('department_id');
        abort_unless($departmentId, 403, 'Assign this manager to a department before granting access.');

        return (int) $departmentId;
    }

    protected function departmentAssetQuery(User $user): Builder
    {
        return $this->isManager($user)
            ? Asset::query()->forDepartment($this->departmentId($user))
            : Asset::query();
    }

    /**
     * @return list<int>
     */
    protected function departmentAssetIds(User $user): array
    {
        return $this->departmentAssetQuery($user)->pluck('id')->all();
    }

    protected function availableAssets(?User $user = null): Builder
    {
        return $this->unassignedAssets($user)->assignable();
    }

    protected function unassignedAssets(?User $user = null): Builder
    {
        return Asset::query()
            ->with(['category', 'brandMaster', 'location', 'currentEmployee', 'currentAssignment.employee.user', 'currentAssignment.location'])
            ->available()
            ->whereDoesntHave('assignments', fn (Builder $query) => $query->whereNull('closed_at'))
            ->whereNull('current_employee_id')
            ->when($user && $this->isManager($user), function (Builder $query) use ($user): void {
                $query->where(function (Builder $scope) use ($user): void {
                    $scope->forDepartment($this->departmentId($user))->orWhereDoesntHave('assignments');
                });
            })
            ->orderBy('asset_code');
    }

    protected function activeEmployees(?User $user = null): Builder
    {
        return Employee::query()
            ->with('department')
            ->when($user && $this->isManager($user), fn (Builder $query) => $query->where('department_id', $this->departmentId($user)))
            ->where('employment_status', 'active')
            ->where(function (Builder $query): void {
                $query->whereNull('user_id')->orWhereHas('user', fn (Builder $userQuery) => $userQuery->where('is_active', true));
            })
            ->orderBy('first_name')
            ->orderBy('last_name');
    }

    protected function redirectAfter(Request $request, string $defaultRoute, string $message): RedirectResponse
    {
        $route = match ($request->input('redirect_to')) {
            'assets' => 'operations.assets',
            'status' => 'operations.status',
            default => $defaultRoute,
        };

        return to_route($route)->with('status', $message);
    }
}
