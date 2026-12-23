<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\RewardType;
use App\Models\Concerns\HasActiveFlag;
use App\Models\Concerns\HasIconImage;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;

/**
 * A claimable reward. The daily-login cycle is a set of rows with day_index 1..N;
 * lengthening or re-costing the run is a data change.
 *
 * @property RewardType $type
 * @property array{coins?: int, badge_code?: string|null} $payload
 * @property int|null $day_index
 */
final class Reward extends BaseModel implements HasMedia
{
    use HasActiveFlag;
    use HasIconImage;

    protected $fillable = ['type', 'day_index', 'name', 'payload', 'is_active'];

    /** @var list<string> */
    protected array $translatable = ['name'];

    protected function casts(): array
    {
        return [
            'type' => RewardType::class,
            'day_index' => 'integer',
            'payload' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<RewardClaim, $this> */
    public function claims(): HasMany
    {
        return $this->hasMany(RewardClaim::class);
    }

    /** How many days the daily-login cycle runs before repeating. */
    public static function dailyCycleLength(): int
    {
        return max(1, (int) self::query()->where('type', RewardType::DailyLogin)->active()->count());
    }

    /** The reward for a given day of the login run, wrapping at the end of the cycle. */
    public static function forStreakDay(int $streakDay): ?self
    {
        $cycle = self::dailyCycleLength();
        $index = (($streakDay - 1) % $cycle) + 1;

        return self::query()
            ->where('type', RewardType::DailyLogin)
            ->where('day_index', $index)
            ->active()
            ->first();
    }
}
