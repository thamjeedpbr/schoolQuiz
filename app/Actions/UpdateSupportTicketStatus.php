<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\SupportTicketStatus;
use App\Models\SupportTicket;
use App\Notifications\SupportTicketUpdated;

/**
 * An administrator moves a ticket between New, In progress, Resolved and Closed.
 * Resolving or closing tells the family, so the child knows their report was
 * dealt with even when no reply was needed.
 */
final class UpdateSupportTicketStatus
{
    public function __invoke(SupportTicket $ticket, SupportTicketStatus $status): SupportTicket
    {
        if ($ticket->status === $status) {
            return $ticket;
        }

        $ticket->forceFill([
            'status' => $status,
            'resolved_at' => $status === SupportTicketStatus::Resolved ? now() : null,
            'closed_at' => $status === SupportTicketStatus::Closed ? now() : null,
            'unread_by_student' => $status->isOpen() ? $ticket->unread_by_student : true,
        ])->save();

        if (! $status->isOpen()) {
            $ticket->loadMissing('student', 'account');
            $ticket->account?->notify(new SupportTicketUpdated(
                $ticket,
                $status === SupportTicketStatus::Resolved ? SupportTicketUpdated::RESOLVED : SupportTicketUpdated::CLOSED,
            ));
        }

        return $ticket;
    }
}
