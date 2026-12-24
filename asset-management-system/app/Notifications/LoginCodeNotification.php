<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The 6-digit sign-in code, sent by email. Sent straight away (not
 * queued) so a sending problem shows up on the sign-in page.
 */
class LoginCodeNotification extends Notification
{
    public function __construct(
        public readonly string $code,
        public readonly int $minutesValid,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Your Axora sign-in code: {$this->code}")
            ->greeting('Hello '.($notifiable->name ?? '').',')
            ->line("Your sign-in code is **{$this->code}**.")
            ->line("It works once and expires in {$this->minutesValid} minutes.")
            ->line('If you did not just try to sign in, someone may know your password. Change it, and tell your administrator.');
    }
}
