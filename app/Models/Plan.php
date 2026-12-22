<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Feature;
use App\Models\Concerns\HasActiveFlag;
use App\Models\Concerns\HasOrdering;
use App\Support\SiteRebuild;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A sellable plan. What a family gets, not what they pay - prices live in
 * plan_prices, one per billing cycle.
 *
 * @property int $included_students
 * @property int $trial_days
 * @property bool $includes_premium
 * @property list<string>|null $features
 */
final class Plan extends BaseModel
{
    use HasActiveFlag;
    use HasOrdering;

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
        'code', 'exam_category_id', 'name', 'description', 'included_students', 'trial_days',
        'includes_premium', 'features', 'is_default', 'order', 'is_active',
    ];

    /** @var list<string> */
    protected array $translatable = ['name', 'description'];

    protected function casts(): array
    {
        return [
            'exam_category_id' => 'integer',
            'included_students' => 'integer',
            'trial_days' => 'integer',
            'includes_premium' => 'boolean',
            'features' => 'array',
            'is_default' => 'boolean',
            'order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** Null: sold to every category. */
    /** @return BelongsTo<ExamCategory, $this> */
    public function examCategory(): BelongsTo
    {
        return $this->belongsTo(ExamCategory::class);
    }

    /**
     * Plans offered to a student in this category.
     *
     * A category's own plans REPLACE the general ones rather than sitting beside
     * them: once an administrator prices LSS, an LSS family should see the LSS
     * prices, not those and a generic plan as well. A category with no plans of
     * its own falls back to the general (category-less) plans.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOfferedTo(Builder $query, ?int $examCategoryId): void
    {
        $own = $examCategoryId !== null && self::query()
            ->where('exam_category_id', $examCategoryId)
            ->where('is_active', true)
            ->whereHas('prices', fn (Builder $p) => $p->where('is_active', true)->where('amount', '>', 0))
            ->exists();

        $query->where(fn (Builder $q) => $own
            // The free tier is listed with every category's plans: it is
            // what the pricing page compares a plan against.
            ? $q->where('exam_category_id', $examCategoryId)
                ->orWhere(fn (Builder $f) => $f->whereNull('exam_category_id')
                    ->where('code', config('quiz.subscription.free_plan_code')))
            : $q->whereNull('exam_category_id'));
    }

    /** Whether a student in this category may be put on this plan. */
    public function isFor(?int $examCategoryId): bool
    {
        return $this->exam_category_id === null || $this->exam_category_id === $examCategoryId;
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

    /**
     * The plan a new student lands on - the trial. A category may have a trial
     * of its own; otherwise the general one.
     */
    public static function default(?int $examCategoryId = null): ?self
    {
        return self::query()
            ->where('is_default', true)
            ->where('is_active', true)
            ->where(fn (Builder $q) => $q->whereNull('exam_category_id')
                ->when($examCategoryId !== null, fn (Builder $c) => $c->orWhere('exam_category_id', $examCategoryId)))
            // The category's own trial before the general one.
            ->orderByRaw('exam_category_id IS NULL')
            ->first();
    }

    /**
     * What an account with no paid plan falls back to.
     *
     * Null when the row is missing; CurrentSubscription then uses
     * Feature::freeDefaults() rather than locking everything.
     */
    public static function free(): ?self
    {
        return self::query()->where('code', config('quiz.subscription.free_plan_code'))->first();
    }

    /**
     * How long a new account's free trial lasts: the default plan's trial days,
     * or the configured fallback when it has none. What StartTrial gives and
     * what every message promising a trial says.
     */
    public static function trialLength(?int $examCategoryId = null): int
    {
        return self::default($examCategoryId)?->trial_days ?: (int) config('quiz.subscription.trial_days');
    }

    /**
     * A plan that is GIVEN, never sold: trial days and nothing to pay.
     *
     * Trial days alone used to decide it, so giving a paid plan a trial period
     * hid it from both apps and made checkout refuse it. Trial days only say how
     * long the trial lasts when this is the plan new accounts start on; whether
     * a plan is for sale is whether it has a price.
     */
    public function isTrial(): bool
    {
        return $this->trial_days > 0 && ! $this->isSellable();
    }

    /**
     * Whether anything here can be bought: an active plan that is not FREE,
     * with at least one active price above zero.
     *
     * Read from the loaded `prices` when they are loaded (the plans endpoint
     * loads the active ones), so listing plans does not query per plan.
     */
    public function isSellable(): bool
    {
        if (! $this->is_active || $this->isFree()) {
            return false;
        }

        if ($this->relationLoaded('prices')) {
            return $this->prices->contains(fn (PlanPrice $p): bool => $p->is_active && $p->amount > 0);
        }

        return $this->prices()->where('is_active', true)->where('amount', '>', 0)->exists();
    }

    public function isFree(): bool
    {
        return $this->code === config('quiz.subscription.free_plan_code');
    }

    public function allows(Feature $feature): bool
    {
        if ($feature === Feature::PremiumQuestions) {
            return $this->includes_premium;
        }

        // Free for everyone, paid or not, on every plan - never a tick-box an
        // administrator can lose. Once a day is what limits it.
        if ($feature === Feature::DailyQuiz) {
            return true;
        }

        // Null is "never configured", not "nothing": a plan row from before
        // features existed, or a server where the features migration has not
        // run yet. Reading that as an empty list locked every paying family
        // out of what they paid for, so a sold plan gets everything and the
        // free tier gets its defaults. An empty ARRAY is a real choice made in
        // the admin form, and is honoured.
        //
        // Checked against the raw attributes rather than read directly: when the
        // column does not exist at all, reading `$this->features` under
        // Model::shouldBeStrict() throws instead of returning null.
        $features = array_key_exists('features', $this->getAttributes()) ? $this->features : null;

        if ($features === null) {
            return $this->isFree()
                ? in_array($feature, Feature::freeDefaults(), true)
                : true;
        }

        return in_array($feature->value, $features, true);
    }

    /**
     * Every feature this plan includes, premium among them when it applies.
     *
     * Unknown codes are dropped, so a feature removed from the enum does not
     * break every plan that still lists it.
     *
     * @return list<Feature>
     */
    public function featureList(): array
    {
        return array_values(array_filter(Feature::cases(), fn (Feature $f): bool => $this->allows($f)));
    }
}
