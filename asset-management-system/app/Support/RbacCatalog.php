<?php

namespace App\Support;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Single source of truth for system permission definitions and built-in role defaults.
 *
 * Developers adding a new feature only need to register a permission slug here,
 * check it via `$user->hasPermission('module.action')`, and it will automatically
 * appear in the Admin Roles & Permissions Matrix UI.
 */
final class RbacCatalog
{
    /**
     * Module presentation metadata, descriptions, icons, tones, and fixed-scope flags.
     *
     * @return array<string, array{description: string, icon: string, tone: string, fixed_scope: ?string}>
     */
    public static function moduleMeta(): array
    {
        return [
            'Assets' => ['description' => 'Asset register, stock & condition', 'icon' => 'assets', 'tone' => 'blue', 'fixed_scope' => null],
            'Daily Operations' => ['description' => 'Assignments, returns, transfers & requests', 'icon' => 'assignments', 'tone' => 'indigo', 'fixed_scope' => null],
            'Maintenance' => ['description' => 'Reports, inspections & repairs', 'icon' => 'maintenance', 'tone' => 'amber', 'fixed_scope' => null],
            'Purchases & Consumables' => ['description' => 'Purchasing & consumable stock', 'icon' => 'purchases', 'tone' => 'emerald', 'fixed_scope' => null],
            'Verification & Disposal' => ['description' => 'Physical checks & write-off', 'icon' => 'disposals', 'tone' => 'rose', 'fixed_scope' => null],
            'People & Reports' => ['description' => 'Employee directory, reports & audit logs', 'icon' => 'reports', 'tone' => 'violet', 'fixed_scope' => null],
            'Administration' => ['description' => 'Employees, roles, master data & settings', 'icon' => 'settings', 'tone' => 'slate', 'fixed_scope' => Role::SCOPE_ALL],
        ];
    }

    /**
     * Access tier (1=View, 2=Manage, 3=Full) and optional parent-view dependency per permission slug.
     *
     * @return array<string, array{tier: int, requires: ?string}>
     */
    public static function permissionUiMeta(): array
    {
        return [
            // Assets
            'assets.view' => ['tier' => 1, 'requires' => null],
            'assets.status' => ['tier' => 2, 'requires' => 'assets.view'],
            'assets.manage' => ['tier' => 3, 'requires' => 'assets.view'],

            // Daily Operations
            'assignments.view' => ['tier' => 1, 'requires' => null],
            'requests.own' => ['tier' => 1, 'requires' => null],
            'assignments.manage' => ['tier' => 2, 'requires' => 'assignments.view'],
            'returns.manage' => ['tier' => 2, 'requires' => 'assignments.view'],
            'transfers.manage' => ['tier' => 2, 'requires' => 'assignments.view'],
            'requests.review' => ['tier' => 3, 'requires' => 'assignments.view'],

            // Maintenance
            'maintenance.view' => ['tier' => 1, 'requires' => null],
            'maintenance.report' => ['tier' => 1, 'requires' => null],
            'maintenance.inspect' => ['tier' => 2, 'requires' => 'maintenance.view'],
            'maintenance.manage' => ['tier' => 3, 'requires' => 'maintenance.view'],

            // Purchases & Consumables
            'consumables.view' => ['tier' => 1, 'requires' => null],
            'consumables.manage' => ['tier' => 2, 'requires' => 'consumables.view'],
            'purchases.manage' => ['tier' => 3, 'requires' => null],

            // Verification & Disposal
            'verification.manage' => ['tier' => 2, 'requires' => null],
            'disposals.manage' => ['tier' => 3, 'requires' => null],

            // People & Reports
            'people.view' => ['tier' => 1, 'requires' => null],
            'reports.view' => ['tier' => 1, 'requires' => null],
            'audit.view' => ['tier' => 1, 'requires' => null],

            // Administration
            'admin.manage' => ['tier' => 3, 'requires' => null],
        ];
    }

    /**
     * Human-readable labels for standard module access tiers.
     *
     * @var array<int, string>
     */
    public const TIER_LABELS = [
        0 => 'None',
        1 => 'View',
        2 => 'Manage',
        3 => 'Full',
    ];

