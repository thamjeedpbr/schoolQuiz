<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\SupportTicket;
use App\Support\Locale;
use Illuminate\Http\Request;

/**
 * A help desk conversation. The list carries no messages; the single ticket
 * (`GET support/tickets/{id}`) carries all of them, oldest first.
 *
 * @property SupportTicket $resource
 */
final class SupportTicketResource extends BaseApiResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $ticket = $this->resource;

        return [
            'id' => $ticket->id,
            'category' => $ticket->category->value,
            'status' => $ticket->status->value,
            'status_label' => Locale::pick($ticket->status->studentLabel()),
            // False once closed - the app hides the reply box and offers a new
            // conversation instead.
            'can_reply' => $ticket->status->value !== 'closed',
            'question_id' => $ticket->question_id,
            'subject' => $ticket->relationLoaded('subject') ? $ticket->subject?->translate('name') : null,
            'last_message' => $ticket->last_message_preview,
            'last_message_at' => $this->date('last_message_at'),
            'has_unread_reply' => $ticket->unread_by_student,
            'created_at' => $this->date('created_at'),
            'messages' => $this->when(
                $ticket->relationLoaded('messages'),
                fn () => SupportMessageResource::collection($ticket->messages),
            ),
        ];
    }
}
