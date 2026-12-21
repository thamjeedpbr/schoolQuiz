<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Http\Requests\BaseFormRequest;

final class VerifyPhoneOtpRequest extends BaseFormRequest
{
    /** @var list<string> */
    protected array $sanitizeDigits = ['code'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $length = (int) config('quiz.phone_verification.otp_length');

        return [
            'reference' => ['required', 'string', 'max:64'],
            'code' => ['required', 'string', "digits:{$length}"],
        ];
    }
}
