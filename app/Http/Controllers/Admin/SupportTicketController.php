<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\PostSupportMessage;
use App\Actions\UpdateSupportTicketStatus;
use App\Enums\SupportCategory;
use App\Enums\SupportSender;
use App\Enums\SupportTicketStatus;
use App\Http\Requests\Support\SupportMessageRequest;
use App\Models\SupportTicket;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Students -> Help desk: every report in one place, each one a conversation an
 * administrator answers from the panel. Open to everyone who can use the panel -
 * most reports are about questions, which content editors fix.
 *
 * Reports on the same question are counted on every row and summed in the
 * "most reported" box, so ten children flagging one wrong answer key reads as
 * one problem, not ten. See docs/help-desk.md.
 */
final class SupportTicketController extends AdminController
{
    public function index(Request $request): View
    {
        $request->validate([
            'status' => ['nullable', Rule::in([...SupportTicketStatus::values(), 'open'])],
            'category' => ['nullable', Rule::enum(SupportCategory::class)],
            'question_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $status = $request->string('status', 'open')->value();

        $tickets = SupportTicket::query()
            ->with(['student:id,name', 'grade:id,number', 'subject:id,name', 'level:id,level_number', 'question:id,body'])
            // Every report on the same question, whatever its status.
            ->addSelect(['question_reports' => SupportTicket::query()->from('support_tickets as same')
                ->selectRaw('count(*)')
                ->whereColumn('same.question_id', 'support_tickets.question_id')])
            ->when($status === 'open', fn ($q) => $q->whereIn('status', [SupportTicketStatus::New, SupportTicketStatus::InProgress]))
            ->when($status !== 'open' && $status !== '', fn ($q) => $q->where('status', $status))
            ->when($request->filled('category'), fn ($q) => $q->where('category', $request->string('category')->value()))
            ->when($request->filled('question_id'), fn ($q) => $q->where('question_id', $request->integer('question_id')))
            ->when($request->filled('search'), fn ($q) => $q->whereHas(
                'student',
                fn ($s) => $s->where('name', 'like', '%'.$request->string('search')->value().'%'),
            ))
            ->orderByDesc('unread_by_admin')
            ->orderByDesc('last_message_at')
            ->paginate(30)
            ->withQueryString();

        // Questions more than one child has reported and somebody still has to
        // look at - the likeliest real mistakes in the bank.
        $mostReported = SupportTicket::query()
            ->select('question_id', DB::raw('count(*) as reports'))
            ->whereNotNull('question_id')
            ->whereIn('status', [SupportTicketStatus::New, SupportTicketStatus::InProgress])
            ->groupBy('question_id')
            ->having('reports', '>', 1)
            ->orderByDesc('reports')
            ->limit(5)
            ->with('question:id,body')
            ->get();

        $counts = SupportTicket::query()
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        return $this->view('support.index', [
            'tickets' => $tickets,
            'mostReported' => $mostReported,
            'counts' => $counts,
            'status' => $status,
            'statuses' => ['open' => 'Open (new + in progress)'] + SupportTicketStatus::options(),
            'categories' => SupportCategory::options(),
        ]);
    }

    public function show(SupportTicket $ticket): View
    {
        if ($ticket->unread_by_admin) {
            $ticket->forceFill(['unread_by_admin' => false])->save();
        }

        $ticket->load([
            'student.school:id,name_en,code', 'account:id,name,email,phone', 'grade:id,number',
            'subject:id,name', 'level:id,level_number', 'question',
            'messages.media', 'messages.author:id,name',
        ]);

        return $this->view('support.show', [
            'ticket' => $ticket,
            'statuses' => SupportTicketStatus::options(),
            'sameQuestion' => $ticket->question_id === null ? collect() : SupportTicket::query()
                ->with('student:id,name')
                ->where('question_id', $ticket->question_id)
                ->whereKeyNot($ticket->id)
                ->latest('id')
                ->get(['id', 'student_id', 'status', 'created_at']),
        ]);
    }

    public function reply(SupportMessageRequest $request, SupportTicket $ticket, PostSupportMessage $post): RedirectResponse
    {
        $post($ticket, SupportSender::Admin, $request->user(), $request->body(), $request->attachments());

        return redirect()->route('admin.support.show', $ticket)->with('status', 'Reply sent. The family has been notified.');
    }

    public function updateStatus(Request $request, SupportTicket $ticket, UpdateSupportTicketStatus $update): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(SupportTicketStatus::class)],
        ]);

        $status = SupportTicketStatus::from($data['status']);
        $update($ticket, $status);

        return redirect()->route('admin.support.show', $ticket)->with('status', "Marked as {$status->label()}.");
    }
}
