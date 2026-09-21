<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\Feature;
use App\Support\CurrentSubscription;
use Illuminate\Http\Request;

/**
 * The account - credentials and the children under it. Nothing about learning
 * lives here; that all belongs to the student.
 */
final class UserResource extends BaseApiResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            'email' => $this->resource->email,
            'phone' => $this->resource->phone,
            'status' => $this->resource->status?->value,
            'students' => StudentResource::collection($this->whenLoaded('students')),
            // What this account may use right now - the app draws a lock on
            // everything else. The server still refuses a locked feature with
            // FEATURE_LOCKED; this list only saves a child the wasted tap.
            'features' => array_map(
                fn (Feature $feature): string => $feature->value,
                CurrentSubscription::featuresFor($this->resource),
            ),
        ];
    }
}
