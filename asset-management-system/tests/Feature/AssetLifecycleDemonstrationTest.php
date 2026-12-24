<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetPurchaseRecord;
use App\Models\Category;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Location;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AssetLifecycleDemonstrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_five_purchased_three_registered_and_one_follows_the_full_lifecycle(): void
    {
        $role = Role::query()->firstOrCreate(['slug' => User::ROLE_ADMIN], ['name' => 'Admin']);
        $admin = User::factory()->create(['role_id' => $role->id]);
        $controllerRole = Role::query()->firstOrCreate(['slug' => User::ROLE_ASSET_CONTROLLER], ['name' => 'Asset Controller']);
        $controller = User::factory()->create(['role_id' => $controllerRole->id]);
        $department = Department::query()->create(['code' => 'DEMO', 'name' => 'Demonstration']);
        $employee = Employee::query()->create(['employee_code' => 'DEMO-A', 'first_name' => 'Employee', 'last_name' => 'A', 'department_id' => $department->id]);
        $locationB = Location::query()->create(['code' => 'DEMO-B', 'name' => 'Location B', 'department_id' => $department->id]);
        $warehouse = Location::query()->create(['code' => 'DEMO-WH', 'name' => 'Warehouse', 'department_id' => $department->id]);
        $item = Category::query()->create(['code' => 'DEMO-ASSET', 'name' => 'Demonstration laptop']);
        $this->actingAs($admin);

        $this->post(route('operations.purchases.store'), [
            'supplier' => 'Demonstration supplier',
            'purchase_order_reference' => 'DEMO-PO-5',
            'received_at' => today()->toDateString(),
            'items' => [[
                'category_id' => $item->id, 'item_name' => 'Demonstration laptop',
                'inventory_type' => 'asset', 'quantity' => 5, 'purchase_cost' => '100.00',
            ]],
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $purchase = AssetPurchaseRecord::query()->sole();
        $this->assertSame(5, $purchase->quantity);

        $this->post(route('operations.assets.store'), [
            'purchase_record_id' => $purchase->id,
            'registration_quantity' => 2,
            'registration_serial_numbers' => "DUPLICATE\nduplicate",
            'condition' => 'good',
            'status' => 'available',
        ])->assertSessionHasErrors('registration_serial_numbers');
        $this->assertSame(0, Asset::query()->count());

        $this->post(route('operations.assets.store'), [
            'purchase_record_id' => $purchase->id,
            'registration_quantity' => 3,
            'condition' => 'good',
            'status' => 'available',
        ])->assertSessionHasNoErrors();
        $assets = Asset::query()->where('purchase_record_id', $purchase->id)->orderBy('id')->get();
        $this->assertCount(3, $assets);
        $this->assertSame(['SN-1', 'SN-2', 'SN-3'], $assets->pluck('serial_number')->all());
        $this->assertSame(2, $purchase->remainingToRegister());
        foreach (['name', 'brand', 'brand_id', 'model'] as $column) {
            $this->assertFalse(Schema::hasColumn('assets', $column));
        }
        foreach (['item_name', 'brand', 'brand_id', 'model'] as $column) {
            $this->assertFalse(Schema::hasColumn('asset_purchase_records', $column));
        }
        $this->assertSame(1, $assets->pluck('catalog_item_id')->unique()->count());
        $this->assertSame($purchase->catalog_item_id, $assets->first()->catalog_item_id);
        $this->get(route('operations.assignments'))->assertOk()
            ->assertSee('data-available-assets-url', false)
            ->assertSee('data-asset-search', false);

        $this->post(route('operations.assignments.store'), [
            'asset_ids' => $assets->modelKeys(), 'assignment_type' => 'employee',
            'employee_id' => $employee->id, 'assigned_at' => now()->subMinutes(3)->toDateTimeString(),
        ])->assertSessionHasNoErrors();
        $this->assertSame(3, AssetAssignment::query()->where('employee_id', $employee->id)->whereNull('closed_at')->count());
        $asset = $assets->first();

        $this->post(route('operations.transfers.store'), [
            'asset_id' => $asset->id, 'to_location_id' => $locationB->id,
            'transferred_at' => now()->subMinutes(2)->toDateTimeString(), 'reason' => 'Move to Location B',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('assets', ['id' => $asset->id, 'status' => 'assigned', 'location_id' => $locationB->id, 'current_employee_id' => null]);
        $transfer = AssetAssignment::query()->where('asset_id', $asset->id)->where('source_action', 'TRANSFER')->sole();
        $this->assertSame($employee->id, $transfer->previousAssignment->employee_id);

        $this->actingAs($admin)->post(route('operations.returns.store', $transfer), [
            'returned_at' => now()->subMinute()->toDateTimeString(),
            'returned_condition' => 'damaged', 'return_location_id' => $warehouse->id,
            'next_status' => 'available',
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionMissing('error')->assertSessionHas('status', 'Asset return recorded.');
        $this->assertDatabaseHas('assets', ['id' => $asset->id, 'status' => 'available', 'location_id' => $warehouse->id]);
        $this->assertDatabaseHas('asset_returns', ['asset_id' => $asset->id, 'return_location_id' => $warehouse->id]);

        $this->actingAs($admin)->post(route('operations.disposals.store'), [
            'asset_id' => $asset->id, 'reason' => 'Demonstration end of life',
            'method' => 'recycling', 'disposed_at' => today()->toDateString(), 'confirm' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('assets', ['id' => $asset->id, 'status' => 'disposed']);
        $this->assertDatabaseHas('asset_disposals', ['asset_id' => $asset->id, 'status' => 'completed']);
        $this->assertSame(2, $purchase->remainingToRegister());
    }

    public function test_bulk_location_assignment_is_atomic_and_rejects_duplicate_assets(): void
    {
        $role = Role::query()->firstOrCreate(['slug' => User::ROLE_ADMIN], ['name' => 'Admin']);
        $this->actingAs(User::factory()->create(['role_id' => $role->id]));
        $item = Category::query()->create(['code' => 'BULK', 'name' => 'Bulk asset']);
        $location = Location::query()->create(['name' => 'Bulk location']);
        $good = Asset::query()->create(['category_id' => $item->id, 'asset_code' => 'BULK-1', 'name' => 'Good', 'condition' => 'good', 'status' => 'available']);
        $damaged = Asset::query()->create(['category_id' => $item->id, 'asset_code' => 'BULK-2', 'name' => 'Damaged', 'condition' => 'damaged', 'status' => 'available']);
        $payload = ['assignment_type' => 'location', 'location_id' => $location->id, 'assigned_at' => now()->toDateTimeString()];

        $this->post(route('operations.assignments.store'), $payload + ['asset_ids' => [$good->id, $good->id]])->assertSessionHasErrors('asset_ids.0');
        $this->post(route('operations.assignments.store'), $payload + ['asset_ids' => [$good->id, $damaged->id]])->assertSessionHas('error');
        $this->assertDatabaseCount('asset_assignments', 0);
        $this->assertSame('available', $good->fresh()->status);

        $damaged->update(['condition' => 'fair']);
        $this->post(route('operations.assignments.store'), $payload + ['asset_ids' => [$good->id, $damaged->id]])->assertSessionHasNoErrors();
        $this->assertSame(2, AssetAssignment::query()->where('assignment_type', 'location')->where('location_id', $location->id)->count());
    }
}
