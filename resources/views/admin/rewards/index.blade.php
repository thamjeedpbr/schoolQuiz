@extends('admin.layout')

@section('title', 'Rewards')
@section('heading', 'Rewards')
@section('subheading', 'The daily-login run. Day 1 is a new streak; the cycle wraps once a student passes the last day.')

@section('actions')
    @can('manage-records', App\Models\Reward::class)
        <a href="{{ route('admin.rewards.create') }}"
           class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
            Add reward
        </a>
    @endcan
@endsection

@section('content')
    <x-admin.jump-links :links="['summary' => 'Summary', 'run' => 'Daily run', 'claims' => 'Claims', 'all' => 'All rewards']" />

    <section id="summary" class="grid gap-4 grid-cols-2 md:grid-cols-3 2xl:grid-cols-6 scroll-mt-16">
        <x-admin.stat size="lg" label="Daily run" :value="$rewards['run_days'].' days'" />
        <x-admin.stat size="lg" label="Coins per full run" :value="number_format($rewards['run_coins'])" />
        <x-admin.stat size="lg" label="Claims today" :value="number_format($rewards['claims_today'])" />
        <x-admin.stat size="lg" label="Claims, 30 days" :value="number_format($rewards['claims_recent'])" />
        <x-admin.stat size="lg" label="Coins paid, 30 days" :value="number_format($rewards['coins_recent'])" />
        <x-admin.stat size="lg" label="Students claiming, 30 days" :value="number_format($rewards['students_recent'])" />
    </section>

    <x-admin.panel id="run" class="scroll-mt-16" title="Daily run"
                   subtitle="What a student gets on each day of their login streak, in order. Greyed days are switched off and skipped.">
        <div class="grid gap-3 p-4 grid-cols-2 sm:grid-cols-4 lg:grid-cols-7">
            @forelse ($run as $reward)
                {{-- A link to the form, or a plain card for those who may not open it. --}}
                @php $tag = auth()->user()->can('manage-records', App\Models\Reward::class) ? 'a' : 'div'; @endphp
                <{{ $tag }} @if ($tag === 'a') href="{{ route('admin.rewards.edit', $reward) }}" @endif
                   class="rounded border p-3 text-center hover:shadow-sm {{ $reward->is_active ? 'border-violet-200 bg-violet-50' : 'border-slate-200 bg-slate-50 opacity-60' }}">
                    @if ($reward->iconUrl())
                        <img src="{{ $reward->iconUrl() }}" alt="" class="mx-auto mb-1 h-10 w-10 object-contain">
                    @endif
                    <p class="text-xs font-medium text-slate-500">Day {{ $reward->day_index ?? '—' }}</p>
                    <p class="mt-1 text-lg font-semibold text-slate-900">{{ number_format($reward->payload['coins'] ?? 0) }}</p>
                    <p class="text-xs text-slate-500">coins</p>
                    @if ($reward->translate('name') && strcasecmp(trim($reward->translate('name')), 'Day '.$reward->day_index) !== 0)
                        <p class="mt-1 truncate text-xs text-slate-700" title="{{ $reward->translate('name') }}">{{ $reward->translate('name') }}</p>
                    @endif
                    <p class="mt-1 text-[11px] text-slate-500">{{ number_format($perReward->get($reward->id)?->total ?? 0) }} claims</p>
                </{{ $tag }}>
            @empty
                <p class="col-span-full py-6 text-center text-sm text-slate-500">No daily-login rewards yet.</p>
            @endforelse
        </div>
    </x-admin.panel>

    <x-admin.panel id="claims" class="scroll-mt-16" title="Claims, last 30 days"
                   subtitle="Rewards claimed each day (India time). Hover a bar for the day's count.">
        @if ($rewards['claims_recent'] > 0)
            <x-admin.bar-chart :bars="$claimsByDay" label="Reward claims per day" labels="ends" />
        @else
            <p class="px-4 py-10 text-center text-sm text-slate-500">No rewards claimed in the last 30 days.</p>
        @endif
    </x-admin.panel>

    <section id="all" class="scroll-mt-16">
        <x-admin.table
            :records="$records"
            route-name="admin.rewards"
            :model="App\Models\Reward::class"
            :columns="[
                'Type' => fn ($r) => $r->type->label(),
                'Day' => fn ($r) => $r->day_index ?? '—',
                'Name' => fn ($r) => $r->translate('name'),
                'Coins' => fn ($r) => number_format($r->payload['coins'] ?? 0),
                'Active' => fn ($r) => $r->is_active ? 'Yes' : 'No',
                'Claims, 30 days' => fn ($r) => number_format($perReward->get($r->id)?->recent ?? 0),
                'Claims, all time' => fn ($r) => number_format($perReward->get($r->id)?->total ?? 0),
                'Last claimed' => fn ($r) => $perReward->get($r->id)?->last_claimed
                    ? \Carbon\CarbonImmutable::parse($perReward->get($r->id)->last_claimed)->format('d M Y')
                    : '—',
            ]" />
    </section>
@endsection
