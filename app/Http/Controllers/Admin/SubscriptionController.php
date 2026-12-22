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
 * Not plain CRUD: a subscription is never created from nothing here. It belongs
 * to an account, an account already has one, and the useful operations are
 * "give this family the paid plan", "add a slot" and "extend them a month" -
 * each of which is a grant with a reason, recorded in the history.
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
            ->with(['subscription.plan', 'subscription.price'])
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
                    $q->whereDoesntHave('subscription');

                    return;
                }

                // Filtered by what is true now, as the list shows it: a trial
                // whose end date has passed is expired even before the nightly
                // sweep rewrites its status.
                $q->whereHas('subscription', fn (Builder $s) => $status === SubscriptionStatus::Expired->value
                    ? $s->where(fn (Builder $e) => $e->where('status', $status)->orWhere('ends_at', '<', now()))
                    : $s->where('status', $status)->when(
                        SubscriptionStatus::from($status)->grantsAccess(),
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

    /** One account: what they are on, their children, and the whole history. */
    public function show(User $user): View
    {
        $user->load([
            'students.grade',
            'subscription.plan',
            'subscription.price',
            'subscription.events',
        ]);

        return $this->view('subscriptions.show', [
            'account' => $user,
            'subscription' => $user->subscription,
            'plans' => Plan::query()->ordered()->get(),
            'prices' => PlanPrice::query()->with('plan')->where('is_active', true)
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

        $grant($user, $validated, $request->user());

        return $this->done(
            'admin.subscriptions.show',
            'Subscription updated.',
            ['user' => $user->id],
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
