<?php

declare(strict_types=1);

namespace App\Actions;

use App\Exceptions\SubscriptionRequiredException;
use App\Models\DailyQuizAnswer;
use App\Models\QuestionResponse;
use App\Models\Student;
use App\Support\CurrentSubscription;
use App\Support\PeriodKey;

/**
 * What a lapsed student may still answer outside the daily quiz.
 *
 * `quiz.subscription.lapsed_daily_limit` is 0 by default: a family with no plan
 * plays the daily quiz once a day and nothing else. Checked when an answer is
 * recorded, and also before a question is served (FeedController::next, a
 * group's show) so a child is told before a question appears rather than after
 * answering it. The allowance counts answers, not serves, so a question handed
 * out and abandoned costs nothing.
 *
 * It counts this STUDENT's answers: each child carries their own plan, so one
 * child's lapsed plan never spends a sibling's paid one, and each lapsed child
 * has the allowance their own (absent) plan gives.
 *
 * The daily quiz neither spends nor is stopped by it. It is a free feature in
 * its own right, already capped at one set a day, and a lapsed child who could
 * answer five of its ten questions would be shown a quiz they cannot finish.
 * Its answers are told apart by their `daily_quiz_answers` row.
 */
final class AssertAnswerAllowance
{
    /** @throws SubscriptionRequiredException */
    public function __invoke(Student $student): void
    {
        $limit = CurrentSubscription::dailyLimitFor($student);

        if ($limit === null) {
            return;   // entitled: only the ordinary scoring cap applies
        }

        $answeredToday = QuestionResponse::query()
            ->where('student_id', $student->id)
            ->whereDate('answered_at', PeriodKey::day())
            // whereNotNull matters: NOT IN against a list holding a NULL
            // matches nothing, and every answer would stop counting.
            ->whereNotIn('id', DailyQuizAnswer::query()
                ->whereNotNull('question_response_id')
                ->select('question_response_id'))
            ->count();

        if ($answeredToday >= $limit) {
            throw new SubscriptionRequiredException($limit);
        }
    }
}
