<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetDisposal;
use App\Models\AssetPurchaseRecord;
use App\Models\AssetVerificationItem;
use App\Models\Category;
use App\Models\MaintenanceRecord;
use App\Models\PurchaseMaster;
use App\Models\Role;
use App\Models\User;
use App\Notifications\AssetOperationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AssetManagementModulesTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_record_edit_and_delete_unlinked_purchases(): void
    {
        Storage::fake('local');
        $manager = $this->userWithRole(User::ROLE_ADMIN);
        $asset = $this->createAsset('MODULE-001');

        // Phase 10: a purchase line carries the item details and a quantity.
        $this->actingAs($manager)->post(route('operations.purchases.store'), [
            'item_name' => 'Module laptop',
            'category_id' => $asset->category_id,
            'quantity' => 3,
            'supplier' => 'Acme Supply',
            'purchase_order_reference' => 'PO-2026-01',
            'invoice' => UploadedFile::fake()->create('invoice.pdf', 100, 'application/pdf'),
            'purchase_cost' => '899.00',
            'received_at' => today()->toDateString(),
        ])->assertRedirect(route('operations.purchases'));

        $purchase = AssetPurchaseRecord::query()->firstOrFail();
        $this->actingAs($manager)->get(route('operations.purchases'))
            ->assertOk()
            ->assertSee('PO-2026-01')
            ->assertSee(route('operations.purchases.show', $purchase->purchaseMaster), false)
            ->assertSee('aria-label="View details"', false);
        $this->actingAs($manager)->get(route('operations.purchases.show', $purchase->purchaseMaster))
            ->assertOk()->assertSeeText('Edit')->assertSee('class="ui-col-num">899</td>', false)
            ->assertDontSee('class="ui-col-num">899.00</td>', false)
            ->assertSee('class="ui-col-num">2,697</td>', false)
            ->assertDontSee('class="ui-col-num">2,697.00</td>', false)
            ->assertSee('aria-label="Delete', false);
        Storage::disk('local')->assertExists($purchase->purchaseMaster->invoice_path);
        $this->assertSame(3, $purchase->quantity);
        $this->actingAs($manager)->get(route('operations.attachments.download', ['type' => 'invoice', 'id' => $purchase->purchase_master_id]))->assertOk();
        $this->actingAs($manager)->put(route('operations.records.update', [
            'type' => 'purchase',
            'record' => $purchase->id,
        ]), [
            'item_name' => 'Module laptop',
            'category_id' => $asset->category_id,
            'quantity' => 3,
            'supplier' => 'Updated supplier',
            'purchase_order_reference' => 'PO-2026-02',
            'purchase_cost' => '950.00',
            'received_at' => today()->toDateString(),
        ])->assertRedirect(route('operations.purchases'));
        $this->assertDatabaseHas('purchase_masters', ['id' => $purchase->purchase_master_id, 'supplier' => 'Updated supplier']);
        $this->assertDatabaseHas('asset_purchase_records', ['id' => $purchase->id, 'purchase_cost' => '950.00']);

        $this->actingAs($manager)->delete(route('operations.records.destroy', [
            'type' => 'purchase',
            'record' => $purchase->id,
        ]))->assertRedirect(route('operations.purchases'));
        $this->assertDatabaseHas('asset_purchase_records', ['id' => $purchase->id]);
        $this->assertNotNull($purchase->fresh()->deleted_at);
        $this->assertDatabaseHas('assets', ['id' => $asset->id, 'purchase_cost' => null]);
        $this->assertNotNull($purchase->purchaseMaster()->firstOrFail()->deleted_at);
        Storage::disk('local')->assertExists($purchase->purchaseMaster->invoice_path);
    }

    public function test_registered_purchase_references_are_immutable_and_cannot_be_deleted(): void
    {
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create(['code' => 'PURCHASE-LINK', 'name' => 'Purchase linked']);
        $master = PurchaseMaster::query()->create([
            'recorded_by_user_id' => $admin->id,
            'supplier' => 'Linked supplier',
            'received_at' => today()->toDateString(),
        ]);
        $purchase = AssetPurchaseRecord::query()->create([
            'purchase_master_id' => $master->id,
            'category_id' => $category->id,
            'inventory_type' => 'asset',
            'item_name' => 'Linked laptop',
            'quantity' => 1,
            'purchase_cost' => '100.00',
        ]);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'purchase_record_id' => $purchase->id,
            'asset_code' => 'PURCHASE-LINK-1',
            'name' => 'Linked laptop',
            'purchase_date' => today()->toDateString(),
            'purchase_cost' => '100.00',
            'status' => 'available',
        ]);

        $this->actingAs($admin)->put(route('operations.records.update', [
            'type' => 'purchase',
            'record' => $purchase->id,
        ]), [
            'supplier' => 'Linked supplier',
            'received_at' => today()->toDateString(),
            'category_id' => $category->id,
            'item_name' => 'Renamed laptop',
            'quantity' => 1,
            'purchase_cost' => '100.00',
        ])->assertSessionHasErrors('item_name');

        $this->delete(route('operations.records.destroy', [
            'type' => 'purchase',
            'record' => $purchase->id,
        ]))->assertSessionHas('error');

        $this->put(route('operations.assets.update', $asset), [
            'asset_code' => $asset->asset_code,
            'name' => $asset->name,
            'category_id' => $category->id,
            'purchase_date' => today()->toDateString(),
            'purchase_cost' => '200.00',
            'condition' => 'good',
        ])->assertSessionHasErrors('purchase_cost');

        $this->assertNull($purchase->fresh()->deleted_at);
        $this->assertSame($purchase->id, $asset->fresh()->purchase_record_id);
        $this->assertSame('100.00', $asset->fresh()->purchase_cost);
    }

    public function test_verification_and_direct_disposal_create_auditable_history(): void
    {
        $manager = $this->userWithRole(User::ROLE_MANAGER);
        $verifier = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $asset = $this->createAsset('MODULE-003');

        $this->actingAs($manager)->post(route('operations.verification.store'), [])->assertForbidden();
        $this->actingAs($verifier)->post(route('operations.verification.store'), [
            'asset_id' => $asset->id,
            'finding' => 'mismatch',
            'observed_asset_code' => 'UNEXPECTED-CODE',
            'verified_at' => now()->format('Y-m-d\TH:i'),
            'notes' => 'Observed label differs from the register.',
        ])->assertRedirect(route('operations.verification'));
        $item = AssetVerificationItem::query()->firstOrFail();
        $session = $item->session;
        $this->assertDatabaseHas('asset_verification_items', [
            'asset_id' => $asset->id,
            'finding' => 'mismatch',
            'observed_asset_code' => 'UNEXPECTED-CODE',
        ]);
        $this->actingAs($verifier)->put(route('operations.records.update', [
            'type' => 'verification',
            'record' => $item->id,
        ]), [
            'finding' => 'verified',
            'observed_asset_code' => 'MODULE-003',
            'notes' => 'Label verified.',
            'verified_at' => now()->format('Y-m-d\TH:i'),
        ])->assertRedirect(route('operations.verification'));
        $this->assertDatabaseHas('asset_verification_items', ['id' => $item->id, 'finding' => 'verified']);
        $this->actingAs($verifier)->delete(route('operations.records.destroy', [
            'type' => 'verification',
            'record' => $item->id,
        ]))->assertRedirect(route('operations.verification'));
        $this->assertNotNull($session->fresh()->deleted_at);

        // An authorized user records disposal directly.
        $asset->update(['condition' => 'damaged']);
        $technician = $this->userWithRole(User::ROLE_IT_TECHNICIAN);
        $controller = $this->userWithRole(User::ROLE_ASSET_CONTROLLER);
        $details = [
            'asset_id' => $asset->id,
            'reason' => 'The asset is beyond economical repair.',
            'method' => 'recycling',
            'disposed_at' => now()->toDateString(),
            'confirm' => '1',
        ];
        $this->actingAs($technician)->post(route('operations.disposals.store'), [
            ...$details,
        ])->assertForbidden();
        $this->actingAs($manager)->post(route('operations.disposals.store'), $details)
            ->assertForbidden();
        $this->actingAs($controller)->post(route('operations.disposals.store'), [
            'asset_id' => $asset->id,
            'reason' => 'The asset is beyond economical repair.',
        ])->assertSessionHasErrors(['method', 'disposed_at', 'confirm']);
        $this->actingAs($controller)->post(route('operations.disposals.store'), $details)
            ->assertRedirect(route('operations.disposals'));
        $disposal = AssetDisposal::query()->firstOrFail();

        $this->assertDatabaseHas('assets', ['id' => $asset->id, 'status' => 'disposed']);
        $this->assertDatabaseHas('asset_disposals', ['id' => $disposal->id, 'status' => 'completed', 'performed_by_user_id' => $controller->id]);
        $this->assertDatabaseHas('asset_status_histories', ['asset_id' => $asset->id, 'new_status' => 'disposed']);
        $this->assertDatabaseHas('asset_activities', ['asset_id' => $asset->id, 'action_type' => 'disposed']);
        $this->assertSame(0, $technician->notifications()->count());
    }

    public function test_operations_module_pages_and_notifications_are_role_scoped(): void
    {
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $employee = $this->userWithRole(User::ROLE_EMPLOYEE);

        foreach (['purchases', 'disposals', 'maintenance', 'notifications', 'verification'] as $page) {
            $this->actingAs($admin)->get(route("operations.{$page}"))->assertOk();
        }
        $this->actingAs($employee)->get(route('operations.verification'))->assertForbidden();
        $this->actingAs($employee)->get(route('employee.notifications'))->assertOk()
            ->assertSeeText('Your notifications')
            ->assertDontSeeText('Asset Operations pages');
        $this->actingAs($employee)->get(route('operations.purchases'))->assertForbidden();

        $employee->notify(new AssetOperationNotification(
            'test',
            'Unread test notification',
            'This is a test notification.',
        ));
        $notification = $employee->unreadNotifications()->firstOrFail();
        $this->actingAs($employee)->post(route('employee.notifications.read', $notification->id))
            ->assertRedirect();
        $this->assertNotNull($notification->fresh()->read_at);

        $employee->notify(new AssetOperationNotification(
            'test',
            'Second unread notification',
            'This is another test notification.',
        ));
        $this->actingAs($employee)->post(route('employee.notifications.read-all'))->assertRedirect();
        $this->assertSame(0, $employee->unreadNotifications()->count());
        $employee->notify(new AssetOperationNotification(
            'test',
            'Notification to delete',
            'This notification can be deleted.',
        ));
        $notification = $employee->notifications()->latest()->firstOrFail();
        $this->actingAs($employee)->get(route('employee.notifications'))
            ->assertOk()->assertSeeText('Delete');
        $this->actingAs($employee)->delete(route('employee.notifications.destroy', $notification->id))
            ->assertRedirect();
        $this->assertDatabaseMissing('notifications', ['id' => $notification->id]);
    }

    public function test_maintenance_photo_and_completion_date_are_stored(): void
    {
        Storage::fake('local');
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $technician = $this->userWithRole(User::ROLE_IT_TECHNICIAN);
        $asset = $this->createAsset('MODULE-004');

        $this->actingAs($admin)->post(route('operations.maintenance.store'), [
            'asset_id' => $asset->id,
            'description' => 'Cracked screen needs repair.',
            'photo' => UploadedFile::fake()->image('screen.png'),
        ])->assertRedirect(route('operations.maintenance'));

        $record = MaintenanceRecord::query()->firstOrFail();
        Storage::disk('local')->assertExists($record->attachment_path);
        $this->assertSame('in_progress', $record->status);
        $this->assertSame('under_maintenance', $asset->fresh()->condition);
        $this->actingAs($admin)->put(route('operations.maintenance.complete', $record), [
            'final_condition' => 'good',
            'asset_status' => 'available',
            'repair_description' => 'Replaced the screen.',
            'handover_remarks' => 'Screen replaced and tested.',
            'cost' => '125.00',
        ])->assertRedirect(route('operations.maintenance'));
        $this->assertNotNull($record->fresh()->completed_at);
        $this->assertSame('available', $asset->fresh()->status);
        $this->assertSame('good', $asset->fresh()->condition);
        $this->actingAs($admin)->get(route('operations.maintenance'))
            ->assertOk()->assertDontSeeText('Delete');
        $this->actingAs($admin)->delete(route('operations.records.destroy', ['type' => 'maintenance', 'record' => $record->id]))
            ->assertSessionHas('error');
        $this->assertDatabaseHas('maintenance_records', ['id' => $record->id, 'status' => 'completed']);
        Storage::disk('local')->assertExists($record->attachment_path);
    }

    private function createAsset(string $code): Asset
    {
        $category = Category::query()->create([
            'code' => 'CAT-'.$code,
            'name' => 'Category '.$code,
        ]);

        return Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => $code,
            'name' => 'Test asset '.$code,
            'status' => 'available',
        ]);
    }

    private function userWithRole(string $slug): User
    {
        $role = Role::query()->firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);

        return User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
    }
}
