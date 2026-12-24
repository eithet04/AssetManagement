<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManagerDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_lands_on_an_overview_of_waiting_work(): void
    {
        $manager = $this->createUserWithRole(User::ROLE_MANAGER);

        $response = $this->actingAs($manager)->get(route('manager.dashboard'));

        $response->assertOk();
        $response->assertViewIs('manager.dashboard');
        $response->assertSeeText('Pending requests');
        $response->assertDontSeeText('Pending disposals');
        $response->assertSeeText('Status & condition');
        $response->assertSeeText('Recent activities');
        $response->assertDontSee(route('operations.assignments').'#assign-asset', false);
        $response->assertDontSeeText('Admin view');
    }

    public function test_a_manager_can_open_the_manager_dashboard(): void
    {
        $manager = $this->createUserWithRole(User::ROLE_MANAGER);

        $this->actingAs($manager)->get(route('manager.dashboard'))
            ->assertOk()
            ->assertViewIs('manager.dashboard');
    }

    public function test_finance_officer_cannot_open_the_manager_dashboard(): void
    {
        $this->actingAs($this->createUserWithRole(User::ROLE_FINANCE_OFFICER))
            ->get(route('manager.dashboard'))->assertForbidden();
    }

    public function test_manager_is_forbidden_from_the_admin_dashboard(): void
    {
        $manager = $this->createUserWithRole(User::ROLE_MANAGER);

        $response = $this->actingAs($manager)->get(route('admin.dashboard'));

        $response->assertForbidden();
    }

    private function createUserWithRole(string $slug): User
    {
        $role = Role::query()->firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);

        return User::factory()->create(['role_id' => $role->id]);
    }
}
