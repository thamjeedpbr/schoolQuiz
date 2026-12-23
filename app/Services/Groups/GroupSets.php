<?php

declare(strict_types=1);

namespace App\Services\Groups;

use App\Actions\ServeGroupQuestions;
use App\Enums\QuestionStateStatus;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\QuestionResponse;
use App\Models\Student;
use App\Models\UserQuestionState;
use App\Support\AppSettings;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * A special day cut into sets of five, and how one child is doing in it.
 *
 * Nothing here is stored. The sets are the group's own question order, counted
 * off in `quiz.groups.set_size`s, and every figure is read back from the answers
 * the ordinary engine already recorded - so there is still no attempt and no
 * paper, and nothing to keep in step.
 *
 * A question is ATTENDED once it has been answered, right or wrong: that is what
 * opens the next set, fills the percentage and earns the certificate. Getting
 * one wrong never blocks a child; the ones missed are offered again at the end.
 */
final class GroupSets
{
    public function __construct(private readonly ServeGroupQuestions $serve) {}

    /**
     * @return array{
     *     sets: list<array{number: int, total: int, attended: int, correct: int, points: int, status: string}>,
     *     current_set: int|null,
     *     report: array{total: int, attended: int, pending: int, correct: int, wrong: int, percent: int, points: int},
     *     certificate: array{enabled: bool, earned: bool, completed_at: string|null},
     *     next_question_ids: list<int>,
     * }
     */
    public function for(Student $student, QuestionGroup $group): array
    {
        /** @var list<int> $ids */
        $ids = $this->serve->servable($student, $group)->pluck('questions.id')->map(intval(...))->all();

        $states = UserQuestionState::query()
            ->where('student_id', $student->id)
            ->whereIn('question_id', $ids)
            ->get()
            ->keyBy('question_id');

        $points = self::bestPoints($ids)->where('student_id', $student->id)->pluck('points', 'question_id');

        // A twin answered in the other medium is `correct` with no attempt of its
        // own, and is never asked again - so it has to count, or 100% is out of reach.
        $correct = fn (int $id): bool => $states->get($id)?->status === QuestionStateStatus::Correct;
        $attended = fn (int $id): bool => $correct($id) || (int) $states->get($id)?->attempts > 0;

        $sets = [];
        $current = null;
        $next = [];

        foreach (array_chunk($ids, self::size()) as $i => $chunk) {
            $done = array_values(array_filter($chunk, $attended));
            $finished = count($done) === count($chunk);

            // The first unfinished set is the one to play; those after it wait.
            if (! $finished && $current === null) {
                $current = $i + 1;
                $next = array_values(array_diff($chunk, $done));
            }

            $sets[] = [
                'number' => $i + 1,
                'total' => count($chunk),
                'attended' => count($done),
                'correct' => count(array_filter($chunk, $correct)),
                'points' => (int) array_sum(array_map(fn (int $id): int => (int) $points->get($id, 0), $chunk)),
                'status' => $finished ? 'done' : ($current === $i + 1 ? 'current' : 'locked'),
            ];
        }

        $total = count($ids);
        $attendedCount = array_sum(array_column($sets, 'attended'));
        $correctCount = array_sum(array_column($sets, 'correct'));
        $complete = $total > 0 && $attendedCount === $total;

        if ($complete) {
            // Longest ago first, so another round brings the others and not the same five.
            $missed = array_filter($ids, fn (int $id): bool => ! $correct($id));
            usort($missed, fn (int $a, int $b): int => $states->get($a)?->last_answered_at <=> $states->get($b)?->last_answered_at);
            $next = array_slice($missed, 0, self::size());
        }

        return [
            'sets' => $sets,
            'current_set' => $current,
            'report' => [
                'total' => $total,
                'attended' => $attendedCount,
                'pending' => $total - $attendedCount,
                'correct' => $correctCount,
                'wrong' => $attendedCount - $correctCount,
                'percent' => self::percent($attendedCount, $total),
                'points' => (int) $points->sum(),
            ],
            'certificate' => [
                'enabled' => AppSettings::certificatesEnabled(),
                'earned' => $complete && AppSettings::certificatesEnabled(),
                // When the last question was first answered - practising again
                // afterwards does not move the date on the certificate.
                'completed_at' => $complete
                    ? $states->max('first_answered_at')?->toIso8601String()
                    : null,
            ],
            'next_question_ids' => $next,
        ];
    }

    /**
     * The progress line on each tile of a listing, in one query for all of them.
     *
     * @param  list<int>  $groupIds
     * @return array<int, array{total: int, attended: int, percent: int}> by group id
     */
    public function progressFor(Student $student, array $groupIds): array
    {
        $rows = $this->serve->eligible(Question::query(), $student)
            ->join('question_group_question as gq', 'gq.question_id', '=', 'questions.id')
            ->leftJoin('student_question_states as s', fn ($join) => $join
                ->on('s.question_id', '=', 'questions.id')
                ->where('s.student_id', $student->id))
            ->whereIn('gq.question_group_id', $groupIds)
            ->groupBy('gq.question_group_id')
            ->toBase()
            ->selectRaw(
                'gq.question_group_id as id, COUNT(*) as total, SUM(CASE WHEN s.status = ? OR s.attempts > 0 THEN 1 ELSE 0 END) as attended',
                [QuestionStateStatus::Correct->value],
            )
            ->get();

        $progress = [];

        foreach ($rows as $row) {
            $progress[(int) $row->id] = [
                'total' => (int) $row->total,
                'attended' => (int) $row->attended,
                'percent' => self::percent((int) $row->attended, (int) $row->total),
            ];
        }

        return $progress;
    }

    /**
     * Each student's best points on each question: one row per pair.
     *
     * Best rather than sum, so a question counts once and going round again
     * cannot climb the board. Daily quiz answers are left out - they pay double,
     * and are not an answer inside this set.
     *
     * @param  list<int>  $questionIds
     */
    public static function bestPoints(array $questionIds): QueryBuilder
    {
        return QuestionResponse::query()->toBase()
            ->whereIn('question_id', $questionIds)
            ->whereNotExists(fn (QueryBuilder $q) => $q
                ->from('daily_quiz_answers')
                ->whereColumn('daily_quiz_answers.question_response_id', 'question_responses.id'))
            ->groupBy('student_id', 'question_id')
            ->selectRaw('student_id, question_id, MAX(points_awarded) as points, MAX(is_correct) as correct');
    }

    private static function size(): int
    {
        return max(1, (int) config('quiz.groups.set_size'));
    }

    /** Rounded down, so 100% is only ever shown when nothing is left. */
    private static function percent(int $done, int $total): int
    {
        return $total === 0 ? 0 : intdiv($done * 100, $total);
    }
}
