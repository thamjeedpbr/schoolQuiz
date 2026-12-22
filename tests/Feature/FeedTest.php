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
    // The level curve, for the level-pinning tests at the foot of this file.
    $this->seed(Database\Seeders\GamificationSeeder::class);
});

/** Answer a question by picking the option with the given correctness. */
function answerWith(App\Models\Student $user, Question $question, bool $correct): Illuminate\Testing\TestResponse
{
    $option = $question->options->firstWhere('is_correct', $correct);

    return actingAsStudent($user)->postJson('/api/v1/answers', [
        'question_id' => $question->id,
        'answer' => ['option_id' => $option->id],
        'time_taken_ms' => 5000,
    ]);
}

it('never puts an answer or an explanation in the feed', function () {
    $user = makeStudent(4);
    Question::factory()->count(3)->inGrade(4)->subject('MATHS')->withOptions()->create();

    $response = actingAsStudent($user)->getJson('/api/v1/feed/next');

    $response->assertOk();

    // Assert on the raw body: no leak anywhere in the payload, at any depth.
    $body = $response->getContent();

    expect($body)->not->toContain('is_correct')
        ->and($body)->not->toContain('explanation')
        ->and($response->json('data.0.options.0'))->toHaveKeys(['id', 'body'])
        ->and($response->json('data.0.options.0'))->not->toHaveKey('is_correct');
});

