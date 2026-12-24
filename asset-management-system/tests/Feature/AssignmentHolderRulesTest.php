<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\Category;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Location;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\RbacCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AssignmentHolderRulesTest extends TestCase
{
    use RefreshDatabase;

    private function setupHolders(): array
    {
        $role = Role::query()->firstOrCreate(['slug' => User::ROLE_ADMIN], ['name' => 'Admin']);
        $admin = User::factory()->create(['role_id' => $role->id]);
        $department = Department::query()->create(['code' => 'HOLDERS', 'name' => 'Holder department']);
        $employee = Employee::query()->create(['employee_code' => 'HOLDER', 'first_name' => 'Holder', 'last_name' => 'Employee', 'department_id' => $department->id]);
        $location = Location::query()->create(['name' => 'Holder godown', 'department_id' => $department->id]);
        $this->actingAs($admin);

        return [$employee, $location, $department];
    }

    private function asset(array $attributes = []): Asset
    {
        $category = Category::query()->firstOrCreate(['code' => 'HOLDER-ITEM'], ['name' => 'Holder item']);

        return Asset::query()->create(array_merge(['category_id' => $category->id, 'asset_code' => 'HOLDER-'.fake()->uuid(), 'name' => 'Holder asset', 'status' => 'available', 'condition' => 'good'], $attributes));
    }

    public function test_assignment_requires_exactly_one_valid_holder_and_derives_department_from_master(): void
    {
        [$employee, $location, $department] = $this->setupHolders();
        $this->assertFalse(Schema::hasColumn('asset_assignments', 'department_id'));
        foreach (['EMPLOYEE', 'LOCATION'] as $type) {
            $asset = $this->asset(['condition' => $type === 'EMPLOYEE' ? 'good' : 'fair']);
            $payload = ['asset_id' => $asset->id, 'assignment_type' => $type, 'assigned_at' => now()->toDateTimeString()];
            $this->post(route('operations.assignments.store'), $payload)->assertSessionHasErrors($type === 'EMPLOYEE' ? 'employee_id' : 'location_id');
            $this->post(route('operations.assignments.store'), $payload + ['employee_id' => $employee->id, 'location_id' => $location->id])->assertSessionHasErrors($type === 'EMPLOYEE' ? 'location_id' : 'employee_id');
            $this->post(route('operations.assignments.store'), $payload + ($type === 'EMPLOYEE' ? ['employee_id' => $employee->id] : ['location_id' => $location->id]))->assertSessionHasNoErrors()->assertSessionMissing('error');
            $assignment = $asset->assignments()->sole();
            $this->assertEquals($type === 'EMPLOYEE' ? $employee->id : null, $assignment->employee_id);
            $this->assertEquals($type === 'LOCATION' ? $location->id : null, $assignment->location_id);
            $this->assertEquals($department->id, $assignment->department_id);
            $this->assertSame(1, AssetAssignment::query()->forDepartment($department->id)->whereKey($assignment->id)->count());
            $this->assertSame('assigned', $asset->fresh()->status);
            $this->post(route('operations.assignments.store'), $payload + ($type === 'EMPLOYEE' ? ['employee_id' => $employee->id] : ['location_id' => $location->id]))->assertSessionHas('error');
            $this->assertSame(1, $asset->assignments()->whereNull('closed_at')->count());
        }
        $this->assertEquals(2, Department::query()->withAssignmentCount('total', true)->findOrFail($department->id)->total);
        $this->get(route('operations.assets'))->assertOk();
        $this->get(route('operations.assignments'))->assertOk();
        $this->get(route('operations.reports', ['type' => 'department']))->assertOk();
        $this->get(route('admin.departments'))->assertOk();
    }

    public function test_assignment_history_filters_by_location_for_location_and_employee_holders(): void
    {
        [$employee, $location] = $this->setupHolders();
        $employee->update(['location_id' => $location->id]);
        $otherLocation = Location::query()->create(['name' => 'Other godown']);

        foreach ([
            ['employee', 'employee_id', $employee->id],
            ['location', 'location_id', $location->id],
            ['location', 'location_id', $otherLocation->id],
        ] as [$type, $field, $holderId]) {
            $asset = $this->asset();
            $this->post(route('operations.assignments.store'), [
                'asset_id' => $asset->id,
                'assignment_type' => $type,
                $field => $holderId,
                'assigned_at' => now()->toDateTimeString(),
            ])->assertSessionHasNoErrors();
        }

        $this->get(route('operations.assignments', ['location_id' => $location->id, 'status' => 'active']))
            ->assertOk()
            ->assertSee('action="'.route('operations.assignments').'#assignment-history" data-filters', false)
            ->assertSeeText('2 assignments')
            ->assertSee('name="location_id"', false)
            ->assertSeeText('All items')
            ->assertSeeText('Holder godown')
            ->assertSeeText('Holder Employee')
            ->assertViewHas('assignments', fn ($assignments) => $assignments->total() === 2
                && $assignments->getCollection()->contains('assignment_type', 'employee')
                && $assignments->getCollection()->contains('assignment_type', 'location'));
    }

    public function test_inactive_or_missing_master_records_and_unavailable_assets_are_rejected(): void
    {
        [$employee, $location] = $this->setupHolders();
        $employee->update(['employment_status' => 'inactive']);
        $location->update(['is_active' => false]);
        $asset = $this->asset();
        foreach ([['employee', 'employee_id', $employee->id], ['location', 'location_id', $location->id], ['employee', 'employee_id', 999999], ['location', 'location_id', 999999]] as [$type, $key, $id]) {
            $this->post(route('operations.assignments.store'), ['asset_id' => $asset->id, 'assignment_type' => $type, $key => $id, 'assigned_at' => now()->toDateTimeString()])->assertSessionHasErrors($key);
        }
        $employee->update(['employment_status' => 'active']);
        foreach (['assigned', 'disposed'] as $status) {
            $unavailable = $this->asset(['status' => $status]);
            $this->post(route('operations.assignments.store'), ['asset_id' => $unavailable->id, 'employee_id' => $employee->id, 'assigned_at' => now()->toDateTimeString()])->assertSessionHas('error');
        }
        $this->assertDatabaseCount('asset_assignments', 0);
    }

    public function test_department_managers_can_allocate_to_their_departments_location_only(): void
    {
        [, $location, $department] = $this->setupHolders();
        $role = Role::query()->firstOrCreate(
            ['slug' => User::ROLE_MANAGER],
            ['name' => 'Manager', 'data_scope' => Role::SCOPE_DEPARTMENT],
        );
        RbacCatalog::syncDefaults();
        $assignPerm = Permission::query()->whereIn('slug', ['assignments.view', 'assignments.manage'])->pluck('id');
        $role->permissions()->syncWithoutDetaching($assignPerm);
        $manager = User::factory()->create(['role_id' => $role->id]);
        Employee::createForUser($manager)->update(['department_id' => $department->id]);
        $otherLocation = Location::query()->create(['name' => 'Unscoped room']);
        $asset = $this->asset();
        $this->actingAs($manager)->post(route('operations.assignments.store'), ['asset_id' => $asset->id, 'assignment_type' => 'location', 'location_id' => $otherLocation->id, 'assigned_at' => now()->toDateTimeString()])->assertForbidden();
        $this->post(route('operations.assignments.store'), ['asset_id' => $asset->id, 'assignment_type' => 'location', 'location_id' => $location->id, 'assigned_at' => now()->toDateTimeString()])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->get(route('operations.assignments'))->assertOk()->assertSeeText('Holder godown');
        $this->assertEquals($department->id, $asset->assignments()->sole()->department_id);
    }

    public function test_database_rejects_duplicate_active_assignments_and_allows_closed_history(): void
    {
        [$employee] = $this->setupHolders();
        $asset = $this->asset();
        $row = ['asset_id' => $asset->id, 'employee_id' => $employee->id, 'assignment_type' => 'employee', 'assigned_at' => now()];
        DB::table('asset_assignments')->insert($row);
        try {
            DB::transaction(fn () => DB::table('asset_assignments')->insert($row));
            $this->fail('Duplicate active assignment was accepted.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('UNIQUE', $exception->getMessage());
        }
        DB::table('asset_assignments')->insert($row + ['closed_at' => now()]);
        $this->assertDatabaseCount('asset_assignments', 2);
        try {
            DB::transaction(fn () => DB::table('asset_assignments')->insert(array_merge($row, ['asset_id' => $this->asset()->id, 'employee_id' => null])));
            $this->fail('An assignment without a holder was accepted.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('exactly one holder', $exception->getMessage());
        }
    }
}
