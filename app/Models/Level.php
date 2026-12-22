<?php

declare(strict_types=1);

namespace App\Models;

use App\Actions\RecalculateLevelCurve;
use App\Models\Concerns\HasExamCategory;

/**
 * The level curve, in points. A student's level is simply the highest one whose
 * points_required they have reached, so levels can be added, renamed or
 * re-costed at any time and everyone's level recalculates from their existing
 * points.
 *
 * `points_required` is the effective threshold and is derived - see
 * RecalculateLevelCurve. `points_manual` is what an administrator typed and
 * `points_auto` switches the level to following the question bank.
 *
 * @property int $id
 * @property int $level_number
 * @property int $points_required
 * @property int $points_manual
 * @property bool $points_auto
 * @property int|null $exam_category_id
 */
final class Level extends BaseModel
{
    use HasExamCategory;

    protected $fillable = ['exam_category_id', 'level_number', 'points_required', 'points_manual', 'points_auto', 'title', 'reward', 'icon'];

    /** @var list<string> */
    protected array $translatable = ['title'];

    protected function casts(): array
    {
        return [
            'level_number' => 'integer',
            'points_required' => 'integer',
            'points_manual' => 'integer',
            'points_auto' => 'boolean',
            'reward' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $level): void {
            // Seeders and older callers write points_required directly. Treat
            // that as the manual value; the curve then derives the effective one.
            if ($level->isDirty('points_required') && ! $level->isDirty('points_manual')) {
                $level->points_manual = $level->points_required;
            }

            // A brand-new level has no effective value until the curve runs.
            if (($level->getAttributes()['points_required'] ?? null) === null) {
                $level->points_required = $level->points_manual;
            }
        });

        static::saved(fn () => app(RecalculateLevelCurve::class)->soon());
        static::deleted(fn () => app(RecalculateLevelCurve::class)->soon());
    }

    /**
     * The level this many points earn on one exam category's ladder - each
     * category has its own. The category is required on purpose: a caller that
     * forgot it would quietly read the default category's ladder.
     */
    public static function forPoints(int $points, ?int $examCategoryId): ?self
    {
        return self::query()
            ->inExamCategory($examCategoryId)
            ->where('points_required', '<=', $points)
            ->orderByDesc('points_required')
            ->first();
    }

    /** The next one up, for the "X points to go" bar. */
    public static function nextAfter(int $points, ?int $examCategoryId): ?self
    {
        return self::query()
            ->inExamCategory($examCategoryId)
            ->where('points_required', '>', $points)
            ->orderBy('points_required')
            ->first();
    }
}
