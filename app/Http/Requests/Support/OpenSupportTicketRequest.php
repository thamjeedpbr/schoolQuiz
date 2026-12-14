<?php

declare(strict_types=1);

namespace App\Http\Requests\Support;

use App\Enums\SupportCategory;
use App\Models\Question;
use Illuminate\Validation\Rule;

/**
 * A new help desk conversation. `question_id` points at the question the child
 * was looking at; the server fills in its subject and level from the question.
 */
final class OpenSupportTicketRequest extends SupportMessageRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'category' => ['required', Rule::enum(SupportCategory::class)],
            'question_id' => ['nullable', 'integer', Rule::exists('questions', 'id')],
            'subject_id' => ['nullable', 'integer', Rule::exists('subjects', 'id')],
        ];
    }

    public function category(): SupportCategory
    {
        return SupportCategory::from((string) $this->input('category'));
    }

    public function question(): ?Question
    {
        return $this->filled('question_id')
            ? Question::query()->find($this->integer('question_id'))
            : null;
    }
}
