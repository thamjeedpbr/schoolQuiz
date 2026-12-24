<?php

declare(strict_types=1);

use App\Enums\AiProvider;
use App\Models\AiModel;
use App\Models\Badge;
use App\Models\District;
use App\Models\ExamCategory;
use App\Models\Level;
use App\Models\Plan;
use App\Models\Question;
use App\Models\State;
use App\Models\SubDistrict;
use App\Models\Subject;
use App\Models\Topic;
use App\Models\User;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/*
 * The panel must not lose data by accident: a record in use is never deleted, a
 * form saved as it opened changes nothing, and a box left blank is not a 500.
 */

beforeEach(function () {
    foreach ([RoleSeeder::class, GeographySeeder::class, TaxonomySeeder::class, ExamCategorySeeder::class, GamificationSeeder::class, PlanSeeder::class] as $seeder) {
        $this->seed($seeder);
    }

    $this->actingAs(User::factory()->admin()->create());
    $this->name = ['ml' => 'പരീക്ഷണം', 'en' => 'Trial'];
});

it('refuses to delete a class or a subject that has questions, and keeps the questions', function (string $screen) {
    $question = Question::factory()->inGrade(4)->subject('MATHS')->create();
    $record = $screen === 'grades' ? $question->grade : $question->subject;

    $this->delete(route("admin.{$screen}.destroy", $record))
        ->assertRedirect(route("admin.{$screen}.index"))
        ->assertSessionHasErrors('delete');

    expect($record->fresh())->not->toBeNull()
        ->and($question->fresh())->not->toBeNull();
})->with(['grades', 'subjects']);

it('refuses to delete anything else that is in use', function () {
    $student = makeStudent(4);
    $badge = Badge::query()->firstOrFail();
    $badge->students()->attach($student->id);
    $level = Level::query()->inExamCategory($student->exam_category_id)->where('level_number', 3)->firstOrFail();
    Question::factory()->inGrade(4)->create(['level_id' => $level->id]);
    $subDistrict = SubDistrict::query()->firstOrFail();

    $inUse = [
        'badges' => $badge,
        'levels' => $level,
        'states' => State::query()->firstOrFail(),
        'districts' => $subDistrict->district,
        'exam-categories' => ExamCategory::query()->findOrFail(ExamCategory::defaultId()),
    ];

    foreach ($inUse as $screen => $record) {
        $this->delete(route("admin.{$screen}.destroy", $record))->assertSessionHasErrors('delete');
        expect($record->fresh())->not->toBeNull();
    }
});

it('still deletes a record nothing depends on', function () {
    $subject = Subject::query()->create(['code' => 'SPARE', 'name' => $this->name, 'order' => 99, 'exam_category_id' => ExamCategory::defaultId()]);

    $this->delete(route('admin.subjects.destroy', $subject))->assertSessionHasNoErrors();

    expect($subject->fresh())->toBeNull();
});

it('puts a new record last when its display order is left blank', function () {
    $last = (int) Subject::query()->inExamCategory(ExamCategory::defaultId())->max('order');

    $this->post(route('admin.subjects.store'), ['code' => 'NEWSUB', 'name' => $this->name, 'order' => ''])
        ->assertSessionHasNoErrors()->assertRedirect(route('admin.subjects.index'));

    $subject = Subject::query()->where('code', 'NEWSUB')->firstOrFail();
    expect($subject->order)->toBe($last + 1);

    // Blank on an edit keeps the place it had.
    $this->put(route('admin.subjects.update', $subject), ['code' => 'NEWSUB', 'name' => $this->name, 'order' => ''])
        ->assertSessionHasNoErrors()->assertRedirect();
    expect($subject->fresh()->order)->toBe($last + 1);

    $this->post(route('admin.topics.store'), ['subject_id' => $subject->id, 'name' => $this->name, 'order' => ''])
        ->assertSessionHasNoErrors()->assertRedirect();
    expect(Topic::query()->where('subject_id', $subject->id)->exists())->toBeTrue();

    $this->post(route('admin.badges.store'), ['code' => 'NEWBADGE', 'name' => $this->name, 'criteria_type' => 'level', 'criteria_value' => 3, 'order' => ''])
        ->assertSessionHasNoErrors()->assertRedirect();
    $this->post(route('admin.plans.store'), ['code' => 'NEWPLAN', 'name' => $this->name, 'trial_days' => '', 'order' => ''])
        ->assertSessionHasNoErrors()->assertRedirect();

    expect(Badge::query()->where('code', 'NEWBADGE')->exists())->toBeTrue()
        ->and(Plan::query()->where('code', 'NEWPLAN')->firstOrFail()->trial_days)->toBe(0);
});

