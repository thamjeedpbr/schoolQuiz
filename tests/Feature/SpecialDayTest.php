<?php

declare(strict_types=1);

use App\Enums\Medium;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Student;
use App\Support\AppSettings;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
});

/** @param  array<string, mixed>  $with */
function specialDay(int $questions, array $with = []): QuestionGroup
{
    $group = QuestionGroup::factory()->create($with);
    $made = Question::factory()->count($questions)->inGrade(4)->subject('MATHS')->withOptions()->create(['is_general' => false]);

    $group->questions()->sync($made->values()->mapWithKeys(fn (Question $q, int $i) => [$q->id => ['order' => $i]])->all());

    return $group;
}

function openDay(Student $student, QuestionGroup $group): TestResponse
{
    return actingAsStudent($student)->getJson("/api/v1/question-groups/{$group->id}?sets=1");
}

function answerIn(Student $student, int $questionId, bool $right = true): TestResponse
{
    $options = Question::query()->with('options')->findOrFail($questionId)->options;

    return actingAsStudent($student)->postJson('/api/v1/answers', [
        'question_id' => $questionId,
        'answer' => ['option_id' => $options->firstWhere('is_correct', $right)->id],
        'time_taken_ms' => 3000,
    ]);
}

/** Answers everything the open set still holds. */
function finishSet(Student $student, QuestionGroup $group, bool $right = true): void
{
    foreach (openDay($student, $group)->json('data.questions') as $question) {
        answerIn($student, $question['id'], $right)->assertOk();
    }
}

it('splits a special day into sets of five and hands out only the first', function (): void {
    $student = makeStudent(4);
    $group = specialDay(12);
    $ids = $group->questions()->pluck('questions.id')->all();

    $response = openDay($student, $group)->assertOk();

    expect(array_column($response->json('data.questions'), 'id'))->toBe(array_slice($ids, 0, 5))
        ->and(array_column($response->json('data.sets'), 'total'))->toBe([5, 5, 2])
        ->and(array_column($response->json('data.sets'), 'status'))->toBe(['current', 'locked', 'locked'])
        ->and($response->json('data.current_set'))->toBe(1)
        ->and($response->json('data.report'))->toBe([
            'total' => 12, 'attended' => 0, 'pending' => 12, 'correct' => 0, 'wrong' => 0, 'percent' => 0, 'points' => 0,
        ])
        ->and($response->json('data.certificate.earned'))->toBeFalse();

    $encoded = json_encode($response->json('data.questions'));
    expect($encoded)->not->toContain('is_correct')->not->toContain('explanation');

    // A set that has not opened yet cannot be answered early.
    answerIn($student, $ids[5])->assertStatus(409);
});

it('opens the next five once all five are attended, right or wrong', function (): void {
    $student = makeStudent(4);
    $group = specialDay(12);
    $ids = $group->questions()->pluck('questions.id')->all();

    openDay($student, $group);
    answerIn($student, $ids[0], right: false)->assertOk();

    foreach (array_slice($ids, 1, 3) as $id) {
        answerIn($student, $id)->assertOk();
    }

    // Four done: the wrong one is not asked again yet, only the one left.
    expect(array_column(openDay($student, $group)->json('data.questions'), 'id'))->toBe([$ids[4]]);

    answerIn($student, $ids[4])->assertOk();

    $response = openDay($student, $group);

    expect(array_column($response->json('data.questions'), 'id'))->toBe(array_slice($ids, 5, 5))
        ->and($response->json('data.sets.0'))->toMatchArray(['attended' => 5, 'correct' => 4, 'status' => 'done'])
        ->and($response->json('data.sets.1.status'))->toBe('current')
        ->and($response->json('data.report'))->toMatchArray(['attended' => 5, 'pending' => 7, 'correct' => 4, 'wrong' => 1, 'percent' => 41])
        ->and($response->json('data.report.points'))->toBeGreaterThan(0);

    // The tile in the listing says the same.
    expect(actingAsStudent($student)->getJson('/api/v1/question-groups')->json('data.0.progress'))
        ->toBe(['total' => 12, 'attended' => 5, 'percent' => 41]);
});

it('gives the certificate only when every question is attended, then offers the missed ones', function (): void {
    $student = makeStudent(4);
    $group = specialDay(7);
    $ids = $group->questions()->pluck('questions.id')->all();

    finishSet($student, $group, right: false);
    expect(openDay($student, $group)->json('data.certificate'))
        ->toBe(['enabled' => true, 'earned' => false, 'completed_at' => null]);

    openDay($student, $group);
    answerIn($student, $ids[5])->assertOk();
    // One question short is still no certificate.
    expect(openDay($student, $group)->json('data.certificate.earned'))->toBeFalse();
    answerIn($student, $ids[6])->assertOk();

    $done = openDay($student, $group);

    expect($done->json('data.report'))->toMatchArray(['pending' => 0, 'percent' => 100, 'correct' => 2, 'wrong' => 5])
        ->and($done->json('data.current_set'))->toBeNull()
        ->and($done->json('data.certificate.earned'))->toBeTrue()
        ->and($done->json('data.certificate.completed_at'))->not->toBeNull()
        ->and(array_column($done->json('data.questions'), 'id'))->toBe(array_slice($ids, 0, 5));

    // Practising a missed one keeps the certificate and the date on it.
    answerIn($student, $ids[0])->assertOk();
    expect(openDay($student, $group)->json('data.certificate'))->toBe($done->json('data.certificate'));
});

