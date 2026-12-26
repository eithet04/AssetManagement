<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetPurchaseRecord;
use App\Models\Brand;
use App\Models\Category;
use App\Models\ConsumableItem;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Location;
use App\Models\MaintenanceRecord;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 10: the team's list of changes (permissions, maintenance flow,
 * purchase-to-registration, one-page asset actions).
 */
class Phase10WorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_admin_and_asset_controller_can_open_transfers(): void
    {
        // Phase 11: the Transfers page is a tab on Asset operations.
        $this->actingAs($this->userWithRole(User::ROLE_ADMIN))->get(route('operations.transfers'))->assertRedirect(route('operations.assignments').'#transfers');
        $this->actingAs($this->userWithRole(User::ROLE_ASSET_CONTROLLER))->get(route('operations.assignments'))->assertOk()->assertSee('id="transfers"', false);
        $manager = $this->departmentManager();
        $this->actingAs($manager)->get(route('operations.assignments'))->assertOk()->assertDontSee('id="transfers"', false);
        $this->actingAs($manager)->get(route('operations.transfers'))->assertForbidden();
        $this->actingAs($this->userWithRole(User::ROLE_EMPLOYEE))->get(route('operations.transfers'))->assertForbidden();
    }

    public function test_asset_controller_runs_maintenance_verification_and_disposals(): void
    {
        $controller = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        foreach (['maintenance', 'verification', 'disposals'] as $page) {
            $this->actingAs($controller)->get(route("operations.{$page}"))->assertOk();
        }
        $this->actingAs($this->userWithRole(User::ROLE_ADMIN))->get(route('operations.verification'))->assertOk();
        $this->actingAs($this->departmentManager())->get(route('operations.verification'))->assertForbidden();
        $this->actingAs($this->userWithRole(User::ROLE_IT_TECHNICIAN))->get(route('operations.disposals'))->assertForbidden();
        $this->actingAs($this->departmentManager())->get(route('operations.disposals'))->assertForbidden();
        $this->actingAs($this->userWithRole(User::ROLE_ADMIN))->get(route('operations.disposals'))
            ->assertOk()->assertSee('data-dialog-open="record-disposal"', false);
    }

    public function test_menus_follow_the_new_permissions(): void
    {
        $this->actingAs($this->departmentManager())->get(route('operations.status'))
            ->assertOk()->assertDontSee(route('operations.transfers'), false);
        $this->actingAs($this->userWithRole(User::ROLE_ASSET_CONTROLLER))->get(route('asset-controller.dashboard'))
            ->assertOk()->assertSee(route('operations.maintenance'), false)->assertSee(route('operations.disposals'), false)
            ->assertSee(route('operations.verification'), false);
        $this->actingAs($this->userWithRole(User::ROLE_ADMIN))->get(route('admin.dashboard'))
            ->assertOk()->assertDontSee(route('operations.verification'), false);
        $this->actingAs($this->userWithRole(User::ROLE_IT_TECHNICIAN))->get(route('it.dashboard'))
            ->assertOk()->assertDontSee(route('operations.disposals'), false);
    }

    public function test_maintenance_goes_from_report_to_asset_controller_and_back(): void
    {
        [$employeeUser, $asset] = $this->employeeWithLaptop();
        $controller = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $technician = $this->userWithRole(User::ROLE_IT_TECHNICIAN);

        // 1. The employee reports a problem: it waits for the Asset Controller, nothing changes yet.
        $this->actingAs($employeeUser)->post(route('employee.maintenance.report'), [
            'asset_id' => $asset->id,
            'description' => 'The fan is very loud and it overheats.',
        ])->assertRedirect(route('operations.my-maintenance'));
        $record = MaintenanceRecord::query()->firstOrFail();
        $this->assertSame('reported', $record->status);
        $this->assertSame('assigned', $asset->fresh()->status);
        $this->assertSame(1, $controller->notifications()->get()->where('data.kind', 'maintenance_report')->count());
        $this->assertSame(1, $technician->notifications()->get()->where('data.kind', 'maintenance_report')->count());
        $this->actingAs($controller)->get(route('operations.maintenance'))->assertOk()
            ->assertSeeText('Pending requests')->assertSeeText('The fan is very loud');

        // A second report for the same asset is refused.
        $this->actingAs($employeeUser)->from(route('employee.dashboard'))->post(route('employee.maintenance.report'), [
            'asset_id' => $asset->id, 'description' => 'Still loud.',
        ])->assertSessionHas('error');

        // 2. The Asset Controller approves directly into in_progress.
        $this->actingAs($controller)->put(route('operations.maintenance.approve', $record))
            ->assertSessionHasNoErrors();
        $record->refresh();
        $this->assertSame('in_progress', $record->status);
        $this->assertSame('under_maintenance', $asset->fresh()->condition);

        // 3. The Asset Controller completes maintenance and restores the asset condition.
        $this->actingAs($controller)->put(route('operations.maintenance.complete', $record), [
            'final_condition' => 'good',
            'asset_status' => 'available',
            'repair_description' => 'Cleaned and replaced the fan.',
            'handover_remarks' => 'Received in good condition.',
        ])->assertSessionHasNoErrors();
        $this->assertSame('available', $asset->fresh()->status);
        $this->assertSame('good', $asset->fresh()->condition);
        $this->assertSame('completed', $record->fresh()->status);
        $this->assertSame(1, $employeeUser->notifications()->get()->where('data.kind', 'maintenance_completed')->count());
    }

    public function test_a_repaired_asset_nobody_holds_becomes_available(): void
    {
        $controller = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $asset = $this->laptop(['status' => 'available', 'condition' => 'under_maintenance']);

        $this->actingAs($controller)->post(route('operations.maintenance.store'), [
            'asset_id' => $asset->id, 'description' => 'Hinge broken.',
        ])->assertSessionHasNoErrors();
        $this->assertSame('under_maintenance', $asset->fresh()->condition);

        $record = MaintenanceRecord::query()->firstOrFail();
        $this->actingAs($controller)->put(route('operations.maintenance.complete', $record), [
            'final_condition' => 'good',
            'asset_status' => 'available',
            'repair_description' => 'Replaced the hinge.',
        ])->assertSessionHasNoErrors();
        $this->assertSame('available', $asset->fresh()->status);
        $this->assertSame('good', $asset->fresh()->condition);
    }

    public function test_department_hr_and_finance_staff_can_submit_and_only_see_their_own_requests(): void
    {
        $submitted = [];
        foreach ([User::ROLE_MANAGER, User::ROLE_HR_ADMIN_STAFF, User::ROLE_FINANCE_OFFICER] as $role) {
            $user = $this->userWithRole($role);
            $employee = Employee::createForUser($user);
            $department = Department::query()->firstOrCreate(['code' => 'MAINT-'.$role], ['name' => 'Maintenance '.$role]);
            $employee->update(['department_id' => $department->id]);
            $asset = $this->laptop([
                'status' => 'assigned',
                'current_employee_id' => $employee->id,
            ]);
            $description = 'Issue reported by '.$role.' account.';

            $this->actingAs($user)->post(route('operations.my-maintenance.store'), [
                'asset_id' => $asset->id,
                'description' => $description,
            ])->assertRedirect(route('operations.my-maintenance'));

            $this->actingAs($user)->get(route('operations.my-maintenance'))
                ->assertOk()->assertSeeText($description);
            $this->assertDatabaseHas('maintenance_records', [
                'asset_id' => $asset->id,
                'created_by_user_id' => $user->id,
                'status' => 'reported',
            ]);
            $submitted[] = [$user, $description];
        }

        [$firstUser, $firstDescription] = $submitted[0];
        $response = $this->actingAs($firstUser)->get(route('operations.my-maintenance'))
            ->assertOk()->assertSeeText($firstDescription);
        foreach (array_slice($submitted, 1) as [, $otherDescription]) {
            $response->assertDontSeeText($otherDescription);
        }
    }

    public function test_employee_can_follow_only_their_own_maintenance_requests(): void
    {
        [$employee, $asset] = $this->employeeWithLaptop();
        [$otherEmployee, $otherAsset] = $this->employeeWithLaptop();
        $ownRecord = MaintenanceRecord::query()->create([
            'asset_id' => $asset->id,
            'created_by_user_id' => $employee->id,
            'description' => 'My keyboard is sticking.',
            'status' => 'reported',
            'reported_at' => now(),
        ]);
        $otherRecord = MaintenanceRecord::query()->create([
            'asset_id' => $otherAsset->id,
            'created_by_user_id' => $otherEmployee->id,
            'description' => 'Another employee display is flickering.',
            'status' => 'reported',
            'reported_at' => now(),
        ]);

        $this->actingAs($employee)->get(route('operations.my-maintenance'))
            ->assertOk()->assertSeeText('My keyboard is sticking.')
            ->assertDontSeeText('Another employee display is flickering.');
        $this->actingAs($employee)->get(route('employee.maintenance.show', $ownRecord))->assertOk();
        $this->actingAs($employee)->get(route('employee.maintenance.show', $otherRecord))->assertForbidden();
    }

    public function test_the_asset_controller_can_turn_a_report_down(): void
    {
        [$employeeUser, $asset] = $this->employeeWithLaptop();
        $controller = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $this->actingAs($employeeUser)->post(route('employee.maintenance.report'), [
            'asset_id' => $asset->id, 'description' => 'Keyboard is a bit sticky.',
        ]);
        $record = MaintenanceRecord::query()->firstOrFail();

        $this->actingAs($controller)->put(route('operations.maintenance.reject', $record), [])->assertSessionHasErrors('rejection_reason');
        $this->actingAs($controller)->put(route('operations.maintenance.reject', $record), [
            'rejection_reason' => 'Clean it with the kit from the office; no repair needed.',
        ])->assertSessionHasNoErrors();

        $this->assertSame('rejected', $record->fresh()->status);
        $this->assertSame('assigned', $asset->fresh()->status);
        $this->assertSame(1, $employeeUser->notifications()->get()->where('data.title', 'Problem report turned down')->count());
        // After a rejection the employee can report again from their assets page.
        $this->actingAs($employeeUser)->get(route('employee.assets'))->assertOk()->assertSee('data-dialog-open="report-problem"', false);
    }

    public function test_employee_sees_only_the_actions_their_asset_allows(): void
    {
        [$employeeUser, $asset] = $this->employeeWithLaptop();

        $this->actingAs($employeeUser)->get(route('employee.assets'))->assertOk()
            ->assertSee('data-fill-asset_id="'.$asset->id.'"', false)->assertSeeText('Report a problem');

        $this->actingAs($employeeUser)->post(route('employee.maintenance.report'), [
            'asset_id' => $asset->id, 'description' => 'Battery drains fast.',
        ]);
        $this->actingAs($employeeUser)->get(route('employee.assets'))->assertOk()
            ->assertSeeText('Problem reported')->assertDontSee('data-fill-asset_id="'.$asset->id.'"', false);
    }

    public function test_a_purchase_of_several_items_is_registered_one_asset_at_a_time(): void
    {
        $finance = $this->userWithRole(User::ROLE_FINANCE_OFFICER);
        $controller = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $category = Category::query()->firstOrCreate(['code' => 'LAPTOP'], ['name' => 'Laptop']);
        Brand::query()->create([
            'name' => 'Dell',
            'normalized_name' => Brand::normalize('Dell'),
            'is_active' => true,
        ]);

        $this->actingAs($finance)->post(route('operations.purchases.store'), [
            'item_name' => 'Dell Latitude 5440',
            'category_id' => $category->id,
            'brand' => 'Dell',
            'model' => 'Latitude 5440',
            'quantity' => 2,
            'purchase_cost' => '2500000',
            'supplier' => 'City IT',
            'purchase_order_reference' => 'PO-2026-12',
            'received_at' => today()->toDateString(),
            'warranty_expiry_date' => today()->addYear()->toDateString(),
        ])->assertRedirect(route('operations.purchases'));
        $purchase = AssetPurchaseRecord::query()->sole();
        $this->assertSame(1, $controller->notifications()->get()->where('data.kind', 'purchase_recorded')->count());

        $this->actingAs($controller)->get(route('operations.assets'))->assertOk()
            ->assertSeeText('Waiting for registration')->assertSeeText('0 of 2')
            ->assertSeeText('PO-2026-12')->assertDontSeeText('PO PO-2026-12');

        $register = fn (string $serial) => $this->actingAs($controller)->post(route('operations.assets.store'), [
            'purchase_record_id' => $purchase->id,
            'name' => 'Dell Latitude 5440',
            'category_id' => $category->id,
            'brand' => 'Dell',
            'model' => 'Latitude 5440',
            'serial_number' => $serial,
            'condition' => 'good',
            'status' => 'available',
        ]);

        $register('SN-DL-1')->assertRedirect(route('operations.assets', ['purchase' => $purchase->id]).'#register-asset');
        $first = Asset::query()->where('serial_number', 'SN-DL-1')->sole();
        $this->assertSame($purchase->id, $first->purchase_record_id);
        $this->assertSame('2500000.00', $first->purchase_cost, 'Empty cost comes from the purchase.');
        $this->assertSame(today()->toDateString(), $first->purchase_date->toDateString());

        $register('SN-DL-2')->assertRedirect(route('operations.assets'));
        $second = Asset::query()->where('serial_number', 'SN-DL-2')->sole();
        $this->assertNotSame($first->asset_code, $second->asset_code, 'Each unit gets its own asset code.');

        $this->actingAs($controller)->from(route('operations.assets'))->post(route('operations.assets.store'), [
            'purchase_record_id' => $purchase->id, 'name' => 'Extra', 'category_id' => $category->id,
            'serial_number' => 'SN-DL-3', 'condition' => 'good', 'status' => 'available',
        ])->assertSessionHasErrors('registration_quantity');
        $this->assertSame(2, Asset::query()->where('purchase_record_id', $purchase->id)->count());

        // The quantity cannot drop below what is already registered.
        $this->actingAs($finance)->put(route('operations.records.update', ['type' => 'purchase', 'record' => $purchase->id]), [
            'item_name' => 'Dell Latitude 5440', 'category_id' => $category->id, 'quantity' => 1,
            'purchase_cost' => '2500000', 'supplier' => 'City IT', 'received_at' => today()->toDateString(),
        ])->assertSessionHasErrors('quantity');

        $this->actingAs($finance)->get(route('operations.purchases'))->assertOk()
            ->assertSeeText('5,000,000')->assertSeeText('PO-2026-12')->assertDontSeeText('PO PO-2026-12');
    }

    public function test_the_asset_register_counts_each_model(): void
    {
        $controller = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $this->laptop(['brand' => 'Dell', 'model' => 'Latitude 5440']);
        $this->laptop(['brand' => 'Dell', 'model' => 'Latitude 5440', 'status' => 'available', 'condition' => 'damaged']);
        $this->laptop(['brand' => 'HP', 'model' => 'ProBook 450', 'status' => 'disposed']);

        $response = $this->actingAs($controller)->get(route('operations.stock-by-model'))->assertOk()->assertSeeText('Stock by model');
        $stock = collect($response->viewData('stockSummary'));
        $dell = $stock->firstWhere('model', 'Latitude 5440');
        $this->assertSame(2, $dell['in_use_total']);
        $this->assertSame(1, $dell['available']);
        $this->assertSame(1, $dell['damaged']);
        $hp = $stock->firstWhere('model', 'ProBook 450');
        $this->assertSame(0, $hp['in_use_total']);
        $this->assertSame(1, $hp['disposed']);
        $this->get(route('operations.assets'))->assertOk()->assertDontSee('id="stock"', false);
        $this->get(route('operations.stock-by-model', ['q' => 'Latitude']))->assertOk()
            ->assertViewHas('stockSummary', fn ($rows) => $rows->count() === 1 && $rows->first()['model'] === 'Latitude 5440');
        $this->get(route('operations.stock-by-model', ['status' => 'disposed']))->assertOk()
            ->assertViewHas('stockSummary', fn ($rows) => $rows->count() === 1 && $rows->first()['disposed'] === 1);
        $this->get(route('operations.stock-by-model', ['status' => 'damaged']))->assertOk()
            ->assertViewHas('stockSummary', fn ($rows) => $rows->count() === 1 && $rows->first()['available'] === 0 && $rows->first()['damaged'] === 1);
        $this->get(route('operations.stock-by-model', ['condition' => 'damaged']))->assertOk()
            ->assertViewHas('stockSummary', fn ($rows) => $rows->count() === 1 && $rows->first()['damaged'] === 1);

    }

    public function test_stock_by_model_shows_consumable_inventory_for_a_selected_item(): void
    {
        $controller = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $item = Category::query()->create(['code' => 'AA-BATTERIES', 'name' => 'AA batteries']);
        ConsumableItem::query()->create([
            'item_id' => $item->id,
            'category_id' => $item->id,
            'unit_of_measure' => 'pack',
            'current_stock' => 10,
            'minimum_stock' => 5,
        ]);

        $response = $this->actingAs($controller)->get(route('operations.stock-by-model', ['category_id' => $item->id]));
        $response->assertOk()->assertSeeText('Consumable stock')->assertSeeText('AA batteries')
            ->assertSeeText('10')->assertSeeText('pack')->assertDontSeeText('No models match these filters.');
        $this->assertCount(0, $response->viewData('stockSummary'));
        $this->assertCount(1, $response->viewData('consumableStock'));

        $this->get(route('operations.stock-by-model', ['q' => 'AA batteries']))
            ->assertOk()->assertViewHas('consumableStock', fn ($rows) => $rows->count() === 1);
        $this->get(route('operations.stock-by-model', ['category_id' => $item->id, 'status' => 'assigned']))
            ->assertOk()->assertViewHas('consumableStock', fn ($rows) => $rows->isEmpty());
    }

    public function test_the_asset_register_offers_actions_by_status_and_comes_back_to_the_list(): void
    {
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $controller = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $returnLocation = Location::query()->create(['code' => 'P10-RETURN', 'name' => 'Phase 10 return location']);
        $available = $this->laptop();
        [, $assigned] = $this->employeeWithLaptop();
        $damaged = $this->laptop(['status' => 'available', 'condition' => 'under_maintenance']);
        $colleague = Employee::createForUser($this->userWithRole(User::ROLE_EMPLOYEE));

        $html = $this->actingAs($admin)->get(route('operations.assets'))->assertOk()->getContent();
        $this->assertStringContainsString('data-dialog-open="asset-assign" data-fill-asset_id="'.$available->id.'"', $html);
        $this->assertStringContainsString('data-dialog-open="asset-return" data-fill-asset_id="'.$assigned->id.'"', $html);
        $this->assertStringNotContainsString('data-dialog-open="asset-transfer" data-fill-asset_id="'.$damaged->id.'"', $html);
        $this->assertStringNotContainsString('data-dialog-open="asset-assign" data-fill-asset_id="'.$damaged->id.'"', $html);

        // Assign from the list, then return from the list: both come back to the asset register.
        $this->actingAs($controller)->post(route('operations.assignments.store'), [
            'asset_id' => $available->id, 'employee_id' => $colleague->id, 'assigned_at' => now()->toDateTimeString(), 'redirect_to' => 'assets',
        ])->assertRedirect(route('operations.assets'));
        $this->assertSame('assigned', $available->fresh()->status);

        $this->actingAs($admin)->post(route('operations.returns.store-for-asset'), [
            'asset_id' => $available->id, 'returned_at' => now()->addMinute()->toDateTimeString(),
            'returned_condition' => 'good', 'return_location_id' => $returnLocation->id,
            'next_status' => 'available', 'redirect_to' => 'assets',
        ])->assertRedirect(route('operations.assets'));
        $this->assertSame('available', $available->fresh()->status);

        $this->actingAs($controller)->post(route('operations.maintenance.store'), [
            'asset_id' => $damaged->id, 'description' => 'Screen flickers.', 'redirect_to' => 'assets',
        ])->assertRedirect(route('operations.assets'));
        $this->actingAs($controller)->get(route('operations.assets'))->assertOk()->assertSeeText('Under maintenance');
    }

    public function test_department_manager_is_scoped_to_department_assets_without_transfer(): void
    {
        $manager = $this->departmentManager();
        $department = Department::query()->where('code', 'IT')->firstOrFail();
        $employeeUser = $this->userWithRole(User::ROLE_EMPLOYEE);
        $employee = Employee::createForUser($employeeUser);
        $employee->update(['department_id' => $department->id]);
        $asset = $this->laptop(['status' => 'assigned', 'current_employee_id' => $employee->id]);
        AssetAssignment::query()->create(['asset_id' => $asset->id, 'employee_id' => $employee->id, 'assigned_at' => now()->subDay()]);

        $this->actingAs($manager)->get(route('operations.status'))->assertOk()
            ->assertSeeText($asset->asset_code)
            ->assertDontSee('asset-transfer', false);
    }

    public function test_asset_operations_is_one_page_and_messages_survive_the_redirect(): void
    {
        // Phase 11: assignments, returns, transfers and requests on one page; old links open the tab.
        $controller = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $asset = $this->laptop();
        $location = Location::query()->create(['code' => 'P11', 'name' => 'Phase 11 office']);

        $html = $this->actingAs($controller)->get(route('operations.assignments'))->assertOk()
            ->assertSee('<h1 class="ui-page-title">Asset operations</h1>', false)->getContent();
        foreach (['assignment-history', 'return-history', 'transfers', 'requests'] as $tab) {
            $this->assertStringContainsString('id="tab-'.$tab.'"', $html);
        }

        $this->actingAs($controller)->followingRedirects()->post(route('operations.transfers.store'), [
            'asset_id' => $asset->id, 'to_location_id' => $location->id,
            'transferred_at' => now()->toDateTimeString(), 'reason' => 'Moved to the new office.',
        ])->assertOk()->assertSeeText('Asset transferred successfully.')->assertSee('<h1 class="ui-page-title">Asset operations</h1>', false);
    }

    /**
     * @return array{0: User, 1: Asset}
     */
    protected function employeeWithLaptop(): array
    {
        $employeeUser = $this->userWithRole(User::ROLE_EMPLOYEE);
        $employee = Employee::createForUser($employeeUser);
        $asset = $this->laptop(['status' => 'assigned', 'current_employee_id' => $employee->id]);
        AssetAssignment::query()->create(['asset_id' => $asset->id, 'employee_id' => $employee->id, 'assigned_at' => now()->subDay()]);

        return [$employeeUser, $asset];
    }

    protected function departmentManager(): User
    {
        $user = $this->userWithRole(User::ROLE_MANAGER);
        $department = Department::query()->firstOrCreate(['code' => 'IT'], ['name' => 'IT']);
        Employee::createForUser($user)->update(['department_id' => $department->id]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function laptop(array $attributes = []): Asset
    {
        $category = Category::query()->firstOrCreate(['code' => 'LAPTOP'], ['name' => 'Laptop']);

        return Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'P10-'.fake()->unique()->numberBetween(1000, 9999),
            'name' => 'Test laptop',
            'status' => 'available',
            'condition' => 'good',
            ...$attributes,
        ]);
    }

    protected function userWithRole(string $slug): User
    {
        $role = Role::query()->firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);

        return User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
    }
}
