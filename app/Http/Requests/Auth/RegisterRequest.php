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

    /** Printable ASCII with at least one letter: English only, no Malayalam. */
    private const ENGLISH = 'regex:/^(?=.*[A-Z])[\x20-\x7E]+$/';

    /** Typed names, held in capital English letters. */
    private const CAPITALS = ['name', 'student_name', 'school_name_other'];

    /**
     * Capitals whatever the app sent. The apps do this as the parent types; this
     * is what makes it true of every account.
     */
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        foreach (self::CAPITALS as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => mb_strtoupper($this->input($field))]);
            }
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // The account holder's name.
            'name' => ['required', 'string', 'max:150', self::ENGLISH],
            // The first student's name. Required: the account holder is usually
            // a parent, and defaulting the student to the parent's name put the
            // parent on the leaderboards in their child's place.
            'student_name' => ['required', 'string', 'max:150', self::ENGLISH],

            // Either identifier is enough - a young student may only have a parent's
            // phone number.
            'email' => ['nullable', 'required_without:phone', 'email', 'max:191', 'unique:users,email'],
            // A 10-digit Indian mobile, which always starts 6-9. Sanitizer::phone
            // has already stripped +91 / 0091 / a leading 0, so the same person
            // cannot register twice by typing their number a different way.
            'phone' => [
                'nullable',
                'required_without:email',
                'string',
                'regex:/^[6-9][0-9]{9}$/',
                'unique:users,phone',
            ],

            'password' => ['required', 'confirmed', Password::min(6)],

            'grade_id' => ['required', 'integer', Rule::exists('grades', 'id')->where('is_active', true)],

            // School is optional. A student whose school is not in the master list
            // may type it instead, or skip it entirely.
            'school_id' => ['nullable', 'integer', Rule::exists('schools', 'id')->where('is_active', true)],
            'school_name_other' => ['nullable', 'string', 'max:255', self::ENGLISH, 'prohibited_unless:school_id,null'],

            // Where the parent filtered while searching. Only used when no school
            // is chosen - see StudentObserver - so a child whose school is not in
            // the master list still appears on their district's board.
            'district_id' => ['nullable', 'integer', Rule::exists('districts', 'id')],
            'sub_district_id' => ['nullable', 'integer', Rule::exists('sub_districts', 'id')],

            'medium_preference' => ['nullable', Rule::enum(Medium::class)],
            'dob' => ['nullable', 'date', 'before:today'],
            'gender' => ['nullable', Rule::in(['male', 'female'])],
            'device_name' => ['nullable', 'string', 'max:100'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.regex' => 'Please type the name in English letters.',
            'student_name.regex' => 'Please type the name in English letters.',
            'school_name_other.regex' => 'Please type the school name in English letters.',
            'email.required_without' => 'Enter an email address or a phone number.',
            'phone.required_without' => 'Enter a WhatsApp number or an email address.',
            'phone.regex' => 'Enter a 10-digit Indian mobile number, starting 6, 7, 8 or 9.',
            'school_name_other.prohibited_unless' => 'Either pick a school from the list or type a name, not both.',
        ];
    }
}