it('brings the other missed questions round before repeating the same five', function (): void {
    $student = makeStudent(4);
    $group = specialDay(7);
    $ids = $group->questions()->pluck('questions.id')->all();

    finishSet($student, $group, right: false);
    finishSet($student, $group, right: false);
    $this->travel(1)->minutes();
    finishSet($student, $group, right: false);

    expect(array_slice(array_column(openDay($student, $group)->json('data.questions'), 'id'), 0, 7))
        ->toContain($ids[5], $ids[6]);
});

it('offers no certificate while certificates are switched off', function (): void {
    AppSettings::set(AppSettings::CERTIFICATES_ENABLED, false);

    $student = makeStudent(4);
    $group = specialDay(2);
    finishSet($student, $group);

    expect(openDay($student, $group)->json('data.certificate'))->toMatchArray(['enabled' => false, 'earned' => false]);
});

it('leaves passages, and apps that do not ask for sets, exactly as they were', function (): void {
    $student = makeStudent(4);
    $group = specialDay(7);
    $passage = specialDay(7, QuestionGroup::factory()->readAndAnswer()->raw());

    $plain = actingAsStudent($student)->getJson("/api/v1/question-groups/{$group->id}");
    expect($plain->json('data.questions'))->toHaveCount(7)
        ->and($plain->json('data'))->not->toHaveKey('sets');

    $read = openDay($student, $passage);
    expect($read->json('data.questions'))->toHaveCount(7)
        ->and($read->json('data'))->not->toHaveKey('sets');

    actingAsStudent($student)->getJson("/api/v1/question-groups/{$passage->id}/leaderboard")->assertStatus(404);
});

it('ranks children on the special day alone', function (): void {
    $first = makeStudent(4);
    $second = makeStudent(4);
    $idle = makeStudent(4);
    $group = specialDay(3);
    $other = specialDay(3);

    finishSet($first, $group);
    finishSet($second, $other);
    openDay($second, $group);
    answerIn($second, (int) $group->questions()->first()->id)->assertOk();

    $board = actingAsStudent($second)->getJson("/api/v1/question-groups/{$group->id}/leaderboard")->assertOk();

    expect($board)->toBeSuccessEnvelope()
        ->and(array_map(fn (array $e): int => $e['student']['id'], $board->json('data.entries')))->toBe([$first->id, $second->id])
        ->and(array_column($board->json('data.entries'), 'rank'))->toBe([1, 2])
        ->and($board->json('data.my_rank'))->toBe(2)
        // In the list already, so not repeated beside it.
        ->and($board->json('data.me'))->toBeNull()
        ->and($board->json('data.entries.1'))->toMatchArray(['is_me' => true, 'correct' => 1, 'answered' => 1])
        ->and($board->json('data.out_of'))->toBe(2);

    // Nobody is listed for nothing.
    expect(actingAsStudent($idle)->getJson("/api/v1/question-groups/{$group->id}/leaderboard")->json('data.my_rank'))->toBeNull();
});

it('counts a question once on the board, however often it is answered, and moves the child at once', function (): void {
    $student = makeStudent(4);
    $group = specialDay(1);
    $id = (int) $group->questions()->first()->id;
    $board = fn () => actingAsStudent($student)->getJson("/api/v1/question-groups/{$group->id}/leaderboard")->json('data.entries.0');

    openDay($student, $group);
    answerIn($student, $id, right: false)->assertOk();
    expect($board())->toBeNull();

    // The board above is cached; the child's own place is not.
    openDay($student, $group);
    answerIn($student, $id)->assertOk();
    $after = $board();
    expect($after)->toMatchArray(['rank' => 1, 'correct' => 1]);

    // Again, as revision: scored on the main boards, worth nothing more here.
    answerIn($student, $id)->assertOk();
    expect($board())->toBe($after);
});

it('shares a place between equal children', function (): void {
    $group = specialDay(2);
    $students = [makeStudent(4), makeStudent(4)];

    foreach ($students as $student) {
        finishSet($student, $group);
    }

    $board = actingAsStudent($students[0])->getJson("/api/v1/question-groups/{$group->id}/leaderboard");

    expect(array_column($board->json('data.entries'), 'rank'))->toBe([1, 1]);
});

it('lists ten places and gives a child further down their own', function (): void {
    config(['quiz.ranking.board_size' => 1]);

    $group = specialDay(2);
    [$first, $second] = [makeStudent(4), makeStudent(4)];
    finishSet($first, $group);
    openDay($second, $group);
    answerIn($second, (int) $group->questions()->first()->id)->assertOk();

    $board = actingAsStudent($second)->getJson("/api/v1/question-groups/{$group->id}/leaderboard");

    expect($board->json('data.entries'))->toHaveCount(1)
        ->and($board->json('data.me'))->toMatchArray(['rank' => 2, 'is_me' => true])
        ->and($board->json('data.me.student.id'))->toBe($second->id);
});

it('keeps the board behind the same gate as the day', function (): void {
    $student = makeStudent(4);

    foreach ([['ends_at' => now()->subDay()], ['is_active' => false], ['medium' => Medium::English]] as $with) {
        $group = specialDay(1, $with);
        actingAsStudent($student)->getJson("/api/v1/question-groups/{$group->id}/leaderboard")->assertStatus(404);
    }
});
