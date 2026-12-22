@extends('admin.layout')

@section('title', $account->name)
@section('heading', $account->name)
@section('subheading', $account->email ?? $account->phone)

@section('actions')
    <a href="{{ route('admin.subscriptions.index') }}" class="text-sm text-slate-600 hover:underline">
        &larr; All subscriptions
    </a>
@endsection

@section('content')
    {{-- Each child has their own plan: pick whose to manage. --}}
    @if ($account->students->count() > 1)
        <nav class="mb-4 flex flex-wrap gap-2">
            @foreach ($account->students as $child)
                <a href="{{ route('admin.subscriptions.show', ['user' => $account, 'student' => $child->id]) }}"
                   @class([
                       'rounded-full border px-3 py-1 text-sm',
                       'border-slate-900 bg-slate-900 text-white' => $child->id === $student?->id,
                       'border-slate-300 bg-white text-slate-700 hover:bg-slate-50' => $child->id !== $student?->id,
                   ])>
                    {{ $child->name }} · {{ $child->examCategory?->code ?? 'No category' }}
                </a>
            @endforeach
        </nav>
    @endif

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="lg:col-span-2 space-y-6">
            @if ($student === null)
                <div class="rounded-lg border border-slate-200 bg-white p-5 text-sm text-slate-500">
                    This account has no children yet. A child gets a free trial the moment they are added.
                </div>
            @else
            {{-- Granting by hand. Support needs this before any gateway exists. --}}
            <div class="rounded-lg border border-slate-200 bg-white p-5">
                <h2 class="mb-1 text-base font-semibold text-slate-900">
                    {{ $subscription ? 'Grant or change access' : 'Add a subscription' }} for {{ $student->name }}
                    <span class="ml-1 rounded bg-slate-100 px-1.5 py-0.5 text-xs font-normal text-slate-600">
                        {{ $student->examCategory?->code ?? 'No category' }}
                    </span>
                </h2>
                <p class="mb-4 text-sm text-slate-500">
                    Only this child, in this exam category. Every change is recorded below with your name and your reason.
                </p>

                <form method="POST" action="{{ route('admin.subscriptions.update', $account) }}" class="space-y-4">
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="student_id" value="{{ $student->id }}">

                    <div class="grid gap-4 sm:grid-cols-2">
                        <label class="block">
                            <span class="mb-1 block text-sm font-medium text-slate-700">Plan</span>
                            <select name="plan_id" class="w-full rounded border-slate-300 text-sm shadow-sm">
                                <option value="">No plan</option>
                                @foreach ($plans as $plan)
                                    <option value="{{ $plan->id }}"
                                        @selected(old('plan_id', $subscription?->plan_id) == $plan->id)>
                                        {{ $plan->translate('name') }} ({{ $plan->examCategory?->code ?? 'every category' }})
                                    </option>
                                @endforeach
                            </select>
                        </label>

                        {{-- What they pay, and on what cycle. Optional: a goodwill
                             grant or a school given a term has no price behind it. --}}
                        <label class="block">
                            <span class="mb-1 block text-sm font-medium text-slate-700">Price</span>
                            <select name="plan_price_id" class="w-full rounded border-slate-300 text-sm shadow-sm">
                                <option value="">No price (free or manual)</option>
                                @foreach ($prices as $price)
                                    <option value="{{ $price->id }}"
                                        @selected(old('plan_price_id', $subscription?->plan_price_id) == $price->id)>
                                        {{ $price->plan?->translate('name') }} —
                                        {{ $price->period->label() }},
                                        {{ App\Http\Resources\PlanResource::rupees($price->amount) }}
                                        @if ($price->hasDiscount())
                                            (was {{ App\Http\Resources\PlanResource::rupees($price->base_amount) }})
                                        @endif
                                    </option>
                                @endforeach
                            </select>
                            <span class="mt-1 block text-xs text-slate-500">
                                Must belong to the plan above, or it is dropped.
                            </span>
                        </label>

                        <label class="block">
                            <span class="mb-1 block text-sm font-medium text-slate-700">Status</span>
                            <select name="status" class="w-full rounded border-slate-300 text-sm shadow-sm">
                                @foreach ($statuses as $value => $label)
                                    <option value="{{ $value }}"
                                        {{-- An ended subscription preselects Active: the usual reason to open
                                         this form for one is to extend it, and leaving "Expired"
                                         selected would save a new date that still grants nothing. --}}
                                        @selected(old('status', $subscription?->isEntitled() ? $subscription->status->value : 'active') === $value)>
                                        {{ $label }}
                                    </option>
                                @endforeach
                            </select>
                        </label>

                        {{-- Only while extra children are on under System -> Settings. --}}
                        @if (App\Support\AppSettings::extraStudentsEnabled())
                        <label class="block">
                            <span class="mb-1 block text-sm font-medium text-slate-700">Extra child slots</span>
                            <input type="number" name="extra_students" min="0" max="20"
                                   value="{{ old('extra_students', $subscription?->extra_students ?? 0) }}"
                                   class="w-full rounded border-slate-300 text-sm shadow-sm">
                            <span class="mt-1 block text-xs text-slate-500">
                                On top of the plan's included children.
                            </span>
                        </label>
                        @endif

                        {{-- A year out when there is nothing to pre-fill from. The
                             field is required, and an account with no subscription
                             rendered it empty - so the form as drawn could not be
                             submitted, and "Add a subscription" always bounced with
                             "The ends at field is required." A default that can be
                             typed over beats a blank that cannot be saved. --}}
                        <label class="block">
                            <span class="mb-1 block text-sm font-medium text-slate-700">Access until</span>
                            <input type="date" name="ends_at" required
                                   value="{{ old('ends_at', $subscription?->ends_at?->toDateString() ?? now()->addYear()->toDateString()) }}"
                                   class="w-full rounded border-slate-300 text-sm shadow-sm">
                        </label>
                    </div>

                    <label class="block">
                        <span class="mb-1 block text-sm font-medium text-slate-700">Reason</span>
                        <input type="text" name="reason" value="{{ old('reason') }}" required
                               placeholder="Paid by bank transfer, ref 4471"
                               class="w-full rounded border-slate-300 text-sm shadow-sm">
                        <span class="mt-1 block text-xs text-slate-500">
                            Required. A record of what changed but not why is half an answer.
                        </span>
                    </label>

                    @error('reason')
                        <p class="text-sm text-rose-600">{{ $message }}</p>
                    @enderror
                    @error('plan_id')
                        <p class="text-sm text-rose-600">{{ $message }}</p>
                    @enderror

                    <button class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
                        Save
                    </button>
                </form>
            </div>

            <div class="rounded-lg border border-slate-200 bg-white p-5">
                <h2 class="mb-4 text-base font-semibold text-slate-900">{{ $student->name }}'s history</h2>

                @forelse ($subscription?->events ?? [] as $event)
                    <div class="flex gap-3 border-b border-slate-100 py-3 last:border-0">
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium text-slate-900">{{ $event->type->label() }}</p>
                            <p class="text-sm text-slate-600">{{ $event->summary }}</p>
                            @if ($event->reason)
                                <p class="mt-0.5 text-sm text-slate-500 italic">“{{ $event->reason }}”</p>
                            @endif
                        </div>
                        <div class="shrink-0 text-right text-xs text-slate-500">
                            <div>{{ $event->created_at->toFormattedDateString() }}</div>
                            <div>{{ $event->actorName() }}</div>
                        </div>
                    </div>
                @empty
                    <p class="text-sm text-slate-500">Nothing recorded yet.</p>
                @endforelse
            </div>
            @endif
        </div>

        <div class="space-y-6">
            <div class="rounded-lg border border-slate-200 bg-white p-5">
                <h2 class="mb-3 text-base font-semibold text-slate-900">Right now{{ $student ? ' — '.$student->name : '' }}</h2>

                @if ($subscription)
                    <dl class="space-y-2 text-sm">
                        <div class="flex justify-between">
                            <dt class="text-slate-500">Status</dt>
                            <dd class="font-medium">{{ $subscription->isEntitled() || ! $subscription->status->grantsAccess() ? $subscription->status->label() : 'Expired (was '.$subscription->status->label().')' }}</dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-slate-500">Entitled</dt>
                            <dd class="font-medium">{{ $subscription->isEntitled() ? 'Yes' : 'No' }}</dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-slate-500">Paying</dt>
                            <dd class="font-medium text-right">
                                @if ($subscription->price)
                                    {{ App\Http\Resources\PlanResource::rupees($subscription->price->amount) }}
                                    <span class="block text-xs font-normal text-slate-500">
                                        {{ $subscription->price->period->label() }}
                                    </span>
                                @else
                                    <span class="text-slate-400">—</span>
                                @endif
                            </dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-slate-500">Exam category</dt>
                            <dd class="font-medium">{{ $subscription->examCategory?->code ?? '—' }}</dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-slate-500">Days left</dt>
                            <dd class="font-medium">{{ $subscription->daysRemaining() }}</dd>
                        </div>
                    </dl>
                @else
                    <p class="text-sm text-slate-500">
                        No subscription in this exam category, which counts as lapsed — they are
                        capped at {{ config('quiz.subscription.lapsed_daily_limit') }} answers a
                        day outside the daily quiz. Use the form to give them one.
                    </p>
                @endif
            </div>

            <div class="rounded-lg border border-slate-200 bg-white p-5">
                <h2 class="mb-3 text-base font-semibold text-slate-900">Children</h2>

                <ul class="space-y-2 text-sm">
                    @forelse ($account->students as $child)
                        @php($childSubscription = $child->currentSubscription())
                        <li>
                            <div class="flex justify-between">
                                <a href="{{ route('admin.subscriptions.show', ['user' => $account, 'student' => $child->id]) }}"
                                   class="font-medium text-slate-800 hover:underline">{{ $child->name }}</a>
                                <span class="text-slate-500">Class {{ $child->grade?->number ?? '—' }} · {{ $child->examCategory?->code ?? '—' }}</span>
                            </div>
                            <div class="mt-0.5 flex items-center gap-2 text-xs text-slate-500">
                                {{ $childSubscription?->plan?->translate('name') ?? 'No plan' }}
                                @include('admin.subscriptions.partials.status', ['subscription' => $childSubscription])
                            </div>
                        </li>
                    @empty
                        <li class="text-slate-500">No children.</li>
                    @endforelse
                </ul>
            </div>
        </div>
    </div>
@endsection
