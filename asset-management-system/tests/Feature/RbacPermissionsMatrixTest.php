<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\Navigation;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RbacPermissionsMatrixTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_custom_storekeeper_role_and_enforce_permissions(): void
    {
        $this->seed(RoleSeeder::class);

        $adminRole = Role::query()->where('slug', User::ROLE_ADMIN)->sole();
        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);

        // 1. Admin opens Roles & Permissions list and creates a custom "Storekeeper" role.
        $this->actingAs($admin)
            ->get(route('admin.roles'))
            ->assertOk()
            ->assertSeeText('Roles & permissions');

        $this->actingAs($admin)
            ->post(route('admin.roles.store'), [
                'name' => 'Storekeeper',
                'description' => 'Manages warehouse consumable stock only.',
                'data_scope' => Role::SCOPE_ALL,
            ])
            ->assertRedirect();

        $storekeeperRole = Role::query()->where('slug', 'storekeeper')->sole();
        $this->assertFalse($storekeeperRole->is_system);

        // 2. Grant only consumables.view + consumables.manage via the Checkbox Matrix.
        $consumablePermissionIds = Permission::query()
            ->whereIn('slug', ['consumables.view', 'consumables.manage'])
            ->pluck('id')
            ->all();

        $this->actingAs($admin)
            ->put(route('admin.roles.update', $storekeeperRole), [
                'name' => 'Storekeeper',
                'description' => 'Manages warehouse consumable stock only.',
                'data_scope' => Role::SCOPE_ALL,
                'permissions' => $consumablePermissionIds,
            ])
            ->assertRedirect(route('admin.roles.edit', $storekeeperRole))
            ->assertSessionHasNoErrors();

        $storekeeper = User::factory()->create([
            'role_id' => $storekeeperRole->id,
            'is_active' => true,
        ]);

        // 3. Storekeeper lands on consumables, can open Consumables, and is blocked from Assets & Admin!
        $this->assertSame('operations.consumables.index', $storekeeper->dashboardRoute());

        $this->actingAs($storekeeper)
            ->get(route('operations.consumables.index'))
            ->assertOk();

        $this->actingAs($storekeeper)
            ->get(route('operations.assets'))
            ->assertForbidden();

        $this->actingAs($storekeeper)
            ->get(route('admin.roles'))
            ->assertForbidden();

        // Sidebar for Storekeeper reflects granted permissions dynamically.
        $labels = collect(Navigation::for($storekeeper))
            ->flatMap(fn (array $entry) => $entry['type'] === 'group' ? array_column($entry['items'], 'label') : [$entry['label']])
            ->all();
        $this->assertContains('Consumable inventory', $labels);
        $this->assertNotContains('Asset register', $labels);
        $this->assertNotContains('Roles & permissions', $labels);
    }

    public function test_custom_department_scoped_role_and_role_deletion_guards(): void
    {
        $this->seed(RoleSeeder::class);

        $adminRole = Role::query()->where('slug', User::ROLE_ADMIN)->sole();
        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);

        // Built-in system roles cannot be deleted.
        $managerRole = Role::query()->where('slug', User::ROLE_MANAGER)->sole();
        $this->actingAs($admin)
            ->delete(route('admin.roles.destroy', $managerRole))
            ->assertSessionHasErrors('role');

        // Administrator always keeps full permissions even if an empty permissions array is posted.
        $this->actingAs($admin)
            ->put(route('admin.roles.update', $adminRole), [
                'name' => 'Administrator',
                'data_scope' => Role::SCOPE_OWN,
                'permissions' => [],
            ])
            ->assertRedirect(route('admin.roles.edit', $adminRole));

        $adminRole->refresh();
        $this->assertSame(Role::SCOPE_ALL, $adminRole->data_scope);
        $this->assertTrue($admin->fresh()->hasPermission('admin.manage'));

        // Create a custom department-scoped Branch Manager role.
        $this->actingAs($admin)
            ->post(route('admin.roles.store'), [
                'name' => 'Branch Manager',
                'data_scope' => Role::SCOPE_DEPARTMENT,
            ])
            ->assertRedirect();

        $branchManagerRole = Role::query()->where('slug', 'branch_manager')->sole();
        $peoplePermId = Permission::query()->where('slug', 'people.view')->value('id');
        $this->actingAs($admin)
            ->put(route('admin.roles.update', $branchManagerRole), [
                'name' => 'Branch Manager',
                'data_scope' => Role::SCOPE_DEPARTMENT,
                'permissions' => [$peoplePermId],
            ])
            ->assertSessionHasNoErrors();

        $department = Department::query()->create(['code' => 'OPS', 'name' => 'Operations']);
        $branchManager = User::factory()->create([
            'role_id' => $branchManagerRole->id,
            'is_active' => true,
        ]);
        $employee = Employee::createForUser($branchManager);
        $employee->update(['department_id' => $department->id]);

        $this->assertTrue($branchManager->isDepartmentScoped());
        $this->actingAs($branchManager)
            ->get(route('operations.people'))
            ->assertOk();

        // Cannot delete a custom role while users are assigned to it.
        $this->actingAs($admin)
            ->delete(route('admin.roles.destroy', $branchManagerRole))
            ->assertSessionHasErrors('role');

        // Once user is reassigned, the custom role can be deleted cleanly.
        $branchManager->update(['role_id' => $managerRole->id]);
        $this->actingAs($admin)
            ->delete(route('admin.roles.destroy', $branchManagerRole))
            ->assertRedirect(route('admin.roles'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('roles', ['id' => $branchManagerRole->id]);
    }

    public function test_per_module_scope_overrides_copy_role_compare_matrix_and_history(): void
    {
        $this->seed(RoleSeeder::class);

        $adminRole = Role::query()->where('slug', User::ROLE_ADMIN)->sole();
        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);
        $managerRole = Role::query()->where('slug', User::ROLE_MANAGER)->sole();

        $assetsViewId = Permission::query()->where('slug', 'assets.view')->value('id');
        $assignmentsViewId = Permission::query()->where('slug', 'assignments.view')->value('id');
        $requestsReviewId = Permission::query()->where('slug', 'requests.review')->value('id');

        // 1. Update Manager so default scope is Department, Assets overrides to All company,
        // and Daily Operations explicitly matches default (should be normalized/dropped).
        $this->actingAs($admin)
            ->put(route('admin.roles.update', $managerRole), [
                'name' => 'Manager',
                'description' => 'Approves department requests and monitors company assets.',
                'data_scope' => Role::SCOPE_DEPARTMENT,
                'module_scopes' => [
                    'Assets' => Role::SCOPE_ALL,
                    'Daily Operations' => Role::SCOPE_DEPARTMENT,
                    'Administration' => Role::SCOPE_OWN, // fixed-scope module must be ignored
                ],
                'permissions' => [$assetsViewId, $assignmentsViewId, $requestsReviewId],
            ])
            ->assertRedirect(route('admin.roles.edit', $managerRole))
            ->assertSessionHasNoErrors();

        $managerRole->refresh();
        $this->assertSame(['Assets' => Role::SCOPE_ALL], $managerRole->module_scopes);
        $this->assertSame(1, $managerRole->moduleScopeOverrideCount());
        $this->assertSame(Role::SCOPE_ALL, $managerRole->effectiveScopeForModule('Assets'));
        $this->assertSame(Role::SCOPE_DEPARTMENT, $managerRole->effectiveScopeForModule('Daily Operations'));
        $this->assertSame(Role::SCOPE_ALL, $managerRole->effectiveScopeForModule('Administration'));

        $manager = User::factory()->create(['role_id' => $managerRole->id, 'is_active' => true]);
        $this->assertSame(Role::SCOPE_ALL, $manager->dataScope('Assets'));
        $this->assertFalse($manager->isDepartmentScoped('Assets'));
        $this->assertSame(Role::SCOPE_DEPARTMENT, $manager->dataScope('Daily Operations'));
        $this->assertTrue($manager->isDepartmentScoped('Daily Operations'));

        // 2. Roles list page shows Compare roles tab and "1 module differs" note.
        $this->actingAs($admin)
            ->get(route('admin.roles'))
            ->assertOk()
            ->assertSeeText('Compare roles')
            ->assertSeeText('1 module differs');

        // 3. Role edit page renders Employees, History (with audit diff), and Review changes controls.
        $this->actingAs($admin)
            ->get(route('admin.roles.edit', $managerRole))
            ->assertOk()
            ->assertSeeText('Employees (1)')
            ->assertSeeText('History')
            ->assertSeeText('Access level')
            ->assertSeeText('Default scope')
            ->assertSeeText('Assets scope: Default → All company')
            ->assertSeeText($manager->name);

        // 4. Clearing the override sets module_scopes back to null.
        $this->actingAs($admin)
            ->put(route('admin.roles.update', $managerRole), [
                'name' => 'Manager',
                'description' => 'Approves department requests.',
                'data_scope' => Role::SCOPE_DEPARTMENT,
                'module_scopes' => [
                    'Assets' => '',
                ],
                'permissions' => [$assetsViewId, $assignmentsViewId, $requestsReviewId],
            ])
            ->assertSessionHasNoErrors();

        $managerRole->refresh();
        $this->assertNull($managerRole->module_scopes);
        $this->assertSame(Role::SCOPE_DEPARTMENT, $manager->fresh()->dataScope('Assets'));

        // 5. Re-apply override, then create a new role using "Start from" (copy_from_role_id).
        $this->actingAs($admin)
            ->put(route('admin.roles.update', $managerRole), [
                'name' => 'Manager',
                'description' => 'Approves department requests.',
                'data_scope' => Role::SCOPE_DEPARTMENT,
                'module_scopes' => ['Assets' => Role::SCOPE_ALL],
                'permissions' => [$assetsViewId, $assignmentsViewId, $requestsReviewId],
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)
            ->post(route('admin.roles.store'), [
                'name' => 'Regional Manager',
                'data_scope' => Role::SCOPE_DEPARTMENT,
                'copy_from_role_id' => $managerRole->id,
            ])
            ->assertRedirect();

        $copied = Role::query()->where('slug', 'regional_manager')->sole();
        $this->assertSame(Role::SCOPE_DEPARTMENT, $copied->data_scope);
        $this->assertSame(['Assets' => Role::SCOPE_ALL], $copied->module_scopes);
        $this->assertEqualsCanonicalizing(
            [$assetsViewId, $assignmentsViewId, $requestsReviewId],
            $copied->permissions()->pluck('permissions.id')->map('intval')->all()
        );
    }

    public function test_update_role_rejects_unknown_module_scope_key(): void
    {
        $this->seed(RoleSeeder::class);

        $adminRole = Role::query()->where('slug', User::ROLE_ADMIN)->sole();
        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);
        $managerRole = Role::query()->where('slug', User::ROLE_MANAGER)->sole();

        $this->actingAs($admin)
            ->put(route('admin.roles.update', $managerRole), [
                'name' => 'Manager',
                'data_scope' => Role::SCOPE_DEPARTMENT,
                'module_scopes' => ['UnknownModule' => Role::SCOPE_ALL],
                'permissions' => [],
            ])
            ->assertSessionHasErrors('module_scopes');
    }
}
