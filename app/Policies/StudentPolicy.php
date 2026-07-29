<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Student;
use App\Models\User;

/**
 * A student belongs to exactly one account, and only that account may touch them.
 *
 * This is a second layer, not the first: the access token already carries which
 * child a request acts as, so a token for one child cannot reach another's data at
 * all. The policy covers the account-level routes - listing, adding, switching -
 * where a student id does arrive as a parameter.
 */
final class StudentPolicy
{
    /** Administrators see every student through the panel. */
    public function before(User $user, string $ability): ?bool
    {
        return $user->hasAnyRole(['admin', 'super_admin']) ? true : null;
    }

    public function view(User $user, Student $student): bool
    {
        return $this->owns($user, $student);
    }

    public function update(User $user, Student $student): bool
    {
        return $this->owns($user, $student);
    }

    /**
     * An account must keep at least one student - deleting the last one would leave
     * a login that cannot do anything.
     */
    public function delete(User $user, Student $student): bool
    {
        return $this->owns($user, $student) && $user->students()->count() > 1;
    }

    /** Minting a token that acts as this child. */
    public function act(User $user, Student $student): bool
    {
        return $this->owns($user, $student) && $student->status->canLogIn();
    }

    private function owns(User $user, Student $student): bool
    {
        return $student->user_id === $user->id;
    }
}
