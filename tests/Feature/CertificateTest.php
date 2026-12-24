<?php

declare(strict_types=1);

use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Models\DailyUserStat;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\Ranking\LeaderboardBuilder;
use App\Support\AppSettings;
use App\Support\PeriodKey;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/**
 * GET /me/certificate - the leaderboard's certificate for the child's own place,
 * down to the admin's rank limit (none by default) - and the System -> Settings switch that turns certificates off
 * on the home screen and the leaderboard alike.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->builder = app(LeaderboardBuilder::class);
});

function certificateScore(Student $student, int $points): void
{
    DailyUserStat::query()->updateOrCreate(
        ['student_id' => $student->id, 'stat_date' => PeriodKey::day(), 'subject_id' => 0],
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

it('is on by default', function () {
    expect(AppSettings::certificatesEnabled())->toBeTrue();
});

/** Me in 12th place of 12 on my school's monthly board. */
function twelfthOfTwelve(LeaderboardBuilder $builder): Student
{
    $school = School::factory()->create(['name_en' => 'GUPS Kottooli']);
    $me = makeStudent(4, ['school_id' => $school->id]);

    foreach (range(1, 11) as $i) {
        certificateScore(makeStudent(4, ['school_id' => $school->id]), 1000 - $i);
    }
    certificateScore($me, 10);
    $builder->build(RankScope::School, RankPeriod::Monthly, examCategoryId: (int) $me->exam_category_id);

    return $me;
}

it('gives a certificate for any place on the board by default', function () {
    $me = twelfthOfTwelve($this->builder);

    expect(AppSettings::certificateRankLimit())->toBeNull()
        // The home screen still only congratulates the top ten.
        ->and(actingAsStudent($me)->getJson('/api/v1/me/top-ranks')->json('data.titles'))->toBe([]);

    $response = actingAsStudent($me)->getJson('/api/v1/me/certificate?scope=school&period=monthly');

    $response->assertOk();
    expect($response)->toBeSuccessEnvelope()
        ->and($response->json('data.certificates_enabled'))->toBeTrue()
        ->and($response->json('data.title'))->toMatchArray([
            'scope' => 'school',
            'place' => 'GUPS Kottooli',
            'period' => 'monthly',
            'rank' => 12,
            'points' => 10,
            'out_of' => 12,
        ]);
});

it('gives no certificate below the rank limit an admin set', function () {
    $me = twelfthOfTwelve($this->builder);

    AppSettings::set(AppSettings::CERTIFICATE_RANK_LIMIT, 11);
    expect(actingAsStudent($me)->getJson('/api/v1/me/certificate?scope=school&period=monthly')->json('data.title'))->toBeNull();

    AppSettings::set(AppSettings::CERTIFICATE_RANK_LIMIT, 12);
    expect(actingAsStudent($me)->getJson('/api/v1/me/certificate?scope=school&period=monthly')->json('data.title.rank'))->toBe(12);

    AppSettings::set(AppSettings::CERTIFICATE_RANK_LIMIT, -1);
    expect(actingAsStudent($me)->getJson('/api/v1/me/certificate?scope=school&period=monthly')->json('data.title.rank'))->toBe(12);
});

it('reads the student own exam category board, whatever the query asks', function () {
    $school = School::factory()->create();
    $me = makeStudent(4, ['school_id' => $school->id]);
    $rival = makeStudent(4, ['school_id' => $school->id]);

    certificateScore($me, 100);
    certificateScore($rival, 300);
    $category = (int) $me->exam_category_id;
    $this->builder->build(RankScope::School, RankPeriod::Daily, examCategoryId: $category);

    // The board of everybody (category 0) is not one a student is shown, and an
    // old app still sending exam_category_id cannot point it anywhere else.
    expect(actingAsStudent($me)->getJson('/api/v1/me/certificate?scope=school&period=daily')->json('data.title.rank'))
        ->toBe(2)
        ->and(actingAsStudent($me)->getJson('/api/v1/me/certificate?scope=school&period=daily&exam_category_id=0')->json('data.title.rank'))
        ->toBe(2);
});

