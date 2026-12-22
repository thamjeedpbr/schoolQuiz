<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AnswerSource;
use App\Enums\Difficulty;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The permanent record of one answer: which question, exactly what the student
 * submitted, whether it was right, how long it took and what it scored.
 *
 * Append-only. Nothing edits or deletes these rows - every leaderboard, report and
 * mastery figure in the system is ultimately derived from them, so they are the
 * audit trail as well as the data source.
 *
 * @property array<string, mixed> $answer
 * @property Difficulty $difficulty
 * @property \Carbon\CarbonImmutable $answered_at
 * @property bool $is_correct
 * @property int $points_awarded
 * @property int $time_taken_ms
 * @property int $attempt_number
 */
final class QuestionResponse extends BaseModel
{
    protected $fillable = [
        'student_id', 'question_id', 'grade_id', 'subject_id', 'topic_id', 'difficulty',
        'answer', 'is_correct', 'points_awarded', 'time_taken_ms',
        'is_first_attempt', 'attempt_number', 'is_scored', 'source',
        'student_grade_id', 'exam_category_id', 'school_id',
        'sub_district_id', 'district_id', 'state_id',
        'answered_at',
    ];

    protected function casts(): array
    {
        return [
            'difficulty' => Difficulty::class,
            'answer' => 'array',
            'is_correct' => 'boolean',
            'is_first_attempt' => 'boolean',
            'attempt_number' => 'integer',
            'is_scored' => 'boolean',
            'source' => AnswerSource::class,
            'points_awarded' => 'integer',
            'time_taken_ms' => 'integer',
            'answered_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<Question, $this> */
    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }
}
