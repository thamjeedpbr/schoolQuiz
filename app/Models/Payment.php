<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One payment attempt, kept whether or not it succeeded.
 *
 * Append-only: nothing here is edited after the fact, so the ledger can be
 * reconciled against the gateway's own records line for line.
 *
 * @property PaymentStatus $status
 * @property int $amount
 */
final class Payment extends BaseModel
{
    protected $fillable = [
        'user_id', 'subscription_id', 'gateway',
        'gateway_order_id', 'gateway_payment_id',
        'amount', 'currency', 'status', 'plan_price_id', 'extra_students',
        'paid_at', 'payload',
    ];

    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'amount' => 'integer',
            'extra_students' => 'integer',
            'paid_at' => 'datetime',
            'payload' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /** @return BelongsTo<PlanPrice, $this> */
    public function price(): BelongsTo
    {
        return $this->belongsTo(PlanPrice::class, 'plan_price_id');
    }
}
