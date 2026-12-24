<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetReturn;
use App\Models\Category;
use App\Models\Employee;
use App\Models\Location;
use App\Models\MaintenanceRecord;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Damaged asset return, maintenance completion, and disposal flow tests.
 */
class BrokenAssetFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_assignment_cannot_be_returned_twice(): void
    {
        [, $assignment] = $this->assignedLaptop();
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $payload = [
            'returned_at' => now()->toDateTimeString(),
            'returned_condition' => 'good',
            'return_location_id' => Location::create(['name' => 'Return storeroom'])->id,
            'next_status' => 'available',
        ];

        $this->actingAs($admin)->post(route('operations.returns.store', $assignment), $payload)
            ->assertSessionHasNoErrors()->assertRedirect(route('operations.returns'));
        $this->from(route('operations.assignments'))->post(route('operations.returns.store', $assignment), $payload)
            ->assertRedirect(route('operations.assignments'))->assertSessionHas('error');

        $this->assertDatabaseCount('asset_returns', 1);
    }

    public function test_return_requires_a_destination(): void
    {
        [, $assignment] = $this->assignedLaptop();
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $this->actingAs($admin)->post(route('operations.returns.store', $assignment), [
            'returned_at' => now()->toDateTimeString(),
            'returned_condition' => 'good',
            'next_status' => 'available',
        ])->assertSessionHasErrors('return_location_id');
        $this->assertNull($assignment->fresh()->closed_at);
        $this->assertDatabaseCount('asset_returns', 0);
    }

    public function test_returned_damaged_asset_waits_for_admin_review_before_maintenance(): void
    {
        [, $assignment] = $this->assignedLaptop();
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $controller = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $technician = $this->userWithRole(User::ROLE_IT_TECHNICIAN);

        $this->actingAs($admin)->post(route('operations.returns.store', $assignment), [
            'returned_at' => now()->toDateTimeString(),
            'return_location_id' => Location::create(['name' => 'Return storeroom'])->id,
            'returned_condition' => 'damaged',
            'next_status' => 'send_to_it',
            'remarks' => 'Screen cracked and it will not boot.',
        ])->assertSessionHasNoErrors()->assertSessionHas('status', 'Asset return recorded and a maintenance request was sent for review. The asset shows Damaged.');

        $asset = $assignment->asset->fresh();
        // The damaged asset stays Damaged while the report waits for review.
        $this->assertSame('damaged', $asset->condition);
        $this->assertNull($asset->current_employee_id);
        $record = MaintenanceRecord::query()->where('asset_id', $asset->id)->firstOrFail();
        $this->assertSame('reported', $record->status);
        $this->assertSame('Screen cracked and it will not boot.', $record->description);

        $this->assertSame(0, $technician->notifications()->count());
        $this->assertSame(1, $controller->notifications()->get()->where('data.kind', 'maintenance_report')->count());
    }

    public function test_asset_controller_can_start_maintenance_for_a_damaged_asset(): void
    {
        $controller = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $asset = $this->laptop(['status' => 'available', 'condition' => 'damaged']);

        $this->actingAs($controller)->post(route('operations.maintenance.store'), [
            'asset_id' => $asset->id,
            'description' => 'Keyboard keys stopped working.',
        ])->assertSessionHasNoErrors();

        $this->assertSame('under_maintenance', $asset->fresh()->condition);
        $this->assertDatabaseHas('maintenance_records', [
            'asset_id' => $asset->id,
            'status' => 'in_progress',
            'description' => 'Keyboard keys stopped working.',
            'created_by_user_id' => $controller->id,
        ]);
    }

    public function test_the_status_page_can_classify_an_asset_under_maintenance(): void
    {
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $asset = $this->laptop(['status' => 'available', 'condition' => 'damaged']);

        $this->actingAs($admin)->from(route('operations.status'))->put(route('operations.status.update', $asset), [
            'status' => 'available',
            'condition' => 'under_maintenance',
            'remarks' => 'Broken screen.',
        ])->assertSessionHasNoErrors();

        $this->assertSame('under_maintenance', $asset->fresh()->condition);
        $this->assertSame(0, MaintenanceRecord::query()->count());
    }

    public function test_a_return_that_sent_the_asset_for_repair_cannot_be_undone_while_the_repair_is_open(): void
    {
        [, $assignment] = $this->assignedLaptop();
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $this->actingAs($admin)->post(route('operations.returns.store', $assignment), [
            'returned_at' => now()->toDateTimeString(),
            'return_location_id' => Location::create(['name' => 'Return storeroom'])->id,
            'returned_condition' => 'damaged',
            'next_status' => 'send_to_it',
            'remarks' => 'Battery swollen.',
        ]);
        $return = AssetReturn::query()->firstOrFail();

        $this->actingAs($admin)->from(route('operations.assignments'))
            ->delete(route('operations.records.destroy', ['type' => 'return', 'record' => $return->id]))
            ->assertSessionHas('error');

        $this->assertNotNull($return->fresh());
    }

    public function test_a_repair_that_fails_leaves_the_asset_damaged_not_available(): void
    {
        $technician = $this->userWithRole(User::ROLE_IT_TECHNICIAN);
        $asset = $this->laptop(['status' => 'available', 'condition' => 'fair']);
        $record = $this->openRepair($asset, $technician);

        $this->actingAs($this->userWithRole(User::ROLE_ASSET_CONTROLLER))
            ->put(route('operations.maintenance.complete', $record), [
                'final_condition' => 'damaged',
                'asset_status' => 'available',
                'repair_description' => 'Repair not possible.',
                'handover_remarks' => 'Motherboard is dead, no spare parts.',
            ])->assertSessionHasNoErrors();

        $this->assertSame('not_repairable', $record->fresh()->outcome);
        $this->assertSame('available', $asset->fresh()->status);
        $this->assertSame('damaged', $asset->fresh()->condition);
    }

    public function test_admin_and_asset_controller_can_update_an_irreparable_asset_and_record_disposal_without_a_request(): void
    {
        foreach ([User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER] as $role) {
            $actor = $this->userWithRole($role);
            $technician = $this->userWithRole(User::ROLE_IT_TECHNICIAN);
            $asset = $this->laptop(['status' => 'available', 'condition' => 'fair']);
            $record = $this->openRepair($asset, $technician);

            $this->actingAs($actor)->put(route('operations.maintenance.complete', $record), [
                'final_condition' => 'damaged',
                'asset_status' => 'available',
                'repair_description' => 'The motherboard cannot be repaired.',
                'handover_remarks' => 'Motherboard failure confirmed; parts unavailable.',
            ])->assertSessionHasNoErrors();
            $this->actingAs($actor)->put(route('operations.status.update', $asset), [
                'status' => 'available', 'condition' => 'damaged', 'remarks' => 'Confirmed irreparable damage.',
            ])->assertSessionHasNoErrors();
            $this->actingAs($actor)->post(route('operations.disposals.store'), [
                'asset_id' => $asset->id, 'reason' => 'Confirmed irreparable damage.',
                'method' => 'recycling', 'disposed_at' => today()->toDateString(), 'confirm' => '1',
            ])->assertSessionHasNoErrors();

            $this->assertSame('disposed', $asset->fresh()->status);
            $this->assertDatabaseHas('asset_disposals', [
                'asset_id' => $asset->id,
                'status' => 'completed',
                'requested_by_user_id' => $actor->id,
                'performed_by_user_id' => $actor->id,
            ]);
            $this->assertDatabaseHas('asset_status_histories', ['asset_id' => $asset->id, 'new_status' => 'disposed']);
            $this->assertDatabaseHas('asset_activities', ['asset_id' => $asset->id, 'action_type' => 'disposed']);
        }
    }

    public function test_direct_disposal_requires_a_reason_and_does_not_bypass_a_pending_it_handover(): void
    {
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $technician = $this->userWithRole(User::ROLE_IT_TECHNICIAN);
        $asset = $this->laptop(['status' => 'available', 'condition' => 'damaged']);
        $record = $this->openRepair($asset, $technician);

        $this->actingAs($admin)->from(route('operations.status'))->put(route('operations.status.update', $asset), [
            'status' => 'disposed', 'condition' => 'damaged', 'remarks' => 'Irreparable.',
        ])->assertSessionHasErrors('status');
        $this->assertSame('under_maintenance', $asset->fresh()->condition);

        $record->update(['status' => 'completed']);
        $this->actingAs($admin)->from(route('operations.status'))->put(route('operations.status.update', $asset), [
            'status' => 'disposed', 'condition' => 'damaged',
        ])->assertSessionHasErrors('status');
        $this->assertSame('under_maintenance', $asset->fresh()->condition);

        $manager = $this->userWithRole(User::ROLE_MANAGER);
        $this->actingAs($manager)->post(route('operations.disposals.store'), [
            'asset_id' => $asset->id, 'reason' => 'Irreparable.', 'method' => 'recycling',
            'disposed_at' => today()->toDateString(), 'confirm' => '1',
        ])->assertForbidden();
        $this->assertDatabaseCount('asset_disposals', 0);
    }

    public function test_direct_disposal_cannot_be_recorded_twice(): void
    {
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $asset = $this->laptop(['status' => 'available', 'condition' => 'damaged']);
        $details = ['asset_id' => $asset->id, 'reason' => 'The equipment is beyond repair.',
            'method' => 'recycling', 'disposed_at' => today()->toDateString(), 'confirm' => '1'];
        $this->actingAs($admin)->post(route('operations.disposals.store'), $details)->assertSessionHasNoErrors();
        $this->post(route('operations.disposals.store'), $details)->assertSessionHas('error');

        $this->assertDatabaseCount('asset_disposals', 1);
        $this->assertDatabaseHas('asset_disposals', [
            'asset_id' => $asset->id,
            'status' => 'completed',
            'performed_by_user_id' => $admin->id,
        ]);
    }

    public function test_a_successful_repair_can_set_the_condition_and_returns_the_asset_to_available(): void
    {
        $technician = $this->userWithRole(User::ROLE_IT_TECHNICIAN);
        [, $assignment] = $this->assignedLaptop();
        $asset = $assignment->asset;
        $asset->update(['condition' => 'damaged']);
        $record = $this->openRepair($asset, $technician);

        $this->actingAs($this->userWithRole(User::ROLE_ASSET_CONTROLLER))
            ->put(route('operations.maintenance.complete', $record), [
                'final_condition' => 'good',
                'asset_status' => 'available',
                'repair_description' => 'Replaced the battery.',
            ])->assertSessionHasNoErrors();

        $asset->refresh();
        $this->assertSame('available', $asset->status);
        $this->assertNull($asset->current_employee_id);
        $this->assertSame('good', $asset->condition);
    }

    public function test_completing_a_repair_needs_an_outcome(): void
    {
        $technician = $this->userWithRole(User::ROLE_IT_TECHNICIAN);
        $asset = $this->laptop(['status' => 'available', 'condition' => 'damaged']);
        $record = $this->openRepair($asset, $technician);

        $this->actingAs($technician)->put(route('operations.maintenance.update', $record), [
            'status' => 'awaiting_receipt',
            'technical_notes' => 'Done.',
        ])->assertSessionHasErrors('outcome');

        $this->assertSame('under_maintenance', $asset->fresh()->condition);
    }

    public function test_re_saving_a_completed_repair_does_not_change_the_asset_again(): void
    {
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $technician = $this->userWithRole(User::ROLE_IT_TECHNICIAN);
        $asset = $this->laptop(['status' => 'available', 'condition' => 'damaged']);
        $record = $this->openRepair($asset, $technician);
        $this->actingAs($admin)->put(route('operations.maintenance.complete', $record), [
            'final_condition' => 'good', 'asset_status' => 'available',
            'repair_description' => 'Repaired.', 'cost' => '20',
        ])->assertSessionHasNoErrors();
        $this->actingAs($admin)->put(route('operations.maintenance.complete', $record), [
            'final_condition' => 'damaged', 'asset_status' => 'available', 'cost' => '999',
        ]);

        $this->assertSame('available', $asset->fresh()->status);
        $this->assertSame('good', $asset->fresh()->condition);
        $this->assertSame('20.00', $record->fresh()->cost);
    }

    public function test_a_new_asset_can_start_available_or_under_maintenance(): void
    {
        $controller = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $category = Category::query()->firstOrCreate(['code' => 'LAPTOP'], ['name' => 'Laptop']);
        $form = ['name' => 'New laptop', 'category_id' => $category->id, 'condition' => 'good'];

        foreach (['assigned', 'disposed', 'damaged'] as $status) {
            $this->actingAs($controller)->post(route('operations.assets.store'), [...$form, 'status' => $status])
                ->assertSessionHasErrors('status');
        }
        $this->actingAs($controller)->post(route('operations.assets.store'), [...$form, 'status' => 'available', 'condition' => 'under_maintenance'])
            ->assertSessionHasNoErrors();

        $this->assertSame(['available'], Asset::query()->pluck('status')->all());
    }

    public function test_a_disposed_asset_cannot_be_brought_back_from_the_status_page(): void
    {
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $asset = $this->laptop(['status' => 'disposed']);

        $this->actingAs($admin)->from(route('operations.status'))->put(route('operations.status.update', $asset), [
            'status' => 'available', 'condition' => 'good', 'remarks' => 'Found it again.',
        ])->assertSessionHasErrors('status');

        $this->assertSame('disposed', $asset->fresh()->status);
    }

    public function test_a_user_who_still_holds_assets_cannot_be_deactivated(): void
    {
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        [$employeeUser, $assignment] = $this->assignedLaptop();

        $this->actingAs($admin)->from(route('admin.users'))
            ->delete(route('admin.users.destroy', $employeeUser))
            ->assertSessionHasErrors('is_active');
        $this->assertStringContainsString($assignment->asset->asset_code, session('errors')->first('is_active'));
        $this->actingAs($admin)->from(route('admin.users'))
            ->put(route('admin.users.update', $employeeUser), ['role_id' => $employeeUser->role_id, 'is_active' => '0'])
            ->assertSessionHasErrors('is_active');
        $this->assertTrue($employeeUser->fresh()->is_active);

        $assignment->update(['closed_at' => now()]);
        $assignment->asset->update(['current_employee_id' => null, 'status' => 'available']);
        $this->actingAs($admin)->delete(route('admin.users.destroy', $employeeUser));
        $this->assertFalse($employeeUser->fresh()->is_active);
    }

    protected function openRepair(Asset $asset, User $technician): MaintenanceRecord
    {
        $asset->update(['condition' => 'under_maintenance']);

        return MaintenanceRecord::query()->create([
            'asset_id' => $asset->id,
            'assigned_to_user_id' => $technician->id,
            'description' => 'Does not turn on.',
            'status' => 'in_progress',
            'reported_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function laptop(array $attributes = []): Asset
    {
        $category = Category::query()->firstOrCreate(['code' => 'LAPTOP'], ['name' => 'Laptop']);

        return Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'BRK-'.fake()->unique()->numberBetween(1000, 9999),
            'name' => 'Test laptop',
            'status' => 'available',
            'condition' => 'good',
            ...$attributes,
        ]);
    }

    /**
     * An employee who holds a laptop through an open assignment.
     *
     * @return array{0: User, 1: AssetAssignment}
     */
    protected function assignedLaptop(): array
    {
        $employeeUser = $this->userWithRole(User::ROLE_EMPLOYEE);
        $employee = Employee::createForUser($employeeUser);
        $asset = $this->laptop(['status' => 'assigned', 'current_employee_id' => $employee->id]);
        $assignment = AssetAssignment::query()->create([
            'asset_id' => $asset->id,
            'employee_id' => $employee->id,
            'assigned_at' => now()->subDay(),
        ]);

        return [$employeeUser, $assignment];
    }

    protected function userWithRole(string $slug): User
    {
        $role = Role::query()->firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);

        return User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
    }
}
