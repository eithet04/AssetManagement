<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Category;
use App\Models\ConsumableItem;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Location;
use App\Models\MaintenanceRecord;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_items_show_consumable_units_separately_from_registered_assets(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $consumable = Category::query()->create(['code' => 'AA-BAT', 'name' => 'AA batteries']);
        ConsumableItem::query()->create([
            'item_id' => $consumable->id,
            'category_id' => $consumable->id,
            'unit_of_measure' => 'pack',
            'current_stock' => 10,
        ]);

        $response = $this->actingAs($admin)->get(route('operations.categories'));

        $response->assertOk()->assertSeeText('Consumable units');
        $row = $response->viewData('categories')->firstWhere('id', $consumable->id);
        $this->assertSame(0, $row->assets_count);
        $this->assertSame(10, (int) $row->consumable_stock);
        $response->assertSeeInOrder(['AA batteries', '0', '10']);
    }

    public function test_admin_can_filter_users_by_search_role_department_and_access(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $role = Role::query()->firstOrCreate(['slug' => User::ROLE_EMPLOYEE], ['name' => 'Employee']);
        $department = Department::query()->create(['code' => 'FILTER-DEPT', 'name' => 'Filter users department']);
        $target = User::factory()->create(['role_id' => $role->id, 'name' => 'Nora Filter', 'email' => 'nora.filter@gmail.com', 'is_active' => false]);
        Employee::createForUser($target)->update(['employee_code' => 'FILTER-001', 'department_id' => $department->id]);
        $other = User::factory()->create(['role_id' => $role->id, 'name' => 'Other Person', 'is_active' => true]);
        $otherDepartment = Department::query()->create(['code' => 'OTHER-DEPT', 'name' => 'Other department']);
        $sameSearch = User::factory()->create(['role_id' => $role->id, 'name' => 'Nora Elsewhere', 'is_active' => false]);
        Employee::createForUser($sameSearch)->update(['employee_code' => 'FILTER-002', 'department_id' => $otherDepartment->id]);
        $this->actingAs($admin)->get(route('admin.users', [
            'q' => 'filter-001', 'role_id' => $role->id,
            'department_id' => $department->id, 'access' => 'inactive',
        ]))->assertOk()->assertSeeText('Nora Filter')->assertDontSeeText('Nora Elsewhere')->assertDontSeeText('Other Person')
            ->assertSeeText('Filter users department')
            ->assertSee('<th>Department</th>', false)
            ->assertDontSee('<th>Location</th>', false)
            ->assertSee('name="department_id"', false)
            ->assertSee('name="access"', false)
            ->assertViewHas('users', fn ($users) => $users->count() === 1 && $users->first()->is($target));
        $this->get(route('admin.users', ['access' => 'active']))->assertOk()
            ->assertViewHas('users', fn ($users) => $users->contains('id', $admin->id) && $users->contains('id', $other->id) && ! $users->contains('id', $target->id));
    }

    public function test_user_forms_assign_and_update_department(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $role = Role::query()->firstOrCreate(['slug' => User::ROLE_EMPLOYEE], ['name' => 'Employee']);
        $first = Department::query()->create(['code' => 'FIRST-DEP', 'name' => 'First department']);
        $second = Department::query()->create(['code' => 'SECOND-DEP', 'name' => 'Second department']);

        $this->actingAs($admin)->get(route('admin.users'))
            ->assertOk()
            ->assertSee('id="field-add-user-department-id"', false)
            ->assertDontSee('id="field-add-user-location-id"', false);

        $this->post(route('admin.users.store'), [
            'name' => 'Department User',
            'email' => 'department.user@gmail.com',
            'role_id' => $role->id,
            'department_id' => $first->id,
            'password' => 'Secure-password1!',
            'password_confirmation' => 'Secure-password1!',
        ])->assertRedirect(route('admin.users'))->assertSessionHasNoErrors();

        $user = User::query()->where('email', 'department.user@gmail.com')->firstOrFail();
        $this->assertSame($first->id, $user->employee?->department_id);
        $this->get(route('admin.users'))
            ->assertSee('id="field-edit-user-'.$user->id.'-department-id"', false)
            ->assertDontSee('id="field-edit-user-'.$user->id.'-location-id"', false);

        $this->put(route('admin.users.update', $user), [
            'role_id' => $role->id,
            'is_active' => '1',
            'department_id' => $second->id,
        ])->assertRedirect(route('admin.users'))->assertSessionHasNoErrors();

        $this->assertSame($second->id, $user->employee->fresh()->department_id);
    }

    public function test_each_management_link_opens_a_page_with_only_its_section(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);

        foreach ([
            'admin.locations' => ['Locations', 'Add location', 'Add category'],
            'admin.departments' => ['Departments', 'Add department', 'Add category'],
            'admin.users' => ['Employees', 'Add employee', 'Add category'],
            'admin.settings' => ['Settings', 'Save settings', 'Add category'],
        ] as $route => [$heading, $expectedContent, $absentContent]) {
            $this->actingAs($admin)
                ->get(route($route))
                ->assertOk()
                ->assertSeeText($heading)
                ->assertSeeText($expectedContent)
                ->assertSee('data-nav-group="administration"', false)
                ->assertDontSeeText($absentContent);
        }

        $this->actingAs($admin)->get(route('admin.users'))
            ->assertSee('href="'.route('admin.departments').'"', false);

        $this->actingAs($admin)->get(route('admin.departments'))
            ->assertSee('href="'.route('admin.departments').'"', false)
            ->assertSee('aria-current="page"', false);

        // Phase 3: Categories and Maintenance were merged into the operations pages.
        $this->actingAs($admin)->get(route('admin.categories'))->assertRedirect(route('operations.categories'));
        $this->actingAs($admin)->get(route('admin.maintenance'))->assertRedirect(route('operations.maintenance'));
        $this->actingAs($admin)->get(route('operations.categories'))
            ->assertOk()->assertSeeText('Items')->assertSeeText('Add item');
        $this->actingAs($admin)->get(route('operations.maintenance'))
            ->assertOk()->assertSeeText('Pending requests');
    }

    public function test_admin_can_create_update_and_archive_categories(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);

        $this->actingAs($admin)->get(route('operations.categories'))
            ->assertOk()
            ->assertDontSee('name="code"', false)
            ->assertDontSee('name="description"', false);

        $this->actingAs($admin)->post(route('admin.categories.store'), [
            'name' => 'Tablet',
        ])->assertRedirect(route('operations.categories'));

        $category = Category::query()->where('code', 'TABLET')->firstOrFail();
        $this->actingAs($admin)->get(route('operations.categories'))
            ->assertOk()->assertSee('value="Tablet"', false)->assertSeeText('Edit');
        $this->actingAs($admin)->put(route('admin.categories.update', $category), [
            'name' => 'Tablet computers',
            'is_active' => '0',
        ])->assertRedirect(route('operations.categories'));

        $this->assertDatabaseHas('items', [
            'id' => $category->id,
            'name' => 'Tablet computers',
            'is_active' => false,
        ]);
        $this->assertSame('TABLET', $category->fresh()->code);
    }

    public function test_category_delete_archives_without_removing_existing_assets(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create(['code' => 'DELETE-CAT', 'name' => 'Delete category']);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'KEEP-CAT-ASSET',
            'name' => 'Historical asset',
            'status' => 'available',
            'condition' => 'good',
        ]);

        $this->actingAs($admin)->delete(route('admin.categories.destroy', $category))
            ->assertSessionHasErrors();

        $this->assertDatabaseHas('items', ['id' => $category->id, 'is_active' => true]);
        $this->assertDatabaseHas('assets', ['id' => $asset->id, 'category_id' => $category->id]);
    }

    public function test_admin_can_create_and_archive_locations(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $this->actingAs($admin)->post(route('admin.locations.store'), [
            'name' => 'Room 1',
            'location_type' => 'room',
        ])->assertRedirect(route('admin.locations'));

        $location = Location::query()->where('name', 'Room 1')->firstOrFail();
        $this->assertNull($location->code);
        $this->actingAs($admin)->put(route('admin.locations.update', $location), [
            'name' => 'Room 1',
            'location_type' => 'room',
            'description' => '',
            'is_active' => '0',
        ])->assertRedirect(route('admin.locations'));

        $this->assertDatabaseHas('locations', [
            'id' => $location->id,
            'is_active' => false,
        ]);
        $this->actingAs($admin)->get(route('admin.locations'))
            ->assertOk()
            ->assertDontSee('name="code"', false)
            ->assertDontSee('name="parent_id"', false)
            ->assertDontSeeText('Parent location')
            ->assertDontSeeText('Description')
            ->assertDontSeeText('Manage branches')
            ->assertSee('data-dialog-open="edit-location-', false)
            ->assertSee('id="edit-location-', false)
            ->assertSeeText('Edit')
            ->assertDontSee('data-confirm-title="Delete location?"', false);
    }

    public function test_location_delete_button_deactivates_without_removing_historical_asset_reference(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create(['code' => 'LOCATION-HISTORY', 'name' => 'Location history']);
        $location = Location::query()->create(['name' => 'Historical room']);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'location_id' => $location->id,
            'asset_code' => 'LOCATION-HISTORY-ASSET',
            'name' => 'Asset with historical location',
            'status' => 'available',
            'condition' => 'good',
        ]);

        $this->actingAs($admin)->delete(route('admin.locations.destroy', $location))
            ->assertSessionHasErrors();

        $this->assertDatabaseHas('locations', [
            'id' => $location->id,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('assets', [
            'id' => $asset->id,
            'location_id' => $location->id,
        ]);
    }

    public function test_location_in_use_by_employees_cannot_be_deactivated(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $employeeUser = $this->createUserWithRole(User::ROLE_EMPLOYEE);
        $department = Department::query()->create(['code' => 'IT-TEAM', 'name' => 'IT team']);
        $location = Location::query()->create(['name' => 'Old IT location']);
        $employee = Employee::createForUser($employeeUser);
        $employee->update(['department_id' => $department->id, 'location_id' => $location->id]);

        $this->actingAs($admin)->delete(route('admin.locations.destroy', $location))
            ->assertSessionHasErrors();

        $this->assertTrue($location->fresh()->is_active);
        $this->assertSame($location->id, $employee->fresh()->location_id);
        $this->assertSame($department->id, $employee->fresh()->department_id);
        $this->actingAs($employeeUser)->get(route('account'))
            ->assertOk()->assertSee('<dt>Department</dt>', false)->assertSeeText('IT team');
    }

    public function test_admin_can_manage_departments_without_removing_history(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);

        $this->actingAs($admin)->post(route('admin.departments.store'), [
            'name' => 'Finance',
            'description' => 'Finance team',
        ])->assertRedirect(route('admin.departments'));

        $department = Department::query()->where('name', 'Finance')->firstOrFail();
        $this->assertSame('FINANCE', $department->code);

        $this->actingAs($admin)->put(route('admin.departments.update', $department), [
            'name' => 'Finance and Accounts',
            'description' => 'Updated team',
            'is_active' => '1',
        ])->assertRedirect(route('admin.departments'));

        $this->actingAs($admin)->delete(route('admin.departments.destroy', $department))
            ->assertRedirect(route('admin.departments'));
        $this->assertDatabaseHas('departments', [
            'id' => $department->id,
            'name' => 'Finance and Accounts',
            'is_active' => false,
        ]);
    }

    public function test_user_delete_deactivates_account_and_protects_self_and_last_admin(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $employee = $this->createUserWithRole(User::ROLE_EMPLOYEE);

        $this->actingAs($admin)->get(route('admin.users'))
            ->assertOk()->assertSeeText('Edit')->assertSeeText('Deactivate');
        $this->actingAs($admin)->delete(route('admin.users.destroy', $employee))
            ->assertRedirect(route('admin.users'));
        $this->assertDatabaseHas('users', ['id' => $employee->id, 'is_active' => false]);

        $this->actingAs($admin)->from(route('admin.users'))->delete(route('admin.users.destroy', $admin))
            ->assertRedirect(route('admin.users'))
            ->assertSessionHas('error', 'You cannot deactivate your own account.');
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'is_active' => true]);
    }

    public function test_user_cannot_be_deactivated_or_reassigned_while_owning_active_maintenance_tasks(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $technician = $this->createUserWithRole(User::ROLE_IT_TECHNICIAN);
        $manager = $this->createUserWithRole(User::ROLE_MANAGER);
        $category = Category::query()->create(['code' => 'MAINT-OWNER', 'name' => 'Maintenance owner']);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'MAINT-OWNER-ASSET',
            'name' => 'Assigned repair asset',
            'status' => 'available',
            'condition' => 'under_maintenance',
        ]);
        MaintenanceRecord::query()->create([
            'asset_id' => $asset->id,
            'created_by_user_id' => $admin->id,
            'assigned_to_user_id' => $technician->id,
            'description' => 'Repair is in progress.',
            'status' => 'in_progress',
            'reported_at' => now()->subDay(),
        ]);

        $this->actingAs($admin)->from(route('admin.users'))->delete(route('admin.users.destroy', $technician))
            ->assertRedirect(route('admin.users'))
            ->assertSessionHasErrors('is_active');
        $this->put(route('admin.users.update', $technician), [
            'role_id' => $manager->role_id,
            'is_active' => true,
        ])->assertSessionHasErrors('role_id');

        $this->assertTrue($technician->fresh()->is_active);
        $this->assertSame(User::ROLE_IT_TECHNICIAN, $technician->fresh()->role?->slug);
    }

    public function test_maintenance_records_cannot_be_deleted_and_history_is_retained(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create(['code' => 'MAINT-DELETE', 'name' => 'Maintenance delete']);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'MAINT-DELETE-ASSET',
            'name' => 'Maintenance asset',
            'status' => 'available',
            'condition' => 'good',
        ]);
        $completed = MaintenanceRecord::query()->create([
            'asset_id' => $asset->id,
            'created_by_user_id' => $admin->id,
            'description' => 'Completed repair',
            'status' => 'completed',
            'reported_at' => now()->subDay(),
            'completed_at' => now(),
        ]);
        $open = MaintenanceRecord::query()->create([
            'asset_id' => $asset->id,
            'created_by_user_id' => $admin->id,
            'description' => 'Open repair',
            'status' => 'in_progress',
            'reported_at' => now(),
        ]);

        $this->actingAs($admin)->delete('/admin/maintenance/'.$open->id)->assertNotFound();
        $this->actingAs($admin)->delete('/admin/maintenance/'.$completed->id)->assertNotFound();

        $this->assertDatabaseHas('maintenance_records', ['id' => $completed->id]);
        $this->assertDatabaseHas('maintenance_records', ['id' => $open->id, 'deleted_at' => null]);
    }

    public function test_deactivated_categories_and_locations_cannot_be_used_for_new_assets(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create(['code' => 'ARCHIVED-CAT', 'name' => 'Archived category']);
        $location = Location::query()->create(['name' => 'Archived location']);
        $this->actingAs($admin)->put(route('admin.categories.update', $category), [
            'name' => $category->name,
            'is_active' => '0',
        ])->assertRedirect(route('operations.categories'));
        $this->actingAs($admin)->put(route('admin.locations.update', $location), [
            'name' => $location->name,
            'location_type' => 'office',
            'description' => '',
            'is_active' => '0',
        ])->assertRedirect(route('admin.locations'));

        $this->actingAs($admin)->post(route('admin.assets.store'), [
            'asset_code' => 'INACTIVE-CATEGORY-ASSET',
            'name' => 'Invalid category asset',
            'category_id' => $category->id,
            'location_id' => $location->id,
            'condition' => 'good',
            'status' => 'available',
        ])->assertSessionHasErrors('category_id');

        $activeCategory = Category::query()->create(['code' => 'ACTIVE-CAT', 'name' => 'Active category']);
        $this->actingAs($admin)->post(route('admin.assets.store'), [
            'asset_code' => 'INACTIVE-LOCATION-ASSET',
            'name' => 'Invalid location asset',
            'category_id' => $activeCategory->id,
            'location_id' => $location->id,
            'condition' => 'good',
            'status' => 'available',
        ])->assertSessionHasErrors('location_id');

        $this->assertDatabaseHas('items', ['id' => $category->id, 'is_active' => false]);
        $this->assertDatabaseHas('locations', ['id' => $location->id, 'is_active' => false]);
    }

    public function test_admin_can_change_user_roles_but_cannot_remove_the_last_admin(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $employee = $this->createUserWithRole(User::ROLE_EMPLOYEE);

        $managerRole = Role::query()->firstOrCreate(
            ['slug' => User::ROLE_MANAGER],
            ['name' => 'Manager'],
        );
        $this->actingAs($admin)->put(route('admin.users.update', $employee), [
            'role_id' => $managerRole->id,
            'is_active' => '1',
        ])->assertRedirect(route('admin.users'));

        $this->assertDatabaseHas('users', [
            'id' => $employee->id,
            'role_id' => $managerRole->id,
        ]);

        $this->actingAs($admin)->put(route('admin.users.update', $admin), [
            'role_id' => $admin->role_id,
            'is_active' => '0',
        ])->assertRedirect(route('admin.users'));

        $this->assertDatabaseHas('users', ['id' => $admin->id, 'is_active' => true]);
    }

    public function test_admin_can_change_a_users_gmail_address(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $employee = $this->createUserWithRole(User::ROLE_EMPLOYEE);
        $employee->update(['email' => 'old.name@gmail.com', 'password' => 'Secure-password1!']);
        Employee::createForUser($employee);
        DB::table('password_reset_tokens')->insert(['email' => 'old.name@gmail.com', 'token' => 'x', 'created_at' => now()]);

        $this->actingAs($admin)->get(route('admin.users'))->assertOk()->assertSee('value="old.name@gmail.com"', false);
        $this->actingAs($admin)->put(route('admin.users.update', $employee), [
            'email' => '  New.Name@Gmail.com ',
            'role_id' => $employee->role_id,
            'is_active' => '1',
        ])->assertRedirect(route('admin.users'))->assertSessionHasNoErrors();

        $this->assertSame('new.name@gmail.com', $employee->fresh()->email);
        $this->assertDatabaseHas('employees', ['user_id' => $employee->id, 'email' => 'new.name@gmail.com']);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'old.name@gmail.com']);
        $this->assertSame(1, $employee->notifications()->get()->where('data.title', 'Sign-in Gmail changed')->count());

        // The new address works for signing in.
        auth()->logout();
        $this->post(route('login.store'), ['identifier' => 'new.name@gmail.com', 'password' => 'Secure-password1!'])
            ->assertRedirect(route('employee.dashboard'));
    }

    public function test_a_users_gmail_must_be_a_unique_gmail_address(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $employee = $this->createUserWithRole(User::ROLE_EMPLOYEE);
        $other = $this->createUserWithRole(User::ROLE_EMPLOYEE);
        $originalEmail = $employee->email;

        foreach (['someone@yahoo.com', $other->email, '', 'not-an-email'] as $email) {
            $this->actingAs($admin)->put(route('admin.users.update', $employee), [
                'email' => $email,
                'role_id' => $employee->role_id,
                'is_active' => '1',
            ])->assertSessionHasErrors('email');
        }

        $this->assertSame($originalEmail, $employee->fresh()->email);
    }

    public function test_admin_can_assign_a_new_role_and_department_to_a_user(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $employee = $this->createUserWithRole(User::ROLE_EMPLOYEE);
        $department = Department::query()->create(['code' => 'FIN', 'name' => 'Finance']);
        $managerRole = Role::query()->firstOrCreate(
            ['slug' => User::ROLE_MANAGER],
            ['name' => 'Manager'],
        );

        $this->actingAs($admin)->get(route('admin.users'))
            ->assertOk()->assertSeeText('Manager')->assertSeeText('Department');
        $this->actingAs($admin)->put(route('admin.users.update', $employee), [
            'role_id' => $managerRole->id,
            'is_active' => '1',
            'department_id' => $department->id,
            'phone' => '09 761234567',
        ])->assertRedirect(route('admin.users'));

        $this->assertDatabaseHas('users', [
            'id' => $employee->id,
            'phone' => '+959761234567',
        ]);
        $this->assertDatabaseHas('employees', [
            'user_id' => $employee->id,
            'department_id' => $department->id,
            'phone' => '+959761234567',
        ]);
    }

    public function test_admin_can_track_maintenance_and_asset_status_history(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $technician = $this->createUserWithRole(User::ROLE_IT_TECHNICIAN);
        $category = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop']);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'AST-MAINT-1',
            'name' => 'Repair laptop',
            'condition' => 'fair',
            'status' => 'available',
        ]);

        $this->actingAs($admin)->post(route('operations.maintenance.store'), [
            'asset_id' => $asset->id,
            'description' => 'Battery needs replacement',
        ])->assertRedirect(route('operations.maintenance'));

        $record = MaintenanceRecord::query()->where('asset_id', $asset->id)->firstOrFail();
        $this->actingAs($admin)->get(route('operations.maintenance'))
            ->assertOk()->assertSeeText('Pending requests');
        $this->actingAs($admin)->put(route('operations.maintenance.approve', $record))->assertSessionHasNoErrors();

        $this->assertDatabaseHas('assets', [
            'id' => $asset->id,
            'status' => 'available', 'condition' => 'under_maintenance',
        ]);

        $this->actingAs($admin)->put(route('operations.maintenance.complete', $record), [
            'final_condition' => 'good',
            'asset_status' => 'available',
            'repair_description' => 'Replaced battery.',
            'handover_remarks' => 'Battery replaced and tested.',
            'cost' => '35.50',
        ])->assertRedirect(route('operations.maintenance'));

        $this->assertDatabaseHas('maintenance_records', [
            'id' => $record->id,
            'status' => 'completed',
            'cost' => '35.50',
        ]);
        $this->assertDatabaseHas('assets', [
            'id' => $asset->id,
            'status' => 'available',
            'condition' => 'good',
        ]);
        $this->assertDatabaseHas('asset_status_histories', [
            'asset_id' => $asset->id,
            'new_status' => 'available',
        ]);
        $this->assertDatabaseHas('asset_status_histories', [
            'asset_id' => $asset->id,
            'new_status' => 'available',
        ]);
    }

    public function test_admin_can_save_company_settings(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);

        $this->actingAs($admin)->put(route('admin.settings.update'), [
            'company_name' => 'Example Company',
            'contact_email' => 'assets@example.com',
            'phone' => '+1 555 0100',
            'timezone' => 'Asia/Yangon',
            'currency' => 'MMK',
        ])->assertRedirect(route('admin.settings'));

        $this->assertDatabaseHas('company_settings', [
            'id' => 1,
            'company_name' => 'Example Company',
            'contact_email' => 'assets@example.com',
            'timezone' => 'Asia/Yangon',
            'currency' => 'MMK',
        ]);
    }

    public function test_non_admin_cannot_access_management_or_update_settings(): void
    {
        $employee = $this->createUserWithRole(User::ROLE_EMPLOYEE);

        $this->actingAs($employee)->get(route('admin.categories'))->assertForbidden();
        $this->actingAs($employee)->put(route('admin.settings.update'))->assertForbidden();
    }

    private function createUserWithRole(string $slug): User
    {
        $role = Role::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => ucfirst($slug)],
        );

        return User::factory()->create([
            'role_id' => $role->id,
            'is_active' => true,
        ]);
    }
}
