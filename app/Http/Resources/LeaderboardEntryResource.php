<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;

final class LeaderboardEntryResource extends BaseApiResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'rank' => $this->resource->rank,
            'points' => $this->resource->points,
            'answered' => $this->resource->answered,
            'correct' => $this->resource->correct,
            'accuracy' => (float) $this->resource->accuracy,
            'student' => new StudentSummaryResource($this->whenLoaded('student')),
            // Lets the app highlight the row without comparing ids itself.
            'is_me' => $this->resource->student_id === \App\Support\CurrentStudent::tryFrom($request)?->id,
        ];
    }
}
