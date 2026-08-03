<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;

final class SchoolResource extends BaseApiResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'code' => $this->resource->code,
            'name_en' => $this->resource->name_en,
            'name_ml' => $this->resource->name_ml,
            'display_name' => $this->resource->displayName(),
            'place' => $this->resource->place,
            'pincode' => $this->resource->pincode,
            'category' => $this->resource->category,
            'management' => $this->resource->management,
            'class_from' => $this->resource->class_from,
            'class_to' => $this->resource->class_to,
            'sub_district' => $this->whenLoaded('subDistrict', fn () => [
                'id' => $this->resource->subDistrict->id,
                'name_en' => $this->resource->subDistrict->name_en,
                'name_ml' => $this->resource->subDistrict->name_ml,
            ]),
            'district' => $this->whenLoaded('district', fn () => [
                'id' => $this->resource->district->id,
                'name_en' => $this->resource->district->name_en,
                'name_ml' => $this->resource->district->name_ml,
            ]),
        ];
    }
}
