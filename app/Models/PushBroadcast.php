<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Medium;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One announcement an administrator sent from System -> Push notifications.
 *
 * Every targeted account gets it in the app's inbox; each of their Android and
 * browser devices also gets a push. The counters fill in as the queue works
 * through it.
 *
 * @property int $id
 * @property array<string, string> $title
 * @property array<string, string> $body
 * @property int|null $grade_id
 * @property Medium|null $medium
 * @property int|null $user_id
 * @property int|null $sent_by
 * @property string $status
 * @property int $accounts
 * @property int $devices
 * @property int $delivered
 * @property int $failed
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 */
final class PushBroadcast extends BaseModel
{
    public const QUEUED = 'queued';

    public const SENDING = 'sending';

    public const SENT = 'sent';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'title' => 'array',
            'body' => 'array',
            'medium' => Medium::class,
            'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Grade, $this> */
    public function grade(): BelongsTo
    {
        return $this->belongsTo(Grade::class);
    }

    /** @return BelongsTo<User, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /** "Everyone", "Class 4 · Malayalam", "parent@example.com". */
    public function audienceLabel(): string
    {
        if ($this->user_id !== null) {
            return $this->account->email ?? $this->account->phone ?? 'One account (removed)';
        }

        $parts = array_filter([
            $this->grade_id !== null ? 'Class '.($this->grade->number ?? '?') : null,
            $this->medium?->label(),
        ]);

        return $parts === [] ? 'Everyone' : implode(' · ', $parts);
    }
}
