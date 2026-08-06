<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Http\Requests\BaseFormRequest;
use App\Support\Sanitizer;
use Closure;

final class ForgotPasswordRequest extends BaseFormRequest
{
    /** @var list<string> */
    protected array $sanitizeText = ['login'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // The same one field as login - email address or phone number.
            // Deliberately not `exists:users`: that rule would answer the question
            // this endpoint exists to avoid answering.
            //
            // The *shape* of the value is a different matter. "984701" is not a
            // number anyone could own, so rejecting it tells an attacker nothing
            // while saving a parent from waiting on a code that was never coming.
            'login' => ['required', 'string', 'max:191', $this->wellFormed()],
        ];
    }

    /**
     * An email address, or an Indian mobile once +91 / 0091 / a leading 0 has
     * been stripped. Indian numbers only for now - see docs/whatsapp.md.
     */
    private function wellFormed(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $value = (string) $value;

            if (str_contains($value, '@')) {
                if (filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                    $fail('Enter a valid email address.');
                }

                return;
            }

            $phone = Sanitizer::phone($value);

            if ($phone === null || preg_match('/^[6-9][0-9]{9}$/', $phone) !== 1) {
                $fail('Enter a 10-digit mobile number, or the email address on the account.');
            }
        };
    }
}
