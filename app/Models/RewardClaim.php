<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Proof a reward was granted. The unique index on
 * (user_id, reward_id, claimed_for_date) is what makes claiming idempotent - a
 * double-tapped button collides rather than double-awarding.
 *
 * @property array<string, mixed> $payload
 */
final class RewardClaim extends BaseModel
{
    protected $fillable = ['student_id', 'reward_id', 'claimed_for_date', 'payload'];

    protected function casts(): array
    {
        return [
            'claimed_for_date' => 'date',
            'payload' => 'array',
        ];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<Reward, $this> */
    public function reward(): BelongsTo
    {
        return $this->belongsTo(Reward::class);
    }
}
