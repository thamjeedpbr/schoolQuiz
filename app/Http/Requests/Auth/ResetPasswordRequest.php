<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rules\Password;

final class ResetPasswordRequest extends BaseFormRequest
{
    /** @var list<string> */
    protected array $sanitizeText = ['login'];

    /** @var list<string> */
    protected array $sanitizeEmail = ['email'];

    /** @var list<string> */
    protected array $sanitizeDigits = ['code'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $length = (int) config('quiz.password_reset.code_length');

        return [
            // `login` is the field going forward - the same one field as login and
            // forgot-password, so a client never has to know which channel carried
            // the code. `email` stays accepted because the Flutter app is built and
            // shipped elsewhere and cannot be updated in step with this repository;
            // dropping it would lock every installed copy out of password reset.
            //
            // Neither is `exists:users`, for the reason ForgotPasswordRequest gives:
            // that rule answers the question this whole flow avoids answering.
            'login' => ['required_without:email', 'string', 'max:191'],
            'email' => ['required_without:login', 'email', 'max:191'],
            // Either the typed code, or - when phone verification is "WhatsApp" -
            // the reference of a verification the student completed in WhatsApp.
            'code' => ['required_without:verification', 'nullable', 'string', "digits:{$length}"],
            'verification' => ['required_without:code', 'nullable', 'string', 'max:64'],
            'password' => ['required', 'confirmed', Password::min(6)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'login.required_without' => 'Enter the email address or phone number you asked for the code with.',
            'email.required_without' => 'Enter the email address or phone number you asked for the code with.',
        ];
    }

    /**
     * Whichever identifier the client sent. `login` wins when both are present.
     */
    public function identifier(): string
    {
        $login = $this->string('login')->value();

        return $login !== '' ? $login : $this->string('email')->value();
    }
}
