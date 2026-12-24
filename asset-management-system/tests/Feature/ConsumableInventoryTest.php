<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\ConsumableItem;
use App\Models\ConsumableTransaction;
use App\Models\Employee;
use App\Models\Location;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConsumableInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_stock_transactions_preserve_history_and_prevent_negative_stock(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $category = Category::query()->create(['code' => 'SUPPLY', 'name' => 'Office supply']);
        $this->actingAs($admin)->post(route('operations.consumables.store'), [
            'name' => 'Printer ink', 'category_id' => $category->id,
            'unit_of_measure' => 'cartridge', 'minimum_stock' => 3,
        ])->assertRedirect();
        $item = ConsumableItem::query()->firstOrFail();
        $this->assertSame(0, $item->current_stock);
        $this->get(route('operations.consumables.index', ['q' => 'Printer ink']))
            ->assertOk()
            ->assertSeeText('Stock in')->assertSeeText('Printer ink');

        $this->post(route('operations.consumables.transact', $item), [
            'type' => 'in', 'quantity' => 10, 'unit_cost' => '15.00', 'supplier' => 'Supply Co',
            'reference' => 'PO-9', 'occurred_at' => now()->format('Y-m-d\TH:i'),
        ])->assertRedirect();
        $this->assertSame(10, $item->fresh()->current_stock);
        $this->assertDatabaseHas('consumable_transactions', [
            'consumable_item_id' => $item->id, 'type' => 'in', 'previous_stock' => 0, 'new_stock' => 10,
        ]);

        $employeeUser = $this->user(User::ROLE_EMPLOYEE);
        $employee = Employee::createForUser($employeeUser);
        $issue = ['type' => 'out', 'recipient_type' => 'employee', 'recipient_employee_id' => $employee->id,
            'purpose' => 'Office printer', 'occurred_at' => now()->format('Y-m-d\TH:i')];
        $this->post(route('operations.consumables.transact', $item), [...$issue, 'quantity' => 11])
            ->assertSessionHasErrors('quantity');
        $this->assertSame(10, $item->fresh()->current_stock);
        $this->assertSame(1, $item->transactions()->count());

        $this->post(route('operations.consumables.transact', $item), [...$issue, 'quantity' => 8])->assertRedirect();
        $this->assertSame(2, $item->fresh()->current_stock);
        $this->assertSame('low', $item->fresh()->stockStatus());
        $this->assertSame(1, $employeeUser->notifications()->count());
        $this->actingAs($employeeUser)->get(route('operations.my-consumables'))
            ->assertOk()->assertSeeText('Printer ink')->assertSeeText('Office printer');
        $this->get(route('employee.dashboard'))->assertOk()->assertSeeText('Consumables received');
        $this->actingAs($admin);

        $this->post(route('operations.consumables.transact', $item), [
            'type' => 'adjustment', 'quantity' => 2, 'direction' => 'decrease', 'reason' => 'damaged',
            'notes' => 'Two cartridges leaked.', 'occurred_at' => now()->format('Y-m-d\TH:i'),
        ])->assertRedirect();
        $this->assertSame(0, $item->fresh()->current_stock);
        $this->assertSame('out', $item->fresh()->stockStatus());
        $this->assertSame(3, $item->transactions()->count());
        $this->get(route('operations.consumables.show', $item))->assertOk()->assertSeeText('Two cartridges leaked.');
    }

    public function test_finance_can_view_reports_but_cannot_change_stock(): void
    {
        $category = Category::query()->create(['code' => 'CABLE', 'name' => 'Cables']);
        $item = ConsumableItem::query()->create([
            'name' => 'HDMI cable', 'category_id' => $category->id,
            'unit_of_measure' => 'piece', 'minimum_stock' => 2,
        ]);
        $this->actingAs($this->user(User::ROLE_FINANCE_OFFICER));
        $this->get(route('operations.consumables.index'))->assertOk()->assertSeeText('HDMI cable');
        $this->get(route('operations.consumables.reports', ['report' => 'low']))->assertOk()->assertSeeText('HDMI cable');
        $this->get(route('operations.consumables.reports', ['report' => 'stock', 'export' => 'pdf']))
            ->assertOk()->assertViewIs('operations.consumables.reports-pdf')
            ->assertSeeText('HDMI cable')->assertSeeText('Print / Save as PDF');
        $this->post(route('operations.consumables.transact', $item), [
            'type' => 'in', 'quantity' => 1, 'unit_cost' => 3, 'supplier' => 'Vendor',
            'occurred_at' => now()->format('Y-m-d\TH:i'),
        ])->assertForbidden();
        $this->assertSame(0, $item->fresh()->current_stock);
    }

    public function test_location_issue_and_adjustment_keep_balances_and_unit_cost_consistent(): void
    {
        $category = Category::query()->create(['code' => 'MOUSE', 'name' => 'Accessories']);
        $location = Location::query()->create(['code' => 'STOREROOM', 'name' => 'Storeroom', 'is_active' => true]);
        $manager = $this->user(User::ROLE_MANAGER);
        $item = ConsumableItem::query()->create([
            'name' => 'Mouse', 'category_id' => $category->id, 'unit_of_measure' => 'piece',
            'minimum_stock' => 1,
        ]);
        $this->actingAs($this->user(User::ROLE_ASSET_CONTROLLER));
        $date = now()->format('Y-m-d\TH:i');
        foreach ([['quantity' => 4, 'unit_cost' => 10], ['quantity' => 6, 'unit_cost' => 20]] as $receipt) {
            $this->post(route('operations.consumables.transact', $item), [
                'type' => 'in', ...$receipt, 'supplier' => 'Vendor',
                'storage_location_id' => $location->id, 'occurred_at' => $date,
            ])->assertRedirect();
        }
        $this->assertSame(10, $item->fresh()->current_stock);
        $this->assertSame('16.00', $item->fresh()->unit_cost);
        $this->post(route('operations.consumables.transact', $item), [
            'type' => 'out', 'quantity' => 3, 'recipient_type' => 'location',
            'recipient_location_id' => $location->id, 'recipient_manager_user_id' => $manager->id,
            'purpose' => 'Meeting room', 'occurred_at' => $date,
        ])->assertRedirect();
        $this->assertDatabaseHas('consumable_transactions', [
            'consumable_item_id' => $item->id, 'type' => 'out', 'recipient_location_id' => $location->id,
            'recipient_manager_user_id' => $manager->id, 'previous_stock' => 10, 'new_stock' => 7,
        ]);
        $this->assertSame(1, $manager->notifications()->count());
        $this->actingAs($manager)->get(route('operations.my-consumables'))
            ->assertOk()->assertSeeText('Storeroom')->assertSeeText('Mouse');
        $this->actingAs($this->user(User::ROLE_ASSET_CONTROLLER));
        $this->post(route('operations.consumables.transact', $item), [
            'type' => 'adjustment', 'quantity' => 8, 'direction' => 'decrease',
            'reason' => 'count_correction', 'occurred_at' => $date,
        ])->assertSessionHasErrors('quantity');
        $this->assertSame(7, $item->fresh()->current_stock);
        $this->assertSame(3, $item->transactions()->count());
    }

    public function test_stock_report_renders_readable_balances_in_page_and_pdf_view(): void
    {
        $category = Category::query()->create(['code' => 'SUPPLIES', 'name' => 'Supplies']);
        ConsumableItem::query()->create([
            'name' => 'USB mouse', 'category_id' => $category->id, 'unit_of_measure' => 'piece',
            'current_stock' => 15, 'minimum_stock' => 5, 'unit_cost' => '30000.00',
        ]);
        $this->actingAs($this->user(User::ROLE_FINANCE_OFFICER))
            ->get(route('operations.consumables.reports', ['report' => 'stock']))
            ->assertOk()->assertSeeText('USB mouse')->assertSeeText('In stock')
            ->assertSeeText('450,000.00')->assertSee('consumable-report-table')
            ->assertSeeText('Export PDF')->assertDontSeeText('Export CSV');
        $this->get(route('operations.consumables.reports', ['report' => 'stock', 'export' => 'pdf']))
            ->assertOk()->assertViewIs('operations.consumables.reports-pdf')
            ->assertSeeText('USB mouse')->assertSeeText('450,000.00');
    }

    public function test_pdf_transaction_report_respects_selected_dates(): void
    {
        $item = ConsumableItem::query()->create([
            'name' => 'Paper reams', 'unit_of_measure' => 'ream', 'minimum_stock' => 1,
        ]);
        foreach ([['2026-11-20 09:00:00', 'Old delivery'], ['2026-12-05 09:00:00', 'Current delivery']] as [$date, $reference]) {
            ConsumableTransaction::query()->create([
                'consumable_item_id' => $item->id,
                'type' => 'in',
                'quantity_change' => 2,
                'previous_stock' => 0,
                'new_stock' => 2,
                'reference' => $reference,
                'occurred_at' => $date,
            ]);
        }

        $this->actingAs($this->user(User::ROLE_FINANCE_OFFICER))
            ->get(route('operations.consumables.reports', [
                'report' => 'in', 'from' => '2026-12-01', 'to' => '2026-12-31', 'export' => 'pdf',
            ]))
            ->assertOk()->assertViewIs('operations.consumables.reports-pdf')
            ->assertSeeText('Current delivery')->assertDontSeeText('Old delivery')
            ->assertSeeText('2026-12-01 to 2026-12-31');
    }

    private function user(string $slug): User
    {
        $role = Role::query()->firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);

        return User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
    }
}
