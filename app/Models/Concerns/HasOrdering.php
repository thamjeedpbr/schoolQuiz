<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * For tables with a manual `order` column driving display sequence.
 */
trait HasOrdering
{
    public function scopeOrdered(Builder $query, string $direction = 'asc'): Builder
    {
        return $query->orderBy('order', $direction)->orderBy('id');
    }
}
