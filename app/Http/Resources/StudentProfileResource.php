<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;

final class StudentProfileResource extends BaseApiResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'points_total' => $this->resource->points_total,
            'xp_total' => $this->resource->xp_total,
            'level' => $this->resource->level,
            'stars' => $this->resource->stars,
            'coins' => $this->resource->coins,
            'streak_current' => $this->resource->streak_current,
            'streak_best' => $this->resource->streak_best,
            'total_answered' => $this->resource->total_answered,
            'total_correct' => $this->resource->total_correct,
            'total_wrong' => $this->resource->total_wrong,
            'accuracy' => (float) $this->resource->accuracy,
        ];
    }
}
