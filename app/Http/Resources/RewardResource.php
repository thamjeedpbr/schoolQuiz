<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;

final class RewardResource extends BaseApiResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'type' => $this->resource->type->value,
            'day_index' => $this->resource->day_index,
            'name' => $this->whenAdmin('name'),
            // The uploaded picture, or null: the app then draws its own.
            'icon_url' => $this->resource->iconUrl(),
            'coins' => (int) ($this->resource->payload['coins'] ?? 0),
        ];
    }
}
