<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Badge;

use App\Models\Subject;
use App\Models\Student;
use App\Models\UserSubjectProgress;
use Illuminate\Support\Collection;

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
 *   {"type": "subject_mastery", "value": 80, "subject_code": "MATHS"}
 *
 */
final class EvaluateBadges
{
    /** @return Collection<int, Badge> the badges earned by this call, for the response */
    public function __invoke(Student $student): Collection
    {
        $earned = new Collection;

        $already = $student->badges()
            ->wherePivotNotNull('earned_at')
            ->pluck('badges.id')
            ->all();

        foreach (Badge::query()->active()->ordered()->get() as $badge) {
            $progress = $this->progress($student, $badge);
            $target = $badge->target();
            $isEarned = $target > 0 && $progress >= $target;

            if (in_array($badge->id, $already, true)) {
                continue;   // already awarded; nothing to update or re-announce
            }

            $student->badges()->syncWithoutDetaching([
                $badge->id => [
                    'progress' => $progress,
                    'earned_at' => $isEarned ? now() : null,
                ],
            ]);

            if ($isEarned) {
                $earned->push($badge);
            }
        }

        return $earned;
    }

    private function progress(Student $student, Badge $badge): int
    {
        return match ($badge->criteria['type'] ?? '') {
            'total_correct' => $student->total_correct,
            'total_answered' => $student->total_answered,
            'daily_streak' => $student->streak_current,
            'level' => $student->level,

            // The best unbroken run of correct answers in any single subject.
            'correct_streak' => (int) UserSubjectProgress::query()
                ->where('student_id', $student->id)
                ->max('streak_correct'),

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

        $subjectId = Subject::query()->where('code', $code)->value('id');

        if ($subjectId === null) {
            return 0;
        }

        return (int) UserSubjectProgress::query()
            ->where('student_id', $student->id)
            ->where('subject_id', $subjectId)
            ->value('mastery');
    }
}
