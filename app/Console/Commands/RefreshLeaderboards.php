<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\LeaderboardRefreshGroup;
use App\Services\Ranking\LeaderboardRefresher;
use Illuminate\Console\Command;

/**
 * Rebuilds whichever groups of leaderboards are due, on the intervals set under
 * System -> Settings -> Leaderboards. Scheduled every minute, once per group, so
 * a slow year-long rebuild never holds up today's board.
 */
final class RefreshLeaderboards extends Command
{
    protected $signature = 'quiz:refresh-leaderboards
                            {group?* : today, today_detail, longer. Defaults to all.}
                            {--force : rebuild even if not due}';

    protected $description = 'Rebuild the leaderboard groups that are due, per the panel settings';

    public function handle(LeaderboardRefresher $refresher): int
    {
        $given = (array) $this->argument('group');
        $groups = $given === []
            ? LeaderboardRefreshGroup::cases()
            : array_values(array_filter(array_map(LeaderboardRefreshGroup::tryFrom(...), $given)));

        if ($groups === [] || count($groups) !== count($given) && $given !== []) {
            $this->error('Unknown group. Use: '.implode(', ', LeaderboardRefreshGroup::values()));

            return self::FAILURE;
        }

        foreach ($groups as $group) {
            if (! $this->option('force') && ! $refresher->isDue($group)) {
                continue;
            }

            $result = $refresher->refresh($group);

            $this->info(sprintf('%s: built %d boards (%d rows).', $group->value, $result['boards'], $result['rows']));
        }

        return self::SUCCESS;
    }
}
