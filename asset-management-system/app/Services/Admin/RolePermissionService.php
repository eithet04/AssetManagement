<?php

namespace App\Services\Admin;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\RbacCatalog;
use App\Support\RecordDeletionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Business logic for RBAC role creation, permission matrix synchronization,
 * per-module data scope overrides, change history auditing, and protected deletion.
 */
class RolePermissionService
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function create(array $validated, ?User $actor = null, ?Request $request = null): Role
    {
        RbacCatalog::syncDefaults();

        $sourceRole = ! empty($validated['copy_from_role_id'])
            ? Role::query()->with('permissions')->find($validated['copy_from_role_id'])
            : null;

        $name = trim($validated['name']);
        $role = Role::query()->create([
            'name' => $name,
            'slug' => $this->generateUniqueSlug($name),
            'description' => filled($validated['description'] ?? null)
                ? trim((string) $validated['description'])
                : $sourceRole?->description,
            'data_scope' => $validated['data_scope'] ?? ($sourceRole?->effectiveDataScope() ?? Role::SCOPE_OWN),
            'module_scopes' => $sourceRole?->module_scopes,
            'is_system' => false,
            'home_route' => null,
        ]);

        if ($sourceRole) {
            $role->permissions()->sync($sourceRole->permissions->pluck('id')->all());
        }

        if ($actor) {
            $this->auditLogger->record(
                actor: $actor,
                module: 'roles',
                action: 'created',
                description: $sourceRole
                    ? "Created role \"{$role->name}\" copied from \"{$sourceRole->name}\"."
                    : "Created custom role \"{$role->name}\".",
                subject: $role,
                details: [
                    'changes' => [
                        ['type' => 'Added', 'label' => $sourceRole ? "Copied permissions and scopes from {$sourceRole->name}" : 'Created empty role'],
                    ],
                ],
                request: $request,
            );
        }

        return $role;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return list<array{type: string, label: string}>
     */
    public function update(Role $role, array $validated, ?User $actor = null, ?Request $request = null): array
    {
        $isProtectedAdmin = $role->slug === User::ROLE_ADMIN;
        $isSystemRole = (bool) $role->is_system;

        $allPermissions = Permission::query()->get()->keyBy('id');
        $oldPermissionIds = $role->permissions()->pluck('permissions.id')->map('intval')->all();
        $oldName = $role->name;
        $oldDescription = (string) ($role->description ?? '');
        $oldScope = $role->effectiveDataScope();
        $oldModuleScopes = $this->cleanModuleScopes(is_array($role->module_scopes) ? $role->module_scopes : [], $oldScope);

        $newName = $isSystemRole ? $role->name : trim($validated['name']);
        $newDescription = filled($validated['description'] ?? null) ? trim((string) $validated['description']) : '';
        $newScope = $isProtectedAdmin ? Role::SCOPE_ALL : (string) $validated['data_scope'];
        $newModuleScopes = $isProtectedAdmin
            ? []
            : $this->cleanModuleScopes(is_array($validated['module_scopes'] ?? null) ? $validated['module_scopes'] : [], $newScope);

        $newPermissionIds = $isProtectedAdmin
            ? $allPermissions->keys()->map('intval')->all()
            : array_values(array_unique(array_map('intval', $validated['permissions'] ?? [])));

        $changes = $this->buildChanges(
            $oldName,
            $newName,
            $oldDescription,
            $newDescription,
            $oldScope,
            $newScope,
            $oldModuleScopes,
            $newModuleScopes,
            $oldPermissionIds,
            $newPermissionIds,
            $allPermissions,
        );

        $role->update([
            'name' => $newName,
            'description' => $newDescription !== '' ? $newDescription : null,
            'data_scope' => $newScope,
            'module_scopes' => $newModuleScopes !== [] ? $newModuleScopes : null,
        ]);

        $role->permissions()->sync($newPermissionIds);
        $role->clearPermissionCache();

        if ($actor && $changes !== []) {
            $this->auditLogger->record(
                actor: $actor,
                module: 'roles',
                action: 'updated',
                description: "Updated role \"{$role->name}\" (".count($changes).' '.Str::plural('change', count($changes)).').',
                subject: $role,
                details: ['changes' => $changes],
                request: $request,
            );
        }

        return $changes;
    }

    public function delete(Role $role): string
    {
        if ($reason = RecordDeletionGuard::roleBlockingReason($role)) {
            throw ValidationException::withMessages(['role' => $reason]);
        }

        $name = $role->name;
        $role->delete();

        return $name;
    }

    /**
     * Keep only valid non-empty per-module overrides (excluding fixed-scope modules and matches to default).
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, string>
     */
    private function cleanModuleScopes(array $raw, string $defaultScope): array
    {
        $meta = RbacCatalog::moduleMeta();
        $clean = [];

        foreach ($raw as $module => $scope) {
            if (! is_string($scope) || $scope === '' || ! array_key_exists($scope, Role::SCOPES)) {
                continue;
            }
            if (! array_key_exists($module, $meta) || ($meta[$module]['fixed_scope'] ?? null) !== null) {
                continue;
            }
            if ($scope === $defaultScope) {
                continue;
            }
            $clean[$module] = $scope;
        }

        ksort($clean);

        return $clean;
    }

    /**
     * @param  array<string, string>  $oldModuleScopes
     * @param  array<string, string>  $newModuleScopes
     * @param  list<int>  $oldPermissionIds
     * @param  list<int>  $newPermissionIds
     * @param  Collection<int, Permission>  $allPermissions
     * @return list<array{type: string, label: string}>
     */
    private function buildChanges(
        string $oldName,
        string $newName,
        string $oldDescription,
        string $newDescription,
        string $oldScope,
        string $newScope,
        array $oldModuleScopes,
        array $newModuleScopes,
        array $oldPermissionIds,
        array $newPermissionIds,
        $allPermissions,
    ): array {
        $changes = [];

        if ($oldName !== $newName) {
            $changes[] = ['type' => 'Changed', 'label' => "Role name: {$oldName} → {$newName}"];
        }
        if ($oldDescription !== $newDescription) {
            $changes[] = ['type' => 'Changed', 'label' => 'Description updated'];
        }
        if ($oldScope !== $newScope) {
            $changes[] = [
                'type' => 'Changed',
                'label' => 'Default scope: '.(Role::SCOPE_SHORT_LABELS[$oldScope] ?? $oldScope).' → '.(Role::SCOPE_SHORT_LABELS[$newScope] ?? $newScope),
            ];
        }

        foreach (array_keys(RbacCatalog::moduleMeta()) as $module) {
            $before = $oldModuleScopes[$module] ?? null;
            $after = $newModuleScopes[$module] ?? null;
            if ($before !== $after) {
                $fromLabel = $before ? (Role::SCOPE_SHORT_LABELS[$before] ?? $before) : 'Default';
                $toLabel = $after ? (Role::SCOPE_SHORT_LABELS[$after] ?? $after) : 'Default';
                $changes[] = ['type' => 'Changed', 'label' => "{$module} scope: {$fromLabel} → {$toLabel}"];
            }
        }

        foreach (array_diff($newPermissionIds, $oldPermissionIds) as $id) {
            if ($perm = $allPermissions->get($id)) {
                $changes[] = ['type' => 'Added', 'label' => "{$perm->module}: {$perm->label}"];
            }
        }
        foreach (array_diff($oldPermissionIds, $newPermissionIds) as $id) {
            if ($perm = $allPermissions->get($id)) {
                $changes[] = ['type' => 'Removed', 'label' => "{$perm->module}: {$perm->label}"];
            }
        }

        return $changes;
    }

    private function generateUniqueSlug(string $name): string
    {
        $base = Str::slug($name, '_') ?: 'custom_role';
        $slug = $base;
        $suffix = 2;

        while (Role::query()->where('slug', $slug)->exists()) {
            $slug = $base.'_'.$suffix++;
        }

        return $slug;
    }
}
