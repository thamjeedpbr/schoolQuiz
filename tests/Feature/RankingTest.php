<?php

declare(strict_types=1);

use App\Actions\RollupDailyStats;
use App\Enums\LeaderboardRefreshGroup;
use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Models\DailyUserStat;
use App\Models\District;
use App\Models\ExamCategory;
use App\Models\LeaderboardEntry;
use App\Models\Question;
use App\Models\QuestionResponse;
use App\Models\School;
use App\Models\Student;
use App\Models\SubDistrict;
use App\Models\Subject;
use App\Models\TopperAward;
use App\Models\UserQuestionState;
use App\Services\Ranking\LeaderboardBuilder;
use App\Services\Ranking\LeaderboardRefresher;
use App\Support\PeriodKey;
use Carbon\CarbonImmutable;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Facades\DB;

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
function scoreOn(Student $user, int $points, int $correct = 10, int $answered = 10, ?string $date = null, int $subjectId = 0): void
{
    $date ??= PeriodKey::day();

    foreach (array_unique([$subjectId, 0]) as $id) {
        DailyUserStat::query()->updateOrCreate(
            ['student_id' => $user->id, 'stat_date' => $date, 'subject_id' => $id],
            [
                'points' => $points,
                'answered' => $answered,
                'correct' => $correct,
                'wrong' => $answered - $correct,
                'student_grade_id' => (int) $user->grade_id,
                'exam_category_id' => (int) $user->exam_category_id,
                'school_id' => (int) $user->school_id,
                'sub_district_id' => (int) $user->sub_district_id,
                'district_id' => (int) $user->district_id,
                'state_id' => (int) $user->state_id,
            ],
        );
    }
}

/** @return array<int, int> student id => place, on the archived all-subjects board of everyone in the category */
function overallAwards(Student $student): array
{
    return TopperAward::query()
        ->where('scope', RankScope::Overall)
        ->where('subject_id', 0)
        ->where('exam_category_id', (int) $student->exam_category_id)
        ->orderBy('rank')->orderBy('student_id')
        ->pluck('rank', 'student_id')->all();
}

