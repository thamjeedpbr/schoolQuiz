<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Student;
use App\Models\SupportTicket;
use App\Notifications\Concerns\StudentNotification;
use Illuminate\Notifications\Notification;

/**
 * The help desk answered, resolved or closed a child's report. Carries the
 * ticket id so the app can open the conversation straight from the inbox.
 */
final class SupportTicketUpdated extends Notification
{
    use StudentNotification;

    public const REPLIED = 'replied';

    public const RESOLVED = 'resolved';

    public const CLOSED = 'closed';

    public function __construct(
        private readonly SupportTicket $ticket,
        private readonly string $event,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        /** @var Student $student */
        $student = $this->ticket->student;

        return [
            ...$this->payload(
                $student,
                'support_'.$this->event,
                $this->eachLocale(fn (string $locale): string => match ([$this->event, $locale]) {
                    [self::REPLIED, 'ml'] => 'ഹെൽപ് ഡെസ്കിൽ നിന്ന് മറുപടി',
                    [self::RESOLVED, 'ml'] => 'നിങ്ങളുടെ പരാതി പരിഹരിച്ചു',
                    [self::CLOSED, 'ml'] => 'സംഭാഷണം അവസാനിപ്പിച്ചു',
                    [self::REPLIED, $locale] => 'The help desk replied',
                    [self::RESOLVED, $locale] => 'Your report was resolved',
                    default => 'Conversation closed',
                }),
                $this->eachLocale(fn (string $locale): string => match ([$this->event, $locale]) {
                    [self::REPLIED, 'ml'] => "{$student->name}-ന്റെ സന്ദേശത്തിനുള്ള മറുപടി കാണാൻ ടാപ്പ് ചെയ്യുക.",
                    [self::REPLIED, $locale] => "Tap to read the reply to {$student->name}'s message.",
                    [$this->event, 'ml'] => "{$student->name} അയച്ച പരാതിയുടെ നില മാറി. കാണാൻ ടാപ്പ് ചെയ്യുക.",
                    default => "{$student->name}'s report has been updated. Tap to see it.",
                }),
            ),
            'support_ticket_id' => $this->ticket->id,
            'destination_id' => $this->ticket->id,
        ];
    }
}
