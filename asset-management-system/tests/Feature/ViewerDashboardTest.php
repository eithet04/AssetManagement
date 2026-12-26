<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetStatusHistory;
use App\Models\Category;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Location;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ViewerDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_viewer_dashboard_shows_database_statistics_and_filterable_read_only_inventory(): void
    {
        $viewer = $this->viewer();
        $category = Category::query()->create(['code' => 'VIEW-CAT', 'name' => 'Viewer equipment']);
        $department = Department::query()->create(['code' => 'VIEW-DEPT', 'name' => 'Viewer department']);
        $location = Location::query()->create(['name' => 'Viewer office']);
        $employeeUser = User::factory()->create();
        $employee = Employee::query()->create([
            'user_id' => $employeeUser->id,
            'department_id' => $department->id,
            'employee_code' => 'VIEW-EMP-001',
            'first_name' => 'Alex',
            'last_name' => 'Holder',
            'email' => $employeeUser->email,
        ]);
        $assignedAsset = Asset::query()->create([
            'category_id' => $category->id,
            'location_id' => $location->id,
            'current_employee_id' => $employee->id,
            'asset_code' => 'VIEW-001',
            'name' => 'Viewer laptop',
            'condition' => 'good',
            'status' => 'assigned',
        ]);
        AssetAssignment::query()->create([
            'asset_id' => $assignedAsset->id,
            'employee_id' => $employee->id,
            'department_id' => $department->id,
            'assigned_at' => now(),
        ]);
        Asset::query()->create([
            'category_id' => $category->id,
            'location_id' => $location->id,
            'asset_code' => 'VIEW-002',
            'name' => 'Available monitor',
            'condition' => 'fair',
            'status' => 'available',
        ]);

        // Phase 6: counts on the dashboard, the list on Assets, the totals per place on Breakdown.
        $this->actingAs($viewer)->get(route('viewer.dashboard'))->assertOk()
            ->assertSeeText('Total assets')
            ->assertSeeText('Asset status breakdown')
            ->assertSeeText('50.0%')
            ->assertSeeText('2');
        $this->actingAs($viewer)->get(route('viewer.assets', [
            'search' => 'viewer laptop',
            'category' => $category->id,
            'department' => $department->id,
            'location' => $location->id,
            'status' => 'assigned',
            'condition' => 'good',
        ]))->assertOk()
            ->assertSeeText('Viewer laptop')
            ->assertDontSeeText('Available monitor')
            ->assertSee(route('viewer.assets.show', $assignedAsset));
        $this->actingAs($viewer)->get(route('viewer.breakdown'))->assertOk()
            ->assertSeeText('Viewer department')
            ->assertSeeText('Viewer office');
    }

    public function test_asset_details_apply_policy_to_holder_and_history_information(): void
    {
        $viewer = $this->viewer();
        $category = Category::query()->create(['code' => 'DETAIL-CAT', 'name' => 'Detail equipment']);
        $department = Department::query()->create(['code' => 'DETAIL-DEPT', 'name' => 'Detail department']);
        $holderUser = User::factory()->create(['name' => 'Private Holder Name']);
        $holder = Employee::query()->create([
            'user_id' => $holderUser->id,
            'department_id' => $department->id,
            'employee_code' => 'DETAIL-EMP-001',
            'first_name' => 'Private',
            'last_name' => 'Holder',
            'email' => $holderUser->email,
        ]);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'current_employee_id' => $holder->id,
            'asset_code' => 'DETAIL-001',
            'name' => 'Restricted holder laptop',
            'serial_number' => 'SERIAL-DETAIL-001',
            'purchase_date' => '2025-02-14',
            'status' => 'assigned',
            'condition' => 'good',
        ]);
        AssetStatusHistory::query()->create([
            'asset_id' => $asset->id,
            'old_status' => 'available',
            'new_status' => 'assigned',
            'old_condition' => 'good',
            'new_condition' => 'good',
            'changed_at' => now(),
        ]);

        $this->actingAs($viewer)->get(route('viewer.assets.show', $asset))
            ->assertOk()
            ->assertSeeText('SERIAL-DETAIL-001')
            ->assertSeeText('14 Feb 2025')
            ->assertSeeText('Asset history')
            ->assertDontSeeText('Private Holder Name');
    }

    public function test_viewer_profile_is_self_service_but_asset_operations_and_administration_are_forbidden(): void
    {
        $viewer = $this->viewer();
        $adminRole = Role::query()->firstOrCreate(['slug' => User::ROLE_ADMIN], ['name' => 'Administrator']);
        $category = Category::query()->create(['code' => 'SAFE-CAT', 'name' => 'Read only equipment']);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'SAFE-001',
            'name' => 'Read only laptop',
        ]);

        $this->actingAs($viewer)->get(route('operations.reports'))->assertOk();
        $this->get(route('operations.assignments'))->assertForbidden();
        $this->get(route('admin.settings'))->assertForbidden();
        $this->post(route('operations.assets.store'), [
            'asset_code' => 'FORBIDDEN-001',
            'name' => 'Must not be registered',
            'category_id' => $category->id,
        ])->assertForbidden();
        $this->put(route('operations.status.update', $asset), [
            'status' => 'available',
            'condition' => 'damaged',
        ])->assertForbidden();
        $this->post(route('operations.assignments.store'), [])->assertForbidden();
        $this->post(route('operations.transfers.store'), [])->assertForbidden();
        $employeeUser = User::factory()->create();
        $employee = Employee::query()->create([
            'user_id' => $employeeUser->id,
            'employee_code' => 'SAFE-EMP-001',
            'first_name' => 'Safe',
            'last_name' => 'Employee',
            'email' => $employeeUser->email,
        ]);
        $assignment = AssetAssignment::query()->create([
            'asset_id' => $asset->id,
            'employee_id' => $employee->id,
            'assigned_at' => now(),
        ]);
        $this->post(route('operations.returns.store', $assignment), [])->assertForbidden();

        $this->put(route('viewer.profile.update'), [
            'name' => 'Updated Viewer',
            'email' => 'updated.viewer@example.com',
            'phone' => '',
            'role_id' => $adminRole->id,
            'is_active' => false,
        ])->assertRedirect(route('account'));

        $this->put(route('viewer.password.update'), [
            'current_password' => 'Secure-password1!',
            'password' => 'New-secure-password2!',
            'password_confirmation' => 'New-secure-password2!',
        ])->assertRedirect(route('account'));

        $this->assertDatabaseHas('users', [
            'id' => $viewer->id,
            'name' => 'Updated Viewer',
            'email' => 'updated.viewer@example.com',
            'role_id' => $viewer->role_id,
            'is_active' => true,
        ]);
        $this->assertTrue(Hash::check('New-secure-password2!', $viewer->fresh()->password));
        $this->assertDatabaseMissing('assets', ['asset_code' => 'FORBIDDEN-001']);
        $this->assertDatabaseHas('assets', ['id' => $asset->id, 'status' => 'available']);
    }

    public function test_non_viewer_roles_cannot_open_the_viewer_workspace(): void
    {
        $employeeRole = Role::query()->firstOrCreate(
            ['slug' => User::ROLE_EMPLOYEE],
            ['name' => 'Employee'],
        );
        $employee = User::factory()->create(['role_id' => $employeeRole->id]);

        $this->actingAs($employee)->get(route('viewer.dashboard'))->assertForbidden();
    }

    private function viewer(): User
    {
        $role = Role::query()->firstOrCreate(
            ['slug' => User::ROLE_MANAGEMENT_VIEWER],
            ['name' => 'Management / Viewer'],
        );

        return User::factory()->create([
            'role_id' => $role->id,
            'is_active' => true,
            'password' => 'Secure-password1!',
        ]);
    }
}
