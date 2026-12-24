<?php

namespace Tests\Feature;

use App\Actions\Auth\SendLoginCode;
use App\Models\Role;
use App\Models\User;
use App\Notifications\LoginCodeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Phase 9: two-factor sign-in. After the password, a 6-digit code goes to the
 * Gmail address.
 */
class TwoFactorLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.two_factor.enabled' => true]);
    }

    public function test_gmail_sign_in_sends_a_code_by_email_and_signs_in_only_after_the_code(): void
    {
        Notification::fake();
        $user = $this->employee();

        $this->signIn('worker@gmail.com')->assertRedirect(route('login.verify'));
        $this->assertGuest();

        $code = $this->sentCode($user);
        $this->get(route('login.verify'))->assertOk()->assertSeeText('Check your email')->assertSeeText('wo•••');

        $this->post(route('login.verify.store'), ['code' => $code])->assertRedirect(route('employee.dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->assertNull(session(SendLoginCode::SESSION_KEY));
    }

    public function test_code_field_and_server_accept_exactly_six_digits(): void
    {
        Notification::fake();
        $this->employee();
        $this->signIn('worker@gmail.com');
        $this->get(route('login.verify'))->assertOk()
            ->assertSee('inputmode="numeric"', false)
            ->assertSee('maxlength="6"', false)
            ->assertSee('pattern="[0-9]{6}"', false)
            ->assertSee('data-six-digit-code', false);
        foreach (['12345', '1234567', '12ab34', '123 456'] as $code) {
            $this->post(route('login.verify.store'), ['code' => $code])->assertSessionHasErrors('code');
        }
        $this->assertGuest();
    }

    public function test_a_wrong_code_counts_down_and_five_wrong_codes_start_over(): void
    {
        Notification::fake();
        $this->employee();
        $this->signIn('worker@gmail.com');

        $this->from(route('login.verify'))->post(route('login.verify.store'), ['code' => '000000'])
            ->assertRedirect(route('login.verify'))
            ->assertSessionHasErrors(['code' => 'That code is not right. You have 4 tries left.']);
        foreach (range(1, 3) as $ignored) {
            $this->post(route('login.verify.store'), ['code' => '000000']);
        }
        $this->post(route('login.verify.store'), ['code' => '000000'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('identifier');

        $this->assertGuest();
        $this->get(route('login.verify'))->assertRedirect(route('login'));
    }

    public function test_an_expired_code_is_refused(): void
    {
        Notification::fake();
        $user = $this->employee();
        $this->signIn('worker@gmail.com');
        $code = $this->sentCode($user);

        $this->travel(11)->minutes();

        $this->post(route('login.verify.store'), ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_a_new_code_can_be_sent_after_a_minute_and_replaces_the_old_one(): void
    {
        Notification::fake();
        $user = $this->employee();
        $this->signIn('worker@gmail.com');
        $oldCode = $this->sentCode($user);

        $this->post(route('login.verify.resend'))->assertSessionHasErrors('code');
        Notification::assertSentToTimes($user, LoginCodeNotification::class, 1);

        $this->travel(61)->seconds();
        $this->post(route('login.verify.resend'))->assertRedirect(route('login.verify'));
        Notification::assertSentToTimes($user, LoginCodeNotification::class, 2);

        $newCode = $this->sentCode($user, last: true);
        if ($newCode !== $oldCode) {
            $this->post(route('login.verify.store'), ['code' => $oldCode])->assertSessionHasErrors('code');
        }
        $this->post(route('login.verify.store'), ['code' => $newCode])->assertRedirect(route('employee.dashboard'));
    }

    public function test_an_account_deactivated_between_the_two_steps_cannot_finish_signing_in(): void
    {
        Notification::fake();
        $user = $this->employee();
        $this->signIn('worker@gmail.com');
        $code = $this->sentCode($user);
        $user->update(['is_active' => false]);

        $this->post(route('login.verify.store'), ['code' => $code])->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_the_code_page_needs_a_password_first_and_remember_me_is_kept(): void
    {
        Notification::fake();
        $this->get(route('login.verify'))->assertRedirect(route('login'));

        $user = $this->employee();
        $this->post(route('login.store'), ['identifier' => 'worker@gmail.com', 'password' => 'Secure-password1!', 'remember' => '1']);
        $this->post(route('login.verify.store'), ['code' => $this->sentCode($user)]);

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->remember_token);
    }

    public function test_switching_two_factor_off_signs_in_after_the_password(): void
    {
        config(['auth.two_factor.enabled' => false]);
        $user = $this->employee();

        $this->signIn('worker@gmail.com')->assertRedirect(route('employee.dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    private function employee(): User
    {
        $role = Role::query()->firstOrCreate(['slug' => User::ROLE_EMPLOYEE], ['name' => 'Employee']);

        return User::factory()->create([
            'role_id' => $role->id,
            'email' => 'worker@gmail.com',
            'phone' => '+959761234567',
            'password' => 'Secure-password1!',
            'is_active' => true,
        ]);
    }

    private function signIn(string $identifier): TestResponse
    {
        return $this->post(route('login.store'), ['identifier' => $identifier, 'password' => 'Secure-password1!']);
    }

    /**
     * The code inside the LoginCodeNotification sent to the user (the first one, or the last one).
     */
    private function sentCode(User $user, bool $last = false): string
    {
        $sent = Notification::sent($user, LoginCodeNotification::class);
        $this->assertNotEmpty($sent, 'No email sign-in code was sent.');

        return ($last ? $sent->last() : $sent->first())->code;
    }
}
