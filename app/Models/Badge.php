<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasActiveFlag;
use App\Models\Concerns\HasOrdering;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * An achievement. `criteria` is JSON read by EvaluateBadges, so what a badge takes
 * is data - a new badge is a row, not a deploy.
 *
 * @property array{type: string, value?: int|float, subject_code?: string} $criteria
 * @property \Illuminate\Database\Eloquent\Relations\Pivot|null $pivot
 */
final class Badge extends BaseModel
{
    use HasActiveFlag;
    use HasOrdering;

    protected $fillable = ['code', 'name', 'description', 'icon', 'criteria', 'order', 'is_active'];

    /** @var list<string> */
    protected array $translatable = ['name', 'description'];

    protected function casts(): array
    {
        return [
            'criteria' => 'array',
            'order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsToMany<Student, $this> */
    public function students(): BelongsToMany
    {
        return $this->belongsToMany(Student::class, 'badge_student')
            ->withPivot(['progress', 'earned_at']);
    }

    /** The number the student has to reach for this badge. */
    public function target(): int
    {
        return (int) ($this->criteria['value'] ?? 0);
    }
}
