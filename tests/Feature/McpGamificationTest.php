<?php

declare(strict_types=1);

use App\Enums\LeaderboardRefreshGroup;
use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Enums\RewardType;
use App\Models\DailyUserStat;
use App\Models\ExamCategory;
use App\Models\Level;
use App\Models\Mcp\McpConnection;
use App\Models\Mcp\McpToolCall;
use App\Models\Reward;
use App\Models\RewardClaim;
use App\Models\School;
use App\Models\Setting;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\Mcp\McpTokens;
use App\Services\Ranking\LeaderboardBuilder;
use App\Services\Ranking\LeaderboardRefresher;
use App\Support\AdminCategory;
use App\Support\AppSettings;
use App\Support\PeriodKey;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/*
| AI connectors: the gamification an administrator sees and sets outside the
| simple forms - the Levels and Rewards summaries, the leaderboards report, the
| gamification part of System -> Settings, and the daily quiz reminder.
*/

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->admin = User::factory()->admin()->create();
    $this->editor = tap(User::factory()->create(), fn (User $u) => $u->syncRoles(['content_editor']));
    $this->lss = ExamCategory::defaultId();
    $this->uss = ExamCategory::query()->where('code', 'USS')->value('id');
});

/** @return array<string, mixed> the JSON-RPC result */
function gamificationRpc(User $user, string $method, array $params = [], string $access = 'write'): array
{
    [$token, $hash] = McpTokens::make(McpTokens::ACCESS_PREFIX);

    McpConnection::query()->create([
        'user_id' => $user->id, 'name' => 'Test', 'type' => 'token', 'access' => $access,
        'token_prefix' => McpTokens::displayPrefix($token), 'access_token_hash' => $hash,
        'access_expires_at' => now()->addDay(),
    ]);

    return test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], ['Authorization' => "Bearer {$token}"])
        ->assertOk()->json('result');
}

/** @return array{0: array<string, mixed>, 1: bool} */
function gamificationTool(User $user, string $tool, array $args = [], string $access = 'write'): array
{
    $result = gamificationRpc($user, 'tools/call', ['name' => $tool, 'arguments' => $args], $access);

    return [json_decode($result['content'][0]['text'], true), (bool) $result['isError']];
}

function gamificationScore(Student $student, int $points, ?int $categoryId = null): void
{
    DailyUserStat::query()->create([
        'student_id' => $student->id, 'stat_date' => PeriodKey::day(), 'subject_id' => 0,
        'points' => $points, 'answered' => 10, 'correct' => 8, 'wrong' => 2,
        'student_grade_id' => (int) $student->grade_id,
        'exam_category_id' => $categoryId ?? (int) $student->exam_category_id,
        'school_id' => (int) $student->school_id,
        'sub_district_id' => (int) $student->sub_district_id,
        'district_id' => (int) $student->district_id,
        'state_id' => (int) $student->state_id,
    ]);
}

it('counts where one category\'s students stand on its own ladder, whatever the panel is working on', function () {
    AdminCategory::set($this->uss);
    Level::query()->create(['exam_category_id' => $this->uss, 'level_number' => 1, 'xp_required' => 0, 'title' => ['ml' => 'ഒന്ന്']]);
    $lssLevels = Level::query()->inExamCategory($this->lss)->count();

    makeStudent(4)->forceFill(['level' => 2])->save();
    makeStudent(4)->forceFill(['level' => $lssLevels + 3])->save();
    makeStudent(4)->forceFill(['exam_category_id' => $this->uss, 'exam_category_locked' => true, 'level' => 1])->save();

    [$lss, $error] = gamificationTool($this->editor, 'gamification_stats', [], 'read');
    $byLevel = collect($lss['levels']['by_level'])->keyBy('level_number');

    expect($error)->toBeFalse()
        ->and($lss['exam_category_id'])->toBe($this->lss)
        ->and($lss['levels'])->toMatchArray([
            'levels_set_up' => $lssLevels, 'students' => 2,
            'students_at_or_past_last_level' => 1, 'students_past_last_level' => 1,
        ])
        ->and($byLevel[2]['students'])->toBe(1)
        ->and($byLevel[1]['students'])->toBe(0);

    [$uss] = gamificationTool($this->admin, 'gamification_stats', ['exam_category_id' => $this->uss]);
    expect($uss['levels'])->toMatchArray(['levels_set_up' => 1, 'students' => 1]);

    // The panel's Levels screen reads the same summary for its working category.
    expect($this->actingAs($this->admin)->get(route('admin.levels.index'))->viewData('journey'))
        ->toMatchArray(['levels' => 1, 'students' => 1]);

    expect(gamificationTool($this->admin, 'gamification_stats', ['exam_category_id' => 999999])[1])->toBeTrue()
        ->and(gamificationTool($this->admin, 'gamification_stats', ['category' => $this->uss])[0]['error'])->toContain('category');
});

