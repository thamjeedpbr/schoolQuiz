<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;

final class ExamCategoryResource extends BaseApiResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'code' => $this->resource->code,
            'name' => $this->whenAdmin('name'),
            'short_name' => $this->resource->short_name,
            'description' => $this->whenAdmin('description'),
            'icon' => $this->resource->icon,
            'order' => $this->resource->order,
            'is_active' => $this->resource->is_active,
            // Registration-form availability. Separate from is_active: a category
            // can be built up with content before it is opened to sign-ups.
            'is_published' => $this->resource->is_published,
            // Whether to ask for a class. False (PSC, CAT): no class picker, no
            // class limit on what is served, and no class leaderboard.
            'uses_grades' => $this->resource->uses_grades,
            // The classes that define this category - the whole rule, as data.
            'grades' => GradeResource::collection($this->whenLoaded('grades')),
        ];
    }
}
