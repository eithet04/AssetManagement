<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\RbacCatalog;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Manages system & custom roles and their dynamic RBAC permission checkbox matrix.
 */
class RoleController extends Controller
{
    public function index(): View
    {
        RbacCatalog::syncDefaults();

        $roles = Role::query()
            ->withCount(['users', 'permissions'])
            ->orderByDesc('is_system')
            ->orderBy('name')
            ->get();

        return view('admin.management', [
            'section' => 'roles',
            'pageTitle' => 'Roles & permissions',
            'roles' => $roles,
            'scopeOptions' => Role::SCOPES,
            'totalPermissions' => Permission::query()->count(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        RbacCatalog::syncDefaults();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120', $this->uniqueNameRule()],
            'description' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
            'data_scope' => ['required', Rule::in(array_keys(Role::SCOPES))],
            'copy_from_role_id' => ['nullable', 'integer', 'exists:roles,id'],
        ]);

        $name = trim($validated['name']);
        $role = Role::query()->create([
            'name' => $name,
            'slug' => $this->generateUniqueSlug($name),
            'description' => filled($validated['description'] ?? null) ? trim((string) $validated['description']) : null,
            'data_scope' => $validated['data_scope'],
            'is_system' => false,
            'home_route' => null,
        ]);

        if (! empty($validated['copy_from_role_id'])) {
            $sourceRole = Role::query()->with('permissions')->find($validated['copy_from_role_id']);
            if ($sourceRole) {
                $role->permissions()->sync($sourceRole->permissions->pluck('id')->all());
            }
        }

        return to_route('admin.roles.edit', $role)
            ->with('status', "Role \"{$role->name}\" created. Configure its permissions below.");
    }

    public function edit(Role $role): View
    {
        RbacCatalog::syncDefaults();

        $permissionsByModule = Permission::query()
            ->ordered()
            ->get()
            ->groupBy('module');

        $grantedIds = $role->slug === User::ROLE_ADMIN
            ? Permission::query()->pluck('id')->all()
            : $role->permissions()->pluck('permissions.id')->all();

        return view('admin.role-permissions', [
            'role' => $role->loadCount('users'),
            'permissionsByModule' => $permissionsByModule,
            'grantedIds' => array_map('intval', $grantedIds),
            'scopeOptions' => Role::SCOPES,
            'isProtectedAdmin' => $role->slug === User::ROLE_ADMIN,
        ]);
    }

    public function update(Request $request, Role $role): RedirectResponse
    {
        $isProtectedAdmin = $role->slug === User::ROLE_ADMIN;
        $isSystemRole = (bool) $role->is_system;

        $rules = [
            'description' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
            'data_scope' => ['required', Rule::in(array_keys(Role::SCOPES))],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['integer', 'exists:permissions,id'],
        ];

        if (! $isSystemRole) {
            $rules['name'] = ['required', 'string', 'max:120', $this->uniqueNameRule($role)];
        }

        $validated = $request->validate($rules);

        $role->update([
            'name' => $isSystemRole ? $role->name : trim($validated['name']),
            'description' => filled($validated['description'] ?? null) ? trim((string) $validated['description']) : null,
            'data_scope' => $isProtectedAdmin ? Role::SCOPE_ALL : $validated['data_scope'],
        ]);

        if ($isProtectedAdmin) {
            // Administrator always retains every system permission so the workspace can never be locked out.
            $role->permissions()->sync(Permission::query()->pluck('id')->all());
        } else {
            $permissionIds = array_values(array_unique(array_map('intval', $validated['permissions'] ?? [])));
            $role->permissions()->sync($permissionIds);
        }

        $role->clearPermissionCache();

        return to_route('admin.roles.edit', $role)
            ->with('status', "Permissions updated for \"{$role->name}\".");
    }

    public function destroy(Role $role): RedirectResponse
    {
        if ($role->is_system) {
            throw ValidationException::withMessages([
                'role' => 'Built-in system roles cannot be deleted. You can still customize their permissions.',
            ]);
        }

        if ($role->users()->exists()) {
            throw ValidationException::withMessages([
                'role' => 'Reassign employees using this role before deleting it.',
            ]);
        }

        $name = $role->name;
        $role->delete();

        return to_route('admin.roles')
            ->with('status', "Role \"{$name}\" deleted.");
    }

    private function uniqueNameRule(?Role $ignore = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($ignore): void {
            $exists = Role::query()
                ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $value))])
                ->when($ignore, fn ($query) => $query->whereKeyNot($ignore->getKey()))
                ->exists();

            if ($exists) {
                $fail('A role with this name already exists.');
            }
        };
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
