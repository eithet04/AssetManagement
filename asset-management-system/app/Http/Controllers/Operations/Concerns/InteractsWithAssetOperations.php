<?php

namespace App\Http\Controllers\Operations\Concerns;

use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetAssignment;
use App\Models\AssetStatusHistory;
use App\Models\Brand;
use App\Models\DisposalMethod;
use App\Models\Employee;
use App\Models\User;
use App\Notifications\AssetOperationNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

trait InteractsWithAssetOperations
{
    /**
     * Pages that only some roles may open, whatever their other rights.
     *
     * @var array<string, list<string>>
     */
    private const RESTRICTED_SECTIONS = [
        'transfers' => [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER],
        'disposals' => [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER],
        'verification' => [User::ROLE_ASSET_CONTROLLER],
        'maintenance' => [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER, User::ROLE_IT_TECHNICIAN],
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
        $role = $user->role?->slug;
        if ($section === 'my-requests') {
            abort_unless(in_array($role, [User::ROLE_EMPLOYEE, User::ROLE_MANAGER], true), 403);
        }
        if (isset(self::RESTRICTED_SECTIONS[$section])) {
            abort_unless(in_array($role, self::RESTRICTED_SECTIONS[$section], true), 403);

            return;
        }
        if ($role === User::ROLE_ADMIN) {
            return;
        }

        $allowedSections = match ($role) {
            User::ROLE_ASSET_CONTROLLER => ['assignments', 'returns', 'transfers', 'status', 'history', 'reports', 'notifications', 'assets', 'categories', 'requests'],
            User::ROLE_EMPLOYEE => ['my-requests', 'my-maintenance', 'notifications'],
            User::ROLE_MANAGER => ['assignments', 'returns', 'status', 'history', 'reports', 'my-requests', 'my-maintenance', 'people', 'notifications'],
            User::ROLE_IT_TECHNICIAN => ['maintenance', 'notifications'],
            User::ROLE_HR_ADMIN_STAFF => ['people', 'my-maintenance', 'notifications'],
            User::ROLE_MANAGEMENT_VIEWER => ['reports', 'notifications'],
            User::ROLE_FINANCE_OFFICER => ['purchases', 'reports', 'my-maintenance', 'notifications'],
            default => [],
        };
        abort_unless(in_array($section, $allowedSections, true), 403);
        if ($role === User::ROLE_MANAGER) {
            $this->departmentId($user);
        }
    }

    protected function authorizeMutation(User $user, string $section): void
    {
        $role = $user->role?->slug;
        $restricted = [
            'assignments' => [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER],
            'returns' => [User::ROLE_ADMIN],
            'transfers' => [User::ROLE_ADMIN],
            'verification' => [User::ROLE_ASSET_CONTROLLER],
        ];
        if (isset($restricted[$section])) {
            abort_unless(in_array($role, $restricted[$section], true), 403);

            return;
        }
        if ($role === User::ROLE_ADMIN) {
            return;
        }

        $allowedSections = match ($role) {
            User::ROLE_ASSET_CONTROLLER => ['status', 'notifications', 'maintenance'],
            User::ROLE_MANAGER => ['requests'],
            User::ROLE_FINANCE_OFFICER => ['purchases'],
            User::ROLE_IT_TECHNICIAN => [],
            default => [],
        };
        abort_unless(in_array($section, $allowedSections, true), 403);
    }

