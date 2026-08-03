<?php

declare(strict_types=1);

use App\Enums\Difficulty;
use App\Enums\Medium;
use App\Enums\QuestionStateStatus;
use App\Enums\QuestionType;
use App\Models\Question;
use App\Models\UserQuestionState;
use Carbon\CarbonImmutable;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/**
 * `GET /feed/next?type=` narrows the pool to one kind of question.
 *
 * Before this existed the app's quiz-type tiles were decorative: tapping "Fill
 * in the blanks" re-titled the screen and served whatever the feed felt like,
 * which - with a bank that is mostly multiple choice - meant multiple choice.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    $this->student = makeStudent(4, ['medium_preference' => Medium::English]);
});

/** Makes one question of each type, all eligible for the student. */
function bankOfEveryType(): void
{
    foreach (QuestionType::cases() as $type) {
        Question::factory()
            ->count(3)
            ->inGrade(3)
            ->medium(Medium::English)
            ->difficulty(Difficulty::Easy)
            ->withOptions()
            ->create(['type' => $type]);
    }
}

it('serves only the requested type', function (): void {
    bankOfEveryType();

    foreach (QuestionType::cases() as $type) {
        $response = actingAsStudent($this->student)
            ->getJson('/api/v1/feed/next?type='.$type->value);

        $response->assertOk();

        expect($response->json('data'))->not->toBeEmpty()
            ->and(collect($response->json('data'))->pluck('type')->unique()->all())
            ->toBe([$type->value], "asking for {$type->value} returned something else");
    }
});

/**
 * The one that would have slipped through. Reviews are selected by due date, so
 * a type filter applied only to fresh questions would answer "Fill in the
 * blanks" with a multiple-choice question the moment a review fell due.
 */
it('honours the type on questions coming back for review', function (): void {
    bankOfEveryType();

    // Enough fill-blanks to outlast the loop: a serve is reserved for a grace
    // window, so three would be exhausted after three turns and the test would
    // be measuring the empty pool rather than the filter.
    Question::factory()
        ->count(6)
        ->inGrade(3)
        ->medium(Medium::English)
        ->difficulty(Difficulty::Easy)
        ->create(['type' => QuestionType::FillBlank]);

    $mcq = Question::query()->where('type', QuestionType::Mcq)->firstOrFail();

    UserQuestionState::query()->create([
        'student_id' => $this->student->id,
        'question_id' => $mcq->id,
        'status' => QuestionStateStatus::Wrong,
        'attempts' => 1,
        'next_review_at' => CarbonImmutable::now()->subDay(),
    ]);

    for ($i = 0; $i < 6; $i++) {
        $data = actingAsStudent($this->student)
            ->getJson('/api/v1/feed/next?type='.QuestionType::FillBlank->value)
            ->json('data');

        expect(collect($data)->pluck('type')->unique()->all())
            ->toBe([QuestionType::FillBlank->value]);
    }
});

it('says there is nothing rather than serving another type', function (): void {
    Question::factory()
        ->inGrade(3)
        ->medium(Medium::English)
        ->difficulty(Difficulty::Easy)
        ->withOptions()
        ->create(['type' => QuestionType::Mcq]);

    actingAsStudent($this->student)
        ->getJson('/api/v1/feed/next?type='.QuestionType::Match->value)
        ->assertStatus(404)
        ->assertJsonPath('error_code', 'NO_QUESTIONS_AVAILABLE');
});

it('rejects a type that is not a question type', function (): void {
    actingAsStudent($this->student)
        ->getJson('/api/v1/feed/next?type=crossword')
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'VALIDATION_ERROR');
});

it('combines the type with the subject filter', function (): void {
    bankOfEveryType();

    $target = Question::query()->where('type', QuestionType::TrueFalse)->firstOrFail();

    $data = actingAsStudent($this->student)
        ->getJson("/api/v1/feed/next?type=true_false&subject_id={$target->subject_id}")
        ->assertOk()
        ->json('data');

    expect($data)->not->toBeEmpty();

    foreach ($data as $question) {
        expect($question['type'])->toBe('true_false');
    }
});
