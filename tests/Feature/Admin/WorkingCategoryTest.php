<?php

declare(strict_types=1);

use App\Enums\ContentStatus;
use App\Models\ExamCategory;
use App\Models\Level;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Subject;
use App\Models\User;
use App\Services\Import\QuestionImporter;
use App\Support\AdminCategory;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Facades\File;

/*
 * The admin panel works on one exam category at a time (docs/exam-tracks-plan.md,
 * phase 5): chosen from the sidebar, kept in the session, LSS until then. Every
 * scoped screen lists, opens and creates that category's records only.
 *
 * The seeded subjects and levels are LSS's (untagged = the default category).
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->admin = User::factory()->admin()->create();
    $this->lss = (int) ExamCategory::query()->where('code', 'LSS')->value('id');
    $this->uss = (int) ExamCategory::query()->where('code', 'USS')->value('id');

    $this->ussMaths = Subject::query()->create([
        'exam_category_id' => $this->uss, 'code' => 'MATHS',
        'name' => ['en' => 'USS Maths', 'ml' => 'യു.എസ്.എസ് ഗണിതം'], 'is_active' => true,
    ]);

    $this->workOn = fn (int $category) => $this->actingAs($this->admin)
        ->post(route('admin.working-category'), ['exam_category_id' => $category]);
});

it('starts on the default category and switches from the sidebar', function () {
    $this->actingAs($this->admin)->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSee('Working on')
        ->assertSee('LSS only');

    ($this->workOn)($this->uss)->assertRedirect()->assertSessionHas('status', fn (string $s) => str_contains($s, 'Now working on'));

    expect(AdminCategory::id())->toBe($this->uss);

    $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertSee('USS only');
});

it('refuses a category that is switched off, and falls back when one is switched off later', function () {
    ExamCategory::query()->whereKey($this->uss)->update(['is_active' => false]);

    ($this->workOn)($this->uss)->assertSessionHasErrors('exam_category_id');

    ExamCategory::query()->whereKey($this->uss)->update(['is_active' => true]);
    ($this->workOn)($this->uss);
    ExamCategory::query()->whereKey($this->uss)->update(['is_active' => false]);

    expect(AdminCategory::id())->toBe($this->lss);
});

it('lists only the working category questions, students and dashboard numbers', function () {
    $lssQuestion = Question::factory()->inGrade(4)->subject('MATHS')->create(['body' => 'An LSS-only question']);
    $ussQuestion = Question::factory()->inGrade(6)->inExamCategory('USS')
        ->create(['body' => 'A USS-only question', 'subject_id' => $this->ussMaths->id, 'status' => ContentStatus::Draft]);
    makeStudent(4, ['name' => 'Lss Pupil']);
    makeStudent(6, ['name' => 'Uss Pupil']);

    $this->actingAs($this->admin)->get(route('admin.questions.index'))
        ->assertSee($lssQuestion->body)->assertDontSee($ussQuestion->body);
    $this->actingAs($this->admin)->get(route('admin.users.index'))
        ->assertSee('Lss Pupil')->assertDontSee('Uss Pupil');

    ($this->workOn)($this->uss);

    $this->actingAs($this->admin)->get(route('admin.questions.index'))
        ->assertSee($ussQuestion->body)->assertDontSee($lssQuestion->body);
    $this->actingAs($this->admin)->get(route('admin.users.index'))
        ->assertSee('Uss Pupil')->assertDontSee('Lss Pupil');
    $this->actingAs($this->admin)->get(route('admin.dashboard'))
        ->assertViewHas('stats', fn (array $stats) => $stats['Questions draft'] === 1 && $stats['Students'] === 1);
});

it('files a new subject under the working category, and keeps the other category out of reach', function () {
    ($this->workOn)($this->uss);

    // The same code as LSS's own: unique only within a category.
    $this->actingAs($this->admin)->post(route('admin.subjects.store'), [
        'code' => 'EVS', 'name' => ['ml' => 'പരിസരപഠനം', 'en' => 'EVS'], 'order' => 1, 'is_active' => true,
    ])->assertRedirect(route('admin.subjects.index'));

    expect(Subject::query()->where('code', 'EVS')->where('exam_category_id', $this->uss)->exists())->toBeTrue();

    $lssMaths = Subject::query()->inExamCategory($this->lss)->where('code', 'MATHS')->firstOrFail();

    $this->actingAs($this->admin)->get(route('admin.subjects.index'))
        ->assertSee('USS Maths')->assertDontSee((string) $lssMaths->translate('name'));
    $this->actingAs($this->admin)->get(route('admin.subjects.edit', $lssMaths))->assertNotFound();
    $this->actingAs($this->admin)->put(route('admin.subjects.update', $lssMaths), [
        'code' => 'MATHS', 'name' => ['ml' => 'x'], 'order' => 1,
    ])->assertNotFound();
});

it('offers the working category subjects and levels on the question form, and saves the question into it', function () {
    ($this->workOn)($this->uss);
    $ussLevel = Level::query()->create([
        'exam_category_id' => $this->uss, 'level_number' => 1, 'points_manual' => 0, 'title' => ['ml' => 'ഒന്ന്'],
    ]);

    $this->actingAs($this->admin)->get(route('admin.questions.create'))
        ->assertOk()
        ->assertViewHas('subjects', fn (array $subjects) => array_keys($subjects) === [$this->ussMaths->id])
        ->assertViewHas('levels', fn (array $levels) => array_keys($levels) === [$ussLevel->id])
        ->assertSee('name="exam_category_id" value="'.$this->uss.'"', false);

    $this->actingAs($this->admin)->post(route('admin.questions.store'), [
        'medium' => 'en', 'type' => 'mcq', 'difficulty' => 'easy', 'status' => 'draft',
        'body' => 'Filed under USS?', 'subject_id' => $this->ussMaths->id,
        'exam_category_id' => $this->uss, 'level_id' => $ussLevel->id,
        'options' => [['body' => 'Yes', 'is_correct' => '1'], ['body' => 'No', 'is_correct' => '0']],
    ])->assertSessionHasNoErrors();

    expect(Question::query()->where('body', 'Filed under USS?')->value('exam_category_id'))->toBe($this->uss);
});

it('cannot move questions between categories in a bulk edit', function () {
    $question = Question::factory()->inGrade(4)->subject('MATHS')->create();

    $this->actingAs($this->admin)->postJson(route('admin.questions.update.bulk'), [
        'ids' => [$question->id], 'changes' => ['exam_category_id' => $this->uss],
    ])->assertUnprocessable();

    expect($question->fresh()->exam_category_id)->not->toBe($this->uss);
});

it('lists and creates question sets in the working category only', function () {
    $lssSet = QuestionGroup::factory()->create(['name' => 'An LSS set']);
    ($this->workOn)($this->uss);

    $this->actingAs($this->admin)->get(route('admin.question-groups.index'))->assertDontSee('An LSS set');
    $this->actingAs($this->admin)->get(route('admin.question-groups.edit', $lssSet))->assertNotFound();

    $this->actingAs($this->admin)->post(route('admin.question-groups.store'), [
        'type' => 'quiz', 'medium' => 'en', 'name' => 'A USS set', 'order' => 1, 'is_active' => true,
        'subject_id' => $this->ussMaths->id, 'exam_category_id' => $this->uss,
    ])->assertSessionHasNoErrors();

    expect(QuestionGroup::query()->where('name', 'A USS set')->value('exam_category_id'))->toBe($this->uss);
});

it('refuses a set whose subject is another category', function () {
    $this->actingAs($this->admin)->post(route('admin.question-groups.store'), [
        'type' => 'quiz', 'medium' => 'en', 'name' => 'Mixed up', 'order' => 1, 'is_active' => true,
        'subject_id' => $this->ussMaths->id, 'exam_category_id' => $this->lss,
    ])->assertSessionHasErrors('subject_id');
});

it('imports rows with no exam column into the category it was started in', function () {
    $path = storage_path('app/'.uniqid('import_').'.csv');
    File::put($path, "Medium,Class,Subject,Type,Question,Option 1,Option 2,Correct\nen,6,MATHS,mcq,Which track am I?,A,B,1\n");

    app(QuestionImporter::class)->import($path, $this->uss);
    File::delete($path);

    $question = Question::query()->where('body', 'Which track am I?')->sole();

    expect($question->exam_category_id)->toBe($this->uss)
        ->and($question->subject_id)->toBe($this->ussMaths->id);
});
