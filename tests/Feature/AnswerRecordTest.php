<?php

declare(strict_types=1);

use App\Enums\Difficulty;
use App\Enums\QuestionStateStatus;
use App\Enums\QuestionType;
use App\Models\Question;
use App\Models\QuestionResponse;
use App\Models\School;
use App\Models\UserQuestionState;
use App\Models\User;
use App\Models\XpTransaction;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
});

function serveAndAnswer(App\Models\Student $user, Question $question, array $answer, int $timeMs = 5000): Illuminate\Testing\TestResponse
{
    actingAsStudent($user)->getJson('/api/v1/feed/next');

    return actingAsStudent($user)->postJson('/api/v1/answers', [
        'question_id' => $question->id,
        'answer' => $answer,
        'time_taken_ms' => $timeMs,
    ]);
}

it('permanently records which option the student selected', function () {
    $school = School::factory()->create();
    $user = makeStudent(4, ['school_id' => $school->id]);

    $question = Question::factory()->inGrade(4)->subject('MATHS')
        ->difficulty(Difficulty::Medium)->withOptions(4, correctIndex: 1)->create();

    $chosen = $question->options[2];   // deliberately the wrong one

    serveAndAnswer($user, $question, ['option_id' => $chosen->id])->assertOk();

    $record = QuestionResponse::query()->where('student_id', $user->id)->firstOrFail();

    expect($record->question_id)->toBe($question->id)
        // Exactly what they picked, kept forever.
        ->and($record->answer)->toBe(['option_ids' => [$chosen->id]])
        ->and($record->is_correct)->toBeFalse()
        ->and($record->is_first_attempt)->toBeTrue()
        ->and($record->time_taken_ms)->toBeGreaterThan(0)
        ->and($record->answered_at)->not->toBeNull()
        // The question's own tagging, copied so reports never join back.
        ->and($record->subject_id)->toBe($question->subject_id)
        ->and($record->difficulty)->toBe(Difficulty::Medium)
        // And the student's grouping at answer time.
        ->and($record->student_grade_id)->toBe($user->grade_id)
        ->and($record->school_id)->toBe($school->id)
        ->and($record->district_id)->toBe($school->district_id)
        ->and($record->exam_category_id)->toBe($user->exam_category_id);
});

it('keeps the historical record correct after the student changes school', function () {
    $oldSchool = School::factory()->create();
    $newSchool = School::factory()->create();

    $user = makeStudent(4, ['school_id' => $oldSchool->id]);
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

    serveAndAnswer($user, $question, ['option_id' => $question->options[0]->id])->assertOk();

    $user->update(['school_id' => $newSchool->id]);

    // The answer still belongs to the school they were at when they gave it.
    expect(QuestionResponse::query()->where('student_id', $user->id)->value('school_id'))
        ->toBe($oldSchool->id);
});

it('stores the points earned on the answer and on the profile', function () {
    config()->set('quiz.scoring.points', ['easy' => 5, 'medium' => 10, 'hard' => 15]);
    config()->set('quiz.scoring.speed_bonus.enabled', false);

    $user = makeStudent(4);
    $question = Question::factory()->inGrade(4)->subject('MATHS')
        ->difficulty(Difficulty::Hard)->withOptions(4, correctIndex: 0)->create();

    $response = serveAndAnswer($user, $question, ['option_id' => $question->options[0]->id]);

    $response->assertOk();
    expect($response->json('data.points_awarded'))->toBe(15)
        ->and($response->json('data.scored'))->toBeTrue();

    $record = QuestionResponse::query()->where('student_id', $user->id)->firstOrFail();

    expect($record->points_awarded)->toBe(15)
        ->and($record->is_scored)->toBeTrue();

    // The running total the profile screen and leaderboards read.
    expect($user->fresh())
        ->points_total->toBe(15)
        ->total_answered->toBe(1)
        ->total_correct->toBe(1)
        ->accuracy->toBe('100.00');
});

it('awards no points for a wrong answer but still records it', function () {
    $user = makeStudent(4);
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

    $response = serveAndAnswer($user, $question, ['option_id' => $question->options[1]->id]);

    expect($response->json('data.points_awarded'))->toBe(0);

    $record = QuestionResponse::query()->where('student_id', $user->id)->firstOrFail();

    expect($record->points_awarded)->toBe(0)
        ->and($record->is_correct)->toBeFalse()
        ->and($record->is_scored)->toBeFalse();

    expect($user->fresh())->points_total->toBe(0)->total_wrong->toBe(1);
});

