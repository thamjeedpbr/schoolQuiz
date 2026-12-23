<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Student;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Saves an administrator's edit of a child and the account they are on.
 *
 * Points, answers and streaks are never set here. StudentObserver does the rest
 * as it does for a family's own change: geography from the school, the category
 * from the class, and the parked points when the category moves.
 */
final class EditStudentProfile
{
    /** @param array<string, mixed> $data as UpdateStudentProfileRequest validated it */
    public function __invoke(Student $student, array $data): void
    {
        DB::transaction(function () use ($student, $data): void {
            $student->fill(Arr::only($data, [
                'name', 'gender', 'dob', 'medium_preference', 'grade_id',
                'school_id', 'school_name_other', 'district_id', 'sub_district_id',
            ]));

            // A category picked here is locked, as a family's choice is;
            // "automatic" releases a lock and leaves an unlocked child alone.
            if (isset($data['exam_category_id'])) {
                $student->exam_category_id = (int) $data['exam_category_id'];
                $student->exam_category_locked = true;
            } elseif ($student->exam_category_locked) {
                $student->exam_category_id = null;
                $student->exam_category_locked = false;
            }

            $student->save();

            $this->editAccount($student, $data);
        });
    }

    /** @param array<string, mixed> $data */
    private function editAccount(Student $student, array $data): void
    {
        // Absent altogether when the account is not one this screen may edit.
        if (! array_key_exists('account_name', $data)) {
            return;
        }

        $account = $student->account;
        $account->fill(['name' => $data['account_name'], 'email' => $data['email'] ?? null]);

        if ($account->isDirty('email')) {
            $account->email_verified_at = null;
        }

        // Nobody has proven a number an administrator typed.
        if (($data['phone'] ?? null) !== $account->phone) {
            $account->phone = $data['phone'] ?? null;
            $account->phone_verified_at = null;
        }

        $newPassword = filled($data['password'] ?? null);

        if ($newPassword) {
            $account->password = $data['password'];
        }

        $account->save();

        // As after a password reset: the old password's sign-ins end with it.
        if ($newPassword) {
            $account->tokens()->delete();
        }
    }
}
