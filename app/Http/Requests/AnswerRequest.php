<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Rules\ValidAnswerFormat;
use App\Models\Question;
use Illuminate\Validation\Rule;

final class AnswerRequest extends BaseFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'question_id' => ['required', 'integer', Rule::exists('questions', 'id')],
            'answer' => ['required', 'array', new ValidAnswerFormat($this->question())],
            // Recorded for analytics; the server clamps it to the real serve window,
            // so it can never buy a speed bonus it did not earn.
            'time_taken_ms' => ['nullable', 'integer', 'min:0', 'max:3600000'],
        ];
    }

    public function question(): ?Question
    {
        $id = $this->input('question_id');

        return is_numeric($id) ? Question::query()->find((int) $id) : null;
    }
}
