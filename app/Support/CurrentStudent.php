<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\NoStudentSelectedException;
use App\Models\Student;
use App\Models\StudentAccessToken;
use Illuminate\Http\Request;

/**
 * Resolves the student a request is acting as, from the access token.
 *
 * Deliberately reads the token rather than any request input: an id in a header or
 * a body could be swapped for a sibling's, and every endpoint would then have to
 * remember to check ownership. Here there is nothing to check, because there is
 * nothing to tamper with.
 */
final class CurrentStudent
{
    public static function from(Request $request): Student
    {
        $student = self::tryFrom($request);

        if ($student === null) {
            throw new NoStudentSelectedException;
        }

        return $student;
    }

    public static function tryFrom(Request $request): ?Student
    {
        $token = $request->user()?->currentAccessToken();

        // Not a student-scoped token: an account-level one, or no token at all.
        if (! $token instanceof StudentAccessToken || $token->student_id === null) {
            return null;
        }

        $studentId = $token->student_id;

        return Student::query()
            ->with(['grade', 'school', 'examCategory'])
            ->find($studentId);
    }
}