it('serves only questions from the student class and below', function () {
    $user = makeStudent(4);

    Question::factory()->inGrade(2)->subject('MATHS')->withOptions()->create();
    Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();
    Question::factory()->inGrade(7)->subject('MATHS')->withOptions()->create();

    $served = collect();

    for ($i = 0; $i < 3; $i++) {
        $response = actingAsStudent($user)->getJson('/api/v1/feed/next?limit=3');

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
    $user = makeStudent(4, ['medium_preference' => 'ml']);

    Question::factory()->medium(Medium::Malayalam)->inGrade(4)->subject('MATHS')->withOptions()->create();
    Question::factory()->medium(Medium::English)->inGrade(4)->subject('MATHS')->withOptions()->create();

    $response = actingAsStudent($user)->getJson('/api/v1/feed/next?limit=3');

    expect(collect($response->json('data'))->pluck('medium')->unique()->all())->toBe(['ml']);
});

it('never serves a correctly answered question while unanswered ones remain', function () {
    $user = makeStudent(4);
    Question::factory()->count(2)->inGrade(4)->subject('MATHS')->withOptions()->create();

    // Take whichever comes first and answer it, rather than serving until a
    // chosen one appears - that would reserve the other, emptying the pool for
    // reasons that have nothing to do with what this test is about.
    $first = actingAsStudent($user)->getJson('/api/v1/feed/next')->json('data.0.id');
    answerWith($user, Question::query()->findOrFail($first), correct: true)->assertOk();

    // The core rule, unchanged: a retired question does not compete with one the
    // student has never seen.
    $response = actingAsStudent($user)->getJson('/api/v1/feed/next');

    expect($response->json('data.0.id'))->not->toBe($first)
        ->and($response->json('data.0.is_revision'))->toBeFalse();

    expect(UserQuestionState::query()->where('question_id', $first)->first())
        ->status->toBe(QuestionStateStatus::Correct)
        ->retired_at->not->toBeNull();
});

it('hands retired questions back as revision once nothing is left', function () {
    $user = makeStudent(4);
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

    actingAsStudent($user)->getJson('/api/v1/feed/next');
    answerWith($user, $question, correct: true)->assertOk();

    // Everything is done. A dead end teaches nothing, so the question comes back
    // marked as revision rather than the feed simply stopping.
    $response = actingAsStudent($user)->getJson('/api/v1/feed/next');

    $response->assertOk();

    expect($response->json('data.0.id'))->toBe($question->id)
        ->and($response->json('data.0.is_revision'))->toBeTrue();

    // And it stays retired - a revision serve must not quietly un-answer it.
    expect(UserQuestionState::query()->where('question_id', $question->id)->first())
        ->status->toBe(QuestionStateStatus::Correct)
        ->retired_at->not->toBeNull()
        ->served_at->toBeNull();
});

it('shows the finish line when revision is switched off', function () {
    config(['quiz.feed.revise_when_exhausted' => false]);

    $user = makeStudent(4);
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

    actingAsStudent($user)->getJson('/api/v1/feed/next');
    answerWith($user, $question, correct: true)->assertOk();

    expect(actingAsStudent($user)->getJson('/api/v1/feed/next'))
        ->toBeErrorEnvelope('NO_QUESTIONS_AVAILABLE');
});

it('brings a wrong question back once its review time has passed', function () {
    $user = makeStudent(4);
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

    actingAsStudent($user)->getJson('/api/v1/feed/next');
    answerWith($user, $question, correct: false)->assertOk();

    $state = UserQuestionState::query()->where('question_id', $question->id)->first();

    expect($state->status)->toBe(QuestionStateStatus::Wrong)
        ->and($state->next_review_at)->not->toBeNull()
        // Default ladder: first miss returns in an hour.
        ->and($state->next_review_at->isAfter(now()))->toBeTrue();

    // Not yet due.
    expect(actingAsStudent($user)->getJson('/api/v1/feed/next'))
        ->toBeErrorEnvelope('NO_QUESTIONS_AVAILABLE');

    $this->travel(2)->hours();

    $response = actingAsStudent($user)->getJson('/api/v1/feed/next');

    expect($response->json('data.0.id'))->toBe($question->id);
});

it('retires a re-served question once it is finally answered right', function () {
    $user = makeStudent(4);
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

    actingAsStudent($user)->getJson('/api/v1/feed/next');
    answerWith($user, $question, correct: false);

    $this->travel(2)->hours();
    actingAsStudent($user)->getJson('/api/v1/feed/next');
    answerWith($user, $question, correct: true)->assertOk();

    $state = UserQuestionState::query()->where('question_id', $question->id)->first();

    expect($state->status)->toBe(QuestionStateStatus::Correct)
        ->and($state->retired_at)->not->toBeNull()
        ->and($state->next_review_at)->toBeNull()
        ->and($state->attempts)->toBe(2);
});

it('retires the other-medium twin too, so switching medium cannot repeat a question', function () {
    $user = makeStudent(4, ['medium_preference' => 'ml']);

    $malayalam = Question::factory()->medium(Medium::Malayalam)->inGrade(4)->subject('MATHS')->withOptions()->create();
    $english = Question::factory()->medium(Medium::English)->inGrade(4)->subject('MATHS')->withOptions()->create();
    $malayalam->linkTranslation($english);

    actingAsStudent($user)->getJson('/api/v1/feed/next');
    answerWith($user, $malayalam->load('options'), correct: true)->assertOk();

    // The student switches to English - the twin must not come back as a fresh
    // question. Revision is off here so the assertion is about the retirement
    // itself, not about what the exhausted feed chooses to do next.
    config(['quiz.feed.revise_when_exhausted' => false]);
    $user->update(['medium_preference' => 'en']);

    expect(actingAsStudent($user->fresh())->getJson('/api/v1/feed/next'))
        ->toBeErrorEnvelope('NO_QUESTIONS_AVAILABLE');

    expect(UserQuestionState::query()->where('question_id', $english->id)->first())
        ->status->toBe(QuestionStateStatus::Correct);
});

it('serves one question at a time', function () {
    $user = makeStudent(4);
    Question::factory()->count(10)->inGrade(4)->subject('MATHS')->withOptions()->create();

    // Even asking for ten gets one: the student answers, sees the result, then
    // asks for the next.
    $response = actingAsStudent($user)->getJson('/api/v1/feed/next?limit=10');

    expect($response->json('data'))->toHaveCount(1);
});

it('starts a student on easy questions before harder ones', function () {
    $user = makeStudent(4);

    Question::factory()->inGrade(4)->subject('MATHS')->difficulty(Difficulty::Hard)->withOptions()->create();
    Question::factory()->inGrade(4)->subject('MATHS')->difficulty(Difficulty::Easy)->withOptions()->create();
    Question::factory()->inGrade(4)->subject('MATHS')->difficulty(Difficulty::Medium)->withOptions()->create();

    $response = actingAsStudent($user)->getJson('/api/v1/feed/next');

    expect($response->json('data.0.difficulty'))->toBe('easy');
});

it('moves up to harder questions once the easy ones run out', function () {
    $user = makeStudent(4);

    $easy = Question::factory()->inGrade(4)->subject('MATHS')
        ->difficulty(Difficulty::Easy)->withOptions(4, correctIndex: 0)->create();
    Question::factory()->inGrade(4)->subject('MATHS')
        ->difficulty(Difficulty::Medium)->withOptions()->create();

    actingAsStudent($user)->getJson('/api/v1/feed/next');
    answerWith($user, $easy->load('options'), correct: true)->assertOk();

    // Easy is exhausted, so the ladder steps up rather than dead-ending.
    $next = actingAsStudent($user)->getJson('/api/v1/feed/next');

    expect($next->json('data.0.difficulty'))->toBe('medium');
});

it('does not serve draft or inactive questions', function () {
    $user = makeStudent(4);
    Question::factory()->draft()->inGrade(4)->subject('MATHS')->withOptions()->create();

    expect(actingAsStudent($user)->getJson('/api/v1/feed/next'))
        ->toBeErrorEnvelope('NO_QUESTIONS_AVAILABLE');
});

it('reports how many wrong questions are waiting', function () {
    $user = makeStudent(4);
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

    actingAsStudent($user)->getJson('/api/v1/feed/next');
    answerWith($user, $question, correct: false);

    $response = actingAsStudent($user)->getJson('/api/v1/me/review');

    expect($response->json('data.pending'))->toBe(1)
        ->and($response->json('data.due_now'))->toBe(0)
        ->and($response->json('data.next_review_at'))->not->toBeNull();
});

describe('questions with no class', function () {
    it('serves them to a student in any class', function () {
        $young = makeStudent(2);
        // Class 9, on the same exam category as the class-2 child: "any class"
        // means any class inside a category, never across categories.
        $old = onExamCategory(makeStudent(9), 'LSS');

        // No class at all: general knowledge, which suits every child.
        Question::factory()->count(3)->subject('GK')->withOptions()
            ->create(['grade_id' => null, 'medium' => 'ml']);

        foreach ([$young, $old] as $student) {
            $response = actingAsStudent($student)->getJson('/api/v1/feed/next');

            $response->assertOk();
            expect($response->json('data.0.grade_id'))->toBeNull();
        }
    });

    it('still keeps a class-9 question away from a class-2 student', function () {
        $young = makeStudent(2);

        // The cumulative rule is untouched: a question PITCHED at a class still
        // only reaches that class and above.
        Question::factory()->count(3)->inGrade(9)->subject('MATHS')->withOptions()
            ->create(['medium' => 'ml']);

        expect(actingAsStudent($young)->getJson('/api/v1/feed/next'))
            ->toBeErrorEnvelope('NO_QUESTIONS_AVAILABLE');
    });

    it('mixes them in with class-appropriate ones', function () {
        $student = makeStudent(4);

        Question::factory()->count(2)->inGrade(4)->subject('MATHS')->withOptions()
            ->create(['medium' => 'ml']);
        Question::factory()->count(2)->subject('GK')->withOptions()
            ->create(['grade_id' => null, 'medium' => 'ml']);

        $seen = [];

        for ($i = 0; $i < 4; $i++) {
            $response = actingAsStudent($student)->getJson('/api/v1/feed/next');

            if ($response->status() !== 200) {
                break;
            }

            $question = $response->json('data.0');
            $seen[] = $question['grade_id'];

            actingAsStudent($student)->postJson('/api/v1/answers', [
                'question_id' => $question['id'],
                'answer' => ['option_ids' => [$question['options'][0]['id']]],
            ]);
        }

        // Both kinds are in the same pool - a class-less question is not a
        // separate feed, it is simply always eligible.
        expect($seen)->toHaveCount(4)
            ->and(collect($seen)->filter(fn ($g) => $g === null))->not->toBeEmpty()
            ->and(collect($seen)->filter(fn ($g) => $g !== null))->not->toBeEmpty();
    });
});

/*
|--------------------------------------------------------------------------
| Questions pinned to a level
|--------------------------------------------------------------------------
*/

it('serves a level-pinned question only to students on exactly that level', function () {
    $user = makeStudent(4);
    $level = App\Models\Level::query()->where('level_number', 3)->firstOrFail();

    Question::factory()->inGrade(4)->subject('MATHS')->withOptions()
        ->create(['level_id' => $level->id]);

    // The student is on level 1, so a level-3 question is not in the pool.
    $user->forceFill(['level' => 1])->save();
    actingAsStudent($user)->getJson('/api/v1/feed/next')->assertStatus(404);

    // Reach level 3 and it appears.
    $user->forceFill(['level' => 3])->save();
    actingAsStudent($user)->getJson('/api/v1/feed/next')->assertOk();

    // Level past it and it is gone again - the exact-match rule, and the reason
    // a level is a window rather than an unlock.
    $user->forceFill(['level' => 4])->save();
    actingAsStudent($user)->getJson('/api/v1/feed/next')->assertStatus(404);
});

it('serves a question with no level to every student', function () {
    $user = makeStudent(4);

    // One per pass: serving reserves a question, so the same one would be held
    // inside its grace window on the second look and prove nothing.
    Question::factory()->count(3)->inGrade(4)->subject('MATHS')->withOptions()
        ->create(['level_id' => null]);

    foreach ([1, 5, 9] as $level) {
        $user->forceFill(['level' => $level])->save();
        actingAsStudent($user)->getJson('/api/v1/feed/next')->assertOk();
    }
});

it('keeps another level\'s questions out of revision too', function () {
    $user = makeStudent(4);
    $level = App\Models\Level::query()->where('level_number', 3)->firstOrFail();

    // Answer a level-3 question while on level 3, then level up. Revision is the
    // path that hands back retired questions, so it needs the same filter.
    $pinned = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()
        ->create(['level_id' => $level->id]);

    $user->forceFill(['level' => 3])->save();
    actingAsStudent($user)->getJson('/api/v1/feed/next')->assertOk();

    actingAsStudent($user)->postJson('/api/v1/answers', [
        'question_id' => $pinned->id,
        'answer' => ['option_id' => $pinned->options->firstWhere('is_correct', true)->id],
        'time_taken_ms' => 1000,
    ])->assertOk();

    $user->forceFill(['level' => 4])->save();

    // Bank exhausted for level 4, and the retired level-3 question must not come
    // back as revision.
    actingAsStudent($user)->getJson('/api/v1/feed/next')->assertStatus(404);
});
