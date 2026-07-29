<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasActiveFlag;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class State extends BaseModel
{
    use HasActiveFlag;

    protected $fillable = ['code', 'name_en', 'name_ml', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return HasMany<District, $this> */
    public function districts(): HasMany
    {
        return $this->hasMany(District::class);
    }
}
