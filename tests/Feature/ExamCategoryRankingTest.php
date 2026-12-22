<?php

declare(strict_types=1);

use App\Actions\RollupDailyStats;
use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Models\DailyUserStat;
use App\Models\ExamCategory;
use App\Models\LeaderboardEntry;
use App\Models\Question;
use App\Models\Student;
use App\Models\Subject;
use App\Services\Ranking\LeaderboardBuilder;
use App\Support\PeriodKey;
use Carbon\CarbonImmutable;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/*
 * Every board is one exam category's (docs/exam-tracks-plan.md, phase 4): an
 * LSS child is never ranked against a USS one, and points stay in the category
 * they were earned in - switching category starts again on the new boards.
 *
 * The test seed keeps the real class map: class 4 is LSS, class 6 is USS.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->lss = (int) ExamCategory::query()->where('code', 'LSS')->value('id');
    $this->uss = (int) ExamCategory::query()->where('code', 'USS')->value('id');
    $this->builder = app(LeaderboardBuilder::class);
});

/** A day's total for a student, filed under the given category (their own by default). */
function categoryScore(Student $student, int $points, ?int $categoryId = null, ?string $date = null, int $subjectId = 0): void
{
    DailyUserStat::query()->create([
        'student_id' => $student->id,
        'stat_date' => $date ?? PeriodKey::day(),
        'subject_id' => $subjectId,
        'exam_category_id' => $categoryId ?? (int) $student->exam_category_id,
        'points' => $points,
        'answered' => 10,
        'correct' => 10,
        'wrong' => 0,
        'student_grade_id' => (int) $student->grade_id,
        'school_id' => (int) $student->school_id,
        'sub_district_id' => (int) $student->sub_district_id,
        'district_id' => (int) $student->district_id,
        'state_id' => (int) $student->state_id,
    ]);
}

function answerForRanking(Student $student, Question $question): void
{
    expect(serveUntil($student, $question))->toBeTrue();

    $question->loadMissing('options');

    actingAsStudent($student)->postJson('/api/v1/answers', [
        'question_id' => $question->id,
        'answer' => ['option_id' => $question->options->firstWhere('is_correct', true)->id],
        'time_taken_ms' => 3000,
    ])->assertOk();
}

it('ranks a student only against their own exam category', function () {
    $lssChild = makeStudent(4, ['name' => 'Lss Child']);
    $ussChild = makeStudent(6, ['name' => 'Uss Child']);

    expect((int) $lssChild->exam_category_id)->toBe($this->lss)
        ->and((int) $ussChild->exam_category_id)->toBe($this->uss);

    categoryScore($lssChild, 100);
    categoryScore($ussChild, 500);

    $this->artisan('quiz:rebuild-leaderboards', ['--period' => ['daily']])->assertSuccessful();

    $names = fn (Student $s, string $query = '') => collect(
        actingAsStudent($s)->getJson("/api/v1/leaderboards?scope=overall&period=daily{$query}")->json('data'),
    )->pluck('student.name')->all();

    expect($names($lssChild))->toBe(['Lss Child'])
        ->and($names($ussChild))->toBe(['Uss Child'])
        // The query string cannot put a child on another category's board.
        ->and($names($lssChild, "&exam_category_id={$this->uss}"))->toBe(['Lss Child']);

    $rank = actingAsStudent($lssChild)->getJson('/api/v1/me/rank?period=daily&scope=overall')->json('data');

    expect($rank['exam_category_id'])->toBe($this->lss)
        ->and($rank['ranks']['overall'])->toMatchArray(['rank' => 1, 'points' => 100, 'out_of' => 1]);
});

