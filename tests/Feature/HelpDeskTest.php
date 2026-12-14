<?php

declare(strict_types=1);

use App\Enums\SupportTicketStatus;
use App\Models\Question;
use App\Models\Student;
use App\Models\SupportTicket;
use App\Models\User;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/*
 * The help desk: a student opens a conversation (text and/or screenshots, tied
 * to a question when there is one), an administrator replies from the panel and
 * the family is notified, and both keep writing until it is resolved.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->admin = User::factory()->admin()->create();
});

function openTicket(Student $student, array $data = []): TestResponse
{
    return actingAsStudent($student)->post('/api/v1/support/tickets', $data + [
        'category' => 'question_error',
        'message' => 'The answer key is wrong.',
    ], ['Accept' => 'application/json']);
}

describe('student side', function () {
    it('opens a ticket about a question, with a screenshot, and records where the child was', function () {
        $student = makeStudent(4);
        $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

        $response = openTicket($student, [
            'question_id' => $question->id,
            'attachments' => [UploadedFile::fake()->image('screen.png', 400, 800)],
        ])->assertCreated();

        expect($response->json('success'))->toBeTrue()
            ->and($response->json('data.status'))->toBe('new')
            ->and($response->json('data.question_id'))->toBe($question->id)
            ->and($response->json('data.messages'))->toHaveCount(1)
            ->and($response->json('data.messages.0.is_mine'))->toBeTrue()
            ->and($response->json('data.messages.0.attachments'))->toHaveCount(1);

        $ticket = SupportTicket::query()->sole();

        expect($ticket->student_id)->toBe($student->id)
            ->and($ticket->user_id)->toBe($student->user_id)
            ->and($ticket->subject_id)->toBe($question->subject_id)
            ->and($ticket->grade_id)->toBe($student->grade_id)
            ->and($ticket->student_level)->toBe($student->level)
            ->and($ticket->unread_by_admin)->toBeTrue();

        // The screenshot is private, reachable only through the signed link.
        $url = $response->json('data.messages.0.attachments.0.url');
        $this->get($url)->assertOk();
        $this->get(strtok($url, '?'))->assertForbidden();
    });

    it('accepts a screenshot with no text, but not an empty message', function () {
        $student = makeStudent(4);

        openTicket($student, ['message' => '', 'attachments' => [UploadedFile::fake()->image('a.jpg')]])
            ->assertCreated();

        openTicket($student, ['message' => ''])->assertUnprocessable();
    });

    it('refuses anything that is not an image', function () {
        openTicket(makeStudent(4), [
            'attachments' => [UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')],
        ])->assertUnprocessable();
    });

    it('lists only the student\'s own tickets and hides a sibling\'s', function () {
        $student = makeStudent(4);
        $sibling = makeStudent(4, ['user_id' => $student->user_id]);

        openTicket($student)->assertCreated();
        $siblingTicket = openTicket($sibling)->json('data.id');

        actingAsStudent($student)->getJson('/api/v1/support/tickets')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        actingAsStudent($student)->getJson("/api/v1/support/tickets/{$siblingTicket}")->assertNotFound();
        actingAsStudent($student)->postJson("/api/v1/support/tickets/{$siblingTicket}/messages", ['message' => 'hi'])
            ->assertNotFound();
    });
});

describe('the conversation', function () {
    it('lets the admin reply, notifies the family and marks it unread for the student', function () {
        $student = makeStudent(4);
        $id = openTicket($student)->json('data.id');

        $this->actingAs($this->admin)->get(route('admin.support.show', $id))->assertOk()
            ->assertSee('The answer key is wrong.');

        $this->actingAs($this->admin)
            ->post(route('admin.support.reply', $id), ['message' => 'Thanks - fixed now.'])
            ->assertRedirect(route('admin.support.show', $id));

        $ticket = SupportTicket::query()->findOrFail($id);
        expect($ticket->status)->toBe(SupportTicketStatus::InProgress)
            ->and($ticket->unread_by_student)->toBeTrue();

        actingAsStudent($student)->getJson('/api/v1/support/unread-count')
            ->assertOk()->assertJsonPath('data.unread_count', 1);

        $inbox = actingAsStudent($student)->getJson('/api/v1/notifications')->assertOk();
        expect($inbox->json('data.0.type'))->toBe('support_replied')
            ->and($inbox->json('data.0.support_ticket_id'))->toBe($id);

        // Opening the thread shows both sides and clears the unread mark.
        $thread = actingAsStudent($student)->getJson("/api/v1/support/tickets/{$id}")->assertOk();
        expect($thread->json('data.messages'))->toHaveCount(2)
            ->and($thread->json('data.messages.1.is_mine'))->toBeFalse()
            ->and($thread->json('data.messages.1.message'))->toBe('Thanks - fixed now.')
            ->and($ticket->fresh()->unread_by_student)->toBeFalse();

        // And the student can keep talking in the same thread.
        actingAsStudent($student)->postJson("/api/v1/support/tickets/{$id}/messages", ['message' => 'Thank you!'])
            ->assertCreated()
            ->assertJsonCount(3, 'data.messages');

        expect($ticket->fresh()->unread_by_admin)->toBeTrue();
    });

    it('reopens a resolved ticket when the student writes, but refuses a closed one', function () {
        $student = makeStudent(4);
        $id = openTicket($student)->json('data.id');

        $this->actingAs($this->admin)->patch(route('admin.support.status', $id), ['status' => 'resolved'])->assertRedirect();
        expect(SupportTicket::query()->find($id)->status)->toBe(SupportTicketStatus::Resolved);

        actingAsStudent($student)->postJson("/api/v1/support/tickets/{$id}/messages", ['message' => 'Still wrong'])
            ->assertCreated();
        expect(SupportTicket::query()->find($id)->status)->toBe(SupportTicketStatus::InProgress);

        $this->actingAs($this->admin)->patch(route('admin.support.status', $id), ['status' => 'closed'])->assertRedirect();

        actingAsStudent($student)->postJson("/api/v1/support/tickets/{$id}/messages", ['message' => 'Hello?'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'SUPPORT_TICKET_CLOSED');

        // Resolving and closing each told the family.
        expect($student->account->notifications()->pluck('data')->pluck('type')->all())
            ->toContain('support_resolved', 'support_closed');
    });
});

describe('admin panel', function () {
    it('groups several students\' reports on one question', function () {
        $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

        foreach (range(1, 3) as $i) {
            openTicket(makeStudent(4), ['question_id' => $question->id])->assertCreated();
        }
        openTicket(makeStudent(4), ['category' => 'technical', 'message' => 'App froze'])->assertCreated();

        $this->actingAs($this->admin)->get(route('admin.support.index'))
            ->assertOk()
            ->assertSee('Questions reported by more than one student')
            ->assertSee('3 reports')
            ->assertSee('App froze');

        $this->actingAs($this->admin)->get(route('admin.support.index', ['question_id' => $question->id, 'status' => '']))
            ->assertOk()
            ->assertDontSee('App froze');

        $first = SupportTicket::query()->orderBy('id')->firstOrFail();
        $this->actingAs($this->admin)->get(route('admin.support.show', $first))
            ->assertOk()
            ->assertSee('2 other report(s) on this question');
    });

    it('is open to content editors, who fix most of what is reported', function () {
        $editor = tap(User::factory()->create(), fn ($u) => $u->syncRoles(['content_editor']));
        $id = openTicket(makeStudent(4))->json('data.id');

        $this->actingAs($editor)->get(route('admin.support.index'))->assertOk();
        $this->actingAs($editor)->get(route('admin.support.show', $id))->assertOk();
    });
});
