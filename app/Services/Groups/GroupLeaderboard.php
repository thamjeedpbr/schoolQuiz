<?php

declare(strict_types=1);

namespace App\Services\Groups;

use App\Http\Resources\StudentSummaryResource;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Student;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Who has done best in one special day.
 *
 * Not one of the seven materialised boards and never written to them: a set is
 * small and short-lived, so its board is read from the answers and kept for
 * `quiz.groups.leaderboard_cache_seconds`. The child asking is always counted
 * fresh, so finishing a set moves their own place at once.
 *
 * Points on each question count once, at their best - see GroupSets::bestPoints().
 */
final class GroupLeaderboard
{
    /**
     * Rows are the shape of the main boards' (LeaderboardEntryResource), so an app
     * draws both with the same podium and list. `me` is filled only when the child
     * is on the board but below the places listed, as there.
     *
     * @return array{entries: list<array<string, mixed>>, me: array<string, mixed>|null, my_rank: int|null, out_of: int, total_questions: int, updated_at: string}
     */
    public function for(Student $student, QuestionGroup $group): array
    {
        /** @var list<int> $ids */
        $ids = $group->questions()->getQuery()->servable()->pluck('questions.id')->map(intval(...))->all();

        /** @var array{rows: list<array{student_id: int, points: int, answered: int, correct: int}>, at: string} $board */
        $board = Cache::remember(
            // The questions are in the key: publishing one more starts a fresh board.
            "group-board:{$group->id}:".md5(implode(',', $ids)),
            (int) config('quiz.groups.leaderboard_cache_seconds'),
            fn (): array => ['rows' => $this->totals($ids), 'at' => CarbonImmutable::now()->toIso8601String()],
        );

        $rows = [
            ...array_filter($board['rows'], fn (array $row): bool => $row['student_id'] !== $student->id),
            ...$this->totals($ids, $student),
        ];

        usort($rows, fn (array $a, array $b): int => [$b['points'], $b['correct'], $a['student_id']]
            <=> [$a['points'], $a['correct'], $b['student_id']]);

        $ranked = [];

        foreach ($rows as $i => $row) {
            $previous = $ranked[$i - 1] ?? null;
            // Equal children share a place, as on every other board.
            $tied = $previous !== null
                && $previous['points'] === $row['points'] && $previous['correct'] === $row['correct'];

            $ranked[] = [...$row, 'rank' => $tied ? $previous['rank'] : $i + 1];
        }

        $top = array_slice($ranked, 0, max(1, (int) config('quiz.ranking.board_size')));
        $mine = array_values(array_filter($ranked, fn (array $row): bool => $row['student_id'] === $student->id))[0] ?? null;
        $listed = in_array($student->id, array_column($top, 'student_id'), true);

        $students = Student::query()
            ->with(['grade', 'school', 'examCategory'])
            ->findMany(array_column($top, 'student_id'))
            ->keyBy('id');

        $entries = [];

        foreach ($top as $row) {
            // A child removed since the board was cached.
            if (! $students->has($row['student_id'])) {
                continue;
            }

            $entries[] = $this->entry($row, $students->get($row['student_id']), $student);
        }

        return [
            'entries' => $entries,
            'me' => $mine === null || $listed
                ? null
                : $this->entry($mine, $student->loadMissing(['grade', 'school', 'examCategory']), $student),
            'my_rank' => $mine['rank'] ?? null,
            'out_of' => count($ranked),
            'total_questions' => count($ids),
            'updated_at' => $board['at'],
        ];
    }

    /**
     * @param  array{student_id: int, points: int, answered: int, correct: int, rank: int}  $row
     * @return array<string, mixed>
     */
    private function entry(array $row, Student $of, Student $viewer): array
    {
        return [
            'rank' => $row['rank'],
            'points' => $row['points'],
            'answered' => $row['answered'],
            'correct' => $row['correct'],
            'accuracy' => round($row['correct'] * 100 / max(1, $row['answered']), 2),
            'student' => new StudentSummaryResource($of),
            'is_me' => $of->id === $viewer->id,
        ];
    }

    /**
     * Total points per student, for everybody or for one. Nobody is listed for
     * nothing: a place on the board starts at the first point.
     *
     * @param  list<int>  $questionIds
     * @return list<array{student_id: int, points: int, answered: int, correct: int}>
     */
    private function totals(array $questionIds, ?Student $only = null): array
    {
        return DB::query()
            ->fromSub(
                GroupSets::bestPoints($questionIds)
                    ->when($only !== null, fn ($q) => $q->where('student_id', $only?->id)),
                'best',
            )
            ->groupBy('student_id')
            ->selectRaw('student_id, SUM(points) as points, COUNT(*) as answered, SUM(correct) as correct')
            ->havingRaw('SUM(points) > 0')
            ->get()
            ->map(fn (object $row): array => [
                'student_id' => (int) $row->student_id,
                'points' => (int) $row->points,
                'answered' => (int) $row->answered,
                'correct' => (int) $row->correct,
            ])
            ->all();
    }
}
