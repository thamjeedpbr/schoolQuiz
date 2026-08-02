<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Banner;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Banner> */
final class BannerFactory extends Factory
{
    protected $model = Banner::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'tag' => ['en' => 'Daily challenge', 'ml' => 'ദിവസേനയുള്ള വെല്ലുവിളി'],
            'title' => ['en' => 'Challenge your brain!', 'ml' => 'ബുദ്ധി പരീക്ഷിക്കൂ!'],
            'subtitle' => ['en' => 'Answer today and earn 50 points', 'ml' => 'ഇന്ന് ഉത്തരം നൽകി 50 പോയിന്റ് നേടൂ'],
            'cta_label' => ['en' => 'Start now', 'ml' => 'തുടങ്ങൂ'],
            'link_url' => '/app/play',
            'order' => 0,
            'is_active' => true,
            'starts_at' => null,
            'ends_at' => null,
        ];
    }

    public function inactive(): self
    {
        return $this->state(['is_active' => false]);
    }

    /** Scheduled to begin later - active, but not yet on air. */
    public function upcoming(): self
    {
        return $this->state(['starts_at' => CarbonImmutable::now()->addWeek()]);
    }

    public function expired(): self
    {
        return $this->state([
            'starts_at' => CarbonImmutable::now()->subMonth(),
            'ends_at' => CarbonImmutable::now()->subDay(),
        ]);
    }
}
