<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Grade;
use App\Models\School;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected static ?string $password;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            // Declared even when null so the created model carries every column
            // the API resources read - strict mode throws on missing attributes.
            'phone' => null,
            'dob' => null,
            'gender' => null,
            'avatar' => null,
            'school_id' => null,
            'school_name_other' => null,
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'medium_preference' => 'ml',
            'status' => 'active',
        ];
    }

    /** A student in a given class - the exam category derives from it. */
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

    public function student(): static
    {
        return $this->afterCreating(function (User $user): void {
            $user->assignRole('student');
            StudentProfile::query()->firstOrCreate(['user_id' => $user->id]);
        });
    }

    public function admin(): static
    {
        return $this->afterCreating(fn (User $user) => $user->assignRole('admin'));
    }

    public function unverified(): static
    {
        return $this->state(fn (): array => ['email_verified_at' => null]);
    }
}
