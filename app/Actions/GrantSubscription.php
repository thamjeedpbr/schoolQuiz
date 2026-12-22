<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\SubscriptionEventType;
use App\Enums\SubscriptionStatus;
use App\Http\Resources\PlanResource;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Student;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Giving a student access - by an administrator's hand, or by a payment
 * (ApplyPayment).
 *
 * Access belongs to the student, one row per exam category. The row changed is
 * the one for the plan's own category, or - for a plan sold to every category -
 * the category given (`exam_category_id`), else the one the student is in now.
 *
 *
 * Support needs this on day one, before any gateway exists and long after: a
 * family who paid by bank transfer, a refund, a goodwill extension, a school
 * given a term for free. Doing it by editing the database directly is how a
 * subscription ends up in a state nothing else understands.
 *
 * Every grant writes a history row naming the administrator and their reason.
 * That is the point of doing it here rather than in a form handler.
 */
final class GrantSubscription
{
    /**
     * @param  array{plan_id?: int|null, plan_price_id?: int|null, extra_students?: int, ends_at?: string|CarbonImmutable, status?: string, reason?: string|null, exam_category_id?: int|null}  $data
     */
    public function __invoke(Student $student, array $data, ?User $performedBy = null): Subscription
    {
        return DB::transaction(function () use ($student, $data, $performedBy): Subscription {
            // `array_key_exists`, not `isset`: the form always sends `plan_id`,
            // and sends it empty for "No plan" - which arrives here as null.
            // Under `isset` that null read as "not given" and the old plan was
            // kept, so choosing "No plan" and saving appeared to do nothing.
            // Absent from `$data` altogether still means "leave it alone".
            $chosen = array_key_exists('plan_id', $data) ? Plan::query()->find($data['plan_id']) : null;

            $categoryId = $chosen->exam_category_id
                ?? (array_key_exists('exam_category_id', $data) ? $data['exam_category_id'] : $student->exam_category_id);

            $subscription = Subscription::query()
                ->where('student_id', $student->id)
                ->where(fn ($q) => $categoryId === null
                    ? $q->whereNull('exam_category_id')
                    : $q->where('exam_category_id', $categoryId))
                ->lockForUpdate()
                ->latest('id')
                ->first()
                ?? new Subscription([
                    'user_id' => $student->user_id,
                    'student_id' => $student->id,
                    'exam_category_id' => $categoryId,
                ]);

            $before = $this->snapshot($subscription);

            $plan = array_key_exists('plan_id', $data) ? $chosen : $subscription->plan;

            // What they are paying, and on what cycle. Without it a granted
            // subscription says nothing about the money behind it, and a renewal
            // later has nothing to rebuild the amount from.
            $price = array_key_exists('plan_price_id', $data)
                ? PlanPrice::query()->find($data['plan_price_id'])
                : $subscription->price;

            // A price belonging to another plan would record a lie. Dropped
            // rather than refused, because the plan is what was actually chosen.
            //
            // No plan drops it too: every price belongs to one, so a price left
            // behind on a plan-less subscription names an amount for something
            // the account is no longer on.
            if ($price !== null && ($plan === null || $price->plan_id !== $plan->id)) {
                $price = null;
            }

            $endsAt = isset($data['ends_at'])
                ? CarbonImmutable::parse($data['ends_at'])->endOfDay()
                : ($subscription->ends_at ?? CarbonImmutable::now());

            $subscription->fill([
                'user_id' => $student->user_id,
                'student_id' => $student->id,
                'exam_category_id' => $categoryId,
                'plan_id' => $plan?->id,
                'plan_price_id' => $price?->id,
                'status' => $data['status'] ?? SubscriptionStatus::Active->value,
                // One plan, one student.
                'included_students' => 1,
                'extra_students' => (int) ($data['extra_students'] ?? $subscription->extra_students ?? 0),
                'starts_at' => $subscription->starts_at ?? CarbonImmutable::now(),
                'ends_at' => $endsAt,
                'trial_ends_at' => $subscription->trial_ends_at,
            ]);

            $subscription->save();

            $student->forgetSubscription();

            $this->record($subscription, $before, $data['reason'] ?? null, $performedBy);

            return $subscription->refresh();
        });
    }

    /**
     * Files the change, choosing the narrowest type that describes it - a
     * history that says "granted" for everything is a log, not a history.
     *
     * @param  array<string, mixed>  $before
     */
    private function record(
        Subscription $subscription,
        array $before,
        ?string $reason,
        ?User $performedBy,
    ): void {
        $after = $this->snapshot($subscription);
        $changed = array_keys(array_diff_assoc($after, $before));

        $type = match (true) {
            $before === [] => SubscriptionEventType::Granted,
            $changed === ['extra_students'] => SubscriptionEventType::SlotsChanged,
            $changed === ['ends_at'] => SubscriptionEventType::Extended,
            $changed === ['plan_id'], $changed === ['plan_price_id'],
            $changed === ['plan_id', 'plan_price_id'] => SubscriptionEventType::PlanChanged,
            default => SubscriptionEventType::Granted,
        };

        SubscriptionEvent::query()->create([
            'subscription_id' => $subscription->id,
            'user_id' => $subscription->user_id,
            'type' => $type,
            'summary' => $this->summarise($subscription, $type),
            'performed_by' => $performedBy?->id,
            'performed_by_name' => $performedBy?->name,
            'reason' => $reason,
            'changes' => ['before' => $before, 'after' => $after],
        ]);
    }

    private function summarise(Subscription $subscription, SubscriptionEventType $type): string
    {
        $plan = $subscription->plan?->translate('name') ?? 'no plan';
        $price = $this->priceLabel($subscription);
        $student = $subscription->student()->first()->name ?? 'student';
        $category = $subscription->examCategory()->first()?->code;
        $who = $category === null ? $student : "{$student} ({$category})";

        return match ($type) {
            SubscriptionEventType::SlotsChanged => "{$who}: extra child slots changed.",
            SubscriptionEventType::Extended => "{$who}: extended to ".$subscription->ends_at->toFormattedDateString().'.',
            SubscriptionEventType::PlanChanged => "{$who}: moved to {$plan}{$price}.",
            default => "{$who}: set to {$plan}{$price}, until "
                .$subscription->ends_at->toFormattedDateString().'.',
        };
    }

    /** " at ₹1,699 yearly", or nothing when no price was recorded. */
    private function priceLabel(Subscription $subscription): string
    {
        $price = $subscription->price;

        if ($price === null) {
            return '';
        }

        return ' at '.PlanResource::rupees($price->amount).' '.strtolower($price->period->label());
    }

    /** @return array<string, mixed> */
    private function snapshot(Subscription $subscription): array
    {
        if (! $subscription->exists) {
            return [];
        }

        return [
            'plan_id' => $subscription->plan_id,
            'plan_price_id' => $subscription->plan_price_id,
            'status' => $subscription->status->value,
            'included_students' => $subscription->included_students,
            'extra_students' => $subscription->extra_students,
            'ends_at' => $subscription->ends_at->toDateString(),
        ];
    }
}
