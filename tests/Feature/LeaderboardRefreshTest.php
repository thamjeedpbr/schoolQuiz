<?php

declare(strict_types=1);

use App\Enums\LeaderboardRefreshGroup;
use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Models\DailyUserStat;
use App\Models\LeaderboardEntry;
use App\Models\LeaderboardRefresh;
use App\Models\Setting;
use App\Models\Student;
use App\Models\User;
use App\Services\Ranking\LeaderboardRefresher;
use App\Support\AppSettings;
use App\Support\PeriodKey;
use Carbon\CarbonImmutable;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Console\Scheduling\Schedule;

/*
 * Leaderboards are rebuilt in three groups, each on an interval an administrator
 * picks under System -> Settings -> Leaderboards, and every board tells the app
 * when its numbers are as of.
 */

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->refresher = app(LeaderboardRefresher::class);
});

function pointsToday(Student $student, int $points): void
{
    DailyUserStat::query()->create([
        'student_id' => $student->id,
        'stat_date' => PeriodKey::day(),
        'subject_id' => 0,
        'points' => $points,
        'answered' => 10,
        'correct' => 8,
        'wrong' => 2,
        'student_grade_id' => (int) $student->grade_id,
        'exam_category_id' => (int) $student->exam_category_id,
        'school_id' => (int) $student->school_id,
        'sub_district_id' => (int) $student->sub_district_id,
        'district_id' => (int) $student->district_id,
        'state_id' => (int) $student->state_id,
    ]);
}

describe('when a group is due', function () {
    it('keeps the old schedule until an administrator changes it', function () {
        expect($this->refresher->interval(LeaderboardRefreshGroup::Today))->toBe(10)
            ->and($this->refresher->interval(LeaderboardRefreshGroup::TodayDetail))->toBe(30)
            ->and($this->refresher->interval(LeaderboardRefreshGroup::Longer))->toBe(0);
    });

    it('is due when it has never been built', function () {
        expect($this->refresher->isDue(LeaderboardRefreshGroup::Today))->toBeTrue();
    });

    it('waits out its interval, counted in whole minutes', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-22 10:00:04'));
        $this->refresher->refresh(LeaderboardRefreshGroup::Today);

        $this->travelTo(CarbonImmutable::parse('2026-12-22 10:09:59'));
        expect($this->refresher->isDue(LeaderboardRefreshGroup::Today))->toBeFalse()
            ->and($this->refresher->nextUpdateAt(LeaderboardRefreshGroup::Today)?->format('H:i'))->toBe('10:10');

        $this->travelTo(CarbonImmutable::parse('2026-12-22 10:10:00'));
        expect($this->refresher->isDue(LeaderboardRefreshGroup::Today))->toBeTrue()
            ->and($this->refresher->nextUpdateAt(LeaderboardRefreshGroup::Today))->toBeNull();
    });

    it('follows the interval set in the panel', function () {
        AppSettings::set(LeaderboardRefreshGroup::Today->settingKey(), 1);

        $this->travelTo(CarbonImmutable::parse('2026-12-22 10:00:30'));
        $this->refresher->refresh(LeaderboardRefreshGroup::Today);

        $this->travelTo(CarbonImmutable::parse('2026-12-22 10:01:00'));
        expect($this->refresher->isDue(LeaderboardRefreshGroup::Today))->toBeTrue();
    });

    it('runs a nightly group once, after the nightly slot', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-22 01:20'));
        $this->refresher->refresh(LeaderboardRefreshGroup::Longer);

        $this->travelTo(CarbonImmutable::parse('2026-12-22 23:59'));
        expect($this->refresher->isDue(LeaderboardRefreshGroup::Longer))->toBeFalse()
            ->and($this->refresher->nextUpdateAt(LeaderboardRefreshGroup::Longer)?->format('Y-m-d H:i'))->toBe('2026-12-23 01:15');

        $this->travelTo(CarbonImmutable::parse('2026-12-23 01:14'));
        expect($this->refresher->isDue(LeaderboardRefreshGroup::Longer))->toBeFalse();

        $this->travelTo(CarbonImmutable::parse('2026-12-23 01:15'));
        expect($this->refresher->isDue(LeaderboardRefreshGroup::Longer))->toBeTrue();
    });

    it('is due at once after "Refresh now"', function () {
        $this->refresher->refresh(LeaderboardRefreshGroup::Longer);
        expect($this->refresher->isDue(LeaderboardRefreshGroup::Longer))->toBeFalse();

        $this->travel(1)->seconds();
        $this->refresher->request(LeaderboardRefreshGroup::Longer);
        expect($this->refresher->isDue(LeaderboardRefreshGroup::Longer))->toBeTrue();

        $this->travel(1)->seconds();
        $this->refresher->refresh(LeaderboardRefreshGroup::Longer);
        expect($this->refresher->isDue(LeaderboardRefreshGroup::Longer))->toBeFalse();
    });

    it('treats an interval nobody offered as nightly', function () {
        AppSettings::set(LeaderboardRefreshGroup::Today->settingKey(), 7);

        expect($this->refresher->interval(LeaderboardRefreshGroup::Today))->toBe(0);
    });
});

