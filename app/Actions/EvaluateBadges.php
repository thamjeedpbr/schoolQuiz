<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Badge;
use App\Models\Level;
use App\Models\Student;
use App\Models\Subject;
use App\Models\UserSubjectProgress;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Works out which badges a student now qualifies for.
 *
 * Criteria are JSON on the badge row, so adding an achievement is a data change.
 * Progress is stored even when the badge is not yet earned, so the app can show
 * "72 / 100" rather than a blank.
 *
 * Supported criteria:
 *   {"type": "total_correct",   "value": 100}
 *   {"type": "total_answered",  "value": 500}
 *   {"type": "daily_streak",    "value": 7}
 *   {"type": "correct_streak",  "value": 25}
 *   {"type": "level",           "value": 5}
 *   {"type": "total_points",    "value": 20000}
 *   {"type": "subject_mastery", "value": 80, "subject_code": "MATHS"}
 *
 * Any of them may add `"after_level": 15`: the badge then cannot be earned until
 * that level is finished, however far along the count is.
 */
final class EvaluateBadges
{
    /**
     * Memoised for one evaluation.
     *
     * Several badges ask the same question - the best correct streak, the
     * mastery of one subject - and this runs on EVERY answer. Asking the
     * database once per badge made a dozen queries out of two.
     *
     * @var array<string, int>
     */
    private array $answers = [];

    /** @return Collection<int, Badge> the badges earned by this call, for the response */
    public function __invoke(Student $student): Collection
    {
        $this->answers = [];

        $earned = new Collection;

        $already = $student->badges()
            ->wherePivotNotNull('earned_at')
            ->pluck('badges.id')
            ->all();

        /*
         * Collected, then written ONCE.
         *
         * `syncWithoutDetaching` inside the loop was a select and a write per
         * badge - fourteen queries on every single answer for a seven-badge
         * bank, and it grows with the badge list. One call with every pivot row
         * is one select and one insert.
         */
        $pivots = [];

        foreach (Badge::query()->active()->ordered()->get() as $badge) {
            if (in_array($badge->id, $already, true)) {
                continue;   // already awarded; nothing to update or re-announce
            }

            $progress = $this->progress($student, $badge);
            $target = $badge->target();
            $isEarned = $target > 0 && $progress >= $target
                && ($badge->afterLevel() === null || $badge->isOpenTo($student, $this->topLevel($student)));

            $pivots[$badge->id] = [
                'progress' => $progress,
                'earned_at' => $isEarned ? now() : null,
            ];

            if ($isEarned) {
                $earned->push($badge);
            }
        }

        if ($pivots !== []) {
            $this->store($student, $pivots);
        }

        return $earned;
    }

    /**
     * Every pivot row in ONE statement.
     *
     * `syncWithoutDetaching` reads first and then writes a row at a time, which
     * on a seven-badge bank is eight queries on every answer a child gives. An
     * upsert on the unique (student_id, badge_id) is one, and it does not care
     * whether the row was there already - which is the whole job: progress moves
     * on every answer, and `earned_at` is set once.
     *
     * @param  array<int, array{progress: int, earned_at: mixed}>  $pivots
     */
    private function store(Student $student, array $pivots): void
    {
        $now = now();
        $rows = [];

        foreach ($pivots as $badgeId => $values) {
            $rows[] = [
                'student_id' => $student->id,
                'badge_id' => $badgeId,
                'progress' => $values['progress'],
                'earned_at' => $values['earned_at'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('badge_student')->upsert(
            $rows,
            ['student_id', 'badge_id'],
            // Never `created_at`: the row's own history is not the badge's.
            ['progress', 'earned_at', 'updated_at'],
        );
    }

    private function progress(Student $student, Badge $badge): int
    {
        return match ($badge->criteria['type'] ?? '') {
            'total_correct' => $student->total_correct,
            'total_answered' => $student->total_answered,
            'daily_streak' => $student->streak_current,
            'level' => $student->level,
            'total_points' => $student->points_total,

            // The best unbroken run of correct answers in any single subject.
            'correct_streak' => $this->once('correct_streak', fn (): int => (int) UserSubjectProgress::query()
                ->where('student_id', $student->id)
                ->max('streak_correct')),

            'subject_mastery' => $this->subjectMastery($student, $badge),

            default => 0,
        };
    }

    private function subjectMastery(Student $student, Badge $badge): int
    {
        $code = $badge->criteria['subject_code'] ?? null;

        if (! is_string($code)) {
            return 0;
        }

        // Two badges on the same subject - "50% in Maths", "80% in Maths" - are
        // one lookup, not two.
        // The subject of that code in the student's own category: each category
        // has its own subjects, and the same code can exist in several.
        return $this->once("mastery:{$student->exam_category_id}:{$code}", function () use ($student, $code): int {
            $subjectId = Subject::query()
                ->inExamCategory($student->exam_category_id)
                ->where('code', $code)
                ->value('id');

            if ($subjectId === null) {
                return 0;
            }

            return (int) UserSubjectProgress::query()
                ->where('student_id', $student->id)
                ->where('subject_id', $subjectId)
                ->value('mastery');
        });
    }

    /** The top of this student's own category's level ladder. */
    private function topLevel(Student $student): int
    {
        return $this->once(
            "top_level:{$student->exam_category_id}",
            fn (): int => (int) Level::query()->inExamCategory($student->exam_category_id)->max('level_number'),
        );
    }

    /** @param callable(): int $answer */
    private function once(string $key, callable $answer): int
    {
        return $this->answers[$key] ??= $answer();
    }
}
