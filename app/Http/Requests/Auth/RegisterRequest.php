<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Enums\Medium;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

final class RegisterRequest extends BaseFormRequest
{
    /** @var list<string> */
    protected array $sanitizeText = ['name', 'student_name', 'school_name_other', 'device_name'];

    /** @var list<string> */
    protected array $sanitizeEmail = ['email'];

    /** @var list<string> */
    protected array $sanitizePhone = ['phone'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // The account holder's name.
            'name' => ['required', 'string', 'max:150'],
            // The first child's name, when it differs - a parent registering for
            // their daughter rather than an older student registering themselves.
            'student_name' => ['nullable', 'string', 'max:150'],

            // Either identifier is enough - a young student may only have a parent's
            // phone number.
            'email' => ['nullable', 'required_without:phone', 'email', 'max:191', 'unique:users,email'],
            'phone' => ['nullable', 'required_without:email', 'string', 'digits_between:10,15', 'unique:users,phone'],

            'password' => ['required', 'confirmed', Password::min(6)],

            'grade_id' => ['required', 'integer', Rule::exists('grades', 'id')->where('is_active', true)],

            // School is optional. A student whose school is not in the master list
            // may type it instead, or skip it entirely.
            'school_id' => ['nullable', 'integer', Rule::exists('schools', 'id')->where('is_active', true)],
            'school_name_other' => ['nullable', 'string', 'max:255', 'prohibited_unless:school_id,null'],

            'medium_preference' => ['nullable', Rule::enum(Medium::class)],
            'dob' => ['nullable', 'date', 'before:today'],
            'gender' => ['nullable', Rule::in(['male', 'female', 'other'])],
            'device_name' => ['nullable', 'string', 'max:100'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'email.required_without' => 'Enter an email address or a phone number.',
            'phone.required_without' => 'Enter a phone number or an email address.',
            'school_name_other.prohibited_unless' => 'Either pick a school from the list or type a name, not both.',
        ];
    }
}
