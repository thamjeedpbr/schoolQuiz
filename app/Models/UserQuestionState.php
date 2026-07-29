<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\QuestionStateStatus;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One student's relationship with one question - the repeat rule in a row.
 *
 * `correct` is terminal: retired_at is set and the question is excluded from that
 * student's feed forever. `wrong` schedules next_review_at so it comes back.
 *
 * @property QuestionStateStatus $status
 * @property \Carbon\CarbonImmutable|null $served_at
 * @property \Carbon\CarbonImmutable|null $first_answered_at
 * @property \Carbon\CarbonImmutable|null $last_answered_at
 * @property \Carbon\CarbonImmutable|null $next_review_at
 * @property \Carbon\CarbonImmutable|null $retired_at
 * @property int $attempts
 * @property int $wrong_attempts
 */
final class UserQuestionState extends BaseModel
{
    protected $table = 'student_question_states';

    protected $fillable = [
        'student_id', 'question_id', 'status', 'attempts', 'wrong_attempts',
        'served_at', 'first_answered_at', 'last_answered_at', 'next_review_at', 'retired_at',
    ];

    protected $attributes = [
        'status' => 'served',
        'attempts' => 0,
        'wrong_attempts' => 0,
    ];

    protected function casts(): array
    {
        return [
            'status' => QuestionStateStatus::class,
            'attempts' => 'integer',
            'wrong_attempts' => 'integer',
            'served_at' => 'datetime',
            'first_answered_at' => 'datetime',
            'last_answered_at' => 'datetime',
            'next_review_at' => 'datetime',
            'retired_at' => 'datetime',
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

    public function isRetired(): bool
    {
        return $this->retired_at !== null;
    }
}
