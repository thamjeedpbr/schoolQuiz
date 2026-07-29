<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * A Sanctum token that knows which student it acts as.
 *
 * Carrying the student on the credential rather than in a request parameter is
 * what makes it impossible for one child's token to read or write another child's
 * data - there is nothing for a client to change.
 *
 * A token with no student is an account-level token: it can list the students and
 * mint a student token, and nothing else.
 */
final class StudentAccessToken extends PersonalAccessToken
{
    protected $table = 'personal_access_tokens';

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
