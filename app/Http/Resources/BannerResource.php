<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Banner;
use Illuminate\Http\Request;

/**
 * A home-screen banner as the app receives it: words already resolved to one
 * language, the picture as a URL, and a link the client decides how to open.
 *
 * Deliberately no colour, size or layout: the card is drawn by the app in the
 * house palette. A banner that could carry its own styling is a banner that can
 * make the home screen look like somebody else's product.
 */
final class BannerResource extends BaseApiResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'tag' => $this->tr('tag'),
            'title' => $this->tr('title'),
            'subtitle' => $this->tr('subtitle'),
            'cta_label' => $this->tr('cta_label'),
            'link_url' => $this->resource->link_url,
            'image_url' => $this->media(Banner::IMAGE),
        ];
    }
}
