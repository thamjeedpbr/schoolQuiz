<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BillingPeriod;
use App\Support\SiteRebuild;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One plan at one cadence.
 *
 * `amount` and `extra_student_amount` are PAISE. Rupees appear only where a
 * human reads them.
 *
 * @property int $amount
 * @property int|null $base_amount
 * @property int $extra_student_amount
 * @property int|null $base_extra_student_amount
 * @property BillingPeriod $period
 */
final class PlanPrice extends BaseModel
{
    /**
     * The landing page's prices are pre-rendered: a change here rebuilds the
     * public website so its HTML carries the new figures. See SiteRebuild.
     */
    protected static function booted(): void
    {
        self::saved(function (self $model): void {
            if ($model->wasRecentlyCreated || $model->wasChanged()) {
                SiteRebuild::request();
            }
        });
        self::deleted(fn () => SiteRebuild::request());
    }

    protected $fillable = [
        'plan_id', 'period', 'amount', 'base_amount',
        'extra_student_amount', 'base_extra_student_amount', 'currency', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'period' => BillingPeriod::class,
            'amount' => 'integer',
            'base_amount' => 'integer',
            'extra_student_amount' => 'integer',
            'base_extra_student_amount' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** What one cycle costs with this many extra children, in paise. */
    public function totalFor(int $extraStudents = 0): int
    {
        return $this->amount + ($this->extra_student_amount * max(0, $extraStudents));
    }

    /**
     * On offer when there is a higher "was" price to strike through.
     *
     * A base equal to or below the charged amount is not a discount, and showing
     * one would be a lie told in the shop window.
     */
    public function hasDiscount(): bool
    {
        return $this->base_amount !== null && $this->base_amount > $this->amount;
    }

    /** Whole percent off, rounded down - never round a discount up. */
    public function discountPercent(): int
    {
        if (! $this->hasDiscount()) {
            return 0;
        }

        return (int) floor((($this->base_amount - $this->amount) / $this->base_amount) * 100);
    }

    /** What they save this cycle, in paise. */
    public function savings(): int
    {
        return $this->hasDiscount() ? $this->base_amount - $this->amount : 0;
    }
}
