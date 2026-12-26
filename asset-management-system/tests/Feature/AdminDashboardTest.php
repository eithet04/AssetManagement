<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetActivity;
use App\Models\Category;
use App\Models\Location;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_view_the_admin_dashboard(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);

        $response = $this->actingAs($admin)->get(route('admin.dashboard'));

        $response->assertOk();
        $response->assertViewIs('admin.dashboard');
        $response->assertDontSeeText('Manager view');
        $response->assertDontSeeText('Need a hand?');
        $response->assertSee(route('operations.categories'));
        $response->assertSee(route('admin.locations'));
        $response->assertSee('data-nav-group="administration"', false);
        $response->assertSee(route('operations.assets'));

        // Phase 3: the asset register (with its registration form) lives on /operations/assets.
        $this->actingAs($admin)->get(route('operations.assets'))
            ->assertOk()
            ->assertSee('name="brand_id"', false)
            ->assertSee('name="model"', false)
            ->assertSeeText('Location')
            ->assertSeeText('Purchase date')
            ->assertSeeText('Purchase cost')
            ->assertDontSeeText('Warranty expiry')
            ->assertSeeText('Condition')
            ->assertSeeText('Export PDF')
            ->assertSeeText('Import');
    }

    public function test_dashboard_greeting_uses_yangon_local_time(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);

        $this->travelTo(Carbon::parse('2026-11-11 02:00:00', 'UTC'));
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertSeeText('Good morning, '.$admin->name);

        $this->travelTo(Carbon::parse('2026-11-11 06:00:00', 'UTC'));
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertSeeText('Good afternoon, '.$admin->name);

        $this->travelTo(Carbon::parse('2026-11-11 12:00:00', 'UTC'));
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertSeeText('Good evening, '.$admin->name);

        $this->travelBack();
    }

    public function test_admin_is_forbidden_from_the_manager_dashboard(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);

        $response = $this->actingAs($admin)->get(route('manager.dashboard'));

        $response->assertForbidden();
    }

    public function test_dashboard_shows_asset_status_counts_and_recent_activity(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create([
            'code' => 'EQUIPMENT',
            'name' => 'Equipment',
        ]);

        foreach ([['available', 'good'], ['assigned', 'good'], ['available', 'under_maintenance'], ['available', 'damaged'], ['disposed', 'good']] as $index => [$status, $condition]) {
            Asset::query()->create([
                'category_id' => $category->id,
                'asset_code' => 'AST-DASH-'.$index,
                'name' => ucfirst($status).' equipment',
                'status' => $status,
                'condition' => $condition,
            ]);
        }

        AssetActivity::query()->create([
            'user_id' => $admin->id,
            'action_type' => 'updated',
            'description' => 'Updated dashboard equipment.',
            'occurred_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.dashboard'));

        $response->assertOk()
            ->assertSeeText('Total assets')
            ->assertSeeText('Asset register')
            ->assertSeeText('Available')
            ->assertSeeText('Assigned')
            ->assertSeeText('Under maintenance')
            ->assertSeeText('Damaged condition')
            ->assertSeeText('Disposed')
            ->assertSee('href="'.route('operations.assets', ['status' => 'disposed']).'"', false)
            ->assertSeeText('Recent activities')
            ->assertSeeText('Updated dashboard equipment.')
            ->assertViewHas('totalAssets', 5)
            ->assertViewHas('availableAssets', 1)
            ->assertViewHas('assignedAssets', 1)
            ->assertViewHas('maintenanceAssets', 1)
            ->assertViewHas('damagedAssets', 1)
            ->assertViewHas('disposedAssets', 1)
            ->assertViewHas('recentActivities', fn ($activities) => $activities->count() === 1);
    }

    public function test_dashboard_shows_only_the_three_most_recent_activities(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);

        foreach (range(1, 4) as $index) {
            AssetActivity::query()->create([
                'action_type' => 'updated',
                'description' => "Dashboard activity {$index}.",
                'occurred_at' => "2025-01-01 12:00:0{$index}",
            ]);
        }

        $response = $this->actingAs($admin)->get(route('admin.dashboard'));

        $response->assertOk()
            ->assertSeeText('Dashboard activity 4.')
            ->assertSeeText('Dashboard activity 3.')
            ->assertSeeText('Dashboard activity 2.')
            ->assertDontSeeText('Dashboard activity 1.')
            ->assertViewHas('recentActivities', fn ($activities) => $activities->count() === 3);
    }

    public function test_admin_can_register_an_asset_and_see_it_on_the_dashboard(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create([
            'code' => 'LAPTOP',
            'name' => 'Laptop',
        ]);

        $response = $this->actingAs($admin)->post(route('admin.assets.store'), [
            'asset_code' => 'AST-TEST-1',
            'name' => 'Test laptop',
            'category_id' => $category->id,
            'serial_number' => 'SERIAL-TEST-1',
            'condition' => 'good',
            'status' => 'available',
        ]);

        $response->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('asset_form_success', 'Asset added to the registry.');
        $this->assertDatabaseHas('assets', [
            'asset_code' => 'AST-TEST-1',
            'created_by' => $admin->id,
        ]);
        $this->assertSame('Test laptop', Asset::query()->where('asset_code', 'AST-TEST-1')->firstOrFail()->name);
        $this->assertDatabaseMissing('asset_activities', [
            'action_type' => 'registered',
            'user_id' => $admin->id,
        ]);
        $this->assertDatabaseHas('asset_status_histories', [
            'new_status' => 'available',
            'new_condition' => 'good',
            'changed_by_user_id' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSeeText('Total assets')
            ->assertSeeText('1');

        $this->actingAs($admin)
            ->get(route('operations.assets', ['q' => 'AST-TEST-1', 'status' => 'available']))
            ->assertOk()
            ->assertSeeText('Test laptop')
            ->assertSeeText('AST-TEST-1');
    }

    public function test_asset_registration_rejects_duplicate_asset_codes(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create([
            'code' => 'DESKTOP',
            'name' => 'Desktop',
        ]);
        $payload = [
            'asset_code' => 'AST-DUPLICATE',
            'name' => 'Office desktop',
            'category_id' => $category->id,
            'condition' => 'good',
            'status' => 'available',
        ];

        $this->actingAs($admin)->post(route('admin.assets.store'), $payload)->assertRedirect();
        $this->actingAs($admin)
            ->from(route('admin.dashboard'))
            ->post(route('admin.assets.store'), $payload)
            ->assertSessionHasErrors('asset_code');
    }

    public function test_admin_can_update_asset_details_from_the_dashboard(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create([
            'code' => 'LAPTOP',
            'name' => 'Laptop',
        ]);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'AST-UPDATE-1',
            'name' => 'Old laptop name',
            'condition' => 'good',
            'status' => 'available',
            'description' => 'Legacy description',
        ]);

        $this->actingAs($admin)
            ->put(route('admin.assets.update', $asset), [
                'asset_id' => $asset->id,
                'asset_code' => 'AST-UPDATE-1',
                'name' => 'Updated laptop name',
                'category_id' => $category->id,
                'condition' => 'fair',
            ])
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('asset_form_success', 'Asset details updated.');

        $this->assertDatabaseHas('assets', [
            'id' => $asset->id,
            'condition' => 'fair',
            'description' => 'Legacy description',
            'updated_by' => $admin->id,
        ]);
        $this->assertSame('Updated laptop name', $asset->fresh()->name);
        $this->assertDatabaseHas('asset_activities', [
            'asset_id' => $asset->id,
            'user_id' => $admin->id,
            'action_type' => 'updated',
        ]);

        $this->actingAs($admin)
            ->get(route('operations.assets'))
            ->assertOk()
            ->assertSeeText('Updated laptop name')
            ->assertSee(route('operations.assets.update', $asset), false);
    }

    public function test_non_admin_cannot_update_an_asset(): void
    {
        $employee = $this->createUserWithRole(User::ROLE_EMPLOYEE);
        $category = Category::query()->create([
            'code' => 'LAPTOP',
            'name' => 'Laptop',
        ]);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'AST-UPDATE-2',
            'name' => 'Office laptop',
            'condition' => 'good',
            'status' => 'available',
        ]);

        $this->actingAs($employee)
            ->put(route('admin.assets.update', $asset))
            ->assertForbidden();
    }

    public function test_non_admin_cannot_register_an_asset(): void
    {
        $employee = $this->createUserWithRole(User::ROLE_EMPLOYEE);

        $this->actingAs($employee)
            ->post(route('admin.assets.store'))
            ->assertForbidden();
    }

    public function test_admin_can_import_assets_from_csv_and_records_registration_history(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create([
            'code' => 'LAPTOP',
            'name' => 'Laptop',
        ]);
        $location = Location::query()->create([
            'code' => 'HQ',
            'name' => 'Head Office',
        ]);
        $file = UploadedFile::fake()->createWithContent('assets.csv', implode("\r\n", [
            'Asset,Asset code,Item,Serial number,Location,Purchase Date,Purchase Cost,Condition,Status',
            'Lenovo IDEAPAD Slim 1,AST-1001,Laptop,SN-111111,Head Office,2025-03-05,500.50,Good,Available',
            'Office laptop,AST-1002,Laptop,,,,650,Under maintenance,Available',
        ]));

        $response = $this->actingAs($admin)->post(route('admin.assets.import'), ['csv_file' => $file]);

        $response->assertRedirect(route('operations.assets'))
            ->assertSessionHas('status', 'Imported 2 assets.');
        $this->assertDatabaseHas('assets', [
            'asset_code' => 'AST-1001',
            'category_id' => $category->id,
            'location_id' => $location->id,
            'serial_number' => 'SN-111111',
            'condition' => 'good',
            'status' => 'available',
            'created_by' => $admin->id,
        ]);
        $this->assertSame('Lenovo IDEAPAD Slim 1', Asset::query()->where('asset_code', 'AST-1001')->firstOrFail()->name);
        $this->assertDatabaseHas('assets', [
            'asset_code' => 'AST-1002',
            'category_id' => $category->id,
            'location_id' => null,
            'serial_number' => 'SN-111112',
            'status' => 'available',
            'condition' => 'under_maintenance',
        ]);
        $firstImportedAsset = Asset::query()->where('asset_code', 'AST-1001')->firstOrFail();
        $secondImportedAsset = Asset::query()->where('asset_code', 'AST-1002')->firstOrFail();
        $this->assertSame('2025-03-05', $firstImportedAsset->purchase_date->format('Y-m-d'));
        $this->assertSame('500.50', $firstImportedAsset->purchase_cost);
        $this->assertNull($secondImportedAsset->location_id);
        $this->assertNull($secondImportedAsset->purchase_date);
        $this->assertSame('650.00', $secondImportedAsset->purchase_cost);
        $this->assertDatabaseCount('asset_activities', 0);
        $this->assertDatabaseCount('asset_status_histories', 2);

        $this->actingAs($admin)
            ->get(route('operations.assets'))
            ->assertOk()
            ->assertSeeText('Head Office')
            ->assertSee('value="2025-03-05"', false)
            ->assertSee('value="500.50"', false)
            ->assertSeeText('Good');
    }

    public function test_csv_import_rejects_duplicate_codes_and_assigned_assets_without_partial_import(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create([
            'code' => 'LAPTOP',
            'name' => 'Laptop',
        ]);
        Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'AST-EXISTING',
            'name' => 'Existing laptop',
            'condition' => 'good',
            'status' => 'available',
        ]);
        $file = UploadedFile::fake()->createWithContent('assets.csv', implode("\r\n", [
            'Asset,Asset code,Item,Serial number,Location,Purchase Date,Purchase Cost,Condition,Status',
            'New laptop,AST-NEW,Laptop,SN-NEW,,2025-01-01,200,Good,Available',
            'Existing laptop,AST-EXISTING,Laptop,SN-EXISTING,,2025-01-01,200,Good,Assigned',
        ]));

        $response = $this->followingRedirects()
            ->actingAs($admin)
            ->from(route('operations.assets'))
            ->post(route('admin.assets.import'), ['csv_file' => $file]);

        $response->assertOk()
            ->assertSeeText('Row 3: Assigned assets must be registered as Available first, then assigned through Daily Operations.')
            ->assertSeeText("Row 3: Asset code 'AST-EXISTING' is already used by Existing laptop. Enter a unique asset code.");
        $this->assertDatabaseMissing('assets', ['asset_code' => 'AST-NEW']);
        $this->assertDatabaseCount('assets', 1);
        $this->assertDatabaseCount('asset_activities', 0);
    }

    public function test_csv_import_rejects_invalid_purchase_cost_and_condition(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        Category::query()->create([
            'code' => 'LAPTOP',
            'name' => 'Laptop',
        ]);
        $file = UploadedFile::fake()->createWithContent('assets.csv', implode("\r\n", [
            'Asset,Asset code,Item,Serial number,Location,Purchase Date,Purchase Cost,Condition,Status',
            'Faulty laptop,AST-BAD-DATA,Laptop,SN-BAD-DATA,,not-a-date,-20,Excellent,Available',
        ]));

        $response = $this->followingRedirects()
            ->actingAs($admin)
            ->from(route('operations.assets'))
            ->post(route('admin.assets.import'), ['csv_file' => $file]);

        $response->assertOk()
            ->assertSeeText("Row 2: Invalid Purchase Date 'not-a-date'. Use YYYY-MM-DD format")
            ->assertSeeText("Row 2: Purchase Cost '-20' is invalid. Enter a number greater than 0 with up to 2 decimals (e.g. 1250.00).");
        $this->assertDatabaseMissing('assets', ['asset_code' => 'AST-BAD-DATA']);

        $conditionFile = UploadedFile::fake()->createWithContent('assets-bad-condition.csv', implode("\r\n", [
            'Asset,Asset code,Item,Serial number,Location,Purchase Date,Purchase Cost,Condition,Status',
            'Faulty laptop,AST-BAD-COND,Laptop,SN-BAD-COND,,2025-03-05,200,Excellent,Available',
        ]));
        $this->followingRedirects()
            ->actingAs($admin)
            ->from(route('operations.assets'))
            ->post(route('admin.assets.import'), ['csv_file' => $conditionFile])
            ->assertOk()
            ->assertSeeText("Row 2: Condition 'Excellent' is invalid. Use Good, Fair, Damaged, or Under maintenance.");
        $this->assertDatabaseMissing('assets', ['asset_code' => 'AST-BAD-COND']);
        $this->assertDatabaseCount('asset_activities', 0);
    }

    public function test_csv_import_rejects_an_unknown_location(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        Category::query()->create([
            'code' => 'LAPTOP',
            'name' => 'Laptop',
        ]);
        $file = UploadedFile::fake()->createWithContent('assets.csv', implode("\r\n", [
            'Asset,Asset code,Item,Serial number,Location,Purchase Date,Purchase Cost,Condition,Status',
            'Unknown site laptop,AST-UNKNOWN-LOCATION,Laptop,SN-UNKNOWN,Unknown Site,2025-03-05,500,Good,Available',
        ]));

        $response = $this->followingRedirects()
            ->actingAs($admin)
            ->from(route('operations.assets'))
            ->post(route('admin.assets.import'), ['csv_file' => $file]);

        $response->assertOk()
            ->assertSeeText("Row 2: Location 'Unknown Site' was not found. Add it in Locations first.");
        $this->assertDatabaseMissing('assets', ['asset_code' => 'AST-UNKNOWN-LOCATION']);
        $this->assertDatabaseCount('asset_activities', 0);
    }

    public function test_non_admin_cannot_import_assets_from_csv(): void
    {
        $employee = $this->createUserWithRole(User::ROLE_EMPLOYEE);

        $this->actingAs($employee)
            ->post(route('admin.assets.import'))
            ->assertForbidden();
    }

    public function test_asset_export_downloads_all_rows_with_the_registry_csv_columns(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create([
            'code' => 'LAPTOP',
            'name' => 'Laptop',
        ]);
        $location = Location::query()->create([
            'code' => 'HQ',
            'name' => 'Head Office',
        ]);

        for ($index = 1; $index <= 11; $index++) {
            Asset::query()->create([
                'category_id' => $category->id,
                'location_id' => $index === 1 ? $location->id : null,
                'asset_code' => 'AST-EXPORT-'.$index,
                'name' => $index === 1 ? '=HYPERLINK("https://example.test")' : 'Laptop '.$index,
                'serial_number' => 'SN-EXPORT-'.$index,
                'purchase_date' => '2025-01-02',
                'purchase_cost' => '1200.50',
                'condition' => 'fair',
                'status' => 'available',
            ]);
        }

        $response = $this->actingAs($admin)->get(route('admin.assets.export'));

        $response->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8')
            ->assertHeader('content-disposition', 'attachment; filename=asset-registry.csv');
        $csvLines = explode("\n", substr($response->streamedContent(), 3));
        $csvRows = array_map(static fn (string $line): array => str_getcsv($line), array_filter($csvLines));

        $this->assertSame([
            'Asset',
            'Asset code',
            'Item',
            'Serial number',
            'Location',
            'Purchase Date',
            'Purchase Cost',
            'Condition',
            'Status',
            'Brand',
            'Model',
        ], $csvRows[0]);
        $this->assertCount(12, $csvRows);
        $this->assertSame("'=HYPERLINK(\"https://example.test\")", $csvRows[1][0]);
        $this->assertSame('Head Office', $csvRows[1][4]);
        $this->assertSame('2025-01-02', $csvRows[1][5]);
        $this->assertSame('1200.50', $csvRows[1][6]);
        $this->assertSame('Fair', $csvRows[1][7]);
    }

    public function test_asset_export_applies_dashboard_search_and_status_filters(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create([
            'code' => 'LAPTOP',
            'name' => 'Laptop',
        ]);
        Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'AST-MATCH',
            'name' => 'Filtered laptop',
            'condition' => 'good',
            'status' => 'available',
        ]);
        Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'AST-OTHER',
            'name' => 'Filtered laptop damaged',
            'condition' => 'good',
            'status' => 'available', 'condition' => 'under_maintenance',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.assets.export', [
            'q' => 'AST-MATCH',
            'status' => 'available',
        ]));

        $response->assertOk();
        $csvRows = array_map(
            static fn (string $line): array => str_getcsv($line),
            array_filter(explode("\n", substr($response->streamedContent(), 3))),
        );
        $this->assertCount(2, $csvRows);
        $this->assertSame('AST-MATCH', $csvRows[1][1]);
    }

    private function createUserWithRole(string $slug): User
    {
        $role = Role::query()->create([
            'name' => ucfirst($slug),
            'slug' => $slug,
        ]);

        return User::factory()->create([
            'role_id' => $role->id,
            'is_active' => true,
        ]);
    }
}
