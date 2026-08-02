<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\Difficulty;
use App\Enums\Medium;
use App\Enums\QuestionType;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/**
 * One "Generate" click.
 *
 * `image_identify` is refused outright: the AI cannot attach the picture, and
 * half a question is worse than none - those are written by hand.
 */
class GenerateQuestionsRequest extends BaseFormRequest
{
    /** @var list<string> */
    protected array $sanitizeText = ['source', 'instructions'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'ai_model_id' => ['required', 'integer', Rule::exists('ai_models', 'id')->where('is_active', true)],
            'count' => ['required', 'integer', 'min:1', 'max:'.(int) config('quiz.ai.max_count')],
            'type' => ['required', Rule::enum(QuestionType::class)->except(QuestionType::ImageIdentify)],
            'difficulty' => ['required', Rule::enum(Difficulty::class)],
            'mediums' => ['required', 'array', 'min:1'],
            'mediums.*' => [Rule::enum(Medium::class)],
            'grade_id' => ['nullable', 'integer', 'exists:grades,id'],
            'subject_id' => ['required', 'integer', 'exists:subjects,id'],
            'topic_id' => ['nullable', 'integer', 'exists:topics,id'],
            'exam_category_id' => ['nullable', 'integer', 'exists:exam_categories,id'],
            'year' => ['nullable', 'integer', 'min:1990', 'max:'.(now()->year + 1)],
            'source' => ['nullable', 'string', 'max:150'],
            'instructions' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
