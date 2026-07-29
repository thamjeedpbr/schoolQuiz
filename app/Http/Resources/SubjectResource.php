<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;

final class SubjectResource extends BaseApiResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'code' => $this->resource->code,
            'name' => $this->whenAdmin('name'),
            'icon' => $this->resource->icon,
            'order' => $this->resource->order,
            'is_active' => $this->resource->is_active,
        ];
    }
}
