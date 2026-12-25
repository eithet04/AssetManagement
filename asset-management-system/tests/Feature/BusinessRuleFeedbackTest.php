<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Category;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 1 UI fixes: errors shown on the form, friendly error pages, timezone,
 * status table layout, Deactivate button and login page links.
 */
class BusinessRuleFeedbackTest extends TestCase
{
    use RefreshDatabase;

    public function test_business_rule_errors_return_to_the_form_with_a_message_and_the_typed_input(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $employeeUser = $this->createUserWithRole(User::ROLE_EMPLOYEE);
        $employee = Employee::query()->create([
            'user_id' => $employeeUser->id,
            'employee_code' => 'EMP-RULE',
            'first_name' => 'Rule',
            'last_name' => 'Tester',
            'email' => $employeeUser->email,
        ]);
        $category = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop']);
        $damagedAsset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'AST-DAMAGED',
            'name' => 'Broken laptop',
            'status' => 'available', 'condition' => 'under_maintenance',
        ]);

        $this->actingAs($admin)
            ->from(route('operations.assignments'))
            ->post(route('operations.assignments.store'), [
                'asset_id' => $damagedAsset->id,
                'employee_id' => $employee->id,
                'assigned_at' => now()->format('Y-m-d\TH:i'),
                'remarks' => 'Keep this remark',
            ])
            ->assertRedirect(route('operations.assignments'))
            ->assertSessionHas('error')
            ->assertSessionHasInput('remarks', 'Keep this remark');

        $this->assertSame('under_maintenance', $damagedAsset->fresh()->condition);

        $this->actingAs($admin)
            ->withSession(['error' => 'Only available assets can be assigned.'])
            ->get(route('operations.assignments'))
            ->assertOk()
            ->assertSeeText('Only available assets can be assigned.');
    }

    public function test_missing_pages_show_a_friendly_error_page(): void
    {
        $this->get('/this-page-does-not-exist')
            ->assertNotFound()
            ->assertSeeText('Page not found')
            ->assertSeeText('Go to my dashboard');
    }

    public function test_forbidden_pages_show_a_friendly_error_page(): void
    {
        $employee = $this->createUserWithRole(User::ROLE_EMPLOYEE);

        $this->actingAs($employee)->get(route('admin.dashboard'))
            ->assertForbidden()
            ->assertSeeText('access to this page');
    }

    public function test_the_app_uses_the_myanmar_timezone(): void
    {
        $this->assertSame('Asia/Yangon', config('app.timezone'));
    }

    public function test_status_changes_happen_in_a_dialog_per_asset(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create(['code' => 'PHONE', 'name' => 'Phone']);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'AST-STATUS',
            'name' => 'Status phone',
            'status' => 'available',
        ]);

        $this->actingAs($admin)->get(route('operations.status'))
            ->assertOk()
            ->assertSee('data-dialog-open="status-'.$asset->id.'"', false)
            ->assertSee('id="status-'.$asset->id.'"', false)
            ->assertSee('action="'.route('operations.status.update', ['asset' => $asset, 'list' => ['page' => 1]]).'"', false)
            ->assertDontSee('id="field-status-'.$asset->id.'-status"', false)
            ->assertSee('id="field-status-'.$asset->id.'-condition"', false);
    }

    public function test_deactivate_is_hidden_on_your_own_row_and_on_inactive_users(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $activeUser = $this->createUserWithRole(User::ROLE_EMPLOYEE);
        $inactiveUser = $this->createUserWithRole(User::ROLE_EMPLOYEE);
        $inactiveUser->update(['is_active' => false]);

        $response = $this->actingAs($admin)->get(route('admin.users'))
            ->assertOk()
            ->assertSee('Deactivate '.$activeUser->name.'?', false)
            ->assertDontSeeText('Delete');

        $this->assertSame(1, substr_count($response->getContent(), 'aria-label="Deactivate employee"'));
    }

    public function test_support_inbox_is_permanently_removed_from_public_and_admin_pages(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('href="'.route('about').'"', false)
            ->assertDontSeeText('Contact support')
            ->assertDontSeeText('Support inbox')
            ->assertDontSeeText('Privacy Policy')
            ->assertDontSeeText('Terms of Service');

        $this->get(route('about'))
            ->assertOk()
            ->assertSeeText('A clearer view of your company assets.')
            ->assertDontSeeText('Contact support')
            ->assertDontSeeText('Support inbox');

        $this->get('/support')->assertNotFound();

        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertDontSeeText('Support inbox');
    }

    private function createUserWithRole(string $slug): User
    {
        $role = Role::query()->firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);

        return User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
    }
}
