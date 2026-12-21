<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Enums\PhoneVerificationPurpose;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

final class StartPhoneVerificationRequest extends BaseFormRequest
{
    /** @var list<string> */
    protected array $sanitizePhone = ['phone'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'regex:/^[6-9][0-9]{9}$/'],
            // Reset goes through forgot-password, which picks the same method.
            'purpose' => ['required', Rule::in([
                PhoneVerificationPurpose::Register->value,
                PhoneVerificationPurpose::Login->value,
            ])],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['phone.regex' => 'Enter a 10-digit Indian mobile number, starting 6, 7, 8 or 9.'];
    }
}
