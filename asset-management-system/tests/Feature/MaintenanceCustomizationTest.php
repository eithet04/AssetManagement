<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Category;
use App\Models\Employee;
use App\Models\MaintenanceProblemType;
use App\Models\MaintenanceRecord;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MaintenanceCustomizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_role_is_named_maintenance_technician_and_respects_item_requires_maintenance_flag(): void
    {
        $this->seed(RoleSeeder::class);

        $techRole = Role::query()->where('slug', User::ROLE_IT_TECHNICIAN)->sole();
        $this->assertSame('Maintenance Technician', $techRole->name);

        $adminRole = Role::query()->where('slug', User::ROLE_ADMIN)->sole();
        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);
        $technician = User::factory()->create(['role_id' => $techRole->id, 'is_active' => true]);

        // Create a non-IT industry item flagged as maintenance-eligible (e.g. Medical Equipment)
        $this->actingAs($admin)
            ->post(route('admin.categories.store'), [
                'name' => 'ECG Monitor',
                'requires_maintenance' => '1',
            ])
            ->assertRedirect(route('operations.categories'));

        // Create an item flagged as NOT requiring maintenance (e.g. Office Desk)
        $this->actingAs($admin)
            ->post(route('admin.categories.store'), [
                'name' => 'Office Desk',
                'requires_maintenance' => '0',
            ])
            ->assertRedirect(route('operations.categories'));

        $ecgItem = Category::query()->where('name', 'ECG Monitor')->sole();
        $deskItem = Category::query()->where('name', 'Office Desk')->sole();
        $this->assertTrue($ecgItem->requires_maintenance);
        $this->assertFalse($deskItem->requires_maintenance);

        $ecgAsset = Asset::query()->create([
            'asset_code' => 'MED-001',
            'name' => 'Philips ECG Monitor',
            'category_id' => $ecgItem->id,
            'condition' => 'good',
            'status' => 'available',
        ]);
        $deskAsset = Asset::query()->create([
            'asset_code' => 'FURN-001',
            'name' => 'Wooden Desk',
            'category_id' => $deskItem->id,
            'condition' => 'good',
            'status' => 'available',
        ]);

        // Technician sees ECG Monitor (requires_maintenance = true), NOT Office Desk (false)
        $this->actingAs($technician)
            ->get(route('it.assets'))
            ->assertOk()
            ->assertSeeText('MED-001')
            ->assertDontSeeText('FURN-001');

        $this->actingAs($technician)
            ->get(route('it.assets.show', $ecgAsset))
            ->assertOk();

        $this->actingAs($technician)
            ->get(route('it.assets.show', $deskAsset))
            ->assertForbidden();
    }

    public function test_custom_problem_types_and_admin_direct_maintenance_completion_workflow(): void
    {
        $this->seed(RoleSeeder::class);

        $adminRole = Role::query()->where('slug', User::ROLE_ADMIN)->sole();
        $employeeRole = Role::query()->where('slug', User::ROLE_EMPLOYEE)->sole();

        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);
        $employeeUser = User::factory()->create(['role_id' => $employeeRole->id, 'is_active' => true]);
        $employee = Employee::createForUser($employeeUser);

        // 1. Default problem types were seeded by migration.
        $this->assertDatabaseHas('maintenance_problem_types', ['code' => 'hardware', 'is_active' => true]);

        // 2. Admin creates an industry-specific problem type (Calibration).
        $this->actingAs($admin)
            ->post(route('operations.problem-types.store'), [
                'name' => 'Calibration',
                'description' => 'Periodic sensor or medical calibration required.',
                'is_active' => '1',
            ])
            ->assertRedirect(route('operations.problem-types'));

        $calibration = MaintenanceProblemType::query()->where('code', 'calibration')->sole();

        // 3. Employee reports a problem using the new custom problem type.
        $item = Category::query()->create(['code' => 'LAB-SCALE', 'name' => 'Lab Scale', 'requires_maintenance' => true]);
        $asset = Asset::query()->create([
            'asset_code' => 'LAB-100',
            'name' => 'Precision Scale',
            'category_id' => $item->id,
            'current_employee_id' => $employee->id,
            'condition' => 'good',
            'status' => 'assigned',
        ]);

        $this->actingAs($employeeUser)
            ->post(route('employee.maintenance.report'), [
                'asset_id' => $asset->id,
                'problem_type' => $calibration->code,
                'description' => 'Reading drifts by 2 grams; needs recalibration.',
            ])
            ->assertRedirect(route('operations.my-maintenance'))
            ->assertSessionHasNoErrors();

        $record = MaintenanceRecord::query()->sole();
        $this->assertSame('calibration', $record->problem_type);
        $this->assertSame('Calibration', $record->problemTypeLabel());
        $this->assertSame('reported', $record->status);

        // 4. Admin approves directly (no technician assignment) -> asset becomes under_maintenance.
        $this->actingAs($admin)
            ->put(route('operations.maintenance.approve', $record))
            ->assertRedirect(route('operations.maintenance'));

        $record->refresh();
        $asset->refresh();
        $this->assertSame('in_progress', $record->status);
        $this->assertNull($record->assigned_to_user_id);
        $this->assertSame('under_maintenance', $asset->condition);

        // 5. Admin directly completes maintenance and restores asset condition to Fair.
        $this->actingAs($admin)
            ->put(route('operations.maintenance.complete', $record), [
                'final_condition' => 'fair',
                'asset_status' => 'assigned',
                'cost' => '45.00',
                'repair_description' => 'Recalibrated with reference weights.',
            ])
            ->assertRedirect(route('operations.maintenance'));

        $record->refresh();
        $asset->refresh();
        $this->assertSame('completed', $record->status);
        $this->assertSame('repaired', $record->outcome);
        $this->assertSame('fair', $asset->condition);
        $this->assertSame('assigned', $asset->status);

        // 6. Detail page displays the custom Problem Type label.
        $this->actingAs($admin)
            ->get(route('operations.maintenance.show', $record))
            ->assertOk()
            ->assertSeeText('Calibration');
    }
}
