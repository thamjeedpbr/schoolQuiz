<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Enums\Medium;
use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Concerns\ChoosesExamCategory;
use App\Models\School;
use App\Enums\PhoneVerificationMethod;
use App\Support\AppSettings;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

final class RegisterRequest extends BaseFormRequest
{
    use ChoosesExamCategory;

    /** @var list<string> */
    protected array $sanitizeText = ['name', 'student_name', 'school_name_other', 'device_name'];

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

        // A school picked from search already says where it is. The Flutter app
        // ships separately and only sends the district when the parent browsed,
        // so fill in whichever of the two is missing from the school itself.
        // A district that WAS sent is kept, and must still agree with the school.
        if (filled($this->input('school_id')) && (blank($this->input('district_id')) || blank($this->input('sub_district_id')))) {
            $school = School::query()->find($this->integer('school_id'));

            if ($school !== null) {
                $this->merge([
                    'district_id' => $this->input('district_id') ?: $school->district_id,
                    'sub_district_id' => $this->input('sub_district_id') ?: $school->sub_district_id,
                ]);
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

            // Sign-up is by WhatsApp number only; an email can be added later from
            // the profile. A 10-digit Indian mobile, which always starts 6-9.
            // Sanitizer::phone has already stripped +91 / 0091 / a leading 0, so
            // the same person cannot register twice by typing it a different way.
            'phone' => ['required', 'string', 'regex:/^[6-9][0-9]{9}$/', 'unique:users,phone'],

            // The proof from POST auth/phone/start + verify (or the WhatsApp
            // webhook). Required only when verification is on and a phone is given.
            'phone_verification' => [
                Rule::requiredIf(fn (): bool => filled($this->input('phone'))
                    && AppSettings::phoneVerificationMethod() !== PhoneVerificationMethod::Off),
                'nullable', 'string', 'max:64',
            ],

            'password' => ['required', 'confirmed', Password::min(6)],

            // The exam category, and the class only where it uses classes.
            ...$this->newStudentCategoryRules(),

            // Where the child studies, always: district, then sub-district, then a
            // school from the master list in that sub-district - or, when it is
            // missing from the list, its name typed in. Each level must sit inside
            // the one above, so a picker bug cannot file a child under a school in
            // another district.
            'district_id' => ['required', 'integer', Rule::exists('districts', 'id')->where('is_active', true)],
            'sub_district_id' => [
                'required', 'integer',
                Rule::exists('sub_districts', 'id')
                    ->where('is_active', true)
                    ->where('district_id', $this->integer('district_id')),
            ],
            'school_id' => [
                'nullable', 'required_without:school_name_other', 'integer',
                Rule::exists('schools', 'id')
                    ->where('is_active', true)
                    ->where('sub_district_id', $this->integer('sub_district_id')),
            ],
            'school_name_other' => ['nullable', 'required_without:school_id', 'string', 'max:255', self::ENGLISH, 'prohibited_unless:school_id,null'],

            'medium_preference' => ['nullable', Rule::enum(Medium::class)],
            'dob' => ['nullable', 'date', 'before:today'],
            // Girl or boy - both apps ask with two buttons.
            'gender' => ['required', Rule::in(['male', 'female'])],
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
            'phone.required' => 'Please enter a WhatsApp number.',
            'gender.required' => 'Choose girl or boy.',
            'district_id.required' => 'Choose your district.',
            'sub_district_id.required' => 'Choose your sub district.',
            'sub_district_id.exists' => 'Choose a sub district in the selected district.',
            'school_id.required_without' => 'Choose your school, or type its name if it is not in the list.',
            'school_id.exists' => 'Choose a school in the selected sub district.',
            'school_name_other.required_without' => 'Choose your school, or type its name if it is not in the list.',
            'phone.regex' => 'Enter a 10-digit Indian mobile number, starting 6, 7, 8 or 9.',
            'school_name_other.prohibited_unless' => 'Either pick a school from the list or type a name, not both.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(fn (Validator $validator) => $this->checkClassInCategory($validator, null));
    }
}
