<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * For lookup tables carrying a boolean is_active column.
 */
trait HasActiveFlag
{
    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function activate(): bool
    {
        return $this->forceFill(['is_active' => true])->save();
    }

    public function deactivate(): bool
    {
        return $this->forceFill(['is_active' => false])->save();
    }
}
