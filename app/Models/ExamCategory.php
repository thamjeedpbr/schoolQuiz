<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasActiveFlag;
use App\Models\Concerns\HasOrdering;
use App\Support\ExamCategoryCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An exam a student is preparing for - LSS, USS, NMMS, or anything an admin adds
 * later.
 *
 * A category is defined purely by the classes ticked against it, so "students in
 * class 4 and below prepare for LSS" is a row in exam_category_grade, never a
 * condition in code. Changing the pattern is an admin action.
 *
 * @property array<string, mixed>|null $daily_quiz_rules
 * @property-read Collection<int, Grade> $grades
 */
final class ExamCategory extends BaseModel
{
    use HasActiveFlag;
    use HasOrdering;

    protected $fillable = [
        'code', 'name', 'short_name', 'description', 'icon', 'order', 'is_active', 'is_published', 'in_timed_quiz',
        'uses_grades', 'daily_quiz_rules',
    ];

    /** @var list<string> */
    protected array $translatable = ['name', 'description'];

    protected function casts(): array
    {
        return [
            'order' => 'integer',
            'is_active' => 'boolean',
            'in_timed_quiz' => 'boolean',
            'is_published' => 'boolean',
            'uses_grades' => 'boolean',
            'daily_quiz_rules' => 'array',
        ];
    }

    protected static function booted(): void
    {
        // Which category is the default can change with any save.
        self::saved(fn () => app(ExamCategoryCache::class)->forget());
        self::deleted(fn () => app(ExamCategoryCache::class)->forget());
    }

    /**
     * The classes that make up this category - the whole rule, as data.
     *
     * @return BelongsToMany<Grade, $this>
     */
    public function grades(): BelongsToMany
    {
        return $this->belongsToMany(Grade::class, 'exam_category_grade');
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * The category a row without one belongs to: the active category with the
     * lowest `order` (LSS). Also what the admin panel starts on.
     */
    public static function defaultId(): ?int
    {
        return app(ExamCategoryCache::class)->defaultId();
    }

    /**
     * Whether a category asks for a class (LSS, USS, NMMS) or not (PSC, CAT).
     *
     * Without classes no class is asked for at sign-up, nothing served is limited
     * by class, and there is no class leaderboard. Null means the default category.
     */
    public static function usesGrades(?int $categoryId): bool
    {
        return app(ExamCategoryCache::class)->usesGrades($categoryId);
    }

    /**
     * The exam category a student's leaderboards are kept under.
     *
     * Every board a student is ranked on is their own category's - an LSS child
     * is never ranked against a PSC candidate. No category means the default
     * one; with no categories at all it is 0, the board of everybody.
     */
    public static function boardId(?int $categoryId): int
    {
        return $categoryId ?? self::defaultId() ?? 0;
    }

    /**
     * Narrows a query to the rows of one exam category - the wall between tracks.
     *
     * A null category (a student, or a row, that has none) means the default
     * category. Rows with no category are the default category's too, never
     * "every category": until the column is NOT NULL (docs/exam-tracks-plan.md)
     * an untagged question is an LSS question, as the database default says.
     * With no categories at all, only untagged rows match.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function narrow(Builder $query, string $column, ?int $categoryId): Builder
    {
        $default = self::defaultId();
        $categoryId ??= $default;

        if ($categoryId === null) {
            return $query->whereNull($column);
        }

        return $query->where(fn (Builder $q) => $q
            ->where($column, $categoryId)
            ->when($categoryId === $default, fn (Builder $q) => $q->orWhereNull($column)));
    }

    /**
     * Whether a row tagged `$rowCategoryId` belongs to category `$categoryId` -
     * narrow() for one row already in hand, with the same reading of null.
     */
    public static function holds(?int $categoryId, ?int $rowCategoryId): bool
    {
        $default = self::defaultId();
        $categoryId ??= $default;

        return $rowCategoryId === $categoryId
            || ($rowCategoryId === null && $categoryId === $default);
    }

    /**
     * The category a student in this class belongs to.
     *
     * Where a class has been ticked against several categories, the lowest `order`
     * wins - that column is the priority tie-breaker, so overlapping categories are
     * allowed without becoming ambiguous.
     */
    public static function forGrade(?int $gradeId): ?self
    {
        if ($gradeId === null) {
            return null;
        }

        return self::query()
            ->active()
            ->whereHas('grades', fn (Builder $q) => $q->whereKey($gradeId))
            ->ordered()
            ->first();
    }
}
