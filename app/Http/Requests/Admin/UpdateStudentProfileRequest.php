<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\Medium;
use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Concerns\ChoosesExamCategory;
use App\Models\ExamCategory;
use App\Models\Student;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

/**
 * An administrator correcting what sign-up collected: the child's details, and
 * the login of the account they are on.
 *
 * Sign-up's rules, with one allowance: a value that has not changed is never
 * refused. Accounts older than a rule (a Malayalam name, no district yet) must
 * stay editable without first being brought up to date.
 */
final class UpdateStudentProfileRequest extends BaseFormRequest
{
    use ChoosesExamCategory;

    /** Printable ASCII with at least one letter, as at sign-up. */
    private const ENGLISH = 'regex:/^(?=.*[A-Z])[\x20-\x7E]+$/';

    /** @var list<string> */
    protected array $sanitizeText = ['name', 'account_name', 'school_name_other'];

    /** @var list<string> */
    protected array $sanitizePhone = ['phone'];

    /** @var list<string> */
    protected array $sanitizeEmail = ['email'];

    public function student(): Student
    {
        /** @var Student $student */
        $student = $this->route('student');

        return $student;
    }

    /** A panel user's login is never changed from a student screen. */
    public function mayEditAccount(): bool
    {
        return ! $this->student()->account->hasAnyRole(['super_admin', 'admin', 'content_editor']);
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        // Typed names are held in capitals - those that are being changed.
        foreach ($this->typedNames() as $field => $current) {
            if ($this->changed($field, $current)) {
                $this->merge([$field => mb_strtoupper((string) $this->input($field))]);
            }
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $student = $this->student();
        $account = $student->account;

        $rules = [
            'name' => ['required', 'string', 'max:150'],
            'gender' => ['nullable', Rule::in(['male', 'female'])],
            'dob' => ['nullable', 'date', 'before:today'],
            'medium_preference' => ['required', Rule::enum(Medium::class)],

            // Empty means automatic: the class decides the category.
            'exam_category_id' => ['nullable', 'integer', Rule::exists('exam_categories', 'id')->where('is_active', true)],
            'grade_id' => [
                Rule::requiredIf(fn (): bool => $student->grade_id !== null
                    && ExamCategory::usesGrades($this->filled('exam_category_id') ? $this->integer('exam_category_id') : null)),
                'nullable', 'integer', Rule::exists('grades', 'id'),
            ],

            // Each level must sit inside the one above it.
            'district_id' => ['nullable', 'integer', Rule::exists('districts', 'id')],
            'sub_district_id' => [
                'nullable', 'integer',
                Rule::exists('sub_districts', 'id')->where('district_id', $this->integer('district_id')),
            ],
            'school_id' => ['nullable', 'integer', Rule::exists('schools', 'id')],
            'school_name_other' => ['nullable', 'string', 'max:255', 'prohibited_unless:school_id,null'],
        ];

        // A newly picked school must be a live one in the chosen sub district.
        if ($this->filled('school_id') && $this->changed('school_id', $student->school_id)) {
            $rules['school_id'] = [
                'integer',
                Rule::exists('schools', 'id')
                    ->where('is_active', true)
                    ->where('sub_district_id', $this->integer('sub_district_id')),
            ];
        }

        if ($this->mayEditAccount()) {
            $rules += [
                'account_name' => ['required', 'string', 'max:150'],
                'phone' => [
                    Rule::requiredIf(filled($account->phone)),
                    'nullable', 'string', Rule::unique('users', 'phone')->ignore($account->id),
                ],
                // An account keeps something to sign in with.
                'email' => [
                    Rule::requiredIf(blank($account->phone) && blank($this->input('phone'))),
                    'nullable', 'email', 'max:191', Rule::unique('users', 'email')->ignore($account->id),
                ],
                'password' => ['nullable', 'confirmed', Password::min(6)],
            ];

            if ($this->changed('phone', $account->phone)) {
                $rules['phone'][] = 'regex:/^[6-9][0-9]{9}$/';
            }
        }

        foreach ($this->typedNames() as $field => $current) {
            if (isset($rules[$field]) && $this->changed($field, $current)) {
                $rules[$field][] = self::ENGLISH;
            }
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'name' => 'student name', 'grade_id' => 'class', 'exam_category_id' => 'exam category',
            'district_id' => 'district', 'sub_district_id' => 'sub district', 'school_id' => 'school',
            'school_name_other' => 'school name', 'phone' => 'WhatsApp number', 'dob' => 'date of birth',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.regex' => 'Please type the name in English letters.',
            'account_name.regex' => 'Please type the name in English letters.',
            'school_name_other.regex' => 'Please type the school name in English letters.',
            'school_name_other.prohibited_unless' => 'Either pick a school from the list or type a name, not both.',
            'sub_district_id.exists' => 'Choose a sub district in the selected district.',
            'school_id.exists' => 'Choose a school in the selected sub district.',
            'phone.regex' => 'Enter a 10-digit Indian mobile number, starting 6, 7, 8 or 9.',
            'phone.unique' => 'Another account already uses this number.',
            'email.unique' => 'Another account already uses this email.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $student = $this->student();
            $locked = $student->exam_category_locked ? $student->exam_category_id : null;

            // Only when one of the two is being changed.
            if ($this->changed('exam_category_id', $locked) || $this->changed('grade_id', $student->grade_id)) {
                $this->checkClassInCategory($validator, $student);
            }
        });
    }

    /** @return array<string, string|null> the capital-letter fields and what they hold now */
    private function typedNames(): array
    {
        return [
            'name' => $this->student()->name,
            'account_name' => $this->student()->account->name,
            'school_name_other' => $this->student()->school_name_other,
        ];
    }

    private function changed(string $field, mixed $current): bool
    {
        return (string) $this->input($field) !== (string) $current;
    }
}
