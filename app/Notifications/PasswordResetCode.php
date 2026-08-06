<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The reset link, emailed to the account holder.
 *
 * The link carries the same six-digit code the WhatsApp path sends, as a query
 * parameter that prefills the reset screen. It is deliberately NOT Laravel's
 * stock broker token: the Flutter app posts `email` + `code` to
 * /auth/reset-password and ships on its own release cycle, so the code has to
 * stay typeable by hand. Clicking is the convenience, not the mechanism.
 *
 * Queued, because a slow mail server must not make the endpoint slow enough to
 * time whether an account exists.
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
            ->subject('Reset your SchoolQuiz password')
            ->greeting('Password reset')
            ->line('Tap the button to set a new password.')
            ->action('Set a new password', $this->link($notifiable))
            ->line("The link expires in {$minutes} minutes.")
            ->line("If the button does not work, enter this code on the reset screen: **{$this->code}**")
            ->line('If you did not ask for this, ignore this email - your password has not changed.');
    }

    private function link(object $notifiable): string
    {
        $login = is_string($notifiable->email ?? null) ? $notifiable->email : '';

        return (string) config('quiz.password_reset.link_base')
            .'?login='.urlencode($login)
            .'&code='.urlencode($this->code);
    }
}
