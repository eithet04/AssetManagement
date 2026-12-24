<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 7: the glass look and smooth motion are on for every signed-in page.
 */
class GlassLookTest extends TestCase
{
    use RefreshDatabase;

    public function test_signed_in_pages_use_the_glass_look(): void
    {
        $role = Role::query()->firstOrCreate(['slug' => User::ROLE_ADMIN], ['name' => 'Administrator']);
        $admin = User::factory()->create(['role_id' => $role->id, 'is_active' => true]);

        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('<html lang="en" data-look="enterprise" data-motion="smooth"', false)
            ->assertDontSee('data-preview-switch', false)
            ->assertDontSee('data-sidebar=', false);
    }
}
