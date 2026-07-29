<?php

declare(strict_types=1);

use App\Actions\RollupDailyStats;
use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Models\DailyUserStat;
use App\Models\District;
use App\Models\LeaderboardEntry;
use App\Models\Question;
use App\Models\QuestionResponse;
use App\Models\School;
use App\Models\SubDistrict;
use App\Models\Subject;
use App\Models\TopperAward;
use App\Models\User;
use App\Services\Ranking\LeaderboardBuilder;
use App\Support\PeriodKey;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->builder = app(LeaderboardBuilder::class);
});

/**
 * Put a student on the board directly, so ranking can be tested without driving
 * hundreds of answers through the feed.
 */
function scoreOn(User $user, int $points, int $correct = 10, int $answered = 10, ?string $date = null, int $subjectId = 0): void
{
    $date ??= PeriodKey::day();

    foreach (array_unique([$subjectId, 0]) as $id) {
        DailyUserStat::query()->updateOrCreate(
            ['user_id' => $user->id, 'stat_date' => $date, 'subject_id' => $id],
            [
                'points' => $points,
                'answered' => $answered,
                'correct' => $correct,
                'wrong' => $answered - $correct,
                'user_grade_id' => (int) $user->grade_id,
                'exam_category_id' => (int) $user->exam_category_id,
                'school_id' => (int) $user->school_id,
                'sub_district_id' => (int) $user->sub_district_id,
                'district_id' => (int) $user->district_id,
                'state_id' => (int) $user->state_id,
            ],
        );
    }
}

describe('the rollup', function () {
    it('is written as the student answers, without waiting for a job', function () {
        $school = School::factory()->create();
        $user = User::factory()->student()->inGrade(4)->atSchool($school)->create();
        $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

        $this->actingAs($user)->getJson('/api/v1/feed/next');
        $this->actingAs($user)->postJson('/api/v1/answers', [
            'question_id' => $question->id,
            'answer' => ['option_id' => $question->options[0]->id],
        ])->assertOk();

        // One row for the subject, one combined row for the day.
        $rows = DailyUserStat::query()->where('user_id', $user->id)->get();

        expect($rows)->toHaveCount(2)
            ->and($rows->firstWhere('subject_id', 0)->answered)->toBe(1)
            ->and($rows->firstWhere('subject_id', 0)->correct)->toBe(1)
            // The grouping is carried on the row, so ranking needs no joins.
            ->and($rows->firstWhere('subject_id', 0)->school_id)->toBe($school->id)
            ->and($rows->firstWhere('subject_id', 0)->district_id)->toBe($school->district_id);
    });

    it('matches a full recomputation from the answer records', function () {
        $user = User::factory()->student()->inGrade(4)->create();
        Question::factory()->count(6)->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

        for ($i = 0; $i < 4; $i++) {
            $served = $this->actingAs($user)->getJson('/api/v1/feed/next');
            $question = Question::query()->with('options')->find($served->json('data.0.id'));

            $this->actingAs($user)->postJson('/api/v1/answers', [
                'question_id' => $question->id,
                'answer' => ['option_id' => $question->options[$i % 2]->id],
            ]);
        }

        $incremental = DailyUserStat::query()->orderBy('subject_id')
            ->get(['subject_id', 'points', 'answered', 'correct', 'wrong'])->toArray();

        // Rebuilding from question_responses must land on exactly the same numbers -
        // if it ever does not, the responses are the truth.
        app(RollupDailyStats::class)->rebuild(PeriodKey::day(), PeriodKey::day());

        $rebuilt = DailyUserStat::query()->orderBy('subject_id')
            ->get(['subject_id', 'points', 'answered', 'correct', 'wrong'])->toArray();

        expect($rebuilt)->toEqual($incremental);
        expect(QuestionResponse::query()->count())->toBe(4);
    });
});

