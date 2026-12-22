@extends('admin.layout')

@section('title', 'Subscriptions')
@section('heading', 'Subscriptions')
@section('subheading', 'Who is on what. Each child has their own plan in their exam category — open an account to grant or extend a child\'s access.')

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
                    {{-- Each child carries their own plan, in their own exam category. --}}
                    <th class="px-4 py-3">Children and their plans</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($accounts as $account)
                    <tr class="hover:bg-slate-50 align-top">
                        <td class="px-4 py-3">
                            <div class="font-medium text-slate-900">{{ $account->name }}</div>
                            <div class="text-xs text-slate-500">{{ $account->email ?? $account->phone }}</div>
                        </td>
                        <td class="px-4 py-3">
                            <ul class="space-y-1.5">
                                @forelse ($account->students as $student)
                                    @php($subscription = $student->currentSubscription())
                                    <li class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                        <a href="{{ route('admin.subscriptions.show', ['user' => $account, 'student' => $student->id]) }}"
                                           class="font-medium text-slate-800 hover:underline">{{ $student->name }}</a>
                                        <span class="rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-600">
                                            {{ $student->examCategory?->code ?? 'No category' }}
                                        </span>
                                        <span class="text-slate-600">{{ $subscription?->plan?->translate('name') ?? '—' }}</span>
                                        @include('admin.subscriptions.partials.status', ['subscription' => $subscription])
                                        @if ($subscription)
                                            <span class="text-xs text-slate-500">until {{ $subscription->ends_at->toFormattedDateString() }}</span>
                                        @endif
                                    </li>
                                @empty
                                    <li class="text-slate-500">No children yet.</li>
                                @endforelse
                            </ul>
                        </td>
                        <td class="px-4 py-3 text-right">
                            <a href="{{ route('admin.subscriptions.show', $account) }}"
                               class="font-medium text-indigo-600 hover:underline">Manage</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="3" class="px-4 py-10 text-center text-slate-500">
                            No accounts matched.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $accounts->links() }}</div>
@endsection
