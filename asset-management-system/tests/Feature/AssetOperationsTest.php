<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetAssignment;
use App\Models\AssetRequest;
use App\Models\AssetReturn;
use App\Models\AssetStatusHistory;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Location;
use App\Models\MaintenanceRecord;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Notifications\AssetOperationNotification;
use App\Support\RbacCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AssetOperationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_asset_controller_has_a_separate_live_dashboard_and_can_open_request_management(): void
    {
        $controller = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $category = Category::query()->create(['code' => 'CTRL-DASH', 'name' => 'Controller dashboard']);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'CTRL-DASH-01',
            'name' => 'Operations laptop',
            'status' => 'available',
        ]);
        AssetActivity::query()->create([
            'asset_id' => $asset->id,
            'user_id' => $controller->id,
            'action_type' => 'updated',
            'description' => 'Updated asset CTRL-DASH-01.',
            'details' => ['status' => 'available'],
            'occurred_at' => now(),
        ]);

        $this->actingAs($controller)->get(route('asset-controller.dashboard'))
            ->assertOk()->assertSeeText('Total assets')->assertSeeText('CTRL-DASH-01')->assertSeeText('Available')
            ->assertSeeText('Disposed')->assertSee('href="'.route('operations.assets', ['status' => 'disposed']).'"', false);
        $this->actingAs($controller)->get(route('operations.assets', ['q' => 'CTRL-DASH-01']))
            ->assertOk()->assertSeeText('CTRL-DASH-01')->assertDontSeeText('No assets match these filters.');
        $this->actingAs($controller)->get(route('operations.categories'))
            ->assertOk()->assertSeeText('Controller dashboard');
        // Phase 11: requests are a tab on the Asset operations page.
        $this->actingAs($controller)->get(route('operations.requests'))->assertRedirect(route('operations.assignments').'#requests');
        $this->actingAs($controller)->get(route('operations.assignments'))->assertOk()->assertSee('id="requests"', false);
        $this->actingAs($controller)->get(route('manager.dashboard'))->assertForbidden();
        $this->actingAs($controller)->get(route('admin.users'))->assertForbidden();
    }

    public function test_asset_controller_can_register_and_edit_assets_with_audit_history(): void
    {
        $controller = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $category = Category::query()->create(['code' => 'CTRL-REG', 'name' => 'Controller registry']);

        $this->actingAs($controller)->post(route('operations.assets.store'), [
            'asset_code' => 'CTRL-REG-01',
            'name' => 'Controller laptop',
            'category_id' => $category->id,
            'condition' => 'good',
            'status' => 'available',
            'description' => 'Operations laptop',
            'remarks' => 'Received from supplier',
        ])->assertRedirect(route('operations.assets'));

        $asset = Asset::query()->where('asset_code', 'CTRL-REG-01')->firstOrFail();
        $this->assertSame($controller->id, $asset->created_by);
        $this->assertDatabaseMissing('asset_activities', [
            'asset_id' => $asset->id,
            'action_type' => 'registered',
        ]);
        $this->assertDatabaseHas('asset_status_histories', [
            'asset_id' => $asset->id,
            'new_status' => 'available',
            'new_condition' => 'good',
        ]);

        for ($index = 1; $index <= 15; $index++) {
            Asset::query()->create([
                'asset_code' => 'CTRL-REG-00-'.$index,
                'name' => 'Other controller laptop',
                'category_id' => $category->id,
                'condition' => 'good',
                'status' => 'available',
            ]);
        }

        $assetList = ['q' => 'CTRL-REG', 'page' => 2];
        $editAction = route('operations.assets.update', ['asset' => $asset, 'list' => $assetList]);
        $this->get(route('operations.assets', $assetList))->assertOk()->assertSee('action="'.e($editAction).'"', false);

        $this->put($editAction, [
            'asset_code' => 'CTRL-REG-01',
            'name' => 'Controller laptop updated',
            'category_id' => $category->id,
            'condition' => 'fair',
            'description' => 'Updated device details',
            'remarks' => 'Inspected by asset control',
        ])->assertRedirect(route('operations.assets', $assetList).'#asset-row-'.$asset->id);

        $this->get(route('operations.assets', $assetList))->assertOk()->assertSee('id="asset-row-'.$asset->id.'"', false);

        $this->assertDatabaseHas('assets', [
            'id' => $asset->id,
            'condition' => 'fair',
            'updated_by' => $controller->id,
        ]);
        $this->assertSame('Controller laptop updated', $asset->fresh()->name);
        $this->assertDatabaseHas('asset_status_histories', [
            'asset_id' => $asset->id,
            'old_condition' => 'good',
            'new_condition' => 'fair',
        ]);
    }

    public function test_deleting_an_open_assignment_releases_the_asset(): void
    {
        $manager = $this->userWithRole(User::ROLE_ADMIN);
        $employeeUser = $this->userWithRole(User::ROLE_EMPLOYEE);
        $category = Category::query()->create(['code' => 'DELETE-ASG', 'name' => 'Delete assignment']);
        $employee = Employee::query()->create([
            'user_id' => $employeeUser->id,
            'employee_code' => 'DELETE-ASG-EMP',
            'first_name' => 'Taylor',
            'last_name' => 'Employee',
            'email' => $employeeUser->email,
        ]);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'DELETE-ASG-ASSET',
            'name' => 'Assigned laptop',
            'status' => 'assigned',
            'current_employee_id' => $employee->id,
        ]);
        $assignedAt = now();
        $assignment = AssetAssignment::query()->create([
            'asset_id' => $asset->id,
            'employee_id' => $employee->id,
            'assigned_by_user_id' => $manager->id,
            'assigned_at' => $assignedAt,
        ]);
        AssetStatusHistory::query()->create([
            'asset_id' => $asset->id,
            'changed_by_user_id' => $manager->id,
            'old_status' => 'available',
            'new_status' => 'assigned',
            'old_condition' => 'good',
            'new_condition' => 'good',
            'changed_at' => $assignedAt,
        ]);

        $this->actingAs($manager)->delete(route('operations.records.destroy', [
            'type' => 'assignment',
            'record' => $assignment->id,
        ]))->assertRedirect(route('operations.assignments'));

        $this->assertDatabaseHas('asset_assignments', ['id' => $assignment->id]);
        $this->assertNotNull(AssetAssignment::withTrashed()->findOrFail($assignment->id)->deleted_at);
        $this->assertDatabaseHas('audit_logs', [
            'subject_type' => AssetAssignment::class,
            'subject_id' => (string) $assignment->id,
            'action' => 'deleted',
        ]);
        $this->assertDatabaseHas('assets', [
            'id' => $asset->id,
            'status' => 'available',
            'current_employee_id' => null,
        ]);
    }

    public function test_deleting_a_return_restores_the_prior_assignment_state(): void
    {
        $manager = $this->userWithRole(User::ROLE_ADMIN);
        $employeeUser = $this->userWithRole(User::ROLE_EMPLOYEE);
        $category = Category::query()->create(['code' => 'DELETE-RET', 'name' => 'Delete return']);
        $employee = Employee::query()->create([
            'user_id' => $employeeUser->id,
            'employee_code' => 'DELETE-RET-EMP',
            'first_name' => 'Alex',
            'last_name' => 'Employee',
            'email' => $employeeUser->email,
        ]);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'DELETE-RET-ASSET',
            'name' => 'Returned laptop',
            'status' => 'available',
            'condition' => 'fair',
        ]);
        $assignedAt = now()->subDay();
        $returnedAt = now();
        $assignment = AssetAssignment::query()->create([
            'asset_id' => $asset->id,
            'employee_id' => $employee->id,
            'assigned_by_user_id' => $manager->id,
            'assigned_at' => $assignedAt,
            'closed_at' => $returnedAt,
        ]);
        $returnLocation = Location::query()->create(['code' => 'DELETE-RET-LOC', 'name' => 'Returns room']);
        $return = AssetReturn::query()->create([
            'asset_assignment_id' => $assignment->id,
            'asset_id' => $asset->id,
            'received_by_user_id' => $manager->id,
            'returned_at' => $returnedAt,
            'returned_condition' => 'fair',
            'next_status' => 'available',
        ]);
        AssetStatusHistory::query()->create([
            'asset_id' => $asset->id,
            'changed_by_user_id' => $manager->id,
            'old_status' => 'assigned',
            'new_status' => 'available',
            'old_condition' => 'good',
            'new_condition' => 'fair',
            'changed_at' => $returnedAt,
        ]);

        $updatedReturnAt = now()->addMinute();
        $this->actingAs($manager)->put(route('operations.records.update', [
            'type' => 'return',
            'record' => $return->id,
        ]), [
            'returned_at' => $updatedReturnAt->format('Y-m-d\TH:i'),
            'returned_condition' => 'damaged',
            'return_location_id' => $returnLocation->id,
            'next_status' => 'available',
            'remarks' => 'Updated return details',
        ])->assertRedirect(route('operations.returns'));
        $this->assertDatabaseHas('assets', [
            'id' => $asset->id,
            'status' => 'available',
            'condition' => 'damaged',
        ]);
        $this->assertDatabaseHas('asset_status_histories', [
            'asset_id' => $asset->id,
            'new_status' => 'available',
            'new_condition' => 'damaged',
            'changed_at' => $updatedReturnAt->format('Y-m-d H:i:00'),
        ]);

        $this->actingAs($manager)->delete(route('operations.records.destroy', [
            'type' => 'return',
            'record' => $return->id,
        ]))->assertRedirect(route('operations.returns'));

        $this->assertDatabaseHas('asset_returns', ['id' => $return->id]);
        $this->assertNotNull(AssetReturn::withTrashed()->findOrFail($return->id)->deleted_at);
        $this->assertSame(1, AuditLog::query()->where('subject_type', AssetReturn::class)
            ->where('subject_id', (string) $return->id)->where('action', 'deleted')->count());
        $this->assertDatabaseHas('asset_assignments', ['id' => $assignment->id, 'closed_at' => null]);
        $this->assertDatabaseHas('assets', [
            'id' => $asset->id,
            'status' => 'assigned',
            'condition' => 'good',
            'current_employee_id' => $employee->id,
        ]);

        $this->actingAs($manager)->post(route('operations.returns.store', $assignment), [
            'returned_at' => now()->toDateTimeString(),
            'returned_condition' => 'good',
            'return_location_id' => $returnLocation->id,
            'next_status' => 'available',
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, AssetReturn::withTrashed()->where('asset_assignment_id', $assignment->id)->count());
        $this->assertSame(1, AssetReturn::query()->where('asset_assignment_id', $assignment->id)->count());
    }

    public function test_editing_the_current_assignment_updates_its_linked_status_and_activity_times(): void
    {
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $employeeUser = $this->userWithRole(User::ROLE_EMPLOYEE);
        $employee = Employee::createForUser($employeeUser);
        $category = Category::query()->create(['code' => 'ASSIGN-EDIT', 'name' => 'Assignment edit']);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'ASSIGN-EDIT-ASSET',
            'name' => 'Assignment edit asset',
            'status' => 'assigned',
            'current_employee_id' => $employee->id,
        ]);
        $assignedAt = now()->subDays(2);
        $assignment = AssetAssignment::query()->create([
            'asset_id' => $asset->id,
            'employee_id' => $employee->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => $assignedAt,
        ]);
        $history = AssetStatusHistory::query()->create([
            'asset_id' => $asset->id,
            'changed_by_user_id' => $admin->id,
            'old_status' => 'available',
            'new_status' => 'assigned',
            'old_condition' => 'good',
            'new_condition' => 'good',
            'changed_at' => $assignedAt,
        ]);
        $activity = AssetActivity::query()->create([
            'asset_id' => $asset->id,
            'user_id' => $admin->id,
            'action_type' => 'assigned',
            'occurred_at' => $assignedAt,
            'reference_type' => 'asset_assignments',
            'reference_id' => $assignment->id,
        ]);
        $correctedAt = now()->subDay()->startOfMinute();

        $this->actingAs($admin)->put(route('operations.records.update', [
            'type' => 'assignment',
            'record' => $assignment->id,
        ]), [
            'assigned_at' => $correctedAt->format('Y-m-d\TH:i'),
            'remarks' => 'Corrected assignment date',
        ])->assertRedirect(route('operations.assignments'));

        $this->assertTrue($assignment->fresh()->assigned_at->equalTo($correctedAt));
        $this->assertTrue($history->fresh()->changed_at->equalTo($correctedAt));
        $this->assertTrue($activity->fresh()->occurred_at->equalTo($correctedAt));
    }

    public function test_latest_transfer_can_be_edited_and_deleted_to_restore_its_previous_holder(): void
    {
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create(['code' => 'TRANSFER-EDIT', 'name' => 'Transfer edit']);
        $previousHolder = Employee::query()->create([
            'employee_code' => 'TRANSFER-EDIT-1', 'first_name' => 'Previous', 'last_name' => 'Holder',
        ]);
        $currentHolder = Employee::query()->create([
            'employee_code' => 'TRANSFER-EDIT-2', 'first_name' => 'Current', 'last_name' => 'Holder',
        ]);
        $newHolder = Employee::query()->create([
            'employee_code' => 'TRANSFER-EDIT-3', 'first_name' => 'New', 'last_name' => 'Holder',
        ]);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'TRANSFER-EDIT-ASSET',
            'name' => 'Transferred asset',
            'status' => 'assigned',
            'current_employee_id' => $currentHolder->id,
        ]);
        $assignedAt = now()->subDays(2);
        $transferredAt = now()->subDay();
        $previousAssignment = AssetAssignment::query()->create([
            'asset_id' => $asset->id,
            'employee_id' => $previousHolder->id,
            'assignment_type' => 'employee',
            'assigned_at' => $assignedAt,
            'closed_at' => $transferredAt,
        ]);
        $transfer = AssetAssignment::query()->create([
            'asset_id' => $asset->id,
            'previous_assignment_id' => $previousAssignment->id,
            'source_action' => 'TRANSFER',
            'transfer_reason' => 'Original transfer reason',
            'employee_id' => $currentHolder->id,
            'assignment_type' => 'employee',
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => $transferredAt,
        ]);
        $transferHistory = AssetStatusHistory::query()->create([
            'asset_id' => $asset->id,
            'changed_by_user_id' => $admin->id,
            'old_status' => 'assigned',
            'new_status' => 'assigned',
            'old_condition' => 'good',
            'new_condition' => 'good',
            'changed_at' => $transferredAt,
            'remarks' => 'Original transfer reason',
        ]);
        $transferActivity = AssetActivity::query()->create([
            'asset_id' => $asset->id,
            'user_id' => $admin->id,
            'action_type' => 'transferred',
            'description' => 'Transfer to current holder.',
            'details' => ['assignment_id' => $transfer->id],
            'occurred_at' => $transferredAt,
            'reference_type' => 'asset_assignments',
            'reference_id' => $transfer->id,
        ]);

        $editedAt = now()->subHours(6)->startOfMinute();
        $this->actingAs($admin)->put(route('operations.records.update', [
            'type' => 'transfer', 'record' => $transfer->id,
        ]), [
            'to_employee_id' => $newHolder->id,
            'to_location_id' => '',
            'transferred_at' => $editedAt->format('Y-m-d\TH:i'),
            'reason' => 'Corrected transfer destination',
        ])->assertRedirect(route('operations.transfers'));

        $this->assertSame($newHolder->id, $asset->fresh()->current_employee_id);
        $this->assertSame('Corrected transfer destination', $transfer->fresh()->transfer_reason);
        $this->assertTrue($previousAssignment->fresh()->closed_at->equalTo($editedAt));
        $this->assertTrue($transferHistory->fresh()->changed_at->equalTo($editedAt));
        $this->assertTrue($transferActivity->fresh()->occurred_at->equalTo($editedAt));

        $this->delete(route('operations.records.destroy', ['type' => 'transfer', 'record' => $transfer->id]))
            ->assertRedirect(route('operations.transfers'));

        $this->assertSame($previousHolder->id, $asset->fresh()->current_employee_id);
        $this->assertNull($previousAssignment->fresh()->closed_at);
        $this->assertNotNull(AssetAssignment::withTrashed()->findOrFail($transfer->id)->deleted_at);
        $this->assertDatabaseHas('asset_activities', [
            'action_type' => 'transfer_reversed',
            'reference_type' => 'asset_assignments',
            'reference_id' => $transfer->id,
        ]);
    }

    public function test_open_transfer_is_not_deleted_when_it_is_not_the_assets_current_assignment(): void
    {
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create(['code' => 'TRANSFER-STALE', 'name' => 'Stale transfer']);
        $previousHolder = Employee::query()->create([
            'employee_code' => 'TRANSFER-STALE-1', 'first_name' => 'Previous', 'last_name' => 'Holder',
        ]);
        $transferHolder = Employee::query()->create([
            'employee_code' => 'TRANSFER-STALE-2', 'first_name' => 'Transfer', 'last_name' => 'Holder',
        ]);
        $otherHolder = Employee::query()->create([
            'employee_code' => 'TRANSFER-STALE-3', 'first_name' => 'Other', 'last_name' => 'Holder',
        ]);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'TRANSFER-STALE-ASSET',
            'name' => 'Stale transfer asset',
            'status' => 'assigned',
            'current_employee_id' => $otherHolder->id,
        ]);
        $previousAssignment = AssetAssignment::query()->create([
            'asset_id' => $asset->id,
            'employee_id' => $previousHolder->id,
            'assignment_type' => 'employee',
            'assigned_at' => now()->subDays(2),
            'closed_at' => now()->subDay(),
        ]);
        $transfer = AssetAssignment::query()->create([
            'asset_id' => $asset->id,
            'previous_assignment_id' => $previousAssignment->id,
            'source_action' => 'TRANSFER',
            'employee_id' => $transferHolder->id,
            'assignment_type' => 'employee',
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now()->subDay(),
        ]);

        $this->actingAs($admin)->put(route('operations.records.update', [
            'type' => 'transfer', 'record' => $transfer->id,
        ]), [
            'to_employee_id' => $transferHolder->id,
            'to_location_id' => '',
            'transferred_at' => now()->subHours(6)->format('Y-m-d\TH:i'),
            'reason' => 'Attempted stale transfer edit',
        ])->assertSessionHas('error');

        $this->actingAs($admin)->deleteJson(route('operations.records.destroy', [
            'type' => 'transfer', 'record' => $transfer->id,
        ]))->assertUnprocessable();

        $this->assertNull(AssetAssignment::withTrashed()->findOrFail($transfer->id)->deleted_at);
        $this->assertSame($otherHolder->id, $asset->fresh()->current_employee_id);
    }

    public function test_manager_can_assign_and_record_an_asset_return(): void
    {
        $manager = $this->userWithRole(User::ROLE_ADMIN);
        $employeeUser = $this->userWithRole(User::ROLE_EMPLOYEE);
        $category = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop']);
        $department = Department::query()->create(['code' => 'IT', 'name' => 'IT']);
        $employee = Employee::query()->create([
            'user_id' => $employeeUser->id,
            'department_id' => $department->id,
            'employee_code' => 'EMP-001',
            'first_name' => 'Taylor',
            'last_name' => 'Employee',
            'email' => $employeeUser->email,
        ]);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'ASSET-001',
            'name' => 'Work laptop',
            'status' => 'available',
            'condition' => 'good',
        ]);

        $this->actingAs($manager)->post(route('operations.assignments.store'), [
            'asset_id' => $asset->id,
            'employee_id' => $employee->id,
            'assigned_at' => now()->format('Y-m-d\TH:i'),
            'remarks' => 'New starter equipment',
        ])->assertRedirect(route('operations.assignments'));

        $assignment = AssetAssignment::query()->where('asset_id', $asset->id)->firstOrFail();
        $this->actingAs($manager)->get(route('operations.assignments'))
            ->assertOk()->assertSee('aria-label="Edit"', false)->assertSee('aria-label="Undo"', false);
        $this->assertDatabaseHas('assets', [
            'id' => $asset->id,
            'status' => 'assigned',
            'current_employee_id' => $employee->id,
        ]);
        $this->assertSame(1, $employeeUser->notifications()->get()->where('data.kind', 'asset_assignment')->count());

        $this->actingAs($employeeUser)->post(route('employee.requests.store'), [
            'category_id' => $category->id,
            'requested_asset' => 'Second external monitor',
            'business_reason' => 'A second monitor is needed for review work.',
        ])->assertRedirect(route('employee.requests'));
        $secondRequest = AssetRequest::query()->latest('id')->firstOrFail();
        $secondAsset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'ASSET-004',
            'name' => 'Second external monitor',
            'status' => 'available',
        ]);
        $controller = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $this->actingAs($controller)->put(route('operations.requests.review', $secondRequest), [
            'decision' => 'approve',
            'asset_id' => $secondAsset->id,
            'reviewer_remarks' => 'Approved and assigned.',
        ])->assertRedirect(route('operations.requests'));
        $this->assertDatabaseHas('asset_requests', [
            'id' => $secondRequest->id,
            'status' => 'fulfilled',
            'fulfilled_asset_id' => $secondAsset->id,
        ]);
        $this->assertDatabaseHas('asset_status_histories', ['asset_id' => $asset->id, 'new_status' => 'assigned']);
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $employeeUser->id,
            'type' => AssetOperationNotification::class,
        ]);

        $destination = Location::create(['name' => 'Return storeroom']);
        $this->actingAs($manager)->post(route('operations.returns.store', $assignment), [
            'returned_at' => now()->format('Y-m-d\TH:i'),
            'returned_condition' => 'fair',
            'return_location_id' => $destination->id,
            'next_status' => 'available',
            'remarks' => 'Screen is cracked',
        ])->assertRedirect(route('operations.returns'));

        $this->assertDatabaseHas('asset_returns', [
            'asset_assignment_id' => $assignment->id,
            'returned_condition' => 'fair',
            'return_location_id' => $destination->id,
            'next_status' => 'available',
        ]);
        $this->assertDatabaseHas('assets', [
            'id' => $asset->id,
            'status' => 'available',
            'condition' => 'fair',
            'current_employee_id' => null,
        ]);
        $this->actingAs($manager)->get(route('operations.returns'))
            ->assertRedirect(route('operations.assignments').'#return-history');
        $this->actingAs($manager)->get(route('operations.assignments'))
            ->assertOk()->assertSeeText('Return history')->assertSeeText('Return storeroom')->assertSee('aria-label="Undo"', false);
    }

    public function test_employee_request_can_be_approved_and_fulfilled_in_one_step(): void
    {
        $manager = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $employeeUser = $this->userWithRole(User::ROLE_EMPLOYEE);
        $category = Category::query()->create(['code' => 'MONITOR', 'name' => 'Monitor']);
        $employee = Employee::query()->create([
            'user_id' => $employeeUser->id,
            'employee_code' => 'EMP-002',
            'first_name' => 'Alex',
            'last_name' => 'Worker',
            'email' => $employeeUser->email,
        ]);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'ASSET-002',
            'name' => 'External monitor',
            'status' => 'available',
        ]);

        $this->actingAs($employeeUser)->post(route('employee.requests.store'), [
            'category_id' => $category->id,
            'requested_asset' => 'External monitor',
            'business_reason' => 'I need a monitor for my daily work.',
        ])->assertRedirect(route('employee.requests'));

        $request = AssetRequest::query()->firstOrFail();
        $this->actingAs($manager)->put(route('operations.requests.review', $request), [
            'decision' => 'approve',
            'asset_id' => $asset->id,
            'reviewer_remarks' => 'Approved and assigned.',
        ])->assertRedirect(route('operations.requests'));

        $this->assertDatabaseHas('asset_requests', [
            'id' => $request->id,
            'status' => 'fulfilled',
            'fulfilled_asset_id' => $asset->id,
        ]);
        $this->assertDatabaseHas('assets', [
            'id' => $asset->id,
            'status' => 'assigned',
            'current_employee_id' => $employee->id,
        ]);
        $this->assertSame(1, $employeeUser->notifications()->get()->where('data.kind', 'asset_request_approved')->count());
    }

    public function test_asset_can_be_assigned_to_a_location_and_cannot_receive_a_second_active_assignment(): void
    {
        $controller = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $category = Category::query()->create(['code' => 'PRINTER', 'name' => 'Location asset']);
        $location = Location::query()->create(['code' => 'LOC-ASSIGN', 'name' => 'Records room']);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'LOC-ASSET-001',
            'name' => 'Shared printer',
            'status' => 'available',
        ]);
        $payload = [
            'asset_id' => $asset->id,
            'assignment_type' => 'location',
            'location_id' => $location->id,
            'assigned_at' => now()->format('Y-m-d\\TH:i'),
            'remarks' => 'Shared office equipment',
        ];

        $this->actingAs($controller)->post(route('operations.assignments.store'), $payload)
            ->assertRedirect(route('operations.assignments'));

        $assignment = AssetAssignment::query()->where('asset_id', $asset->id)->firstOrFail();
        $this->assertSame('location', $assignment->assignment_type);
        $this->assertSame($location->id, $assignment->location_id);
        $this->assertNull($assignment->employee_id);
        $this->assertSame($location->id, $asset->fresh()->location_id);
        $this->assertSame('assigned', $asset->fresh()->status);

        $this->actingAs($controller)->get(route('operations.assignments'))
            ->assertOk()->assertSeeText('Records room')->assertSeeText('Initial · Location');
        $this->get(route('operations.assets', ['status' => 'assigned']))
            ->assertOk()->assertSeeText('LOC-ASSET-001')->assertSeeText('Records room');
        $this->get(route('operations.status', ['status' => 'assigned']))
            ->assertOk()->assertSeeText('LOC-ASSET-001')->assertSeeText('Records room');
        $this->actingAs($this->userWithRole(User::ROLE_IT_TECHNICIAN))
            ->get(route('it.assets', ['status' => 'assigned']))
            ->assertOk()->assertSeeText('LOC-ASSET-001')->assertSeeText('Records room');
        $employeeUser = $this->userWithRole(User::ROLE_EMPLOYEE);
        $employee = Employee::query()->create([
            'user_id' => $employeeUser->id,
            'employee_code' => 'EMP-LOC-001',
            'first_name' => 'Location',
            'last_name' => 'Employee',
            'email' => $employeeUser->email,
        ]);
        $this->actingAs($controller)->from(route('operations.assignments'))->post(route('operations.assignments.store'), [
            ...$payload,
            'assignment_type' => 'employee',
            'employee_id' => $employee->id,
        ])->assertRedirect(route('operations.assignments'));
        $this->assertDatabaseCount('asset_assignments', 1);
        $this->assertDatabaseHas('asset_assignments', [
            'id' => $assignment->id,
            'assignment_type' => 'location',
            'closed_at' => null,
        ]);
    }

    public function test_admin_cancels_a_request_with_a_reason_and_the_requester_sees_it(): void
    {
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $employeeUser = $this->userWithRole(User::ROLE_EMPLOYEE);
        $category = Category::query()->create(['code' => 'CANCEL-CAT', 'name' => 'Cancellation category']);
        Employee::query()->create([
            'user_id' => $employeeUser->id,
            'employee_code' => 'EMP-CANCEL',
            'first_name' => 'Casey',
            'last_name' => 'Requester',
        ]);
        $this->actingAs($employeeUser)->post(route('employee.requests.store'), [
            'category_id' => $category->id,
            'business_reason' => 'This category is needed for the assigned project.',
        ])->assertRedirect(route('employee.requests'));
        $assetRequest = AssetRequest::query()->firstOrFail();

        $this->actingAs($admin)->put(route('operations.requests.review', $assetRequest), [
            'decision' => 'cancel',
        ])->assertSessionHasErrors('cancellation_reason');
        $this->assertSame('pending', $assetRequest->fresh()->status);

        $reason = 'The request duplicates equipment already provided.';
        $this->actingAs($admin)->put(route('operations.requests.review', $assetRequest), [
            'decision' => 'cancel',
            'cancellation_reason' => $reason,
        ])->assertRedirect(route('operations.requests'));

        $this->assertDatabaseHas('asset_requests', [
            'id' => $assetRequest->id,
            'status' => 'cancelled',
            'cancellation_reason' => $reason,
            'cancelled_by_user_id' => $admin->id,
        ]);
        $this->assertDatabaseHas('asset_request_histories', [
            'asset_request_id' => $assetRequest->id,
            'action' => 'cancelled',
            'previous_status' => 'pending',
            'new_status' => 'cancelled',
            'performed_by_user_id' => $admin->id,
            'remarks' => $reason,
        ]);
        $this->assertSame(1, $employeeUser->notifications()->get()->where('data.kind', 'asset_request_cancelled')->count());
        $this->actingAs($employeeUser)->get(route('employee.requests.show', $assetRequest))
            ->assertOk()->assertSeeText('Cancelled')->assertSeeText($reason);
    }

    public function test_department_manager_can_submit_and_only_view_own_requests(): void
    {
        $department = Department::query()->create(['code' => 'REQ-DEPT-A', 'name' => 'Request department A']);
        $otherDepartment = Department::query()->create(['code' => 'REQ-DEPT-B', 'name' => 'Request department B']);
        $manager = $this->userWithRole(User::ROLE_MANAGER);
        Employee::query()->create([
            'user_id' => $manager->id,
            'department_id' => $department->id,
            'employee_code' => 'REQ-MGR-A',
            'first_name' => 'Department',
            'last_name' => 'Manager',
        ]);
        $otherManager = $this->userWithRole(User::ROLE_MANAGER);
        Employee::query()->create([
            'user_id' => $otherManager->id,
            'department_id' => $otherDepartment->id,
            'employee_code' => 'REQ-MGR-B',
            'first_name' => 'Other',
            'last_name' => 'Manager',
        ]);
        $category = Category::query()->create(['code' => 'REQ-DEPT-CAT', 'name' => 'Request category']);

        $this->actingAs($manager->fresh())->post(route('operations.my-requests.store'), [
            'category_id' => $category->id,
            'department_id' => $otherDepartment->id,
            'business_reason' => 'I need this category for department planning.',
        ])->assertRedirect(route('operations.my-requests'));
        $ownRequest = AssetRequest::query()->where('requester_user_id', $manager->id)->firstOrFail();

        $this->actingAs($otherManager->fresh())->post(route('operations.my-requests.store'), [
            'category_id' => $category->id,
            'business_reason' => 'I need this category for a separate team.',
        ])->assertRedirect(route('operations.my-requests'));

        $this->assertSame($department->id, $ownRequest->department_id);
        $this->actingAs($manager)->get(route('operations.my-requests'))
            ->assertOk()->assertSeeText('department planning')->assertDontSeeText('separate team');
        $this->actingAs($manager)->put(route('operations.requests.review', $ownRequest), [
            'decision' => 'cancel', 'cancellation_reason' => 'Unauthorized action',
        ])->assertForbidden();
    }

    public function test_requester_search_and_details_show_existing_and_available_assets(): void
    {
        $controller = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $employeeUser = $this->userWithRole(User::ROLE_EMPLOYEE);
        $category = Category::query()->create(['code' => 'LOOKUP-CAT', 'name' => 'Lookup category']);
        $employee = Employee::query()->create([
            'user_id' => $employeeUser->id,
            'employee_code' => 'EMP-LOOKUP-7',
            'first_name' => 'Jordan',
            'last_name' => 'Requester',
        ]);
        $assigned = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'LOOKUP-ASSIGNED',
            'name' => 'Existing assigned device',
            'brand' => 'Acme',
            'model' => 'One',
            'serial_number' => 'LOOKUP-SERIAL-1',
            'current_employee_id' => $employee->id,
            'status' => 'assigned',
            'condition' => 'fair',
        ]);
        AssetAssignment::query()->create([
            'asset_id' => $assigned->id,
            'employee_id' => $employee->id,
            'assigned_at' => now()->subDays(10),
        ]);
        Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'LOOKUP-AVAILABLE',
            'name' => 'Available matching device',
            'status' => 'available',
            'condition' => 'good',
        ]);

        $this->actingAs($employeeUser)->post(route('employee.requests.store'), [
            'category_id' => $category->id,
            'business_reason' => 'A second unit is needed for the project.',
        ])->assertRedirect(route('employee.requests'));
        $assetRequest = AssetRequest::query()->firstOrFail();

        $this->actingAs($controller)->followingRedirects()->get(route('operations.requests', [
            'q' => 'EMP-LOOKUP-7', 'requester_role' => User::ROLE_EMPLOYEE, 'category_id' => $category->id, 'status' => 'pending',
        ]))->assertOk()->assertSeeText($employeeUser->name)->assertSeeText('EMP-LOOKUP-7');
        $this->actingAs($controller)->get(route('operations.requests.show', $assetRequest))
            ->assertOk()->assertSeeText('LOOKUP-ASSIGNED')->assertSeeText('LOOKUP-SERIAL-1')
            ->assertSeeText('LOOKUP-AVAILABLE')->assertSeeText('Approve');
    }

    public function test_employees_cannot_access_manager_operations_and_reports_export_pdf(): void
    {
        $employee = $this->userWithRole(User::ROLE_EMPLOYEE);
        $manager = $this->managerWithDepartment();

        $this->actingAs($employee)->get(route('operations.assignments'))->assertForbidden();
        $this->actingAs($manager)->get(route('operations.reports', ['type' => 'assets', 'download' => 1]))
            ->assertOk()
            ->assertViewIs('operations.reports-pdf')
            ->assertSeeText('Assets report')
            ->assertSeeTextInOrder(['Asset code', 'Asset', 'Item', 'Location', 'Holder', 'Status', 'Condition']);
    }

    public function test_operations_pages_render_and_manager_can_transfer_and_update_status(): void
    {
        $manager = $this->managerWithDepartment();
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $employeeUser = $this->userWithRole(User::ROLE_EMPLOYEE);
        $employee = Employee::query()->create([
            'user_id' => $employeeUser->id,
            'employee_code' => 'EMP-003',
            'first_name' => 'Sam',
            'last_name' => 'Staff',
            'email' => $employeeUser->email,
        ]);
        $category = Category::query()->create(['code' => 'PHONE', 'name' => 'Phone']);
        $location = Location::query()->create(['code' => 'OFFICE-1', 'name' => 'Main office']);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'ASSET-003',
            'name' => 'Company phone',
            'status' => 'available',
        ]);

        foreach (['assignments', 'status', 'reports', 'history'] as $page) {
            $this->actingAs($manager)->get(route("operations.{$page}"))
                ->assertOk()
                ->assertSee('class="app-nav"', false);
        }
        $this->actingAs($employeeUser)->get(route('employee.dashboard'))->assertOk()
            ->assertSeeText('My assigned assets');
        $this->actingAs($employeeUser)->get(route('employee.requests'))->assertOk()
            ->assertSee('class="app-nav"', false);

        // Phase 10: only Admin and the Asset Controller transfer assets.
        $this->actingAs($manager)->get(route('operations.transfers'))->assertForbidden();
        $this->actingAs($manager)->post(route('operations.transfers.store'), [
            'asset_id' => $asset->id,
            'to_employee_id' => $employee->id,
            'transferred_at' => now()->format('Y-m-d\TH:i'),
            'reason' => 'Issued for field work',
        ])->assertForbidden();
        $this->actingAs($this->userWithRole(User::ROLE_ASSET_CONTROLLER))->post(route('operations.transfers.store'), [
            'asset_id' => $asset->id,
            'to_location_id' => $location->id,
            'transferred_at' => now()->format('Y-m-d\TH:i'),
            'reason' => 'Issued for field work',
        ])->assertRedirect(route('operations.transfers'));

        $this->assertDatabaseHas('asset_assignments', [
            'asset_id' => $asset->id,
            'employee_id' => null,
            'location_id' => $location->id,
            'source_action' => 'TRANSFER',
        ]);
        $this->actingAs($admin)->put(route('operations.status.update', $asset), [
            'status' => 'assigned',
            'condition' => 'damaged',
            'remarks' => 'Device casing is damaged',
        ])->assertRedirect(route('operations.status'));
        $this->assertDatabaseHas('assets', [
            'id' => $asset->id,
            'status' => 'assigned',
            'condition' => 'damaged',
        ]);
    }

    public function test_condition_edit_returns_to_the_filtered_list_when_the_asset_no_longer_matches(): void
    {
        $manager = $this->userWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create(['code' => 'PHONE', 'name' => 'Phone']);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'ASSET-003',
            'name' => 'Company phone',
            'status' => 'available',
            'condition' => 'good',
        ]);

        $filters = ['condition' => 'good', 'page' => 1];
        $statusPage = route('operations.status', $filters);
        $editAction = route('operations.status.update', ['asset' => $asset, 'list' => $filters]);
        $this->actingAs($manager)->get($statusPage)->assertOk()->assertSee('action="'.e($editAction).'"', false);

        $this->put($editAction, ['condition' => 'damaged', 'remarks' => 'Device casing is damaged'])
            ->assertRedirect($statusPage.'#asset-row-'.$asset->id);

        $this->get($statusPage)->assertOk()
            ->assertDontSeeText($asset->asset_code)
            ->assertSee('id="asset-row-'.$asset->id.'"', false);
    }

    public function test_operations_sidebar_shows_the_right_menu_groups_per_role(): void
    {
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $manager = $this->managerWithDepartment();
        $employee = $this->userWithRole(User::ROLE_EMPLOYEE);

        $this->actingAs($admin)->get(route('operations.assignments'))
            ->assertOk()
            ->assertSee('data-nav-group="daily-operations" open', false)
            ->assertSee('data-nav-group="administration"', false)
            ->assertSee(route('operations.categories'), false)
            ->assertSee(route('admin.settings'), false);

        $this->actingAs($manager)->get(route('operations.assignments'))
            ->assertOk()
            ->assertSee(route('operations.assignments'), false)
            ->assertDontSee('data-nav-group="administration"', false);

        $this->actingAs($employee)->get(route('employee.requests'))
            ->assertOk()
            ->assertSee('data-nav-group="requests" open', false)
            ->assertSee(route('employee.dashboard'), false);
    }

    public function test_management_viewer_can_read_reports_but_cannot_change_assets(): void
    {
        $viewer = $this->userWithRole(User::ROLE_MANAGEMENT_VIEWER);
        $category = Category::query()->create(['code' => 'VIEW', 'name' => 'Viewer assets']);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'VIEW-001',
            'name' => 'Viewer test asset',
            'status' => 'available',
            'condition' => 'good',
        ]);

        $this->actingAs($viewer)->get(route('operations.reports'))
            ->assertOk()->assertSeeText('Viewer test asset');
        $this->actingAs($viewer)->get(route('operations.assignments'))->assertForbidden();
        $this->actingAs($viewer)->put(route('operations.status.update', $asset), [
            'status' => 'available',
            'condition' => 'damaged',
        ])->assertForbidden();
    }

    public function test_hr_staff_can_view_employee_assets_without_access_to_editing_pages(): void
    {
        $hrStaff = $this->userWithRole(User::ROLE_HR_ADMIN_STAFF);
        $employeeUser = $this->userWithRole(User::ROLE_EMPLOYEE);
        $category = Category::query()->create(['code' => 'HR', 'name' => 'HR assets']);
        $employee = Employee::query()->create([
            'user_id' => $employeeUser->id,
            'employee_code' => 'HR-EMP-001',
            'first_name' => 'Taylor',
            'last_name' => 'Employee',
            'email' => $employeeUser->email,
        ]);
        Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'HR-ASSET-001',
            'name' => 'HR visible laptop',
            'current_employee_id' => $employee->id,
            'status' => 'assigned',
            'condition' => 'good',
        ]);

        $this->actingAs($hrStaff)->get(route('operations.people'))
            ->assertOk()->assertSeeText('Taylor Employee')->assertSeeText('HR visible laptop');
        $this->actingAs($hrStaff)->get(route('operations.reports'))->assertForbidden();
        $this->actingAs($hrStaff)->get(route('operations.assignments'))->assertForbidden();
    }

    public function test_it_technician_can_open_maintenance_but_not_asset_assignment_pages(): void
    {
        $technician = $this->userWithRole(User::ROLE_IT_TECHNICIAN);
        $otherTechnician = $this->userWithRole(User::ROLE_IT_TECHNICIAN);
        $category = Category::query()->create(['code' => 'IT-TECH', 'name' => 'IT equipment']);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'TECH-001',
            'name' => 'Technician laptop',
            'status' => 'available',
            'condition' => 'fair',
        ]);
        $maintenanceRecord = MaintenanceRecord::query()->create([
            'asset_id' => $asset->id,
            'assigned_to_user_id' => $otherTechnician->id,
            'created_by_user_id' => $otherTechnician->id,
            'description' => 'Assigned to another technician',
            'status' => 'in_progress',
            'reported_at' => now(),
        ]);

        $this->actingAs($technician)->get(route('operations.maintenance'))->assertOk();
        $this->actingAs($technician)->get(route('operations.assignments'))->assertForbidden();
        $this->actingAs($technician)->get(route('operations.purchases'))->assertForbidden();
        $this->actingAs($technician)->put(route('operations.maintenance.update', $maintenanceRecord), [
            'status' => 'completed',
            'assigned_to_user_id' => $technician->id,
        ])->assertForbidden();
    }

    public function test_department_manager_is_scoped_to_their_department_and_cannot_override_assignment_department(): void
    {
        $manager = $this->userWithRole(User::ROLE_MANAGER);
        RbacCatalog::syncDefaults();
        $assignPerm = Permission::query()->whereIn('slug', ['assignments.view', 'assignments.manage'])->pluck('id');
        $manager->role->permissions()->syncWithoutDetaching($assignPerm);
        $category = Category::query()->create(['code' => 'DEPT', 'name' => 'Department assets']);
        $ownDepartment = Department::query()->create(['code' => 'DEPT-A', 'name' => 'Department A']);
        $otherDepartment = Department::query()->create(['code' => 'DEPT-B', 'name' => 'Department B']);
        Employee::query()->create([
            'user_id' => $manager->id,
            'department_id' => $ownDepartment->id,
            'employee_code' => 'MGR-DEPT-A',
            'first_name' => 'Department',
            'last_name' => 'Manager',
            'email' => $manager->email,
        ]);
        $ownEmployeeUser = $this->userWithRole(User::ROLE_EMPLOYEE);
        $ownEmployee = Employee::query()->create([
            'user_id' => $ownEmployeeUser->id,
            'department_id' => $ownDepartment->id,
            'employee_code' => 'EMP-DEPT-A',
            'first_name' => 'Own',
            'last_name' => 'Department',
            'email' => $ownEmployeeUser->email,
        ]);
        $otherEmployeeUser = $this->userWithRole(User::ROLE_EMPLOYEE);
        $otherEmployee = Employee::query()->create([
            'user_id' => $otherEmployeeUser->id,
            'department_id' => $otherDepartment->id,
            'employee_code' => 'EMP-DEPT-B',
            'first_name' => 'Other',
            'last_name' => 'Department',
            'email' => $otherEmployeeUser->email,
        ]);
        $ownAsset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'DEPT-A-ASSET',
            'name' => 'Department A asset',
            'current_employee_id' => $ownEmployee->id,
            'status' => 'assigned',
            'condition' => 'good',
        ]);
        $availableForOwnEmployee = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'DEPT-A-AVAILABLE',
            'name' => 'Available asset',
            'status' => 'available',
            'condition' => 'good',
        ]);
        $availableForOtherEmployee = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'DEPT-B-AVAILABLE',
            'name' => 'Other available asset',
            'status' => 'available',
            'condition' => 'good',
        ]);

        $this->actingAs($manager)->get(route('operations.status'))
            ->assertOk()->assertSeeText('Department A asset')->assertDontSeeText('Other available asset');
        $this->actingAs($manager)->post(route('operations.assignments.store'), [
            'asset_id' => $availableForOtherEmployee->id,
            'employee_id' => $otherEmployee->id,
            'assigned_at' => now()->format('Y-m-d\TH:i'),
        ])->assertForbidden();
        $this->actingAs($manager)->post(route('operations.assignments.store'), [
            'asset_id' => $availableForOwnEmployee->id,
            'employee_id' => $ownEmployee->id,
            'department_id' => $otherDepartment->id,
            'assigned_at' => now()->format('Y-m-d\TH:i'),
        ])->assertRedirect(route('operations.assignments'));

        $this->assertDatabaseHas('asset_assignments', [
            'asset_id' => $availableForOwnEmployee->id,
            'employee_id' => $ownEmployee->id,
        ]);
        $assignment = AssetAssignment::where('asset_id', $availableForOwnEmployee->id)->sole();
        $this->assertEquals($ownDepartment->id, $assignment->department_id);
    }

    public function test_transfers_chain_employee_and_location_assignments(): void
    {
        $actor = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $category = Category::query()->create(['code' => 'CHAIN', 'name' => 'Chain']);
        $first = Location::query()->create(['code' => 'L1', 'name' => 'First location']);
        $second = Location::query()->create(['code' => 'L2', 'name' => 'Second location']);
        $one = Employee::query()->create(['employee_code' => 'E1', 'first_name' => 'One', 'last_name' => 'Holder']);
        $two = Employee::query()->create(['employee_code' => 'E2', 'first_name' => 'Two', 'last_name' => 'Holder']);
        $asset = Asset::query()->create(['category_id' => $category->id, 'asset_code' => 'CHAIN-1', 'name' => 'Chain asset', 'status' => 'assigned', 'current_employee_id' => $one->id]);
        $previous = AssetAssignment::query()->create(['asset_id' => $asset->id, 'employee_id' => $one->id, 'assigned_at' => now()->subDay()]);
        foreach ([[$two->id, null], [null, $first->id], [null, $second->id], [$one->id, null]] as $index => [$employeeId, $locationId]) {
            $this->actingAs($actor)->post(route('operations.transfers.store'), [
                'asset_id' => $asset->id, 'to_employee_id' => $employeeId, 'to_location_id' => $locationId,
                'transferred_at' => now()->addMinutes($index)->format('Y-m-d H:i:s'), 'reason' => 'Chain step '.$index,
            ])->assertSessionHasNoErrors()->assertRedirect();
            $current = AssetAssignment::query()->where('asset_id', $asset->id)->whereNull('closed_at')->sole();
            $this->assertNotNull($previous->fresh()->closed_at);
            $this->assertEquals($previous->id, $current->previous_assignment_id);
            $this->assertSame('TRANSFER', $current->source_action);
            $this->assertSame($employeeId ? 'employee' : 'location', $current->assignment_type);
            $this->assertEquals($actor->id, $current->assigned_by_user_id);
            $this->assertEquals($locationId, $current->location_id);
            $this->assertEquals($employeeId, $asset->fresh()->current_employee_id);
            $this->assertDatabaseHas('asset_activities', ['asset_id' => $asset->id, 'action_type' => 'transferred']);
            $previous = $current;
        }
        $this->get(route('operations.assignments'))->assertOk()->assertSeeText('Chain step 3');
        $this->assertFalse(Schema::hasTable('asset_transfers'));
    }

    public function test_legacy_transfer_history_is_migrated_to_assignments(): void
    {
        $actor = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $category = Category::query()->create(['code' => 'LEGACY', 'name' => 'Legacy']);
        $first = Location::query()->create(['code' => 'OLD', 'name' => 'Old']);
        $second = Location::query()->create(['code' => 'NEW', 'name' => 'New']);
        $asset = Asset::query()->create(['category_id' => $category->id, 'asset_code' => 'LEGACY-1', 'name' => 'Legacy asset', 'status' => 'available', 'location_id' => $second->id]);
        $initial = AssetAssignment::query()->create(['asset_id' => $asset->id, 'assignment_type' => 'location', 'location_id' => $first->id, 'assigned_at' => now()->subDays(2)]);
        Schema::table('asset_assignments', function ($table): void {
            $table->dropUnique('asset_assignments_one_active');
            $table->dropConstrainedForeignId('previous_assignment_id');
            $table->dropIndex(['source_action']);
            $table->dropColumn(['source_action', 'transfer_reason']);
            $table->foreignId('department_id')->nullable()->constrained();
        });
        (require database_path('migrations/2026_11_10_093120_create_asset_transfers_table.php'))->up();
        DB::table('asset_transfers')->insert([
            'asset_id' => $asset->id, 'from_location_id' => $first->id, 'to_location_id' => $second->id,
            'authorized_by_user_id' => $actor->id, 'transferred_at' => now()->subDay(), 'reason' => 'Legacy move',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (require database_path('migrations/2026_11_28_090000_move_transfers_to_assignments.php'))->up();
        $this->assertDatabaseHas('asset_assignments', ['asset_id' => $asset->id, 'previous_assignment_id' => $initial->id, 'source_action' => 'TRANSFER', 'location_id' => $second->id, 'transfer_reason' => 'Legacy move', 'assigned_by_user_id' => $actor->id]);
        $this->assertNotNull($initial->fresh()->closed_at);
        $this->assertFalse(Schema::hasTable('asset_transfers'));
    }

    public function test_employees_cannot_self_transfer_their_assigned_assets(): void
    {
        $sender = $this->userWithRole(User::ROLE_EMPLOYEE);
        $recipient = $this->userWithRole(User::ROLE_EMPLOYEE);
        $one = Employee::createForUser($sender);
        $two = Employee::createForUser($recipient);
        $category = Category::query()->create(['code' => 'SELF', 'name' => 'Self transfer']);
        $asset = Asset::query()->create(['category_id' => $category->id, 'asset_code' => 'SELF-1', 'name' => 'Employee laptop', 'status' => 'assigned', 'current_employee_id' => $one->id]);
        $initial = AssetAssignment::query()->create(['asset_id' => $asset->id, 'employee_id' => $one->id, 'assigned_at' => now()->subDay()]);
        $payload = ['asset_id' => $asset->id, 'to_employee_id' => $two->id, 'reason' => 'Handover to colleague', 'transferred_at' => now()->format('Y-m-d H:i:s')];
        $this->actingAs($sender)->get(route('employee.dashboard'))->assertOk()->assertDontSee('data-dialog-open="employee-transfer"', false);
        $this->actingAs($recipient)->post(route('employee.transfers.store'), $payload)->assertForbidden();
        $this->actingAs($sender)->post(route('employee.transfers.store'), $payload)->assertForbidden();
        $this->assertNull($initial->fresh()->closed_at);
        $this->assertDatabaseCount('asset_assignments', 1);
        $this->assertFalse(Schema::hasTable('asset_transfers'));
    }

    public function test_staff_roles_can_open_their_personal_workspace_and_inactive_users_are_blocked(): void
    {
        foreach (array_diff(User::ROLES, [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER]) as $role) {
            $staff = $this->userWithRole($role);
            $this->actingAs($staff)->get(route('employee.dashboard'))->assertOk();
        }
        $technician = $this->userWithRole(User::ROLE_IT_TECHNICIAN);
        $employee = Employee::createForUser($technician);
        $category = Category::query()->create(['code' => 'TECH-HOLDER', 'name' => 'Technician assets']);
        $location = Location::query()->create(['code' => 'TECH-STORE', 'name' => 'Store']);
        $asset = Asset::query()->create(['category_id' => $category->id, 'asset_code' => 'TECH-OWN', 'name' => 'Own laptop', 'status' => 'assigned', 'current_employee_id' => $employee->id]);
        AssetAssignment::query()->create(['asset_id' => $asset->id, 'employee_id' => $employee->id, 'assigned_at' => now()->subDay()]);
        $payload = ['asset_id' => $asset->id, 'to_location_id' => $location->id, 'transferred_at' => now()->format('Y-m-d H:i:s'), 'reason' => 'Technician handover'];
        $this->actingAs($technician)->get(route('employee.assets'))->assertOk()->assertSeeText('My assigned assets');
        $this->post(route('employee.transfers.store'), $payload)->assertForbidden();
        $technician->update(['is_active' => false]);
        $this->get(route('employee.dashboard'))->assertForbidden();
        $this->post(route('employee.transfers.store'), $payload)->assertForbidden();
    }

    public function test_admin_assignment_history_shows_new_holder_after_transfer_at_the_same_time(): void
    {
        $this->travelTo(now()->startOfSecond());
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $sender = $this->userWithRole(User::ROLE_EMPLOYEE);
        $recipient = $this->userWithRole(User::ROLE_EMPLOYEE);
        $one = Employee::createForUser($sender);
        $two = Employee::createForUser($recipient);
        $category = Category::query()->create(['code' => 'ADMIN-TRANSFER', 'name' => 'Admin transfer']);
        $asset = Asset::query()->create(['category_id' => $category->id, 'asset_code' => 'ADMIN-TRANSFER-1', 'name' => 'Shared laptop', 'status' => 'assigned', 'current_employee_id' => $one->id]);
        $initial = AssetAssignment::query()->create(['asset_id' => $asset->id, 'employee_id' => $one->id, 'assigned_at' => now()]);
        $this->actingAs($admin)->post(route('operations.transfers.store'), [
            'asset_id' => $asset->id, 'to_employee_id' => $two->id, 'reason' => 'Admin history handover', 'transferred_at' => now()->toDateTimeString(),
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $response = $this->actingAs($admin)->get(route('operations.assignments'))->assertOk()
            ->assertSeeText('Transferred out')->assertSeeText('Transfer · Employee')->assertSeeText('Admin history handover');
        $rows = $response->viewData('assignments')->getCollection();
        $this->assertEquals($two->id, $rows->first()->employee_id);
        $this->assertNull($rows->first()->closed_at);
        $this->assertEquals($initial->id, $rows->first()->previous_assignment_id);
        $this->assertNotNull($initial->fresh()->closed_at);
        $this->assertEquals($two->id, $asset->fresh()->current_employee_id);
        $this->delete(route('operations.records.destroy', ['type' => 'assignment', 'record' => $initial->id]))->assertSessionHas('error');
        $this->assertDatabaseCount('asset_assignments', 2);
    }

    private function managerWithDepartment(): User
    {
        $manager = $this->userWithRole(User::ROLE_MANAGER);
        $department = Department::query()->firstOrCreate(['code' => 'MGR-DEPT'], ['name' => 'Manager Department']);
        Employee::createForUser($manager)->update(['department_id' => $department->id]);

        return $manager->fresh(['role', 'employee']);
    }

    private function userWithRole(string $slug): User
    {
        $role = Role::query()->firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);

        return User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
    }
}
