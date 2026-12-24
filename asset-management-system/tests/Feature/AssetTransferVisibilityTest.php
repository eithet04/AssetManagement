<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetAssignment;
use App\Models\AssetRequest;
use App\Models\AssetReturn;
use App\Models\Category;
use App\Models\Employee;
use App\Models\Location;
use App\Models\Role;
use App\Models\User;
use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssetTransferVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, string $name): User
    {
        $role = Role::query()->firstOrCreate(['slug' => $role], ['name' => $role]);

        return User::factory()->create(['role_id' => $role->id, 'name' => $name, 'is_active' => true]);
    }

    public function test_admin_and_controller_can_list_current_employee_and_location_assignments(): void
    {
        $category = Category::query()->create(['code' => 'CURRENT-LIST', 'name' => 'Current list']);
        $employeeLocation = Location::query()->create(['name' => 'Employee office']);
        $employee = Employee::query()->create(['employee_code' => 'CURRENT-HOLDER', 'first_name' => 'Current', 'last_name' => 'Employee', 'location_id' => $employeeLocation->id]);
        $location = Location::query()->create(['name' => 'Current storeroom']);
        $assigned = [];

        foreach ([['employee', $employee->id, 'CURRENT-EMP'], ['location', $location->id, 'CURRENT-LOC']] as [$type, $holderId, $code]) {
            $asset = Asset::query()->create([
                'category_id' => $category->id, 'asset_code' => $code, 'name' => $code,
                'status' => 'assigned', 'condition' => 'good',
                'current_employee_id' => $type === 'employee' ? $holderId : null,
            ]);
            $assigned[] = AssetAssignment::query()->create([
                'asset_id' => $asset->id, 'assignment_type' => $type,
                $type === 'employee' ? 'employee_id' : 'location_id' => $holderId,
                'assigned_at' => now(),
            ]);
        }

        $closedAsset = Asset::query()->create([
            'category_id' => $category->id, 'asset_code' => 'CURRENT-OLD', 'name' => 'Old assignment',
            'status' => 'available', 'condition' => 'good',
        ]);
        AssetAssignment::query()->create([
            'asset_id' => $closedAsset->id, 'employee_id' => $employee->id,
            'assigned_at' => now()->subDay(), 'closed_at' => now(),
        ]);

        foreach ([User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER] as $role) {
            $this->actingAs($this->user($role, $role))
                ->get(route('operations.assignments'))
                ->assertOk()
                ->assertSeeText('Currently assigned items')
                ->assertSee('<th>Location</th>', false)
                ->assertViewHas('currentAssignments', fn ($rows) => $rows->total() === 2
                    && $rows->getCollection()->pluck('id')->sort()->values()->all() === collect($assigned)->pluck('id')->sort()->values()->all()
                    && $rows->getCollection()->firstWhere('assignment_type', 'employee')->employee->location->name === 'Employee office'
                    && $rows->getCollection()->firstWhere('assignment_type', 'location')->location->name === 'Current storeroom');
            $this->get(route('operations.assignments', ['holder_type' => 'location']))
                ->assertOk()
                ->assertViewHas('currentAssignments', fn ($rows) => $rows->total() === 1
                    && $rows->first()->location_id === $location->id)
                ->assertSeeText('Current storeroom');
        }

        $this->actingAs($this->user(User::ROLE_EMPLOYEE, 'Employee viewer'))
            ->get(route('operations.assignments'))
            ->assertForbidden();
    }

    public function test_only_admin_can_record_returns_and_non_admins_are_forbidden(): void
    {
        $admin = $this->user(User::ROLE_ADMIN, 'Return admin');
        $controller = $this->user(User::ROLE_ASSET_CONTROLLER, 'Return controller');
        $deptManager = $this->user(User::ROLE_MANAGER, 'Return dept manager');
        $employeeUser = $this->user(User::ROLE_EMPLOYEE, 'Returning employee');
        $employee = Employee::createForUser($employeeUser);
        $category = Category::query()->create(['code' => 'DIRECT-RETURN', 'name' => 'Direct return']);
        $location = Location::query()->create(['name' => 'Return storeroom']);
        $asset = Asset::query()->create(['category_id' => $category->id, 'asset_code' => 'DIRECT-RETURN-1', 'name' => 'Direct return laptop', 'status' => 'assigned', 'condition' => 'good', 'current_employee_id' => $employee->id]);
        $assignment = AssetAssignment::query()->create(['asset_id' => $asset->id, 'employee_id' => $employee->id, 'assigned_at' => now()->subDay()]);
        $payload = ['assignment_id' => $assignment->id, 'asset_id' => $asset->id, 'return_location_id' => $location->id,
            'returned_condition' => 'damaged', 'returned_at' => now()->toDateTimeString(), 'next_status' => 'available'];

        $this->actingAs($employeeUser)->get(route('employee.dashboard'))->assertOk()
            ->assertDontSee('data-dialog-open="employee-return"', false)
            ->assertDontSee('data-dialog-open="employee-transfer"', false);
        $this->post(route('employee.returns.store'), $payload)->assertForbidden();
        $this->actingAs($controller)->post(route('operations.returns.store', $assignment), $payload)->assertForbidden();
        $this->actingAs($controller)->post(route('operations.returns.store-for-asset'), $payload)->assertForbidden();
        $this->actingAs($deptManager)->post(route('operations.returns.store', $assignment), $payload)->assertForbidden();
        $this->assertDatabaseCount('asset_returns', 0);

        $this->actingAs($admin)->get(route('operations.assignments'))->assertOk()->assertSeeText('Record a return');
        $this->post(route('operations.returns.store', $assignment), $payload)->assertSessionHasNoErrors();
        $return = AssetReturn::query()->sole();
        $this->assertNull($asset->fresh()->current_employee_id);
        $this->assertEquals($location->id, $asset->fresh()->location_id);
        $this->assertSame('available', $asset->fresh()->status);
        $this->assertSame('damaged', $asset->fresh()->condition);
        $this->assertNotNull($assignment->fresh()->closed_at);
        $this->assertDatabaseHas('asset_activities', ['asset_id' => $asset->id, 'action_type' => 'returned', 'reference_type' => 'asset_returns', 'reference_id' => $return->id]);
    }

    public function test_admin_can_record_return_from_asset_register_while_controller_cannot(): void
    {
        $admin = $this->user(User::ROLE_ADMIN, 'Return history admin');
        $controller = $this->user(User::ROLE_ASSET_CONTROLLER, 'Return controller');
        $employee = Employee::query()->create(['employee_code' => 'RETURN-PERMISSION', 'first_name' => 'Return', 'last_name' => 'Holder']);
        $category = Category::query()->create(['code' => 'RETURN-PERMISSION', 'name' => 'Return permission']);
        $asset = Asset::query()->create(['category_id' => $category->id, 'asset_code' => 'RETURN-PERMISSION-1', 'name' => 'Return permission asset', 'status' => 'assigned', 'condition' => 'good', 'current_employee_id' => $employee->id]);
        $assignment = AssetAssignment::query()->create(['asset_id' => $asset->id, 'employee_id' => $employee->id, 'assigned_at' => now()->subDay(), 'assigned_by_user_id' => $controller->id]);
        $returnLocation = Location::query()->create(['name' => 'Return desk']);
        $payload = ['return_location_id' => $returnLocation->id, 'asset_id' => $asset->id, 'returned_at' => now()->toDateTimeString(), 'returned_condition' => 'good', 'next_status' => 'available', 'remarks' => 'History remains visible'];

        $this->actingAs($controller)->get(route('operations.assets'))->assertOk()
            ->assertDontSee('data-dialog-open="asset-return"', false);
        $this->post(route('operations.returns.store', $assignment), $payload)->assertForbidden();
        $this->post(route('operations.returns.store-for-asset'), $payload)->assertForbidden();
        $this->assertNull($assignment->fresh()->closed_at);
        $this->assertDatabaseCount('asset_returns', 0);

        $this->actingAs($admin)->get(route('operations.assets'))->assertOk()
            ->assertSee('data-dialog-open="asset-return"', false)
            ->assertSee('data-dialog-open="asset-transfer"', false);
        $this->post(route('operations.returns.store-for-asset'), $payload)->assertSessionHasNoErrors();
        $return = AssetReturn::query()->sole();
        $this->assertDatabaseHas('asset_returns', ['id' => $return->id, 'remarks' => 'History remains visible']);
    }

    public function test_admin_and_asset_controller_manage_requests_but_cannot_submit_them(): void
    {
        $category = Category::query()->create(['code' => 'REQUEST-PERMISSION', 'name' => 'Request permission']);
        foreach ([User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER] as $role) {
            $user = $this->user($role, $role);
            $this->actingAs($user)->get(route($user->dashboardRoute()))->assertOk()->assertDontSeeText('My assigned assets');
            $this->assertNotContains('employee.dashboard', array_column(Navigation::linksFor($role), 'route'));
            $this->get(route('operations.my-requests'))->assertForbidden();
            foreach (['operations.my-requests.store', 'employee.requests.store'] as $route) {
                $this->post(route($route), ['category_id' => $category->id, 'business_reason' => 'Need equipment for a project.'])->assertForbidden();
            }
            $this->get(route('operations.assignments'))->assertOk()->assertSeeText('Asset request management')
                ->assertDontSee('data-dialog-open="new-request"', false);
        }
        $this->assertSame(0, AssetRequest::query()->count());
    }

    public function test_only_admin_can_transfer_and_transfer_is_visible_in_all_history_views(): void
    {
        $admin = $this->user(User::ROLE_ADMIN, 'Transfer Admin');
        $controller = $this->user(User::ROLE_ASSET_CONTROLLER, 'Transfer Controller');
        $sender = $this->user(User::ROLE_EMPLOYEE, 'Sender Account');
        $one = Employee::createForUser($sender);
        $two = Employee::query()->create(['employee_code' => 'RECEIVER-NO-LOGIN', 'first_name' => 'Receiver', 'last_name' => 'WithoutAccount', 'employment_status' => 'active']);
        $category = Category::query()->create(['code' => 'TRANSFER-VIEW', 'name' => 'Transfer view']);
        $asset = Asset::query()->create(['category_id' => $category->id, 'asset_code' => 'TRANSFER-VIEW-1', 'name' => 'Transfer visibility laptop', 'status' => 'assigned', 'condition' => 'good', 'current_employee_id' => $one->id]);
        $initial = AssetAssignment::query()->create(['asset_id' => $asset->id, 'employee_id' => $one->id, 'assigned_at' => now()->subDays(2), 'assigned_by_user_id' => $admin->id]);
        AssetActivity::query()->create(['asset_id' => $asset->id, 'user_id' => $admin->id, 'action_type' => 'assigned', 'description' => 'Initial assignment', 'details' => ['assignment_id' => $initial->id], 'occurred_at' => $initial->assigned_at]);

        $transferPayload = ['asset_id' => $asset->id, 'to_employee_id' => $two->id, 'reason' => 'Project handover', 'transferred_at' => now()->toDateTimeString()];
        $this->actingAs($sender)->post(route('employee.transfers.store'), $transferPayload)->assertForbidden();
        $this->actingAs($sender)->post(route('operations.transfers.store'), $transferPayload)->assertForbidden();

        $this->actingAs($admin)->post(route('operations.transfers.store'), $transferPayload)->assertSessionHasNoErrors()->assertSessionMissing('error');
        $transfer = AssetAssignment::query()->where('source_action', 'TRANSFER')->sole();
        $this->assertNotNull($initial->fresh()->closed_at);
        $this->assertEquals($initial->id, $transfer->previous_assignment_id);
        $this->assertEquals($two->id, $asset->fresh()->current_employee_id);
        foreach ([User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER] as $role) {
            $viewer = $this->user($role, $role);
            $this->actingAs($viewer)->get(route('operations.assignments', ['asset_id' => $asset->id]))->assertOk()->assertSeeText('Transferred out')->assertSeeText('Receiver WithoutAccount');
            $history = $this->get(route('operations.history', ['asset_id' => $asset->id]))->assertOk()->assertSeeText('Assignment and transfer history')->assertSeeText('Sender Account')->assertSeeText('Receiver WithoutAccount')->assertSeeText('Project handover');
            $this->assertCount(2, $history->viewData('assignmentHistory'));
            $timeline = $this->get(route('assets.lifecycle', $asset))->assertOk()->assertSeeText('Receiver WithoutAccount')->assertSeeText('Project handover');
            $events = $timeline->viewData('events')->getCollection();
            $this->assertSame(1, $events->where('type', 'transferred')->count());
            $this->assertSame(1, $events->where('type', 'assigned')->count());
            $this->assertStringContainsString('Sender Account to Receiver WithoutAccount', $events->firstWhere('type', 'transferred')['description']);
            $this->get(route($viewer->dashboardRoute()))->assertOk()->assertSeeText('Sender Account to Receiver WithoutAccount');
        }
        $this->assertDatabaseHas('asset_activities', ['asset_id' => $asset->id, 'action_type' => 'transferred']);
        $this->assertSame($transfer->id, AssetActivity::query()->where('action_type', 'transferred')->sole()->details['assignment_id']);
    }

    public function test_legacy_transfer_without_activity_is_still_shown_from_assignment_records(): void
    {
        $admin = $this->user(User::ROLE_ADMIN, 'Admin');
        $one = Employee::query()->create(['employee_code' => 'LEGACY-A', 'first_name' => 'Employee', 'last_name' => 'Alpha']);
        $two = Employee::query()->create(['employee_code' => 'LEGACY-B', 'first_name' => 'Employee', 'last_name' => 'Beta']);
        $category = Category::query()->create(['code' => 'LEGACY-MOVE', 'name' => 'Legacy movement']);
        $asset = Asset::query()->create(['category_id' => $category->id, 'asset_code' => 'LEGACY-MOVE-1', 'name' => 'Legacy laptop', 'status' => 'assigned', 'current_employee_id' => $two->id]);
        $old = AssetAssignment::query()->create(['asset_id' => $asset->id, 'employee_id' => $one->id, 'assigned_at' => now()->subDays(2), 'closed_at' => now()->subDay()]);
        $new = AssetAssignment::query()->create(['asset_id' => $asset->id, 'employee_id' => $two->id, 'assigned_at' => now()->subDay(), 'source_action' => 'TRANSFER', 'previous_assignment_id' => $old->id, 'transfer_reason' => 'Legacy handover']);
        $this->actingAs($admin)->get(route('assets.lifecycle', $asset))->assertOk()->assertSeeText('Employee Alpha to Employee Beta')->assertSeeText('Legacy handover');
        $this->get(route('operations.history', ['asset_id' => $asset->id]))->assertOk()->assertSeeText('Employee Alpha to Employee Beta');
        $this->assertSame(0, AssetActivity::query()->count());
        AssetActivity::query()->create([
            'asset_id' => $asset->id, 'user_id' => $admin->id, 'action_type' => 'transferred',
            'description' => 'Transferred LEGACY-MOVE-1.', 'occurred_at' => $new->assigned_at,
            'details' => ['from_employee_id' => $one->id, 'to_employee_id' => $two->id],
        ]);
        $this->get(route('admin.dashboard'))->assertOk()->assertSeeText('From Employee Alpha to Employee Beta');
        $new->update(['closed_at' => now()]);
        $asset->update(['status' => 'available', 'current_employee_id' => null]);
        $this->assertNull($asset->fresh()->currentAssignment);
    }
}
