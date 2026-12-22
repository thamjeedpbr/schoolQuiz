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

    /**
     * The child an ACCOUNT-level request is about - the subscription page, a
     * checkout. A parent pays for a particular child, so these endpoints take
     * an explicit `student_id` from an account token, checked against the
     * account exactly as StudentController checks it.
     *
     * In order: the child the token is bound to (a `student_id` naming another
     * child is refused - a child's token acts for that child only); else the
     * named child; else the account's default child. Null only for an account
     * with no children.
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException a child of another account
     */
    public static function forAccountRequest(Request $request): ?Student
    {
        $requested = $request->input('student_id');
        $bound = self::tryFrom($request);

        if ($bound !== null) {
            abort_if($requested !== null && (int) $requested !== $bound->id, 403, 'This sign-in acts for another student.');

            return $bound;
        }

        $account = $request->user();

        if ($account === null) {
            return null;
        }

        if ($requested !== null) {
            return $account->students()
                ->with(['grade', 'school', 'examCategory'])
                ->whereKey((int) $requested)
                ->firstOrFail();
        }

        return $account->defaultStudent();
    }
}