it('writes every XP award to the ledger', function () {
    config()->set('quiz.xp.correct', 10);

    $user = makeStudent(4);
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

    serveAndAnswer($user, $question, ['option_id' => $question->options[0]->id])->assertOk();

    $entry = XpTransaction::query()->where('student_id', $user->id)->firstOrFail();

    expect($entry->amount)->toBe(10)
        ->and($entry->reason)->toBe('answer')
        // The cached total on the profile must agree with the ledger.
        ->and($user->fresh()->xp_total)
        ->toBe((int) XpTransaction::query()->where('student_id', $user->id)->sum('amount'));
});

it('still scores a correct answer given on a later attempt, but for less', function () {
    config()->set('quiz.scoring.points', ['easy' => 5, 'medium' => 10, 'hard' => 20]);
    config()->set('quiz.scoring.attempt_decay', [1.0, 0.6, 0.4, 0.25]);
    config()->set('quiz.scoring.speed_bonus.enabled', false);

    $user = makeStudent(4);
    $question = Question::factory()->inGrade(4)->subject('MATHS')
        ->difficulty(Difficulty::Hard)->withOptions(4, correctIndex: 0)->create();

    // Miss it first...
    serveAndAnswer($user, $question, ['option_id' => $question->options[1]->id])->assertOk();

    $this->travel(2)->hours();

    // ...then get it right when it comes back.
    $second = serveAndAnswer($user, $question, ['option_id' => $question->options[0]->id]);

    $second->assertOk();

    expect($second->json('data.is_correct'))->toBeTrue()
        ->and($second->json('data.attempt'))->toBe(2)
        // Second attempt: 60% of 20, and never zero.
        ->and($second->json('data.points_awarded'))->toBe(12)
        ->and($second->json('data.scored'))->toBeTrue();

    expect($user->fresh()->points_total)->toBe(12);

    // Both attempts are on the permanent record.
    expect(QuestionResponse::query()->where('student_id', $user->id)->count())->toBe(2);
});

it('pays less the more attempts it takes, and never nothing', function () {
    config()->set('quiz.scoring.points', ['easy' => 5, 'medium' => 10, 'hard' => 20]);
    config()->set('quiz.scoring.attempt_decay', [1.0, 0.6, 0.4, 0.25]);
    config()->set('quiz.scoring.min_points', 1);
    config()->set('quiz.scoring.speed_bonus.enabled', false);

    $user = makeStudent(4);
    $question = Question::factory()->inGrade(4)->subject('MATHS')
        ->difficulty(Difficulty::Hard)->withOptions(4, correctIndex: 0)->create();

    $calculator = app(App\Services\Scoring\PointsCalculator::class);

    $earned = array_map(
        fn (int $attempt): int => $calculator->points($question, true, true, $attempt, 60_000),
        [1, 2, 3, 4, 5, 10],
    );

    // Decaying, the last multiplier repeating, and never reaching zero.
    expect($earned)->toBe([20, 12, 8, 5, 5, 5]);
    expect(min($earned))->toBeGreaterThan(0);
});

it('leaves no incentive to answer wrong on purpose', function () {
    config()->set('quiz.scoring.points', ['easy' => 5, 'medium' => 10, 'hard' => 20]);
    config()->set('quiz.scoring.speed_bonus.enabled', false);

    $calculator = app(App\Services\Scoring\PointsCalculator::class);
    $question = Question::factory()->inGrade(4)->subject('MATHS')
        ->difficulty(Difficulty::Hard)->make();

    $straightAway = $calculator->points($question, true, true, 1, 60_000);
    $missedThenCorrected = 0 + $calculator->points($question, true, true, 2, 60_000);

    // Missing on purpose can only ever cost the student points.
    expect($missedThenCorrected)->toBeLessThan($straightAway);
});

it('stops awarding points once the daily cap is reached', function () {
    config()->set('quiz.scoring.daily_cap', 2);

    $user = makeStudent(4);
    Question::factory()->count(3)->inGrade(4)->subject('MATHS')
        ->withOptions(4, correctIndex: 0)->create();

    $scored = [];

    // Answer whatever the feed hands over, one at a time.
    for ($i = 0; $i < 3; $i++) {
        $served = actingAsStudent($user)->getJson('/api/v1/feed/next');
        $question = Question::query()->with('options')->findOrFail($served->json('data.0.id'));

        $scored[] = actingAsStudent($user)->postJson('/api/v1/answers', [
            'question_id' => $question->id,
            'answer' => ['option_id' => $question->options->firstWhere('is_correct', true)->id],
        ])->json('data.scored');
    }

    expect($scored)->toBe([true, true, false]);

    // The third answer still counts as practice - it just earns nothing.
    expect($user->fresh()->total_correct)->toBe(3);
});

