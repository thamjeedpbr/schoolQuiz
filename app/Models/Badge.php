<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasActiveFlag;
use App\Models\Concerns\HasIconImage;
use App\Models\Concerns\HasOrdering;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Spatie\MediaLibrary\HasMedia;

/**
 * An achievement. `criteria` is JSON read by EvaluateBadges, so what a badge takes
 * is data - a new badge is a row, not a deploy.
 *
 * @property array{type: string, value?: int|float, subject_code?: string, after_level?: int} $criteria
 * @property Pivot|null $pivot
 */
final class Badge extends BaseModel implements HasMedia
{
    use HasActiveFlag;
    use HasIconImage;
    use HasOrdering;

    protected $fillable = ['code', 'name', 'description', 'icon', 'criteria', 'order', 'is_active'];

    /** @var list<string> */
    protected array $translatable = ['name', 'description'];

    protected function casts(): array
    {
        return [
            'criteria' => 'array',
            'order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsToMany<Student, $this> */
    public function students(): BelongsToMany
    {
        return $this->belongsToMany(Student::class, 'badge_student')
            ->withPivot(['progress', 'earned_at']);
    }

    /** The number the student has to reach for this badge. */
    public function target(): int
    {
        return (int) ($this->criteria['value'] ?? 0);
    }

    /** The level that has to be finished first, or null when there is none. */
    public function afterLevel(): ?int
    {
        $level = (int) ($this->criteria['after_level'] ?? 0);

        return $level > 0 ? $level : null;
    }

    /**
     * Whether this student has finished the level the badge waits for.
     *
     * Finishing level 15 means being on 16 - or on 15 itself when the curve
     * ends there, because a child on the top rung has nothing left to finish.
     */
    public function isOpenTo(Student $student, int $topLevel): bool
    {
        $after = $this->afterLevel();

        return $after === null
            || $student->level > $after
            || ($student->level === $after && $topLevel === $after);
    }
}
