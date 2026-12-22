<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\Medium;
use App\Http\Requests\Concerns\ChoosesExamCategory;
use App\Models\Student;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class UpdateStudentRequest extends BaseFormRequest
{
    use ChoosesExamCategory;

    /** @var list<string> */
    protected array $sanitizeText = ['name', 'school_name_other'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:150'],
            'grade_id' => ['sometimes', 'integer', Rule::exists('grades', 'id')->where('is_active', true)],
            // When the levels above are sent too, each must sit inside the one
            // above it - the "complete your profile" screen sends all three.
            'school_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('schools', 'id')->where('is_active', true)
                    ->when($this->filled('sub_district_id'), fn ($rule) => $rule->where('sub_district_id', $this->integer('sub_district_id'))),
            ],
            'school_name_other' => ['sometimes', 'nullable', 'string', 'max:255'],

            // See StudentObserver: only used when no school is chosen.
            'district_id' => ['sometimes', 'nullable', 'integer', Rule::exists('districts', 'id')],
            'sub_district_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('sub_districts', 'id')
                    ->when($this->filled('district_id'), fn ($rule) => $rule->where('district_id', $this->integer('district_id'))),
            ],

            // Optional override: a student may prepare for a different exam than
            // their class implies. Setting it locks the automatic derivation.
            'exam_category_id' => ['sometimes', 'nullable', 'integer', Rule::exists('exam_categories', 'id')->where('is_active', true)],

            'medium_preference' => ['sometimes', Rule::enum(Medium::class)],
            'dob' => ['sometimes', 'nullable', 'date', 'before:today'],
            'gender' => ['sometimes', 'nullable', Rule::in(['male', 'female'])],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(fn (Validator $validator) => $this->checkClassInCategory($validator, $this->route('student') instanceof Student ? $this->route('student') : null));
    }
}
