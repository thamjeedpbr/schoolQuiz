<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;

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
            'medium_preference' => $this->resource->medium_preference?->value,
            'dob' => $this->resource->dob?->toDateString(),
            'gender' => $this->resource->gender,
            'avatar' => $this->resource->avatar,
            'status' => $this->resource->status?->value,

            'grade' => new GradeResource($this->whenLoaded('grade')),

            // Which exam board this student competes on. Derived from their class
            // unless they deliberately switched.
            'exam_category' => new ExamCategoryResource($this->whenLoaded('examCategory')),
            'exam_category_locked' => $this->resource->exam_category_locked,

            'school' => new SchoolResource($this->whenLoaded('school')),
            'school_name_other' => $this->resource->school_name_other,

            'profile' => new StudentProfileResource($this->whenLoaded('profile')),
        ];
    }
}
