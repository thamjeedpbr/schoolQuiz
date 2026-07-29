<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Creates a student, their profile row and their first token.
 *
 * The exam category and the geography columns are not set here - UserObserver
 * derives both on save, so registration, an admin edit and a seeder all produce
 * the same result.
 */
final class RegisterStudent
{
    /**
     * @param  array<string, mixed>  $data
     * @return array{user: User, token: string}
     */
    public function __invoke(array $data, string $deviceName = 'app'): array
    {
        return DB::transaction(function () use ($data, $deviceName): array {
            $user = User::query()->create([
                'name' => $data['name'],
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'password' => $data['password'],
                'grade_id' => $data['grade_id'],
                'school_id' => $data['school_id'] ?? null,
                'school_name_other' => $data['school_name_other'] ?? null,
                'medium_preference' => $data['medium_preference'] ?? 'ml',
                'dob' => $data['dob'] ?? null,
                'gender' => $data['gender'] ?? null,
            ]);

            $user->assignRole('student');

            StudentProfile::query()->create(['user_id' => $user->id]);

            return [
                'user' => $user->load(['grade', 'school', 'examCategory', 'profile']),
                'token' => $user->createToken($deviceName)->plainTextToken,
            ];
        });
    }
}
