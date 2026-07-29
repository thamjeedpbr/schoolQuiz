<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;

/**
 * A student as they appear to OTHER students, on a leaderboard.
 *
 * Deliberately minimal: no email, no phone, no date of birth. A public board is
 * not a place to expose a child's contact details.
 */
final class StudentSummaryResource extends BaseApiResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            'avatar' => $this->resource->avatar,
            'grade' => $this->whenLoaded('grade', fn (): ?int => $this->resource->grade?->number),
            'school' => $this->whenLoaded('school', fn (): ?string => $this->resource->school?->name_en),
            'exam_category' => $this->whenLoaded('examCategory', fn (): ?string => $this->resource->examCategory?->code),
        ];
    }
}
