<?php

declare(strict_types=1);

namespace App\Actions;

use App\Exceptions\SubscriptionRequiredException;
use App\Models\QuestionResponse;
use App\Models\Student;
use App\Support\CurrentSubscription;
use App\Support\PeriodKey;

/**
 * A lapsed account keeps answering, just less.
 *
 * Checked when an answer is recorded rather than when a question is served, on
 * purpose: a family whose subscription ran out should see the question and be
 * told afterwards, not find a paywall where a question should be. The
 * allowance counts answers, not serves, so a question handed out and abandoned
 * costs nothing.
 *
 * It counts the WHOLE account's answers, not one child's - the allowance is
 * what the family is entitled to, and splitting it per child would hand a
 * three-child family three times the free ride.
 *
 * Shared by RecordAnswer and RecordDailyQuizAnswer: both write
 * `question_responses`, so both spend the same allowance.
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
            ->count();

        if ($answeredToday >= $limit) {
            throw new SubscriptionRequiredException($limit);
        }
    }
}
