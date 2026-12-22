<?php

declare(strict_types=1);

use App\Enums\Medium;
use App\Enums\QuestionStateStatus;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\UserQuestionState;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
});

/** A group of `count` answerable questions in the student's medium. */
function groupWith(int $count, array $questionState = [], array $groupState = []): QuestionGroup
{
    $group = QuestionGroup::factory()->create($groupState);

    $questions = Question::factory()
        ->count($count)
        ->inGrade(4)
        ->subject('MATHS')
        ->withOptions()
        ->create($questionState);

    $group->questions()->sync(
        $questions->values()->mapWithKeys(fn (Question $q, int $i) => [$q->id => ['order' => $i]])->all(),
    );

    return $group->refresh();
}

/*
|--------------------------------------------------------------------------
| The flag that keeps group-only questions out of the feed
|--------------------------------------------------------------------------
*/

it('never serves a group-only question in the general feed', function () {
    $user = makeStudent(4);

    // The only questions in the bank belong to a passage and make no sense
    // without it. The feed must find nothing rather than serve one cold.
    groupWith(3, ['is_general' => false]);

    actingAsStudent($user)->getJson('/api/v1/feed/next')->assertStatus(404);
});

it('still serves a group question that was marked general', function () {
    $user = makeStudent(4);

    groupWith(3, ['is_general' => true]);

    $response = actingAsStudent($user)->getJson('/api/v1/feed/next');

    $response->assertOk();
    expect($response->json('data'))->toHaveCount(1);
});

it('keeps group-only questions out of revision once the bank is exhausted', function () {
    $user = makeStudent(4);

    // One ordinary question, answered correctly, so the bank is exhausted and
    // the feed falls through to revision. Revision rebuilds its own eligibility
    // clauses, so it is the one path that could hand back a retired question -
    // and a group-only question must not be among them.
    $ordinary = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();
    groupWith(2, ['is_general' => false]);

    // Serve it first: an answer is only accepted for a question the feed has
    // actually reserved.
    actingAsStudent($user)->getJson('/api/v1/feed/next')->assertOk();

    actingAsStudent($user)->postJson('/api/v1/answers', [
        'question_id' => $ordinary->id,
        'answer' => ['option_id' => $ordinary->options->firstWhere('is_correct', true)->id],
        'time_taken_ms' => 1000,
    ])->assertOk();

    // Everything the feed can still find is revision of the ordinary question.
    foreach (range(1, 6) as $ignored) {
        $response = actingAsStudent($user)->getJson('/api/v1/feed/next');

        if ($response->status() === 404) {
            continue;
        }

        expect(collect($response->json('data'))->pluck('id')->all())->toBe([$ordinary->id]);
    }
});

/*
|--------------------------------------------------------------------------
| Listing
|--------------------------------------------------------------------------
*/

it('lists only groups that are live, in the student medium and within the class', function () {
    $user = makeStudent(4, ['medium_preference' => Medium::Malayalam]);

    $visible = groupWith(2, [], ['name' => 'Shown']);

    // Each of these fails exactly one of the gates.
    groupWith(2, [], ['name' => 'Switched off', 'is_active' => false]);
    groupWith(2, [], ['name' => 'Not started', 'starts_at' => now()->addWeek()]);
    groupWith(2, [], ['name' => 'Finished', 'ends_at' => now()->subDay()]);
    groupWith(2, ['medium' => Medium::English], ['name' => 'Other medium', 'medium' => Medium::English]);

    $group = QuestionGroup::factory()->inGrade(9)->create(['name' => 'Too senior']);
    $group->questions()->sync(Question::factory()->inGrade(9)->withOptions()->create()->id);

    $response = actingAsStudent($user)->getJson('/api/v1/question-groups');

    $response->assertOk();
    expect($response)->toBeSuccessEnvelope()
        ->and(collect($response->json('data'))->pluck('name')->all())->toBe(['Shown'])
        ->and($response->json('data.0.id'))->toBe($visible->id)
        ->and($response->json('data.0.question_count'))->toBe(2);
});

it('narrows to the featured sets when the home screen asks for them', function () {
    $user = makeStudent(4);

    groupWith(1, [], ['name' => 'On the home screen', 'is_featured' => true]);
    groupWith(1, [], ['name' => 'Quizzes screen only', 'is_featured' => false]);

    // The home screen asks for featured; the quizzes screen asks for everything.
    $featured = actingAsStudent($user)->getJson('/api/v1/question-groups?featured=1');

    expect(collect($featured->json('data'))->pluck('name')->all())->toBe(['On the home screen']);

    $all = actingAsStudent($user)->getJson('/api/v1/question-groups');

    expect(collect($all->json('data'))->pluck('name')->all())
        ->toContain('On the home screen')
        ->toContain('Quizzes screen only');
});

it('opens an unfeatured set just the same', function () {
    // Not featured means "not on the home screen", never "not playable".
    $user = makeStudent(4);
    $group = groupWith(2, [], ['is_featured' => false]);

    actingAsStudent($user)->getJson("/api/v1/question-groups/{$group->id}")->assertOk();
});

it('leaves an empty group off the list', function () {
    $user = makeStudent(4);

    // A group with nothing in it is a half-finished edit, not a home-screen tile.
    QuestionGroup::factory()->create();

    $response = actingAsStudent($user)->getJson('/api/v1/question-groups');

    $response->assertOk();
    expect($response->json('data'))->toBe([]);
});

/*
|--------------------------------------------------------------------------
| Opening one
|--------------------------------------------------------------------------
*/