describe('boards', function () {
    it('ranks students overall, highest points first', function () {
        $top = User::factory()->student()->inGrade(4)->create(['name' => 'Top']);
        $middle = User::factory()->student()->inGrade(4)->create(['name' => 'Middle']);
        $bottom = User::factory()->student()->inGrade(4)->create(['name' => 'Bottom']);

        scoreOn($top, 300);
        scoreOn($middle, 200);
        scoreOn($bottom, 100);

        $this->builder->build(RankScope::Overall, RankPeriod::Daily);

        $board = LeaderboardEntry::query()->orderBy('rank')->get();

        expect($board->pluck('user_id')->all())->toBe([$top->id, $middle->id, $bottom->id])
            ->and($board->pluck('rank')->all())->toBe([1, 2, 3]);
    });

    it('breaks a points tie on accuracy, then on who got there first', function () {
        $accurate = User::factory()->student()->inGrade(4)->create();
        $sloppy = User::factory()->student()->inGrade(4)->create();

        // Same points, different accuracy.
        scoreOn($accurate, 100, correct: 10, answered: 10);
        scoreOn($sloppy, 100, correct: 10, answered: 20);

        $this->builder->build(RankScope::Overall, RankPeriod::Daily);

        expect(LeaderboardEntry::query()->orderBy('rank')->pluck('user_id')->all())
            ->toBe([$accurate->id, $sloppy->id]);
    });

    it('ranks within each school in a single pass', function () {
        $schoolA = School::factory()->create();
        $schoolB = School::factory()->create();

        $bestAtA = User::factory()->student()->inGrade(4)->atSchool($schoolA)->create();
        $otherAtA = User::factory()->student()->inGrade(4)->atSchool($schoolA)->create();
        // Far more points than anyone at school A, but a different school.
        $bestAtB = User::factory()->student()->inGrade(4)->atSchool($schoolB)->create();

        scoreOn($bestAtA, 200);
        scoreOn($otherAtA, 100);
        scoreOn($bestAtB, 999);

        $this->builder->build(RankScope::School, RankPeriod::Daily);

        $atA = LeaderboardEntry::query()->where('scope_id', $schoolA->id)->orderBy('rank')->get();

        expect($atA->pluck('user_id')->all())->toBe([$bestAtA->id, $otherAtA->id]);

        // Each school is ranked on its own, so B's high scorer is rank 1 there.
        expect(LeaderboardEntry::query()->where('scope_id', $schoolB->id)->value('rank'))->toBe(1);
    });

    it('leaves students with no school off the school board', function () {
        $withSchool = User::factory()->student()->inGrade(4)->atSchool(School::factory()->create())->create();
        $without = User::factory()->student()->inGrade(4)->create();

        scoreOn($withSchool, 100);
        scoreOn($without, 500);

        $this->builder->build(RankScope::School, RankPeriod::Daily);

        // A student with no school is not "rank 1 of school 0".
        expect(LeaderboardEntry::query()->pluck('user_id')->all())->toBe([$withSchool->id]);
    });

    it('builds every scope from the same rollup', function (string $scopeValue) {
        $district = District::query()->where('code', 'EKM')->firstOrFail();
        $subDistrict = SubDistrict::query()->where('district_id', $district->id)->firstOrFail();
        $school = School::factory()->in($subDistrict)->create();

        $user = User::factory()->student()->inGrade(4)->atSchool($school)->create();
        scoreOn($user, 150);

        $scope = RankScope::from($scopeValue);
        $written = $this->builder->build($scope, RankPeriod::Daily);

        expect($written)->toBe(1);
        expect(LeaderboardEntry::query()->where('scope', $scope)->where('user_id', $user->id)->value('rank'))
            ->toBe(1);
    })->with(['overall', 'grade', 'school', 'sub_district', 'district', 'state']);

    it('separates the exam category boards', function () {
        $lssStudent = User::factory()->student()->inGrade(4)->create();   // LSS
        $ussStudent = User::factory()->student()->inGrade(6)->create();   // USS

        scoreOn($lssStudent, 100);
        scoreOn($ussStudent, 900);

        $lssId = App\Models\ExamCategory::query()->where('code', 'LSS')->value('id');

        $this->builder->build(RankScope::Overall, RankPeriod::Daily, examCategoryId: $lssId);

        $board = LeaderboardEntry::query()->where('exam_category_id', $lssId)->get();

        // The higher-scoring USS student does not appear on the LSS board.
        expect($board->pluck('user_id')->all())->toBe([$lssStudent->id]);
    });

    it('separates the per-subject boards', function () {
        $mathsId = Subject::query()->where('code', 'MATHS')->value('id');
        $englishId = Subject::query()->where('code', 'ENGLISH')->value('id');

        $mathsStudent = User::factory()->student()->inGrade(4)->create();
        $englishStudent = User::factory()->student()->inGrade(4)->create();

        scoreOn($mathsStudent, 100, subjectId: $mathsId);
        scoreOn($englishStudent, 900, subjectId: $englishId);

        $this->builder->build(RankScope::Overall, RankPeriod::Daily, subjectId: $mathsId);

        expect(LeaderboardEntry::query()->where('subject_id', $mathsId)->pluck('user_id')->all())
            ->toBe([$mathsStudent->id]);
    });

    it('drops a student who stopped answering, rather than leaving them on the board', function () {
        $user = User::factory()->student()->inGrade(4)->create();
        scoreOn($user, 100);

        $this->builder->build(RankScope::Overall, RankPeriod::Daily);
        expect(LeaderboardEntry::query()->count())->toBe(1);

        DailyUserStat::query()->delete();
        $this->builder->build(RankScope::Overall, RankPeriod::Daily);

        expect(LeaderboardEntry::query()->count())->toBe(0);
    });

    it('sums a week from its days', function () {
        $user = User::factory()->student()->inGrade(4)->create();

        $monday = Carbon\CarbonImmutable::now()->startOfWeek();
        $this->travelTo($monday);

        scoreOn($user, 50, date: $monday->toDateString());
        scoreOn($user, 70, date: $monday->addDay()->toDateString());

        $this->builder->build(RankScope::Overall, RankPeriod::Weekly);

        expect(LeaderboardEntry::query()->where('period', RankPeriod::Weekly)->value('points'))
            ->toBe(120);
    });
});

