<?php

declare(strict_types=1);

namespace App\Notifications\Concerns;

use App\Enums\PushDestination;
use App\Models\Student;
use App\Notifications\Channels\FcmChannel;
use App\Support\PushCredentials;

/**
 * The shape every in-app notification shares.
 *
 * Notifications are stored bilingually - {"ml": ..., "en": ...} for the title and
 * body - rather than rendered into one language when written. The child who earns
 * a badge and the parent reading the same notification on their own phone may not
 * read the same language, and the row is written once but read many times.
 *
 * `student_id` is in the payload because notifications belong to the ACCOUNT (that
 * is what owns the devices a push lands on) while the achievement belongs to a
 * child.
 */
trait StudentNotification
{
    /**
     * Always the inbox; also a push to the account's Android phones and
     * browsers once Firebase is set up (System -> Push notifications). The
     * database channel goes first, so the push can carry the inbox row's id.
     *
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return PushCredentials::ready() ? ['database', FcmChannel::class] : ['database'];
    }

    /**
     * @param  array<string, string>  $title
     * @param  array<string, string>  $body
     * @return array<string, mixed>
     */
    protected function payload(Student $student, string $type, array $title, array $body, ?string $icon = null): array
    {
        return [
            'type' => $type,
            'student_id' => $student->id,
            'student_name' => $student->name,
            'title' => $title,
            'body' => $body,
            'icon' => $icon,
            'destination' => PushDestination::forType($type)->value,
        ];
    }

    /**
     * Render one string in every configured language. Adding a third language to
     * config('quiz.locales') widens every notification without touching one.
     *
     * @param  callable(string): string  $render
     * @return array<string, string>
     */
    protected function eachLocale(callable $render): array
    {
        $out = [];

        foreach (config('quiz.locales') as $locale) {
            $out[$locale] = $render($locale);
        }

        return $out;
    }
}
