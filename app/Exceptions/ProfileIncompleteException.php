<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * The account or the acting student lacks details sign-up now requires - the
 * WhatsApp number, the gender, or the school with its district.
 *
 * Only raised while the "require a complete profile" switch is on. The missing
 * keys travel with it - the same ones as `profile_missing` on `auth/me` - so the
 * app can open its "Complete your profile" screen without a second request.
 */
final class ProfileIncompleteException extends DomainException
{
    /**
     * @param  list<string>  $account  e.g. ['phone']
     * @param  list<string>  $student  e.g. ['gender', 'district', 'school']
     */
    public function __construct(private readonly array $account, private readonly array $student)
    {
        parent::__construct('Please complete your profile to carry on.');
    }

    public function errorCode(): string
    {
        return 'PROFILE_INCOMPLETE';
    }

    public function status(): int
    {
        return 403;
    }

    /** @return array<string, mixed> */
    public function context(): array
    {
        return ['missing' => ['account' => $this->account, 'student' => $this->student]];
    }
}
