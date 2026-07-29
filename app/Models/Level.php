<?php

declare(strict_types=1);

namespace App\Models;

/**
 * The XP curve. A student's level is simply the highest one whose xp_required
 * they have reached, so levels can be added, renamed or re-costed at any time and
 * everyone's level recalculates from their existing XP.
 *
 * @property int $level_number
 * @property int $xp_required
 */
final class Level extends BaseModel
{
    protected $fillable = ['level_number', 'xp_required', 'title', 'reward', 'icon'];

    /** @var list<string> */
    protected array $translatable = ['title'];

    protected function casts(): array
    {
        return [
            'level_number' => 'integer',
            'xp_required' => 'integer',
            'reward' => 'array',
        ];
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
