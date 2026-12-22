<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Enums\UserStatus;
use App\Models\Level;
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
    /** @return array<string, mixed> */
    public function summary(): array
    {
        $levels = Level::query()->orderBy('level_number')->get();

        /** @var Collection<int, int> $studentsAt level_number => students */
        $studentsAt = Student::query()
            ->where('status', '!=', UserStatus::Deleted->value)
            ->selectRaw('level, count(*) as students')
            ->groupBy('level')
            ->pluck('students', 'level')
            ->map(fn ($n): int => (int) $n);

        $students = (int) $studentsAt->sum();
        $top = (int) ($levels->last()->level_number ?? 0);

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
                'top_points' => (int) ($levels->last()->points_required ?? 0),
            ],
            // One bar per level, quiet levels included, so the shape of the
            // ladder shows even where nobody stands yet.
            'distribution' => $levels->map(fn (Level $level): array => [
                'label' => (string) $level->level_number,
                'value' => $studentsAt->get($level->level_number, 0),
                'title' => "Level {$level->level_number}: ".number_format($studentsAt->get($level->level_number, 0)).' students',
            ])->values()->all(),
            'curve' => $levels->map(fn (Level $level): array => [
                'label' => (string) $level->level_number,
                'value' => $level->points_required,
                'title' => "Level {$level->level_number}: ".number_format($level->points_required).' points',
            ])->values()->all(),
        ];
    }
}