describe('endpoints', function () {
    beforeEach(function () {
        $this->school = School::factory()->create();
        $this->me = User::factory()->student()->inGrade(4)->atSchool($this->school)->create(['name' => 'Me']);
        $this->rival = User::factory()->student()->inGrade(4)->atSchool($this->school)->create(['name' => 'Rival']);

        scoreOn($this->rival, 300);
        scoreOn($this->me, 200);

        foreach (RankScope::cases() as $scope) {
            $this->builder->build($scope, RankPeriod::Weekly);
        }
    });

    it('returns a board, paginated, marking the caller', function () {
        $response = $this->actingAs($this->me)->getJson('/api/v1/leaderboards?scope=overall&period=weekly');

        $response->assertOk();
        expect($response)->toBePaginatedEnvelope();

        expect($response->json('data.0.student.name'))->toBe('Rival')
            ->and($response->json('data.0.rank'))->toBe(1)
            ->and($response->json('data.0.is_me'))->toBeFalse()
            ->and($response->json('data.1.is_me'))->toBeTrue();
    });

    it('defaults a school board to the caller own school', function () {
        $response = $this->actingAs($this->me)->getJson('/api/v1/leaderboards?scope=school&period=weekly');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(2);
    });

    it('explains when a student is not part of a scope', function () {
        $noSchool = User::factory()->student()->inGrade(4)->create();

        $response = $this->actingAs($noSchool)->getJson('/api/v1/leaderboards?scope=school');

        expect($response)->toBeErrorEnvelope('SCOPE_NOT_AVAILABLE');
    });

    it('keeps other students contact details off the board', function () {
        $body = $this->actingAs($this->me)
            ->getJson('/api/v1/leaderboards?scope=overall&period=weekly')
            ->getContent();

        expect($body)->not->toContain($this->rival->email)
            ->and($body)->not->toContain('phone');
    });

    it('gives every scope rank in one call', function () {
        $response = $this->actingAs($this->me)->getJson('/api/v1/me/rank?period=weekly');

        $response->assertOk();

        expect($response->json('data.ranks.overall.rank'))->toBe(2)
            ->and($response->json('data.ranks.overall.out_of'))->toBe(2)
            ->and($response->json('data.ranks.school.rank'))->toBe(2)
            ->and($response->json('data.ranks.district.rank'))->toBe(2);
    });

    it('reports null for a scope the student is not part of', function () {
        $noSchool = User::factory()->student()->inGrade(4)->create();
        scoreOn($noSchool, 10);
        $this->builder->build(RankScope::Overall, RankPeriod::Weekly);

        $response = $this->actingAs($noSchool)->getJson('/api/v1/me/rank?period=weekly');

        expect($response->json('data.ranks.school'))->toBeNull()
            ->and($response->json('data.ranks.overall.rank'))->toBeInt();
    });

    it('rejects an unknown scope or period', function () {
        expect($this->actingAs($this->me)->getJson('/api/v1/leaderboards?scope=galaxy'))
            ->toBeErrorEnvelope('VALIDATION_ERROR');
    });
});

