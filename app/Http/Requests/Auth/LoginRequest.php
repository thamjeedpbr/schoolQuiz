<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Http\Requests\BaseFormRequest;

final class LoginRequest extends BaseFormRequest
{
    /** @var list<string> */
    protected array $sanitizeText = ['login', 'device_name'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Email address or phone number - one field, resolved server-side.
            'login' => ['required', 'string', 'max:191'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ];
    }
}
