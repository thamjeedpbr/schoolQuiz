@extends('admin.layout')

@section('title', 'Dashboard')
@section('heading', 'Dashboard')
@section('subheading', 'Question bank and student activity at a glance'.($workingCategory ? ' - '.$workingCategory->code.' only' : ''))

@section('content')
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ($stats as $label => $value)
            <div class="bg-white border border-slate-200 rounded shadow-sm p-4">
                <p class="text-sm text-slate-500">{{ $label }}</p>
                <p class="mt-1 text-2xl font-semibold text-slate-900">{{ number_format($value) }}</p>
            </div>
        @endforeach
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
        <div class="bg-white border border-slate-200 rounded shadow-sm">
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
                                Class {{ $question->grade?->number }}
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

        <div class="bg-white border border-slate-200 rounded shadow-sm">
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
                            Class {{ $question->grade?->number }} &middot;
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
