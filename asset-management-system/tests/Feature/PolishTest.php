<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Role;
use App\Models\User;
use App\Support\AssetIcon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Phase 5: sign-in/error pages on the shared design, asset type icons, removed leftovers,
 * and Brand/Model in the asset CSV.
 */
class PolishTest extends TestCase
{
    use RefreshDatabase;

    public function test_sign_in_page_uses_the_shared_design_with_a_theme_switch(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('class="auth-body"', false)
            ->assertSee('data-theme-toggle', false)
            ->assertSee("localStorage.getItem('axora-theme')", false)
            ->assertSee('data-password-toggle', false)
            ->assertDontSee('data-auth-effect-preview', false)
            ->assertDontSeeText('Axora · Asset management')
            ->assertDontSee('YOUR WORKSPACE AWAITS');

        $this->get(route('login', ['effects' => 1]))
            ->assertOk()
            ->assertDontSee('data-auth-effect-preview', false);
    }

    public function test_password_reset_pages_use_the_shared_design(): void
    {
        $this->get(route('password.request'))
            ->assertOk()
            ->assertSee('class="auth-body"', false)
            ->assertDontSeeText('Axora · Asset management')
            ->assertDontSee('CONTROL CENTER');
        $this->get(route('password.reset', ['token' => 'abc', 'email' => 'someone@gmail.com']))
            ->assertOk()
            ->assertSee('class="auth-body"', false)
            ->assertSee('value="someone@gmail.com"', false);
    }

    public function test_error_pages_use_the_shared_design(): void
    {
        $this->get('/this-page-does-not-exist')
            ->assertNotFound()
            ->assertSee('class="auth-body"', false)
            ->assertSeeText('Page not found')
            ->assertSeeText('Go to my dashboard');
    }

    public function test_manager_without_a_department_can_open_manager_dashboard(): void
    {
        $manager = $this->createUserWithRole(User::ROLE_MANAGER);

        $this->actingAs($manager)->get(route('manager.dashboard'))
            ->assertOk()
            ->assertViewIs('manager.dashboard');
    }

    public function test_asset_icon_is_picked_from_the_category(): void
    {
        $this->assertSame('laptop', AssetIcon::forText('LAPTOP Laptop'));
        $this->assertSame('phone', AssetIcon::forText('MOBILE-PHONE Mobile Phone'));
        $this->assertSame('tablet', AssetIcon::forText('Tablets'));
        $this->assertSame('monitor', AssetIcon::forText('Monitors'));
        $this->assertSame('furniture', AssetIcon::forText('Office Chairs'));
        $this->assertSame('assets', AssetIcon::forText('Miscellaneous'));
        $this->assertSame('assets', AssetIcon::for(null));
        $this->assertSame('assets', AssetIcon::forText('Carpet'), 'Only whole words match, so "car" does not match "carpet".');
    }

    public function test_asset_register_shows_the_type_icon(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create(['code' => 'TABLET', 'name' => 'Tablet']);
        Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'AST-ICON-1',
            'name' => 'Icon tablet',
            'status' => 'available',
            'condition' => 'good',
        ]);

        $this->actingAs($admin)->get(route('operations.assets'))
            ->assertOk()
            ->assertSee('<span class="ui-asset-icon" title="Tablet">', false);
    }

    public function test_unused_templates_are_gone(): void
    {
        $this->assertFileDoesNotExist(resource_path('views/welcome.blade.php'));
        $this->assertFileDoesNotExist(resource_path('views/components/theme-toggle.blade.php'));
        $this->assertFileDoesNotExist(resource_path('css/foundation/glass.css'));
        $this->assertFileDoesNotExist(public_path('css/general-user.css'));
    }

    public function test_csv_import_accepts_optional_brand_and_model_columns(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop']);
        Brand::query()->create(['name' => 'Lenovo', 'normalized_name' => 'lenovo']);
        $file = UploadedFile::fake()->createWithContent('assets.csv', implode("\r\n", [
            'Asset,Asset code,Item,Serial number,Location,Purchase Date,Purchase Cost,Condition,Status,Brand,Model',
            'Work laptop,AST-BM-1,Laptop,,,,,Good,Available,Lenovo,ThinkPad E14',
            'Spare laptop,AST-BM-2,Laptop,,,,,Good,Available,,',
        ]));

        $this->actingAs($admin)->post(route('admin.assets.import'), ['csv_file' => $file])
            ->assertSessionHas('status', 'Imported 2 assets.');

        $this->assertSame(['brand' => 'Lenovo', 'model' => 'ThinkPad E14'], Asset::query()->where('asset_code', 'AST-BM-1')->firstOrFail()->only('brand', 'model'));
        $this->assertSame(['brand' => null, 'model' => null], Asset::query()->where('asset_code', 'AST-BM-2')->firstOrFail()->only('brand', 'model'));
    }

    public function test_csv_import_rejects_unknown_columns(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop']);
        $file = UploadedFile::fake()->createWithContent('assets.csv', implode("\r\n", [
            'Asset,Asset code,Item,Serial number,Location,Purchase Date,Purchase Cost,Condition,Status,Colour',
            'Work laptop,AST-BM-3,Laptop,,,,,Good,Available,Black',
        ]));

        $this->actingAs($admin)->post(route('admin.assets.import'), ['csv_file' => $file])
            ->assertSessionHasErrorsIn('import', 'csv_file');

        $this->assertDatabaseMissing('assets', ['asset_code' => 'AST-BM-3']);
    }

    public function test_csv_export_includes_brand_and_model(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop']);
        Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'AST-BM-4',
            'name' => 'Export laptop',
            'brand' => 'Dell',
            'model' => 'Latitude 5440',
            'status' => 'available',
            'condition' => 'good',
        ]);

        $csv = $this->actingAs($admin)->get(route('admin.assets.export'))->streamedContent();
        $rows = array_map(static fn (string $line): array => str_getcsv($line), array_filter(explode("\n", substr($csv, 3))));

        $this->assertSame(['Brand', 'Model'], array_slice($rows[0], -2));
        $this->assertSame(['Dell', 'Latitude 5440'], array_slice($rows[1], -2));
    }

    private function createUserWithRole(string $slug): User
    {
        $role = Role::query()->firstOrCreate(['slug' => $slug], ['name' => ucfirst(str_replace('_', ' ', $slug))]);

        return User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
    }
}