describe('the rollup', function () {
    it('keeps a mid-day move to another school when it is rebuilt', function () {
        [$new, $old] = [School::factory()->create(), School::factory()->create()];
        $user = makeStudent(4, ['school_id' => $old->id]);

        // The old school has the higher id, and the last answer is in another subject.
        foreach ([['MATHS', $old], ['EVS', $new]] as [$subject, $school]) {
            $user->update(['school_id' => $school->id]);
            $question = Question::factory()->inGrade(4)->subject($subject)->withOptions(4, correctIndex: 0)->create();
            actingAsStudent($user->fresh())->getJson('/api/v1/feed/next')->assertJsonPath('data.0.id', $question->id);
            actingAsStudent($user->fresh())->postJson('/api/v1/answers', [
                'question_id' => $question->id,
                'answer' => ['option_id' => $question->options[0]->id],
            ])->assertOk();
        }

        $rows = fn (): array => DailyUserStat::query()->orderBy('subject_id')->pluck('school_id', 'subject_id')->all();
        $live = $rows();
        expect($live)->toHaveCount(3)->and($live[0])->toBe($new->id);

        app(RollupDailyStats::class)->rebuild(PeriodKey::day(), PeriodKey::day());

        expect($rows())->toBe($live);
    });

    it('is written as the student answers, without waiting for a job', function () {
        $school = School::factory()->create();
        $user = makeStudent(4, ['school_id' => $school->id]);
        $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

        actingAsStudent($user)->getJson('/api/v1/feed/next');
        actingAsStudent($user)->postJson('/api/v1/answers', [
            'question_id' => $question->id,
            'answer' => ['option_id' => $question->options[0]->id],
        ])->assertOk();

        // One row for the subject, one combined row for the day.
        $rows = DailyUserStat::query()->where('student_id', $user->id)->get();

        expect($rows)->toHaveCount(2)
            ->and($rows->firstWhere('subject_id', 0)->answered)->toBe(1)
            ->and($rows->firstWhere('subject_id', 0)->correct)->toBe(1)
            // The grouping is carried on the row, so ranking needs no joins.
            ->and($rows->firstWhere('subject_id', 0)->school_id)->toBe($school->id)
            ->and($rows->firstWhere('subject_id', 0)->district_id)->toBe($school->district_id);
    });

    it('matches a full recomputation from the answer records', function () {
        $user = makeStudent(4);
        Question::factory()->count(6)->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

        for ($i = 0; $i < 4; $i++) {
            $served = actingAsStudent($user)->getJson('/api/v1/feed/next');
            $question = Question::query()->with('options')->find($served->json('data.0.id'));

            actingAsStudent($user)->postJson('/api/v1/answers', [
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
        $top = makeStudent(4, ['name' => 'Top']);
        $middle = makeStudent(4, ['name' => 'Middle']);
        $bottom = makeStudent(4, ['name' => 'Bottom']);

        scoreOn($top, 300);
        scoreOn($middle, 200);
        scoreOn($bottom, 100);

        $this->builder->build(RankScope::Overall, RankPeriod::Daily);

        $board = LeaderboardEntry::query()->orderBy('rank')->get();

        expect($board->pluck('student_id')->all())->toBe([$top->id, $middle->id, $bottom->id])
            ->and($board->pluck('rank')->all())->toBe([1, 2, 3]);
    });

    it('breaks a points tie on accuracy, then on who got there first', function () {
        $accurate = makeStudent(4);
        $sloppy = makeStudent(4);

        // Same points, different accuracy.
        scoreOn($accurate, 100, correct: 10, answered: 10);
        scoreOn($sloppy, 100, correct: 10, answered: 20);

        $this->builder->build(RankScope::Overall, RankPeriod::Daily);

        expect(LeaderboardEntry::query()->orderBy('rank')->pluck('student_id')->all())
            ->toBe([$accurate->id, $sloppy->id]);
    });

    it('ranks within each school in a single pass', function () {
        $schoolA = School::factory()->create();
        $schoolB = School::factory()->create();

        $bestAtA = makeStudent(4, ['school_id' => $schoolA->id]);
        $otherAtA = makeStudent(4, ['school_id' => $schoolA->id]);
        // Far more points than anyone at school A, but a different school.
        $bestAtB = makeStudent(4, ['school_id' => $schoolB->id]);

        scoreOn($bestAtA, 200);
        scoreOn($otherAtA, 100);
        scoreOn($bestAtB, 999);

        $this->builder->build(RankScope::School, RankPeriod::Daily);

        $atA = LeaderboardEntry::query()->where('scope_id', $schoolA->id)->orderBy('rank')->get();

        expect($atA->pluck('student_id')->all())->toBe([$bestAtA->id, $otherAtA->id]);

        // Each school is ranked on its own, so B's high scorer is rank 1 there.
        expect(LeaderboardEntry::query()->where('scope_id', $schoolB->id)->value('rank'))->toBe(1);
    });

    it('leaves students with no school off the school board', function () {
        $school = School::factory()->create();
        $withSchool = makeStudent(4, ['school_id' => $school->id]);
        $without = makeStudent(4);

        scoreOn($withSchool, 100);
        scoreOn($without, 500);

        $this->builder->build(RankScope::School, RankPeriod::Daily);

        // A student with no school is not "rank 1 of school 0".
        expect(LeaderboardEntry::query()->pluck('student_id')->all())->toBe([$withSchool->id]);
    });

    it('builds every scope from the same rollup', function (string $scopeValue) {
        $district = District::query()->where('code', 'EKM')->firstOrFail();
        $subDistrict = SubDistrict::query()->where('district_id', $district->id)->firstOrFail();
        $school = School::factory()->in($subDistrict)->create();

        $user = makeStudent(4, ['school_id' => $school->id]);
        scoreOn($user, 150);

        $scope = RankScope::from($scopeValue);
        $written = $this->builder->build($scope, RankPeriod::Daily);

        expect($written)->toBe(1);
        expect(LeaderboardEntry::query()->where('scope', $scope)->where('student_id', $user->id)->value('rank'))
            ->toBe(1);
    })->with(['overall', 'grade', 'school', 'sub_district', 'district', 'state']);

    it('separates the exam category boards', function () {
        $lssStudent = makeStudent(4);   // LSS
        $ussStudent = makeStudent(6);   // USS

        scoreOn($lssStudent, 100);
        scoreOn($ussStudent, 900);

        $lssId = ExamCategory::query()->where('code', 'LSS')->value('id');

        $this->builder->build(RankScope::Overall, RankPeriod::Daily, examCategoryId: $lssId);

        $board = LeaderboardEntry::query()->where('exam_category_id', $lssId)->get();

        // The higher-scoring USS student does not appear on the LSS board.
        expect($board->pluck('student_id')->all())->toBe([$lssStudent->id]);
    });

    it('separates the per-subject boards', function () {
        $mathsId = Subject::query()->where('code', 'MATHS')->value('id');
        $englishId = Subject::query()->where('code', 'ENGLISH')->value('id');

        $mathsStudent = makeStudent(4);
        $englishStudent = makeStudent(4);

        scoreOn($mathsStudent, 100, subjectId: $mathsId);
        scoreOn($englishStudent, 900, subjectId: $englishId);

        $this->builder->build(RankScope::Overall, RankPeriod::Daily, subjectId: $mathsId);

        expect(LeaderboardEntry::query()->where('subject_id', $mathsId)->pluck('student_id')->all())
            ->toBe([$mathsStudent->id]);
    });

    it('drops a student who stopped answering, rather than leaving them on the board', function () {
        $user = makeStudent(4);
        scoreOn($user, 100);

        $this->builder->build(RankScope::Overall, RankPeriod::Daily);
        expect(LeaderboardEntry::query()->count())->toBe(1);

        DailyUserStat::query()->delete();
        $this->builder->build(RankScope::Overall, RankPeriod::Daily);

        expect(LeaderboardEntry::query()->count())->toBe(0);
    });

    it('sums a week from its days', function () {
        $user = makeStudent(4);

        $monday = CarbonImmutable::now()->startOfWeek();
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
        $this->me = makeStudent(4, ['name' => 'Me', 'school_id' => $this->school->id]);
        $this->rival = makeStudent(4, ['name' => 'Rival', 'school_id' => $this->school->id]);

        scoreOn($this->rival, 300);
        scoreOn($this->me, 200);

        // The boards the app shows: the students' own exam category's.
        foreach (RankScope::cases() as $scope) {
            $this->builder->build($scope, RankPeriod::Weekly, examCategoryId: (int) $this->me->exam_category_id);
        }
    });

    it('returns a board, paginated, marking the caller', function () {
        $response = actingAsStudent($this->me)->getJson('/api/v1/leaderboards?scope=overall&period=weekly');

        $response->assertOk();
        expect($response)->toBePaginatedEnvelope();

        expect($response->json('data.0.student.name'))->toBe('Rival')
            ->and($response->json('data.0.rank'))->toBe(1)
            ->and($response->json('data.0.is_me'))->toBeFalse()
            ->and($response->json('data.1.is_me'))->toBeTrue();
    });

    it('defaults a school board to the caller own school', function () {
        $response = actingAsStudent($this->me)->getJson('/api/v1/leaderboards?scope=school&period=weekly');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(2);
    });

    it('explains when a student is not part of a scope', function () {
        $noSchool = makeStudent(4);

        $response = actingAsStudent($noSchool)->getJson('/api/v1/leaderboards?scope=school');

        expect($response)->toBeErrorEnvelope('SCOPE_NOT_AVAILABLE');
    });

    it('keeps other students contact details off the board', function () {
        $body = actingAsStudent($this->me)
            ->getJson('/api/v1/leaderboards?scope=overall&period=weekly')
            ->getContent();

        expect($body)->not->toContain($this->rival->account->email)
            ->and($body)->not->toContain('phone');
    });

    it('gives every scope rank in one call', function () {
        $response = actingAsStudent($this->me)->getJson('/api/v1/me/rank?period=weekly');

        $response->assertOk();

        expect($response->json('data.ranks.overall.rank'))->toBe(2)
            ->and($response->json('data.ranks.overall.out_of'))->toBe(2)
            ->and($response->json('data.ranks.school.rank'))->toBe(2)
            ->and($response->json('data.ranks.district.rank'))->toBe(2);
    });

    /**
     * The home screen shows one number. Asking for all seven costs an entry
     * lookup AND a board count each - fourteen queries to answer a question
     * about one of them.
     *
     * Measured as a difference rather than an absolute: the rest of the request
     * (resolving the token, the student, their account) is queries this test has
     * no business asserting about.
     */
    it('queries one board when asked for one scope', function () {
        $count = function (string $url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();

            actingAsStudent($this->me)->getJson($url)->assertOk();

            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $all = $count('/api/v1/me/rank?period=weekly');
        $one = $count('/api/v1/me/rank?period=weekly&scope=overall');

        expect($one)->toBeLessThan($all - 8);
    });

    it('returns only the scope it was asked for', function () {
        $response = actingAsStudent($this->me)->getJson('/api/v1/me/rank?period=weekly&scope=overall');

        expect($response->json('data.ranks'))->toHaveCount(1)
            ->and($response->json('data.ranks.overall.rank'))->toBe(2);
    });

    it('rejects a scope it does not have', function () {
        expect(actingAsStudent($this->me)->getJson('/api/v1/me/rank?scope=galaxy'))
            ->toBeErrorEnvelope('VALIDATION_ERROR');
    });

    it('reports null for a scope the student is not part of', function () {
        $noSchool = makeStudent(4);
        scoreOn($noSchool, 10);
        $this->builder->build(RankScope::Overall, RankPeriod::Weekly, examCategoryId: (int) $noSchool->exam_category_id);

        $response = actingAsStudent($noSchool)->getJson('/api/v1/me/rank?period=weekly');

        expect($response->json('data.ranks.school'))->toBeNull()
            ->and($response->json('data.ranks.overall.rank'))->toBeInt();
    });

    it('rejects an unknown scope or period', function () {
        expect(actingAsStudent($this->me)->getJson('/api/v1/leaderboards?scope=galaxy'))
            ->toBeErrorEnvelope('VALIDATION_ERROR');
    });
});

describe('a board lists the top places only', function () {
    beforeEach(function () {
        $this->size = (int) config('quiz.ranking.board_size');
        $this->school = School::factory()->create();

        // Fourteen ahead of everybody else, best first.
        $this->others = collect(range(1, $this->size + 4))->map(function (int $i): Student {
            $student = makeStudent(4, ['name' => "Student {$i}", 'school_id' => $this->school->id]);
            scoreOn($student, 1000 - $i * 10);

            return $student;
        });

        // The everybody board and the children's own category board, the one
        // the app reads.
        $this->build = function (): void {
            foreach ([RankScope::Overall, RankScope::School] as $scope) {
                $this->builder->build($scope, RankPeriod::Weekly);
                $this->builder->build($scope, RankPeriod::Weekly, examCategoryId: (int) $this->others->first()->exam_category_id);
            }
        };
    });

    it('returns ten entries at most, with no second page', function () {
        ($this->build)();

        $response = actingAsStudent($this->others->first())
            ->getJson('/api/v1/leaderboards?scope=school&period=weekly&per_page=100&page=2');

        $response->assertOk();
        expect($response)->toBePaginatedEnvelope();
        expect($this->size)->toBe(10)
            ->and($response->json('data'))->toHaveCount($this->size)
            ->and(array_column($response->json('data'), 'rank'))->toBe(range(1, $this->size))
            ->and($response->json('meta.last_page'))->toBe(1)
            ->and($response->json('meta.out_of'))->toBe($this->size + 4);
    });

    it('lets a preview ask for fewer places, with the child below them beside the list', function () {
        ($this->build)();

        $response = actingAsStudent($this->others[4])
            ->getJson('/api/v1/leaderboards?scope=school&period=weekly&per_page=3');

        expect($response->json('data'))->toHaveCount(3)
            ->and($response->json('meta.last_page'))->toBe(1)
            ->and($response->json('meta.me.rank'))->toBe(5);
    });

    it('gives a child ranked below the top places their own rank beside the list', function () {
        $me = makeStudent(4, ['name' => 'Me', 'school_id' => $this->school->id]);
        scoreOn($me, 5);
        ($this->build)();

        $response = actingAsStudent($me)->getJson('/api/v1/leaderboards?scope=school&period=weekly');

        expect($response->json('data'))->toHaveCount($this->size)
            ->and(collect($response->json('data'))->pluck('is_me')->contains(true))->toBeFalse()
            ->and($response->json('meta.me.rank'))->toBe($this->size + 5)
            ->and($response->json('meta.me.points'))->toBe(5)
            ->and($response->json('meta.me.is_me'))->toBeTrue()
            ->and($response->json('meta.me.student.name'))->toBe('Me');
    });

    it('does not repeat a child already inside the top places', function () {
        ($this->build)();

        $response = actingAsStudent($this->others[2])->getJson('/api/v1/leaderboards?scope=school&period=weekly');

        expect($response->json('data.2.is_me'))->toBeTrue()
            ->and($response->json('meta'))->toHaveKey('me')
            ->and($response->json('meta.me'))->toBeNull();
    });

    it('gives a child with no entry on that board no rank', function () {
        $idle = makeStudent(4, ['name' => 'Idle', 'school_id' => $this->school->id]);
        ($this->build)();

        $response = actingAsStudent($idle)->getJson('/api/v1/leaderboards?scope=school&period=weekly');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount($this->size)
            ->and($response->json('meta'))->toHaveKey('me')
            ->and($response->json('meta.me'))->toBeNull();
    });

    it('caps the archived toppers at the board size too', function () {
        config(['quiz.ranking.topper_count' => 50]);

        foreach ($this->others as $i => $student) {
            TopperAward::query()->create([
                'student_id' => $student->id,
                'scope' => RankScope::Overall,
                'scope_id' => 0,
                'period' => RankPeriod::Monthly,
                'period_key' => '2026-01',
                'subject_id' => 0,
                // The children's own category: the toppers a student is shown.
                'exam_category_id' => (int) $student->exam_category_id,
                'grade_id' => 0,
                'rank' => $i + 1,
                'points' => 1000 - $i,
                'awarded_at' => now(),
            ]);
        }

        $response = actingAsStudent($this->others->first())
            ->getJson('/api/v1/toppers?scope=overall&period=monthly&period_key=2026-01');

        $response->assertOk();
        expect($response->json('data.toppers'))->toHaveCount($this->size);
    });
});

describe('toppers', function () {
    it('freezes the winners so later rebuilds cannot rewrite history', function () {
        $winner = makeStudent(4, ['name' => 'Winner']);
        $runnerUp = makeStudent(4);

        $yesterday = CarbonImmutable::yesterday();
        scoreOn($winner, 500, date: $yesterday->toDateString());
        scoreOn($runnerUp, 100, date: $yesterday->toDateString());

        $this->builder->build(RankScope::Overall, RankPeriod::Daily, $yesterday);

        $this->artisan('quiz:archive-toppers', ['--period' => 'daily'])->assertSuccessful();

        $award = TopperAward::query()->where('rank', 1)->firstOrFail();
        expect($award->student_id)->toBe($winner->id)->and($award->points)->toBe(500);

        // Wipe the live board and rebuild it empty - the archive must survive.
        DailyUserStat::query()->delete();
        $this->builder->build(RankScope::Overall, RankPeriod::Daily, $yesterday);

        expect(LeaderboardEntry::query()->where('exam_category_id', 0)->count())->toBe(0)
            ->and(TopperAward::query()->where('rank', 1)->first()->student_id)->toBe($winner->id);
    });

    it('counts the answers given after the last scheduled rebuild of the period', function () {
        $refresher = app(LeaderboardRefresher::class);
        $early = makeStudent(4);
        $sunday = makeStudent(4);

        $this->travelTo(CarbonImmutable::parse('2026-12-20 01:15:00'));   // Sunday
        scoreOn($early, 100, date: '2026-12-19');
        $refresher->refresh(LeaderboardRefreshGroup::Longer);
        scoreOn($sunday, 500, date: '2026-12-20');

        $this->travelTo(CarbonImmutable::parse('2026-12-21 01:15:00'));   // already the next week
        $refresher->refresh(LeaderboardRefreshGroup::Longer);

        $this->travelTo(CarbonImmutable::parse('2026-12-21 02:10:00'));
        $this->artisan('quiz:archive-toppers', ['--period' => 'weekly'])->assertSuccessful();

        expect(overallAwards($early))->toBe([$sunday->id => 1, $early->id => 2]);
    });

    it('keeps every tied winner, and nobody without a point', function () {
        $yesterday = CarbonImmutable::yesterday()->toDateString();
        [$a, $b, $c, $none] = [makeStudent(4), makeStudent(4), makeStudent(4), makeStudent(4)];
        scoreOn($a, 100, date: $yesterday);
        scoreOn($b, 100, date: $yesterday);
        scoreOn($c, 50, date: $yesterday);
        scoreOn($none, 0, correct: 0, date: $yesterday);

        $this->artisan('quiz:archive-toppers', ['--period' => 'daily'])->assertSuccessful();

        expect(overallAwards($a))->toBe([$a->id => 1, $b->id => 1, $c->id => 3]);
    });

    it('corrects the record when run again for the same period', function () {
        $yesterday = CarbonImmutable::yesterday()->toDateString();
        [$a, $b] = [makeStudent(4), makeStudent(4)];
        scoreOn($a, 100, date: $yesterday);
        $this->artisan('quiz:archive-toppers', ['--period' => 'daily', '--top' => 1])->assertSuccessful();
        expect(overallAwards($a))->toBe([$a->id => 1]);

        scoreOn($b, 200, date: $yesterday);
        $this->artisan('quiz:archive-toppers', ['--period' => 'daily', '--top' => 1])->assertSuccessful();
        expect(overallAwards($a))->toBe([$b->id => 1]);
    });

    it('serves the last closed period by default', function () {
        $winner = makeStudent(4, ['name' => 'Champion']);

        $yesterday = CarbonImmutable::yesterday();
        scoreOn($winner, 500, date: $yesterday->toDateString());

        $this->builder->build(RankScope::Overall, RankPeriod::Daily, $yesterday, examCategoryId: (int) $winner->exam_category_id);
        $this->artisan('quiz:archive-toppers', ['--period' => 'daily'])->assertSuccessful();

        $response = actingAsStudent($winner)->getJson('/api/v1/toppers?scope=overall&period=daily');

        $response->assertOk();
        expect($response->json('data.toppers.0.student.name'))->toBe('Champion');
    });
});

describe('scheduled commands', function () {
    it('rebuilds boards and reports what it skipped', function () {
        $user = makeStudent(4);
        scoreOn($user, 100);

        // Six scopes for each active exam category - the boards students and the
        // admin reports see are always built.
        $boards = 6 * ExamCategory::query()->active()->count();

        $this->artisan('quiz:rebuild-leaderboards', ['--period' => ['daily']])
            ->expectsOutputToContain("Built {$boards} boards")
            ->expectsOutputToContain('Skipped')
            ->assertSuccessful();
    });

    it('returns an abandoned question to the pool but keeps a wrong one on record', function () {
        $user = makeStudent(4);
        $fresh = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();
        $previouslyWrong = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

        UserQuestionState::query()->create([
            'student_id' => $user->id, 'question_id' => $fresh->id,
            'status' => 'served', 'served_at' => now()->subHours(2), 'attempts' => 0,
        ]);

        UserQuestionState::query()->create([
            'student_id' => $user->id, 'question_id' => $previouslyWrong->id,
            'status' => 'served', 'served_at' => now()->subHours(2),
            'attempts' => 1, 'wrong_attempts' => 1,
        ]);

        $this->artisan('quiz:release-stale-serves')->assertSuccessful();

        expect(UserQuestionState::query()->where('question_id', $fresh->id)->exists())
            ->toBeFalse();

        // Dropping this one would have forgiven the earlier mistake.
        $kept = UserQuestionState::query()->where('question_id', $previouslyWrong->id)->first();

        expect($kept->status->value)->toBe('wrong')
            ->and($kept->wrong_attempts)->toBe(1);
    });
});
