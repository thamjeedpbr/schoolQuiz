@extends('admin.layout')

@section('title', 'Dashboard')
@section('heading', 'Dashboard')
@section('subheading', 'Question bank and student activity at a glance'.($workingCategory ? ' - '.$workingCategory->code.' only' : ''))

@section('actions')
    <a href="{{ route('admin.questions.import.form') }}" class="btn btn-secondary">Import from Excel</a>
    <a href="{{ route('admin.questions.create') }}" class="btn btn-primary">Add question</a>
@endsection

@section('content')
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-6">
        @foreach ($stats as $label => $value)
            <a href="{{ $statLinks[$label] }}" class="card p-4 transition-colors hover:border-brand-300">
                <p class="text-sm text-slate-500">{{ $label }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums text-slate-900">{{ number_format($value) }}</p>
                @if ($label === 'Students' && $joinedThisWeek > 0)
                    <p class="mt-0.5 text-xs text-emerald-700">+{{ number_format($joinedThisWeek) }} in 7 days</p>
                @endif
            </a>
        @endforeach
    </div>

    <div class="grid gap-4 lg:grid-cols-5">
        <x-admin.panel title="Needs attention" class="lg:col-span-2">
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($todo as $item)
                    <li>
                        <a href="{{ $item['url'] }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                            <span class="min-w-9 rounded-lg px-2 py-1 text-center font-semibold tabular-nums {{ $item['count'] > 0 ? 'bg-amber-100 text-amber-900' : 'bg-emerald-50 text-emerald-700' }}">{{ number_format($item['count']) }}</span>
                            <span class="min-w-0">
                                <span class="block font-medium text-slate-800">{{ $item['label'] }}</span>
                                <span class="block text-xs text-slate-500">{{ $item['hint'] }}</span>
                            </span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </x-admin.panel>

        <x-admin.panel title="Answers a day" subtitle="The last 14 days. Hover a bar for the count." class="lg:col-span-3">
            <x-admin.bar-chart :bars="$activity" label="Answers a day over the last 14 days" labels="ends" height="h-36" />
        </x-admin.panel>
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
        <div class="card">
            <div class="px-4 py-3 border-b border-slate-200">
                <h2 class="font-medium text-slate-900">Questions students get wrong most</h2>
                <p class="text-xs text-slate-500">
                    Usually a mis-tagged difficulty or a wrong answer key. Only questions
                    answered at least five times.
                </p>
            </div>
            <ul class="divide-y divide-slate-100 text-sm">
                @forelse ($weakest as $question)
                    @php
                        $total = $question->correct_count + $question->wrong_count;
                        $rate = $total > 0 ? round($question->correct_count / $total * 100) : 0;
                    @endphp
                    <li class="px-4 py-2.5 flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <a href="{{ route('admin.questions.edit', $question) }}"
                               class="text-slate-800 hover:underline line-clamp-2">
                                {{ \Illuminate\Support\Str::limit($question->body, 90) }}
                            </a>
                            <p class="text-xs text-slate-500">
                                {{ $question->subject?->translate('name') }} &middot;
                                {{ $question->grade ? 'Class '.$question->grade->number : 'Any class' }}
                            </p>
                        </div>
                        <span class="shrink-0 text-xs font-medium {{ $rate < 30 ? 'text-rose-600' : 'text-slate-500' }}">
                            {{ $rate }}% correct
                        </span>
                    </li>
                @empty
                    <li class="px-4 py-8 text-center text-slate-500">Not enough answers yet.</li>
                @endforelse
            </ul>
        </div>

        <div class="card">
            <div class="px-4 py-3 border-b border-slate-200 flex items-center justify-between">
                <h2 class="font-medium text-slate-900">Drafts waiting to go live</h2>
                <a href="{{ route('admin.questions.index', ['status' => 'draft']) }}"
                   class="text-sm text-slate-600 hover:text-slate-900 underline">View all</a>
            </div>
            <ul class="divide-y divide-slate-100 text-sm">
                @forelse ($recentDrafts as $question)
                    <li class="px-4 py-2.5">
                        <a href="{{ route('admin.questions.edit', $question) }}"
                           class="text-slate-800 hover:underline">
                            {{ \Illuminate\Support\Str::limit($question->body, 90) }}
                        </a>
                        <p class="text-xs text-slate-500">
                            {{ $question->subject?->translate('name') }} &middot;
                            {{ $question->grade ? 'Class '.$question->grade->number : 'Any class' }} &middot;
                            {{ strtoupper($question->medium?->value ?? 'Any') }}
                        </p>
                    </li>
                @empty
                    <li class="px-4 py-8 text-center text-slate-500">No drafts - everything is published.</li>
                @endforelse
            </ul>
        </div>
    </div>
@endsection
