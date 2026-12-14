<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\SupportSender;
use App\Models\SupportMessage;
use Illuminate\Http\Request;

/**
 * One message in a help desk thread, as the student app shows it. An
 * administrator is always shown as "Help desk", never by name.
 *
 * @property SupportMessage $resource
 */
final class SupportMessageResource extends BaseApiResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'sender' => $this->resource->sender->value,
            'is_mine' => $this->resource->sender === SupportSender::Student,
            'message' => $this->resource->body,
            'attachments' => $this->resource->attachmentUrls(),
            'created_at' => $this->date('created_at'),
        ];
    }
}