    /**
     * Master list of permissions grouped by module for the Admin Checkbox Matrix.
     *
     * @return list<array{slug: string, module: string, action: string, label: string, description: string, sort_order: int}>
     */
    public static function permissionDefinitions(): array
    {
        return [
            // Assets & Catalog
            ['slug' => 'assets.view', 'module' => 'Assets', 'action' => 'view', 'label' => 'View assets & stock', 'description' => 'Open Asset Register, Stock by Model, and asset detail pages.', 'sort_order' => 10],
            ['slug' => 'assets.manage', 'module' => 'Assets', 'action' => 'manage', 'label' => 'Register & edit assets', 'description' => 'Register new assets, edit asset records, and manage Items, Brands, Suppliers, Disposal Methods, and Problem Types.', 'sort_order' => 20],
            ['slug' => 'assets.status', 'module' => 'Assets', 'action' => 'status', 'label' => 'Update asset condition', 'description' => 'Open Status & Condition and update asset condition notes.', 'sort_order' => 30],

            // Daily Operations
            ['slug' => 'assignments.view', 'module' => 'Daily Operations', 'action' => 'view', 'label' => 'View assignments & returns', 'description' => 'View current assignments, assignment history, and return records.', 'sort_order' => 40],
            ['slug' => 'assignments.manage', 'module' => 'Daily Operations', 'action' => 'manage', 'label' => 'Assign assets', 'description' => 'Assign available assets to employees or locations.', 'sort_order' => 50],
            ['slug' => 'returns.manage', 'module' => 'Daily Operations', 'action' => 'manage', 'label' => 'Record returns', 'description' => 'Process returned assets and update post-return condition.', 'sort_order' => 60],
            ['slug' => 'transfers.manage', 'module' => 'Daily Operations', 'action' => 'manage', 'label' => 'Transfer assets', 'description' => 'Transfer assets between employees and locations.', 'sort_order' => 70],
            ['slug' => 'requests.review', 'module' => 'Daily Operations', 'action' => 'approve', 'label' => 'Review & fulfill requests', 'description' => 'Approve, reject, or fulfill employee asset requests.', 'sort_order' => 80],
            ['slug' => 'requests.own', 'module' => 'Daily Operations', 'action' => 'create', 'label' => 'Submit own requests', 'description' => 'Create and track personal asset requests.', 'sort_order' => 90],

            // Maintenance
            ['slug' => 'maintenance.view', 'module' => 'Maintenance', 'action' => 'view', 'label' => 'View maintenance', 'description' => 'View maintenance tasks and maintenance detail records.', 'sort_order' => 100],
            ['slug' => 'maintenance.manage', 'module' => 'Maintenance', 'action' => 'manage', 'label' => 'Approve & complete maintenance', 'description' => 'Approve/reject maintenance requests, mark under maintenance, and restore final condition.', 'sort_order' => 110],
            ['slug' => 'maintenance.inspect', 'module' => 'Maintenance', 'action' => 'inspect', 'label' => 'Inspect maintainable assets', 'description' => 'Open technician asset views and record technical condition inspections.', 'sort_order' => 120],
            ['slug' => 'maintenance.report', 'module' => 'Maintenance', 'action' => 'create', 'label' => 'Report asset problems', 'description' => 'Submit maintenance problem reports for assigned or department assets.', 'sort_order' => 130],

            // Purchases & Consumables
            ['slug' => 'purchases.manage', 'module' => 'Purchases & Consumables', 'action' => 'manage', 'label' => 'Manage purchases', 'description' => 'View, record, submit, and CSV-import asset and consumable purchases.', 'sort_order' => 140],
            ['slug' => 'consumables.view', 'module' => 'Purchases & Consumables', 'action' => 'view', 'label' => 'View consumables', 'description' => 'View consumable inventory levels and consumption reports.', 'sort_order' => 150],
            ['slug' => 'consumables.manage', 'module' => 'Purchases & Consumables', 'action' => 'manage', 'label' => 'Manage consumable stock', 'description' => 'Create/edit consumables, record stock-in/out/adjustments, and import CSV.', 'sort_order' => 160],

            // Verification & Disposal
            ['slug' => 'verification.manage', 'module' => 'Verification & Disposal', 'action' => 'manage', 'label' => 'Physical verification', 'description' => 'Record physical asset verification checks.', 'sort_order' => 170],
            ['slug' => 'disposals.manage', 'module' => 'Verification & Disposal', 'action' => 'manage', 'label' => 'Dispose assets', 'description' => 'View and record final asset disposals.', 'sort_order' => 180],

            // People, Reports & Audit
            ['slug' => 'people.view', 'module' => 'People & Reports', 'action' => 'view', 'label' => 'View employee assets', 'description' => 'View the employee assets directory.', 'sort_order' => 190],
            ['slug' => 'reports.view', 'module' => 'People & Reports', 'action' => 'view', 'label' => 'View reports & history', 'description' => 'Access reports, analytics dashboards, and asset history timelines.', 'sort_order' => 200],
            ['slug' => 'audit.view', 'module' => 'People & Reports', 'action' => 'view', 'label' => 'View audit logs', 'description' => 'Inspect system audit trail logs.', 'sort_order' => 210],

            // Administration
            ['slug' => 'admin.manage', 'module' => 'Administration', 'action' => 'manage', 'label' => 'Full system administration', 'description' => 'Manage locations, departments, job titles, employees, roles & permissions, and settings.', 'sort_order' => 220],
        ];
    }

