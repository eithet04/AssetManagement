<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'phone', 'password', 'role_id', 'is_active', 'must_change_password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    public const ROLE_ADMIN = 'admin';

    public const ROLE_MANAGER = 'manager';

    public const ROLE_EMPLOYEE = 'employee';

    public const ROLE_ASSET_CONTROLLER = 'asset_controller';

    public const ROLE_HR_ADMIN_STAFF = 'hr_admin_staff';

    public const ROLE_IT_TECHNICIAN = 'it_technician';

    public const ROLE_MANAGEMENT_VIEWER = 'management_viewer';

    public const ROLE_FINANCE_OFFICER = 'finance_officer';

    public const ROLES = [
        self::ROLE_ADMIN,
        self::ROLE_MANAGER,
        self::ROLE_EMPLOYEE,
        self::ROLE_ASSET_CONTROLLER,
        self::ROLE_HR_ADMIN_STAFF,
        self::ROLE_IT_TECHNICIAN,
        self::ROLE_MANAGEMENT_VIEWER,
        self::ROLE_FINANCE_OFFICER,
    ];

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public function isAdmin(): bool
    {
        return $this->role?->slug === self::ROLE_ADMIN || $this->hasPermission('admin.manage');
    }

    public function hasPermission(string $permission): bool
    {
        if (! $this->role) {
            return false;
        }

        if ($this->role->slug === self::ROLE_ADMIN) {
            return true;
        }

        return $this->role->hasPermission($permission);
    }

    /**
     * @param  list<string>  $permissions
     */
    public function hasAnyPermission(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->hasPermission($permission)) {
                return true;
            }
        }

        return false;
    }

    public function dataScope(?string $module = null): string
    {
        if (! $this->role) {
            return Role::SCOPE_OWN;
        }

        return $module !== null
            ? $this->role->effectiveScopeForModule($module)
            : $this->role->effectiveDataScope();
    }

    public function isDepartmentScoped(?string $module = null): bool
    {
        return $this->dataScope($module) === Role::SCOPE_DEPARTMENT;
    }

    public function isOwnScoped(?string $module = null): bool
    {
        return $this->dataScope($module) === Role::SCOPE_OWN;
    }

    public function dashboardRoute(): ?string
    {
        if (! $this->role) {
            return null;
        }

        if (filled($this->role->home_route)) {
            return $this->role->home_route;
        }

        return match ($this->role->slug) {
            self::ROLE_ADMIN => 'admin.dashboard',
            self::ROLE_MANAGER => 'manager.dashboard',
            self::ROLE_EMPLOYEE => 'employee.dashboard',
            self::ROLE_ASSET_CONTROLLER => 'asset-controller.dashboard',
            self::ROLE_IT_TECHNICIAN => 'it.dashboard',
            self::ROLE_HR_ADMIN_STAFF => 'operations.people',
            self::ROLE_MANAGEMENT_VIEWER => 'viewer.dashboard',
            self::ROLE_FINANCE_OFFICER => 'operations.purchases',
            default => $this->resolveCustomRoleHomeRoute(),
        };
    }

    /**
     * Pick the most appropriate landing page for a custom role based on its granted permissions.
     */
    private function resolveCustomRoleHomeRoute(): string
    {
        return match (true) {
            $this->hasPermission('admin.manage') => 'admin.dashboard',
            $this->hasAnyPermission(['assets.view', 'assets.manage']) => 'operations.assets',
            $this->hasAnyPermission(['assignments.view', 'assignments.manage', 'returns.manage', 'transfers.manage', 'requests.review']) => 'operations.assignments',
            $this->hasAnyPermission(['consumables.view', 'consumables.manage']) => 'operations.consumables.index',
            $this->hasPermission('purchases.manage') => 'operations.purchases',
            $this->hasAnyPermission(['maintenance.view', 'maintenance.manage']) => 'operations.maintenance',
            $this->hasPermission('maintenance.inspect') => 'it.assets',
            $this->hasPermission('people.view') => 'operations.people',
            $this->hasPermission('reports.view') => 'operations.reports',
            $this->hasPermission('disposals.manage') => 'operations.disposals',
            $this->hasPermission('verification.manage') => 'operations.verification',
            default => 'employee.dashboard',
        };
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    public function createdAssets(): HasMany
    {
        return $this->hasMany(Asset::class, 'created_by');
    }

    public function updatedAssets(): HasMany
    {
        return $this->hasMany(Asset::class, 'updated_by');
    }

    public function assetRequests(): HasMany
    {
        return $this->hasMany(AssetRequest::class, 'requester_user_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
        ];
    }
}
