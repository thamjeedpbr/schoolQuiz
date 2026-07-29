<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Student;
use App\Notifications\Concerns\StudentNotification;
use Illuminate\Notifications\Notification;

final class LevelledUp extends Notification
{
    use StudentNotification;

    public function __construct(
        private readonly Student $student,
        private readonly int $level,
        private readonly ?string $title,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            ...$this->payload(
                $this->student,
                'level_up',
                $this->eachLocale(fn (string $locale): string => match ($locale) {
                    'ml' => "ലെവൽ {$this->level}!",
                    default => "Level {$this->level}!",
                }),
                $this->eachLocale(fn (string $locale): string => match ($locale) {
                    'ml' => "{$this->student->name} ലെവൽ {$this->level} എത്തി.",
                    default => "{$this->student->name} reached level {$this->level}.",
                }),
            ),
            'level' => $this->level,
            'level_title' => $this->title,
        ];
    }
}
