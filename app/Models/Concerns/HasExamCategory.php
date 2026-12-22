<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\ExamCategory;
use Illuminate\Database\Eloquent\Builder;

/**
 * Content that belongs to one exam category - subjects, topics, levels,
 * banners. Each category is its own world (docs/exam-tracks-plan.md), so a
 * student is only ever shown their own category's rows.
 */
trait HasExamCategory
{
    /**
     * Rows of one exam category, and no other. Null means the default
     * category; see ExamCategory::narrow().
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeInExamCategory(Builder $query, ?int $categoryId): Builder
    {
        return ExamCategory::narrow($query, $this->qualifyColumn('exam_category_id'), $categoryId);
    }
}