it('returns the passage and the questions, with no answers in the payload', function () {
    $user = makeStudent(4);
    $group = groupWith(3, [], QuestionGroup::factory()->readAndAnswer()->raw());

    $response = actingAsStudent($user)->getJson("/api/v1/question-groups/{$group->id}");

    $response->assertOk();

    expect($response->json('data.type'))->toBe('read_and_answer')
        ->and($response->json('data.reference_text'))->not->toBeEmpty()
        ->and($response->json('data.questions'))->toHaveCount(3)
        ->and($response->json('data.progress'))->toBe(['total' => 3, 'answered' => 0, 'remaining' => 3]);

    // The same guarantee the feed gives, for the same reason: these went through
    // FeedQuestionResource, which has no field to leak an answer through.
    $encoded = json_encode($response->json('data.questions'));

    expect($encoded)->not->toContain('is_correct')
        ->and($encoded)->not->toContain('explanation');
});

it('carries the video for a watch-and-answer group', function () {
    $user = makeStudent(4);
    $group = groupWith(1, [], QuestionGroup::factory()->watchAndAnswer()->raw());

    $response = actingAsStudent($user)->getJson("/api/v1/question-groups/{$group->id}");

    expect($response->json('data.video_url'))->toContain('youtube.com')
        ->and($response->json('data.reference_text'))->toBeNull();
});

it('hides a group that is not this student\'s by class, medium or window', function () {
    $user = makeStudent(4);

    // Guessing the id must not get past the gate the listing applies.
    $senior = QuestionGroup::factory()->inGrade(9)->create();
    $expired = QuestionGroup::factory()->create(['ends_at' => now()->subDay()]);
    $english = QuestionGroup::factory()->medium(Medium::English)->create();

    foreach ([$senior, $expired, $english] as $group) {
        actingAsStudent($user)->getJson("/api/v1/question-groups/{$group->id}")->assertStatus(404);
    }
});

it('reserves the questions so they can be answered', function () {
    $user = makeStudent(4);
    $group = groupWith(2);

    actingAsStudent($user)->getJson("/api/v1/question-groups/{$group->id}")->assertOk();

    // Without the reservation, RecordAnswer rejects the answer as expired.
    expect(UserQuestionState::query()
        ->where('student_id', $user->id)
        ->where('status', QuestionStateStatus::Served)
        ->count())->toBe(2);
});

/*
|--------------------------------------------------------------------------
| Answering inside a group
|--------------------------------------------------------------------------
*/

it('scores a group answer through the ordinary engine', function () {
    $user = makeStudent(4);
    $group = groupWith(2);

    actingAsStudent($user)->getJson("/api/v1/question-groups/{$group->id}")->assertOk();

    $question = $group->questions()->with('options')->first();

    $response = actingAsStudent($user)->postJson('/api/v1/answers', [
        'question_id' => $question->id,
        'answer' => ['option_id' => $question->options->firstWhere('is_correct', true)->id],
        'time_taken_ms' => 3000,
    ]);

    $response->assertOk();

    expect($response->json('data.is_correct'))->toBeTrue()
        ->and($response->json('data.points_awarded'))->toBeGreaterThan(0)
        ->and($response->json('data.attempt'))->toBe(1);

    // Same tables, same counters - a group answer is not a second kind of answer.
    expect($user->refresh()->total_correct)->toBe(1)
        ->and($user->points_total)->toBeGreaterThan(0);
});

it('does not hand back a question the student has already finished', function () {
    $user = makeStudent(4);
    $group = groupWith(2);

    actingAsStudent($user)->getJson("/api/v1/question-groups/{$group->id}")->assertOk();

    $question = $group->questions()->with('options')->first();

    actingAsStudent($user)->postJson('/api/v1/answers', [
        'question_id' => $question->id,
        'answer' => ['option_id' => $question->options->firstWhere('is_correct', true)->id],
        'time_taken_ms' => 3000,
    ])->assertOk();

    // Re-opening the passage must not un-retire it and offer full points again.
    $response = actingAsStudent($user)->getJson("/api/v1/question-groups/{$group->id}");

    expect(collect($response->json('data.questions'))->pluck('id')->all())
        ->not->toContain($question->id)
        ->and($response->json('data.progress'))
        ->toBe(['total' => 2, 'answered' => 1, 'remaining' => 1]);

    expect(UserQuestionState::query()
        ->where('student_id', $user->id)
        ->where('question_id', $question->id)
        ->value('status'))->toBe(QuestionStateStatus::Correct);
});

it('keeps two children on one account separate inside a group', function () {
    $first = makeStudent(4);
    $second = App\Models\Student::factory()
        ->forAccount($first->account)
        ->inGrade(4)
        ->create();
    // Each child carries their own plan; the sibling starts their own trial.
    app(App\Actions\StartTrial::class)->forStudent($second);

    $group = groupWith(2);

    actingAsStudent($first)->getJson("/api/v1/question-groups/{$group->id}")->assertOk();

    $question = $group->questions()->with('options')->first();

    actingAsStudent($first)->postJson('/api/v1/answers', [
        'question_id' => $question->id,
        'answer' => ['option_id' => $question->options->firstWhere('is_correct', true)->id],
        'time_taken_ms' => 3000,
    ])->assertOk();

    // The sibling has answered nothing, so the group is untouched for them.
    $response = actingAsStudent($second)->getJson("/api/v1/question-groups/{$group->id}");

    expect($response->json('data.progress'))->toBe(['total' => 2, 'answered' => 0, 'remaining' => 2]);
});
