<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\SupportCategory;
use App\Enums\SupportSender;
use App\Enums\SupportTicketStatus;
use App\Models\Question;
use App\Models\Student;
use App\Models\SupportTicket;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * A student starts a help desk conversation.
 *
 * When it is about a question, the question's subject and pinned level are taken
 * from the question itself rather than from the app, and the student's class and
 * XP level are copied as they are now - so the administrator can tell exactly
 * where the child was, and several reports of one question line up.
 */
final class OpenSupportTicket
{
    public function __construct(private readonly PostSupportMessage $post) {}

    /**
     * @param  list<UploadedFile>  $attachments
     */
    public function __invoke(
        Student $student,
        SupportCategory $category,
        ?string $body,
        array $attachments = [],
        ?Question $question = null,
        ?int $subjectId = null,
    ): SupportTicket {
        return DB::transaction(function () use ($student, $category, $body, $attachments, $question, $subjectId): SupportTicket {
            $ticket = SupportTicket::query()->create([
                'student_id' => $student->id,
                'user_id' => $student->user_id,
                'category' => $category,
                'status' => SupportTicketStatus::New,
                'question_id' => $question?->id,
                'subject_id' => $question !== null ? $question->subject_id : $subjectId,
                'level_id' => $question?->level_id,
                'grade_id' => $student->grade_id,
                'student_level' => $student->level,
                'unread_by_admin' => true,
            ]);

            ($this->post)($ticket, SupportSender::Student, $student->account, $body, $attachments);

            return $ticket->refresh();
        });
    }
}
