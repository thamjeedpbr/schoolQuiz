<?php

declare(strict_types=1);

namespace App\Http\Resources;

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
        ];
    }
}