it('reports the daily run and what was paid out', function () {
    $day1 = Reward::query()->where('type', RewardType::DailyLogin)->where('day_index', 1)->firstOrFail();
    RewardClaim::query()->create([
        'student_id' => makeStudent(4)->id, 'reward_id' => $day1->id,
        'claimed_for_date' => PeriodKey::day(), 'payload' => ['coins' => 25],
    ]);

    [$stats] = gamificationTool($this->admin, 'gamification_stats');

    // Coins as granted on the day, not what the reward pays now.
    expect($stats['rewards'])->toMatchArray(['claims_today' => 1, 'claims' => 1, 'coins_paid' => 25, 'students_claiming' => 1])
        ->and($stats['rewards']['claims_by_day']['Today'])->toBe(1)
        ->and(collect($stats['rewards']['by_reward'])->firstWhere('id', $day1->id))
        ->toMatchArray(['claims_recent' => 1, 'claims_all_time' => 1, 'last_claimed' => PeriodKey::day()]);
});

describe('get_leaderboard', function () {
    beforeEach(function () {
        $this->alpha = School::factory()->create(['name_en' => 'Alpha UP School']);
        $this->beta = School::factory()->create(['name_en' => 'Beta LP School']);
        gamificationScore(makeStudent(4, ['name' => 'Ammu', 'school_id' => $this->alpha->id]), 300);
        gamificationScore(makeStudent(4, ['name' => 'Binu', 'school_id' => $this->alpha->id]), 200);
        gamificationScore(makeStudent(4, ['name' => 'Chinnu', 'school_id' => $this->beta->id]), 100);
        gamificationScore(makeStudent(4, ['name' => 'Devu', 'school_id' => $this->beta->id]), 900, $this->uss);

        foreach ([$this->lss, $this->uss] as $category) {
            foreach ([RankScope::Overall, RankScope::School] as $scope) {
                app(LeaderboardBuilder::class)->build($scope, RankPeriod::Daily, examCategoryId: $category);
            }
        }
    });

    it('reads the board of the category it is told, with the report\'s columns and no more', function () {
        AdminCategory::set($this->uss);

        [$board, $error] = gamificationTool($this->editor, 'get_leaderboard', ['scope' => 'overall', 'period' => 'daily'], 'read');

        expect($error)->toBeFalse()
            ->and(array_column($board['places'], 'student'))->toBe(['Ammu', 'Binu', 'Chinnu'])
            ->and($board['summary'])->toMatchArray(['students' => 3, 'top_points' => 300, 'average_points' => 200])
            ->and(array_keys($board['places'][0]))->toBe(['rank', 'student', 'class', 'school', 'points', 'answered', 'accuracy'])
            ->and($board['places'][0])->toMatchArray(['rank' => 1, 'class' => 4, 'school' => 'Alpha UP School']);

        [$uss] = gamificationTool($this->admin, 'get_leaderboard', ['exam_category_id' => $this->uss, 'scope' => 'overall', 'period' => 'daily']);
        expect(array_column($uss['places'], 'student'))->toBe(['Devu']);
    });

    it('lists every area of a scoped board, finds one by name and narrows to it', function () {
        $school = ['scope' => 'school', 'period' => 'daily'];

        [$all] = gamificationTool($this->admin, 'get_leaderboard', $school);
        expect($all['areas_found'])->toBe(2)
            ->and($all['area'])->toBeNull()
            ->and($all['places'][0])->toHaveKeys(['area_id', 'area']);

        [$found] = gamificationTool($this->admin, 'get_leaderboard', [...$school, 'area_search' => 'beta']);
        expect($found['areas'])->toBe([['id' => $this->beta->id, 'name' => 'Beta LP School']]);

        [$one] = gamificationTool($this->admin, 'get_leaderboard', [...$school, 'area_id' => $this->beta->id]);
        expect(array_column($one['places'], 'student'))->toBe(['Chinnu'])
            ->and($one['area']['name'])->toBe('Beta LP School');
    });

    it('refuses a filter it does not know instead of answering with another board', function () {
        $foreign = Subject::query()->create(['exam_category_id' => $this->uss, 'code' => 'ZZ', 'name' => ['ml' => 'z']]);

        foreach ([['scope' => 'planet'], ['period' => 'hourly'], ['district' => 1], ['subject_id' => $foreign->id], ['scope' => 'overall', 'area_id' => 1]] as $args) {
            expect(gamificationTool($this->admin, 'get_leaderboard', $args)[1])->toBeTrue();
        }

        [$empty, $error] = gamificationTool($this->admin, 'get_leaderboard', ['scope' => 'overall', 'period' => 'daily', 'period_key' => '2020-01-01']);
        expect($error)->toBeFalse()->and($empty['places'])->toBe([])->and($empty)->toHaveKey('note');
    });
});

