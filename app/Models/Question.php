<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ContentStatus;
use App\Enums\Difficulty;
use App\Enums\Medium;
use App\Enums\QuestionType;
use App\Models\Concerns\HasContentStatus;
use App\Support\AppSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * One question, written in one medium - or in none.
 *
 * The Malayalam and English versions of the same question are separate rows.
 * `translation_group_id` links them when they are a pair, so a student who has
 * already answered one is never served the other.
 *
 * A NULL medium means "any medium": content with no language in it, like
 * "7 x 8 = ?" with numeric options, which reads identically to both children.
 * Those are served to everybody and must never be given a translation twin -
 * they already are both languages.
 *
 * @property int $id
 * @property Medium|null $medium
 * @property string|null $translation_group_id
 * @property QuestionType $type
 * @property Difficulty $difficulty
 * @property ContentStatus $status
 * @property string $body
 * @property string|null $explanation
 * @property bool $show_explanation
 * @property array<string, mixed>|null $payload
 * @property int|null $points
 * @property CarbonImmutable|null $verified_at
 * @property CarbonImmutable|null $approved_at
 * @property CarbonImmutable|null $first_live_at when it could first be served; set once (QuestionObserver)
 */
final class Question extends BaseModel implements HasMedia
{
    use HasContentStatus;
    use InteractsWithMedia;

    /** The picture shown with an image-identification question. */
    public const IMAGE = 'question';

    protected $fillable = [
        'medium', 'translation_group_id',
        'grade_id', 'subject_id', 'topic_id', 'exam_category_id', 'level_id',
        'type', 'difficulty', 'body', 'payload', 'explanation', 'show_explanation',
        'points', 'status', 'is_premium', 'is_general', 'year', 'source', 'tags',
        'created_by', 'approved_by', 'approved_at',
    ];

    /**
     * What the question bank listing may be narrowed and ordered by.
     *
     * @var array{filters?: list<string>, sorts?: list<string>, includes?: list<string>, default_sort?: string}
     */
    protected array $filterable = [
        'filters' => [
            'scope:search', 'medium', 'status', 'type', 'difficulty',
            'grade_id', 'subject_id', 'topic_id', 'exam_category_id', 'level_id', 'year',
            'is_general',
        ],
        'sorts' => ['id', 'created_at', 'difficulty', 'year', 'served_count', 'wrong_count'],
        'includes' => ['grade', 'subject', 'topic', 'examCategory', 'level', 'options'],
        // Newest first: an editor is nearly always looking for what they just added.
        'default_sort' => '-id',
    ];

    protected function casts(): array
    {
        return [
            'medium' => Medium::class,
            'type' => QuestionType::class,
            'difficulty' => Difficulty::class,
            'status' => ContentStatus::class,
            'payload' => 'array',
            'tags' => 'array',
            'is_premium' => 'boolean',
            'is_general' => 'boolean',
            'show_explanation' => 'boolean',
            'points' => 'integer',
            'year' => 'integer',
            'approved_at' => 'datetime',
            'verified_at' => 'datetime',
            'first_live_at' => 'datetime',
            'served_count' => 'integer',
            'correct_count' => 'integer',
            'wrong_count' => 'integer',
            'avg_time_ms' => 'integer',
        ];
    }

    /**
     * The explanation a student may see after answering, or null.
     *
     * Two switches, both required: the site-wide one under Settings (off until
     * an administrator turns it on) and this question's own `show_explanation`
     * (on unless an editor unticks it). The answer endpoints use this and never
     * read `explanation` directly.
     */
    public function explanationForStudent(): ?string
    {
        if (! $this->show_explanation || ! AppSettings::showAnswerExplanations()) {
            return null;
        }

        return $this->explanation;
    }

    /**
     * One image per question, replaced rather than appended - a question has a
     * picture or it does not, and a second upload means "use this one instead".
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::IMAGE)
            ->singleFile()
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp']);
    }

    /** The image URL, or null when the question has none. */
    public function imageUrl(): ?string
    {
        $url = $this->getFirstMediaUrl(self::IMAGE);

        return $url === '' ? null : $url;
    }

    /** @return HasMany<QuestionOption, $this> */
    public function options(): HasMany
    {
        return $this->hasMany(QuestionOption::class)->orderBy('order');
    }

    /** @return HasMany<QuestionOption, $this> */
    public function correctOptions(): HasMany
    {
        return $this->options()->where('is_correct', true);
    }

    /**
     * Every student's state for this question - the relation the feed anti-joins
     * against to exclude retired and reserved questions.
     *
     * @return HasMany<UserQuestionState, $this>
     */
    public function studentStates(): HasMany
    {
        return $this->hasMany(UserQuestionState::class);
    }

    /** @return HasMany<QuestionResponse, $this> */
    public function responses(): HasMany
    {
        return $this->hasMany(QuestionResponse::class);
    }

