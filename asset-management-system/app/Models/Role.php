<?php

namespace App\Models;

use App\Support\RbacCatalog;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;

#[Fillable(['name', 'slug', 'description', 'data_scope', 'is_system', 'home_route'])]
class Role extends Model
{
    public const SCOPE_OWN = 'own';

    public const SCOPE_DEPARTMENT = 'department';

    public const SCOPE_ALL = 'all';

    /**
     * Human-friendly labels for the role data scope selector.
     *
     * @var array<string, string>
     */
    public const SCOPES = [
        self::SCOPE_ALL => 'All company',
        self::SCOPE_DEPARTMENT => 'Department only',
        self::SCOPE_OWN => 'Own records only',
    ];

    /** @var list<string>|null Request-level memoized permission slugs for this role instance. */
    private ?array $cachedPermissionSlugs = null;

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_permissions');
    }

    public function scopeLabel(): string
    {
        return self::SCOPES[$this->data_scope ?: self::SCOPE_ALL] ?? 'All company';
    }

    public function effectiveDataScope(): string
    {
        if (filled($this->data_scope) && array_key_exists($this->data_scope, self::SCOPES)) {
            if ($this->slug === User::ROLE_MANAGER && $this->data_scope === self::SCOPE_ALL && ! $this->hasConfiguredPermissions()) {
                return self::SCOPE_DEPARTMENT;
            }
            if ($this->slug === User::ROLE_EMPLOYEE && $this->data_scope === self::SCOPE_ALL && ! $this->hasConfiguredPermissions()) {
                return self::SCOPE_OWN;
            }

            return $this->data_scope;
        }

        return RbacCatalog::defaultRoleSettings()[$this->slug]['data_scope'] ?? self::SCOPE_ALL;
    }

    /**
     * Return all permission slugs granted to this role (memoized per model instance).
     *
     * @return list<string>
     */
    public function permissionSlugs(): array
    {
        if ($this->cachedPermissionSlugs !== null) {
            return $this->cachedPermissionSlugs;
        }

        if ($this->slug === User::ROLE_ADMIN) {
            return $this->cachedPermissionSlugs = array_column(RbacCatalog::permissionDefinitions(), 'slug');
        }

        if (! Schema::hasTable('role_permissions')) {
            return $this->cachedPermissionSlugs = RbacCatalog::defaultPermissionsForSlug($this->slug);
        }

        $slugs = $this->relationLoaded('permissions')
            ? $this->permissions->pluck('slug')->values()->all()
            : $this->permissions()->pluck('slug')->values()->all();

        // Fallback for built-in roles created directly in tests without seeding role_permissions.
        if ($slugs === [] && array_key_exists((string) $this->slug, RbacCatalog::defaultRoleSettings())) {
            $hasAnyPivotForRole = $this->permissions()->exists();
            if (! $hasAnyPivotForRole && ! $this->is_system) {
                return $this->cachedPermissionSlugs = RbacCatalog::defaultPermissionsForSlug($this->slug);
            }
        }

        return $this->cachedPermissionSlugs = $slugs;
    }

    public function hasPermission(string $permission): bool
    {
        if ($this->slug === User::ROLE_ADMIN) {
            return true;
        }

        return in_array($permission, $this->permissionSlugs(), true);
    }

    public function clearPermissionCache(): void
    {
        $this->cachedPermissionSlugs = null;
        $this->unsetRelation('permissions');
    }

    private function hasConfiguredPermissions(): bool
    {
        return (bool) $this->is_system || (Schema::hasTable('role_permissions') && $this->permissions()->exists());
    }
}
