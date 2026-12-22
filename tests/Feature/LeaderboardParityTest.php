<?php

declare(strict_types=1);

use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Models\ExamCategory;
use App\Models\LeaderboardEntry;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Support\PeriodKey;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/*
 * The admin Leaderboards report and `GET /leaderboards` show the same board in
 * the same order. The report is the reference: the API follows it.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->admin = User::factory()->admin()->create();
});

/** One row of a daily board, written directly so the test controls insert order. */
function parityEntry(Student $student, int $rank, int $points, RankScope $scope = RankScope::Overall, int $scopeId = 0, RankPeriod $period = RankPeriod::Daily): void
{
    LeaderboardEntry::query()->create([
        'scope' => $scope,
        'scope_id' => $scopeId,
        'exam_category_id' => (int) $student->exam_category_id,
        'subject_id' => 0,
        'grade_id' => 0,
        'period' => $period,
        'period_key' => PeriodKey::for($period),
        'student_id' => $student->id,
        'points' => $points,
        'answered' => 10,
        'correct' => 10,
        'accuracy' => 100,
        'rank' => $rank,
        'computed_at' => now(),
    ]);
}

it('lists tied students in the same order in the admin report and the API', function () {
    $leader = makeStudent(4);
    $tied = collect(range(1, 4))->map(fn (): Student => makeStudent(4));

    // Newest student first, so the order rows were written in is the wrong answer.
    $tied->reverse()->each(fn (Student $student) => parityEntry($student, 2, 100));
    parityEntry($leader, 1, 300);

    $expected = [$leader->id, ...$tied->pluck('id')->all()];

    $api = actingAsStudent($leader)
        ->getJson('/api/v1/leaderboards?scope=overall&period=daily')
        ->assertOk();

    $report = $this->actingAs($this->admin)
        ->get(route('admin.reports.leaderboards', ['scope' => 'overall', 'period' => 'daily']))
        ->assertOk();

    expect(array_column(array_column($api->json('data'), 'student'), 'id'))->toBe($expected)
        ->and($report->viewData('entries')->pluck('student_id')->all())->toBe($expected)
        ->and($report->viewData('podium')->pluck('student_id')->all())->toBe(array_slice($expected, 0, 3));
});

it('ignores a class sent to the API, as class boards are not built', function () {
    $student = makeStudent(4);
    parityEntry($student, 1, 300);

    actingAsStudent($student)
        ->getJson('/api/v1/leaderboards?scope=overall&period=daily&grade_id='.$student->grade_id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.student.id', $student->id)
        ->assertJsonPath('meta.out_of', 1);
});

it('offers the areas of the category the panel is working on, whatever the URL says', function () {
    $lssSchool = School::factory()->create(['name_en' => 'Alpha LP School']);
    $ussSchool = School::factory()->create(['name_en' => 'Beta UP School']);

    $lss = makeStudent(4, ['school_id' => $lssSchool->id]);
    $uss = makeStudent(6, ['school_id' => $ussSchool->id]);
    expect($uss->exam_category_id)->not->toBe($lss->exam_category_id);

    parityEntry($lss, 1, 300, RankScope::School, $lssSchool->id);
    parityEntry($uss, 1, 200, RankScope::School, $ussSchool->id);

    $areas = fn (?int $working, array $query = []): array => $this->actingAs($this->admin)
        ->withSession(['admin.exam_category_id' => $working])
        ->get(route('admin.reports.leaderboards', ['scope' => 'school', 'period' => 'daily', ...$query]))
        ->assertOk()
        ->viewData('allAreas');

    expect($areas(ExamCategory::defaultId()))->toBe([$lssSchool->id => 'Alpha LP School'])
        ->and($areas((int) $uss->exam_category_id))->toBe([$ussSchool->id => 'Beta UP School'])
        ->and($areas((int) $uss->exam_category_id, ['exam_category_id' => $lss->exam_category_id]))
        ->toBe([$ussSchool->id => 'Beta UP School']);
});

it('opens the admin report on the board the app opens on: the state, all time', function () {
    $school = School::factory()->create();
    $first = makeStudent(4, ['school_id' => $school->id]);
    $second = makeStudent(4, ['school_id' => $school->id]);
    $state = (int) $first->state_id;
    expect($state)->not->toBe(0);

    parityEntry($first, 1, 300, RankScope::State, $state, RankPeriod::AllTime);
    parityEntry($second, 2, 200, RankScope::State, $state, RankPeriod::AllTime);

    $report = $this->actingAs($this->admin)->get(route('admin.reports.leaderboards'))->assertOk();

    // The only state is picked by itself, so the podium is there straight away.
    expect($report->viewData('scope'))->toBe(RankScope::State)
        ->and($report->viewData('period'))->toBe(RankPeriod::AllTime)
        ->and($report->viewData('scopeId'))->toBe($state)
        ->and($report->viewData('entries')->pluck('student_id')->all())->toBe([$first->id, $second->id]);
    $report->assertSee('Top three');

    // But not selected in the filter: changing the scope would send its id as a district's.
    $selectedArea = function ($response): string {
        $page = new DOMDocument;
        @$page->loadHTML($response->getContent());

        return (new DOMXPath($page))->evaluate('string(//select[@name="scope_id"]/option[@selected]/@value)');
    };
    $picked = $this->get(route('admin.reports.leaderboards', ['scope_id' => $state]))->assertOk();

    expect($selectedArea($report))->toBe('')
        ->and($selectedArea($picked))->toBe((string) $state);
});
