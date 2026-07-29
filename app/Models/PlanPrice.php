<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BillingPeriod;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One plan at one cadence.
 *
 * `amount` and `extra_student_amount` are PAISE. Rupees appear only where a
 * human reads them.
 *
 * @property int $amount
 * @property int $extra_student_amount
 * @property BillingPeriod $period
 */
final class PlanPrice extends BaseModel
{
    protected $fillable = [
        'plan_id', 'period', 'amount', 'extra_student_amount', 'currency', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'period' => BillingPeriod::class,
            'amount' => 'integer',
            'extra_student_amount' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** What one cycle costs with this many extra children, in paise. */
    public function totalFor(int $extraStudents = 0): int
    {
        return $this->amount + ($this->extra_student_amount * max(0, $extraStudents));
    }
}
