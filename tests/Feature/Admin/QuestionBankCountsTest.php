<?php

declare(strict_types=1);

use App\Enums\ContentStatus;
use App\Enums\Difficulty;
use App\Models\Grade;
use App\Models\Level;
use App\Models\Question;
use App\Models\Subject;
use App\Models\User;
use App\Services\Reports\QuestionBankCounts;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->admin = User::factory()->admin()->create();
    $this->level = Level::query()->orderBy('level_number')->firstOrFail();
    $this->maths = Subject::query()->where('code', 'MATHS')->value('id');
    $this->gk = Subject::query()->where('code', 'GK')->value('id');
    $this->class4 = Grade::query()->where('number', 4)->value('id');

    // Level 1: three maths (one draft, one unverified), one GK with no class.
    Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create(['level_id' => $this->level->id]);
    Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->draft()->create(['level_id' => $this->level->id]);
    Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->unverified()->create(['level_id' => $this->level->id]);
    Question::factory()->subject('GK')->withOptions()->create(['grade_id' => null, 'level_id' => $this->level->id]);
    // No level: one hard maths question, and one archived that must not count.
    Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->difficulty(Difficulty::Hard)->create();
    Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create(['status' => ContentStatus::Archived]);
});

it('counts the whole bank by default, leaving archived out and counting live as published and verified', function () {
    $summary = QuestionBankCounts::fromInput([])->summary();

    expect($summary)->toMatchArray([
        'total' => 5,
        'live' => 3,
        'unverified' => 1,
        'draft' => 1,
        'archived' => 1,
    ])->and($summary['live'])->toBe(Question::query()->servable()->count());
});

it('narrows every count to a level, then to a subject inside it', function () {
    $byLevel = QuestionBankCounts::fromInput(['level_id' => (string) $this->level->id]);

    expect($byLevel->summary()['total'])->toBe(4);

    $subjects = collect($byLevel->breakdown('subject_id'))->keyBy('value');
    expect($subjects[(string) $this->maths]['total'])->toBe(3)
        ->and($subjects[(string) $this->maths]['live'])->toBe(1)
        ->and($subjects[(string) $this->gk]['total'])->toBe(1);

    $drilled = QuestionBankCounts::fromInput(['level_id' => (string) $this->level->id, 'subject_id' => (string) $this->maths]);
    expect($drilled->summary()['total'])->toBe(3);
});

it('keeps every value in a facet when that facet is the one filtered, marking the chosen one', function () {
    $counts = QuestionBankCounts::fromInput(['level_id' => (string) $this->level->id]);
    $levels = collect($counts->breakdown('level_id'))->keyBy('value');

    expect($levels[(string) $this->level->id])->toMatchArray(['total' => 4, 'selected' => true])
        ->and($levels[QuestionBankCounts::NONE])->toMatchArray(['total' => 1, 'selected' => false]);
});

it('treats "none" as an empty column - no class, no level', function () {
    expect(QuestionBankCounts::fromInput(['grade_id' => 'none'])->summary()['total'])->toBe(1)
        ->and(QuestionBankCounts::fromInput(['level_id' => 'none'])->summary()['total'])->toBe(1);
});

it('ignores filter values that are not real', function () {
    $counts = QuestionBankCounts::fromInput(['difficulty' => 'impossible', 'grade_id' => '1; drop', 'subject_id' => 'none', 'nonsense' => 1]);

    expect($counts->filters())->toBe([])
        ->and($counts->summary()['total'])->toBe(5);
});

it('builds a subject by class grid whose cells add up to the total', function () {
    $matrix = QuestionBankCounts::fromInput([])->matrix();

    expect($matrix['cells'][(string) $this->maths][(string) $this->class4])->toBe(['total' => 4, 'live' => 2])
        ->and($matrix['cells'][(string) $this->gk][QuestionBankCounts::NONE])->toBe(['total' => 1, 'live' => 1])
        ->and(array_sum(array_column($matrix['rowTotals'], 'total')))->toBe(5);
});

it('renders the report for an admin and links its numbers to the question list', function () {
    $this->actingAs($this->admin)
        ->get(route('admin.reports.question-bank', ['level_id' => $this->level->id]))
        ->assertOk()
        ->assertSee('Question bank counts')
        ->assertSee('Subject × class')
        ->assertSee('Mathematics')
        ->assertSee(e(route('admin.questions.index', ['level_id' => $this->level->id, 'subject_id' => $this->maths, 'status' => 'current'])), false);
});

it('lets the question list follow those links: none means empty, current means not archived', function () {
    $this->actingAs($this->admin)
        ->get(route('admin.questions.index', ['grade_id' => 'none', 'status' => 'current']))
        ->assertOk()
        ->assertSee('1 questions');

    $this->actingAs($this->admin)
        ->get(route('admin.questions.index', ['level_id' => 'none', 'status' => 'current']))
        ->assertOk()
        ->assertSee('1 questions');

    $this->actingAs($this->admin)
        ->get(route('admin.questions.index', ['subject_id' => $this->maths]))
        ->assertOk()
        ->assertSee('5 questions');
});
