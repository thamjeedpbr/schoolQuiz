<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One payment attempt, kept whether or not it succeeded.
 *
 * Append-only: nothing here is edited after the fact, so the ledger can be
 * reconciled against the gateway's own records line for line.
 *
 * @property PaymentStatus $status
 * @property int $amount
 * @property int $extra_students
 * @property string $gateway_order_id
 * @property string|null $gateway_payment_id
 * @property string $currency
 * @property CarbonImmutable|null $paid_at
 * @property array<string, mixed>|null $payload
 */
final class Payment extends BaseModel
{
    protected $fillable = [
        'user_id', 'student_id', 'exam_category_id', 'subscription_id', 'gateway',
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

    /** The child this payment buys access for. */
    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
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
