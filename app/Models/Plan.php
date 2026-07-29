<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasActiveFlag;
use App\Models\Concerns\HasOrdering;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A sellable plan. What a family gets, not what they pay - prices live in
 * plan_prices, one per billing cycle.
 *
 * @property int $included_students
 * @property int $trial_days
 * @property bool $includes_premium
 */
final class Plan extends BaseModel
{
    use HasActiveFlag;
    use HasOrdering;

    protected $fillable = [
        'code', 'name', 'description', 'included_students', 'trial_days',
        'includes_premium', 'is_default', 'order', 'is_active',
    ];

    /** @var list<string> */
    protected array $translatable = ['name', 'description'];

    protected function casts(): array
    {
        return [
            'included_students' => 'integer',
            'trial_days' => 'integer',
            'includes_premium' => 'boolean',
            'is_default' => 'boolean',
            'order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<PlanPrice, $this> */
    public function prices(): HasMany
    {
        return $this->hasMany(PlanPrice::class);
    }

    /** @return HasMany<Subscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** The plan a brand-new account lands on - the trial. */
    public static function default(): ?self
    {
        return self::query()->where('is_default', true)->where('is_active', true)->first();
    }

    public function isTrial(): bool
    {
        return $this->trial_days > 0;
    }
}
