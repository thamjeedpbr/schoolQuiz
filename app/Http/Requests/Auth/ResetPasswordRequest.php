<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rules\Password;

final class ResetPasswordRequest extends BaseFormRequest
{
    /** @var list<string> */
    protected array $sanitizeEmail = ['email'];

    /** @var list<string> */
    protected array $sanitizeDigits = ['code'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $length = (int) config('quiz.password_reset.code_length');

        return [
            'email' => ['required', 'email', 'max:191'],
            'code' => ['required', 'string', "digits:{$length}"],
            'password' => ['required', 'confirmed', Password::min(6)],
        ];
    }
}
