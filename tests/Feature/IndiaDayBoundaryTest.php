<?php

declare(strict_types=1);

use App\Actions\RollupDailyStats;
use App\Models\DailyUserStat;
use App\Models\Question;
use App\Support\PeriodKey;
use Carbon\CarbonImmutable;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| "Today" turns over at midnight in India, not at 5:30 AM
|--------------------------------------------------------------------------
| The app and its MySQL connection both run on India time (docs/timezone.md).
| These pin the boundary at 00:00 IST - the minute UTC would still call
| yesterday - for PHP's day, MySQL's day, the daily quiz and the rollup.
*/

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    config()->set('quiz.daily_quiz.size', 2);
});

function istAt(string $wallClock): CarbonImmutable
{
    return CarbonImmutable::parse($wallClock, 'Asia/Kolkata');
}

it('runs PHP and MySQL on the same India clock', function () {
    expect(config('app.timezone'))->toBe('Asia/Kolkata')
        ->and(DB::selectOne('select @@session.time_zone as tz')->tz)->toBe('+05:30');

    $mysqlNow = CarbonImmutable::parse(DB::selectOne('select now() as n')->n);

    expect(abs($mysqlNow->diffInSeconds(CarbonImmutable::now())))->toBeLessThan(5);
});

it('starts a new day at midnight India time', function () {
    $this->travelTo(istAt('2026-12-14 23:59:00'));
    expect(PeriodKey::day())->toBe('2026-12-14');

    // 18:40 UTC on the 14th: UTC still says the 14th, India says the 15th.
    $this->travelTo(istAt('2026-12-15 00:10:00'));
    expect(PeriodKey::day())->toBe('2026-12-15');
});

it('opens the next daily quiz at midnight India time', function () {
    Question::factory()->count(6)->inGrade(3)->subject('MATHS')->withOptions()->create();
    $student = makeStudent(3);

    $this->travelTo(istAt('2026-12-14 23:50:00'));

    $before = actingAsStudent($student)->getJson('/api/v1/daily-quiz')->assertOk();

    expect($before->json('data.date'))->toBe('2026-12-14')
        ->and(CarbonImmutable::parse($before->json('data.next_quiz_at'))->equalTo(istAt('2026-12-15 00:00:00')))
        ->toBeTrue();

    $this->travelTo(istAt('2026-12-15 00:10:00'));

    expect(actingAsStudent($student)->getJson('/api/v1/daily-quiz')->assertOk()->json('data.date'))
        ->toBe('2026-12-15');
});

it('rolls answers either side of India midnight into separate days, incrementally and on rebuild', function () {
    Question::factory()->count(6)->inGrade(3)->subject('MATHS')->withOptions()->create();
    $student = makeStudent(3);

    foreach (['2026-12-14 23:50:00', '2026-12-15 00:10:00'] as $at) {
        $this->travelTo(istAt($at));

        $question = Question::query()->with('options')
            ->findOrFail(actingAsStudent($student)->getJson('/api/v1/daily-quiz')->json('data.questions.0.id'));

        actingAsStudent($student)->postJson('/api/v1/daily-quiz/answers', [
            'question_id' => $question->id,
            'answer' => ['option_id' => $question->options->firstWhere('is_correct', true)->id],
            'time_taken_ms' => 1500,
        ])->assertOk();
    }

    $days = fn (): array => DailyUserStat::query()
        ->where('student_id', $student->id)
        ->where('subject_id', 0)
        ->orderBy('stat_date')
        ->get()
        ->map(fn (DailyUserStat $s): array => [$s->stat_date->toDateString(), $s->answered])
        ->all();

    $incremental = $days();

    expect($incremental)->toBe([['2026-12-14', 1], ['2026-12-15', 1]]);

    // The SQL path (DATE(answered_at) in MySQL) must draw the same line.
    app(RollupDailyStats::class)->rebuild('2026-12-01', '2026-12-31');

    expect($days())->toBe($incremental);
});
