<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Difficulty;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A student's standing in one subject. current_difficulty is what the feed serves
 * from; band_answered / band_correct are the rolling window that decides promotion.
 *
 * @property Difficulty $current_difficulty
 * @property int $answered
 * @property int $correct
 * @property int $wrong
 * @property int $streak_correct
 * @property int $band_answered
 * @property int $band_correct
 * @property float|string $accuracy
 * @property float|string $mastery
 * @property \Carbon\CarbonImmutable|null $last_activity_at
 */
final class UserSubjectProgress extends BaseModel
{
    protected $table = 'student_subject_progress';

    protected $fillable = [
        'student_id', 'subject_id', 'current_difficulty',
        'answered', 'correct', 'wrong', 'accuracy', 'mastery',
        'streak_correct', 'band_answered', 'band_correct', 'last_activity_at',
    ];

    protected $attributes = [
        'current_difficulty' => 'easy',
        'answered' => 0,
        'correct' => 0,
        'wrong' => 0,
        'streak_correct' => 0,
        'band_answered' => 0,
        'band_correct' => 0,
    ];

    protected function casts(): array
    {
        return [
            'current_difficulty' => Difficulty::class,
            'answered' => 'integer',
            'correct' => 'integer',
            'wrong' => 'integer',
            'accuracy' => 'decimal:2',
            'mastery' => 'decimal:2',
            'streak_correct' => 'integer',
            'band_answered' => 'integer',
            'band_correct' => 'integer',
            'last_activity_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }
}
