<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\Category;
use App\Models\MaintenanceRecord;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ItTechnicianDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_dashboard_and_reports_only_include_seeded_technical_categories(): void
    {
        $technician = $this->technician();
        $laptopCategory = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop', 'requires_maintenance' => true]);
        $officeCategory = Category::query()->create(['code' => 'OFFICE-EQUIPMENT', 'name' => 'Office equipment', 'requires_maintenance' => false]);
        $laptop = Asset::query()->create([
            'category_id' => $laptopCategory->id,
            'asset_code' => 'IT-LAP-001',
            'name' => 'Engineering laptop',
            'serial_number' => 'SN-IT-001',
            'status' => 'available',
            'condition' => 'good',
        ]);
        Asset::query()->create([
            'category_id' => $officeCategory->id,
            'asset_code' => 'OFFICE-001',
            'name' => 'Office chair',
            'status' => 'available',
            'condition' => 'good',
        ]);

        $this->actingAs($technician)->get(route('it.dashboard'))
            ->assertOk()
            ->assertSeeText('Maintenance tasks');
        // Phase 6: the IT asset list moved from the dashboard to its own page.
        $this->actingAs($technician)->get(route('it.assets'))
            ->assertOk()
            ->assertSeeText('IT-LAP-001')
            ->assertDontSeeText('OFFICE-001');
        $this->actingAs($technician)->get(route('it.inspections'))->assertOk()->assertSeeText('Inspection records');
        $this->actingAs($technician)->get(route('it.assets.show', $laptop))->assertOk()->assertSeeText('SN-IT-001');
        $this->actingAs($technician)->get(route('it.reports', ['type' => 'register']))
            ->assertOk()->assertSeeText('IT-LAP-001')->assertDontSeeText('OFFICE-001');
        $this->actingAs($technician)->get(route('it.reports', ['type' => 'department']))->assertOk();
        $this->actingAs($technician)->get(route('it.reports.export', ['type' => 'register']))
            ->assertOk()->assertViewIs('it-technician.reports-pdf')
            ->assertSeeText('IT-LAP-001')->assertDontSeeText('OFFICE-001');
        foreach (['location', 'condition', 'damaged', 'under_maintenance', 'inspections', 'maintenance'] as $type) {
            $this->actingAs($technician)->get(route('it.reports', ['type' => $type]))->assertOk();
        }
        $this->actingAs($technician)->get(route('operations.status'))->assertForbidden();
        $this->actingAs($technician)->get(route('it.assets.show', Asset::query()->where('asset_code', 'OFFICE-001')->firstOrFail()))
            ->assertForbidden();
    }

    public function test_inspection_updates_condition_and_appends_immutable_audit_records_without_changing_status(): void
    {
        $technician = $this->technician();
        $category = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop']);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'IT-INSPECT-001',
            'name' => 'Inspection laptop',
            'status' => 'available',
            'condition' => 'good',
        ]);

        $this->actingAs($technician)->post(route('it.inspections.store', $asset), [
            'condition' => 'damaged',
            'technical_notes' => 'Cooling fan is noisy and requires service.',
        ])->assertRedirect(route('it.assets.show', $asset));

        $this->assertDatabaseHas('assets', [
            'id' => $asset->id,
            'status' => 'available',
            'condition' => 'damaged',
            'updated_by' => $technician->id,
        ]);
        $this->assertDatabaseHas('asset_status_histories', [
            'asset_id' => $asset->id,
            'changed_by_user_id' => $technician->id,
            'old_status' => 'available',
            'new_status' => 'available',
            'old_condition' => 'good',
            'new_condition' => 'damaged',
            'remarks' => 'Cooling fan is noisy and requires service.',
        ]);
        $activity = AssetActivity::query()->where('asset_id', $asset->id)
            ->where('action_type', 'condition_inspected')->firstOrFail();
        $this->assertSame($technician->id, $activity->user_id);
        $this->assertSame('good', $activity->details['previous_condition']);
        $this->assertSame('damaged', $activity->details['updated_condition']);
        $this->assertSame('Cooling fan is noisy and requires service.', $activity->details['technical_notes']);

        $this->actingAs($technician)->post(route('it.inspections.store', $asset), [
            'condition' => 'fair',
        ])->assertSessionHasErrors('technical_notes');
        $this->assertDatabaseCount('asset_status_histories', 1);
    }

    public function test_it_technician_cannot_change_asset_status_or_update_an_unassigned_task(): void
    {
        $technician = $this->technician();
        $laptopCategory = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop', 'requires_maintenance' => true]);
        $officeCategory = Category::query()->create(['code' => 'OFFICE-EQUIPMENT', 'name' => 'Office equipment', 'requires_maintenance' => false]);
        $itAsset = Asset::query()->create([
            'category_id' => $laptopCategory->id,
            'asset_code' => 'IT-STATUS-001',
            'name' => 'IT laptop',
            'status' => 'available',
            'condition' => 'good',
        ]);
        $officeAsset = Asset::query()->create([
            'category_id' => $officeCategory->id,
            'asset_code' => 'OFFICE-MAINT-001',
            'name' => 'Office equipment',
            'status' => 'available',
            'condition' => 'good',
        ]);

        $this->actingAs($technician)->put(route('operations.status.update', $itAsset), [
            'status' => 'available',
            'condition' => 'damaged',
            'remarks' => 'Status must not be changed by IT.',
        ])->assertForbidden();

        $this->actingAs($technician)->post(route('operations.maintenance.store'), [
            'asset_id' => $officeAsset->id,
            'description' => 'Test maintenance request.',
        ])->assertForbidden();

        $officeAsset->update(['status' => 'available', 'condition' => 'under_maintenance']);
        $nonItRecord = MaintenanceRecord::query()->create([
            'asset_id' => $officeAsset->id,
            'assigned_to_user_id' => null,
            'created_by_user_id' => User::factory()->create()->id,
            'description' => 'Non-IT equipment maintenance.',
            'status' => 'requested',
            'reported_at' => now(),
        ]);
        $this->actingAs($technician)->put(route('operations.maintenance.update', $nonItRecord), [
            'status' => 'in_progress',
            'technical_notes' => 'Trying to take an unassigned task.',
        ])->assertForbidden();
        $this->actingAs($technician)->get(route('operations.attachments.download', [
            'type' => 'maintenance',
            'id' => $nonItRecord->id,
        ]))->assertForbidden();
    }

    public function test_technician_can_update_assigned_it_maintenance_with_technical_notes(): void
    {
        $technician = $this->technician();
        $category = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop']);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'IT-MAINT-001',
            'name' => 'Maintenance laptop',
            'status' => 'available',
            'condition' => 'under_maintenance',
        ]);
        $record = MaintenanceRecord::query()->create([
            'asset_id' => $asset->id,
            'assigned_to_user_id' => $technician->id,
            'created_by_user_id' => $technician->id,
            'description' => 'Keyboard keys are sticking.',
            'status' => 'in_progress',
            'reported_at' => now(),
        ]);

        $this->actingAs($technician)->put(route('operations.maintenance.update', $record), [
            'status' => 'in_progress',
            'technical_notes' => 'Keyboard cleaned and tested.',
        ])->assertRedirect(route('operations.maintenance.show', $record));

        $this->actingAs($technician)->put(route('operations.maintenance.update', $record), [
            'status' => 'awaiting_receipt',
            'outcome' => 'repaired',
            'condition' => 'good',
            'repair_description' => 'Keyboard cleaned and tested.',
            'technical_notes' => 'Repair complete.',
        ])->assertRedirect(route('operations.maintenance.show', $record));

        $this->assertDatabaseHas('maintenance_records', [
            'id' => $record->id,
            'status' => 'awaiting_receipt',
        ]);
        $this->assertSame('under_maintenance', $asset->fresh()->condition);
        $this->actingAs(User::factory()->create(['role_id' => Role::query()->firstOrCreate(['slug' => User::ROLE_ASSET_CONTROLLER], ['name' => 'Asset Controller'])->id, 'is_active' => true]))
            ->put(route('operations.maintenance.complete', $record), [
                'final_condition' => 'good',
                'asset_status' => 'available',
                'repair_description' => 'Keyboard cleaned and tested.',
            ])
            ->assertRedirect(route('operations.maintenance'));
        $this->assertSame('available', $asset->fresh()->status);
        $this->assertSame('completed', $record->fresh()->status);
    }

    public function test_profile_updates_do_not_change_the_technicians_role(): void
    {
        $technician = $this->technician();
        $adminRole = Role::query()->firstOrCreate(['slug' => User::ROLE_ADMIN], ['name' => 'Administrator']);

        $this->actingAs($technician)->put(route('it.profile.update'), [
            'name' => 'Taylor Technician',
            'email' => 'taylor-technician@example.test',
            'phone' => '',
            'role_id' => $adminRole->id,
        ])->assertRedirect(route('account'));

        $this->assertDatabaseHas('users', [
            'id' => $technician->id,
            'name' => 'Taylor Technician',
            'email' => 'taylor-technician@example.test',
            'role_id' => $technician->role_id,
        ]);
    }

    private function technician(): User
    {
        $role = Role::query()->firstOrCreate(
            ['slug' => User::ROLE_IT_TECHNICIAN],
            ['name' => 'IT Technician'],
        );

        return User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
    }
}
