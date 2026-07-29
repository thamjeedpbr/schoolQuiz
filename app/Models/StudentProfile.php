<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cached counters for a student. Everything here is derivable from
 * question_responses and xp_transactions - this row exists so the profile screen is
 * a single read.
 */
final class StudentProfile extends BaseModel
{
    protected $fillable = [
        'user_id', 'points_total', 'xp_total', 'level', 'stars', 'coins',
        'streak_current', 'streak_best', 'last_activity_date',
        'total_answered', 'total_correct', 'total_wrong', 'accuracy',
        'total_time_ms', 'last_daily_reward_at',
    ];

    protected function casts(): array
    {
        return [
            'points_total' => 'integer',
            'xp_total' => 'integer',
            'level' => 'integer',
            'stars' => 'integer',
            'coins' => 'integer',
            'streak_current' => 'integer',
            'streak_best' => 'integer',
            'last_activity_date' => 'date',
            'total_answered' => 'integer',
            'total_correct' => 'integer',
            'total_wrong' => 'integer',
            'accuracy' => 'decimal:2',
            'total_time_ms' => 'integer',
            'last_daily_reward_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