describe('the scheduled command', function () {
    it('is scheduled every minute, once per group', function () {
        $commands = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'quiz:refresh-leaderboards'))
            ->map(fn ($event) => $event->expression)
            ->values();

        expect($commands)->toHaveCount(3)
            ->and($commands->unique()->all())->toBe(['* * * * *']);
    });

    it('rebuilds a due group, records it, and then leaves it alone', function () {
        $student = makeStudent(4);
        pointsToday($student, 120);

        $this->artisan('quiz:refresh-leaderboards', ['group' => ['today']])->assertSuccessful();

        // The child's own category's board: the board of everybody is not built
        // once a category exists.
        $entry = LeaderboardEntry::query()
            ->board(RankScope::Overall, RankPeriod::Daily, PeriodKey::day(), 0, (int) $student->exam_category_id)
            ->where('student_id', $student->id)
            ->first();

        expect($entry?->points)->toBe(120)
            ->and(LeaderboardRefresh::query()->find('today')?->built_at)->not->toBeNull();

        // Points change, but the group is not due again for ten minutes.
        DailyUserStat::query()->where('student_id', $student->id)->update(['points' => 500]);
        $this->artisan('quiz:refresh-leaderboards', ['group' => ['today']])->assertSuccessful();
        expect($entry->fresh()?->points)->toBe(120);

        $this->travel(10)->minutes();
        $this->artisan('quiz:refresh-leaderboards', ['group' => ['today']])->assertSuccessful();

        expect(LeaderboardEntry::query()->where('student_id', $student->id)->where('period', 'daily')->where('scope', 'overall')
            ->where('exam_category_id', $student->exam_category_id)->where('subject_id', 0)->value('points'))
            ->toBe(500);
    });

    it("rebuilds today's exam boards with the main boards, and subjects separately", function () {
        $student = makeStudent(4);
        pointsToday($student, 40);
        $lssId = (int) $student->exam_category_id;

        $examBoard = fn () => LeaderboardEntry::query()
            ->where('period', RankPeriod::Daily)->where('exam_category_id', $lssId)
            ->where('subject_id', 0)->where('student_id', $student->id)->exists();

        $this->refresher->refresh(LeaderboardRefreshGroup::TodayDetail);
        expect($examBoard())->toBeFalse();

        $this->refresher->refresh(LeaderboardRefreshGroup::Today);
        expect($examBoard())->toBeTrue()
            ->and(LeaderboardRefreshGroup::forBoard(RankPeriod::Daily, 0, $lssId))->toBe(LeaderboardRefreshGroup::Today)
            ->and(LeaderboardRefreshGroup::forBoard(RankPeriod::Daily, 3, 0))->toBe(LeaderboardRefreshGroup::TodayDetail);
    });

    it('refuses an unknown group', function () {
        $this->artisan('quiz:refresh-leaderboards', ['group' => ['hourly']])->assertFailed();
    });
});

