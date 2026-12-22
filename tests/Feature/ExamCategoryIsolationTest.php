<?php

declare(strict_types=1);

use App\Models\ExamCategory;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Student;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/*
 * Each exam category is its own world (docs/exam-tracks-plan.md): a student is
 * only ever served, and may only ever answer, their own category's questions -
 * in the feed, in revision, in a group and in the daily quiz.
 *
 * The test seed keeps the real class map: class 4 is LSS, class 7 is USS.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
});

function answerInCategory(Student $student, Question $question, bool $correct = true)
{
    $question->loadMissing('options');

    return actingAsStudent($student)->postJson('/api/v1/answers', [
        'question_id' => $question->id,
        'answer' => ['option_id' => $question->options->firstWhere('is_correct', $correct)->id],
        'time_taken_ms' => 3000,
    ]);
}

/** Every question id the feed hands this student until it runs dry, answering each correctly. */
function drainFeed(Student $student, int $max = 30): array
{
    $seen = [];

    for ($i = 0; $i < $max; $i++) {
        $response = actingAsStudent($student)->getJson('/api/v1/feed/next');

        if ($response->status() !== 200) {
            break;
        }

        $question = Question::query()->findOrFail($response->json('data.0.id'));
        $seen[] = $question->id;

        if ($response->json('data.0.is_revision')) {
            break;
        }

        answerInCategory($student, $question)->assertOk();
    }

    return $seen;
}

it('never serves a question from another exam category', function () {
    $uss = makeStudent(7);

    // Class 3, so eligible by class - only the category keeps them out.
    $lss = Question::factory()->count(5)->inGrade(3)->inExamCategory('LSS')->subject('MATHS')->withOptions()->create();
    $own = Question::factory()->count(2)->inGrade(6)->inExamCategory('USS')->subject('MATHS')->withOptions()->create();

    $seen = drainFeed($uss);

    expect($seen)->not->toBeEmpty()
        ->and(array_intersect($seen, $lss->modelKeys()))->toBeEmpty()
        ->and(array_diff($seen, $own->modelKeys()))->toBeEmpty();
});

it('keeps other categories out of revision once the bank is exhausted', function () {
    $uss = makeStudent(7);

    // Revision rebuilds its own eligibility rather than going through the pool,
    // so it is the path that would leak another category's retired questions.
    $own = Question::factory()->inGrade(7)->inExamCategory('USS')->subject('MATHS')->withOptions()->create();
    $other = Question::factory()->inGrade(3)->inExamCategory('LSS')->subject('MATHS')->withOptions()->create();

    // Retire the LSS question for this student as if they had met it before
    // switching category, so it is a revision candidate in every other respect.
    $uss->questionStates()->create([
        'question_id' => $other->id,
        'status' => 'correct',
        'attempts' => 1,
        'last_answered_at' => now(),
    ]);

    actingAsStudent($uss)->getJson('/api/v1/feed/next')->assertOk();
    answerInCategory($uss, $own)->assertOk();

    for ($i = 0; $i < 5; $i++) {
        $response = actingAsStudent($uss)->getJson('/api/v1/feed/next')->assertOk();

        expect($response->json('data.0.is_revision'))->toBeTrue()
            ->and($response->json('data.0.id'))->toBe($own->id);
    }
});

it('treats a question with no category as the default category', function () {
    $lss = makeStudent(4);
    $uss = makeStudent(7);

    $untagged = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create(['exam_category_id' => null]);

    expect(drainFeed($lss))->toContain($untagged->id);

    actingAsStudent($uss)->getJson('/api/v1/feed/next')->assertStatus(404);
});

it('refuses an answer to another category\'s question, even one served before a switch', function () {
    $student = makeStudent(4);
    $question = Question::factory()->inGrade(4)->inExamCategory('LSS')->subject('MATHS')->withOptions()->create();

    actingAsStudent($student)->getJson('/api/v1/feed/next')->assertOk();

    // Served while on LSS, then moved to USS before answering.
    onExamCategory($student, 'USS');

    $response = answerInCategory($student, $question)->assertStatus(409);

    expect($response)->toBeErrorEnvelope('SERVE_EXPIRED')
        ->and($student->refresh()->points_total)->toBe(0);
});

it('neither lists nor opens another category\'s question group', function () {
    $uss = makeStudent(7);

    $group = QuestionGroup::factory()->create(['exam_category_id' => categoryId('LSS')]);
    $group->questions()->sync(
        Question::factory()->count(2)->inGrade(3)->inExamCategory('LSS')->subject('MATHS')->withOptions()->create()->modelKeys(),
    );

    expect(actingAsStudent($uss)->getJson('/api/v1/question-groups')->assertOk()->json('data'))->toBeEmpty();

    actingAsStudent($uss)->getJson("/api/v1/question-groups/{$group->id}")->assertNotFound();

    // The same group is open to a student of its own category.
    expect(actingAsStudent(makeStudent(4))->getJson('/api/v1/question-groups')->json('data.*.id'))->toBe([$group->id]);
});

it('builds each category its own daily quiz from its own questions', function () {
    config()->set('quiz.daily_quiz.size', 3);

    $lssQuestions = Question::factory()->count(4)->inGrade(4)->inExamCategory('LSS')->subject('MATHS')->withOptions()->create();
    $ussQuestions = Question::factory()->count(4)->inGrade(4)->inExamCategory('USS')->subject('MATHS')->withOptions()->create();

    // Same class and medium, different categories: once one daily quiz per
    // (date, class, medium), which would have handed both the same set.
    $lss = makeStudent(4);
    $uss = onExamCategory(makeStudent(4), 'USS');

    $ids = fn (Student $s) => collect(actingAsStudent($s)->getJson('/api/v1/daily-quiz')->assertOk()->json('data.questions'))->pluck('id')->all();

    expect(array_diff($ids($lss), $lssQuestions->modelKeys()))->toBeEmpty()
        ->and(array_diff($ids($uss), $ussQuestions->modelKeys()))->toBeEmpty();
});

function categoryId(string $code): int
{
    return (int) ExamCategory::query()->where('code', $code)->value('id');
}
