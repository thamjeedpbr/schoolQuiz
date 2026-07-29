<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\District;
use App\Models\School;
use App\Models\State;
use App\Models\SubDistrict;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<School>
 */
final class SchoolFactory extends Factory
{
    protected $model = School::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $subDistrict = SubDistrict::query()->inRandomOrder()->first()
            ?? $this->makeGeography();

        return [
            'code' => (string) fake()->unique()->numberBetween(10000, 99999),
            'name_en' => fake()->company().' HSS',
            'name_ml' => 'സ്കൂൾ '.fake()->numberBetween(1, 999),
            'sub_district_id' => $subDistrict->id,
            'district_id' => $subDistrict->district_id,
            'state_id' => $subDistrict->district->state_id,
            'place' => fake()->city(),
            'pincode' => (string) fake()->numberBetween(670001, 695615),
            'category' => fake()->randomElement(['LP', 'UP', 'HS', 'HSS']),
            'management' => fake()->randomElement(['govt', 'aided', 'unaided']),
            'is_active' => true,
        ];
    }

    public function in(SubDistrict $subDistrict): static
    {
        return $this->state(fn (): array => [
            'sub_district_id' => $subDistrict->id,
            'district_id' => $subDistrict->district_id,
            'state_id' => $subDistrict->district->state_id,
        ]);
    }

    private function makeGeography(): SubDistrict
    {
        $state = State::query()->firstOrCreate(
            ['code' => 'KL'],
            ['name_en' => 'Kerala', 'name_ml' => 'കേരളം'],
        );

        $district = District::query()->firstOrCreate(
            ['state_id' => $state->id, 'code' => 'TST'],
            ['name_en' => 'Test District', 'name_ml' => 'ടെസ്റ്റ്'],
        );

        return SubDistrict::query()->firstOrCreate(
            ['district_id' => $district->id, 'code' => 'TST-01'],
            ['name_en' => 'Test Sub District', 'name_ml' => 'ടെസ്റ്റ്'],
        );
    }
}
