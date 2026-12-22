@extends('admin.layout')

@section('title', 'Subscriptions')
@section('heading', 'Subscriptions')
@section('subheading', 'Who is on what. Open an account to grant or extend access.')

@section('content')
    <form method="GET" data-filters class="mb-4 flex flex-wrap gap-3">
        <input type="search" name="search" value="{{ request('search') }}"
               placeholder="Name, email or phone"
               class="w-64 rounded border-slate-300 text-sm shadow-sm">

        <select name="status" class="rounded border-slate-300 text-sm shadow-sm">
            <option value="">Any status</option>
            @foreach ($statuses as $value => $label)
                <option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>
            @endforeach
        </select>

        <button class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
            Filter
        </button>
    </form>

    <div class="overflow-hidden rounded-lg border border-slate-200 bg-white">
        <table class="min-w-full divide-y divide-slate-200 text-sm">
            <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                <tr>
                    <th class="px-4 py-3">Account</th>
                    <th class="px-4 py-3">Plan</th>
                    <th class="px-4 py-3">Status</th>
                    <th class="px-4 py-3">Children</th>
                    <th class="px-4 py-3">Ends</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($accounts as $account)
                    @php($subscription = $account->subscription)
                    <tr class="hover:bg-slate-50">
                        <td class="px-4 py-3">
                            <div class="font-medium text-slate-900">{{ $account->name }}</div>
                            <div class="text-xs text-slate-500">{{ $account->email ?? $account->phone }}</div>
                        </td>
                        <td class="px-4 py-3">
                            {{ $subscription?->plan?->translate('name') ?? '—' }}
                            @if ($subscription?->price)
                                <span class="block text-xs text-slate-500">
                                    {{ App\Http\Resources\PlanResource::rupees($subscription->price->amount) }}
                                    · {{ $subscription->price->period->label() }}
                                </span>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            @if ($subscription)
                                <span @class([
                                    'rounded-full px-2 py-0.5 text-xs font-medium',
                                    'bg-emerald-100 text-emerald-800' => $subscription->isEntitled(),
                                    'bg-rose-100 text-rose-800' => ! $subscription->isEntitled(),
                                ])>{{-- The date decides, not the stored status: until the nightly
                                     sweep runs, an ended trial still says "trialing". --}}{{ $subscription->isEntitled() || ! $subscription->status->grantsAccess() ? $subscription->status->label() : 'Expired' }}</span>
                            @else
                                <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800">
                                    No subscription
                                </span>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            {{ $account->students_count }}
                            @if ($subscription)
                                <span class="text-slate-400">/ {{ $subscription->studentSlots() }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-slate-600">
                            {{ $subscription?->ends_at?->toFormattedDateString() ?? '—' }}
                        </td>
                        <td class="px-4 py-3 text-right">
                            <a href="{{ route('admin.subscriptions.show', $account) }}"
                               class="font-medium text-indigo-600 hover:underline">
                                {{ $subscription ? 'Manage' : 'Add subscription' }}
                            </a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-4 py-10 text-center text-slate-500">
                            No accounts matched.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $accounts->links() }}</div>
@endsection
