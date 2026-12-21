<?php

declare(strict_types=1);

use App\Enums\QuestionStateStatus;
use App\Models\Level;
use App\Models\Question;
use App\Models\Student;
use App\Models\UserQuestionState;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Collection;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);
});

function pinnedTo(int $levelNumber, int $count = 1): Collection
{
    $level = Level::query()->where('level_number', $levelNumber)->firstOrFail();

    return Question::factory()->count($count)->inGrade(4)->subject('MATHS')->withOptions()
        ->create(['level_id' => $level->id]);
}

function markState(Student $student, Question $question, QuestionStateStatus $status): void
{
    UserQuestionState::query()->create([
        'student_id' => $student->id,
        'question_id' => $question->id,
        'status' => $status,
        'attempts' => 1,
        'wrong_attempts' => $status === QuestionStateStatus::Wrong ? 1 : 0,
        // Not due for days: replay must not care.
        'next_review_at' => $status === QuestionStateStatus::Wrong ? now()->addDays(5) : null,
        'last_answered_at' => now()->subDay(),
    ]);
}

/** FeedTest's answerWith(), which only exists while that file is loaded. */
function answerReplay(Student $student, Question $question, bool $correct): TestResponse
{
    $question->loadMissing('options');

    return actingAsStudent($student)->postJson('/api/v1/answers', [
        'question_id' => $question->id,
        'answer' => ['option_id' => $question->options->firstWhere('is_correct', $correct)->id],
        'time_taken_ms' => 5000,
    ]);
}

function replayNext(Student $student, int $level): TestResponse
{
    return actingAsStudent($student)->getJson("/api/v1/feed/next?level={$level}");
}

it('replays a passed level: unanswered first, then wrong, then already-right as revision', function () {
    $student = makeStudent(4, ['level' => 3]);

    [$right, $wrong, $unseen] = pinnedTo(1, 3)->all();
    markState($student, $right, QuestionStateStatus::Correct);
    markState($student, $wrong, QuestionStateStatus::Wrong);

    $first = replayNext($student, 1)->assertOk()->json('data.0');
    expect($first['id'])->toBe($unseen->id)->and($first['is_revision'] ?? false)->toBeFalse();

    answerReplay($student, $unseen, true)->assertOk();

    // The wrong one comes back even though its review is days away.
    expect(replayNext($student, 1)->assertOk()->json('data.0.id'))->toBe($wrong->id);

    answerReplay($student, $wrong, true)->assertOk();

    // Only right answers left: served as revision, and the state stays retired.
    $revision = replayNext($student, 1)->assertOk()->json('data.0');
    expect($revision['is_revision'])->toBeTrue();
    expect(UserQuestionState::query()->where('student_id', $student->id)
        ->where('question_id', $revision['id'])->value('status'))
        ->toBe(QuestionStateStatus::Correct);
});

it('only replays questions pinned to that level', function () {
    $student = makeStudent(4, ['level' => 3]);

    Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create(['level_id' => null]);
    pinnedTo(2);

    replayNext($student, 1)->assertStatus(404)->assertJsonPath('error_code', 'NO_QUESTIONS_AVAILABLE');
});

it('refuses to replay a level the student has not reached', function () {
    $student = makeStudent(4, ['level' => 2]);
    pinnedTo(3);

    replayNext($student, 3)->assertStatus(422);
});

it('scores a replayed already-right question below a first-time answer, never zero', function () {
    $student = makeStudent(4, ['level' => 3]);
    [$question] = pinnedTo(1)->all();
    markState($student, $question, QuestionStateStatus::Correct);

    replayNext($student, 1)->assertOk();
    $points = answerReplay($student, $question, true)->assertOk()->json('data.points_awarded');

    $fresh = pinnedTo(3)->first();
    actingAsStudent($student)->getJson('/api/v1/feed/next')->assertOk();
    $firstTime = answerReplay($student, $fresh, true)->assertOk()->json('data.points_awarded');

    expect($points)->toBeGreaterThan(0)->toBeLessThan($firstTime);
});

it('leaves the ordinary feed alone after a replay', function () {
    $student = makeStudent(4, ['level' => 3]);
    pinnedTo(1);

    // No ?level= and the level-1 question is outside the window again.
    actingAsStudent($student)->getJson('/api/v1/feed/next')->assertStatus(404);
});

it('fills the Fix-it Box with missed questions from passed levels and every wrong one', function () {
    $student = makeStudent(4, ['level' => 3]);

    [$missed] = pinnedTo(1)->all();
    [$wrongUnpinned] = Question::factory()->count(1)->inGrade(4)->subject('MATHS')->withOptions()
        ->create(['level_id' => null])->all();
    markState($student, $wrongUnpinned, QuestionStateStatus::Wrong);

    // Neither of these belongs in the box: one is right, one is on a level ahead.
    [$right] = pinnedTo(2)->all();
    markState($student, $right, QuestionStateStatus::Correct);
    pinnedTo(4);

    actingAsStudent($student)->getJson('/api/v1/me/fix-it')
        ->assertOk()
        ->assertJsonPath('data.missed', 1)
        ->assertJsonPath('data.wrong', 1)
        ->assertJsonPath('data.total', 1 + 1);

    $box = fn () => actingAsStudent($student)->getJson('/api/v1/feed/next?fix_it=1');

    expect($box()->assertOk()->json('data.0.id'))->toBe($missed->id);
    answerReplay($student, $missed, true)->assertOk();

    expect($box()->assertOk()->json('data.0.id'))->toBe($wrongUnpinned->id);
    answerReplay($student, $wrongUnpinned, true)->assertOk();

    $box()->assertStatus(404)->assertJsonPath('error_code', 'NO_QUESTIONS_AVAILABLE');
});

it('says which level was reached on the answer that levels up', function () {
    $student = makeStudent(4);
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create(['level_id' => null]);

    // One point short of level 2.
    $threshold = Level::query()->where('level_number', 2)->value('points_required');
    $student->forceFill(['points_total' => $threshold - 1, 'level' => 1])->save();

    actingAsStudent($student)->getJson('/api/v1/feed/next')->assertOk();

    answerReplay($student, $question, true)
        ->assertOk()
        ->assertJsonPath('data.level_up', true)
        ->assertJsonPath('data.level.number', 2);
});
