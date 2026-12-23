<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Enums\RewardType;
use App\Models\Reward;
use App\Models\RewardClaim;
use App\Support\PeriodKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The rewards screen's summary: the daily-login run as students see it, and
 * how much it is actually being claimed.
 *
 * Coins are read from each claim's own payload - what was granted at the time -
 * not from the reward row, which an admin may have re-costed since.
 */
final class RewardOverview
{
    /** Days of claims drawn as bars. */
    public const DAYS = 30;

    /** @return array<string, mixed> */
    public function summary(): array
    {
        $today = CarbonImmutable::parse(PeriodKey::day());
        $from = $today->subDays(self::DAYS - 1);

        $run = Reward::query()
            ->with('media')
            ->where('type', RewardType::DailyLogin)
            ->orderBy('day_index')
            ->get();

        /** @var Collection<string, object{claims: int, coins: int}> $byDay */
        $byDay = RewardClaim::query()
            ->whereBetween('claimed_for_date', [$from->toDateString(), $today->toDateString()])
            ->selectRaw('claimed_for_date as day, count(*) as claims')
            ->selectRaw("sum(cast(json_unquote(json_extract(payload, '$.coins')) as unsigned)) as coins")
            ->groupBy('claimed_for_date')
            ->get()
            ->keyBy(fn ($row): string => CarbonImmutable::parse((string) $row->getAttribute('day'))->toDateString());

        $bars = [];

        for ($day = $from; $day->lte($today); $day = $day->addDay()) {
            $claims = (int) ($byDay->get($day->toDateString())?->getAttribute('claims') ?? 0);
            $bars[] = [
                'label' => $day->isSameDay($today) ? 'Today' : $day->format('d M'),
                'value' => $claims,
                'title' => $day->format('D d M').': '.number_format($claims).' claims',
            ];
        }

        $perReward = RewardClaim::query()
            ->selectRaw('reward_id, count(*) as total, max(claimed_for_date) as last_claimed')
            ->selectRaw('sum(case when claimed_for_date >= ? then 1 else 0 end) as recent', [$from->toDateString()])
            ->groupBy('reward_id')
            ->get()
            ->keyBy('reward_id');

        return [
            'run' => $run,
            'rewards' => [
                'run_days' => $run->where('is_active', true)->count(),
                'run_coins' => (int) $run->where('is_active', true)->sum(fn (Reward $r): int => (int) ($r->payload['coins'] ?? 0)),
                'claims_today' => (int) ($byDay->get($today->toDateString())?->getAttribute('claims') ?? 0),
                'claims_recent' => (int) $byDay->sum(fn ($row): int => (int) $row->getAttribute('claims')),
                'coins_recent' => (int) $byDay->sum(fn ($row): int => (int) $row->getAttribute('coins')),
                'students_recent' => RewardClaim::query()
                    ->whereBetween('claimed_for_date', [$from->toDateString(), $today->toDateString()])
                    ->distinct()
                    ->count('student_id'),
            ],
            'claimsByDay' => $bars,
            'perReward' => $perReward,
        ];
    }
}
