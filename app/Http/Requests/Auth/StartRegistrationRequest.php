<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Support\Arr;

/** The sign-up form before the number is proven: every rule but the proof itself. */
final class StartRegistrationRequest extends RegisterRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return Arr::except(parent::rules(), ['phone_verification']);
    }
}
