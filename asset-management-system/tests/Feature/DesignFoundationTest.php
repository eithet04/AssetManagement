<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phase 3: the shared layout, the per-role sidebar and the shared components.
 */
class DesignFoundationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function roles(): array
    {
        return collect(User::ROLES)->mapWithKeys(fn (string $role): array => [$role => [$role]])->all();
    }

    #[DataProvider('roles')]
    public function test_every_sidebar_link_opens_for_its_role(string $role): void
    {
        $user = $this->createUserWithRole($role);
        $links = Navigation::linksFor($role);
        $this->assertNotEmpty($links, "The {$role} role has no menu.");

        foreach ($links as $item) {
            $this->actingAs($user)
                ->get(route($item['route'], $item['params'] ?? []))
                ->assertOk();
        }
    }

    #[DataProvider('roles')]
    public function test_the_home_page_uses_the_shared_layout_with_one_active_menu_item(string $role): void
    {
        $user = $this->createUserWithRole($role);

        $html = $this->actingAs($user)->get(route($user->dashboardRoute()))
            ->assertOk()
            ->assertSee('class="app-sidebar"', false)
            ->assertSee('class="app-topbar"', false)
            ->assertSee('data-confirm-dialog', false)
            ->getContent();

        $this->assertSame(1, substr_count($html, 'aria-current="page"'), "The {$role} home page should highlight exactly one menu item.");
    }

    public function test_the_sidebar_is_the_same_on_every_page_for_a_role(): void
    {
        $assetController = $this->createUserWithRole(User::ROLE_ASSET_CONTROLLER);
        $menus = [];

        foreach (['asset-controller.dashboard', 'operations.assets', 'operations.assignments', 'operations.reports'] as $route) {
            $html = $this->actingAs($assetController)->get(route($route))->assertOk()->getContent();
            preg_match('/<nav class="app-nav".*?<\/nav>/s', $html, $match);
            $withoutHighlight = preg_replace('/(is-active|has-active|aria-current="page"| open(?=>))/', '', $match[0]);
            $menus[$route] = preg_replace(['/\s+/', '/\s+"/'], [' ', '"'], $withoutHighlight);
        }

        $this->assertCount(1, array_unique($menus));
    }

    public function test_only_the_menu_group_holding_the_current_page_starts_open(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);

        $this->actingAs($admin)->get(route('operations.assets'))
            ->assertOk()
            ->assertSee('data-nav-group="assets" open>', false)
            ->assertSee('data-nav-group="daily-operations">', false)
            ->assertSee('data-nav-group="administration">', false)
            ->assertSeeInOrder(['app-breadcrumb', 'Assets', 'Asset register'], false);

        $html = $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString('" open>', $html, 'No group should be open on a top-level page.');
    }

    public function test_every_role_menu_is_compact(): void
    {
        foreach (User::ROLES as $role) {
            $this->assertLessThanOrEqual(9, count(Navigation::menuFor($role)), "The {$role} menu has too many top-level rows.");
        }
    }

    public function test_the_logo_and_favicon_are_shown(): void
    {
        $finance = $this->createUserWithRole(User::ROLE_FINANCE_OFFICER);

        $this->actingAs($finance)->get(route('operations.purchases'))
            ->assertOk()
            ->assertSee('class="app-logo"', false)
            ->assertSee('favicon.svg', false);

        $this->assertFileExists(public_path('favicon.svg'));
    }

    public function test_unread_notifications_show_as_a_sidebar_badge(): void
    {
        $finance = $this->createUserWithRole(User::ROLE_FINANCE_OFFICER);
        $finance->notifications()->create([
            'id' => (string) str()->uuid(),
            'type' => 'test',
            'data' => ['message' => 'Hello'],
        ]);

        $this->actingAs($finance)->get(route('operations.purchases'))
            ->assertOk()
            ->assertSee('<span class="app-nav-badge" aria-label="1 new">1</span>', false);
    }

    public function test_badge_picks_its_colour_and_text_from_a_status(): void
    {
        $this->assertStringContainsString('ui-tone-warning', Blade::render('<x-badge status="under_maintenance" />'));
        $this->assertStringContainsString('Under maintenance', Blade::render('<x-badge status="under_maintenance" />'));
        $this->assertStringContainsString('ui-tone-success', Blade::render('<x-badge status="available" />'));
        $this->assertStringContainsString('ui-tone-danger', Blade::render('<x-badge tone="danger">Overdue</x-badge>'));
    }

    public function test_form_field_shows_its_validation_error(): void
    {
        $errors = new ViewErrorBag;
        $errors->put('default', new MessageBag(['serial_number' => ['The serial number has already been taken.']]));
        view()->share('errors', $errors);

        $html = Blade::render('<x-form.field name="serial_number" label="Serial number" required />');

        $this->assertStringContainsString('aria-invalid="true"', $html);
        $this->assertStringContainsString('The serial number has already been taken.', $html);
        $this->assertStringContainsString('<label class="ui-label" for="field-serial-number">', $html);
    }

    private function createUserWithRole(string $slug): User
    {
        $role = Role::query()->firstOrCreate(['slug' => $slug], ['name' => ucfirst(str_replace('_', ' ', $slug))]);
        $user = User::factory()->create(['role_id' => $role->id, 'is_active' => true]);

        if (in_array($slug, [User::ROLE_MANAGER, User::ROLE_EMPLOYEE], true)) {
            $department = Department::query()->firstOrCreate(['code' => 'IT'], ['name' => 'IT']);
            Employee::query()->create([
                'user_id' => $user->id,
                'department_id' => $department->id,
                'employee_code' => 'EMP-'.$user->id,
                'first_name' => 'Test',
                'last_name' => 'Person',
                'email' => $user->email,
            ]);
        }

        return $user->fresh();
    }
}
