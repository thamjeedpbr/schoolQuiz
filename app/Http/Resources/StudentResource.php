<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;

/**
 * A student as their own account sees them: identity plus progress, which is what
 * the family dashboard shows for each child.
 */
final class StudentResource extends BaseApiResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            'is_default' => $this->resource->is_default,
            'medium_preference' => $this->resource->medium_preference?->value,
            'dob' => $this->resource->dob?->toDateString(),
            // Derived, never stored. An age column is correct for exactly one
            // year and then quietly wrong for the rest of the child's life.
            'age' => $this->resource->dob?->age,
            'gender' => $this->resource->gender,
            'avatar' => $this->resource->avatar,
            'status' => $this->resource->status?->value,

            'grade' => new GradeResource($this->whenLoaded('grade')),
            'exam_category' => new ExamCategoryResource($this->whenLoaded('examCategory')),
            'exam_category_locked' => $this->resource->exam_category_locked,
            'school' => new SchoolResource($this->whenLoaded('school')),
            'school_name_other' => $this->resource->school_name_other,
            'district_id' => $this->resource->district_id,
            'sub_district_id' => $this->resource->sub_district_id,
            // Details sign-up now requires that this older student lacks. The
            // app keeps the child on a "complete your profile" screen until empty.
            'profile_missing' => $this->resource->missingProfile(),

            'progress' => [
                'points_total' => $this->resource->points_total,
                'xp_total' => $this->resource->xp_total,
                'level' => $this->resource->level,
                'coins' => $this->resource->coins,
                'streak_current' => $this->resource->streak_current,
                'streak_best' => $this->resource->streak_best,
                'total_answered' => $this->resource->total_answered,
                'total_correct' => $this->resource->total_correct,
                'total_wrong' => $this->resource->total_wrong,
                'accuracy' => (float) $this->resource->accuracy,
            ],
        ];
    }
}
