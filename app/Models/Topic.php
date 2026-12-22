<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasActiveFlag;
use App\Models\Concerns\HasExamCategory;
use App\Models\Concerns\HasOrdering;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A chapter, or a sub-topic of one (parent_id). Optional on a question, but it is
 * what makes weak/strong topic analysis possible later.
 */
final class Topic extends BaseModel
{
    use HasActiveFlag;
    use HasExamCategory;
    use HasOrdering;

    protected $fillable = ['exam_category_id', 'subject_id', 'grade_id', 'parent_id', 'name', 'order', 'is_active'];

    /** @var list<string> */
    protected array $translatable = ['name'];

    protected function casts(): array
    {
        return [
            'order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    /** @return BelongsTo<Grade, $this> */
    public function grade(): BelongsTo
    {
        return $this->belongsTo(Grade::class);
    }

    /** @return BelongsTo<self, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<self, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }
}
