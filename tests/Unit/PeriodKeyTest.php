<?php

declare(strict_types=1);

use App\Enums\RankPeriod;
use App\Support\PeriodKey;
use Carbon\CarbonImmutable;

it('produces one key format per period', function () {
    $at = CarbonImmutable::create(2026, 7, 28, 10, 0, 0);

    expect(PeriodKey::for(RankPeriod::Daily, $at))->toBe('2026-07-28');
    expect(PeriodKey::for(RankPeriod::Weekly, $at))->toBe('2026-W31');
    expect(PeriodKey::for(RankPeriod::Monthly, $at))->toBe('2026-07');
    expect(PeriodKey::for(RankPeriod::Yearly, $at))->toBe('2026');
    expect(PeriodKey::for(RankPeriod::AllTime, $at))->toBe('ALL');
});

it('gives every period an inclusive date range for rollup aggregation', function () {
    $at = CarbonImmutable::create(2026, 7, 28, 10, 0, 0);

    [$from, $to] = PeriodKey::range(RankPeriod::Monthly, $at);

    expect($from->toDateString())->toBe('2026-07-01');
    expect($to->toDateString())->toBe('2026-07-31');
});

it('keeps the iso week year across a year boundary', function () {
    // 1 Jan 2027 falls in ISO week 53 of 2026 - streaks and weekly boards must agree.
    $at = CarbonImmutable::create(2027, 1, 1, 12, 0, 0);

    expect(PeriodKey::week($at))->toBe('2026-W53');
});
