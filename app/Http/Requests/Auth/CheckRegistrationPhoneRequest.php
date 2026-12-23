<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Http\Requests\BaseFormRequest;

final class CheckRegistrationPhoneRequest extends BaseFormRequest
{
    /** @var list<string> */
    protected array $sanitizePhone = ['phone'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'regex:/^[6-9][0-9]{9}$/'],
            // From this device's own `auth/register/start`, when it kept one.
            'reference' => ['nullable', 'string', 'max:64'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['phone.regex' => 'Enter a 10-digit Indian mobile number, starting 6, 7, 8 or 9.'];
    }
}
