<?php

declare(strict_types=1);

use App\Enums\ContentStatus;
use App\Models\ExamCategory;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\User;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    $this->admin = User::factory()->admin()->create();
    $this->editor = tap(User::factory()->create(), fn (User $u) => $u->syncRoles(['content_editor']));
    $this->group = QuestionGroup::factory()->create(['exam_category_id' => ExamCategory::defaultId()]);
});

/** @param  array<string, mixed>  $with */
function questionInGroup(array $with = []): Question
{
    $question = Question::factory()->withOptions()->create([
        'status' => ContentStatus::Draft,
        'verified_at' => null,
        'verified_by' => null,
        'exam_category_id' => ExamCategory::defaultId(),
        ...$with,
    ]);
    test()->group->questions()->attach($question->id, ['order' => 1]);

    return $question;
}

/** @param  list<int>  $ids */
function review(User $user, string $action, array $ids): TestResponse
{
    $group = test()->group;

    return test()->actingAs($user)
        ->from("/admin/question-groups/{$group->id}/edit")
        ->post("/admin/question-groups/{$group->id}/questions/review", ['action' => $action, 'questions' => $ids]);
}

it('publishes and unpublishes the ticked questions', function (): void {
    $one = questionInGroup();
    $two = questionInGroup();
    $left = questionInGroup();

    review($this->admin, 'publish', [$one->id, $two->id])
        ->assertRedirect("/admin/question-groups/{$this->group->id}/edit#group-questions")
        ->assertSessionHas('questions_status', '2 question(s) published. 2 still hidden from students until verified.');

    expect($one->refresh()->status)->toBe(ContentStatus::Active)
        ->and($one->approved_by)->toBe($this->admin->id)
        ->and($two->refresh()->status)->toBe(ContentStatus::Active)
        ->and($left->refresh()->status)->toBe(ContentStatus::Draft);

    review($this->admin, 'unpublish', [$one->id, $left->id]);

    expect($one->refresh()->status)->toBe(ContentStatus::Inactive)
        // A draft was never published, so it stays a draft.
        ->and($left->refresh()->status)->toBe(ContentStatus::Draft);
});

it('verifies and un-verifies, keeping who verified it first', function (): void {
    $question = questionInGroup();

    review($this->editor, 'verify', [$question->id]);
    review($this->admin, 'verify', [$question->id]);

    expect($question->refresh()->verified_by)->toBe($this->editor->id);

    review($this->editor, 'unverify', [$question->id]);

    expect($question->refresh()->isVerified())->toBeFalse();
});

it('does not let a content editor publish or unpublish', function (): void {
    $draft = questionInGroup();
    $live = questionInGroup(['status' => ContentStatus::Active]);

    review($this->editor, 'publish', [$draft->id]);
    review($this->editor, 'unpublish', [$live->id]);

    expect($draft->refresh()->status)->toBe(ContentStatus::Draft)
        ->and($live->refresh()->status)->toBe(ContentStatus::Active);

    $this->get("/admin/question-groups/{$this->group->id}/edit")
        ->assertOk()
        ->assertDontSee('value="publish"', false)
        ->assertSee('value="verify"', false);
});

it('never touches a question outside the group', function (): void {
    $outside = Question::factory()->create(['status' => ContentStatus::Draft]);

    review($this->admin, 'publish', [$outside->id]);

    expect($outside->refresh()->status)->toBe(ContentStatus::Draft);
});

it('refuses an unknown action and an empty selection', function (): void {
    review($this->admin, 'delete', [questionInGroup()->id])->assertSessionHasErrors('action');
    review($this->admin, 'publish', [])->assertSessionHasErrors('questions');
});

it('shows each question with its answers and opens it for editing from the group', function (): void {
    $question = questionInGroup();

    $this->actingAs($this->admin)->get("/admin/question-groups/{$this->group->id}/edit")
        ->assertOk()
        ->assertSee($question->body)
        ->assertSee($question->options->first()->body)
        ->assertSee("/admin/questions/{$question->id}/edit?group={$this->group->id}", false);

    $this->get("/admin/questions/{$question->id}/edit?group={$this->group->id}")
        ->assertOk()
        ->assertSee('name="return_to_group"', false);
});

it('returns to the group after saving a question opened from it', function (): void {
    $question = questionInGroup();

    $this->actingAs($this->admin)->put("/admin/questions/{$question->id}", [
        'grade_id' => $question->grade_id,
        'subject_id' => $question->subject_id,
        'exam_category_id' => $question->exam_category_id,
        'medium' => $question->medium?->value,
        'type' => 'mcq',
        'difficulty' => $question->difficulty->value,
        'body' => 'Rewritten from the group',
        'options' => [['body' => 'A', 'is_correct' => '1', 'order' => 0], ['body' => 'B', 'is_correct' => '0', 'order' => 1]],
        'return_to_group' => $this->group->id,
    ])->assertSessionHasNoErrors()
        ->assertRedirect("/admin/question-groups/{$this->group->id}/edit#group-questions");

    expect($question->refresh()->body)->toBe('Rewritten from the group');
});
