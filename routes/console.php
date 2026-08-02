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
// Main boards only - six of them, cheap enough to run this often.
Schedule::command('quiz:rebuild-leaderboards --period=daily')
    ->everyTenMinutes()
    ->withoutOverlapping();

// Today's per-subject and per-category boards.
//
// These need their own entry: the ten-minute job above builds only the main
// boards, and the overnight job below covers every period EXCEPT daily - so
// without this, "today's Maths board" and "today's LSS board" were built by
// nothing at all and sat frozen at whenever they were last built by hand.
//
// Half-hourly rather than every ten minutes because this is ~12x the work of
// the main boards, and a subject board moves slowly enough that half an hour
// is not noticeable.
Schedule::command('quiz:rebuild-leaderboards --period=daily --subjects --categories')
    ->everyThirtyMinutes()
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
 * Housekeeping for the queue itself.
 *
 * `queue:work` is NOT scheduled here and must not be - it is a daemon that runs
 * forever, so cron would start a fresh one every minute until the box falls
 * over. It belongs under supervisor/systemd; see the README.
 *
 * What does belong here is clearing up after it: failed_jobs is append-only and
 * nothing else ever empties it. A month is long enough to investigate a failed
 * generation batch and short enough that the table stays small.
 */
Schedule::command('queue:prune-failed --hours=720')->weekly();

/*
 * Backups: prune yesterday's according to the retention rules, take tonight's,
 * and later in the morning check that a fresh backup actually exists on every
 * destination - a backup job that fails silently is indistinguishable from one
 * that works, right up until the day it matters.
 */
Schedule::command('backup:clean')->dailyAt('03:00');
Schedule::command('backup:run')->dailyAt('03:15');
Schedule::command('backup:monitor')->dailyAt('08:00');
