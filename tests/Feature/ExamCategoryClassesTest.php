<?php

declare(strict_types=1);

use App\Models\DailyQuiz;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Question;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/*
 * A category either uses classes or does not (docs/exam-tracks-plan.md, phase 6).
 * LSS does: a class is asked for, must be one of LSS's, and limits what is served.
 * PSC does not: no class is asked for, none limits what is served, and there is no
 * class leaderboard. A class already on record is kept - switching back finds it.
 *
 * The test seed keeps the real map: LSS is classes 1-4, USS 5-7 (unpublished). PSC
 * is seeded switched off; these tests switch it on.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    ExamCategory::query()->where('code', 'PSC')->update(['is_active' => true, 'is_published' => true]);

    $this->lss = (int) ExamCategory::query()->where('code', 'LSS')->value('id');
    $this->uss = (int) ExamCategory::query()->where('code', 'USS')->value('id');
    $this->psc = (int) ExamCategory::query()->where('code', 'PSC')->value('id');
    $this->class = fn (int $n): int => (int) Grade::query()->where('number', $n)->value('id');

    $this->register = fn (array $fields) => $this->postJson('/api/v1/auth/register', [
        'name' => 'Parent', 'student_name' => 'Child', 'phone' => '98470'.random_int(10000, 99999),
        'password' => 'secret123', 'password_confirmation' => 'secret123',
        ...registrationFields(), ...$fields,
    ]);
});

it('says which categories ask for a class', function () {
    $categories = collect($this->getJson('/api/v1/catalog/exam-categories')->assertOk()->json('data'))->keyBy('code');

    expect($categories['LSS']['uses_grades'])->toBeTrue()
        ->and($categories['PSC']['uses_grades'])->toBeFalse()
        ->and($categories['PSC']['grades'])->toBe([]);
});

it('signs up for a category without classes with no class at all', function () {
    ($this->register)(['exam_category_id' => $this->psc])->assertCreated();

    $student = Student::query()->latest('id')->firstOrFail();

    expect($student->exam_category_id)->toBe($this->psc)
        ->and($student->exam_category_locked)->toBeTrue()
        ->and($student->grade_id)->toBeNull();
});

it('needs a class of the category itself for a category with classes', function () {
    ($this->register)(['exam_category_id' => $this->lss])->assertUnprocessable()->assertJsonValidationErrors('grade_id');
    ($this->register)(['exam_category_id' => $this->lss, 'grade_id' => ($this->class)(9)])
        ->assertUnprocessable()->assertJsonValidationErrors('grade_id');

    ($this->register)(['exam_category_id' => $this->lss, 'grade_id' => ($this->class)(3)])->assertCreated();

    // Still optional: a class alone decides it, as it always did.
    ($this->register)(['grade_id' => ($this->class)(4)])->assertCreated();
    expect(Student::query()->latest('id')->firstOrFail()->exam_category_id)->toBe($this->lss);
});

it('refuses a category that is not open for sign-up', function () {
    // USS is active but unpublished in the test seed.
    ($this->register)(['exam_category_id' => $this->uss, 'grade_id' => ($this->class)(6)])
        ->assertUnprocessable()->assertJsonValidationErrors('exam_category_id');
});

it('switches to a category without classes and back, keeping the class', function () {
    $student = makeStudent(4);

    actingAsStudent($student)->patchJson("/api/v1/students/{$student->id}", ['exam_category_id' => $this->psc])->assertOk();
    expect($student->fresh()->exam_category_id)->toBe($this->psc)
        ->and($student->fresh()->grade_id)->toBe(($this->class)(4));

    actingAsStudent($student)->patchJson("/api/v1/students/{$student->id}", ['exam_category_id' => $this->lss])->assertOk();
    expect($student->fresh()->exam_category_id)->toBe($this->lss);
});

it('asks for a class when switching into a category the current class is not part of', function () {
    $student = onExamCategory(makeStudent(4), 'PSC');
    $student->update(['grade_id' => ($this->class)(9)]);

    actingAsStudent($student)->patchJson("/api/v1/students/{$student->id}", ['exam_category_id' => $this->lss])
        ->assertUnprocessable()->assertJsonValidationErrors('grade_id');

    actingAsStudent($student)->patchJson("/api/v1/students/{$student->id}", [
        'exam_category_id' => $this->lss, 'grade_id' => ($this->class)(2),
    ])->assertOk();

    expect($student->fresh()->exam_category_id)->toBe($this->lss);
});

it('serves a category without classes whatever class the question or student has', function () {
    $student = onExamCategory(makeStudent(4), 'PSC');
    $pscHigh = Question::factory()->inGrade(9)->subject('MATHS')->inExamCategory('PSC')->withOptions()->create();

    expect(serveUntil($student, $pscHigh))->toBeTrue();

    // A category with classes still holds the limit.
    $lssChild = makeStudent(4);
    $lssHigh = Question::factory()->inGrade(9)->subject('MATHS')->inExamCategory('LSS')->withOptions()->create();

    expect(serveUntil($lssChild, $lssHigh, 5))->toBeFalse();
});

it('gives everyone in a category without classes the same daily quiz', function () {
    config()->set('quiz.daily_quiz.size', 2);
    Question::factory()->count(3)->subject('MATHS')->inExamCategory('PSC')->withOptions()->create(['grade_id' => null]);

    ($this->register)(['exam_category_id' => $this->psc])->assertCreated();
    ($this->register)(['exam_category_id' => $this->psc])->assertCreated();
    [$a, $b] = Student::query()->with('account')->latest('id')->limit(2)->get()->all();

    $quizA = actingAsStudent($a)->getJson('/api/v1/daily-quiz')->assertOk()->json('data.id');
    $quizB = actingAsStudent($b)->getJson('/api/v1/daily-quiz')->assertOk()->json('data.id');

    expect($quizA)->toBe($quizB)
        ->and(DailyQuiz::query()->findOrFail($quizA)->grade_id)->toBeNull();
});

it('has no class leaderboard in a category without classes', function () {
    $student = onExamCategory(makeStudent(4), 'PSC');

    expect(actingAsStudent($student)->getJson('/api/v1/leaderboards?scope=grade&period=weekly'))
        ->toBeErrorEnvelope('SCOPE_NOT_AVAILABLE')
        ->and(actingAsStudent($student)->getJson('/api/v1/me/rank?period=weekly')->json('data.ranks.grade'))->toBeNull();
});

it('clears the class ticks when an admin switches classes off', function () {
    $admin = User::factory()->admin()->create();
    $category = ExamCategory::query()->findOrFail($this->lss);

    $this->actingAs($admin)->put(route('admin.exam-categories.update', $category), [
        'code' => 'LSS', 'name' => ['ml' => 'എൽ.എസ്.എസ്'], 'order' => 1, 'is_active' => true,
        'is_published' => true, 'uses_grades' => false, 'grades' => [($this->class)(4)],
    ])->assertSessionHasNoErrors();

    expect($category->fresh()->uses_grades)->toBeFalse()
        ->and($category->fresh()->grades()->count())->toBe(0);
});
