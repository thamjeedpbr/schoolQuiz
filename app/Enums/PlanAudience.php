<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;
use App\Models\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * An announcement's audience by what the child's family pays.
 *
 * Read from the child's subscription in the exam category they are in NOW, the
 * same reading as Services\Reports\Enrolment: a trial is not paid, and a plan
 * cancelled but still running is.
 */
enum PlanAudience: string
{
    use HasEnumHelpers;

    case Paid = 'paid';
    case NotPaid = 'not_paid';
    case Trial = 'trial';
    case NoPlan = 'no_plan';

    public function label(): string
    {
        return match ($this) {
            self::Paid => 'Paid',
            self::NotPaid => 'Not paid (free trial or no plan)',
            self::Trial => 'On the free trial',
            self::NoPlan => 'No plan (trial or plan over)',
        };
    }

    /** @param  Builder<Student>  $students */
    public function narrow(Builder $students): void
    {
        $paid = [SubscriptionStatus::Active, SubscriptionStatus::Cancelled];
        $trial = [SubscriptionStatus::Trialing];

        match ($this) {
            self::Paid => $students->whereExists(self::running($paid)),
            self::NotPaid => $students->whereNotExists(self::running($paid)),
            self::Trial => $students->whereExists(self::running($trial)),
            self::NoPlan => $students->whereNotExists(self::running([...$paid, ...$trial])),
        };
    }

    /**
     * @param  list<SubscriptionStatus>  $statuses
     * @return \Closure(QueryBuilder): void
     */
    private static function running(array $statuses): \Closure
    {
        return function (QueryBuilder $q) use ($statuses): void {
            $q->selectRaw('1')
                ->from('subscriptions as push_sub')
                ->whereColumn('push_sub.student_id', 'students.id')
            // Null-safe: a child with no category has a subscription with none.
                ->whereRaw('push_sub.exam_category_id <=> students.exam_category_id')
                ->whereIn('push_sub.status', array_map(fn (SubscriptionStatus $s): string => $s->value, $statuses))
                ->where('push_sub.ends_at', '>', now());
        };
    }
}
