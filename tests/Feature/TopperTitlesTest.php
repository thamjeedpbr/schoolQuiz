<?php

declare(strict_types=1);

use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Models\DailyUserStat;
use App\Models\ExamCategory;
use App\Models\School;
use App\Models\Student;
use App\Services\Ranking\LeaderboardBuilder;
use App\Support\AppSettings;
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

/** Every board a student is shown: their exam category's (the default one here). */
function buildAllBoards(LeaderboardBuilder $builder, ?CarbonImmutable $at = null): void
{
    foreach (RankPeriod::cases() as $period) {
        foreach (RankScope::cases() as $scope) {
            $builder->build($scope, $period, $at, examCategoryId: topperBoard());
        }
    }
}

function topperBoard(): int
{
    return ExamCategory::boardId(null);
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

it('gives every place down to tenth a title, with its rank', function () {
    $school = School::factory()->create();
    $me = makeStudent(4, ['school_id' => $school->id]);
    $rival = makeStudent(4, ['school_id' => $school->id]);

    topperScore($me, 100);
    topperScore($rival, 300);
    buildAllBoards($this->builder);

    $titles = collect(actingAsStudent($me)->getJson('/api/v1/me/top-ranks')->json('data.titles'));

    expect($titles)->toHaveCount(count(RankScope::cases()) * count(RankPeriod::cases()))
        ->and($titles->pluck('rank')->unique()->all())->toBe([2]);
});

it('stops at tenth place - eleventh earns nothing', function () {
    $school = School::factory()->create();
    $me = makeStudent(4, ['school_id' => $school->id]);

    // Ten classmates ahead of me puts me eleventh.
    foreach (range(1, 10) as $i) {
        topperScore(makeStudent(4, ['school_id' => $school->id]), 1000 - $i);
    }
    topperScore($me, 10);
    $this->builder->build(RankScope::School, RankPeriod::Daily, examCategoryId: topperBoard());

    expect(actingAsStudent($me)->getJson('/api/v1/me/top-ranks')->json('data.titles'))->toBe([]);

    config(['quiz.ranking.certificate_max_rank' => 11]);

    expect(actingAsStudent($me)->getJson('/api/v1/me/top-ranks')->json('data.titles.0.rank'))->toBe(11);
});

it('names first places first, then the widest board, the longest period and the better place', function () {
    $mine = School::factory()->create();
    $other = School::factory()->create($mine->only(['sub_district_id', 'district_id', 'state_id']));
    $me = makeStudent(4, ['school_id' => $mine->id]);
    $classmate = makeStudent(4, ['school_id' => $mine->id]);
    $star = makeStudent(4, ['school_id' => $other->id]);

    topperScore($star, 500);
    topperScore($me, 300);
    topperScore($classmate, 100);
    $this->builder->build(RankScope::School, RankPeriod::Daily, examCategoryId: topperBoard());
    $this->builder->build(RankScope::District, RankPeriod::Daily, examCategoryId: topperBoard());
    $this->builder->build(RankScope::School, RankPeriod::Monthly, examCategoryId: topperBoard());

    $titles = collect(actingAsStudent($me)->getJson('/api/v1/me/top-ranks')->json('data.titles'))
        ->map(fn (array $t): string => "{$t['scope']}/{$t['period']}/{$t['rank']}")
        ->all();

    // Topping the school beats second in the district; the month beats the day.
    expect($titles)->toBe(['school/monthly/1', 'school/daily/1', 'district/daily/2']);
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
        $this->builder->build(RankScope::School, $period, $lastWeek, examCategoryId: topperBoard());
    }

    expect(actingAsStudent($me)->getJson('/api/v1/me/top-ranks')->json('data.titles'))->toBe([]);
});

it('ignores the board of everybody, which no student is shown', function () {
    $school = School::factory()->create();
    $me = makeStudent(4, ['school_id' => $school->id]);
    $rival = makeStudent(4, ['school_id' => $school->id]);

    topperScore($me, 300);
    topperScore($rival, 100);
    // Category 0: every category together, kept for the admin reports only.
    $this->builder->build(RankScope::School, RankPeriod::Daily);

    expect(actingAsStudent($me)->getJson('/api/v1/me/top-ranks')->json('data.titles'))->toBe([]);
});

it('never names a school the student has since left', function () {
    $old = School::factory()->create();
    $new = School::factory()->create();
    $me = makeStudent(4, ['school_id' => $old->id]);
    $rival = makeStudent(4, ['school_id' => $old->id]);

    topperScore($me, 300);
    topperScore($rival, 100);
    $this->builder->build(RankScope::School, RankPeriod::Daily, examCategoryId: topperBoard());

    $me->update(['school_id' => $new->id]);

    expect(actingAsStudent($me->fresh())->getJson('/api/v1/me/top-ranks')->json('data.titles'))->toBe([]);
});

it('goes as far down each board as the admin set for it, widest board first', function () {
    $mine = School::factory()->create();
    $other = School::factory()->create($mine->only(['sub_district_id', 'district_id', 'state_id']));
    $me = makeStudent(4, ['school_id' => $mine->id]);

    // One ahead of me in my school, two more elsewhere: 2nd at school, 4th in the state.
    topperScore(makeStudent(4, ['school_id' => $mine->id]), 900);
    topperScore(makeStudent(4, ['school_id' => $other->id]), 800);
    topperScore(makeStudent(4, ['school_id' => $other->id]), 700);
    topperScore($me, 100);
    $this->builder->build(RankScope::School, RankPeriod::AllTime, examCategoryId: topperBoard());
    $this->builder->build(RankScope::State, RankPeriod::AllTime, examCategoryId: topperBoard());

    $titles = fn (): array => collect(actingAsStudent($me)->getJson('/api/v1/me/top-ranks')->json('data.titles'))
        ->map(fn (array $t): string => "{$t['scope']}/{$t['rank']}")->all();

    expect($titles())->toBe(['state/4', 'school/2']);

    AppSettings::set(AppSettings::homeCertificateRankKey(RankScope::State), 3);
    expect($titles())->toBe(['school/2']);

    AppSettings::set(AppSettings::homeCertificateRankKey(RankScope::State), 4);
    AppSettings::set(AppSettings::homeCertificateRankKey(RankScope::School), 1);
    expect($titles())->toBe(['state/4']);
});

it('gives no certificate for a place with no points', function () {
    $school = School::factory()->create();
    $me = makeStudent(4, ['school_id' => $school->id]);
    topperScore($me, 0);
    topperScore(makeStudent(4, ['school_id' => $school->id]), 0);
    buildAllBoards($this->builder);

    expect(actingAsStudent($me)->getJson('/api/v1/me/top-ranks')->json('data.titles'))->toBe([])
        ->and(actingAsStudent($me)->getJson('/api/v1/me/certificate?scope=school&period=daily')->json('data.title'))->toBeNull();
});
