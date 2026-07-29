<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\ContentStatus;
use App\Enums\Difficulty;
use App\Enums\Medium;
use App\Enums\QuestionType;
use App\Http\Requests\BaseFormRequest;
use App\Rules\ValidQuestionPayload;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Creating one question, in one medium, with its options.
 *
 * Option count is not fixed: four is the norm, two to six is allowed, and the
 * answer key is `is_correct` on each option rather than a separate column, so
 * multiple-correct questions work without a schema change.
 */
class StoreQuestionRequest extends BaseFormRequest
{
    private const MIN_OPTIONS = 2;

    private const MAX_OPTIONS = 6;

    /** @var list<string> */
    protected array $sanitizeText = ['body', 'explanation', 'source'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'medium' => ['required', Rule::enum(Medium::class)],
            // Set only when this question is the other-language twin of an existing
            // one; the admin normally links them afterwards instead.
            'translation_group_id' => ['nullable', 'uuid'],
            'translation_of_id' => ['nullable', 'integer', 'exists:questions,id'],

            'grade_id' => ['required', 'integer', Rule::exists('grades', 'id')->where('is_active', true)],
            'subject_id' => ['required', 'integer', Rule::exists('subjects', 'id')->where('is_active', true)],
            'topic_id' => ['nullable', 'integer', 'exists:topics,id'],
            'exam_category_id' => ['nullable', 'integer', 'exists:exam_categories,id'],

            'type' => ['required', Rule::enum(QuestionType::class)],
            'difficulty' => ['required', Rule::enum(Difficulty::class)],

            'body' => ['required', 'string', 'max:2000'],
            'explanation' => ['nullable', 'string', 'max:2000'],
            'payload' => ['nullable', 'array', new ValidQuestionPayload($this->questionType())],

            'points' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'status' => ['nullable', Rule::enum(ContentStatus::class)],
            'is_premium' => ['nullable', 'boolean'],
            'year' => ['nullable', 'integer', 'min:1990', 'max:'.(date('Y') + 1)],
            'source' => ['nullable', 'string', 'max:150'],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['string', 'max:50'],

            'options' => [
                // Required for choice-based types; absent for match and fill-blank,
                // whose answers live in the payload instead.
                Rule::requiredIf(fn (): bool => $this->questionType()?->usesOptions() ?? false),
                'nullable',
                'array',
                'min:'.self::MIN_OPTIONS,
                'max:'.self::MAX_OPTIONS,
            ],
            'options.*.body' => ['required', 'string', 'max:500'],
            'options.*.is_correct' => ['required', 'boolean'],
            'options.*.order' => ['nullable', 'integer', 'min:0'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $type = $this->questionType();

            if ($type === null || ! $type->usesOptions()) {
                return;
            }

            /** @var array<int, array<string, mixed>> $options */
            $options = $this->input('options', []);

            if ($options === []) {
                return;   // already reported by the required rule
            }

            $correct = array_filter($options, static fn (array $o): bool => (bool) ($o['is_correct'] ?? false));

            if ($correct === []) {
                $validator->errors()->add('options', 'Mark at least one option as the correct answer.');
            }

            // True/false is exactly two choices - anything else is a data entry slip.
            if ($type === QuestionType::TrueFalse && count($options) !== 2) {
                $validator->errors()->add('options', 'A true/false question must have exactly two options.');
            }

            if ($type === QuestionType::TrueFalse && count($correct) !== 1) {
                $validator->errors()->add('options', 'A true/false question must have exactly one correct option.');
            }
        });
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'options.min' => 'A question needs at least :min options.',
            'options.max' => 'A question can have at most :max options.',
        ];
    }

    protected function questionType(): ?QuestionType
    {
        return QuestionType::tryFrom((string) $this->input('type'));
    }
}
