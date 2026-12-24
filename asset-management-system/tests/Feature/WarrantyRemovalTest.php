<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Category;
use App\Models\PurchaseMaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class WarrantyRemovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_removal_deletes_warranty_data_and_preserves_inventory(): void
    {
        $migration = require database_path('migrations/2026_12_03_100000_remove_warranty_data.php');
        $migration->down();
        $category = Category::query()->create(['code' => 'REMOVE-W', 'name' => 'Laptop']);
        $asset = Asset::query()->create(['asset_code' => 'REMOVE-W-1', 'name' => 'Laptop', 'category_id' => $category->id, 'status' => 'available', 'condition' => 'good']);
        $master = PurchaseMaster::query()->create(['supplier' => 'Vendor', 'received_at' => today()]);
        $purchase = $master->items()->create(['category_id' => $category->id, 'item_name' => 'Laptop', 'quantity' => 5, 'purchase_cost' => 100]);
        DB::table('assets')->where('id', $asset->id)->update(['warranty_expiry_date' => '2027-01-01']);
        DB::table('asset_purchase_records')->where('id', $purchase->id)->update(['warranty_expiry_date' => '2027-01-01']);
        $warranty = DB::table('asset_warranties')->insertGetId(['asset_id' => $asset->id, 'provider' => 'Vendor', 'starts_at' => '2026-01-01', 'expires_at' => '2027-01-01']);
        DB::table('warranty_claims')->insert(['asset_warranty_id' => $warranty, 'description' => 'Repair', 'submitted_at' => '2026-02-01']);
        foreach (['warranty_expiry', 'purchase_recorded'] as $kind) {
            DB::table('notifications')->insert(['id' => (string) Str::uuid(), 'type' => 'test', 'notifiable_type' => 'test', 'notifiable_id' => 1, 'data' => json_encode(['kind' => $kind])]);
        }
        $migration->up();
        $this->assertFalse(Schema::hasTable('asset_warranties'));
        $this->assertFalse(Schema::hasTable('warranty_claims'));
        $this->assertFalse(Schema::hasColumn('assets', 'warranty_expiry_date'));
        $this->assertFalse(Schema::hasColumn('asset_purchase_records', 'warranty_expiry_date'));
        $this->assertSame('Laptop', $asset->fresh()->name);
        $this->assertSame(5, $purchase->fresh()->quantity);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertSame('purchase_recorded', json_decode(DB::table('notifications')->value('data'), true)['kind']);
    }
}