describe('save_gamification_settings', function () {
    it('changes only what is sent', function () {
        [$saved, $error] = gamificationTool($this->admin, 'save_gamification_settings', [
            'certificate_rank_limit' => 10, 'leaderboard_refresh_longer' => 60,
        ]);

        expect($error)->toBeFalse()
            ->and($saved['changed'])->toEqualCanonicalizing(['certificate_rank_limit', 'leaderboard_refresh_longer'])
            ->and($saved['before']['certificate_rank_limit'])->toBe(-1)
            ->and(AppSettings::certificateRankLimit())->toBe(10)
            ->and(app(LeaderboardRefresher::class)->interval(LeaderboardRefreshGroup::Longer))->toBe(60)
            // No row is written for a setting nobody mentioned.
            ->and(Setting::query()->pluck('key')->all())->toEqualCanonicalizing(['certificate_rank_limit', 'leaderboard_refresh_longer'])
            ->and(Setting::query()->pluck('updated_by')->unique()->all())->toBe([$this->admin->id])
            ->and(McpToolCall::query()->latest('id')->value('summary'))->toContain('certificate_rank_limit -1 -> 10');

        gamificationTool($this->admin, 'save_gamification_settings', ['show_answer_explanations' => true, 'certificates_enabled' => false]);
        expect(AppSettings::showAnswerExplanations())->toBeTrue()
            ->and(AppSettings::certificatesEnabled())->toBeFalse()
            ->and(AppSettings::certificateRankLimit())->toBe(10);
    });

    it('sets how far down a board the home screen certificate goes', function () {
        [$saved, $error] = gamificationTool($this->admin, 'save_gamification_settings', ['home_certificate_rank_state' => 5]);

        expect($error)->toBeFalse()
            ->and($saved['changed'])->toBe(['home_certificate_rank_state'])
            ->and($saved['before']['home_certificate_rank_state'])->toBe(10)
            ->and($saved['settings']['home_certificate_rank_state'])->toBe(5)
            ->and(gamificationTool($this->admin, 'save_gamification_settings', ['home_certificate_rank_state' => 0])[0]['errors'])
            ->toHaveKey('home_certificate_rank_state');
    });

    it('keeps the panel\'s rules, and saves nothing when one field is wrong', function () {
        $save = fn (array $args): array => gamificationTool($this->admin, 'save_gamification_settings', $args)[0];

        expect($save(['certificate_rank_limit' => 0, 'certificates_enabled' => false])['errors'])->toHaveKey('certificate_rank_limit')
            ->and($save(['leaderboard_refresh_today' => 7])['errors'])->toHaveKey('leaderboard_refresh_today')
            ->and($save(['certificates_enabled' => null])['errors'])->toHaveKey('certificates_enabled')
            // Not gamification: a panel setting this tool does not carry.
            ->and($save(['require_complete_profile' => true])['error'])->toContain('require_complete_profile')
            ->and($save([])['error'])->toContain('at least one')
            ->and(Setting::query()->count())->toBe(0);
    });
});