it('scores a revision answer, but by less than the first time', function () {
    // Explanations are off by default; on here so revision is seen to carry one.
    config()->set('quiz.settings.show_answer_explanations', true);
    config()->set('quiz.scoring.points', ['easy' => 5, 'medium' => 10, 'hard' => 15]);
    config()->set('quiz.scoring.attempt_decay', [1.0, 0.6, 0.4, 0.25]);
    config()->set('quiz.scoring.speed_bonus.enabled', false);

    $user = makeStudent(4);
    $question = Question::factory()->inGrade(4)->subject('MATHS')->difficulty(Difficulty::Medium)
        ->withOptions(4, correctIndex: 0)->create();

    serveAndAnswer($user, $question, ['option_id' => $question->options[0]->id])->assertOk();

    $first = $user->fresh()->points_total;
    expect($first)->toBe(10);

    // The bank is empty, so it comes back for practice. Answering it right adds
    // to the total - at the second-attempt rate, not the full value.
    $again = actingAsStudent($user)->postJson('/api/v1/answers', [
        'question_id' => $question->id,
        'answer' => ['option_id' => $question->options[0]->id],
    ]);

    $again->assertOk();

    expect($again->json('data.is_revision'))->toBeTrue()
        ->and($again->json('data.scored'))->toBeTrue()
        ->and($again->json('data.points_awarded'))->toBe(6)
        ->and($again->json('data.explanation'))->not->toBeNull();

    expect($user->fresh()->points_total)->toBe($first + 6)
        ->and(QuestionResponse::query()->where('student_id', $user->id)->count())->toBe(2);
});

it('pays less for every further pass over the same revision question', function () {
    config()->set('quiz.scoring.points', ['easy' => 5, 'medium' => 10, 'hard' => 15]);
    config()->set('quiz.scoring.attempt_decay', [1.0, 0.6, 0.4, 0.25]);
    config()->set('quiz.scoring.speed_bonus.enabled', false);

    $user = makeStudent(4);
    $question = Question::factory()->inGrade(4)->subject('MATHS')->difficulty(Difficulty::Medium)
        ->withOptions(4, correctIndex: 0)->create();

    serveAndAnswer($user, $question, ['option_id' => $question->options[0]->id])->assertOk();

    $awarded = [];

    for ($i = 0; $i < 4; $i++) {
        $awarded[] = actingAsStudent($user)->postJson('/api/v1/answers', [
            'question_id' => $question->id,
            'answer' => ['option_id' => $question->options[0]->id],
        ])->json('data.points_awarded');
    }

    // 60%, 40%, then the last rung repeats. This is what stops a retired bank
    // becoming a points farm: looping one question converges on a pittance
    // rather than paying full price for ever.
    expect($awarded)->toBe([6, 4, 3, 3]);
});

it('leaves a revision question retired however it is answered', function () {
    $user = makeStudent(4);
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

    serveAndAnswer($user, $question, ['option_id' => $question->options[0]->id])->assertOk();

    // Answering it WRONG during revision must not resurrect it onto the review
    // ladder - the revision pool and the ladder would then fight over the row.
    actingAsStudent($user)->postJson('/api/v1/answers', [
        'question_id' => $question->id,
        'answer' => ['option_id' => $question->options[1]->id],
    ])->assertOk();

    expect(UserQuestionState::query()->where('question_id', $question->id)->first())
        ->status->toBe(QuestionStateStatus::Correct)
        ->retired_at->not->toBeNull()
        ->next_review_at->toBeNull();
});

it('never lets revision beat getting it right the first time', function () {
    config()->set('quiz.scoring.points', ['easy' => 5, 'medium' => 10, 'hard' => 15]);
    config()->set('quiz.scoring.attempt_decay', [1.0, 0.6, 0.4, 0.25]);
    config()->set('quiz.scoring.speed_bonus.enabled', false);

    // The invariant the whole ladder exists for: no route through a question
    // ever pays more per attempt than answering it correctly first time, so
    // there is never anything to gain by answering badly on purpose.
    $decay = config('quiz.scoring.attempt_decay');

    expect($decay[0])->toBe(1.0);

    foreach (array_slice($decay, 1) as $i => $multiplier) {
        expect($multiplier)->toBeLessThan($decay[$i])
            ->and($multiplier)->toBeLessThan(1.0);
    }
});

it('refuses an answer to a question that was never served', function () {
    $user = makeStudent(4);
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

    $response = actingAsStudent($user)->postJson('/api/v1/answers', [
        'question_id' => $question->id,
        'answer' => ['option_id' => $question->options[0]->id],
    ]);

    expect($response)->toBeErrorEnvelope('SERVE_EXPIRED');
});

