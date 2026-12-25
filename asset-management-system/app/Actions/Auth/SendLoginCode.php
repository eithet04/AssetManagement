<?php

namespace App\Actions\Auth;

use App\Models\User;
use App\Notifications\LoginCodeNotification;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Starts (or restarts) the second sign-in step: makes a new 6-digit code,
 * keeps only its hash in the session, and sends the code by email.
 *
 * The person is NOT signed in until TwoFactorController::verify accepts the code.
 */
class SendLoginCode
{
    public const SESSION_KEY = 'login.two_factor';

    public function handle(Session $session, User $user, bool $remember): void
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $minutesValid = (int) config('auth.two_factor.code_lifetime_minutes');
        $notification = new LoginCodeNotification($code, $minutesValid);

        try {
            $user->notify($notification);
        } catch (TransportExceptionInterface) {
            Mail::purge();
            $user->notify($notification);
        }

        $session->put(self::SESSION_KEY, [
            'user_id' => $user->id,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes($minutesValid)->getTimestamp(),
            'sent_at' => now()->getTimestamp(),
            'attempts' => 0,
            'remember' => $remember,
        ]);
    }

    /**
     * Where the code went, partly hidden: "em•••••@gmail.com".
     */
    public static function maskedDestination(User $user): string
    {
        [$name, $domain] = array_pad(explode('@', (string) $user->email, 2), 2, '');

        return Str::substr($name, 0, 2).str_repeat('•', min(max(Str::length($name) - 2, 3), 5)).'@'.$domain;
    }
}