    protected function isManager(User $user): bool
    {
        return $user->role?->slug === User::ROLE_MANAGER;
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

    protected function departmentAssetIds(User $user): array
    {
        return $this->departmentAssetQuery($user)->pluck('id')->all();
    }

    protected function departmentCanUseAsset(User $user, Asset $asset): bool
    {
        return $this->departmentAssetQuery($user)->whereKey($asset->id)->exists()
            || ! AssetAssignment::query()->where('asset_id', $asset->id)->exists();
    }

    protected function availableAssets(?User $user = null): Builder
    {
        return $this->unassignedAssets($user)->assignable();
    }

    protected function unassignedAssets(?User $user = null): Builder
    {
        return Asset::query()->with(['category', 'brandMaster', 'location', 'currentEmployee', 'currentAssignment.employee.user', 'currentAssignment.location'])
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
        return Employee::query()->with('department')
            ->when($user && $this->isManager($user), fn (Builder $query) => $query->where('department_id', $this->departmentId($user)))
            ->where('employment_status', 'active')
            ->where(function (Builder $query): void {
                $query->whereNull('user_id')->orWhereHas('user', fn (Builder $userQuery) => $userQuery->where('is_active', true));
            })
            ->orderBy('first_name')->orderBy('last_name');
    }

    protected function recordStatusChange(
        Asset $asset,
        Request $request,
        string $oldStatus,
        string $newStatus,
        string $oldCondition,
        string $newCondition,
        ?string $remarks = null,
        mixed $occurredAt = null,
    ): void {
        if ($oldStatus === $newStatus && $oldCondition === $newCondition) {
            return;
        }
        AssetStatusHistory::query()->create([
            'asset_id' => $asset->id,
            'changed_by_user_id' => $request->user()->id,
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'old_condition' => $oldCondition,
            'new_condition' => $newCondition,
            'changed_at' => $occurredAt ?? now(),
            'remarks' => $remarks,
        ]);
    }

    protected function recordActivity(
        Asset $asset,
        Request $request,
        string $action,
        string $description,
        array $details = [],
        mixed $occurredAt = null,
    ): void {
        AssetActivity::query()->create([
            'asset_id' => $asset->id,
            'user_id' => $request->user()->id,
            'action_type' => $action,
            'description' => $description,
            'details' => $details ?: null,
            'occurred_at' => $occurredAt ?? now(),
        ]);
    }

    protected function notifyRoleUsers(
        string $kind,
        string $title,
        string $message,
        string $url,
        array $details = [],
        array $roles = [User::ROLE_ADMIN, User::ROLE_MANAGER, User::ROLE_ASSET_CONTROLLER],
        ?int $departmentId = null,
    ): void {
        $recipients = User::query()
            ->where('is_active', true)
            ->whereHas('role', fn (Builder $query) => $query->whereIn('slug', $roles))
            ->when($departmentId !== null && in_array(User::ROLE_MANAGER, $roles, true), fn (Builder $query) => $query
                ->where(fn (Builder $scope) => $scope
                    ->whereHas('role', fn (Builder $role) => $role->where('slug', '!=', User::ROLE_MANAGER))
                    ->orWhereHas('employee', fn (Builder $employee) => $employee->where('department_id', $departmentId))))
            ->get();

        Notification::send($recipients, new AssetOperationNotification($kind, $title, $message, $url, $details));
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

    protected function resolveBrandSelection(array $attributes): array
    {
        $brand = filled($attributes['brand_id'] ?? null)
            ? Brand::query()->find($attributes['brand_id'])
            : (filled($attributes['brand'] ?? null)
                ? Brand::query()->where('normalized_name', Brand::normalize($attributes['brand']))->first()
                : null);
        if (filled($attributes['brand_id'] ?? $attributes['brand'] ?? null) && ! $brand) {
            throw ValidationException::withMessages(['brand_id' => 'Select an existing brand from the brand list.']);
        }
        $attributes['brand_id'] = $brand?->id;
        $attributes['brand'] = $brand?->name;

        return $attributes;
    }

    protected function resolveDisposalMethod(?int $methodId, ?string $methodCode, ?int $allowExistingId = null): DisposalMethod
    {
        if ($methodId) {
            $method = DisposalMethod::query()
                ->whereKey($methodId)
                ->where(fn (Builder $q) => $q->where('is_active', true)->when($allowExistingId, fn (Builder $sub) => $sub->orWhere('id', $allowExistingId)))
                ->first();
            if ($method) {
                return $method;
            }
            throw ValidationException::withMessages(['disposal_method_id' => 'Select an active disposal method.']);
        }

        $normalized = DisposalMethod::normalize((string) $methodCode);
        $method = DisposalMethod::query()
            ->where(fn (Builder $q) => $q->where('code', $normalized)->orWhere('normalized_name', $normalized))
            ->where(fn (Builder $q) => $q->where('is_active', true)->when($allowExistingId, fn (Builder $sub) => $sub->orWhere('id', $allowExistingId)))
            ->first();

        if (! $method) {
            throw ValidationException::withMessages(['method' => 'Select an active disposal method.']);
        }

        return $method;
    }
}
