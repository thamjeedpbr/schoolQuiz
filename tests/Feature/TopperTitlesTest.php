<?php

declare(strict_types=1);

use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Models\DailyUserStat;
use App\Models\School;
use App\Models\Student;
use App\Services\Ranking\LeaderboardBuilder;
use App\Support\PeriodKey;
use Carbon\CarbonImmutable;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/**
 * GET /me/top-ranks - the boards a child is #1 on right now, for the home
 * screen's congratulations and the certificate.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->builder = app(LeaderboardBuilder::class);
});

function topperScore(Student $student, int $points, ?string $date = null): void
{
    DailyUserStat::query()->updateOrCreate(
        ['student_id' => $student->id, 'stat_date' => $date ?? PeriodKey::day(), 'subject_id' => 0],
        [
            'points' => $points, 'answered' => 10, 'correct' => 10, 'wrong' => 0,
            'student_grade_id' => (int) $student->grade_id,
            'exam_category_id' => (int) $student->exam_category_id,
            'school_id' => (int) $student->school_id,
            'sub_district_id' => (int) $student->sub_district_id,
            'district_id' => (int) $student->district_id,
            'state_id' => (int) $student->state_id,
        ],
    );
}

function buildAllBoards(LeaderboardBuilder $builder, ?CarbonImmutable $at = null): void
{
    foreach (RankPeriod::cases() as $period) {
        foreach (RankScope::cases() as $scope) {
            $builder->build($scope, $period, $at);
        }
    }
}

it('lists every current board the student tops, widest scope and longest period first', function () {
    $school = School::factory()->create(['name_en' => 'GUPS Kottooli']);
    $me = makeStudent(4, ['name' => 'Anu', 'school_id' => $school->id]);
    $rival = makeStudent(4, ['school_id' => $school->id]);

    topperScore($me, 300);
    topperScore($rival, 100);
    buildAllBoards($this->builder);

    $response = actingAsStudent($me)->getJson('/api/v1/me/top-ranks');

    $response->assertOk();
    expect($response)->toBeSuccessEnvelope();

    $titles = collect($response->json('data.titles'));

    expect($response->json('data.student.name'))->toBe('Anu')
        ->and($response->json('data.student.school'))->toBe('GUPS Kottooli')
        // Every scope the student belongs to x every period.
        ->and($titles)->toHaveCount(count(RankScope::cases()) * count(RankPeriod::cases()))
        ->and($titles->pluck('rank')->unique()->all())->toBe([1])
        ->and($titles[0]['scope'])->toBe('overall')
        ->and($titles[0]['period'])->toBe('all_time')
        ->and($titles[0]['out_of'])->toBe(2)
        ->and($titles->last()['scope'])->toBe('grade')
        ->and($titles->last()['period'])->toBe('daily')
        ->and($titles->firstWhere('scope', 'school')['place'])->toBe('GUPS Kottooli')
        ->and($titles->firstWhere('period', 'daily')['period_key'])->toBe(PeriodKey::day());
});

it('is empty for a student who is not first anywhere', function () {
    $school = School::factory()->create();
    $me = makeStudent(4, ['school_id' => $school->id]);
    $rival = makeStudent(4, ['school_id' => $school->id]);

    topperScore($me, 100);
    topperScore($rival, 300);
    buildAllBoards($this->builder);

    expect(actingAsStudent($me)->getJson('/api/v1/me/top-ranks')->json('data.titles'))->toBe([]);
});

it('only counts the boards where the student actually leads', function () {
    $mine = School::factory()->create();
    $other = School::factory()->create($mine->only(['sub_district_id', 'district_id', 'state_id']));
    $me = makeStudent(4, ['school_id' => $mine->id]);
    $classmate = makeStudent(4, ['school_id' => $mine->id]);
    $star = makeStudent(4, ['school_id' => $other->id]);
    $starClassmate = makeStudent(4, ['school_id' => $other->id]);

    topperScore($star, 500);
    topperScore($starClassmate, 10);
    topperScore($me, 300);
    topperScore($classmate, 100);
    buildAllBoards($this->builder);

    $scopes = collect(actingAsStudent($me)->getJson('/api/v1/me/top-ranks')->json('data.titles'))
        ->pluck('scope')->unique()->values()->all();

    // Top of their school; second everywhere wider than it.
    expect($scopes)->toBe(['school']);
});

it('does not count a board with nobody else on it', function () {
    $me = makeStudent(4, ['school_id' => School::factory()->create()->id]);

    topperScore($me, 300);
    buildAllBoards($this->builder);

    expect(actingAsStudent($me)->getJson('/api/v1/me/top-ranks')->json('data.titles'))->toBe([]);
});

it('forgets a closed period - last week is not this week', function () {
    $school = School::factory()->create();
    $me = makeStudent(4, ['school_id' => $school->id]);
    $rival = makeStudent(4, ['school_id' => $school->id]);

    $lastWeek = CarbonImmutable::now()->subWeek();
    topperScore($me, 300, $lastWeek->toDateString());
    topperScore($rival, 100, $lastWeek->toDateString());

    foreach ([RankPeriod::Daily, RankPeriod::Weekly] as $period) {
        $this->builder->build(RankScope::School, $period, $lastWeek);
    }

    expect(actingAsStudent($me)->getJson('/api/v1/me/top-ranks')->json('data.titles'))->toBe([]);
});

it('ignores subject and exam category boards', function () {
    $school = School::factory()->create();
    $me = makeStudent(4, ['school_id' => $school->id]);
    $rival = makeStudent(4, ['school_id' => $school->id]);

    topperScore($me, 300);
    topperScore($rival, 100);
    $this->builder->build(RankScope::School, RankPeriod::Daily, examCategoryId: (int) $me->exam_category_id);

    expect(actingAsStudent($me)->getJson('/api/v1/me/top-ranks')->json('data.titles'))->toBe([]);
});

it('never names a school the student has since left', function () {
    $old = School::factory()->create();
    $new = School::factory()->create();
    $me = makeStudent(4, ['school_id' => $old->id]);
    $rival = makeStudent(4, ['school_id' => $old->id]);

    topperScore($me, 300);
    topperScore($rival, 100);
    $this->builder->build(RankScope::School, RankPeriod::Daily);

    $me->update(['school_id' => $new->id]);

    expect(actingAsStudent($me->fresh())->getJson('/api/v1/me/top-ranks')->json('data.titles'))->toBe([]);
});
