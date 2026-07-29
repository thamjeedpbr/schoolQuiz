<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;

final class TopicResource extends BaseApiResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->whenAdmin('name'),
            'subject_id' => $this->resource->subject_id,
            'grade_id' => $this->resource->grade_id,
            'parent_id' => $this->resource->parent_id,
            'order' => $this->resource->order,
        ];
    }
}
