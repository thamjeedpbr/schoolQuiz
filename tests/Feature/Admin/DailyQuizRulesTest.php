<?php

declare(strict_types=1);

use App\Enums\Difficulty;
use App\Models\ExamCategory;
use App\Models\Question;
use App\Models\Subject;
use App\Models\User;
use App\Support\DailyQuizRules;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    config()->set('quiz.daily_quiz.size', 5);

    $this->admin = User::factory()->admin()->create();
    $this->lss = ExamCategory::query()->where('code', 'LSS')->firstOrFail();
    $this->subjects = Subject::query()->inExamCategory($this->lss->id)->pluck('id', 'code');

    $this->form = fn (array $over = []): array => [
        'size' => 5,
        'subjects' => $this->subjects->values()->all(),
        'difficulties' => Difficulty::values(),
        'types' => DailyQuizRules::typeChoices(),
        'classes' => DailyQuizRules::CLASSES_OWN_THEN_LOWER,
        'premium' => 0, 'level_pinned' => 0, 'group_only' => 0, 'photo' => 0,
        ...$over,
    ];

    $this->save = fn (array $over = []) => $this->actingAs($this->admin)
        ->put(route('admin.daily-quiz.update'), ($this->form)($over));
});

function dailySet(int $grade = 3): array
{
    return collect(actingAsStudent(makeStudent($grade))->getJson('/api/v1/daily-quiz')->assertOk()->json('data.questions'))
        ->pluck('id')->all();
}

it('draws only from the ticked subjects, and as many as asked for', function () {
    $maths = Question::factory()->count(4)->inGrade(3)->subject('MATHS')->withOptions()->create();
    Question::factory()->count(4)->inGrade(3)->subject('EVS')->withOptions()->create();

    ($this->save)(['subjects' => [$this->subjects['MATHS']], 'size' => 4])->assertRedirect()->assertSessionHasNoErrors();

    expect(dailySet())->toEqualCanonicalizing($maths->pluck('id')->all());
});

it('takes higher classes only when the rule says so', function () {
    Question::factory()->count(2)->inGrade(3)->subject('MATHS')->withOptions()->create();
    Question::factory()->count(3)->inGrade(4)->subject('MATHS')->withOptions()->create();

    ($this->save)(['classes' => DailyQuizRules::CLASSES_ANY])->assertSessionHasNoErrors();

    expect(dailySet())->toHaveCount(5);
});

it('leaves premium questions out until they are allowed', function () {
    Question::factory()->count(2)->inGrade(3)->subject('MATHS')->withOptions()->create();
    Question::factory()->count(3)->inGrade(3)->subject('MATHS')->withOptions()->create(['is_premium' => true]);

    $this->actingAs($this->admin)->get(route('admin.daily-quiz.index'))->assertOk()->assertSee('2 of 5')->assertSee('Premium');

    ($this->save)(['premium' => 1]);

    expect(dailySet())->toHaveCount(5);
});

it('refuses no subjects, and an editor changing the rules', function () {
    ($this->save)(['subjects' => []])->assertSessionHasErrors('subjects');

    $editor = User::factory()->create();
    $editor->assignRole('content_editor');
    $this->actingAs($editor)->get(route('admin.daily-quiz.index'))->assertOk();
    $this->actingAs($editor)->put(route('admin.daily-quiz.update'), ($this->form)())->assertForbidden();

    expect($this->lss->refresh()->daily_quiz_rules)->toBeNull();
});
