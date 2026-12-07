<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\SupportSender;
use App\Enums\SupportTicketStatus;
use App\Exceptions\SupportTicketClosedException;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\SupportTicketUpdated;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Adds one message to a help desk thread, from either side, and moves the
 * ticket along with it:
 *
 *  - a student writing on a resolved ticket reopens it; on a closed one, refused
 *  - an administrator's first reply takes a new ticket to In progress
 *  - whoever did not write now has something unread, and an administrator's
 *    reply lands in the family's inbox
 */
final class PostSupportMessage
{
    /**
     * @param  list<UploadedFile>  $attachments
     */
    public function __invoke(
        SupportTicket $ticket,
        SupportSender $sender,
        ?User $author,
        ?string $body,
        array $attachments = [],
    ): SupportMessage {
        if ($sender === SupportSender::Student && $ticket->status === SupportTicketStatus::Closed) {
            throw new SupportTicketClosedException;
        }

        $message = DB::transaction(function () use ($ticket, $sender, $author, $body, $attachments): SupportMessage {
            $message = $ticket->messages()->create([
                'sender' => $sender,
                'user_id' => $author?->id,
                'body' => $body,
            ]);

            foreach ($attachments as $file) {
                $message->addMedia($file)->toMediaCollection(SupportMessage::ATTACHMENTS, SupportMessage::DISK);
            }

            $status = match (true) {
                $sender === SupportSender::Student && $ticket->status === SupportTicketStatus::Resolved => SupportTicketStatus::InProgress,
                $sender === SupportSender::Admin && $ticket->status === SupportTicketStatus::New => SupportTicketStatus::InProgress,
                default => $ticket->status,
            };

            $ticket->forceFill([
                'status' => $status,
                'resolved_at' => $status === SupportTicketStatus::Resolved ? $ticket->resolved_at : null,
                'last_message_preview' => self::preview($body, count($attachments)),
                'last_message_at' => $message->created_at,
                'unread_by_student' => $sender === SupportSender::Admin ? true : $ticket->unread_by_student,
                'unread_by_admin' => $sender === SupportSender::Student ? true : $ticket->unread_by_admin,
            ])->save();

            return $message;
        });

        if ($sender === SupportSender::Admin) {
            $ticket->loadMissing('student', 'account');
            $ticket->account?->notify(new SupportTicketUpdated($ticket, SupportTicketUpdated::REPLIED));
        }

        return $message;
    }

    private static function preview(?string $body, int $attachments): string
    {
        if (filled($body)) {
            return Str::limit(str_replace("\n", ' ', (string) $body), 150);
        }

        return $attachments === 1 ? '📷 Screenshot' : "📷 {$attachments} screenshots";
    }
}