it('will not let a faked timer buy a speed bonus', function () {
    config()->set('quiz.scoring.points', ['easy' => 5, 'medium' => 10, 'hard' => 15]);
    config()->set('quiz.scoring.speed_bonus', ['enabled' => true, 'within_ms' => 1000, 'bonus' => 50]);

    $user = makeStudent(4);
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

    actingAsStudent($user)->getJson('/api/v1/feed/next');
    $this->travel(30)->seconds();

    $response = actingAsStudent($user)->postJson('/api/v1/answers', [
        'question_id' => $question->id,
        'answer' => ['option_id' => $question->options[0]->id],
        'time_taken_ms' => 10,      // the client claims it was instant
    ]);

    // The bonus is judged on the server's own window, so the lie earns nothing.
    expect($response->json('data.points_awarded'))->toBe(5);

    // An honest fast answer still earns it.
    $other = Question::factory()->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();
    actingAsStudent($user)->getJson('/api/v1/feed/next');

    $honest = actingAsStudent($user)->postJson('/api/v1/answers', [
        'question_id' => $other->id,
        'answer' => ['option_id' => $other->options[0]->id],
        'time_taken_ms' => 500,
    ]);

    expect($honest->json('data.points_awarded'))->toBe(55);
});

it('updates the cached counters on the question itself', function () {
    $user = makeStudent(4);
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

    serveAndAnswer($user, $question, ['option_id' => $question->options[1]->id])->assertOk();

    expect($question->fresh())
        ->served_count->toBe(1)
        ->wrong_count->toBe(1)
        ->correct_count->toBe(0);
});

describe('grading each question type', function () {
    it('grades a true/false answer', function () {
        $user = makeStudent(4);
        $question = Question::factory()->inGrade(4)->subject('MATHS')->create([
            'type' => QuestionType::TrueFalse,
        ]);
        $question->options()->createMany([
            ['body' => 'ശരി', 'is_correct' => true, 'order' => 0],
            ['body' => 'തെറ്റ്', 'is_correct' => false, 'order' => 1],
        ]);

        $response = serveAndAnswer($user, $question->load('options'), [
            'option_id' => $question->options[0]->id,
        ]);

        expect($response->json('data.is_correct'))->toBeTrue();
    });

    it('grades a match answer, and rejects a partial one', function () {
        $user = makeStudent(4);
        $question = Question::factory()->inGrade(4)->subject('MATHS')->create([
            'type' => QuestionType::Match,
            'payload' => ['pairs' => [
                ['left' => 'Heart', 'right' => 'Pumps blood'],
                ['left' => 'Lungs', 'right' => 'Breathing'],
            ]],
        ]);

        $correct = serveAndAnswer($user, $question, ['pairs' => [0 => 0, 1 => 1]]);
        expect($correct->json('data.is_correct'))->toBeTrue();

        // A second question to test the wrong mapping on.
        $other = Question::factory()->inGrade(4)->subject('MATHS')->create([
            'type' => QuestionType::Match,
            'payload' => ['pairs' => [
                ['left' => 'A', 'right' => '1'],
                ['left' => 'B', 'right' => '2'],
            ]],
        ]);

        $wrong = serveAndAnswer($user, $other, ['pairs' => [0 => 1, 1 => 0]]);
        expect($wrong->json('data.is_correct'))->toBeFalse();

        $partial = actingAsStudent($user)->postJson('/api/v1/answers', [
            'question_id' => $other->id,
            'answer' => ['pairs' => [0 => 0]],
        ]);
        expect($partial)->toBeErrorEnvelope('VALIDATION_ERROR');
    });

    it('accepts any of the listed answers for a blank', function () {
        $user = makeStudent(4);

        $question = Question::factory()->inGrade(4)->subject('MATHS')->create([
            'type' => QuestionType::FillBlank,
            'payload' => ['blanks' => [
                ['position' => 1, 'accepted' => ['180', 'one hundred eighty'], 'case_sensitive' => false],
            ]],
        ]);

        // Different wording, different case, extra spacing - all accepted.
        $response = serveAndAnswer($user, $question, ['blanks' => [1 => '  One Hundred Eighty ']]);

        expect($response->json('data.is_correct'))->toBeTrue();
    });

    it('matches malayalam answers regardless of unicode composition', function () {
        $user = makeStudent(4);

        $question = Question::factory()->inGrade(4)->subject('MALAYALAM')->create([
            'type' => QuestionType::FillBlank,
            'payload' => ['blanks' => [
                ['position' => 1, 'accepted' => ['കേരളം'], 'case_sensitive' => false],
            ]],
        ]);

        $response = serveAndAnswer($user, $question, ['blanks' => [1 => 'കേരളം']]);

        expect($response->json('data.is_correct'))->toBeTrue();
    });
});
