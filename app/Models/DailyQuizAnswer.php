<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * That a student answered one question of one day's quiz, and how it went.
 *
 * Unique per quiz, student and question: this row existing IS "already
 * answered today". The full record of the answer is the linked
 * question_responses row, like every other answer.
 *
 * @property int $daily_quiz_id
 * @property int $student_id
 * @property int $question_id
 * @property int|null $question_response_id
 * @property bool $is_correct
 * @property int $points_awarded
 * @property CarbonImmutable $answered_at
 */
final class DailyQuizAnswer extends BaseModel
{
    protected $fillable = [
        'daily_quiz_id', 'student_id', 'question_id', 'question_response_id',
        'is_correct', 'points_awarded', 'answered_at',
    ];

    protected function casts(): array
    {
        return [
            'is_correct' => 'boolean',
            'points_awarded' => 'integer',
            'answered_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<DailyQuiz, $this> */
    public function dailyQuiz(): BelongsTo
    {
        return $this->belongsTo(DailyQuiz::class);
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<QuestionResponse, $this> */
    public function response(): BelongsTo
    {
        return $this->belongsTo(QuestionResponse::class, 'question_response_id');
    }
}
