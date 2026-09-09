<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Subject;
use Illuminate\Http\Request;

/**
 * A subject as the app receives it.
 *
 * Two icon fields, deliberately, because they are two different things and the
 * app draws them differently:
 *
 * - `icon_url` is the uploaded picture, or null. The app shows it as an image.
 * - `icon` is the older short text mark - an emoji - or null.
 *
 * Merging them into one field would mean the client sniffing whether a string is
 * a URL or a character to know how to render it, which is the kind of guess that
 * works until somebody types something unexpected into the column.
 *
 * Where both are absent the app draws the subject's first letter in a coloured
 * tile. That is a designed state, not a placeholder, so nothing here is required.
 */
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
            'icon_url' => $this->media(Subject::ICON),
            'order' => $this->resource->order,
            'is_active' => $this->resource->is_active,
        ];
    }
}
