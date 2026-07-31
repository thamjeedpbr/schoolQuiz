<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Scheduled work
|--------------------------------------------------------------------------
| Needs one cron entry on the server:
|
|   * * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
*/

// The live day, often enough to feel current without rebuilding constantly.
Schedule::command('quiz:rebuild-leaderboards --period=daily')
    ->everyTenMinutes()
    ->withoutOverlapping();

// The longer boards, including the per-subject and per-category ones, overnight
// when nobody is competing for the database.
Schedule::command('quiz:rebuild-leaderboards --period=weekly --period=monthly --period=yearly --period=all_time --subjects --categories')
    ->dailyAt('01:15')
    ->withoutOverlapping();

// Reconcile the rollup against the answer records it is derived from.
Schedule::command('quiz:repair-daily-stats --days=2')
    ->dailyAt('01:00')
    ->withoutOverlapping();

// Freeze the winners of periods that have just closed.
Schedule::command('quiz:archive-toppers --period=daily')->dailyAt('02:00');
Schedule::command('quiz:archive-toppers --period=weekly')->weeklyOn(1, '02:10');
Schedule::command('quiz:archive-toppers --period=monthly')->monthlyOn(1, '02:20');
Schedule::command('quiz:archive-toppers --period=yearly')->yearlyOn(1, 1, '02:30');

// Give back questions handed out but never answered.
Schedule::command('quiz:release-stale-serves')->everyFifteenMinutes();

/*
 * Backups: prune yesterday's according to the retention rules, take tonight's,
 * and later in the morning check that a fresh backup actually exists on every
 * destination - a backup job that fails silently is indistinguishable from one
 * that works, right up until the day it matters.
 */
Schedule::command('backup:clean')->dailyAt('03:00');
Schedule::command('backup:run')->dailyAt('03:15');
Schedule::command('backup:monitor')->dailyAt('08:00');
