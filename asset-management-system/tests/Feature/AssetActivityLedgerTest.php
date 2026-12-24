<?php

namespace Tests\Feature;

use App\Actions\Assets\RegisterAsset;
use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetAssignment;
use App\Models\AssetDisposal;
use App\Models\AssetReturn;
use App\Models\AssetStatusHistory;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Employee;
use App\Models\Location;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AssetActivityLedgerTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        $role = Role::query()->firstOrCreate(['slug' => $role], ['name' => $role]);

        return User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
    }

    public function test_registration_comes_from_creation_and_audit_without_an_activity_row(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $category = Category::query()->create(['code' => 'LEDGER-REG', 'name' => 'Ledger registration']);
        $this->actingAs($admin);
        $asset = app(RegisterAsset::class)->handle(['category_id' => $category->id, 'asset_code' => 'LEDGER-REG-1', 'name' => 'Registered laptop', 'status' => 'available', 'condition' => 'good'], $admin->id);
        $this->assertEquals($admin->id, $asset->created_by);
        $this->assertNotNull($asset->created_at);
        $this->assertSame(0, $asset->activities()->count());
        $this->assertTrue(AuditLog::query()->where('subject_type', Asset::class)->where('subject_id', $asset->id)->where('action', 'created')->exists());
        $this->get(route('assets.lifecycle', $asset))->assertOk()->assertSeeText('Asset registered')->assertSeeText('Derived from asset creation details and the audit log');
        $this->assertSame(0, $asset->activities()->count());
    }

    public function test_core_transactions_have_references_actor_time_and_complete_state_snapshots(): void
    {
        $this->travelTo(now()->startOfSecond());
        $admin = $this->user(User::ROLE_ADMIN);
        $manager = $this->user(User::ROLE_MANAGER);
        $sender = $this->user(User::ROLE_EMPLOYEE);
        $recipient = $this->user(User::ROLE_EMPLOYEE);
        $one = Employee::createForUser($sender);
        $two = Employee::createForUser($recipient);
        $returnLocation = Location::query()->create(['code' => 'LEDGER-RETURN', 'name' => 'Ledger return room']);
        $category = Category::query()->create(['code' => 'LEDGER', 'name' => 'Ledger']);
        $this->actingAs($admin);
        $asset = app(RegisterAsset::class)->handle(['category_id' => $category->id, 'asset_code' => 'LEDGER-1', 'name' => 'Ledger laptop', 'status' => 'available', 'condition' => 'good'], $admin->id);
        $this->post(route('operations.assignments.store'), ['asset_id' => $asset->id, 'employee_id' => $one->id, 'assigned_at' => now()->subDay()->toDateTimeString()])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $initial = AssetAssignment::query()->where('asset_id', $asset->id)->sole();
        $this->assertTrue(AssetActivity::query()->where('action_type', 'assigned')->sole()->occurred_at->equalTo($initial->assigned_at));
        $this->assertDatabaseHas('asset_activities', ['asset_id' => $asset->id, 'action_type' => 'assigned', 'reference_type' => 'asset_assignments', 'reference_id' => $initial->id, 'previous_status' => 'available', 'new_status' => 'assigned', 'previous_condition' => 'good', 'new_condition' => 'good', 'performed_by_user_id' => $admin->id]);
        $this->actingAs($admin)->post(route('operations.transfers.store'), ['asset_id' => $asset->id, 'to_employee_id' => $two->id, 'reason' => 'Ledger transfer', 'transferred_at' => now()->toDateTimeString()])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $transfer = AssetAssignment::query()->where('source_action', 'TRANSFER')->sole();
        $activity = AssetActivity::query()->where('action_type', 'transferred')->sole();
        $this->assertSame('asset_assignments', $activity->reference_type);
        $this->assertEquals($transfer->id, $activity->reference_id);
        $this->assertSame('TRANSFER', $activity->referenceRecord()->source_action);
        $this->assertEquals($initial->id, $activity->referenceRecord()->previous_assignment_id);
        $this->assertEquals($admin->id, $activity->performedBy->id);
        $this->assertNotNull($activity->occurred_at);
        $this->assertSame('assigned', $activity->previous_status);
        $this->assertSame('assigned', $activity->new_status);
        $this->assertSame('good', $activity->previous_condition);
        $this->assertSame('good', $activity->new_condition);
        $this->actingAs($admin)->post(route('operations.returns.store', $transfer), [
            'return_location_id' => $returnLocation->id,
            'returned_at' => now()->toDateTimeString(),
            'returned_condition' => 'damaged',
            'next_status' => 'available',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $return = AssetReturn::query()->sole();
        $this->assertDatabaseHas('asset_activities', ['asset_id' => $asset->id, 'action_type' => 'returned', 'reference_type' => 'asset_returns', 'reference_id' => $return->id, 'previous_status' => 'assigned', 'new_status' => 'available', 'previous_condition' => 'good', 'new_condition' => 'damaged', 'performed_by_user_id' => $admin->id]);
        $this->assertDatabaseHas('asset_activities', ['asset_id' => $asset->id, 'action_type' => 'returned', 'description' => 'LEDGER-1 was returned to Ledger return room.']);
        $this->actingAs($admin)->post(route('operations.disposals.store'), [
            'asset_id' => $asset->id, 'reason' => 'Irreparable equipment.', 'method' => 'recycling',
            'disposed_at' => today()->toDateString(), 'confirm' => '1',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $disposal = AssetDisposal::query()->sole();
        $this->assertDatabaseHas('asset_activities', ['asset_id' => $asset->id, 'action_type' => 'disposed', 'reference_type' => 'asset_disposals', 'reference_id' => $disposal->id, 'previous_status' => 'available', 'new_status' => 'disposed', 'previous_condition' => 'damaged', 'new_condition' => 'damaged', 'performed_by_user_id' => $admin->id]);
        $this->assertDatabaseHas('asset_activities', ['asset_id' => $asset->id, 'action_type' => 'disposed', 'description' => 'LEDGER-1 was disposed of.', 'details->reason' => 'Irreparable equipment.']);
        $this->assertSame(4, $asset->activities()->count());
        $this->get(route('operations.history', ['asset_id' => $asset->id]))->assertOk()->assertSeeText('Activity history')->assertSeeText('Transfer assignment #'.$transfer->id)->assertSeeText('Return #'.$return->id)->assertSeeText('Disposal #'.$disposal->id);
    }

    public function test_legacy_activities_are_linked_and_registration_is_removed_without_duplicate_transactions(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $employee = Employee::createForUser($admin);
        $category = Category::query()->create(['code' => 'LEDGER-OLD', 'name' => 'Old ledger']);
        $asset = Asset::query()->create(['category_id' => $category->id, 'asset_code' => 'LEDGER-OLD-1', 'name' => 'Legacy laptop', 'status' => 'assigned', 'current_employee_id' => $employee->id]);
        $assignment = AssetAssignment::query()->create(['asset_id' => $asset->id, 'employee_id' => $employee->id, 'assigned_by_user_id' => $admin->id, 'assigned_at' => now()]);
        foreach (['registered', 'assigned'] as $action) {
            DB::table('asset_activities')->insert(['asset_id' => $asset->id, 'user_id' => $admin->id, 'action_type' => $action, 'occurred_at' => $assignment->assigned_at, 'details' => json_encode(['employee_id' => $employee->id, 'previous_status' => 'available', 'status' => 'assigned', 'previous_condition' => 'good', 'condition' => 'good']), 'created_at' => now(), 'updated_at' => now()]);
        }
        $migration = require database_path('migrations/2026_11_28_120000_structure_asset_business_activities.php');
        $migration->up();
        $this->assertDatabaseMissing('asset_activities', ['action_type' => 'registered']);
        $this->assertDatabaseHas('asset_activities', ['asset_id' => $asset->id, 'reference_type' => 'asset_assignments', 'reference_id' => $assignment->id, 'performed_by_user_id' => $admin->id, 'previous_status' => 'available', 'new_status' => 'assigned', 'previous_condition' => 'good', 'new_condition' => 'good']);
        $migration->up();
        $this->assertSame(1, $asset->activities()->count());
    }

    public function test_backfill_matches_edited_assignment_time_and_reads_creation_state_with_clock_skew(): void
    {
        $this->travelTo(now()->startOfSecond());
        $admin = $this->user(User::ROLE_ADMIN);
        $employee = Employee::createForUser($admin);
        $category = Category::query()->create(['code' => 'LEDGER-SKEW', 'name' => 'Ledger skew']);
        $asset = Asset::query()->create(['category_id' => $category->id, 'asset_code' => 'LEDGER-SKEW-1', 'name' => 'Clock skew laptop', 'status' => 'assigned', 'current_employee_id' => $employee->id]);
        $first = AssetAssignment::query()->create(['asset_id' => $asset->id, 'employee_id' => $employee->id, 'assigned_at' => $asset->created_at, 'closed_at' => now()->addDay()]);
        $second = AssetAssignment::query()->create(['asset_id' => $asset->id, 'employee_id' => $employee->id, 'assigned_at' => now()->addDay()]);
        AssetStatusHistory::query()->create(['asset_id' => $asset->id, 'new_status' => 'available', 'new_condition' => 'good', 'changed_at' => now()->addSecond(), 'remarks' => 'Initial asset registration.']);
        $oldId = DB::table('asset_activities')->insertGetId(['asset_id' => $asset->id, 'action_type' => 'assigned', 'description' => 'Original assignment activity.', 'occurred_at' => now()->addHour(), 'details' => json_encode(['employee_id' => $employee->id, 'status' => 'assigned']), 'created_at' => now(), 'updated_at' => now()]);
        $migration = require database_path('migrations/2026_11_28_120000_structure_asset_business_activities.php');
        $migration->up();
        $this->assertDatabaseHas('asset_activities', ['id' => $oldId, 'reference_type' => 'asset_assignments', 'reference_id' => $first->id, 'new_condition' => 'good', 'occurred_at' => $first->assigned_at->toDateTimeString()]);
        $migration->up();
        $this->assertSame(2, $asset->activities()->count());
        $this->assertSame(1, $asset->activities()->where('reference_type', 'asset_assignments')->where('reference_id', $first->id)->count());
        $this->assertSame(1, $asset->activities()->where('reference_type', 'asset_assignments')->where('reference_id', $second->id)->count());
    }
}
