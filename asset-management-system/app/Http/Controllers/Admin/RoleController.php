<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreRoleRequest;
use App\Http\Requests\Admin\UpdateRoleRequest;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Admin\RolePermissionService;
use App\Support\RbacCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Manages system & custom roles, the role comparison matrix, per-module scopes,
 * collapsible permission editor, assigned employees list, and role audit history.
 */
class RoleController extends Controller
{
    public function __construct(private readonly RolePermissionService $roles) {}

    public function index(): View
    {
        RbacCatalog::syncDefaults();

        $roles = Role::query()
            ->with('permissions:id,slug')
            ->withCount(['users', 'permissions'])
            ->orderByDesc('is_system')
            ->orderBy('name')
            ->get();

        $modules = array_keys(RbacCatalog::moduleMeta());
        $compareLevels = [];
        foreach ($roles as $role) {
            $slugs = $role->slug === User::ROLE_ADMIN
                ? array_column(RbacCatalog::permissionDefinitions(), 'slug')
                : $role->permissions->pluck('slug')->all();

            foreach ($modules as $module) {
                $compareLevels[$role->id][$module] = $role->moduleAccessLevel($module, $slugs);
            }
        }

        return view('admin.management', [
            'section' => 'roles',
            'pageTitle' => 'Roles & permissions',
            'roles' => $roles,
            'scopeOptions' => Role::SCOPE_SHORT_LABELS,
            'totalPermissions' => Permission::query()->count(),
            'moduleMeta' => RbacCatalog::moduleMeta(),
            'compareLevels' => $compareLevels,
            'tierLabels' => RbacCatalog::TIER_LABELS,
        ]);
    }

    public function store(StoreRoleRequest $request): RedirectResponse
    {
        $role = $this->roles->create($request->validated(), $request->user(), $request);

        return to_route('admin.roles.edit', $role)
            ->with('status', "Role \"{$role->name}\" created. Configure its permissions below.");
    }

    public function edit(Role $role): View
    {
        RbacCatalog::syncDefaults();

        $grantedIds = $role->slug === User::ROLE_ADMIN
            ? Permission::query()->pluck('id')->all()
            : $role->permissions()->pluck('permissions.id')->all();

        $roleEmployees = $role->users()
            ->with(['employee.department', 'employee.jobTitle'])
            ->orderBy('name')
            ->get();

        $roleHistory = AuditLog::query()
            ->with('actor')
            ->where('subject_type', Role::class)
            ->where('subject_id', (string) $role->id)
            ->latest('created_at')
            ->limit(30)
            ->get();

        return view('admin.role-permissions', [
            'role' => $role->loadCount('users'),
            'permissionsByModule' => Permission::query()->ordered()->get()->groupBy('module'),
            'grantedIds' => array_map('intval', $grantedIds),
            'scopeOptions' => Role::SCOPE_SHORT_LABELS,
            'moduleMeta' => RbacCatalog::moduleMeta(),
            'permissionUiMeta' => RbacCatalog::permissionUiMeta(),
            'tierLabels' => RbacCatalog::TIER_LABELS,
            'isProtectedAdmin' => $role->slug === User::ROLE_ADMIN,
            'roleEmployees' => $roleEmployees,
            'roleHistory' => $roleHistory,
        ]);
    }

    public function update(UpdateRoleRequest $request, Role $role): RedirectResponse
    {
        $this->roles->update($role, $request->validated(), $request->user(), $request);

        return to_route('admin.roles.edit', $role)
            ->with('status', "Permissions updated for \"{$role->name}\".");
    }

    public function destroy(Role $role): RedirectResponse
    {
        $name = $this->roles->delete($role);

        return to_route('admin.roles')->with('status', "Role \"{$name}\" deleted.");
    }
}
