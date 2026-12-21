<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Enums\PhoneVerificationMethod;
use App\Http\Requests\BaseFormRequest;
use App\Support\AppSettings;
use Illuminate\Validation\Rule;

/**
 * The account's own details that a family may change from the profile: the
 * email, and the WhatsApp number.
 *
 * Sign-up asks for the WhatsApp number alone, so the email is something a parent
 * adds later if they want one; the number is what an older, email-only account
 * is asked to add before it carries on. Either is sent only when it changes.
 *
 * The current password is required because both can reset the password -
 * without it, a borrowed phone with the app open would be enough to take the
 * account over. A new number must also be proven when phone verification is on,
 * exactly as at sign-up.
 */
final class UpdateAccountRequest extends BaseFormRequest
{
    /** @var list<string> */
    protected array $sanitizeEmail = ['email'];

    /** @var list<string> */
    protected array $sanitizePhone = ['phone'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $id = $this->user()?->getKey();

        return [
            // Present and empty removes it; the WhatsApp number remains the login.
            'email' => [
                'sometimes', 'nullable', 'email', 'max:191',
                Rule::unique('users', 'email')->ignore($id),
            ],
            // A 10-digit Indian mobile, like sign-up. Never removed once set.
            'phone' => [
                'sometimes', 'required', 'string', 'regex:/^[6-9][0-9]{9}$/',
                Rule::unique('users', 'phone')->ignore($id),
            ],
            'phone_verification' => [
                Rule::requiredIf(fn (): bool => $this->changesPhone()
                    && AppSettings::phoneVerificationMethod() !== PhoneVerificationMethod::Off),
                'nullable', 'string', 'max:64',
            ],
            'current_password' => ['required', 'string', 'current_password:sanctum'],
        ];
    }

    /** True when a number was sent and it is not the one already on the account. */
    public function changesPhone(): bool
    {
        return filled($this->input('phone')) && $this->input('phone') !== $this->user()?->phone;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'current_password.current_password' => 'That password is not right.',
            'email.unique' => 'Another account already uses this email.',
            'phone.required' => 'Please enter your WhatsApp number.',
            'phone.regex' => 'Enter a 10-digit Indian mobile number, starting 6, 7, 8 or 9.',
            'phone.unique' => 'Another account already uses this number.',
        ];
    }
}
