<?php

declare(strict_types=1);

use App\Enums\Difficulty;
use App\Enums\Medium;
use App\Enums\QuestionStateStatus;
use App\Models\Question;
use App\Models\User;
use App\Models\UserQuestionState;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
});

/** Answer a question by picking the option with the given correctness. */
function answerWith(User $user, Question $question, bool $correct): Illuminate\Testing\TestResponse
{
    $option = $question->options->firstWhere('is_correct', $correct);

    return test()->actingAs($user)->postJson('/api/v1/answers', [
        'question_id' => $question->id,
        'answer' => ['option_id' => $option->id],
        'time_taken_ms' => 5000,
    ]);
}

it('never puts an answer or an explanation in the feed', function () {
    $user = User::factory()->student()->inGrade(4)->create();
    Question::factory()->count(3)->inGrade(4)->subject('MATHS')->withOptions()->create();

    $response = $this->actingAs($user)->getJson('/api/v1/feed/next');

    $response->assertOk();

    // Assert on the raw body: no leak anywhere in the payload, at any depth.
    $body = $response->getContent();

    expect($body)->not->toContain('is_correct')
        ->and($body)->not->toContain('explanation')
        ->and($response->json('data.0.options.0'))->toHaveKeys(['id', 'body'])
        ->and($response->json('data.0.options.0'))->not->toHaveKey('is_correct');
});

it('serves only questions from the student class and below', function () {
    $user = User::factory()->student()->inGrade(4)->create();

    Question::factory()->inGrade(2)->subject('MATHS')->withOptions()->create();
    Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();
    Question::factory()->inGrade(7)->subject('MATHS')->withOptions()->create();

    $served = collect();

    for ($i = 0; $i < 3; $i++) {
        $response = $this->actingAs($user)->getJson('/api/v1/feed/next?limit=3');

        if ($response->status() === 200) {
            $served = $served->merge($response->json('data'));
        }
    }

    $grades = Question::query()
        ->whereIn('id', $served->pluck('id'))
        ->with('grade')
        ->get()
        ->pluck('grade.number')
        ->unique();

    expect($grades)->not->toBeEmpty()
        ->and($grades->max())->toBeLessThanOrEqual(4);
});

it('serves only questions in the student medium', function () {
    $user = User::factory()->student()->inGrade(4)->create(['medium_preference' => 'ml']);

    Question::factory()->medium(Medium::Malayalam)->inGrade(4)->subject('MATHS')->withOptions()->create();
    Question::factory()->medium(Medium::English)->inGrade(4)->subject('MATHS')->withOptions()->create();

    $response = $this->actingAs($user)->getJson('/api/v1/feed/next?limit=3');

    expect(collect($response->json('data'))->pluck('medium')->unique()->all())->toBe(['ml']);
});

it('never serves a correctly answered question again', function () {
    $user = User::factory()->student()->inGrade(4)->create();
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

    $this->actingAs($user)->getJson('/api/v1/feed/next');
    answerWith($user, $question, correct: true)->assertOk();

    // The pool is now empty for this student, so the feed says so rather than
    // repeating a question they have already mastered.
    $response = $this->actingAs($user)->getJson('/api/v1/feed/next');

    expect($response)->toBeErrorEnvelope('NO_QUESTIONS_AVAILABLE');
    expect(UserQuestionState::query()->where('question_id', $question->id)->first())
        ->status->toBe(QuestionStateStatus::Correct)
        ->retired_at->not->toBeNull();
});

it('brings a wrong question back once its review time has passed', function () {
    $user = User::factory()->student()->inGrade(4)->create();
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

    $this->actingAs($user)->getJson('/api/v1/feed/next');
    answerWith($user, $question, correct: false)->assertOk();

    $state = UserQuestionState::query()->where('question_id', $question->id)->first();

    expect($state->status)->toBe(QuestionStateStatus::Wrong)
        ->and($state->next_review_at)->not->toBeNull()
        // Default ladder: first miss returns in an hour.
        ->and($state->next_review_at->isAfter(now()))->toBeTrue();

    // Not yet due.
    expect($this->actingAs($user)->getJson('/api/v1/feed/next'))
        ->toBeErrorEnvelope('NO_QUESTIONS_AVAILABLE');

    $this->travel(2)->hours();

    $response = $this->actingAs($user)->getJson('/api/v1/feed/next');

    expect($response->json('data.0.id'))->toBe($question->id);
});

