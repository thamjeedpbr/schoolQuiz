<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

/**
 * Where a tapped notification goes.
 *
 * A key, never a URL: each app maps it to a screen of its own, and one it does
 * not know (an older version, a screen it does not have) opens the inbox. So a
 * case may be added here before the apps know it, but a released one must never
 * be renamed. The list is the pages both apps have - docs/push-notifications.md.
 */
enum PushDestination: string
{
    use HasEnumHelpers;

    case Notifications = 'notifications';
    case Home = 'home';

    // Playing.
    case DailyQuiz = 'daily_quiz';
    case RandomQuiz = 'random_quiz';
    case TimedQuiz = 'timed_quiz';
    case PhotoQuiz = 'photo_quiz';
    case NewQuestions = 'new_questions';
    case SmartRevision = 'smart_revision';
    case QuestionGroup = 'question_group';
    case Quizzes = 'quizzes';
    case Practice = 'practice';

    // How the child is doing.
    case Journey = 'journey';
    case Leaderboards = 'leaderboards';
    case Certificate = 'certificate';
    case Badges = 'badges';
    case Progress = 'progress';

    // The account.
    case Subscription = 'subscription';
    case HelpDesk = 'help_desk';
    case Profile = 'profile';
    case Tutorial = 'tutorial';

    public function label(): string
    {
        return match ($this) {
            self::Notifications => 'Notifications page',
            self::Home => 'Home screen',
            self::DailyQuiz => 'Daily Quiz',
            self::RandomQuiz => 'Random Quiz (starts at once)',
            self::TimedQuiz => 'Timed Quiz',
            self::PhotoQuiz => 'Photo Quiz',
            self::NewQuestions => 'New questions',
            self::SmartRevision => 'Smart Revision (Fix-it Box)',
            self::QuestionGroup => 'A question group…',
            self::Quizzes => 'All quizzes',
            self::Practice => 'Practice by subject',
            self::Journey => 'Journey map',
            self::Leaderboards => 'Rankings',
            self::Certificate => 'Ranking certificate',
            self::Badges => 'Badges and rewards',
            self::Progress => 'Progress',
            self::Subscription => 'Plans and subscription',
            self::HelpDesk => 'Help desk',
            self::Profile => 'Profile',
            self::Tutorial => 'Tutorial',
        };
    }

    /**
     * The panel's dropdown, under headings.
     *
     * @return array<string, array<string, string>>
     */
    public static function grouped(): array
    {
        $label = fn (self ...$cases): array => array_combine(
            array_map(fn (self $c): string => $c->value, $cases),
            array_map(fn (self $c): string => $c->label(), $cases),
        );

        return [
            'General' => $label(self::Notifications, self::Home),
            'Play' => $label(
                self::DailyQuiz, self::RandomQuiz, self::QuestionGroup, self::Quizzes, self::TimedQuiz,
                self::PhotoQuiz, self::NewQuestions, self::SmartRevision, self::Practice,
            ),
            'How the child is doing' => $label(
                self::Leaderboards, self::Certificate, self::Journey, self::Badges, self::Progress,
            ),
            'Account' => $label(self::Subscription, self::HelpDesk, self::Profile, self::Tutorial),
        ];
    }

    /**
     * Where the notifications the app sends by itself go. Also read for inbox
     * rows written before a destination was stored with them.
     */
    public static function forType(string $type): self
    {
        return match (true) {
            $type === 'badge_earned' => self::Badges,
            $type === 'level_up' => self::Journey,
            $type === 'daily_quiz_reminder' => self::DailyQuiz,
            str_starts_with($type, 'support_') => self::HelpDesk,
            default => self::Notifications,
        };
    }
}
