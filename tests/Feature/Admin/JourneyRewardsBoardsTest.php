<?php

declare(strict_types=1);

use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Enums\RewardType;
use App\Models\DailyUserStat;
use App\Models\Level;
use App\Models\Reward;
use App\Models\RewardClaim;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\Ranking\LeaderboardBuilder;
use App\Support\PeriodKey;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/**
 * The admin Levels (journey), Rewards and Leaderboards screens: the summary
 * cards, charts and panels they share with the student page.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->admin = User::factory()->admin()->create();
});

function boardScore(Student $student, int $points): void
{
    DailyUserStat::query()->create([
        'student_id' => $student->id, 'stat_date' => PeriodKey::day(), 'subject_id' => 0,
        'points' => $points, 'answered' => 10, 'correct' => 8, 'wrong' => 2,
        'student_grade_id' => (int) $student->grade_id,
        'exam_category_id' => (int) $student->exam_category_id,
        'school_id' => (int) $student->school_id,
        'sub_district_id' => (int) $student->sub_district_id,
        'district_id' => (int) $student->district_id,
        'state_id' => (int) $student->state_id,
    ]);
}

describe('the journey (levels) screen', function () {
    it('shows how many students stand on each level', function () {
        $levels = Level::query()->orderBy('level_number')->get();
        $second = $levels[1];

        makeStudent(4)->forceFill(['level' => $second->level_number])->save();
        makeStudent(4)->forceFill(['level' => $second->level_number])->save();
        makeStudent(4); // level 1

        $response = $this->actingAs($this->admin)->get(route('admin.levels.index'));

        $response->assertOk()
            ->assertSee('Students on the journey')
            ->assertSee('Points curve')
            ->assertSee('Level '.$second->level_number.': 2 students')
            ->assertSee('+'.number_format($second->points_required - $levels[0]->points_required));

        expect($response->viewData('journey'))->toMatchArray(['levels' => $levels->count(), 'students' => 3]);
    });

    it('keeps the summary off the add and edit forms', function () {
        $this->actingAs($this->admin)->get(route('admin.levels.create'))
            ->assertOk()
            ->assertViewMissing('journey');
    });
});

describe('the rewards screen', function () {
    it('shows the daily run and what has been claimed', function () {
        $day1 = Reward::query()->where('type', RewardType::DailyLogin)->where('day_index', 1)->firstOrFail();
        $student = makeStudent(4);

        RewardClaim::query()->create([
            'student_id' => $student->id, 'reward_id' => $day1->id,
            'claimed_for_date' => PeriodKey::day(), 'payload' => ['coins' => 25],
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.rewards.index'));

        $response->assertOk()
            ->assertSee('Daily run')
            ->assertSee('Claims, last 30 days')
            ->assertSee('Day 1');

        // Coins come from the claim's own payload, not the reward row.
        expect($response->viewData('rewards'))->toMatchArray([
            'claims_today' => 1, 'claims_recent' => 1, 'coins_recent' => 25, 'students_recent' => 1,
        ]);
    });
});

describe('the leaderboards report', function () {
    beforeEach(function () {
        $this->alpha = School::factory()->create(['name_en' => 'Alpha UP School']);
        $this->beta = School::factory()->create(['name_en' => 'Beta LP School']);

        $this->ammu = makeStudent(4, ['name' => 'Ammu', 'school_id' => $this->alpha->id]);
        boardScore($this->ammu, 300);
        boardScore(makeStudent(4, ['name' => 'Binu', 'school_id' => $this->alpha->id]), 200);
        boardScore(makeStudent(4, ['name' => 'Chinnu', 'school_id' => $this->beta->id]), 100);

        // The working category's boards - the ones the report reads.
        $category = (int) $this->ammu->exam_category_id;
        app(LeaderboardBuilder::class)->build(RankScope::Overall, RankPeriod::Daily, examCategoryId: $category);
        app(LeaderboardBuilder::class)->build(RankScope::School, RankPeriod::Daily, examCategoryId: $category);
    });

    it('summarises one board with a podium and the top twenty', function () {
        $response = $this->actingAs($this->admin)
            ->get(route('admin.reports.leaderboards', ['scope' => 'overall', 'period' => 'daily']));

        $response->assertOk()
            ->assertSee('Top three')
            ->assertSee('Top 20')
            ->assertSeeInOrder(['1st', 'Ammu', '2nd', 'Binu', '3rd', 'Chinnu']);

        expect($response->viewData('board'))->toMatchArray(['students' => 3, 'top' => 300, 'average' => 200]);
    });

    it('names the area of every row when no area is picked, and narrows to one', function () {
        $all = $this->actingAs($this->admin)
            ->get(route('admin.reports.leaderboards', ['scope' => 'school', 'period' => 'daily']));

        $all->assertOk()
            ->assertSee('Alpha UP School')
            ->assertSee('Beta LP School')
            ->assertSee('Each area is ranked on its own')
            ->assertDontSee('Top three');

        expect($all->viewData('board')['areas'])->toBe(2);

        $one = $this->actingAs($this->admin)->get(route('admin.reports.leaderboards', [
            'scope' => 'school', 'period' => 'daily', 'scope_id' => $this->beta->id,
        ]));

        $one->assertOk()->assertSee('Chinnu')->assertDontSee('Binu')->assertSee('Top three');
    });
});
