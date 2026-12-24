<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetPurchaseRecord;
use App\Models\Brand;
use App\Models\Category;
use App\Models\PurchaseMaster;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Phase 2 spec alignment: the Finance Officer role and auto-generated asset codes.
 */
class SpecAlignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_officer_lands_on_its_dashboard_and_sees_only_its_own_menu(): void
    {
        $finance = $this->createUserWithRole(User::ROLE_FINANCE_OFFICER);

        $this->assertSame('operations.purchases', $finance->dashboardRoute());
        $this->actingAs($finance)->get(route('operations.purchases'))
            ->assertOk()
            ->assertSee('Record purchase')
            ->assertDontSeeText('Warranties expiring soon')
            ->assertSee(route('operations.reports'), false)
            ->assertDontSee(route('operations.assignments'), false);
    }

    public function test_finance_officer_can_open_the_purchase_entry_page_and_recover_validation_input(): void
    {
        $finance = $this->createUserWithRole(User::ROLE_FINANCE_OFFICER);
        $this->actingAs($finance)->get(route('operations.purchases.create'))
            ->assertOk()
            ->assertSee('Purchase information')
            ->assertSee('Purchased items')
            ->assertSee('Purchase summary')
            ->assertSee('Item name')
            ->assertSee('Unit price')
            ->assertSee('data-purchase-item-count', false)
            ->assertSee('data-purchase-add', false)
            ->assertSee('items[0][category_id]', false);

        $this->from(route('operations.purchases.create'))->post(route('operations.purchases.store'), [
            '_dialog' => 'purchase-create',
            'purchase_order_reference' => 'Retry purchase',
            'supplier_id' => 999,
            'received_at' => '',
            'items' => [
                ['item_name' => 'Retry purchase', 'category_id' => 999, 'quantity' => 1, 'purchase_cost' => '1.00'],
            ],
        ])->assertRedirect(route('operations.purchases.create'))
            ->assertSessionHasErrors(['supplier_id', 'received_at', 'items.0.category_id']);

        $this->get(route('operations.purchases.create'))->assertOk()->assertSee('Retry purchase');
    }

    public function test_finance_officer_can_create_and_edit_purchases_but_not_delete_them(): void
    {
        $finance = $this->createUserWithRole(User::ROLE_FINANCE_OFFICER);
        $asset = $this->createAsset('AST-FIN');

        $this->actingAs($finance)->post(route('operations.purchases.store'), [
            'item_name' => 'Finance laptop',
            'category_id' => $asset->category_id,
            'quantity' => 2,
            'supplier' => 'Acme Supplies',
            'purchase_order_reference' => 'PO-100',
            'purchase_cost' => '1200.50',
            'received_at' => today()->toDateString(),
        ])->assertRedirect(route('operations.purchases'));

        $purchase = AssetPurchaseRecord::query()->sole();
        $this->assertSame($finance->id, $purchase->purchaseMaster->recorded_by_user_id);

        $this->put(route('operations.records.update', ['type' => 'purchase', 'record' => $purchase->id]), [
            'item_name' => 'Finance laptop',
            'category_id' => $asset->category_id,
            'quantity' => 2,
            'supplier' => 'Acme Supplies Ltd',
            'purchase_order_reference' => 'PO-100',
            'purchase_cost' => '1100',
            'received_at' => today()->toDateString(),
        ])->assertRedirect(route('operations.purchases'));
        $this->assertSame('Acme Supplies Ltd', $purchase->fresh()->purchaseMaster->supplier);

        $this->get(route('operations.purchases'))->assertDontSee('Permanently delete this purchase record');
        $this->delete(route('operations.records.destroy', ['type' => 'purchase', 'record' => $purchase->id]))
            ->assertForbidden();
        $this->assertModelExists($purchase);
    }

    public function test_a_purchase_master_can_hold_multiple_item_lines_and_calculates_its_total(): void
    {
        $finance = $this->createUserWithRole(User::ROLE_FINANCE_OFFICER);
        $laptop = Category::query()->create(['code' => 'PUR-LAPTOP', 'name' => 'Laptop']);
        $monitor = Category::query()->create(['code' => 'PUR-MONITOR', 'name' => 'Monitor']);

        $this->actingAs($finance)->post(route('operations.purchases.store'), [
            'supplier' => 'One Supplier',
            'purchase_order_reference' => 'VOUCHER-MULTI-1',
            'received_at' => today()->toDateString(),
            'items' => [
                ['item_name' => 'Laptop X', 'category_id' => $laptop->id, 'quantity' => 2, 'purchase_cost' => '100.00'],
                ['item_name' => 'Monitor Y', 'category_id' => $monitor->id, 'quantity' => 3, 'purchase_cost' => '50.55'],
            ],
        ])->assertRedirect(route('operations.purchases'));

        $this->assertDatabaseCount('purchase_masters', 1);
        $master = PurchaseMaster::query()->with('items')->sole();
        $this->assertSame('One Supplier', $master->supplier);
        $this->assertSame('VOUCHER-MULTI-1', $master->purchase_order_reference);
        $this->assertCount(2, $master->items);
        $this->assertEquals(351.65, $master->total());
        $this->assertEqualsCanonicalizing(['Laptop X', 'Monitor Y'], $master->items->map->item_name->all());
        $this->assertFalse(Schema::hasColumn('asset_purchase_records', 'asset_id'));
        $this->actingAs($finance)->get(route('operations.purchases'))->assertOk()->assertSeeText('351.65');

        $this->actingAs($finance)->get(route('operations.purchases.create'))->assertOk()
            ->assertSee('data-purchase-add', false)->assertSee('data-purchase-remove', false)
            ->assertSee('items[0][category_id]', false);
    }

    public function test_finance_officer_cannot_reach_asset_operations_outside_purchasing(): void
    {
        $finance = $this->createUserWithRole(User::ROLE_FINANCE_OFFICER);
        $this->actingAs($finance);

        foreach (['assignments', 'transfers', 'status', 'verification', 'disposals', 'maintenance', 'people'] as $section) {
            $this->get(route("operations.{$section}"))->assertForbidden();
        }
        $this->followingRedirects()->get(route('operations.returns'))->assertForbidden();
        $this->get(route('operations.reports'))->assertOk();
        $this->get(route('operations.assets'))->assertForbidden();
        $this->get(route('admin.dashboard'))->assertForbidden();
    }

    public function test_asset_controller_still_cannot_manage_purchases(): void
    {
        $controller = $this->createUserWithRole(User::ROLE_ASSET_CONTROLLER);

        $this->actingAs($controller)->get(route('operations.purchases'))->assertForbidden();
        $this->actingAs($controller)->get(route('operations.purchases.create'))->assertForbidden();
    }

    public function test_a_blank_asset_code_is_generated_and_a_typed_one_is_kept(): void
    {
        $controller = $this->createUserWithRole(User::ROLE_ASSET_CONTROLLER);
        $category = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop']);
        $this->createAsset('AST-1041', $category);
        $this->createAsset('DEMO-AST-9999', $category);

        $this->actingAs($controller)->get(route('operations.assets'))->assertSee('AST-1042');

        $this->post(route('operations.assets.store'), $this->assetForm($category, ['asset_code' => '']))
            ->assertRedirect(route('operations.assets'));
        $this->assertDatabaseHas('assets', ['asset_code' => 'AST-1042']);

        $this->post(route('operations.assets.store'), $this->assetForm($category, ['asset_code' => 'MY-OWN-CODE']))
            ->assertRedirect(route('operations.assets'));
        $this->assertDatabaseHas('assets', ['asset_code' => 'MY-OWN-CODE']);

        $this->post(route('operations.assets.store'), $this->assetForm($category, ['asset_code' => 'MY-OWN-CODE']))
            ->assertSessionHasErrors('asset_code');
    }

    public function test_admin_registration_generates_the_first_code_when_none_exist(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop']);

        $this->actingAs($admin)->post(route('admin.assets.store'), $this->assetForm($category))
            ->assertRedirect(route('admin.dashboard'));

        $this->assertSame('Spec laptop', Asset::query()->where('asset_code', 'AST-1001')->firstOrFail()->name);
    }

    public function test_brand_and_model_can_be_registered_edited_and_seen_in_the_list(): void
    {
        $controller = $this->createUserWithRole(User::ROLE_ASSET_CONTROLLER);
        $category = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop']);
        $dell = Brand::create(['name' => 'Dell', 'normalized_name' => 'dell', 'is_active' => true]);
        $lenovo = Brand::create(['name' => 'Lenovo', 'normalized_name' => 'lenovo', 'is_active' => true]);

        $this->actingAs($controller)->get(route('operations.assets'))
            ->assertSee('data-brand-picker', false)
            ->assertSee('id="field-register-asset-model"', false);

        $this->post(route('operations.assets.store'), $this->assetForm($category, ['asset_code' => 'BRAND-1', 'brand_id' => $dell->id, 'model' => 'Latitude 5440']))
            ->assertSessionHasNoErrors()->assertRedirect(route('operations.assets'));
        $asset = Asset::query()->where('asset_code', 'BRAND-1')->firstOrFail();
        $this->assertSame(['Dell', 'Latitude 5440'], [$asset->brand, $asset->model]);

        $this->put(route('operations.assets.update', $asset), [
            'asset_code' => 'BRAND-1',
            'name' => 'Spec laptop',
            'category_id' => $category->id,
            'condition' => 'good',
            'brand_id' => $lenovo->id,
            'model' => '',
        ])->assertSessionHasNoErrors()->assertRedirect(route('operations.assets'));
        $this->assertSame(['Lenovo', null], [$asset->fresh()->brand, $asset->fresh()->model]);

        $this->get(route('operations.assets'))->assertSeeText('Lenovo');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function assetForm(Category $category, array $overrides = []): array
    {
        return [
            'name' => 'Spec laptop',
            'category_id' => $category->id,
            'condition' => 'good',
            'status' => 'available',
            ...$overrides,
        ];
    }

    private function createAsset(string $code, ?Category $category = null): Asset
    {
        $category ??= Category::query()->create(['code' => 'GEN', 'name' => 'General']);

        return Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => $code,
            'name' => 'Asset '.$code,
            'status' => 'available',
        ]);
    }

    private function createUserWithRole(string $slug): User
    {
        $role = Role::query()->firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);

        return User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
    }
}
