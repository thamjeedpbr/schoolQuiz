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
            // Account details sign-up now requires that this older account lacks.
            // Only the WhatsApp number today - see Student::missingProfile for
            // the child's side.
            'profile_missing' => blank($this->resource->phone) ? ['phone'] : [],
            'students' => StudentResource::collection($this->whenLoaded('students')),
            // What this account may use right now - the app draws a lock on
            // everything else. The server still refuses a locked feature with
            // FEATURE_LOCKED; this list only saves a child the wasted tap.
            'features' => array_map(
                fn (Feature $feature): string => $feature->value,
                CurrentSubscription::featuresFor($this->resource),
            ),
            // How many students the plan allows and how many are free, so the
            // app can hide "Add student" on a plan with no room left. The same
            // numbers RegisterStudent checks; the server still refuses with
            // STUDENT_LIMIT_REACHED whatever the app shows.
            'student_slots' => $slots = CurrentSubscription::slotsFor($this->resource),
            'student_slots_free' => max(0, $slots - $this->studentCount()),
        ];
    }

    private function studentCount(): int
    {
        return $this->resource->relationLoaded('students')
            ? $this->resource->students->count()
            : $this->resource->students()->count();
    }
}
