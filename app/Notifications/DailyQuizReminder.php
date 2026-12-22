<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\PushDestination;
use App\Models\Student;
use App\Support\AppSettings;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

/**
 * "Today's Daily Quiz is waiting for Anu, Rahul."
 *
 * One per family, naming every child who has not finished, rather than a push
 * each. Sent in bulk by SendDailyQuizReminders, which writes the inbox rows
 * itself - this class is their shape, and the `type` they are filed under.
 */
final class DailyQuizReminder extends Notification
{
    /** Where the children's names go in the wording an administrator edits. */
    public const NAMES = '{names}';

    /** @param  Collection<int, Student>  $students */
    public function __construct(private readonly Collection $students) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return self::payload($this->students);
    }

    /**
     * @param  Collection<int, Student>  $students
     * @return array<string, mixed>
     */
    public static function payload(Collection $students): array
    {
        $names = $students->pluck('name')->implode(', ');
        $only = $students->count() === 1 ? $students->first() : null;
        $fill = fn (string $text): string => str_replace(self::NAMES, $names, $text);

        return [
            'type' => 'daily_quiz_reminder',
            'student_id' => $only?->id,
            'student_name' => $only?->name,
            'title' => array_map($fill, AppSettings::dailyQuizReminderTitle()),
            'body' => array_map($fill, AppSettings::dailyQuizReminderBody()),
            'icon' => null,
            'destination' => PushDestination::DailyQuiz->value,
            'student_ids' => $students->pluck('id')->values()->all(),
        ];
    }
}
