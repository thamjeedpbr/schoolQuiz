<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\OpenSupportTicket;
use App\Actions\PostSupportMessage;
use App\Enums\SupportSender;
use App\Http\Requests\Support\OpenSupportTicketRequest;
use App\Http\Requests\Support\SupportMessageRequest;
use App\Http\Resources\SupportTicketResource;
use App\Models\Student;
use App\Models\SupportTicket;
use App\Support\CurrentStudent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The help desk, from the child's side: a list of their conversations, one
 * conversation, a new one, and a reply. Always available - it is not a plan
 * feature, and a lapsed family can still report a wrong question.
 *
 * Every lookup is scoped to the student on the token, so another child's
 * ticket id is simply not found. See docs/help-desk.md.
 *
 * @group Help desk
 */
final class SupportController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $tickets = $this->tickets(CurrentStudent::from($request))
            ->with('subject')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->paginate(perPage: min($request->integer('per_page', (int) config('quiz.support.per_page')), 50));

        return $this->paginated($tickets, SupportTicketResource::class);
    }

    /** The dot on the help desk button - cheap enough to poll. */
    public function unreadCount(Request $request): JsonResponse
    {
        return $this->ok([
            'unread_count' => $this->tickets(CurrentStudent::from($request))->where('unread_by_student', true)->count(),
        ]);
    }

    /**
     * Opens a conversation. Send as multipart/form-data when attaching
     * screenshots (`attachments[]`).
     */
    public function store(OpenSupportTicketRequest $request, OpenSupportTicket $open): JsonResponse
    {
        $ticket = $open(
            CurrentStudent::from($request),
            $request->category(),
            $request->body(),
            $request->attachments(),
            $request->question(),
            $request->filled('subject_id') ? $request->integer('subject_id') : null,
        );

        return $this->created(
            new SupportTicketResource($ticket->load(['subject', 'messages.media'])),
            'Sent. The help desk will reply here.',
        );
    }

    /** One conversation with every message. Opening it marks the replies read. */
    public function show(Request $request, int $ticket): JsonResponse
    {
        $record = $this->tickets(CurrentStudent::from($request))->findOrFail($ticket);

        if ($record->unread_by_student) {
            $record->forceFill(['unread_by_student' => false])->save();
        }

        return $this->ok(new SupportTicketResource($record->load(['subject', 'messages.media'])));
    }

    public function reply(SupportMessageRequest $request, int $ticket, PostSupportMessage $post): JsonResponse
    {
        $student = CurrentStudent::from($request);
        $record = $this->tickets($student)->findOrFail($ticket);

        $post($record, SupportSender::Student, $request->user(), $request->body(), $request->attachments());

        return $this->created(
            new SupportTicketResource($record->refresh()->load(['subject', 'messages.media'])),
            'Message sent.',
        );
    }

    /** @return Builder<SupportTicket> */
    private function tickets(Student $student): Builder
    {
        return SupportTicket::query()->where('student_id', $student->id);
    }
}