it('has nothing for a board the student is not on', function () {
    $me = makeStudent(4, ['school_id' => null]);
    $rival = makeStudent(4);

    certificateScore($rival, 100);
    $this->builder->build(RankScope::Overall, RankPeriod::Weekly, examCategoryId: (int) $rival->exam_category_id);

    expect(actingAsStudent($me)->getJson('/api/v1/me/certificate?scope=overall&period=weekly')->json('data.title'))->toBeNull()
        ->and(actingAsStudent($me)->getJson('/api/v1/me/certificate?scope=school&period=weekly')->json('data.title'))->toBeNull();
});

describe('switched off', function () {
    beforeEach(function () {
        AppSettings::set(AppSettings::CERTIFICATES_ENABLED, false);

        $school = School::factory()->create();
        $this->me = makeStudent(4, ['school_id' => $school->id]);
        certificateScore($this->me, 300);
        certificateScore(makeStudent(4, ['school_id' => $school->id]), 100);
        $this->builder->build(RankScope::School, RankPeriod::Daily, examCategoryId: (int) $this->me->exam_category_id);
    });

    it('offers no congratulations on the home screen', function () {
        $response = actingAsStudent($this->me)->getJson('/api/v1/me/top-ranks');

        expect($response->json('data.certificates_enabled'))->toBeFalse()
            ->and($response->json('data.titles'))->toBe([]);
    });

    it('offers no certificate on the leaderboard', function () {
        $response = actingAsStudent($this->me)->getJson('/api/v1/me/certificate?scope=school&period=daily');

        expect($response->json('data.certificates_enabled'))->toBeFalse()
            ->and($response->json('data.title'))->toBeNull();
    });
});

it('is switched on and off from Settings', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get(route('admin.settings.index'))
        ->assertOk()->assertSee('certificates_enabled');

    $this->actingAs($admin)->put(route('admin.settings.update'), [
        'show_answer_explanations' => '0',
        'certificates_enabled' => '0',
    ])->assertRedirect();

    expect(AppSettings::certificatesEnabled())->toBeFalse();

    $this->actingAs($admin)->put(route('admin.settings.update'), [
        'show_answer_explanations' => '0',
        'certificates_enabled' => '1',
    ])->assertRedirect();

    expect(AppSettings::certificatesEnabled())->toBeTrue();
});

it('sets the certificate rank limit from Settings, -1 for no limit', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get(route('admin.settings.index'))
        ->assertOk()->assertSee('certificate_rank_limit');

    $this->actingAs($admin)->put(route('admin.settings.update'), [
        'show_answer_explanations' => '0',
        'certificate_rank_limit' => '10',
    ])->assertRedirect();

    expect(AppSettings::certificateRankLimit())->toBe(10);

    $this->actingAs($admin)->put(route('admin.settings.update'), [
        'show_answer_explanations' => '0',
        'certificate_rank_limit' => '0',
    ])->assertSessionHasErrors('certificate_rank_limit');

    $this->actingAs($admin)->put(route('admin.settings.update'), [
        'show_answer_explanations' => '0',
        'certificate_rank_limit' => '-1',
    ])->assertRedirect();

    expect(AppSettings::certificateRankLimit())->toBeNull();
});

it('sets the home screen limit of each board from Settings, 10 until then', function () {
    $admin = User::factory()->admin()->create();

    foreach (RankScope::cases() as $scope) {
        expect(AppSettings::homeCertificateRank($scope))->toBe(10);
    }

    $this->actingAs($admin)->get(route('admin.settings.index'))
        ->assertOk()->assertSee('home_certificate_rank[sub_district]', false);

    $save = fn (array $ranks) => $this->actingAs($admin)->put(route('admin.settings.update'), [
        'show_answer_explanations' => '0',
        'home_certificate_rank' => $ranks,
    ]);

    $save(['state' => '10', 'sub_district' => '5'])->assertSessionHasNoErrors();
    expect(AppSettings::homeCertificateRank(RankScope::SubDistrict))->toBe(5)
        ->and(AppSettings::homeCertificateRank(RankScope::School))->toBe(10);

    $save(['school' => '0'])->assertSessionHasErrors('home_certificate_rank.school');
    $save(['galaxy' => '5'])->assertSessionHasErrors('home_certificate_rank');
});
