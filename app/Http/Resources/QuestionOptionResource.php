<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;

/**
 * An option WITH its answer key. Admin only.
 *
 * The student-facing feed uses a different resource that has no is_correct field
 * at all, so the answer cannot leak by accident.
 */
final class QuestionOptionResource extends BaseApiResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'body' => $this->resource->body,
            'is_correct' => $this->resource->is_correct,
            'order' => $this->resource->order,
        ];
    }
}
