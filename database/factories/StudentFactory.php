<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Grade;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Student>
 */
final class StudentFactory extends Factory
{
    protected $model = Student::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->firstName(),
            'grade_id' => null,
            'school_id' => null,
            'school_name_other' => null,
            'medium_preference' => 'ml',
            'dob' => null,
            'gender' => null,
            'avatar' => null,
            'status' => 'active',
            'is_default' => true,
        ];
    }

    public function inGrade(int $number): static
    {
        return $this->state(fn (): array => [
            'grade_id' => Grade::query()->where('number', $number)->value('id')
                ?? Grade::factory()->create(['number' => $number])->id,
        ]);
    }

    public function atSchool(School $school): static
    {
        return $this->state(fn (): array => ['school_id' => $school->id]);
    }

    /** Attach to an existing account rather than creating a new one. */
    public function forAccount(User $user): static
    {
        return $this->state(fn (): array => ['user_id' => $user->id]);
    }
}