it('retires a re-served question once it is finally answered right', function () {
    $user = User::factory()->student()->inGrade(4)->create();
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

    $this->actingAs($user)->getJson('/api/v1/feed/next');
    answerWith($user, $question, correct: false);

    $this->travel(2)->hours();
    $this->actingAs($user)->getJson('/api/v1/feed/next');
    answerWith($user, $question, correct: true)->assertOk();

    $state = UserQuestionState::query()->where('question_id', $question->id)->first();

    expect($state->status)->toBe(QuestionStateStatus::Correct)
        ->and($state->retired_at)->not->toBeNull()
        ->and($state->next_review_at)->toBeNull()
        ->and($state->attempts)->toBe(2);
});

it('retires the other-medium twin too, so switching medium cannot repeat a question', function () {
    $user = User::factory()->student()->inGrade(4)->create(['medium_preference' => 'ml']);

    $malayalam = Question::factory()->medium(Medium::Malayalam)->inGrade(4)->subject('MATHS')->withOptions()->create();
    $english = Question::factory()->medium(Medium::English)->inGrade(4)->subject('MATHS')->withOptions()->create();
    $malayalam->linkTranslation($english);

    $this->actingAs($user)->getJson('/api/v1/feed/next');
    answerWith($user, $malayalam->load('options'), correct: true)->assertOk();

    // The student switches to English - the twin must not come back.
    $user->update(['medium_preference' => 'en']);

    expect($this->actingAs($user->fresh())->getJson('/api/v1/feed/next'))
        ->toBeErrorEnvelope('NO_QUESTIONS_AVAILABLE');

    expect(UserQuestionState::query()->where('question_id', $english->id)->first())
        ->status->toBe(QuestionStateStatus::Correct);
});

it('serves one question at a time', function () {
    $user = User::factory()->student()->inGrade(4)->create();
    Question::factory()->count(10)->inGrade(4)->subject('MATHS')->withOptions()->create();

    // Even asking for ten gets one: the student answers, sees the result, then
    // asks for the next.
    $response = $this->actingAs($user)->getJson('/api/v1/feed/next?limit=10');

    expect($response->json('data'))->toHaveCount(1);
});

it('starts a student on easy questions before harder ones', function () {
    $user = User::factory()->student()->inGrade(4)->create();

    Question::factory()->inGrade(4)->subject('MATHS')->difficulty(Difficulty::Hard)->withOptions()->create();
    Question::factory()->inGrade(4)->subject('MATHS')->difficulty(Difficulty::Easy)->withOptions()->create();
    Question::factory()->inGrade(4)->subject('MATHS')->difficulty(Difficulty::Medium)->withOptions()->create();

    $response = $this->actingAs($user)->getJson('/api/v1/feed/next');

    expect($response->json('data.0.difficulty'))->toBe('easy');
});

it('moves up to harder questions once the easy ones run out', function () {
    $user = User::factory()->student()->inGrade(4)->create();

    $easy = Question::factory()->inGrade(4)->subject('MATHS')
        ->difficulty(Difficulty::Easy)->withOptions(4, correctIndex: 0)->create();
    Question::factory()->inGrade(4)->subject('MATHS')
        ->difficulty(Difficulty::Medium)->withOptions()->create();

    $this->actingAs($user)->getJson('/api/v1/feed/next');
    answerWith($user, $easy->load('options'), correct: true)->assertOk();

    // Easy is exhausted, so the ladder steps up rather than dead-ending.
    $next = $this->actingAs($user)->getJson('/api/v1/feed/next');

    expect($next->json('data.0.difficulty'))->toBe('medium');
});

it('does not serve draft or inactive questions', function () {
    $user = User::factory()->student()->inGrade(4)->create();
    Question::factory()->draft()->inGrade(4)->subject('MATHS')->withOptions()->create();

    expect($this->actingAs($user)->getJson('/api/v1/feed/next'))
        ->toBeErrorEnvelope('NO_QUESTIONS_AVAILABLE');
});

it('reports how many wrong questions are waiting', function () {
    $user = User::factory()->student()->inGrade(4)->create();
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

    $this->actingAs($user)->getJson('/api/v1/feed/next');
    answerWith($user, $question, correct: false);

    $response = $this->actingAs($user)->getJson('/api/v1/me/review');

    expect($response->json('data.pending'))->toBe(1)
        ->and($response->json('data.due_now'))->toBe(0)
        ->and($response->json('data.next_review_at'))->not->toBeNull();
});
