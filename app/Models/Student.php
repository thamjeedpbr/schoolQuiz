<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DevicePlatform;
use App\Enums\Medium;
use App\Enums\UserStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * A child studying under an account.
 *
 * One login can hold several students - a parent with three children, or an older
 * student with just themselves. Everything about learning belongs here, never to
 * the account: class, school, medium, exam category, points, level, answers and every
 * ranking. The account holds credentials and nothing else.
 *
 * The counters on this row are caches. All of them can be rebuilt from
 * question_responses; they exist so the profile screen is one
 * row read rather than an aggregate.
 *
 * @property int $id
 * @property Medium $medium_preference
 * @property UserStatus $status
 * @property bool $exam_category_locked
 * @property bool $is_default
 * @property int $points_total
 * @property int $xp_total
 * @property int $level
 * @property int $coins
 * @property int $streak_current
 * @property int $streak_best
 * @property int $total_answered
 * @property int $total_correct
 * @property int $total_wrong
 * @property int $total_time_ms
 * @property float|string $accuracy
 * @property CarbonImmutable|null $last_activity_date
 * @property CarbonImmutable|null $last_active_at
 * @property CarbonImmutable|null $dob
 */
final class Student extends BaseModel
{
    /** Per-instance memo for currentSubscription(); never persisted. */
    private bool $subscriptionResolved = false;

    private ?Subscription $resolvedSubscription = null;

    private ?int $resolvedCategory = null;

    protected $fillable = [
        'user_id', 'name', 'grade_id', 'school_id', 'school_name_other',
        'sub_district_id', 'district_id', 'state_id',
        'exam_category_id', 'exam_category_locked',
        'medium_preference', 'dob', 'gender', 'avatar', 'status', 'is_default',
    ];

    /**
     * Declared so a freshly created student carries these in memory too - observers
     * and resources must never read an attribute the insert has not returned.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'exam_category_locked' => false,
        'medium_preference' => 'ml',
        'status' => 'active',
        'is_default' => false,
        'points_total' => 0,
        'xp_total' => 0,
        'level' => 1,
        'stars' => 0,
        'coins' => 0,
        'streak_current' => 0,
        'streak_best' => 0,
        'total_answered' => 0,
        'total_correct' => 0,
        'total_wrong' => 0,
        'total_time_ms' => 0,
    ];

    protected function casts(): array
    {
        return [
            'medium_preference' => Medium::class,
            'status' => UserStatus::class,
            'exam_category_locked' => 'boolean',
            'is_default' => 'boolean',
            'dob' => 'date',
            'last_activity_date' => 'date',
            'last_daily_reward_at' => 'datetime',
            'last_active_at' => 'datetime',
            'points_total' => 'integer',
            'xp_total' => 'integer',
            'level' => 'integer',
            'stars' => 'integer',
            'coins' => 'integer',
            'streak_current' => 'integer',
            'streak_best' => 'integer',
            'total_answered' => 'integer',
            'total_correct' => 'integer',
            'total_wrong' => 'integer',
            'total_time_ms' => 'integer',
            'accuracy' => 'decimal:2',
        ];
    }

    /** The account this student belongs to. */
    /** @return BelongsTo<User, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * The sign-ins acting as this child, each one a phone or browser.
     *
     * @return HasMany<StudentAccessToken, $this>
     */
    public function accessTokens(): HasMany
    {
        return $this->hasMany(StudentAccessToken::class);
    }

    /**
     * Which apps the child is signed in on, the last used first, each once.
     *
     * @return Collection<int, DevicePlatform>
     */
    public function appPlatforms(): Collection
    {
        return $this->accessTokens
            ->sortByDesc(fn (StudentAccessToken $token) => $token->last_used_at ?? $token->created_at)
            ->map(fn (StudentAccessToken $token): ?DevicePlatform => $token->clientDevice()->platform)
            ->filter()
            ->unique()
            ->values()
            ->toBase();
    }

    /**
     * The highest class whose questions, sets and daily quiz this student may be
     * served, or null for no class limit at all.
     *
     * Null when their exam category does not use classes (PSC, CAT): the class
     * they may still have on record - kept so switching back finds it - says
     * nothing about what they are preparing for. Otherwise their class number,
     * or 0 with no class yet, which leaves only questions pitched at no class.
     */
    public function classLimit(): ?int
    {
        if (! ExamCategory::usesGrades($this->exam_category_id)) {
            return null;
        }

        return $this->grade_id === null ? 0 : (int) $this->grade?->number;
    }

