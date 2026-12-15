<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SubscriptionStatus;
use App\Support\CurrentSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What one account is entitled to.
 *
 * The trial is an ordinary row here, not a flag on `users`. That is the point:
 * one code path decides what a family can do, instead of
 * `if (trial) ... else if (subscription)` spreading through the app.
 *
 * @property SubscriptionStatus $status
 * @property int $included_students
 * @property int $extra_students
 * @property CarbonImmutable $ends_at
 * @property CarbonImmutable|null $trial_ends_at
 */
final class Subscription extends BaseModel
{
    protected $fillable = [
        'user_id', 'plan_id', 'plan_price_id', 'status',
        'included_students', 'extra_students',
        'starts_at', 'ends_at', 'trial_ends_at', 'cancelled_at', 'auto_renew',
    ];

    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'included_students' => 'integer',
            'extra_students' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'auto_renew' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** @return BelongsTo<PlanPrice, $this> */
    public function price(): BelongsTo
    {
        return $this->belongsTo(PlanPrice::class, 'plan_price_id');
    }

    /** Newest first - a history is read from the top. */
    /** @return HasMany<SubscriptionEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(SubscriptionEvent::class)->latest('id');
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /*
    |--------------------------------------------------------------------------
    | What it allows
    |--------------------------------------------------------------------------
    */

    /**
     * Full access, right now.
     *
     * The status alone is not enough: a row can still say `active` after its
     * window has closed and before the nightly sweep has run, and a family must
     * not keep full access because a scheduled job was late.
     */
    public function isEntitled(): bool
    {
        return $this->status->grantsAccess() && $this->ends_at->isFuture();
    }

    public function isTrialing(): bool
    {
        return $this->status === SubscriptionStatus::Trialing && $this->ends_at->isFuture();
    }

    /** How many children this account may have active at once. */
    public function studentSlots(): int
    {
        return CurrentSubscription::capSlots($this->included_students + $this->extra_students);
    }

    /**
     * The daily answer allowance.
     *
     * Entitled means the ordinary scoring cap applies and nothing else. Lapsed
     * means a small cap rather than a locked door - see docs/subscriptions.md.
     */
    public function dailyAnswerLimit(): ?int
    {
        return $this->isEntitled() ? null : (int) config('quiz.subscription.lapsed_daily_limit');
    }

    /** Whether premium questions may be served under this subscription. */
    public function allowsPremium(): bool
    {
        return $this->isEntitled() && (bool) $this->plan?->includes_premium;
    }

    /**
     * Days left, rounded UP, never negative.
     *
     * Ceiling rather than floor: a trial that ends in 6 days and 23 hours has
     * "7 days left" to the family living it, and a subscription with four hours
     * to run has one day, not none. Flooring would tell somebody who signed up a
     * minute ago that their seven-day trial has six days in it.
     */
    public function daysRemaining(): int
    {
        $days = CarbonImmutable::now()->diffInDays($this->ends_at, absolute: false);

        return max(0, (int) ceil($days));
    }
}
