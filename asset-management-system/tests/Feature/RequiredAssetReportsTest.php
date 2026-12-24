<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Category;
use App\Models\Employee;
use App\Models\Location;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class RequiredAssetReportsTest extends TestCase
{
    use RefreshDatabase;

    private function actor(string $slug): User
    {
        $role = Role::query()->firstOrCreate(['slug' => $slug], ['name' => $slug]);

        return User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
    }

    public function test_reports_preserve_employee_location_transfer_return_and_disposal_history(): void
    {
        Notification::fake();
        $admin = $this->actor(User::ROLE_ADMIN);
        $actor = $this->actor(User::ROLE_ASSET_CONTROLLER);
        $employee = Employee::createForUser($this->actor(User::ROLE_EMPLOYEE));
        $location = Location::query()->create(['code' => 'REPORT-WH', 'name' => 'Report warehouse']);
        $category = Category::query()->create(['code' => 'REPORT', 'name' => 'Report item']);
        $asset = Asset::query()->create(['asset_code' => 'REPORT-001', 'name' => 'Report laptop',
            'category_id' => $category->id, 'status' => 'available', 'condition' => 'good']);
        $this->actingAs($actor);
        $this->post(route('operations.assignments.store'), ['asset_id' => $asset->id,
            'employee_id' => $employee->id, 'assigned_at' => now()->subDays(3)->toDateTimeString()])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');
        $initial = $asset->assignments()->sole();
        $this->post(route('operations.transfers.store'), ['asset_id' => $asset->id,
            'to_location_id' => $location->id, 'transferred_at' => now()->subDays(2)->toDateTimeString(), 'reason' => 'Warehouse handover'])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');
        $transfer = $asset->assignments()->whereNull('closed_at')->sole();
        $this->assertEquals($initial->id, $transfer->previous_assignment_id);
        $current = $this->get(route('operations.reports', ['type' => 'current_assignments']))->assertOk();
        $this->assertSame([$transfer->id], $current->viewData('reportRows')->pluck('id')->all());
        $this->actingAs($admin)->post(route('operations.returns.store', $transfer), ['returned_at' => now()->subDay()->toDateTimeString(),
            'returned_condition' => 'good', 'next_status' => 'available', 'return_location_id' => $location->id])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->actingAs($actor);
        $available = $this->get(route('operations.reports', ['type' => 'available']))->assertOk();
        $this->assertTrue($available->viewData('reportRows')->contains('id', $asset->id));
        $asset->update(['condition' => 'damaged']);
        $this->post(route('operations.disposals.store'), ['asset_id' => $asset->id,
            'reason' => 'End of useful life', 'method' => 'recycling', 'disposed_at' => today()->toDateString(), 'confirm' => '1'])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');

        foreach (['assets', 'current_assignments', 'assignments', 'available', 'status_condition', 'movements', 'disposals'] as $type) {
            $this->get(route('operations.reports', ['type' => $type]))->assertOk();
            $this->get(route('operations.reports', ['type' => $type, 'download' => 'pdf']))
                ->assertOk()->assertViewIs('operations.reports-pdf');
        }
        $this->get(route('operations.reports', ['type' => 'assignments']))->assertSeeText('Report warehouse')->assertSeeText('Returned');
        $this->get(route('assets.lifecycle', $asset))->assertOk()->assertSeeText('Asset transferred')->assertSeeText('Returned');
        $summary = $this->get(route('operations.reports', ['type' => 'status_condition']))->viewData('reportRows')->sole();
        $this->assertSame('disposed', $summary->status);
        $this->assertEquals(1, $summary->asset_count);
        $disposal = $this->get(route('operations.reports', ['type' => 'disposals']))->viewData('reportRows')->sole();
        $this->assertEquals($actor->id, $disposal->performed_by_user_id);
        $this->assertSame('recycling', $disposal->method);
        $this->assertSame(0, $this->get(route('operations.reports', ['type' => 'current_assignments']))->viewData('reportRows')->total());
    }

    public function test_summary_counts_every_asset_and_exports_are_not_limited_to_one_page(): void
    {
        $category = Category::query()->create(['code' => 'SUMMARY', 'name' => 'Summary item']);
        for ($index = 0; $index < 32; $index++) {
            Asset::query()->create(['asset_code' => 'SUMMARY-'.$index, 'name' => 'Summary asset '.$index,
                'category_id' => $category->id, 'status' => $index === 31 ? 'disposed' : 'available',
                'condition' => $index === 31 ? 'damaged' : 'good']);
        }
        $this->actingAs($this->actor(User::ROLE_MANAGEMENT_VIEWER));
        $summary = $this->get(route('operations.reports', ['type' => 'status_condition']))->assertOk()->viewData('reportRows');
        $this->assertEquals(32, $summary->sum('asset_count'));
        $this->assertEquals(31, $summary->firstWhere('status', 'available')->asset_count);
        $inventory = $this->get(route('operations.reports', ['type' => 'assets']))->assertOk()->viewData('reportRows');
        $this->assertSame(32, $inventory->total());
        $this->assertCount(20, $inventory);
        $export = $this->get(route('operations.reports', ['type' => 'assets', 'download' => 'pdf']))->assertOk();
        $this->assertCount(32, $export->viewData('rows'));
        $available = $this->get(route('operations.reports', ['type' => 'available']))->assertOk()->viewData('reportRows');
        $this->assertSame(31, $available->total());
        $this->actingAs($this->actor(User::ROLE_EMPLOYEE))
            ->get(route('operations.reports', ['type' => 'disposals']))->assertForbidden();
    }
}
