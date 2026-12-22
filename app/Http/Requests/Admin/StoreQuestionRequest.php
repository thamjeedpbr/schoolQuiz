<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\ContentStatus;
use App\Enums\Difficulty;
use App\Enums\Medium;
use App\Enums\QuestionType;
use App\Http\Requests\BaseFormRequest;
use App\Models\ExamCategory;
use App\Models\Level;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Subject;
use App\Models\Topic;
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

    /**
     * The admin form always posts a fixed number of option, pair and blank rows so
     * the markup stays static; the empty ones are stripped here rather than being
     * validated as real answers.
     */
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $this->merge([
            'options' => $this->cleanOptions(),
            'payload' => $this->cleanPayload(),
        ]);
    }

    /** @return array<int, array<string, mixed>>|null */
    private function cleanOptions(): ?array
    {
        $options = $this->input('options');

        if (! is_array($options)) {
            return null;
        }

        $clean = array_values(array_filter(
            $options,
            static fn (mixed $o): bool => is_array($o) && trim((string) ($o['body'] ?? '')) !== '',
        ));

        return $clean === [] ? null : $clean;
    }

    /** @return array<string, mixed>|null */
    private function cleanPayload(): ?array
    {
        $payload = $this->input('payload');

        if (! is_array($payload)) {
            return null;
        }

        $clean = [];

        // A pair counts only when both sides are filled in.
        $pairs = array_values(array_filter(
            $payload['pairs'] ?? [],
            static fn (mixed $p): bool => is_array($p)
                && trim((string) ($p['left'] ?? '')) !== ''
                && trim((string) ($p['right'] ?? '')) !== '',
        ));

        if ($pairs !== []) {
            $clean['pairs'] = $pairs;
        }

        // "180, one hundred eighty" -> ["180", "one hundred eighty"]
        $blanks = [];

        foreach ($payload['blanks'] ?? [] as $blank) {
            $accepted = $blank['accepted'] ?? '';
            $accepted = is_array($accepted)
                ? $accepted
                : array_values(array_filter(
                    array_map('trim', explode(',', (string) $accepted)),
                    static fn (string $v): bool => $v !== '',
                ));

            if ($accepted !== []) {
                $blanks[] = [
                    'position' => (int) ($blank['position'] ?? count($blanks) + 1),
                    'accepted' => $accepted,
                    'case_sensitive' => (bool) ($blank['case_sensitive'] ?? false),
                ];
            }
        }

        if ($blanks !== []) {
            $clean['blanks'] = $blanks;
        }

        if (isset($payload['hint']) && trim((string) $payload['hint']) !== '') {
            $clean['hint'] = $payload['hint'];
        }

        return $clean === [] ? null : $clean;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Null means "any medium" - served to both, like a null class is
            // served to every class.
            'medium' => ['nullable', Rule::enum(Medium::class)],
            // Set only when this question is the other-language twin of an existing
            // one; the admin normally links them afterwards instead.
            'translation_group_id' => ['nullable', 'uuid'],
            'translation_of_id' => ['nullable', 'integer', 'exists:questions,id'],

            // Optional: a question with no class is served to every student.
            'grade_id' => ['nullable', 'integer', Rule::exists('grades', 'id')->where('is_active', true)],
            'subject_id' => ['required', 'integer', Rule::exists('subjects', 'id')->where('is_active', true)],
            'topic_id' => ['nullable', 'integer', 'exists:topics,id'],
            'exam_category_id' => ['nullable', 'integer', 'exists:exam_categories,id'],
            // Null means any level. A set level is an EXACT match in the feed -
            // see the column's migration for what that costs.
            'level_id' => ['nullable', 'integer', 'exists:levels,id'],

            'type' => ['required', Rule::enum(QuestionType::class)],
            'difficulty' => ['required', Rule::enum(Difficulty::class)],

            'body' => ['required', 'string', 'max:2000'],
            'explanation' => ['nullable', 'string', 'max:2000'],
            // Per question; the site-wide switch under Settings must be on too.
            'show_explanation' => ['nullable', 'boolean'],
            'payload' => ['nullable', 'array', new ValidQuestionPayload($this->questionType())],

            'points' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'status' => ['nullable', Rule::enum(ContentStatus::class)],
            'is_premium' => ['nullable', 'boolean'],
            // Whether this stands on its own in the feed. See the column's
            // migration: false marks a question that only makes sense inside its
            // group, and those are absent from the feed entirely.
            'is_general' => ['nullable', 'boolean'],

            /*
             * The set this question belongs to.
             *
             * Constrained to a group of the SAME medium, because a group and its
             * questions are written in one language and the server will not serve
             * a mismatch. Rejecting it here means an editor finds out while the
             * form is in front of them, rather than by wondering later why a
             * question they added never appears.
             */
            'question_group_id' => [
                'nullable',
                'integer',
                // An any-medium question fits a set in either language, so there
                // is nothing to constrain; one with a language must match.
                $this->questionMedium() === null
                    ? Rule::exists('question_groups', 'id')
                    : Rule::exists('question_groups', 'id')->where('medium', $this->questionMedium()),
            ],
            'year' => ['nullable', 'integer', 'min:1990', 'max:'.(date('Y') + 1)],
            'source' => ['nullable', 'string', 'max:150'],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['string', 'max:50'],

            // Shown with image-identification questions. Replaces any existing one.
            'image' => ['nullable', 'image', 'mimes:jpeg,png,webp', 'max:4096'],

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
        $validator->after(fn (Validator $validator) => $this->checkExamCategory($validator));

        $validator->after(function (Validator $validator): void {
            $type = $this->questionType();

            if ($type === null || ! $type->usesOptions()) {
                return;
            }

            /*
             * `input('options', [])` hands back the default only when the key is
             * MISSING - a key present and null returns null, which an update
             * carrying no options does. array_filter on that is a 500, so the
             * shape is checked rather than assumed.
             */
            $options = $this->input('options');

            if (! is_array($options) || $options === []) {
                return;   // absent, or already reported by the required rule
            }

            /** @var array<int, array<string, mixed>> $options */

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

    /**
     * The subject, topic, level and set must all be in the question's own exam
     * category - each category is its own world, and a USS question filed under
     * an LSS subject would be served to nobody who could find it.
     *
     * On an update, a field not sent keeps the question's current value, so
     * moving a question to another category without moving its subject is
     * refused too. Rows with no category are the default category's, the same
     * reading the feed uses (ExamCategory::holds()).
     */
    private function checkExamCategory(Validator $validator): void
    {
        $question = $this->route('question');
        $question = $question instanceof Question ? $question : null;

        // A set is not a column on the question - it arrives in the request or
        // not at all. The others fall back to what the question already has.
        $value = function (string $field) use ($question): ?int {
            $raw = $this->has($field) || $field === 'question_group_id'
                ? $this->input($field)
                : $question?->getAttribute($field);

            return $raw === null || $raw === '' ? null : (int) $raw;
        };

        $category = $value('exam_category_id');

        $related = [
            'subject_id' => Subject::class,
            'topic_id' => Topic::class,
            'level_id' => Level::class,
            'question_group_id' => QuestionGroup::class,
        ];

        foreach ($related as $field => $model) {
            $id = $value($field);

            // Absent, or already reported (say, by the exists rule).
            if ($id === null || $validator->errors()->has($field)) {
                continue;
            }

            $rowCategory = $model::query()->whereKey($id)->value('exam_category_id');

            if (! ExamCategory::holds($category, $rowCategory === null ? null : (int) $rowCategory)) {
                $validator->errors()->add($field, 'This belongs to a different exam category from the question.');
            }
        }
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'options.min' => 'A question needs at least :min options.',
            'options.max' => 'A question can have at most :max options.',
            'question_group_id.exists' => 'A question can only go in a set of the same medium.',
        ];
    }

    protected function questionType(): ?QuestionType
    {
        return QuestionType::tryFrom((string) $this->input('type'));
    }

    /**
     * The medium this question will end up in.
     *
     * On update the field may not have been sent at all, in which case the row's
     * existing medium is the one the group has to match.
     */
    protected function questionMedium(): ?string
    {
        $submitted = $this->input('medium');

        if (is_string($submitted) && $submitted !== '') {
            return $submitted;
        }

        $question = $this->route('question');

        return $question instanceof Question ? $question->medium?->value : null;
    }
}
