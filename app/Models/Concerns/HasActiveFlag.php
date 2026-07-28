<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * For lookup tables carrying a boolean is_active column.
 */
trait HasActiveFlag
{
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
