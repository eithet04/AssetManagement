<?php

namespace Tests\Feature;

use App\Actions\Assets\ImportAssetsFromCsv;
use App\Actions\Assets\RegisterAsset;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetRequest;
use App\Models\Category;
use App\Models\Employee;
use App\Models\Location;
use App\Models\MaintenanceRecord;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AssetStateRulesTest extends TestCase
{
    use RefreshDatabase;

    private function actor(string $role = User::ROLE_ADMIN): User
    {
        $role = Role::query()->firstOrCreate(['slug' => $role], ['name' => $role]);

        return User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
    }

    private function asset(array $overrides = []): Asset
    {
        $category = Category::query()->firstOrCreate(['code' => 'STATE'], ['name' => 'State']);

        return Asset::query()->create($overrides + ['category_id' => $category->id, 'asset_code' => 'STATE-'.str()->ulid(), 'name' => 'State laptop', 'status' => 'available', 'condition' => 'good']);
    }

    public function test_manual_condition_update_preserves_status_and_rejects_status_changes(): void
    {
        $asset = $this->asset();
        $this->actingAs($this->actor())->put(route('operations.status.update', $asset), [
            'condition' => 'fair', 'remarks' => 'Routine inspection.',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame('fair', $asset->fresh()->condition);
        $this->assertSame('available', $asset->fresh()->status);
        $this->put(route('operations.status.update', $asset), [
            'status' => 'assigned', 'condition' => 'fair', 'remarks' => 'Attempt manual status.',
        ])->assertSessionHasErrors('status');
        $this->assertSame('available', $asset->fresh()->status);
    }

    public function test_master_edit_cannot_move_an_available_asset(): void
    {
        $source = Location::query()->create(['code' => 'MASTER-SOURCE', 'name' => 'Source']);
        $destination = Location::query()->create(['code' => 'MASTER-DEST', 'name' => 'Destination']);
        $asset = $this->asset(['location_id' => $source->id]);
        $details = ['asset_code' => $asset->asset_code, 'name' => $asset->name,
            'category_id' => $asset->category_id, 'condition' => 'good', 'location_id' => $destination->id];
        $this->actingAs($this->actor())->put(route('operations.assets.update', $asset), $details)
            ->assertSessionHasErrors('location_id');
        $this->put(route('admin.assets.update', $asset), $details)->assertSessionHasErrors('location_id');
        $this->assertEquals($source->id, $asset->fresh()->location_id);
    }

    public function test_warehouse_relocation_uses_location_assignment_and_return(): void
    {
        $actor = $this->actor(User::ROLE_ADMIN);
        $source = Location::query()->create(['code' => 'WH-SOURCE', 'name' => 'Source warehouse']);
        $destination = Location::query()->create(['code' => 'WH-DEST', 'name' => 'Destination warehouse']);
        $asset = $this->asset(['location_id' => $source->id]);
        $this->actingAs($actor)->post(route('operations.assignments.store'), [
            'asset_id' => $asset->id, 'assignment_type' => 'location', 'location_id' => $source->id,
            'assigned_at' => now()->toDateTimeString(), 'remarks' => 'Warehouse relocation.',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $assignment = $asset->assignments()->whereNull('closed_at')->sole();
        $this->post(route('operations.returns.store', $assignment), [
            'returned_at' => now()->toDateTimeString(), 'returned_condition' => 'good',
            'return_location_id' => $destination->id, 'next_status' => 'available',
            'remarks' => 'Received at destination warehouse.',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame('available', $asset->fresh()->status);
        $this->assertEquals($destination->id, $asset->fresh()->location_id);
        $this->assertNotNull($assignment->fresh()->closed_at);
        $this->assertDatabaseHas('asset_activities', ['asset_id' => $asset->id, 'action_type' => 'returned']);
    }

    public function test_master_edit_rejects_status_changes_on_both_routes(): void
    {
        $asset = $this->asset();
        $details = ['asset_code' => $asset->asset_code, 'name' => $asset->name,
            'category_id' => $asset->category_id, 'condition' => 'good', 'status' => 'disposed'];
        $this->actingAs($this->actor());
        foreach (['operations.assets.update', 'admin.assets.update'] as $route) {
            $this->put(route($route, $asset), $details)->assertSessionHasErrors('status');
        }
        $this->assertSame('available', $asset->fresh()->status);
        $this->assertDatabaseCount('asset_status_histories', 0);
    }

    public function test_employee_cannot_manually_update_condition(): void
    {
        $asset = $this->asset();
        $this->actingAs($this->actor(User::ROLE_EMPLOYEE))->put(route('operations.status.update', $asset), [
            'condition' => 'fair', 'remarks' => 'Attempt unauthorized change.',
        ])->assertForbidden();
        $this->assertSame('good', $asset->fresh()->condition);
    }

    public function test_damaged_and_maintenance_conditions_can_be_available_and_storage_is_not_an_assignment(): void
    {
        $admin = $this->actor();
        $location = Location::query()->create(['code' => 'STORE', 'name' => 'Warehouse']);
        $category = Category::query()->create(['code' => 'REG-STATE', 'name' => 'Registration state']);
        foreach (['damaged', 'under_maintenance', 'good', 'fair'] as $condition) {
            $asset = app(RegisterAsset::class)->handle(['category_id' => $category->id, 'name' => 'Stored laptop', 'condition' => $condition, 'status' => 'available', 'location_id' => $location->id, 'purchase_cost' => 123], $admin->id);
            $this->assertSame('available', $asset->status);
            $this->assertSame($condition, $asset->condition);
            $this->assertNull($asset->current_employee_id);
            $this->assertEquals($location->id, $asset->location_id);
            $this->assertSame('123.00', $asset->purchase_cost);
            $this->assertSame(0, $asset->assignments()->count());
            $this->assertSame(0, $asset->activities()->count());
        }
    }

    public function test_damaged_and_maintenance_assets_cannot_receive_employee_or_location_assignments_or_transfers(): void
    {
        $admin = $this->actor();
        $employee = Employee::createForUser($this->actor(User::ROLE_EMPLOYEE));
        $location = Location::query()->create(['code' => 'DEST', 'name' => 'Destination']);
        foreach (['damaged', 'under_maintenance'] as $condition) {
            $asset = $this->asset(['condition' => $condition]);
            foreach (['employee', 'location'] as $type) {
                $this->actingAs($admin)->post(route('operations.assignments.store'), ['asset_id' => $asset->id, 'assignment_type' => $type, 'employee_id' => $type === 'employee' ? $employee->id : null, 'location_id' => $type === 'location' ? $location->id : null, 'assigned_at' => now()->toDateTimeString()])->assertSessionHas('error');
                $this->post(route('operations.transfers.store'), ['asset_id' => $asset->id, 'to_employee_id' => $type === 'employee' ? $employee->id : null, 'to_location_id' => $type === 'location' ? $location->id : null, 'transferred_at' => now()->toDateTimeString(), 'reason' => 'Attempt new allocation'])->assertSessionHas('error');
            }
            $this->assertSame('available', $asset->fresh()->status);
            $this->assertSame(0, $asset->assignments()->count());
            $this->assertFalse(Asset::query()->assignable()->whereKey($asset->id)->exists());
        }
    }

    public function test_assignment_transfer_and_damaged_return_keep_current_state_and_history_consistent(): void
    {
        $admin = $this->actor(User::ROLE_ADMIN);
        $one = Employee::createForUser($this->actor(User::ROLE_EMPLOYEE));
        $two = Employee::createForUser($this->actor(User::ROLE_EMPLOYEE));
        $warehouse = Location::query()->create(['code' => 'WH', 'name' => 'Warehouse']);
        foreach (['good', 'fair'] as $condition) {
            $asset = $this->asset(['condition' => $condition, 'location_id' => $warehouse->id]);
            $this->actingAs($admin)->post(route('operations.assignments.store'), ['asset_id' => $asset->id, 'employee_id' => $one->id, 'assigned_at' => now()->toDateTimeString()])->assertSessionHasNoErrors()->assertSessionMissing('error');
            $initial = $asset->assignments()->whereNull('closed_at')->sole();
            $this->assertSame('assigned', $asset->fresh()->status);
            $this->assertEquals($one->id, $asset->fresh()->current_employee_id);
            $this->assertNull($asset->fresh()->location_id);
            $this->post(route('operations.transfers.store'), ['asset_id' => $asset->id, 'to_employee_id' => $two->id, 'transferred_at' => now()->toDateTimeString(), 'reason' => 'Team handover'])->assertSessionHasNoErrors()->assertSessionMissing('error');
            $active = $asset->assignments()->whereNull('closed_at')->sole();
            $this->assertEquals($initial->id, $active->previous_assignment_id);
            $this->assertEquals($two->id, $asset->fresh()->current_employee_id);
            $this->assertNotNull($initial->fresh()->closed_at);
            $this->post(route('operations.returns.store', $active), ['returned_at' => now()->toDateTimeString(), 'returned_condition' => 'damaged', 'next_status' => 'available', 'return_location_id' => $warehouse->id])->assertSessionHasNoErrors()->assertSessionMissing('error');
            $this->assertSame('available', $asset->fresh()->status);
            $this->assertSame('damaged', $asset->fresh()->condition);
            $this->assertNull($asset->fresh()->current_employee_id);
            $this->assertNull($asset->fresh()->currentAssignment);
            $this->assertDatabaseHas('asset_activities', ['asset_id' => $asset->id, 'action_type' => 'returned', 'previous_status' => 'assigned', 'new_status' => 'available', 'new_condition' => 'damaged']);
        }
    }

    public function test_explicit_location_allocation_differs_from_unassigned_warehouse_storage(): void
    {
        $admin = $this->actor();
        $location = Location::query()->create(['code' => 'ALLOCATED', 'name' => 'Office']);
        $asset = $this->asset(['location_id' => $location->id]);
        $this->assertNull($asset->currentAssignment);
        $this->actingAs($admin)->post(route('operations.assignments.store'), ['asset_id' => $asset->id, 'assignment_type' => 'location', 'location_id' => $location->id, 'assigned_at' => now()->toDateTimeString()])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame('assigned', $asset->fresh()->status);
        $this->assertNull($asset->fresh()->current_employee_id);
        $this->assertSame('location', $asset->fresh()->currentAssignment->assignment_type);
        $this->put(route('operations.status.update', $asset), ['status' => 'available', 'condition' => 'good'])->assertSessionHasErrors('status');
    }

    public function test_maintenance_is_a_condition_and_failed_repair_returns_available_damaged(): void
    {
        $controller = $this->actor(User::ROLE_ASSET_CONTROLLER);
        $asset = $this->asset(['condition' => 'damaged']);
        $this->actingAs($controller)->post(route('operations.maintenance.store'), ['asset_id' => $asset->id, 'description' => 'Broken screen requires inspection.'])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $record = MaintenanceRecord::query()->sole();
        $this->assertSame('available', $asset->fresh()->status);
        $this->assertSame('under_maintenance', $asset->fresh()->condition);
        $this->actingAs($controller)->put(route('operations.maintenance.complete', $record), [
            'final_condition' => 'damaged',
            'asset_status' => 'available',
            'repair_description' => 'No replacement parts available.',
            'handover_remarks' => 'Screen cannot be repaired.',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame('available', $asset->fresh()->status);
        $this->assertSame('damaged', $asset->fresh()->condition);
        $this->assertFalse(Asset::query()->assignable()->whereKey($asset->id)->exists());
        $this->assertDatabaseHas('asset_activities', ['asset_id' => $asset->id, 'action_type' => 'maintenance_completed', 'previous_status' => 'available', 'new_status' => 'available', 'previous_condition' => 'under_maintenance', 'new_condition' => 'damaged']);
    }

    public function test_migration_reclassifies_synthetic_storage_and_preserves_real_location_custody(): void
    {
        $location = Location::query()->create(['code' => 'MIGRATION-WH', 'name' => 'Warehouse']);
        $stored = $this->asset(['status' => 'assigned', 'location_id' => $location->id]);
        $synthetic = AssetAssignment::query()->create(['asset_id' => $stored->id, 'assignment_type' => 'location', 'location_id' => $location->id, 'assigned_at' => now()->subDay(), 'remarks' => 'Current holder/location reconciled during asset state migration.']);
        $allocated = $this->asset(['status' => 'assigned', 'location_id' => $location->id]);
        $real = AssetAssignment::query()->create(['asset_id' => $allocated->id, 'assignment_type' => 'location', 'location_id' => $location->id, 'assigned_at' => now()->subDay(), 'remarks' => 'Explicit location allocation']);
        $damaged = $this->asset(['condition' => 'damaged']);
        DB::table('assets')->where('id', $damaged->id)->update(['status' => 'under_maintenance']);
        $migration = require database_path('migrations/2026_11_30_090000_revise_asset_status_and_condition.php');
        $migration->up();
        $this->assertSame('available', $stored->fresh()->status);
        $this->assertEquals($location->id, $stored->fresh()->location_id);
        $this->assertNotNull($synthetic->fresh()->closed_at);
        $this->assertSame('assigned', $allocated->fresh()->status);
        $this->assertNull($real->fresh()->closed_at);
        $this->assertSame('available', $damaged->fresh()->status);
        $this->assertSame('damaged', $damaged->fresh()->condition);
        $count = DB::table('asset_activities')->count();
        $migration->up();
        $this->assertEquals($count, DB::table('asset_activities')->count());
    }

    public function test_a_damaged_available_asset_cannot_fulfil_a_request_and_the_request_is_not_partially_updated(): void
    {
        $admin = $this->actor();
        $requester = $this->actor(User::ROLE_EMPLOYEE);
        Employee::createForUser($requester);
        $asset = $this->asset(['condition' => 'damaged']);
        $request = AssetRequest::query()->create(['requester_user_id' => $requester->id, 'category_id' => $asset->category_id, 'business_reason' => 'Equipment for work.', 'status' => 'approved']);
        $this->actingAs($admin)->post(route('operations.requests.fulfill', $request), ['asset_id' => $asset->id])->assertSessionHas('error');
        $this->assertSame('approved', $request->fresh()->status);
        $this->assertNull($request->fresh()->fulfilled_asset_id);
        $this->assertSame('available', $asset->fresh()->status);
        $this->assertSame(0, $asset->assignments()->count());
    }

    public function test_maintenance_keeps_current_custody_until_repaired_asset_receipt(): void
    {
        $controller = $this->actor(User::ROLE_ASSET_CONTROLLER);
        $employee = Employee::createForUser($this->actor(User::ROLE_EMPLOYEE));
        $asset = $this->asset(['status' => 'assigned', 'current_employee_id' => $employee->id]);
        $assignment = AssetAssignment::query()->create(['asset_id' => $asset->id, 'employee_id' => $employee->id, 'assigned_at' => now()->subDay()]);
        $this->actingAs($controller)->post(route('operations.maintenance.store'), ['asset_id' => $asset->id, 'description' => 'Overheating laptop needs servicing.'])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $record = MaintenanceRecord::query()->sole();
        $this->assertSame('assigned', $asset->fresh()->status);
        $this->assertSame('under_maintenance', $asset->fresh()->condition);
        $this->assertEquals($employee->id, $asset->fresh()->current_employee_id);
        $this->assertNull($assignment->fresh()->closed_at);
        $this->actingAs($controller)->put(route('operations.maintenance.complete', $record), [
            'final_condition' => 'fair',
            'asset_status' => 'available',
            'repair_description' => 'Cooling fan replaced.',
            'handover_remarks' => 'Thermal testing passed.',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame('available', $asset->fresh()->status);
        $this->assertSame('fair', $asset->fresh()->condition);
        $this->assertNull($asset->fresh()->current_employee_id);
        $this->assertNotNull($assignment->fresh()->closed_at);
        $this->assertTrue(Asset::query()->assignable()->whereKey($asset->id)->exists());
    }

    public function test_damaged_stock_is_shown_as_damaged_and_excluded_from_available_counts_and_filters(): void
    {
        $admin = $this->actor();
        $healthy = $this->asset();
        $damaged = $this->asset(['condition' => 'damaged']);
        $maintenance = $this->asset(['condition' => 'under_maintenance']);
        $pickerIds = collect($this->actingAs($admin)
            ->getJson(route('operations.assignments.available-assets', ['category_id' => $healthy->category_id]))
            ->assertOk()
            ->json('data'))->pluck('id');
        $this->assertTrue($pickerIds->contains($healthy->id));
        $this->assertFalse($pickerIds->contains($damaged->id));
        $this->assertFalse($pickerIds->contains($maintenance->id));
        $report = $this->get(route('operations.reports', ['type' => 'available']))->assertOk()->viewData('reportRows');
        $this->assertTrue($report->contains('id', $healthy->id));
        $this->assertFalse($report->contains('id', $damaged->id));
        $this->assertFalse($report->contains('id', $maintenance->id));
        $this->assertSame('damaged', $damaged->display_status);
        $this->assertSame('under_maintenance', $maintenance->display_status);
        $this->assertSame('available', $maintenance->fresh()->status);
        $this->assertEquals(1, Asset::displayStatusCounts()->get('available'));
        $this->assertEquals(1, Asset::displayStatusCounts()->get('damaged'));
        $this->assertEquals(1, Asset::displayStatusCounts()->get('under_maintenance'));
        $this->assertEquals(3, Asset::displayStatusCounts()->sum());
        $this->get(route('admin.dashboard'))->assertOk()->assertViewHas('availableAssets', 1);
        $filtered = $this->get(route('operations.assets', ['status' => 'available']))->assertOk()->viewData('assets');
        $this->assertFalse($filtered->contains('id', $damaged->id));
        $this->assertFalse($filtered->contains('id', $maintenance->id));
        $damagedFiltered = $this->get(route('operations.assets', ['status' => 'damaged']))->assertOk()->viewData('assets');
        $this->assertTrue($damagedFiltered->contains('id', $damaged->id));
        $this->assertFalse($damagedFiltered->contains('id', $healthy->id));
        $all = $this->get(route('operations.assets'))->assertOk();
        $this->assertTrue($all->viewData('assets')->contains('id', $maintenance->id));
        $all->assertSee('data-status="damaged"', false);
        $summary = $this->get(route('operations.reports', ['type' => 'status_condition']))->assertOk()->viewData('reportRows');
        $this->assertSame('damaged', $summary->first(fn ($row) => $row->condition === 'damaged')->display_status);
        $this->assertEquals(1, $this->get(route('operations.stock-by-model'))->assertOk()->viewData('stockSummary')->sum('available'));

    }

    public function test_location_assignment_returns_to_a_selected_location_once(): void
    {
        $controller = $this->actor(User::ROLE_ADMIN);
        $from = Location::query()->create(['name' => 'Meeting room']);
        $storage = Location::query()->create(['name' => 'Main storeroom']);
        $asset = $this->asset();
        $this->actingAs($controller)->post(route('operations.assignments.store'), [
            'asset_id' => $asset->id, 'assignment_type' => 'location', 'location_id' => $from->id,
            'assigned_at' => now()->subDay()->toDateTimeString(),
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $assignment = $asset->assignments()->sole();
        $payload = ['return_location_id' => $storage->id, 'returned_at' => now()->toDateTimeString(),
            'returned_condition' => 'damaged', 'next_status' => 'available'];
        $this->post(route('operations.returns.store', $assignment), $payload)->assertSessionHasNoErrors()->assertSessionMissing('error');
        $return = $asset->returns()->sole();
        $this->assertEquals($storage->id, $return->return_location_id);
        $this->assertEquals($storage->id, $asset->fresh()->location_id);
        $this->assertSame('available', $asset->fresh()->status);
        $this->assertSame('damaged', $asset->fresh()->condition);
        $this->assertNotNull($assignment->fresh()->closed_at);
        $this->assertDatabaseHas('asset_activities', ['asset_id' => $asset->id, 'action_type' => 'returned', 'reference_type' => 'asset_returns', 'reference_id' => $return->id]);
        $this->post(route('operations.returns.store', $assignment), $payload)->assertSessionHas('error');
        $this->assertSame(1, $asset->returns()->count());
        $this->assertFalse(Asset::query()->assignable()->whereKey($asset->id)->exists());
        $this->get(route('operations.assignments'))->assertOk()
            ->assertSeeText($from->name)
            ->assertSeeText($storage->name)
            ->assertSeeText($controller->name);
    }

    public function test_csv_import_accepts_available_damaged_and_maintenance_conditions(): void
    {
        $admin = $this->actor();
        $category = Category::query()->create(['code' => 'CSV-STATE', 'name' => 'Import item']);
        $headers = ['Asset', 'Asset code', 'Item', 'Serial number', 'Location', 'Purchase Date', 'Purchase Cost', 'Condition', 'Status'];
        $rows = [
            ['CSV damaged', 'CSV-DAMAGE', $category->name, '', '', '', '100', 'Damaged', 'Available'],
            ['CSV repair', 'CSV-MAINT', $category->name, '', '', '', '100', 'Under maintenance', 'Available'],
        ];
        $content = implode(',', $headers)."\n".implode(',', $rows[0])."\n".implode(',', $rows[1])."\n";
        $file = UploadedFile::fake()->createWithContent('asset-state.csv', $content);
        $this->actingAs($admin);
        $this->assertSame(2, app(ImportAssetsFromCsv::class)->handle($file, $admin->id));
        $this->assertDatabaseHas('assets', ['asset_code' => 'CSV-DAMAGE', 'status' => 'available', 'condition' => 'damaged']);
        $this->assertDatabaseHas('assets', ['asset_code' => 'CSV-MAINT', 'status' => 'available', 'condition' => 'under_maintenance']);
        $this->assertDatabaseCount('asset_assignments', 0);
        $this->assertDatabaseCount('asset_activities', 0);
    }
}