it('keeps points in the category they were earned in, even after a switch the same day', function () {
    $child = makeStudent(4);
    $lssQuestion = Question::factory()->inGrade(4)->subject('MATHS')->inExamCategory('LSS')->withOptions()->create();
    $ussQuestion = Question::factory()->inGrade(4)->subject('MATHS')->inExamCategory('USS')->withOptions()->create();

    answerForRanking($child, $lssQuestion);
    $lssPoints = (int) DailyUserStat::query()->where('subject_id', 0)->value('points');

    $child = onExamCategory($child, 'USS');
    answerForRanking($child, $ussQuestion);

    // Two rows for the day: the morning stays LSS's.
    $rows = DailyUserStat::query()->where('subject_id', 0)->pluck('points', 'exam_category_id')->all();

    expect($rows)->toHaveCount(2)
        ->and($rows[$this->lss])->toBe($lssPoints)
        ->and($rows[$this->uss])->toBeGreaterThan(0);

    // And the full recomputation from the answers agrees.
    $incremental = DailyUserStat::query()->orderBy('exam_category_id')->orderBy('subject_id')
        ->get(['exam_category_id', 'subject_id', 'points', 'answered'])->toArray();
    app(RollupDailyStats::class)->rebuild(PeriodKey::day(), PeriodKey::day());
    $rebuilt = DailyUserStat::query()->orderBy('exam_category_id')->orderBy('subject_id')
        ->get(['exam_category_id', 'subject_id', 'points', 'answered'])->toArray();

    expect($rebuilt)->toBe($incremental);

    $this->artisan('quiz:rebuild-leaderboards', ['--period' => ['daily']])->assertSuccessful();

    $board = fn (int $category) => LeaderboardEntry::query()
        ->board(RankScope::Overall, RankPeriod::Daily, PeriodKey::day(), 0, $category)
        ->where('student_id', $child->id)->value('points');

    expect($board($this->lss))->toBe($lssPoints)
        ->and($board($this->uss))->toBe($rows[$this->uss])
        ->and(actingAsStudent($child)->getJson('/api/v1/me/rank?period=daily&scope=overall')->json('data.ranks.overall.points'))
        ->toBe($rows[$this->uss]);
});

it('archives toppers per category and shows each child their own', function () {
    $lssChild = makeStudent(4, ['name' => 'Lss Winner']);
    $ussChild = makeStudent(6, ['name' => 'Uss Winner']);
    $yesterday = CarbonImmutable::yesterday();

    categoryScore($lssChild, 100, date: $yesterday->toDateString());
    categoryScore($ussChild, 900, date: $yesterday->toDateString());

    foreach ([$this->lss, $this->uss] as $category) {
        $this->builder->build(RankScope::Overall, RankPeriod::Daily, $yesterday, examCategoryId: $category);
    }

    $this->artisan('quiz:archive-toppers', ['--period' => 'daily'])->assertSuccessful();

    $winner = fn (Student $s) => actingAsStudent($s)
        ->getJson('/api/v1/toppers?scope=overall&period=daily')->json('data.toppers.0.student.name');

    expect($winner($lssChild))->toBe('Lss Winner')
        ->and($winner($ussChild))->toBe('Uss Winner');
});

it('files a subject board under its subject category', function () {
    $ussChild = makeStudent(6);
    $ussMaths = Subject::query()->create([
        'code' => 'MATHS', 'name' => ['en' => 'Maths', 'ml' => 'ഗണിതം'],
        'exam_category_id' => $this->uss, 'is_active' => true,
    ]);

    categoryScore($ussChild, 50, subjectId: $ussMaths->id);
    categoryScore($ussChild, 50);

    $this->artisan('quiz:rebuild-leaderboards', ['--period' => ['daily'], '--subjects' => true])->assertSuccessful();

    expect(LeaderboardEntry::query()->where('subject_id', $ussMaths->id)->pluck('exam_category_id')->unique()->values()->all())
        ->toBe([$this->uss])
        ->and(actingAsStudent($ussChild)->getJson("/api/v1/leaderboards?scope=overall&period=daily&subject_id={$ussMaths->id}")->json('data.0.points'))
        ->toBe(50);
});

it('counts rows with no category on the default category board', function () {
    $child = makeStudent(4);

    categoryScore($child, 70, categoryId: 0);
    $this->builder->build(RankScope::Overall, RankPeriod::Daily, examCategoryId: $this->lss);
    $this->builder->build(RankScope::Overall, RankPeriod::Daily, examCategoryId: $this->uss);

    expect(LeaderboardEntry::query()->where('exam_category_id', $this->lss)->value('points'))->toBe(70)
        ->and(LeaderboardEntry::query()->where('exam_category_id', $this->uss)->count())->toBe(0);
});
