<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\BannerLayout;
use App\Models\Banner;
use Illuminate\Http\Request;

/**
 * A home-screen banner as the app receives it: words already resolved to one
 * language, the picture as a URL, and a link the client decides how to open.
 *
 * `layout` is the one thing here that touches how it is drawn, and it is not a
 * style: two named modes the app implements itself. `card` is the house layout -
 * the app paints it and sets the words. `image` says the picture IS the banner,
 * for designed artwork that cannot be rebuilt from a heading and a button; the
 * app then draws the picture and the link and ignores the rest.
 *
 * Still no colour, size or position anywhere in the payload. A banner that could
 * carry its own styling is a banner that can make the home screen look like
 * somebody else's product.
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
            // Downgraded when there is no picture to show - see Banner::isFullImage.
            'layout' => $this->resource->isFullImage()
                ? BannerLayout::Image->value
                : BannerLayout::Card->value,
            'image_url' => $this->media(Banner::IMAGE),
            // A name the app draws itself, not styling. Unknown to it: plays nothing.
            'tap_animation' => $this->resource->tap_animation?->value,
        ];
    }
}
