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
 * What a lapsed account may still answer outside the daily quiz.
 *
 * `quiz.subscription.lapsed_daily_limit` is 0 by default: a family with no plan
 * plays the daily quiz once a day and nothing else. Checked when an answer is
 * recorded, and also before a question is served (FeedController::next, a
 * group's show) so a child is told before a question appears rather than after
 * answering it. The allowance counts answers, not serves, so a question handed
 * out and abandoned costs nothing.
 *
 * It counts the WHOLE account's answers, not one child's - the allowance is
 * what the family is entitled to, and splitting it per child would hand a
 * three-child family three times the free ride.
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
        $account = $student->loadMissing('account')->account;

        if ($account === null) {
            return;
        }

        $limit = CurrentSubscription::dailyLimitFor($account);

        if ($limit === null) {
            return;   // entitled: only the ordinary scoring cap applies
        }

        $answeredToday = QuestionResponse::query()
            ->whereIn('student_id', $account->students()->select('students.id'))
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
