<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-topic accuracy - what weak/strong topic analysis is built from.
 *
 * @property int $answered
 * @property int $correct
 * @property int $wrong
 * @property float|string $accuracy
 * @property \Carbon\CarbonImmutable|null $last_activity_at
 */
final class UserTopicProgress extends BaseModel
{
    protected $table = 'student_topic_progress';

    protected $fillable = [
        'student_id', 'topic_id', 'answered', 'correct', 'wrong', 'accuracy', 'last_activity_at',
    ];

    protected $attributes = [
        'answered' => 0,
        'correct' => 0,
        'wrong' => 0,
    ];

    protected function casts(): array
    {
        return [
            'answered' => 'integer',
            'correct' => 'integer',
            'wrong' => 'integer',
            'accuracy' => 'decimal:2',
            'last_activity_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<Topic, $this> */
    public function topic(): BelongsTo
    {
        return $this->belongsTo(Topic::class);
    }
}
