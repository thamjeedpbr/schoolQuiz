<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\QuestionType;

/**
 * Same rules as creating, except every field is optional. Options, when sent,
 * replace the whole set - a partial option list would leave an ambiguous answer key.
 */
final class UpdateQuestionRequest extends StoreQuestionRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = parent::rules();

        foreach (['medium', 'grade_id', 'subject_id', 'type', 'difficulty', 'body'] as $field) {
            $rules[$field] = array_map(
                static fn (mixed $rule): mixed => $rule === 'required' ? 'sometimes' : $rule,
                $rules[$field],
            );
        }

        // Options are optional on update, but a sent list must still be complete.
        $rules['options'] = ['sometimes', 'nullable', 'array', 'min:2', 'max:6'];

        return $rules;
    }

    protected function questionType(): ?QuestionType
    {
        return QuestionType::tryFrom((string) $this->input('type'))
            ?? $this->route('question')?->type;
    }
}
