<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * The account has used every student slot it has.
 *
 * Carries the numbers rather than just refusing, so the app can offer the extra
 * slot with its price already filled in instead of showing a dead end.
 */
final class StudentLimitReachedException extends DomainException
{
    public function __construct(
        private readonly int $used,
        private readonly int $slots,
    ) {
        parent::__construct(
            $slots === 1
                ? 'Your plan covers one student. Add a slot to include another.'
                : "Your plan covers {$slots} students. Add a slot to include another.",
        );
    }

    public function errorCode(): string
    {
        return 'STUDENT_LIMIT_REACHED';
    }

    public function status(): int
    {
        return 409;
    }

    /** @return array<string, mixed> */
    public function context(): array
    {
        return ['students_used' => $this->used, 'student_slots' => $this->slots];
    }
}
