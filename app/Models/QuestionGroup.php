<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Medium;
use App\Enums\QuestionGroupType;
use App\Models\Concerns\HasActiveFlag;
use App\Models\Concerns\HasOrdering;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * A curated set of questions with something to read or watch first.
 *
 * A group is not a quiz in the sense the architecture rules out - it owns no
 * attempt, no paper and no score of its own. It is a pointer at questions that
 * already live in the bank, and answering one runs through RecordAnswer exactly
 * as an answer from the feed does.
 *
 * Content, not chrome: one medium per group, plain text throughout. See the
 * migration for why.
 *
 * @property QuestionGroupType $type
 * @property Medium $medium
 * @property string $name
 * @property string|null $description
 * @property string|null $reference_text
 * @property string|null $video_url
 * @property CarbonImmutable|null $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property-read Collection<int, Question> $questions
 */
final class QuestionGroup extends BaseModel implements HasMedia
{
    use HasActiveFlag;
    use HasOrdering;
    use InteractsWithMedia;

    /** The tile artwork the app draws on the home screen. */
    public const ICON = 'question-group-icon';

    /** Pictures for a read-and-answer set, shown as a carousel above the passage. */
    public const PHOTOS = 'question-group-photos';

    /** How many photos one set may carry. A carousel, not an album. */
    public const MAX_PHOTOS = 10;

    protected $fillable = [
        'type', 'medium', 'name', 'description', 'reference_text', 'video_url',
        'grade_id', 'subject_id', 'exam_category_id',
        'order', 'is_active', 'is_featured', 'starts_at', 'ends_at', 'created_by',
    ];

    /**
     * @var array{filters?: list<string>, sorts?: list<string>, includes?: list<string>, default_sort?: string}
     */
    protected array $filterable = [
        'filters' => ['type', 'medium', 'is_active', 'is_featured', 'grade_id', 'subject_id', 'exam_category_id'],
        'sorts' => ['id', 'order', 'created_at', 'name'],
        'includes' => ['grade', 'subject', 'examCategory'],
        'default_sort' => 'order',
    ];

    protected function casts(): array
    {
        return [
            'type' => QuestionGroupType::class,
            'medium' => Medium::class,
            'order' => 'integer',
            'is_active' => 'boolean',
            'is_featured' => 'boolean',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
        ];
    }

    /**
     * One icon, replaced rather than appended.
     *
     * PNG and WebP only: the app draws these as tiles against its own background,
     * so the artwork needs an alpha channel. A JPEG would arrive with a white box
     * around it.
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::ICON)
            ->singleFile()
            ->acceptsMimeTypes(['image/png', 'image/webp']);

        // Photos, by contrast, are photographs: drawn inside a frame, so a JPEG
        // is fine. Kept in upload order, which is the carousel's order.
        $this->addMediaCollection(self::PHOTOS)
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp']);
    }

    /**
     * The carousel, in order. Empty for a type that carries no photos, even if
     * some were left behind by a type change - what is not drawn is not sent.
     *
     * @return list<array{id: int, url: string}>
     */
    public function photos(): array
    {
        if (! $this->type->allowsPhotos()) {
            return [];
        }

        return $this->getMedia(self::PHOTOS)
            ->sortBy('order_column')
            ->map(fn (Media $m): array => [
                'id' => (int) $m->id,
                'url' => $m->getFullUrl(),
            ])
            ->values()
            ->all();
    }

    public function iconUrl(): ?string
    {
        $url = $this->getFirstMediaUrl(self::ICON);

        return $url === '' ? null : $url;
    }

    /**
     * The questions in this group, in the order they are asked.
     *
     * @return BelongsToMany<Question, $this>
     */
    public function questions(): BelongsToMany
    {
        return $this->belongsToMany(Question::class, 'question_group_question')
            ->withPivot('order')
            ->withTimestamps()
            ->orderByPivot('order')
            ->orderBy('questions.id');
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

    /** @return BelongsTo<ExamCategory, $this> */
    public function examCategory(): BelongsTo
    {
        return $this->belongsTo(ExamCategory::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Active *and* inside its scheduled window - what the app is actually served.
     *
     * Same rule as banners: a null bound is an open one, so a group with neither
     * date runs until somebody switches it off.
     *
     * @param  Builder<QuestionGroup>  $query
     * @return Builder<QuestionGroup>
     */
    public function scopeLive(Builder $query): Builder
    {
        $now = CarbonImmutable::now();

        return $query
            ->where('is_active', true)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $now));
    }

    /**
     * Groups of one exam category, and no other. Null means the default
     * category; see ExamCategory::narrow().
     *
     * @param  Builder<QuestionGroup>  $query
     * @return Builder<QuestionGroup>
     */
    public function scopeInExamCategory(Builder $query, ?int $categoryId): Builder
    {
        return ExamCategory::narrow($query, 'question_groups.exam_category_id', $categoryId);
    }

    /** The same rule as scopeLive, answered per row - now, or at another moment. */
    public function isLive(?CarbonImmutable $at = null): bool
    {
        $now = $at ?? CarbonImmutable::now();

        return $this->is_active
            && ($this->starts_at === null || $this->starts_at->lessThanOrEqualTo($now))
            && ($this->ends_at === null || $this->ends_at->greaterThanOrEqualTo($now));
    }

    /**
     * Groups a student in this class may be shown.
     *
     * The same rule the bank uses: their own class and every class below it, plus
     * every group with no class at all. A reading passage tagged to no class suits
     * any child, exactly as a general-knowledge question does.
     *
     * @param  Builder<QuestionGroup>  $query
     * @return Builder<QuestionGroup>
     */
    public function scopeForGradeUpTo(Builder $query, ?int $gradeNumber): Builder
    {
        if ($gradeNumber === null) {
            return $query->whereNull('grade_id');
        }

        return $query->where(fn (Builder $q) => $q
            ->whereNull('grade_id')
            ->orWhereHas('grade', fn (Builder $g) => $g
                ->where('number', '<=', $gradeNumber)
                ->where('is_active', true)));
    }
}
