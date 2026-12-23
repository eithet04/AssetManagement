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
}
