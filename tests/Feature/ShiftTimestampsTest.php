<?php

declare(strict_types=1);

use App\Models\Banner;
use Carbon\CarbonImmutable;

/*
|--------------------------------------------------------------------------
| quiz:shift-timestamps - the one-off UTC -> IST repair (docs/timezone.md)
|--------------------------------------------------------------------------
| Admin schedules are India wall-clock times and err the opposite way from
| every other column, so the two runs must never touch each other's columns.
*/

function bannerAt(string $at): Banner
{
    return Banner::factory()->create([
        'starts_at' => CarbonImmutable::parse($at),
        'ends_at' => null,
    ]);
}

it('shifts ordinary columns forward and leaves admin schedules alone', function () {
    $banner = bannerAt('2026-12-20 09:00:00');
    $createdAt = $banner->created_at;

    $this->artisan('quiz:shift-timestamps', ['--force' => true])->assertSuccessful();

    $banner->refresh();

    expect($banner->starts_at->format('Y-m-d H:i'))->toBe('2026-12-20 09:00')
        ->and($banner->created_at->equalTo($createdAt->addMinutes(330)))->toBeTrue();
});

it('moves only admin schedules back with --wall-clock', function () {
    $banner = bannerAt('2026-12-20 14:30:00');
    $createdAt = $banner->created_at;

    $this->artisan('quiz:shift-timestamps', ['--wall-clock' => true, '--force' => true])->assertSuccessful();

    $banner->refresh();

    expect($banner->starts_at->format('Y-m-d H:i'))->toBe('2026-12-20 09:00')
        ->and($banner->created_at->equalTo($createdAt))->toBeTrue();
});

it('writes nothing without --force', function () {
    $banner = bannerAt('2026-12-20 09:00:00');

    $this->artisan('quiz:shift-timestamps', ['--wall-clock' => true])->assertFailed();

    expect($banner->fresh()->starts_at->format('Y-m-d H:i'))->toBe('2026-12-20 09:00');
});