describe('toppers', function () {
    it('freezes the winners so later rebuilds cannot rewrite history', function () {
        $winner = User::factory()->student()->inGrade(4)->create(['name' => 'Winner']);
        $runnerUp = User::factory()->student()->inGrade(4)->create();

        $yesterday = Carbon\CarbonImmutable::yesterday();
        scoreOn($winner, 500, date: $yesterday->toDateString());
        scoreOn($runnerUp, 100, date: $yesterday->toDateString());

        $this->builder->build(RankScope::Overall, RankPeriod::Daily, $yesterday);

        $this->artisan('quiz:archive-toppers', ['--period' => 'daily'])->assertSuccessful();

        $award = TopperAward::query()->where('rank', 1)->firstOrFail();
        expect($award->user_id)->toBe($winner->id)->and($award->points)->toBe(500);

        // Wipe the live board and rebuild it empty - the archive must survive.
        DailyUserStat::query()->delete();
        $this->builder->build(RankScope::Overall, RankPeriod::Daily, $yesterday);

        expect(LeaderboardEntry::query()->count())->toBe(0)
            ->and(TopperAward::query()->where('rank', 1)->first()->user_id)->toBe($winner->id);
    });

    it('serves the last closed period by default', function () {
        $winner = User::factory()->student()->inGrade(4)->create(['name' => 'Champion']);

        $yesterday = Carbon\CarbonImmutable::yesterday();
        scoreOn($winner, 500, date: $yesterday->toDateString());

        $this->builder->build(RankScope::Overall, RankPeriod::Daily, $yesterday);
        $this->artisan('quiz:archive-toppers', ['--period' => 'daily'])->assertSuccessful();

        $response = $this->actingAs($winner)->getJson('/api/v1/toppers?scope=overall&period=daily');

        $response->assertOk();
        expect($response->json('data.toppers.0.student.name'))->toBe('Champion');
    });
});

describe('scheduled commands', function () {
    it('rebuilds boards and reports what it skipped', function () {
        $user = User::factory()->student()->inGrade(4)->create();
        scoreOn($user, 100);

        $this->artisan('quiz:rebuild-leaderboards', ['--period' => ['daily']])
            ->expectsOutputToContain('Built 6 boards')
            ->expectsOutputToContain('Skipped')
            ->assertSuccessful();
    });

    it('returns an abandoned question to the pool but keeps a wrong one on record', function () {
        $user = User::factory()->student()->inGrade(4)->create();
        $fresh = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();
        $previouslyWrong = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

        App\Models\UserQuestionState::query()->create([
            'user_id' => $user->id, 'question_id' => $fresh->id,
            'status' => 'served', 'served_at' => now()->subHours(2), 'attempts' => 0,
        ]);

        App\Models\UserQuestionState::query()->create([
            'user_id' => $user->id, 'question_id' => $previouslyWrong->id,
            'status' => 'served', 'served_at' => now()->subHours(2),
            'attempts' => 1, 'wrong_attempts' => 1,
        ]);

        $this->artisan('quiz:release-stale-serves')->assertSuccessful();

        expect(App\Models\UserQuestionState::query()->where('question_id', $fresh->id)->exists())
            ->toBeFalse();

        // Dropping this one would have forgiven the earlier mistake.
        $kept = App\Models\UserQuestionState::query()->where('question_id', $previouslyWrong->id)->first();

        expect($kept->status->value)->toBe('wrong')
            ->and($kept->wrong_attempts)->toBe(1);
    });
});