    /**
     * Default scope, home route, and permissions for the 8 built-in roles.
     *
     * @return array<string, array{data_scope: string, is_system: bool, home_route: string, permissions: list<string>}>
     */
    public static function defaultRoleSettings(): array
    {
        $allPermissions = array_column(self::permissionDefinitions(), 'slug');

        return [
            User::ROLE_ADMIN => [
                'data_scope' => Role::SCOPE_ALL,
                'is_system' => true,
                'home_route' => 'admin.dashboard',
                'permissions' => $allPermissions,
            ],
            User::ROLE_ASSET_CONTROLLER => [
                'data_scope' => Role::SCOPE_ALL,
                'is_system' => true,
                'home_route' => 'asset-controller.dashboard',
                'permissions' => [
                    'assets.view',
                    'assets.manage',
                    'assets.status',
                    'assignments.view',
                    'assignments.manage',
                    'transfers.manage',
                    'requests.review',
                    'maintenance.view',
                    'maintenance.manage',
                    'consumables.view',
                    'consumables.manage',
                    'verification.manage',
                    'disposals.manage',
                    'reports.view',
                    'audit.view',
                ],
            ],
            User::ROLE_MANAGER => [
                'data_scope' => Role::SCOPE_DEPARTMENT,
                'is_system' => true,
                'home_route' => 'manager.dashboard',
                'permissions' => [
                    'assets.view',
                    'assets.status',
                    'assignments.view',
                    'requests.review',
                    'requests.own',
                    'maintenance.report',
                    'people.view',
                    'reports.view',
                    'audit.view',
                ],
            ],
            User::ROLE_IT_TECHNICIAN => [
                'data_scope' => Role::SCOPE_ALL,
                'is_system' => true,
                'home_route' => 'it.dashboard',
                'permissions' => [
                    'assets.view',
                    'maintenance.view',
                    'maintenance.inspect',
                    'audit.view',
                ],
            ],
            User::ROLE_HR_ADMIN_STAFF => [
                'data_scope' => Role::SCOPE_ALL,
                'is_system' => true,
                'home_route' => 'operations.people',
                'permissions' => [
                    'people.view',
                    'maintenance.report',
                    'audit.view',
                ],
            ],
            User::ROLE_FINANCE_OFFICER => [
                'data_scope' => Role::SCOPE_ALL,
                'is_system' => true,
                'home_route' => 'operations.purchases',
                'permissions' => [
                    'purchases.manage',
                    'consumables.view',
                    'maintenance.report',
                    'reports.view',
                    'audit.view',
                ],
            ],
            User::ROLE_MANAGEMENT_VIEWER => [
                'data_scope' => Role::SCOPE_ALL,
                'is_system' => true,
                'home_route' => 'viewer.dashboard',
                'permissions' => [
                    'assets.view',
                    'reports.view',
                ],
            ],
            User::ROLE_EMPLOYEE => [
                'data_scope' => Role::SCOPE_OWN,
                'is_system' => true,
                'home_route' => 'employee.dashboard',
                'permissions' => [
                    'requests.own',
                    'maintenance.report',
                    'audit.view',
                ],
            ],
        ];
    }

    /**
     * Fallback permission list for a built-in role slug (used when a test creates a Role row
     * directly without running RoleSeeder).
     *
     * @return list<string>
     */
    public static function defaultPermissionsForSlug(?string $slug): array
    {
        return self::defaultRoleSettings()[$slug]['permissions'] ?? [];
    }

    /**
     * Idempotently upsert all permission rows and initialize built-in role assignments
     * without overwriting any manual customizations an administrator already saved.
     */
    public static function syncDefaults(bool $resetExistingBuiltInRoles = false): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('role_permissions')) {
            return;
        }

        $now = now();
        foreach (self::permissionDefinitions() as $definition) {
            DB::table('permissions')->updateOrInsert(
                ['slug' => $definition['slug']],
                [
                    'module' => $definition['module'],
                    'action' => $definition['action'],
                    'label' => $definition['label'],
                    'description' => $definition['description'],
                    'sort_order' => $definition['sort_order'],
                    'updated_at' => $now,
                    'created_at' => $now,
                ],
            );
        }

        if (! Schema::hasTable('roles')) {
            return;
        }

        $permissionIdsBySlug = Permission::query()->pluck('id', 'slug')->all();

        foreach (self::defaultRoleSettings() as $slug => $settings) {
            $role = Role::query()->where('slug', $slug)->first();
            if (! $role) {
                continue;
            }

            $alreadyConfigured = DB::table('role_permissions')
                ->where('role_id', $role->id)
                ->exists();

            if (! $alreadyConfigured || $resetExistingBuiltInRoles) {
                $role->update([
                    'data_scope' => $settings['data_scope'],
                    'is_system' => $settings['is_system'],
                    'home_route' => $settings['home_route'],
                ]);

                $ids = array_values(array_filter(array_map(
                    fn (string $permSlug) => $permissionIdsBySlug[$permSlug] ?? null,
                    $settings['permissions'],
                )));

                $role->permissions()->sync($ids);
            } elseif (! $role->is_system) {
                $role->update([
                    'is_system' => $settings['is_system'],
                    'home_route' => $role->home_route ?: $settings['home_route'],
                ]);
            }
        }
    }
}
