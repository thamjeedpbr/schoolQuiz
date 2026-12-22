<?php

declare(strict_types=1);

namespace App\Actions;

use App\Exceptions\StudentLimitReachedException;
use App\Models\Student;
use App\Models\User;
use App\Support\CurrentSubscription;
use Illuminate\Support\Facades\DB;

/**
 * Creates an account and its first student.
 *
 * Registration always produces exactly one student, so a parent signing up for one
 * child - or an older student signing up for themselves - can start answering
 * immediately. One account is one student (`quiz.subscription.max_students`), so
 * POST /students is refused unless that cap is lifted.
 *
 * The exam category and geography columns are not set here: StudentObserver derives
 * both on save, so registration, an admin edit and a seeder all produce the same
 * result.
 */
final class RegisterStudent
{
    public function __construct(
        private readonly IssueStudentToken $issueToken,
        private readonly StartTrial $startTrial,
    ) {}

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

            // Inside the transaction: an account without a subscription is an
            // account with no entitlement, which is worse than no account.
            ($this->startTrial)($user);

            $student = $this->addStudent($user, [
                ...$data,
                // The first student's own name - required at registration.
                'name' => $data['student_name'],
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
        return DB::transaction(function () use ($user, $data, $isDefault): Student {
            $this->assertSlotAvailable($user, $isDefault);

            return $this->createStudent($user, $data, $isDefault);
        });
    }

    /** @param array<string, mixed> $data */
    private function createStudent(User $user, array $data, bool $isDefault): Student
    {
        $student = $user->students()->create([
            'name' => $data['name'],
            'grade_id' => $data['grade_id'] ?? null,
            'school_id' => $data['school_id'] ?? null,
            'school_name_other' => $data['school_name_other'] ?? null,
            // Ignored whenever a school is chosen - StudentObserver derives
            // geography from the school and only falls back to these.
            'district_id' => $data['district_id'] ?? null,
            'sub_district_id' => $data['sub_district_id'] ?? null,
            'medium_preference' => $data['medium_preference'] ?? 'ml',
            // A category the family chose is kept whatever the class does later;
            // without one, StudentObserver derives it from the class.
            'exam_category_id' => $data['exam_category_id'] ?? null,
            'exam_category_locked' => isset($data['exam_category_id']),
            'dob' => $data['dob'] ?? null,
            'gender' => $data['gender'] ?? null,
        ]);

        if ($isDefault || $user->students()->count() === 1) {
            $this->makeDefault($student);
        }

        return $student->load(['grade', 'school', 'examCategory']);
    }

    /**
     * Refuses a child the account has no room for.
     *
     * Skipped for the very first student: registration creates the account, the
     * trial and the child together, and a family must never be able to sign up
     * and immediately be told they have no room for anybody.
     */
    private function assertSlotAvailable(User $user, bool $isFirst): void
    {
        if ($isFirst) {
            return;
        }

        // The subscription row is locked so two simultaneous adds serialise
        // here - without it both count the same children and both get in.
        $subscription = $user->subscription()->lockForUpdate()->first();

        $slots = $subscription?->studentSlots()
            ?? CurrentSubscription::capSlots((int) config('quiz.subscription.included_students'));
        $used = $user->students()->count();

        if ($used >= $slots) {
            throw StudentLimitReachedException::for($used, $slots);
        }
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
