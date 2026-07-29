<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasActiveFlag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A school class, 1 to 10.
 *
 * `number` rather than `id` is what the feed compares against: a student in class 6
 * is served questions from every class with number <= 6.
 */
final class Grade extends BaseModel
{
    use HasActiveFlag;

    protected $fillable = ['number', 'name', 'is_active'];

    /** @var list<string> */
    protected array $translatable = ['name'];

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsToMany<Subject, $this> */
    public function subjects(): BelongsToMany
    {
        return $this->belongsToMany(Subject::class)->withPivot('order');
    }

    /** @return BelongsToMany<ExamCategory, $this> */
    public function examCategories(): BelongsToMany
    {
        return $this->belongsToMany(ExamCategory::class, 'exam_category_grade');
    }

    /**
     * Every class at or below this one - the feed's eligibility rule.
     *
     * @param  Builder<Grade>  $query
     * @return Builder<Grade>
     */
    public function scopeUpTo(Builder $query, int $number): Builder
    {
        return $query->where('number', '<=', $number);
    }

    /** @return list<int> class ids a student of this class may be served from */
    public static function idsUpTo(int $number): array
    {
        return self::query()->active()->upTo($number)->pluck('id')->all();
    }
}
