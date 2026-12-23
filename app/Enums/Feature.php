<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

/**
 * Everything a plan can switch on or off.
 *
 * The list lives in code, not in a table, because each entry needs a check
 * somewhere on the server to mean anything - a feature an administrator could
 * invent in a form would be a checkbox that locks nothing. A trial or paid plan
 * opens all of it; WHICH features the FREE plan has is data (`plans.features`),
 * and changes without a deploy.
 *
 * Premium questions are the one exception to where the data lives: they are
 * `plans.includes_premium`, which predates this list. Plan::allows() reads it,
 * so callers never need to know.
 *
 * See docs/subscriptions.md, "Features".
 */
enum Feature: string
{
    use HasEnumHelpers;

    // How a child plays.
    case DailyQuiz = 'daily_quiz';
    case RandomQuiz = 'random_quiz';
    case TimedQuiz = 'timed_quiz';
    case PhotoQuiz = 'photo_quiz';
    case TypeQuiz = 'type_quiz';
    case SubjectPractice = 'subject_practice';
    case GroupQuiz = 'group_quiz';
    case ReadAndAnswer = 'read_and_answer';
    case WatchAndAnswer = 'watch_and_answer';
    case PremiumQuestions = 'premium_questions';
    case Review = 'review';

    // Progress and rewards.
    case ProgressStats = 'progress_stats';
    case Journey = 'journey';
    case Badges = 'badges';
    case Leaderboards = 'leaderboards';
    case Toppers = 'toppers';
    case DailyReward = 'daily_reward';

    public function label(): string
    {
        return match ($this) {
            self::DailyQuiz => 'Daily Quiz',
            self::RandomQuiz => 'Random Quiz',
            self::TimedQuiz => 'Timed Quiz',
            self::PhotoQuiz => 'Photo Quiz',
            self::TypeQuiz => 'Quiz by question type',
            self::SubjectPractice => 'Practice by subject',
            self::GroupQuiz => 'Curated quiz sets',
            self::ReadAndAnswer => 'Read and answer',
            self::WatchAndAnswer => 'Watch and answer',
            self::PremiumQuestions => 'Premium questions',
            self::Review => 'Revision count',
            self::ProgressStats => 'Progress and stats',
            self::Journey => 'Journey map',
            self::Badges => 'Badges',
            self::Leaderboards => 'Leaderboards',
            self::Toppers => 'Toppers',
            self::DailyReward => 'Daily reward',
        };
    }

    /**
     * What an account with no paid plan gets when there is no FREE plan row to
     * ask - a fresh install before seeding, or a row somebody deleted.
     *
     * The daily habit and the things that bring a child back to it. Everything
     * else is what a family pays for.
     *
     * @return list<self>
     */
    public static function freeDefaults(): array
    {
        return [
            self::DailyQuiz,
            self::ProgressStats,
            self::Journey,
            self::Badges,
            self::Leaderboards,
            self::DailyReward,
        ];
    }

    /**
     * Stored in `plans.features`. Premium is not, because it has its own column.
     *
     * @return list<self>
     */
    public static function storable(): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $feature): bool => $feature !== self::PremiumQuestions,
        ));
    }
}
