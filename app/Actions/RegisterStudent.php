<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Creates an account and its first student.
 *
 * Registration always produces exactly one student, so a parent signing up for one
 * child - or an older student signing up for themselves - can start answering
 * immediately. Further children are added afterwards through POST /students.
 *
 * The exam category and geography columns are not set here: StudentObserver derives
 * both on save, so registration, an admin edit and a seeder all produce the same
 * result.
 */
final class RegisterStudent
{
    public function __construct(private readonly IssueStudentToken $issueToken) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{user: User, student: Student, token: string}
     */
    public function __invoke(array $data, string $deviceName = 'app'): array
    {
        return DB::transaction(function () use ($data, $deviceName): array {
            $user = User::query()->create([
                'name' => $data['name'],
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'password' => $data['password'],
            ]);

            $user->assignRole('student');

            $student = $this->addStudent($user, [
                ...$data,
                // The first student takes the account holder's name unless a
                // separate child's name was given.
                'name' => $data['student_name'] ?? $data['name'],
            ], isDefault: true);

            return [
                'user' => $user,
                'student' => $student,
                // Already scoped to that student, so the app can start answering
                // without a second round trip.
                'token' => ($this->issueToken)($user, $student, $deviceName),
            ];
        });
    }

    /**
     * Adds another child to an existing account.
     *
     * @param  array<string, mixed>  $data
     */
    public function addStudent(User $user, array $data, bool $isDefault = false): Student
    {
        $student = $user->students()->create([
            'name' => $data['name'],
            'grade_id' => $data['grade_id'] ?? null,
            'school_id' => $data['school_id'] ?? null,
            'school_name_other' => $data['school_name_other'] ?? null,
            'medium_preference' => $data['medium_preference'] ?? 'ml',
            'dob' => $data['dob'] ?? null,
            'gender' => $data['gender'] ?? null,
        ]);

        if ($isDefault || $user->students()->count() === 1) {
            $this->makeDefault($student);
        }

        return $student->load(['grade', 'school', 'examCategory']);
    }

    /** Exactly one student per account is the default the app opens on. */
    public function makeDefault(Student $student): void
    {
        Student::query()
            ->where('user_id', $student->user_id)
            ->whereKeyNot($student->getKey())
            ->update(['is_default' => false]);

        $student->forceFill(['is_default' => true])->save();
    }
}