it('never makes a new exam category the default because its order was left blank', function () {
    $default = ExamCategory::defaultId();

    $this->post(route('admin.exam-categories.store'), ['code' => 'NEWEXAM', 'name' => $this->name, 'order' => '', 'is_active' => 1, 'uses_grades' => 0])
        ->assertSessionHasNoErrors()->assertRedirect();

    expect(ExamCategory::defaultId())->toBe($default)
        ->and(ExamCategory::query()->where('code', 'NEWEXAM')->firstOrFail()->order)
        ->toBe((int) ExamCategory::query()->max('order'));
});

it('keeps the default plan the default when it is saved again, and moves it when another is ticked', function () {
    $trial = Plan::query()->where('is_default', true)->firstOrFail();
    $form = fn (Plan $plan) => ['code' => $plan->code, 'name' => $this->name, 'trial_days' => 7, 'order' => 1, 'is_default' => 1, 'is_active' => 1];

    $this->put(route('admin.plans.update', $trial), $form($trial))->assertSessionHasNoErrors();
    expect($trial->fresh()->is_default)->toBeTrue();

    $other = Plan::query()->whereKeyNot($trial->id)->whereNull('exam_category_id')
        ->where('code', '!=', config('quiz.subscription.free_plan_code'))->firstOrFail();
    $this->put(route('admin.plans.update', $other), $form($other))->assertSessionHasNoErrors();

    expect($other->fresh()->is_default)->toBeTrue()
        ->and($trial->fresh()->is_default)->toBeFalse();
});

it('keeps the default AI model the default when it is saved again', function () {
    $model = AiModel::query()->create([
        'name' => 'Main', 'provider' => AiProvider::cases()[0], 'model_id' => 'm', 'api_key' => 'test-key', 'is_active' => true, 'is_default' => true,
    ]);

    $this->put(route('admin.ai-models.update', $model), [
        'name' => 'Main', 'provider' => $model->provider->value, 'model_id' => 'm', 'is_active' => 1, 'is_default' => 1,
    ])->assertSessionHasNoErrors();

    expect($model->fresh()->is_default)->toBeTrue();
});

it('answers a repeated district or sub district code with a message', function () {
    $district = District::query()->firstOrFail();
    $sub = SubDistrict::query()->firstOrFail();

    $this->post(route('admin.districts.store'), ['state_id' => $district->state_id, 'code' => $district->code, 'name_en' => 'Again'])
        ->assertSessionHasErrors('code');
    $this->post(route('admin.sub-districts.store'), ['district_id' => $sub->district_id, 'code' => $sub->code, 'name_en' => 'Again'])
        ->assertSessionHasErrors('code');

    // Its own code is not a repeat.
    $this->put(route('admin.districts.update', $district), ['state_id' => $district->state_id, 'code' => $district->code, 'name_en' => $district->name_en])
        ->assertSessionHasNoErrors();
});

it('keeps a switched-off choice on the form that already uses it', function () {
    $subject = Subject::query()->inExamCategory(ExamCategory::defaultId())->firstOrFail();
    $topic = Topic::query()->create(['subject_id' => $subject->id, 'name' => $this->name, 'order' => 1, 'exam_category_id' => $subject->exam_category_id]);
    $subject->update(['is_active' => false]);

    $this->get(route('admin.topics.edit', $topic))->assertOk()
        ->assertSee('<option value="'.$subject->id.'" selected>Current choice (switched off)</option>', false);
});

it('names a bilingual field the way the form does', function () {
    $this->post(route('admin.grades.store'), ['number' => 11, 'name' => ['ml' => '', 'en' => 'Eleven']])
        ->assertSessionHasErrors(['name.ml' => 'The Malayalam name field is required.']);
});

it('takes paise in a price and shows the help beside it', function () {
    $this->get(route('admin.plan-prices.create'))->assertOk()
        ->assertSee('step="0.01"', false)
        ->assertSee('What the family pays for one cycle.');
});

it('lists every account when the subscription status in the address is unknown', function () {
    $this->get(route('admin.subscriptions.index', ['status' => 'nonsense']))->assertOk();
});

it('counts published questions nobody has verified on the dashboard', function () {
    Question::factory()->inGrade(4)->create(['verified_at' => null]);
    Question::factory()->create(['grade_id' => null]);

    $this->get(route('admin.dashboard'))->assertOk()
        ->assertViewHas('todo', fn (array $todo): bool => $todo[1]['count'] === 1)
        ->assertViewHas('activity', fn (array $days): bool => count($days) === 14);
});