describe('save_daily_quiz_reminder', function () {
    it('changes only what is sent, and says when nothing can go out', function () {
        $title = AppSettings::dailyQuizReminderTitle();

        [$saved, $error] = gamificationTool($this->admin, 'save_daily_quiz_reminder', ['enabled' => true, 'time' => '18:30', 'body_en' => 'Quiz time, {names}!']);

        expect($error)->toBeFalse()
            ->and($saved['status'])->toContain('Firebase is not connected')
            ->and($saved['daily_quiz_reminder'])->toMatchArray(['enabled' => true, 'time' => '18:30', 'firebase_connected' => false])
            ->and(AppSettings::dailyQuizReminderEnabled())->toBeTrue()
            ->and(AppSettings::dailyQuizReminderTime())->toBe('18:30')
            ->and(AppSettings::dailyQuizReminderTitle())->toEqual($title)
            ->and(AppSettings::dailyQuizReminderBody()['en'])->toBe('Quiz time, {names}!')
            ->and(AppSettings::dailyQuizReminderBody()['ml'])->toBe(config('quiz.settings.daily_quiz_reminder_body.ml'));

        gamificationTool($this->admin, 'save_daily_quiz_reminder', ['enabled' => false]);
        expect(AppSettings::dailyQuizReminderEnabled())->toBeFalse()
            ->and(AppSettings::dailyQuizReminderTime())->toBe('18:30');
    });

    it('keeps the panel\'s rules', function () {
        $save = fn (array $args): array => gamificationTool($this->admin, 'save_daily_quiz_reminder', $args)[0];

        expect($save(['time' => '23:00'])['errors'])->toHaveKey('time')
            ->and($save(['title_en' => null, 'title_ml' => null])['errors'])->toHaveKey('title_en')
            ->and($save(['message' => 'x'])['error'])->toContain('message')
            ->and(Setting::query()->count())->toBe(0);
    });
});

it('asks for a rebuild of one group of boards, as "Refresh now" does', function () {
    $refresher = app(LeaderboardRefresher::class);
    $refresher->refresh(LeaderboardRefreshGroup::Longer);
    $this->travel(1)->minutes();
    expect($refresher->isDue(LeaderboardRefreshGroup::Longer))->toBeFalse();

    [$result, $error] = gamificationTool($this->admin, 'refresh_leaderboards', ['group' => 'longer']);

    expect($error)->toBeFalse()->and($result['status'])->toContain('within a minute')
        ->and($refresher->isDue(LeaderboardRefreshGroup::Longer))->toBeTrue()
        ->and(gamificationTool($this->admin, 'refresh_leaderboards', ['group' => 'all'])[1])->toBeTrue();
});

it('shows the settings, and the write tools, to administrators only', function () {
    [$settings, $error] = gamificationTool($this->admin, 'get_gamification_settings', [], 'read');
    expect($error)->toBeFalse()
        ->and($settings['settings'])->toMatchArray(['certificates_enabled' => true, 'certificate_rank_limit' => -1, 'leaderboard_refresh_today' => 10])
        ->and($settings['leaderboards'])->toHaveCount(3)
        ->and($settings['daily_quiz_reminder'])->toHaveKeys(['enabled', 'time', 'title_en', 'title_ml', 'body_en', 'body_ml', 'firebase_connected']);

    $writes = [
        'save_gamification_settings' => ['certificates_enabled' => false],
        'save_daily_quiz_reminder' => ['enabled' => true],
        'refresh_leaderboards' => ['group' => 'today'],
    ];

    foreach (['get_gamification_settings' => []] + $writes as $tool => $args) {
        [$refused, $error] = gamificationTool($this->editor, $tool, $args);
        expect($error)->toBeTrue()->and($refused['error'])->toContain('role');
    }

    foreach ($writes as $tool => $args) {
        [$refused, $error] = gamificationTool($this->admin, $tool, $args, 'read');
        expect($error)->toBeTrue()->and($refused['error'])->toContain('read-only');
    }

    $offered = array_column(gamificationRpc($this->admin, 'tools/list', [], 'read')['tools'], 'name');
    expect($offered)->toContain('gamification_stats', 'get_leaderboard', 'get_gamification_settings')
        ->and(array_intersect(array_keys($writes), $offered))->toBe([])
        ->and(Setting::query()->count())->toBe(0)
        ->and(gamificationTool($this->admin, 'get_current_user')[0]['allowed']['manage_gamification_settings'])->toBeTrue()
        ->and(gamificationTool($this->editor, 'get_current_user')[0]['allowed']['manage_gamification_settings'])->toBeFalse();
});
