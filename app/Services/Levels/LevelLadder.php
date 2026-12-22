<?php

declare(strict_types=1);

namespace App\Services\Levels;

use App\Models\Level;
use App\Models\Student;
use App\Support\AppSettings;
use Illuminate\Database\Eloquent\Collection;

/**
 * One exam category's level ladder, in XP - and it has no top.
 *
 * The rungs an administrator typed are the `levels` rows. Past the last of them
 * every further level costs the same (AppSettings::levelEndlessStep), so a child
 * always has a next one. A level past the rows has no title of its own.
 *
 * Nothing here looks at the question bank: a threshold moves only when somebody
 * types a new one.
 */
final class LevelLadder
{
    /** How many rungs past the child the journey map shows, once the rows run out. */
    private const AHEAD = 3;

    /** @param Collection<int, Level> $rows lowest level first */
    private function __construct(
        private readonly Collection $rows,
        private readonly int $step,
    ) {}

    /**
     * The category is required on purpose: a caller that forgot it would quietly
     * read the default category's ladder.
     */
    public static function for(?int $examCategoryId): self
    {
        return new self(
            Level::query()->inExamCategory($examCategoryId)->orderBy('level_number')->get(),
            max(1, AppSettings::levelEndlessStep()),
        );
    }

    /** The highest level this much XP has reached. */
    public function levelFor(int $xp): int
    {
        $last = $this->rows->last();
        $top = $last === null ? 1 : $last->level_number;
        $topXp = $last === null ? 0 : $last->xp_required;

        // The dearest row, not simply the last: a mistyped last rung must not
        // lift everybody to the top, because a level is never taken back.
        if ($xp >= (int) $this->rows->max('xp_required')) {
            return $top + intdiv($xp - $topXp, $this->step);
        }

        return (int) ($this->rows->where('xp_required', '<=', $xp)->sortBy('xp_required')->last()->level_number ?? 1);
    }

    /** The XP at which a level opens. */
    public function xpFor(int $number): int
    {
        $last = $this->rows->last();
        $top = $last === null ? 1 : $last->level_number;

        if ($number > $top) {
            return ($last === null ? 0 : $last->xp_required) + ($number - $top) * $this->step;
        }

        // A number the ladder skips opens with the next one it does have.
        return (int) ($this->rows->first(fn (Level $l): bool => $l->level_number >= $number)->xp_required ?? 0);
    }

    /** Null past the rows: such a level is only a number. */
    public function titleOf(int $number): ?string
    {
        return $this->rows->firstWhere('level_number', $number)?->translate('title');
    }

    /**
     * Where a student stands, for the progress bar.
     *
     * Measured from the level they HOLD, not the one their XP would buy today:
     * a threshold raised after they passed it leaves them on their level with
     * nothing into it yet, rather than showing a lower level's title and a
     * distance that, once walked, changes nothing.
     *
     * @return array<string, mixed>
     */
    public function standing(Student $student): array
    {
        $into = max(0, $student->xp_total - $this->xpFor($student->level));
        $forNext = $this->xpFor($student->level + 1);
        $toNext = max(0, $forNext - $student->xp_total);

        return [
            'number' => $student->level,
            'title' => $this->titleOf($student->level),
            'xp_into_level' => $into,
            'xp_for_next' => $forNext,
            'xp_to_next' => $toNext,
            // Never true now that the ladder has no top. Kept for older apps.
            'is_max' => false,

            // The same three numbers under the names app builds from before XP
            // came back read. They are XP, not leaderboard points.
            'points_into_level' => $into,
            'points_for_next' => $forNext,
            'points_to_next' => $toNext,
        ];
    }

    /**
     * The rungs to draw for a student: every row, and past the last of them as
     * many more as it takes to show what is next.
     *
     * @return list<array{number: int, id: int|null, title: string|null, xp_required: int, reward: array<string, mixed>|null}>
     */
    public function rungsFor(Student $student): array
    {
        $rungs = [];

        foreach ($this->rows as $level) {
            $rungs[] = [
                'number' => $level->level_number,
                'id' => $level->id,
                'title' => $level->translate('title'),
                'xp_required' => $level->xp_required,
                'reward' => $level->reward,
            ];
        }

        $top = $this->rows->last()?->level_number;

        // No ladder set up yet: the map says so rather than drawing bare numbers.
        if ($top === null) {
            return [];
        }

        for ($number = $top + 1; $number <= $student->level + self::AHEAD; $number++) {
            $rungs[] = ['number' => $number, 'id' => null, 'title' => null, 'xp_required' => $this->xpFor($number), 'reward' => null];
        }

        return $rungs;
    }
}
