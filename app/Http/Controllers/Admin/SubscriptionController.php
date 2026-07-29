<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\GrantSubscription;
use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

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
            ->whereHas('students')
            ->with(['subscription.plan'])
            ->withCount('students')
            ->when($request->filled('search'), function (Builder $q) use ($request): void {
                $term = $request->string('search')->value();

                $q->where(fn (Builder $inner) => $inner
                    ->where('name', 'like', "%{$term}%")
                    ->orWhere('email', 'like', "%{$term}%")
                    ->orWhere('phone', 'like', "%{$term}%"));
            })
            ->when($request->filled('status'), fn (Builder $q) => $q->whereHas(
                'subscription',
                fn (Builder $s) => $s->where('status', $request->string('status')),
            ))
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        return $this->view('subscriptions.index', [
            'accounts' => $accounts,
            'statuses' => $this->statusOptions(),
        ]);
    }

    /** One account: what they are on, their children, and the whole history. */
    public function show(User $user): View
    {
        $user->load([
            'students.grade',
            'subscription.plan',
            'subscription.events.performer',
        ]);

        return $this->view('subscriptions.show', [
            'account' => $user,
            'subscription' => $user->subscription,
            'plans' => Plan::query()->ordered()->get(),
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
            'status' => ['required', Rule::enum(SubscriptionStatus::class)],
            'extra_students' => ['required', 'integer', 'min:0', 'max:20'],
            'ends_at' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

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
