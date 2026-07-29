<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One answer choice. Four per question by default, but the count is not fixed -
 * `is_correct` sits on the option row, so several options may be correct.
 *
 * Only MCQ, true/false and image-identification use these; match pairs and
 * fill-in-the-blank answers live in questions.payload.
 */
final class QuestionOption extends BaseModel
{
    protected $fillable = ['question_id', 'body', 'is_correct', 'order'];

    protected function casts(): array
    {
        return [
            'is_correct' => 'boolean',
            'order' => 'integer',
        ];
    }

    /** @return BelongsTo<Question, $this> */
    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }
}
