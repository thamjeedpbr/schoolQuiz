<?php

declare(strict_types=1);

namespace App\Models;

use App\Actions\RecalculateLevelCurve;

/**
 * The XP curve. A student's level is simply the highest one whose xp_required
 * they have reached, so levels can be added, renamed or re-costed at any time and
 * everyone's level recalculates from their existing XP.
 *
 * `xp_required` is the effective threshold and is derived - see
 * RecalculateLevelCurve. `xp_manual` is what an administrator typed and
 * `xp_auto` switches the level to following the question bank.
 *
 * @property int $id
 * @property int $level_number
 * @property int $xp_required
 * @property int $xp_manual
 * @property bool $xp_auto
 */
final class Level extends BaseModel
{
    protected $fillable = ['level_number', 'xp_required', 'xp_manual', 'xp_auto', 'title', 'reward', 'icon'];

    /** @var list<string> */
    protected array $translatable = ['title'];

    protected function casts(): array
    {
        return [
            'level_number' => 'integer',
            'xp_required' => 'integer',
            'xp_manual' => 'integer',
            'xp_auto' => 'boolean',
            'reward' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $level): void {
            // Seeders and older callers write xp_required directly. Treat that
            // as the manual value; the curve then derives the effective one.
            if ($level->isDirty('xp_required') && ! $level->isDirty('xp_manual')) {
                $level->xp_manual = $level->xp_required;
            }

            // A brand-new level has no effective value until the curve runs.
            if (($level->getAttributes()['xp_required'] ?? null) === null) {
                $level->xp_required = $level->xp_manual;
            }
        });

        static::saved(fn () => app(RecalculateLevelCurve::class)->soon());
        static::deleted(fn () => app(RecalculateLevelCurve::class)->soon());
    }

    /** The level this much XP earns. */
    public static function forXp(int $xp): ?self
    {
        return self::query()
            ->where('xp_required', '<=', $xp)
            ->orderByDesc('xp_required')
            ->first();
    }

    /** The next one up, for the "X XP to go" bar. */
    public static function nextAfter(int $xp): ?self
    {
        return self::query()
            ->where('xp_required', '>', $xp)
            ->orderBy('xp_required')
            ->first();
    }
}
