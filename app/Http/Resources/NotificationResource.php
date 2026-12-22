<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\PushDestination;
use App\Support\Locale;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

/**
 * One inbox entry.
 *
 * Title and body are stored bilingually and resolved here, the same way every
 * other translatable label is - the row is written once and may be read by a child
 * in Malayalam and a parent in English.
 *
 * @property DatabaseNotification $resource
 */
final class NotificationResource extends BaseApiResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $data = $this->resource->data;

        return [
            'id' => $this->resource->id,
            'type' => $data['type'] ?? 'general',
            'title' => $this->pick($data['title'] ?? null),
            'body' => $this->pick($data['body'] ?? null),
            'icon' => $data['icon'] ?? null,

            // Which child this is about. Null means it concerns the account itself.
            'student_id' => $data['student_id'] ?? null,
            'student_name' => $data['student_name'] ?? null,

            // Set on help desk notifications, so tapping one opens the thread.
            'support_ticket_id' => $data['support_ticket_id'] ?? null,

            // Where a tap goes - Enums\PushDestination, and the id it needs.
            // Unknown to the app, or `notifications`: stay on the inbox.
            'destination' => $data['destination']
                ?? PushDestination::forType((string) ($data['type'] ?? ''))->value,
            'destination_id' => $data['destination_id'] ?? $data['support_ticket_id'] ?? null,

            // The children a tap may open it as: whoever is answering now if they
            // are among them, else the first. Empty: any child.
            'student_ids' => $data['student_ids']
                ?? (isset($data['student_id']) ? [$data['student_id']] : []),

            'is_read' => $this->resource->read_at !== null,
            'read_at' => $this->date('read_at'),
            'created_at' => $this->date('created_at'),
        ];
    }

    private function pick(mixed $value): ?string
    {
        return is_array($value) ? Locale::pick($value) : (is_string($value) ? $value : null);
    }
}
