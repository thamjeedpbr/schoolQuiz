<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\Medium;
use Illuminate\Validation\Rule;

/** Adding another child to an existing account. */
final class StoreStudentRequest extends BaseFormRequest
{
    /** @var list<string> */
    protected array $sanitizeText = ['name', 'school_name_other'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'grade_id' => ['required', 'integer', Rule::exists('grades', 'id')->where('is_active', true)],
            'school_id' => ['nullable', 'integer', Rule::exists('schools', 'id')->where('is_active', true)],
            'school_name_other' => ['nullable', 'string', 'max:255', 'prohibited_unless:school_id,null'],

            // Where the parent filtered while searching. Only used when no school
            // is chosen - see StudentObserver - so a child whose school is not in
            // the master list still appears on their district's board.
            'district_id' => ['nullable', 'integer', Rule::exists('districts', 'id')],
            'sub_district_id' => ['nullable', 'integer', Rule::exists('sub_districts', 'id')],
            'medium_preference' => ['nullable', Rule::enum(Medium::class)],
            'dob' => ['nullable', 'date', 'before:today'],
            'gender' => ['nullable', Rule::in(['male', 'female', 'other'])],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'school_name_other.prohibited_unless' => 'Either pick a school from the list or type a name, not both.',
        ];
    }
}
