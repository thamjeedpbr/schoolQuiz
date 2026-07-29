<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;

/**
 * Shared shape for states, districts and sub-districts - all three are the same
 * code/name pair, so they share one resource rather than three identical ones.
 */
final class GeoResource extends BaseApiResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'code' => $this->resource->code,
            'name_en' => $this->resource->name_en,
            'name_ml' => $this->resource->name_ml,
        ];
    }
}
