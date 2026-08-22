<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Enums\ContentStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * For content carrying the draft -> active -> inactive -> archived lifecycle.
 * scopeServable() is what the feed uses; nothing else may serve content.
 */
trait HasContentStatus
{
    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public function scopeStatus(Builder $query, ContentStatus $status): Builder
    {
        return $query->where('status', $status);
    }

    /**
     * The only status a student may ever be shown.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public function scopeServable(Builder $query): Builder
    {
        // Table-qualified so the scope still means something once the caller has
        // joined another table that also has a `status` column - the feed joins
        // student_question_states to find due reviews.
        return $query->where($query->getModel()->getTable().'.status', ContentStatus::Active);
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public function scopeDraft(Builder $query): Builder
    {
        return $query->where('status', ContentStatus::Draft);
    }

    public function activate(): bool
    {
        return $this->forceFill(['status' => ContentStatus::Active])->save();
    }

    public function deactivate(): bool
    {
        return $this->forceFill(['status' => ContentStatus::Inactive])->save();
    }

    public function archive(): bool
    {
        return $this->forceFill(['status' => ContentStatus::Archived])->save();
    }

    public function isServable(): bool
    {
        return $this->status->isServable();
    }
}
