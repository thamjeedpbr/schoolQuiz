<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\SubscriptionEventType;
use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\Student;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Puts a student on the free trial for the exam category they are in.
 *
 * Once per student per category: a new child gets one, and a child whose class
 * moves them into a new category (LSS to USS) gets one for that category too -
 * the plans are sold per category, so a family deciding whether USS is worth
 * paying for deserves the same week to find out. Moving back into a category
 * they already had keeps the row they had there, paid or lapsed.
 *
 * The trial is an ordinary subscription row rather than a flag, so everything
 * downstream - the daily allowance, features, premium access - asks one object
 * one question instead of branching on whether a family has ever paid.
 *
 * Idempotent: a student who already has a row for the category keeps it.
 * Registration is retried more often than anyone expects.
 */
final class StartTrial
{
    /**
     * Given an account, every child on it that has no row for its current
     * category gets one; the default child's subscription is returned.
     */
    public function __invoke(User|Student $who): ?Subscription
    {
        if ($who instanceof Student) {
            return $this->forStudent($who);
        }

        $default = null;

        foreach ($who->students()->orderByDesc('is_default')->orderBy('id')->get() as $student) {
            $subscription = $this->forStudent($student);
            $default ??= $subscription;
        }

        return $default;
    }

    public function forStudent(Student $student): Subscription
    {
        return DB::transaction(function () use ($student): Subscription {
            $categoryId = $student->exam_category_id;

            // Locked so two simultaneous saves of one student (registration
            // retried, a class change racing an admin edit) cannot both find
            // nothing and both start a trial.
            Student::query()->lockForUpdate()->find($student->id);

            $existing = Subscription::query()
                ->where('student_id', $student->id)
                ->where(fn ($q) => $categoryId === null
                    ? $q->whereNull('exam_category_id')
                    : $q->where('exam_category_id', $categoryId))
                ->latest('id')
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $plan = Plan::default($categoryId);
            $now = CarbonImmutable::now();

            // Config is the fallback, not the source: the plan row decides, so
            // the trial length can be changed by an admin without a deploy.
            $days = Plan::trialLength($categoryId);
            $endsAt = $now->addDays($days);

            $subscription = Subscription::query()->create([
                'user_id' => $student->user_id,
                'student_id' => $student->id,
                'exam_category_id' => $categoryId,
                'plan_id' => $plan?->id,
                'plan_price_id' => null,
                'status' => SubscriptionStatus::Trialing,
                // One plan, one student.
                'included_students' => 1,
                'extra_students' => 0,
                'starts_at' => $now,
                'ends_at' => $endsAt,
                'trial_ends_at' => $endsAt,
                // Nothing to renew - there is no price and no payment method.
                'auto_renew' => false,
            ]);

            $category = $student->examCategory()->first()?->code;

            SubscriptionEvent::query()->create([
                'subscription_id' => $subscription->id,
                'user_id' => $student->user_id,
                'type' => SubscriptionEventType::TrialStarted,
                'summary' => "Free trial started for {$student->name}"
                    .($category !== null ? " ({$category})" : '')
                    .", {$days} days.",
                // Null performer: the system did this, not a person.
                'performed_by' => null,
                'performed_by_name' => null,
            ]);

            $student->forgetSubscription();

            return $subscription;
        });
    }
}
