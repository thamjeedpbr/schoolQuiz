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
            // `icon_url` is the uploaded picture, or null; `icon` the emoji to draw
            // without one. Two fields, as for a subject.
            'icon' => $this->resource->icon,
            'icon_url' => $this->resource->iconUrl(),

            'target' => $target,
            'progress' => min($progress, $target ?: $progress),
            // Lets the app draw the bar without doing the arithmetic itself.
            'percent' => $target > 0 ? min(100, (int) round($progress / $target * 100)) : 0,
            // The level to finish before this badge can be earned, or null.
            'after_level' => $this->resource->afterLevel(),
            // Still behind that level. Never true of a badge already earned.
            'locked' => $earnedAt === null && (bool) ($this->resource->getAttributes()['locked'] ?? false),
            'earned' => $earnedAt !== null,
            'earned_at' => $earnedAt?->toIso8601String(),
        ];
    }
}
