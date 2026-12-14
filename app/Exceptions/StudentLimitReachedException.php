<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Support\AppSettings;

/**
 * The account has used every student slot it has.
 *
 * Carries the numbers rather than just refusing, so the app can offer the extra
 * slot with its price already filled in instead of showing a dead end. While
 * extra children are switched off (System -> Settings) there is no slot to
 * offer, and `can_add_slot` says so.
 */
final class StudentLimitReachedException extends DomainException
{
    public function __construct(
        private readonly int $used,
        private readonly int $slots,
        private readonly bool $canAddSlot = false,
    ) {
        $covers = $slots === 1 ? 'Your plan covers one student.' : "Your plan covers {$slots} students.";

        parent::__construct($canAddSlot ? $covers.' Add a slot to include another.' : $covers);
    }

    /** Thrown for an account, reading whether a slot can be bought from settings. */
    public static function for(int $used, int $slots): self
    {
        return new self($used, $slots, AppSettings::extraStudentsEnabled());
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
        return [
            'students_used' => $this->used,
            'student_slots' => $this->slots,
            'can_add_slot' => $this->canAddSlot,
        ];
    }
}
