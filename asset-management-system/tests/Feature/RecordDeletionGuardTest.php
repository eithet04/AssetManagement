<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetDisposal;
use App\Models\AssetRequest;
use App\Models\Brand;
use App\Models\CatalogItem;
use App\Models\Category;
use App\Models\ConsumableItem;
use App\Models\ConsumableTransaction;
use App\Models\Department;
use App\Models\DisposalMethod;
use App\Models\DisposalReason;
use App\Models\Employee;
use App\Models\JobTitle;
use App\Models\Location;
use App\Models\MaintenanceProblemType;
use App\Models\MaintenanceRecord;
use App\Models\PurchaseMaster;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecordDeletionGuardTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $role = Role::query()->firstOrCreate(['slug' => User::ROLE_ADMIN], ['name' => 'Administrator', 'is_system' => true]);

        return User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
    }

    public function test_in_use_master_data_cannot_be_deleted_or_deactivated_and_unused_records_can(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        // 1. Item (Category)
        $usedItem = Category::query()->create(['code' => 'USED-ITEM', 'name' => 'Used Item', 'is_active' => true]);
        $unusedItem = Category::query()->create(['code' => 'FREE-ITEM', 'name' => 'Unused Item', 'is_active' => true]);
        $usedBrand = Brand::query()->create(['name' => 'Used Brand', 'normalized_name' => 'used brand', 'is_active' => true]);
        $unusedBrand = Brand::query()->create(['name' => 'Unused Brand', 'normalized_name' => 'unused brand', 'is_active' => true]);
        $usedLocation = Location::query()->create(['name' => 'Used Location', 'is_active' => true]);
        $unusedLocation = Location::query()->create(['name' => 'Unused Location', 'is_active' => true]);

        $catalogItem = CatalogItem::resolve($usedItem->id, 'Test Laptop', $usedBrand->id, 'X1');
        $asset = Asset::query()->create([
            'category_id' => $usedItem->id,
            'catalog_item_id' => $catalogItem->id,
            'location_id' => $usedLocation->id,
            'asset_code' => 'GUARD-001',
            'name' => 'Test Laptop',
            'status' => 'available',
            'condition' => 'good',
        ]);

        // Item used by asset -> blocked on both DELETE and PUT(is_active=0)
        $this->delete(route('admin.categories.destroy', $usedItem))->assertSessionHasErrors('is_active');
        $this->put(route('admin.categories.update', $usedItem), ['name' => 'Used Item', 'is_active' => 0])->assertSessionHasErrors('is_active');
        $this->assertTrue($usedItem->fresh()->is_active);
        // Unused item -> allowed
        $this->delete(route('admin.categories.destroy', $unusedItem))->assertSessionHasNoErrors();
        $this->assertFalse($unusedItem->fresh()->is_active);

        // 2. Brand used by asset -> blocked
        $this->patch(route('operations.brands.toggle', $usedBrand))->assertSessionHasErrors('is_active');
        $this->put(route('operations.brands.update', $usedBrand), ['name' => 'Used Brand', 'is_active' => 0])->assertSessionHasErrors('is_active');
        $this->assertTrue($usedBrand->fresh()->is_active);
        // Unused brand -> allowed
        $this->patch(route('operations.brands.toggle', $unusedBrand))->assertSessionHasNoErrors();
        $this->assertFalse($unusedBrand->fresh()->is_active);

        // 3. Location used by asset -> blocked
        $this->delete(route('admin.locations.destroy', $usedLocation))->assertSessionHasErrors('is_active');
        $this->assertTrue($usedLocation->fresh()->is_active);
        // Unused location -> allowed
        $this->delete(route('admin.locations.destroy', $unusedLocation))->assertSessionHasNoErrors();
        $this->assertFalse($unusedLocation->fresh()->is_active);

        // 4. Supplier used by purchase -> blocked
        $usedSupplier = Supplier::query()->create(['name' => 'Used Supplier', 'normalized_name' => 'used supplier', 'is_active' => true]);
        $unusedSupplier = Supplier::query()->create(['name' => 'Unused Supplier', 'normalized_name' => 'unused supplier', 'is_active' => true]);
        PurchaseMaster::query()->create([
            'supplier_id' => $usedSupplier->id,
            'supplier' => $usedSupplier->name,
            'received_at' => today(),
            'recorded_by_user_id' => $admin->id,
        ]);
        $this->patch(route('operations.suppliers.toggle', $usedSupplier))->assertSessionHasErrors('is_active');
        $this->assertTrue($usedSupplier->fresh()->is_active);
        $this->patch(route('operations.suppliers.toggle', $unusedSupplier))->assertSessionHasNoErrors();
        $this->assertFalse($unusedSupplier->fresh()->is_active);

        // 5. Disposal Method & Disposal Reason used by disposal -> blocked
        $usedMethod = DisposalMethod::query()->create(['name' => 'Used Method', 'code' => 'used_method', 'normalized_name' => 'used method', 'is_active' => true]);
        $unusedMethod = DisposalMethod::query()->create(['name' => 'Unused Method', 'code' => 'unused_method', 'normalized_name' => 'unused method', 'is_active' => true]);
        $usedReason = DisposalReason::query()->create(['name' => 'Used Reason', 'code' => 'used_reason', 'normalized_name' => 'used reason', 'is_active' => true]);
        $unusedReason = DisposalReason::query()->create(['name' => 'Unused Reason', 'code' => 'unused_reason', 'normalized_name' => 'unused reason', 'is_active' => true]);
        AssetDisposal::query()->create([
            'asset_id' => $asset->id,
            'requested_by_user_id' => $admin->id,
            'performed_by_user_id' => $admin->id,
            'reason' => $usedReason->name,
            'disposal_reason_id' => $usedReason->id,
            'method' => $usedMethod->code,
            'disposal_method_id' => $usedMethod->id,
            'status' => 'completed',
            'disposed_at' => today(),
        ]);
        $this->patch(route('operations.disposal-methods.toggle', $usedMethod))->assertSessionHasErrors('is_active');
        $this->patch(route('operations.disposal-reasons.toggle', $usedReason))->assertSessionHasErrors('is_active');
        $this->assertTrue($usedMethod->fresh()->is_active);
        $this->assertTrue($usedReason->fresh()->is_active);
        $this->patch(route('operations.disposal-methods.toggle', $unusedMethod))->assertSessionHasNoErrors();
        $this->patch(route('operations.disposal-reasons.toggle', $unusedReason))->assertSessionHasNoErrors();
        $this->assertFalse($unusedMethod->fresh()->is_active);
        $this->assertFalse($unusedReason->fresh()->is_active);

        // 6. Problem Type used by maintenance -> blocked
        $usedType = MaintenanceProblemType::query()->create(['code' => 'used_fault', 'name' => 'Used Fault', 'normalized_name' => 'used fault', 'is_active' => true]);
        $unusedType = MaintenanceProblemType::query()->create(['code' => 'unused_fault', 'name' => 'Unused Fault', 'normalized_name' => 'unused fault', 'is_active' => true]);
        MaintenanceRecord::query()->create([
            'asset_id' => $asset->id,
            'created_by_user_id' => $admin->id,
            'problem_type' => $usedType->code,
            'description' => 'Needs repair',
            'status' => 'reported',
            'reported_at' => now(),
        ]);
        $this->patch(route('operations.problem-types.toggle', $usedType))->assertSessionHasErrors('is_active');
        $this->assertTrue($usedType->fresh()->is_active);
        $this->patch(route('operations.problem-types.toggle', $unusedType))->assertSessionHasNoErrors();
        $this->assertFalse($unusedType->fresh()->is_active);

        // 7. Job Title & Department used by employee -> blocked
        $usedDept = Department::query()->create(['code' => 'USED-DEPT', 'name' => 'Used Dept', 'is_active' => true]);
        $unusedDept = Department::query()->create(['code' => 'FREE-DEPT', 'name' => 'Unused Dept', 'is_active' => true]);
        $usedTitle = JobTitle::query()->create(['name' => 'Used Title', 'normalized_name' => 'used title', 'is_active' => true]);
        $unusedTitle = JobTitle::query()->create(['name' => 'Unused Title', 'normalized_name' => 'unused title', 'is_active' => true]);

        $employeeRole = Role::query()->firstOrCreate(['slug' => User::ROLE_EMPLOYEE], ['name' => 'Employee', 'is_system' => true]);
        $empUser = User::factory()->create(['role_id' => $employeeRole->id, 'is_active' => true]);
        $employee = Employee::createForUser($empUser);
        $employee->update(['department_id' => $usedDept->id, 'job_title_id' => $usedTitle->id, 'job_title' => $usedTitle->name]);

        $this->delete(route('admin.departments.destroy', $usedDept))->assertSessionHasErrors('is_active');
        $this->delete(route('admin.job-titles.destroy', $usedTitle))->assertSessionHasErrors('is_active');
        $this->assertTrue($usedDept->fresh()->is_active);
        $this->assertTrue($usedTitle->fresh()->is_active);
        $this->delete(route('admin.departments.destroy', $unusedDept))->assertSessionHasNoErrors();
        $this->delete(route('admin.job-titles.destroy', $unusedTitle))->assertSessionHasNoErrors();
        $this->assertFalse($unusedDept->fresh()->is_active);
        $this->assertFalse($unusedTitle->fresh()->is_active);

        // 8. Consumable item with stock/transactions -> blocked
        $usedConsumable = ConsumableItem::query()->create([
            'name' => 'Used Paper', 'unit_of_measure' => 'ream', 'current_stock' => 5, 'minimum_stock' => 1, 'is_active' => true,
        ]);
        ConsumableTransaction::query()->create([
            'consumable_item_id' => $usedConsumable->id,
            'type' => 'in',
            'quantity_change' => 5,
            'previous_stock' => 0,
            'new_stock' => 5,
            'occurred_at' => now(),
            'recorded_by_user_id' => $admin->id,
        ]);
        $unusedConsumable = ConsumableItem::query()->create([
            'name' => 'Empty Paper', 'unit_of_measure' => 'ream', 'current_stock' => 0, 'minimum_stock' => 1, 'is_active' => true,
        ]);
        $this->put(route('operations.consumables.status', $usedConsumable))->assertSessionHasErrors('is_active');
        $this->assertTrue($usedConsumable->fresh()->is_active);
        $this->put(route('operations.consumables.status', $unusedConsumable))->assertSessionHasNoErrors();
        $this->assertFalse($unusedConsumable->fresh()->is_active);

        // 9. Employee with pending asset request -> blocked from deactivation
        AssetRequest::query()->create([
            'requester_user_id' => $empUser->id,
            'department_id' => $usedDept->id,
            'category_id' => $usedItem->id,
            'business_reason' => 'Need laptop',
            'status' => 'pending',
        ]);
        $this->delete(route('admin.users.destroy', $empUser))->assertSessionHasErrors('is_active');
        $this->assertTrue($empUser->fresh()->is_active);
    }
}
