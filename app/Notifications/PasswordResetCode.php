<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The reset code, emailed to the account holder.
 *
 * Queued, because a slow mail server must not make the endpoint slow enough to
 * time whether an account exists - the response has to look identical either way.
 */
final class PasswordResetCode extends Notification
{
    use Queueable;

    public function __construct(private readonly string $code) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $minutes = (int) config('quiz.password_reset.expires_minutes');

        return (new MailMessage)
            ->subject('Your password reset code')
            ->greeting('Password reset')
            ->line('Use this code to set a new password:')
            ->line("**{$this->code}**")
            ->line("The code expires in {$minutes} minutes.")
            ->line('If you did not ask for this, ignore this email - your password has not changed.');
    }
}
