<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Badge;
use App\Models\Student;
use App\Notifications\Concerns\StudentNotification;
use Illuminate\Notifications\Notification;

final class BadgeEarned extends Notification
{
    use StudentNotification;

    public function __construct(
        private readonly Student $student,
        private readonly Badge $badge,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            ...$this->payload(
                $this->student,
                'badge_earned',
                $this->eachLocale(fn (string $locale): string => match ($locale) {
                    'ml' => 'പുതിയ ബാഡ്ജ്!',
                    default => 'New badge!',
                }),
                $this->eachLocale(fn (string $locale): string => match ($locale) {
                    'ml' => "{$this->student->name} '{$this->badge->translate('name', 'ml')}' നേടി.",
                    default => "{$this->student->name} earned '{$this->badge->translate('name', 'en')}'.",
                }),
                $this->badge->icon,
            ),
            'badge_id' => $this->badge->id,
            'badge_code' => $this->badge->code,
        ];
    }
}