    /**
     * Students a question group is meant for: its exam category, its medium, and
     * its class or above - QuestionGroupController's gate, asked the other way
     * round. Whether the group is live is the caller's question.
     *
     * @param  Builder<Student>  $query
     * @return Builder<Student>
     */
    public function scopeWhoMayOpen(Builder $query, QuestionGroup $group): Builder
    {
        ExamCategory::narrow($query, 'students.exam_category_id', $group->exam_category_id);
        $query->where('students.medium_preference', $group->medium);

        // No class limit in a category without classes (PSC, CAT).
        if ($group->grade_id === null || ! ExamCategory::usesGrades($group->exam_category_id)) {
            return $query;
        }

        $grade = $group->grade;

        return $grade === null || ! $grade->is_active
            ? $query->whereRaw('1 = 0')
            : $query->whereHas('grade', fn (Builder $q) => $q->where('number', '>=', $grade->number));
    }

    /** @return BelongsTo<Grade, $this> */
    public function grade(): BelongsTo
    {
        return $this->belongsTo(Grade::class);
    }

    /** @return BelongsTo<School, $this> */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    /** @return BelongsTo<SubDistrict, $this> */
    public function subDistrict(): BelongsTo
    {
        return $this->belongsTo(SubDistrict::class);
    }

    /** @return BelongsTo<District, $this> */
    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    /** @return BelongsTo<State, $this> */
    public function state(): BelongsTo
    {
        return $this->belongsTo(State::class);
    }

    /** @return BelongsTo<ExamCategory, $this> */
    public function examCategory(): BelongsTo
    {
        return $this->belongsTo(ExamCategory::class);
    }

    /**
     * Every subscription this student has held - one per exam category they have
     * been in. What they may do NOW is currentSubscription().
     *
     * @return HasMany<Subscription, $this>
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * The subscription for the exam category this student is in now, or null
     * (lapsed). Remembered on the instance so a request asking several times
     * pays for one query; forgetSubscription() after changing it.
     *
     * Deliberately not an eager-loadable relation: the row depends on this
     * student's own category, which a relation eager-loaded across many students
     * cannot see. Lists load `subscriptions` and call this, which reads them.
     */
    public function currentSubscription(): ?Subscription
    {
        $categoryId = $this->exam_category_id;

        // A class change on this same instance moves the student to another
        // category, and so to another row.
        if ($this->subscriptionResolved && $this->resolvedCategory === $categoryId) {
            return $this->resolvedSubscription;
        }

        $subscription = $this->relationLoaded('subscriptions')
            ? $this->subscriptions
                ->filter(fn (Subscription $s): bool => $s->exam_category_id === $categoryId)
                ->sortByDesc('id')
                ->first()
            : $this->subscriptions()
                ->where(fn ($q) => $categoryId === null
                    ? $q->whereNull('exam_category_id')
                    : $q->where('exam_category_id', $categoryId))
                ->with(['plan', 'price'])
                ->latest('id')
                ->first();

        $this->resolvedSubscription = $subscription;
        $this->resolvedCategory = $categoryId;
        $this->subscriptionResolved = true;

        return $subscription;
    }

    public function forgetSubscription(): void
    {
        $this->subscriptionResolved = false;
        $this->resolvedSubscription = null;
    }

    /** @return HasMany<QuestionResponse, $this> */
    public function responses(): HasMany
    {
        return $this->hasMany(QuestionResponse::class);
    }

    /** @return HasMany<UserQuestionState, $this> */
    public function questionStates(): HasMany
    {
        return $this->hasMany(UserQuestionState::class);
    }

    /**
     * Pivot casts are declared here because they are not inherited from the model:
     * without them earned_at arrives as a raw string.
     *
     * @return BelongsToMany<Badge, $this>
     */
    public function badges(): BelongsToMany
    {
        return $this->belongsToMany(Badge::class, 'badge_student')
            ->withPivot(['progress', 'earned_at'])
            ->withCasts(['earned_at' => 'datetime', 'progress' => 'integer'])
            ->withTimestamps();
    }

    /** @return HasMany<RewardClaim, $this> */
    public function rewardClaims(): HasMany
    {
        return $this->hasMany(RewardClaim::class);
    }

    /**
     * The school this student attends, however it was recorded - one picked from
     * the master list, or a name typed because theirs was not listed.
     */
    public function schoolLabel(): ?string
    {
        return $this->school_id !== null
            ? $this->school->name_en
            : $this->school_name_other;
    }

    /**
     * What sign-up now requires but this student, made before it did, lacks.
     * The app holds the child on a "complete your profile" screen until it is
     * empty. Keys: `gender`, `district` (the district and sub-district) and
     * `school` (one from the list, or a typed name).
     *
     * @return list<string>
     */
    public function missingProfile(): array
    {
        return array_values(array_filter([
            blank($this->gender) ? 'gender' : null,
            $this->district_id === null || $this->sub_district_id === null ? 'district' : null,
            $this->school_id === null && blank($this->school_name_other) ? 'school' : null,
        ]));
    }
}
