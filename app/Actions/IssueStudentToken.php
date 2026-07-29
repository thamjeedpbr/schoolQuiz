<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Student;
use App\Models\User;

/**
 * Mints an access token bound to one student.
 *
 * The binding is what keeps two children on one account apart: the student travels
 * on the credential, so no request parameter can be swapped for a sibling's id and
 * no endpoint has to remember to check ownership.
 *
 * Passing no student issues an account-level token, which can list the students and
 * mint a student token, and nothing else.
 */
final class IssueStudentToken
{
    public function __invoke(User $user, ?Student $student = null, string $deviceName = 'app'): string
    {
        $newToken = $user->createToken($deviceName);

        if ($student !== null) {
            $newToken->accessToken->forceFill(['student_id' => $student->id])->save();
        }

        return $newToken->plainTextToken;
    }
}
