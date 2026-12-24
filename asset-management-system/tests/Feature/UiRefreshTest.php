<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Category;
use App\Models\CompanySetting;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Support\ActivityText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 6: page names that match the menu, readable activity text and the settings form.
 */
class UiRefreshTest extends TestCase
{
    use RefreshDatabase;

    public function test_page_titles_match_the_menu_labels(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);

        foreach ([
            'operations.assets' => 'Asset register',
            'operations.assignments' => 'Asset operations',
            'operations.purchases' => 'Purchases',
            'operations.reports' => 'Reports',
            'admin.users' => 'Employees',
        ] as $route => $title) {
            $this->actingAs($admin)->get(route($route))
                ->assertOk()
                ->assertSee('<h1 class="ui-page-title">'.$title.'</h1>', false)
                ->assertSee('<title>'.$title.' · Axora</title>', false);
        }
    }

    public function test_activity_text_hides_ids_and_raw_codes(): void
    {
        $this->assertSame('Assigned AST-1 to Employee.', ActivityText::description('Assigned AST-1 to Employee .'));
        $this->assertSame('AST-1 was returned.', ActivityText::description('Returned AST-1; next status: under_maintenance.'));
        $this->assertSame('AST-1016 was returned.', ActivityText::description('Returned AST-1016; next status: available.'));
        $this->assertSame('AST-1146 was disposed of.', ActivityText::description("Disposed AST-1146: Can't use it."));
        $this->assertSame('Asset was disposed of.', ActivityText::description('Disposed asset: Broken.'));
        $this->assertSame(
            ['Previous status: Available', 'Status: Available', 'Condition: Under maintenance'],
            ActivityText::details(['employee_id' => 3, 'previous_status' => 'available', 'status' => 'available', 'condition' => 'under_maintenance', 'note' => null]),
        );
    }

    public function test_settings_show_a_currency_list_and_the_real_timezone(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);

        $this->actingAs($admin)->get(route('admin.settings'))
            ->assertOk()
            ->assertSee('MMK · Myanmar kyat')
            ->assertSee(config('app.timezone'))
            ->assertDontSee('name="timezone"', false);

        $this->actingAs($admin)->put(route('admin.settings.update'), [
            'company_name' => 'Axora Ltd',
            'currency' => 'MMK',
        ])->assertRedirect(route('admin.settings'));

        $this->assertSame('MMK', CompanySetting::query()->value('currency'));
    }

    public function test_asset_filters_keep_extra_choices_folded_until_used(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);

        $this->actingAs($admin)->get(route('operations.assets'))
            ->assertOk()
            ->assertSee('data-filters', false)
            ->assertSee('data-filters-more hidden', false)
            ->assertSee('More filters')
            ->assertDontSee('>Clear</a>', false);

        $this->actingAs($admin)->get(route('operations.assets', ['condition' => 'damaged']))
            ->assertOk()
            ->assertDontSee('data-filters-more hidden', false)
            ->assertSee('<span class="ui-count">1</span>', false)
            ->assertSee('>Clear</a>', false);
    }

    public function test_status_page_can_be_searched_and_filtered(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $category = Category::query()->create(['name' => 'Laptop', 'code' => 'LAP', 'is_active' => true]);
        foreach ([['AST-1', 'Office laptop', 'good'], ['AST-2', 'Spare laptop', 'under_maintenance']] as [$code, $name, $condition]) {
            Asset::query()->create(['asset_code' => $code, 'name' => $name, 'category_id' => $category->id, 'status' => 'available', 'condition' => $condition]);
        }

        $this->actingAs($admin)->get(route('operations.status', ['condition' => 'under_maintenance']))
            ->assertOk()->assertSee('Spare laptop')->assertDontSee('Office laptop');
        $this->actingAs($admin)->get(route('operations.status', ['q' => 'office']))
            ->assertOk()->assertSee('Office laptop')->assertDontSee('Spare laptop');
    }

    public function test_empty_lists_offer_their_main_action(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);

        $controller = $this->createUserWithRole(User::ROLE_ASSET_CONTROLLER);
        foreach (['verification' => 'record-check', 'disposals' => 'record-disposal'] as $section => $dialog) {
            $user = match ($section) {
                'disposals', 'verification' => $controller, default => $admin
            };
            $html = $this->actingAs($user)->get(route('operations.'.$section))->assertOk()->getContent();
            $this->assertSame(2, substr_count($html, 'data-dialog-open="'.$dialog.'"'), "The empty {$section} list should repeat its main button.");
        }
        // Transfers tab button and empty-list action button.
        $html = $this->actingAs($admin)->get(route('operations.assignments'))->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'data-dialog-open="transfer-asset"'));
    }

    public function test_employee_request_and_return_forms_open_in_dialogs(): void
    {
        $employee = $this->createUserWithRole(User::ROLE_EMPLOYEE);

        $this->actingAs($employee)->get(route('employee.requests'))
            ->assertOk()
            ->assertSee('<dialog class="ui-dialog', false)
            ->assertSee('id="new-request"', false)
            ->assertSee('data-dialog-open="new-request"', false);

        $this->actingAs($employee)->followingRedirects()
            ->from(route('employee.requests'))
            ->post(route('employee.requests.store'), ['_dialog' => 'new-request', 'requested_asset' => '', 'business_reason' => 'short'])
            ->assertOk()
            ->assertSee('data-open-on-load', false);
    }

    public function test_every_role_has_a_profile_page_and_a_user_menu(): void
    {
        foreach (User::ROLES as $role) {
            $user = $this->createUserWithRole($role);

            $page = $this->actingAs($user)->get(route('account'))->assertOk()
                ->assertSee('<title>My profile · Axora</title>', false)
                ->assertSee('data-user-menu', false)
                ->assertSee('Sign out')
                ->assertDontSee('app-sidebar-foot', false);

            in_array($role, [User::ROLE_IT_TECHNICIAN, User::ROLE_MANAGEMENT_VIEWER, User::ROLE_ASSET_CONTROLLER], true)
                ? $page->assertSee('Save profile')
                : $page->assertDontSee('Save profile')->assertSeeText('Personal information');
        }
    }

    public function test_read_only_profile_shows_the_users_account_details(): void
    {
        $user = $this->createUserWithRole(User::ROLE_EMPLOYEE);
        $department = Department::query()->create(['code' => 'OPS', 'name' => 'Operations']);
        Employee::createForUser($user)->update(['department_id' => $department->id]);

        $this->actingAs($user)->get(route('account'))
            ->assertOk()
            ->assertSeeText('Personal information')
            ->assertSeeText('Department')
            ->assertSeeText('Operations');
    }

    public function test_the_bell_shows_unread_notifications(): void
    {
        $finance = $this->createUserWithRole(User::ROLE_FINANCE_OFFICER);
        $finance->notifications()->create(['id' => (string) str()->uuid(), 'type' => 'test', 'data' => ['message' => 'Hello']]);

        $this->actingAs($finance)->get(route('operations.purchases'))
            ->assertOk()
            ->assertSee('aria-label="Notifications, 1 unread"', false)
            ->assertSee('<span class="app-bell-dot" aria-hidden="true">1</span>', false);
    }

    public function test_category_names_that_differ_only_by_capitals_are_refused(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        Category::query()->create(['name' => 'Mobile Phone', 'code' => 'MOB', 'is_active' => true]);

        $this->actingAs($admin)->from(route('admin.categories'))
            ->post(route('admin.categories.store'), ['name' => 'mobile phone'])
            ->assertSessionHasErrors(['name' => 'An item with this name already exists.']);

        $this->assertSame(1, Category::query()->count());
    }

    private function createUserWithRole(string $slug): User
    {
        $role = Role::query()->firstOrCreate(['slug' => $slug], ['name' => ucfirst(str_replace('_', ' ', $slug))]);

        return User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
    }
}
