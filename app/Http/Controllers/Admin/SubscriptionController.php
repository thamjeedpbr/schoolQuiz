<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\GrantSubscription;
use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\User;
use App\Support\AppSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Who is on what, and the one screen where an administrator can change it.
 *
 * Listed by account (the family that pays), managed per child: each student
 * holds their own subscription in their exam category, so an LSS child and a
 * USS child on one account are granted and extended separately. Every change is
 * a grant with a reason, recorded in that child's history.
 */
final class SubscriptionController extends AdminController
{
    public function index(Request $request): View
    {
        $accounts = User::query()
            // Every family account, including one that has not added a child
            // yet - an account with no subscription is exactly the one somebody
            // needs to find in order to give it one.
            ->role('student')
            ->with([
                'students' => fn ($s) => $s->orderByDesc('is_default')->orderBy('id'),
                'students.examCategory',
                'students.subscriptions.plan',
                'students.subscriptions.price',
            ])
            ->withCount('students')
            ->when($request->filled('search'), function (Builder $q) use ($request): void {
                $term = $request->string('search')->value();

                $q->where(fn (Builder $inner) => $inner
                    ->where('name', 'like', "%{$term}%")
                    ->orWhere('email', 'like', "%{$term}%")
                    ->orWhere('phone', 'like', "%{$term}%"));
            })
            ->when($request->filled('status'), function (Builder $q) use ($request): void {
                $status = $request->string('status')->value();

                // "None" is a real answer worth filtering for, not a missing one.
                if ($status === 'none') {
                    $q->whereDoesntHave('subscriptions');

                    return;
                }

                // Filtered by what is true now, as the list shows it: a trial
                // whose end date has passed is expired even before the nightly
                // sweep rewrites its status.
                $chosen = SubscriptionStatus::tryFrom($status);

                if ($chosen === null) {
                    return;
                }

                $q->whereHas('subscriptions', fn (Builder $s) => $status === SubscriptionStatus::Expired->value
                    ? $s->where(fn (Builder $e) => $e->where('status', $status)->orWhere('ends_at', '<', now()))
                    : $s->where('status', $status)->when(
                        $chosen->grantsAccess(),
                        fn (Builder $live) => $live->where('ends_at', '>=', now()),
                    ));
            })
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        return $this->view('subscriptions.index', [
            'accounts' => $accounts,
            'statuses' => ['none' => 'No subscription'] + $this->statusOptions(),
        ]);
    }

    /**
     * One account: each child, the plan each is on, and the chosen child's
     * history. `?student=` picks the child; the default child otherwise.
     */
    public function show(Request $request, User $user): View
    {
        $user->load([
            'students' => fn ($s) => $s->orderByDesc('is_default')->orderBy('id'),
            'students.grade',
            'students.examCategory',
            'students.subscriptions.plan',
            'students.subscriptions.price',
            'students.subscriptions.examCategory',
        ]);

        $student = $user->students->firstWhere('id', (int) $request->query('student'))
            ?? $user->students->first();

        $subscription = $student?->currentSubscription();
        $subscription?->load('events');

        $categoryId = $student?->exam_category_id;

        // Only plans this child can be on: their category's own and the general
        // ones. A USS plan granted to an LSS child would be a row nobody reads.
        $plans = Plan::query()
            ->where(fn (Builder $q) => $q->whereNull('exam_category_id')
                ->when($categoryId !== null, fn (Builder $c) => $c->orWhere('exam_category_id', $categoryId)))
            ->with('examCategory')
            ->ordered()
            ->get();

        return $this->view('subscriptions.show', [
            'account' => $user,
            'student' => $student,
            'subscription' => $subscription,
            'plans' => $plans,
            'prices' => PlanPrice::query()->with('plan')->where('is_active', true)
                ->whereIn('plan_id', $plans->pluck('id'))
                ->orderBy('plan_id')->orderBy('amount')->get(),
            'statuses' => $this->statusOptions(),
        ]);
    }

    /**
     * Grant, extend or re-slot by hand.
     *
     * A reason is required. An audit row that says what changed but not why is
     * only half an answer when somebody asks in six months.
     */
    public function update(Request $request, User $user, GrantSubscription $grant): RedirectResponse
    {
        $validated = $request->validate([
            // Which child - checked against this account below.
            'student_id' => ['required', 'integer'],
            'plan_id' => ['nullable', 'integer', 'exists:plans,id'],
            // What they pay and on what cycle. Optional: a goodwill grant or a
            // school given a term has no price behind it.
            'plan_price_id' => ['nullable', 'integer', 'exists:plan_prices,id'],
            'status' => ['required', Rule::enum(SubscriptionStatus::class)],
            // Hidden while extra children are off under System -> Settings;
            // GrantSubscription then keeps whatever the subscription has.
            'extra_students' => AppSettings::extraStudentsEnabled()
                ? ['required', 'integer', 'min:0', 'max:20']
                : ['exclude'],
            'ends_at' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        // "Expired" with a future end date grants nothing, which is never what
        // somebody extending a family means. Refused rather than guessed at.
        if ($validated['status'] === SubscriptionStatus::Expired->value
            && CarbonImmutable::parse($validated['ends_at'])->endOfDay()->isFuture()) {
            throw ValidationException::withMessages([
                'status' => 'An expired subscription gives no access. Choose Active (or Free trial) to extend it.',
            ]);
        }

        $student = $user->students()->whereKey($validated['student_id'])->firstOrFail();

        if (isset($validated['plan_id'])
            && ! Plan::query()->findOrFail($validated['plan_id'])->isFor($student->exam_category_id)) {
            throw ValidationException::withMessages([
                'plan_id' => "That plan is for another exam category than {$student->name}'s.",
            ]);
        }

        unset($validated['student_id']);

        $grant($student, $validated, $request->user());

        return $this->done(
            'admin.subscriptions.show',
            "{$student->name}'s subscription updated.",
            ['user' => $user->id, 'student' => $student->id],
        );
    }

    /** @return array<string, string> */
    private function statusOptions(): array
    {
        return collect(SubscriptionStatus::cases())
            ->mapWithKeys(fn (SubscriptionStatus $s): array => [$s->value => $s->label()])
            ->all();
    }
}
