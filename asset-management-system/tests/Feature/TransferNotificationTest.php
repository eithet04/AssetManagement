<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\Category;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithEmployee(string $roleSlug, string $firstName, string $lastName): array
    {
        $role = Role::query()->firstOrCreate(['slug' => $roleSlug], ['name' => ucfirst($roleSlug)]);
        $user = User::factory()->create([
            'name' => "{$firstName} {$lastName}",
            'role_id' => $role->id,
            'is_active' => true,
        ]);
        $employee = Employee::createForUser($user);
        $employee->update([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'employment_status' => 'active',
        ]);

        return [$user, $employee];
    }

    public function test_admin_asset_transfer_edit_and_reversal_notify_affected_employees(): void
    {
        [$admin] = $this->createUserWithEmployee(User::ROLE_ADMIN, 'Admin', 'User');
        [$fromUser, $fromEmployee] = $this->createUserWithEmployee(User::ROLE_EMPLOYEE, 'Aye', 'Min');
        [$toUser, $toEmployee] = $this->createUserWithEmployee(User::ROLE_EMPLOYEE, 'Kyaw', 'Zin');
        [$thirdUser, $thirdEmployee] = $this->createUserWithEmployee(User::ROLE_EMPLOYEE, 'Su', 'Mon');

        $category = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop']);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'AST-9001',
            'name' => 'ThinkPad X1',
            'status' => 'assigned',
            'condition' => 'good',
            'current_employee_id' => $fromEmployee->id,
        ]);
        AssetAssignment::query()->create([
            'asset_id' => $asset->id,
            'assignment_type' => 'employee',
            'employee_id' => $fromEmployee->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now()->subDay(),
        ]);

        // 1. Admin transfers asset from Aye Min -> Kyaw Zin
        $this->actingAs($admin)->post(route('operations.transfers.store'), [
            'asset_id' => $asset->id,
            'to_employee_id' => $toEmployee->id,
            'transferred_at' => today()->toDateString(),
            'reason' => 'Project reassignment',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $fromNotification = $fromUser->notifications()->latest()->first();
        $this->assertNotNull($fromNotification);
        $this->assertSame('asset_transfer', $fromNotification->data['kind']);
        $this->assertSame('Asset transferred from you', $fromNotification->data['title']);
        $this->assertStringContainsString('AST-9001', $fromNotification->data['message']);
        $this->assertStringContainsString('Kyaw Zin', $fromNotification->data['message']);
        $this->assertStringContainsString('Admin User', $fromNotification->data['message']);
        $this->assertStringContainsString('Project reassignment', $fromNotification->data['message']);

        $toNotification = $toUser->notifications()->latest()->first();
        $this->assertNotNull($toNotification);
        $this->assertSame('asset_transfer', $toNotification->data['kind']);
        $this->assertSame('Asset transferred to you', $toNotification->data['title']);
        $this->assertStringContainsString('AST-9001', $toNotification->data['message']);
        $this->assertStringContainsString('Aye Min', $toNotification->data['message']);
        $this->assertStringContainsString('Admin User', $toNotification->data['message']);
        $this->assertStringContainsString('Project reassignment', $toNotification->data['message']);

        // Both the previous holder and the receiving employee see the transfer notification on their Notifications page
        $this->actingAs($fromUser)->get(route('employee.notifications'))
            ->assertOk()
            ->assertSeeText('Asset transferred from you')
            ->assertSeeText('AST-9001');

        $this->actingAs($toUser)->get(route('employee.notifications'))
            ->assertOk()
            ->assertSeeText('Asset transferred to you')
            ->assertSeeText('AST-9001');

        // 2. Admin edits transfer recipient from Kyaw Zin -> Su Mon
        $transfer = AssetAssignment::query()->where('source_action', 'TRANSFER')->sole();
        $updateResponse = $this->actingAs($admin)->put(route('operations.records.update', ['type' => 'transfer', 'record' => $transfer->id]), [
            'to_employee_id' => $thirdEmployee->id,
            'transferred_at' => today()->toDateString(),
            'reason' => 'Corrected recipient',
        ]);
        $updateResponse->assertRedirect()->assertSessionHasNoErrors()->assertSessionMissing('error');

        $this->assertSame(2, $toUser->notifications()->count());
        $this->assertContains('Asset transfer updated', $toUser->notifications()->get()->pluck('data.title')->all());

        $thirdNotification = $thirdUser->notifications()->latest()->first();
        $this->assertNotNull($thirdNotification);
        $this->assertSame('Asset transferred to you', $thirdNotification->data['title']);
        $this->assertStringContainsString('Corrected recipient', $thirdNotification->data['message']);

        // 3. Admin reverses/deletes transfer -> notifies Su Mon & Aye Min
        $this->actingAs($admin)->delete(route('operations.records.destroy', ['type' => 'transfer', 'record' => $transfer->id]))
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionMissing('error');

        $this->assertSame(2, $thirdUser->notifications()->count());
        $this->assertContains('Asset transfer reversed', $thirdUser->notifications()->get()->pluck('data.title')->all());

        $this->assertSame(2, $fromUser->notifications()->count());
        $this->assertContains('Asset returned to your assignment', $fromUser->notifications()->get()->pluck('data.title')->all());
    }
}