    /** @return BelongsTo<Grade, $this> */
    public function grade(): BelongsTo
    {
        return $this->belongsTo(Grade::class);
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    /** @return BelongsTo<Topic, $this> */
    public function topic(): BelongsTo
    {
        return $this->belongsTo(Topic::class);
    }

    /** @return BelongsTo<ExamCategory, $this> */
    public function examCategory(): BelongsTo
    {
        return $this->belongsTo(ExamCategory::class);
    }

    /**
     * The level this question is pinned to, if any.
     *
     * Null means any level, and is the overwhelming majority. See the column's
     * migration for why a set level is an exact match rather than a floor.
     *
     * @return BelongsTo<Level, $this>
     */
    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class);
    }

    /**
     * The curated groups this question appears in, if any.
     *
     * Membership says nothing about whether the question also stands on its own
     * in the feed - that is `is_general`, and it is set deliberately rather than
     * inferred from being in a group.
     *
     * @return BelongsToMany<QuestionGroup, $this>
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(QuestionGroup::class, 'question_group_question')
            ->withPivot('order')
            ->withTimestamps();
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Who checked the wording and the answer key. Not who published it - that
     * is `approved_by`.
     *
     * @return BelongsTo<User, $this>
     */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /**
     * Who published it (`approved_by`), as opposed to who checked it.
     *
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * Whether this question arrived recently, and after this student did.
     *
     * The second half matters: to a child who joined today the whole bank is
     * unseen, and calling all of it new would double the XP of everything.
     */
    public function isNewTo(Student $student): bool
    {
        return $this->first_live_at !== null && $this->first_live_at->greaterThan(self::newSince($student));
    }

    /** @param  Builder<Question>  $query */
    public function scopeNewTo(Builder $query, Student $student): void
    {
        $query->where('questions.first_live_at', '>', self::newSince($student));
    }

    private static function newSince(Student $student): CarbonImmutable
    {
        $window = CarbonImmutable::now()->subDays((int) config('quiz.feed.new_question_days'));
        $joined = $student->created_at === null ? $window : CarbonImmutable::instance($student->created_at);

        return $joined->greaterThan($window) ? $joined : $window;
    }

    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }

    /**
     * What a student may be served: published AND verified.
     *
     * Overrides the HasContentStatus scope for questions only - a banner or a
     * set has no answer key to check. Every student-facing path goes through
     * this one scope (the feed, revision, sets, the daily quiz, the subject
     * tiles), so the rule cannot be missed by one of them. Publishing and
     * verifying are separate decisions by design: an admin can publish a batch
     * and it still waits until somebody has checked each answer.
     *
     * @param  Builder<Question>  $query
     * @return Builder<Question>
     */
    public function scopeServable(Builder $query): Builder
    {
        return $query
            ->where('questions.status', ContentStatus::Active)
            ->whereNotNull('questions.verified_at');
    }

    /**
     * Whether this question may be removed for good rather than archived.
     *
     * Only one that has never mattered to anybody: not published, not verified,
     * never answered by a student, and in no daily quiz. Every table pointing at
     * a question cascades on delete, so this check is the only thing standing
     * between a mis-click and a student's answer history losing rows - archive
     * is the tool for anything that has been used.
     */
    public function isPermanentlyDeletable(): bool
    {
        if ($this->status === ContentStatus::Active || $this->verified_at !== null) {
            return false;
        }

        // The listing preloads both flags (see withUsageFlags) so a page of two
        // hundred rows is not four hundred extra queries; anywhere else asks.
        $loaded = $this->getAttributes();

        $answered = array_key_exists('has_answers', $loaded)
            ? (bool) $loaded['has_answers']
            : $this->responses()->exists();

        $inDailyQuiz = array_key_exists('in_daily_quiz', $loaded)
            ? (bool) $loaded['in_daily_quiz']
            : DB::table('daily_quiz_question')->where('question_id', $this->id)->exists();

        return ! $answered && ! $inDailyQuiz;
    }

    /**
     * Adds `has_answers` and `in_daily_quiz` to each row, for
     * isPermanentlyDeletable() on a listing.
     *
     * @param  Builder<Question>  $query
     * @return Builder<Question>
     */
    public function scopeWithUsageFlags(Builder $query): Builder
    {
        return $query
            ->withExists('responses as has_answers')
            ->selectRaw(
                'exists(select 1 from daily_quiz_question where daily_quiz_question.question_id = questions.id) as in_daily_quiz',
            );
    }

    /**
     * The same question in the other medium, when the two have been linked.
     *
     * @return HasMany<Question, $this>
     */
    public function translations(): HasMany
    {
        return $this->hasMany(self::class, 'translation_group_id', 'translation_group_id')
            ->whereKeyNot($this->getKey());
    }

    /**
     * Questions a student of this medium may be served.
     *
     * @param  Builder<Question>  $query
     * @return Builder<Question>
     */
    public function scopeForMedium(Builder $query, Medium $medium): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereNull('medium')
            ->orWhere('medium', $medium));
    }

    /**
     * Questions the feed could serve this student, ignoring what they have
     * already answered.
     *
     * The same eligibility as ServeQuestions::pool() - live, their medium or
     * none, their class or below or none, general rather than group-only, and
     * premium only when the plan includes it, and pinned to no level or to the
     * one they are on. Used to decide which subjects a
     * child is shown: a subject tile that opens onto "no questions" is a
     * broken promise. Answer history is left out on purpose - a subject the
     * child has finished still has revision to offer.
     *
     * @param  Builder<Question>  $query
     * @return Builder<Question>
     */
    public function scopeAvailableTo(Builder $query, Student $student, bool $premium): Builder
    {
        // No class yet means class 0: only questions pitched at no class. Null
        // in a category without classes: no class limit at all.
        $classLimit = $student->classLimit();

        return $query
            ->servable()
            ->inExamCategory($student->exam_category_id)
            ->forMedium($student->medium_preference)
            ->when($classLimit !== null, fn (Builder $query) => $query->where(fn (Builder $q) => $q
                ->whereNull('questions.grade_id')
                ->orWhereIn('questions.grade_id', Grade::query()->where('number', '<=', $classLimit)->select('id'))))
            ->where('questions.is_general', true)
            ->where(fn (Builder $q) => $q
                ->whereNull('questions.level_id')
                ->orWhereIn('questions.level_id', Level::query()
                    ->inExamCategory($student->exam_category_id)
                    ->where('level_number', $student->level)
                    ->select('id')))
            ->when(! $premium, fn (Builder $q) => $q->where('questions.is_premium', false));
    }

    /**
     * Questions of one exam category, and no other - how every path that hands
     * questions to a student keeps the tracks apart. Null means the default
     * category; see ExamCategory::narrow().
     *
     * @param  Builder<Question>  $query
     * @return Builder<Question>
     */
    public function scopeInExamCategory(Builder $query, ?int $categoryId): Builder
    {
        return ExamCategory::narrow($query, 'questions.exam_category_id', $categoryId);
    }

    /**
     * Questions that practise one exam: tagged with it, or untagged and written
     * for one of its classes.
     *
     * @param  Builder<Question>  $query
     * @return Builder<Question>
     */
    public function scopeForExamCategory(Builder $query, int $categoryId): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('questions.exam_category_id', $categoryId)
            ->orWhere(fn (Builder $untagged) => $untagged
                ->whereNull('questions.exam_category_id')
                ->whereIn('questions.grade_id', DB::table('exam_category_grade')
                    ->where('exam_category_id', $categoryId)
                    ->select('grade_id'))));
    }

    /**
     * Free-text search across the bank, for the admin listing.
     *
     * Matches the question text and its explanation - an editor looking for "കടൽ"
     * usually remembers the wording, not the id.
     *
     * @param  Builder<Question>  $query
     * @return Builder<Question>
     */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $term = trim($term);

        if ($term === '') {
            return $query;
        }

        return $query->where(function (Builder $q) use ($term): void {
            $q->where('body', 'like', "%{$term}%")
                ->orWhere('explanation', 'like', "%{$term}%");
        });
    }

    /**
     * Cumulative class eligibility: a class-6 student gets classes 1-6.
     *
     * @param  Builder<Question>  $query
     * @return Builder<Question>
     */
    public function scopeForGradeUpTo(Builder $query, int $gradeNumber): Builder
    {
        return $query->whereHas(
            'grade',
            fn (Builder $q) => $q->where('number', '<=', $gradeNumber)->where('is_active', true),
        );
    }

    /** Points awarded for a correct first answer. */
    public function pointsValue(): int
    {
        return $this->points ?? $this->difficulty->points();
    }

    /**
     * Marks this question and another as the same question in two mediums, so a
     * student who answers one is never served the other.
     */
    public function linkTranslation(self $other): void
    {
        $group = $this->translation_group_id
            ?? $other->translation_group_id
            ?? (string) Str::uuid();

        $this->forceFill(['translation_group_id' => $group])->save();
        $other->forceFill(['translation_group_id' => $group])->save();
    }

    /**
     * Every question in this one's translation group, including itself. Used when
     * recording an answer, so the whole group retires together.
     *
     * @return list<int>
     */
    public function translationGroupIds(): array
    {
        if ($this->translation_group_id === null) {
            return [$this->getKey()];
        }

        return self::query()
            ->where('translation_group_id', $this->translation_group_id)
            ->pluck('id')
            ->all();
    }
}
