<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\AssetAssignment;
use App\Models\AssetDisposal;
use App\Models\AssetStatusHistory;
use App\Models\Category;
use App\Models\DisposalMethod;
use App\Models\DisposalReason;
use App\Models\Location;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssetDisposalTest extends TestCase
{
    use RefreshDatabase;

    private function actor(string $role): User
    {
        $role = Role::query()->firstOrCreate(['slug' => $role], ['name' => $role]);

        return User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
    }

    private function asset(): Asset
    {
        $category = Category::query()->create(['code' => 'DISPOSAL', 'name' => 'Disposal test']);

        return Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'DISPOSAL-001',
            'name' => 'Test asset',
            'status' => 'available',
            'condition' => 'damaged',
        ]);
    }

    public function test_authorized_user_confirms_disposal_and_records_all_details(): void
    {
        $actor = $this->actor(User::ROLE_ASSET_CONTROLLER);
        $asset = $this->asset();
        $date = now()->subDay()->toDateString();

        $this->actingAs($actor)->get(route('operations.disposals'))
            ->assertOk()
            ->assertSeeText('Record asset disposal');

        $this->actingAs($actor)->post(route('operations.disposals.store'), [
            'asset_id' => $asset->id,
            'reason' => 'End of useful life',
            'method' => 'recycling',
            'disposed_at' => $date,
            'confirm' => '1',
        ])->assertRedirect(route('operations.disposals'))->assertSessionHasNoErrors();

        $disposal = AssetDisposal::query()->sole();
        $this->assertSame('disposed', $asset->fresh()->status);
        $this->assertSame('completed', $disposal->status);
        $this->assertSame('recycling', $disposal->method);
        $this->assertSame('End of useful life', $disposal->reason);
        $this->assertSame($date, $disposal->disposed_at->toDateString());
        $this->assertSame($actor->id, $disposal->performed_by_user_id);
        $this->assertDatabaseHas('asset_activities', [
            'asset_id' => $asset->id, 'action_type' => 'disposed',
            'reference_type' => 'asset_disposals', 'reference_id' => $disposal->id,
            'performed_by_user_id' => $actor->id,
            'previous_status' => 'available', 'new_status' => 'disposed',
        ]);
        $this->assertDatabaseHas('asset_status_histories', ['asset_id' => $asset->id, 'new_status' => 'disposed']);
    }

    public function test_disposal_rejects_active_assignment_and_allows_it_after_closure(): void
    {
        $actor = $this->actor(User::ROLE_ADMIN);
        $asset = $this->asset();
        $location = Location::query()->create(['code' => 'DISPOSAL-LOC', 'name' => 'Allocated location']);
        $assignment = AssetAssignment::query()->create([
            'asset_id' => $asset->id, 'assignment_type' => 'location', 'location_id' => $location->id,
            'assigned_by_user_id' => $actor->id, 'assigned_at' => now(),
        ]);
        $details = ['asset_id' => $asset->id, 'reason' => 'Surplus', 'method' => 'sale',
            'disposed_at' => today()->toDateString(), 'confirm' => '1'];

        $this->actingAs($actor)->post(route('operations.disposals.store'), $details)->assertSessionHas('error');
        $this->assertSame('available', $asset->fresh()->status);
        $this->assertDatabaseCount('asset_disposals', 0);
        $assignment->update(['closed_at' => now()]);
        $this->post(route('operations.disposals.store'), $details)->assertSessionHasNoErrors();
        $this->assertSame('disposed', $asset->fresh()->status);
    }

    public function test_disposal_requires_details_confirmation_and_an_authorized_user(): void
    {
        $asset = $this->asset();
        $details = ['asset_id' => $asset->id, 'reason' => 'Surplus', 'method' => 'sale',
            'disposed_at' => today()->toDateString(), 'confirm' => '1'];

        $this->actingAs($this->actor(User::ROLE_IT_TECHNICIAN))
            ->post(route('operations.disposals.store'), $details)->assertForbidden();
        $this->actingAs($this->actor(User::ROLE_ADMIN))
            ->post(route('operations.disposals.store'), ['asset_id' => $asset->id])->assertSessionHasErrors(['reason', 'method', 'disposed_at', 'confirm']);
        $this->put(route('operations.status.update', $asset), [
            'status' => 'disposed', 'condition' => 'good',
        ])->assertSessionHasErrors('status');
        $this->assertSame('available', $asset->fresh()->status);
        $this->assertDatabaseCount('asset_disposals', 0);
    }

    public function test_disposal_rejects_assets_that_are_not_available(): void
    {
        $asset = $this->asset();
        $actor = $this->actor(User::ROLE_ADMIN);
        $details = ['asset_id' => $asset->id, 'reason' => 'Surplus', 'method' => 'sale',
            'disposed_at' => today()->toDateString(), 'confirm' => '1'];

        $asset->update(['condition' => 'under_maintenance']);
        $this->actingAs($actor)->post(route('operations.disposals.store'), $details)->assertSessionHas('error');
        $asset->update(['condition' => 'good', 'status' => 'assigned']);
        $this->post(route('operations.disposals.store'), $details)->assertSessionHas('error');
        $this->assertDatabaseCount('asset_disposals', 0);
        $this->assertDatabaseMissing('asset_activities', ['asset_id' => $asset->id, 'action_type' => 'disposed']);
    }

    public function test_disposal_allows_any_available_asset_condition(): void
    {
        $asset = $this->asset();
        $actor = $this->actor(User::ROLE_ADMIN);
        $asset->update(['condition' => 'good']);
        $details = ['asset_id' => $asset->id, 'reason' => 'End of useful life', 'method' => 'recycling',
            'disposed_at' => today()->toDateString(), 'confirm' => '1'];

        $this->actingAs($actor)->get(route('operations.disposals'))->assertOk()
            ->assertViewHas('assets', fn ($assets) => $assets->contains('id', $asset->id));
        $this->post(route('operations.disposals.store'), $details)->assertSessionHasNoErrors();
        $this->assertSame('disposed', $asset->fresh()->status);
    }

    public function test_disposal_date_cannot_be_in_the_future(): void
    {
        $asset = $this->asset();
        $actor = $this->actor(User::ROLE_ADMIN);

        $this->actingAs($actor)->post(route('operations.disposals.store'), [
            'asset_id' => $asset->id,
            'reason' => 'End of useful life',
            'method' => 'recycling',
            'disposed_at' => today()->addDay()->toDateString(),
            'confirm' => '1',
        ])->assertSessionHasErrors(['disposed_at']);

        $this->assertSame('available', $asset->fresh()->status);
        $this->assertDatabaseCount('asset_disposals', 0);
    }

    public function test_deleting_disposal_restores_asset_and_preserves_transaction_references(): void
    {
        $actor = $this->actor(User::ROLE_ASSET_CONTROLLER);
        $asset = $this->asset();
        $this->actingAs($actor)->post(route('operations.disposals.store'), [
            'asset_id' => $asset->id,
            'reason' => 'End of useful life',
            'method' => 'recycling',
            'disposed_at' => today()->toDateString(),
            'confirm' => '1',
        ])->assertSessionHasNoErrors();
        $disposal = AssetDisposal::query()->sole();

        $this->put(route('operations.records.update', ['type' => 'disposal', 'record' => $disposal->id]), [
            'reason' => 'Corrected disposal reason',
            'method' => 'destruction',
            'disposed_at' => today()->toDateString(),
        ])->assertRedirect(route('operations.disposals'));
        $this->assertSame('Corrected disposal reason', $disposal->fresh()->reason);
        $this->assertDatabaseHas('audit_logs', [
            'subject_type' => AssetDisposal::class,
            'subject_id' => (string) $disposal->id,
            'action' => 'updated',
        ]);
        $activity = AssetActivity::query()->where('reference_type', 'asset_disposals')
            ->where('reference_id', $disposal->id)->sole();

        $this->delete(route('operations.records.destroy', ['type' => 'disposal', 'record' => $disposal->id]))
            ->assertRedirect(route('operations.disposals'));

        $this->assertSame('available', $asset->fresh()->status);
        $this->assertNotNull(AssetDisposal::withTrashed()->findOrFail($disposal->id)->deleted_at);
        $this->assertDatabaseHas('asset_activities', [
            'id' => $activity->id,
            'reference_type' => 'asset_disposals',
            'reference_id' => $disposal->id,
        ]);
        $this->assertDatabaseHas('asset_activities', ['asset_id' => $asset->id, 'action_type' => 'disposal_reversed']);
        $this->assertDatabaseHas('audit_logs', [
            'subject_type' => AssetDisposal::class,
            'subject_id' => (string) $disposal->id,
            'action' => 'deleted',
        ]);
        $this->assertSame(1, AssetStatusHistory::withTrashed()
            ->where('asset_id', $asset->id)->where('new_status', 'disposed')->whereNotNull('deleted_at')->count());
    }

    public function test_disposal_with_later_asset_activity_cannot_be_deleted(): void
    {
        $actor = $this->actor(User::ROLE_ADMIN);
        $asset = $this->asset();
        $this->actingAs($actor)->post(route('operations.disposals.store'), [
            'asset_id' => $asset->id,
            'reason' => 'End of useful life',
            'method' => 'recycling',
            'disposed_at' => today()->toDateString(),
            'confirm' => '1',
        ])->assertSessionHasNoErrors();
        $disposal = AssetDisposal::query()->sole();
        AssetActivity::query()->create([
            'asset_id' => $asset->id,
            'user_id' => $actor->id,
            'action_type' => 'later_transaction',
            'description' => 'Later asset transaction.',
            'occurred_at' => now()->addDay(),
        ]);

        $this->delete(route('operations.records.destroy', ['type' => 'disposal', 'record' => $disposal->id]))
            ->assertSessionHas('error');

        $this->assertSame('disposed', $asset->fresh()->status);
        $this->assertNull($disposal->fresh()->deleted_at);
    }

    public function test_disposal_reasons_master_data_and_hybrid_remarks_workflow(): void
    {
        $admin = $this->actor(User::ROLE_ADMIN);
        $asset = $this->asset();
        $method = DisposalMethod::query()->where('code', 'recycling')->firstOrFail();

        // Master data CRUD: create, prevent duplicate, update, toggle status
        $this->actingAs($admin)->get(route('operations.disposal-reasons'))
            ->assertOk()
            ->assertSeeText('Damaged Beyond Repair');

        $this->post(route('operations.disposal-reasons.store'), [
            'name' => 'Water Damage',
            'description' => 'Liquid spill caused unrepairable board failure.',
            'is_active' => 1,
        ])->assertRedirect(route('operations.disposal-reasons'))->assertSessionHasNoErrors();

        $reason = DisposalReason::query()->where('name', 'Water Damage')->firstOrFail();

        $this->post(route('operations.disposal-reasons.store'), [
            'name' => 'water   damage',
            'is_active' => 1,
        ])->assertSessionHasErrors('name');

        // Remarks longer than 300 characters are rejected
        $this->post(route('operations.disposals.store'), [
            'asset_id' => $asset->id,
            'disposal_reason_id' => $reason->id,
            'disposal_method_id' => $method->id,
            'disposed_at' => today()->toDateString(),
            'remarks' => str_repeat('a', 301),
            'confirm' => '1',
        ])->assertSessionHasErrors('remarks');

        // Record disposal with master reason + optional remarks
        $this->post(route('operations.disposals.store'), [
            'asset_id' => $asset->id,
            'disposal_reason_id' => $reason->id,
            'disposal_method_id' => $method->id,
            'disposed_at' => today()->toDateString(),
            'remarks' => 'Approved by IT and Finance.',
            'confirm' => '1',
        ])->assertRedirect(route('operations.disposals'))->assertSessionHasNoErrors();

        $disposal = AssetDisposal::query()->sole();
        $this->assertSame($reason->id, $disposal->disposal_reason_id);
        $this->assertSame('Water Damage', $disposal->reason);
        $this->assertSame('Approved by IT and Finance.', $disposal->remarks);

        $this->get(route('operations.disposals'))
            ->assertOk()
            ->assertSeeText('Water Damage')
            ->assertSeeText('Approved by IT and Finance.');

        // In-use disposal reason cannot be deactivated
        $this->patch(route('operations.disposal-reasons.toggle', $reason))
            ->assertSessionHasErrors('is_active');
        $this->assertTrue($reason->fresh()->is_active);

        // An unused reason CAN be deactivated, and new disposals cannot select an inactive reason
        $unusedReason = DisposalReason::query()->create([
            'name' => 'Retired Prototype',
            'code' => 'retired_prototype',
            'normalized_name' => 'retired prototype',
            'is_active' => true,
        ]);
        $this->patch(route('operations.disposal-reasons.toggle', $unusedReason))
            ->assertRedirect(route('operations.disposal-reasons'))
            ->assertSessionHasNoErrors();
        $this->assertFalse($unusedReason->fresh()->is_active);

        $secondAsset = Asset::query()->create([
            'category_id' => $asset->category_id,
            'asset_code' => 'DISPOSAL-002',
            'name' => 'Second asset',
            'status' => 'available',
            'condition' => 'damaged',
        ]);
        $this->post(route('operations.disposals.store'), [
            'asset_id' => $secondAsset->id,
            'disposal_reason_id' => $unusedReason->id,
            'disposal_method_id' => $method->id,
            'disposed_at' => today()->toDateString(),
            'confirm' => '1',
        ])->assertSessionHasErrors('disposal_reason_id');

        // Existing disposal can be edited with updated remarks
        $this->put(route('operations.records.update', ['type' => 'disposal', 'record' => $disposal->id]), [
            'disposal_reason_id' => $reason->id,
            'disposal_method_id' => $method->id,
            'disposed_at' => today()->toDateString(),
            'remarks' => 'Updated remarks after audit.',
        ])->assertRedirect(route('operations.disposals'))->assertSessionHasNoErrors();

        $this->assertSame('Updated remarks after audit.', $disposal->fresh()->remarks);
    }
}
