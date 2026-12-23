<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Enums\UserStatus;
use App\Models\ExamCategory;
use App\Models\Level;
use App\Models\Question;
use App\Models\Student;
use Illuminate\Support\Collection;

/**
 * The level ladder - the app's journey - as the admin Levels screen shows it:
 * where students stand on it and how steep each step is.
 *
 * Reads the cached `students.level`, never the answers, so it is one grouped
 * query however many students there are. Deleted students are left out.
 */
final class JourneyOverview
{
    /**
     * One exam category's journey (null = the default category): each has its own
     * ladder, and a student's `level` is their place on their own category's.
     *
     * @return array<string, mixed>
     */
    public function summary(?int $examCategoryId): array
    {
        $levels = Level::query()->inExamCategory($examCategoryId)->orderBy('level_number')->get();

        /** @var Collection<int, int> $studentsAt level_number => students */
        $studentsAt = ExamCategory::narrow(Student::query(), 'students.exam_category_id', $examCategoryId)
            ->where('status', '!=', UserStatus::Deleted->value)
            ->selectRaw('level, count(*) as students')
            ->groupBy('level')
            ->pluck('students', 'level')
            ->map(fn ($n): int => (int) $n);

        $students = (int) $studentsAt->sum();
        $top = (int) ($levels->last()->level_number ?? 0);

        $past = $top === 0 ? 0 : (int) $studentsAt->filter(fn (int $n, int $level): bool => $level > $top)->sum();

        return [
            'studentsAt' => $studentsAt,
            'journey' => [
                'levels' => $levels->count(),
                'students' => $students,
                'average' => $students === 0 ? 0.0 : round(
                    $studentsAt->map(fn (int $n, int $level): int => $n * $level)->sum() / $students,
                    1,
                ),
                'at_top' => $top === 0 ? 0 : (int) $studentsAt->filter(fn (int $n, int $level): bool => $level >= $top)->sum(),
                'top_xp' => (int) ($levels->last()->xp_required ?? 0),
            ],
            // One bar per level, quiet levels included, so the shape of the
            // ladder shows even where nobody stands yet.
            'distribution' => $levels->map(fn (Level $level): array => [
                'label' => (string) $level->level_number,
                'value' => $studentsAt->get($level->level_number, 0),
                'title' => "Level {$level->level_number}: ".number_format($studentsAt->get($level->level_number, 0)).' students',
            ])
                // The ladder goes on past the last row; its climbers share a bar.
                ->when($past > 0, fn (Collection $bars) => $bars->push([
                    'label' => ($top + 1).'+',
                    'value' => $past,
                    'title' => 'Level '.($top + 1).' and above: '.number_format($past).' students',
                ]))
                ->values()->all(),
            'curve' => $levels->map(fn (Level $level): array => [
                'label' => (string) $level->level_number,
                'value' => $level->xp_required,
                'title' => "Level {$level->level_number}: ".number_format($level->xp_required).' XP',
            ])->values()->all(),
        ];
    }

    /**
     * How many servable questions are pinned to each level.
     *
     * @return Collection<int, int> level id => questions
     */
    public function pinnedQuestions(): Collection
    {
        return Question::query()
            ->servable()
            ->whereNotNull('level_id')
            ->groupBy('level_id')
            ->selectRaw('level_id, count(*) as total')
            ->toBase()
            ->pluck('total', 'level_id')
            ->map(fn ($n): int => (int) $n);
    }
}
