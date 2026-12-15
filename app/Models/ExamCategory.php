<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasActiveFlag;
use App\Models\Concerns\HasOrdering;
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
 * @property-read Collection<int, Grade> $grades
 */
final class ExamCategory extends BaseModel
{
    use HasActiveFlag;
    use HasOrdering;

    protected $fillable = [
        'code', 'name', 'short_name', 'description', 'icon', 'order', 'is_active', 'is_published', 'in_timed_quiz',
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
        ];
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
