<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Feature;
use App\Models\Concerns\HasActiveFlag;
use App\Models\Concerns\HasOrdering;
use App\Support\SiteRebuild;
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
        'code', 'name', 'description', 'included_students', 'trial_days',
        'includes_premium', 'features', 'is_default', 'order', 'is_active',
    ];

    /** @var list<string> */
    protected array $translatable = ['name', 'description'];

    protected function casts(): array
    {
        return [
            'included_students' => 'integer',
            'trial_days' => 'integer',
            'includes_premium' => 'boolean',
            'features' => 'array',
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

    public function isTrial(): bool
    {
        return $this->trial_days > 0;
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
