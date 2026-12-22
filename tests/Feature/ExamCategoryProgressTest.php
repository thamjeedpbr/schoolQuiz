<?php

declare(strict_types=1);

use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Level;
use App\Models\Question;
use App\Models\Student;
use App\Models\StudentCategoryProgress;
use App\Models\User;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/*
 * Points, level and streak belong to an exam category (docs/exam-tracks-plan.md,
 * decision 1): LSS points stay in LSS, PSC points in PSC, and coming back to a
 * category finds what was left there. The test seed keeps the real class map:
 * LSS is classes 1-4, USS 5-7. PSC has no classes and is switched on here.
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
});

/** A student who has already built up progress on LSS. */
function progressedOnLss(): Student
{
    $student = makeStudent(4);
    $student->forceFill([
        'points_total' => 500, 'xp_total' => 700, 'level' => 4, 'streak_current' => 6, 'streak_best' => 9,
        'total_answered' => 40, 'total_correct' => 30, 'total_wrong' => 10, 'accuracy' => 75,
        'last_activity_date' => today(), 'coins' => 70,
    ])->save();

    return $student->refresh();
}

function switchTo(Student $student, int $categoryId, ?int $gradeId = null)
{
    return actingAsStudent($student)->patchJson("/api/v1/students/{$student->id}", array_filter([
        'exam_category_id' => $categoryId,
        'grade_id' => $gradeId,
    ]))->assertOk();
}

function answerRight(Student $student, Question $question)
{
    expect(serveUntil($student, $question))->toBeTrue();
    $question->loadMissing('options');

    return actingAsStudent($student)->postJson('/api/v1/answers', [
        'question_id' => $question->id,
        'answer' => ['option_id' => $question->options->firstWhere('is_correct', true)->id],
        'time_taken_ms' => 3000,
    ])->assertOk();
}

it('starts a new category from nothing and keeps the old one\'s points for later', function () {
    $student = progressedOnLss();

    switchTo($student, $this->psc);
    $student->refresh();

    expect($student->points_total)->toBe(0)
        ->and($student->xp_total)->toBe(0)
        ->and($student->streak_current)->toBe(0)
        ->and($student->total_answered)->toBe(0)
        ->and($student->level)->toBe(1)
        // Coins come from daily rewards, not answers, and stay with the child.
        ->and($student->coins)->toBe(70);

    $parked = StudentCategoryProgress::query()->where('student_id', $student->id)->sole();

    expect($parked->exam_category_id)->toBe($this->lss)
        ->and($parked->points_total)->toBe(500)
        ->and($parked->streak_best)->toBe(9);
});

it('earns in the new category and finds the old points on coming back', function () {
    $student = progressedOnLss();
    switchTo($student, $this->psc);

    $psc = Question::factory()->subject('MATHS')->inExamCategory('PSC')->withOptions()->create(['grade_id' => null]);
    answerRight($student->refresh(), $psc);

    $pscPoints = $student->refresh()->points_total;
    expect($pscPoints)->toBeGreaterThan(0)->toBeLessThan(500);

    switchTo($student, $this->lss);
    $student->refresh();

    expect($student->points_total)->toBe(500)
        ->and($student->xp_total)->toBe(700)
        ->and($student->level)->toBe(4)
        ->and($student->streak_best)->toBe(9)
        ->and($student->total_answered)->toBe(40);

    // PSC's are parked now, and LSS - the one they are on - has no parked copy.
    expect(StudentCategoryProgress::query()->where('student_id', $student->id)->pluck('points_total', 'exam_category_id')->all())
        ->toBe([$this->psc => $pscPoints]);
});

it('shows the level from the new category\'s own ladder', function () {
    $student = progressedOnLss();
    Level::query()->create(['exam_category_id' => $this->psc, 'level_number' => 1, 'xp_required' => 0, 'title' => ['ml' => 'PSC rookie', 'en' => 'PSC rookie']]);

    switchTo($student, $this->psc);

    $progress = actingAsStudent($student->refresh())->getJson('/api/v1/me/progress')->assertOk()->json('data');

    expect($progress['points_total'])->toBe(0)
        ->and($progress['level']['number'])->toBe(1)
        ->and($progress['level']['title'])->toBe('PSC rookie');
});

it('moves progress when a new class changes the category on its own', function () {
    $student = progressedOnLss();

    actingAsStudent($student)->patchJson("/api/v1/students/{$student->id}", [
        'grade_id' => Grade::query()->where('number', 6)->value('id'),
    ])->assertOk();

    expect($student->refresh()->exam_category_id)->toBe($this->uss)
        ->and($student->points_total)->toBe(0)
        ->and(StudentCategoryProgress::query()->where('student_id', $student->id)->value('points_total'))->toBe(500);
});

it('moves progress when an administrator moves a class to another category', function () {
    $student = progressedOnLss();
    $admin = User::factory()->admin()->create();
    $classFour = Grade::query()->where('number', 4)->value('id');

    $uss = ExamCategory::query()->findOrFail($this->uss);
    $this->actingAs($admin)->put(route('admin.exam-categories.update', $uss), [
        'code' => 'USS', 'name' => ['ml' => 'യു.എസ്.എസ്'], 'order' => 0, 'is_active' => true,
        'is_published' => false, 'uses_grades' => true,
        'grades' => [$classFour, ...$uss->grades()->pluck('grades.id')->all()],
    ])->assertSessionHasNoErrors();

    expect($student->refresh()->exam_category_id)->toBe($this->uss)
        ->and($student->points_total)->toBe(0)
        ->and(StudentCategoryProgress::query()->where('student_id', $student->id)->value('points_total'))->toBe(500);
});

it('leaves progress alone on a save that does not change the category', function () {
    $student = progressedOnLss();

    actingAsStudent($student)->patchJson("/api/v1/students/{$student->id}", ['name' => 'Renamed'])->assertOk();

    expect($student->refresh()->points_total)->toBe(500)
        ->and(StudentCategoryProgress::query()->count())->toBe(0);
});

it('clears parked progress with the scores', function () {
    $student = progressedOnLss();
    switchTo($student, $this->psc);

    $this->artisan('quiz:clear-questions', ['--scores' => true, '--force' => true])->assertSuccessful();

    expect(StudentCategoryProgress::query()->count())->toBe(0);
});

it('gives back the level held before, even if that ladder got dearer meanwhile', function () {
    $student = progressedOnLss();
    switchTo($student, $this->psc);

    Level::query()->inExamCategory(null)->where('level_number', 4)->update(['xp_required' => 900]);
    switchTo($student->refresh(), $this->lss);

    expect($student->refresh()->level)->toBe(4)
        ->and($student->xp_total)->toBe(700);
});
