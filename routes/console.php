<?php

declare(strict_types=1);

use App\Enums\LeaderboardRefreshGroup;
use App\Models\Mcp\McpAuthCode;
use App\Models\Mcp\McpClient;
use App\Models\Mcp\McpToolCall;
use App\Models\PendingRegistration;
use App\Models\SignIn;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Scheduled work
|--------------------------------------------------------------------------
| Needs one cron entry on the server:
|
|   * * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
*/

// The leaderboards, each group on the interval an administrator picked under
// System -> Settings -> Leaderboards (defaults: today's boards every 10 minutes,
// today's subject and exam boards every 30, the longer periods nightly at 01:15).
// The command exits at once when its group is not due, so every minute is cheap;
// one entry per group, in the background, so a slow all-time rebuild never holds
// up today's board.
foreach (LeaderboardRefreshGroup::cases() as $group) {
    Schedule::command("quiz:refresh-leaderboards {$group->value}")
        ->everyMinute()
        ->withoutOverlapping()
        ->runInBackground();
}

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

// Push notifications: scheduled announcements, and the daily quiz reminder. Both
// decide for themselves whether anything is due, so every minute is cheap.
Schedule::command('push:send-due')->everyMinute()->withoutOverlapping(10);
Schedule::command('push:daily-quiz-reminders')->everyMinute()->withoutOverlapping(10);

/*
 * Subscriptions whose window has closed, marked as expired.
 *
 * Nightly, just after midnight: nothing depends on it for access - entitlement
 * is computed from the date - so the only cost of it running late is a row that
 * still calls itself a trial for a few hours.
 */
Schedule::command('subscriptions:expire')->dailyAt('00:20');

/*
 * AI connectors housekeeping: old audit rows, spent authorization codes, and
 * OAuth clients that registered but were never approved.
 */
Artisan::command('mcp:prune', function (): void {
    $calls = McpToolCall::query()->where('created_at', '<', now()->subDays((int) config('mcp.audit_retention_days')))->delete();
    $codes = McpAuthCode::query()->where('expires_at', '<', now()->subDay())->delete();
    $clients = McpClient::query()
        ->where('created_at', '<', now()->subDays(7))
        ->whereDoesntHave('connections')
        ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('mcp_auth_codes')->whereColumn('mcp_auth_codes.mcp_client_id', 'mcp_clients.id'))
        ->delete();

    $this->info("Pruned {$calls} tool calls, {$codes} codes, {$clients} clients.");
})->purpose('Prune old AI-connector audit rows, codes and unused clients');

Schedule::command('mcp:prune')->dailyAt('03:40')->withoutOverlapping();

// Sign-in history older than `quiz.sign_ins.retention_days`.
Schedule::command('model:prune', ['--model' => [SignIn::class]])->dailyAt('03:50')->withoutOverlapping();

// Sign-ups saved while their number was being proven, a day later: finished or not.
Schedule::command('model:prune', ['--model' => [PendingRegistration::class]])->hourly()->withoutOverlapping();

// Sign-ins past `sanctum.expiration` (90 days), a day after they stopped working.
// Each holds the device and IP address it was used from, and the privacy page says
// how long those are kept: change one and change the other.
Schedule::command('sanctum:prune-expired', ['--hours=24'])->dailyAt('03:55')->withoutOverlapping();

/*
 * The queue worker.
 *
 * This app is deployed to shared hosting, where cron is all there is - so the
 * worker is scheduled rather than supervised. On a VPS this entry should be
 * DELETED and replaced with a supervised daemon (README has the config); running
 * both means two workers competing for the same jobs.
 *
 * `--stop-when-empty` is what makes this safe to schedule at all: the worker
 * drains whatever is waiting and exits, instead of running forever the way a
 * bare `queue:work` does. Scheduling a bare `queue:work` would start a fresh
 * immortal worker every minute until the box fell over.
 *
 * `--max-time=55` is checked BETWEEN jobs, so a long AI generation batch still
 * runs to completion; the worker simply stops accepting new work afterwards.
 *
 * The 20 minutes on withoutOverlapping is deliberate, and not the default. The
 * default lock lasts 24 HOURS, which is harmless for a command that exits in
 * seconds but not for one that may hold the lock for a quarter of an hour while
 * generating questions: an ungraceful kill (out of memory, the host reaping a
 * long process) would leave the lock behind and silently stop the queue until
 * tomorrow. 20 minutes clears the longest realistic run and self-heals.
 */
Schedule::command('queue:work --stop-when-empty --max-time=55')
    ->everyMinute()
    ->withoutOverlapping(20);

/*
 * Clearing up after it: failed_jobs is append-only and nothing else ever empties
 * it. A month is long enough to investigate a failed generation batch and short
 * enough that the table stays small.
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
