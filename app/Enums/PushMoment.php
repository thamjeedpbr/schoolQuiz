<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

/** When a saved notification template is meant to be used. Panel only: no app sees it. */
enum PushMoment: string
{
    use HasEnumHelpers;

    case Play = 'play';
    case DailyQuiz = 'daily_quiz';
    case Streak = 'streak';
    case Away = 'away';
    case NewQuestions = 'new_questions';
    case Weekend = 'weekend';
    case Exam = 'exam';
    case Evening = 'evening';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Play => 'Come and play',
            self::DailyQuiz => 'Daily Quiz',
            self::Streak => 'Streak',
            self::Away => 'Been away for some days',
            self::NewQuestions => 'New questions',
            self::Weekend => 'Weekend',
            self::Exam => 'Exam time',
            self::Evening => 'Evening',
            self::Other => 'Other',
        };
    }
}