describe('the API says when a board was updated', function () {
    it('puts updated_at and next_update_at in the board meta', function () {
        $student = makeStudent(4);
        pointsToday($student, 50);

        $this->travelTo(CarbonImmutable::parse('2026-12-22 10:00:00'));
        $this->refresher->refresh(LeaderboardRefreshGroup::Today);
        $this->travelTo(CarbonImmutable::parse('2026-12-22 10:04:00'));

        $response = actingAsStudent($student)->getJson('/api/v1/leaderboards?scope=overall&period=daily');

        $response->assertOk();
        expect($response)->toBePaginatedEnvelope()
            ->and($response->json('meta.updated_at'))->toBe('2026-12-22T10:00:00+05:30')
            ->and($response->json('meta.next_update_at'))->toBe('2026-12-22T10:10:00+05:30');
    });

    it('reads the group the board belongs to', function () {
        $student = makeStudent(4);

        $this->travelTo(CarbonImmutable::parse('2026-12-22 09:00:00'));
        $this->refresher->refresh(LeaderboardRefreshGroup::TodayDetail);
        $this->travelTo(CarbonImmutable::parse('2026-12-22 09:30:00'));
        $this->refresher->refresh(LeaderboardRefreshGroup::Today);

        $subject = actingAsStudent($student)->getJson('/api/v1/leaderboards?period=daily&subject_id=1');
        $weekly = actingAsStudent($student)->getJson('/api/v1/leaderboards?period=weekly');

        expect($subject->json('meta.updated_at'))->toBe('2026-12-22T09:00:00+05:30')
            ->and($weekly->json('meta.updated_at'))->toBeNull()
            ->and($weekly->json('meta.next_update_at'))->toBeNull();
    });

    it("dates today's exam board by the main boards' rebuild, as the app reads it", function () {
        $student = makeStudent(4);

        $this->travelTo(CarbonImmutable::parse('2026-12-22 09:00:00'));
        $this->refresher->refresh(LeaderboardRefreshGroup::TodayDetail);
        $this->travelTo(CarbonImmutable::parse('2026-12-22 09:30:00'));
        $this->refresher->refresh(LeaderboardRefreshGroup::Today);

        $exam = actingAsStudent($student)
            ->getJson('/api/v1/leaderboards?period=daily&exam_category_id='.$student->exam_category_id);

        expect($exam->json('meta.updated_at'))->toBe('2026-12-22T09:30:00+05:30');
    });

    it('puts updated_at on me/rank', function () {
        $student = makeStudent(4);

        $this->travelTo(CarbonImmutable::parse('2026-12-22 01:15:00'));
        $this->refresher->refresh(LeaderboardRefreshGroup::Longer);

        $response = actingAsStudent($student)->getJson('/api/v1/me/rank?period=weekly');

        $response->assertOk();
        expect($response->json('data.updated_at'))->toBe('2026-12-22T01:15:00+05:30')
            ->and($response->json('data.next_update_at'))->toBe('2026-12-23T01:15:00+05:30');
    });
});

describe('the settings screen', function () {
    it('lets an admin pick each interval', function () {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('admin.settings.index'))
            ->assertOk()
            ->assertSee('Leaderboards')
            ->assertSee('Every minute (live)');

        $this->actingAs($admin)->put(route('admin.settings.update'), [
            'show_answer_explanations' => '0',
            'leaderboard_refresh' => ['today' => '1', 'today_detail' => '15', 'longer' => '60'],
        ])->assertRedirect(route('admin.settings.index'))->assertSessionHasNoErrors();

        expect($this->refresher->interval(LeaderboardRefreshGroup::Today))->toBe(1)
            ->and($this->refresher->interval(LeaderboardRefreshGroup::TodayDetail))->toBe(15)
            ->and($this->refresher->interval(LeaderboardRefreshGroup::Longer))->toBe(60)
            ->and(Setting::query()->where('key', 'leaderboard_refresh_today')->value('updated_by'))->toBe($admin->id);
    });

    it('refuses an interval it does not offer', function () {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->put(route('admin.settings.update'), [
            'show_answer_explanations' => '0',
            'leaderboard_refresh' => ['today' => '7'],
        ])->assertSessionHasErrors('leaderboard_refresh.today');

        expect($this->refresher->interval(LeaderboardRefreshGroup::Today))->toBe(10);
    });

    it('queues a rebuild with "Refresh now"', function () {
        $admin = User::factory()->admin()->create();
        $this->refresher->refresh(LeaderboardRefreshGroup::Longer);
        $this->travel(1)->seconds();

        $this->actingAs($admin)
            ->post(route('admin.settings.leaderboards.refresh'), ['group' => 'longer'])
            ->assertRedirect(route('admin.settings.index'));

        expect($this->refresher->isDue(LeaderboardRefreshGroup::Longer))->toBeTrue();
    });

    it('is closed to a content editor', function () {
        $editor = tap(User::factory()->create(), fn ($u) => $u->syncRoles(['content_editor']));

        $this->actingAs($editor)
            ->post(route('admin.settings.leaderboards.refresh'), ['group' => 'today'])
            ->assertForbidden();
    });
});
