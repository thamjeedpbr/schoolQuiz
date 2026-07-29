<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

final class BadgeResource extends BaseApiResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $pivot = $this->resource->pivot ?? null;
        $target = $this->resource->target();
        $progress = (int) ($pivot->progress ?? 0);

        // Pivot columns do not inherit the model's casts, so earned_at can arrive
        // as a raw string; normalise rather than assume.
        $earnedAt = $pivot?->earned_at;
        $earnedAt = $earnedAt === null ? null : CarbonImmutable::parse($earnedAt);

        return [
            'id' => $this->resource->id,
            'code' => $this->resource->code,
            'name' => $this->whenAdmin('name'),
            'description' => $this->whenAdmin('description'),
            'icon' => $this->resource->icon,

            'target' => $target,
            'progress' => min($progress, $target ?: $progress),
            // Lets the app draw the bar without doing the arithmetic itself.
            'percent' => $target > 0 ? min(100, (int) round($progress / $target * 100)) : 0,
            'earned' => $earnedAt !== null,
            'earned_at' => $earnedAt?->toIso8601String(),
        ];
    }
}
