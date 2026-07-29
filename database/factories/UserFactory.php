<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * An ACCOUNT. Use StudentFactory for a child who answers questions.
 *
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
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'status' => 'active',
        ];
    }

    /** An account with the student role and one child. */
    public function parent(int $students = 1): static
    {
        return $this->afterCreating(function (User $user) use ($students): void {
            $user->assignRole('student');

            for ($i = 0; $i < $students; $i++) {
                \App\Models\Student::factory()->forAccount($user)->create([
                    'is_default' => $i === 0,
                ]);
            }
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
