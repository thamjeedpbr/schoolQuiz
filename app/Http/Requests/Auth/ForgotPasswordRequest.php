<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Http\Requests\BaseFormRequest;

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
            'login' => ['required', 'string', 'max:191'],
        ];
    }
}
