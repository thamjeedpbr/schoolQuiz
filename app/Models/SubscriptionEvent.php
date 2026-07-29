<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SubscriptionEventType;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a subscription's history. Never edited after it is written.
 *
 * @property SubscriptionEventType $type
 * @property array<string, mixed>|null $changes
 */
final class SubscriptionEvent extends BaseModel
{
    protected $fillable = [
        'subscription_id', 'user_id', 'type', 'summary',
        'performed_by', 'performed_by_name', 'reason', 'changes',
    ];

    protected function casts(): array
    {
        return [
            'type' => SubscriptionEventType::class,
            'changes' => 'array',
        ];
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /** The administrator who did it, or null when the system did. */
    /** @return BelongsTo<User, $this> */
    public function performer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }

    /**
     * Reads the stored name, not the relation: the administrator may be gone,
     * and "who did this" must survive them.
     */
    public function actorName(): string
    {
        return $this->performed_by_name ?? 'System';
    }
}
