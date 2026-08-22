<?php

declare(strict_types=1);

use App\Actions\ServeQuestions;
use App\Enums\Medium;
use App\Enums\QuestionStateStatus;
use App\Models\Level;
use App\Models\Question;
use App\Models\UserQuestionState;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);
});

/** Mark a question as answered wrongly and due for review now. */
function dueForReview(App\Models\Student $student, Question $question, string $dueAt): void
{
    UserQuestionState::query()->create([
        'student_id' => $student->id,
        'question_id' => $question->id,
        'status' => QuestionStateStatus::Wrong,
        'attempts' => 1,
        'wrong_attempts' => 1,
        'next_review_at' => $dueAt,
        'first_answered_at' => now()->subDay(),
        'last_answered_at' => now()->subDay(),
    ]);
}

/*
|--------------------------------------------------------------------------
| Reviews that can never be served must not starve the ones that can
|--------------------------------------------------------------------------
*/

it('serves an eligible due review even when ineligible ones are older', function () {
    $student = makeStudent(4);
    $levelThree = Level::query()->where('level_number', 3)->firstOrFail();

    // Answered wrong while on level 3, then levelled up. These can never be
    // served again - a pinned level is an exact match - so they sit at the head
    // of the due list forever.
    $student->forceFill(['level' => 4])->save();

    foreach (range(1, 5) as $i) {
        $stale = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()
            ->create(['level_id' => $levelThree->id]);

        dueForReview($student, $stale, now()->subDays(10 - $i)->toDateTimeString());
    }

    // One the student CAN be served, due more recently than all of those.
    $reachable = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()
        ->create(['level_id' => null]);

    dueForReview($student, $reachable, now()->subMinute()->toDateTimeString());

    $served = app(ServeQuestions::class)($student, null, 1);

    expect($served->pluck('id')->all())->toBe([$reachable->id]);
});

/*
|--------------------------------------------------------------------------
| One action instance, two children
|--------------------------------------------------------------------------
*/

it('does not carry one student\'s level over to the next', function () {
    $levelThree = Level::query()->where('level_number', 3)->firstOrFail();

    $onThree = makeStudent(4);
    $onThree->forceFill(['level' => 3])->save();

    $onFour = makeStudent(4);
    $onFour->forceFill(['level' => 4])->save();

    Question::factory()->count(2)->inGrade(4)->subject('MATHS')->withOptions()
        ->create(['level_id' => $levelThree->id]);

    // The same instance serves both children, which is what a queued job or a
    // console command doing a batch would do.
    $serve = app(ServeQuestions::class);

    expect($serve($onThree, null, 1))->toHaveCount(1);

    // The level-3 questions are not for a level-4 student, so this must find
    // nothing rather than reusing the level resolved a moment ago.
    expect(fn () => $serve($onFour, null, 1))
        ->toThrow(App\Exceptions\NoQuestionsAvailableException::class);
});

/*
|--------------------------------------------------------------------------
| The filters still hold together
|--------------------------------------------------------------------------
*/

it('applies medium, class, level and general in one pass', function () {
    $student = makeStudent(4, ['medium_preference' => Medium::English]);
    $student->forceFill(['level' => 2])->save();

    $levelTwo = Level::query()->where('level_number', 2)->firstOrFail();
    $levelNine = Level::query()->where('level_number', 9)->first();

    // The only one that passes every gate.
    $wanted = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()
        ->create(['medium' => null, 'level_id' => $levelTwo->id, 'is_general' => true]);

    // Each of these fails exactly one.
    Question::factory()->inGrade(4)->subject('MATHS')->withOptions()
        ->create(['medium' => Medium::Malayalam, 'level_id' => null]);
    Question::factory()->inGrade(9)->subject('MATHS')->withOptions()
        ->create(['medium' => Medium::English, 'level_id' => null]);
    Question::factory()->inGrade(4)->subject('MATHS')->withOptions()
        ->create(['medium' => Medium::English, 'is_general' => false]);

    if ($levelNine !== null) {
        Question::factory()->inGrade(4)->subject('MATHS')->withOptions()
            ->create(['medium' => Medium::English, 'level_id' => $levelNine->id]);
    }

    $served = app(ServeQuestions::class)($student, null, 1);

    expect($served->pluck('id')->all())->toBe([$wanted->id]);
});
